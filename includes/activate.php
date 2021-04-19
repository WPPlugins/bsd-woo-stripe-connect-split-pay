<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\bsd_scsp_activate_plugin' ) ) {
  function bsd_scsp_activate_plugin() {
    if ( version_compare( get_bloginfo('version'), '5.0', '<' ) ) {
      wp_die( __('You must update WordPress to use this plugin.', 'bsd-split-pay-stripe-connect-woo' ) );
    }
  }
}
