<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coexistence with Dokan's own payout system — the Dokan analog of
 * WCFMPayoutReconciler, but with a Dokan-specific default.
 *
 * Unlike WCFM (where Split Pay tends to REPLACE the marketplace payout), in Dokan
 * the normal arrangement is BOTH rails run: Dokan Stripe Express pays each listing
 * vendor their commission, and Split Pay only adds the per-product supplier
 * transfer. So the default mode is `coexist` — leave Dokan entirely alone. The
 * other modes apply only when a store uses Split Pay as its PRIMARY rail (i.e.
 * product auto-link is on), where Dokan ALSO paying the vendor would double-pay:
 *
 *   coexist   (default) — do nothing. Dokan pays primary vendors; Split Pay adds
 *                         supplier transfers. No detection-based warning.
 *   warn               — detect a live Dokan payout path and surface it (info/warn
 *                         decided by the card based on whether auto-link is on).
 *   reconcile          — best-effort mark Dokan handled (Pro-API-guarded; Dokan
 *                         core exposes no safe per-order "commission paid" flag, so
 *                         this never writes Dokan's balance ledger — it only stamps
 *                         an order note).
 *   guard              — neutralize Dokan Stripe Express AUTO-disbursement for
 *                         guarded orders via the `dokan_stripe_express_disburse_payment`
 *                         filter (StripeExpress\Controllers\Order). Returning false
 *                         there stops the immediate disbursement AND — because the
 *                         filter is evaluated BEFORE the per-order `DELAYED` tag is
 *                         written (Order.php:294 vs :314) — keeps the delayed
 *                         background queue from ever adopting the order. So one hook
 *                         covers all three disburse modes (ON_ORDER_PROCESSING /
 *                         ON_ORDER_COMPLETED / DELAYED) for orders placed while guard
 *                         is on. (Orders already tagged DELAYED before guard was
 *                         enabled are the one edge the filter can't retroactively
 *                         reclaim — a one-time migration concern, surfaced by warn.)
 *
 * Detection runs regardless of mode so the card can show the real state.
 *
 * Confirmed against Dokan Pro 5.0.6 / Stripe Express module 3.11.2. The guard filter
 * is a natural no-op when Stripe Express isn't the active rail (nothing applies it),
 * and every Dokan read is defensively guarded, so a version mismatch fails safe (no
 * fatal, no money moved).
 *
 * @since 3.8.0
 */
class DokanPayoutReconciler {

	private DokanIntegration $adapter;

	public function __construct( DokanIntegration $adapter ) {
		$this->adapter = $adapter;
	}

	public function registerHooks(): void {
		switch ( $this->mode() ) {
			case 'reconcile':
				add_action( 'spp_transfer_succeeded', [ $this, 'onTransferSucceeded' ], 10, 1 );
				break;
			case 'guard':
				// Veto Dokan Stripe Express's own vendor disbursement. This is the
				// CORRECT seam — the legacy option_dokan_withdraw filter is a no-op
				// against Stripe Express, whose payout is driven by disburse_mode, not
				// the dokan-lite withdrawal option. See guardDisbursement().
				add_filter( 'dokan_stripe_express_disburse_payment', [ $this, 'guardDisbursement' ], 10, 2 );
				break;
			case 'coexist':
			case 'warn':
			default:
				// No behaviour — Dokan runs its own payouts. statusChecks() reports state.
				break;
		}
	}

	public function mode(): string {
		$mode = $this->adapter->settingValue( 'spp_dokan_payout_mode' );
		return in_array( $mode, [ 'coexist', 'warn', 'reconcile', 'guard' ], true ) ? $mode : 'coexist';
	}

	/**
	 * Whether a Dokan payout path is live right now, with human reasons. Drives the
	 * card row (rendered as info when coexisting, warn when Split Pay also pays the
	 * vendor).
	 *
	 * @return array{active:bool,reasons:string[]}
	 */
	public function payoutPathActive(): array {
		$reasons = [];

		$methods = function_exists( 'dokan_withdraw_get_active_methods' ) ? dokan_withdraw_get_active_methods() : [];
		$methods = is_array( $methods ) ? array_values( array_filter( $methods ) ) : [];
		if ( ! empty( $methods ) ) {
			/* translators: %s: comma-separated Dokan withdraw method slugs. */
			$reasons[] = sprintf( __( 'Dokan withdraw method(s) enabled: %s', 'bsd-woo-stripe-connect-split-pay' ), implode( ', ', $methods ) );
		}

		// Legacy dokan-lite auto-disbursement schedule (non-Stripe-Express rails).
		if ( function_exists( 'dokan_get_option' ) ) {
			$schedule = dokan_get_option( 'disbursement_schedule', 'dokan_withdraw', '' );
			$autoMode = dokan_get_option( 'disbursement', 'dokan_withdraw', '' );
			if ( ( is_array( $autoMode ) && ! empty( $autoMode ) ) || ( is_string( $schedule ) && $schedule !== '' ) ) {
				$reasons[] = __( 'Dokan auto-disbursement schedule is configured', 'bsd-woo-stripe-connect-split-pay' );
			}
		}

		// Dokan Stripe Express disbursement mode — the modern rail that actually
		// pays vendors and that guard mode neutralizes. Read the gateway settings
		// option directly so we don't depend on the closed-source Settings class.
		$se = get_option( 'woocommerce_dokan_stripe_express_settings', [] );
		if ( is_array( $se ) && ( $se['enabled'] ?? 'no' ) === 'yes' ) {
			$disburse = (string) ( $se['disburse_mode'] ?? '' );
			if ( $disburse !== '' ) {
				/* translators: %s: Dokan Stripe Express disbursement mode (e.g. ON_ORDER_PROCESSING). */
				$reasons[] = sprintf( __( 'Dokan Stripe Express disbursement mode: %s', 'bsd-woo-stripe-connect-split-pay' ), $disburse );
			}
		}

		return [ 'active' => ! empty( $reasons ), 'reasons' => $reasons ];
	}

	// --- reconcile ------------------------------------------------------------

	/** @param array $payload spp_transfer_succeeded payload (order_id, destination, amount, transfer_id). */
	public function onTransferSucceeded( $payload ): void {
		$orderId = (int) ( is_array( $payload ) ? ( $payload['order_id'] ?? 0 ) : 0 );
		if ( $orderId <= 0 ) {
			return;
		}
		$guard = 'spp_dokan_recon_' . $orderId;
		if ( get_transient( $guard ) ) {
			return;
		}
		set_transient( $guard, 1, HOUR_IN_SECONDS );
		$this->markOrderHandled( $orderId );
	}

	/**
	 * Best-effort "Split Pay handled this" marker. Dokan core exposes no safe
	 * per-order commission-paid flag (its withdrawal model accrues a vendor BALANCE,
	 * not per-order paid rows), so we deliberately do NOT write Dokan's ledger here —
	 * we only stamp an order note for the admin. A site that needs Dokan's balance
	 * adjusted should run guard mode (neutralize auto-disbursement) instead.
	 */
	private function markOrderHandled( int $orderId ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $orderId ) : null;
		if ( $order && ! $order->get_meta( '_spp_dokan_reconciled', true ) ) {
			$order->add_order_note( __( 'Split Pay: supplier transfer(s) completed. Dokan still pays the listing vendor per its own withdrawal settings — review coexistence if Split Pay is your primary payout rail.', 'bsd-woo-stripe-connect-split-pay' ) );
			$order->update_meta_data( '_spp_dokan_reconciled', 1 );
			$order->save();
		}
	}

	// --- guard ----------------------------------------------------------------

	/**
	 * Guard mode: veto Dokan Stripe Express's own vendor disbursement so it never
	 * double-pays a vendor that Split Pay already pays. Hooked (only in guard mode)
	 * on Dokan's `dokan_stripe_express_disburse_payment` filter — returning false
	 * makes the Stripe Express order controller skip disbursement, and because the
	 * filter is evaluated before the per-order DELAYED tag is written it also keeps
	 * the delayed background queue from adopting the order (see class docblock).
	 *
	 * Scope is filterable so an integrator can restrict which orders are neutralized;
	 * default: all (guard mode means Split Pay is the primary rail for the store).
	 *
	 * @param mixed $disburse Dokan's proposed decision (bool).
	 * @param mixed $order    WC_Order.
	 * @return mixed false to suppress Dokan's disbursement, else the original value.
	 */
	public function guardDisbursement( $disburse, $order = null ) {
		if ( ! apply_filters( 'spp_dokan_guard_should_suppress_disbursement', true, $order ) ) {
			return $disburse;
		}
		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) && ! $order->get_meta( '_spp_dokan_guard_suppressed', true ) ) {
			$order->add_order_note( __( 'Split Pay (guard mode): suppressed Dokan Stripe Express auto-disbursement for this order — Split Pay is the primary payout rail.', 'bsd-woo-stripe-connect-split-pay' ) );
			$order->update_meta_data( '_spp_dokan_guard_suppressed', 1 );
			$order->save();
		}
		return false;
	}
}
