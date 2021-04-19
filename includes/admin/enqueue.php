<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_admin_enqueue' ) ) {
  function bsd_scsp_admin_enqueue() {
    wp_register_style( 'bsd_scsp_admin', plugins_url( '/includes/admin/assets/css/bsd-split-pay-stripe-connect-woo-admin.css', BSD_SCSP_PLUGIN_URL) ) ;
    wp_enqueue_style( 'bsd_scsp_admin' );

    wp_register_script( 'bsd_scsp_admin', plugins_url( '/includes/admin/assets/js/bsd-split-pay-stripe-connect-woo-admin.js', BSD_SCSP_PLUGIN_URL ), '1.0.0', true );
    wp_enqueue_script( 'bsd_scsp_admin' );

    wp_register_style( 'bsd_scsp_data_tables', plugins_url( '/includes/vendor/jquery-data-tables/jquery.dataTables.min.css', BSD_SCSP_PLUGIN_URL) ) ;
    wp_enqueue_style( 'bsd_scsp_data_tables' );

    wp_register_script( 'bsd_scsp_data_tables', plugins_url( '/includes/vendor/jquery-data-tables/jquery.dataTables.min.js', BSD_SCSP_PLUGIN_URL ), '1.0.0', true );
    wp_enqueue_script( 'bsd_scsp_data_tables' );
  }
}