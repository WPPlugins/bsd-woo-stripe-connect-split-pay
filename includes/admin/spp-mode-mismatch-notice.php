<?php
/**
 * Mode-mismatch admin notice (3.7.5).
 *
 * When Split Pay fails a transfer because a vendor's Stripe Connect account is in a
 * different mode (test vs live) than the API key used, TransferEngine fires the
 * `spp_transfer_mode_mismatch` action. We record the affected order(s) and surface a
 * prominent, dismissible admin banner telling the merchant to re-onboard the vendor in
 * the matching mode and retry — turning Stripe's cryptic "No such destination: a similar
 * object exists in test mode, but a live mode key was used" into a one-line self-serve
 * fix. (Production: a live store with test-mode vendor accounts.)
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SPP_MODE_MISMATCH_OPTION = 'bsd_spp_mode_mismatch_notices';

/**
 * Record a mode-mismatch transfer failure.
 *
 * Registered ALWAYS (the `spp_transfer_mode_mismatch` action fires during webhook / cron
 * transfer processing, not only in wp-admin), so the record survives to the next admin
 * page load. Deduped by order+account and capped to avoid unbounded option growth.
 *
 * @param array $ctx { order_id, destination, amount, error }.
 */
function spp_record_mode_mismatch( $ctx ): void {
	$order_id = isset( $ctx['order_id'] ) ? (int) $ctx['order_id'] : 0;
	$account  = isset( $ctx['destination'] ) ? (string) $ctx['destination'] : '';
	if ( $order_id <= 0 && '' === $account ) {
		return;
	}
	$notices = get_option( SPP_MODE_MISMATCH_OPTION, array() );
	if ( ! is_array( $notices ) ) {
		$notices = array();
	}
	$notices[ $order_id . '|' . $account ] = array(
		'order_id' => $order_id,
		'account'  => $account,
		'time'     => time(),
	);
	if ( count( $notices ) > 25 ) {
		$notices = array_slice( $notices, -25, null, true );
	}
	update_option( SPP_MODE_MISMATCH_OPTION, $notices, false );
}
add_action( 'spp_transfer_mode_mismatch', __NAMESPACE__ . '\\spp_record_mode_mismatch', 10, 1 );

/**
 * Self-clear (3.8.0): when a transfer to an account SUCCEEDS, that account is
 * provably fine in the current mode, so drop any stale mismatch entries for it.
 * This is why the false "payouts blocked" banner finally goes away on its own —
 * previously it stuck until manually dismissed even after payouts resumed.
 * Registered ALWAYS (the success action fires during webhook/cron processing).
 *
 * @param array $ctx { order_id, destination, amount, transfer_id }.
 */
function spp_clear_mode_mismatch_on_success( $ctx ): void {
	$account = isset( $ctx['destination'] ) ? (string) $ctx['destination'] : '';
	if ( $account === '' ) {
		return;
	}
	$notices = get_option( SPP_MODE_MISMATCH_OPTION, array() );
	if ( ! is_array( $notices ) || ! $notices ) {
		return;
	}
	$changed = false;
	foreach ( $notices as $k => $n ) {
		if ( isset( $n['account'] ) && (string) $n['account'] === $account ) {
			unset( $notices[ $k ] );
			$changed = true;
		}
	}
	if ( ! $changed ) {
		return;
	}
	if ( $notices ) {
		update_option( SPP_MODE_MISMATCH_OPTION, $notices, false );
	} else {
		delete_option( SPP_MODE_MISMATCH_OPTION );
	}
}
add_action( 'spp_transfer_succeeded', __NAMESPACE__ . '\\spp_clear_mode_mismatch_on_success', 10, 1 );

/**
 * Render the dismissible admin banner while there are recorded mismatches. Dismissing it
 * (the X) deletes SPP_MODE_MISMATCH_OPTION via the shared persist-dismiss AJAX (the option
 * key is whitelisted in class-bsd-sca.php::persist_dismiss_notice), so it reappears only if
 * a NEW mismatch occurs.
 */
function spp_render_mode_mismatch_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notices = get_option( SPP_MODE_MISMATCH_OPTION, array() );
	if ( empty( $notices ) || ! is_array( $notices ) ) {
		return;
	}

	$order_ids = array();
	foreach ( $notices as $n ) {
		$oid = (int) ( $n['order_id'] ?? 0 );
		if ( $oid > 0 ) {
			$order_ids[ $oid ] = true;
		}
	}
	$order_ids = array_keys( $order_ids );

	$links = array();
	foreach ( array_slice( $order_ids, 0, 12 ) as $oid ) {
		$links[] = '<a href="' . esc_url( admin_url( 'post.php?post=' . $oid . '&action=edit' ) ) . '">#' . esc_html( (string) $oid ) . '</a>';
	}
	$onboard_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=vendor-onboarding' );

	echo '<div class="notice notice-error is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_MODE_MISMATCH_OPTION ) . '">';
	echo '<p><strong>' . esc_html__( 'Split Pay: vendor payouts blocked by a Stripe live/test mode mismatch', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . wp_kses_post(
		sprintf(
			/* translators: %s: link to the Vendor Onboarding settings tab. */
			__( 'One or more vendor Stripe Connect accounts are in a different mode (test vs live) than your store\'s Stripe API key, so Stripe refused the transfers — this is a configuration issue, not a failed payment. Re-onboard the affected vendor(s) from %s in your store\'s current mode, then use the &ldquo;Retry Split Pay Transfers&rdquo; order action.', 'bsd-woo-stripe-connect-split-pay' ),
			'<a href="' . esc_url( $onboard_url ) . '">' . esc_html__( 'Split Pay &rarr; Vendor Onboarding', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
		)
	) . '</p>';
	if ( ! empty( $links ) ) {
		echo '<p>' . esc_html__( 'Affected orders:', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . wp_kses_post( implode( ', ', $links ) ) . '</p>';
	}
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_mode_mismatch_notice' );

/**
 * Count connected accounts in the store's current Stripe mode and in the other one.
 *
 * Rows with no saved mode (synced before 3.7.5 recorded one) count as connected
 * in the current mode, the way ConnectedAccounts::getStoredAccounts( $mode )
 * lists them, so an old store never gets a false warning.
 *
 * @param array  $totals Saved mode => number of accounts (one GROUP BY query).
 * @param string $mode   Store's current mode: test|live.
 * @return array{current:int,other:int}
 */
function spp_connected_account_counts_by_mode( array $totals, string $mode ): array {
	$mode    = ( $mode === 'test' ) ? 'test' : 'live';
	$current = 0;
	$other   = 0;
	foreach ( $totals as $row_mode => $count ) {
		$row_mode = strtolower( trim( (string) $row_mode ) );
		if ( $row_mode === $mode || ! in_array( $row_mode, array( 'test', 'live' ), true ) ) {
			$current += (int) $count;
		} else {
			$other += (int) $count;
		}
	}
	return array(
		'current' => $current,
		'other'   => $other,
	);
}

/**
 * The Test/Live warning box: shown when no vendor is connected in the store's
 * current Stripe mode (the most common setup mix-up: vendors connected in Live
 * while the store runs in Test, or the other way round; "Sync" then shows 0 and
 * every transfer fails). Links to the current mode's connect link on the
 * Connect Status tab.
 *
 * @param string $mode               Store's current mode: test|live.
 * @param int    $current            Vendors connected in that mode.
 * @param int    $other              Vendors connected only in the other mode.
 * @param string $connect_status_url Connect Status tab URL.
 * @return string HTML, or '' when a vendor is connected in the current mode.
 */
function spp_no_vendors_in_mode_notice_html( string $mode, int $current, int $other, string $connect_status_url ): string {
	if ( $current > 0 ) {
		return '';
	}
	$mode       = ( $mode === 'test' ) ? 'test' : 'live';
	$other_mode = ( $mode === 'test' ) ? 'live' : 'test';
	$names      = array(
		'test' => __( 'Test mode', 'bsd-woo-stripe-connect-split-pay' ),
		'live' => __( 'Live mode', 'bsd-woo-stripe-connect-split-pay' ),
	);

	/* translators: %s: "Test mode" or "Live mode". */
	$headline = sprintf( __( 'No vendor is connected in %s, the mode your store is in, so no vendor can be paid on new orders.', 'bsd-woo-stripe-connect-split-pay' ), $names[ $mode ] );
	if ( $other > 0 ) {
		$detail = sprintf(
			/* translators: 1: number of vendors, 2: the other mode, 3: the store's mode. */
			_n(
				'%1$d vendor is connected in %2$s only. Stripe keeps Test and Live accounts apart, so vendors must also connect in %3$s.',
				'%1$d vendors are connected in %2$s only. Stripe keeps Test and Live accounts apart, so vendors must also connect in %3$s.',
				$other,
				'bsd-woo-stripe-connect-split-pay'
			),
			$other,
			$names[ $other_mode ],
			$names[ $mode ]
		);
	} else {
		/* translators: %s: "Test mode" or "Live mode". */
		$detail = sprintf( __( 'Send your vendors the %s connect link so they can connect their Stripe account.', 'bsd-woo-stripe-connect-split-pay' ), $names[ $mode ] );
	}
	/* translators: %s: "Test mode" or "Live mode". */
	$link_text = sprintf( __( 'Get the %s connect link', 'bsd-woo-stripe-connect-split-pay' ), $names[ $mode ] );
	$link_url  = $connect_status_url . '#spp-connect-link-' . $mode;

	return '<div class="notice notice-warning inline spp-no-vendors-in-mode" data-spp-mode="' . esc_attr( $mode ) . '">'
		. '<p><strong>' . esc_html( $headline ) . '</strong></p>'
		. '<p>' . esc_html( $detail ) . ' <a href="' . esc_url( $link_url ) . '">' . esc_html( $link_text ) . '</a></p>'
		. '</div>';
}

/**
 * Show the Test/Live warning box at the top of the Split Pay settings page.
 * Reads only the local accounts table (no Stripe call). The caller shows it
 * only once the current mode's platform key is set up (otherwise the key
 * messages come first).
 */
function spp_render_no_vendors_in_mode_notice(): void {
	global $bsd_sca;
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) || empty( $bsd_sca ) || ! is_object( $wpdb ) || ! defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
		return;
	}
	// Stay silent where vendors' accounts can come from somewhere other than
	// this table (a marketplace's own vendor settings, or an add-on filtering the
	// account list): a false "no vendor can be paid" would send the owner
	// re-onboarding vendors who are fine.
	if ( function_exists( 'dokan' ) || class_exists( 'WCFM' ) || has_filter( 'spp_get_stored_accounts' ) ) {
		return;
	}
	$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
	try {
		$mode = (string) $bsd_sca->active_stripe_mode();
		// One small query (counts per saved mode), not the whole account list.
		$suppress = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_results( "SELECT bsd_account_mode AS m, COUNT(*) AS n FROM {$table} WHERE bsd_account_id <> '' GROUP BY bsd_account_mode", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- plugin table name, no user input.
		$wpdb->suppress_errors( $suppress );
	} catch ( \Throwable $e ) {
		return;
	}
	if ( ! is_array( $found ) || '' !== (string) $wpdb->last_error ) {
		return; // e.g. an old table without the mode column: never warn by mistake.
	}
	$totals = array();
	foreach ( $found as $row ) {
		$key            = strtolower( trim( (string) ( $row['m'] ?? '' ) ) );
		$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + (int) ( $row['n'] ?? 0 );
	}
	$counts = spp_connected_account_counts_by_mode( $totals, $mode );
	// Escaped inside spp_no_vendors_in_mode_notice_html().
	echo spp_no_vendors_in_mode_notice_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$mode,
		$counts['current'],
		$counts['other'],
		admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=connect-status' )
	);
}
