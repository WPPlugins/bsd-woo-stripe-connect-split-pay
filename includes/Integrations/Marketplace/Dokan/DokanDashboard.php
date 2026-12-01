<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

use SplitPay\Frontend\VendorConnectShortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Surface a "Connect with Stripe" CTA INSIDE the Dokan vendor dashboard so a
 * vendor (e.g. a supplier brewery) can onboard without leaving Dokan — the Dokan
 * analog of WCFMDashboard. Reuses the existing VendorConnectShortcode, which
 * already computes Connect / Resume / Connected states, performs the Stripe
 * accountLink redirect, and catalogs the account on return.
 *
 * Confirmed Dokan dashboard surface (Lite 5.0.4): nav via the dokan_get_dashboard_nav
 * filter, query var via dokan_query_var_filter, content rendered on the
 * dokan_load_custom_template action — the Dokan equivalent of WCFM's wcfm_menus +
 * wcfm_load_views.
 *
 * @since 3.8.0
 */
class DokanDashboard {

	private const ENDPOINT = 'spp-stripe-connect';

	private ?VendorAccountResolver $resolver;

	public function __construct( ?VendorAccountResolver $resolver = null ) {
		$this->resolver = $resolver;
	}

	public function registerHooks(): void {
		add_filter( 'dokan_query_var_filter', [ $this, 'queryVar' ] );
		add_filter( 'dokan_get_dashboard_nav', [ $this, 'nav' ], 30 );
		add_filter( 'dokan_dashboard_nav_active', [ $this, 'navActive' ], 10, 3 );
		add_action( 'dokan_load_custom_template', [ $this, 'render' ], 30 );
		// Flush rewrite rules once so the new endpoint resolves (else the tab 404s).
		add_action( 'wp_loaded', [ $this, 'maybeFlush' ], 20 );
	}

	/**
	 * One-time rewrite flush after our dashboard endpoint is first registered.
	 * Dokan's register_rule() (init:10) has already run add_rewrite_endpoint for our
	 * query var by wp_loaded, so a single soft flush regenerates the rules and the
	 * "Stripe Payouts" tab resolves. Remembered via an autoloaded option flag; the
	 * value is the endpoint slug so a future slug change re-flushes.
	 */
	public function maybeFlush(): void {
		if ( get_option( 'spp_dokan_endpoint_flushed' ) === self::ENDPOINT ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( 'spp_dokan_endpoint_flushed', self::ENDPOINT, true );
	}

	/** @param array $vars Indexed list of dashboard query-var slugs. */
	public function queryVar( $vars ) {
		if ( is_array( $vars ) && ! in_array( self::ENDPOINT, $vars, true ) ) {
			$vars[] = self::ENDPOINT;
		}
		return $vars;
	}

	/** @param array $urls Dokan dashboard nav items keyed by endpoint. */
	public function nav( $urls ) {
		if ( ! is_array( $urls ) ) {
			return $urls;
		}
		$url = function_exists( 'dokan_get_navigation_url' ) ? dokan_get_navigation_url( self::ENDPOINT ) : '';
		$urls[ self::ENDPOINT ] = array(
			'title'     => __( 'Stripe Payouts', 'bsd-woo-stripe-connect-split-pay' ),
			'icon'      => '<i class="fas fa-money-check-alt"></i>',
			'url'       => $url,
			'pos'       => 75,
			'icon_name' => 'DollarSign',
		);
		return $urls;
	}

	/**
	 * Keep our menu highlighted when its endpoint is active.
	 *
	 * @param string $active
	 * @param string $request
	 * @param array  $active_menus
	 */
	public function navActive( $active, $request = '', $active_menus = [] ) {
		if ( is_array( $active_menus ) && in_array( self::ENDPOINT, $active_menus, true ) ) {
			return self::ENDPOINT;
		}
		return $active;
	}

	/** @param array $query_vars Active dashboard query vars (key present when our endpoint is loaded). */
	public function render( $query_vars ): void {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars[ self::ENDPOINT ] ) ) {
			return;
		}
		// Resolve-for-UX: trigger auto-adoption (when enabled + applicable) so a vendor
		// already connected via Dokan Stripe Express immediately sees the connected +
		// Disconnect state instead of a Connect button. No-op when not adoptable / opted out.
		$uid = get_current_user_id();
		$resolved = '';
		if ( $this->resolver !== null && $uid > 0 ) {
			$resolved = $this->resolver->accountIdForVendor( $uid, '' );
		}
		$shortcode = new VendorConnectShortcode();
		$siteState = $uid > 0
			? $shortcode->siteScopedVendorState( $uid, VendorConnectShortcode::current_site_mode() )
			: array( 'account_id' => '', 'onboarded' => false );
		$connected = $resolved !== '' || ( (string) $siteState['account_id'] !== '' && ! empty( $siteState['onboarded'] ) );

		do_action( 'dokan_dashboard_wrap_start' );
		echo '<div class="dokan-dashboard-wrap">';
		do_action( 'dokan_dashboard_content_before' );
		echo '<article class="dokan-dashboard-content spp-dokan-connect">';
		echo '<header class="dokan-dashboard-header"><h1 class="entry-title">' . esc_html__( 'Stripe Payouts', 'bsd-woo-stripe-connect-split-pay' ) . '</h1></header>';
		echo '<div class="dokan-dashboard-content-area" style="padding:20px">';
		if ( ! $connected ) {
			echo '<p>' . esc_html__( 'Connect your Stripe account to receive your payouts automatically.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
		}
		echo wp_kses_post( $shortcode->render( array() ) );
		echo '</div></article>';
		do_action( 'dokan_dashboard_content_after' );
		echo '</div>';
		do_action( 'dokan_dashboard_wrap_end' );
	}
}
