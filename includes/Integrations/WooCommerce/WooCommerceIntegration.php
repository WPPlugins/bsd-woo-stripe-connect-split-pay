<?php

namespace SplitPay\Integrations\WooCommerce;

use SplitPay\Contracts\GatewayAdapterInterface;
use SplitPay\Contracts\IntegrationInterface;
use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\ProductAdapterInterface;
use SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter;
use SplitPay\Integrations\WooCommerce\Adapters\WCProductAdapter;
use SplitPay\Integrations\WooCommerce\Gateways\WCStripeGateway;
use SplitPay\Integrations\WooCommerce\Gateways\WooStripePaymentGateway;
use SplitPay\Integrations\WooCommerce\Gateways\GenericStripeGateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WooCommerceIntegration implements IntegrationInterface {

	/** @var GatewayAdapterInterface[]|null */
	private ?array $gatewayCache = null;

	/** True only while a durable scheduler action is replaying this integration. */
	private bool $deferredReplayActive = false;

	public function getId(): string {
		return 'woocommerce';
	}

	public function getName(): string {
		return 'WooCommerce';
	}

	public function getDescription(): string {
		return 'Split payments for WooCommerce orders using Stripe Connect.';
	}

	public function getVersion(): string {
		return defined( 'WC_VERSION' ) ? WC_VERSION : '';
	}

	public function getPluginUrl(): string {
		/*
		 * 3.7.5 (PT-2): the Integrations tab "View Docs" button consumes
		 * getPluginUrl() — previously pointed at woocommerce.com, which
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
		return defined( 'WP_PLUGIN_DIR' )
			&& file_exists( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' );
	}

	public function isActive(): bool {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}

		foreach ( $this->getGatewayAdapters() as $gateway ) {
			if ( $gateway->isActive() ) {
				return true;
			}
		}

		return false;
	}

	public function getStatusDetails(): array {
		if ( ! $this->isInstalled() ) {
			return [
				'integration' => $this->getId(),
				'installed'   => false,
				'active'      => false,
				'gateways'    => [],
			];
		}

		$gateways = [];
		foreach ( $this->getAllGatewayCandidates() as $gw ) {
			$gateways[ $gw->getId() ] = array_merge(
				[ 'active' => $gw->isActive() ],
				$gw->isActive() ? $gw->getStatusDetails() : [ 'label' => 'Inactive' ]
			);
		}

		return [
			'integration'   => $this->getId(),
			'installed'     => true,
			'active'        => $this->isActive(),
			'version'       => $this->getVersion(),
			'gateways'      => $gateways,
			'configure_url' => admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' ),
		];
	}

	public function getOrderAdapter( $orderData ): OrderAdapterInterface {
		if ( $orderData instanceof \WC_Order ) {
			return new WCOrderAdapter( $orderData );
		}

		if ( is_int( $orderData ) || is_numeric( $orderData ) ) {
			$order = wc_get_order( (int) $orderData );
			if ( ! $order ) {
				throw new \InvalidArgumentException(
					'Cannot create order adapter: WC_Order not found for ID ' . esc_html( $orderData )
				);
			}
			return new WCOrderAdapter( $order );
		}

		throw new \InvalidArgumentException(
			'getOrderAdapter expects a WC_Order instance or numeric order ID.'
		);
	}

	public function getProductAdapter(): ProductAdapterInterface {
		return new WCProductAdapter();
	}

	/** @return GatewayAdapterInterface[] */
	public function getGatewayAdapters(): array {
		if ( $this->gatewayCache !== null ) {
			return $this->gatewayCache;
		}

		$this->gatewayCache = [];
		foreach ( $this->getAllGatewayCandidates() as $gw ) {
			if ( $gw->isActive() ) {
				$this->gatewayCache[] = $gw;
			}
		}

		return $this->gatewayCache;
	}

	public function registerHooks(): void {
		$this->registerWebhookHooks();
		$this->registerCoreHooks();
	}

	public function registerAdminUI(): void {
		// 3.7.5: de-duplicate the product-editor Split Pay UI.
		// The legacy BSD_SCSP_Main_Plugin::run() binds the SAME hooks to the
		// SAME tab/partial/meta keys at include time and defines
		// SPP_LEGACY_PRODUCT_UI_BOUND. When that owner is present we must NOT
		// re-bind these callbacks here, or the panel partial renders twice
		// (duplicate %/fixed fields) AND two save handlers fire on
		// woocommerce_process_product_meta (the silent product-meta erasure).
		// Legacy remains canonical for maximum backwards compatibility; this
		// path takes over only on a future build where legacy no longer binds.
		if ( defined( 'SPP_LEGACY_PRODUCT_UI_BOUND' ) && SPP_LEGACY_PRODUCT_UI_BOUND ) {
			return;
		}

		add_filter( 'woocommerce_product_data_tabs', [ $this, 'addProductDataTab' ] );
		add_action( 'woocommerce_product_data_panels', [ $this, 'renderProductDataFields' ] );

		if ( $this->isPremium() ) {
			add_action( 'woocommerce_process_product_meta', [ $this, 'saveProductDataFields' ] );
			add_action( 'woocommerce_product_after_variable_attributes', [ $this, 'renderVariableProductFields' ], 10, 3 );
			add_action( 'woocommerce_save_product_variation', [ $this, 'saveVariableProductFields' ], 10, 2 );
		}
	}

	/* ---------------------------------------------------------------
	 *  Webhook registration
	 * ------------------------------------------------------------- */

	private function registerWebhookHooks(): void {
		// 3.8.0 (de-hijack): For the official WooCommerce Stripe Payment Gateway,
		// the success path is woocommerce_payment_complete -> handlePaymentComplete
		// (registered in registerCoreHooks() below) — order-driven and routed
		// through TransferEngine. The legacy BSD_SCSP_Main_Plugin::check_for_webhook
		// no longer pre-empts WC Stripe: it now runs at priority 9 (BEFORE WC
		// Stripe's native priority-10 handler, which sets the response and exits,
		// so a listener at priority 11+ would never run) purely to react to the
		// non-order events that have no order-complete trigger of their own — disputes,
		// async-payment failures, and account lifecycle. The old, never-wired
		// WebhookHandler fallback (which resolved orders by the fragile
		// metadata->order_id path) has been removed. Payment Plugins for Stripe
		// keeps its own dedicated hook below, which also routes through TransferEngine.

		$paymentPlugins = new WooStripePaymentGateway();
		if ( $paymentPlugins->isActive() ) {
			add_action(
				'wc_stripe_webhook_payment_intent_succeeded',
				[ $this, 'handlePaymentPluginsWebhook' ],
				10,
				2
			);
		}
	}

	/**
	 * Webhook callback for Payment Plugins for Stripe WooCommerce.
	 *
	 * @param \WC_Order            $order  The WooCommerce order.
	 * @param \Stripe\PaymentIntent $intent The Stripe PaymentIntent object.
	 */
	public function handlePaymentPluginsWebhook( $order, $intent ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// Delayed Transfers (PRO): a payment-success webhook must never release a held
		// transfer before the order is Completed. Defensive guard — on Payment Plugins
		// 4.x this callback already returns above because the gateway dispatches
		// (PaymentIntent, request, event), so $order is not a WC_Order; this protects an
		// older 2-arg ($order, $intent) delivery from bypassing the hold gate.
		if ( $this->shouldDelayTransfer( $order ) ) {
			$this->stampDelayedTransfer( $order );
			return;
		}

		$adapter = new WCOrderAdapter( $order );
		if ( $adapter->isTransferProcessed() ) {
			return;
		}

		$gateway  = new WooStripePaymentGateway();
		$chargeId = $gateway->resolveChargeId( $intent );

		if ( empty( $chargeId ) ) {
			$this->log( 'Payment Plugins webhook: could not resolve charge ID for order ' . $order->get_id() );
			return;
		}

		$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
		if ( empty( $secretKey ) ) {
			$secretKey = $gateway->getSecretKey();
		}
		if ( empty( $secretKey ) ) {
			$this->log( 'Payment Plugins webhook: no API key for order ' . $order->get_id() );
			return;
		}

		$results = array();
		try {
			if ( class_exists( '\SplitPay\Core\TransferEngine' ) ) {
				$stripe         = new \SplitPay\Core\StripeService( $secretKey );
				$logger         = new \SplitPay\Core\TransferLogger();
				$connectedAccts = new \SplitPay\Core\ConnectedAccounts();
				$engine         = new \SplitPay\Core\TransferEngine( $stripe, $logger, $connectedAccts );
				$results        = $engine->processTransfers( $adapter, $gateway, 'woocommerce', $chargeId );
			}
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer', array(), $e );
			return;
		} catch ( \Exception $e ) {
			$this->log( 'Payment Plugins webhook exception for order ' . $order->get_id() . ': ' . $e->getMessage() );
			return;
		}

		if ( $this->resultsIndicatePlatformDeferral( $results ) ) {
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer' );
		}
	}

	/* ---------------------------------------------------------------
	 *  Core WooCommerce hooks
	 * ------------------------------------------------------------- */

	private function registerCoreHooks(): void {
		add_action( 'before_woocommerce_init', [ $this, 'declareHposCompatibility' ] );
		add_action( 'woocommerce_payment_complete', [ $this, 'handlePaymentComplete' ], 20, 1 );
		// 3.8.5 (N-01): WooCommerce Stripe's "Capture charge immediately = off" path
		// captures from the order screen without ever calling payment_complete().
		add_action( 'woocommerce_stripe_process_manual_capture', [ $this, 'handleManualCapture' ], 20, 2 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'handleOrderCompleted' ], 20, 1 );
		add_action( 'woocommerce_order_refunded', [ $this, 'handleRefund' ], 10, 2 );
		// 3.8.7 (opt-in): record each shipping class's charge at checkout, before payment.
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'recordShippingClassCharges' ], 20, 1 );
		add_action( 'woocommerce_checkout_order_created', [ $this, 'recordShippingClassCharges' ], 20, 1 );
		add_filter( 'woocommerce_order_actions', [ $this, 'addRetryOrderAction' ], 10, 2 );
		add_action( 'woocommerce_order_action_spp_retry_transfers', [ $this, 'retryTransfers' ] );
		// 3.7.5 (CRON-006 / ACTSCH-002): automatic retry. Triggered ONLY by the engine's
		// all-fail signal (`spp_order_transfers_all_failed`) — never per-failed-transfer —
		// so an auto-retry can never re-pay an already-succeeded destination (the
		// idempotency salt bumps per run). Schedules a deduped, capped Action Scheduler
		// job. The manual "Retry Split Pay Transfers" order action above stays available.
		add_action( 'spp_order_transfers_all_failed', [ $this, 'scheduleAutoRetry' ], 10, 1 );
		add_action( 'spp_retry_transfer', [ $this, 'retryTransfersById' ], 10, 1 );
		// 3.8.0 (F5 — deferred async-charge re-arm): when a transfer is deferred at
		// order time because the charge has not settled yet (the engine returns a
		// `charge_not_succeeded` row and handlePaymentComplete stamps
		// `_spp_pending_charge_settlement`), re-drive the SAME handlePaymentComplete
		// path the next time the order moves to processing/completed. Covers Stripe
		// gateways whose settlement signal does NOT re-fire woocommerce_payment_complete
		// (the official WC Stripe gateway and Payment Plugins already self-heal via their
		// own webhooks). Routing back through handlePaymentComplete keeps every
		// money-safety gate intact — see rearmPendingChargeSettlement() for the full
		// no-double-pay argument. The marker never gates money, so it cannot double-pay.
		add_action( 'woocommerce_order_status_changed', [ $this, 'rearmPendingChargeSettlement' ], 20, 4 );
		// 3.8.0 (delayed-transfers × F5): timed recheck for a COMPLETED order whose
		// hold released before its async charge settled. A Completed order may never
		// see another status change (so the status-change re-arm above can't fire)
		// and WC core swallows payment_complete() on it (so gateway settlement
		// webhooks can't re-drive it either) — a capped Action Scheduler timer is
		// the only automatic recovery. See scheduleSettlementRecheck().
		add_action( 'spp_settlement_recheck', [ $this, 'recheckPendingChargeSettlement' ], 10, 1 );
		add_action( 'woocommerce_admin_order_data_after_order_details', [ $this, 'renderDelayedTransferNotice' ], 10, 1 );

		// V11 (3.8.1): variable-product product-level Split Pay copy-down. Bound
		// HERE (a core, always-registered hook) rather than in registerAdminUI(),
		// because registerAdminUI() early-returns while the legacy class owns the
		// product editor UI — but this listener must run on the SAME product save
		// regardless of which class owns that UI. It self-gates hard (variable
		// products with the product-level card actually in use) and only POPULATES
		// variations that carry no split of their own, so it never touches the
		// transfer/money resolution path. Priority 30 so it runs after whichever
		// main product-meta save handler (legacy or namespaced) has already
		// persisted its keys.
		add_action( 'woocommerce_process_product_meta', [ $this, 'applyVariableProductLevelDefaults' ], 30, 1 );
	}

	public function renderDelayedTransferNotice( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$message = '';
		if ( ! empty( $order->get_meta( '_spp_pending_delayed_transfer', true ) ) ) {
			$message = __( 'Transfer pending — will release when this order is marked Completed.', 'bsd-woo-stripe-connect-split-pay' );
		} elseif ( ! empty( $order->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			// F5 deferred-settlement marker: the async charge (ACH/SEPA/iDEAL) has
			// not settled yet, so no transfer exists for this order right now. Say
			// so — after a delayed-hold release hands off to this marker the hold
			// banner above disappears, and without this branch the deferral would
			// be invisible in the admin.
			$message = __( 'Transfer deferred — the charge has not settled yet (asynchronous payment method). It will be re-attempted automatically once the charge settles.', 'bsd-woo-stripe-connect-split-pay' );
		}
		if ( $message !== '' ) {
			echo '<p class="form-field form-field-wide" style="background:#fff8e5;border-left:4px solid #ffb900;padding:8px 12px;margin-top:8px;">';
			echo '<strong>' . esc_html__( 'Split Pay:', 'bsd-woo-stripe-connect-split-pay' ) . '</strong> ';
			echo esc_html( $message );
			echo '</p>';
			return;
		}

		// No hold/deferral pending — answer the merchant's actual question ("did
		// this order's transfers go through?") right on the order screen instead
		// of leaving it buried in order notes. Read-only: existing meta flags +
		// the source-scoped log accessor. Orders Split Pay never touched render
		// nothing at all.
		if ( ! empty( $order->get_meta( 'spp_has_failed_transfers', true ) ) ) {
			$attempts = (int) $order->get_meta( '_spp_auto_retry_attempts', true );
			echo '<p class="form-field form-field-wide" style="background:#fbeaea;border-left:4px solid #dc3232;padding:8px 12px;margin-top:8px;">';
			echo '<strong>' . esc_html__( 'Split Pay:', 'bsd-woo-stripe-connect-split-pay' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: %d: automatic retry attempts used so far */
					__( 'Transfer(s) failed — see the order notes below for the reason (automatic retries used: %d/3). To retry now, choose "Retry Split Pay Transfers" under Order actions.', 'bsd-woo-stripe-connect-split-pay' ),
					$attempts
				)
			);
			echo '</p>';
			return;
		}

		// M5 (late-charge money-miss): a CANCELLED/FAILED order that Split Pay never
		// split but which still carries a Stripe charge ref. When the charge
		// succeeded after the order was cancelled, the webhook LateChargeRecoveryHandler
		// re-drives the split automatically — but surface the situation here (paired
		// with the now-visible Retry action) so a merchant can spot and hand-recover a
		// stuck one. Read-only + cheap: no Stripe API call (resolveChargeIdForOrder is
		// called without a key, so the pi_ -> latest_charge hop is skipped); the real
		// payability check runs at transfer time. Only shows when no hold/deferral is
		// pending (handled above) and the order was never split.
		$status = $order->get_status();
		if ( ( $status === 'cancelled' || $status === 'failed' )
			&& empty( $order->get_meta( 'is_transfer_process_done', true ) )
			&& ! $this->isWooPaymentsOrder( $order )
			&& $this->looksLikeStripeChargeRef( $this->resolveChargeIdForOrder( $order ) )
		) {
			echo '<p class="form-field form-field-wide" style="background:#fff8e5;border-left:4px solid #ffb900;padding:8px 12px;margin-top:8px;">';
			echo '<strong>' . esc_html__( 'Split Pay:', 'bsd-woo-stripe-connect-split-pay' ) . '</strong> ';
			echo esc_html__( 'Paid but not split — this order was cancelled/failed but a Stripe charge is on record and no vendor transfer was made. If that charge succeeded, choose "Retry Split Pay Transfers" under Order actions to recover the vendor payment.', 'bsd-woo-stripe-connect-split-pay' );
			echo '</p>';
			return;
		}

		if ( ! empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
			try {
				$logger = new \SplitPay\Core\TransferLogger();
				$paid   = 0;
				foreach ( $logger->getTransfersByOrderId( (int) $order->get_id(), 'woocommerce' ) as $row ) {
					if ( ! empty( $row['transfer_id'] ) ) {
						$paid++;
					}
				}
			} catch ( \Throwable $e ) {
				return; // display-only — never let the badge break the order screen
			}

			// T-SKIPLOG (3.8.1): the badge is now PLAN-summary-based, not a bare log-row
			// count. TransferEngine records how many legs it PLANNED vs how many it had to
			// SKIP (below Stripe's minimum, unresolved add-on account, etc.) and stamps the
			// counts here. When any planned leg was skipped, show an honest amber "M of N
			// sent — see order notes" instead of a green all-clear, so a store can never
			// again look "done" while shipping (or other) legs were quietly dropped. With
			// no recorded skip the meta is absent/0 and the original green success shows —
			// byte-identical to before.
			$skipped = (int) $order->get_meta( '_spp_transfers_skipped', true );

			if ( $paid < 1 && $skipped < 1 ) {
				return;
			}

			$planned = (int) $order->get_meta( '_spp_transfers_planned', true );
			if ( $planned < 1 ) {
				// Orders processed before the plan-summary meta existed: derive it.
				$planned = $paid + $skipped;
			}

			if ( $skipped > 0 ) {
				echo '<p class="form-field form-field-wide" style="background:#fff8e5;border-left:4px solid #ffb900;padding:8px 12px;margin-top:8px;">';
				echo '<strong>' . esc_html__( 'Split Pay:', 'bsd-woo-stripe-connect-split-pay' ) . '</strong> ';
				echo esc_html(
					sprintf(
						/* translators: 1: transfers actually sent, 2: transfers planned, 3: transfers skipped */
						__( '%1$d of %2$d planned vendor transfers sent — %3$d skipped. See the order notes below for which legs were skipped and why.', 'bsd-woo-stripe-connect-split-pay' ),
						$paid,
						$planned,
						$skipped
					)
				);
				echo '</p>';
				return;
			}

			echo '<p class="form-field form-field-wide" style="background:#edfaef;border-left:4px solid #46b450;padding:8px 12px;margin-top:8px;">';
			echo '<strong>' . esc_html__( 'Split Pay:', 'bsd-woo-stripe-connect-split-pay' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: %d: number of completed vendor transfers */
					_n( '✓ %d vendor transfer completed.', '✓ %d vendor transfers completed.', $paid, 'bsd-woo-stripe-connect-split-pay' ),
					$paid
				)
			);
			echo '</p>';
		}
	}

	public function declareHposCompatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) && defined( 'SPP_PLUGIN_MAIN_FILE_PATH' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				SPP_PLUGIN_MAIN_FILE_PATH,
				true
			);
		}
	}

	/**
	 * 3.8.5 (N-01): run the normal transfer path once WooCommerce Stripe has captured
	 * an authorised charge from the order screen. Fires only on that gateway's
	 * manual-capture hook, only for a successful capture, and re-enters
	 * handlePaymentComplete(), which keeps every existing gate (done flag, order
	 * lock, delayed hold, captured/succeeded charge proof).
	 *
	 * @param mixed $order  WC_Order passed by WooCommerce Stripe.
	 * @param mixed $result Capture result (charge object, or an object with ->error).
	 */
	public function handleManualCapture( $order, $result = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! is_object( $result ) || ! empty( $result->error ) || empty( $result->id ) ) {
			return;
		}
		if ( ! function_exists( 'wc_string_to_bool' ) || ! wc_string_to_bool( $order->get_meta( '_stripe_charge_captured', true ) ) ) {
			return;
		}
		if ( ! empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
			return;
		}
		// The capture already succeeded at Stripe. Some captures run outside a
		// WooCommerce status transition (e.g. an in-person Terminal payment taken
		// through the REST API), so contain any failure here: it is noted on the
		// order and the normal recovery paths (Retry, deferred retry) remain.
		try {
			$this->handlePaymentComplete( (int) $order->get_id() );
		} catch ( \Throwable $e ) {
			$order->add_order_note( 'Split Pay: the vendor transfers for this captured payment could not start (' . $e->getMessage() . '). Use Order actions > Retry Split Pay Transfers.' );
			$this->log( 'handleManualCapture error for order ' . $order->get_id() . ': ' . $e->getMessage() );
		}
	}

	/* ---------------------------------------------------------------
	 *  Payment Complete -- universal transfer trigger for all WC Stripe gateways
	 * ------------------------------------------------------------- */

	public function handlePaymentComplete( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		/**
		 * Let an integration skip transfer processing for an order entirely. The
		 * Dokan adapter uses this to skip MARKETPLACE SUB-ORDERS: in a separate-
		 * charges-and-transfers marketplace the Stripe charge lives on the PARENT
		 * order, so the parent is processed once and each sub-order (which carries
		 * no charge) is skipped — preventing any double-fire. Default true keeps
		 * every non-marketplace order unchanged.
		 *
		 * @since 3.8.0
		 * @param bool      $process Whether to process transfers for this order.
		 * @param \WC_Order $order
		 */
		if ( ! apply_filters( 'spp_should_process_order_transfers', true, $order ) ) {
			return;
		}

		// 3.8.0 (Universal Stripe Gateway): WooPayments orders cannot be split —
		// the charge lives in a WooPayments-managed account, not the merchant's
		// platform, so separate-charges-and-transfers has no source_transaction
		// to use. Detect + skip with a clear notice up front; the engine's
		// charge-not-in-platform-account backstop covers any that slip past this.
		if ( $this->isWooPaymentsOrder( $order ) ) {
			$this->noteIncompatibleGateway( $order, 'woocommerce_payments' );
			return;
		}

		$already_done = $order->get_meta( 'is_transfer_process_done', true );
		if ( ! empty( $already_done ) ) {
			// Transfers already ran (this path, a webhook re-fire, a manual/auto
			// retry, or the legacy de-hijack path) — the order is definitively
			// resolved, so drop any lingering F5 deferred-settlement marker. No-op
			// (no save) for the common already-done order that never had a marker.
			$this->clearPendingChargeSettlement( $order );
			return;
		}

		$gateway = $this->resolveGatewayForOrder( $order );
		if ( ! $gateway ) {
			// Transient condition (gateway briefly deactivated/reconfigured). Do NOT
			// clear the F5 marker — leaving it set lets a later status change re-arm
			// once the gateway is available again.
			$this->throwIfDeferredReplay(
				'Split Pay could not resolve a Stripe gateway for deferred WooCommerce transfer recovery.'
			);
			return;
		}

		$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
		if ( empty( $secretKey ) ) {
			$secretKey = $gateway->getSecretKey();
		}

		// 3.8.0: trigger on ANY gateway whose order carries a resolvable Stripe
		// charge id — not just the two gateways we ship adapters for. This
		// replaces the old hardcoded `payment_method === 'stripe' || stripe_*`
		// gateway-slug guard: a non-Stripe order (PayPal, Square, etc.) resolves
		// no ch_/pi_/py_ id and falls out here naturally. A PaymentIntent ref is
		// hopped to its latest_charge (which needs the key, resolved above).
		$charge_id = $this->resolveChargeIdForOrder( $order, $secretKey );
		if ( ! $this->looksLikeStripeChargeRef( $charge_id ) ) {
			$this->throwIfDeferredReplay(
				'Split Pay could not resolve the Stripe charge for deferred WooCommerce transfer recovery.'
			);
			return;
		}

		if ( empty( $secretKey ) ) {
			$order->add_order_note( __( 'Split Pay: No Stripe API key available for transfers.', 'bsd-woo-stripe-connect-split-pay' ) );
			// Transient condition (key not yet configured/available). Do NOT clear the
			// F5 marker — a later status change can re-arm once a key exists.
			$this->throwIfDeferredReplay(
				'Split Pay platform key is unavailable for deferred WooCommerce transfer recovery.'
			);
			return;
		}

		if ( $this->shouldDelayTransfer( $order ) ) {
			// Hand the order off to the opt-in delayed-transfers HOLD feature: it now
			// owns the deferral (its own `_spp_pending_delayed_transfer` marker +
			// handleOrderCompleted release). stampDelayedTransfer() drops the F5 marker
			// in the same save so the two features can never both own the same order
			// (a re-arm on a held order would loop back here, bail at this same gate,
			// and strand the F5 marker forever) — the same guarantee now also covers
			// the retryTransfers and handlePaymentPluginsWebhook stamp sites.
			$this->stampDelayedTransfer( $order );
			return;
		}

		$results = array();
		try {
			$adapter        = new WCOrderAdapter( $order );
			$stripeService  = new \SplitPay\Core\StripeService( $secretKey );
			$logger         = new \SplitPay\Core\TransferLogger();
			$connectedAccts = new \SplitPay\Core\ConnectedAccounts();
			$engine         = new \SplitPay\Core\TransferEngine( $stripeService, $logger, $connectedAccts );

			$results = $engine->processTransfers( $adapter, $gateway, 'woocommerce', $charge_id ?: null );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer', array(), $e );
			return;
		} catch ( \Throwable $e ) {
			$order->add_order_note( 'Split Pay: Unexpected error — ' . $e->getMessage() );
			$this->log( 'handlePaymentComplete error for order ' . $order_id . ': ' . $e->getMessage() );
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			return;
		}

		// 3.8.0 (F5): the engine DEFERS when the charge has not settled yet (async
		// methods — ACH/SEPA/Bacs/iDEAL — return a `charge_not_succeeded` row from
		// processTransfersLocked) and never re-attempts on its own. Manage the F5
		// marker by the engine OUTCOME: clear it ONLY on a definitively RESOLVED run
		// (the done-flag was set — at least one transfer succeeded/already-succeeded,
		// or the order was already processed). On a deferral, stamp the marker so a
		// later settlement signal (woocommerce_order_status_changed → processing/
		// completed, or a webhook re-fire of payment_complete) re-drives this method.
		// An integrator veto (empty set), a settled all-fail run, a lock loss, or a
		// transient error all KEEP the marker untouched. A synchronous-charge order
		// resolves on the first pass, stamps no marker, and clearPendingChargeSettlement()
		// no-ops — byte-identical to pre-3.8.0 apart from one in-memory get_meta read.
		if ( $this->resultsIndicateResolved( $results ) ) {
			$this->clearPendingChargeSettlement( $order );
		} elseif ( $this->resultsIndicateChargeNotSucceeded( $results ) ) {
			$this->stampPendingChargeSettlement( $order );
		} elseif ( $this->resultsIndicatePlatformDeferral( $results ) ) {
			$this->throwIfDeferredReplay(
				'Split Pay transfer recovery remains retryable because platform state was unavailable.'
			);
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer' );
		}
	}

	/**
	 * Re-arm a transfer that was deferred because the charge had not settled at
	 * order time. Bound to woocommerce_order_status_changed; fires for EVERY order
	 * transition but does real work ONLY when the F5 marker
	 * (`_spp_pending_charge_settlement`) is set and the new status is one where a
	 * settled charge is expected (processing/completed). It then re-routes through
	 * handlePaymentComplete so ALL existing idempotency holds: the per-order GET_LOCK
	 * (TransferEngine::withOrderLock), the FRESH is_transfer_process_done read inside
	 * the lock, the succeeded-transfer ledger, and the stable (read-not-bumped) salted
	 * idempotency keys. The re-arm therefore CANNOT double-pay even across several
	 * status changes or a parallel webhook re-fire of payment_complete. The marker is
	 * purely advisory and never gates a transfer.
	 *
	 * @param int    $order_id   WC order id.
	 * @param string $old_status Previous status slug (unused; signature parity).
	 * @param string $new_status New status slug.
	 * @param mixed  $order      WC_Order passed by WooCommerce (used for the cheap
	 *                           marker probe; re-fetched fresh before acting).
	 */
	public function rearmPendingChargeSettlement( $order_id, $old_status = '', $new_status = '', $order = null ): void {
		// Cheapest check first: probe the marker on the passed object when it's a real
		// WC_Order, so the ~all transitions that carry no marker cost one in-memory
		// get_meta and NO wc_get_order re-fetch (keeps synchronous stores ~free).
		$probe = ( $order instanceof \WC_Order ) ? $order : wc_get_order( (int) $order_id );
		if ( ! $probe ) {
			return;
		}
		if ( empty( $probe->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			return; // No deferred-settlement transfer waiting — nothing to do.
		}

		// Marker present: re-fetch fresh so we act on authoritative state (the passed
		// object may be stale relative to a concurrent settlement write).
		$order = wc_get_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		// Terminal outcomes for an async charge that will never settle (ACH return,
		// SEPA reversal, operator cancellation): clear the marker so it doesn't linger
		// forever on a dead order. Checked BEFORE the re-arm whitelist.
		$terminal_statuses = (array) apply_filters(
			'spp_settlement_terminal_statuses',
			[ 'cancelled', 'refunded', 'failed' ],
			$order_id
		);
		if ( in_array( (string) $new_status, $terminal_statuses, true ) ) {
			$this->clearPendingChargeSettlement( $order );
			return;
		}
		// Only re-attempt once the order reaches a state that implies the charge
		// should have settled.
		$rearm_statuses = (array) apply_filters(
			'spp_rearm_settlement_statuses',
			[ 'processing', 'completed' ],
			$order_id
		);
		if ( ! in_array( (string) $new_status, $rearm_statuses, true ) ) {
			return;
		}
		// Defense-in-depth: if transfers already completed, drop the marker and stop —
		// handlePaymentComplete's own done-flag gate would also clear + no-op.
		if ( ! empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
			$this->clearPendingChargeSettlement( $order );
			return;
		}
		if ( ! apply_filters( 'spp_should_process_order_transfers', true, $order ) ) {
			return;
		}
		$this->handlePaymentComplete( (int) $order_id );
	}

	/**
	 * True when a processTransfers() result set is a DEFINITIVELY RESOLVED run — the
	 * done-flag was set on this run (a transfer succeeded/already-succeeded) or the
	 * order was already processed. A veto (empty set), a settled all-fail run, a lock
	 * loss, a transient error, and a deferral are all NON-resolved (marker kept).
	 */
	private function resultsIndicateResolved( $results ): bool {
		if ( ! is_array( $results ) || $results === [] ) {
			return false; // Empty = integrator veto (spp_should_process_order). Keep marker.
		}
		foreach ( $results as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$status = $row['status'] ?? '';
			if ( $status === 'success' || $status === 'already_succeeded' || $status === 'already_processed' ) {
				return true;
			}
		}
		return false;
	}

	/** Inspect a processTransfers() result set for the deferral status. */
	private function resultsIndicateChargeNotSucceeded( $results ): bool {
		if ( ! is_array( $results ) ) {
			return false;
		}
		foreach ( $results as $row ) {
			if ( is_array( $row ) && ( $row['status'] ?? '' ) === 'charge_not_succeeded' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True only when no money was attempted because platform state was locked/stale,
	 * or (3.8.8) because Stripe had not yet attached the charge's balance transaction.
	 */
	private function resultsIndicatePlatformDeferral( $results ): bool {
		if ( ! is_array( $results ) ) {
			return false;
		}
		foreach ( $results as $row ) {
			if (
				is_array( $row )
				&& in_array(
					$row['status'] ?? '',
					[ 'platform_state_busy', 'platform_state_changed', 'settlement_record_pending' ],
					true
				)
			) {
				return true;
			}
		}
		return false;
	}

	/** True when retry stopped before provider writes because its Stripe ceiling was unverified. */
	private function resultsIndicateRetryCeilingUnverified( $results ): bool {
		if ( ! is_array( $results ) ) {
			return false;
		}
		foreach ( $results as $row ) {
			if ( is_array( $row ) && ( $row['status'] ?? '' ) === 'retry_ceiling_unverified' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Queue one secret-free replay for an incomplete idempotent money operation.
	 *
	 * @param \WC_Order          $order
	 * @param string             $kind
	 * @param array<string,mixed> $extra
	 */
	private function queueDeferredMoneyOperation( \WC_Order $order, string $kind, array $extra = [] ): bool {
		$queued = \SplitPay\Core\DeferredMoneyOperationScheduler::enqueue(
			array_merge(
				[
					'integration' => 'woocommerce',
					'kind'        => $kind,
					'order_id'    => (int) $order->get_id(),
				],
				$extra
			)
		);
		if ( ! $queued ) {
			$order->add_order_note(
				'Split Pay: automatic recovery could not be queued or its bounded retries were exhausted. The money operation remains incomplete; retry it manually after platform settings are stable.'
			);
		}
		return $queued;
	}

	/**
	 * Persist an incomplete operation or fail the current delivery visibly.
	 *
	 * @param \WC_Order           $order
	 * @param string              $kind
	 * @param array<string,mixed> $extra
	 * @param \Throwable|null     $previous
	 */
	private function requireDeferredMoneyOperationQueued(
		\WC_Order $order,
		string $kind,
		array $extra = [],
		?\Throwable $previous = null
	): void {
		if ( $this->queueDeferredMoneyOperation( $order, $kind, $extra ) ) {
			return;
		}

		throw new \RuntimeException(
			'Split Pay could not persist the incomplete money operation for automatic recovery.',
			0,
			$previous // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
		);
	}

	/** Stamp the F5 deferred-settlement marker (idempotent; no redundant save). */
	private function stampPendingChargeSettlement( \WC_Order $order ): void {
		if ( ! empty( $order->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			return; // Already marked.
		}
		$order->update_meta_data( '_spp_pending_charge_settlement', '1' );
		$order->save();
	}

	/** Clear the F5 marker if present (no save() when there is nothing to clear). */
	private function clearPendingChargeSettlement( \WC_Order $order ): void {
		if ( empty( $order->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			return; // Common case for synchronous orders — keep them byte-identical.
		}
		$order->delete_meta_data( '_spp_pending_charge_settlement' );
		$order->save();
	}

	/**
	 * Resolve a Stripe charge id for an order — gateway-agnostic (3.8.0,
	 * generalises the prior 3-key resolver).
	 *
	 * Transaction id first (a charge id for the two gateways we ship adapters
	 * for — unchanged for them), then an ordered list of meta keys used across
	 * Stripe gateways, then a broad `^(ch|pi|py)_` scan over all order meta
	 * (behind the `spp_scan_order_meta_for_charge` filter). When the resolved ref
	 * is a PaymentIntent (`pi_`) and a key is supplied, it is hopped to its
	 * latest_charge — the engine needs a charge id, not an intent id. Returns ''
	 * for non-Stripe orders (no resolvable ref).
	 *
	 * @param \WC_Order $order
	 * @param string    $secretKey Platform key for the pi_ → latest_charge hop;
	 *                             '' skips the hop (caller wants only the raw ref).
	 */
	private function resolveChargeIdForOrder( \WC_Order $order, string $secretKey = '' ): string {
		$ref = (string) $order->get_transaction_id();
		if ( $ref === '' || ! $this->looksLikeStripeChargeRef( $ref ) ) {
			$ref = '';

			$meta_keys = apply_filters(
				'spp_order_charge_meta_keys',
				array(
					'_stripe_charge_id',
					'_transaction_id',
					'_stripe_intent_id',
					'_payment_intent_id',
					'_stripe_source_id',
				),
				$order
			);
			foreach ( $meta_keys as $key ) {
				$val = (string) $order->get_meta( $key, true );
				if ( $val !== '' && $this->looksLikeStripeChargeRef( $val ) ) {
					$ref = $val;
					break;
				}
			}

			// Last resort: scan all order meta for a ch_/pi_/py_ token. Behind a
			// filter so a site can disable the broad scan. False positives are
			// caught downstream by the engine's retrieve-in-platform-account check.
			if ( $ref === '' && apply_filters( 'spp_scan_order_meta_for_charge', true, $order ) ) {
				foreach ( $order->get_meta_data() as $meta ) {
					$value = is_object( $meta ) && isset( $meta->value ) ? $meta->value : null;
					if ( is_string( $value ) && $this->looksLikeStripeChargeRef( $value ) ) {
						$ref = $value;
						break;
					}
				}
			}
		}

		if ( $ref === '' ) {
			return '';
		}

		if ( strpos( $ref, 'pi_' ) === 0 && $secretKey !== '' ) {
			try {
				$pi     = ( new \SplitPay\Core\StripeService( $secretKey ) )->retrievePaymentIntent( $ref );
				$charge = (string) ( $pi->latest_charge ?? '' );
				if ( $charge !== '' ) {
					return $charge;
				}
			} catch ( \Throwable $e ) {
				$this->log( 'resolveChargeIdForOrder PI hop failed for order ' . $order->get_id() . ': ' . $e->getMessage() );
			}
		}

		return $ref;
	}

	/** True for a Stripe charge (ch_), PaymentIntent (pi_) or legacy (py_) ref. */
	private function looksLikeStripeChargeRef( string $ref ): bool {
		return (bool) preg_match( '/^(ch|pi|py)_/', $ref );
	}

	/**
	 * Is this order paid via WooCommerce Payments (WooPayments)? Its charge lives
	 * in a WooPayments-managed Stripe account, not the merchant's platform, so a
	 * separate-charges-and-transfers split is structurally impossible. 3.8.0.
	 */
	private function isWooPaymentsOrder( \WC_Order $order ): bool {
		$pm = (string) $order->get_payment_method();
		if ( $pm === 'woocommerce_payments' || strpos( $pm, 'woocommerce_payments' ) === 0 ) {
			return true;
		}
		// Meta fingerprint for sites that route WCPay under a different slug.
		if ( $order->get_meta( '_wcpay_intent_id', true ) !== '' || $order->get_meta( '_wcpay_payment_transaction_id', true ) !== '' ) {
			return true;
		}
		return false;
	}

	/**
	 * Record an incompatible-gateway detection (once per order): fire the
	 * `spp_incompatible_gateway_detected` action (the admin banner records on it,
	 * incl. webhook/cron context) and add a one-time order note. 3.8.0.
	 */
	private function noteIncompatibleGateway( \WC_Order $order, string $gatewaySlug ): void {
		if ( $order->get_meta( '_spp_incompatible_gateway_noted', true ) !== '' ) {
			return;
		}
		$order->update_meta_data( '_spp_incompatible_gateway_noted', $gatewaySlug );
		$order->add_order_note(
			sprintf(
				/* translators: %s = payment gateway slug. */
				__( 'Split Pay: orders paid via %s cannot be split — the charge is not in your platform Stripe account (separate charges and transfers require the charge to live in your platform). No transfer was created.', 'bsd-woo-stripe-connect-split-pay' ),
				$gatewaySlug
			)
		);
		$order->save();

		/**
		 * Fires when SPP detects an order it cannot split because the charge is
		 * not in the merchant's platform account (WooPayments, or a gateway using
		 * a different Stripe account).
		 *
		 * @since 3.8.0
		 *
		 * @param int    $order_id     The order id.
		 * @param string $gateway_slug The detected incompatible gateway slug.
		 */
		do_action( 'spp_incompatible_gateway_detected', $order->get_id(), $gatewaySlug );
	}

	private function shouldDelayTransfer( \WC_Order $order ): bool {
		if ( ! \SplitPay\Core\UpgradeCTA::isPremium() ) {
			return false;
		}
		if ( get_option( 'spp_delayed_transfers_enabled', '0' ) !== '1' ) {
			return false;
		}
		$status = $order->get_status();
		return $status !== 'completed';
	}

	private function stampDelayedTransfer( \WC_Order $order ): void {
		$charge_id = $this->resolveChargeIdForOrder( $order );
		$order->update_meta_data( '_spp_pending_delayed_transfer', '1' );
		if ( $charge_id !== '' ) {
			$order->update_meta_data( '_spp_pending_charge_id', $charge_id );
		}
		// The hold owns the deferral from here: drop any F5 deferred-settlement
		// marker in the same save. This is the single choke point for every stamp
		// site (the payment-complete gate, the retry gate, and the PP webhook
		// gate), so the two markers can never coexist on one order.
		$order->delete_meta_data( '_spp_pending_charge_settlement' );
		$order->add_order_note(
			__( 'Split Pay: Transfer pending — will release when order is marked Completed.', 'bsd-woo-stripe-connect-split-pay' )
		);
		$order->save();
	}

	public function handleOrderCompleted( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$pending = $order->get_meta( '_spp_pending_delayed_transfer', true );
		if ( empty( $pending ) ) {
			return;
		}
		if ( ! apply_filters( 'spp_should_process_order_transfers', true, $order ) ) {
			return;
		}

		$already_done = $order->get_meta( 'is_transfer_process_done', true );
		if ( ! empty( $already_done ) ) {
			$order->delete_meta_data( '_spp_pending_delayed_transfer' );
			$order->delete_meta_data( '_spp_pending_charge_id' );
			$order->save();
			return;
		}

		$gateway = $this->resolveGatewayForOrder( $order );
		if ( ! $gateway ) {
			$this->throwIfDeferredReplay(
				'Split Pay could not resolve a Stripe gateway for deferred delayed-transfer recovery.'
			);
			return;
		}

		$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
		if ( empty( $secretKey ) ) {
			$secretKey = $gateway->getSecretKey();
		}
		if ( empty( $secretKey ) ) {
			$order->add_order_note( __( 'Split Pay: No Stripe API key available for delayed transfer.', 'bsd-woo-stripe-connect-split-pay' ) );
			$this->throwIfDeferredReplay(
				'Split Pay platform key is unavailable for deferred delayed-transfer recovery.'
			);
			return;
		}

		$charge_id = (string) $order->get_meta( '_spp_pending_charge_id', true );
		if ( $charge_id === '' || strpos( $charge_id, 'pi_' ) === 0 ) {
			// Resolve fresh with the live key so a PaymentIntent ref cached by
			// stampDelayedTransfer (which had no key) is hopped to its charge.
			$resolved = $this->resolveChargeIdForOrder( $order, $secretKey );
			if ( $resolved !== '' ) {
				$charge_id = $resolved;
			}
		}
		if ( ! $this->looksLikeStripeChargeRef( $charge_id ) || strpos( $charge_id, 'pi_' ) === 0 ) {
			$this->throwIfDeferredReplay(
				'Split Pay could not resolve the Stripe charge for deferred delayed-transfer recovery.'
			);
			return;
		}

		try {
			$adapter        = new WCOrderAdapter( $order );
			$stripeService  = new \SplitPay\Core\StripeService( $secretKey );
			$logger         = new \SplitPay\Core\TransferLogger();
			$connectedAccts = new \SplitPay\Core\ConnectedAccounts();
			$engine         = new \SplitPay\Core\TransferEngine( $stripeService, $logger, $connectedAccts );

			$results = $engine->processTransfers( $adapter, $gateway, 'woocommerce', $charge_id ?: null );

			if ( $this->resultsIndicateChargeNotSucceeded( $results ) ) {
				// The hold released before the async charge (ACH/SEPA/iDEAL) settled:
				// the engine deferred — no transfer, no done-flag, no all-fail signal.
				// This order is already Completed, so no future status change is
				// guaranteed and WC core swallows payment_complete() on a Completed
				// order (the gateway's settlement webhook cannot re-drive it). Hand
				// ownership to the F5 deferred-settlement marker + a capped Action
				// Scheduler recheck instead of stranding the order un-transferred.
				$order->delete_meta_data( '_spp_pending_delayed_transfer' );
				$order->delete_meta_data( '_spp_pending_charge_id' );
				$order->save();
				$this->stampPendingChargeSettlement( $order );
				$this->scheduleSettlementRecheck( $order_id );
				$order->add_order_note(
					__( 'Split Pay: the charge has not settled yet — transfers deferred; they will be re-attempted automatically once the charge settles.', 'bsd-woo-stripe-connect-split-pay' )
				);
				return;
			}

			if ( $this->resultsIndicateReleasableOutcome( $results, $adapter->isTransferProcessedFresh() ) ) {
				$order->delete_meta_data( '_spp_pending_delayed_transfer' );
				$order->delete_meta_data( '_spp_pending_charge_id' );
				$order->save();
			}
			// Any other outcome (integrator veto, unresolvable charge id, lock loss)
			// keeps the hold markers: the admin banner stays truthful and a later
			// Completed transition or gateway webhook re-drives the release.
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer', array(), $e );
			return;
		} catch ( \Throwable $e ) {
			$order->add_order_note( 'Split Pay: Delayed transfer error — ' . $e->getMessage() );
			$this->log( 'handleOrderCompleted error for order ' . $order_id . ': ' . $e->getMessage() );
			if ( $this->deferredReplayActive ) {
				throw $e;
			}
			return;
		}

		if ( $this->resultsIndicatePlatformDeferral( $results ) ) {
			$this->throwIfDeferredReplay(
				'Split Pay delayed-transfer recovery remains retryable because platform state was unavailable.'
			);
			$this->requireDeferredMoneyOperationQueued( $order, 'transfer' );
		}
	}

	/**
	 * True when a delayed-hold release attempt reached a TERMINAL outcome the hold
	 * no longer owns: a resolved run (a transfer succeeded / already succeeded /
	 * order already processed), a settled run whose sub-transfers failed (the
	 * engine has fired `spp_order_transfers_all_failed`, so the capped auto-retry
	 * machinery owns the order now), a transfer fully consumed by debt recovery,
	 * or the charge-not-in-platform-account backstop (nothing will ever transfer).
	 * NON-terminal — keep the hold: veto (`[]`), 'error' (charge id unresolvable),
	 * 'already_in_progress' (lock loss), and 'charge_not_succeeded' (handled by
	 * the F5 handoff before this is consulted).
	 */
	private function resultsIndicateReleasableOutcome( $results, bool $processed_noop = false ): bool {
		if ( $processed_noop ) {
			return true;
		}
		if ( ! is_array( $results ) || $results === [] ) {
			return false;
		}
		$releasable = [
			'success',
			'already_succeeded',
			'already_processed',
			'failed',
			'failed_permanent',
			'debt_fully_applied',
			'charge_not_in_platform_account',
		];
		foreach ( $results as $row ) {
			if ( is_array( $row ) && in_array( $row['status'] ?? '', $releasable, true ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------
	 *  Retry / Refund
	 * ------------------------------------------------------------- */

	public function addRetryOrderAction( array $actions, $order = null ): array {
		if ( ! $order ) {
			return $actions;
		}

		// Offer a retry where the transfer trigger actually fired (processing/
		// completed) OR — M5 late-charge recovery — on a CANCELLED/FAILED order
		// whose charge succeeded after the order was cancelled and so never re-
		// entered woocommerce_payment_complete. retryTransfers() applies the SAME
		// strict captured+unrefunded+succeeded payability guard the webhook uses
		// before paying out on a cancelled/failed order, so exposing the button
		// here opens no new double-pay surface.
		$status  = $order->get_status();
		$allowed = [ 'processing', 'completed', 'cancelled', 'failed' ];
		if ( ! in_array( $status, $allowed, true ) ) {
			return $actions;
		}

		// Delayed Transfers (PRO): hide the manual retry on an order whose transfer is
		// being HELD until Completed — clicking it would release the vendor payment
		// early. retryTransfers() also guards this, but suppressing the button avoids
		// presenting an action that would (correctly) no-op and confuse the merchant.
		if ( $status !== 'completed' && $order->get_meta( '_spp_pending_delayed_transfer', true ) ) {
			return $actions;
		}

		// 3.8.0 (F6): align the button with the now gateway-agnostic trigger
		// (handlePaymentComplete). The old `payment_method === 'stripe' ||
		// stripe_*` slug test left custom Stripe integrations (e.g. Autonami
		// 'eh_stripe_pay') WITHOUT a manual retry affordance even though the
		// 3.8.0 universal trigger DID process their order — a recovery gap when
		// a sub-transfer failed. Show the button on any order that (a) is not a
		// structurally un-splittable WooPayments order (mirrors the trigger's
		// isWooPaymentsOrder() skip in handlePaymentComplete) and (b) carries a
		// resolvable Stripe charge ref — the exact condition the trigger fires
		// on. resolveChargeIdForOrder() is called WITHOUT a secret key so this
		// admin-render check makes NO Stripe API call (the pi_ -> latest_charge
		// hop is skipped; the raw pi_/ch_/py_ ref still matches). Visibility
		// only: the retry execution path (retryTransfers) and its log-seeded
		// already_succeeded ledger are untouched, so no new double-pay surface.
		if ( $this->isWooPaymentsOrder( $order ) ) {
			return $actions;
		}

		$payment_method = $order->get_payment_method();
		$is_stripe_slug = ( $payment_method === 'stripe' || strpos( $payment_method, 'stripe_' ) === 0 );

		if ( $is_stripe_slug || $this->looksLikeStripeChargeRef( $this->resolveChargeIdForOrder( $order ) ) ) {
			$actions['spp_retry_transfers'] = __( 'Retry Split Pay Transfers', 'bsd-woo-stripe-connect-split-pay' );
		}

		return $actions;
	}

	/**
	 * Schedule an automatic, deduped Action Scheduler retry for an order whose transfers
	 * ALL failed. Hooked to `spp_order_transfers_all_failed` (never to a per-transfer
	 * failure) so it can never re-pay an already-succeeded destination. Attempts are
	 * capped per order (default 3); the manual order action remains the fallback. No-op
	 * if Action Scheduler isn't loaded.
	 *
	 * @param int $order_id WC order id (from spp_order_transfers_all_failed).
	 */
	public function scheduleAutoRetry( $order_id ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return; // Action Scheduler unavailable — manual retry still works.
		}
		$order_id = (int) $order_id;
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$max      = (int) apply_filters( 'spp_max_auto_retry_attempts', 3, $order_id );
		$attempts = (int) $order->get_meta( '_spp_auto_retry_attempts' );
		if ( $attempts >= $max ) {
			return; // Stop auto-retrying; leave it for a manual retry.
		}
		$pending = as_get_scheduled_actions(
			[
				'hook'     => 'spp_retry_transfer',
				'args'     => [ $order_id ],
				'group'    => 'spp',
				'status'   => 'pending',
				'claimed'  => false,
				'per_page' => 1,
			],
			'ids'
		);
		if ( ! empty( $pending ) ) {
			return; // One pending auto-retry per order (dedup across multiple failed sub-transfers).
		}
		$min_const = defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60;
		$delay     = (int) apply_filters( 'spp_auto_retry_delay', 5 * $min_const, $order_id, $attempts );
		as_schedule_single_action( time() + $delay, 'spp_retry_transfer', [ $order_id ], 'spp' );
	}

	/**
	 * Schedule a capped, deduped Action Scheduler recheck for an order whose delayed
	 * hold released before its async charge settled (handleOrderCompleted stamped
	 * the F5 marker on an already-Completed order). Unlike the pending→processing/
	 * completed F5 re-arm, nothing else automatically re-drives that order — see the
	 * registration comment in registerCoreHooks(). ACH settles in ~4 business days;
	 * 14 attempts × 6h covers that with margin. No-op without Action Scheduler (the
	 * admin banner + manual Retry action remain the fallback).
	 *
	 * @param int $order_id WC order id.
	 */
	private function scheduleSettlementRecheck( int $order_id ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$max      = (int) apply_filters( 'spp_max_settlement_recheck_attempts', 14, $order_id );
		$attempts = (int) $order->get_meta( '_spp_settlement_recheck_attempts' );
		if ( $attempts >= $max ) {
			return; // Give up on the timer; the banner + manual Retry remain.
		}
		if ( as_has_scheduled_action( 'spp_settlement_recheck', [ $order_id ], 'spp' ) ) {
			return; // One pending recheck per order.
		}
		$hour  = defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600;
		$delay = (int) apply_filters( 'spp_settlement_recheck_delay', 6 * $hour, $order_id, $attempts );
		as_schedule_single_action( time() + $delay, 'spp_settlement_recheck', [ $order_id ], 'spp' );
	}

	/**
	 * Action Scheduler callback for the settlement recheck. Re-drives the SAME
	 * handlePaymentComplete path as every other trigger, so the done-flag gate,
	 * per-order lock, succeeded-transfer ledger and stable idempotency keys all
	 * apply — a recheck can never double-pay. Still-unsettled charges re-schedule
	 * themselves (capped in scheduleSettlementRecheck).
	 *
	 * @param int $order_id WC order id.
	 */
	public function recheckPendingChargeSettlement( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		if ( empty( $order->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			return; // Resolved through another path (webhook, status change, retry).
		}
		$order->update_meta_data( '_spp_settlement_recheck_attempts', (int) $order->get_meta( '_spp_settlement_recheck_attempts' ) + 1 );
		$order->save();

		$this->handlePaymentComplete( (int) $order_id );

		$fresh = wc_get_order( (int) $order_id );
		if ( $fresh && ! empty( $fresh->get_meta( '_spp_pending_charge_settlement', true ) ) ) {
			$this->scheduleSettlementRecheck( (int) $order_id );
		}
	}

	/**
	 * Action Scheduler callback for the automatic retry — runs the same retry path
	 * as the manual order action, incrementing the per-order attempt counter first.
	 *
	 * @param int $order_id WC order id.
	 */
	public function retryTransfersById( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		$this->runRetryTransfers( $order, true );
	}

	/**
	 * Retry safety gate. For a CANCELLED/FAILED order (the M5 late-charge manual
	 * retry) and — since 3.8.1 — a REFUNDED order (the Action Scheduler auto-retry
	 * racing a refund), verify the charge is genuinely payable before
	 * retryTransfers() pays any vendor. Delegates to the ONE shared payability
	 * guard (LateChargeRecoveryHandler::chargeIsPayable) so every path enforces
	 * byte-identical rules: status==='succeeded' AND captured AND NOT refunded
	 * AND amount_refunded===0.
	 *
	 * Returns true (a no-op) for every other status, so processing/completed retries
	 * are completely unchanged. FAILS CLOSED — a missing gateway, key, charge ref, or
	 * any Stripe error returns false, so a doubtful charge is never paid out.
	 *
	 * @param \WC_Order $order
	 * @return bool True when the retry may proceed.
	 */
	private function cancelledRetryChargeIsPayable( \WC_Order $order ): bool {
		$status = $order->get_status();
		// 3.8.1: 'refunded' added — the Action Scheduler auto-retry could
		// otherwise pay vendors on an order fully refunded during the retry
		// delay (empty dedup ledger after an all-fail run). Routing refunded
		// orders through the shared payability guard fails closed: chargeIsPayable
		// requires NOT refunded AND amount_refunded === 0.
		if ( $status !== 'cancelled' && $status !== 'failed' && $status !== 'refunded' ) {
			return true; // Guard applies only to the cancelled/failed/refunded retry path.
		}

		$gateway = $this->resolveGatewayForOrder( $order );
		if ( ! $gateway ) {
			return false;
		}
		$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
		if ( empty( $secretKey ) ) {
			$secretKey = $gateway->getSecretKey();
		}
		if ( empty( $secretKey ) ) {
			return false;
		}

		// Resolve a charge id (hops pi_ -> latest_charge with the key). A ref that is
		// still a pi_ has no settled charge yet — not directly retrievable as a
		// charge, so treat as not payable (fail closed).
		$charge_id = $this->resolveChargeIdForOrder( $order, $secretKey );
		if ( ! $this->looksLikeStripeChargeRef( $charge_id ) || strpos( $charge_id, 'pi_' ) === 0 ) {
			return false;
		}

		$stripe = new \SplitPay\Core\StripeService( $secretKey );
		return \SplitPay\Integrations\WooCommerce\LateChargeRecoveryHandler::chargeIsPayable( $stripe, $charge_id );
	}

	public function retryTransfers( \WC_Order $order ): void {
		// A completed delayed order still belongs to its original release attempt.
		// Keep that attempt identity and the existing hold-marker cleanup together.
		if ( $order->get_status() === 'completed' && $order->get_meta( '_spp_pending_delayed_transfer', true ) ) {
			if ( ! apply_filters( 'spp_should_process_order_transfers', true, $order ) ) {
				$order->add_order_note(
					__( 'Split Pay: the manual transfer retry was declined by a site gate (spp_should_process_order_transfers) before any transfer was attempted. Nothing was sent to Stripe.', 'bsd-woo-stripe-connect-split-pay' )
				);
				return;
			}
			$this->handleOrderCompleted( $order->get_id() );
			return;
		}
		$this->runRetryTransfers( $order, false );
	}

	/**
	 * Execute a manual/automatic retry after winning the platform-state lock.
	 *
	 * Lock contention leaves every order flag, retry counter, and idempotency
	 * salt byte-identical, then queues this same operation for durable replay.
	 */
	private function runRetryTransfers(
		\WC_Order $order,
		bool $automatic,
		bool $retryInitialized = false,
		int $retryAttempt = 0,
		int $retryAutoAttempt = 0
	): void {
		$order_id = $order->get_id();

		if ( ! apply_filters( 'spp_should_process_order_transfers', true, $order ) ) {
			if ( ! $automatic ) {
				// 3.8.4 — a manual "Retry Split Pay Transfers" that a site gate declines
				// used to return silently, leaving no trace of the click. Say so; the
				// gate itself (marketplace veto, site companion, custom code) owns the
				// reason. Nothing was sent to Stripe on this path.
				$order->add_order_note(
					__( 'Split Pay: the manual transfer retry was declined by a site gate (spp_should_process_order_transfers) before any transfer was attempted. Nothing was sent to Stripe.', 'bsd-woo-stripe-connect-split-pay' )
				);
			}
			return;
		}

		// Delayed Transfers (PRO): a manual or auto retry must NEVER release a held
		// transfer early. While the order is still pre-Completed with the hold feature
		// on, re-stamp the pending marker and bail — the transfer releases only via
		// handleOrderCompleted on the Completed transition (same gate as
		// handlePaymentComplete:381). Without this, clicking "Retry Split Pay
		// Transfers" on a held, still-Processing order would pay the vendor immediately.
		if ( $this->shouldDelayTransfer( $order ) ) {
			$this->stampDelayedTransfer( $order );
			return;
		}

		$platformLockAcquire = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire';
		$platformLockRelease = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release';
		$platformStateLocked = false;
		if ( function_exists( $platformLockAcquire ) && function_exists( $platformLockRelease ) ) {
			if ( ! $platformLockAcquire( 10 ) ) {
				$order->add_order_note(
					'Split Pay: platform settings are being updated, so this retry made no changes and sent no transfer. It remains retryable.'
				);
				$this->throwIfDeferredReplay(
					'Split Pay retry remains retryable because platform settings are being updated.'
				);
				$this->requireDeferredMoneyOperationQueued(
					$order,
					'retry',
					[
						'automatic'          => $automatic ? 1 : 0,
						'retry_initialized'  => $retryInitialized ? 1 : 0,
						'retry_attempt'      => $retryAttempt,
						'retry_auto_attempt' => $retryAutoAttempt,
					]
				);
				return;
			}
			$platformStateLocked = true;
		}

		try {
			// M5 late-charge recovery: the manual Retry action is now offered on
			// CANCELLED/FAILED orders (addRetryOrderAction). Before paying a vendor on
			// such an order, apply the SAME strict payability guard the webhook path
			// uses — require a captured, unrefunded, succeeded charge. The guard is a
			// no-op for processing/completed retries (existing behaviour unchanged) and
			// FAILS CLOSED, so a voided/refunded/uncaptured charge on a cancelled order
			// can never be paid out via a manual retry. Runs BEFORE any meta mutation so
			// an aborted retry leaves the order untouched.
			if ( ! $this->cancelledRetryChargeIsPayable( $order ) ) {
				$order->add_order_note(
				__( 'Split Pay: Retry aborted — this cancelled/failed order has no captured, unrefunded, succeeded Stripe charge available to split.', 'bsd-woo-stripe-connect-split-pay' )
				);
				return;
			}

			$gateway = $this->resolveGatewayForOrder( $order );
			if ( ! $gateway ) {
				$order->add_order_note(
				__( 'Split Pay: Cannot retry transfers -- no active gateway found.', 'bsd-woo-stripe-connect-split-pay' )
				);
				$this->throwIfDeferredReplay(
					'Split Pay could not resolve a Stripe gateway for deferred WooCommerce retry.'
				);
				return;
			}

			$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
			if ( empty( $secretKey ) ) {
				$secretKey = $gateway->getSecretKey();
			}
			if ( empty( $secretKey ) ) {
				$order->add_order_note(
				__( 'Split Pay: Cannot retry transfers -- API key not configured.', 'bsd-woo-stripe-connect-split-pay' )
				);
				$this->throwIfDeferredReplay(
					'Split Pay platform key is unavailable for deferred WooCommerce retry.'
				);
				return;
			}

			$charge_id = $this->resolveChargeIdForOrder( $order, $secretKey );
			if ( ! $this->looksLikeStripeChargeRef( $charge_id ) || strpos( $charge_id, 'pi_' ) === 0 ) {
				$order->add_order_note(
				__( 'Split Pay: Could not retry -- no Stripe charge found for this order.', 'bsd-woo-stripe-connect-split-pay' )
				);
				$this->throwIfDeferredReplay(
					'Split Pay could not resolve the Stripe charge for deferred WooCommerce retry.'
				);
				return;
			}

			// Build the exact engine that will process this retry before mutating
			// retry state. Construction is local-only; no Stripe request occurs here.
			$stripe         = new \SplitPay\Core\StripeService( $secretKey );
			$adapter        = new WCOrderAdapter( $order );
			$logger         = new \SplitPay\Core\TransferLogger();
			$connectedAccts = new \SplitPay\Core\ConnectedAccounts();
			$engine         = new \SplitPay\Core\TransferEngine( $stripe, $logger, $connectedAccts );
			$expectedAttempt  = $retryAttempt >= 1 ? $retryAttempt : null;
			$expectedAutoRuns = $automatic && $retryAutoAttempt > 0 ? $retryAutoAttempt : null;
			try {
				$pendingJournalAttempt = $engine->pendingWooTransferJournalAttempt( $adapter );
				if ( $pendingJournalAttempt > 0 ) {
					if ( null !== $expectedAttempt && $expectedAttempt !== $pendingJournalAttempt ) {
						throw new \SplitPay\Core\DeferredMoneyOperationException(
							'Split Pay found a pending provider operation for a different retry generation.'
						);
					}
					$expectedAttempt = $pendingJournalAttempt;
				} elseif ( 1 === $expectedAttempt ) {
					throw new \SplitPay\Core\DeferredMoneyOperationException(
						'Split Pay could not prove the pending first-generation provider operation.'
					);
				}
			} catch ( \Throwable $e ) {
				$this->requireDeferredMoneyOperationQueued(
					$order,
					'retry',
					array(
						'automatic'          => $automatic ? 1 : 0,
						'retry_initialized'  => $retryInitialized ? 1 : 0,
						'retry_attempt'      => (int) $expectedAttempt,
						'retry_auto_attempt' => (int) $expectedAutoRuns,
					),
					$e
				);
				return;
			}

			if ( ! $retryInitialized ) {
				// Advance missing/a1 to a2 and durably initialize retry state before
				// entering the engine. A failed write/readback reaches no Stripe/provider
				// write; charge/payability reads may already have occurred above.
				try {
					if ( $pendingJournalAttempt > 0 ) {
						// Resume the journal's exact generation, including an original a1.
						// Writing the same normalized value makes retry detection durable but
						// never allocates a fresh provider key past an ambiguous request.
						$refreshedOrder = wc_get_order( $order_id );
						if ( ! ( $refreshedOrder instanceof \WC_Order ) ) {
							throw new \RuntimeException( 'fresh WooCommerce order was unavailable for pending recovery' );
						}
						$currentAttempt = (int) $this->readOrderMetaOrThrow( $refreshedOrder, '_spp_idem_attempt' );
						$currentAttempt = $currentAttempt >= 1 ? $currentAttempt : 1;
						if ( $currentAttempt !== $expectedAttempt ) {
							throw new \RuntimeException( 'pending provider operation did not match the durable retry generation' );
						}
						$order = $refreshedOrder;
						$order->update_meta_data( '_spp_idem_attempt', (string) $expectedAttempt );
					} else {
						$reservedAttempt = $expectedAttempt;
						$attemptSalt     = $engine->bumpAttemptSaltForReservation( $adapter, $reservedAttempt, $expectedAttempt );
						if ( (int) substr( $attemptSalt, 1 ) !== $expectedAttempt ) {
							throw new \RuntimeException( 'retry-key allocator returned an unexpected generation' );
						}
						$refreshedOrder = wc_get_order( $order_id );
						if ( ! ( $refreshedOrder instanceof \WC_Order )
							|| (int) $this->readOrderMetaOrThrow( $refreshedOrder, '_spp_idem_attempt' ) !== $expectedAttempt ) {
							throw new \RuntimeException( 'fresh WooCommerce order readback did not match the saved retry key' );
						}
						$order = $refreshedOrder;
					}

					if ( $automatic ) {
						if ( null === $expectedAutoRuns ) {
							$expectedAutoRuns = (int) $this->readOrderMetaOrThrow( $order, '_spp_auto_retry_attempts' ) + 1;
						}
						$order->update_meta_data( '_spp_auto_retry_attempts', $expectedAutoRuns );
					}
					$order->delete_meta_data( 'is_transfer_process_done' );
					$order->delete_meta_data( 'spp_has_failed_transfers' );
					$saved = $order->save();
					if ( false === $saved ) {
						throw new \RuntimeException( 'WooCommerce returned false while saving retry state' );
					}

					$retryStateOrder = wc_get_order( $order_id );
					if ( ! ( $retryStateOrder instanceof \WC_Order )
						|| (int) $this->readOrderMetaOrThrow( $retryStateOrder, '_spp_idem_attempt' ) !== $expectedAttempt
						|| ! empty( $this->readOrderMetaOrThrow( $retryStateOrder, 'is_transfer_process_done' ) )
						|| ! empty( $this->readOrderMetaOrThrow( $retryStateOrder, 'spp_has_failed_transfers' ) )
						|| ( null !== $expectedAutoRuns
							&& (int) $this->readOrderMetaOrThrow( $retryStateOrder, '_spp_auto_retry_attempts' ) !== $expectedAutoRuns ) ) {
						throw new \RuntimeException( 'fresh WooCommerce order readback did not match the saved retry state' );
					}
					$order   = $retryStateOrder;
					$adapter = new WCOrderAdapter( $order );
				} catch ( \Throwable $e ) {
					$order->add_order_note(
						__( 'Split Pay: Retry was not started because its safety state could not be saved. Nothing was transferred; please retry.', 'bsd-woo-stripe-connect-split-pay' )
					);
					$this->log( 'Transfer retry safety-state persistence failed for order ' . $order_id . ': ' . $e->getMessage() );
					$this->requireDeferredMoneyOperationQueued(
						$order,
						'retry',
						array(
							'automatic'          => $automatic ? 1 : 0,
							'retry_initialized'  => 0,
							'retry_attempt'      => (int) $expectedAttempt,
							'retry_auto_attempt' => (int) $expectedAutoRuns,
						),
						$e
					);
					return;
				}

				$order->add_order_note(
				__( 'Split Pay: Transfer retry initiated. The plugin will re-attempt transfers for this order.', 'bsd-woo-stripe-connect-split-pay' )
				);
				$retryInitialized = true;
				$retryAttempt     = (int) $expectedAttempt;
				$retryAutoAttempt = (int) $expectedAutoRuns;
			}

			// An initialized replay must prove that the exact reserved salt (and,
			// when present, automatic-counter target) is still durable before the
			// engine can reach a provider write. Old 3.8.4 queue payloads omitted the
			// numeric targets; for those, adopt the freshly read durable values without
			// allocating a new generation.
			try {
				$retryStateOrder = wc_get_order( $order_id );
				if ( ! ( $retryStateOrder instanceof \WC_Order ) ) {
					throw new \RuntimeException( 'fresh WooCommerce retry order was unavailable' );
				}
				$durableAttempt = (int) $this->readOrderMetaOrThrow( $retryStateOrder, '_spp_idem_attempt' );
				if ( $durableAttempt < 1 || ( $retryAttempt >= 1 && $durableAttempt !== $retryAttempt ) ) {
					throw new \RuntimeException( 'durable retry key did not match the initialized generation' );
				}
				$durableAutoRuns = $automatic
					? (int) $this->readOrderMetaOrThrow( $retryStateOrder, '_spp_auto_retry_attempts' )
					: 0;
				if ( $automatic && $retryAutoAttempt > 0 && $durableAutoRuns !== $retryAutoAttempt ) {
					throw new \RuntimeException( 'durable automatic-retry counter did not match the initialized generation' );
				}
				$order            = $retryStateOrder;
				$adapter          = new WCOrderAdapter( $order );
				$retryAttempt     = $durableAttempt;
				$retryAutoAttempt = $durableAutoRuns;
			} catch ( \Throwable $e ) {
				$order->add_order_note(
					__( 'Split Pay: Retry was not started because its saved retry key could not be verified. Nothing was transferred; please retry.', 'bsd-woo-stripe-connect-split-pay' )
				);
				$this->requireDeferredMoneyOperationQueued(
					$order,
					'retry',
					array(
						'automatic'          => $automatic ? 1 : 0,
						'retry_initialized'  => 1,
						'retry_attempt'      => $retryAttempt,
						'retry_auto_attempt' => $retryAutoAttempt,
					),
					$e
				);
				return;
			}

			try {
				$results = $engine->processTransfers( $adapter, $gateway, 'woocommerce', $charge_id );
			} catch ( \SplitPay\Core\DeferredMoneyOperationException $e ) {
				$this->requireDeferredMoneyOperationQueued(
					$order,
					'retry',
					[
						'automatic'          => $automatic ? 1 : 0,
						'retry_initialized'  => 1,
						'retry_attempt'      => $retryAttempt,
						'retry_auto_attempt' => $retryAutoAttempt,
					],
					$e
				);
				return;
			} catch ( \Throwable $e ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s = error message from the failed transfer retry. */
						__( 'Split Pay: Transfer retry failed: %s', 'bsd-woo-stripe-connect-split-pay' ),
						$e->getMessage()
					)
				);
				$this->log( 'Transfer retry failed for order ' . $order_id . ': ' . $e->getMessage() );
				// Retry initialization cleared the failure marker before the
				// engine ran. An unexpected extension/engine exception proves
				// no successful batch outcome, so restore the visible manual
				// recovery state. Do not auto-schedule here: the exception may
				// have followed an ambiguous provider write.
				$order->update_meta_data( 'spp_has_failed_transfers', '1' );
				$order->save();
				if ( $this->deferredReplayActive ) {
					throw $e;
				}
				return;
			}

			if ( $this->resultsIndicatePlatformDeferral( $results ) ) {
				$this->requireDeferredMoneyOperationQueued(
					$order,
					'retry',
					[
						'automatic'          => $automatic ? 1 : 0,
						'retry_initialized'  => 1,
						'retry_attempt'      => $retryAttempt,
						'retry_auto_attempt' => $retryAutoAttempt,
					]
				);
				return;
			}

			if ( $this->resultsIndicateRetryCeilingUnverified( $results ) ) {
				$order->update_meta_data( 'spp_has_failed_transfers', '1' );
				$order->save();
				return;
			}

			// The done flag is the engine's authoritative batch outcome: successful,
			// already-paid, no-op, and permanent-failure runs set it; an ordinary
			// retryable all-fail run intentionally leaves it unset. Keep that failure
			// visible and retryable instead of clearing its marker above and then
			// writing a misleading "completed" note.
			if ( ! $adapter->isTransferProcessedFresh() ) {
				$order->update_meta_data( 'spp_has_failed_transfers', '1' );
				$order->save();
				return;
			}

			$order->add_order_note(
				__( 'Split Pay: Transfer retry completed. Check order notes above for individual transfer results.', 'bsd-woo-stripe-connect-split-pay' )
			);
		} finally {
			if ( $platformStateLocked ) {
				$platformLockRelease();
			}
		}
	}

	/**
	 * Internal dispatcher target for secret-free deferred money payloads.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function retryDeferredMoneyOperation( array $payload ): void {
		$payload = \SplitPay\Core\DeferredMoneyOperationScheduler::normalizePayload( $payload );
		if ( null === $payload || 'woocommerce' !== $payload['integration'] ) {
			return;
		}

		$order = wc_get_order( (int) $payload['order_id'] );
		if ( ! $order instanceof \WC_Order ) {
			throw new \RuntimeException( 'Split Pay could not rehydrate the WooCommerce order for deferred recovery.' );
		}

		$this->deferredReplayActive = true;
		try {
			switch ( $payload['kind'] ) {
				case 'transfer':
					if ( ! empty( $order->get_meta( '_spp_pending_delayed_transfer', true ) ) ) {
						$this->handleOrderCompleted( (int) $payload['order_id'] );
					} else {
						$this->handlePaymentComplete( (int) $payload['order_id'] );
					}
					return;

				case 'retry':
					$this->runRetryTransfers(
						$order,
						! empty( $payload['automatic'] ),
						! empty( $payload['retry_initialized'] ),
						(int) ( $payload['retry_attempt'] ?? 0 ),
						(int) ( $payload['retry_auto_attempt'] ?? 0 )
					);
					return;

				case 'refund':
					$this->handleRefundInternal(
						(int) $payload['order_id'],
						(int) $payload['refund_id'],
						true
					);
					return;

				case 'engine_refund':
					$this->retryDeferredEngineRefund( $order, $payload );
					return;
			}
		} finally {
			$this->deferredReplayActive = false;
		}
	}

	/**
	 * 3.8.7: a refund replay that ran out while the order is still held, with no transfer plan and no
	 * transfer. Its refund is deducted at release, so there is nothing incomplete to report.
	 *
	 * @param array<string,mixed> $payload Normalized secret-free payload.
	 */
	private function isHeldRefundWithNothingSent( array $payload, \WC_Order $order ): bool {
		if ( 'refund' !== $payload['kind']
			|| empty( $order->get_meta( '_spp_pending_delayed_transfer', true ) )
			|| ! empty( $order->get_meta( '_spp_transfer_attempt_manifest_v1', true ) )
			|| ! empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
			return false;
		}
		try {
			return array() === ( new \SplitPay\Core\TransferLogger() )->getTransfersByOrderIdStrict( (int) $order->get_id(), 'woocommerce' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Persist one operator-visible note when bounded automatic recovery ends.
	 *
	 * The marker deduplicates scheduler redelivery only; it is deliberately not a
	 * completion marker and never suppresses a later manual retry.
	 *
	 * @param array<string,mixed> $payload Normalized secret-free payload.
	 */
	public function onDeferredMoneyOperationExhausted( array $payload ): void {
		$payload = \SplitPay\Core\DeferredMoneyOperationScheduler::normalizePayload( $payload );
		if ( null === $payload || 'woocommerce' !== $payload['integration'] ) {
			return;
		}

		$order = wc_get_order( (int) $payload['order_id'] );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$attentionMarker = '_spp_deferred_attention_' . substr(
			hash( 'sha256', (string) $payload['operation_id'] ),
			0,
			32
		);
		if ( ! empty( $order->get_meta( $attentionMarker, true ) ) ) {
			return;
		}

		$order->add_order_note(
			$this->isHeldRefundWithNothingSent( $payload, $order )
				? __( 'Split Pay: this refund was recorded while the order\'s transfers were held, so nothing had been sent to reverse. It will be deducted from the transfers when the order is marked Completed.', 'bsd-woo-stripe-connect-split-pay' )
				: __( 'Split Pay: automatic recovery could not be queued or its bounded retries were exhausted. The money operation remains incomplete; retry it manually after platform settings are stable.', 'bsd-woo-stripe-connect-split-pay' )
		);
		$order->update_meta_data( $attentionMarker, '1' );
		$order->save();
	}

	/**
	 * Replay a TransferEngine refund/dispute/async-failure reversal.
	 *
	 * @param \WC_Order          $order
	 * @param array<string,mixed> $payload
	 */
	private function retryDeferredEngineRefund( \WC_Order $order, array $payload ): void {
		$completionMeta = is_array( $payload['completion_meta'] ?? null )
			? $payload['completion_meta']
			: array();
		$adapter = new WCOrderAdapter( $order );
		$moneyCompletionMeta = array_values( array_filter( $completionMeta, [ $this, 'isMoneyCompletionMeta' ] ) );
		$completionStatus = empty( $moneyCompletionMeta )
			? 'absent'
			: \SplitPay\Core\TransferEngine::resolveLegacyMoneyCompletion(
				$adapter,
				'woocommerce',
				(string) $payload['operation_id'],
				$moneyCompletionMeta
			);
		if ( $completionStatus === 'legacy_completed' ) {
			foreach ( $completionMeta as $key ) {
				if ( ! $this->isMoneyCompletionMeta( (string) $key ) ) {
					$this->persistOrderMetaOrThrow( $order, (string) $key, '1' );
				}
			}
			return;
		}
		$cancellationStatus = \SplitPay\Core\TransferEngine::refundCancellationStatus(
			$adapter,
			'woocommerce',
			null,
			(string) $payload['operation_id']
		);
		if ( $cancellationStatus === 'resolved' ) {
			foreach ( $completionMeta as $key ) {
				if ( ! $this->isMoneyCompletionMeta( (string) $key ) ) {
					$this->persistOrderMetaOrThrow( $order, (string) $key, '1' );
				}
			}
			return;
		}

		$gateway = $this->resolveGatewayForOrder( $order );
		if ( ! $gateway ) {
			$order->add_order_note( 'Split Pay: deferred reversal could not resume because no active Stripe gateway was found.' );
			throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay could not resolve a Stripe gateway for deferred WooCommerce reversal.' );
		}
		$secretKey = method_exists( $gateway, 'getTransferSecretKey' ) ? $gateway->getTransferSecretKey() : '';
		if ( '' === $secretKey ) {
			$secretKey = (string) $gateway->getSecretKey();
		}
		if ( '' === $secretKey ) {
			$order->add_order_note( 'Split Pay: deferred reversal could not resume because the platform key is unavailable.' );
			throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay platform key is unavailable for deferred WooCommerce reversal.' );
		}

		try {
			$stripe = new \SplitPay\Core\StripeService( $secretKey );
			$engine = new \SplitPay\Core\TransferEngine(
				$stripe,
				new \SplitPay\Core\TransferLogger(),
				new \SplitPay\Core\ConnectedAccounts()
			);
			$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				(float) $payload['refund_total'],
				(float) $payload['order_total'],
				'woocommerce',
				null,
				null,
				(string) $payload['operation_id'],
				$legacyCompletionMarkerPresent
			);
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
			$order->add_order_note( 'Split Pay: the reversal remains incomplete and retryable with the same idempotency identity.' );
			throw $exception;
		} catch ( \Throwable $exception ) {
			$order->add_order_note( 'Split Pay: deferred reversal failed — ' . $exception->getMessage() );
			$this->log( 'Deferred reversal failed for order ' . $order->get_id() . ': ' . $exception->getMessage() );
			throw $exception;
		}

		// Money-scoped proof must be durable before delivery/event markers. If an
		// event-marker write then fails, replay observes completed money and only
		// repairs bookkeeping; it never calls the provider again.
		$orderedCompletionMeta = array_merge(
			array_values( array_filter( $completionMeta, [ $this, 'isMoneyCompletionMeta' ] ) ),
			array_values( array_filter(
				$completionMeta,
				fn( $key ): bool => ! $this->isMoneyCompletionMeta( (string) $key )
			) )
		);
		foreach ( $orderedCompletionMeta as $key ) {
			$value = $this->isMoneyCompletionMeta( (string) $key ) ? 'journal-v2' : '1';
			$this->persistOrderMetaOrThrow( $order, (string) $key, $value );
		}
	}

	/**
	 * 3.8.7 (opt-in "Split product shipping by shipping class", PRO): at checkout, save what the order's
	 * shipping charged each shipping class (WCOrderAdapter::shippingClassCharges()) so per-product
	 * shipping transfers follow it. Off, unlicensed or not reproducible: nothing is saved and the order
	 * keeps the quantity split. Never rewritten once a transfer plan exists.
	 *
	 * @param \WC_Order $order
	 */
	public function recordShippingClassCharges( $order ): void {
		if ( ! $order instanceof \WC_Order || '' !== (string) $order->get_meta( '_spp_transfer_attempt_manifest_v1', true ) ) {
			return;
		}
		$record = null;
		if ( get_option( 'spp_shipping_class_split', '0' ) === '1' && $this->isPremium() ) {
			try {
				$record = WCOrderAdapter::shippingClassCharges( $order );
			} catch ( \Throwable $e ) {
				// Not reproducible: $record stays null.
			}
		}
		if ( null !== $record ) {
			$order->update_meta_data( WCOrderAdapter::SHIPPING_CLASS_CHARGES_META, $record );
			$order->save_meta_data();
		} elseif ( '' !== $order->get_meta( WCOrderAdapter::SHIPPING_CLASS_CHARGES_META, true ) ) {
			$order->delete_meta_data( WCOrderAdapter::SHIPPING_CLASS_CHARGES_META ); // A retried checkout no longer qualifies.
			$order->save_meta_data();
		}
	}

	public function handleRefund( int $order_id, int $refund_id ): void {
		$this->handleRefundInternal( $order_id, $refund_id, false );
	}

	/**
	 * Execute a WooCommerce refund, optionally as a durable scheduler replay.
	 */
	private function handleRefundInternal( int $order_id, int $refund_id, bool $deferred_replay ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund ) {
			if ( $deferred_replay ) {
				throw new \RuntimeException( 'Split Pay could not rehydrate the WooCommerce refund for deferred recovery.' );
			}
			return;
		}
		$refundTotal = abs( (float) $refund->get_total() );
		$orderTotal = abs( (float) $order->get_total() );
		if ( $refundTotal <= 0 || $orderTotal <= 0 ) {
			return;
		}
		$completionMeta = '_spp_refund_reversal_handled_' . $refund_id;
		// 3.8.5: a refund made before the order's first transfer was already
		// excluded from it (WCOrderAdapter), so there is nothing to reverse; later
		// refunds are measured against what remained when the transfer was made.
		// Reload the order's meta first: a release running in another request may
		// have just saved that list, and the line map below reads the same object.
		if ( method_exists( $order, 'read_meta_data' ) ) {
			$order->read_meta_data( true );
		}
		$preTransferRefundIds = WCOrderAdapter::storedPreTransferRefundIds( $order );
		if ( in_array( $refund_id, $preTransferRefundIds, true ) ) {
			return;
		}
		if ( $preTransferRefundIds !== [] ) {
			$orderTotal -= WCOrderAdapter::refundBasis( $order, $preTransferRefundIds )['total'];
			if ( $orderTotal <= 0 ) {
				return;
			}
		}
		$adapter = new WCOrderAdapter( $order );
		try {
			$completionStatus = \SplitPay\Core\TransferEngine::resolveLegacyWooRefundCompletion( $adapter, $refund_id );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $error ) {
			if ( $deferred_replay ) {
				throw $error;
			}
			$this->requireDeferredMoneyOperationQueued(
				$order,
				'refund',
				array( 'refund_id' => $refund_id ),
				$error
			);
			return;
		}
		if ( $completionStatus === 'legacy_completed' ) {
			return;
		}
		$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';

		$gateway = $this->resolveGatewayForOrder( $order );
		if ( ! $gateway ) {
			if ( $deferred_replay ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay could not resolve a Stripe gateway for deferred WooCommerce refund recovery.' );
			}
			$this->requireDeferredMoneyOperationQueued( $order, 'refund', array( 'refund_id' => $refund_id ) );
			return;
		}
		try {
			$secretKey = method_exists( $gateway, 'getTransferSecretKey' )
				? trim( (string) $gateway->getTransferSecretKey() )
				: '';
			if ( $secretKey === '' ) {
				$secretKey = trim( (string) $gateway->getSecretKey() );
			}
			if ( $secretKey === '' ) {
				throw new \SplitPay\Core\DeferredMoneyOperationException( 'Split Pay platform key is unavailable for WooCommerce refund recovery.' );
			}
			$lineMap = \SplitPay\Core\TransferEngine::buildLineRefundMapWithSequentialCumulative(
				$refund,
				$order,
				(string) $order->get_meta( '_spp_global_calculation_mode', true ) === 'sequential'
			);
			$engine = new \SplitPay\Core\TransferEngine(
				new \SplitPay\Core\StripeService( $secretKey ),
				new \SplitPay\Core\TransferLogger(),
				new \SplitPay\Core\ConnectedAccounts()
			);
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				$refundTotal,
				$orderTotal,
				'woocommerce',
				$refund_id,
				$lineMap,
				null,
				$legacyCompletionMarkerPresent
			);
			$this->persistOrderMetaOrThrow( $order, $completionMeta, 'journal-v2' );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $error ) {
			if ( $deferred_replay ) {
				throw $error;
			}
			$this->requireDeferredMoneyOperationQueued(
				$order,
				'refund',
				array( 'refund_id' => $refund_id ),
				$error
			);
		}
	}


	/* ---------------------------------------------------------------
	 *  Product data tabs
	 * ------------------------------------------------------------- */

	public function addProductDataTab( array $tabs ): array {
		/**
		 * Filter the CSS classes applied to the Split Pay product data tab in
		 * the WooCommerce product editor. Defaults to show_if_<type> for every
		 * product type WooCommerce knows except grouped and external (bookings,
		 * events, courses, ...); see spp_product_tab_default_classes().
		 *
		 * Add or remove show_if_<type> classes to change which product types
		 * show the tab.
		 *
		 * @since 3.7.0
		 *
		 * @param string[]              $classes  Default tab CSS classes.
		 * @param WooCommerceIntegration $this    The integration instance.
		 */
		$defaults = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_tab_default_classes' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_tab_default_classes()
			: [ 'show_if_simple', 'show_if_variable' ];
		$classes  = apply_filters( 'spp_product_data_tab_classes', $defaults, $this );

		$tabs['stripe-connect-split-pay-tab'] = [
			'label'  => __( 'Split Pay Plugin', 'bsd-woo-stripe-connect-split-pay' ),
			'target' => 'stripe_connect_split_pay_product_data',
			// Defensive: third-party filters on spp_product_data_tab_classes may
			// return non-array; the filter contract is effectively mixed.
			'class'  => is_array( $classes ) ? array_values( $classes ) : $defaults,
		];
		return $tabs;
	}

	public function renderProductDataFields(): void {
		if ( defined( 'SPP_PLUGIN_DIR' ) ) {
			if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire' )
				|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
				echo '<p>' . esc_html__( 'Split Pay product settings are being updated. Reload this product in a moment.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
				return;
			}
			try {
				ob_start();
				require SPP_PLUGIN_DIR . '/includes/admin/partials/bsd-simple-product-table.php';
				$html = ob_get_clean();
			} finally {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_release();
			}
			// Trusted template markup (form fields); its dynamic values are escaped
			// at the point of output inside the partial. It contains
			// <select>/<option>/<input> that wp_kses_post() would strip and break
			// the product editor, so the assembled output is already safe.
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public function saveProductDataFields( int $post_id ): void {
		// Nonce verification is performed upstream by WooCommerce in
		// WC_AJAX::save_product_meta() and WC_Meta_Box_Product_Data::save(),
		// both of which check the woocommerce_save_data nonce before firing the
		// woocommerce_process_product_meta action that calls this method.
		//
		// 3.7.4 form-presence gate (sc-7216). See the long-form comment on
		// BSD_SCSP_Main_Plugin::bsd_product_data_fields_save() in
		// includes/class-bsd-split-pay-stripe-connect-woo.php. The namespaced
		// WCProductAdapter::saveProductSplitPaySettings() is safer than the
		// legacy handler (it never writes when $_POST is null for the array
		// field), BUT it still calls delete_post_meta() on $types / $ship_types
		// being empty(), which fires for both "intentional clear" and
		// "field absent from $_POST". Adding the marker gate here makes both
		// handlers behave identically: if our tab didn't render, neither
		// handler touches the meta. Belt-and-suspenders consistent.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['bsd_spp_product_tab_rendered'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$adapter  = new WCProductAdapter();
		$settings = $this->extractProductSettingsFromPost( $post_id );
		$spp_product_accounts_touched = isset( $_POST['bsd_spp_product_accounts_touched'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['bsd_spp_product_accounts_touched'] ) );
		if ( null === $settings['connected_accounts'] ) {
			if ( ! $spp_product_accounts_touched ) {
				return;
			}
			$settings['connected_accounts'] = array();
		}
		if (
			class_exists( '\SplitPay\Core\ReadinessEvaluator' )
			&& \SplitPay\Core\ReadinessEvaluator::hasNewInactiveProductRecipient(
				$settings['connected_accounts'],
				$post_id
			)
		) {
			return;
		}
		$generation = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_posted_generation' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_posted_generation()
			: '';
		if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_direct_authorize' )
			|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_authorize( $generation ) ) {
			return;
		}
		$saved = true;
		try {
			$adapter->saveProductSplitPaySettings( $post_id, $settings );
		} catch ( \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsWriteRestoredException $error ) {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_error_notice(
				__( 'Split Pay could not save those recipient settings, so the previous settings were restored.', 'bsd-woo-stripe-connect-split-pay' )
			);
		} catch ( \Throwable $error ) {
			$saved = false;
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_error_notice(
				__( 'Split Pay could not verify those recipient settings. Review the product before processing new orders.', 'bsd-woo-stripe-connect-split-pay' )
			);
		}
		\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_complete( $saved );
	}

	public function renderVariableProductFields( int $loop, array $variation_data, \WP_Post $variation ): void {
		if ( defined( 'SPP_PLUGIN_DIR' ) ) {
			if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire' )
				|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
				echo '<p>' . esc_html__( 'Split Pay variation settings are being updated. Reload this product in a moment.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
				return;
			}
			try {
				ob_start();
				require SPP_PLUGIN_DIR . '/includes/admin/partials/bsd-variable-product-table.php';
				$html = ob_get_clean();
			} finally {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_release();
			}
			// Trusted template markup (form fields); its dynamic values are escaped
			// at the point of output inside the partial. It contains
			// <select>/<option>/<input> that wp_kses_post() would strip and break
			// the product editor, so the assembled output is already safe.
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public function saveVariableProductFields( int $variation_id, int $i ): void {
		// 3.7.4 form-presence gate per variation (sc-7216). The variation save
		// hook receives a $_POST that holds every variation's fields keyed by
		// $variation_id. If our partial didn't render for THIS variation
		// (because the SPP tab wasn't expanded for it, or the per-variation
		// fields didn't survive max_input_vars truncation), the marker is
		// absent for that id and we leave the variation's SPP meta alone.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['bsd_spp_variation_tab_rendered'][ $variation_id ] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$adapter  = new WCProductAdapter();
		$settings = $this->extractVariationSettingsFromPost( $variation_id );
		$spp_variation_accounts_touched = isset( $_POST['bsd_spp_variation_accounts_touched'][ $variation_id ] ) && '1' === sanitize_text_field( wp_unslash( $_POST['bsd_spp_variation_accounts_touched'][ $variation_id ] ) );
		if ( null === $settings['connected_accounts'] ) {
			if ( ! $spp_variation_accounts_touched ) {
				return;
			}
			$settings['connected_accounts'] = array();
		}
		if (
			class_exists( '\SplitPay\Core\ReadinessEvaluator' )
			&& \SplitPay\Core\ReadinessEvaluator::hasNewInactiveProductRecipient(
				$settings['connected_accounts'],
				$variation_id
			)
		) {
			return;
		}
		$generation = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_posted_generation' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_posted_generation()
			: '';
		if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_direct_authorize' )
			|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_authorize( $generation ) ) {
			return;
		}
		$saved = true;
		try {
			$adapter->saveProductSplitPaySettings( $variation_id, $settings );
		} catch ( \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsWriteRestoredException $error ) {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_error_notice(
				__( 'Split Pay could not save those variation settings, so the previous settings were restored.', 'bsd-woo-stripe-connect-split-pay' )
			);
		} catch ( \Throwable $error ) {
			$saved = false;
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_error_notice(
				__( 'Split Pay could not verify those variation settings. Review the product before processing new orders.', 'bsd-woo-stripe-connect-split-pay' )
			);
		}
		\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_complete( $saved );
	}

	/**
	 * V11 (3.8.1): apply a variable product's PRODUCT-LEVEL Split Pay card to its
	 * variations as a SAVE-TIME COPY-DOWN.
	 *
	 * The product-level card (rendered on the Split Pay tab for variable products —
	 * see includes/admin/partials/bsd-simple-product-table.php) persists its values
	 * under DEDICATED `_bsd_spp_varlevel_*` meta keys, which the runtime transfer
	 * path NEVER reads. On save this method copies those values DOWN into the
	 * per-variation runtime meta (`_bsd_spscwt_*` / `_stripe_connect_split_pay_*` /
	 * `_bsd_prod_shipping_*`) ONLY for variations that carry no connected account of
	 * their own. A variation that already has its own split (configured under the
	 * Variations tab) is left ENTIRELY untouched — the per-variation override always
	 * wins and an existing per-variation value is never overwritten.
	 *
	 * Because the copy writes the exact same per-variation meta shape a normal
	 * variation save produces (a row-0 array), the transfer/money resolution code is
	 * completely unchanged: it simply finds per-variation meta that arrived
	 * pre-populated. When the product-level account is empty AND none was stored
	 * before, this method writes nothing at all, so stores that never use the card
	 * are byte-identical to pre-3.8.1.
	 *
	 * Bound to woocommerce_process_product_meta in registerCoreHooks() (see the
	 * note there for why it lives on a core hook rather than the admin-UI binding).
	 *
	 * @param int $post_id The saved product id.
	 */
	public function applyVariableProductLevelDefaults( int $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || get_post_type( $post_id ) !== 'product' ) {
			return;
		}
		// Defense-in-depth (mirrors the legacy product-save handler): only an
		// authorised product edit may write meta, even via a shutdown re-dispatch.
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the woocommerce_save_data nonce is verified upstream by WooCommerce (same gate as saveProductDataFields()).
		if ( empty( $_POST['bsd_spp_product_tab_rendered'] ) ) {
			return; // The Split Pay product tab was not on this submission — touch nothing.
		}
		if ( ! $this->isPremium() ) {
			return; // The product-level card is a premium-only convenience.
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
			return; // Copy-down applies to variable products only.
		}

		$account   = isset( $_POST['_bsd_spp_varlevel_connected_account'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_connected_account'] ) ) : '';
		$type      = isset( $_POST['_bsd_spp_varlevel_type'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_type'] ) ) : '';
		$pct       = isset( $_POST['_bsd_spp_varlevel_transfer_percentage'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_transfer_percentage'] ) ) : '';
		$amount    = isset( $_POST['_bsd_spp_varlevel_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_amount'] ) ) : '';
		$ship_type = isset( $_POST['_bsd_spp_varlevel_shipping_type'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_shipping_type'] ) ) : '';
		$ship_pct  = isset( $_POST['_bsd_spp_varlevel_shipping_percentage'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_shipping_percentage'] ) ) : '';
		$ship_amt  = isset( $_POST['_bsd_spp_varlevel_shipping_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['_bsd_spp_varlevel_shipping_amount'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$prior_account = (string) get_post_meta( $post_id, '_bsd_spp_varlevel_connected_account', true );
		if (
			class_exists( '\SplitPay\Core\ReadinessEvaluator' )
			&& \SplitPay\Core\ReadinessEvaluator::hasNewInactiveProductRecipient(
				array( $account ),
				$post_id,
				array( $prior_account )
			)
		) {
			// Reject the complete seven-field card before either the sticky
			// product state or any variation runtime meta can be mutated.
			return;
		}

		// Byte-identical guarantee for stores that never touch the card: if no
		// account is set now AND none was stored before, write nothing at all — no
		// product meta, no variation meta. (The type <select> always posts a default,
		// so the connected account is the only reliable "was the card used?" signal.)
		$had_prior_account = ( '' !== $prior_account );
		if ( '' === $account && ! $had_prior_account ) {
			return;
		}
		$generation = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_posted_generation' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_posted_generation()
			: '';
		if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_direct_authorize' )
			|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_authorize( $generation ) ) {
			return;
		}

		$saved            = true;
		$operations       = [];
		$written          = [];
		$mutation_unknown = false;
		$write_in_flight  = false;
		try {
			$read_runtime  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_runtime_state';
			$write_runtime = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_runtime_state_write';
			$write_exact   = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_exact_meta_apply';
			if ( ! function_exists( $read_runtime ) || ! function_exists( $write_runtime ) || ! function_exists( $write_exact ) ) {
				throw new \RuntimeException( 'Split Pay product settings consistency helpers are unavailable.' );
			}

			// Build every variation state before writing any of them. Existing
			// per-variation recipients still win exactly as before.
			if ( '' !== $account ) {
				$children = $product->get_children();
				if ( ! is_array( $children ) ) {
					throw new \RuntimeException( 'Split Pay could not read the variable product children.' );
				}
				foreach ( $children as $variation_id ) {
					$variation_id = (int) $variation_id;
					if ( $variation_id <= 0 ) {
						continue;
					}
					$before = $read_runtime( $variation_id );
					if ( ! is_array( $before ) ) {
						throw new \RuntimeException( 'Split Pay could not read a complete variation settings tuple.' );
					}
					if ( ! empty( array_filter( $before['values']['accounts'] ) ) ) {
						continue;
					}

					$after = $before;
					$after['values']['accounts'] = [ 0 => $account ];
					$after['exists']['accounts'] = true;
					$copy_values = [
						'transfer_types'       => $type,
						'transfer_percentages' => $pct,
						'transfer_amounts'     => $amount,
						'shipping_types'       => $ship_type,
						'shipping_percentages' => $ship_pct,
					];
					foreach ( $copy_values as $logical => $value ) {
						if ( '' !== $value ) {
							$after['values'][ $logical ] = [ 0 => $value ];
							$after['exists'][ $logical ] = true;
						}
					}
					if ( '' !== $ship_amt ) {
						$after['values']['shipping_amount_legacy'] = [ 0 => $ship_amt ];
						$after['values']['shipping_amount_modern'] = [ 0 => $ship_amt ];
						$after['exists']['shipping_amount_legacy'] = true;
						$after['exists']['shipping_amount_modern'] = true;
					}
					$operations[] = [ 'id' => $variation_id, 'before' => $before, 'after' => $after ];
				}
			}

			foreach ( $operations as $operation ) {
				$write_in_flight = true;
				$result = $write_runtime( $operation['id'], $operation['before'], $operation['after'] );
				$write_in_flight = false;
				if ( 'restored' === $result ) {
					throw new \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsWriteRestoredException( 'Split Pay restored a variation after a copy-down write failure.' );
				}
				if ( 'written' !== $result ) {
					$mutation_unknown = true;
					throw new \RuntimeException( 'Split Pay could not verify a variation copy-down.' );
				}
				$written[] = $operation;
			}

			// Persist the card under dedicated keys only after all variation writes
			// have verified. A sticky-card failure rolls those writes back below.
			$sticky = [
				'_bsd_spp_varlevel_connected_account'     => [ 'exists' => true, 'value' => $account ],
				'_bsd_spp_varlevel_type'                  => [ 'exists' => true, 'value' => $type ],
				'_bsd_spp_varlevel_transfer_percentage'   => [ 'exists' => true, 'value' => $pct ],
				'_bsd_spp_varlevel_amount'                => [ 'exists' => true, 'value' => $amount ],
				'_bsd_spp_varlevel_shipping_type'         => [ 'exists' => true, 'value' => $ship_type ],
				'_bsd_spp_varlevel_shipping_percentage'   => [ 'exists' => true, 'value' => $ship_pct ],
				'_bsd_spp_varlevel_shipping_amount'       => [ 'exists' => true, 'value' => $ship_amt ],
			];
			$write_in_flight = true;
			$result = $write_exact( $post_id, $sticky );
			$write_in_flight = false;
			if ( 'restored' === $result ) {
				throw new \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsWriteRestoredException( 'Split Pay restored the variable-product settings card after a write failure.' );
			}
			if ( 'written' !== $result ) {
				$mutation_unknown = true;
				throw new \RuntimeException( 'Split Pay could not verify the variable-product settings card.' );
			}
		} catch ( \Throwable $error ) {
			if ( $write_in_flight ) {
				$mutation_unknown = true;
			}
			$rollback_verified = true;
			if ( isset( $write_runtime ) && is_callable( $write_runtime ) ) {
				foreach ( array_reverse( $written ) as $operation ) {
					if ( 'written' !== $write_runtime( $operation['id'], $operation['after'], $operation['before'] ) ) {
						$rollback_verified = false;
						break;
					}
				}
			} elseif ( ! empty( $written ) ) {
				$rollback_verified = false;
			}
			$saved = ! $mutation_unknown && $rollback_verified;
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_error_notice(
				$saved
					? __( 'Split Pay could not finish the variation copy-down, so the previous settings were restored.', 'bsd-woo-stripe-connect-split-pay' )
					: __( 'Split Pay could not verify or restore the variation copy-down. Review these variations before processing new orders.', 'bsd-woo-stripe-connect-split-pay' )
			);
		}
		\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_direct_complete( $saved );
	}

	/* ---------------------------------------------------------------
	 *  Private helpers
	 * ------------------------------------------------------------- */

	/** @return GatewayAdapterInterface[] All gateway adapters including inactive ones. */
	public function getAllGatewayCandidates(): array {
		return [
			new WCStripeGateway(),
			new WooStripePaymentGateway(),
		];
	}

	private function resolveGatewayForOrder( \WC_Order $order ): ?GatewayAdapterInterface {
		$payment_method = $order->get_payment_method();

		/**
		 * Gateway IDs registered by Payment Plugins for Stripe WooCommerce (the
		 * `woo-stripe-payment` extension by paymentplugins.com).
		 *
		 * Pre-3.7.5 this list contained only the 4 card / express-checkout IDs
		 * (`stripe_cc`, `stripe_applepay`, `stripe_googlepay`, `stripe_payment_request`).
		 * Payment Plugins has registered many more gateways since at least 3.3.x
		 * (`stripe_klarna`, `stripe_ach`, `stripe_link_checkout`, `stripe_paybybank`,
		 * `stripe_cashapp`, etc.) and 4.0.0 adds further BNPL and local-payment IDs.
		 * The audit at `plugin-testing-suite/reports/spp-pp4/2026-05-28/RELEASE-AUDIT-PP4.md`
		 * captured the full 49-ID inventory empirically against PP 4.0.0-rc.2 on
		 * 2026-05-28.
		 *
		 * Without this expanded list, orders paid via any other Payment Plugins
		 * gateway would silently match `WCStripeGateway` (the official-WC-Stripe
		 * adapter) via the `$adapters[0]` fallthrough below, which on installs
		 * with only Payment Plugins configured leads to SPP calling Stripe with
		 * an empty secret key and transfers failing silently.
		 *
		 * The `spp_recognized_stripe_gateway_ids` filter lets site owners append
		 * additional Payment Plugins gateway IDs without a plugin update — e.g.
		 * if a future Payment Plugins release adds a new local-payment-method
		 * gateway before SPP can ship an update covering it.
		 */
		$pp_gateway_ids = apply_filters(
			'spp_recognized_stripe_gateway_ids',
			array(
				// Card + express checkout — the historical 4 SPP shipped pre-3.7.5
				'stripe_cc',
				'stripe_applepay',
				'stripe_googlepay',
				'stripe_payment_request',
				// Link Express Checkout (new gateway in PP 3.3.89)
				'stripe_link_checkout',
				'stripe_link',
				// Bank debits
				'stripe_ach',
				'stripe_us_bank_account',
				'stripe_sepa',
				'stripe_sepa_debit',
				'stripe_acss_debit',
				'stripe_bacs_debit',
				'stripe_au_becs_debit',
				'stripe_becs',
				// BNPL
				'stripe_klarna',
				'stripe_afterpay',
				'stripe_afterpay_clearpay',
				'stripe_affirm',
				'stripe_zip',
				'stripe_billie',
				// Wallets + alt
				'stripe_amazon_pay',
				'stripe_amazonpay',
				'stripe_cashapp',
				'stripe_paybybank',
				'stripe_upm',
				'stripe_revolut',
				// EU local methods
				'stripe_bancontact',
				'stripe_ideal',
				'stripe_eps',
				'stripe_p24',
				'stripe_multibanco',
				'stripe_mobilepay',
				'stripe_swish',
				'stripe_twint',
				'stripe_satispay',
				'stripe_blik',
				'stripe_giropay',
				'stripe_sofort',
				// APAC + LATAM local methods
				'stripe_alipay',
				'stripe_wechat',
				'stripe_wechat_pay',
				'stripe_grabpay',
				'stripe_fpx',
				'stripe_paynow',
				'stripe_promptpay',
				'stripe_konbini',
				'stripe_oxxo',
				'stripe_boleto',
			)
		);

		foreach ( $this->getGatewayAdapters() as $gw ) {
			if ( $payment_method === 'stripe' && $gw instanceof WCStripeGateway ) {
				return $gw;
			}
			if ( in_array( $payment_method, $pp_gateway_ids, true )
				&& $gw instanceof WooStripePaymentGateway
			) {
				return $gw;
			}
		}

		// 3.8.0 (Universal Stripe Gateway): no specific adapter exact-matched.
		// Instead of routing to $adapters[0] — which silently mis-pays a
		// PP-only install through an empty-key official-WC-Stripe adapter — fall
		// through to the generic adapter, which resolves the single platform key
		// and works for ANY Stripe-backed gateway. (Phase 2a: the two specific
		// adapters + the recognised-id allowlist above stay intact and still
		// exact-match first, so behaviour for the known gateways is unchanged.)
		return new GenericStripeGateway();
	}

	private function extractProductSettingsFromPost( int $post_id ): array {
		return [
			'connected_accounts'   => isset( $_POST['_bsd_spscwt_product_connected_account'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_connected_account'] ) )
				: null,
			'transfer_types'       => isset( $_POST['_bsd_spscwt_product_type'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_type'] ) )
				: null,
			'transfer_percentages' => isset( $_POST['_stripe_connect_split_pay_transfer_percentage'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_stripe_connect_split_pay_transfer_percentage'] ) )
				: null,
			'transfer_amounts'     => isset( $_POST['_bsd_spscwt_product_amount'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_amount'] ) )
				: null,
			'shipping_types'       => isset( $_POST['bsd_spscwt_shipping_type'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_spscwt_shipping_type'] ) )
				: null,
			'shipping_percentages' => isset( $_POST['bsd_prod_shipping_percentage'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_prod_shipping_percentage'] ) )
				: null,
			'shipping_amounts'     => isset( $_POST['bsd_prod_shipping_amount'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_prod_shipping_amount'] ) )
				: null,
		];
	}

	private function extractVariationSettingsFromPost( int $variation_id ): array {
		return [
			'connected_accounts'   => isset( $_POST['_bsd_spscwt_product_connected_account'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_connected_account'][ $variation_id ] ) )
				: null,
			'transfer_types'       => isset( $_POST['_bsd_spscwt_product_type'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_type'][ $variation_id ] ) )
				: null,
			'transfer_percentages' => isset( $_POST['_stripe_connect_split_pay_transfer_percentage'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_stripe_connect_split_pay_transfer_percentage'][ $variation_id ] ) )
				: null,
			'transfer_amounts'     => isset( $_POST['_bsd_spscwt_product_amount'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['_bsd_spscwt_product_amount'][ $variation_id ] ) )
				: null,
			'shipping_types'       => isset( $_POST['bsd_spscwt_shipping_type'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_spscwt_shipping_type'][ $variation_id ] ) )
				: null,
			'shipping_percentages' => isset( $_POST['bsd_prod_shipping_percentage'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_prod_shipping_percentage'][ $variation_id ] ) )
				: null,
			'shipping_amounts'     => isset( $_POST['bsd_prod_shipping_amount'][ $variation_id ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsd_prod_shipping_amount'][ $variation_id ] ) )
				: null,
		];
	}

	private function isPremium(): bool {
		if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs' ) ) {
			$fs = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs();
			return $fs->is__premium_only() && $fs->can_use_premium_code();
		}
		return false;
	}

	/**
	 * Turn a known pre-money missing dependency into the scheduler's only
	 * retryable signal. Normal webhook/admin calls retain their existing no-op
	 * behavior; only an already-authorized durable replay throws.
	 */
	private function throwIfDeferredReplay( string $message ): void {
		if ( $this->deferredReplayActive ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Every caller supplies a fixed internal recovery message; it is not rendered output.
		}
	}

	/**
	 * Read order metadata from durable storage for a recovery decision.
	 *
	 * @return mixed
	 */
	private function readOrderMetaOrThrow( \WC_Order $order, string $key ) {
		try {
			if ( method_exists( $order, 'read_meta_data' ) ) {
				$order->read_meta_data( true );
			}
			return $order->get_meta( $key, true );
		} catch ( \Throwable $exception ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not read a durable WooCommerce recovery marker.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}
	}

	/**
	 * Persist and verify one recovery marker before acknowledging completion.
	 *
	 * @param mixed $value
	 */
	private function persistOrderMetaOrThrow( \WC_Order $order, string $key, $value ): void {
		try {
			$order->update_meta_data( $key, $value );
			$saved = $order->save();
			if ( false === $saved ) {
				throw new \RuntimeException( 'WooCommerce returned false while saving order metadata.' );
			}
			if ( method_exists( $order, 'read_meta_data' ) ) {
				$order->read_meta_data( true );
			}
			$stored = $order->get_meta( $key, true );
		} catch ( \Throwable $exception ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not persist a durable WooCommerce recovery marker.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		if ( (string) $stored !== (string) $value ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not verify a durable WooCommerce recovery marker.'
			);
		}
	}

	private function isMoneyCompletionMeta( string $key ): bool {
		return strpos( $key, 'spp_dispute_reversed_' ) === 0
			|| strpos( $key, 'spp_chargefail_reversed_' ) === 0;
	}

	/**
	 * Run refund notes, logs, and hooks without allowing observability failures
	 * to change money completion or retry decisions.
	 *
	 * @param callable $callback
	 * @param mixed    ...$args
	 */
	private function runRefundObservationBestEffort( callable $callback, ...$args ): void {
		try {
			$callback( ...$args );
		} catch ( \Throwable $ignored ) {
			// Money state and durable retry evidence remain authoritative.
		}
	}

	private function log( string $message ): void {
		$prefix = '[Split Pay WooCommerceIntegration] ';
		self::safe_wcs_log( $prefix . $message );
	}

	/**
	 * Mirror of BSD_SCSP_Main_Plugin::safe_wcs_log() (legacy main class). Inlined
	 * per namespaced class so the new architecture doesn't depend on the legacy
	 * class load order. Guards \WC_Stripe_Logger::log() against sites running
	 * Payment Plugins' woo-stripe-payment, which declares \WC_Stripe_Logger
	 * WITHOUT a static ::log() method, causing a fatal under the 3.7.0-3.7.2
	 * pattern that also blocks the woocommerce_payment_complete catch path
	 * and prevents the checkout redirect (resulting in duplicate customer
	 * orders). Falls back to ::debug() (which Payment Plugins ships and which
	 * is also the deprecated-since-WC-Stripe-9.7.0 replacement), then to PHP
	 * error_log() so we never lose the message.
	 *
	 * @since 3.7.3
	 */
	private static function safe_wcs_log( string $message ): void {
		if ( class_exists( '\WC_Stripe_Logger' ) ) {
			if ( method_exists( '\WC_Stripe_Logger', 'log' ) ) {
				\WC_Stripe_Logger::log( $message );
				return;
			}
			if ( method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( $message );
				return;
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( $message ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
