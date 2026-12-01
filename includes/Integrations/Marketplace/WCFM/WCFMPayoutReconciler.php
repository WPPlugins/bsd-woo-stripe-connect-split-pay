<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * §4 coexistence — keep Split Pay (the money rail) from double-paying alongside
 * WCFM's own payout system. A selectable mode (spp_wcfm_payout_mode), default the
 * least invasive:
 *
 *   warn      (default) — detect a live WCFM payout path and surface a warning.
 *                         Touches nothing in WCFM. This is exactly Vanessa's
 *                         current reality and unblocks her with zero WCFM risk.
 *   reconcile          — compatibility safety mode: leave WCFM's stored
 *                         settings, checkout gateways and manual withdrawals
 *                         intact, block scheduled and order-status automatic
 *                         withdrawals, and (3.8.5, opt-in) mark one WCFM
 *                         commission line paid when the Split Pay product
 *                         transfer for that exact order line succeeded.
 *   guard              — retain the stricter compatibility label while applying
 *                         the same narrow automatic-trigger block as Reconcile.
 *
 * Live detection runs regardless of mode so the card always shows the real risk.
 *
 * Confirmed WCFM surface: option `wcfm_withdrawal_options` (payment_methods,
 * withdrawal_mode, request_auto_approve) and WCFM's own split gateway slug
 * `stripe_split`.
 *
 * Guard and Reconcile deliberately do not filter WCFM's options: they disable
 * only its automatic withdrawal triggers and, since 3.8.5 and only when "Mark
 * WCFM order lines paid" is on, set a pending commission row to completed for
 * the single order line whose transfer succeeded.
 *
 * @since 3.8.0
 */
class WCFMPayoutReconciler {

	/** Gateway slugs that disburse to vendors automatically (double-pay risk). */
	private const AUTO_GATEWAYS = [ 'stripe_split', 'stripe', 'paypal', 'skrill', 'wirecard' ];

	private WCFMIntegration $adapter;

	public function __construct( WCFMIntegration $adapter ) {
		$this->adapter = $adapter;
	}

	public function registerHooks(): void {
		switch ( $this->mode() ) {
			case 'reconcile':
			case 'guard':
				add_filter( 'wcfmmp_auto_withdrawal_status', [ $this, 'blockAutomaticWithdrawalStatuses' ], PHP_INT_MAX, 1 );
				if ( isset( $GLOBALS['WCFMmp'] ) && is_object( $GLOBALS['WCFMmp'] ) ) {
					remove_action( 'wcfmmp_withdrawal_periodic_scheduler', [ $GLOBALS['WCFMmp'], 'wcfmmp_withdrawal_periodic_scheduler_check' ], 10 );
				}
				// 3.8.5 (opt-in, off by default): Split Pay is the payout rail in these
				// modes, so show WCFM's own commission line as paid once that line's
				// transfer succeeded. Off keeps 3.8.4's behaviour on upgraded sites.
				if ( $this->adapter->settingValue( 'spp_wcfm_mark_lines_paid' ) === '1' ) {
					add_action( 'spp_transfer_succeeded', [ $this, 'onTransferSucceeded' ], 10, 1 );
				}
				break;
			case 'warn':
			default:
				// Detection only — the card's statusChecks() surfaces the warning.
				break;
		}
	}

	public function mode(): string {
		$mode = $this->adapter->settingValue( 'spp_wcfm_payout_mode' );
		return in_array( $mode, [ 'warn', 'reconcile', 'guard' ], true ) ? $mode : 'warn';
	}

	/**
	 * Whether a WCFM payout path is live right now, with human reasons. Drives the
	 * always-on card warning regardless of the selected mode.
	 *
	 * @return array{active:bool,reasons:string[]}
	 */
	public function payoutPathActive(): array {
		$reasons = [];
		$opts    = $this->readTrueWithdrawalOptions();

		$methods = isset( $opts['payment_methods'] ) && is_array( $opts['payment_methods'] ) ? $opts['payment_methods'] : [];
		$autoOn  = array_values( array_intersect( $methods, self::AUTO_GATEWAYS ) );
		if ( ! empty( $autoOn ) ) {
			/* translators: %s: comma-separated WCFM gateway slugs. */
			$reasons[] = sprintf( __( 'WCFM payout gateway(s) enabled: %s', 'bsd-woo-stripe-connect-split-pay' ), implode( ', ', $autoOn ) );
		}

		$withdrawalMode = (string) ( $opts['withdrawal_mode'] ?? '' );
		if ( in_array( $withdrawalMode, [ 'by_schedule', 'by_order_status' ], true ) ) {
			/* translators: %s: WCFM withdrawal mode. */
			$reasons[] = sprintf( __( 'WCFM auto-disburses (withdrawal mode: %s)', 'bsd-woo-stripe-connect-split-pay' ), $withdrawalMode );
		}

		if ( (string) ( $opts['request_auto_approve'] ?? '' ) === 'yes' ) {
			$reasons[] = __( 'WCFM auto-approves withdrawal requests', 'bsd-woo-stripe-connect-split-pay' );
		}

		return [ 'active' => ! empty( $reasons ), 'reasons' => $reasons ];
	}

	// --- reconcile ------------------------------------------------------------

	/**
	 * Prevent WCFM's by-order-status automatic withdrawal path from matching any
	 * order status. Manual withdrawal requests and checkout gateways are untouched.
	 *
	 * @param mixed $statuses WCFM's configured automatic withdrawal statuses.
	 * @return array
	 */
	public function blockAutomaticWithdrawalStatuses( $statuses ): array {
		return [];
	}

	/**
	 * 3.8.5 (Reconcile/Guard with "Mark WCFM order lines paid" on): mark WCFM's
	 * commission line paid when the Split Pay transfer for that exact order line
	 * reached the line's vendor.
	 * WCFM shows "UNPAID" while withdraw_status is 'pending' and "PAID" once it is
	 * 'completed'. One successful transfer proves one order line, never the whole
	 * order, so only that vendor's row for that order item is touched; store-wide
	 * (no order item) transfers, shipping and add-on legs (no 'subtotal' leg) and
	 * debt-only settlements are left alone. A vendor who gets shipping or tax
	 * through WCFM is skipped too: WCFM's row then includes that part, Split Pay
	 * did not pay it, and WCFM withdrawals only pick up pending rows.
	 *
	 * @param array $payload spp_transfer_succeeded payload (order_id, destination, transfer_id, item_context).
	 */
	public function onTransferSucceeded( $payload ): void {
		global $wpdb;
		if ( ! is_array( $payload ) || ! isset( $GLOBALS['WCFMmp'] ) || ! is_object( $wpdb ) ) {
			return;
		}
		$orderId = (int) ( $payload['order_id'] ?? 0 );
		$itemId  = (int) ( $payload['item_context']['order_item_id'] ?? 0 );
		if ( $orderId <= 0 || $itemId <= 0 || (string) ( $payload['transfer_id'] ?? '' ) === '' || ( $payload['item_context']['leg'] ?? '' ) !== 'subtotal' ) {
			return;
		}
		// 3.8.5: self-guarded. This is a display-only side effect on a shared hook;
		// a failure here must never stop later spp_transfer_succeeded listeners
		// (vendor and customer emails). The line simply stays "UNPAID" in WCFM.
		try {
			$vendorId = ( new VendorAccountResolver() )->vendorIdForAccount( (string) ( $payload['destination'] ?? '' ) );
			if ( $vendorId <= 0 ) {
				return;
			}
			$wcfmVendor = $GLOBALS['WCFMmp']->wcfmmp_vendor ?? null;
			if ( ! is_object( $wcfmVendor )
				|| ! method_exists( $wcfmVendor, 'is_vendor_get_shipping' ) || ! method_exists( $wcfmVendor, 'is_vendor_get_tax' )
				|| $wcfmVendor->is_vendor_get_shipping( $vendorId ) || $wcfmVendor->is_vendor_get_tax( $vendorId ) ) {
				return;
			}
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}wcfm_marketplace_orders SET withdraw_status = 'completed', commission_paid_date = %s WHERE order_id = %d AND item_id = %d AND vendor_id = %d AND withdraw_status = 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WCFM's own table name from the trusted prefix.
				current_time( 'mysql' ),
				$orderId,
				$itemId,
				$vendorId
			) );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( 'Split Pay: could not mark WCFM order ' . $orderId . ' line ' . $itemId . ' as paid: ' . $e->getMessage() );
			}
		}
	}

	// --- helpers --------------------------------------------------------------

	/**
	 * WCFM's TRUE stored withdrawal option, for HONEST double-pay detection.
	 *
	 * Read the raw stored row so detection reflects WCFM's real configuration even
	 * if another extension filters the option at read time. Split Pay itself does
	 * not filter or rewrite this option in Guard or Reconcile mode.
	 *
	 * @return array
	 */
	private function readTrueWithdrawalOptions(): array {
		global $wpdb;
		// Guard every precondition so a context without a full $wpdb (unit/mock, or
		// an atypically-shaped drop-in) degrades to get_option() instead of erroring.
		if ( isset( $wpdb ) && is_object( $wpdb )
			&& method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' )
			&& property_exists( $wpdb, 'options' ) && ! empty( $wpdb->options )
		) {
			try {
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'wcfm_withdrawal_options' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb->options is a trusted core property; option_name is bound.
				if ( $raw === null ) {
					return [];
				}
				$opts = maybe_unserialize( $raw );
				return is_array( $opts ) ? $opts : [];
			} catch ( \Throwable $e ) {
				// fall through to get_option()
			}
		}
		$opts = get_option( 'wcfm_withdrawal_options', [] );
		return is_array( $opts ) ? $opts : [];
	}

}
