<?php

/*
 * Plugin Name:       BSD Split Pay for Stripe Connect on Woo
 * Description:       Split payments made in WooCommerce stores between a Stripe Connected Account and a Stripe Platform Account
 * Version:           3.1.0
 * Author:            Battlestar Digital
 * Author URI:        https://battlestardigital.com
 * License:           GPL-3.0+
 * License URI:       http://www.gnu.org/licenses/gpl-3.0
 * Text Domain:       bsd-split-pay-stripe-connect-woo
 * Domain Path:       /languages
 *
 * WC requires at least: 3.7.1
 * WC tested up to: 5.2.2
 */
namespace BSD_Split_Pay_Stripe_Connect_Woo;

// If this file is called directly, abort.
if ( !defined( 'WPINC' ) ) {
    die;
}
// Begin Freemius

if ( function_exists( 'bsdwcscsp_fs' ) ) {
    bsdwcscsp_fs()->set_basename( false, __FILE__ );
} else {
    
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
        // Create a helper function for easy SDK access.
        function bsdwcscsp_fs()
        {
            global  $bsdwcscsp_fs ;
            
            if ( !isset( $bsdwcscsp_fs ) ) {
                // Include Freemius SDK.
                require_once dirname( __FILE__ ) . '/freemius/start.php';
                $bsdwcscsp_fs = fs_dynamic_init( array(
                    'id'             => '5491',
                    'slug'           => 'bsd-split-pay-stripe-connect-woo',
                    'type'           => 'plugin',
                    'public_key'     => 'pk_87287c4bbc0e070483f667959b2a1',
                    'is_premium'     => false,
                    'premium_suffix' => 'Professional',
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
    
    if ( !function_exists( 'add_action' ) ) {
        echo  'Hello! I\'m just a plugin. There\'s nothing I can do when called directly.' ;
        exit;
    }
    
    // Setup
    defined( 'BSD_SCSP_PLUGIN_DIR' ) or define( 'BSD_SCSP_PLUGIN_DIR', dirname( __FILE__ ) );
    defined( 'BSD_SCSP_PLUGIN_URL' ) or define( 'BSD_SCSP_PLUGIN_URL', __FILE__ );
    defined( 'BSD_SCSP_PLUGIN_ASSETS' ) or define( 'BSD_SCSP_PLUGIN_ASSETS', plugin_dir_url( __FILE__ ) . 'assets' );
    defined( 'BSD_SCSP_PLUGIN_BASE_NAME' ) or define( 'BSD_SCSP_PLUGIN_BASE_NAME', plugin_basename( __FILE__ ) );
    defined( 'BSD_SCSP_PLUGIN_INCLUDES' ) or define( 'BSD_SCSP_PLUGIN_INCLUDES', BSD_SCSP_PLUGIN_DIR . '/includes' );
    // Includes
    include 'includes/init.php';
    include 'includes/admin/settings-api.php';
    include 'includes/admin/init.php';
    include 'includes/activate.php';
    include 'includes/class-bsd-split-pay-stripe-connect-woo.php';
    include 'includes/admin/menus.php';
    include 'includes/admin/options-page.php';
    // Hooks
    register_activation_hook( __FILE__, 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_activate_plugin' );
    add_action( 'init', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\plugin_init' );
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
            
            if ( !$plugin_dependency_active ) {
                add_action( 'admin_notices', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' );
                return false;
            }
            
            $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            
            if ( !isset( $woocommerce_stripe_settings['statement_descriptor'] ) || strlen( $woocommerce_stripe_settings['statement_descriptor'] ) < 5 ) {
                add_action( 'admin_notices', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_statement_descriptor' );
                return false;
            }
            
            return true;
        }
    
    }
    /**
     * Begins execution of the plugin.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\run_BSD_Split_Pay_Stripe_Connect_Woo' ) ) {
        function run_BSD_Split_Pay_Stripe_Connect_Woo()
        {
            
            if ( bsd_scsp_check_requirements() ) {
                $plugin = new Inc\BSD_SCSP_Main_Plugin();
                $plugin->run();
            }
        
        }
    
    }
    run_BSD_Split_Pay_Stripe_Connect_Woo();
    /**
     * Display a message advising WooCommerce is required
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' ) ) {
        function bsd_scsp_missing_wc_notice()
        {
            $class = 'notice notice-error';
            $message = __( 'BSD Stripe Connect Split Pay requires WooCommerce Stripe Payment Gateway to be installed and active.', 'bsd-split-pay-stripe-connect-woo' );
            printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
        }
    
    }
    /**
     * Display a message advising a statement descriptor is required
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_statement_descriptor' ) ) {
        function bsd_scsp_missing_statement_descriptor()
        {
            $class = 'notice notice-error';
            $message = __( 'BSD Stripe Connect Split Pay requires a statement descriptor of at least five characters. Please add one in WooCommerce > Settings > Payments.', 'bsd-split-pay-stripe-connect-woo' );
            printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
        }
    
    }
}
