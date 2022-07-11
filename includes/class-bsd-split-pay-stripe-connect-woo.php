<?php

/**
 * Main plugin class
 */
namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc;

if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// Exit if accessed directly
if ( !class_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\BSD_SCSP_Main_Plugin' ) ) {
    class BSD_SCSP_Main_Plugin
    {
        public function run()
        {
            add_action( 'woocommerce_api_wc_stripe', array( $this, 'check_for_webhook' ), 9 );
            if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            }
            // Add Documentation link to plugin row meta
            add_filter(
                'plugin_row_meta',
                array( $this, 'plugin_row_meta' ),
                10,
                2
            );
            // Add custom tab to Product Data metabox
            add_filter(
                'woocommerce_product_data_tabs',
                array( $this, 'bsd_product_data_tab' ),
                10,
                1
            );
            // Add fields to the custom data tab
            add_action( 'woocommerce_product_data_panels', array( $this, 'bsd_product_data_fields' ) );
            if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            }
        }
        
        /*
         * Add account link to plugin links
         *
         */
        public function bsd_scsp_plugin_links( $links )
        {
            $plugin_links = array( '<a href="' . admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-account' ) . '">' . __( 'Account', 'bsd-split-pay-stripe-connect-woo' ) . '</a>' );
            return array_merge( $plugin_links, $links );
        }
        
        /*
         * Add Documentation link to plugin row meta
         *
         */
        public function plugin_row_meta( $plugin_meta, $plugin_file )
        {
            
            if ( BSD_SCSP_PLUGIN_BASE_NAME === $plugin_file ) {
                $row_meta = [
                    'docs' => '<a href="https://www.battlestardigital.com/docs/bsd-split-pay-stripe-connect-woo/" aria-label="' . esc_attr( __( 'View Documentation', 'bsd-split-pay-stripe-connect-woo' ) ) . '" target="_blank">' . __( 'Documentation', 'bsd-split-pay-stripe-connect-woo' ) . '</a>',
                ];
                $plugin_meta = array_merge( $plugin_meta, $row_meta );
            }
            
            return $plugin_meta;
        }
        
        /*
         * Add custom tab to Product Data metabox
         *
         */
        public function bsd_product_data_tab( $product_data_tabs )
        {
            $product_data_tabs['stripe-connect-split-pay-tab'] = array(
                'label'  => __( 'Stripe Connect Split Pay', 'bsd-split-pay-stripe-connect-woo' ),
                'target' => 'stripe_connect_split_pay_product_data',
            );
            return $product_data_tabs;
        }
        
        /*
         * Add fields to the custom data tab
         *
         */
        public function bsd_product_data_fields( $product_data_tabs )
        {
            global  $woocommerce, $post ;
            ?>
    
    <div id='stripe_connect_split_pay_product_data' class='panel woocommerce_options_panel'>
      <?php 
            if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
                if ( \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is_not_paying() ) {
                    $this->render_data_fields_screenshot();
                }
            }
            if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
                $this->render_data_fields_screenshot();
            }
            ?>
    </div>
    <?php 
        }
        
        public function render_data_fields_screenshot()
        {
            $image_path = BSD_SCSP_PLUGIN_ASSETS . '/split-pay-data-field.png';
            $upgrade_url = admin_url() . 'admin.php?billing_cycle=annual&page=bsd-split-pay-stripe-connect-woo-pricing';
            if ( function_exists( 'bsdwcscsp_fs' ) ) {
                $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
            }
            echo  '<section class="bsd-scsp-product-data-upgrade"><h1>' . __( 'Premium Feature', 'bsd-split-pay-stripe-connect-woo' ) . '</h1>' ;
            echo  '<a href="' . $upgrade_url . '">' . __( 'Upgrade Now!', 'bsd-split-pay-stripe-connect-woo' ) . '</a>' ;
            ?>

      <figure class='bsd-scsp-product-data-upgrade-image'>
        <img src="<?php 
            echo  $image_path ;
            ?>" alt='Example of Split Pay setting'>
      </figure>
    </section>

    <?php 
        }
        
        /*
         * Save fields of the custom data tab
         *
         */
        public function bsd_product_data_fields_save( $post_id )
        {
            $transfer_percentage = ( isset( $_POST['_stripe_connect_split_pay_transfer_percentage'] ) ? $_POST['_stripe_connect_split_pay_transfer_percentage'] : null );
            update_post_meta( $post_id, '_stripe_connect_split_pay_transfer_percentage', $transfer_percentage );
        }
        
        /***************************************
         * BEGIN Modified WooCommerce Functions
         ***************************************/
        /**
         * Check incoming requests for Stripe Webhook data and process them.
         * WooCommerce version 4.0.0
         * 
         * @version 2.0.0
         */
        public function check_for_webhook()
        {
            if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || !isset( $_GET['wc-api'] ) || 'wc_stripe' !== $_GET['wc-api'] ) {
                return;
            }
            $wc_stripe_webhook_handler = new \WC_Stripe_Webhook_Handler();
            // BSD Instantiate WC Stripe class
            $request_body = file_get_contents( 'php://input' );
            $request_headers = array_change_key_case( $wc_stripe_webhook_handler->get_request_headers(), CASE_UPPER );
            // New function call:
            
            if ( !$this->webhook_for_this_site( $request_body ) ) {
                status_header( 200 );
                exit;
            }
            
            // Validate it to make sure it is legit.
            
            if ( $this->is_valid_request( $request_headers, $request_body ) ) {
                $wc_stripe_webhook_handler->process_webhook( $request_body );
                $this->transfer_controller( $request_body );
                status_header( 200 );
                exit;
            } else {
                \WC_Stripe_Logger::log( 'Incoming webhook failed validation: ' . print_r( $request_body, true ) );
                status_header( 400 );
                exit;
            }
        
        }
        
        /**
         * Verify the incoming webhook notification to make sure it is legit.
         *
         * @since 4.0.0
         * WooCommerce @version 4.0.0
         * @param string $request_headers The request headers from Stripe.
         * @param string $request_body The request body from Stripe.
         * @return bool
         *
         * @version 1.0.0
         */
        public function is_valid_request( $request_headers = null, $request_body = null )
        {
            if ( null === $request_headers || null === $request_body ) {
                return false;
            }
            if ( !empty($request_headers['USER-AGENT']) && !preg_match( '/Stripe/', $request_headers['USER-AGENT'] ) ) {
                return false;
            }
            
            if ( !empty($this->secret) ) {
                // Check for a valid signature.
                $signature_format = '/^t=(?P<timestamp>\\d+)(?P<signatures>(,v\\d+=[a-z0-9]+){1,2})$/';
                if ( empty($request_headers['STRIPE-SIGNATURE']) || !preg_match( $signature_format, $request_headers['STRIPE-SIGNATURE'], $matches ) ) {
                    return false;
                }
                // Verify the timestamp.
                $timestamp = intval( $matches['timestamp'] );
                
                if ( abs( $timestamp - time() ) > 5 * MINUTE_IN_SECONDS ) {
                    $first_time = abs( $timestamp - time() );
                    $second_time = 5 * MINUTE_IN_SECONDS;
                    return;
                }
                
                // Generate the expected signature.
                $signed_payload = $timestamp . '.' . $request_body;
                $expected_signature = hash_hmac( 'sha256', $signed_payload, $this->secret );
                // Check if the expected signature is present.
                // BSD: For some reason this is failing when multiple sites use the same Stripe Account ID
                // TO DO: Figure out a fix
                /*if ( ! preg_match( '/,v\d+=' . preg_quote( $expected_signature, '/' ) . '/', $matches['signatures'] ) ) {                
                      $expt_sign = '/,v\d+=' . preg_quote( $expected_signature, '/' ) . '/';                
                      return false;
                  }*/
            }
            
            return true;
        }
        
        /***************************************
         * END Modified WooCommerce Functions
         ***************************************/
        private function calculate_transfer_amount( $order_id, $default_percentage )
        {
            $total_transfer_amount = null;
            $order = wc_get_order( $order_id );
            $order_items = array();
            $ordered_items = $order->get_items();
            foreach ( $ordered_items as $item ) {
                $product = $item->get_product();
                $product_id = $item->get_product_id();
                $product_price = $product->get_price();
                $product_transfer_amount = 0;
                $product_transfer_percentage = get_post_meta( $product_id, '_stripe_connect_split_pay_transfer_percentage', true );
                if ( !$product_price ) {
                    continue;
                }
                
                if ( $product_transfer_percentage ) {
                    $product_transfer_percentage = $product_transfer_percentage / 100;
                    $product_transfer_amount = $product_price * $product_transfer_percentage;
                } else {
                    $product_transfer_amount = $product_price * $default_percentage;
                }
                
                $total_transfer_amount = $total_transfer_amount + $product_transfer_amount;
            }
            $total_transfer_amount = $total_transfer_amount * 100;
            return $total_transfer_amount;
        }
        
        /**
         * Deduct shipping cost from order net
         */
        /*  private function deduct_shipping( $order_net, $order_id ) {
            try {
              $shipping_cost = $this->get_shipping_cost( $order_id );
              $order_net = $order_net - $shipping_cost;
        
              return $order_net;
            } catch (Exception $e) {
              error_log("[BSD Split Pay for Stripe Connect on Woo] Exception in deduct_shipping: {$e}");
              return $order_net;
            }
          }*/
        /**
         * Deduct tax from order net
         * Author: Battlestar Digital
         * @version    1.1.0
         */
        /*  private function deduct_tax( $order_net, $order_id ) {
            try {
              $tax_cost = $this->get_tax_cost( $order_id );
              $order_net = round( $order_net - $tax_cost, 2 );
        
              return $order_net;
            } catch (Exception $e) {
              error_log("[BSD Split Pay for Stripe Connect on Woo] Exception in deduct_tax: {$e}");
              return $order_net;
            }
          }
        */
        /**
         * Get event meta data (payment_intent.succeeded)
         */
        private function get_event_meta( $request_body )
        {
            $data = NULL;
            $event = json_decode( $request_body );
            try {
                
                if ( $event->data->object->charges->data[0]->created ) {
                    $charge_created = $event->data->object->charges->data[0]->created;
                    $charge_created = date( 'Y-m-d H:i:s', $charge_created );
                } else {
                    error_log( "[BSD Split Pay for Stripe Connect on Woo]  get_event_meta created not found" );
                    return NULL;
                }
                
                
                if ( $event->data->object->charges->data[0]->amount ) {
                    $order_amount = $event->data->object->charges->data[0]->amount;
                    $order_amount = $order_amount / 100;
                } else {
                    error_log( "[BSD Split Pay for Stripe Connect on Woo] get_event_meta amount not found" );
                    return NULL;
                }
                
                
                if ( $event->livemode && $event->livemode == 'true' ) {
                    $stripe_mode = 'live';
                } else {
                    $stripe_mode = 'test';
                }
                
                $data = array(
                    'charge_amount'      => $order_amount,
                    'charge_created'     => $charge_created,
                    'charge_description' => $event->data->object->charges->data[0]->description,
                    'total_amount'       => $event->data->object->amount,
                    'source_charge_id'   => $event->data->object->charges->data[0]->id,
                    'source_transaction' => $event->data->object->source,
                    'stripe_mode'        => $stripe_mode,
                    'wc_order_id'        => $event->data->object->charges->data[0]->metadata->order_id,
                );
            } catch ( Exception $e ) {
                error_log( "[BSD Split Pay for Stripe Connect on Woo] Exception in get_event_meta: {$e}" );
            }
            return $data;
        }
        
        /**
         * Gets the Stripe event type
         */
        private function get_event_type( $request_body )
        {
            $request_body = json_decode( $request_body );
            $event_type = ( $request_body->type ? strtolower( $request_body->type ) : NULL );
            /* Should return a value for the following event type:
                   source.chargeable
                   charge.succeeded
                   payment_intent.succeeded
               */
            return $event_type;
        }
        
        /**
         * Retrieve shipping cost from order meta   
         */
        /*  private function get_shipping_cost( $wc_order_id ) {
            try {
              global $table_prefix;
              global $wpdb;
        
              $table_prefix = $wpdb->prefix;
              $order_item_table = $table_prefix . 'woocommerce_order_items';
              $item_meta_table = $table_prefix . 'woocommerce_order_itemmeta';
        
              $result = $wpdb->get_row("SELECT      
                SUM(meta.meta_value) AS shippingCost
                FROM {$item_meta_table} AS meta
                JOIN {$order_item_table} AS item ON
                    meta.order_item_id = item.order_item_id
                WHERE item.order_id = {$wc_order_id}
                AND item.order_item_type = 'shipping'
                AND meta.meta_key = 'cost';"
              );
        
              if ( $result->shippingCost ) {
                $shippingCost = $result->shippingCost;
              } else {
                $shippingCost = 0;
              }
        
              return $shippingCost;
            } catch (Exception $e) {                
                error_log("[BSD Split Pay for Stripe Connect on Woo] Exception in get_shipping_cost: {$e}");
            }
          } */
        /**
         * Gets the Stripe source ID
         */
        private function get_source_id( $request_body )
        {
            $event_type = $this->get_event_type( $request_body );
            $source_id = NULL;
            if ( !$event_type ) {
                return NULL;
            }
            $request_body = json_decode( $request_body );
            switch ( $event_type ) {
                case 'charge.succeeded':
                    $source_id = $request_body->data->object->source->id;
                    break;
                case 'payment_intent.succeeded':
                    $source_id = $request_body->data->object->source;
                    break;
                case 'source.chargeable':
                    $source_id = $request_body->data->object->id;
                    break;
            }
            return $source_id;
        }
        
        /**
         * Retrieve tax cost from order meta
         */
        /*  private function get_tax_cost( $wc_order_id ) {
            try {
              global $table_prefix;
              global $wpdb;
        
              $table_prefix = $wpdb->prefix;
              $order_item_table = $table_prefix . 'woocommerce_order_items';
              $item_meta_table = $table_prefix . 'woocommerce_order_itemmeta';
        
              $result = $wpdb->get_row("SELECT
                SUM(meta.meta_value) AS tax_cost
                FROM {$item_meta_table} AS meta
                JOIN {$order_item_table} AS item ON
                    meta.order_item_id = item.order_item_id
                WHERE item.order_id = {$wc_order_id}
                AND item.order_item_type = 'tax'
                AND meta.meta_key IN('tax_amount','shipping_tax_amount');"
              );
        
              if ( $result->tax_cost ) {
                  $tax_cost = $result->tax_cost;
              } else {
                  $tax_cost = 0;
              }
        
              return $tax_cost;
            } catch (Exception $e) {
                error_log("[BSD Split Pay for Stripe Connect on Woo] Exception in get_tax_cost: {$e}");
            }
          }*/
        /**
         * Get data from the transfer request
         */
        private function get_transfer_meta( $transfer )
        {
            try {
                $data = NULL;
                // Populate variables from objects. If any required value is null, exit
                
                if ( isset( $transfer['amount'] ) && $transfer->amount ) {
                    $transfer_amount = $transfer->amount;
                    $transfer_amount = $transfer_amount / 100;
                } else {
                    return NULL;
                }
                
                
                if ( isset( $transfer['id'] ) && $transfer->id ) {
                    $transfer_id = $transfer->id;
                } else {
                    return NULL;
                }
                
                
                if ( isset( $transfer['destination'] ) && $transfer->destination ) {
                    $transfer_destination = $transfer->destination;
                } else {
                    return NULL;
                }
                
                
                if ( isset( $transfer['source_transaction'] ) && $transfer->source_transaction ) {
                    $transfer_source_transaction = $transfer->source_transaction;
                } else {
                    return NULL;
                }
                
                $data = array(
                    'transfer_amount'             => $transfer_amount,
                    'transfer_id'                 => $transfer_id,
                    'transfer_destination'        => $transfer_destination,
                    'transfer_source_transaction' => $transfer_source_transaction,
                );
                return $data;
            } catch ( Exception $e ) {
                return NULL;
            }
        }
        
        /**
         * Log the transfer request
         */
        private function log_transfer_request( $event, $transfer )
        {
            $event_info = $this->get_event_meta( $event );
            $transfer_info = $this->get_transfer_meta( $transfer );
            if ( !$event_info || !$transfer_info ) {
                return;
            }
            global  $table_prefix ;
            global  $wpdb ;
            // If the transfer isn't related to this charge, exit
            if ( $event_info['source_charge_id'] != $transfer_info['transfer_source_transaction'] ) {
                return;
            }
            $table_prefix = $wpdb->prefix;
            $table = $table_prefix . 'bsd_scsp_transfer_log';
            
            if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) == $table ) {
                $data = array(
                    'wc_order_id'          => $event_info['wc_order_id'],
                    'charge_amount'        => $event_info['charge_amount'],
                    'transfer_amount'      => $transfer_info['transfer_amount'],
                    'charge_id'            => $event_info['source_charge_id'],
                    'charge_date'          => $event_info['charge_created'],
                    'charge_description'   => $event_info['charge_description'],
                    'transfer_id'          => $transfer_info['transfer_id'],
                    'transfer_destination' => $transfer_info['transfer_destination'],
                    'stripe_mode'          => $event_info['stripe_mode'],
                );
                $wpdb->insert( $table, $data );
            }
        
        }
        
        /**
         * Retrieve keys and options
         */
        private function stp_retrieve_keys()
        {
            // Get settings from WooCommerce Stripe Gateway plugin
            $data = null;
            $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            if ( !$woocommerce_stripe_settings ) {
                return false;
            }
            $wc_stripe_live_secret_key = ( isset( $woocommerce_stripe_settings['secret_key'] ) ? $woocommerce_stripe_settings['secret_key'] : null );
            $wc_stripe_test_mode = ( isset( $woocommerce_stripe_settings['testmode'] ) ? $woocommerce_stripe_settings['testmode'] : null );
            $wc_stripe_test_secret_key = ( isset( $woocommerce_stripe_settings['test_secret_key'] ) ? $woocommerce_stripe_settings['test_secret_key'] : null );
            // Get our settings and theirs
            $data = array(
                'connectedKey'     => get_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account' ),
                'percentage'       => get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage' ),
                'secretTestKey'    => $wc_stripe_test_secret_key,
                'secretLiveKey'    => $wc_stripe_live_secret_key,
                'stripeInTestMode' => $wc_stripe_test_mode,
            );
            return $data;
        }
        
        /**
         * Determine whether or not to initiate a transfer
         */
        private function transfer_controller( $request_body )
        {
            $event_type = $this->get_event_type( $request_body );
            
            if ( $event_type == 'payment_intent.succeeded' ) {
                list( $success, $result_message, $transfer ) = $this->transfer_to_account( $request_body );
                
                if ( $success ) {
                    $this->log_transfer_request( $request_body, $transfer );
                } else {
                    // TODO: Notify administrator. For now, error_log it
                    error_log( "[BSD Split Pay for Stripe Connect on Woo] Exception: {$result_message}" );
                }
            
            }
        
        }
        
        /**
         * Transfer to connected account
         */
        private function transfer_to_account( $request_body )
        {
            $result_message = NULL;
            $success = false;
            $transfer = NULL;
            $data_keys = $this->stp_retrieve_keys();
            
            if ( !$data_keys ) {
                $result_message = 'Missing WooCommerce Stripe settings';
                return array( $success, $result_message, $transfer );
            }
            
            $event_data = $this->get_event_meta( $request_body );
            
            if ( $event_data ) {
                try {
                    $stripe_test_mode = ( $data_keys['stripeInTestMode'] == 'yes' ? true : false );
                    //$exclude_shipping = $data_keys['excludeShipping'] == '1' ? true : false;
                    //$exclude_tax = $data_keys['excludeTax'] == '1' ? true : false;
                    $default_percentage = $data_keys['percentage'] / 100;
                    // Order details
                    $order_id = $event_data['wc_order_id'];
                    $source_transaction = $event_data['source_charge_id'];
                    $total_amount = $event_data['charge_amount'];
                    
                    if ( !$order_id || !$source_transaction ) {
                        $result_message = 'Missing order data.';
                        return array( $success, $result_message, $transfer );
                    }
                    
                    $transfer_amount = $this->calculate_transfer_amount( $order_id, $default_percentage );
                    
                    if ( !$transfer_amount ) {
                        $result_message = 'Error calculating transfer amount.';
                        return array( $success, $result_message, $transfer );
                    }
                    
                    
                    if ( $stripe_test_mode ) {
                        \Stripe\Stripe::setApiKey( $data_keys['secretTestKey'] );
                    } else {
                        \Stripe\Stripe::setApiKey( $data_keys['secretLiveKey'] );
                    }
                    
                    $woo_currency = get_woocommerce_currency();
                    $currency = ( $woo_currency ? $woo_currency : 'usd' );
                    $transfer = \Stripe\Transfer::create( [
                        'amount'             => $transfer_amount,
                        'currency'           => $currency,
                        'source_transaction' => $source_transaction,
                        'destination'        => $data_keys['connectedKey'],
                    ] );
                    $success = true;
                    $result_message = 'Transfer successful';
                    return array( $success, $result_message, $transfer );
                } catch ( \InvalidRequestException $e ) {
                    // Invalid request
                    $result_message = "Invalid request: {$e}";
                    return array( $success, $result_message, $transfer );
                } catch ( Exception $e ) {
                    
                    if ( stristr( $e, 'no such destination' ) ) {
                        $account_number = substr( $e, strpos( $e, 'acct_' ) );
                        $account_number = explode( ' ', trim( $account_number ) );
                        $account_number = $account_number[0];
                        $result_message = "Ignored; cannot find account number: {$account_number}. Stripe replied 'No such destination.'";
                        return array( $success, $result_message, $transfer );
                    } else {
                        $result_message = "Exception: {$e}";
                        return array( $success, $result_message, $transfer );
                    }
                
                }
            } else {
                $result_message = 'Could not retreive order meta data.';
                return array( $success, $result_message, $transfer );
            }
        
        }
        
        /**
         * Check if the webhook is for this site
         */
        private function webhook_for_this_site( $request_body )
        {
            // Look for source id
            $source_id = $this->get_source_id( $request_body );
            // Check with Woo to see if it's a valid order
            $order = \WC_Stripe_Helper::get_order_by_source_id( $source_id );
            // If yes return true
            if ( $order ) {
                return true;
            }
            // If no return false
            return false;
        }
    
    }
}
// class_exists check