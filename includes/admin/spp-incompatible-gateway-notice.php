<?php
/**
 * Incompatible-gateway admin notice (3.8.0).
 *
 * When Split Pay detects an order it cannot split because the charge is not in
 * the merchant's PLATFORM Stripe account — WooCommerce Payments (charge lives in
 * a WooPayments-managed account) or any gateway using a different Stripe account
 * — it fires the `spp_incompatible_gateway_detected` action. We record the
 * affected order(s) and surface a dismissible admin banner explaining why no
 * transfer was created (a hard Stripe constraint of separate charges and
 * transfers, not a bug), so the merchant isn't left wondering about a missing
 * payout. Mirrors the mode-mismatch notice (includes/admin/spp-mode-mismatch-notice.php).
 *
 * Registered ALWAYS (the action fires during webhook / cron transfer processing,
 * not only in wp-admin), so the record survives to the next admin page load.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SPP_INCOMPATIBLE_GATEWAY_OPTION = 'bsd_spp_incompatible_gateway_notices';

/**
 * Record an incompatible-gateway detection.
 *
 * @param int    $order_id     The affected order id.
 * @param string $gateway_slug The detected incompatible gateway slug (e.g.
 *                             'woocommerce_payments' / 'charge_not_in_platform_account').
 */
function spp_record_incompatible_gateway( $order_id, $gateway_slug = '' ): void {
	$order_id = (int) $order_id;
	if ( $order_id <= 0 ) {
		return;
	}
	$notices = get_option( SPP_INCOMPATIBLE_GATEWAY_OPTION, array() );
	if ( ! is_array( $notices ) ) {
		$notices = array();
	}
	$notices[ (string) $order_id ] = array(
		'order_id' => $order_id,
		'gateway'  => (string) $gateway_slug,
		'time'     => time(),
	);
	if ( count( $notices ) > 25 ) {
		$notices = array_slice( $notices, -25, null, true );
	}
	update_option( SPP_INCOMPATIBLE_GATEWAY_OPTION, $notices, false );
}
add_action( 'spp_incompatible_gateway_detected', __NAMESPACE__ . '\\spp_record_incompatible_gateway', 10, 2 );

/**
 * Render the dismissible admin banner while there are recorded detections.
 * Dismissing it deletes SPP_INCOMPATIBLE_GATEWAY_OPTION via the shared
 * persist-dismiss AJAX (the option key is whitelisted in
 * class-bsd-sca.php::persist_dismiss_notice), so it reappears only on a NEW
 * detection.
 */
function spp_render_incompatible_gateway_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notices = get_option( SPP_INCOMPATIBLE_GATEWAY_OPTION, array() );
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

	echo '<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_INCOMPATIBLE_GATEWAY_OPTION ) . '">';
	echo '<p><strong>' . esc_html__( 'Split Pay: some orders could not be split (charge not in your platform Stripe account)', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . esc_html__( 'These orders were paid through WooCommerce Payments or a gateway that settles into a different Stripe account, so the charge does not live in your platform account. Stripe\'s separate charges and transfers requires the charge to be on your platform, so no vendor transfer could be created — this is a Stripe constraint, not a failed payment. To split payments automatically, accept payment through a Stripe gateway that uses your own platform keys (the official WooCommerce Stripe gateway or Payment Plugins for Stripe).', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
	if ( ! empty( $links ) ) {
		echo '<p>' . esc_html__( 'Affected orders:', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . wp_kses_post( implode( ', ', $links ) ) . '</p>';
	}
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_incompatible_gateway_notice' );

/**
 * sc-7420 — warn BEFORE the first failed order, not after it.
 *
 * The notice above is order-driven: it can only appear once
 * `spp_incompatible_gateway_detected` has fired during order processing. So a
 * store on WooPayments — bundled with WooCommerce, and the default for a large
 * share of new stores — installs Split Pay, configures vendors and splits, sells,
 * and is told nothing at all while no vendor is ever paid. Every notice on five
 * admin screens was enumerated on a real WooPayments install: none mentioned it.
 * That silence is a plausible root cause behind the whole "configured correctly
 * but no split and no email" ticket family (Bailey, Witchy, Yuliana).
 *
 * GatewayCompatibility::classify() already knows the answer without an order, so
 * the only thing wrong was the trigger. This asks the SAME classifier at admin
 * load and warns when NO enabled payment method can be a transfer source.
 *
 * Deliberately narrow, in both directions:
 * - It fires on the ABSENCE of any usable gateway, not the presence of an
 *   incompatible one, so a supported store that also offers PayPal or Cash on
 *   Delivery — i.e. nearly every store — sees nothing and stays byte-identical.
 * - It renders live and writes no option, so the order-driven record above is
 *   untouched and no state accumulates.
 * - It only reads. It does not block activation or touch checkout: CR-CARLOS-WOOPAY
 *   already shows SPP + WooPayments can break checkout outright, and making that
 *   worse would be a bigger harm than the silence this fixes.
 *
 * @since 3.8.2
 */
function spp_render_no_transfer_source_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Per-user dismissal (whitelisted in class-bsd-sca.php::persist_dismiss_notice).
	if ( get_user_meta( get_current_user_id(), 'spp_no_transfer_source_notice_dismissed', true ) ) {
		return;
	}
	if ( ! class_exists( '\\SplitPay\\Core\\GatewayCompatibility' ) ) {
		return;
	}

	// Scoped to Split Pay's own screens, for two reasons. The story asked for "an
	// SPP admin screen", and — the reason that actually matters — scan() walks every
	// registered gateway with ReflectionClass and calls get_plugins() to name the
	// owning plugin. Running that on EVERY wp-admin page load would be a real
	// performance regression on every page of the merchant's site, in exchange for
	// nothing: a merchant who never opens Split Pay does not need Split Pay's banner.
	// Matched on "contains", not "starts with": the MAIN settings screen is
	// `bsd-split-pay-stripe-connect-woo-settings` (bsd- prefix), the vendor screen is
	// `split-pay-stripe-connect`, and the wizard is `spp-setup-wizard` — a
	// starts-with test on either prefix silently misses the screen that matters most.
	$spp_screen = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check, no state change.
	if ( strpos( $spp_screen, 'split-pay' ) === false && strpos( $spp_screen, 'spp-' ) !== 0 ) {
		return;
	}

	$rows = \SplitPay\Core\GatewayCompatibility::scan( true );
	if ( empty( $rows ) ) {
		// WooCommerce not loaded yet, or no payment method enabled at all. Nothing
		// reliable to say — silence beats a guess on a half-built store.
		return;
	}

	foreach ( $rows as $row ) {
		$verdict = (string) ( $row['verdict'] ?? '' );
		if ( \SplitPay\Core\GatewayCompatibility::COMPATIBLE === $verdict
			|| \SplitPay\Core\GatewayCompatibility::UNKNOWN === $verdict ) {
			// At least one enabled method's charges can fund a transfer. UNKNOWN
			// counts: it is Stripe-backed and the Status tab's "Verify against
			// Stripe" is the right place to settle it — not a scary banner.
			return;
		}
	}

	$names = array();
	foreach ( $rows as $row ) {
		$title = (string) ( $row['title'] ?? $row['id'] ?? '' );
		if ( $title !== '' ) {
			$names[ $title ] = true;
		}
	}

	echo '<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="spp_no_transfer_source_notice_dismissed">';
	echo '<p><strong>' . esc_html__( 'Split Pay is not able to split any payment on this store yet', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . esc_html__( 'None of your enabled payment methods settles into your own platform Stripe account, so Split Pay cannot create a vendor transfer for any order — including orders you take right now. Stripe\'s separate charges and transfers requires the charge to be on your platform account. WooCommerce Payments settles into a WooPayments-managed account and cannot be used as a transfer source. To split payments, enable the official WooCommerce Stripe gateway or Payment Plugins for Stripe, using your own Stripe keys.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
	if ( ! empty( $names ) ) {
		echo '<p>' . esc_html__( 'Currently enabled:', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . esc_html( implode( ', ', array_slice( array_keys( $names ), 0, 8 ) ) ) . '</p>';
	}
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_no_transfer_source_notice' );
