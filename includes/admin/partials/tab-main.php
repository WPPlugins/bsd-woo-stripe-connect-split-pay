<?php
// phpcs:ignoreFile
global $bsd_sca, $wpdb;
$table_prefix = $wpdb->prefix;
$table_name = $table_prefix . BSD_SCSP_CONNECTED_ID_TABLE;
$connected_account_query = "select * from ".$table_name." ";
$connected_account_results = $wpdb->get_results($connected_account_query, ARRAY_A);

$woocommerce_stripe_settings = get_option("woocommerce_stripe_settings");
$bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option('bsd_split_pay_stripe_connect_woo_stripe_connected_account');
if(empty($bsd_sca)){
    $get_accounts = [];
}else{
    $get_accounts = $bsd_sca->get_stored_accounts();
}


$bsd_spscwt_type = get_option('bsd_spscwt_type');
$bsd_split_pay_stripe_connect_woo_transfer_percentage = get_option('bsd_split_pay_stripe_connect_woo_transfer_percentage');
$bsd_spscwt_amount = get_option('bsd_spscwt_amount');

$bsd_trnsfr_shpng_fees = get_option('bsd_trnsfr_shpng_fees');
$upgrade_url = BSD_SCSP_PLUGIN_UPGRADE_URL;

if (function_exists('bsdwcscsp_fs')) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}
?>
<div class='bsd-scsp-settings'>
	<input type='hidden' name='tab_name' value='main'>
	<?php
	    settings_fields('bsd_scsp_options_main');
    ?>
        <h2>Split Pay Plugin Settings</h2>
    <?php
    

    $text = 'The Connected Stripe Account ID should be the Account ID for one of your connected accounts. You can easily onboard connected accounts in the Stripe Dashboard.';
    $text .= ' In the future, we plan to have a simple mechanism for onboarding vendors through the WordPress Dashboard.';
    $text .= ' For questions about how to configure the settings below, please refer to our';
    $text .= ' <a href="https://docs.splitpayplugin.com/" target="_blank">Documentation</a>.';
    if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) {
        $text .= ' <a href="' . esc_url($upgrade_url) . '" target="_blank">' . esc_html(__('Upgrade Now >', 'bsd-split-pay-stripe-connect-woo')) . '</a>';
    }
    if(!empty($woocommerce_stripe_settings)){
        echo '<p>' . wp_kses_post($text) . ' </p>';
    }
    /** table started */
    
    if(empty($woocommerce_stripe_settings)){
        echo __("Please <a href='".admin_url('admin.php?page=wc-settings&tab=checkout&section=stripe')."'>connect your Stripe Platform account</a>.", 'bsd-split-pay-stripe-connect-woo');
        return "";
    }
    $is_all_sca_fetched = get_option('is_all_sca_fetched', false);

    ?>
        <table class="form-table " role="presentation">
	        <tbody>
                <tr>
                    <th scope="row">
                        <a href="javascript:;" id="sync_accounts_btn" class="button button-secondary bsd-spscws-btns" >

                            <span id="sync_btn_text">
                                <?php esc_html_e("Synchronize Stripe Accounts"); ?>
                            </span>
                            <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/loader.gif" alt="loader" class="bsd_loader" />
                        </a>
                        <?php
                            if ($is_all_sca_fetched) {
                            ?>
                                <a href="javascript:;" id="csync_accounts_btn" class="button button-secondary bsd-spscws-btns" >

                                    <span id="csync_btn_text">
                                        <?php esc_html_e("Clear Synced Stripe Data"); ?>
                                    </span>
                                    <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/loader.gif" alt="loader" class="bsd_loader" />
                                </a>
                                <style>
                                    .bsd-spscws-btns {
                                        margin-bottom: 10px !important;
                                    }
                                </style>
                            <?php
                            }
                        ?>
                    </th>
                    <td>
                        <p class="bsd-scsp-helper-text"><?php echo __("Syncing allows you to search Connected Stripe accounts by Account Name or ID.") ?></p>
                    </td>
                </tr>
            </tbody>
        </table>
        <table class="form-table bsd-scsp-settings-table" role="presentation">
            <thead>
                    <tr>
                        <td scope="row">
                            <strong><?php echo __("Connected Stripe Account ID"); ?></strong>
                            <p class="bsd-scsp-helper-text">
                                View my
                                <a href="https://dashboard.stripe.com/connect/accounts/overview" target="_blank"><?php echo __("Connected Accounts"); ?></a>.
                                | Edit 
                                <a href="<?php echo admin_url("/")."admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings"; ?>" target="_blank"><?php echo __("Platform Account"); ?></a> settings.
                            </p>
                            <!-- <p class="bsd-scsp-helper-text">
                                
                            </p> -->
                        </td>
                        <td scope="row">
                            <strong><?php echo __("Default Global Transfer"); ?></strong>
                            <p class="bsd-scsp-helper-text"><?php echo __("Used if a <a href='https://docs.splitpayplugin.com/how-to-split-payments/product-specific-split-transfers' target='_blank'>product-level transfer value</a> is not set."); ?></p>
                        </td>
                        <td scope="row"></td>
                    </tr>
            </thead>
	        <tbody>
                <?php 
                    if(empty($connected_account_results)){
                ?>
                        <tr class="bsd_connect_acc_first_row bsd_connect_acc_id_row" data-crow_index="0">
                            <td>
                                <div class="bsd_stripe_select_wrapper">
                                    <select name="bsd_split_pay_stripe_connect_woo_stripe_connected_account[0]" id="sspscwsca_select_0" class="sspscwsca_select">
                                        <?php
                                        
                                        if (!empty($get_accounts)) {
                                            ?>
                                                <option value=""><?php esc_html_e("Select", 'bsd-split-pay-stripe-connect-woo') ?></option>
                                            <?php
                                            foreach ($get_accounts as $gak) {
                                        ?>
                                                <option value="<?php echo $gak["bsd_account_id"]; ?>" ><?php echo empty($gak["bsd_account_name"]) ? $gak["bsd_account_id"] : $gak["bsd_account_name"]; ?></option>
                                        <?php
                                            }
                                        }
                                        ?>

                                    </select> 
                                </div>
                            </td>

                            <td>

                                    <select name="bsd_spscwt_type[0]" class="bsd_spscwt_type" id="bsd_spscwt_type_0">
                                        <option value="percentage" ><?php echo __("Percentage") ?></option>
                                        <?php 
                                        
                                            if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                                ?>
                                                    <option value="amount" ><?php echo __("Fixed Amount") ?></option>
                                                <?php
                                            }else{
                                                ?>
                                                    <option value="amount"  disabled="true"><?php echo __("Fixed Amount") ?></option>
                                                <?php
                                            }
                                        ?>
                                    </select>
                                    
                                    <?php 
                                        if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                    ?>
                                            <input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_0' name='bsd_split_pay_stripe_connect_woo_transfer_percentage[0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_input "   />

                                            <input type='number' min='0' step=".01" id='bsd_spscwt_amount_0' name='bsd_spscwt_amount[0]' value="" placeholder="e.g. 20" class="bsd_spscwt_amount bsd_hidden"  />
                                    <?php
                                        }else{
                                    ?>
                                            <div class="percentage_wrapper">
                                                <input type='number' min='0' max="100" step="1" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_0' name='bsd_split_pay_stripe_connect_woo_transfer_percentage[0]' value="" placeholder="e.g. 10" class="bsd_spscwtp_input <?php /* echo (empty($bsd_spscwt_type) || $bsd_spscwt_type == "percentage")? "":"bsd_hidden"; */ ?>"   />
                                                
                                            </div>

                                            
                                    <?php
                                        } 
                                    ?>

                                
                                <?php
                                if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) { ?>
                                    <p class="bsd-scsp-helper-text"><?php esc_html_e("For Fixed amount transfers, please" , 'bsd-split-pay-stripe-connect-woo'); ?> <a href="<?php echo esc_url($upgrade_url); ?>"><?php esc_html_e("Upgrade >" , 'bsd-split-pay-stripe-connect-woo'); ?></a>.</p>
                                <?php } ?>

                            </td>

                            <td>

                                    <input type="hidden" name="bsd_connected_acc_action"  value="add">
                                    
                                    <button  class="copy_account_id" data-select_id="sspscwsca_select_0" type="button">
                                        <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/copy-account-id.svg" alt="copy-account-id" title="<?php esc_html_e("Copy Account ID"); ?>" />    
                                    </button>
                                    

                            </td>
                        </tr>
                <?php }else{
                    foreach($connected_account_results as $cark => $carv){
                        if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) {
                            if($cark > 0){
                                continue;
                            }
                        }
                        ?>
                            <tr class="<?php echo ($cark == 0)? "bsd_connect_acc_first_row":""; ?> bsd_connect_acc_id_row" data-crow_index="<?php echo $cark; ?>">
                                <td>
                                    <div class="bsd_stripe_select_wrapper">
                                        <select name="bsd_split_pay_stripe_connect_woo_stripe_connected_account[<?php echo $cark; ?>]" id="sspscwsca_select_<?php echo $cark; ?>" class="sspscwsca_select">
                                            <?php
                                            
                                            if (!empty($get_accounts)) {
                                                ?>
                                                    <option value=""><?php esc_html_e("Select", 'bsd-split-pay-stripe-connect-woo') ?></option>
                                                <?php
                                                foreach ($get_accounts as $gak) {
                                            ?>
                                                    <option value="<?php echo $gak["bsd_account_id"]; ?>" <?php echo ($gak["bsd_account_id"] == $carv["bsd_connected_account_id"])? "selected='selected'":""; ?>><?php echo empty($gak["bsd_account_name"]) ? $gak["bsd_account_id"] : $gak["bsd_account_name"]; ?></option>
                                            <?php
                                                }
                                            }
                                            ?>

                                        </select>
                                        <button  class="copy_account_id" data-select_id="sspscwsca_select_<?php echo $cark; ?>" type="button">
                                            <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/copy-account-id.svg" alt="copy-account-id" title="<?php esc_html_e("Copy Account ID"); ?>" />    
                                        </button>
                                    </div>
                                </td>

                                <td>
                                    <select name="bsd_spscwt_type[<?php echo $cark; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $cark; ?>">
                                        <option value="percentage" <?php echo ("percentage" == $carv["bsd_spscwt_type"])? "selected='selected'":""; ?>><?php echo __("Percentage") ?></option>
                                        <?php 
                                        
                                            if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                                ?>
                                                    <option value="amount" <?php echo ("amount" == $carv["bsd_spscwt_type"])? "selected='selected'":""; ?>><?php echo __("Fixed Amount") ?></option>
                                                <?php
                                            }else{
                                                ?>
                                                    <option value="amount"  disabled="true"><?php echo __("Fixed Amount") ?></option>
                                                <?php
                                            }
                                        ?>
                                    </select>
                                    
                                    <?php 
                                        if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                    ?>
                                            <input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $cark; ?>' name='bsd_split_pay_stripe_connect_woo_transfer_percentage[<?php echo $cark; ?>]' value="<?php echo $carv["bsd_spscwt_percentage_amount"]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ("amount" == $carv["bsd_spscwt_type"])? "bsd_hidden":""; ?>"   />

                                            <input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $cark; ?>' name='bsd_spscwt_amount[<?php echo $cark; ?>]' value="<?php echo $carv["bsd_spscwt_percentage_amount"]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ("percentage" == $carv["bsd_spscwt_type"])? "bsd_hidden":""; ?>"  />
                                    <?php
                                        }else{
                                    ?>
                                            <div class="percentage_wrapper">
                                                <input type='number' min='0' max="100" step="1" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $cark; ?>' name='bsd_split_pay_stripe_connect_woo_transfer_percentage[<?php echo $cark; ?>]' value="<?php echo $carv["bsd_spscwt_percentage_amount"]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input"   />
                                                
                                            </div>

                                            
                                    <?php
                                        } 
                                    ?>


                                    
                                    <?php
                                    if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) { ?>
                                        <p class="bsd-scsp-helper-text"><?php esc_html_e("For Fixed amount transfers, please" , 'bsd-split-pay-stripe-connect-woo'); ?> <a href="<?php echo esc_url($upgrade_url); ?>"><?php esc_html_e("Upgrade >" , 'bsd-split-pay-stripe-connect-woo'); ?></a>.</p>
                                    <?php } ?>

                                </td>

                                <td>
                                        <input type="hidden" name="bsd_connected_acc_primary_id[<?php echo $cark; ?>]"  value="<?php echo $carv["bsd_connected_id"]; ?>" class="bsd_connected_acc_primary_id">
                                        
                                        
                                        
                                        <?php 
                                            if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                                ?>
                                                    
                                                    <?php 
                                                        if($cark != 0){
                                                            ?>
                                                                <button class="remove_account" data-select_row_id="<?php echo $cark; ?>" type="button">
                                                                    <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/remove-account-id.png" alt="remove-account-id" title="<?php esc_html_e("Remove account"); ?>" />    
                                                                </button>
                                                            <?php
                                                        }
                                                    ?>
                                                <?php
                                            }
                                        ?>

                                        
                                </td>
                            </tr>
                        <?php
                    }
                    
                } ?>

            <?php 
                if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
            ?>
                <tr>
                    <td colspan="3">
                        <button  class="add_new_account" type="button">
                            <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/add-new-account-id.png" alt="add-new-account-id" title="<?php esc_html_e("Add new account"); ?>" />   
                            <?php esc_html_e("Add new account"); ?>
                        </button>
                        
                    </td>
                </tr>
            <?php 
                }else{
                    ?>
                        <tr class=" multi-account-upgrade-row disabled">
                            <td>
                                <div class="bsd_stripe_select_wrapper">
                                    
                                    <span class="select2 select2-container select2-container--default" dir="ltr" data-select2-id="4" style="width: 205.6px;">
                                    <span class="selection">
                                        <span class="select2-selection select2-selection--single" role="combobox" aria-haspopup="true" aria-expanded="false" tabindex="0" aria-disabled="false" aria-labelledby="select2-sspscwsca_select_1-container">
                                        <span class="select2-selection__rendered" id="select2-sspscwsca_select_1-container" role="textbox" aria-readonly="true" title="">
                                        <span class="select2-selection__clear" title="Remove all items" data-select2-id="6">×</span></span>
                                        <span class="select2-selection__arrow" role="presentation"><b role="presentation"></b></span>
                                        </span>
                                    </span>
                                    <span class="dropdown-wrapper" aria-hidden="true"></span></span>
                                    <button class="copy_account_id" type="button">
                                        <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/copy-account-id.svg" alt="copy-account-id" title="<?php esc_html_e("Copy Account ID"); ?>" />       
                                    </button>
                                </div>
                            </td>
                            <td>
                                <select class="bsd_spscwt_type">
                                    <option value="percentage">Percentage</option>
                                    <option value="amount" selected="selected">Fixed Amount</option>
                                </select>
                                
                                <input type="number" placeholder="e.g. 20" class="bsd_spscwt_amount ">
                                
								
                            </td>
                            <td>
                                
                                
                                <button class="remove_account" type="button">
                                    <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/remove-account-id.png" alt="remove-account-id" title="<?php esc_html_e("Remove account"); ?>" />      
                                </button>
                            </td>
                        </tr>
                        <tr class="multi-account-upgrade-row text-center">
                            <td colspan="3">
                                <p class="bsd-scsp-helper-text"><?php esc_html_e("To split payments between multiple Stripe accounts, please" , 'bsd-split-pay-stripe-connect-woo'); ?> <a href="<?php echo esc_url($upgrade_url); ?>"><?php esc_html_e("Upgrade >" , 'bsd-split-pay-stripe-connect-woo'); ?></a>.</p>
                            </td>
                        </tr>
                    <?php
                }
            ?>
            </tbody>
        </table>
        
        <input type="hidden" name="bsd_connected_acc_primary_remove_ids" id="bsd_connected_acc_primary_remove_ids" value="" />

        <h2>Additional Options</h2>
        <table class="form-table bsd_trnsfr_shpng_fees_table <?php echo (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())? "can_use_premium_code":""; ?>" role="presentation">
	        <tbody>
                <tr>
                    <td class="bsd_trnsfr_shpng_fees_td">
                        <?php 
                            if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) { ?>
                                <input type='checkbox' id='bsd_trnsfr_shpng_fees' name='bsd_trnsfr_shpng_fees' value="1" class="bsd_trnsfr_shpng_fees" <?php echo ($bsd_trnsfr_shpng_fees == "1")? "checked='true'":""; ?>  />
                                
                            <?php }else{
                                ?>
                                    <input type='checkbox'  disabled  />
                                    
                                <?php
                            } 
                        ?>
                    </td>
                    <td scope="row">
                        <?php echo __("Transfer shipping fees to connected accounts."); ?>
                        <?php 
                            if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) { 
                                ?>
                                    <p class="bsd-scsp-helper-text"><?php esc_html_e("To transfer shipping fees to connected accounts, please" , 'bsd-split-pay-stripe-connect-woo'); ?> <a href="<?php echo esc_url($upgrade_url); ?>"><?php esc_html_e("Upgrade >" , 'bsd-split-pay-stripe-connect-woo'); ?></a>.</p>
                                <?php
                            }
                        ?>
                    </td>
                    
                </tr>
            </tbody>
        </table>
    <?php

	// do_settings_sections('bsd-split-pay-stripe-connect-woo');
	submit_button();

	?>
</div>