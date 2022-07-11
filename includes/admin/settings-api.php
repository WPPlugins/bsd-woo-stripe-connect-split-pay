<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_settings_api' ) ) {
  function bsd_scsp_settings_api() {
    // BEGIN Replace legacy options - Added in v2.6
    $legacy_bsd_wc_scsp_stripe_connected_account = get_option( 'bsd_wc_scsp_stripe_connected_account' );
    $legacy_bsd_wc_scsp_transfer_percentage = get_option( 'bsd_wc_scsp_transfer_percentage' );
    $legacy_bsd_wc_scsp_exclude_shipping = get_option( 'bsd_wc_scsp_exclude_shipping' );
    $legacy_bsd_wc_scsp_exclude_tax = get_option( 'bsd_wc_scsp_exclude_tax' );

    if ( $legacy_bsd_wc_scsp_stripe_connected_account ) {
      update_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account', $legacy_bsd_wc_scsp_stripe_connected_account );
      delete_option( 'bsd_wc_scsp_stripe_connected_account' );
    }

    if ( $legacy_bsd_wc_scsp_transfer_percentage ) {
      update_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', $legacy_bsd_wc_scsp_transfer_percentage );
      delete_option( 'bsd_wc_scsp_transfer_percentage' );
    }

    if ( $legacy_bsd_wc_scsp_exclude_shipping ) {
      $value = $legacy_bsd_wc_scsp_exclude_shipping == 'yes' ? true : false;
      update_option( 'bsd_split_pay_stripe_connect_woo_exclude_shipping', $value );
      delete_option( 'bsd_wc_scsp_exclude_shipping' );
    }

    if ( $legacy_bsd_wc_scsp_exclude_tax ) {
      $value = $legacy_bsd_wc_scsp_exclude_tax == 'yes' ? true : false;
      update_option( 'bsd_split_pay_stripe_connect_woo_exclude_tax', $value );
      delete_option( 'bsd_wc_scsp_exclude_tax' );
    }
    // END Replace legacy options

    // BEGIN Delete legacy Exclude Shipping and Exclude Tax settings - Added in 3.2
    delete_option( 'bsd_split_pay_stripe_connect_woo_exclude_shipping' );
    delete_option( 'bsd_split_pay_stripe_connect_woo_exclude_tax' );

    register_setting(
      'bsd_scsp_options_main',
      'bsd_split_pay_stripe_connect_woo_stripe_connected_account',
      array(
        'type'              => 'string',
        'show_in_rest'      => true,
        'sanitize_callback' => 'sanitize_text_field'
      )
    );

    register_setting(
      'bsd_scsp_options_main',
      'bsd_split_pay_stripe_connect_woo_transfer_percentage',
      array(
        'type'              => 'number',
        'show_in_rest'      => true,
        'sanitize_callback' => __NAMESPACE__ . '\\bsd_scsp_settings_int_sanitize'
      )
    );

/*    register_setting(
      'bsd_scsp_options_main',
      'bsd_split_pay_stripe_connect_woo_exclude_shipping',
      array(
        'type'          => 'boolean',
        'show_in_rest'  => true
      )
    );

    register_setting(
      'bsd_scsp_options_main',
      'bsd_split_pay_stripe_connect_woo_exclude_tax',
      array(
        'type'          => 'boolean',
        'show_in_rest'  => true
      )
    );*/

    add_settings_section(
      'bsd_scsp_options_main',
      'BSD Stripe Connect Split Pay Settings',
      __NAMESPACE__ . '\\bsd_scsp_settings_section',
      'bsd-split-pay-stripe-connect-woo' 
    );

    add_settings_field(
      'bsd_split_pay_stripe_connect_woo_stripe_connected_account',
      'Connected Stripe Account ID',
      __NAMESPACE__ . '\\bsd_split_pay_stripe_connect_woo_stripe_connected_account_input_cb',
      'bsd-split-pay-stripe-connect-woo',
      'bsd_scsp_options_main'
    );

    add_settings_field(
      'bsd_split_pay_stripe_connect_woo_transfer_percentage ',
      'Default Transfer Percentage',
      __NAMESPACE__ . '\\bsd_split_pay_stripe_connect_woo_transfer_percentage_input_cb',
      'bsd-split-pay-stripe-connect-woo',
      'bsd_scsp_options_main'
    );

/*    add_settings_field(
      'bsd_split_pay_stripe_connect_woo_exclude_shipping ',
      'Exclude Shipping?',
      __NAMESPACE__ . '\\bsd_split_pay_stripe_connect_woo_exclude_shipping_input_cb',
      'bsd-split-pay-stripe-connect-woo',
      'bsd_scsp_options_main'
    );

    add_settings_field(
      'bsd_split_pay_stripe_connect_woo_exclude_tax ',
      'Exclude Tax?',
      __NAMESPACE__ . '\\bsd_split_pay_stripe_connect_woo_exclude_tax_input_cb',
      'bsd-split-pay-stripe-connect-woo',
      'bsd_scsp_options_main'
    );*/
  }
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_settings_section' ) ) {
  function bsd_scsp_settings_section() {
    echo '<p>You can change settings here.</p>';
  }
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_settings_int_sanitize' ) ) {
  function bsd_scsp_settings_int_sanitize( $input ) {
    $input['quantity'] = absint( $input['quantity'] );
    return $input;
  }
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_split_pay_stripe_connect_woo_stripe_connected_account_input_cb' ) ) {
  function bsd_split_pay_stripe_connect_woo_stripe_connected_account_input_cb() {
    $bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account' );
    ?>
    <input 
      type='password' 
      size='40'
      id='bsd_split_pay_stripe_connect_woo_stripe_connected_account' 
      name='bsd_split_pay_stripe_connect_woo_stripe_connected_account' 
      value="<?php echo (isset($bsd_split_pay_stripe_connect_woo_stripe_connected_account)) ? $bsd_split_pay_stripe_connect_woo_stripe_connected_account : ""; ?>"
    />
    <?php
  }
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_split_pay_stripe_connect_woo_transfer_percentage_input_cb' ) ) {
  function bsd_split_pay_stripe_connect_woo_transfer_percentage_input_cb() {
    $bsd_split_pay_stripe_connect_woo_transfer_percentage = get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage' );
    ?>
    <input 
      type='number' 
      min='0'
      step='1'
      id='bsd_split_pay_stripe_connect_woo_transfer_percentage' 
      name='bsd_split_pay_stripe_connect_woo_transfer_percentage' 
      value="<?php echo (isset($bsd_split_pay_stripe_connect_woo_transfer_percentage)) ? $bsd_split_pay_stripe_connect_woo_transfer_percentage : ""; ?>"   
    />
    <?php
  }
}

/*if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_split_pay_stripe_connect_woo_exclude_shipping_input_cb' ) ) {
  function bsd_split_pay_stripe_connect_woo_exclude_shipping_input_cb() {
    $bsd_split_pay_stripe_connect_woo_exclude_shipping = get_option( 'bsd_split_pay_stripe_connect_woo_exclude_shipping' );

    $html = '<input type="checkbox" id="bsd_split_pay_stripe_connect_woo_exclude_shipping" name="bsd_split_pay_stripe_connect_woo_exclude_shipping" value="1"' . checked( 1, $bsd_split_pay_stripe_connect_woo_exclude_shipping, false ) . '/>';

    echo $html;
  }
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_split_pay_stripe_connect_woo_exclude_tax_input_cb' ) ) {
  function bsd_split_pay_stripe_connect_woo_exclude_tax_input_cb() {
    $bsd_split_pay_stripe_connect_woo_exclude_tax = get_option( 'bsd_split_pay_stripe_connect_woo_exclude_tax' );

    $html = '<input type="checkbox" id="bsd_split_pay_stripe_connect_woo_exclude_tax" name="bsd_split_pay_stripe_connect_woo_exclude_tax" value="1"' . checked( 1, $bsd_split_pay_stripe_connect_woo_exclude_tax, false ) . '/>';

    echo $html;
  }
}*/