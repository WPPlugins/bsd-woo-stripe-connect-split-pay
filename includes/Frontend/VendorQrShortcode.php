<?php

namespace SplitPay\Frontend;

use SplitPay\Core\VendorQr;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end shortcode [split_pay_vendor_qr] (3.8.0, sc-7200).
 *
 * Renders the logged-in vendor's payment QR code (see VendorQr). Drop it
 * on a vendor profile page — e.g. an Ultimate Member profile tab or any
 * page vendors can reach — so they can view, share and download the QR
 * that payers scan to send them money.
 *
 * Only ever shows the CURRENT user their OWN QR code; there is no
 * attribute to render another user's code.
 *
 * @since 3.8.0
 */
class VendorQrShortcode {

	public function register(): void {
		add_shortcode( 'split_pay_vendor_qr', [ $this, 'render' ] );
	}

	public function render( $atts = [] ): string {
		$atts = shortcode_atts(
			[
				'login_label'   => __( 'Please log in to view your QR code.', 'bsd-woo-stripe-connect-split-pay' ),
				'pending_label' => __( 'Your QR code will appear here once your Stripe account is connected.', 'bsd-woo-stripe-connect-split-pay' ),
			],
			is_array( $atts ) ? $atts : [],
			'split_pay_vendor_qr'
		);

		if ( ! VendorQr::isEnabled() ) {
			return '';
		}

		if ( ! is_user_logged_in() ) {
			return '<div class="spp-vendor-qr spp-vendor-qr--logged-out"><p>' . esc_html( $atts['login_label'] ) . '</p></div>';
		}

		$html = VendorQr::render( get_current_user_id() );
		if ( $html === '' ) {
			return '<div class="spp-vendor-qr spp-vendor-qr--pending"><p>' . esc_html( $atts['pending_label'] ) . '</p></div>';
		}

		return $html;
	}
}
