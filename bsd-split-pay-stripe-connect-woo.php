<?php

/**
 * Plugin Name: Split Pay for Stripe Connect on WooCommerce
 * Description:       Split payments made in WooCommerce stores between a Stripe Connected Account and a Stripe Platform Account
 * Version:           3.3.7
 * Author:            Gaucho Plugins
 * Author URI:        https://gauchoplugins.com
 * License:           GPL-3.0+
 * License URI:       http://www.gnu.org/licenses/gpl-3.0
 * Text Domain:       bsd-split-pay-stripe-connect-woo
 * Domain Path:       /languages
 *
 * WC requires at least: 3.7.1
 * WC tested up to: 5.2.2
 *
 * @package     bspscw
 */
namespace BSD_Split_Pay_Stripe_Connect_Woo;

use  Automattic\WooCommerce\Utilities\OrderUtil ;
// If this file is called directly, abort.
if ( !defined( 'WPINC' ) ) {
    die;
}

if ( !function_exists( 'add_action' ) ) {
    echo  'Hello! I\'m just a plugin. There\'s nothing I can do when called directly.' ;
    exit;
}

// Begin Freemius .

if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
    bsdwcscsp_fs()->set_basename( false, __FILE__ );
} else {
    
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
        /** Create a helper function for easy SDK access. */
        function bsdwcscsp_fs()
        {
            global  $bsdwcscsp_fs ;
            
            if ( !isset( $bsdwcscsp_fs ) ) {
                // Include Freemius SDK.
                require_once dirname( __FILE__ ) . '/freemius/start.php';
                $bsdwcscsp_fs = fs_dynamic_init( array(
                    'id'             => '5491',
                    'slug'           => 'bsd-split-pay-stripe-connect-woo',
                    'premium_slug'   => 'split-pay-plugin-pro',
                    'type'           => 'plugin',
                    'public_key'     => 'pk_87287c4bbc0e070483f667959b2a1',
                    'is_premium'     => false,
                    'premium_suffix' => 'PRO',
                    'has_addons'     => false,
                    'has_paid_plans' => true,
                    'menu'           => array(
                    'first-path' => 'plugins.php',
                    'support'    => false,
                ),
                    'is_live'        => true,
                ) );
            }
            
            return $bsdwcscsp_fs;
        }
        
        // Init Freemius.
        bsdwcscsp_fs();
        // Signal that SDK was initiated.
        do_action( 'bsdwcscsp_fs_loaded' );
    }
    
    // End Freemius
    // Setup
    if ( !defined( 'BSD_SCSP_PLUGIN_VER' ) ) {
        
        if ( SCRIPT_DEBUG ) {
            define( 'BSD_SCSP_PLUGIN_VER', time() );
        } else {
            define( 'BSD_SCSP_PLUGIN_VER', "3.3.7" );
        }
    
    }
    defined( 'BSD_SCSP_PLUGIN_MAIN_FILE_PATH' ) or define( 'BSD_SCSP_PLUGIN_MAIN_FILE_PATH', __FILE__ );
    defined( 'BSD_SCSP_PLUGIN_DIR' ) or define( 'BSD_SCSP_PLUGIN_DIR', dirname( __FILE__ ) );
    defined( 'BSD_SCSP_PLUGIN_URL' ) or define( 'BSD_SCSP_PLUGIN_URL', __FILE__ );
    defined( 'BSD_SCSP_PLUGIN_URI' ) or define( 'BSD_SCSP_PLUGIN_URI', plugin_dir_url( __FILE__ ) );
    defined( 'BSD_SCSP_PLUGIN_ASSETS' ) or define( 'BSD_SCSP_PLUGIN_ASSETS', plugin_dir_url( __FILE__ ) . 'assets' );
    defined( 'BSD_SCSP_PLUGIN_BASE_NAME' ) or define( 'BSD_SCSP_PLUGIN_BASE_NAME', plugin_basename( __FILE__ ) );
    defined( 'BSD_SCSP_PLUGIN_INCLUDES' ) or define( 'BSD_SCSP_PLUGIN_INCLUDES', BSD_SCSP_PLUGIN_DIR . '/includes' );
    defined( 'BSD_SCSP_PLUGIN_UPGRADE_URL' ) or define( 'BSD_SCSP_PLUGIN_UPGRADE_URL', '?billing_cycle=annual&page=bsd-split-pay-stripe-connect-woo-pricing' );
    if ( !defined( 'BSD_SCSP_STRP_ACCNT_TABLE' ) ) {
        define( 'BSD_SCSP_STRP_ACCNT_TABLE', "bsd_strp_accnt" );
    }
    define( 'BSD_SCSP_SCA_PER_PAGE', 100 );
    define( 'BSD_SCSP_TEST_CONNECT_ID', "ca_NCjrUW8UGB4XZ2L6bRCi9vYD6pppYwlc" );
    define( 'BSD_SCSP_LIVE_CONNECT_ID', "ca_NCjrUW8UGB4XZ2L6bRCi9vYD6pppYwlc" );
    if ( !defined( 'BSD_TRANSFER_LOG_TABLE' ) ) {
        define( 'BSD_TRANSFER_LOG_TABLE', "bsd_scsp_transfer_log" );
    }
    if ( !defined( 'BSD_SCSP_CONNECTED_ID_TABLE' ) ) {
        define( 'BSD_SCSP_CONNECTED_ID_TABLE', "bsd_strp_connected_id" );
    }
    
    if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
        if ( !defined( 'SPP_IS_HPOS_ENABLED' ) ) {
            define( 'SPP_IS_HPOS_ENABLED', true );
        }
    } else {
        if ( !defined( 'SPP_IS_HPOS_ENABLED' ) ) {
            define( 'SPP_IS_HPOS_ENABLED', false );
        }
    }
    
    // Includes
    include 'includes/init.php';
    include 'includes/admin/settings-api.php';
    include 'includes/admin/init.php';
    include 'includes/activate.php';
    include 'includes/class-bsd-split-pay-stripe-connect-woo.php';
    include 'includes/admin/menus.php';
    include 'includes/admin/options-page.php';
    include 'includes/admin/class-bsd-sca.php';
    // Hooks
    register_activation_hook( __FILE__, 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_activate_plugin' );
    add_action( 'init', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_db_update' );
    add_action( 'admin_init', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\bsd_scsp_admin_init' );
    add_action( 'admin_menu', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\bsd_scsp_admin_menus' );
    // Consider moving the following functions to a separate class
    /**
     * Check for the existence of WooCommerce and any other requirements
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_check_requirements' ) ) {
        function bsd_scsp_check_requirements()
        {
            $plugin_dependency_active = is_plugin_active( 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php' );
            $wc_plugin_dependency_active = is_plugin_active( 'woocommerce/woocommerce.php' );
            
            if ( !$plugin_dependency_active ) {
                add_action( 'admin_notices', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' );
                return false;
            }
            
            
            if ( !$wc_plugin_dependency_active ) {
                add_action( 'admin_notices', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' );
                return false;
            }
            
            return true;
        }
    
    }
    global  $bsd_sca, $bsd_stripe_account_tbl_ver ;
    $bsd_stripe_account_tbl_ver = "1.0";
    /**
     * Begins execution of the plugin.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\run_BSD_Split_Pay_Stripe_Connect_Woo' ) ) {
        function run_BSD_Split_Pay_Stripe_Connect_Woo()
        {
            
            if ( bsd_scsp_check_requirements() ) {
                global  $bsd_sca ;
                $plugin = new Inc\BSD_SCSP_Main_Plugin();
                $plugin->run();
                $bsd_sca = new Inc\Admin\BSD_SCA();
                $bsd_sca->run();
            }
        
        }
    
    }
    
    if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
        function bsd_freemius_icon( $filter_icon_url )
        {
            return dirname( __FILE__ ) . '/assets/bsd-split-pay-stripe-connect-woo-icon-300x300.png';
        }
        
        bsdwcscsp_fs()->add_filter( 'plugin_icon', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_freemius_icon' );
    }
    
    run_BSD_Split_Pay_Stripe_Connect_Woo();
    /**
     * Display a message advising WooCommerce is required
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' ) ) {
        function bsd_scsp_missing_wc_notice()
        {
            
            if ( is_multisite() ) {
                $woocommerce_link = '<a href="' . network_admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' ) . '" target="_blank">WooCommerce</a>';
                $woocommerce_sg_link = '<a href="' . network_admin_url( 'plugin-install.php?s=WooCommerce Stripe Payment Gateway&tab=search&type=term' ) . '" target="_blank">WooCommerce Stripe Payment Gateway</a>';
            } else {
                $woocommerce_link = '<a href="' . admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' ) . '" target="_blank">WooCommerce</a>';
                $woocommerce_sg_link = '<a href="' . admin_url( 'plugin-install.php?s=WooCommerce Stripe Payment Gateway&tab=search&type=term' ) . '" target="_blank">WooCommerce Stripe Payment Gateway</a>';
            }
            
            $class = 'notice notice-error';
            $message = __( 'The Split Pay Plugin requires ' . $woocommerce_link . ' and the ' . $woocommerce_sg_link . ' plugins to be installed and active.', 'bsd-split-pay-stripe-connect-woo' );
            printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), __( $message ) );
        }
    
    }
}
