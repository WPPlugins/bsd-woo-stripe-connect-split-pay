<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

use SplitPay\Frontend\VendorConnectShortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * sc-7133 #3 — surface a "Connect with Stripe" CTA INSIDE the WCFM vendor
 * dashboard so onboarding completes without leaving WCFM. Adds a dashboard menu
 * item whose view renders the existing VendorConnectShortcode, which already
 * computes Connect / Resume / Connected states and performs the Stripe
 * accountLink redirect from any front-end URL (and, via the §3c return handler,
 * now also catalogs the account on completion).
 *
 * Confirmed WCFM dashboard surface: wcfm_query_vars + wcfm_endpoints_slug +
 * wcfm_menus + wcfm_endpoint_title filters, then the wcfm_load_views action to
 * render content.
 *
 * @since 3.8.0
 */
class WCFMDashboard {

	private const ENDPOINT = 'spp-stripe-connect';

	public function registerHooks(): void {
		add_filter( 'wcfm_query_vars', [ $this, 'queryVars' ] );
		add_filter( 'wcfm_endpoints_slug', [ $this, 'endpointSlug' ] );
		add_filter( 'wcfm_menus', [ $this, 'menu' ], 30 );
		add_filter( 'wcfm_endpoint_title', [ $this, 'endpointTitle' ], 20, 2 );
		add_action( 'wcfm_load_views', [ $this, 'view' ], 30 );
	}

	public function queryVars( $query_vars ) {
		if ( is_array( $query_vars ) ) {
			$query_vars[ self::ENDPOINT ] = self::ENDPOINT;
		}
		return $query_vars;
	}

	public function endpointSlug( $slugs ) {
		if ( is_array( $slugs ) ) {
			$slugs[ self::ENDPOINT ] = self::ENDPOINT;
		}
		return $slugs;
	}

	public function menu( $menus ) {
		if ( ! is_array( $menus ) ) {
			return $menus;
		}
		$url = '';
		if ( function_exists( 'wcfm_get_endpoint_url' ) && function_exists( 'get_wcfm_page' ) ) {
			$url = wcfm_get_endpoint_url( self::ENDPOINT, '', get_wcfm_page() );
		}
		$menus[ self::ENDPOINT ] = array(
			'label'    => __( 'Stripe Payouts', 'bsd-woo-stripe-connect-split-pay' ),
			'url'      => $url,
			'icon'     => 'cube',
			'priority' => 56,
		);
		return $menus;
	}

	public function endpointTitle( $title, $endpoint ) {
		return ( $endpoint === self::ENDPOINT )
			? __( 'Stripe Payouts', 'bsd-woo-stripe-connect-split-pay' )
			: $title;
	}

	/** @param string $end_point Current dashboard endpoint. */
	public function view( $end_point ): void {
		if ( $end_point !== self::ENDPOINT ) {
			return;
		}
		$shortcode = new VendorConnectShortcode();
		echo '<div class="collapse wcfm-collapse"><div class="wcfm-collapse-content"><div class="wcfm-container"><div class="spp-wcfm-connect">';
		echo '<h2>' . esc_html__( 'Stripe Payouts', 'bsd-woo-stripe-connect-split-pay' ) . '</h2>';
		echo '<p>' . esc_html__( 'Connect your Stripe account to receive your sales payouts automatically.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>';
		echo wp_kses_post( $shortcode->render( array() ) );
		echo '</div></div></div></div>';
	}
}
