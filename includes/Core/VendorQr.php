<?php

namespace SplitPay\Core;

if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Vendor QR code rendering (3.8.0, sc-7200).
 *
 * Renders a scannable QR code for the vendor's auto product URL — the link
 * a payer opens to send the vendor money. Generation is fully client-side
 * via the bundled MIT `qrcode-generator` library (Kazuhiko Arase), which
 * draws an SVG in the browser: no GD/Imagick requirement, no external
 * image service, nothing leaves the site.
 *
 * Used by the [split_pay_vendor_qr] shortcode, the vendor dashboard page
 * (sps-connect-menu-page-html.php) and the connected state of
 * [split_pay_vendor_connect].
 *
 * @since 3.8.0
 */
class VendorQr {
    private const LIB_HANDLE = 'spp-qrcode-lib';

    private const INIT_HANDLE = 'spp-vendor-qr';

    /**
     * Register the QR scripts for both front-end and admin so render()
     * can enqueue them wherever the markup is printed.
     */
    public static function registerAssets() : void {
        $register = static function () : void {
            if ( !defined( 'SPP_PLUGIN_URI' ) || !defined( 'SPP_PLUGIN_VER' ) ) {
                return;
            }
            wp_register_script(
                self::LIB_HANDLE,
                SPP_PLUGIN_URI . 'includes/admin/assets/js/spp-qrcode-lib.js',
                [],
                SPP_PLUGIN_VER,
                true
            );
            wp_register_script(
                self::INIT_HANDLE,
                SPP_PLUGIN_URI . 'includes/admin/assets/js/spp-vendor-qr.js',
                [self::LIB_HANDLE],
                SPP_PLUGIN_VER,
                true
            );
        };
        add_action( 'wp_enqueue_scripts', $register );
        add_action( 'admin_enqueue_scripts', $register );
    }

    /**
     * Whether the QR feature is switched on. Re-checks the premium gate so
     * callers outside VendorAutomation::register() (e.g. the connect
     * shortcode) can't render QR markup on a free install.
     */
    public static function isEnabled() : bool {
        if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            return false;
        }
        return false;
    }

    /**
     * The URL a payer should land on for this vendor: the permalink of the
     * vendor's auto product in the currently-active Stripe mode (falling
     * back to the other mode's product so a QR still renders while a site
     * flips between test and live).
     */
    public static function getVendorProductUrl( int $user_id ) : string {
        $active_mode = TransferLogger::resolveStripeMode( null );
        $modes = ( 'test' === $active_mode ? ['test', 'live'] : ['live', 'test'] );
        foreach ( $modes as $mode ) {
            $product_id = VendorProductFactory::findExistingProductId( $user_id, $mode );
            if ( $product_id > 0 && 'publish' === get_post_status( $product_id ) ) {
                $permalink = get_permalink( $product_id );
                if ( is_string( $permalink ) && $permalink !== '' ) {
                    return $permalink;
                }
            }
        }
        return '';
    }

    /**
     * QR markup for a vendor (enqueues the scripts). Returns '' when the
     * feature is off or the vendor has no published product yet.
     */
    public static function render( int $user_id ) : string {
        if ( !self::isEnabled() ) {
            return '';
        }
        $url = self::getVendorProductUrl( $user_id );
        if ( $url === '' ) {
            return '';
        }
        wp_enqueue_script( self::LIB_HANDLE );
        wp_enqueue_script( self::INIT_HANDLE );
        return '<div class="spp-vendor-qr" data-spp-qr-url="' . esc_url( $url ) . '">' . '<h3 class="spp-vendor-qr__title">' . esc_html__( 'Your payment QR code', 'bsd-woo-stripe-connect-split-pay' ) . '</h3>' . '<div class="spp-vendor-qr__code" style="max-width:260px;"></div>' . '<p class="spp-vendor-qr__url"><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>' . '<p><button type="button" class="button spp-vendor-qr__download">' . esc_html__( 'Download QR code (SVG)', 'bsd-woo-stripe-connect-split-pay' ) . '</button></p>' . '<p class="description">' . esc_html__( 'Share or print this QR code — anyone who scans it can send you money.', 'bsd-woo-stripe-connect-split-pay' ) . '</p>' . '</div>';
    }

}
