<?php

// phpcs:ignoreFile
defined( 'ABSPATH' ) || exit;
$upgrade_url = SPP_PLUGIN_UPGRADE_URL;
if ( function_exists( 'bsdwcscsp_fs' ) ) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}
$text = sprintf( 
    /* translators: 1: opening documentation link tag, 2: closing link tag. */
    esc_html__( 'You can onboard Vendors in the Stripe Dashboard. If you want to onboard Vendors through your WordPress site, please configure the settings below. Read our %1$sdocumentation%2$s for details.', 'bsd-woo-stripe-connect-split-pay' ),
    '<a href="https://docs.splitpayplugin.com/features/connecting-vendor-stripe-accounts" target="_blank" rel="noopener noreferrer">',
    '</a>'
 );
?>
<div class='bsd-scsp-settings'>
    <input type='hidden' name='tab_name' value='vendor_onboarding'>
	<?php 
settings_fields( 'spp_vendor_options' );
$_spp_is_premium = function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
if ( !$_spp_is_premium ) {
    $_spp_upgrade = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings-pricing' );
    ?>
		<section style="max-width:700px;">
			<h2><?php 
    esc_html_e( 'PRO Feature', 'bsd-woo-stripe-connect-split-pay' );
    ?></h2>
			<p>
				<?php 
    printf( 
        /* translators: 1: opening upgrade link tag, 2: closing link tag. */
        esc_html__( 'To configure Vendor Onboarding through your WordPress site, please %1$sUpgrade >%2$s', 'bsd-woo-stripe-connect-split-pay' ),
        '<a href="' . esc_url( $_spp_upgrade ) . '">',
        '</a>'
     );
    ?>
			</p>
			<p>
				<?php 
    esc_html_e( 'You can also onboard Vendors directly in the', 'bsd-woo-stripe-connect-split-pay' );
    ?> <a href="https://dashboard.stripe.com/connect/accounts/overview" target="_blank" rel="noopener noreferrer"><?php 
    esc_html_e( 'Stripe Dashboard', 'bsd-woo-stripe-connect-split-pay' );
    ?></a>.
			</p>
		</section>
	<?php 
}
echo '<p>' . wp_kses_post( $text ) . ' </p>';
// 3.7.5: prominent active-mode badge — vendors onboarded here are created
// in this Stripe mode, and only same-mode accounts are usable for transfers.
global $bsd_sca;
if ( !empty( $bsd_sca ) ) {
    echo '<p style="margin:10px 0 4px;">' . $bsd_sca->mode_badge() . ' <span style="color:#555;font-size:12px;">' . esc_html__( 'New vendor accounts you onboard here are created in this Stripe mode.', 'bsd-woo-stripe-connect-split-pay' ) . '</span></p>';
}
/** table started */
$spp_has_platform_key = class_exists( '\\SplitPay\\Core\\PlatformDetector' ) && (\SplitPay\Core\PlatformDetector::platformKey( 'test' ) !== '' || \SplitPay\Core\PlatformDetector::platformKey( 'live' ) !== '');
if ( !$spp_has_platform_key ) {
    echo sprintf( 
        /* translators: %s: Split Pay Integrations settings URL. */
        __( "Please <a href='%s'>connect your Stripe Platform account</a>", 'bsd-woo-stripe-connect-split-pay' ),
        admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' )
     );
    return "";
}
?>
	<p style="margin:12px 0 4px;">
		<label for="spp-vendor-connect-shortcode"><strong><?php 
esc_html_e( 'Vendor sign-up shortcode', 'bsd-woo-stripe-connect-split-pay' );
?></strong></label>
		<input type="text" id="spp-vendor-connect-shortcode" class="code" readonly value="[split_pay_vendor_connect]" onclick="this.select();" style="margin-left:8px;width:16em;" />
	</p>
	<p class="description" style="max-width:700px;"><?php 
esc_html_e( 'Put this on any page. Logged-in users get a Connect with Stripe button (only WCFM vendors, if WCFM identity-bound links are on); the Stripe account they create is in the mode shown above and is linked to their WordPress user. Works on Free and PRO.', 'bsd-woo-stripe-connect-split-pay' );
?></p>
	<?php 
$documentation_link = '';
$can_use_premium_code = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
$upgrade_text = sprintf( 
    /* translators: %s: upgrade URL. */
    __( '<a href="%s" target="_blank" rel="noopener noreferrer">Upgrade ></a>', 'bsd-woo-stripe-connect-split-pay' ),
    $upgrade_url
 );
$vendor_onboading = get_option( "vendor_onboading", false );
$enable_title_description = get_option( "enable_title_description", false );
$is_disabled = "";
if ( !$can_use_premium_code ) {
    $is_disabled = "disabled";
}
$settings = [
    'vendor_onboading'         => [
        'label'              => __( 'Enable Vendor Onboarding.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/features/connecting-vendor-stripe-accounts' ) ),
        'checked'            => ( $can_use_premium_code && $vendor_onboading ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'enable_title_description' => [
        'label'              => __( 'Enable Title & Description.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => '',
        'checked'            => ( $can_use_premium_code && $enable_title_description ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => '',
        'is_visible_in_free' => false,
        'class'              => 'show_td_cb_row' . (( !$can_use_premium_code || !$vendor_onboading ? ' bsd_hidden' : '' )),
        'type'               => 'checkbox',
    ],
];
?>
        <div class="form-table sps_connect_accounts">
			<?php 
foreach ( $settings as $key => $setting ) {
    if ( $setting['is_visible_in_free'] ) {
        ?>
                <div class="form-block-row form-block-checkbox-row <?php 
        echo esc_attr( $setting['class'] );
        ?>">
                    <div class="form-block-checkbox">
                        <div class="form-block-checkbox">
                            <input type="checkbox" name="<?php 
        echo esc_attr( $key );
        ?>" id="<?php 
        echo esc_attr( $key );
        ?>"
                                   value="1" <?php 
        echo esc_attr( $setting['checked'] );
        ?>  <?php 
        echo esc_attr( $setting['disabled'] );
        ?>/>
                            <label for="<?php 
        echo esc_attr( $key );
        ?>"><?php 
        echo "{$setting['label']} <i>{$setting['upgrade_text']}</i>";
        ?> </label>
                        </div>
                    </div>
                    <div class="form-block-nots">
						<?php 
        echo wp_kses( $setting['description'], SPP_ALLOWED_HTML_TAGS );
        ?>
                    </div>
                </div>
			<?php 
    }
}
?>
        </div>
        <?php 
?>
    <div class="form-block-submit">
		<?php 
submit_button();
?>
    </div>
</div>
