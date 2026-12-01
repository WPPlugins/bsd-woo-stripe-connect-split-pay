<?php
/**
 * Connection / Status tab (3.8.0) — the default landing tab.
 *
 * Two cards, both rendered from cheap/cached sources (no Stripe call on load):
 *   1. Connection status — mode badge, platform connected (name/id), N accounts
 *      synced, and a "Run readiness check" button (the preflight, which DOES call
 *      Stripe, only on click).
 *   2. Universal Stripe system — the opt-in migration card: friendly context +
 *      benefits + a before/after diff of THIS store's detected setup vs the
 *      single platform key, and a non-destructive "Switch to the universal key"
 *      button. Once opted in, it shows the active state instead.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SplitPay\Core\ConnectedAccounts;

$spp_ctx = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_migration_context();

$spp_accounts_count = 0;
try {
	$spp_accounts_count = count( ( new ConnectedAccounts() )->vendorsByMode() );
} catch ( \Throwable $spp_e ) {
	$spp_accounts_count = 0;
}

// 3.8.0 sc-PAYOUT-FAIL — recent failed vendor bank payouts recorded by
// PayoutFailedHandler (the payout.failed webhook). Read-only, from the
// spp_failed_payouts option; surfaced below as a reconciliation card so a
// bounced vendor payout is VISIBLE rather than silently recorded.
$spp_failed_payouts = array();
if ( class_exists( '\\SplitPay\\Integrations\\WooCommerce\\PayoutFailedHandler' ) ) {
	$spp_failed_payouts = \SplitPay\Integrations\WooCommerce\PayoutFailedHandler::failedPayouts();
}

// 3.8.0 (debt ledger) — per-vendor outstanding debt: refund shortfalls that couldn't
// be reversed (vendor balance too low) and are being reclaimed from future transfers.
// Read-only here; the per-row "Mark cleared" write-off posts to admin-post.php.
$spp_debt_enabled = false;
$spp_debt_rows    = array();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag after a nonce-checked redirect.
$spp_debt_clear = isset( $_GET['spp_debt_clear'] ) && is_scalar( $_GET['spp_debt_clear'] )
	? sanitize_text_field( wp_unslash( (string) $_GET['spp_debt_clear'] ) )
	: '';
if ( class_exists( '\\SplitPay\\Core\\VendorDebtLedger' ) ) {
	$spp_debt_enabled = \SplitPay\Core\VendorDebtLedger::isEnabled();
	$spp_debt_rows    = \SplitPay\Core\VendorDebtLedger::allOutstanding();
}
$spp_debt_nc = wp_create_nonce( 'spp_debt_writeoff' );

$spp_mode           = $spp_ctx['mode'];
$spp_is_test        = ( $spp_mode === 'test' );
$spp_mode_readiness = array(
	'test' => class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::local( 'test' ) : array(),
	'live' => class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::local( 'live' ) : array(),
);
$spp_int_modes      = class_exists( '\\SplitPay\\Core\\IntegrationModes' ) ? \SplitPay\Core\IntegrationModes::snapshot() : array();
$spp_active_mode_ids = array();
foreach ( $spp_int_modes as $spp_int_mode ) {
	if ( (string) ( $spp_int_mode['mode'] ?? '' ) === $spp_mode ) {
		$spp_active_mode_ids[] = (string) ( $spp_int_mode['id'] ?? '' );
	}
}
$spp_readiness = class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
	? \SplitPay\Core\ReadinessEvaluator::integrationsLocal(
		$spp_mode,
		$spp_active_mode_ids,
		$spp_mode_readiness[ $spp_mode ]
	)
	: $spp_mode_readiness[ $spp_mode ];
$spp_routed_count = count(
	array_unique(
		array_filter(
			array_map( 'strval', (array) ( $spp_readiness['routing']['recipient_ids'] ?? array() ) )
		)
	)
);
$spp_platform  = array(
	'connected' => ! empty( $spp_readiness['platform']['identity_verified'] ),
	'id'        => (string) ( $spp_readiness['platform']['account_id'] ?? '' ),
	'name'      => (string) ( $spp_readiness['platform']['name'] ?? '' ),
);
$spp_optin_nc  = wp_create_nonce( 'spp_universal_optin' );
$spp_prefl_nc  = wp_create_nonce( 'spp_preflight_check' );
$spp_compat_nc = wp_create_nonce( 'spp_verify_gateway_compat' );
$spp_compat    = class_exists( '\\SplitPay\\Core\\GatewayCompatibility' ) ? \SplitPay\Core\GatewayCompatibility::scan() : array();
$spp_badge_bg  = $spp_is_test ? '#f0b849' : '#46b450';
$spp_ready_title     = __( 'Verified identity, routing, and active recipients', 'bsd-woo-stripe-connect-split-pay' );
$spp_not_ready_title = __( 'Readiness unknown, inactive, or not configured', 'bsd-woo-stripe-connect-split-pay' );
// 3.8.0 — per-integration mode/connection (each integration can be in its own mode).
$spp_mode_state = static function ( $gateway_id, $mode ) use ( $spp_mode_readiness ) {
	$r = class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
		? \SplitPay\Core\ReadinessEvaluator::integrationLocal(
			(string) $gateway_id,
			(string) $mode,
			$spp_mode_readiness[ $mode ] ?? array()
		)
		: ( $spp_mode_readiness[ $mode ] ?? array() );
	if ( ! empty( $r['ready'] ) ) {
		return 'active';
	}
	return ( $r['recipient_state'] ?? 'unknown' ) === 'inactive' ? 'inactive' : 'unknown';
};
?>
<style>
	.spp-status-wrap{max-width:900px;margin-top:16px}
	.spp-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 22px;margin:0 0 18px}
	.spp-card h2{margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:10px}
	.spp-mode-badge{font-size:11px;font-weight:700;letter-spacing:.5px;color:#1d2327;background:<?php echo esc_attr( $spp_badge_bg ); ?>;border-radius:10px;padding:2px 9px}
	.spp-new-badge{font-size:11px;font-weight:700;color:#fff;background:#2271b1;border-radius:10px;padding:2px 9px}
	.spp-checks{list-style:none;margin:0;padding:0}
	.spp-checks li{padding:5px 0;display:flex;gap:8px;align-items:flex-start}
	.spp-ok{color:#1a7f37;font-weight:700}.spp-warn{color:#bd8600;font-weight:700}
	.spp-diff{display:flex;gap:14px;flex-wrap:wrap;margin:14px 0}
	.spp-diff>div{flex:1 1 280px;border:1px solid #e2e4e7;border-radius:6px;padding:12px 14px}
	.spp-diff .spp-before{background:#fbfbfc}.spp-diff .spp-after{background:#f2f8ff;border-color:#c6e0ff}
	.spp-diff h4{margin:0 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.4px;color:#646970}
	.spp-gw{padding:3px 0;font-size:13px}.spp-gw code{font-size:12px}
	.spp-benefits{margin:8px 0 0 18px}.spp-benefits li{margin:3px 0}
	.spp-muted{color:#646970}
	#spp-preflight-results .spp-pf-row{padding:4px 0}
	.spp-compat-badge{flex:0 0 auto;font-size:11px;font-weight:700;border-radius:10px;padding:2px 9px;white-space:nowrap}
	.spp-badge-ok{background:#e5f5e8;color:#135e2b}
	.spp-badge-warn{background:#fcf3e0;color:#bd8600}
	.spp-badge-no{background:#fce8e8;color:#b32d2e}
	.spp-compat-reason{color:#646970;font-size:12.5px;margin-top:3px}
	.spp-compat-verified{color:#1a7f37;font-size:11px;font-weight:700;margin-left:6px}
	/* 3.8.0 — compatibility grouped by plugin, methods nested. */
	.spp-compat-group{padding:11px 0;border-top:1px solid #f0f0f1}
	.spp-compat-group:first-child{border-top:0}
	.spp-compat-grouphead{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
	.spp-compat-plugin{font-weight:600}
	.spp-compat-count{font-size:12px}
	.spp-compat-methods{margin-top:5px;font-size:12.5px;line-height:1.7}
	.spp-method{color:#1d2327}
	.spp-method-off{color:#646970}
	.spp-methods-inline .spp-method:not(:last-child)::after{content:", ";color:#8c8f94}
	.spp-method-line{display:flex;gap:7px;align-items:baseline;padding:2px 0;flex-wrap:wrap}
	.spp-method-sym{flex:0 0 auto;font-weight:700;border-radius:8px;padding:0 6px;font-size:11px}
	.spp-method-reason{font-size:12px}
	/* 3.8.0 — per-integration mode/connection table */
	.spp-int-modes{border-collapse:collapse;margin:6px 0 4px;font-size:13px}
	.spp-int-modes th,.spp-int-modes td{text-align:left;padding:6px 16px 6px 0;border-bottom:1px solid #f0f0f1}
	.spp-int-modes th{font-size:11px;text-transform:uppercase;letter-spacing:.4px;color:#646970;font-weight:600}
	.spp-int-modes th:nth-child(3),.spp-int-modes th:nth-child(4),.spp-int-modes td:nth-child(3),.spp-int-modes td:nth-child(4){text-align:center;padding-right:10px}
	.spp-mode-pill{font-size:11px;font-weight:700;letter-spacing:.4px;border-radius:10px;padding:2px 9px;color:#1d2327}
	.spp-mode-pill--test{background:#f0b849}
	.spp-mode-pill--live{background:#46b450}
	.spp-no{color:#b32d2e;font-weight:700}
</style>

<div class="spp-status-wrap">

	<?php include __DIR__ . '/tab-status-notices.php'; ?>

	<div class="spp-card">
		<h2>
			<?php esc_html_e( 'Connection status', 'bsd-woo-stripe-connect-split-pay' ); ?>
			<?php if ( empty( $spp_int_modes ) ) : ?>
				<?php // No per-integration data (registry not loaded) — fall back to the single mode badge. ?>
				<span class="spp-mode-badge"><?php echo esc_html( $spp_is_test ? __( 'TEST MODE', 'bsd-woo-stripe-connect-split-pay' ) : __( 'LIVE MODE', 'bsd-woo-stripe-connect-split-pay' ) ); ?></span>
			<?php endif; ?>
		</h2>

		<?php if ( ! empty( $spp_int_modes ) ) : ?>
			<?php // 3.8.0 — each active integration with its OWN charge mode + per-mode connection. ?>
				<table class="spp-int-modes">
				<thead><tr>
					<th><?php esc_html_e( 'Integration', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Charge mode', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Test', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Live', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $spp_int_modes as $spp_im ) : ?>
						<?php
						$spp_test_state = $spp_mode_state( $spp_im['id'] ?? '', 'test' );
						$spp_live_state = $spp_mode_state( $spp_im['id'] ?? '', 'live' );
						$spp_test_ready = $spp_test_state === 'active';
						$spp_live_ready = $spp_live_state === 'active';
						?>
						<tr>
							<td><strong><?php echo esc_html( $spp_im['name'] ); ?></strong></td>
							<td><span class="spp-mode-pill spp-mode-pill--<?php echo esc_attr( $spp_im['mode'] ); ?>"><?php echo esc_html( $spp_im['mode'] === 'test' ? __( 'TEST', 'bsd-woo-stripe-connect-split-pay' ) : __( 'LIVE', 'bsd-woo-stripe-connect-split-pay' ) ); ?></span></td>
							<td><span class="<?php echo $spp_test_ready ? 'spp-ok' : 'spp-warn'; ?>" title="<?php echo esc_attr( $spp_test_ready ? $spp_ready_title : $spp_not_ready_title ); ?>"><?php echo $spp_test_ready ? '&#10003;' : '&#9888;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static entities. ?></span></td>
							<td><span class="<?php echo $spp_live_ready ? 'spp-ok' : 'spp-warn'; ?>" title="<?php echo esc_attr( $spp_live_ready ? $spp_ready_title : $spp_not_ready_title ); ?>"><?php echo $spp_live_ready ? '&#10003;' : '&#9888;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static entities. ?></span></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="spp-muted" style="font-size:12px;margin:2px 0 10px;"><?php esc_html_e( 'Each integration charges in its own Stripe mode. Green requires a verified platform identity and an active connected-account transfer capability; unknown stays neutral.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<?php endif; ?>

		<ul class="spp-checks">
			<li>
				<?php if ( $spp_platform['connected'] ) : ?>
					<span class="spp-ok">&#10003;</span>
					<span>
						<?php esc_html_e( 'Platform connected:', 'bsd-woo-stripe-connect-split-pay' ); ?>
						<strong><?php echo esc_html( $spp_platform['name'] !== '' ? $spp_platform['name'] : $spp_platform['id'] ); ?></strong>
						<?php if ( $spp_platform['name'] !== '' && $spp_platform['id'] !== '' ) : ?>
							<code><?php echo esc_html( $spp_platform['id'] ); ?></code>
						<?php endif; ?>
					</span>
				<?php else : ?>
					<span class="spp-warn">&#9888;</span>
					<span><?php esc_html_e( 'Platform account not detected yet — paste your platform secret key on the Integrations tab, then run the readiness check.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				<?php endif; ?>
			</li>
			<li>
				<?php if ( ! empty( $spp_readiness['ready'] ) && $spp_routed_count > 0 ) : ?>
					<span class="spp-ok">&#10003;</span>
					<span><?php echo esc_html( sprintf( /* translators: %d = number of routed recipients. */ _n( '%d routed recipient ready', '%d routed recipients ready', $spp_routed_count, 'bsd-woo-stripe-connect-split-pay' ), $spp_routed_count ) ); ?></span>
				<?php elseif ( $spp_accounts_count > 0 ) : ?>
					<span class="spp-warn">&#9888;</span>
					<span><?php echo esc_html( sprintf( /* translators: %d = number of connected accounts. */ _n( '%d connected account synced; readiness unknown or inactive', '%d connected accounts synced; readiness unknown or inactive', $spp_accounts_count, 'bsd-woo-stripe-connect-split-pay' ), $spp_accounts_count ) ); ?></span>
				<?php else : ?>
					<span class="spp-warn">&#9888;</span>
					<span><?php esc_html_e( 'No connected accounts synced yet.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				<?php endif; ?>
			</li>
		</ul>
		<p style="margin:14px 0 0">
			<button type="button" class="button" id="spp-run-preflight" data-nonce="<?php echo esc_attr( $spp_prefl_nc ); ?>">
				<?php esc_html_e( 'Run readiness check', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</button>
			<span class="spp-muted" style="margin-left:8px"><?php esc_html_e( 'Predicts whether a real transfer would succeed (calls Stripe).', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
		</p>
		<div id="spp-preflight-results" style="margin-top:10px"></div>
		<?php if ( get_option( 'spp_wizard_completed', '' ) !== '1' ) : ?>
			<p class="spp-muted" style="margin:10px 0 0">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=spp-setup-wizard' ) ); ?>"><?php esc_html_e( 'Resume the four-step setup wizard', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
			</p>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $spp_failed_payouts ) ) : ?>
	<div class="spp-card">
		<h2><span class="spp-warn">&#9888;</span> <?php esc_html_e( 'Failed vendor bank payouts', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<p class="spp-muted"><?php esc_html_e( "A vendor's automatic Stripe payout to their bank bounced. The transferred funds are NOT lost — they returned to the vendor's Stripe balance — but the vendor was not paid out to their bank. Ask the vendor to fix their bank / payout details in Stripe; Stripe retries automatically once corrected. Split Pay takes no money action here.", 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<table class="widefat striped" style="margin-top:8px">
			<thead><tr>
				<th><?php esc_html_e( 'Connected account', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				<th><?php esc_html_e( 'Payout', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				<th><?php esc_html_e( 'Reason', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				<th><?php esc_html_e( 'Amount', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				<th><?php esc_html_e( 'Recorded (UTC)', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( array_slice( $spp_failed_payouts, 0, 20 ) as $spp_fp ) : ?>
				<?php
				$spp_fp_acct   = (string) ( $spp_fp['account_id'] ?? '' );
				$spp_fp_amt    = (int) ( $spp_fp['amount'] ?? 0 );
				$spp_fp_cur    = strtoupper( (string) ( $spp_fp['currency'] ?? '' ) );
				$spp_fp_reason = trim( (string) ( $spp_fp['failure_code'] ?? '' ) . ( ! empty( $spp_fp['failure_message'] ) ? ' — ' . $spp_fp['failure_message'] : '' ) );
				?>
				<tr>
					<td><?php echo $spp_fp_acct !== '' ? '<code>' . esc_html( $spp_fp_acct ) . '</code>' : esc_html__( 'platform', 'bsd-woo-stripe-connect-split-pay' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- code tag is static, value escaped. ?></td>
					<td><code><?php echo esc_html( (string) ( $spp_fp['payout_id'] ?? '' ) ); ?></code></td>
					<td><?php echo esc_html( '' !== $spp_fp_reason ? $spp_fp_reason : __( 'unspecified', 'bsd-woo-stripe-connect-split-pay' ) ); ?></td>
					<td><?php echo ( $spp_fp_amt > 0 && '' !== $spp_fp_cur ) ? esc_html( number_format( $spp_fp_amt / 100, 2 ) . ' ' . $spp_fp_cur ) : '&mdash;'; ?></td>
					<td><?php echo esc_html( (string) ( $spp_fp['recorded_at'] ?? '' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php endif; ?>

	<?php if ( $spp_debt_enabled || ! empty( $spp_debt_rows ) || '' !== $spp_debt_clear ) : ?>
	<div class="spp-card">
		<h2><span class="spp-warn">&#9888;</span> <?php esc_html_e( 'Vendor outstanding debt (refund reclaim)', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<p class="spp-muted"><?php esc_html_e( "When a refund reversal fails because the vendor's Stripe balance is too low, Split Pay records the unreversed amount here. The outstanding amount is deducted from that vendor's next transfers (per currency and Stripe mode) until it reaches zero. Use “Mark cleared” only if you've settled the balance another way — e.g. the vendor has left your store.", 'bsd-woo-stripe-connect-split-pay' ); ?></p>

		<?php if ( '1' === $spp_debt_clear ) : ?>
			<div class="notice notice-success inline" style="margin:8px 0"><p><?php esc_html_e( 'Outstanding debt cleared.', 'bsd-woo-stripe-connect-split-pay' ); ?></p></div>
		<?php elseif ( '0' === $spp_debt_clear ) : ?>
			<div class="notice notice-error inline" style="margin:8px 0"><p><?php esc_html_e( 'Outstanding debt could not be confirmed as cleared. Review the balance and try again.', 'bsd-woo-stripe-connect-split-pay' ); ?></p></div>
		<?php endif; ?>

		<?php if ( ! $spp_debt_enabled && ! empty( $spp_debt_rows ) ) : ?>
			<div class="notice notice-warning inline" style="margin:8px 0"><p><?php esc_html_e( 'Auto refund reclaim is currently OFF, so these balances are NOT being deducted from new transfers. Enable it under Global Transfer Settings to resume recovery.', 'bsd-woo-stripe-connect-split-pay' ); ?></p></div>
		<?php endif; ?>

		<?php if ( empty( $spp_debt_rows ) ) : ?>
			<p class="spp-ok">&#10003; <?php esc_html_e( 'No vendor currently owes an outstanding balance.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<?php else : ?>
			<table class="widefat striped" style="margin-top:8px">
				<thead><tr>
					<th><?php esc_html_e( 'Connected account', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Mode', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Currency', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Outstanding', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Recovered to date', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Last updated (UTC)', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Action', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_slice( $spp_debt_rows, 0, 50 ) as $spp_d ) : ?>
					<?php
					$spp_d_acct = (string) ( $spp_d['account_id'] ?? '' );
					$spp_d_mode = (string) ( $spp_d['stripe_mode'] ?? '' );
					$spp_d_cur  = (string) ( $spp_d['currency'] ?? '' );
					$spp_d_out  = class_exists( '\\SplitPay\\Core\\CurrencyHelper' )
						? \SplitPay\Core\CurrencyHelper::fromStripeAmount( (int) ( $spp_d['outstanding_minor'] ?? 0 ), $spp_d_cur )
						: ( (int) ( $spp_d['outstanding_minor'] ?? 0 ) / 100 );
					$spp_d_rec  = class_exists( '\\SplitPay\\Core\\CurrencyHelper' )
						? \SplitPay\Core\CurrencyHelper::fromStripeAmount( (int) ( $spp_d['total_recovered_minor'] ?? 0 ), $spp_d_cur )
						: ( (int) ( $spp_d['total_recovered_minor'] ?? 0 ) / 100 );
					?>
					<tr>
						<td><?php echo $spp_d_acct !== '' ? '<code>' . esc_html( $spp_d_acct ) . '</code>' : esc_html__( 'unknown', 'bsd-woo-stripe-connect-split-pay' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- code tag static, value escaped. ?></td>
						<td><?php echo esc_html( strtoupper( $spp_d_mode ) ); ?></td>
						<td><?php echo esc_html( strtoupper( $spp_d_cur ) ); ?></td>
						<td><strong><?php echo esc_html( number_format( $spp_d_out, 2 ) . ' ' . strtoupper( $spp_d_cur ) ); ?></strong></td>
						<td><?php echo esc_html( number_format( $spp_d_rec, 2 ) . ' ' . strtoupper( $spp_d_cur ) ); ?></td>
						<td><?php echo esc_html( (string) ( $spp_d['date_modified'] ?? '' ) ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Clear this vendor\'s outstanding debt? This does not move any money; it only stops the balance being deducted from future transfers.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');" style="margin:0">
								<input type="hidden" name="action" value="spp_debt_writeoff" />
								<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $spp_debt_nc ); ?>" />
								<input type="hidden" name="account_id" value="<?php echo esc_attr( $spp_d_acct ); ?>" />
								<input type="hidden" name="stripe_mode" value="<?php echo esc_attr( $spp_d_mode ); ?>" />
								<input type="hidden" name="currency" value="<?php echo esc_attr( $spp_d_cur ); ?>" />
								<button type="submit" class="button button-small"><?php esc_html_e( 'Mark cleared', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<div class="spp-card">
		<h2><?php esc_html_e( 'Payment method compatibility', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<p class="spp-muted"><?php esc_html_e( 'Stripe-backed methods split automatically; non-Stripe methods (including WooCommerce Payments) cannot — a Stripe constraint, not a setting.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<div id="spp-compat-table"></div>
		<p style="margin:12px 0 0">
			<button type="button" class="button" id="spp-verify-compat" data-nonce="<?php echo esc_attr( $spp_compat_nc ); ?>">
				<?php esc_html_e( 'Verify against Stripe', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</button>
			<span class="spp-muted" style="margin-left:8px"><?php esc_html_e( 'Confirms each Stripe method by checking a recent real charge actually lands in your account.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
		</p>
		<div id="spp-compat-msg" style="margin-top:8px"></div>
	</div>
	<script>window.sppCompatRows = <?php echo wp_json_encode( $spp_compat ); ?>;</script>

	<div class="spp-card">
		<?php if ( $spp_ctx['opted_in'] ) : ?>
			<h2><span class="<?php echo $spp_platform['connected'] ? 'spp-ok' : 'spp-warn'; ?>"><?php echo $spp_platform['connected'] ? '&#10003;' : '&#9888;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static symbols. ?></span> <?php echo $spp_platform['connected'] ? esc_html__( 'Universal Stripe system — identity verified', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Universal Stripe system — enabled, identity unverified', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
			<p><?php esc_html_e( 'Vendor transfers route through your single platform key, so they fire on any Stripe-backed gateway — including ones you add later.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<ul class="spp-checks">
				<li><span class="<?php echo ! empty( $spp_readiness['key']['detected'] ) ? 'spp-warn' : 'spp-no'; ?>"><?php echo ! empty( $spp_readiness['key']['detected'] ) ? '&#8226;' : '&#9888;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static symbols. ?></span>
					<span><?php esc_html_e( 'Platform key:', 'bsd-woo-stripe-connect-split-pay' ); ?> <code><?php echo esc_html( $spp_ctx['universal_key'] !== '' ? $spp_ctx['universal_key'] : __( 'not set', 'bsd-woo-stripe-connect-split-pay' ) ); ?></code></span></li>
				<?php if ( $spp_platform['connected'] ) : ?>
					<li><span class="spp-ok">&#10003;</span>
						<span><?php esc_html_e( 'Platform account:', 'bsd-woo-stripe-connect-split-pay' ); ?> <strong><?php echo esc_html( $spp_platform['name'] !== '' ? $spp_platform['name'] : $spp_platform['id'] ); ?></strong> <code><?php echo esc_html( $spp_platform['id'] ); ?></code></span></li>
				<?php endif; ?>
			</ul>
			<p class="spp-muted"><?php esc_html_e( 'Your per-gateway keys remain on file as a fallback — nothing was deleted.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<?php else : ?>
			<h2>
				<?php esc_html_e( 'Switch to the Universal Stripe system', 'bsd-woo-stripe-connect-split-pay' ); ?>
				<span class="spp-new-badge"><?php esc_html_e( 'New in 3.8.0', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
			</h2>
			<p><?php esc_html_e( 'Use one Stripe platform key for every gateway instead of one key per gateway.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<ul class="spp-benefits">
				<li><?php esc_html_e( 'One key to manage instead of one per gateway.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
				<li><?php esc_html_e( 'Works with Stripe gateways you add later — no plugin update needed.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
				<li><?php esc_html_e( 'Auto-detects and confirms your platform Stripe account.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
				<li><?php esc_html_e( 'Skips charges that are not in your platform account, so a transfer is never misfired.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
			</ul>

			<div class="spp-diff">
				<div class="spp-before">
					<h4><?php esc_html_e( 'Your setup now', 'bsd-woo-stripe-connect-split-pay' ); ?></h4>
					<?php
					$spp_any = false;
					foreach ( $spp_ctx['gateways'] as $spp_gw ) {
						if ( ! $spp_gw['active'] ) {
							continue;
						}
						$spp_any = true;
						echo '<div class="spp-gw">&middot; ' . esc_html( $spp_gw['name'] );
						echo $spp_gw['key'] !== '' ? ' — <code>' . esc_html( $spp_gw['key'] ) . '</code>' : ' — <span class="spp-muted">' . esc_html__( 'using the gateway’s own key', 'bsd-woo-stripe-connect-split-pay' ) . '</span>';
						echo '</div>';
					}
					if ( ! $spp_any ) {
						echo '<div class="spp-muted">' . esc_html__( 'No active Stripe gateway detected.', 'bsd-woo-stripe-connect-split-pay' ) . '</div>';
					}
					?>
					<p class="spp-muted" style="margin:8px 0 0;font-size:12px"><?php esc_html_e( 'A separate key resolved per gateway.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
				</div>
				<div class="spp-after">
					<h4><?php esc_html_e( 'With the universal system', 'bsd-woo-stripe-connect-split-pay' ); ?></h4>
					<?php if ( $spp_platform['connected'] ) : ?>
						<div class="spp-gw">&middot; <?php esc_html_e( 'One platform key →', 'bsd-woo-stripe-connect-split-pay' ); ?>
							<strong><?php echo esc_html( $spp_platform['name'] !== '' ? $spp_platform['name'] : $spp_platform['id'] ); ?></strong>
							<code><?php echo esc_html( $spp_platform['id'] ); ?></code>
						</div>
					<?php else : ?>
						<div class="spp-gw">&middot; <?php esc_html_e( 'One platform key for every Stripe gateway', 'bsd-woo-stripe-connect-split-pay' ); ?>
							<?php echo $spp_ctx['universal_key'] !== '' ? ' — <code>' . esc_html( $spp_ctx['universal_key'] ) . '</code>' : ''; ?>
						</div>
						<p class="spp-muted" style="margin:6px 0 0;font-size:12px"><?php esc_html_e( 'We’ll confirm your platform account when you switch.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<?php endif; ?>
					<p class="spp-muted" style="margin:8px 0 0;font-size:12px"><?php esc_html_e( 'Same account; transfers route through it for all gateways.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
				</div>
			</div>

			<p style="margin:6px 0 0">
				<button type="button" class="button button-primary" id="spp-universal-optin" data-nonce="<?php echo esc_attr( $spp_optin_nc ); ?>">
					<?php esc_html_e( 'Switch to the universal key', 'bsd-woo-stripe-connect-split-pay' ); ?>
				</button>
				<span class="spp-muted" style="margin-left:8px"><?php esc_html_e( 'Optional. Your per-gateway keys stay on file as a fallback.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
			</p>
			<div id="spp-optin-result" style="margin-top:10px"></div>
		<?php endif; ?>
	</div>

	<?php include __DIR__ . '/tab-status-help.php'; ?>

	<?php
	if ( class_exists( '\\SplitPay\\Core\\ErrorReports' ) ) {
		\SplitPay\Core\ErrorReports::renderSettingsCard();
	}
	?>
</div>

<script>
( function () {
	var ajaxurl = window.ajaxurl || '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';

	function post( action, nonce, cb ) {
		var fd = new FormData();
		fd.append( 'action', action );
		fd.append( '_wpnonce', nonce );
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) { cb( null, j ); } )
			.catch( function ( e ) { cb( e ); } );
	}

	var optin = document.getElementById( 'spp-universal-optin' );
	if ( optin ) {
		optin.addEventListener( 'click', function () {
			optin.disabled = true;
			var out = document.getElementById( 'spp-optin-result' );
			out.textContent = <?php echo wp_json_encode( __( 'Confirming your platform account…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			post( 'spp_universal_optin', optin.getAttribute( 'data-nonce' ), function ( err, j ) {
				if ( ! err && j && j.success ) {
					location.reload();
				} else {
					optin.disabled = false;
					out.textContent = ( j && j.data && j.data.message ) ? j.data.message : <?php echo wp_json_encode( __( 'Could not confirm the platform key. Check it on the Integrations tab and try again.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
				}
			} );
		} );
	}

	var pf = document.getElementById( 'spp-run-preflight' );
	if ( pf ) {
		pf.addEventListener( 'click', function () {
			pf.disabled = true;
			var out = document.getElementById( 'spp-preflight-results' );
			out.textContent = <?php echo wp_json_encode( __( 'Running readiness check…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			post( 'spp_preflight_check', pf.getAttribute( 'data-nonce' ), function ( err, j ) {
				pf.disabled = false;
				if ( err || ! j || ! j.success || ! j.data || ! j.data.rows ) {
					out.textContent = ( j && j.data && j.data.message ) ? j.data.message : <?php echo wp_json_encode( __( 'Readiness check failed to run.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					return;
				}
					out.textContent = '';
					j.data.rows.forEach( function ( row ) {
						var d = document.createElement( 'div' );
						d.className = 'spp-pf-row';
						var icon = document.createElement( 'span' );
						icon.className = row.ok ? 'spp-ok' : 'spp-warn';
						icon.textContent = row.ok ? '\u2713' : '\u26a0';
						d.appendChild( icon );
						d.appendChild( document.createTextNode( ' ' + row.label ) );
						out.appendChild( d );
					} );
			} );
		} );
	}

	// 3.8.0 — Payment method compatibility table.
	function sppCompatBadge( verdict ) {
		if ( verdict === 'compatible' ) { return { cls: 'spp-badge-ok', label: <?php echo wp_json_encode( __( 'Compatible', 'bsd-woo-stripe-connect-split-pay' ) ); ?> }; }
		if ( verdict === 'incompatible' ) { return { cls: 'spp-badge-no', label: <?php echo wp_json_encode( __( 'Incompatible', 'bsd-woo-stripe-connect-split-pay' ) ); ?> }; }
		return { cls: 'spp-badge-warn', label: <?php echo wp_json_encode( __( 'Unverified', 'bsd-woo-stripe-connect-split-pay' ) ); ?> };
	}
	function sppMethodLabel( r ) {
		return r.title || r.id;
	}
	function sppMethodSymbol( verdict ) {
		if ( verdict === 'compatible' ) { return '✓'; }
		if ( verdict === 'incompatible' ) { return '✗'; }
		return '⚠';
	}
	// One box per plugin, payment methods nested — collapses the repeated rows.
	function sppCompatGroup( d ) {
		var box = document.createElement( 'div' );
		box.className = 'spp-compat-group';

		var head = document.createElement( 'div' );
		head.className = 'spp-compat-grouphead';
		var gv = d.uniform || 'mixed';
		var b = ( gv === 'mixed' )
			? { cls: 'spp-badge-warn', label: <?php echo wp_json_encode( __( 'Mixed', 'bsd-woo-stripe-connect-split-pay' ) ); ?> }
			: sppCompatBadge( gv );
		var bs = document.createElement( 'span' );
		bs.className = 'spp-compat-badge ' + b.cls;
		bs.textContent = b.label;
		head.appendChild( bs );

		var name = document.createElement( 'span' );
		name.className = 'spp-compat-plugin';
		name.textContent = d.name;
		head.appendChild( name );

		var n = d.methods.length;
		var meta = document.createElement( 'span' );
		meta.className = 'spp-muted spp-compat-count';
		meta.textContent = '· ' + n + ' ' + ( n === 1
			? <?php echo wp_json_encode( __( 'method', 'bsd-woo-stripe-connect-split-pay' ) ); ?>
			: <?php echo wp_json_encode( __( 'methods', 'bsd-woo-stripe-connect-split-pay' ) ); ?> );
		head.appendChild( meta );

		if ( d.anyVerified ) {
			var vb = document.createElement( 'span' );
			vb.className = 'spp-compat-verified';
			vb.textContent = <?php echo wp_json_encode( '· ' . __( 'verified', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			head.appendChild( vb );
		}
		box.appendChild( head );

		if ( d.uniform ) {
			// Uniform verdict — one shared reason, then a compact comma list.
			var rep = null;
			d.methods.forEach( function ( r ) { if ( ! rep && r.enabled !== false ) { rep = r; } } );
			rep = rep || d.methods[0];
			var rsn = document.createElement( 'div' );
			rsn.className = 'spp-compat-reason';
			rsn.textContent = ( rep.reason || '' ) + ( rep.note ? ( ' — ' + rep.note ) : '' );
			box.appendChild( rsn );

			var inline = document.createElement( 'div' );
			inline.className = 'spp-compat-methods spp-methods-inline';
			// Collapse identical method labels (e.g. WooPayments' 18 same-titled
			// sub-methods) into one chip with a ×N count, so a group never repeats
			// the same name down the list.
			var seen = {}, uniq = [];
			d.methods.forEach( function ( r ) {
				var label = sppMethodLabel( r );
				if ( ! seen[ label ] ) { seen[ label ] = { label: label, n: 0, on: false }; uniq.push( seen[ label ] ); }
				seen[ label ].n++;
				if ( r.enabled !== false ) { seen[ label ].on = true; }
			} );
			uniq.forEach( function ( u ) {
				var chip = document.createElement( 'span' );
				chip.className = 'spp-method' + ( u.on ? '' : ' spp-method-off' );
				chip.textContent = u.label + ( u.n > 1 ? ' ×' + u.n : '' );
				inline.appendChild( chip );
			} );
			box.appendChild( inline );
		} else {
			// Mixed — show each method with its own verdict symbol + reason.
			var stacked = document.createElement( 'div' );
			stacked.className = 'spp-compat-methods';
			d.methods.forEach( function ( r ) {
				var line = document.createElement( 'div' );
				line.className = 'spp-method-line';
				var sym = document.createElement( 'span' );
				sym.className = 'spp-method-sym ' + sppCompatBadge( r.verdict ).cls;
				sym.textContent = sppMethodSymbol( r.verdict );
				line.appendChild( sym );
				var lab = document.createElement( 'span' );
				lab.className = 'spp-method' + ( r.enabled === false ? ' spp-method-off' : '' );
				lab.textContent = sppMethodLabel( r );
				line.appendChild( lab );
				if ( r.verified ) {
					var mv = document.createElement( 'span' );
					mv.className = 'spp-compat-verified';
					mv.textContent = <?php echo wp_json_encode( '· ' . __( 'verified', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					line.appendChild( mv );
				}
				var rs = document.createElement( 'span' );
				rs.className = 'spp-method-reason spp-muted';
				rs.textContent = ( r.reason ? ' — ' + r.reason : '' ) + ( r.note ? ( ' — ' + r.note ) : '' );
				line.appendChild( rs );
				stacked.appendChild( line );
			} );
			box.appendChild( stacked );
		}
		return box;
	}
	function sppRenderCompat( rows ) {
		var t = document.getElementById( 'spp-compat-table' );
		if ( ! t ) { return; }
		t.innerHTML = '';
		if ( ! rows || ! rows.length ) {
			var e = document.createElement( 'p' );
			e.className = 'spp-muted';
			e.textContent = <?php echo wp_json_encode( __( 'No payment gateways detected.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			t.appendChild( e );
			return;
		}
		// Group rows by their owning plugin so each plugin shows once with its
		// payment methods nested, instead of one flat row per method.
		var rank = { compatible: 0, unknown: 1, incompatible: 2 };
		var fallback = <?php echo wp_json_encode( __( 'Other', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
		var groups = {}, order = [];
		rows.forEach( function ( r ) {
			var key = r.plugin || fallback;
			if ( ! groups[ key ] ) { groups[ key ] = []; order.push( key ); }
			groups[ key ].push( r );
		} );
		var descs = order.map( function ( nm ) {
			var methods = groups[ nm ];
			var counts = {}, anyEnabled = false, anyVerified = false, best = 'incompatible';
			methods.forEach( function ( r ) {
				counts[ r.verdict ] = ( counts[ r.verdict ] || 0 ) + 1;
				if ( r.enabled !== false ) { anyEnabled = true; }
				if ( r.verified ) { anyVerified = true; }
				if ( rank[ r.verdict ] < rank[ best ] ) { best = r.verdict; }
			} );
			var vk = Object.keys( counts );
			return {
				name: nm, methods: methods, uniform: ( vk.length === 1 ? vk[0] : null ),
				anyEnabled: anyEnabled, anyVerified: anyVerified, best: best
			};
		} );
		// Enabled plugins first, then most-compatible, then alphabetical.
		descs.sort( function ( a, b ) {
			if ( a.anyEnabled !== b.anyEnabled ) { return a.anyEnabled ? -1 : 1; }
			if ( rank[ a.best ] !== rank[ b.best ] ) { return rank[ a.best ] - rank[ b.best ]; }
			return a.name.localeCompare( b.name );
		} );
		descs.forEach( function ( d ) { t.appendChild( sppCompatGroup( d ) ); } );
	}
	sppRenderCompat( window.sppCompatRows || [] );

	var vc = document.getElementById( 'spp-verify-compat' );
	if ( vc ) {
		vc.addEventListener( 'click', function () {
			vc.disabled = true;
			var orig = vc.textContent;
			vc.textContent = <?php echo wp_json_encode( __( 'Verifying…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			post( 'spp_verify_gateway_compat', vc.getAttribute( 'data-nonce' ), function ( err, j ) {
				vc.disabled = false;
				vc.textContent = orig;
				var m = document.getElementById( 'spp-compat-msg' );
				if ( ! err && j && j.success && j.data && j.data.rows ) {
					sppRenderCompat( j.data.rows );
					if ( m ) { m.textContent = j.data.message || ''; m.style.color = j.data.message ? '#bd8600' : ''; }
				} else if ( m ) {
					m.textContent = ( j && j.data && j.data.message ) ? j.data.message : <?php echo wp_json_encode( __( 'Verification could not run. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					m.style.color = '#b32d2e';
				}
			} );
		} );
	}
}() );
</script>
