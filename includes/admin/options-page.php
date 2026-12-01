<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_options' ) ) {
	function bsd_scsp_options() {
		global $bsd_sca;

		$need_to_gray_tabs = ( ! empty( $bsd_sca ) && $bsd_sca->is_stripe_enabled_and_configured() ) ? '' : 'grayed-tab';
?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Split Pay for Stripe Connect', 'bsd-woo-stripe-connect-split-pay' ); ?></h1>
			<?php settings_errors(); ?>
			<?php
			// Test/Live warning: no vendor connected in the store's current mode.
			if ( '' === $need_to_gray_tabs && function_exists( __NAMESPACE__ . '\\spp_render_no_vendors_in_mode_notice' ) ) {
				spp_render_no_vendors_in_mode_notice();
			}
			?>
			<div id="poststuff">
				<div id="post-body" class="metabox-holder columns-1">
					<div id="post-body-content">
						<div class="inside" id="bsd-split-pay-stripe-connect-woo-settings">
							<?php $active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'status'; ?>
							<div class="nav-tab-wrapper bsd-split-pay-stripe-connect-woo-settings-header">
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=status" class="nav-tab <?php echo $active_tab === 'status' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Platform Status', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=connect-status" class="nav-tab <?php echo $active_tab === 'connect-status' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Connect Status', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations" class="nav-tab <?php echo $active_tab === 'integrations' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Integrations', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=main" class="nav-tab <?php echo $active_tab === 'main' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Global Transfer Settings', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=transfers" class="nav-tab <?php echo $active_tab === 'transfers' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Transfers', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=bulk-editor" class="nav-tab <?php echo $active_tab === 'bulk-editor' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Bulk Editor', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=vendor-onboarding" class="nav-tab <?php echo $active_tab === 'vendor-onboarding' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Vendor Onboarding', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
								<a href="?page=bsd-split-pay-stripe-connect-woo-settings&tab=advanced" class="nav-tab <?php echo $active_tab === 'advanced' ? 'nav-tab-active' : ''; ?>">
									<?php esc_html_e( 'Advanced', 'bsd-woo-stripe-connect-split-pay' ); ?>
								</a>
							</div>
							<?php
							switch ( $active_tab ) {
								case 'status':
									include_once 'partials/tab-status.php';
									break;
								case 'integrations':
									include_once 'partials/tab-integrations.php';
									break;
								case 'connect-status':
									include_once 'partials/tab-connect-status.php';
									break;
								case 'main':
									$spp_main_view = 'main';
									echo "<form method='POST' action='options.php'>";
									include_once 'partials/tab-main.php';
									echo '</form>';
									break;
								case 'advanced':
									// Same form as Global Transfer Settings (see tab-main.php). Its fields
									// are posted hidden, so browser validation is left to the visible tab.
									$spp_main_view = 'advanced';
									echo "<form method='POST' action='options.php' novalidate>";
									include_once 'partials/tab-main.php';
									echo '</form>';
									break;
								case 'stripe-configuration':
									echo "<form method='POST' action='options.php'>";
									include_once 'partials/stripe-configuration.php';
									echo '</form>';
									break;
								case 'transfers':
									echo '<div class="' . esc_attr( $need_to_gray_tabs ) . '">';
									include_once 'partials/tab-transfers.php';
									echo '</div>';
									break;
								case 'bulk-editor':
									echo '<div class="' . esc_attr( $need_to_gray_tabs ) . '">';
									include_once 'partials/spp-bulk-editor-html.php';
									echo '</div>';
									break;
								case 'vendor-onboarding':
									echo '<div class="' . esc_attr( $need_to_gray_tabs ) . '">';
									echo "<form method='POST' action='options.php'>";
									include_once 'partials/tab-vendor-onboarding.php';
									echo '</form>';
									echo '</div>';
									break;
							}
							?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
