<?php

if ( !defined( 'ABSPATH' ) ) {
    exit( 'Sorry!' );
}
global $post, $bsd_sca;
$args = array(
    'taxonomy'   => 'product_cat',
    'orderby'    => 'name',
    'order'      => 'ASC',
    'hide_empty' => false,
);
$product_categories = get_terms( $args );
$upgrade_url = SPP_PLUGIN_UPGRADE_URL;
if ( function_exists( 'bsdwcscsp_fs' ) ) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}
$image_path = SPP_PLUGIN_ASSETS . '/spp-bulk-editor.png';
// 3.8.0 (sc-7214) — bulk transfer edits are overridden for WCFM vendor products
// when the membership tier is the commission source.
$spp_mp_settings_bulk = get_option( 'spp_marketplace_settings', array() );
// 3.8.x walling-off: gate on WCFM actually being PRESENT (stale settings must not
// drive this notice on a non-WCFM store). See MarketplaceRegistry::isActive().
$spp_membership_mode_bulk = class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) && \SplitPay\Core\MarketplaceRegistry::isActive( 'wcfm' ) && is_array( $spp_mp_settings_bulk ) && ($spp_mp_settings_bulk['spp_commission_source'] ?? 'manual') === 'wcfm_membership';
$upgrade_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings-pricing' );
?>
	<section>
		<h1><?php 
echo esc_html__( 'PRO Feature', 'bsd-woo-stripe-connect-split-pay' );
?></h1>
		<p class="bsd-scsp-helper-text bsd-ps-helper-text bigger-text"><?php 
esc_html_e( 'To edit product transfer settings in bulk, please', 'bsd-woo-stripe-connect-split-pay' );
?>
			<a href="<?php 
echo esc_url( $upgrade_url );
?>"><?php 
esc_html_e( 'Upgrade >', 'bsd-woo-stripe-connect-split-pay' );
?></a>.
		</p>
		<p class="bsd-scsp-helper-text bsd-ps-helper-text bigger-text"><?php 
esc_html_e( 'You can find more information about the Bulk Editor in our', 'bsd-woo-stripe-connect-split-pay' );
?>
			<a href="<?php 
echo esc_url( 'https://docs.splitpayplugin.com/features/bulk-editor' );
?>" target="_blank" rel="noopener noreferrer"><?php 
esc_html_e( 'documentation', 'bsd-woo-stripe-connect-split-pay' );
?></a>.
		</p>
	</section>
	<figure class="figure-wrapper">
		<img src="<?php 
echo esc_attr( $image_path );
?>" alt="Blurred example" style="width:100%">
	</figure>
	