<?php
/**
 * Platform Status (3.8.5) — conditions that silently change what Split Pay does,
 * shown only when they apply. Read from options only; no Stripe call on load.
 *
 *   1. PRO licence inactive while PRO money settings are saved (they stop
 *      applying to new orders).
 *   2. Vendor accounts Split Pay stopped paying because Stripe reported them
 *      disconnected (account.application.deauthorized), with an Unblock action.
 *
 * Included from tab-status.php.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 1. Licence.
$spp_lic_paused = array();
$spp_lic_url    = '';
if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
	try {
		$spp_lic_fs = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs();
		if ( $spp_lic_fs->is__premium_only() && ! $spp_lic_fs->can_use_premium_code() ) {
			if ( get_option( 'spp_delayed_transfers_enabled', '0' ) === '1' ) {
				$spp_lic_paused[] = __( 'Delay transfers until the order is Completed: new orders are paid out as soon as payment succeeds.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( get_option( 'spp_sequential_global_splits', '0' ) === '1' ) {
				$spp_lic_paused[] = __( 'Sequential global splits: off for new orders.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( get_option( 'spp_shipping_class_split', '0' ) === '1' ) {
				$spp_lic_paused[] = __( 'Split product shipping by shipping class: off for new orders.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( class_exists( '\\SplitPay\\Core\\VendorFeeAllocation' ) && \SplitPay\Core\VendorFeeAllocation::isEnabled() ) {
				$spp_lic_paused[] = __( 'Stripe fee allocation to vendors: off for new orders.', 'bsd-woo-stripe-connect-split-pay' );
			}
			$spp_lic_mp = get_option( 'spp_marketplace_settings', array() );
			if ( is_array( $spp_lic_mp ) && ( $spp_lic_mp['spp_wcfm_enabled'] ?? '0' ) === '1' ) {
				$spp_lic_paused[] = __( 'WCFM integration: off. Membership commission rates are no longer applied (products use their own saved percentage), orders paid through WCFM’s own payout gateways are no longer skipped, and vendor roles and product auto-linking stop.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( is_array( $spp_lic_mp ) && ( $spp_lic_mp['spp_dokan_enabled'] ?? '0' ) === '1' ) {
				$spp_lic_paused[] = __( 'Dokan integration: off.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( get_option( 'vendor_onboading', false ) == '1' ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- same loose check as the onboarding gate in class-bsd-sca.php.
				$spp_lic_paused[] = __( 'Vendor onboarding from wp-admin and Vendor Automation: off.', 'bsd-woo-stripe-connect-split-pay' );
			}
			if ( ! empty( $spp_lic_paused ) ) {
				$spp_lic_paused[] = __( 'Split Pay settings on products cannot be saved; the saved settings are kept.', 'bsd-woo-stripe-connect-split-pay' );
				$spp_lic_url      = method_exists( $spp_lic_fs, 'get_account_url' ) ? (string) $spp_lic_fs->get_account_url() : (string) $spp_lic_fs->get_upgrade_url();
			}
		}
	} catch ( \Throwable $spp_lic_e ) {
		$spp_lic_paused = array();
	}
}

// 2. Disconnected-account block list.
$spp_blocked = class_exists( '\\SplitPay\\Integrations\\WooCommerce\\AccountLifecycleHandler' )
	? \SplitPay\Integrations\WooCommerce\AccountLifecycleHandler::deauthorizedList()
	: array();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag after a nonce-checked redirect.
$spp_unblock_result = isset( $_GET['spp_unblock'] ) && is_scalar( $_GET['spp_unblock'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['spp_unblock'] ) ) : '';

?>

<?php if ( ! empty( $spp_lic_paused ) ) : ?>
	<div class="spp-card" style="border-color:#dba617">
		<h2><span class="spp-warn">&#9888;</span> <?php esc_html_e( 'Your Split Pay PRO licence is not active', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<p><?php esc_html_e( 'These saved PRO settings stop applying until the licence is active again:', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<ul class="spp-benefits">
			<?php foreach ( $spp_lic_paused as $spp_lic_line ) : ?>
				<li><?php echo esc_html( $spp_lic_line ); ?></li>
			<?php endforeach; ?>
		</ul>
		<p style="margin:10px 0 0">
			<?php if ( $spp_lic_url !== '' ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( $spp_lic_url ); ?>"><?php esc_html_e( 'Check your licence', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
			<?php endif; ?>
			<a style="margin-left:8px" href="https://docs.splitpayplugin.com/faqs/uninstall-and-license/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Licence FAQ', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
		</p>
	</div>
<?php endif; ?>

<?php if ( ! empty( $spp_blocked ) || $spp_unblock_result !== '' ) : ?>
	<div class="spp-card">
		<h2><?php if ( ! empty( $spp_blocked ) ) : ?><span class="spp-warn">&#9888;</span> <?php endif; ?><?php esc_html_e( 'Vendor accounts Split Pay has stopped paying', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<?php if ( '1' === $spp_unblock_result ) : ?>
			<div class="notice notice-success inline" style="margin:8px 0"><p><?php esc_html_e( 'Account unblocked. Transfers to it resume on later orders.', 'bsd-woo-stripe-connect-split-pay' ); ?></p></div>
		<?php elseif ( '0' === $spp_unblock_result ) : ?>
			<div class="notice notice-error inline" style="margin:8px 0"><p><?php esc_html_e( 'That account could not be unblocked. Reload this page and try again.', 'bsd-woo-stripe-connect-split-pay' ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! empty( $spp_blocked ) ) : ?>
			<p class="spp-muted"><?php esc_html_e( 'Stripe reported these accounts as disconnected from your platform, so Split Pay skips transfers to them and adds an order note instead. Unblock an account only after the vendor has reconnected it.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<table class="widefat striped" style="margin-top:8px">
				<thead><tr>
					<th><?php esc_html_e( 'Connected account', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Action', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_slice( $spp_blocked, 0, 50 ) as $spp_blocked_id ) : ?>
					<tr>
						<td><code><?php echo esc_html( (string) $spp_blocked_id ); ?></code></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Unblock this account? Only do this if the vendor has reconnected their Stripe account. It does not move any money.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');" style="margin:0">
								<input type="hidden" name="action" value="spp_unblock_account" />
								<?php wp_nonce_field( 'spp_unblock_account' ); ?>
								<input type="hidden" name="account_id" value="<?php echo esc_attr( (string) $spp_blocked_id ); ?>" />
								<button type="submit" class="button button-small"><?php esc_html_e( 'Unblock', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="spp-ok">&#10003; <?php esc_html_e( 'No vendor accounts are blocked.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<?php endif; ?>
	</div>
<?php endif; ?>

