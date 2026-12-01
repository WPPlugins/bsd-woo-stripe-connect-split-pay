<?php

if ( !defined( 'ABSPATH' ) ) {
    exit( 'Sorry!' );
}
/*
 * Expected scope (audit P1.4 — defensive inits):
 *
 *   $variation   WC_Product (variation) — provided by WooCommerce's
 *                woocommerce_product_after_variable_attributes action,
 *                which is the only legitimate caller of this partial.
 *   $loop        int — variation's index inside the parent's
 *                variations array, supplied by the same action.
 *   $upgrade_url string — Freemius upgrade URL, provided by the
 *                parent class method that include()s this partial.
 *
 * Defaults keep PHPStan + PHP 8.x happy when the file is statically
 * analysed without the parent's call-context. At runtime the action's
 * $variation/$loop always exist, so these defaults are never used.
 */
$variation = $variation ?? null;
$loop = $loop ?? 0;
$upgrade_url = $upgrade_url ?? '';
if ( !$variation instanceof \WP_Post && !is_object( $variation ) ) {
    return;
    // No variation to render against — defensive bail-out.
}
global $bsd_sca;
// 3.7.5: filter vendor accounts to the store's active Stripe mode.
// Null-guarded like the simple-product partial: $bsd_sca is null when the
// bootstrap was gated, and this partial still renders on product screens —
// an unguarded call fataled mid-page (see bsd-simple-product-table.php).
$spp_active_mode = ( !empty( $bsd_sca ) ? $bsd_sca->active_stripe_mode() : '' );
$get_accounts = ( !empty( $bsd_sca ) ? $bsd_sca->get_stored_accounts( $spp_active_mode ) : array() );
$level = 'variable';
$get_accounts = apply_filters( 'spp_get_stored_accounts', $get_accounts, $level );
// V5 (3.8.1): read-only "vendor not yet connected" hint condition for the
// per-variation account dropdown. True when WCFM has flagged this variation or its
// parent product as awaiting the vendor's Stripe connection (_bsd_spp_wcfm_unlinked),
// or when no connected accounts resolve for the store/vendor at all. Purely
// presentational — it never changes the dropdown options, its logic, or the save.
$spp_var_parent_id = ( isset( $variation->post_parent ) && (int) $variation->post_parent > 0 ? (int) $variation->post_parent : 0 );
$spp_vendor_unlinked = '' !== (string) get_post_meta( (int) $variation->ID, '_bsd_spp_wcfm_unlinked', true ) || $spp_var_parent_id > 0 && '' !== (string) get_post_meta( $spp_var_parent_id, '_bsd_spp_wcfm_unlinked', true ) || empty( $get_accounts );
$_bsd_spscwt_product_connected_account = get_post_meta( $variation->ID, '_bsd_spscwt_product_connected_account', true );
$_bsd_spscwt_product_type = get_post_meta( $variation->ID, '_bsd_spscwt_product_type', true );
$_stripe_connect_split_pay_transfer_percentage = get_post_meta( $variation->ID, '_stripe_connect_split_pay_transfer_percentage', true );
$_bsd_spscwt_product_amount = get_post_meta( $variation->ID, '_bsd_spscwt_product_amount', true );
/* shipping */
$_bsd_spscwt_shipping_type = get_post_meta( $variation->ID, '_bsd_spscwt_shipping_type', true );
$_bsd_prod_shipping_percentage = get_post_meta( $variation->ID, '_bsd_prod_shipping_percentage', true );
$_bsd_prod_shipping_amount = get_post_meta( $variation->ID, '_bsd_prod_shipping_amount', true );
/*
 * 3.8.0 (sc-7214 #14): the variation save handler delete_post_meta()s a SUBSET
 * of these keys (e.g. the shipping/type key when empty) while the connected
 * account survives, so get_post_meta(...,true) returns '' (string) for the
 * deleted ones. Indexing a string by [row] = "array offset on string" / an
 * undefined-key notice. Normalise each parallel meta to an array up front
 * (mirroring the simple partial) so every [$bspcak] lookup is safe.
 */
if ( !is_array( $_bsd_spscwt_product_connected_account ) ) {
    $_bsd_spscwt_product_connected_account = array();
}
if ( !is_array( $_bsd_spscwt_product_type ) ) {
    $_bsd_spscwt_product_type = array();
}
if ( !is_array( $_stripe_connect_split_pay_transfer_percentage ) ) {
    $_stripe_connect_split_pay_transfer_percentage = array();
}
if ( !is_array( $_bsd_spscwt_product_amount ) ) {
    $_bsd_spscwt_product_amount = array();
}
if ( !is_array( $_bsd_spscwt_shipping_type ) ) {
    $_bsd_spscwt_shipping_type = array();
}
if ( !is_array( $_bsd_prod_shipping_percentage ) ) {
    $_bsd_prod_shipping_percentage = array();
}
if ( !is_array( $_bsd_prod_shipping_amount ) ) {
    $_bsd_prod_shipping_amount = array();
}
// 3.8.0 (sc-7214 #8): in WCFM membership-commission mode the per-variation manual
// % is overridden at order time, so render it read-only with a pointer tooltip.
$spp_mp_settings = get_option( 'spp_marketplace_settings', array() );
// 3.8.x walling-off: only lock when WCFM is actually PRESENT — stale settings on a
// now-vanilla / Dokan store must not drive this lock. See MarketplaceRegistry::isActive().
$spp_membership_lock = class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) && \SplitPay\Core\MarketplaceRegistry::isActive( 'wcfm' ) && is_array( $spp_mp_settings ) && ($spp_mp_settings['spp_commission_source'] ?? 'manual') === 'wcfm_membership' && function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
$spp_membership_help = esc_attr__( "Managed by the vendor's WCFM membership tier — change it under Integrations → Marketplaces.", 'bsd-woo-stripe-connect-split-pay' );
/*
 * V10 (3.8.1): render a clear "Split Pay" section header at the top of this
 * variation's SPP fields so they are visually separated from adjacent WCFM (or
 * other extension) variation fields. Emitted before the tier gate so it appears
 * for every tier. Presentational only.
 */
?>
<div class="spp-variation-section-divider" style="margin:14px 0 6px;padding-top:10px;border-top:1px solid #dcdcde;">
	<span style="display:inline-block;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#2271b1;"><?php 
esc_html_e( 'Split Pay', 'bsd-woo-stripe-connect-split-pay' );
?></span>
</div>
<?php 
?>
	<div class="table-field-main-with-addbtn">
		<div class="table-field-main-max-height">
			<table class="table-field-main bsd_connect_acc_id_table_simple_prod ">
				<tbody>
				<tr class="bsd_connect_acc_id_row_simple_prod disabled">
					<td>
						<div class="table-field-row-cover">
							<div class="table-field-row table-field-row-1">
								<div class="table-field-label">
									<span class="table-field-label-th"><?php 
esc_html_e( 'Connected Stripe Account ID', 'bsd-woo-stripe-connect-split-pay' );
?></span>
								</div>
								<div class="table-field-row-inner">
									<div class="table-field-col-12">
											
											<span class="select2 select2-container select2-container--default" dir="ltr"
													style="width: auto;">
												<span class="selection">
													<span class="select2-selection select2-selection--single"
															aria-haspopup="true" aria-expanded="false" tabindex="0"
															aria-labelledby="select2-sspscwsca_select_var<?php 
echo (int) $variation->ID;
?>-container"
															role="combobox">
														<span class="select2-selection__rendered"
																id="select2-sspscwsca_select_var<?php 
echo (int) $variation->ID;
?>-container" role="textbox"
																aria-readonly="true" title="">
															<span class="select2-selection__clear">×</span></span>
																<span class="select2-selection__arrow"
																		role="presentation">
																	<b role="presentation"></b>
																</span>
															</span>
														</span>
													<span class="dropdown-wrapper" aria-hidden="true"></span>
												</span>
									</div>
								</div>
								<div class="table-icon">
									<button class="copy_account_id round-icon-del-copy round-icon-copy" type="button"
											data-select_id="sspscwsca_select_var<?php 
echo (int) $variation->ID;
?>">
										<img src="<?php 
echo esc_url( SPP_PLUGIN_URI );
?>assets/copy-account-id.svg"
											alt="copy-account-id" title="<?php 
esc_attr_e( 'Copy Account ID', 'bsd-woo-stripe-connect-split-pay' );
?>">
									</button>
								</div>
							</div>
							<div class="table-field-row table-field-row-2">
								<div class="table-field-label">
									<span class="table-field-label-th"><?php 
esc_html_e( 'Product-Specific Transfer Amount', 'bsd-woo-stripe-connect-split-pay' );
?></span>
									<p class="bsd-scsp-helper-text"><?php 
/* translators: 1: opening link tag, 2: closing link tag. */
printf( esc_html__( 'Overrides the %1$s global transfer value%2$s settings.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-account' ) ) . '" target="_blank" rel="noopener noreferrer">', '</a>' );
?></p>
								</div>
								<div class="table-field-row-inner">
									<div class="table-field-col-6">
										<select class="bsd_spscwt_type" id="bsd_spscwt_type_var<?php 
echo (int) $variation->ID;
?>">
											<option value="percentage" disabled="true"><?php 
esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
?></option>
											<option value="amount" disabled="true"><?php 
esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
?></option>
										</select>
									</div>
									<div class="table-field-col-6">
										<input type="number" min="0" max="100" step="1" value="" placeholder="e.g. 10"
												class="bsd_spscwtp_input">
									</div>
								</div>
							</div>
							<div class="table-field-row table-field-row-3">
								<div class="table-field-label">
									<span class="table-field-label-th"><?php 
esc_html_e( 'Product-Specific Shipping Transfer Value', 'bsd-woo-stripe-connect-split-pay' );
?></span>
									<p class="bsd-scsp-helper-text"><?php 
/* translators: 1: opening link tag, 2: closing link tag. */
printf( esc_html__( 'Overrides the %1$s global shipping transfer value%2$s settings.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-account' ) ) . '" target="_blank" rel="noopener noreferrer">', '</a>' );
?></p>
									<p class="bsd-scsp-helper-text"><?php 
esc_html_e( "Percentage of THIS product's share of the order's shipping charge. Split Pay divides the order's shipping total across the order's items by quantity (shipping total ÷ total items × this line's quantity), then applies your percentage to that share. On an order supplied entirely by one vendor, 100% pays the full shipping charge; on a mixed order, each product routes only its own quantity-weighted share.", 'bsd-woo-stripe-connect-split-pay' );
?></p>
								</div>
								<div class="table-field-row-inner">
									<div class="table-field-col-6">
										<select class="bsd_spscwt_shipping_type" id="bsd_spscwt_shipping_type_var<?php 
echo (int) $variation->ID;
?>">
											<option value="percentage" disabled="true"><?php 
esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
?></option>
											<option value="amount" disabled="true"><?php 
esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
?></option>
										</select>
									</div>
									<div class="table-field-col-6">
										<input type="number" min="0" max="100" step="1" value="" placeholder="e.g. 10"
												class="bsd_spscwtp_shipping_input">
									</div>
								</div>
								<div class="table-icon">
									<button class="remove_account round-icon-del-copy round-icon-del"
											data-select_row_id="0" type="button">
										<img src="<?php 
echo esc_url( SPP_PLUGIN_URI );
?>assets/remove-account-id.png"
											alt="remove-account-id" title="<?php 
esc_attr_e( 'Remove account', 'bsd-woo-stripe-connect-split-pay' );
?>">
									</button>
								</div>
							</div>
						</div>
					</td>
				</tr>

				<tr class="multi-account-upgrade-row text-center">
					<td colspan="3">
						<p class="bsd-scsp-helper-text bsd-ps-helper-text"><?php 
esc_html_e( 'To split product-specific payments between multiple Stripe accounts, please', 'bsd-woo-stripe-connect-split-pay' );
?>
							<a href="<?php 
echo esc_url( $upgrade_url );
?>"><?php 
esc_html_e( 'Upgrade >', 'bsd-woo-stripe-connect-split-pay' );
?></a>.
						</p>
					</td>
				</tr>

				</tbody>
			</table>
		</div>
	</div>

	