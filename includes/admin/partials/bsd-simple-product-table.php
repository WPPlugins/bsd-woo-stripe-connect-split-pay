<?php

if ( !defined( 'ABSPATH' ) ) {
    exit( 'Sorry!' );
}
global $post, $bsd_sca;
/*
 * 3.8.0 (sc-7214 #1/#7 — "duplicate settings areas on single products"):
 * the product-level SIMPLE account table is INERT for a VARIABLE product —
 * a variable product's transfers are driven entirely by the per-variation
 * Split Pay panels (the only place WCOrderAdapter reads variation split meta).
 * When the SPP tab is opted into variable products (Dokan / any
 * spp_product_data_tab_classes => show_if_variable filter), the always-present
 * simple-panel markup would otherwise co-render WITH the per-variation panels,
 * giving the merchant two settings areas for one product (and duplicate ids).
 *
 * So for a variable product we SELF-SUPPRESS the account-entry table and show a
 * single explanatory pointer to the Variations tab. The panel container, its
 * form-presence marker, and the marketplace/recovery extension point still
 * render (the tab targets the container; the Dokan supplier field + the
 * per-product recovery tool hook into it and ARE valid product-level controls).
 */
$spp_product_for_type = ( function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null );
$spp_is_variable_product = ( is_object( $spp_product_for_type ) && method_exists( $spp_product_for_type, 'is_type' ) ? (bool) $spp_product_for_type->is_type( 'variable' ) : false );
// 3.7.5: only offer vendor accounts connected in the store's active Stripe
// mode (plus legacy/undetected) so a live store can't pick a test account.
// $bsd_sca is null when the plugin bootstrap was gated (bsd_scsp_check_requirements)
// — this partial still renders on product screens, and an unguarded call here
// FATALED mid-page, truncating the admin footer and killing WooCommerce's media
// chooser as collateral (reported on a Payment-Plugins-only site, 2026-07). Degrade to an empty panel instead.
$spp_active_mode = ( !empty( $bsd_sca ) ? $bsd_sca->active_stripe_mode() : '' );
$get_accounts = ( !empty( $bsd_sca ) ? $bsd_sca->get_stored_accounts( $spp_active_mode ) : array() );
$level = 'product';
$get_accounts = apply_filters( 'spp_get_stored_accounts', $get_accounts, $level );
// V5 (3.8.1): read-only "vendor not yet connected" hint condition, shown next to
// an EMPTY connected-account dropdown (the simple-product row below and the
// variable product-level card). True when WCFM has flagged this product as
// awaiting its vendor's Stripe connection (_bsd_spp_wcfm_unlinked), or when no
// connected accounts resolve for the store/vendor at all. Purely presentational —
// it never changes the dropdown options, the dropdown logic, or the save path.
$spp_vendor_unlinked = '' !== (string) get_post_meta( (int) $post->ID, '_bsd_spp_wcfm_unlinked', true ) || empty( $get_accounts );
$upgrade_url = SPP_PLUGIN_UPGRADE_URL;
if ( function_exists( 'bsdwcscsp_fs' ) ) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}
// 3.8.0 (sc-7214 #8 — no double dipping): when commission is sourced from the
// vendor's WCFM membership tier, the per-product manual % is resolved + overridden
// at order time, so render it READ-ONLY here (with a pointer to the Marketplaces
// settings) instead of letting an operator set a value that silently won't apply.
$spp_mp_settings = get_option( 'spp_marketplace_settings', array() );
// 3.8.x walling-off: gate on WCFM actually being PRESENT. A stale 'wcfm_membership'
// commission source left in spp_marketplace_settings after WCFM is deactivated must
// NOT lock this field on a now-vanilla (or Dokan) store. See MarketplaceRegistry::isActive().
$spp_wcfm_active = class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) && \SplitPay\Core\MarketplaceRegistry::isActive( 'wcfm' );
$spp_membership_mode = $spp_wcfm_active && is_array( $spp_mp_settings ) && ($spp_mp_settings['spp_commission_source'] ?? 'manual') === 'wcfm_membership';
$spp_is_premium = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
$spp_membership_lock = $spp_membership_mode && $spp_is_premium;
$spp_membership_help = esc_attr__( "Managed by the vendor's WCFM membership tier — change it under Integrations → Marketplaces.", 'bsd-woo-stripe-connect-split-pay' );
$_bsd_spscwt_product_connected_account = get_post_meta( $post->ID, '_bsd_spscwt_product_connected_account', true );
$_bsd_spscwt_product_type = get_post_meta( $post->ID, '_bsd_spscwt_product_type', true );
$_stripe_connect_split_pay_transfer_percentage = get_post_meta( $post->ID, '_stripe_connect_split_pay_transfer_percentage', true );
$_bsd_spscwt_product_amount = get_post_meta( $post->ID, '_bsd_spscwt_product_amount', true );
$_bsd_spscwt_shipping_type = get_post_meta( $post->ID, '_bsd_spscwt_shipping_type', true );
$_bsd_prod_shipping_percentage = get_post_meta( $post->ID, '_bsd_prod_shipping_percentage', true );
$_bsd_spscwt_shipping_amount = get_post_meta( $post->ID, '_bsd_spscwt_shipping_amount', true );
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
if ( !is_array( $_bsd_spscwt_shipping_amount ) ) {
    $_bsd_spscwt_shipping_amount = array();
}
?>
<div id='stripe_connect_split_pay_product_data' class='panel woocommerce_options_panel'>
	<?php 
/*
 * 3.7.4 form-presence marker (sc-7216 — product-save erasure regression).
 *
 * Every save handler in this plugin (legacy bsd_product_data_fields_save +
 * namespaced WooCommerceIntegration::saveProductDataFields) MUST short-circuit
 * when this marker is absent from $_POST. Pre-3.7.4, both handlers fired on
 * every WooCommerce product save and unconditionally overwrote / deleted the
 * SPP meta keys based on whether $_POST carried the SPP fields — which it
 * doesn't when the SPP tab isn't rendered (variable products' parent save,
 * max_input_vars truncation on large forms, JS render failure, or any
 * third-party plugin doing a programmatic wp_update_post / WC REST save).
 *
 * The marker is the unambiguous signal that the SPP product-tab partial
 * actually rendered and the user actually saw + interacted with our fields.
 * If the marker is missing, the SPP meta is left alone — no writes, no
 * deletes, no empty arrays, no data loss.
 *
 * An intentional "clear all rows" workflow still works: the marker is
 * present, the row arrays come through as empty, and the handlers
 * intentionally clear the meta.
 */
?>
	<input type="hidden" name="bsd_spp_product_tab_rendered" value="1" />
	<input type="hidden" name="bsd_spp_product_settings_generation" value="<?php 
echo esc_attr( ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read' ) ? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_generation_read() : '' ) );
?>" />
	<input type="hidden" name="bsd_spp_product_accounts_touched" value="0" />
	<?php 
if ( $spp_membership_lock ) {
    ?>
		<p class="spp-membership-note" style="margin:0 0 12px;padding:8px 12px;background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;font-size:12.5px;color:#0a4b78">
			<?php 
    printf( 
        /* translators: 1: opening link tag, 2: closing link tag. */
        esc_html__( 'Commission is sourced from each vendor\'s WCFM membership tier, so the per-product transfer %% below is read-only and resolved automatically at order time. Shipping transfers are separate — the tier doesn\'t touch them, so set them as usual. %1$sManage tiers%2$s.', 'bsd-woo-stripe-connect-split-pay' ),
        '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' ) ) . '">',
        '</a>'
     );
    ?>
		</p>
	<?php 
}
?>
	<?php 
if ( $spp_is_variable_product ) {
    ?>
		<?php 
    /*
     * 3.8.0 (sc-7214 #1/#7): the product-level SIMPLE account table stays
     * suppressed for a variable product (the per-variation panels drive
     * transfers, and the runtime reads per-variation meta only).
     *
     * V11 (3.8.1): a merchant can now set the split ONCE here, at the product
     * level, and have it applied to every variation. This is a SAVE-TIME
     * COPY-DOWN convenience ONLY — the values below persist under DEDICATED
     * _bsd_spp_varlevel_* meta (never the per-variation runtime keys), and on
     * product save WooCommerceIntegration::applyVariableProductLevelDefaults()
     * copies them into each variation that has NO connected account of its own.
     * The runtime transfer/money path is untouched: it still reads only the
     * per-variation meta, which simply arrives pre-populated. A variation
     * configured individually under the Variations tab always keeps its own
     * values and is never overwritten.
     *
     * This card is visible wherever the Split Pay tab is exposed for variable
     * products (e.g. the Dokan adapter / any spp_product_data_tab_classes filter
     * adding show_if_variable). Where it is not exposed the whole branch is
     * inert DOM and every variable product is configured per-variation exactly
     * as before.
     */
    $spp_vl_account = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_connected_account', true );
    $spp_vl_type = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_type', true );
    $spp_vl_pct = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_transfer_percentage', true );
    $spp_vl_amount = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_amount', true );
    $spp_vl_ship_type = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_shipping_type', true );
    $spp_vl_ship_pct = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_shipping_percentage', true );
    $spp_vl_ship_amt = (string) get_post_meta( (int) $post->ID, '_bsd_spp_varlevel_shipping_amount', true );
    ?>
		<?php 
    if ( $spp_is_premium ) {
        ?>
			<p class="spp-variable-product-note" style="margin:0 0 12px;padding:10px 12px;background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;font-size:12.5px;color:#0a4b78">
				<?php 
        esc_html_e( 'Set Split Pay once here to apply it to every variation of this product. It is copied to each variation when you save. Any variation you configure individually under the Variations tab keeps its own settings and is never overwritten.', 'bsd-woo-stripe-connect-split-pay' );
        ?>
			</p>
			<div class="table-field-main-with-addbtn spp-varlevel-card">
				<div class="table-field-main-max-height">
					<?php 
        // 3.8.1 (V11): the product-level card is a DISTINCT element — its own
        // table class (not the simple-product bsd_connect_acc_id_table_simple_prod)
        // so it is never mistaken for the old inert per-variation duplicate table.
        // It keeps the bsd_connect_acc_id_row_simple_prod ROW class below only for
        // the shared percent/fixed type-toggle JS.
        ?>
					<table class="table-field-main bsd_varlevel_acc_id_table">
						<tr class="bsd_connect_acc_id_row_simple_prod">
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
												<select name="_bsd_spp_varlevel_connected_account" id="bsd_spp_varlevel_connected_account" class="spp_varlevel_account_select" data-spp-readiness-managed="1">
													<option value=""><?php 
        esc_html_e( 'Select', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
													<?php 
        $spp_vl_matched = false;
        if ( !empty( $get_accounts ) ) {
            foreach ( $get_accounts as $gak ) {
                $spp_vl_sel = $gak['bsd_account_id'] == $spp_vl_account;
                $spp_vl_cap = ( class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::recipientCapability( (string) $gak['bsd_account_id'], $spp_active_mode ) : 'unknown' );
                $spp_vl_label = ( empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name'] );
                if ( 'inactive' === $spp_vl_cap ) {
                    $spp_vl_label .= ( $spp_vl_sel ? __( ' — saved; transfers inactive', 'bsd-woo-stripe-connect-split-pay' ) : __( ' — transfers inactive', 'bsd-woo-stripe-connect-split-pay' ) );
                }
                if ( $spp_vl_sel ) {
                    $spp_vl_matched = true;
                }
                ?>
															<option value="<?php 
                echo esc_attr( $gak['bsd_account_id'] );
                ?>" <?php 
                echo ( $spp_vl_sel ? "selected='selected'" : '' );
                ?> <?php 
                disabled( 'inactive' === $spp_vl_cap && !$spp_vl_sel );
                ?>><?php 
                echo esc_html( $spp_vl_label );
                ?></option>
															<?php 
            }
        }
        // Preserve a saved-but-unsynced / wrong-mode account as a labelled selected option (mirrors the simple-product orphan handling) so a mode switch never silently drops the product-level default.
        if ( !$spp_vl_matched && '' !== $spp_vl_account ) {
            $spp_vl_orphan = ( !empty( $bsd_sca ) ? $bsd_sca->unavailable_account_label( $spp_vl_account, $spp_active_mode ) : $spp_vl_account );
            if ( class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) && 'inactive' === \SplitPay\Core\ReadinessEvaluator::recipientCapability( $spp_vl_account, $spp_active_mode ) ) {
                $spp_vl_orphan .= __( ' — saved; transfers inactive', 'bsd-woo-stripe-connect-split-pay' );
            }
            ?>
														<option value="<?php 
            echo esc_attr( $spp_vl_account );
            ?>" selected="selected"><?php 
            echo esc_html( $spp_vl_orphan );
            ?></option>
														<?php 
        }
        ?>
												</select>
												<?php 
        if ( '' === $spp_vl_account && $spp_vendor_unlinked ) {
            ?>
													<p class="bsd-scsp-helper-text spp-vendor-unlinked-hint"><?php 
            esc_html_e( 'Vendor not yet connected to Stripe — will auto-link on connect.', 'bsd-woo-stripe-connect-split-pay' );
            ?></p>
												<?php 
        }
        ?>
											</div>
										</div>
									</div>
									<div class="table-field-row table-field-row-2">
										<div class="table-field-label">
											<span class="table-field-label-th"><?php 
        esc_html_e( 'Product-Specific Transfer Amount', 'bsd-woo-stripe-connect-split-pay' );
        ?></span>
										<p class="bsd-scsp-helper-text"><?php 
        /* translators: 1: opening link tag, 2: closing link tag. */
        printf( esc_html__( 'Overrides the %1$s Global Transfer Value %2$s settings, for every variation without its own value.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings' ) ) . '" target="_blank" rel="noopener noreferrer">', '</a>' );
        ?></p>
										</div>
										<div class="table-field-row-inner">
											<div class="table-field-col-6">
												<select name="_bsd_spp_varlevel_type" class="bsd_spscwt_type" id="bsd_spp_varlevel_type">
													<option value="percentage" <?php 
        echo ( 'percentage' === $spp_vl_type || '' === $spp_vl_type ? "selected='selected'" : '' );
        ?>><?php 
        esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
													<option value="amount" <?php 
        echo ( 'amount' === $spp_vl_type ? "selected='selected'" : '' );
        ?>><?php 
        esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
												</select>
											</div>
											<div class="table-field-col-6">
												<input type="number" min="0" max="100" step=".01"
														id="bsd_spp_varlevel_transfer_percentage"
														name="_bsd_spp_varlevel_transfer_percentage"
														value="<?php 
        echo esc_attr( $spp_vl_pct );
        ?>"
														placeholder="e.g. 10"
														class="bsd_spscwtp_input<?php 
        echo ( 'amount' === $spp_vl_type ? ' bsd_hidden' : '' );
        ?>"/>
												<input type="number" min="0" step=".01"
														id="bsd_spp_varlevel_amount"
														name="_bsd_spp_varlevel_amount"
														value="<?php 
        echo esc_attr( $spp_vl_amount );
        ?>"
														placeholder="e.g. 20"
														class="bsd_spscwt_amount<?php 
        echo ( 'amount' === $spp_vl_type ? '' : ' bsd_hidden' );
        ?>"/>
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
        printf( esc_html__( 'Overrides the %1$s global shipping transfer value %2$s settings, for every variation without its own value.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings' ) ) . '" target="_blank" rel="noopener noreferrer">', '</a>' );
        ?></p>
											<p class="bsd-scsp-helper-text"><?php 
        esc_html_e( "Percentage of THIS product's share of the order's shipping charge. Split Pay divides the order's shipping total across the order's items by quantity (shipping total ÷ total items × this line's quantity), then applies your percentage to that share. On an order supplied entirely by one vendor, 100% pays the full shipping charge; on a mixed order, each product routes only its own quantity-weighted share.", 'bsd-woo-stripe-connect-split-pay' );
        ?></p>
										</div>
										<div class="table-field-row-inner">
											<div class="table-field-col-6">
												<select name="_bsd_spp_varlevel_shipping_type" class="bsd_spscwt_shipping_type" id="bsd_spp_varlevel_shipping_type">
													<option value="percentage" <?php 
        echo ( 'percentage' === $spp_vl_ship_type || '' === $spp_vl_ship_type ? "selected='selected'" : '' );
        ?>><?php 
        esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
													<option value="amount" <?php 
        echo ( 'amount' === $spp_vl_ship_type ? "selected='selected'" : '' );
        ?>><?php 
        esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
												</select>
											</div>
											<div class="table-field-col-6">
												<input type="number" min="0" max="100" step=".01"
														id="bsd_spp_varlevel_shipping_percentage"
														name="_bsd_spp_varlevel_shipping_percentage"
														value="<?php 
        echo esc_attr( $spp_vl_ship_pct );
        ?>"
														placeholder="e.g. 10"
														class="bsd_spscwtp_shipping_input<?php 
        echo ( 'amount' === $spp_vl_ship_type ? ' bsd_hidden' : '' );
        ?>"/>
												<input type="number" min="0" step=".01"
														id="bsd_spp_varlevel_shipping_amount"
														name="_bsd_spp_varlevel_shipping_amount"
														value="<?php 
        echo esc_attr( $spp_vl_ship_amt );
        ?>"
														placeholder="e.g. 20"
														class="bsd_spscwt_shipping_amount<?php 
        echo ( 'amount' === $spp_vl_ship_type ? '' : ' bsd_hidden' );
        ?>"/>
											</div>
										</div>
									</div>
								</div>
							</td>
						</tr>
					</table>
				</div>
			</div>
		<?php 
    } else {
        ?>
			<p class="spp-variable-product-note" style="margin:0;padding:10px 12px;background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;font-size:12.5px;color:#0a4b78">
				<?php 
        esc_html_e( 'This is a variable product. Configure Split Pay vendors, percentages and amounts on each variation under the Variations tab — those per-variation settings drive the transfers.', 'bsd-woo-stripe-connect-split-pay' );
        ?>
			</p>
		<?php 
    }
    ?>
	<?php 
} else {
    ?>
	<div class="table-field-main-with-addbtn">
		<div class="table-field-main-max-height">
			<select style="display: none;" id="account_dropdown_html">
				<?php 
    if ( !empty( $get_accounts ) ) {
        ?>
					<option value=""><?php 
        esc_html_e( 'Select', 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
					<?php 
        foreach ( $get_accounts as $gak ) {
            $spp_template_cap = ( class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::recipientCapability( (string) $gak['bsd_account_id'], $spp_active_mode ) : 'unknown' );
            $spp_template_label = ( empty( $gak['bsd_account_name'] ) ? $gak['bsd_account_id'] : $gak['bsd_account_name'] );
            if ( 'inactive' === $spp_template_cap ) {
                $spp_template_label .= __( ' — transfers inactive', 'bsd-woo-stripe-connect-split-pay' );
            }
            ?>
						<option value="<?php 
            echo esc_attr( $gak['bsd_account_id'] );
            ?>" <?php 
            disabled( 'inactive' === $spp_template_cap );
            ?>><?php 
            echo esc_html( $spp_template_label );
            ?></option>
						<?php 
        }
    }
    ?>

			</select>
			<table class="table-field-main bsd_connect_acc_id_table_simple_prod">
				<?php 
    // 3.8.0 (sc-7214 #20): free-tier rows render DIRECTLY into the outer
    // .bsd_connect_acc_id_table_simple_prod table — no nested <table>.
    ?>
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

														<span class="select2 select2-container select2-container--default"
																dir="ltr" style="width: auto;">
															<span class="selection">
																<span class="select2-selection select2-selection--single"
																		aria-haspopup="true" aria-expanded="false"
																		tabindex="0"
																		aria-labelledby="select2-sspscwsca_select_simple_disabled-container"
																		role="combobox">
																	<span class="select2-selection__rendered"
																			id="select2-sspscwsca_select_simple_disabled-container"
																			role="textbox" aria-readonly="true" title="">
																		<span class="select2-selection__clear">×</span></span>
																			<span class="select2-selection__arrow"
																					role="presentation">
																				<b role="presentation"></b>
																			</span>
																		</span>
																	</span>
																<span class="dropdown-wrapper"
																		aria-hidden="true"></span>
															</span>
											</div>
										</div>
										<div class="table-icon">
											<button class="copy_account_id round-icon-del-copy round-icon-copy"
													type="button" data-select_id="sspscwsca_select_simple_disabled">
												<img src="<?php 
    echo esc_url( SPP_PLUGIN_URI );
    ?>assets/copy-account-id.svg"
													alt="copy-account-id"
													title="<?php 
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
    esc_html_e( 'Overrides the', 'bsd-woo-stripe-connect-split-pay' );
    ?>
												<a href="<?php 
    echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings' ) );
    ?>"
													target="_blank" rel="noopener noreferrer"><?php 
    esc_html_e( 'Global Transfer Value', 'bsd-woo-stripe-connect-split-pay' );
    ?></a> <?php 
    esc_html_e( 'settings.', 'bsd-woo-stripe-connect-split-pay' );
    ?>
											</p>
										</div>
										<div class="table-field-row-inner">
											<div class="table-field-col-6">
												<select class="bsd_spscwt_type" id="bsd_spscwt_type_simple_disabled">
													<option value="percentage"
															disabled="true"><?php 
    esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
    ?></option>
													<option value="amount"
															disabled="true"><?php 
    esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
    ?></option>
												</select>
											</div>
											<div class="table-field-col-6">
												<input type="number" min="0" max="100" step="1" value=""
														placeholder="e.g. 10" class="bsd_spscwtp_input">
											</div>
										</div>
									</div>
									<div class="table-field-row table-field-row-3">
										<div class="table-field-label">
											<span class="table-field-label-th"><?php 
    esc_html_e( 'Shipping-Specific Transfer Amount', 'bsd-woo-stripe-connect-split-pay' );
    ?></span>
											<p class="bsd-scsp-helper-text"><?php 
    esc_html_e( 'Overrides the', 'bsd-woo-stripe-connect-split-pay' );
    ?>
												<a href="<?php 
    echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-account' ) );
    ?>"
													target="_blank" rel="noopener noreferrer"><?php 
    esc_html_e( 'Global Shipping Transfer Value', 'bsd-woo-stripe-connect-split-pay' );
    ?></a> <?php 
    esc_html_e( 'settings.', 'bsd-woo-stripe-connect-split-pay' );
    ?>
											</p>
											<p class="bsd-scsp-helper-text"><?php 
    esc_html_e( "Percentage of THIS product's share of the order's shipping charge. Split Pay divides the order's shipping total across the order's items by quantity (shipping total ÷ total items × this line's quantity), then applies your percentage to that share. On an order supplied entirely by one vendor, 100% pays the full shipping charge; on a mixed order, each product routes only its own quantity-weighted share.", 'bsd-woo-stripe-connect-split-pay' );
    ?></p>
										</div>

										<div class="table-field-row-inner">
											<div class="table-field-col-6">
												<select class="bsd_spscwt_shipping_type"
														id="bsd_spscwt_shipping_type_simple_disabled">
													<option value="percentage"
															disabled="true"><?php 
    esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' );
    ?></option>
													<option value="amount"
															disabled="true"><?php 
    esc_html_e( 'Fixed Amount', 'bsd-woo-stripe-connect-split-pay' );
    ?></option>
												</select>
											</div>
											<div class="table-field-col-6">
												<input type="number" min="0" max="100" step="1" value=""
														placeholder="e.g. 10" class="bsd_spscwtp_shipping_input">
											</div>
										</div>
										<div class="table-icon">
											<button class="remove_account round-icon-del-copy round-icon-del"
													data-select_row_id="0" type="button">
												<img src="<?php 
    echo esc_url( SPP_PLUGIN_URI );
    ?>assets/remove-account-id.png"
													alt="remove-account-id"
													title="<?php 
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


					<?php 
    ?>


			</table>
		</div>
		<div class="table-field-btn-row">
			<?php 
    ?>
				<button class="add_new_account_for_prod table-field-btn-addnew disabled" type="button">
					<img src="<?php 
    echo esc_url( SPP_PLUGIN_URI );
    ?>assets/add-new-account-id.png" alt="add-new-account-id"
						title="<?php 
    esc_attr_e( 'Add new account', 'bsd-woo-stripe-connect-split-pay' );
    ?>">
					<?php 
    esc_html_e( 'Add new account', 'bsd-woo-stripe-connect-split-pay' );
    ?>
				</button>
				<?php 
    ?>

		</div>
	</div>
	<?php 
}
?>
	<?php 
/**
 * Extension point for marketplace adapters to append product-level Split Pay
 * controls inside this panel (e.g. the Dokan "Supplier Vendor" field). Fires on
 * the SPP product tab only; callers self-gate on their marketplace + premium.
 *
 * @since 3.8.0
 * @param \WP_Post|int $post The product being edited.
 */
do_action( 'spp_after_product_split_pay_fields', $post );
?>
</div>
