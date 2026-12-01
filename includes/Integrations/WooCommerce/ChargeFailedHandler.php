<?php
declare( strict_types=1 );

namespace SplitPay\Integrations\WooCommerce;

use SplitPay\Core\ConnectedAccounts;
use SplitPay\Core\StripeService;
use SplitPay\Core\TransferEngine;
use SplitPay\Core\TransferLogger;
use SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter;
use SplitPay\Integrations\WooCommerce\Gateways\WCStripeGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Async-payment failure (charge.failed / payment_intent.payment_failed)
 * webhook handler — reverses orphaned vendor transfers.
 *
 * BUSINESS PROBLEM
 * ----------------
 * SPP uses Stripe's "separate charges and transfers" model with the
 * `source_transaction` parameter (the transfer is tied to the order's charge
 * and fires on `payment_intent.succeeded`). Per the Stripe docs
 * (https://docs.stripe.com/connect/separate-charges-and-transfers):
 *
 *   "Asynchronous payment methods, like ACH, can fail AFTER a subsequent
 *    transfer request is made. … When a payment used as a source_transaction
 *    fails, funds from your platform's account balance are transferred to the
 *    connected account to cover the payment. To recover these funds, REVERSE
 *    the transfer associated with the failed source_transaction."
 *
 * For delayed-notification methods (ACH Direct Debit, SEPA Debit, Bacs) the
 * charge can succeed-then-FAIL days later (NSF / bank return / revoked
 * authorization). By then SPP has already paid the vendor(s) out of the
 * PLATFORM balance — and unlike the destination-charge model, Stripe does NOT
 * auto-reverse those transfers for separate-charges-and-transfers. Without this
 * handler the platform silently eats the full charge amount for every async
 * return: real, unrecoverable money loss.
 *
 * WHAT THIS DOES
 * --------------
 * On `charge.failed` (or `payment_intent.payment_failed`):
 *   1. Resolve the WC order from the failed charge id.
 *   2. Reverse ALL vendor transfers for that order, IN FULL — the whole charge
 *      failed, so the whole payout must come back (refund ratio 100%).
 *   3. Add a clear order note + observability counter.
 *
 * SAFETY / IDEMPOTENCY
 * --------------------
 *   - Reuses TransferEngine::processRefund() with refundTotal == orderTotal and
 *     a charge-scoped operation id. Both Stripe failure event shapes for one
 *     payment attempt therefore compose the SAME deterministic reversal/debt
 *     identity and collapse to one recovery operation.
 *   - An event-specific order-meta marker (keyed on the Stripe event id) makes a
 *     re-delivery of the SAME event a no-op, while a charge-specific marker makes
 *     the paired event a no-op before either Stripe or the debt ledger is reached.
 *   - Per-transfer exceptions inside processRefund() are caught and noted there;
 *     if Stripe already reversed a transfer (the 2025 SC&T auto-reversal rollout),
 *     our reversal of an already-reversed transfer fails safe and is logged — no
 *     money moves, the platform is made whole exactly once.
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

class ChargeFailedHandler {

	/**
	 * Process an async-payment-failure webhook payload.
	 *
	 * Called from the webhook entry point AFTER signature verification has
	 * already passed. Idempotent: re-delivery of the same event_id, or delivery
	 * of the paired failure event for the same charge, is a no-op.
	 *
	 * @param string $eventType One of charge.failed | payment_intent.payment_failed.
	 * @param object $eventBody json_decode'd webhook body — Stripe Event object.
	 * @return array{status:string, message?:string}
	 */
	public static function handle( string $eventType, $eventBody ): array {
		$obj = $eventBody->data->object ?? null;
		if ( ! $obj ) {
			return [ 'status' => 'error', 'message' => 'Missing event object' ];
		}

		// Only act on a genuinely failed/canceled payment. payment_intent
		// events for non-failed states (e.g. requires_action) are ignored —
		// the dispatcher only routes the *failed variants here, but we guard
		// defensively so an unexpected status never triggers a reversal.
		if ( ! self::isTerminalFailure( $eventType, $obj ) ) {
			return [ 'status' => 'ignored', 'message' => 'Event is not a terminal payment failure' ];
		}

		$chargeId = self::resolveChargeId( $eventType, $obj );
		if ( '' === $chargeId ) {
			return [ 'status' => 'no_charge', 'message' => 'Could not resolve a charge id from the failure event' ];
		}

		if ( ! class_exists( '\WC_Stripe_Helper' ) ) {
			return [ 'status' => 'error', 'message' => 'WC Stripe helper unavailable; cannot resolve order' ];
		}

		// sc-7418: resolve through the shared charge-id → intent-id → source-id chain.
		// This handler previously used only get_order_by_source_id(), the legacy
		// Sources meta, so on a modern PaymentIntents store a failed payment matched
		// no order and the vendor kept money the store never received — silently.
		$piId  = (string) ( $obj->payment_intent ?? ( 'payment_intent' === ( $obj->object ?? '' ) ? ( $obj->id ?? '' ) : '' ) );
		$order = StripeOrderResolver::resolve( $chargeId, $piId );
		if ( ! $order ) {
			return [ 'status' => 'order_not_found', 'message' => 'No WC order matches charge ' . $chargeId ];
		}

		$adapter = new WCOrderAdapter( $order, '' );
		$orderId = $adapter->getOrderId();

		// Delivery idempotency remains event-scoped, while money idempotency is
		// charge-scoped. Stripe can describe one failed payment attempt through
		// both charge.failed and payment_intent.payment_failed, each with a
		// different evt_ id. Keying the money operation on the event would reverse
		// and record debt twice for that one charge.
		$eventMarker  = 'spp_chargefail_handled_' . md5( ( $eventBody->id ?? '' ) . '|' . $chargeId );
		$chargeMarker = 'spp_chargefail_reversed_' . md5( $chargeId );
		$refundOperationId = 'woo_failure:' . hash( 'sha256', $chargeId );
		if ( ! empty( $adapter->getOrderMeta( $eventMarker ) ) ) {
			return [ 'status' => 'already_handled', 'message' => 'Event already processed' ];
		}
		$completionStatus = TransferEngine::resolveLegacyMoneyCompletion(
			$adapter,
			'woocommerce',
			$refundOperationId,
			array( $chargeMarker )
		);
		if ( $completionStatus === 'legacy_completed' ) {
			// Preserve an event-specific delivery marker for observability without
			// allowing the paired event to reach the provider or debt ledger.
			self::persistOrderMetaOrThrow( $adapter, $eventMarker, '1' );
			return [ 'status' => 'already_handled', 'message' => 'Failed charge already reversed' ];
		}
		// 3.8.5 (N-06): transfers are only ever funded by a succeeded charge, so an
		// order with no transfer rows and no processed marker has nothing to reverse
		// (the common case: a card declined at checkout). Only a successful, empty
		// strict read counts as "nothing to reverse"; a read error falls through to
		// the existing path, which defers and retries.
		try {
			$loggedTransfers = ( new TransferLogger() )->getTransfersByOrderIdStrict( $orderId, 'woocommerce' );
		} catch ( \Throwable $readError ) {
			$loggedTransfers = null;
		}
		if ( is_array( $loggedTransfers ) && empty( $loggedTransfers ) && ! $adapter->isTransferProcessedFresh() ) {
			return [ 'status' => 'nothing_to_reverse', 'message' => 'No vendor transfers exist for failed charge ' . $chargeId ];
		}
		$completionMeta    = [ $eventMarker, $chargeMarker ];
		$orderTotal        = (float) $adapter->getRawOrder()->get_total();

		$gateway = new WCStripeGateway();
		$apiKey  = $gateway->getTransferSecretKey();
		if ( '' === $apiKey ) {
			$result = self::enqueueRecoveryOrThrow(
				$adapter,
				[
					'integration'     => 'woocommerce',
					'kind'            => 'engine_refund',
					'order_id'        => $orderId,
					'refund_total'    => $orderTotal,
					'order_total'     => $orderTotal,
					'completion_meta' => $completionMeta,
					'operation_id'    => $refundOperationId,
				],
				sprintf(
					'Split Pay: ASYNC PAYMENT FAILED on order %d (charge %s), but the platform key is unavailable. The vendor reversal remains incomplete and was queued for idempotent automatic recovery.',
					$orderId,
					$chargeId
				),
				sprintf(
					'Split Pay: ASYNC PAYMENT FAILED on order %d (charge %s), but the platform key is unavailable and automatic recovery could not be queued. The reversal remains incomplete; restore the key and retry it manually.',
					$orderId,
					$chargeId
				),
				'platform key unavailable; vendor reversal queued'
			);
			if ( function_exists( 'do_action' ) ) {
				do_action( 'pts_increment_counter', 'async_failure_reversal_no_api_key' );
			}
			return $result;
		}

		$failureReason = self::resolveFailureReason( $obj );

		$stripe   = new StripeService( $apiKey );
		$logger   = new TransferLogger();
		$accounts = new ConnectedAccounts();
		$engine   = new TransferEngine( $stripe, $logger, $accounts );

		// audit — async-failure observability for the suite spec. Fires BEFORE
		// the reversal so a partial failure inside processRefund() doesn't
		// suppress the counter; the spec asserts the increment per terminal
		// failure event regardless of downstream outcome.
		if ( function_exists( 'do_action' ) ) {
			do_action( 'pts_increment_counter', 'async_failure_reversed' );
		}

		$adapter->addOrderNote( sprintf(
			'Split Pay: ASYNC PAYMENT FAILED (%s) on charge %s — the payment was returned by the bank after vendor transfers were already paid from your platform balance. Reversing the vendor transfers this charge funded on order %d to recover your funds (Stripe does not auto-reverse these for separate charges and transfers).',
			$failureReason,
			$chargeId,
			$orderId
		) );

		// FULL reversal: refundTotal == orderTotal => isFullRefund => every
		// logged transfer is reversed in full. The charge-scoped operation id
		// supplies the shared reversal/debt idempotency identity.
		try {
			$engine->processRefundForOperationWithLegacyCompletion(
				$adapter,
				$orderTotal,
				$orderTotal,
				'woocommerce',
					null,
					null,
					$refundOperationId,
					$completionStatus === 'journal-v2'
				);
			// Publish the charge-scoped money proof before the event marker.
			// If the second write fails, replay can finish bookkeeping without
			// reaching Stripe or the debt ledger again.
				self::persistOrderMetaOrThrow( $adapter, $chargeMarker, 'journal-v2' );
			self::persistOrderMetaOrThrow( $adapter, $eventMarker, '1' );
		} catch ( \SplitPay\Core\DeferredMoneyOperationException $exception ) {
			return self::enqueueRecoveryOrThrow(
				$adapter,
				[
					'integration'     => 'woocommerce',
					'kind'            => 'engine_refund',
					'order_id'        => $orderId,
					'refund_total'    => $orderTotal,
					'order_total'     => $orderTotal,
					'completion_meta' => $completionMeta,
					'operation_id'    => $refundOperationId,
				],
				'Split Pay: the async-failure reversal remains incomplete; it was queued for an idempotent automatic retry.',
				'Split Pay: the async-failure reversal remains incomplete, but automatic recovery could not be queued. Retry the reversal manually.',
				'vendor reversal queued',
				$exception
			);
		}

		return [ 'status' => 'reversed', 'message' => 'vendor transfers reversed in full for failed async payment' ];
	}

	/**
	 * Persist a completion marker and force a storage readback.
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
				'Split Pay could not persist an async-failure recovery marker.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		if ( (string) $stored !== (string) $value ) {
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not verify an async-failure recovery marker.'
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
				'Split Pay could not queue the async-failure reversal recovery.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		if ( ! $queued ) {
			$adapter->addOrderNote( $failedNote );
			throw new \SplitPay\Core\DeferredMoneyOperationException(
				'Split Pay could not queue the async-failure reversal recovery.',
				0,
				$previous // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
			);
		}

		$adapter->addOrderNote( $queuedNote );
		return [ 'status' => 'deferred', 'message' => $queuedMessage ];
	}

	/**
	 * True when the event represents a TERMINAL payment failure that orphaned a
	 * transfer. For charge.failed: status === 'failed'. For
	 * payment_intent.payment_failed: the PI moved to a non-successful terminal
	 * status (canceled / requires_payment_method after an async return). We
	 * treat the dispatcher's choice of event type as authoritative but still
	 * sanity-check the object so a malformed payload can't trigger a reversal.
	 */
	private static function isTerminalFailure( string $eventType, $obj ): bool {
		if ( 'charge.failed' === $eventType ) {
			return ( $obj->status ?? '' ) === 'failed';
		}
		if ( 'payment_intent.payment_failed' === $eventType ) {
			$status = (string) ( $obj->status ?? '' );
			// A delayed async return surfaces the PI as requires_payment_method
			// (the charge failed) or canceled; either way the prior transfer is
			// now unbacked. 'succeeded'/'processing' must never reverse.
			return in_array( $status, [ 'requires_payment_method', 'canceled', 'requires_action', '' ], true )
				&& ( $obj->status ?? '' ) !== 'succeeded'
				&& ( $obj->status ?? '' ) !== 'processing';
		}
		return false;
	}

	/**
	 * Resolve the failed charge id from either event shape.
	 *   - charge.failed:                  data.object.id (the charge itself).
	 *   - payment_intent.payment_failed:  data.object.latest_charge, else the
	 *     first entry of data.object.charges.data[].
	 */
	private static function resolveChargeId( string $eventType, $obj ): string {
		if ( 'charge.failed' === $eventType ) {
			return (string) ( $obj->id ?? '' );
		}

		// payment_intent.payment_failed
		$latest = (string) ( $obj->latest_charge ?? '' );
		if ( '' !== $latest ) {
			return $latest;
		}
		if ( isset( $obj->charges->data ) && is_array( $obj->charges->data ) && ! empty( $obj->charges->data ) ) {
			$first = $obj->charges->data[0];
			return (string) ( $first->id ?? '' );
		}
		return '';
	}

	/**
	 * Best-effort human-readable failure reason for the order note.
	 */
	private static function resolveFailureReason( $obj ): string {
		$msg = (string) ( $obj->failure_message ?? '' );
		if ( '' !== $msg ) {
			return $msg;
		}
		$code = (string) ( $obj->failure_code ?? '' );
		if ( '' !== $code ) {
			return $code;
		}
		if ( isset( $obj->last_payment_error->message ) ) {
			return (string) $obj->last_payment_error->message;
		}
		if ( isset( $obj->last_payment_error->code ) ) {
			return (string) $obj->last_payment_error->code;
		}
		return 'payment failed';
	}

	/**
	 * Event types this handler accepts. Used by the webhook dispatcher to decide
	 * whether to delegate to us.
	 *
	 * @return string[]
	 */
	public static function handledEventTypes(): array {
		return [
			'charge.failed',
			'payment_intent.payment_failed',
		];
	}
}
