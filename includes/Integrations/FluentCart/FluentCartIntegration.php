<?php

namespace SplitPay\Integrations\FluentCart;

use SplitPay\Contracts\IntegrationInterface;
use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\ProductAdapterInterface;
use SplitPay\Integrations\FluentCart\Adapters\FCOrderAdapter;
use SplitPay\Integrations\FluentCart\Adapters\FCProductAdapter;
use SplitPay\Integrations\FluentCart\Admin\ProductSplitPayPanel;
use SplitPay\Integrations\FluentCart\Gateways\FCStripeGateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FluentCartIntegration implements IntegrationInterface {

	private FCStripeGateway $gateway;

	/** True only while a durable scheduler action is replaying this integration. */
	private bool $deferredReplayActive = false;

	/** @var string Stripe settlement currency for the source charge currently being split. */
	private string $settlementCurrency = '';

	/** @var float Settlement minor units per source-charge minor unit. */
	private float $settlementRatio = 1.0;

	/**
	 * FluentCart-local proof of the Stripe idempotency attempt currently in
	 * flight. It survives a provider success followed by a local write failure,
	 * so recovery replays the same transfer identity instead of paying again.
	 */
	private const PENDING_TRANSFER_ATTEMPT_META = '_spp_fc_pending_idem_attempt';

	/** Durable per-leg request/state map for a v3 pending transfer attempt. */
	private const PENDING_TRANSFER_PLAN_META = '_spp_fc_pending_transfer_plan';

	private const TRANSFER_ATTEMPT_COUNTER_META = '_spp_fc_idem_attempt';

	/** Stay one hour inside Stripe's documented minimum 24-hour key retention. */
	private const SAME_KEY_REPLAY_HORIZON_SECONDS = 23 * 3600;

	public function __construct() {
		$this->gateway = new FCStripeGateway();
	}

	public function getId(): string {
		return 'fluentcart';
	}

	public function getName(): string {
		return 'FluentCart';
	}

	public function getDescription(): string {
		return 'Split payments for FluentCart orders using Stripe Connect.';
	}

	public function getVersion(): string {
		return defined( 'FLUENTCART_VERSION' ) ? FLUENTCART_VERSION : '';
	}

	public function getPluginUrl(): string {
		/*
		 * 3.7.5 (PT-2): the Integrations tab "View Docs" button consumes
		 * getPluginUrl() — previously pointed at fluentcart.com, which
		 * sent customers to a third-party site instead of Split Pay's
		 * own integrations documentation on docs.splitpayplugin.com.
		 * Overridable via the `spp_integration_docs_url` filter (also
		 * receives the integration id as the second argument) so any
		 * future integration-specific subpath can replace this default.
		 */
		return (string) apply_filters(
			'spp_integration_docs_url',
			'https://docs.splitpayplugin.com/features/integrations-and-compatibility',
			$this->getId()
		);
	}

	public function isInstalled(): bool {
		return file_exists( WP_PLUGIN_DIR . '/fluent-cart/fluent-cart.php' );
	}

	public function isActive(): bool {
		return defined( 'FLUENTCART_VERSION' ) && $this->gateway->isActive();
	}

	public function getStatusDetails(): array {
		$gatewayStatus = $this->gateway->getStatusDetails();

		return [
			'integration_id'   => $this->getId(),
			'integration_name' => $this->getName(),
			'installed'        => $this->isInstalled(),
			'active'           => $this->isActive(),
			'version'          => $this->getVersion(),
			'gateway'          => $gatewayStatus,
			'configure_url'    => admin_url( 'admin.php?page=fluent-cart#/settings/payments/stripe' ),
		];
	}

	public function getOrderAdapter( $orderData ): OrderAdapterInterface {
		$order       = $orderData['order'] ?? null;
		$transaction = $orderData['transaction'] ?? null;

		if ( $order === null || $transaction === null ) {
			throw new \InvalidArgumentException(
				'FluentCart order adapter requires both "order" and "transaction" keys in $orderData.'
			);
		}

		return new FCOrderAdapter( $order, $transaction );
	}

	public function getProductAdapter(): ProductAdapterInterface {
		return new FCProductAdapter();
	}

	/** @return \SplitPay\Contracts\GatewayAdapterInterface[] */
	public function getGatewayAdapters(): array {
		return [ $this->gateway ];
	}

	public function registerHooks(): void {
		if ( class_exists( 'FluentCart\App\Modules\Integrations\BaseIntegrationManager' ) ) {
			$integrationManager = new SplitPayFCIntegrationManager();
			$integrationManager->register();
		}

		add_action( 'fluent_cart/order_paid_done', [ $this, 'handleOrderPaid' ], 10, 1 );
		// 3.8.0 (FC-SUB): split subscription RENEWAL charges too, not just the
		// initial order. FluentCart fires this once a renewal payment succeeds
		// (the first cycle still flows through order_paid_done above).
		add_action( 'fluent_cart/subscription_renewed', [ $this, 'handleSubscriptionRenewed' ], 10, 1 );
		add_action( 'fluent_cart/payments/stripe/webhook_charge_refunded', [ $this, 'handleRefund' ], 10, 1 );
		// 3.8.1 (FC-DISPUTE): FluentCart's IPN accepts charge.dispute.created and
		// charge.dispute.closed and re-dispatches them on these hooks — but SPP
		// never listened, so FluentCart chargebacks NEVER reversed vendor
		// transfers (SPP's DisputeHandler only hears the WooCommerce Stripe
		// endpoint, which FC events never reach). Thin listeners below port the
		// DisputeHandler semantics: inquiry (warning_*) skip on created,
		// closed-lost safety net, per-dispute reversal marker. FC's IPN drops
		// funds_withdrawn/won/lost/funds_reinstated (not in its accepted list),
		// so an escalated inquiry reverses at closed(lost) — later, but covered.
		add_action( 'fluent_cart/payments/stripe/webhook_charge_dispute_created', [ $this, 'handleDisputeCreated' ], 10, 1 );
		add_action( 'fluent_cart/payments/stripe/webhook_charge_dispute_closed', [ $this, 'handleDisputeClosed' ], 10, 1 );
		add_filter( 'fluent_cart/payments/stripe_metadata_onetime', [ $this, 'addSplitPayMetadata' ], 10, 2 );
	}

	public function handleOrderPaid( $eventData ): void {
		if ( ! is_array( $eventData ) ) {
			return;
		}

		$order       = $eventData['order'] ?? null;
		$transaction = $eventData['transaction'] ?? null;
		$customer    = $eventData['customer'] ?? null;

		if ( $order === null || $transaction === null ) {
			return;
		}

		$paymentMethod = $transaction->payment_method ?? ( $order->payment_method ?? '' );

		if ( $paymentMethod !== 'stripe' ) {
			return;
		}

		$this->processTransferBatch( $order, $transaction );
	}

	/**
	 * Run the Split Pay transfer batch for a FluentCart order. Both entry
	 * points — handleOrderPaid() (initial/one-time orders) and
	 * handleSubscriptionRenewed() (recurring renewal charges) — funnel here so
	 * the GET_LOCK, idempotency salt, per-transfer keys and transfer logging
	 * stay single-sourced. The caller must have already confirmed the paying
	 * gateway is Stripe and that $order + $transaction are present.
	 *
	 * @param object $order       FluentCart order (the renewal child order for renewals).
	 * @param object $transaction FluentCart order transaction carrying the Stripe charge.
	 */
	private function processTransferBatch( object $order, object $transaction ): void {
		$platformStateLocked    = false;
		$orderLockAcquired      = false;
		$moneyLockEntered       = false;
		$deferredQueueAttempted = false;
		$lockName               = '';
		try {
			$orderAdapter = $this->makeOrderAdapter( $order, $transaction );

			$platform_lock_acquire = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire';
			$platform_lock_release = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release';
			if ( function_exists( $platform_lock_acquire ) && function_exists( $platform_lock_release ) ) {
				if ( ! $platform_lock_acquire( 10 ) ) {
					$this->throwIfDeferredReplay(
						'Split Pay deferred FluentCart transfer is waiting for the platform settings lock.'
					);
					$orderAdapter->addOrderNote( 'Split Pay: platform settings are being updated, so no transfer was attempted. This order remains retryable.' );
					$deferredQueueAttempted = true;
					if ( ! $this->queueDeferredMoneyOperation( $orderAdapter, 'transfer' ) ) {
						throw new \SplitPay\Core\DeferredMoneyOperationException(
							'Split Pay could not queue the FluentCart transfer after platform-lock contention.'
						);
					}
					return;
				}
				$platformStateLocked = true;
			}

			// PT-fix-3.7.5 (security #6A): GET_LOCK around the entire
			// transfer batch to prevent webhook double-fire races. The WC
			// TransferEngine wraps its critical section in withOrderLock();
			// the FC path was bypassing it and relying solely on the
			// isTransferProcessed() TOCTOU check, which two simultaneous
			// fluent_cart/order_paid_done deliveries can both pass before
			// either marks the order processed. Inlined here (rather than
			// refactoring into TransferEngine::processTransfers) because
			// the FC path's body is FC-specific and routing through the
			// generic engine would require new adapter surface area.
			$lockName = 'spp_xfer_fc_' . (int) $orderAdapter->getOrderId();
			global $wpdb;
			$multiple_named_locks = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_database_supports_multiple_named_locks';
			$platformIsMoneyLock  = $platformStateLocked
				&& function_exists( $multiple_named_locks )
				&& ! $multiple_named_locks();
			if ( $platformIsMoneyLock ) {
				// On single-named-lock servers the per-site platform mutex is
				// already a stronger money lock. A second GET_LOCK would
				// silently release it, so retain the platform mutex alone.
				$gotLock = 1;
			} else {
				$gotLock           = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lockName ) );
				$orderLockAcquired = ( 1 === $gotLock );
			}
			if ( 1 !== $gotLock ) {
				// Another concurrent invocation owns the lock — let it finish.
				$orderAdapter->addOrderNote( 'Split Pay: concurrent transfer batch already in progress; skipping this invocation.' );
				$this->throwIfDeferredReplay(
					'Split Pay deferred FluentCart transfer is waiting for the order money lock.'
				);
				return;
			}
			$money_lock_enter = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_money_lock_enter';
			if ( function_exists( $money_lock_enter ) ) {
				$money_lock_enter( $lockName );
				$moneyLockEntered = true;
			}

			if ( $orderAdapter->isTransferProcessed() ) {
				if (
					'' !== trim( (string) $orderAdapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) )
					|| '' !== trim( (string) $orderAdapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) )
				) {
					$this->finishTransferAttempt( $orderAdapter );
				}
				return;
			}

			$logger = $this->makeTransferLogger();
			$pendingBeforePlanning = trim( (string) $orderAdapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) );
			$isLegacyPendingMarker = 1 === preg_match( '/^(?:v2:)?a[1-9][0-9]*$/', $pendingBeforePlanning );
			$verifiedPendingPlan   = $this->readVerifiedPendingPlanIdentity(
				$orderAdapter,
				$pendingBeforePlanning
			);
			$legacyLocalCharge = $isLegacyPendingMarker && ! is_array( $verifiedPendingPlan )
				? $this->findUniqueLegacyLocalChargeCandidate( $logger, $orderAdapter->getOrderId() )
				: null;
			$chargeId = is_array( $verifiedPendingPlan )
				? (string) $verifiedPendingPlan['charge_id']
				: ( $legacyLocalCharge !== null ? $legacyLocalCharge : $this->resolveTransferChargeId( $transaction ) );
			$legacyOriginalChargeProven = is_array( $verifiedPendingPlan )
				&& ! empty( $verifiedPendingPlan['original_charge_proven'] );
			if (
				$isLegacyPendingMarker
			) {
				$legacyOriginalCharge = $this->resolveLegacyOriginalChargeIdentity( $orderAdapter->getOrderId() );
				if (
					$legacyOriginalCharge !== null
					&& trim( $legacyOriginalCharge ) !== ''
					&& (
						( ! is_array( $verifiedPendingPlan ) && $legacyLocalCharge === null )
						|| hash_equals( $chargeId, trim( $legacyOriginalCharge ) )
					)
				) {
					$chargeId = trim( $legacyOriginalCharge );
					$legacyOriginalChargeProven = true;
				}
			}

			if ( empty( $chargeId ) ) {
				$orderAdapter->addOrderNote( 'Split Pay: Could not resolve Stripe charge ID from transaction.' );
				$this->throwIfDeferredReplay(
					'Split Pay could not resolve the Stripe charge for deferred FluentCart transfer recovery.'
				);
				return;
			}

			$secretKey = $this->getTransferSecretKey();

			if ( empty( $secretKey ) ) {
				$orderAdapter->addOrderNote( 'Split Pay: Stripe platform key not configured. Set API keys in the Integrations tab.' );
				$this->throwIfDeferredReplay(
					'Split Pay platform key is unavailable for deferred FluentCart transfer recovery.'
				);
				return;
			}
			$stripeMode = $this->getTransferStripeMode();
			$money_lock_set_mode = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_money_lock_set_mode';
			if ( function_exists( $money_lock_set_mode ) ) {
				$money_lock_set_mode( $stripeMode );
			}

			do_action( 'spp_before_process_transfers', $orderAdapter, 'fluentcart', $chargeId );

			$items = $orderAdapter->getItems();

			if ( empty( $items ) ) {
				return;
			}

			$currency              = $orderAdapter->getCurrency();
			$stripeService         = $this->makeStripeService( $secretKey );
			$connectedAccts        = $this->makeConnectedAccounts();
			$hasTransfers          = false;
			$sendingMeta           = get_option( 'sending_meta', '0' ) === '1';
			$orderId               = $orderAdapter->getOrderId();
			$customerInfo          = $orderAdapter->getCustomerInfo();

			$this->settlementCurrency = '';
			$this->settlementRatio    = 1.0;
			$storedSettlementCurrency = strtolower( trim( (string) $orderAdapter->getOrderMeta( '_spp_settlement_currency' ) ) );
			$strictSettlement         = $storedSettlementCurrency !== ''
				|| $connectedAccts->strictRecipientCatalogRequired( $stripeMode );
			$crossCurrencyObserved    = false;
			try {
				$sourceCharge      = $stripeService->retrieveCharge( $chargeId );
				$sourceCurrency    = strtolower( (string) ( $sourceCharge->currency ?? $currency ) );
				$sourceAmountMinor = (int) ( $sourceCharge->amount ?? 0 );
				$balanceRef        = $sourceCharge->balance_transaction ?? null;
				$balanceId         = is_string( $balanceRef )
					? $balanceRef
					: ( is_object( $balanceRef ) ? (string) ( $balanceRef->id ?? '' ) : '' );
				if ( $balanceId === '' || $sourceAmountMinor <= 0 ) {
					throw new \RuntimeException( 'Stripe charge settlement details are incomplete.' );
				}
				$balanceTransaction = $stripeService->retrieveBalanceTransaction( $balanceId );
				$settlementCurrency = strtolower( (string) ( $balanceTransaction->currency ?? '' ) );
				$settlementAmount   = (int) ( $balanceTransaction->amount ?? 0 );
				if ( $settlementCurrency === '' || $settlementAmount <= 0 ) {
					throw new \RuntimeException( 'Stripe balance-transaction settlement details are incomplete.' );
				}
				if ( $settlementCurrency !== $sourceCurrency ) {
					$crossCurrencyObserved = true;
					if ( $storedSettlementCurrency !== ''
						&& ! hash_equals( $storedSettlementCurrency, $settlementCurrency ) ) {
						throw new \RuntimeException( 'Stripe settlement currency changed after it was proven for this order.' );
					}
					$this->settlementCurrency = $settlementCurrency;
					$this->settlementRatio    = $settlementAmount / $sourceAmountMinor;
					$orderAdapter->setOrderMeta( '_spp_settlement_currency', $settlementCurrency );
					if ( $settlementCurrency !== strtolower( (string) $orderAdapter->getOrderMeta( '_spp_settlement_currency' ) ) ) {
						throw new \RuntimeException( 'FluentCart did not persist the Stripe settlement currency.' );
					}
				} elseif ( $storedSettlementCurrency !== '' ) {
					throw new \RuntimeException( 'Stripe no longer reports the proven cross-currency settlement for this order.' );
				}
			} catch ( \Throwable $settlementError ) {
				$this->settlementCurrency = '';
				$this->settlementRatio    = 1.0;
				if ( $strictSettlement || $crossCurrencyObserved ) {
					try {
						$orderAdapter->addOrderNote(
							'Split Pay: Stripe settlement details could not be verified, so no vendor transfer was attempted. Automatic recovery will retry safely.'
						);
					} catch ( \Throwable $noteError ) {
						// The typed recovery signal below is authoritative.
					}
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay could not verify the FluentCart charge settlement details.',
						0,
						$settlementError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
					);
				}
				// Exact 3.8.3 compatibility: settlement discovery is additive for an
				// unmarked same-currency order. If read permission or provider shape is
				// unavailable, retain the historical order-currency transfer request.
			}

			// Establish the batch identity before building its immutable request plan.
			// Raw/v2 markers have unknown age and enter signed reconciliation state;
			// their historical provider keys are never reconstructed or replayed.
			$attempt = $this->beginTransferAttempt( $orderAdapter );
			try {
				$globalSubtotal = 0.0;
				foreach ( $items as $item ) {
					if ( $item->transfer_level === 'global' ) {
						$globalSubtotal += $item->line_total;
					}
				}

				$globalAccounts = $connectedAccts->getGlobalAccounts();
				$shippingTotal  = $orderAdapter->getShippingTotal();
				$currentLegs    = array();

				if ( ( $globalSubtotal > 0 || $shippingTotal > 0 ) && ! empty( $globalAccounts ) ) {
					$transferIndex = 0;
					foreach ( $globalAccounts as $ga ) {
						$storedAccountId = trim( (string) ( $ga['bsd_connected_account_id'] ?? '' ) );
						$gaType          = $ga['bsd_spscwt_type'] ?? 'percentage';
						$gaValue         = (float) ( $ga['bsd_spscwt_percentage_amount'] ?? 0 );

						if ( $storedAccountId === '' ) {
							continue;
						}
						$accountId = $storedAccountId;
						if ( empty( $attempt['legacy'] )
							&& $connectedAccts->recipientResolutionExplicitlyOptedIn( $storedAccountId, $stripeMode ) ) {
							$resolved  = $connectedAccts->resolveAccountIdForVendor( $storedAccountId, $stripeMode );
							$accountId = (string) ( $resolved['id'] ?? '' );
						}
						$ruleIdentity = trim( (string) ( $ga['bsd_connected_id'] ?? '' ) );
						$ruleIdentity = $ruleIdentity !== '' ? 'rule-' . $ruleIdentity : 'position-' . $transferIndex;

						$accountHasLeg = false;
						if ( $globalSubtotal > 0 && $gaValue > 0 ) {
							$transferTotal = ( $gaType === 'percentage' )
								? $globalSubtotal * ( $gaValue / 100 )
								: min( $gaValue, $globalSubtotal );

							if ( $transferTotal > 0 ) {
								$leg = $this->prepareTransferLeg(
									$orderAdapter,
									'global:' . $ruleIdentity . ':principal',
									$transferTotal, $currency, $chargeId, $accountId,
									$storedAccountId,
									sprintf( 'FC Order #%d - Global Transfer', $orderId ),
									$orderId, $stripeMode, $sendingMeta, $customerInfo,
									$gaType === 'percentage' ? 1 : 2,
									$gaValue, $globalSubtotal, 0, '', 'global',
									'spp_fc_' . $orderId . '_global_' . $transferIndex . '_'
								);
								$this->addPreparedTransferLeg( $currentLegs, $leg );
								$accountHasLeg = true;
							}
						}

						$shippingType  = $ga['bsd_global_shipping_type'] ?? '';
						$shippingValue = (float) ( $ga['bsd_global_shipping_percentage_amount'] ?? 0 );

						if ( $shippingTotal > 0 && ! empty( $shippingType ) && $shippingValue > 0 ) {
							$shipTransfer = ( $shippingType === 'percentage' )
								? $shippingTotal * ( $shippingValue / 100 )
								: min( $shippingValue, $shippingTotal );

							if ( $shipTransfer > 0 ) {
								$leg = $this->prepareTransferLeg(
									$orderAdapter,
									'global:' . $ruleIdentity . ':shipping',
									$shipTransfer, $currency, $chargeId, $accountId,
									$storedAccountId,
									sprintf( 'FC Order #%d - Global Shipping', $orderId ),
									$orderId, $stripeMode, $sendingMeta, $customerInfo,
									$shippingType === 'percentage' ? 3 : 4,
									0, 0, 0, '', 'global',
									'spp_fc_' . $orderId . '_gship_' . $transferIndex . '_'
								);
								$this->addPreparedTransferLeg( $currentLegs, $leg );
								$accountHasLeg = true;
							}
						}

						if ( $accountHasLeg ) {
							++$transferIndex;
						}
					}
				}

				foreach ( $items as $itemIndex => $item ) {
					if ( $item->transfer_level !== 'product' || empty( $item->connected_accounts ) ) {
						continue;
					}
					$itemIdentity = $item->order_item_id > 0
						? 'item-' . $item->order_item_id
						: 'position-' . $itemIndex;

					foreach ( $item->connected_accounts as $idx => $storedAccountId ) {
						$storedAccountId = trim( (string) $storedAccountId );
						if ( $storedAccountId === '' ) {
							continue;
						}
						$accountId = $storedAccountId;
						if ( empty( $attempt['legacy'] )
							&& $connectedAccts->recipientResolutionExplicitlyOptedIn( $storedAccountId, $stripeMode ) ) {
							$resolved  = $connectedAccts->resolveAccountIdForVendor( $storedAccountId, $stripeMode );
							$accountId = (string) ( $resolved['id'] ?? '' );
						}

						$type       = $item->transfer_types[ $idx ] ?? '';
						$percentage = (float) ( $item->transfer_percentages[ $idx ] ?? 0 );
						$fixedAmt   = (float) ( $item->transfer_amounts[ $idx ] ?? 0 );

						$transferTotal = 0.0;
						if ( $type === 'percentage' && $percentage > 0 ) {
							$transferTotal = $item->line_total * ( $percentage / 100 );
						} elseif ( $type === 'amount' && $fixedAmt > 0 ) {
							$transferTotal = $fixedAmt * $item->quantity;
						}

						$transferTotal = (float) apply_filters(
							'spp_calculated_transfer_amount', $transferTotal, $item, $idx, 'fluentcart'
						);

						if ( $transferTotal <= 0 ) {
							continue;
						}

						$enteredVal = ( $type === 'percentage' ) ? $percentage : $fixedAmt;
						$legacyPrefix = 'spp_fc_' . $orderId . '_' . $item->product_id . '_';

						$leg = $this->prepareTransferLeg(
							$orderAdapter,
							'product:' . $itemIdentity . ':' . $item->product_id . ':' . $idx . ':principal',
							$transferTotal, $currency, $chargeId, $accountId,
							$storedAccountId,
							sprintf( 'FC Order #%d - Product #%d', $orderId, $item->product_id ),
							$orderId, $stripeMode, $sendingMeta, $customerInfo,
							$type === 'percentage' ? 8 : 9,
							$enteredVal, $item->line_total, 0, '', 'product',
							$legacyPrefix . $idx . '_'
						);
						$this->addPreparedTransferLeg( $currentLegs, $leg );

						$shipSettings = $item->shipping_transfer_settings;
						$shipType     = $shipSettings['types'][ $idx ] ?? 'none';
						$shipPct      = (float) ( $shipSettings['percentages'][ $idx ] ?? 0 );
						$shipAmt      = (float) ( $shipSettings['amounts'][ $idx ] ?? 0 );
						$shippingTotal = $orderAdapter->getShippingTotal();

						if ( $shippingTotal > 0 && $shipType !== 'none' ) {
							$shipTransfer = ( $shipType === 'percentage' && $shipPct > 0 )
								? $shippingTotal * ( $shipPct / 100 )
								: ( ( $shipType === 'amount' && $shipAmt > 0 ) ? min( $shipAmt, $shippingTotal ) : 0 );

							if ( $shipTransfer > 0 ) {
								$leg = $this->prepareTransferLeg(
									$orderAdapter,
									'product:' . $itemIdentity . ':' . $item->product_id . ':' . $idx . ':shipping',
									$shipTransfer, $currency, $chargeId, $accountId,
									$storedAccountId,
									sprintf( 'FC Order #%d - Product #%d Shipping', $orderId, $item->product_id ),
									$orderId, $stripeMode, $sendingMeta, $customerInfo,
									$shipType === 'percentage' ? 6 : 7,
									0, 0, 0, '', 'product',
									$legacyPrefix . 'ship_' . $idx . '_'
								);
								$this->addPreparedTransferLeg( $currentLegs, $leg );
							}
						}
					}
				}
			} catch ( \SplitPay\Core\DeferredMoneyOperationException $planningError ) {
				throw $planningError;
			} catch ( \Throwable $planningError ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay could not safely freeze the FluentCart transfer plan before provider work.',
					0,
					$planningError
				);
			}

			$plan = $this->loadOrCreateTransferPlan(
				$orderAdapter,
				$attempt,
				$orderId,
				$chargeId,
				$stripeMode,
				$this->settlementCurrency !== '' ? $this->settlementCurrency : $currency,
				$currentLegs,
				empty( $attempt['legacy'] ) || $legacyOriginalChargeProven
			);
			if ( ! empty( $attempt['legacy'] ) ) {
				$this->preflightLegacyTransferPlan(
					$stripeService,
					$logger,
					$orderAdapter,
					$plan,
					$orderId
				);
			}
			$successfulTransferIds = array();

			foreach ( array_keys( $currentLegs ) as $slot ) {
				$leg = $plan['legs'][ $slot ];
				if ( 'succeeded' === $leg['state'] ) {
					$transferId = trim( (string) ( $leg['transfer_id'] ?? '' ) );
					try {
						$logContainsTransfer = $transferId !== ''
							&& $this->transferLogContains( $logger, $orderId, $transferId );
					} catch ( \Throwable $logReadError ) {
						throw new \SplitPay\Core\DeferredMoneyOperationException(
							'Split Pay could not verify a successful FluentCart leg from the durable transfer log.',
							0,
							$logReadError
						);
					}
					if (
						$transferId === ''
						|| ! $logContainsTransfer
						|| isset( $successfulTransferIds[ $transferId ] )
					) {
						throw new \SplitPay\Core\DeferredMoneyOperationException(
							'Split Pay could not prove a previously successful FluentCart leg from one unique durable transfer-log id.'
						);
					}
					$successfulTransferIds[ $transferId ] = true;
					continue;
				}

				if ( in_array( (string) $leg['state'], array( 'manual_review', 'legacy_review' ), true ) ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay cannot safely infer this FluentCart transfer outcome; durable manual review is required.'
					);
				}

				$originalChargeProven = ! empty( $plan['original_charge_proven'] )
					&& (string) ( $plan['charge_id'] ?? '' ) !== ''
					&& hash_equals(
						(string) $plan['charge_id'],
						(string) ( $leg['request']['charge_id'] ?? '' )
					);
				$usesLegacyLocalProof = ! empty( $attempt['legacy'] )
					&& empty( $leg['legacy_migrated_to_v3'] );
				if ( $this->transferLegRequiresReconciliation( $leg, $usesLegacyLocalProof ) ) {
					$reconciliation = $this->reconcileTransferLeg(
						$stripeService,
						$logger,
						$leg['request'],
						$usesLegacyLocalProof,
						$originalChargeProven
					);
					if ( 'succeeded' === (string) ( $reconciliation['status'] ?? '' ) ) {
						$transferId = trim( (string) ( $reconciliation['transfer_id'] ?? '' ) );
						if ( $transferId === '' || isset( $successfulTransferIds[ $transferId ] ) ) {
							$this->markTransferLegManualReview(
								$orderAdapter,
								$plan,
								$slot,
								'Reconciliation did not identify one unused transfer id.'
							);
							throw new \SplitPay\Core\DeferredMoneyOperationException(
								'Split Pay found an ambiguous reconciled FluentCart transfer id; manual review is required.'
							);
						}
						$this->ensureTransferLogged( $logger, $orderAdapter, $leg['request'], $transferId );
						$plan['legs'][ $slot ]['state']                = 'succeeded';
						$plan['legs'][ $slot ]['transfer_id']          = $transferId;
						$plan['legs'][ $slot ]['manual_review_reason'] = '';
						$this->persistTransferPlan( $orderAdapter, $plan );
						$successfulTransferIds[ $transferId ] = true;
						continue;
					}

					if ( 'none' !== (string) ( $reconciliation['status'] ?? '' ) || ! $originalChargeProven ) {
						$reason = (string) ( $reconciliation['reason'] ?? 'Reconciliation was incomplete or ambiguous.' );
						if ( ! $originalChargeProven ) {
							$reason = 'The original source charge is not independently proven; ' . $reason;
						}
						$this->markTransferLegManualReview( $orderAdapter, $plan, $slot, $reason );
						throw new \SplitPay\Core\DeferredMoneyOperationException(
							'Split Pay could not safely reconcile a FluentCart transfer leg; durable manual review is required.'
						);
					}

					// A complete authoritative inventory proved that this frozen v3
					// charge has no exact prior transfer. Rotate only this leg's v3
					// generation; never resurrect the expired/pruned key.
					$plan['legs'][ $slot ]['generation'] = (int) $leg['generation'] + 1;
					$plan['legs'][ $slot ]['idempotency_key'] = $this->transferLegIdempotencyKey(
						$orderId,
						(string) $attempt['attempt'],
						$slot,
						(int) $plan['legs'][ $slot ]['generation'],
						$chargeId
					);
					$plan['legs'][ $slot ]['state']                = 'not_attempted';
					$plan['legs'][ $slot ]['first_attempted_at']   = 0;
					$plan['legs'][ $slot ]['failure_kind']         = '';
					$plan['legs'][ $slot ]['manual_review_reason'] = '';
					$plan['legs'][ $slot ]['legacy_migrated_to_v3'] = ! empty( $attempt['legacy'] );
					$this->persistTransferPlan( $orderAdapter, $plan );
					$leg = $plan['legs'][ $slot ];
				}

				if ( '' === trim( (string) ( $leg['request']['account_id'] ?? '' ) ) ) {
					if ( 'definitive_failed' !== (string) $leg['state'] ) {
						$plan['legs'][ $slot ]['state'] = 'unpaired';
					}
					$this->persistTransferPlan( $orderAdapter, $plan );
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: No safe connected account is paired for this order\'s Stripe mode. Connect this vendor in the matching mode, then retry the Split Pay transfers.'
					);
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay could not complete the FluentCart batch because a planned vendor destination is not paired in this Stripe mode.'
					);
				}

				if ( 'definitive_failed' === $leg['state'] ) {
					$plan['legs'][ $slot ]['generation'] = (int) $leg['generation'] + 1;
					$plan['legs'][ $slot ]['idempotency_key'] = $this->transferLegIdempotencyKey(
						$orderId,
						(string) $attempt['attempt'],
						$slot,
						(int) $plan['legs'][ $slot ]['generation'],
						$chargeId
					);
					$plan['legs'][ $slot ]['first_attempted_at'] = 0;
					$plan['legs'][ $slot ]['failure_kind']       = '';
				}
				$plan['legs'][ $slot ]['state'] = 'in_flight';
				if ( (int) ( $plan['legs'][ $slot ]['first_attempted_at'] ?? 0 ) < 1 ) {
					$plan['legs'][ $slot ]['first_attempted_at'] = $this->transferRecoveryNow();
				}
				$this->persistTransferPlan( $orderAdapter, $plan );
				$leg = $plan['legs'][ $slot ];
				$idempotencyKey = trim( (string) ( $leg['idempotency_key'] ?? '' ) );

				$result = $this->executeTransfer(
					$stripeService,
					$logger,
					$orderAdapter,
					$leg['request'],
					$idempotencyKey
				);

				if ( 'definitive_failed' === $result['status'] ) {
					$plan['legs'][ $slot ]['state']        = 'definitive_failed';
					$plan['legs'][ $slot ]['failure_kind'] = 'definitive_non_conflict';
					$this->persistTransferPlan( $orderAdapter, $plan );
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay received a definitive rejection for a FluentCart transfer leg. Only that leg will receive a fresh idempotency key on retry.',
						0,
						( $result['error'] ?? null ) instanceof \Throwable ? $result['error'] : null
					);
				}
				if ( 'manual_review' === $result['status'] ) {
					$this->markTransferLegManualReview(
						$orderAdapter,
						$plan,
						$slot,
						'Stripe reported an idempotency conflict; the prior outcome cannot be inferred safely.'
					);
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay received a Stripe idempotency conflict; durable manual review is required.',
						0,
						( $result['error'] ?? null ) instanceof \Throwable ? $result['error'] : null
					);
				}
				if ( 'ambiguous' === $result['status'] ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay could not confirm a FluentCart transfer leg. Recovery will replay the exact same per-leg idempotency key.',
						0,
						( $result['error'] ?? null ) instanceof \Throwable ? $result['error'] : null
					);
				}

				if ( ! in_array( $result['status'], array( 'succeeded', 'already_succeeded' ), true ) ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay received an invalid FluentCart transfer result and kept the per-leg attempt pending.'
					);
				}
				$transferId = trim( (string) ( $result['transfer_id'] ?? '' ) );
				if ( $transferId === '' || isset( $successfulTransferIds[ $transferId ] ) ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay received an empty or duplicate Stripe transfer id and refused to mark the FluentCart batch complete.'
					);
				}
				$plan['legs'][ $slot ]['state']       = 'succeeded';
				$plan['legs'][ $slot ]['transfer_id'] = $transferId;
				$this->persistTransferPlan( $orderAdapter, $plan );
				$successfulTransferIds[ $transferId ] = true;
			}

			$hasTransfers = ! empty( $successfulTransferIds );

			if ( $hasTransfers ) {
				try {
					$orderAdapter->markTransferProcessed();
					if ( ! $orderAdapter->isTransferProcessed() ) {
						throw new \RuntimeException( 'FluentCart did not persist the processed marker.' );
					}
				} catch ( \Throwable $completionError ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay created and logged one or more FluentCart transfers, but could not durably mark the order complete.',
						0,
						$completionError
					);
				}
			}

			$this->finishTransferAttempt( $orderAdapter );
			do_action( 'spp_after_process_transfers', $orderAdapter, 'fluentcart', $chargeId );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			if ( isset( $orderAdapter ) ) {
				if (
					$deferredQueueAttempted
					|| ! $this->queueDeferredMoneyOperation( $orderAdapter, 'transfer' )
				) {
					// No durable successor owns this incomplete money operation.
					// Let the source event fail so its own delivery mechanism can
					// retry without minting a new FluentCart idempotency attempt.
					throw $e;
				}
			}
		} catch ( \Throwable $e ) {
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			if ( isset( $orderAdapter ) ) {
				$orderAdapter->addOrderNote( 'Split Pay: Unexpected error — ' . $e->getMessage() );
			}
		} finally {
			// PT-fix-3.7.5 (security #6A): always release the GET_LOCK,
			// even on exception.
			try {
				if ( $orderLockAcquired ) {
					global $wpdb;
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
				}
			} finally {
				try {
					if ( $moneyLockEntered ) {
						$money_lock_leave = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_money_lock_leave';
						if ( function_exists( $money_lock_leave ) ) {
							$money_lock_leave( $lockName );
						}
					}
				} finally {
					if ( $platformStateLocked ) {
						$platform_lock_release();
					}
				}
			}
		}
	}

	/**
	 * 3.8.0 (FC-SUB): split each subscription RENEWAL charge, not just the
	 * initial order. FluentCart records a renewal as a brand-new child order
	 * (its own fct_orders row + fct_order_items + fct_order_transactions) and
	 * fires `fluent_cart/subscription_renewed` once the renewal payment
	 * succeeds. The initial cycle still flows through `order_paid_done`, so
	 * before this handler renewals were never split.
	 *
	 * The child order carries the product post_id, so FCOrderAdapter::getItems()
	 * resolves the SAME per-product split config with no extra settings, and the
	 * child order's own id makes the GET_LOCK + spp_transfer_processed meta
	 * idempotent per renewal (no collision with the first cycle). FluentCart
	 * itself dedupes on vendor_charge_id before recording and only dispatches
	 * once per child order, so this fires exactly once per renewal cycle.
	 *
	 * PayPal renewals fire the same hook — we skip them (Stripe transfers only).
	 *
	 * @param array $eventData ['subscription','order','main_order','customer'] —
	 *                         'order' is the renewal child order.
	 */
	public function handleSubscriptionRenewed( $eventData ): void {
		if ( ! is_array( $eventData ) ) {
			return;
		}

		$order = $eventData['order'] ?? null;

		if ( $order === null || empty( $order->id ) ) {
			return;
		}

		// The renewal event carries no transaction — look up the charge row
		// FluentCart just recorded against this child order.
		$transaction = $this->getRenewalChargeTransaction( (int) $order->id );

		if ( $transaction === null ) {
			return;
		}

		$paymentMethod = $transaction->payment_method ?? ( $order->payment_method ?? '' );

		if ( $paymentMethod !== 'stripe' ) {
			return;
		}

		$this->processTransferBatch( $order, $transaction );
	}

	/**
	 * Fetch the latest Stripe charge transaction FluentCart recorded for an
	 * order. Renewal handling and deferred replay both use this current row so
	 * FCStripeGateway::resolveChargeId() can expand its vendor_charge_id to the
	 * underlying ch_ used as the transfer's source_transaction.
	 */
	private function getRenewalChargeTransaction( int $orderId ): ?object {
		if ( $orderId <= 0 ) {
			return null;
		}

		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}fct_order_transactions WHERE order_id = %d AND vendor_charge_id IS NOT NULL AND vendor_charge_id <> '' ORDER BY id DESC LIMIT 1",
				$orderId
			)
		);

		return $row ?: null;
	}

	/** Rehydrate the current FluentCart order row for a deferred replay. */
	private function getOrderForDeferredReplay( int $orderId ): ?object {
		if ( $orderId <= 0 ) {
			return null;
		}

		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}fct_orders WHERE id = %d LIMIT 1",
				$orderId
			)
		);

		return $row ?: null;
	}

	/**
	 * Queue one bounded, secret-free replay and leave a durable warning when
	 * Action Scheduler/WP-Cron is unavailable or the retry budget is exhausted.
	 *
	 * @param array<string,mixed> $extra
	 */
	private function queueDeferredMoneyOperation( OrderAdapterInterface $adapter, string $kind, array $extra = [] ): bool {
		try {
			$queued = $this->scheduleDeferredMoneyOperation(
				array_merge(
					$extra,
					[
						'integration' => 'fluentcart',
						'kind'        => $kind,
						'order_id'    => $adapter->getOrderId(),
					]
				)
			);
		} catch ( \Throwable $schedulerError ) {
			$queued = false;
		}

		if ( ! $queued ) {
			$this->addOrderNoteBestEffort(
				$adapter,
				'Split Pay: automatic recovery could not be queued or its bounded retries were exhausted. The money operation remains incomplete; resolve the noted condition, then retry it manually.'
			);
		}

		return $queued;
	}

	/**
	 * Test seam around the shared durable scheduler.
	 *
	 * @param array<string,mixed> $payload
	 */
	protected function scheduleDeferredMoneyOperation( array $payload ): bool {
		return \SplitPay\Core\DeferredMoneyOperationScheduler::enqueue( $payload );
	}

	/**
	 * Internal dispatcher target for secret-free deferred FluentCart money
	 * operations. Provider state is re-read only when the queued action runs.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function retryDeferredMoneyOperation( array $payload ): void {
		$payload = \SplitPay\Core\DeferredMoneyOperationScheduler::normalizePayload( $payload );
		if ( null === $payload || 'fluentcart' !== $payload['integration'] ) {
			return;
		}

		$order = $this->getOrderForDeferredReplay( (int) $payload['order_id'] );
		if ( null === $order ) {
			throw new \RuntimeException( 'Split Pay could not rehydrate the FluentCart order for deferred recovery.' );
		}

		$transaction = $this->getRenewalChargeTransaction( (int) $payload['order_id'] );
		$adapter     = new FCOrderAdapter( $order, $transaction ?? new \stdClass() );

		$this->deferredReplayActive = true;
		try {
			switch ( $payload['kind'] ) {
				case 'transfer':
					if ( null === $transaction ) {
						$adapter->addOrderNote(
							'Split Pay: automatic recovery is waiting for the current Stripe transaction to become available.'
						);
						throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay could not rehydrate the FluentCart Stripe transaction for deferred recovery.' );
					}
					$this->processTransferBatch( $order, $transaction );
					return;

				case 'engine_refund':
					$this->retryDeferredEngineRefund( $adapter, $payload );
					return;

				default:
					throw new \RuntimeException( 'Unsupported FluentCart deferred money operation.' );
			}
		} finally {
			$this->deferredReplayActive = false;
		}
	}

	/**
	 * Persist one operator-visible note when bounded automatic recovery ends.
	 *
	 * This marker deduplicates the note only. It is not a money-completion marker
	 * and does not block a later manual recovery attempt.
	 *
	 * @param array<string,mixed> $payload Normalized secret-free payload.
	 */
	public function onDeferredMoneyOperationExhausted( array $payload ): void {
		$payload = \SplitPay\Core\DeferredMoneyOperationScheduler::normalizePayload( $payload );
		if ( null === $payload || 'fluentcart' !== $payload['integration'] ) {
			return;
		}

		$order = $this->getOrderForDeferredReplay( (int) $payload['order_id'] );
		if ( null === $order ) {
			return;
		}

		$adapter = new FCOrderAdapter( $order, new \stdClass() );
		$attentionMarker = '_spp_deferred_attention_' . substr(
			hash( 'sha256', (string) $payload['operation_id'] ),
			0,
			32
		);
		if ( ! empty( $adapter->getOrderMeta( $attentionMarker ) ) ) {
			return;
		}

		$adapter->addOrderNote(
			'Split Pay: automatic recovery could not be queued or its bounded retries were exhausted. The money operation remains incomplete; resolve the noted condition, then retry it manually.'
		);
		$adapter->setOrderMeta( $attentionMarker, '1' );
	}

	/**
	 * Replay a TransferEngine refund/dispute reversal. Only the engine's typed
	 * retryable outcome escapes to the shared scheduler; unrelated failures
	 * remain failed actions.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function retryDeferredEngineRefund( FCOrderAdapter $adapter, array $payload ): void {
		$completionMeta = is_array( $payload['completion_meta'] ?? null )
			? $payload['completion_meta']
			: [];
		$moneyCompletionMeta = array_values( array_filter( $completionMeta, [ $this, 'isMoneyCompletionMeta' ] ) );
		$completionStatus = empty( $moneyCompletionMeta )
			? 'absent'
			: \SplitPay\Core\TransferEngine::resolveLegacyMoneyCompletion(
				$adapter,
				'fluentcart',
				(string) $payload['operation_id'],
				$moneyCompletionMeta
			);
		if ( $completionStatus === 'legacy_completed' ) {
			$this->persistMoneyCompletionMarkers(
				$adapter,
				array_values( array_filter(
					$completionMeta,
					fn( $key ): bool => ! $this->isMoneyCompletionMeta( (string) $key )
				) )
			);
			return;
		}
		$cancellationStatus = \SplitPay\Core\TransferEngine::refundCancellationStatus(
			$adapter,
			'fluentcart',
			null,
			(string) $payload['operation_id']
		);
		if ( $cancellationStatus === 'resolved' ) {
			// A resolved cancellation proves that no reversal should run (for
			// example, a dispute closed as won). Persist only delivery/event
			// markers; writing a money marker here would falsely claim that a
			// provider reversal completed.
			$this->persistMoneyCompletionMarkers(
				$adapter,
				array_values( array_filter(
					$completionMeta,
					fn( $key ): bool => ! $this->isMoneyCompletionMeta( (string) $key )
				) )
			);
			return;
		}

		if ( '' !== trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) ) ) {
			$this->addOrderNoteBestEffort(
				$adapter,
				'Split Pay: the refund or dispute reversal is waiting for the in-flight transfer and its durable transfer-log record before automatic recovery can continue.'
			);
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay deferred FluentCart reversal is waiting for transfer completion and its durable log.'
			);
		}

		$secretKey = $this->getTransferSecretKey();
		if ( '' === $secretKey ) {
			$adapter->addOrderNote(
				'Split Pay: deferred reversal is waiting for the platform key to become available.'
			);
			throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay platform key is unavailable for deferred FluentCart reversal.' );
		}

		try {
			$stripeService = $this->makeStripeService( $secretKey );
			$engine        = $this->makeTransferEngine( $stripeService, new \SplitPay\Core\TransferLogger() );
			$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				(float) $payload['refund_total'],
				(float) $payload['order_total'],
				'fluentcart',
				null,
				null,
				(string) $payload['operation_id'],
				$legacyCompletionMarkerPresent
			);
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
			$this->addOrderNoteBestEffort(
				$adapter,
				'Split Pay: the deferred reversal remains incomplete. The shared recovery scheduler will retry it with the same operation identity.'
			);
			throw $exception;
		} catch ( \Throwable $exception ) {
			$adapter->addOrderNote(
				'Split Pay: deferred reversal failed unexpectedly. Review the error log and retry the reversal manually.'
			);
			throw $exception;
		}

		// These markers prove completed money handling, so they are written only
		// after processRefundForOperation() returns successfully.
		$this->persistMoneyCompletionMarkers( $adapter, $completionMeta );
	}

	/**
	 * Persist and read back markers that authorize a deferred money operation to
	 * stop. A provider-success replay must remain failed until every marker is
	 * durable; the stable operation identity then makes the next replay safe.
	 *
	 * @param array<int,string> $markers
	 */
	private function persistMoneyCompletionMarkers( FCOrderAdapter $adapter, array $markers ): void {
		try {
			foreach ( $markers as $marker ) {
				$marker = trim( (string) $marker );
				if ( '' === $marker ) {
					continue;
				}
				$value = $this->isMoneyCompletionMeta( $marker ) ? 'journal-v2' : '1';
				$adapter->setOrderMeta( $marker, $value );
				if ( $value !== (string) $adapter->getOrderMeta( $marker ) ) {
					throw new \RuntimeException( 'FluentCart did not persist a money-completion marker.' );
				}
			}
		} catch ( \Throwable $persistenceError ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay completed the FluentCart provider operation but could not durably record local completion.',
				0,
				$persistenceError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}
	}

	/** True only for operation-scoped markers that prove a refund/reversal. */
	private function isMoneyCompletionMeta( string $marker ): bool {
		return preg_match(
			'/^(?:spp_fc_refund_handled_|spp_dispute_reversed_)[a-f0-9]{32}$/D',
			$marker
		) === 1;
	}

	/**
	 * Throw only for an already-authorized durable replay. Initial FluentCart
	 * hooks retain their existing no-op behavior for missing pre-money state.
	 */
	private function throwIfDeferredReplay( string $message ): void {
		if ( $this->deferredReplayActive ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Every caller supplies a fixed internal recovery message; it is not rendered output.
		}
	}

	/**
	 * Persist or resume the batch generation. v3 is the first scheme with a
	 * durable per-leg request and outcome map. Raw/v2 pending markers are kept
	 * byte-for-byte and migrated into a signed reconciliation plan without
	 * reconstructing or replaying their unknown-age historical keys.
	 *
	 * @return array{attempt:string,legacy:bool,scheme:string,pending_marker:string}
	 */
	private function beginTransferAttempt( OrderAdapterInterface $adapter ): array {
		$pending = trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) );
		if ( 1 === preg_match( '/^v3:(a[1-9][0-9]*)$/', $pending, $matches ) ) {
			return array(
				'attempt'        => $matches[1],
				'legacy'         => false,
				'scheme'         => 'v3',
				'pending_marker' => $pending,
			);
		}
		if ( 1 === preg_match( '/^(a[1-9][0-9]*)$/', $pending, $matches ) ) {
			return array(
				'attempt'        => $matches[1],
				'legacy'         => true,
				'scheme'         => 'legacy_raw',
				'pending_marker' => $pending,
			);
		}
		if ( 1 === preg_match( '/^v2:(a[1-9][0-9]*)$/', $pending, $matches ) ) {
			return array(
				'attempt'        => $matches[1],
				'legacy'         => true,
				'scheme'         => 'legacy_v2',
				'pending_marker' => $pending,
			);
		}
		if ( $pending !== '' ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found an invalid pending FluentCart transfer identity and refused to replace it.'
			);
		}
		if ( '' !== trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found a FluentCart transfer plan without its pending batch identity and refused to mint a new attempt.'
			);
		}

		$current = trim( (string) $adapter->getOrderMeta( self::TRANSFER_ATTEMPT_COUNTER_META ) );
		if ( $current !== '' && 1 !== preg_match( '/^[0-9]+$/', $current ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found an invalid FluentCart transfer idempotency counter and refused to replace it.'
			);
		}
		$next    = (int) $current + 1;
		$attempt = 'a' . $next;
		if ( $next < 1 || 1 !== preg_match( '/^a[1-9][0-9]*$/', $attempt ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not establish a safe FluentCart transfer idempotency attempt.'
			);
		}

		$pending = 'v3:' . $attempt;
		try {
			$adapter->setOrderMeta( self::TRANSFER_ATTEMPT_COUNTER_META, (string) $next );
			if ( (string) $next !== trim( (string) $adapter->getOrderMeta( self::TRANSFER_ATTEMPT_COUNTER_META ) ) ) {
				throw new \RuntimeException( 'FluentCart did not persist the transfer idempotency counter.' );
			}
			$adapter->setOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META, $pending );
			$persisted = trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) );
			if ( ! hash_equals( $pending, $persisted ) ) {
				throw new \RuntimeException( 'FluentCart did not persist the pending transfer attempt.' );
			}
		} catch ( \Throwable $persistenceError ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not durably persist the FluentCart transfer idempotency attempt.',
				0,
				$persistenceError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		return array(
			'attempt'        => $attempt,
			'legacy'         => false,
			'scheme'         => 'v3',
			'pending_marker' => $pending,
		);
	}

	/**
	 * Retire the plan and batch identity only after every planned leg is both
	 * provider-successful and durably logged.
	 */
	private function finishTransferAttempt( OrderAdapterInterface $adapter ): void {
		try {
			$adapter->setOrderMeta( self::PENDING_TRANSFER_PLAN_META, '' );
			if ( '' !== trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) ) ) {
				throw new \RuntimeException( 'FluentCart did not clear the pending per-leg transfer plan.' );
			}
			$adapter->setOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META, '' );
			if ( '' !== trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) ) ) {
				throw new \RuntimeException( 'FluentCart did not clear the pending transfer attempt.' );
			}
		} catch ( \Throwable $persistenceError ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay completed the FluentCart transfer batch but could not retire its pending per-leg recovery state.',
				0,
				$persistenceError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}
	}

	/** Canonicalize a nested value before signing a money plan. */
	private function canonicalizeTransferPlanValue( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = $this->canonicalizeTransferPlanValue( $item );
		}
		if ( ! empty( $value ) && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/** @param array<string,mixed> $plan */
	private function transferPlanSignature( array $plan ): string {
		unset( $plan['signature'] );
		$canonical = $this->canonicalizeTransferPlanValue( $plan );
		$encoded   = function_exists( 'wp_json_encode' ) ? wp_json_encode( $canonical ) : json_encode( $canonical );
		if ( ! is_string( $encoded ) || $encoded === '' ) {
			throw new \RuntimeException( 'FluentCart transfer plan could not be encoded for signing.' );
		}
		return hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
	}

	/**
	 * Recover a previously signed plan's frozen charge before consulting the
	 * latest FluentCart transaction. This prevents a replacement transaction
	 * from displacing the charge an existing v3/legacy reconciliation plan owns.
	 *
	 * @return array{charge_id:string,original_charge_proven:bool}|null
	 */
	private function readVerifiedPendingPlanIdentity(
		OrderAdapterInterface $adapter,
		string $pendingMarker
	): ?array {
		$raw = trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) );
		if ( $raw === '' || $pendingMarker === '' ) {
			return null;
		}
		$plan = json_decode( $raw, true );
		if ( ! is_array( $plan ) ) {
			return null;
		}
		$signature = trim( (string) ( $plan['signature'] ?? '' ) );
		$chargeId  = trim( (string) ( $plan['charge_id'] ?? '' ) );
		if (
			$signature === ''
			|| $chargeId === ''
			|| (string) ( $plan['pending_marker'] ?? '' ) !== $pendingMarker
			|| (int) ( $plan['order_id'] ?? 0 ) !== $adapter->getOrderId()
		) {
			return null;
		}
		try {
			if ( ! hash_equals( $this->transferPlanSignature( $plan ), $signature ) ) {
				return null;
			}
		} catch ( \Throwable $signatureError ) {
			return null;
		}
		$isLegacy = in_array( (string) ( $plan['scheme'] ?? '' ), array( 'legacy_raw', 'legacy_v2' ), true );
		return array(
			'charge_id' => $chargeId,
			'original_charge_proven' => array_key_exists( 'original_charge_proven', $plan )
				? ! empty( $plan['original_charge_proven'] )
				: ! $isLegacy,
		);
	}

	/** Persist and read back the complete signed per-leg plan before continuing. */
	private function persistTransferPlan( OrderAdapterInterface $adapter, array &$plan ): void {
		try {
			$plan['signature'] = $this->transferPlanSignature( $plan );
			$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $plan ) : json_encode( $plan );
			if ( ! is_string( $encoded ) || $encoded === '' ) {
				throw new \RuntimeException( 'FluentCart transfer plan could not be encoded.' );
			}
			$adapter->setOrderMeta( self::PENDING_TRANSFER_PLAN_META, $encoded );
			$persisted = trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) );
			if ( ! hash_equals( $encoded, $persisted ) ) {
				throw new \RuntimeException( 'FluentCart did not persist the exact per-leg transfer plan.' );
			}
			$decoded = json_decode( $persisted, true );
			if ( ! is_array( $decoded ) ) {
				throw new \RuntimeException( 'FluentCart did not return a readable persisted per-leg transfer plan.' );
			}
			$persistedSignature = trim( (string) ( $decoded['signature'] ?? '' ) );
			if (
				$persistedSignature === ''
				|| ! hash_equals( $this->transferPlanSignature( $decoded ), $persistedSignature )
			) {
				throw new \RuntimeException( 'FluentCart did not return the signed per-leg transfer plan.' );
			}
			// Provider execution must consume the same decoded value that durable
			// recovery will read, never a pre-serialization object/value graph.
			$plan = $decoded;
		} catch ( \Throwable $persistenceError ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not durably persist the FluentCart per-leg transfer plan.',
				0,
				$persistenceError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}
	}

	/** @param array<string,mixed> $request */
	private function transferLegImmutableSignature( array $request ): string {
		unset( $request['account_id'], $request['metadata'] );
		return $this->transferLegRequestSignature( $request );
	}

	/** @param array<string,mixed> $request */
	private function transferLegRequestSignature( array $request ): string {
		$canonical = $this->canonicalizeTransferPlanValue( $request );
		$encoded   = function_exists( 'wp_json_encode' ) ? wp_json_encode( $canonical ) : json_encode( $canonical );
		if ( ! is_string( $encoded ) || $encoded === '' ) {
			throw new \RuntimeException( 'FluentCart transfer leg could not be encoded.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Create or reconcile the signed plan before any Stripe transfer call.
	 * Ordered slots, charge/mode/currency, and every economic field are frozen.
	 * Only a leg proven never successful may accept a corrected destination; an
	 * ambiguous or successful request keeps its exact persisted Stripe params.
	 *
	 * @param array<string,array<string,mixed>> $currentLegs
	 * @return array<string,mixed>
	 */
	private function loadOrCreateTransferPlan(
		OrderAdapterInterface $adapter,
		array $attempt,
		int $orderId,
		string $chargeId,
		string $stripeMode,
		string $settlementCurrency,
		array $currentLegs,
		bool $originalChargeProven
	): array {
		$attemptId    = (string) ( $attempt['attempt'] ?? '' );
		$scheme       = (string) ( $attempt['scheme'] ?? '' );
		$pendingMarker = (string) ( $attempt['pending_marker'] ?? '' );
		$isLegacy     = ! empty( $attempt['legacy'] );
		if (
			1 !== preg_match( '/^a[1-9][0-9]*$/', $attemptId )
			|| ! in_array( $scheme, array( 'v3', 'legacy_raw', 'legacy_v2' ), true )
			|| $pendingMarker === ''
			|| ! hash_equals(
				$pendingMarker,
				trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META ) )
			)
		) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not verify the pending FluentCart batch identity before planning provider work.'
			);
		}

		$raw = trim( (string) $adapter->getOrderMeta( self::PENDING_TRANSFER_PLAN_META ) );
		if ( $raw === '' ) {
			$legs = array();
			foreach ( $currentLegs as $slot => $current ) {
				if ( ! is_array( $current ) || ! is_array( $current['request'] ?? null ) ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay found an invalid FluentCart transfer leg before provider work.'
					);
				}
				// Raw/v2 markers have no durable attempt age. In particular, a v2
				// key was charge-bound, but the currently resolved FluentCart
				// transaction may be a later replacement charge. Never reconstruct
				// or replay that historical key from today's transaction.
				$idempotencyKey = $isLegacy
					? ''
					: $this->transferLegIdempotencyKey( $orderId, $attemptId, $slot, 1, $chargeId );
				$legs[ $slot ] = array(
					'state'           => $isLegacy ? 'reconciliation_required' : 'not_attempted',
					'generation'      => 1,
					'transfer_id'     => '',
					'idempotency_key' => $idempotencyKey,
					'first_attempted_at' => 0,
					'failure_kind'    => '',
					'manual_review_reason' => '',
					'request'         => $current['request'],
				);
			}
			$plan = array(
				'version'             => 3,
				'attempt'             => $attemptId,
				'scheme'              => $scheme,
				'pending_marker'      => $pendingMarker,
				'order_id'            => $orderId,
				'charge_id'           => $chargeId,
				'stripe_mode'         => $stripeMode,
				'settlement_currency' => strtolower( $settlementCurrency ),
				'original_charge_proven' => $originalChargeProven,
				'legacy_inventory_state' => $isLegacy ? 'pending' : '',
				'legacy_inventory_reason' => '',
				'legs'                => $legs,
			);
			$this->persistTransferPlan( $adapter, $plan );
			return $plan;
		}

		$plan = json_decode( $raw, true );
		if ( ! is_array( $plan ) || ! is_array( $plan['legs'] ?? null ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found an unreadable FluentCart per-leg transfer plan and refused provider work.'
			);
		}
		$signature = trim( (string) ( $plan['signature'] ?? '' ) );
		try {
			$expectedSignature = $this->transferPlanSignature( $plan );
		} catch ( \Throwable $signatureError ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not verify the FluentCart per-leg transfer plan.',
				0,
				$signatureError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Third argument is the previous Throwable, not rendered output.
			);
		}
		if ( $signature === '' || ! hash_equals( $expectedSignature, $signature ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found a modified FluentCart per-leg transfer plan and refused provider work.'
			);
		}
		if (
			(int) ( $plan['version'] ?? 0 ) !== 3
			|| (string) ( $plan['attempt'] ?? '' ) !== $attemptId
			|| (string) ( $plan['scheme'] ?? '' ) !== $scheme
			|| (string) ( $plan['pending_marker'] ?? '' ) !== $pendingMarker
			|| (int) ( $plan['order_id'] ?? 0 ) !== $orderId
			|| (string) ( $plan['charge_id'] ?? '' ) !== $chargeId
			|| (string) ( $plan['stripe_mode'] ?? '' ) !== $stripeMode
			|| strtolower( (string) ( $plan['settlement_currency'] ?? '' ) ) !== strtolower( $settlementCurrency )
			|| array_keys( $plan['legs'] ) !== array_keys( $currentLegs )
		) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay detected a changed or reordered FluentCart transfer plan and refused to misapply prior per-leg outcomes.'
			);
		}
		if ( ! array_key_exists( 'original_charge_proven', $plan ) ) {
			// Backward-compatible interpretation: an already-signed v3 plan
			// froze its charge before its first POST; legacy plans did not.
			$plan['original_charge_proven'] = ! $isLegacy;
		} elseif ( empty( $plan['original_charge_proven'] ) && $originalChargeProven ) {
			// A later recovery may obtain the independent unique-transaction proof
			// that was unavailable when this legacy reconciliation plan was frozen.
			$plan['original_charge_proven'] = true;
		}

		$mutableStates = array( 'not_attempted', 'unpaired', 'definitive_failed', 'reconciliation_required' );
		foreach ( $currentLegs as $slot => $current ) {
			$stored = $plan['legs'][ $slot ];
			if ( ! is_array( $stored ) || ! is_array( $current ) ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay found an invalid FluentCart transfer-plan leg and refused provider work.'
				);
			}
			$state  = (string) ( $stored['state'] ?? '' );
			$legacyMatchedSuccess = $isLegacy
				&& 'matched' === (string) ( $plan['legacy_inventory_state'] ?? '' )
				&& 'succeeded' === $state
				&& 0 === strpos( trim( (string) ( $stored['transfer_id'] ?? '' ) ), 'tr_' );
			if (
				! in_array( $state, array( 'not_attempted', 'unpaired', 'in_flight', 'definitive_failed', 'reconciliation_required', 'manual_review', 'legacy_review', 'succeeded' ), true )
				|| (int) ( $stored['generation'] ?? 0 ) < 1
				|| ( ! in_array( $state, array( 'reconciliation_required', 'manual_review', 'legacy_review' ), true )
					&& trim( (string) ( $stored['idempotency_key'] ?? '' ) ) === ''
					&& ! $legacyMatchedSuccess )
				|| ! is_array( $stored['request'] ?? null )
				|| ! is_array( $current['request'] ?? null )
				|| (string) ( $stored['request']['stored_account_id'] ?? '' )
					!== (string) ( $current['request']['stored_account_id'] ?? '' )
				|| ! hash_equals(
					$this->transferLegImmutableSignature( $stored['request'] ),
					$this->transferLegImmutableSignature( $current['request'] )
				)
			) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay detected changed FluentCart transfer economics and refused provider work.'
				);
			}
			if ( in_array( $state, array( 'manual_review', 'legacy_review' ), true ) ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay cannot safely infer the outcome of this older FluentCart leg; manual review is required.'
				);
			}
			if (
				$isLegacy
				&& ! hash_equals(
					$this->transferLegRequestSignature( $stored['request'] ),
					$this->transferLegRequestSignature( $current['request'] )
				)
			) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay detected configuration drift after freezing an older FluentCart pending request; manual review is required.'
				);
			}

			$identityChanged = (string) ( $stored['request']['account_id'] ?? '' )
				!== (string) ( $current['request']['account_id'] ?? '' );
			if ( $identityChanged && ! in_array( $state, $mutableStates, true ) ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay detected a destination change for an ambiguous or successful FluentCart leg and refused provider work.'
				);
			}
			if ( ! $isLegacy && in_array( $state, $mutableStates, true ) ) {
				// No successful/ambiguous money outcome exists for this leg. Freeze the
				// current corrected destination + final filtered metadata for its next key.
				$plan['legs'][ $slot ]['request'] = $current['request'];
			}
		}

		$this->persistTransferPlan( $adapter, $plan );
		return $plan;
	}

	/**
	 * Add a non-zero prepared leg without allowing two definitions to silently
	 * overwrite the same durable structural identity.
	 *
	 * @param array<string,array<string,mixed>> $legs
	 * @param array<string,mixed>               $leg
	 */
	private function addPreparedTransferLeg( array &$legs, array $leg ): void {
		if ( empty( $leg ) ) {
			return;
		}
		$slot = trim( (string) ( $leg['slot'] ?? '' ) );
		if ( $slot === '' || isset( $legs[ $slot ] ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay found duplicate or invalid FluentCart transfer-leg identities and refused provider work.'
			);
		}
		$legs[ $slot ] = $leg;
	}

	/**
	 * Freeze the exact Stripe POST parameters and local log fields for one leg.
	 *
	 * @return array{slot:string,legacy_key_prefix:string,request:array<string,mixed>}|array{}
	 */
	private function prepareTransferLeg(
		OrderAdapterInterface $orderAdapter,
		string $slot,
		float $amount,
		string $currency,
		string $chargeId,
		string $accountId,
		string $storedAccountId,
		string $description,
		int $orderId,
		string $stripeMode,
		bool $sendingMeta,
		array $customerInfo,
		int $transferType,
		float $enteredValue = 0,
		float $itemTotal = 0,
		float $taxAmount = 0,
		string $taxType = '',
		string $transferLevel = '',
		string $legacyKeyPrefix = ''
	): array {
		$stripeAmount = \SplitPay\Core\CurrencyHelper::toStripeAmount( $amount, $currency );
		if ( $this->settlementCurrency !== '' && $this->settlementCurrency !== $currency ) {
			$stripeAmount = (int) round( $stripeAmount * $this->settlementRatio );
			$currency     = $this->settlementCurrency;
			$amount       = \SplitPay\Core\CurrencyHelper::fromStripeAmount( $stripeAmount, $currency );
		}
		if ( $stripeAmount <= 0 ) {
			return array();
		}

		$metadata = array();
		if ( trim( $accountId ) !== '' ) {
			$metadata = array(
				'spp_integration' => 'fluentcart',
				'spp_order_id'    => $orderId,
			);
			if ( $sendingMeta ) {
				$metadata['Site Name']      = get_bloginfo( 'name' );
				$metadata['Site Url']       = get_bloginfo( 'url' );
				$metadata['Order Id']       = $orderId;
				$metadata['Customer Name']  = trim( ( $customerInfo['first_name'] ?? '' ) . ' ' . ( $customerInfo['last_name'] ?? '' ) );
				$metadata['Customer Email'] = $customerInfo['email'] ?? '';
			}
			$metadata = apply_filters( 'spp_transfer_metadata', $metadata, null, 'fluentcart' );
			if ( 'global' === $transferLevel ) {
				$metadata = apply_filters( 'spp_global_account_wise_meta_data', $metadata, $orderId, $accountId );
			} elseif ( 'product' === $transferLevel ) {
				$metadata = apply_filters( 'spp_product_wise_meta_data', $metadata, $orderId, $accountId );
			}
			if ( ! is_array( $metadata ) ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay transfer metadata filters returned an invalid FluentCart metadata value.'
				);
			}
			foreach ( $metadata as $metadataValue ) {
				if ( ! is_scalar( $metadataValue ) ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay transfer metadata must contain only scalar FluentCart values.'
					);
				}
			}
			// These two fields are part of aged-attempt reconciliation identity,
			// not optional presentation metadata. Reassert them after extension
			// filters so every new transfer remains authoritatively discoverable.
			$metadata['spp_integration'] = 'fluentcart';
			$metadata['spp_order_id']    = (string) $orderId;
		}

		$transferTaxValue = $taxAmount;
		return array(
			'slot'              => $slot,
			'legacy_key_prefix' => $legacyKeyPrefix,
			'request' => array(
				'amount'                 => $amount,
				'stripe_amount'          => $stripeAmount,
				'currency'               => strtolower( $currency ),
				'charge_id'              => $chargeId,
				'account_id'             => trim( $accountId ),
				'stored_account_id'      => trim( $storedAccountId ),
				'description'            => $description,
				'order_id'               => $orderId,
				'stripe_mode'            => $stripeMode,
				'transfer_type'          => $transferType,
				'entered_value'          => $enteredValue,
				'item_total'             => $itemTotal,
				'tax_amount'             => $taxAmount,
				'tax_type'               => $taxType,
				'transfer_level'         => $transferLevel,
				'transfer_tax_value'     => $transferTaxValue,
				'item_transfer_amount'   => $amount - $transferTaxValue,
				'charge_amount'          => $orderAdapter->getSubtotal(),
				'metadata'               => $metadata,
			),
		);
	}

	private function transferLegIdempotencyKey(
		int $orderId,
		string $attempt,
		string $slot,
		int $generation,
		string $chargeId
	): string {
		return 'spp_fc3_' . $orderId
			. '_' . $attempt
			. '_' . substr( hash( 'sha256', $slot ), 0, 24 )
			. '_r' . max( 1, $generation )
			. '_' . $chargeId;
	}

	/** Confirm a transfer id through the same log read used by refunds. */
	private function transferLogContains( $logger, int $orderId, string $transferId ): bool {
		$rows = $logger->getTransfersByOrderId( $orderId, 'fluentcart' );
		if ( ! is_array( $rows ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			if ( (string) ( $row['transfer_id'] ?? '' ) === $transferId ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stop an unknown-age raw/v2 migration in one signed, durable state.
	 *
	 * @param array<string,mixed> $plan
	 */
	private function stopLegacyTransferPlanForManualReview(
		OrderAdapterInterface $adapter,
		array &$plan,
		string $reason
	): void {
		$reason = trim( $reason );
		if ( $reason === '' ) {
			$reason = 'The historical FluentCart transfer inventory could not be matched uniquely.';
		}
		$plan['legacy_inventory_state']  = 'manual_review';
		$plan['legacy_inventory_reason'] = $reason;
		foreach ( array_keys( $plan['legs'] ?? array() ) as $slot ) {
			$plan['legs'][ $slot ]['state']                = 'manual_review';
			$plan['legs'][ $slot ]['manual_review_reason'] = $reason;
		}
		$this->persistTransferPlan( $adapter, $plan );
		$this->addOrderNoteBestEffort(
			$adapter,
			'Split Pay: the older pending transfer batch does not match one complete historical Stripe inventory. No new transfer was attempted; manual review is required.'
		);
		throw new \SplitPay\Core\DeferredMoneyOperationException(
			'Split Pay could not bijectively reconcile the older FluentCart transfer batch; durable manual review is required.'
		);
	}

	/**
	 * Normalize and independently cross-check sumTransfersForCharge().
	 *
	 * @param mixed $inventory
	 * @return array{total:int,count:int,multiplicity:array<string,array<int,int>>}|null
	 */
	private function normalizeLegacyProviderInventory( $inventory ): ?array {
		if (
			! is_array( $inventory )
			|| ! isset( $inventory['total'] )
			|| ! is_numeric( $inventory['total'] )
			|| (float) $inventory['total'] !== (float) (int) $inventory['total']
			|| (int) $inventory['total'] < 0
			|| ! is_array( $inventory['byDest'] ?? null )
			|| ! is_array( $inventory['byDestAmounts'] ?? null )
		) {
			return null;
		}

		$normalized    = array();
		$computedByDest = array();
		$computedTotal = 0;
		$transferCount = 0;
		foreach ( $inventory['byDestAmounts'] as $destination => $amountCounts ) {
			$destination = trim( (string) $destination );
			if ( $destination === '' || ! is_array( $amountCounts ) || empty( $amountCounts ) ) {
				return null;
			}
			foreach ( $amountCounts as $amount => $count ) {
				if (
					! is_numeric( $amount )
					|| ! is_numeric( $count )
					|| (float) $amount !== (float) (int) $amount
					|| (float) $count !== (float) (int) $count
					|| (int) $amount < 1
					|| (int) $count < 1
				) {
					return null;
				}
				$minor = (int) $amount;
				$qty   = (int) $count;
				$normalized[ $destination ][ $minor ] = ( $normalized[ $destination ][ $minor ] ?? 0 ) + $qty;
				$computedByDest[ $destination ] = ( $computedByDest[ $destination ] ?? 0 ) + ( $minor * $qty );
				$computedTotal += $minor * $qty;
				$transferCount += $qty;
			}
		}

		$declaredByDest = array();
		foreach ( $inventory['byDest'] as $destination => $amount ) {
			$destination = trim( (string) $destination );
			if (
				$destination === ''
				|| ! is_numeric( $amount )
				|| (float) $amount !== (float) (int) $amount
				|| (int) $amount < 1
			) {
				return null;
			}
			$declaredByDest[ $destination ] = (int) $amount;
		}

		ksort( $normalized, SORT_STRING );
		foreach ( $normalized as &$amountCounts ) {
			ksort( $amountCounts, SORT_NUMERIC );
		}
		unset( $amountCounts );
		ksort( $computedByDest, SORT_STRING );
		ksort( $declaredByDest, SORT_STRING );
		if (
			$computedTotal !== (int) $inventory['total']
			|| $computedByDest !== $declaredByDest
			|| ( 0 === $computedTotal && ( ! empty( $normalized ) || ! empty( $declaredByDest ) ) )
		) {
			return null;
		}

		return array(
			'total'        => $computedTotal,
			'count'        => $transferCount,
			'multiplicity' => $normalized,
		);
	}

	/**
	 * Provider destination/amount multiset represented by the frozen current plan.
	 *
	 * @param array<string,mixed> $plan
	 * @return array<string,array<int,int>>|null
	 */
	private function legacyPlanMultiplicity( array $plan ): ?array {
		$multiplicity = array();
		foreach ( $plan['legs'] ?? array() as $leg ) {
			$request     = is_array( $leg ) && is_array( $leg['request'] ?? null ) ? $leg['request'] : null;
			$destination = is_array( $request ) ? trim( (string) ( $request['account_id'] ?? '' ) ) : '';
			$amount      = is_array( $request ) ? (int) ( $request['stripe_amount'] ?? 0 ) : 0;
			if ( $destination === '' || $amount < 1 ) {
				return null;
			}
			$multiplicity[ $destination ][ $amount ] = ( $multiplicity[ $destination ][ $amount ] ?? 0 ) + 1;
		}
		ksort( $multiplicity, SORT_STRING );
		foreach ( $multiplicity as &$amountCounts ) {
			ksort( $amountCounts, SORT_NUMERIC );
		}
		unset( $amountCounts );
		return $multiplicity;
	}

	/** One local row must represent the exact frozen leg it is repairing. */
	private function legacyLocalRowMatchesRequest( array $row, array $request ): bool {
		$currency = strtolower( trim( (string) ( $request['currency'] ?? '' ) ) );
		if ( $currency === '' || ! is_numeric( $row['transfer_amount'] ?? null ) ) {
			return false;
		}
		return trim( (string) ( $row['transfer_destination'] ?? '' ) )
				=== trim( (string) ( $request['account_id'] ?? '' ) )
			&& \SplitPay\Core\CurrencyHelper::toStripeAmount(
				(float) $row['transfer_amount'],
				$currency
			) === (int) ( $request['stripe_amount'] ?? 0 )
			&& (string) ( $row['stripe_mode'] ?? '' ) === (string) ( $request['stripe_mode'] ?? '' )
			&& (int) ( $row['transfer_type'] ?? 0 ) === (int) ( $request['transfer_type'] ?? 0 )
			&& trim( (string) ( $row['charge_id'] ?? '' ) )
				=== trim( (string) ( $request['charge_id'] ?? '' ) );
	}

	/**
	 * Raw/v2 markers have no frozen historical request. Before any fresh v3 POST,
	 * prove the entire source-charge inventory was empty. If it was not empty,
	 * every provider transfer and every durable local row must map one-to-one to
	 * the frozen current plan and complete it without another provider write.
	 *
	 * @param array<string,mixed> $plan
	 */
	private function preflightLegacyTransferPlan(
		$stripeService,
		$logger,
		OrderAdapterInterface $adapter,
		array &$plan,
		int $orderId
	): void {
		$state = (string) ( $plan['legacy_inventory_state'] ?? 'pending' );
		if ( in_array( $state, array( 'empty_proven', 'matched' ), true ) ) {
			return;
		}
		if ( 'manual_review' === $state ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay cannot continue this older FluentCart transfer batch without manual review.'
			);
		}
		if ( 'pending' !== $state && '' !== $state ) {
			$this->stopLegacyTransferPlanForManualReview(
				$adapter,
				$plan,
				'The signed legacy inventory state is invalid.'
			);
		}

		$chargeId = trim( (string) ( $plan['charge_id'] ?? '' ) );
		$inventory = $this->normalizeLegacyProviderInventory(
			$chargeId !== '' ? $stripeService->sumTransfersForCharge( $chargeId ) : null
		);
		if ( ! is_array( $inventory ) ) {
			$this->stopLegacyTransferPlanForManualReview(
				$adapter,
				$plan,
				'The complete historical source-charge transfer inventory is unavailable.'
			);
		}

		try {
			$localRows = $logger->getTransfersByOrderId( $orderId, 'fluentcart' );
		} catch ( \Throwable $localReadError ) {
			$localRows = null;
		}
		if ( ! is_array( $localRows ) ) {
			$this->stopLegacyTransferPlanForManualReview(
				$adapter,
				$plan,
				'The durable local FluentCart transfer inventory is unavailable.'
			);
		}

		$localById = array();
		foreach ( $localRows as $row ) {
			if ( ! is_array( $row ) ) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'The durable local FluentCart transfer inventory is malformed.'
				);
			}
			$transferId = trim( (string) ( $row['transfer_id'] ?? '' ) );
			if ( $transferId === '' || 0 !== strpos( $transferId, 'tr_' ) ) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'The durable local log contains an incomplete or invalid historical transfer id.'
				);
			}
			if ( isset( $localById[ $transferId ] ) ) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'The durable local log contains duplicate rows for one historical transfer id.'
				);
			}
			$localById[ $transferId ] = $row;
		}

		if ( 0 === $inventory['total'] ) {
			if ( ! empty( $localById ) ) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'The provider reports no source-charge transfer, but the durable local log records a historical success.'
				);
			}
			if ( empty( $plan['original_charge_proven'] ) ) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'The original source charge is not independently proven, so an empty current-charge inventory cannot authorize a new transfer.'
				);
			}
			$plan['legacy_inventory_state']  = 'empty_proven';
			$plan['legacy_inventory_reason'] = '';
			$this->persistTransferPlan( $adapter, $plan );
			return;
		}

		$expectedMultiplicity = $this->legacyPlanMultiplicity( $plan );
		if (
			! is_array( $expectedMultiplicity )
			|| $expectedMultiplicity !== $inventory['multiplicity']
		) {
			$this->stopLegacyTransferPlanForManualReview(
				$adapter,
				$plan,
				'The historical provider destination/amount multiset does not exactly match the frozen current plan.'
			);
		}

		$matched = array();
		$seenIds = array();
		foreach ( $plan['legs'] as $slot => $leg ) {
			$request = is_array( $leg['request'] ?? null ) ? $leg['request'] : array();
			$result  = $this->reconcileTransferLeg(
				$stripeService,
				$logger,
				$request,
				true,
				! empty( $plan['original_charge_proven'] )
			);
			$transferId = trim( (string) ( $result['transfer_id'] ?? '' ) );
			if (
				'succeeded' !== (string) ( $result['status'] ?? '' )
				|| $transferId === ''
				|| isset( $seenIds[ $transferId ] )
			) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'Every historical provider transfer could not be mapped to one unique frozen leg.'
				);
			}
			$seenIds[ $transferId ] = true;
			$matched[ $transferId ] = array(
				'slot'    => (string) $slot,
				'request' => $request,
			);
		}

		if ( count( $matched ) !== $inventory['count'] ) {
			$this->stopLegacyTransferPlanForManualReview(
				$adapter,
				$plan,
				'The historical provider transfer count does not match the frozen leg count.'
			);
		}
		foreach ( $localById as $transferId => $row ) {
			if (
				! isset( $matched[ $transferId ] )
				|| ! $this->legacyLocalRowMatchesRequest( $row, $matched[ $transferId ]['request'] )
			) {
				$this->stopLegacyTransferPlanForManualReview(
					$adapter,
					$plan,
					'A durable local transfer row does not map to the same unique frozen provider leg.'
				);
			}
		}

		foreach ( $matched as $transferId => $match ) {
			$this->ensureTransferLogged( $logger, $adapter, $match['request'], $transferId );
			$slot = $match['slot'];
			$plan['legs'][ $slot ]['state']                = 'succeeded';
			$plan['legs'][ $slot ]['transfer_id']          = $transferId;
			$plan['legs'][ $slot ]['manual_review_reason'] = '';
		}
		$plan['legacy_inventory_state']  = 'matched';
		$plan['legacy_inventory_reason'] = '';
		$this->persistTransferPlan( $adapter, $plan );
	}

	/** A same-key replay is safe only while the signed first-attempt age is <23h. */
	private function transferLegRequiresReconciliation( array $leg, bool $isLegacy ): bool {
		if ( $isLegacy ) {
			return true;
		}
		$state = (string) ( $leg['state'] ?? '' );
		if ( 'reconciliation_required' === $state ) {
			return true;
		}
		if (
			'definitive_failed' === $state
			&& (string) ( $leg['failure_kind'] ?? '' ) !== 'definitive_non_conflict'
		) {
			// Older plans did not distinguish an idempotency conflict from a
			// genuine non-conflict rejection. Do not mint a fresh key from that
			// unproven historical state.
			return true;
		}
		if ( 'in_flight' !== $state ) {
			return false;
		}

		$first = (int) ( $leg['first_attempted_at'] ?? 0 );
		$now   = $this->transferRecoveryNow();
		return $first < 1
			|| $now < $first
			|| ( $now - $first ) >= self::SAME_KEY_REPLAY_HORIZON_SECONDS;
	}

	/**
	 * Reconcile one aged/unknown-age leg without a provider write.
	 *
	 * @return array{status:string,transfer_id?:string,reason?:string}
	 */
	private function reconcileTransferLeg(
		$stripeService,
		$logger,
		array $request,
		bool $isLegacy,
		bool $originalChargeProven
	): array {
		$local = $this->findExactLocalTransfer( $logger, $request, $isLegacy );
		if ( 'succeeded' === $local['status'] ) {
			return $local;
		}
		if ( 'local_candidate' === $local['status'] ) {
			try {
				$proved = $stripeService->proveExactFluentCartTransferFromLog(
					(string) ( $local['transfer_id'] ?? '' ),
					(string) ( $local['charge_id'] ?? '' ),
					(string) ( $request['account_id'] ?? '' ),
					(float) ( $local['logged_amount'] ?? 0 ),
					(int) ( $request['stripe_amount'] ?? 0 ),
					(string) ( $request['currency'] ?? '' ),
					(int) ( $request['order_id'] ?? 0 )
				);
			} catch ( \Throwable $proofError ) {
				$proved = null;
			}
			if ( true === $proved ) {
				return array(
					'status'      => 'succeeded',
					'transfer_id' => (string) $local['transfer_id'],
				);
			}
			return array(
				'status' => 'manual_review',
				'reason' => false === $proved
					? 'The legacy local row did not match one unique authoritative provider transfer across charge, currency, economics, and order metadata.'
					: 'The legacy local-row provider verification was incomplete or unavailable.',
			);
		}
		if ( 'none' !== $local['status'] ) {
			return $local;
		}

		try {
			$providerIds = $stripeService->findExactFluentCartTransfers(
				(string) ( $request['charge_id'] ?? '' ),
				(string) ( $request['account_id'] ?? '' ),
				(int) ( $request['stripe_amount'] ?? 0 ),
				(string) ( $request['currency'] ?? '' ),
				(int) ( $request['order_id'] ?? 0 )
			);
		} catch ( \Throwable $inventoryError ) {
			$providerIds = null;
		}
		if ( ! is_array( $providerIds ) ) {
			return array(
				'status' => 'manual_review',
				'reason' => 'The authoritative provider inventory was incomplete or unavailable.',
			);
		}
		$providerIds = array_values( array_unique( array_filter( array_map( 'strval', $providerIds ) ) ) );
		if ( ! $originalChargeProven ) {
			return array(
				'status' => 'manual_review',
				'reason' => count( $providerIds ) === 1
					? 'One exact transfer exists on the current charge candidate, but older charge candidates cannot be excluded.'
					: 'The current charge candidate cannot establish the original legacy charge identity.',
			);
		}
		if ( count( $providerIds ) > 1 ) {
			return array(
				'status' => 'manual_review',
				'reason' => 'Authoritative provider inventory found multiple exact transfers.',
			);
		}
		if ( count( $providerIds ) === 1 ) {
			return array( 'status' => 'succeeded', 'transfer_id' => $providerIds[0] );
		}
		return array( 'status' => 'none' );
	}

	/**
	 * Recover one historical charge candidate from durable FluentCart transfer
	 * rows before rebuilding a legacy request. A row is evidence to reconcile,
	 * not proof of provider success or of the order's original charge identity.
	 */
	private function findUniqueLegacyLocalChargeCandidate( $logger, int $orderId ): ?string {
		try {
			$rows = $logger->getTransfersByOrderId( $orderId, 'fluentcart' );
		} catch ( \Throwable $readError ) {
			return null;
		}
		if ( ! is_array( $rows ) ) {
			return null;
		}

		$chargeIds = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || trim( (string) ( $row['transfer_id'] ?? '' ) ) === '' ) {
				continue;
			}
			$chargeId = trim( (string) ( $row['charge_id'] ?? '' ) );
			if ( $chargeId !== '' ) {
				$chargeIds[ $chargeId ] = true;
			}
		}

		return count( $chargeIds ) === 1 ? (string) array_key_first( $chargeIds ) : null;
	}

	/**
	 * Exact order-local proof. Legacy rows may independently establish the old
	 * charge id; v3 rows must match their already-signed charge.
	 *
	 * @return array{status:string,transfer_id?:string,reason?:string}
	 */
	private function findExactLocalTransfer( $logger, array $request, bool $isLegacy ): array {
		$orderId = (int) ( $request['order_id'] ?? 0 );
		try {
			$rows = $logger->getTransfersByOrderId( $orderId, 'fluentcart' );
		} catch ( \Throwable $readError ) {
			return array(
				'status' => 'manual_review',
				'reason' => 'The durable local transfer log could not be read.',
			);
		}
		if ( ! is_array( $rows ) ) {
			return array(
				'status' => 'manual_review',
				'reason' => 'The durable local transfer log returned an invalid inventory.',
			);
		}

		$expectedMinor = (int) ( $request['stripe_amount'] ?? 0 );
		$currency      = (string) ( $request['currency'] ?? '' );
		$destination   = trim( (string) ( $request['account_id'] ?? '' ) );
		$stripeMode    = (string) ( $request['stripe_mode'] ?? '' );
		$transferType  = (int) ( $request['transfer_type'] ?? 0 );
		$chargeId      = (string) ( $request['charge_id'] ?? '' );
		$matches       = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( trim( (string) ( $row['transfer_destination'] ?? '' ) ) !== $destination ) {
				continue;
			}
			if ( ! is_numeric( $row['transfer_amount'] ?? null ) ) {
				return array(
					'status' => 'manual_review',
					'reason' => 'A destination-matching local row has no reliable amount.',
				);
			}
			$rowMinor = \SplitPay\Core\CurrencyHelper::toStripeAmount(
				(float) $row['transfer_amount'],
				$currency
			);
			if ( $rowMinor !== $expectedMinor ) {
				continue;
			}
			if (
				(string) ( $row['stripe_mode'] ?? '' ) !== $stripeMode
				|| (int) ( $row['transfer_type'] ?? 0 ) !== $transferType
			) {
				return array(
					'status' => 'manual_review',
					'reason' => 'A local transfer matches the economics but not every frozen identity field.',
				);
			}
			$rowCharge   = trim( (string) ( $row['charge_id'] ?? '' ) );
			$transferId = trim( (string) ( $row['transfer_id'] ?? '' ) );
			if ( $rowCharge === '' || $transferId === '' ) {
				return array(
					'status' => 'manual_review',
					'reason' => 'An exact local transfer row lacks its durable charge or transfer id.',
				);
			}
			if ( ! $isLegacy && ! hash_equals( $chargeId, $rowCharge ) ) {
				continue;
			}
			$evidence = array(
				'charge_id'    => $rowCharge,
				'logged_amount' => (float) $row['transfer_amount'],
			);
			if ( isset( $matches[ $transferId ] ) && $matches[ $transferId ] !== $evidence ) {
				return array(
					'status' => 'manual_review',
					'reason' => 'Duplicate local rows disagree about the same transfer id.',
				);
			}
			$matches[ $transferId ] = $evidence;
		}

		$ids = array_keys( $matches );
		if ( count( $ids ) > 1 ) {
			return array(
				'status' => 'manual_review',
				'reason' => 'The durable local log contains multiple exact transfer ids.',
			);
		}
		if ( count( $ids ) !== 1 ) {
			return array( 'status' => 'none' );
		}
		if ( $isLegacy ) {
			return array(
				'status'        => 'local_candidate',
				'transfer_id'   => $ids[0],
				'charge_id'     => (string) $matches[ $ids[0] ]['charge_id'],
				'logged_amount' => (float) $matches[ $ids[0] ]['logged_amount'],
			);
		}
		return array( 'status' => 'succeeded', 'transfer_id' => $ids[0] );
	}

	/** Persist a terminal no-auto-retry state, including its signed reason. */
	private function markTransferLegManualReview(
		OrderAdapterInterface $adapter,
		array &$plan,
		string $slot,
		string $reason
	): void {
		$plan['legs'][ $slot ]['state']                = 'manual_review';
		$plan['legs'][ $slot ]['manual_review_reason'] = trim( $reason );
		$this->persistTransferPlan( $adapter, $plan );
		$this->addOrderNoteBestEffort(
			$adapter,
			'Split Pay: automatic transfer recovery stopped because the prior outcome is not uniquely provable. Manual review is required.'
		);
	}

	/** Write/read-back a provider-proven transfer without issuing another POST. */
	private function ensureTransferLogged(
		$logger,
		OrderAdapterInterface $orderAdapter,
		array $request,
		string $transferId
	): void {
		$orderId = (int) ( $request['order_id'] ?? 0 );
		if ( $this->transferLogContains( $logger, $orderId, $transferId ) ) {
			return;
		}
		$sppFcNow = current_time( 'mysql' );
		$amount   = (float) ( $request['amount'] ?? 0 );
		$logged   = $logger->logTransfer( array(
			'integration_source'     => 'fluentcart',
			'source_order_id'        => (string) $orderId,
			'wc_order_id'            => $orderId,
			'charge_id'              => (string) ( $request['charge_id'] ?? '' ),
			'charge_date'            => $sppFcNow,
			'date_created'           => $sppFcNow,
			'date_modified'          => $sppFcNow,
			'charge_description'     => (string) ( $request['description'] ?? '' ),
			'transfer_id'            => $transferId,
			'transfer_destination'   => (string) ( $request['account_id'] ?? '' ),
			'transfer_amount'        => $amount,
			'charge_amount'          => (float) ( $request['charge_amount'] ?? 0 ),
			'stripe_mode'            => (string) ( $request['stripe_mode'] ?? '' ),
			'transfer_type'          => (int) ( $request['transfer_type'] ?? 0 ),
			'transfer_entered_value' => (float) ( $request['entered_value'] ?? 0 ) > 0
				? (float) $request['entered_value']
				: $amount,
			'item_total'             => (float) ( $request['item_total'] ?? 0 ) > 0
				? (float) $request['item_total']
				: (float) ( $request['charge_amount'] ?? 0 ),
			'item_transfer_amount'   => (float) ( $request['item_transfer_amount'] ?? 0 ),
			'item_tax_total'         => (float) ( $request['tax_amount'] ?? 0 ),
			'tax_transfer_type'      => (string) ( $request['tax_type'] ?? '' ),
			'transfer_tax_value'     => (float) ( $request['transfer_tax_value'] ?? 0 ),
		) );
		if ( ! $logged || ! $this->transferLogContains( $logger, $orderId, $transferId ) ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay proved the provider transfer but could not durably restore its local transfer log.'
			);
		}
		$this->addOrderNoteBestEffort(
			$orderAdapter,
			sprintf( 'Split Pay: Reconciled existing Stripe transfer %s without another provider write.', $transferId )
		);
	}

	/** Never let an unavailable activity log suppress a typed money retry. */
	private function addOrderNoteBestEffort( OrderAdapterInterface $adapter, string $note ): void {
		try {
			$adapter->addOrderNote( $note );
		} catch ( \Throwable $noteError ) {
			// The typed money outcome remains authoritative.
		}
	}

	/** Stripe idempotency conflicts are outcome-ambiguous, never fresh-key failures. */
	private function transferFailureIsIdempotencyConflict( \Throwable $error ): bool {
		$stripeCode = '';
		if ( method_exists( $error, 'getStripeCode' ) ) {
			try {
				$stripeCode = strtolower( trim( (string) $error->getStripeCode() ) );
			} catch ( \Throwable $codeError ) {
				$stripeCode = '';
			}
		}
		if ( $stripeCode === '' && method_exists( $error, 'getError' ) ) {
			try {
				$stripeError = $error->getError();
				$stripeCode  = is_object( $stripeError ) && isset( $stripeError->code )
					? strtolower( trim( (string) $stripeError->code ) )
					: '';
			} catch ( \Throwable $codeError ) {
				$stripeCode = '';
			}
		}
		if ( $stripeCode === 'idempotency_error' ) {
			return true;
		}
		if ( $stripeCode === 'idempotency_key_in_use' ) {
			return false;
		}
		// Stripe's API error `type` is not its optional `code`. The bundled SDK
		// maps type=idempotency_error to IdempotencyException while leaving
		// getStripeCode() null when the response has no separate code field.
		// Recognise the real SDK exception shape after excluding the distinct
		// idempotency_key_in_use outcome above.
		if ( is_a( $error, '\\Stripe\\Exception\\IdempotencyException' ) ) {
			return true;
		}
		if ( method_exists( $error, 'getJsonBody' ) ) {
			try {
				$jsonBody = $error->getJsonBody();
				$errorType = is_array( $jsonBody )
					? strtolower( trim( (string) ( $jsonBody['error']['type'] ?? '' ) ) )
					: '';
				if ( $errorType === 'idempotency_error' ) {
					return true;
				}
			} catch ( \Throwable $typeError ) {
				// Fall through to the status/message checks for unusual SDK shapes.
			}
		}
		if ( method_exists( $error, 'getHttpStatus' ) ) {
			try {
				if ( 409 === (int) $error->getHttpStatus() ) {
					return false;
				}
			} catch ( \Throwable $statusError ) {
				// Fall through to the parameter-mismatch message check.
			}
		}

		$message = strtolower( $error->getMessage() );
		return strpos( $message, 'idempotenc' ) !== false
			&& (
				strpos( $message, 'conflict' ) !== false
				|| strpos( $message, 'different parameter' ) !== false
			);
	}

	/**
	 * Decide whether a failed createTransfer() call must retain and replay its
	 * exact pending idempotency identity.
	 *
	 * Transport/5xx failures can occur after Stripe accepted the request, while
	 * 409/429 responses and other transient failures require a retry. Structured
	 * non-retryable 4xx rejections are definitive outcomes for this provider call;
	 * executeTransfer() returns them to the batch, which deliberately keeps the
	 * pending generation until every leg is durably resolved. Unknown failures
	 * fail toward same-key recovery rather than risking a lost transfer after an
	 * outcome-ambiguous provider call.
	 */
	private function transferFailureRequiresSameKeyReplay( \Throwable $error ): bool {
		if ( is_a( $error, '\Stripe\Exception\ApiConnectionException' ) ) {
			return true;
		}

		$stripeCode = '';
		if ( method_exists( $error, 'getStripeCode' ) ) {
			try {
				$stripeCode = strtolower( (string) $error->getStripeCode() );
			} catch ( \Throwable $codeError ) {
				$stripeCode = '';
			}
		}
		if ( '' === $stripeCode && method_exists( $error, 'getError' ) ) {
			try {
				$stripeError = $error->getError();
				$stripeCode  = is_object( $stripeError ) && isset( $stripeError->code )
					? strtolower( (string) $stripeError->code )
					: '';
			} catch ( \Throwable $codeError ) {
				$stripeCode = '';
			}
		}
		if ( in_array( $stripeCode, [ 'api_connection_error', 'idempotency_key_in_use', 'lock_timeout', 'rate_limit' ], true ) ) {
			return true;
		}

		$httpStatus = 0;
		if ( method_exists( $error, 'getHttpStatus' ) ) {
			try {
				$httpStatus = (int) $error->getHttpStatus();
			} catch ( \Throwable $statusError ) {
				$httpStatus = 0;
			}
		}

		if ( in_array( $httpStatus, [ 408, 409, 425, 429 ], true ) || ( $httpStatus >= 500 && $httpStatus <= 599 ) ) {
			return true;
		}
		if ( $httpStatus >= 400 && $httpStatus <= 499 ) {
			return false;
		}

		$message = strtolower( $error->getMessage() );
		foreach (
			[
				'connection reset',
				'connection timed out',
				'network error',
				'timeout after request',
				'response was lost',
				'internal server error',
				'service unavailable',
				'temporarily unavailable',
				'rate limit',
				'try again',
			] as $needle
		) {
			if ( strpos( $message, $needle ) !== false ) {
				return true;
			}
		}

		// Stripe's source-headroom and explicit currency errors are permanent
		// provider rejections even when an SDK double omits its HTTP status.
		if ( strpos( $message, 'must not exceed the source amount' ) !== false ) {
			return false;
		}
		if (
			( strpos( $message, 'currency' ) !== false || strpos( $message, 'currencies' ) !== false )
			&& ( strpos( $message, 'source_transaction' ) !== false || strpos( $message, 'source transaction' ) !== false )
			&& strpos( $message, 'transfer' ) !== false
			&& preg_match( '/currenc(?:y|ies).*(?:must (?:be the same|match)|do(?:es)? not match|cannot be|mismatch)/i', $message )
		) {
			return false;
		}

		return true;
	}

	/**
	 * Execute one already-frozen Stripe request. Ambiguous provider outcomes
	 * return separately from definitive rejections so the caller can either keep
	 * the exact key or advance only this leg's generation.
	 *
	 * @param array<string,mixed> $request
	 * @return array{status:string,transfer_id?:string,error?:\Throwable}
	 */
	private function executeTransfer(
		$stripeService, $logger, OrderAdapterInterface $orderAdapter,
		array $request,
		string $idempotencyKey
	): array {
		$stripeAmount    = (int) ( $request['stripe_amount'] ?? 0 );
		$currency        = (string) ( $request['currency'] ?? '' );
		$chargeId        = (string) ( $request['charge_id'] ?? '' );
		$accountId       = trim( (string) ( $request['account_id'] ?? '' ) );
		$description     = (string) ( $request['description'] ?? '' );
		$orderId         = (int) ( $request['order_id'] ?? 0 );
		$stripeMode      = (string) ( $request['stripe_mode'] ?? '' );
		$metadata        = is_array( $request['metadata'] ?? null ) ? $request['metadata'] : array();
		$amount          = (float) ( $request['amount'] ?? 0 );
		$transferType    = (int) ( $request['transfer_type'] ?? 0 );
		$enteredValue    = (float) ( $request['entered_value'] ?? 0 );
		$itemTotal       = (float) ( $request['item_total'] ?? 0 );
		$taxAmount       = (float) ( $request['tax_amount'] ?? 0 );
		$taxType         = (string) ( $request['tax_type'] ?? '' );
		$transferTaxValue = (float) ( $request['transfer_tax_value'] ?? 0 );
		$itemTransferAmt = (float) ( $request['item_transfer_amount'] ?? 0 );
		$chargeAmount    = (float) ( $request['charge_amount'] ?? 0 );
		if (
			$stripeAmount <= 0
			|| $currency === ''
			|| $chargeId === ''
			|| $accountId === ''
			|| $orderId <= 0
			|| trim( $idempotencyKey ) === ''
		) {
			return array( 'status' => 'invalid' );
		}

		try {
			$transfer = $stripeService->createTransfer(
				$stripeAmount, $currency, $chargeId, $accountId,
				$description, $metadata, $idempotencyKey
			);
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[Split Pay FC] Transfer failed for ' . $accountId . ': ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			if ( $this->transferFailureIsIdempotencyConflict( $e ) ) {
				$this->addOrderNoteBestEffort(
					$orderAdapter,
					sprintf(
						'Split Pay: Stripe reported an idempotency conflict for %s. Automatic provider writes have stopped pending manual review.',
						$accountId
					)
				);
				return array( 'status' => 'manual_review', 'error' => $e );
			}
			if ( $this->transferFailureRequiresSameKeyReplay( $e ) ) {
				$this->addOrderNoteBestEffort(
					$orderAdapter,
					sprintf(
						'Split Pay: Stripe could not complete or confirm the transfer to %s. Automatic recovery will replay the same idempotency identity.',
						$accountId
					)
				);
				return array( 'status' => 'ambiguous', 'error' => $e );
			}

			$this->addOrderNoteBestEffort(
				$orderAdapter,
				sprintf( 'Split Pay: Transfer failed for %s — %s', $accountId, $e->getMessage() )
			);
			return array( 'status' => 'definitive_failed', 'error' => $e );
		}

		$transferId    = (string) ( $transfer->id ?? '' );
		if (
			$transferId === ''
			&& ! empty( $transfer->{\SplitPay\Core\StripeService::IDEMPOTENT_REPLAY_FLAG} )
		) {
			return array( 'status' => 'ambiguous' );
		}
		$alreadyLogged = false;
		try {
			if ( '' === $transferId ) {
				throw new \RuntimeException( 'Stripe returned a successful transfer without an id.' );
			}

			$logConfirmed  = $this->transferLogContains( $logger, $orderId, $transferId );
			$alreadyLogged = $logConfirmed;
			$logError      = null;
			if ( ! $logConfirmed ) {
				// date_created/date_modified must be explicit: the table default is
				// the zero date and the Transfers tab sorts on date_created.
				$spp_fc_now = current_time( 'mysql' );
				try {
					$logger->logTransfer( [
						'integration_source'    => 'fluentcart',
						'source_order_id'       => (string) $orderId,
						'wc_order_id'           => $orderId,
						'charge_id'             => $chargeId,
						'charge_date'           => $spp_fc_now,
						'date_created'          => $spp_fc_now,
						'date_modified'         => $spp_fc_now,
						'charge_description'    => $description,
						'transfer_id'           => $transferId,
						'transfer_destination'  => $accountId,
						'transfer_amount'       => $amount,
						'charge_amount'         => $chargeAmount,
						'stripe_mode'           => $stripeMode,
						'transfer_type'         => $transferType,
						'transfer_entered_value' => $enteredValue > 0 ? $enteredValue : $amount,
						'item_total'            => $itemTotal > 0 ? $itemTotal : $chargeAmount,
						'item_transfer_amount'  => $itemTransferAmt,
						'item_tax_total'        => $taxAmount,
						'tax_transfer_type'     => $taxType,
						'transfer_tax_value'    => $transferTaxValue,
					] );
				} catch ( \Throwable $writeError ) {
					$logError = $writeError;
				}

				try {
					$logConfirmed = $this->transferLogContains( $logger, $orderId, $transferId );
				} catch ( \Throwable $readError ) {
					$logError = $logError ?? $readError;
				}
			}

			if ( ! $logConfirmed ) {
				throw $logError ?? new \RuntimeException( 'The successful Stripe transfer was not readable from the Split Pay transfer log.' );
			}

			if ( ! $alreadyLogged ) {
				$orderAdapter->addOrderNote(
					sprintf(
						'Split Pay: Transferred %s %s to %s (Transfer: %s)',
						number_format( $amount, 2 ),
						strtoupper( $currency ),
						$accountId,
						$transferId
					)
				);
			}
		} catch ( \Throwable $completionError ) {
			try {
				$orderAdapter->addOrderNote(
					sprintf(
						'Split Pay: Stripe created transfer %s for %s, but local completion is incomplete. Automatic recovery will replay the same idempotency identity.',
						$transferId !== '' ? $transferId : '(unreadable id)',
						$accountId
					)
				);
			} catch ( \Throwable $noteError ) {
				// Preserve the money-recovery signal even if notes are unavailable.
			}
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay created a FluentCart transfer, but its durable local completion is incomplete.',
				0,
				$completionError // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		return array(
			'status'      => $alreadyLogged ? 'already_succeeded' : 'succeeded',
			'transfer_id' => $transferId,
		);
	}

	public function handleRefund( $data ): void {
		if ( ! is_array( $data ) ) {
			return;
		}

		$order = $data['order'] ?? null;

		// 3.8.1 (FC-REFUND): FluentCart's IPN dispatches this hook with ONLY
		// ['event' => $event, 'order' => $order] (IPN.php do_action) — it never
		// passes a 'transaction' key, so the old null-transaction gate made
		// this handler a permanent no-op: FC refunds NEVER reversed vendor
		// transfers in production. Gate on the order alone; the transaction is
		// only an opaque constructor arg to the adapter (never read back), so
		// fall back through the order's current_transaction to an empty object.
		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return;
		}

		$transaction = is_object( $data['transaction'] ?? null )
			? $data['transaction']
			: ( is_object( $order->current_transaction ?? null ) ? $order->current_transaction : new \stdClass() );

		try {
			$orderAdapter = new FCOrderAdapter( $order, $transaction );
			$logger       = new \SplitPay\Core\TransferLogger();
			$pendingTransferAttempt = trim(
				(string) $orderAdapter->getOrderMeta( self::PENDING_TRANSFER_ATTEMPT_META )
			);

			// 3.8.1 (FC-REFUND): route the reversal through TransferEngine::
			// processRefundForOperation() — the same hardened path the WooCommerce refund
			// flow uses (single-engine directive) — instead of the old bespoke
			// loop. processRefund keeps the tr_ guard (it skips any logged row
			// whose transfer_id is not a real tr_), scopes idempotency to this
			// Stripe refund/event, and brings per-transfer catch + debt-ledger
			// shortfall handling for free.
			$event  = $data['event'] ?? null;
			$charge = is_object( $event ) ? ( $event->data->object ?? null ) : null; // property access only — StripeObject __get, never array access.

			if ( ! is_object( $charge ) ) {
				$this->addOrderNoteBestEffort(
					$orderAdapter,
					'Split Pay: refund received but the Stripe charge could not be read from the webhook event — vendor transfers were NOT reversed. Reverse them manually from the Stripe dashboard if needed.'
				);
				if ( '' !== $pendingTransferAttempt ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay cannot derive the FluentCart refund while transfer completion remains pending.'
					);
				}
				return;
			}

			$embeddedRefunds = $charge->refunds->data ?? null;
			$newestRefundId  = (
				is_array( $embeddedRefunds )
				&& isset( $embeddedRefunds[0] )
				&& is_object( $embeddedRefunds[0] )
			)
				? (string) ( $embeddedRefunds[0]->id ?? '' )
				: '';
			$refundMarker = 'spp_fc_refund_handled_' . md5(
				(string) ( $event->id ?? '' )
				. '|'
				. (string) ( $charge->id ?? '' )
				. '|'
				. $newestRefundId
				. '|'
				. (string) ( $charge->amount_refunded ?? '' )
			);
			$refundOperationId = 'fc_refund:' . hash(
				'sha256',
				(string) ( $event->id ?? '' )
				. '|'
				. (string) ( $charge->id ?? '' )
				. '|'
				. $newestRefundId
				. '|'
				. (string) ( $charge->amount_refunded ?? '' )
			);
			$completionStatus = \SplitPay\Core\TransferEngine::resolveLegacyMoneyCompletion(
				$orderAdapter,
				'fluentcart',
				$refundOperationId,
				array( $refundMarker )
			);
			if ( $completionStatus === 'legacy_completed' ) {
				return;
			}
			$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';
			$secretKey = $this->getTransferSecretKey();

			$orderTotal = (float) ( $order->total_amount ?? 0 ) / 100.0; // FC stores normalized cents (zero-decimal ×100) — currency-safe incl. JPY.
			if ( $orderTotal <= 0 ) {
				if ( '' !== $pendingTransferAttempt ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay cannot derive the FluentCart refund total while transfer completion remains pending.'
					);
				}
				return;
			}

			$stripeService = null;

			// Always use the newest refund amount. A final partial can make the
			// charge's cumulative amount_refunded equal amount_captured, so that
			// equality does not prove this event itself is a full refund.
			$newest      = null;
			$refundsList = $embeddedRefunds;
			if ( is_array( $refundsList ) && isset( $refundsList[0] ) && is_object( $refundsList[0] ) && isset( $refundsList[0]->amount ) ) {
				$newest = (int) $refundsList[0]->amount;
			}
			if ( $newest === null || $newest <= 0 ) {
				if ( empty( $secretKey ) ) {
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: the platform key is unavailable and this refund event did not contain its exact amount. The vendor reversal remains incomplete and the webhook must be retried after the key is restored.'
					);
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay cannot determine the current FluentCart refund amount until the platform key is restored.'
					);
				}
				try {
					$stripeService = $this->makeStripeService( $secretKey );
					$newest        = $stripeService->latestRefundAmountForCharge( (string) ( $charge->id ?? '' ) );
				} catch ( \Throwable $lookupError ) {
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: Stripe could not be read to determine this refund amount. No reversal was guessed; the webhook remains retryable.'
					);
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay could not determine the current FluentCart refund amount from Stripe.',
						0,
						$lookupError
					);
				}
			}
			if ( $newest === null || $newest <= 0 ) {
				// Fail toward under-reversal rather than clawing back a guessed sum.
				$this->addOrderNoteBestEffort(
					$orderAdapter,
					'Split Pay: refund received but its amount could not be determined from Stripe. No vendor reversal was guessed; the webhook remains retryable.'
				);
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay could not determine a positive current FluentCart refund amount.'
				);
			}
			$refundTotal = \SplitPay\Core\CurrencyHelper::fromStripeAmount( $newest, $orderAdapter->getCurrency() );

			$refundReplay = [
				'refund_total'    => $refundTotal,
				'order_total'     => $orderTotal,
				'completion_meta' => [ $refundMarker ],
				'operation_id'    => $refundOperationId,
			];

			if ( '' !== $pendingTransferAttempt ) {
				$queued = $this->queueDeferredMoneyOperation(
					$orderAdapter,
					'engine_refund',
					$refundReplay
				);
				if ( $queued ) {
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: the refund arrived while transfer completion was still in progress. Its exact reversal was queued and will wait for the transfer log before running.'
					);
					return;
				}
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay could not queue the FluentCart refund while transfer completion remains pending.'
				);
			}

			if ( empty( $secretKey ) ) {
				$queued = $this->queueDeferredMoneyOperation(
					$orderAdapter,
					'engine_refund',
					$refundReplay
				);
				if ( $queued ) {
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: platform key unavailable; the refund reversal remains incomplete and was queued for idempotent automatic recovery.'
					);
					return;
				}
				throw new \SplitPay\Core\DeferredMoneyOperationException(
					'Split Pay platform key is unavailable and automatic FluentCart refund recovery could not be queued.'
				);
			}

			if ( null === $stripeService ) {
				$stripeService = $this->makeStripeService( $secretKey );
			}
			$engine = $this->makeTransferEngine( $stripeService, $logger );
			try {
				$engine->processRefundForOperationWithLegacyCompletion(
					$orderAdapter,
					$refundTotal,
					$orderTotal,
					'fluentcart',
					null,
					null,
					$refundOperationId,
					$legacyCompletionMarkerPresent
				);
				$this->persistMoneyCompletionMarkers( $orderAdapter, [ $refundMarker ] );
			} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
				$queued = $this->queueDeferredMoneyOperation(
					$orderAdapter,
					'engine_refund',
					$refundReplay
				);
				if ( $queued ) {
					$this->addOrderNoteBestEffort(
						$orderAdapter,
						'Split Pay: the refund reversal did not complete; it was queued for idempotent automatic recovery.'
					);
					return;
				}
				throw $exception;
			}
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			// A typed outcome reaches FluentCart only when no durable successor
			// owns the incomplete reversal. Provider redelivery is then the
			// remaining recovery path.
			throw $e;
		} catch ( \Throwable $e ) {
			// Never let a refund webhook fatal back into FluentCart's IPN.
			$queued = isset( $orderAdapter, $refundReplay ) && is_array( $refundReplay )
				? $this->queueDeferredMoneyOperation( $orderAdapter, 'engine_refund', $refundReplay )
				: false;
			if ( isset( $orderAdapter ) ) {
				$this->addOrderNoteBestEffort(
					$orderAdapter,
					$queued
						? 'Split Pay: an unexpected refund-reversal error occurred. The exact reversal was queued for idempotent automatic recovery.'
						: 'Split Pay: an unexpected refund-reversal error occurred and vendor transfers were NOT reversed. Retry after resolving the error or reverse them manually in Stripe.'
				);
			}
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[Split Pay FC] handleRefund failed: ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Internal construction and gateway seams keep the money-path regression
	 * suite offline while exercising handleOrderPaid() and the complete transfer
	 * batch rather than only its private provider boundary.
	 */
	protected function makeOrderAdapter( object $order, object $transaction ): OrderAdapterInterface {
		return new FCOrderAdapter( $order, $transaction );
	}

	protected function resolveTransferChargeId( object $transaction ): string {
		return $this->gateway->resolveChargeId( $transaction );
	}

	protected function getTransferSecretKey(): string {
		return $this->gateway->getTransferSecretKey();
	}

	protected function getTransferStripeMode(): string {
		return $this->gateway->isTestMode() ? 'test' : 'live';
	}

	/**
	 * Prove a legacy marker's original charge only when the order has one unique
	 * persisted FluentCart provider transaction identity. Multiple/replacement
	 * rows, unreadable rows, or an unresolvable identity deliberately return null.
	 */
	protected function resolveLegacyOriginalChargeIdentity( int $orderId ): ?string {
		global $wpdb;
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT vendor_charge_id FROM {$wpdb->prefix}fct_order_transactions WHERE order_id = %d AND vendor_charge_id IS NOT NULL AND vendor_charge_id <> '' ORDER BY id ASC",
					$orderId
				)
			);
		} catch ( \Throwable $readError ) {
			return null;
		}
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return null;
		}
		$providerIds = array();
		foreach ( $rows as $row ) {
			$value = is_object( $row ) ? ( $row->vendor_charge_id ?? '' ) : ( $row['vendor_charge_id'] ?? '' );
			$value = trim( (string) $value );
			if ( $value === '' ) {
				return null;
			}
			$providerIds[ $value ] = true;
		}
		if ( count( $providerIds ) !== 1 ) {
			return null;
		}

		$transaction = (object) array( 'vendor_charge_id' => array_key_first( $providerIds ) );
		$chargeId    = trim( $this->gateway->resolveChargeId( $transaction ) );
		return $chargeId !== '' ? $chargeId : null;
	}

	/** Test seam for deterministic signed replay-age coverage. */
	protected function transferRecoveryNow(): int {
		return time();
	}

	/**
	 * 3.8.1: seam factories so the refund/dispute unit tests can substitute a
	 * spying StripeService/TransferEngine without touching the network.
	 */
	protected function makeStripeService( string $secretKey ): \SplitPay\Core\StripeService {
		return new \SplitPay\Core\StripeService( $secretKey );
	}

	/** Internal construction seam for durable transfer-log verification. */
	protected function makeTransferLogger(): \SplitPay\Core\TransferLogger {
		return new \SplitPay\Core\TransferLogger();
	}

	/** Internal construction seam for global FluentCart routing rows. */
	protected function makeConnectedAccounts(): \SplitPay\Core\ConnectedAccounts {
		return new \SplitPay\Core\ConnectedAccounts();
	}

	protected function makeTransferEngine( \SplitPay\Core\StripeService $stripeService, \SplitPay\Core\TransferLogger $logger ): \SplitPay\Core\TransferEngine {
		return new \SplitPay\Core\TransferEngine( $stripeService, $logger, new \SplitPay\Core\ConnectedAccounts() );
	}

	/**
	 * 3.8.1 (FC-DISPUTE): unpack the FluentCart dispute-webhook payload into
	 * everything both dispute handlers need, or null when the payload is not
	 * actionable. Shared so created/closed stay semantically identical to the
	 * WooCommerce DisputeHandler's context derivation (event-scoped idemKey,
	 * DISPUTE-scoped reversal marker — one dispute emits several events that
	 * must not each reverse).
	 *
	 * @param mixed $data
	 * @return array<string,mixed>|null
	 */
	private function resolveDisputeContext( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}

		$order = $data['order'] ?? null;
		$event = $data['event'] ?? null;
		if ( ! is_object( $order ) || empty( $order->id ) || ! is_object( $event ) ) {
			return null;
		}

		$dispute = $event->data->object ?? null; // property access only — StripeObject __get, never array access.
		if ( ! is_object( $dispute ) ) {
			return null;
		}

		$chargeId = (string) ( $dispute->charge ?? '' );
		if ( '' === $chargeId ) {
			return null;
		}

		$transaction = is_object( $order->current_transaction ?? null ) ? $order->current_transaction : new \stdClass();
		$adapter     = new FCOrderAdapter( $order, $transaction );

		$disputeId    = (string) ( $dispute->id ?? '' );
		$disputeScope = md5( ( $disputeId !== '' ? $disputeId : $chargeId ) . '|' . $chargeId );
		$reversedMarker = 'spp_dispute_reversed_' . $disputeScope;
		if ( preg_match( '/^spp_dispute_reversed_[a-f0-9]{32}$/D', $reversedMarker ) !== 1 ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay could not derive the exact FluentCart dispute-reversal identity.' );
		}

		return [
			'adapter'        => $adapter,
			'dispute'        => $dispute,
			'chargeId'       => $chargeId,
			'status'         => strtolower( (string) ( $dispute->status ?? '' ) ),
			'reason'         => (string) ( $dispute->reason ?? 'unspecified' ),
			// Per-EVENT dedup (guards re-delivery of the same event) — same
			// shape as DisputeHandler.
			'idemKey'        => 'spp_dispute_handled_' . md5( ( $event->id ?? '' ) . '|' . $chargeId ),
			// Per-DISPUTE money-move marker (guards created + closed arriving
			// days apart, past Stripe's 24h idempotency-key window).
				'reversedMarker' => $reversedMarker,
				'terminalMarker' => 'spp_dispute_terminal_won_' . $disputeScope,
				'operationId'    => 'fc_dispute:' . hash( 'sha256', $reversedMarker ),
				'orderTotal'     => (float) ( $order->total_amount ?? 0 ) / 100.0, // FC normalized cents — currency-safe incl. JPY.
		];
	}

	/**
	 * Reverse this FC order's vendor transfers at the dispute ratio via the
	 * engine (single-engine directive; same processRefundForOperation path as handleRefund).
	 * No-ops via $reversedMarker when this dispute already reversed. Returns a
	 * short status string for the order note.
	 */
	private function reverseFcDisputedTransfers(
		FCOrderAdapter $adapter,
		object $dispute,
		string $eventMarker,
		string $reversedMarker,
		float $orderTotal
	): ?string {
		if ( trim( $reversedMarker ) === '' ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay requires a nonempty FluentCart dispute-reversal marker.' );
		}
		$disputeOperationId = 'fc_dispute:' . hash( 'sha256', $reversedMarker );
		$cancellationStatus = \SplitPay\Core\TransferEngine::refundCancellationStatus(
			$adapter,
			'fluentcart',
			null,
			$disputeOperationId
		);
		if ( $cancellationStatus === 'resolved' ) {
			return 'dispute already closed as won — skipped reversal';
		}

		$completionStatus = \SplitPay\Core\TransferEngine::resolveLegacyMoneyCompletion(
			$adapter,
			'fluentcart',
			$disputeOperationId,
			array( $reversedMarker )
		);
		if ( $completionStatus === 'legacy_completed' ) {
			return 'already reversed for this dispute — skipped duplicate reversal';
		}
		$logger    = new \SplitPay\Core\TransferLogger();
		$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';

		if ( $orderTotal <= 0 ) {
			return 'order total unavailable — vendor transfers NOT reversed; reverse manually';
		}

		$disputeCents = (int) ( $dispute->amount ?? 0 );
		$currency     = strtolower( (string) ( $dispute->currency ?? 'usd' ) );
		$disputeTotal = \SplitPay\Core\CurrencyHelper::fromStripeAmount( $disputeCents, $currency );
		if ( $disputeTotal <= 0 ) {
			return 'dispute amount unreadable — vendor transfers NOT reversed; reverse manually';
		}

		// One dispute emits multiple events. Scope provider idempotency to the
		// dispute marker, not the event marker, so created/closed can never
		// produce two reversals even if both defer before either writes meta.
		$secretKey          = $this->getTransferSecretKey();
		if ( empty( $secretKey ) ) {
			$queued = $this->queueDeferredMoneyOperation(
				$adapter,
				'engine_refund',
				[
					'refund_total'    => $disputeTotal,
					'order_total'     => $orderTotal,
					'completion_meta' => [ $eventMarker, $reversedMarker ],
					'operation_id'    => $disputeOperationId,
				]
			);
			if ( $queued ) {
				$this->addOrderNoteBestEffort(
					$adapter,
					'Split Pay: platform key unavailable; the dispute reversal remains incomplete and was queued for idempotent automatic recovery.'
				);
				return null;
			}
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay platform key is unavailable and automatic FluentCart dispute recovery could not be queued.'
			);
		}

		$stripeService = $this->makeStripeService( $secretKey );
		$engine        = $this->makeTransferEngine( $stripeService, $logger );
		try {
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				$disputeTotal,
				$orderTotal,
				'fluentcart',
				null,
				null,
				$disputeOperationId,
				$legacyCompletionMarkerPresent
			);
			// Marker AFTER the engine ran — a thrown reversal or failed readback
			// must retain the same provider operation identity for recovery.
			$this->persistMoneyCompletionMarkers( $adapter, [ $reversedMarker ] );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
			$queued = $this->queueDeferredMoneyOperation(
				$adapter,
				'engine_refund',
				[
					'refund_total'    => $disputeTotal,
					'order_total'     => $orderTotal,
					'completion_meta' => [ $eventMarker, $reversedMarker ],
					'operation_id'    => $disputeOperationId,
				]
			);
			if ( $queued ) {
				$this->addOrderNoteBestEffort(
					$adapter,
					'Split Pay: the dispute reversal did not complete; it was queued for idempotent automatic recovery.'
				);
				return null;
			}
			throw $exception;
		}

		return 'vendor transfers reversed at the disputed ratio';
	}

	public function handleDisputeCreated( $data ): void {
		try {
			$ctx = $this->resolveDisputeContext( $data );
			if ( null === $ctx ) {
				return;
			}

			/** @var FCOrderAdapter $adapter */
			$adapter = $ctx['adapter'];
			$eventAlreadyHandled = ! empty( $adapter->getOrderMeta( $ctx['idemKey'] ) );

			// INQUIRY (warning_*) statuses: Stripe has withdrawn NOTHING yet, so
			// reversing here would claw vendor money for a dispute that may
			// never materialize. FC's IPN drops funds_withdrawn, so an
			// escalated inquiry reverses at closed(lost) instead.
			if ( strpos( $ctx['status'], 'warning_' ) === 0 ) {
				if ( $eventAlreadyHandled ) {
					return;
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: dispute INQUIRY opened on charge %s (status: %s, reason: %s). No funds have been withdrawn, so vendor transfers were NOT reversed. If it escalates and is lost, transfers will be reversed when the dispute closes.',
					$ctx['chargeId'], $ctx['status'], $ctx['reason']
				) );
				$adapter->setOrderMeta( $ctx['idemKey'], '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'fc_dispute_inquiry_no_reversal' );
				}
				return;
			}

			// Standard chargeback: funds are withdrawn at creation — reverse now.
			$outcome = $this->reverseFcDisputedTransfers(
				$adapter,
				$ctx['dispute'],
				$ctx['idemKey'],
				$ctx['reversedMarker'],
				$ctx['orderTotal']
			);
			if ( null === $outcome ) {
				return;
			}
			if ( $eventAlreadyHandled ) {
				return;
			}
			$adapter->addOrderNote( sprintf(
				'Split Pay: dispute opened on charge %s (status: %s, reason: %s) — %s.',
				$ctx['chargeId'], $ctx['status'], $ctx['reason'], $outcome
			) );
			$adapter->setOrderMeta( $ctx['idemKey'], '1' );
			if ( function_exists( 'do_action' ) ) {
				do_action( 'pts_increment_counter', 'fc_dispute_reversed_created' );
			}
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			// This reaches the webhook only when no durable scheduler successor
			// owns the incomplete reversal. Stable operation ids make provider
			// redelivery safer than silently abandoning the money operation.
			throw $e;
		} catch ( \Throwable $e ) {
			// Unrelated listener failures remain contained. They must not turn a
			// completed money operation into an unscoped provider retry.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[Split Pay FC] handleDisputeCreated failed: ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	public function handleDisputeClosed( $data ): void {
		try {
			$ctx = $this->resolveDisputeContext( $data );
			if ( null === $ctx ) {
				return;
			}

			/** @var FCOrderAdapter $adapter */
			$adapter             = $ctx['adapter'];
			$eventAlreadyHandled = ! empty( $adapter->getOrderMeta( $ctx['idemKey'] ) );

			// closed is Stripe's terminal UMBRELLA event; the outcome lives in
			// the dispute object's status, not the event type.
			if ( 'won' === $ctx['status'] ) {
				\SplitPay\Core\TransferEngine::requestRefundCancellation(
					$adapter,
					'fluentcart',
					null,
					(string) $ctx['operationId']
				);
				$outcome = $this->reverseFcDisputedTransfers(
					$adapter,
					$ctx['dispute'],
					$ctx['idemKey'],
					$ctx['reversedMarker'],
					$ctx['orderTotal']
				);
				if ( null === $outcome ) {
					return;
				}
				$adapter->setOrderMeta( $ctx['terminalMarker'], '1' );
				if ( empty( $adapter->getOrderMeta( $ctx['terminalMarker'] ) ) ) {
					throw new \RuntimeException( 'FluentCart did not persist the terminal dispute-win marker.' );
				}
				if ( $eventAlreadyHandled ) {
					return;
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: dispute on charge %s closed — WON. Stripe has reinstated the disputed funds to your platform balance. Any vendor transfers reversed for this dispute remain reversed — re-pay the vendor manually if appropriate.',
					$ctx['chargeId']
				) );
				$adapter->setOrderMeta( $ctx['idemKey'], '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'fc_dispute_won' );
				}
				return;
			}

			// An inquiry that closed WITHOUT escalating: nothing was withdrawn
			// and (with the created-inquiry skip) nothing was reversed.
			if ( 'warning_closed' === $ctx['status'] ) {
				\SplitPay\Core\TransferEngine::requestRefundCancellation(
					$adapter,
					'fluentcart',
					null,
					(string) $ctx['operationId']
				);
				$outcome = $this->reverseFcDisputedTransfers(
					$adapter,
					$ctx['dispute'],
					$ctx['idemKey'],
					$ctx['reversedMarker'],
					$ctx['orderTotal']
				);
				if ( null === $outcome ) {
					return;
				}
				if ( $eventAlreadyHandled ) {
					return;
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: dispute inquiry on charge %s closed without escalating (reason: %s). No new vendor reversal was sent; signed reconciliation reported: %s.',
					$ctx['chargeId'], $ctx['reason'], $outcome
				) );
				$adapter->setOrderMeta( $ctx['idemKey'], '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'fc_dispute_inquiry_closed' );
				}
				return;
			}

			// Loss semantics (lost / ''), or a warning_closed that DID reverse:
			// safety net — a LOST dispute means Stripe definitively withdrew the
			// funds; if no reversal ever ran for this dispute (inquiry that
			// escalated — FC's IPN never delivers funds_withdrawn), reverse now.
			// The per-dispute marker makes this a no-op when created already
			// reversed.
			$outcome = 'previously reversed vendor transfers are permanent';
			if ( 'warning_closed' !== $ctx['status'] ) {
				$outcome = $this->reverseFcDisputedTransfers(
					$adapter,
					$ctx['dispute'],
					$ctx['idemKey'],
					$ctx['reversedMarker'],
					$ctx['orderTotal']
				);
			if ( null === $outcome ) {
				return;
			}
			if ( $eventAlreadyHandled ) {
				return;
			}
			}
			$adapter->addOrderNote( sprintf(
				'Split Pay: dispute on charge %s closed (status: %s, reason: %s) — %s.',
				$ctx['chargeId'], $ctx['status'], $ctx['reason'], $outcome
			) );
			$adapter->setOrderMeta( $ctx['idemKey'], '1' );
			if ( function_exists( 'do_action' ) ) {
				do_action( 'pts_increment_counter', 'fc_dispute_lost_or_closed' );
			}
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			// Same typed no-successor contract as handleDisputeCreated.
			throw $e;
		} catch ( \Throwable $e ) {
			// Same unrelated-failure containment as handleDisputeCreated.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[Split Pay FC] handleDisputeClosed failed: ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * @param array $metadata
	 * @param mixed $context
	 * @return array
	 */
	public function addSplitPayMetadata( $metadata, $context ): array {
		if ( ! is_array( $metadata ) ) {
			$metadata = [];
		}

		$metadata['spp_integration'] = 'fluentcart';

		return $metadata;
	}

	public function registerAdminUI(): void {
		$panel = new ProductSplitPayPanel();
		$panel->register();
	}
}
