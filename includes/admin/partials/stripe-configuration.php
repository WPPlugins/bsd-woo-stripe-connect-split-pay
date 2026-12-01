<?php
// phpcs:ignoreFile
defined( 'ABSPATH' ) || exit;

$woo_stripe_settings_url = admin_url("admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings");

$woocommerce_stripe_settings = get_option( "woocommerce_stripe_settings" );
if(!isset($woocommerce_stripe_settings["enabled"]) || $woocommerce_stripe_settings["enabled"] == "no"){
    ?>
    <div class="bsd-scsp-settings">
        <p>
            <b>
                <?php
					echo sprintf(
						/* translators: %s: WooCommerce Stripe settings URL. */
						__( "Please <a href='%s' target='_blank' rel='noopener noreferrer'>connect Stripe</a> in the WooCommerce Stripe Payment Gateway plugin settings.", 'bsd-woo-stripe-connect-split-pay' ),
						$woo_stripe_settings_url
					);
                ?>
            </b>
        </p>
    </div>
    <?php
    
    return '';
}
$test_mode = $woocommerce_stripe_settings["testmode"];

// Rendering is observation-only. Explicit Check/Sync actions refresh these
// durable snapshots; a page view never contacts Stripe or mutates their TTL.
$spp_wh_test = get_option( 'spp_webhook_health_test', array( 'verdict' => 'unknown' ) );
$spp_wh_test = is_array( $spp_wh_test ) ? $spp_wh_test : array( 'verdict' => 'unknown' );
$spp_wh_live = get_option( 'spp_webhook_health_live', array( 'verdict' => 'unknown' ) );
$spp_wh_live = is_array( $spp_wh_live ) ? $spp_wh_live : array( 'verdict' => 'unknown' );

$upgrade_url = SPP_PLUGIN_UPGRADE_URL;

if ( function_exists( 'bsdwcscsp_fs' ) ) {
	$upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}

$stripe_test_api_public_key      = get_option( "stripe_test_api_public_key", false );
$stripe_test_api_secret_saved    = ! empty( get_option( "stripe_test_api_secret_key", false ) );

$stripe_api_public_key      = get_option( "stripe_api_public_key", false );
$stripe_api_secret_saved    = ! empty( get_option( "stripe_api_secret_key", false ) );
$spp_saved_secret_label     = __( 'Saved', 'bsd-woo-stripe-connect-split-pay' );
if(!empty($stripe_test_api_public_key)){
    // $total_string_length = max(strlen( $stripe_test_api_public_key ) - 70, 15);
    $total_string_length = 10;
    $stripe_test_api_public_key = substr($stripe_test_api_public_key, 0, 10) . str_repeat("*", $total_string_length) . substr($stripe_test_api_public_key, -2) ;
}
if(!empty($stripe_api_public_key)){
    $total_string_length = 10;
    $stripe_api_public_key = substr($stripe_api_public_key, 0, 10) . str_repeat("*", $total_string_length) . substr($stripe_api_public_key, -2) ;
}
if($test_mode == "yes"){
    $stripe_api_keys_link = "https://dashboard.stripe.com/test/apikeys";
}else{
    $stripe_api_keys_link = "https://dashboard.stripe.com/apikeys";
}
$tab_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=main' );
?>
<div class="notice notice-info" style="margin: 0 0 16px; padding: 12px 16px;">
	<p><?php
	printf(
		/* translators: 1: opening Integrations tab link, 2: closing link tag. */
		esc_html__( 'Stripe configuration is now managed per-integration. Visit the %1$sIntegrations tab%2$s to view gateway configuration for each connected Stripe account; use Check Webhook below to verify this site.', 'bsd-woo-stripe-connect-split-pay' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' ) ) . '">',
		'</a>'
	);
	?></p>
	<p><?php esc_html_e( 'The settings below remain functional for backward compatibility with the official WooCommerce Stripe Payment Gateway.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
</div>
<div class='bsd-scsp-settings'>
    <input type='hidden' name='tab_name' value='stripe-configuration'>
	<?php
	    settings_fields( 'spp_stripe_configuration_options' );
	?>

    <h2 class="section_headings"><?php esc_html_e('Step 1 - Configure API Keys', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
    <p>
        <?php _e( 'The <a href="'.$stripe_api_keys_link.'" target="_blank" rel="noopener noreferrer">API keys</a> used for Transfers must be from the Stripe Platform account connected to the <a href="'.$woo_stripe_settings_url.'" target="_blank" rel="noopener noreferrer">WooCommerce Stripe Payment Gateway</a> plugin. Read our <a href="https://docs.splitpayplugin.com/getting-started/quick-start" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ); ?>
    </p>
    
    <div class="form-table keys_table_wrapper">
                
        <table class="keys_table">
           
            <tr>
                <td>
                    <div class="form-block-row">
                        <label for="stripe_test_api_public_key"><?php esc_html_e('Stripe Test Publishable Key', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
                        <div class="form-block-field">
                            <input type="text" name="stripe_test_api_public_key" id="stripe_test_api_public_key"
                                placeholder="<?php esc_html_e('Stripe Test Publishable Key', 'bsd-woo-stripe-connect-split-pay' ); ?>" value="<?php echo esc_attr($stripe_test_api_public_key); ?>"/>
                        </div>
                    </div>
                </td>
                <td>

	                    <div class="form-block-row">
	                        <label for="stripe_test_api_secret_key"><?php esc_html_e('Stripe Test Secret Key', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
	                        <div class="form-block-field">
								<?php if ( $stripe_test_api_secret_saved ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
	                            <input type="password" name="stripe_test_api_secret_key" id="stripe_test_api_secret_key" autocomplete="new-password"
	                                placeholder="<?php esc_html_e('Stripe Test Secret Key', 'bsd-woo-stripe-connect-split-pay' ); ?>" value=""/>
								<button type="button" class="button button-small spp-secret-reveal" aria-controls="stripe_test_api_secret_key" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
	                        </div>
	                    </div>

                </td>
                
            </tr>
            <tr>
                <td>
                    <div class="form-block-row">
                        <label for="stripe_api_public_key"><?php esc_html_e('Stripe Live Publishable Key', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
                        <div class="form-block-field">
                            <input type="text" name="stripe_api_public_key" id="stripe_api_public_key"
                                placeholder="<?php esc_html_e('Stripe Live Publishable Key', 'bsd-woo-stripe-connect-split-pay' ); ?>" value="<?php echo esc_attr($stripe_api_public_key); ?>"/>
                        </div>
                    </div>
                </td>
                <td>

                        <div class="form-block-row">
	                            <label for="stripe_api_secret_key"><?php esc_html_e('Stripe Live Secret Key', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
	                            <div class="form-block-field">
									<?php if ( $stripe_api_secret_saved ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
	                                <input type="password" name="stripe_api_secret_key" id="stripe_api_secret_key" autocomplete="new-password"
	                                    placeholder="<?php esc_html_e('Stripe Live Secret Key', 'bsd-woo-stripe-connect-split-pay' ); ?>" value=""/>
									<button type="button" class="button button-small spp-secret-reveal" aria-controls="stripe_api_secret_key" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
	                            </div>
	                        </div>

                </td>
            </tr>
        </table>

    </div>


    <div class="form-block-submit">
		<?php
		// do_settings_sections('bsd-split-pay-stripe-connect-woo');
		submit_button();
		?>
    </div>

    <?php 
        $is_all_sca_fetched = get_option( 'is_all_sca_fetched', false );
    ?>
    <h2 class="section_headings step2_heading"><?php esc_html_e('Step 2 - Check Webhook Endpoint', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>

    <table class="form-table sync_webhook_table" role="presentation">
        <tbody>

            <tr class="webhook_button_row_wrapper">
                <th scope="row">
                    <a href="javascript:;" id="sync_webhooks" class="button button-secondary bsd-spscws-btns">

                                <span>
                                    <?php esc_html_e( 'Check Webhook', 'bsd-woo-stripe-connect-split-pay' ); ?>
                                </span>
                        <img src="<?php echo SPP_PLUGIN_URI; ?>assets/loader.gif" alt="loader" class="bsd_loader"/>
                    </a>
                    
                </th>
                <td>
                    <p class="bsd-scsp-helper-text"><?php esc_html_e( 'Verifies that the WooCommerce Stripe Payment Gateway webhook endpoint exists for this site (read-only — Split Pay transfers are order-driven and no longer modify the endpoint\'s events).', 'bsd-woo-stripe-connect-split-pay' ) ?></p>
                </td>
            </tr>
            <tr class="webhook_response_status_upate <?php /* echo (empty($sps_test_webhook_update))? "bsd_hidden":""; */ ?>">
                <td colspan="2">
                    <p class="test_mode_message_wrapper">
                        <?php
                            $spp_wh_test_verdict = isset( $spp_wh_test['verdict'] ) ? $spp_wh_test['verdict'] : 'unknown';
                            if ( $spp_wh_test_verdict === 'configured' ) {
                                echo "✅ "; esc_html_e( 'Test Mode Webhook Configured', 'bsd-woo-stripe-connect-split-pay' );
                            } elseif ( $spp_wh_test_verdict === 'missing' ) {
                                echo "❌ "; esc_html_e( 'Reconfigure Test Mode Webhook', 'bsd-woo-stripe-connect-split-pay' );
                            } else {
                                echo "ℹ️ "; esc_html_e( 'Test Mode webhook not checked (this key can\'t read webhook settings, or no check has run). This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' );
                            }
                        ?>
                    </p>
                    <p class="live_mode_message_wrapper">
                        <?php
                            $spp_wh_live_verdict = isset( $spp_wh_live['verdict'] ) ? $spp_wh_live['verdict'] : 'unknown';
                            if ( $spp_wh_live_verdict === 'configured' ) {
                                echo "✅ "; esc_html_e( 'Live Mode Webhook Configured', 'bsd-woo-stripe-connect-split-pay' );
                            } elseif ( $spp_wh_live_verdict === 'missing' ) {
                                echo "❌ "; esc_html_e( 'Reconfigure Live Mode Webhook', 'bsd-woo-stripe-connect-split-pay' );
                            } else {
                                echo "ℹ️ "; esc_html_e( 'Live Mode webhook not checked (this key can\'t read webhook settings, or no check has run). This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' );
                            }
                        ?>
                    </p>
                </td>
                
            </tr>

        
        </tbody>
    </table>

    <h2 class="section_headings step3_heading"><?php esc_html_e('Step 3 - Sync Stripe Connected Accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>

    <table class="form-table sync_webhook_table" role="presentation">
        <tbody>

            <tr class="sync_account_btn_wrapper">
                <th scope="row">
                    <a href="javascript:;" id="sync_accounts_btn" class="button button-secondary bsd-spscws-btns">

                                <span id="sync_btn_text">
                                    <?php esc_html_e( 'Sync Stripe Connected Accounts', 'bsd-woo-stripe-connect-split-pay' ); ?>
                                </span>
                        <img src="<?php echo SPP_PLUGIN_URI; ?>assets/loader.gif" alt="loader" class="bsd_loader"/>
                    </a>
                    <?php
                    if ( $is_all_sca_fetched ) {
                        ?>
                        <a href="javascript:;" id="csync_accounts_btn" class="button button-secondary bsd-spscws-btns">

                                        <span id="csync_btn_text">
                                            <?php esc_html_e( 'Clear Synced Stripe Data', 'bsd-woo-stripe-connect-split-pay' ); ?>
                                        </span>
                            <img src="<?php echo SPP_PLUGIN_URI; ?>assets/loader.gif" alt="loader" class="bsd_loader"/>
                        </a>
                        
                        <?php
                    }
                    ?>
                </th>
                <style>
                    .bsd-spscws-btns {
                        margin-bottom: 10px !important;
                    }
                </style>
                <td>
                    <p class="bsd-scsp-helper-text"><?php esc_html_e( 'Syncing allows you to search Connected Stripe accounts by Account Name or ID. This may take more than 30 seconds. Do not refresh the page.', 'bsd-woo-stripe-connect-split-pay' ) ?></p>
                </td>
            </tr>
            
        </tbody>
    </table>

    <?php
    $spp_account_countries = get_option( 'spp_account_countries', array() );
    if ( ! empty( $spp_account_countries ) && is_array( $spp_account_countries ) ) {
        $platform_country = get_option( 'spp_platform_country', '' );
        $platform_country = is_scalar( $platform_country ) ? trim( (string) $platform_country ) : '';

        if ( ! empty( $platform_country ) ) {
            $mismatched_accounts = array();
            foreach ( $spp_account_countries as $acct_id => $acct_country ) {
                if ( strtoupper( $acct_country ) !== strtoupper( $platform_country ) ) {
                    $mismatched_accounts[] = $acct_id . ' (' . strtoupper( $acct_country ) . ')';
                }
            }
            if ( ! empty( $mismatched_accounts ) ) {
                ?>
                <div class="notice notice-warning" style="margin: 15px 0; padding: 12px;">
                    <p><strong><?php esc_html_e( 'Currency Region Warning', 'bsd-woo-stripe-connect-split-pay' ); ?></strong></p>
                    <p>
                        <?php
						echo sprintf(
							/* translators: 1: platform country code, 2: connected-account IDs and country codes. */
							esc_html__( 'Your platform Stripe account is in %1$s. The following connected accounts are in a different country/region and may not be eligible for transfers: %2$s', 'bsd-woo-stripe-connect-split-pay' ),
                            '<strong>' . esc_html( strtoupper( $platform_country ) ) . '</strong>',
                            '<code>' . esc_html( implode( '</code>, <code>', $mismatched_accounts ) ) . '</code>'
                        );
                        ?>
                    </p>
                    <p><em><?php esc_html_e( 'Stripe cross-border Connect eligibility depends on the platform country, connected-account country, and account configuration. Verify each country pair against Stripe’s current Connect requirements before processing live transfers.', 'bsd-woo-stripe-connect-split-pay' ); ?></em></p>
                </div>
                <?php
            }
        }
    }
    ?>

    <h2 class="section_headings step4_heading"><?php esc_html_e('Step 4 - Configure', 'bsd-woo-stripe-connect-split-pay' ); ?> <a href="<?php echo $tab_url; ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Transfer Settings', 'bsd-woo-stripe-connect-split-pay' ); ?></a></h2>
</div>
<script>
( function () {
	function resetSecretFields() {
		document.querySelectorAll( '#stripe_test_api_secret_key, #stripe_api_secret_key' ).forEach( function ( input ) {
			input.value = '';
			input.type = 'password';
		} );
		document.querySelectorAll( '.spp-secret-reveal' ).forEach( function ( button ) {
			button.setAttribute( 'aria-pressed', 'false' );
			button.textContent = '<?php echo esc_js( __( 'Show', 'bsd-woo-stripe-connect-split-pay' ) ); ?>';
		} );
	}

	document.querySelectorAll( '.spp-secret-reveal' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var input = document.getElementById( button.getAttribute( 'aria-controls' ) );
			if ( ! input ) {
				return;
			}
			var showing = input.type === 'text';
			input.type = showing ? 'password' : 'text';
			button.setAttribute( 'aria-pressed', showing ? 'false' : 'true' );
			button.textContent = showing
				? '<?php echo esc_js( __( 'Show', 'bsd-woo-stripe-connect-split-pay' ) ); ?>'
				: '<?php echo esc_js( __( 'Hide', 'bsd-woo-stripe-connect-split-pay' ) ); ?>';
		} );
	} );

	window.addEventListener( 'pageshow', resetSecretFields );
	window.addEventListener( 'pagehide', resetSecretFields );
} )();
</script>
