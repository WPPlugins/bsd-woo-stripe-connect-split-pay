<?php
/**
 * Universal Stripe system — migration context + opt-in notice (3.8.0).
 *
 * 3.8.0 adds the Universal Stripe Gateway: vendor transfers fire on ANY
 * Stripe-backed gateway from a SINGLE platform key (auto-detected), superseding
 * the per-gateway key chain. Adoption is OPTIONAL and non-destructive — the
 * existing per-gateway keys remain as a fallback, so nothing breaks if a merchant
 * never opts in. This module provides:
 *   - spp_universal_migration_context(): a cheap, render-time snapshot of the
 *     merchant's CURRENT setup vs the universal single-key model (consumed by the
 *     Connection/Status tab card and the opt-in notice). No Stripe call.
 *   - a one-time, dismissible "meet the Universal Stripe system" admin notice for
 *     installs UPGRADING from a previous version (an existing Stripe setup is
 *     detected) that haven't opted in or dismissed it — links to the Status tab.
 *
 * The actual opt-in (a real PlatformDetector::detect() + persist identity) runs
 * in BSD_SCA::spp_universal_optin() (AJAX), not here.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Set to '1' when the merchant adopts the universal single-platform-key model. */
const SPP_UNIVERSAL_OPTIN_OPTION = 'spp_universal_gateway_optin';

/** Per-user dismissal flag for the upgrade notice (user-meta, not option). */
const SPP_UNIVERSAL_NOTICE_DISMISS = 'spp_universal_migration_notice_dismissed';

/** True once the merchant has opted into the universal Stripe system. */
function spp_universal_is_opted_in(): bool {
	return get_option( SPP_UNIVERSAL_OPTIN_OPTION, '' ) === '1';
}

/** Mask a secret key for display — admin-only context, but never echo it whole. */
function spp_universal_mask_key( $key ): string {
	$key = (string) $key;
	if ( $key === '' ) {
		return '';
	}
	if ( strlen( $key ) <= 12 ) {
		return str_repeat( '•', 8 );
	}
	return substr( $key, 0, 8 ) . '••••' . substr( $key, -4 );
}

/**
 * Resolve the display mode ('test'|'live') without a Stripe call: confirmed mode
 * first, then the official gateway's flag, then which platform key is configured.
 */
function spp_universal_display_mode(): string {
	$mode = (string) get_option( 'spp_platform_confirmed_mode', '' );
	if ( $mode === 'test' || $mode === 'live' ) {
		return $mode;
	}
	// Prefer the mode that actually has a configured platform key — that is where
	// the merchant's keys (and therefore their charges) live. A single gateway's
	// test/live toggle can disagree with this (e.g. the official WC-Stripe gateway
	// set to live while the only Stripe keys on file are test), so the toggle is
	// only a tiebreaker, never the primary signal.
	if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
		$has_live = \SplitPay\Core\PlatformDetector::platformKey( 'live' ) !== '';
		$has_test = \SplitPay\Core\PlatformDetector::platformKey( 'test' ) !== '';
		if ( $has_live && ! $has_test ) {
			return 'live';
		}
		if ( $has_test && ! $has_live ) {
			return 'test';
		}
	}
	$wcs = get_option( 'woocommerce_stripe_settings' );
	if ( is_array( $wcs ) && isset( $wcs['testmode'] ) ) {
		return $wcs['testmode'] === 'yes' ? 'test' : 'live';
	}
	return 'test';
}

/**
 * A cheap, render-time snapshot for the migration card + notice. No Stripe call.
 *
 * @return array{
 *   opted_in:bool, mode:string, gateways:array<int,array{id:string,name:string,active:bool,key:string}>,
 *   active_gateway_count:int, universal_key:string, platform:array{connected:bool,id:string,name:string,mode:string},
 *   has_existing_setup:bool
 * }
 */
function spp_universal_migration_context(): array {
	$mode    = spp_universal_display_mode();
	$is_test = ( $mode === 'test' );

	// WooCommerce Stripe (official).
	$wc_active = class_exists( '\\WC_Stripe' ) || class_exists( '\\WC_Stripe_Webhook_Handler' );
	$wc_key    = (string) get_option( $is_test ? 'spp_wc_stripe_test_secret_key' : 'spp_wc_stripe_live_secret_key', '' );
	if ( $wc_key === '' ) {
		$wc_key = (string) get_option( $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key', '' );
	}

	// Payment Plugins for Stripe.
	$pp_active = function_exists( 'stripe_wc' );
	$pp_key    = (string) get_option( $is_test ? 'spp_pp_stripe_test_secret_key' : 'spp_pp_stripe_live_secret_key', '' );
	if ( $pp_key === '' && $pp_active ) {
		// Display-only read-through: Payment Plugins keeps its own key in
		// woocommerce_stripe_api_settings (secret_key_test / secret_key_live).
		// Show it (masked) so the card reflects the already-configured key rather
		// than looking empty. PlatformDetector reads the same source at runtime.
		$pp_opts = get_option( 'woocommerce_stripe_api_settings' );
		if ( is_array( $pp_opts ) ) {
			$pp_key = (string) ( $is_test ? ( $pp_opts['secret_key_test'] ?? '' ) : ( $pp_opts['secret_key_live'] ?? '' ) );
		}
	}

	// FluentCart Stripe.
	$fc_active = defined( 'FLUENTCART_VERSION' ) || function_exists( 'fluentCart' );
	$fc_key    = (string) get_option( $is_test ? 'spp_fc_stripe_test_secret_key' : 'spp_fc_stripe_live_secret_key', '' );
	if ( $fc_key === '' && $fc_active ) {
		// Display-only read-through: FluentCart exposes its key only via its own
		// settings class; surface it (masked) when it matches the displayed mode.
		try {
			if ( class_exists( '\\SplitPay\\Integrations\\FluentCart\\Gateways\\FCStripeGateway' ) ) {
				$fc_gw = new \SplitPay\Integrations\FluentCart\Gateways\FCStripeGateway();
				if ( $fc_gw->isActive() && $fc_gw->isTestMode() === $is_test ) {
					$fc_key = (string) $fc_gw->getSecretKey();
				}
			}
		} catch ( \Throwable $e ) {
			// FluentCart not usable here — leave $fc_key as-is (empty).
		}
	}

	$gateways = array(
		array( 'id' => 'wc_stripe', 'name' => __( 'WooCommerce Stripe', 'bsd-woo-stripe-connect-split-pay' ), 'active' => $wc_active, 'key' => spp_universal_mask_key( $wc_key ) ),
		array( 'id' => 'payment_plugins', 'name' => __( 'Payment Plugins for Stripe', 'bsd-woo-stripe-connect-split-pay' ), 'active' => $pp_active, 'key' => spp_universal_mask_key( $pp_key ) ),
		array( 'id' => 'fluentcart', 'name' => __( 'FluentCart Stripe', 'bsd-woo-stripe-connect-split-pay' ), 'active' => $fc_active, 'key' => spp_universal_mask_key( $fc_key ) ),
	);

	$active_count = 0;
	foreach ( $gateways as $g ) {
		if ( $g['active'] ) {
			$active_count++;
		}
	}

	$canonical = class_exists( '\\SplitPay\\Core\\PlatformDetector' )
		? \SplitPay\Core\PlatformDetector::platformKey( $mode )
		: '';

	return array(
		'opted_in'             => spp_universal_is_opted_in(),
		'mode'                 => $mode,
		'gateways'             => $gateways,
		'active_gateway_count' => $active_count,
		'universal_key'        => spp_universal_mask_key( $canonical ),
		'platform'             => array(
			'connected' => get_option( 'spp_platform_account_id', '' ) !== '',
			'id'        => (string) get_option( 'spp_platform_account_id', '' ),
			'name'      => (string) get_option( 'spp_platform_account_name', '' ),
			'mode'      => (string) get_option( 'spp_platform_confirmed_mode', $mode ),
		),
		'has_existing_setup'   => ( $active_count > 0 ),
	);
}

/**
 * One-time, dismissible upgrade notice. Shown only to installs with an existing
 * Stripe setup (upgraders — fresh installs get the wizard instead) that have not
 * opted in and not dismissed it. Links to the Connection/Status tab where the
 * full benefits + before/after diff + opt-in button live.
 */
function spp_universal_migration_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( spp_universal_is_opted_in() ) {
		return;
	}
	if ( get_user_meta( get_current_user_id(), SPP_UNIVERSAL_NOTICE_DISMISS, true ) ) {
		return;
	}
	$ctx = spp_universal_migration_context();
	if ( ! $ctx['has_existing_setup'] ) {
		return; // fresh install → the setup wizard handles onboarding, not this notice
	}

	$url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=status' );

	echo '<div class="notice notice-info is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_UNIVERSAL_NOTICE_DISMISS ) . '">';
	echo '<p><strong>' . esc_html__( 'Split Pay 3.8.0: meet the Universal Stripe system', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . esc_html__( 'Heads up — this changes behavior: Split Pay now fires vendor transfers for ANY order that carries a Stripe charge from your platform account, whichever Stripe-backed gateway took the payment (previously only the official WooCommerce Stripe gateway and Payment Plugins triggered transfers). Charges that are not in your platform account are detected and skipped, so a transfer is never misfired. Your per-gateway keys keep working; adopting the single-platform-key setup below is the only optional part.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
	echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'See what changes for your store', 'bsd-woo-stripe-connect-split-pay' ) . '</a></p>';
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_universal_migration_notice' );
