<?php
/**
 * Marketplace walling-off admin notices (3.8.x).
 *
 * Split Pay supports vanilla WooCommerce, WCFM, and Dokan from one codebase, but a
 * given store should only ever be configured for the marketplace it actually runs.
 * Two cross-mode hazards are surfaced here as dismissible admin notices:
 *
 *   1. STALE SETTINGS — a marketplace's settings (e.g. a 'wcfm_membership' commission
 *      source) left behind in spp_marketplace_settings after that marketplace plugin
 *      is deactivated. The per-product / global / bulk UI already gates its read-only
 *      lock on MarketplaceRegistry::isActive(), so a stale value no longer drives the
 *      wrong UI — but we still offer a one-click cleanup so the leftover can't confuse
 *      a later reactivation or a support session. We NEVER auto-clear (a deactivation
 *      may be temporary): the admin chooses. (Decision: "Gate + cleanup prompt".)
 *
 *   2. COEXISTENCE — both WCFM and Dokan active at once. Split Pay is designed for one
 *      marketplace at a time; with both present their commission filters and payout
 *      coexistence modes can fight (e.g. Dokan's spp_product_recipient_transfer at
 *      priority 12 silently wins over WCFM's at 10), which may route the wrong
 *      transfer %. We warn and recommend keeping one active.
 *
 * Mirrors the dismissible-notice conventions in spp-mode-mismatch-notice.php: the
 * native "X" persists via the shared persist-dismiss AJAX (the user-meta keys below
 * are allow-listed in class-bsd-sca.php::persist_dismiss_notice). Loaded unconditionally
 * from the main plugin bootstrap; every handler gates on manage_options.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 * @since   3.8.0 (marketplace walling-off)
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Per-user "I dismissed this" flags, allow-listed in BSD_SCA::persist_dismiss_notice().

/**
 * True when at least one of the given marketplace adapters has its 3.8.0
 * master switch (spp_<id>_enabled) turned on. Notices about marketplace
 * coexistence/behavior are noise while every integration is off.
 *
 * @param array<int,object> $adapters Present marketplace adapters.
 */
function spp_walling_any_integration_enabled( array $adapters ): bool {
	foreach ( $adapters as $adapter ) {
		if ( method_exists( $adapter, 'settingValue' ) && method_exists( $adapter, 'id' )
			&& $adapter->settingValue( 'spp_' . $adapter->id() . '_enabled' ) === '1' ) {
			return true;
		}
	}
	return false;
}
const SPP_STALE_MP_DISMISS_META   = 'spp_stale_marketplace_notice_dismissed';
const SPP_COEXIST_MP_DISMISS_META = 'spp_marketplace_coexist_notice_dismissed';
// admin-post action + per-user "just cleared" feedback transient prefix.
const SPP_CLEAR_STALE_ACTION      = 'spp_clear_stale_marketplace';
const SPP_CLEARED_TRANSIENT       = 'spp_stale_mp_cleared_';
// Per-user dismissal for the "Product Extras (PEWC) integration is in Beta" heads-up.
const SPP_PEWC_BETA_DISMISS_META = 'spp_pewc_beta_notice_dismissed';

/**
 * The marketplace registry singleton, or null if the class isn't loaded.
 *
 * @return \SplitPay\Core\MarketplaceRegistry|null
 */
function spp_walling_registry() {
	if ( ! class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) ) {
		return null;
	}
	return \SplitPay\Core\MarketplaceRegistry::getInstance();
}

/**
 * Inactive marketplaces that still carry non-default saved settings.
 *
 * For each registered adapter that is NOT present(), compare every key in its
 * settingsSchema() against the stored spp_marketplace_settings value; a difference
 * from the schema default means the admin actually changed it, so it's a meaningful
 * leftover worth offering to clear (a default-valued leftover is harmless and is
 * intentionally NOT reported, to avoid nagging). settingsSchema() is a pure array, so
 * it is safe to call on an inactive adapter.
 *
 * @return array<string,array{label:string,keys:string[]}> Keyed by adapter id.
 */
function spp_walling_stale_report(): array {
	$registry = spp_walling_registry();
	if ( $registry === null ) {
		return array();
	}
	$stored = get_option( 'spp_marketplace_settings', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	$report = array();
	foreach ( $registry->getAll() as $adapter ) {
		if ( $adapter->present() ) {
			continue; // Active marketplace — its settings are legitimate, not stale.
		}
		$stale_keys = array();
		foreach ( $adapter->settingsSchema() as $key => $def ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			$default = isset( $def['default'] ) ? (string) $def['default'] : '';
			if ( (string) $stored[ $key ] !== $default ) {
				$stale_keys[] = $key;
			}
		}
		if ( $stale_keys ) {
			$report[ $adapter->id() ] = array(
				'label' => $adapter->label(),
				'keys'  => $stale_keys,
			);
		}
	}
	return $report;
}

/**
 * Render the stale-marketplace-settings notice with a one-click cleanup per leftover.
 */
function spp_render_stale_marketplace_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( get_user_meta( get_current_user_id(), SPP_STALE_MP_DISMISS_META, true ) ) {
		return; // Acknowledged by this user.
	}
	$report = spp_walling_stale_report();
	if ( ! $report ) {
		return;
	}

	$labels = array();
	foreach ( $report as $info ) {
		$labels[] = $info['label'];
	}

	echo '<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_STALE_MP_DISMISS_META ) . '">';
	echo '<p><strong>' . esc_html__( 'Split Pay: settings left over from an inactive marketplace', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . esc_html(
		sprintf(
			/* translators: %s: comma-separated marketplace name(s), e.g. "WCFM". */
			__( 'Split Pay still has saved settings for %s, which is no longer active on this site. They are already ignored (only your active setup applies), but you can clear them so they don\'t resurface if you reinstall a marketplace later.', 'bsd-woo-stripe-connect-split-pay' ),
			implode( ', ', $labels )
		)
	) . '</p>';
	echo '<p>';
	foreach ( $report as $id => $info ) {
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . SPP_CLEAR_STALE_ACTION . '&mp=' . rawurlencode( $id ) ),
			SPP_CLEAR_STALE_ACTION . '_' . $id
		);
		echo '<a href="' . esc_url( $url ) . '" class="button" style="margin-right:8px;">' . esc_html(
			sprintf(
				/* translators: %s: marketplace name, e.g. "WCFM". */
				__( 'Clear stale %s settings', 'bsd-woo-stripe-connect-split-pay' ),
				$info['label']
			)
		) . '</a>';
	}
	echo '</p>';
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_stale_marketplace_notice' );

/**
 * Handle the nonce-protected one-click cleanup. Clears only an INACTIVE marketplace's
 * own schema keys (never an active marketplace's), plus WCFM's per-plan override option,
 * then redirects back to the Integrations tab with a one-time success flag.
 */
function spp_handle_clear_stale_marketplace(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ) );
	}
	$id = isset( $_GET['mp'] ) ? sanitize_key( wp_unslash( $_GET['mp'] ) ) : '';
	check_admin_referer( SPP_CLEAR_STALE_ACTION . '_' . $id );

	$registry = spp_walling_registry();
	$adapter  = $registry ? $registry->getById( $id ) : null;
	// Defensive: only ever clear settings for a marketplace that is genuinely inactive.
	if ( $adapter === null || $adapter->present() ) {
		spp_walling_redirect_after_clear( '' );
		return;
	}

	$stored = get_option( 'spp_marketplace_settings', array() );
	if ( is_array( $stored ) ) {
		foreach ( array_keys( $adapter->settingsSchema() ) as $key ) {
			unset( $stored[ $key ] );
		}
		update_option( 'spp_marketplace_settings', $stored );
	}

	// WCFM also stores per-plan transfer overrides in their own option.
	if ( $id === 'wcfm' ) {
		delete_option( 'spp_wcfm_plan_transfer_overrides' );
	}

	// A fresh stale state should be able to re-notify this user later.
	delete_user_meta( get_current_user_id(), SPP_STALE_MP_DISMISS_META );

	set_transient( SPP_CLEARED_TRANSIENT . get_current_user_id(), $adapter->label(), MINUTE_IN_SECONDS );
	spp_walling_redirect_after_clear( $id );
}
add_action( 'admin_post_' . SPP_CLEAR_STALE_ACTION, __NAMESPACE__ . '\\spp_handle_clear_stale_marketplace' );

/**
 * Redirect back to the SPP Integrations tab (a sensible landing place for marketplace
 * configuration) after a clear, falling back to the referer or the admin dashboard.
 *
 * @param string $id Cleared adapter id, currently unused beyond the transient feedback.
 */
function spp_walling_redirect_after_clear( string $id ): void {
	$target = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' );
	wp_safe_redirect( $target );
	exit;
}

/**
 * One-time "cleared" success notice, consumed from the per-user transient.
 */
function spp_render_stale_cleared_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$key   = SPP_CLEARED_TRANSIENT . get_current_user_id();
	$label = get_transient( $key );
	if ( $label === false ) {
		return;
	}
	delete_transient( $key );
	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
		sprintf(
			/* translators: %s: marketplace name, e.g. "WCFM". */
			__( 'Split Pay: cleared the stale %s marketplace settings.', 'bsd-woo-stripe-connect-split-pay' ),
			(string) $label
		)
	) . '</p></div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_stale_cleared_notice' );

/**
 * Render the coexistence warning when more than one marketplace plugin is active.
 *
 * Split Pay is designed for a single marketplace; with two present their commission
 * and payout-coexistence behaviours can conflict. We surface a prominent (but
 * dismissible) recommendation rather than silently picking a winner.
 */
function spp_render_marketplace_coexistence_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( get_user_meta( get_current_user_id(), SPP_COEXIST_MP_DISMISS_META, true ) ) {
		return;
	}
	$registry = spp_walling_registry();
	if ( $registry === null ) {
		return;
	}
	$present = $registry->getPresent();
	if ( count( $present ) < 2 ) {
		return;
	}
	// 3.8.0 (notice sweep): with the per-integration master switches OFF (the
	// default), Split Pay binds no marketplace behavior at all — two marketplace
	// plugins coexisting is then none of our business, and warning about it was
	// noise. Only warn once the admin has actually enabled at least one side.
	if ( ! spp_walling_any_integration_enabled( $present ) ) {
		return;
	}

	$labels = array();
	foreach ( $present as $adapter ) {
		$labels[] = $adapter->label();
	}

	echo '<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_COEXIST_MP_DISMISS_META ) . '">';
	echo '<p><strong>' . esc_html(
		sprintf(
			/* translators: %s: comma-separated marketplace names, e.g. "WCFM, Dokan". */
			__( 'Split Pay: more than one marketplace is active (%s)', 'bsd-woo-stripe-connect-split-pay' ),
			implode( ', ', $labels )
		)
	) . '</strong></p>';
	echo '<p>' . wp_kses_post(
		sprintf(
			/* translators: %s: link to the Plugins screen. */
			__( 'Split Pay is built to integrate with one marketplace at a time. With two active, their vendor-commission and payout-coexistence settings can conflict and route the wrong transfer percentage. We recommend keeping only the marketplace you use active on the %s screen.', 'bsd-woo-stripe-connect-split-pay' ),
			'<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
		)
	) . '</p>';
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_marketplace_coexistence_notice' );

/**
 * "Split Pay × Product Extras (PEWC) — Beta" heads-up. Shown only when
 * Product Extras for WooCommerce / Product Add-Ons Ultimate (Plugin Republic) is
 * active, since that is the integration this notice describes. Dismissible per user.
 */
function spp_render_pewc_beta_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( get_user_meta( get_current_user_id(), SPP_PEWC_BETA_DISMISS_META, true ) ) {
		return;
	}
	if ( ! function_exists( 'is_plugin_active' ) ) {
		if ( ! defined( 'ABSPATH' ) || ! file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! function_exists( 'is_plugin_active' )
		|| ! is_plugin_active( 'product-extras-for-woocommerce/product-extras-for-woocommerce.php' ) ) {
		return;
	}

	echo '<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="' . esc_attr( SPP_PEWC_BETA_DISMISS_META ) . '">';
	echo '<p><strong>' . esc_html__( 'Split Pay × Product Extras — Beta', 'bsd-woo-stripe-connect-split-pay' ) . '</strong></p>';
	echo '<p>' . wp_kses_post(
		sprintf(
			/* translators: %s: support email link. */
			__( 'Split Pay routes the extra amount a customer pays for a Product Extras add-on to the Stripe connected account assigned to that add-on\'s group. This integration is currently in <strong>Beta</strong> — if it isn\'t working as expected, please contact us at %s and we\'ll help right away.', 'bsd-woo-stripe-connect-split-pay' ),
			'<a href="mailto:support@ionnebula.com">support@ionnebula.com</a>'
		)
	) . '</p>';
	echo '</div>';
}
add_action( 'admin_notices', __NAMESPACE__ . '\\spp_render_pewc_beta_notice' );
