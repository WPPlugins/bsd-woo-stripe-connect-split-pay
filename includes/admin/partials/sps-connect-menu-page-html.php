<?php
// PT-fix-3.7.5 (PC2 #4/4 + security #8J): admin partial — required by
// Plugin Check v2.0. Plus: REMOVED unconditional update_user_meta(is_onboard,'0')
// that ran on every page load, silently resetting any vendor's onboarding state
// just by them visiting this page. The onboarding-state machine is driven by
// the explicit Stripe Connect flow (see class-bsd-sca.php), not by viewing
// this menu page; the original meta-set was a stale side-effect with no caller
// dependence.
defined( 'ABSPATH' ) || exit;

$current_user = wp_get_current_user();

$vendor_onboading         = get_option( 'vendor_onboading', false );
$enable_title_description = get_option( 'enable_title_description', false );
$onboarding_title         = get_option( 'onboarding_title', false );
$onboarding_description   = get_option( 'onboarding_description', false );
?>
<div class="wrap">
	<?php
	if ( $enable_title_description && ! empty( $onboarding_title ) ) {
		?>
		<h1><?php echo esc_html( $onboarding_title ); /* Admin-entered option value, not a translatable literal; escape and echo instead of passing a variable to esc_html_e(). */ ?></h1>
		<?php
	} else {
		?>
		<h1><?php esc_html_e( 'Stripe Connect Settings', 'bsd-woo-stripe-connect-split-pay' ); ?></h1>
		<?php
	}
	?>
	<div class="connect_disconnect_wrapper">
		<div class="connect_disconnect_step_one_wrapper">
			<!-- <div class="cd_title"><?php echo esc_html( $onboarding_title ); /* Admin-entered option value, not a translatable literal. */ ?></div> -->
			<?php
			if ( $enable_title_description && ! empty( $onboarding_description ) ) {
				?>
				<p><?php echo esc_html( $onboarding_description ); /* Admin-entered option value, not a translatable literal; escape and echo instead of passing a variable to esc_html_e(). */ ?></p>
				<?php
			} else {
				?>
				<p><?php esc_html_e( 'Please connect your Stripe account.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
				<?php
			}
			?>
			<div class="cd_button_wrapper">
				<span class="cd_button_letter">S</span>

				<?php
				$spp_vendor_state = class_exists( '\\SplitPay\\Frontend\\VendorConnectShortcode' )
					? ( new \SplitPay\Frontend\VendorConnectShortcode() )->siteScopedVendorState(
						(int) $current_user->ID,
						\SplitPay\Frontend\VendorConnectShortcode::current_site_mode()
					)
					: array( 'account_id' => '', 'onboarded' => false );
				$is_onboard = ! empty( $spp_vendor_state['onboarded'] )
					? (string) $spp_vendor_state['account_id']
					: '';

				if ( ! empty( $is_onboard ) ) {
					$spp_disconnect_url = add_query_arg(
						array(
							'page'                  => 'split-pay-stripe-connect',
							'action'                => 'disconnect_onboarding',
							'spp_mode'              => (string) $spp_vendor_state['mode'],
							'acc_id'                 => (string) $spp_vendor_state['account_id'],
							'_spp_disconnect_nonce' => wp_create_nonce(
								\SplitPay\Frontend\VendorConnectShortcode::disconnectNonceAction(
									(string) $spp_vendor_state['mode'],
									(string) $spp_vendor_state['account_id']
								)
							),
						),
						admin_url( '/admin.php' )
					);
					?>
					<span class="cd_button">
						<a href="<?php echo esc_url( $spp_disconnect_url ); ?>"><?php esc_html_e( 'Disconnect from Stripe', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
					</span>
					<?php
				} else {
					$spp_onboarding_mode = \SplitPay\Frontend\VendorConnectShortcode::current_site_mode();
					$spp_onboarding_url = add_query_arg(
						array(
							'page'                    => 'split-pay-stripe-connect',
							'action'                  => 'onboarding',
							'spp_mode'                 => $spp_onboarding_mode,
							'_spp_onboarding_nonce' => wp_create_nonce( \SplitPay\Frontend\VendorConnectShortcode::onboardingNonceAction( $spp_onboarding_mode ) ),
						),
						admin_url( '/admin.php' )
					);
					?>
					<span class="cd_button">
						<a href="<?php echo esc_url( $spp_onboarding_url ); ?>"><?php esc_html_e( 'Connect with Stripe', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
					</span>
					<?php
				}
				?>
			</div>
		</div>
		<?php
		// 3.8.0 (sc-7200): show the vendor their payment QR code once
		// connected (opt-in via the Vendor QR setting). Rendering is
		// client-side SVG — see SplitPay\Core\VendorQr.
		if ( ! empty( $is_onboard ) && class_exists( '\SplitPay\Core\VendorQr' ) ) {
			echo \SplitPay\Core\VendorQr::render( (int) $current_user->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- VendorQr::render() escapes internally.
		}
		?>
	</div>
</div>
