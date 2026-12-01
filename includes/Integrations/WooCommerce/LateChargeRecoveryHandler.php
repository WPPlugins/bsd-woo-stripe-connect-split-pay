<?php
declare( strict_types=1 );

namespace SplitPay\Integrations\WooCommerce;

use SplitPay\Core\IntegrationRegistry;
use SplitPay\Core\StripeService;
use SplitPay\Integrations\WooCommerce\Adapters\WCOrderAdapter;
use SplitPay\Integrations\WooCommerce\Gateways\WCStripeGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Late-charge recovery (payment_intent.succeeded / charge.succeeded)
 * webhook handler — fires the vendor split for a genuinely-paid order whose
 * normal transfer trigger never ran because the order was CANCELLED/FAILED
 * before the charge settled.
 *
 * BUSINESS PROBLEM (M5 money-miss)
 * -------------------------------
 * For the official WooCommerce Stripe gateway, SPP's transfer trigger is
 * `woocommerce_payment_complete` → WooCommerceIntegration::handlePaymentComplete().
 * If an order is CANCELLED before the charge settles — WooCommerce's hold-stock
 * timer auto-cancels an unpaid order, or a deferred/async authorization is
 * captured later — and the Stripe charge then SUCCEEDS, nothing fires the split:
 *
 *   - SPP intentionally IGNORES payment_intent.succeeded / charge.succeeded in
 *     the webhook listener (check_for_webhook) — WC Stripe completes the order
 *     and handlePaymentComplete owns the success transfers.
 *   - But a cancelled order never re-enters woocommerce_payment_complete, and the
 *     only status-transition recovery (rearmPendingChargeSettlement) CLEARS its
 *     marker on the Cancelled transition.
 *
 * Result: a real, captured, unrefunded charge → no vendor transfer, no auto
 * recovery, and (pre-3.8.1) the manual Retry button hidden on cancelled orders.
 * The platform keeps 100% of a payment the vendor is owed.
 *
 * WHAT THIS DOES
 * --------------
 * On payment_intent.succeeded / charge.succeeded, for the NARROW case of an
 * already-cancelled/failed order that Split Pay never processed and whose charge
 * is genuinely payable, it re-drives the EXISTING order-complete path
 * (handlePaymentComplete) so the split runs through the one, canonical engine.
 * For every normal in-flight payment it no-ops in a handful of cheap reads (the
 * order is not cancelled), so the existing payment_complete path fires as usual
 * and there is never a double-fire.
 *
 * SAFETY / IDEMPOTENCY
 * --------------------
 *   - NON-cancelled orders return immediately (status guard) — a normal payment is
 *     not cancelled, so this handler cannot race or double-fire with the standard
 *     woocommerce_payment_complete trigger.
 *   - is_transfer_process_done short-circuits any already-split order.
 *   - An event-specific order-meta marker makes a re-delivery of the SAME event a
 *     no-op (same pattern as ChargeFailedHandler — checked at the top, recorded
 *     only after a successful recovery so a transient charge-fetch error can never
 *     permanently suppress recovery).
 *   - A STRICT payability guard fetches the charge fresh and requires it to be
 *     succeeded + captured + fully unrefunded before doing anything — so a voided,
 *     uncaptured, or (partially) refunded charge can never trigger a payout.
 *   - The transfer itself runs ONLY through handlePaymentComplete, whose engine
 *     re-verifies charge.status==='succeeded' + platform-account membership under a
 *     per-order GET_LOCK with salted idempotency keys — the ultimate exactly-once
 *     money-safety backstop. This handler adds NO new engine/transfer logic.
 *   - The whole entry point is try/caught: running at priority 9 BEFORE WC Stripe's
 *     priority-10 handler, a fatal here would break order completion site-wide, so
 *     it must never throw.
 *
 * @package SplitPay
 * @since 3.8.1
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

class LateChargeRecoveryHandler {

	/**
	 * Order statuses this handler is allowed to recover. A cancelled or failed
	 * order whose charge nonetheless succeeded is the exact money-miss this fixes.
	 * Any other status (pending/processing/on-hold/completed/refunded) is handled
	 * by the normal payment_complete path (or must never be paid), so we bail.
	 */
	private const RECOVERABLE_STATUSES = [ 'cancelled', 'failed' ];

	/**
	 * Process a success webhook payload. Called from the webhook entry point AFTER
	 * signature verification + event-id dedupe have already passed. Designed to be
	 * CHEAP: the common case (a normal, non-cancelled order) returns in a few reads.
	 *
	 * @param string $eventType One of payment_intent.succeeded | charge.succeeded.
	 * @param object $eventBody json_decode'd webhook body — Stripe Event object.
	 * @return array{status:string, message?:string}
	 */
	public static function handle( string $eventType, $eventBody ): array {
		// Priority-9 listener, ahead of WC Stripe's priority-10 handler: a fatal
		// here would break order completion for EVERY event, so nothing below may
		// escape as an exception.
		try {
			return self::process( $eventType, $eventBody );
		} catch ( \Throwable $e ) {
			return [ 'status' => 'error', 'message' => 'late-charge recovery threw: ' . $e->getMessage() ];
		}
	}

	/**
	 * Inner worker — all logic lives here so handle() can wrap it in one guard.
	 *
	 * @param string $eventType
	 * @param object $eventBody
	 * @return array{status:string, message?:string}
	 */
	private static function process( string $eventType, $eventBody ): array {
		$obj = $eventBody->data->object ?? null;
		if ( ! $obj ) {
			return [ 'status' => 'error', 'message' => 'Missing event object' ];
		}

		// 1. Resolve the charge id and then the WC order it belongs to.
		$chargeId = self::resolveChargeId( $eventType, $obj );
		if ( '' === $chargeId ) {
			return [ 'status' => 'no_charge', 'message' => 'Could not resolve a charge id from the success event' ];
		}

		if ( ! class_exists( '\WC_Stripe_Helper' ) ) {
			return [ 'status' => 'error', 'message' => 'WC Stripe helper unavailable; cannot resolve order' ];
		}

		// sc-7418: resolve through the shared charge-id → intent-id → source-id chain.
		// The legacy source-id-only lookup here is why Michael McHugh's order (an
		// auto-cancelled unpaid order charged hours later, CR-MICHAEL-10074) never
		// split: on a PaymentIntents store nothing carries _stripe_source_id, so
		// late-charge recovery — the whole point of this handler — found no order.
		$piId  = (string) ( $obj->payment_intent ?? ( 'payment_intent' === ( $obj->object ?? '' ) ? ( $obj->id ?? '' ) : '' ) );
		$order = StripeOrderResolver::resolve( $chargeId, $piId );

		// 2. No order → nothing to recover.
		if ( ! $order ) {
			return [ 'status' => 'order_not_found', 'message' => 'No WC order matches charge ' . $chargeId ];
		}

		$orderId = (int) $order->get_id();

		// 3. Already split (this webhook re-firing, the normal payment_complete
		//    path, or a retry) → nothing to do. The normal path owns these.
		if ( ! empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
			return [ 'status' => 'already_processed', 'message' => 'Order ' . $orderId . ' already split' ];
		}

		// 4. RECOVER ONLY genuinely cancelled/failed orders. A normal in-flight
		//    payment is not cancelled, so we no-op here and the existing
		//    woocommerce_payment_complete trigger fires it — never a double-fire.
		$status = (string) $order->get_status();
		if ( ! in_array( $status, self::RECOVERABLE_STATUSES, true ) ) {
			return [ 'status' => 'not_recoverable_status', 'message' => 'Order ' . $orderId . ' status "' . $status . '" is not cancelled/failed' ];
		}

		$adapter = new WCOrderAdapter( $order, '' );

		// 5. Idempotency marker (event-id + charge scoped). Checked here; RECORDED
		//    only after a successful recovery below — so a transient charge-fetch
		//    failure never permanently blocks a genuine recovery (ChargeFailedHandler
		//    pattern). Upstream check_for_webhook dedupe already blocks re-delivery
		//    of the same event id; this is the per-order backstop.
		$idemKey = 'spp_latecharge_handled_' . md5( (string) ( $eventBody->id ?? '' ) . '|' . $chargeId );
		if ( ! empty( $adapter->getOrderMeta( $idemKey ) ) ) {
			return [ 'status' => 'already_handled', 'message' => 'Event already recovered for order ' . $orderId ];
		}

		// 6. STRICT payability guard — resolve the platform key and require the
		//    charge to be genuinely payable (succeeded + captured + fully
		//    unrefunded) before we drive any transfer. Fetches the charge FRESH so
		//    a since-refunded/voided charge can never trigger a payout.
		$gateway = new WCStripeGateway();
		$apiKey  = $gateway->getTransferSecretKey();
		if ( '' === $apiKey ) {
			$apiKey = $gateway->getSecretKey();
		}
		if ( '' === $apiKey ) {
			// No key configured — cannot verify OR transfer. Do NOT record the marker
			// so recovery can still happen once a key is present. handlePaymentComplete
			// would fail the same way, so we stop here rather than pay-note the order.
			return [ 'status' => 'no_api_key', 'message' => 'No Stripe API key configured; cannot verify charge ' . $chargeId ];
		}

		$stripe = new StripeService( $apiKey );
		if ( ! self::chargeIsPayable( $stripe, $chargeId ) ) {
			return [ 'status' => 'not_payable', 'message' => 'Charge ' . $chargeId . ' is not a captured, unrefunded, succeeded charge' ];
		}

		// 7. Drive the transfer through the EXISTING, canonical path. No engine
		//    logic is duplicated here: handlePaymentComplete re-resolves the gateway
		//    + key, skips WooPayments, honours the delayed-transfer hold, and runs
		//    the engine under its per-order GET_LOCK with salted idempotency keys.
		$integration = IntegrationRegistry::getInstance()->getById( 'woocommerce' );
		if ( ! $integration instanceof WooCommerceIntegration ) {
			// Registry not populated (unexpected on a live webhook, which fires long
			// after plugins_loaded) — a fresh instance behaves identically because
			// handlePaymentComplete is self-contained and holds no per-request state.
			$integration = new WooCommerceIntegration();
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: order status, 2: Stripe charge id, 3: Stripe event id. */
				__( 'Split Pay: LATE-CHARGE RECOVERY — this order is %1$s but its Stripe charge %2$s later succeeded and is captured & unrefunded. Re-driving the vendor split via the standard payment-complete path (event %3$s).', 'bsd-woo-stripe-connect-split-pay' ),
				$status,
				$chargeId,
				(string) ( $eventBody->id ?? '' )
			)
		);

		$integration->handlePaymentComplete( $orderId );

		// 8. Record the marker so a re-delivery of THIS event is a no-op. Set only
		//    now (after driving the transfer) — mirrors ChargeFailedHandler.
		$adapter->setOrderMeta( $idemKey, '1' );

		if ( function_exists( 'do_action' ) ) {
			do_action( 'pts_increment_counter', 'late_charge_recovered' );
		}

		return [ 'status' => 'recovered', 'message' => 'Re-drove split for cancelled/failed order ' . $orderId . ' with payable charge ' . $chargeId ];
	}

	/**
	 * STRICT payability guard. Fetches the charge FRESH from Stripe and returns
	 * true ONLY when it is genuinely payable: status === 'succeeded' AND
	 * captured === true AND refunded === false AND amount_refunded === 0. Fails
	 * CLOSED — any missing field or API error returns false, so we never pay out
	 * on a charge we could not positively verify.
	 *
	 * Shared, single source of truth: the late-charge webhook path AND the manual
	 * cancelled/failed retry path (WooCommerceIntegration::retryTransfers) both call
	 * this so the guard is byte-identical in both places.
	 *
	 * @param StripeService $stripe   Platform-keyed Stripe service.
	 * @param string        $chargeId The ch_… id to verify.
	 * @return bool True iff the charge is a captured, unrefunded, succeeded charge.
	 */
	public static function chargeIsPayable( StripeService $stripe, string $chargeId ): bool {
		if ( '' === $chargeId ) {
			return false;
		}
		try {
			$charge = $stripe->retrieveCharge( $chargeId );
		} catch ( \Throwable $e ) {
			return false; // Fail closed — never pay a charge we could not verify.
		}

		return ( ( $charge->status ?? '' ) === 'succeeded' )
			&& ( ( $charge->captured ?? false ) === true )
			&& ( ( $charge->refunded ?? true ) === false )
			&& ( (int) ( $charge->amount_refunded ?? 0 ) === 0 );
	}

	/**
	 * Resolve the succeeded charge id from either event shape.
	 *   - charge.succeeded:              data.object.id (the charge itself).
	 *   - payment_intent.succeeded:      data.object.latest_charge, else the first
	 *     entry of data.object.charges.data[].
	 */
	private static function resolveChargeId( string $eventType, $obj ): string {
		if ( 'charge.succeeded' === $eventType ) {
			return (string) ( $obj->id ?? '' );
		}

		// payment_intent.succeeded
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
	 * Event types this handler accepts. Used by the webhook dispatcher to decide
	 * whether to delegate to us.
	 *
	 * @return string[]
	 */
	public static function handledEventTypes(): array {
		return [
			'payment_intent.succeeded',
			'charge.succeeded',
		];
	}
}
