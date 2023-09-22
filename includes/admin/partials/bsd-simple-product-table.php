<?php 
if (!defined('ABSPATH')) {
    exit('Sorry!');
}
global  $post, $bsd_sca;
$get_accounts = $bsd_sca->get_stored_accounts();


$upgrade_url = BSD_SCSP_PLUGIN_UPGRADE_URL;

if (function_exists('bsdwcscsp_fs')) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}


$_bsd_spscwt_product_connected_account = get_post_meta($post->ID, '_bsd_spscwt_product_connected_account', true);
                
                
$_bsd_spscwt_product_type = get_post_meta($post->ID, '_bsd_spscwt_product_type', true);

$_stripe_connect_split_pay_transfer_percentage = get_post_meta($post->ID, '_stripe_connect_split_pay_transfer_percentage', true);


$_bsd_spscwt_product_amount = get_post_meta($post->ID, '_bsd_spscwt_product_amount', true);




?>
<div id='stripe_connect_split_pay_product_data' class='panel woocommerce_options_panel'>
    <div class="table-field-main-with-addbtn">
        <div class="table-field-main-max-height">
            <select style="display: none;" id="account_dropdown_html">
                    <?php
                    
                        if (!empty($get_accounts)) {
                    ?>
                            <option value=""><?php esc_html_e("Select", 'bsd-split-pay-stripe-connect-woo') ?></option>
                    <?php
                            foreach ($get_accounts as $gak) {
                    ?>
                                <option value="<?php echo $gak["bsd_account_id"]; ?>"><?php echo empty($gak["bsd_account_name"]) ? $gak["bsd_account_id"] : $gak["bsd_account_name"]; ?></option>
                    <?php
                            }
                        }
                    ?>

                </select> 
            <table class="table-field-main bsd_connect_acc_id_table_simple_prod">
                <?php 
                if(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()){
                    if(!empty($_bsd_spscwt_product_connected_account)){
                        foreach($_bsd_spscwt_product_connected_account as $bspcak => $bspcv){
                            if (!(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code())) {
                                if($bspcak > 0){
                                    continue;
                                }
                            }
                            ?>
                                <tr class="bsd_connect_acc_id_row_simple_prod" data-crow_index="<?php echo $bspcak; ?>">
                                    <td>
                                        <div class="table-field-row-cover">
                                            <div class="table-field-row table-field-row-1">
                                                <div class="table-field-label">
                                                    <span class="table-field-label-th">Connected Stripe Account ID</span>
                                                    
                                                </div>
                                                <div class="table-field-row-inner">
                                                    <div class="table-field-col-12">
                                                        <select name="_bsd_spscwt_product_connected_account[<?php echo $bspcak; ?>]" id="sspscwsca_select_<?php echo $bspcak; ?>" class="sspscwsca_select">
                                                                <?php
                                                                
                                                                if (!empty($get_accounts)) {
                                                                    ?>
                                                                        <option value=""><?php esc_html_e("Select", 'bsd-split-pay-stripe-connect-woo') ?></option>
                                                                    <?php
                                                                    foreach ($get_accounts as $gak) {
                                                                ?>
                                                                        <option value="<?php echo $gak["bsd_account_id"]; ?>" <?php echo ($gak["bsd_account_id"] == $bspcv)? "selected='selected'":""; ?>><?php echo empty($gak["bsd_account_name"]) ? $gak["bsd_account_id"] : $gak["bsd_account_name"]; ?></option>
                                                                <?php
                                                                    }
                                                                }
                                                                ?>

                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="table-icon">
                                                    <button class="copy_account_id round-icon-del-copy round-icon-copy" type="button" data-select_id="sspscwsca_select_<?php echo $bspcak; ?>">
                                                        <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/copy-account-id.svg" alt="copy-account-id" title="<?php esc_html_e("Copy Account ID"); ?>">    
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="table-field-row table-field-row-2">
                                                <div class="table-field-label">
                                                    <span class="table-field-label-th">Product-Specific Transfer Amount</span>
                                                    <p class="bsd-scsp-helper-text"> Overrides the <a href="<?php echo admin_url('admin.php?page=bsd-split-pay-stripe-connect-woo-account') ?>" target="_blank">Global Transfer Value</a> settings. </p>
                                                </div>
                                                <div class="table-field-row-inner">
                                                    <div class="table-field-col-6">
                                                        <select name="_bsd_spscwt_product_type[<?php echo $bspcak; ?>]" class="bsd_spscwt_type" id="bsd_spscwt_type_<?php echo $bspcak; ?>">
                                                            <option value="percentage" <?php echo ("percentage" == $_bsd_spscwt_product_type[$bspcak])? "selected='selected'":""; ?>><?php echo __("Percentage") ?></option>
                                                            <?php 
                                                                if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                                                    ?>
                                                                        <option value="amount" <?php echo ("amount" == $_bsd_spscwt_product_type[$bspcak])? "selected='selected'":""; ?>><?php echo __("Fixed Amount") ?></option>
                                                                    <?php
                                                                }else{
                                                                    ?>
                                                                        <option value="amount"  disabled="true"><?php echo __("Fixed Amount") ?></option>
                                                                    <?php
                                                                }
                                                            ?>
                                                        </select>
                                                    </div>
                                                    <div class="table-field-col-6">
                                                        <?php 
                                                            if (\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()) {
                                                        ?>
                                                            <input type='number' min='0' max="100" step=".01" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $bspcak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $bspcak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[$bspcak]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input <?php echo ("amount" == $_bsd_spscwt_product_type[$bspcak])? "bsd_hidden":""; ?>"   />
                                                            
                                                            <input type='number' min='0' step=".01" id='bsd_spscwt_amount_<?php echo $bspcak; ?>' name='_bsd_spscwt_product_amount[<?php echo $bspcak; ?>]' value="<?php echo $_bsd_spscwt_product_amount[$bspcak]; ?>" placeholder="e.g. 20" class="bsd_spscwt_amount <?php echo ("percentage" == $_bsd_spscwt_product_type[$bspcak])? "bsd_hidden":""; ?>"  />
                                                        <?php
                                                            }else{
                                                                ?>      
                                                                    <input type='number' min='0' max="100" step="1" id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php echo $bspcak; ?>' name='_stripe_connect_split_pay_transfer_percentage[<?php echo $bspcak; ?>]' value="<?php echo $_stripe_connect_split_pay_transfer_percentage[$bspcak]; ?>" placeholder="e.g. 10" class="bsd_spscwtp_input"   />                                                                       
                                                                <?php
                                                            }
                                                        ?>
                                                        
                                                    </div>
                                                </div>
                                                <div class="table-icon">
                                                    <button class="remove_account round-icon-del-copy round-icon-del" data-select_row_id="<?php echo $bspcak; ?>" type="button">
                                                        <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/remove-account-id.png" alt="remove-account-id" title="Remove account">    
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php
                        }
                    }
                }else{
                    ?>
                        <table class="table-field-main bsd_connect_acc_id_table_simple_prod ">
                            <tbody>
                                <tr class="bsd_connect_acc_id_row_simple_prod disabled" >
                                    <td>
                                        <div class="table-field-row-cover">
                                            <div class="table-field-row table-field-row-1">
                                                <div class="table-field-label">
                                                    <span class="table-field-label-th">Connected Stripe Account ID</span>
                                                </div>
                                                <div class="table-field-row-inner">
                                                    <div class="table-field-col-12">
                                                        
                                                        <span class="select2 select2-container select2-container--default" dir="ltr" style="width: auto;">
                                                            <span class="selection">
                                                                <span class="select2-selection select2-selection--single" aria-haspopup="true" aria-expanded="false" tabindex="0" aria-labelledby="select2-sspscwsca_select_0-container" role="combobox">
                                                                    <span class="select2-selection__rendered" id="select2-sspscwsca_select_0-container" role="textbox" aria-readonly="true" title="">
                                                                        <span class="select2-selection__clear">×</span></span>
                                                                            <span class="select2-selection__arrow" role="presentation">
                                                                                <b role="presentation"></b>
                                                                            </span>
                                                                        </span>
                                                                    </span>
                                                                <span class="dropdown-wrapper" aria-hidden="true"></span>
                                                            </span>
                                                    </div>
                                                </div>
                                                <div class="table-icon">
                                                    <button class="copy_account_id round-icon-del-copy round-icon-copy" type="button" data-select_id="sspscwsca_select_0">
                                                    <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/copy-account-id.svg" alt="copy-account-id" title="Copy Account ID">    
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="table-field-row table-field-row-2">
                                                <div class="table-field-label">
                                                    <span class="table-field-label-th">Product-Specific Transfer Amount</span>
                                                    <p class="bsd-scsp-helper-text"> Overrides the <a href="/wp-admin/admin.php?page=bsd-split-pay-stripe-connect-woo-account" target="_blank">Global Transfer Value</a> settings. </p>
                                                </div>
                                                <div class="table-field-row-inner">
                                                    <div class="table-field-col-6">
                                                        <select class="bsd_spscwt_type" id="bsd_spscwt_type_0">
                                                            <option value="percentage" disabled="true">Percentage</option>
                                                            <option value="amount" disabled="true">Fixed Amount</option>
                                                        </select>
                                                    </div>
                                                    <div class="table-field-col-6">
                                                        <input type="number" min="0" max="100" step="1" value="" placeholder="e.g. 10" class="bsd_spscwtp_input">                                                                       
                                                    </div>
                                                </div>
                                                <div class="table-icon">
                                                    <button class="remove_account round-icon-del-copy round-icon-del" data-select_row_id="0" type="button">
                                                    <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/remove-account-id.png" alt="remove-account-id" title="Remove account">    
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>

                                <tr class="multi-account-upgrade-row text-center">
                                    <td colspan="3">
                                        <p class="bsd-scsp-helper-text bsd-ps-helper-text"><?php esc_html_e("To split product-specific payments between multiple Stripe accounts, please" , 'bsd-split-pay-stripe-connect-woo'); ?> <a href="<?php echo esc_url($upgrade_url); ?>"><?php esc_html_e("Upgrade >" , 'bsd-split-pay-stripe-connect-woo'); ?></a>.</p>
                                    </td>
                                </tr>
                                
                            </tbody>
                        </table>

                       
                    <?php
                }
                    
                ?>

                
                
            </table>
        </div>
        <div class="table-field-btn-row">
            <?php 
                if(\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code()){
                    ?>
                        <button class="add_new_account_for_prod table-field-btn-addnew" type="button">
                            <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/add-new-account-id.png" alt="add-new-account-id" title="Add new account">   
                            Add new account                                
                        </button>
                    <?php
                }else{
                    ?>
                    <button class="add_new_account_for_prod table-field-btn-addnew disabled" type="button">
                        <img src="<?php echo BSD_SCSP_PLUGIN_URI; ?>assets/add-new-account-id.png" alt="add-new-account-id" title="Add new account">   
                        Add new account                                
                    </button>
                <?php
                }
            ?>
            
        </div>
    </div>
</div>