<?php
declare( strict_types=1 );

namespace SplitPay\Integrations\WooCommerce;

use SplitPay\Core\ConnectedAccounts;
use SplitPay\Core\CurrencyHelper;
use SplitPay\Core\StripeService;
use SplitPay\Core\TransferEngine;
use SplitPay\Core\TransferLogger;
use SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter;
use SplitPay\Integrations\WooCommerce\Gateways\WCStripeGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Dispute (chargeback) webhook handler.
 *
 * BUSINESS PROBLEM
 * ----------------
 * When a customer files a chargeback with their issuing bank, Stripe
 * sends `charge.dispute.created` and IMMEDIATELY withdraws the disputed
 * funds (plus a $15 dispute fee) from the platform's Stripe balance.
 *
 * Without this handler, the vendor still holds the full transfer amount
 * SPP sent them previously — so the platform is out the charged amount
 * AND the dispute fee AND the vendor share. For a platform doing $100k
 * GMV/month at a typical 0.3% chargeback rate, that's $300/month in
 * silent leakage at minimum.
 *
 * WHAT THIS DOES
 * --------------
 * On `charge.dispute.created`:
 *   1. Resolve the WC order from the charge ID.
 *   2. Reverse vendor transfers proportional to the dispute amount,
 *      using the same processRefund() math as a partial refund.
 *   3. Add a clear order note so admins see what happened.
 *
 * On `charge.dispute.won`:
 *   - Add an order note. Funds are automatically returned by Stripe
 *     to the platform balance. We do NOT re-transfer to the vendor
 *     because the original transfer is already reversed; if the admin
 *     wants to re-pay the vendor they send that transfer from the Stripe
 *     Dashboard (Retry skips a transfer that already succeeded).
 *
 * On `charge.dispute.lost`:
 *   - Add an order note. The reversal we already did is permanent.
 *
 * SAFETY
 * ------
 * Each event is processed exactly once via the same is_transfer_process_done
 * gate the transfer engine uses + a dispute-specific meta marker so a
 * re-delivered dispute webhook doesn't double-reverse.
 *
 * @package SplitPay
 * @since 3.7.5
 */

// sc-7418: load the order resolver EXPLICITLY rather than relying on autoload
// timing. Reaching this line means the file's own ABSPATH guard above already
// passed, so requiring a sibling is safe. This is not defensive padding: with the
// resolver reached only through the autoloader, running the webhook and dispute
// test files in ISOLATION died with "Class ... not found" while the full suite
// stayed green, because an earlier test had happened to load it. A webhook handler
// must not depend on what else was loaded first — that is how a dispute event
// turns into a fatal instead of a payout.
require_once __DIR__ . '/StripeOrderResolver.php';

class DisputeHandler {

	/**
	 * Process a Stripe dispute webhook payload.
	 *
	 * Called from the existing webhook entry point after signature
	 * verification has already passed. Idempotent: re-delivery of the
	 * same event_id on the same order is a no-op.
	 *
	 * @param string $eventType One of charge.dispute.{created,won,lost,closed,funds_withdrawn,funds_reinstated}.
	 * @param object $eventBody json_decode'd webhook body — Stripe Event object.
	 * @return array{status:string, message?:string, reversal_count?:int}
	 */
	public static function handle( string $eventType, $eventBody ): array {
		$disputeObj = $eventBody->data->object ?? null;
		if ( ! $disputeObj ) {
			return [ 'status' => 'error', 'message' => 'Missing dispute object in event' ];
		}

		$chargeId       = (string) ( $disputeObj->charge ?? '' );
		$disputeAmount  = (int)    ( $disputeObj->amount ?? 0 );  // in cents
		$disputeCurrency = strtolower( (string) ( $disputeObj->currency ?? 'usd' ) );
		$reason         = (string) ( $disputeObj->reason ?? 'unspecified' );
		// The TERMINAL OUTCOME of a dispute lives in the dispute object's `status`
		// (won|lost|warning_closed), not in the event type — Stripe's only terminal
		// event is charge.dispute.closed. Read it so a closed-as-WON dispute is not
		// mislabeled as a permanent loss. [DISPUTE-006]
		$disputeStatus  = strtolower( (string) ( $disputeObj->status ?? '' ) );

		if ( '' === $chargeId ) {
			return [ 'status' => 'error', 'message' => 'Missing charge ID in dispute' ];
		}

		if ( ! class_exists( '\WC_Stripe_Helper' ) ) {
			return [ 'status' => 'error', 'message' => 'WC Stripe helper unavailable; cannot resolve order' ];
		}

		// sc-7418: resolve through the shared charge-id → intent-id → source-id chain.
		// A dispute event carries only a charge id, and the legacy source-id lookup
		// used here matched nothing on a PaymentIntents store — so disputes were not
		// handled at all on the stores that make up most of the install base.
		$order = StripeOrderResolver::resolve( $chargeId );
		if ( ! $order ) {
			return [ 'status' => 'order_not_found', 'message' => 'No WC order matches charge ' . $chargeId ];
		}

		$adapter = new WCOrderAdapter( $order, '' );
		$orderId = $adapter->getOrderId();

		// Idempotency: a dispute-specific meta marker so a re-delivered
		// dispute webhook doesn't double-reverse.
		$idemKey = 'spp_dispute_handled_' . md5( ( $eventBody->id ?? '' ) . '|' . $chargeId );

		// Cross-EVENT dedup key for the money move itself. The per-event $idemKey
		// above only guards re-delivery of the SAME event — but one dispute emits
		// SEVERAL events that must not each reverse: created and funds_withdrawn
		// fire together for a standard chargeback, and DAYS apart for an inquiry
		// that escalates (by which time the 24h Stripe idempotency-key window has
		// lapsed, so relying on spp_rev_ replay alone double-reverses). Keyed on
		// the DISPUTE id, not the event id; charge id is the fallback for payloads
		// missing one (a second, genuinely distinct dispute gets its own dp_ id).
		$disputeId         = (string) ( $disputeObj->id ?? '' );
		$disputeMarkerHash = md5( ( $disputeId !== '' ? $disputeId : $chargeId ) . '|' . $chargeId );
		$reversedMarker    = 'spp_dispute_reversed_' . $disputeMarkerHash;
		$terminalWinMarker = 'spp_dispute_reversal_cancelled_' . $disputeMarkerHash;
		$refundOperationId = 'woo_dispute:' . hash( 'sha256', $reversedMarker );

		$eventAlreadyHandled = ! empty( $adapter->getOrderMeta( $idemKey ) );

		switch ( $eventType ) {
			case 'charge.dispute.created':
				// INQUIRY (Visa/early-fraud-warning) statuses: Stripe has withdrawn
				// NOTHING at this point, so reversing here would claw vendor money
				// for a dispute that may never materialize. If it escalates, Stripe
				// fires charge.dispute.funds_withdrawn — reversal happens there (or
				// in the closed-lost safety net below).
				if ( strpos( $disputeStatus, 'warning_' ) === 0 ) {
					if ( $eventAlreadyHandled ) {
						return [ 'status' => 'already_handled', 'message' => 'Inquiry event already processed' ];
					}
					$adapter->addOrderNote( sprintf(
						'Split Pay: dispute INQUIRY opened on charge %s (status: %s, reason: %s). No funds have been withdrawn, so vendor transfers were NOT reversed. If the inquiry escalates to a chargeback, transfers will be reversed automatically.',
						$chargeId, $disputeStatus, $reason
					) );
					self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
					if ( function_exists( 'do_action' ) ) {
						do_action( 'pts_increment_counter', 'dispute_inquiry_no_reversal' );
					}
					return [ 'status' => 'noted', 'message' => 'inquiry — no funds withdrawn, no reversal' ];
				}
				// Non-inquiry created (standard chargeback: funds withdrawn at
				// creation): fall through to the reversal path.
			case 'charge.dispute.funds_withdrawn':
				// audit P2-2 — dispute observability for the suite spec.
				// Fires BEFORE the reversal call so a partial failure
				// (e.g. createTransferReversal throws) doesn't suppress
				// the counter; the spec asserts increment per terminal
				// event regardless of downstream outcome.
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'dispute_reversed_funds_withdrawn' );
				}
				return self::reverseDisputedTransfers(
					$adapter,
					$orderId,
					$disputeAmount,
					$disputeCurrency,
					$reason,
					$idemKey,
					$reversedMarker,
					$refundOperationId
				);

			case 'charge.dispute.won':
				TransferEngine::requestRefundCancellation( $adapter, 'woocommerce', null, $refundOperationId );
				$reversalOutcome = self::reverseDisputedTransfers(
					$adapter,
					$orderId,
					$disputeAmount,
					$disputeCurrency,
					$reason,
					$idemKey,
					$reversedMarker,
					$refundOperationId
				);
				if ( 'cancelled' !== ( $reversalOutcome['status'] ?? '' ) ) {
					return $reversalOutcome;
				}
				self::persistOrderMetaOrThrow( $adapter, $terminalWinMarker, 'won' );
				if ( $eventAlreadyHandled ) {
					return [ 'status' => 'already_handled', 'message' => 'Won event already reconciled' ];
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: Dispute on charge %s WON. Stripe has reinstated the disputed funds to your platform balance, and automatic vendor-transfer reversal recovery for this dispute is cancelled. Any reversal already completed remains recorded; Split Pay does not re-pay the vendor automatically; if the vendor should be paid, send that transfer from your Stripe Dashboard.',
					$chargeId
				) );
				self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'dispute_won' );
				}
				return [ 'status' => 'noted', 'message' => 'dispute won — order note added' ];

			case 'charge.dispute.closed':
				// charge.dispute.closed is Stripe's terminal UMBRELLA event; the
				// outcome lives in $disputeObj->status, NOT in the event type. A
				// closed-as-WON dispute means Stripe REINSTATED the funds, so it must
				// get won-state wording — never the "reversals are permanent" loss
				// message, which would tell the merchant the vendor clawback stands
				// even though they won (vendor underpaid). [DISPUTE-006]
				if ( 'won' === $disputeStatus ) {
					TransferEngine::requestRefundCancellation( $adapter, 'woocommerce', null, $refundOperationId );
					$reversalOutcome = self::reverseDisputedTransfers(
						$adapter,
						$orderId,
						$disputeAmount,
						$disputeCurrency,
						$reason,
						$idemKey,
						$reversedMarker,
						$refundOperationId
					);
					if ( 'cancelled' !== ( $reversalOutcome['status'] ?? '' ) ) {
						return $reversalOutcome;
					}
					self::persistOrderMetaOrThrow( $adapter, $terminalWinMarker, 'won' );
					if ( $eventAlreadyHandled ) {
						return [ 'status' => 'already_handled', 'message' => 'Closed-won event already reconciled' ];
					}
					$adapter->addOrderNote( sprintf(
						'Split Pay: Dispute on charge %s closed — WON. Stripe has reinstated the disputed funds to your platform balance, and automatic vendor-transfer reversal recovery for this dispute is cancelled. Any reversal already completed remains recorded; Split Pay does not re-pay the vendor automatically; if the vendor should be paid, send that transfer from your Stripe Dashboard.',
						$chargeId
					) );
					self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
					if ( function_exists( 'do_action' ) ) {
						do_action( 'pts_increment_counter', 'dispute_won' );
					}
					return [ 'status' => 'noted', 'message' => 'dispute closed (won) — order note added' ];
				}
				// warning_closed means no chargeback funds remain withdrawn. Persist
				// a signed cancellation, then reconcile any already-prepared journal
				// without allowing a new provider reversal.
				if ( 'warning_closed' === $disputeStatus ) {
					TransferEngine::requestRefundCancellation( $adapter, 'woocommerce', null, $refundOperationId );
					$reversalOutcome = self::reverseDisputedTransfers(
						$adapter,
						$orderId,
						$disputeAmount,
						$disputeCurrency,
						$reason,
						$idemKey,
						$reversedMarker,
						$refundOperationId
					);
					if ( 'cancelled' !== ( $reversalOutcome['status'] ?? '' ) ) {
						return $reversalOutcome;
					}
					if ( $eventAlreadyHandled ) {
						return [ 'status' => 'already_handled', 'message' => 'Closed inquiry already reconciled' ];
					}
					$adapter->addOrderNote( sprintf(
						'Split Pay: dispute inquiry on charge %s closed without escalating (reason: %s). No new vendor reversal was sent.',
						$chargeId, $reason
					) );
					self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
					if ( function_exists( 'do_action' ) ) {
						do_action( 'pts_increment_counter', 'dispute_inquiry_closed' );
					}
					return [ 'status' => 'noted', 'message' => 'inquiry closed — no reversal was made' ];
				}
				// status in {lost, ''} → loss semantics: fall through.
			case 'charge.dispute.lost':
				// Safety net: a LOST dispute means Stripe definitively withdrew the
				// funds — if no reversal ever ran for this dispute (an inquiry that
				// escalated while this endpoint wasn't subscribed to
				// charge.dispute.funds_withdrawn), reverse now. The per-dispute
				// marker makes this a no-op in the common already-reversed case.
				$reversalOutcome = self::reverseDisputedTransfers(
					$adapter,
					$orderId,
					$disputeAmount,
					$disputeCurrency,
					$reason,
					$idemKey,
					$reversedMarker,
					$refundOperationId
				);
				if ( 'reversed' !== ( $reversalOutcome['status'] ?? '' ) ) {
					return $reversalOutcome;
				}
				if ( $eventAlreadyHandled ) {
					return [ 'status' => 'already_handled', 'message' => 'Lost event already reconciled' ];
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: Dispute on charge %s closed (status: %s, reason: %s). Previously reversed vendor transfers are permanent.',
					$chargeId, $eventType, $reason
				) );
				self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'dispute_lost_or_closed' );
				}
				return [ 'status' => 'noted', 'message' => 'dispute closed — order note added' ];

			case 'charge.dispute.funds_reinstated':
				TransferEngine::requestRefundCancellation( $adapter, 'woocommerce', null, $refundOperationId );
				$reversalOutcome = self::reverseDisputedTransfers(
					$adapter,
					$orderId,
					$disputeAmount,
					$disputeCurrency,
					$reason,
					$idemKey,
					$reversedMarker,
					$refundOperationId
				);
				if ( 'cancelled' !== ( $reversalOutcome['status'] ?? '' ) ) {
					return $reversalOutcome;
				}
				self::persistOrderMetaOrThrow( $adapter, $terminalWinMarker, 'won' );
				if ( $eventAlreadyHandled ) {
					return [ 'status' => 'already_handled', 'message' => 'Funds-reinstated event already reconciled' ];
				}
				$adapter->addOrderNote( sprintf(
					'Split Pay: Dispute funds REINSTATED on charge %s. Platform balance restored; automatic vendor-transfer reversal recovery for this dispute is cancelled.',
					$chargeId
				) );
				self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'pts_increment_counter', 'dispute_funds_reinstated' );
				}
				return [ 'status' => 'noted', 'message' => 'funds reinstated — order note added' ];

			default:
				return [ 'status' => 'ignored', 'message' => 'Unhandled dispute sub-type: ' . $eventType ];
		}
	}

	/**
	 * Reverse vendor transfers proportional to the disputed amount.
	 *
	 * Reuses TransferEngine::processRefund() — disputes are semantically
	 * equivalent to refunds for the purposes of vendor reversal math.
	 *
	 * $reversedMarker is the per-DISPUTE (not per-event) dedup meta key: one
	 * dispute emits several events that reach this method (created +
	 * funds_withdrawn, possibly days apart — past Stripe's 24h idempotency-key
	 * retention), and each must not reverse again.
	 */
	private static function reverseDisputedTransfers(
		WCOrderAdapter $adapter,
		int $orderId,
		int $disputeAmountCents,
		string $disputeCurrency,
		string $reason,
		string $idemKey,
		string $reversedMarker,
		string $refundOperationId
	): array {
		$cancellationStatus = TransferEngine::refundCancellationStatus(
			$adapter,
			'woocommerce',
			null,
			$refundOperationId
		);
		if ( $cancellationStatus === 'resolved' ) {
			$adapter->addOrderNote( sprintf(
				'Split Pay: vendor-transfer reversal for dispute on order %d was cancelled because Stripe reinstated the disputed funds.',
				$orderId
			) );
			self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
			return [ 'status' => 'cancelled', 'message' => 'dispute won — reversal cancelled' ];
		}
		$completionStatus = TransferEngine::resolveLegacyMoneyCompletion(
			$adapter,
			'woocommerce',
			$refundOperationId,
			array( $reversedMarker )
		);
		if ( $completionStatus === 'legacy_completed' ) {
			$adapter->addOrderNote( sprintf(
				'Split Pay: vendor transfers were already reversed for this dispute (order %d) — skipping the duplicate reversal.',
				$orderId
			) );
			self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
			return [ 'status' => 'already_reversed', 'message' => 'dispute already reversed — duplicate event skipped' ];
		}
		$legacyCompletionMarkerPresent = $completionStatus === 'journal-v2';
		// Convert Stripe minor units -> major units for the engine's processRefund
		// signature, which divides $refundTotal / $orderTotal where $orderTotal is in
		// major units. A hardcoded /100 over-reversed zero-decimal currencies (JPY:
		// 5000 minor units is ¥5000, not ¥50) and under-reversed three-decimal ones
		// (KWD), corrupting the reversal ratio. CurrencyHelper applies the currency's
		// real decimal places.
		$disputeAmountDollars = CurrencyHelper::fromStripeAmount( $disputeAmountCents, $disputeCurrency );
		$orderTotal           = (float) $adapter->getRawOrder()->get_total();
		// 3.8.5: transfers were made net of refunds deducted before them, so size the
		// dispute against what remained.
		$preTransferIds = \SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter::storedPreTransferRefundIds( $adapter->getRawOrder() );
		if ( $preTransferIds !== [] ) {
			$orderTotal = max( 0.01, $orderTotal - \SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter::refundBasis( $adapter->getRawOrder(), $preTransferIds )['total'] );
		}
		$gateway              = new WCStripeGateway();
		$apiKey               = $gateway->getTransferSecretKey();
		if ( '' === $apiKey ) {
				return self::enqueueRecoveryOrThrow(
					$adapter,
					[
						'integration'     => 'woocommerce',
						'kind'            => 'engine_refund',
						'order_id'        => $orderId,
						'refund_total'    => $disputeAmountDollars,
						'order_total'     => $orderTotal,
						'completion_meta' => [ $idemKey, $reversedMarker ],
						'operation_id'    => $refundOperationId,
					],
					sprintf(
					'Split Pay: dispute on order %d could not reverse vendor transfers because the platform key is unavailable. The reversal remains incomplete and was queued for idempotent automatic recovery.',
					$orderId
				),
				sprintf(
					'Split Pay: dispute on order %d could not reverse vendor transfers because the platform key is unavailable and automatic recovery could not be queued. Restore the key and retry the reversal manually.',
					$orderId
				),
				'platform key unavailable; dispute reversal queued'
			);
		}

		$stripe   = new StripeService( $apiKey );
		$logger   = new TransferLogger();
		$accounts = new ConnectedAccounts();
		$engine   = new TransferEngine( $stripe, $logger, $accounts );

		$adapter->addOrderNote( sprintf(
			'Split Pay: DISPUTE CREATED (reason: %s) — reversing vendor transfers proportional to disputed amount %s %s of order total %s.',
			$reason,
			number_format( $disputeAmountDollars, 2 ),
			strtoupper( $disputeCurrency ),
			number_format( $orderTotal, 2 )
		) );

		try {
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				$disputeAmountDollars,
				$orderTotal,
				'woocommerce',
				null,
				null,
				$refundOperationId,
				$legacyCompletionMarkerPresent
			);
			// Publish the dispute-scoped money proof first. A later event-marker
			// failure can then be replayed without another provider mutation.
			self::persistOrderMetaOrThrow( $adapter, $reversedMarker, 'journal-v2' );
			self::persistOrderMetaOrThrow( $adapter, $idemKey, '1' );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
			return self::enqueueRecoveryOrThrow(
				$adapter,
				[
					'integration'     => 'woocommerce',
					'kind'            => 'engine_refund',
					'order_id'        => $orderId,
					'refund_total'    => $disputeAmountDollars,
					'order_total'     => $orderTotal,
					'completion_meta' => [ $idemKey, $reversedMarker ],
					'operation_id'    => $refundOperationId,
				],
				'Split Pay: the dispute reversal remains incomplete; it was queued for an idempotent automatic retry.',
				'Split Pay: the dispute reversal remains incomplete, but automatic recovery could not be queued. Reverse the vendor transfers manually.',
				'dispute reversal queued',
				$exception
			);
		}

		$cancellationStatus = TransferEngine::refundCancellationStatus(
			$adapter,
			'woocommerce',
			null,
			$refundOperationId
		);
		return $cancellationStatus === 'resolved'
			? [ 'status' => 'cancelled', 'message' => 'dispute won — reversal recovery resolved without a new reversal' ]
			: [ 'status' => 'reversed', 'message' => 'vendor transfers reversed proportional to dispute' ];
	}

	/**
	 * Persist a completion/cancellation marker and force a storage readback.
	 *
	 * @param mixed $value
	 */
	private static function persistOrderMetaOrThrow( WCOrderAdapter $adapter, string $key, $value ): void {
		try {
			$adapter->setOrderMeta( $key, $value );
			$order = $adapter->getRawOrder();
			if ( method_exists( $order, 'read_meta_data' ) ) {
				$order->read_meta_data( true );
			}
			$stored = $adapter->getOrderMeta( $key );
		} catch ( \Throwable $exception ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not persist a dispute recovery marker.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		if ( (string) $stored !== (string) $value ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not verify a dispute recovery marker.'
			);
		}
	}

	/**
	 * Queue one stable reversal payload or fail the webhook delivery.
	 *
	 * @param array<string,mixed> $payload
	 */
	private static function enqueueRecoveryOrThrow(
		WCOrderAdapter $adapter,
		array $payload,
		string $queuedNote,
		string $failedNote,
		string $queuedMessage,
		?\Throwable $previous = null
	): array {
		try {
			$queued = \SplitPay\Core\DeferredMoneyOperationScheduler::enqueue( $payload );
		} catch ( \Throwable $exception ) {
			$adapter->addOrderNote( $failedNote );
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not queue the dispute reversal recovery.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		if ( ! $queued ) {
			$adapter->addOrderNote( $failedNote );
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not queue the dispute reversal recovery.',
				0,
				$previous // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		$adapter->addOrderNote( $queuedNote );
		return [ 'status' => 'deferred', 'message' => $queuedMessage ];
	}

	/**
	 * List the dispute event types this handler accepts. Used by the
	 * webhook dispatcher to decide whether to delegate to us.
	 *
	 * @return string[]
	 */
	public static function handledEventTypes(): array {
		return [
			'charge.dispute.created',
			'charge.dispute.won',
			'charge.dispute.lost',
			'charge.dispute.closed',
			'charge.dispute.funds_withdrawn',
			'charge.dispute.funds_reinstated',
		];
	}
}
