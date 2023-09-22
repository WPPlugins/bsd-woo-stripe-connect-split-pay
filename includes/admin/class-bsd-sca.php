<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if (!defined('ABSPATH')) {
    exit('Sorry!');
} // Exit if accessed directly

require_once BSD_SCSP_PLUGIN_DIR . '/includes/vendor/autoload.php';
if (!class_exists('namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;
\BSD_SCA')) {
    class BSD_SCA
    {
        public function run()
        {
            add_action("admin_init", array($this, "bsd_connect_standard_account"));
            add_action("init", array($this, "bsd_connect_standard_account_cb"));

            add_action("admin_init", array($this, "get_initial_accounts"));
            add_action("wp_ajax_fetch_accounts", array($this, "fetch_accounts"));
            add_action("wp_ajax_clear_accounts", array($this, "clear_accounts"));
            add_action("wp_ajax_add_custom_account", array($this, "add_custom_account"));
            /* if (function_exists('BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs')) {
                if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only()) {
                    add_action('plugins_loaded', array($this, 'create_table'));
                }
            } */
            add_action("wp_loaded", array($this, "create_connect_id_table"));
            add_action("admin_init", array($this, "store_selected_accounts"));
        }

        public function create_connect_id_table(){
            $bsd_connected_id_table_created = get_option("bsd_connected_id_table_created", false);
            if(empty($bsd_connected_id_table_created)){
                require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
                global $wpdb;
                $table_prefix = $wpdb->prefix;
                $table_name = $table_prefix . BSD_SCSP_CONNECTED_ID_TABLE;
                $charset_collate = $wpdb->get_charset_collate();
                try {
                    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
                        $sql = "CREATE TABLE IF NOT EXISTS " . $table_name . " (
                                bsd_connected_id bigint(20) NOT NULL AUTO_INCREMENT,
                                bsd_connected_account_id varchar(55) DEFAULT '' NOT NULL,
                                bsd_spscwt_type varchar(50) DEFAULT '' NOT NULL,
                                bsd_spscwt_percentage_amount int(11) DEFAULT 0 NOT NULL,
                                PRIMARY KEY  (bsd_connected_id)
                            ) $charset_collate;";
    
                        
                        
                        $is_table_created = dbDelta($sql);
                        if(!empty($is_table_created)){
                            update_option("bsd_connected_id_table_created", "1");
                        }  

                        $bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option('bsd_split_pay_stripe_connect_woo_stripe_connected_account');
                        $bsd_spscwt_type = get_option('bsd_spscwt_type');
                        if(!empty($bsd_split_pay_stripe_connect_woo_stripe_connected_account)
                        && !empty($bsd_spscwt_type)){
                            
                            
                            $percentage_or_amount = 0;
                            if($bsd_spscwt_type == "percentage"){
                                $bsd_split_pay_stripe_connect_woo_transfer_percentage = get_option('bsd_split_pay_stripe_connect_woo_transfer_percentage');
                                $percentage_or_amount = $bsd_split_pay_stripe_connect_woo_transfer_percentage;
                            }else{
                                $bsd_spscwt_amount = get_option('bsd_spscwt_amount');
                                $percentage_or_amount = $bsd_spscwt_amount;
                            }


                            $wpdb->insert(
                                $table_name,
                                array(
                                    "bsd_connected_account_id" => $bsd_split_pay_stripe_connect_woo_stripe_connected_account,
                                    "bsd_spscwt_type" => $bsd_spscwt_type,
                                    "bsd_spscwt_percentage_amount" => $percentage_or_amount,
                                ),
                                array(
                                    "%s",
                                    "%s",
                                    "%d",
                                )
                            );
                        }
                        
                        


                    }
    
                } catch (\Exception $e) {
                    error_log('[BSD Split Pay for Stripe Connect on Woo Activation] Error creating database table: ' . $table_name);
                }
            }
            
        }

        public function store_selected_accounts(){

            if(isset($_POST) && !empty($_POST)){
                
                if(isset($_POST["option_page"]) && $_POST["option_page"] == "bsd_scsp_options_main"){
                    global $wpdb;
                    $table_prefix = $wpdb->prefix;
                    $table_name = $table_prefix . BSD_SCSP_CONNECTED_ID_TABLE;
                    $insert_array = array();
                    if(
                        isset($_POST["bsd_split_pay_stripe_connect_woo_stripe_connected_account"]) && !empty($_POST["bsd_split_pay_stripe_connect_woo_stripe_connected_account"])
                        && isset($_POST["bsd_spscwt_type"]) && !empty($_POST["bsd_spscwt_type"])
                    ){
                        foreach($_POST["bsd_split_pay_stripe_connect_woo_stripe_connected_account"] as $bspscwsca_key => $bspscwsca_value){
                            $insert_array[$bspscwsca_key]["account_id"] = sanitize_text_field($bspscwsca_value);
                            if(isset($_POST["bsd_connected_acc_primary_id"][$bspscwsca_key]) && !empty($_POST["bsd_connected_acc_primary_id"][$bspscwsca_key])){
                                $insert_array[$bspscwsca_key]["id"] = sanitize_text_field($_POST["bsd_connected_acc_primary_id"][$bspscwsca_key]);
                            }
                            if(!empty($insert_array[$bspscwsca_key]["account_id"])){
                                
                                if(isset($_POST["bsd_spscwt_type"][$bspscwsca_key]) && !empty($_POST["bsd_spscwt_type"][$bspscwsca_key])){
                                    $insert_array[$bspscwsca_key]["bsd_spscwt_type"] = sanitize_text_field($_POST["bsd_spscwt_type"][$bspscwsca_key]);
                                }
    
                                if($insert_array[$bspscwsca_key]["bsd_spscwt_type"] == "percentage"){
                                    if(isset($_POST["bsd_split_pay_stripe_connect_woo_transfer_percentage"][$bspscwsca_key]) && !empty($_POST["bsd_split_pay_stripe_connect_woo_transfer_percentage"][$bspscwsca_key])){
                                        $insert_array[$bspscwsca_key]["percentage_or_amount"] = sanitize_text_field($_POST["bsd_split_pay_stripe_connect_woo_transfer_percentage"][$bspscwsca_key]);
                                    }
                                }else if($insert_array[$bspscwsca_key]["bsd_spscwt_type"] == "amount"){
                                    if(isset($_POST["bsd_spscwt_amount"][$bspscwsca_key]) && !empty($_POST["bsd_spscwt_amount"][$bspscwsca_key])){
                                        $insert_array[$bspscwsca_key]["percentage_or_amount"] = sanitize_text_field($_POST["bsd_spscwt_amount"][$bspscwsca_key]);
                                    }
                                }
                            }
                            
                        }
                        if(!empty($insert_array)){
                            
                            foreach($insert_array as $irk){
                                if(isset($irk["account_id"]) && empty($irk["account_id"])){
                                    $wpdb->delete(
                                        $table_name,
                                        array(
                                            "bsd_connected_id" => $irk["id"],
                                        ),
                                        array( '%d' )
                                    );
                                }
                                if(
                                    isset($irk["account_id"]) && !empty($irk["account_id"])
                                    && isset($irk["bsd_spscwt_type"]) && !empty($irk["bsd_spscwt_type"])
                                    && isset($irk["percentage_or_amount"]) && !empty($irk["percentage_or_amount"])
                                ){
                                    if(isset($irk["id"]) && !empty($irk["id"])){
                                        $wpdb->update(
                                            $table_name,
                                            array(
                                                "bsd_connected_account_id" => $irk["account_id"],
                                                "bsd_spscwt_type" => $irk["bsd_spscwt_type"],
                                                "bsd_spscwt_percentage_amount" => $irk["percentage_or_amount"],
                                            ),
                                            array(
                                                "bsd_connected_id" => $irk["id"]
                                            ),
                                            array(
                                                "%s",
                                                "%s",
                                                "%d",
                                            ),
                                            array(
                                                "%d",
                                            )
                                        );
                                    }else{
                                        $wpdb->insert(
                                            $table_name,
                                            array(
                                                "bsd_connected_account_id" => $irk["account_id"],
                                                "bsd_spscwt_type" => $irk["bsd_spscwt_type"],
                                                "bsd_spscwt_percentage_amount" => $irk["percentage_or_amount"],
                                            ),
                                            array(
                                                "%s",
                                                "%s",
                                                "%d",
                                            )
                                        );
                                    }
                                    
                                }
                                
                            }
                        }
                    }


                    if(isset($_POST["bsd_connected_acc_primary_remove_ids"]) && !empty($_POST["bsd_connected_acc_primary_remove_ids"])){
                        $remove_connected_ids = explode(", ", $_POST["bsd_connected_acc_primary_remove_ids"]);
                        if(!empty($remove_connected_ids)){
                            foreach($remove_connected_ids as $rcik){
                                $wpdb->delete( $table_name, array( 'bsd_connected_id' => $rcik ), array( '%d' ) );
                            }
                            
                        }


                        
                    }


                }
                
            }

        }

        public function bsd_connect_standard_account()
        {

            if (isset($_GET["bsd_action"]) && $_GET["bsd_action"] == "connect_standard_account") {
                global $wpdb;
                $woocommerce_stripe_settings = get_option("woocommerce_stripe_settings");

                $client_id = BSD_SCSP_TEST_CONNECT_ID;

                if (isset($woocommerce_stripe_settings["testmode"]) && $woocommerce_stripe_settings["testmode"] == "yes") {
                    $secret_key = $woocommerce_stripe_settings["test_secret_key"];
                } else {
                    $secret_key = $woocommerce_stripe_settings["secret_key"];
                    $client_id = BSD_SCSP_LIVE_CONNECT_ID;
                }

                if (!empty($woocommerce_stripe_settings) && !empty($secret_key)) {
                    $stripe = new \Stripe\StripeClient(
                        $secret_key
                    );


                    $redirect_uri = site_url("/") . "?bsd_action=get_code";

                    $url = 'https://connect.stripe.com/oauth/authorize?response_type=code';
                    $url = add_query_arg(
                        'client_id',
                        $client_id,
                        $url
                    );
                    $url = add_query_arg('scope', 'read_write', $url);
                    $url = add_query_arg('redirect_uri', urlencode($redirect_uri), $url);

                    wp_redirect($url);
                    exit;
                }
            }
        }

        public function bsd_connect_standard_account_cb()
        {

            if (isset($_GET["bsd_action"]) && $_GET["bsd_action"] == "get_code" && isset($_GET["code"]) && !empty($_GET["code"])) {

                $code = $_GET["code"];

                $woocommerce_stripe_settings = get_option("woocommerce_stripe_settings");

                if (isset($woocommerce_stripe_settings["testmode"]) && $woocommerce_stripe_settings["testmode"] == "yes") {
                    $secret_key = $woocommerce_stripe_settings["test_secret_key"];
                } else {
                    $secret_key = $woocommerce_stripe_settings["secret_key"];
                }
                \Stripe\Stripe::setApiKey($secret_key);

                $stripeResponse = \Stripe\OAuth::token([
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                ]);
                echo "<pre>";
                var_dump($stripeResponse);
                echo "</pre>";
                die;
            }
        }


        public function get_initial_accounts()
        {

            global $wpdb;

            $account_results = $wpdb->get_results("select * from " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " limit 100", ARRAY_A);

            // $get_all_accounts = get_option("stripe_get_all_accounts", false);
            if (empty($account_results)) {
                $woocommerce_stripe_settings = get_option("woocommerce_stripe_settings");

                if (isset($woocommerce_stripe_settings["testmode"]) && $woocommerce_stripe_settings["testmode"] == "yes") {
                    $secret_key = $woocommerce_stripe_settings["test_secret_key"];
                } else {
                    $secret_key = $woocommerce_stripe_settings["secret_key"];
                }


                if (!empty($woocommerce_stripe_settings) && !empty($secret_key)) {
                    try{
                        $stripe = new \Stripe\StripeClient(
                            $secret_key
                        );
                        $accounts = $stripe->accounts->all(['limit' => BSD_SCSP_SCA_PER_PAGE]);
                        if ($accounts && is_array($accounts->data)) {
                            $accIndex = 0;
                            foreach ($accounts->data as $acc) {
                                $account_id = $acc->id;
                                $account_name = $acc->business_profile->name;
    
                                $wpdb->query(
                                    $wpdb->prepare(
                                        "insert into " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (bsd_account_id, bsd_account_name) values (%s, %s)",
                                        array(
                                            $account_id,
                                            $account_name
                                        )
                                    )
                                );
    
                                $accIndex++;
                            }
                            if(isset($account_id)){
                                update_option("last_fetched_account", $account_id);
                            }
                            
                        }
                        if (!$accounts->has_more) {
                            update_option("is_all_sca_fetched", true);
                        }
                    }catch(\Exception $e){
                        $_SESSION["ifae_notice"] = $e->getMessage();
                        
                        add_action('admin_notices', array($this, 'initial_fetch_acc_exceptions'));
                    }
                    


                    // update_option("stripe_get_all_accounts", "1");
                }
            }
            /* $stripe = new \Stripe\StripeClient('sk_test_51HV93LABqnxcBWBVldJgQwR7vBEPEslHjMoWC1uQZebFP77GmcJvtn6au3FTznArM7aDjpt8rBTxUChMzLwRNRBX00fcjRM5Ea');

				$stripe->accounts->update(
					'acct_1Ll5xmPMeveCO27t',
					['tos_acceptance' => ['date' => time(), 'ip' => $_SERVER["REMOTE_ADDR"]]]
				);  */
        }

        public function initial_fetch_acc_exceptions(){
            if(isset($_SESSION["ifae_notice"]) && !empty($_SESSION["ifae_notice"])){
                echo '<div class="notice notice-error is-dismissible">
                    <p><strong>Split Pay for Stripe Connect on WooCommerce</strong>: '.$_SESSION["ifae_notice"].'</p>
                </div>';
            }
                
        }

        public function get_stored_accounts()
        {
            global $wpdb;

            $account_results = $wpdb->get_results("select * from " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " ", ARRAY_A);
            // $get_all_accounts = get_option("stripe_get_all_accounts", []);
            return $account_results;
        }

        public function fetch_accounts()
        {
            global $wpdb;
            $page = (isset($_POST["page"]) && !empty($_POST["page"])) ? $_POST["page"] : 2;
            $per_page = BSD_SCSP_SCA_PER_PAGE;
            $offset = $per_page * $page;

            $send_ajax_data = array(
                "is_finished" => false,
                "current_page" => $page,
                "offset" => $offset,
                "per_page" => $per_page
            );



            $woocommerce_stripe_settings = get_option("woocommerce_stripe_settings");

            if (isset($woocommerce_stripe_settings["testmode"]) && $woocommerce_stripe_settings["testmode"] == "yes") {
                $secret_key = $woocommerce_stripe_settings["test_secret_key"];
            } else {
                $secret_key = $woocommerce_stripe_settings["secret_key"];
            }


            if (!empty($woocommerce_stripe_settings) && !empty($secret_key)) {
                try{
                    $stripe = new \Stripe\StripeClient(
                        $secret_key
                    );
                    $last_fetched_account = get_option("last_fetched_account", false);
                    $account_args = [
                        'limit' => $per_page,
                    ];
                    if ($last_fetched_account) {
                        $account_args['starting_after'] = $last_fetched_account;
                    }
                    $accounts = $stripe->accounts->all($account_args);

                    if ($accounts && is_array($accounts->data)) {
                        $accIndex = 0;
                        $get_all_accounts = array();
                        $account_id = "";
                        foreach ($accounts->data as $acc) {
                            $account_id = $acc->id;
                            $account_name = (isset($acc->business_profile->name))? $acc->business_profile->name:$account_id;
                            $row = $wpdb->get_row(
                                $wpdb->prepare(
                                    "select * from " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . "  where bsd_account_id = %s",
                                    $account_id
                                ),
                                ARRAY_A
                            );

                            if (empty($row)) {
                                $wpdb->query(
                                    $wpdb->prepare(
                                        "insert into " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (bsd_account_id, bsd_account_name) values (%s, %s)",
                                        array(
                                            $account_id,
                                            $account_name
                                        )
                                    )
                                );

                                $get_all_accounts[$accIndex]["account_id"] = $account_id;
                                $get_all_accounts[$accIndex]["account_name"] = $account_name;
                                $accIndex++;
                            }
                        }
                        update_option("last_fetched_account", $account_id);
                    }

                    if ($accounts->has_more) {
                        $send_ajax_data = array(
                            "is_finished" => false,
                            "current_page" => $page + 1,
                            "offset" => $page * $per_page,
                            "per_page" => $per_page,
                            "new_account_ids" => $get_all_accounts
                        );
                    } else {
                        $send_ajax_data = array(
                            "is_finished" => true,
                            "message" => __("All accounts synchronized.", 'bsd-split-pay-stripe-connect-woo')
                        );
                        
                        if (!empty($get_all_accounts)) {
                            $send_ajax_data["new_account_ids"] = $get_all_accounts;
                            update_option("is_all_sca_fetched", true);
                        }
                    }
                }catch(\Exception $e){
                    
                    $send_ajax_data = array(
                        "is_finished" => true,
                        "message" => $e->getMessage()
                    );
                    
                }
            } else {
                
                $send_ajax_data = array(
                    "is_finished" => true,
                );
            }

            wp_send_json($send_ajax_data);
            die;
        }

        public function add_custom_account()
        {
            if (isset($_POST["account_id"]) && !empty($_POST["account_id"])) {
                $account_id = $_POST["account_id"];
                global $wpdb;
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "select * from " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . "  where bsd_account_id = %s",
                        $account_id
                    ),
                    ARRAY_A
                );

                if (empty($row)) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "insert into " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (bsd_account_id) values (%s)",
                            array(
                                $account_id
                            )
                        )
                    );
                }
                wp_send_json(["success" => true]);
                die;
            }
        }
        public function clear_accounts()
        {

            global $wpdb;
            $wpdb->query(
                $wpdb->prepare(
                    "delete from " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " "
                )
            );

            delete_option("last_fetched_account");
            delete_option("is_all_sca_fetched");


            wp_send_json(["success" => true]);
            die;
        }

        public function create_table()
        {
            global $wpdb, $bsd_stripe_account_tbl_ver;
            $bsd_stripe_account_tbl_installed_ver = get_option("bsd_stripe_account_tbl_ver");
            if ($bsd_stripe_account_tbl_installed_ver != $bsd_stripe_account_tbl_ver) {
                $charset_collate = $wpdb->get_charset_collate();

                $sql = "CREATE TABLE IF NOT EXISTS " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (
					bsd_sat_id bigint(20) NOT NULL AUTO_INCREMENT,
					bsd_account_id varchar(55) DEFAULT '' NOT NULL,
					bsd_account_name varchar(55) DEFAULT '' NOT NULL,
					PRIMARY KEY  (bsd_sat_id)
				) $charset_collate;";

                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                dbDelta($sql);

                add_option('bsd_stripe_account_tbl_ver', $bsd_stripe_account_tbl_ver);

                $bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option('bsd_split_pay_stripe_connect_woo_stripe_connected_account');


                $wpdb->query(
                    $wpdb->prepare(
                        "insert into " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (bsd_account_id) values (%s)",
                        array(
                            $bsd_split_pay_stripe_connect_woo_stripe_connected_account
                        )
                    )
                );
            }
        }
    }
}