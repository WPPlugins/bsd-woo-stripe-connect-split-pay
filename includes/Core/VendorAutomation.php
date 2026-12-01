<?php

namespace SplitPay\Core;

if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Vendor Automation bootstrap (3.8.0, sc-7200).
 *
 * Wires the opt-in "pay-any-vendor" automation features together:
 *
 *  1. Auto vendor product  — when a vendor completes Stripe onboarding
 *     (`spp_vendor_onboarding_completed`), a WooCommerce product is created
 *     and assigned to their connected account (VendorProductFactory).
 *  2. Vendor QR code       — the [split_pay_vendor_qr] shortcode and the
 *     vendor dashboard render a scannable QR for the vendor's product URL
 *     (VendorQr — client-side SVG, no external services).
 *  3. Transaction emails   — on `spp_transfer_succeeded` the vendor and/or
 *     the paying customer receive a notification email
 *     (SplitPay\Emails\VendorTransferEmail / CustomerTransactionEmail).
 *  4. Custom success page  — the order-received text is replaced with a
 *     configurable "money sent" message for orders containing split-pay
 *     products.
 *
 * Every feature is gated TWICE: behind the Freemius premium check below
 * (same two-level pattern as the rest of the plugin so the free build can
 * strip premium logic) AND behind its own option, which defaults to OFF —
 * a site that never touches the new Vendor Onboarding settings behaves
 * exactly as 3.7.x did.
 *
 * @since 3.8.0
 */
class VendorAutomation {
    /** Option names (all default '0' / empty — features are opt-in). */
    public const OPT_AUTO_PRODUCT = 'spp_auto_vendor_product';

    public const OPT_SPLIT_PCT = 'spp_vendor_product_split_pct';

    public const OPT_ON_DISCONNECT = 'spp_auto_product_on_disconnect';

    public const OPT_QR_ENABLED = 'spp_vendor_qr_enabled';

    public const OPT_EMAIL_VENDOR = 'spp_vendor_tx_email_vendor';

    public const OPT_EMAIL_CUSTOMER = 'spp_vendor_tx_email_customer';

    public const OPT_SUCCESS_PAGE = 'spp_custom_success_page';

    public const OPT_SUCCESS_MESSAGE = 'spp_success_message';

    /** Default vendor share when OPT_SPLIT_PCT is unset/invalid. */
    public const DEFAULT_SPLIT_PCT = 85.0;

    public static function register() : void {
        if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            return;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Option helpers                                                      */
    /* ------------------------------------------------------------------ */
    public static function isAutoProductEnabled() : bool {
        return get_option( self::OPT_AUTO_PRODUCT, '0' ) === '1';
    }

    public static function isQrEnabled() : bool {
        return get_option( self::OPT_QR_ENABLED, '0' ) === '1';
    }

    /**
     * Vendor share percentage for auto-created products, clamped to 0–100.
     */
    public static function getVendorSplitPct() : float {
        $pct = (float) get_option( self::OPT_SPLIT_PCT, (string) self::DEFAULT_SPLIT_PCT );
        if ( $pct <= 0 || $pct > 100 ) {
            $pct = self::DEFAULT_SPLIT_PCT;
        }
        return $pct;
    }

    /** 'keep' (unassign only, default) or 'draft' (also unpublish). */
    public static function getDisconnectBehavior() : string {
        $value = (string) get_option( self::OPT_ON_DISCONNECT, 'keep' );
        return ( in_array( $value, ['keep', 'draft'], true ) ? $value : 'keep' );
    }

    /* ------------------------------------------------------------------ */
    /* Transaction emails                                                  */
    /* ------------------------------------------------------------------ */
    /**
     * Add the vendor/customer transaction email classes to WooCommerce's
     * mailer when their options are enabled.
     *
     * @param array $email_classes WooCommerce email classes.
     * @return array
     */
    public static function registerEmailClasses( $email_classes ) {
        if ( !is_array( $email_classes ) ) {
            return $email_classes;
        }
        if ( get_option( self::OPT_EMAIL_VENDOR, '0' ) === '1' ) {
            $email_classes['SPP_Vendor_Transfer_Email'] = new \SplitPay\Emails\VendorTransferEmail();
        }
        if ( get_option( self::OPT_EMAIL_CUSTOMER, '0' ) === '1' ) {
            $email_classes['SPP_Customer_Transaction_Email'] = new \SplitPay\Emails\CustomerTransactionEmail();
        }
        return $email_classes;
    }

    /**
     * `spp_transfer_succeeded` listener — fires the enabled transaction
     * emails. The engine fires this per destination, in webhook context,
     * so WC()->mailer() is called here to make sure email classes are
     * loaded before triggering.
     *
     * @param array $payload ['order_id','destination','amount','transfer_id']
     *                       — amount is in Stripe minor units.
     */
    public static function onTransferSucceeded( $payload ) : void {
        if ( !is_array( $payload ) || empty( $payload['order_id'] ) ) {
            return;
        }
        $vendor_on = get_option( self::OPT_EMAIL_VENDOR, '0' ) === '1';
        $customer_on = get_option( self::OPT_EMAIL_CUSTOMER, '0' ) === '1';
        if ( !$vendor_on && !$customer_on || !function_exists( 'WC' ) ) {
            return;
        }
        $mailer = WC()->mailer();
        if ( !$mailer || !method_exists( $mailer, 'get_emails' ) ) {
            return;
        }
        $emails = $mailer->get_emails();
        if ( $vendor_on && isset( $emails['SPP_Vendor_Transfer_Email'] ) ) {
            $emails['SPP_Vendor_Transfer_Email']->trigger( $payload );
        }
        if ( $customer_on && isset( $emails['SPP_Customer_Transaction_Email'] ) ) {
            $emails['SPP_Customer_Transaction_Email']->trigger( $payload );
        }
    }

    /**
     * Resolve the one WP user whose current-site mapping matches a connected
     * account id. Shared by the vendor email + success-page resolvers. Duplicate
     * claims fail closed; network-global legacy usermeta is never read on multisite.
     *
     * @param string $account_id Stripe connected account id (acct_...).
     * @return \WP_User|null
     */
    public static function findVendorUserByAccountId( string $account_id ) : ?\WP_User {
        if ( $account_id === '' ) {
            return null;
        }
        $userId = \SplitPay\Frontend\VendorConnectShortcode::siteScopedUserIdForAccount( $account_id );
        if ( $userId <= 0 ) {
            return null;
        }
        $user = get_userdata( $userId );
        return ( $user instanceof \WP_User ? $user : null );
    }

    /**
     * Human label for a connected account: vendor user display name →
     * cached Stripe account name → the account id itself.
     */
    public static function resolveVendorLabel( string $account_id ) : string {
        $user = self::findVendorUserByAccountId( $account_id );
        if ( $user instanceof \WP_User && $user->display_name !== '' ) {
            return $user->display_name;
        }
        if ( defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
            $row = ( new ConnectedAccounts() )->getPreferredAccountById( $account_id, 'live' );
            $name = ( is_array( $row ) ? (string) ($row['bsd_account_name'] ?? '') : '' );
            if ( $name !== '' ) {
                return $name;
            }
        }
        return $account_id;
    }

    /* ------------------------------------------------------------------ */
    /* Custom success page                                                 */
    /* ------------------------------------------------------------------ */
    /**
     * Replace the WooCommerce "Thank you. Your order has been received."
     * text with the configured "money sent" message when the order contains
     * at least one split-pay product. Opt-in via OPT_SUCCESS_PAGE.
     *
     * Supported placeholder: {vendor_name}.
     *
     * @param string         $text  Default order-received text.
     * @param \WC_Order|null $order The order being viewed.
     * @return string
     */
    public static function customizeThankYouText( $text, $order ) {
        if ( get_option( self::OPT_SUCCESS_PAGE, '0' ) !== '1' || !$order instanceof \WC_Order ) {
            return $text;
        }
        $vendor_account = '';
        foreach ( $order->get_items() as $item ) {
            if ( !is_callable( [$item, 'get_product_id'] ) ) {
                continue;
            }
            $pid = ( method_exists( $item, 'get_variation_id' ) && $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
            $accounts = get_post_meta( $pid, '_bsd_spscwt_product_connected_account', true );
            if ( (!is_array( $accounts ) || empty( $accounts )) && method_exists( $item, 'get_product_id' ) && $pid !== $item->get_product_id() ) {
                $accounts = get_post_meta( $item->get_product_id(), '_bsd_spscwt_product_connected_account', true );
            }
            if ( is_array( $accounts ) && !empty( $accounts ) ) {
                $vendor_account = (string) reset( $accounts );
                break;
            }
        }
        if ( $vendor_account === '' ) {
            return $text;
        }
        $message = (string) get_option( self::OPT_SUCCESS_MESSAGE, '' );
        if ( trim( $message ) === '' ) {
            /* translators: %s: vendor name. */
            $message = __( 'Your money was sent to {vendor_name} successfully. Thank you!', 'bsd-woo-stripe-connect-split-pay' );
        }
        $message = str_replace( '{vendor_name}', self::resolveVendorLabel( $vendor_account ), $message );
        /**
         * Filter the final custom order-received message.
         *
         * @since 3.8.0
         *
         * @param string    $message        Resolved message (placeholders replaced).
         * @param \WC_Order $order          The order.
         * @param string    $vendor_account Connected account id of the first split item.
         */
        $message = apply_filters(
            'spp_success_page_message',
            $message,
            $order,
            $vendor_account
        );
        return wp_kses_post( $message );
    }

}
