<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_admin_menus' ) ) {
	function bsd_scsp_admin_menus() {
		add_menu_page(
			esc_html__( 'Split Pay Plugin', 'bsd-woo-stripe-connect-split-pay' ),
			esc_html__( 'Split Pay', 'bsd-woo-stripe-connect-split-pay' ),
			'manage_options',
			'bsd-split-pay-stripe-connect-woo-settings',
			__NAMESPACE__ . '\\bsd_scsp_options',
			'dashicons-randomize',
			58
		);

		// 3.8.0 — first-run setup wizard. options.php is a valid, non-menu parent:
		// WordPress can resolve the admin page title without exposing a submenu.
		// The page remains reachable only from the activation redirect and the
		// "Get started" links.
		if ( function_exists( __NAMESPACE__ . '\\spp_render_setup_wizard' ) ) {
			add_submenu_page(
				'options.php',
				esc_html__( 'Set up Split Pay', 'bsd-woo-stripe-connect-split-pay' ),
				'',
				'manage_options',
				'spp-setup-wizard',
				__NAMESPACE__ . '\\spp_render_setup_wizard'
			);
		}
	}
}
