<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SplitPay\Core\IntegrationRegistry;
use SplitPay\Core\ConnectedAccounts;
use SplitPay\Core\MarketplaceRegistry;

$registry       = IntegrationRegistry::getInstance();
$integrations   = $registry->getAll();
$accounts       = new ConnectedAccounts();
$total_accounts = count( $accounts->vendorsByMode() );

// 3.8.0 (sc-7133) — marketplace adapters present on this site (WCFM, …). The
// Marketplaces section at the bottom of this tab renders one card each; the
// list is empty on a plain store, so the whole section is skipped there.
$spp_marketplaces = class_exists( MarketplaceRegistry::class )
	? MarketplaceRegistry::getInstance()->getPresent()
	: array();

// PRO gate + a single section nonce for every marketplace control (settings,
// action buttons, per-plan overrides). Non-premium sees disabled controls + an
// Upgrade link rather than hidden features.
$spp_mp_premium = function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' )
	&& \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only()
	&& \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
$spp_mp_nonce   = wp_create_nonce( 'spp_marketplace' );
$spp_mp_upgrade = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings-pricing' );

$manage_stripe_urls = [
	'wc_stripe'                 => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' ),
	'wc_stripe_payment_plugins' => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe_api' ),
	'fluentcart_stripe'         => admin_url( 'admin.php?page=fluent-cart#/settings/payments/stripe' ),
];

// Per-gateway canonical key options (Save key writes these — same allowlist the
// spp_save_gateway_key AJAX validates against). wc_stripe's pair IS the single
// platform key, so it is surfaced once in the Platform card, not per gateway.
$spp_key_options = [
	'wc_stripe'                 => [ 'spp_wc_stripe_test_secret_key', 'spp_wc_stripe_live_secret_key' ],
	'wc_stripe_payment_plugins' => [ 'spp_pp_stripe_test_secret_key', 'spp_pp_stripe_live_secret_key' ],
	'fluentcart_stripe'         => [ 'spp_fc_stripe_test_secret_key', 'spp_fc_stripe_live_secret_key' ],
];

// --- Platform (single universal key) snapshot — no Stripe call. -------------
$spp_option_string = static function ( $option_name ) {
	$value = get_option( $option_name, '' );
	return is_scalar( $value ) ? (string) $value : '';
};
$spp_fallback_mode = $spp_option_string( 'spp_platform_confirmed_mode' );
$spp_disp_mode     = function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' )
	? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode()
	: ( $spp_fallback_mode !== '' ? $spp_fallback_mode : 'test' );
$spp_disp_mode = is_scalar( $spp_disp_mode ) && (string) $spp_disp_mode === 'live' ? 'live' : 'test';
$spp_is_test = ( $spp_disp_mode !== 'live' );
$spp_readiness_by_mode = class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
	? array(
		'test' => \SplitPay\Core\ReadinessEvaluator::local( 'test' ),
		'live' => \SplitPay\Core\ReadinessEvaluator::local( 'live' ),
	)
	: array( 'test' => array(), 'live' => array() );
$spp_integration_modes = class_exists( '\\SplitPay\\Core\\IntegrationModes' )
	? \SplitPay\Core\IntegrationModes::snapshot()
	: array();
$spp_active_mode_ids = array();
foreach ( $spp_integration_modes as $spp_integration_mode ) {
	if ( (string) ( $spp_integration_mode['mode'] ?? '' ) === $spp_disp_mode ) {
		$spp_active_mode_ids[] = (string) ( $spp_integration_mode['id'] ?? '' );
	}
}
$spp_readiness = class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
	? \SplitPay\Core\ReadinessEvaluator::integrationsLocal(
		$spp_disp_mode,
		$spp_active_mode_ids,
		$spp_readiness_by_mode[ $spp_disp_mode ]
	)
	: $spp_readiness_by_mode[ $spp_disp_mode ];
$spp_acct_id    = ! empty( $spp_readiness['platform']['identity_verified'] )
	? (string) ( $spp_readiness['platform']['account_id'] ?? '' )
	: '';
$spp_acct_name  = ! empty( $spp_readiness['platform']['identity_verified'] )
	? (string) ( $spp_readiness['platform']['name'] ?? '' )
	: '';
// Only presence is rendered. Reuse the evaluator's scalar-safe candidate-key
// projection so malformed options never become printable "Array" values.
$spp_plat_test = ! empty( $spp_readiness_by_mode['test']['key']['detected'] ) ? 'saved' : '';
$spp_plat_live = ! empty( $spp_readiness_by_mode['live']['key']['detected'] ) ? 'saved' : '';

$spp_saved_secret_label = __( 'Saved', 'bsd-woo-stripe-connect-split-pay' );

// Compare only explicitly verified, stored identities; rendering must not call Stripe.
$platformIds = [];
foreach (
	array(
		'test' => __( 'Test mode', 'bsd-woo-stripe-connect-split-pay' ),
		'live' => __( 'Live mode', 'bsd-woo-stripe-connect-split-pay' ),
	) as $spp_identity_mode => $spp_identity_label
) {
	$mode_readiness = $spp_readiness_by_mode[ $spp_identity_mode ];
	if ( ! empty( $mode_readiness['platform']['identity_verified'] ) ) {
		$pid = trim( (string) ( $mode_readiness['platform']['account_id'] ?? '' ) );
		if ( $pid !== '' ) {
			$platformIds[ $spp_identity_label ] = $pid;
		}
	}
}
$uniquePlatforms = array_unique( array_values( $platformIds ) );
?>
<style>
.spp-int{max-width:900px;margin-top:18px}
.spp-int .spp-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 22px;margin:0 0 16px}
.spp-int .spp-card-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:6px}
.spp-int .spp-card-head h3{margin:0;font-size:15px;color:#1d2327}
.spp-int .spp-help{margin:2px 0 0;color:#646970;font-size:12.5px}
.spp-int .spp-sub{margin:2px 0 0;color:#50575e;font-size:13px}
.spp-int code{font-size:12px;background:#f0f0f1;padding:1px 6px;border-radius:4px}
.spp-int .spp-badge{display:inline-block;padding:2px 10px;border-radius:11px;font-size:11px;font-weight:700;white-space:nowrap}
.spp-int .spp-badge-test{background:#f6e7c1;color:#7a5c00}
.spp-int .spp-badge-live{background:#d4edda;color:#155724}
.spp-int .spp-badge-on{background:#e5f5e8;color:#135e2b}
.spp-int .spp-badge-off{background:#e2e4e7;color:#50575e}
.spp-int .spp-badge-no{background:#fce8e8;color:#b32d2e}
.spp-int .spp-ok{color:#1a7f37;font-weight:700}
.spp-int .spp-connected{margin:6px 0 0;font-size:13px}
/* Platform key fields */
.spp-int .spp-keys{display:flex;flex-wrap:wrap;gap:16px;margin-top:14px}
/* 3.8.8: key box, Show and Save on one row; the result message in its own box underneath. */
.spp-int .spp-key-field-group{flex:1 1 320px;min-width:280px;display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:6px;align-items:center;align-content:start}
.spp-int .spp-key-field-group label,.spp-int .spp-key-field-group .spp-mask,.spp-int .spp-key-field-group .spp-key-status{grid-column:1 / -1}
.spp-int .spp-key-field-group label{font-size:12px;font-weight:600;display:flex;align-items:center;gap:6px;margin-bottom:0}
.spp-int .spp-key-field-group .button{margin:0}
.spp-int .spp-key-status{font-size:12.5px;line-height:1.5}
.spp-int .spp-key-status:empty{display:none}
.spp-int .spp-key-status.is-busy{color:#50575e}
.spp-int .spp-key-status.is-error{padding:8px 10px;background:#fcf0f1;border-left:3px solid #d63638;border-radius:2px;color:#8a2424}
.spp-int .spp-key-status.is-ok{padding:8px 10px;background:#edfaef;border-left:3px solid #00a32a;border-radius:2px;color:#135e2b}
.spp-int .spp-tag{padding:1px 6px;border-radius:3px;font-size:10px;font-weight:700}
.spp-int .spp-tag-active{background:#d4edda;color:#155724}
.spp-int .spp-tag-current{background:#cce5ff;color:#004085}
.spp-int .spp-mask{font-size:11px;color:#50575e;display:block;margin-bottom:3px}
.spp-int .spp-platform-key-input{width:100%;font-size:12px}
.spp-int .spp-warn{margin-top:10px;padding:10px 14px;background:#fff3cd;border:1px solid #ffe69c;border-radius:6px;color:#7a5c00;font-size:12.5px}
/* Gateway rows */
.spp-int .spp-gw-group{margin-top:6px}
.spp-int .spp-gw-grouphead{display:flex;align-items:center;gap:8px;margin:14px 0 6px;font-size:12px;font-weight:700;color:#1d2327;text-transform:uppercase;letter-spacing:.4px}
.spp-int .spp-gw-grouphead .spp-ver{font-weight:400;text-transform:none;letter-spacing:0;color:#646970}
.spp-int .spp-gw-row{border:1px solid #e2e4e7;border-radius:6px;padding:11px 14px;margin-bottom:8px;background:#fcfcfd}
.spp-int .spp-gw-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.spp-int .spp-gw-name{font-weight:600;font-size:13px}
.spp-int .spp-gw-meta{color:#646970;font-size:12px}
.spp-int .spp-gw-key{color:#50575e;font-size:12px;margin-left:auto}
.spp-int .spp-gw-actions{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:9px}
.spp-int .spp-gw-actions .button{font-size:12px}
.spp-int .spp-linkbtn{background:none;border:0;color:#2271b1;cursor:pointer;font-size:12px;padding:0}
.spp-int .spp-adv{display:none;margin-top:11px;padding-top:11px;border-top:1px dashed #e2e4e7}
.spp-int .spp-adv.spp-open{display:block}
.spp-int .spp-adv .spp-overlay-actions{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.spp-int .spp-status{font-size:12px;margin-left:4px}
/* 3.8.0 per-vendor dual-mode table */
.spp-int .spp-vtable{width:100%;border-collapse:collapse;margin-top:10px;font-size:13px}
.spp-int .spp-vtable th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.4px;color:#646970;padding:6px 10px;border-bottom:1px solid #e2e4e7}
.spp-int .spp-vtable td{padding:9px 10px;border-bottom:1px solid #f0f0f1;vertical-align:top}
.spp-int .spp-vname{font-weight:600}
.spp-int .spp-vemail{color:#8c8f94;font-size:12px}
.spp-int .spp-vmode{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;white-space:nowrap}
.spp-int .spp-dot{width:9px;height:9px;border-radius:50%;display:inline-block;flex:0 0 auto}
.spp-int .spp-dot-live{background:#22a447}
.spp-int .spp-dot-test{background:#dba617}
.spp-int .spp-dot-off{background:#c3c4c7}
.spp-int .spp-vmode-off{color:#a7aaad;font-weight:400}
.spp-int .spp-vid{display:block;color:#8c8f94;font-size:11px;margin-top:1px}
/* 3.8.0 — Marketplaces section (WCFM, …) */
.spp-int .spp-marketplaces{margin-top:28px}
.spp-int .spp-marketplaces > h2{font-size:15px;margin:0 0 4px;color:#1d2327}
.spp-int .spp-mp-intro{margin:0 0 14px;color:#646970;font-size:12.5px}
.spp-int .spp-chips{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0 2px}
.spp-int .spp-chip{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:12px;font-size:11.5px;font-weight:600;border:1px solid #dcdcde;background:#f6f7f7;color:#646970}
.spp-int .spp-chip .spp-chip-dot{width:8px;height:8px;border-radius:50%;background:#c3c4c7;flex:0 0 auto}
.spp-int .spp-chip-on{background:#e5f5e8;border-color:#b7e4c0;color:#1a7f37}
.spp-int .spp-chip-on .spp-chip-dot{background:#22a447}
.spp-int .spp-chip-ver{color:#8c8f94;font-weight:400}
.spp-int .spp-checks{list-style:none;margin:12px 0 0;padding:0}
.spp-int .spp-checks li{padding:6px 0;display:flex;gap:8px;align-items:flex-start;font-size:13px;border-bottom:1px solid #f4f4f5}
.spp-int .spp-checks li:last-child{border-bottom:0}
.spp-int .spp-chk-ico{flex:0 0 auto;font-weight:700;line-height:1.45}
.spp-int .spp-chk-ok .spp-chk-ico{color:#1a7f37}
.spp-int .spp-chk-warn .spp-chk-ico{color:#bd8600}
.spp-int .spp-chk-off .spp-chk-ico{color:#a7aaad}
.spp-int .spp-chk-info .spp-chk-ico{color:#2271b1}
.spp-int .spp-chk-label{font-weight:600;color:#1d2327}
.spp-int .spp-chk-val{color:#50575e;margin-left:auto;text-align:right;padding-left:12px}
.spp-int .spp-chk-warn .spp-chk-val{color:#8a6100}
.spp-int .spp-mp-settings{margin-top:14px;padding-top:12px;border-top:1px dashed #e2e4e7}
.spp-int .spp-mp-pro{margin:0 0 10px;padding:8px 12px;background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;font-size:12.5px;color:#0a4b78}
.spp-int .spp-mp-row{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:0 0 10px}
.spp-int .spp-mp-toggle{display:inline-flex;align-items:center;gap:8px;cursor:pointer}
.spp-int .spp-mp-label{font-size:13px;font-weight:600;color:#1d2327}
.spp-int .spp-mp-row select{font-size:13px}
.spp-int .spp-mp-help{flex:1 1 100%;color:#646970;font-size:12px;margin:0}
.spp-int .spp-mp-doc{white-space:nowrap;font-weight:500;text-decoration:none}
.spp-int .spp-mp-doc:hover{text-decoration:underline}
.spp-int .spp-chk-doc{margin-left:6px;font-size:11px;font-weight:500;white-space:nowrap;text-decoration:none}
.spp-int .spp-chk-doc:hover{text-decoration:underline;opacity:1}
.spp-int .spp-mp-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:6px}
.spp-int .spp-mp-actions .button{font-size:12px}
.spp-int .spp-mp-status{font-size:12px}
.spp-int .spp-mp-plan-override{width:84px;font-size:12px}
</style>

<div class="spp-int">

	<?php
	// 3.8.x (P1 guided UX) — detected-mode banner + universal readiness checklist.
	// Each store type (standalone / WCFM / Dokan) instantly sees WHICH mode it's in
	// and the steps left to take a split payment. The per-marketplace cards below add
	// mode-specific depth; this top banner is the orientation layer so nobody
	// configures a marketplace they don't run. Mode strings are built unescaped here
	// and escaped at the echo site.
	$spp_mp_active_count = count( $spp_marketplaces );
	if ( $spp_mp_active_count === 1 ) {
		$spp_first_mp   = reset( $spp_marketplaces );
		/* translators: %s: marketplace name, e.g. WCFM. */
		$spp_mode_label = sprintf( __( '%s marketplace detected', 'bsd-woo-stripe-connect-split-pay' ), $spp_first_mp->label() );
		$spp_mode_desc  = __( 'Split Pay moves the money via Stripe Connect; this marketplace keeps owning vendor identity, dashboards and registration. Configure it in the Marketplace integrations section below.', 'bsd-woo-stripe-connect-split-pay' );
		$spp_mode_color = '#22a447';
		$spp_mode_badge = 'spp-badge-on';
		$spp_mode_tag   = __( 'Marketplace', 'bsd-woo-stripe-connect-split-pay' );
	} elseif ( $spp_mp_active_count > 1 ) {
		$spp_labels = array();
		foreach ( $spp_marketplaces as $spp_m ) {
			$spp_labels[] = $spp_m->label();
		}
		/* translators: %s: comma-separated marketplace names. */
		$spp_mode_label = sprintf( __( 'Multiple marketplaces detected (%s)', 'bsd-woo-stripe-connect-split-pay' ), implode( ', ', $spp_labels ) );
		$spp_mode_desc  = __( 'Split Pay is designed for one marketplace at a time. Keep only the one you use active to avoid conflicting vendor payouts (see the warning above).', 'bsd-woo-stripe-connect-split-pay' );
		$spp_mode_color = '#dba617';
		$spp_mode_badge = 'spp-badge-test';
		$spp_mode_tag   = __( 'Conflict', 'bsd-woo-stripe-connect-split-pay' );
	} else {
		$spp_mode_label = __( 'Standalone — no marketplace plugin', 'bsd-woo-stripe-connect-split-pay' );
		$spp_mode_desc  = __( 'Split Pay is running on its own. Add recipient accounts and set a per-product or global split — marketplace-specific options stay hidden until a supported marketplace is active.', 'bsd-woo-stripe-connect-split-pay' );
		$spp_mode_color = '#2271b1';
		$spp_mode_badge = 'spp-badge-off';
		$spp_mode_tag   = __( 'Standalone', 'bsd-woo-stripe-connect-split-pay' );
	}

	// Readiness stays factored: a saved key is not a verified platform identity,
	// and a stored account id is not an active transfers capability.
	$spp_key_detected   = ! empty( $spp_readiness['key']['detected'] );
	$spp_ready_platform = ! empty( $spp_readiness['platform']['identity_verified'] );
	$spp_ready           = ! empty( $spp_readiness['ready'] );
	$spp_routed_ids      = (array) ( $spp_readiness['routing']['recipient_ids'] ?? array() );
	$spp_routed_count    = count( $spp_routed_ids );
	$spp_product_routing = ! empty( $spp_readiness['routing']['product'] );
	$spp_recipient_state = (string) ( $spp_readiness['recipient_state'] ?? 'unknown' );
	$spp_recipient_label = $spp_mp_active_count >= 1
		? __( 'Vendor Stripe accounts connected', 'bsd-woo-stripe-connect-split-pay' )
		: __( 'Connected recipient accounts', 'bsd-woo-stripe-connect-split-pay' );
	if ( $spp_ready ) {
		$spp_readiness_label = __( 'ready', 'bsd-woo-stripe-connect-split-pay' );
	} elseif ( ! $spp_key_detected ) {
		$spp_readiness_label = __( 'not ready (platform key missing)', 'bsd-woo-stripe-connect-split-pay' );
	} elseif ( ! $spp_ready_platform ) {
		$spp_readiness_label = __( 'not ready (platform identity unverified)', 'bsd-woo-stripe-connect-split-pay' );
	} elseif ( $spp_routed_count === 0 ) {
		$spp_readiness_label = __( 'not ready (no executable routing)', 'bsd-woo-stripe-connect-split-pay' );
	} else {
		$spp_readiness_label = sprintf(
			/* translators: %s: canonical routed-recipient capability state. */
			__( 'not ready (%s)', 'bsd-woo-stripe-connect-split-pay' ),
			$spp_recipient_state
		);
	}
	$spp_routed_summary = sprintf(
		/* translators: 1: routed recipient count, 2: selected-mode readiness label. */
		__( '%1$d routed — %2$s', 'bsd-woo-stripe-connect-split-pay' ),
		$spp_routed_count,
		$spp_readiness_label
	);
	?>
	<div class="spp-card" style="border-left:4px solid <?php echo esc_attr( $spp_mode_color ); ?>">
		<div class="spp-card-head">
			<h3><?php echo esc_html( $spp_mode_label ); ?></h3>
			<span class="spp-badge <?php echo esc_attr( $spp_mode_badge ); ?>"><?php echo esc_html( $spp_mode_tag ); ?></span>
		</div>
		<p class="spp-help"><?php echo esc_html( $spp_mode_desc ); ?></p>
		<ul class="spp-checks">
			<li class="<?php echo $spp_ready_platform ? 'spp-chk-ok' : 'spp-chk-warn'; ?>">
				<span class="spp-chk-ico"><?php echo $spp_ready_platform ? '&#10003;' : '&#9888;'; ?></span>
				<span class="spp-chk-label"><?php esc_html_e( 'Stripe platform identity', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				<span class="spp-chk-val"><?php echo $spp_ready_platform ? esc_html__( 'Verified', 'bsd-woo-stripe-connect-split-pay' ) : ( ! empty( $spp_readiness['key']['detected'] ) ? esc_html__( 'Key saved; run a check', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Add your key below', 'bsd-woo-stripe-connect-split-pay' ) ); ?></span>
			</li>
			<li class="<?php echo $spp_ready ? 'spp-chk-ok' : 'spp-chk-warn'; ?>">
				<span class="spp-chk-ico"><?php echo $spp_ready ? '&#10003;' : '&#9888;'; ?></span>
				<span class="spp-chk-label"><?php echo esc_html( $spp_recipient_label ); ?></span>
				<span class="spp-chk-val"><?php echo esc_html( $spp_routed_summary ); ?></span>
			</li>
			<li class="<?php echo $spp_product_routing ? 'spp-chk-ok' : 'spp-chk-info'; ?>">
				<span class="spp-chk-ico"><?php echo $spp_product_routing ? '&#10003;' : '&#8505;'; ?></span>
				<span class="spp-chk-label"><?php esc_html_e( 'Product-level routing', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				<span class="spp-chk-val"><?php echo $spp_product_routing ? esc_html__( 'Configured', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Not configured', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
			</li>
			<li class="spp-chk-info">
				<span class="spp-chk-ico">&#8505;</span>
				<span class="spp-chk-label"><?php esc_html_e( 'Place a test order to confirm a transfer fires', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				<span class="spp-chk-val"><a class="spp-chk-doc" href="https://docs.splitpayplugin.com/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'How to test', 'bsd-woo-stripe-connect-split-pay' ); ?></a></span>
			</li>
		</ul>
	</div>

	<?php if ( count( $uniquePlatforms ) > 1 ) : ?>
		<div class="spp-card" style="border-left:4px solid #dba617">
			<div class="spp-card-head"><h3><?php esc_html_e( 'Heads up: multiple Stripe platform accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></h3></div>
			<p class="spp-help"><?php esc_html_e( 'Your verified Test and Live modes point at different Stripe platform accounts. A transfer only succeeds when the connected account belongs to the same platform that processed the payment.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<ul style="margin:8px 0 0 18px;list-style:disc;font-size:12.5px;color:#50575e">
				<?php foreach ( $platformIds as $gwName => $pid ) : ?>
					<li><?php echo esc_html( $gwName ); ?> — <code><?php echo esc_html( $pid ); ?></code></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<!-- Platform key — the single universal key powering every gateway. -->
	<div class="spp-card">
		<div class="spp-card-head">
			<h3><?php esc_html_e( 'Your Stripe platform key', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
			<span class="spp-badge <?php echo $spp_is_test ? 'spp-badge-test' : 'spp-badge-live'; ?>">
				<?php echo $spp_is_test ? esc_html__( 'Test mode', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Live mode', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</span>
		</div>
		<?php if ( $spp_acct_id !== '' ) : ?>
			<p class="spp-connected"><span class="spp-ok">&#10003;</span>
				<?php
				printf(
					/* translators: 1: Stripe account name, 2: account id. */
					esc_html__( 'Connected to %1$s', 'bsd-woo-stripe-connect-split-pay' ),
					'<strong>' . esc_html( $spp_acct_name !== '' ? $spp_acct_name : __( 'your Stripe account', 'bsd-woo-stripe-connect-split-pay' ) ) . '</strong>'
				);
				?>
				<code><?php echo esc_html( $spp_acct_id ); ?></code>
			</p>
		<?php endif; ?>
		<p class="spp-help"><?php esc_html_e( 'This is the default transfer key for WooCommerce Stripe, FluentCart when no override is saved, and supported fallback gateways. Payment Plugins uses the matching key in its row below for readiness, account sync, and the row-level check.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

		<?php
		$spp_plat_current = $spp_is_test ? $spp_plat_test : $spp_plat_live;
		if ( $spp_plat_current === '' ) :
			?>
			<div class="spp-warn">
				<strong><?php esc_html_e( 'Platform secret key required.', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
				<?php
				printf(
					/* translators: %s: "test" or "live". */
					esc_html__( ' Add your Stripe %s secret key (Stripe Dashboard → Developers → API keys) to enable transfers, read-only webhook checks and connected-account management.', 'bsd-woo-stripe-connect-split-pay' ),
					$spp_is_test ? esc_html__( 'test', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'live', 'bsd-woo-stripe-connect-split-pay' )
				);
				?>
			</div>
		<?php endif; ?>

		<div class="spp-keys">
			<div class="spp-key-field-group">
				<label for="spp-platform-key-wc-test">
					<?php esc_html_e( 'Test secret key', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php if ( $spp_plat_test !== '' ) : ?><span class="spp-tag spp-tag-active"><?php esc_html_e( 'SET', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?>
					<?php if ( $spp_is_test ) : ?><span class="spp-tag spp-tag-current"><?php esc_html_e( 'CURRENT', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?>
				</label>
				<?php if ( $spp_plat_test !== '' ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
				<input type="password" id="spp-platform-key-wc-test" class="spp-platform-key-input" autocomplete="new-password" data-option="spp_wc_stripe_test_secret_key" placeholder="sk_test_..." value="" />
				<button type="button" class="button spp-secret-reveal" aria-controls="spp-platform-key-wc-test" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
				<button type="button" class="button spp-save-platform-key-btn"><?php esc_html_e( 'Save test key', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
				<span class="spp-key-status" role="status" aria-live="polite"></span>
			</div>
			<div class="spp-key-field-group">
				<label for="spp-platform-key-wc-live">
					<?php esc_html_e( 'Live secret key', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php if ( $spp_plat_live !== '' ) : ?><span class="spp-tag spp-tag-active"><?php esc_html_e( 'SET', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?>
					<?php if ( ! $spp_is_test ) : ?><span class="spp-tag spp-tag-current"><?php esc_html_e( 'CURRENT', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?>
				</label>
				<?php if ( $spp_plat_live !== '' ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
				<input type="password" id="spp-platform-key-wc-live" class="spp-platform-key-input" autocomplete="new-password" data-option="spp_wc_stripe_live_secret_key" placeholder="sk_live_..." value="" />
				<button type="button" class="button spp-secret-reveal" aria-controls="spp-platform-key-wc-live" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
				<button type="button" class="button spp-save-platform-key-btn"><?php esc_html_e( 'Save live key', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
				<span class="spp-key-status" role="status" aria-live="polite"></span>
			</div>
		</div>
	</div>

	<!-- Detected gateways — compact status rows, advanced key/accounts collapsed. -->
	<div class="spp-card">
		<div class="spp-card-head">
			<h3><?php esc_html_e( 'Payment gateways', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
			<span class="spp-help"><?php
				printf(
					/* translators: %d: number of synced Stripe accounts. */
					esc_html( _n( '%d synced account', '%d synced accounts', (int) $total_accounts, 'bsd-woo-stripe-connect-split-pay' ) ),
					(int) $total_accounts
				);
			?></span>
		</div>
			<p class="spp-help"><?php esc_html_e( 'Stripe gateways detected on your store. Each active gateway shows the exact transfer-key source it will use.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

		<?php if ( empty( $integrations ) ) : ?>
			<p class="spp-sub" style="margin-top:14px"><?php esc_html_e( 'No integrations registered yet.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<?php else : ?>
			<?php foreach ( $integrations as $integration ) :
				$int_active   = $integration->isActive();
				$int_badge    = $int_active ? 'spp-badge-on' : ( $integration->isInstalled() ? 'spp-badge-off' : 'spp-badge-no' );
				$int_state    = $int_active ? __( 'Active', 'bsd-woo-stripe-connect-split-pay' ) : ( $integration->isInstalled() ? __( 'Inactive', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Not found', 'bsd-woo-stripe-connect-split-pay' ) );
				$gateways     = method_exists( $integration, 'getAllGatewayCandidates' ) ? $integration->getAllGatewayCandidates() : $integration->getGatewayAdapters();
				$int_version  = $integration->getVersion();
			?>
				<div class="spp-gw-group">
					<div class="spp-gw-grouphead">
						<span><?php echo esc_html( $integration->getName() ); ?></span>
						<span class="spp-badge <?php echo esc_attr( $int_badge ); ?>"><?php echo esc_html( $int_state ); ?></span>
						<?php if ( $int_version ) : ?><span class="spp-ver"><?php /* translators: %s: version */ printf( esc_html__( 'v%s', 'bsd-woo-stripe-connect-split-pay' ), esc_html( $int_version ) ); ?></span><?php endif; ?>
					</div>

					<?php foreach ( $gateways as $gateway ) :
						$gw_id         = $gateway->getId();
						$gw_active     = $gateway->isActive();
						$is_wc         = ( $gw_id === 'wc_stripe' );
						$gw_mode_id    = $gw_active && ! $gateway->isTestMode() ? 'live' : 'test';
						$gw_readiness  = $gw_active && class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
							? \SplitPay\Core\ReadinessEvaluator::integrationLocal(
								$gw_id,
								$gw_mode_id,
								$spp_readiness_by_mode[ $gw_mode_id ]
							)
							: array();
						$gw_key_saved  = ! empty( $gw_readiness['key']['detected'] );
						$gw_shared_key = ! empty( $gw_readiness['integration']['shares_mode_key'] );
						$gw_mode       = $gw_active ? ( $gw_mode_id === 'test' ? __( 'Test', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Live', 'bsd-woo-stripe-connect-split-pay' ) ) : '';
						$manage        = $manage_stripe_urls[ $gw_id ] ?? '';
						$adv_id        = 'spp-adv-' . sanitize_html_class( $gw_id );

						if ( ! $gw_active ) {
							$key_txt = '—';
						} elseif ( ! $gw_key_saved ) {
							$key_txt = __( 'Transfer key not set', 'bsd-woo-stripe-connect-split-pay' );
						} elseif ( $gw_shared_key ) {
							$key_txt = __( 'Uses platform key', 'bsd-woo-stripe-connect-split-pay' );
						} else {
							$key_txt = __( 'Own key saved', 'bsd-woo-stripe-connect-split-pay' );
						}
					?>
						<div class="spp-gw-row">
							<div class="spp-gw-top">
								<span class="spp-gw-name"><?php echo esc_html( $gateway->getName() ); ?></span>
								<span class="spp-badge <?php echo $gw_active ? 'spp-badge-on' : 'spp-badge-off'; ?>"><?php echo $gw_active ? esc_html__( 'Active', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Not installed', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php if ( $gw_mode ) : ?><span class="spp-gw-meta"><?php echo esc_html( $gw_mode ); ?></span><?php endif; ?>
								<span class="spp-gw-key"><?php echo esc_html( $key_txt ); ?></span>
							</div>
							<div class="spp-gw-actions">
								<?php if ( $gw_active ) : ?>
									<?php if ( $manage ) : ?><a href="<?php echo esc_url( $manage ); ?>" class="button"><?php esc_html_e( 'Manage in Stripe', 'bsd-woo-stripe-connect-split-pay' ); ?></a><?php endif; ?>
									<button type="button" class="button spp-sync-webhook-btn" data-gateway="<?php echo esc_attr( $gw_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'spp_sync_webhook' ) ); ?>"><?php echo esc_html( $is_wc ? __( 'Check Woo webhook', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Check Woo webhook on key', 'bsd-woo-stripe-connect-split-pay' ) ); ?></button>
									<span class="spp-sync-status" role="status" aria-live="polite"></span>
									<button type="button" class="spp-linkbtn spp-toggle-settings-btn" data-target="<?php echo esc_attr( $adv_id ); ?>"><?php esc_html_e( 'Advanced ▾', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
								<?php elseif ( $manage ) : ?>
									<a href="<?php echo esc_url( $manage ); ?>" class="button"><?php esc_html_e( 'Install plugin', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
								<?php endif; ?>
							</div>

							<?php if ( $gw_active ) : ?>
								<div id="<?php echo esc_attr( $adv_id ); ?>" class="spp-adv">
										<?php if ( ! $is_wc && isset( $spp_key_options[ $gw_id ] ) ) :
											$pk_test_opt = $spp_key_options[ $gw_id ][0];
											$pk_live_opt = $spp_key_options[ $gw_id ][1];
											$pk_test     = $spp_option_string( $pk_test_opt );
											$pk_live     = $spp_option_string( $pk_live_opt );
											$pk_test_id  = 'spp-platform-key-' . sanitize_html_class( $gw_id ) . '-test';
											$pk_live_id  = 'spp-platform-key-' . sanitize_html_class( $gw_id ) . '-live';
										?>
										<?php if ( $gw_id === 'wc_stripe_payment_plugins' ) : ?>
											<p class="spp-help" style="margin-bottom:8px"><?php esc_html_e( 'Recommended for Split Pay transfers and required for this row\'s readiness, account sync, and check. If empty, normal order transfers, delayed releases, guarded retries, and store-initiated refunds can fall back to Payment Plugins\' own same-mode secret key.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
										<?php else : ?>
											<p class="spp-help" style="margin-bottom:8px"><?php esc_html_e( 'Optional transfer-key override. If left empty, FluentCart transfers use the matching platform key saved above.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
										<?php endif; ?>
										<div class="spp-keys" style="margin-top:0">
											<div class="spp-key-field-group">
												<label for="<?php echo esc_attr( $pk_test_id ); ?>"><?php esc_html_e( 'Test secret key', 'bsd-woo-stripe-connect-split-pay' ); ?><?php if ( $pk_test !== '' ) : ?> <span class="spp-tag spp-tag-active"><?php esc_html_e( 'SET', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?></label>
												<?php if ( $pk_test !== '' ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
												<input type="password" id="<?php echo esc_attr( $pk_test_id ); ?>" class="spp-platform-key-input" autocomplete="new-password" data-option="<?php echo esc_attr( $pk_test_opt ); ?>" placeholder="sk_test_..." value="" />
												<button type="button" class="button spp-secret-reveal" aria-controls="<?php echo esc_attr( $pk_test_id ); ?>" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
												<button type="button" class="button spp-save-platform-key-btn"><?php esc_html_e( 'Save', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
												<span class="spp-key-status" role="status" aria-live="polite"></span>
											</div>
											<div class="spp-key-field-group">
												<label for="<?php echo esc_attr( $pk_live_id ); ?>"><?php esc_html_e( 'Live secret key', 'bsd-woo-stripe-connect-split-pay' ); ?><?php if ( $pk_live !== '' ) : ?> <span class="spp-tag spp-tag-active"><?php esc_html_e( 'SET', 'bsd-woo-stripe-connect-split-pay' ); ?></span><?php endif; ?></label>
												<?php if ( $pk_live !== '' ) : ?><span class="spp-mask"><?php echo esc_html( $spp_saved_secret_label ); ?></span><?php endif; ?>
												<input type="password" id="<?php echo esc_attr( $pk_live_id ); ?>" class="spp-platform-key-input" autocomplete="new-password" data-option="<?php echo esc_attr( $pk_live_opt ); ?>" placeholder="sk_live_..." value="" />
												<button type="button" class="button spp-secret-reveal" aria-controls="<?php echo esc_attr( $pk_live_id ); ?>" aria-pressed="false"><?php esc_html_e( 'Show', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
												<button type="button" class="button spp-save-platform-key-btn"><?php esc_html_e( 'Save', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
												<span class="spp-key-status" role="status" aria-live="polite"></span>
											</div>
										</div>
										<p class="spp-help"><?php esc_html_e( 'The read-only Woo webhook check uses only keys saved in this gateway section and looks for this site\'s WooCommerce Stripe endpoint. It never creates or changes endpoints.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
									<?php elseif ( $is_wc ) : ?>
										<p class="spp-help" style="margin-bottom:8px"><?php esc_html_e( 'This gateway uses your platform key (set above).', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
									<?php endif; ?>
									<div class="spp-overlay-actions">
										<button type="button" class="button spp-sync-accounts-btn" data-gateway="<?php echo esc_attr( $gw_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'spp_sync_accounts' ) ); ?>"><?php esc_html_e( 'Sync connected accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
										<button type="button" class="button spp-clear-accounts-btn" data-nonce="<?php echo esc_attr( wp_create_nonce( 'spp_clear_accounts' ) ); ?>"><?php esc_html_e( 'Clear synced accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
										<span class="spp-accounts-status" role="status" aria-live="polite"></span>
									</div>
								</div>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>

		<p class="spp-help" style="margin-top:14px">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=main' ) ); ?>"><?php esc_html_e( 'Manage transfer settings', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
		</p>
	</div>

	<!-- SC-7441: Connect Status owns the single detailed account table. -->
	<div class="spp-card">
		<div class="spp-card-head">
			<h3><?php esc_html_e( 'Connected-account readiness', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
		</div>
		<p class="spp-help"><?php esc_html_e( 'Detailed per-vendor Test/Live capability status and the explicit account-sync action live on Connect Status, so the same account cannot be reported differently in two tables.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
		<p class="spp-sub" style="margin-top:12px">
			<?php
			printf(
				/* translators: 1: routed recipient count, 2: canonical selected-mode readiness. */
				esc_html__( '%1$d routed recipient(s); selected-mode readiness is %2$s.', 'bsd-woo-stripe-connect-split-pay' ),
				(int) $spp_routed_count,
				esc_html( $spp_readiness_label )
			);
			?>
		</p>
		<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=connect-status' ) ); ?>"><?php esc_html_e( 'Open canonical Connect Status', 'bsd-woo-stripe-connect-split-pay' ); ?></a></p>
	</div>

	<?php
	// 3.8.0 (sc-7133) — Marketplaces section. Generic card shell built from each
	// adapter's label() + detectComponents() + statusChecks(); only renderSubsection()
	// is adapter-specific. Rendered only when a marketplace plugin is actually present.
	if ( ! empty( $spp_marketplaces ) ) :
		$spp_chk_icons = array( 'ok' => '✓', 'warn' => '⚠', 'off' => '—', 'info' => 'ℹ' );
	?>
	<section class="spp-marketplaces" data-nonce="<?php echo esc_attr( $spp_mp_nonce ); ?>">
		<h2><?php esc_html_e( 'Marketplace integrations', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
		<p class="spp-mp-intro"><?php esc_html_e( 'Split Pay moves the money via Stripe Connect; your marketplace plugin keeps owning vendor identity, dashboards, registration and commission display.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

		<?php foreach ( $spp_marketplaces as $mp ) :
			$mp_components = $mp->detectComponents();
			$mp_checks     = $mp->statusChecks();
			$mp_docs       = $mp->docsUrl();
		?>
			<div class="spp-card">
				<div class="spp-card-head">
					<h3><?php echo esc_html( $mp->label() ); ?></h3>
					<span class="spp-badge spp-badge-on"><?php esc_html_e( 'Active', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
				</div>
				<p class="spp-help">
					<?php
					printf(
						/* translators: %s: marketplace name, e.g. WCFM. */
						esc_html__( 'Augments your WooCommerce + Stripe Connect splits with %s.', 'bsd-woo-stripe-connect-split-pay' ),
						esc_html( $mp->label() )
					);
					if ( $mp_docs !== '' ) :
						?>
						<a href="<?php echo esc_url( $mp_docs ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
					<?php endif; ?>
				</p>

				<?php if ( ! empty( $mp_components ) ) : ?>
					<div class="spp-chips">
						<?php foreach ( $mp_components as $c ) :
							$c_present = ! empty( $c['present'] );
							$c_version = (string) ( $c['version'] ?? '' );
						?>
							<span class="spp-chip <?php echo $c_present ? 'spp-chip-on' : ''; ?>">
								<span class="spp-chip-dot"></span><?php echo esc_html( (string) ( $c['label'] ?? '' ) ); ?>
								<?php if ( $c_present && $c_version !== '' ) : ?><span class="spp-chip-ver"><?php /* translators: %s: version */ printf( esc_html__( 'v%s', 'bsd-woo-stripe-connect-split-pay' ), esc_html( $c_version ) ); ?></span><?php endif; ?>
							</span>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $mp_checks ) ) : ?>
					<ul class="spp-checks">
						<?php foreach ( $mp_checks as $chk ) :
							$st  = ( isset( $chk['state'] ) && isset( $spp_chk_icons[ $chk['state'] ] ) ) ? $chk['state'] : 'info';
							$val = (string) ( $chk['value'] ?? '' );
						?>
							<li class="spp-chk-<?php echo esc_attr( $st ); ?>">
								<span class="spp-chk-ico"><?php echo esc_html( $spp_chk_icons[ $st ] ); ?></span>
								<span class="spp-chk-label"><?php echo esc_html( (string) ( $chk['label'] ?? '' ) ); ?><?php if ( ! empty( $chk['doc'] ) ) : ?> <a class="spp-chk-doc" href="<?php echo esc_url( (string) $chk['doc'] ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Learn more in the docs', 'bsd-woo-stripe-connect-split-pay' ); ?>"><?php esc_html_e( 'Learn more', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a><?php endif; ?></span>
								<?php if ( $val !== '' ) : ?><span class="spp-chk-val"><?php echo esc_html( $val ); ?></span><?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php
				$mp_schema = $mp->settingsSchema();
				if ( ! empty( $mp_schema ) ) :
				?>
					<div class="spp-mp-settings">
						<?php if ( ! $spp_mp_premium ) : ?>
							<p class="spp-mp-pro">
								<?php
								printf(
									/* translators: 1: opening link tag, 2: closing link tag. */
									esc_html__( 'Vendor onboarding, product auto-linking and commission sync are %1$sSplit Pay PRO%2$s features.', 'bsd-woo-stripe-connect-split-pay' ),
									'<a href="' . esc_url( $spp_mp_upgrade ) . '">',
									' &rarr;</a>'
								);
								?>
							</p>
						<?php endif; ?>
						<?php foreach ( $mp_schema as $skey => $def ) :
							$stype = $def['type'] ?? 'toggle';
							$sval  = $mp->settingValue( $skey );
							$dis   = $spp_mp_premium ? '' : ' disabled';
						?>
							<div class="spp-mp-row">
								<?php if ( $stype === 'select' ) : ?>
									<label class="spp-mp-label" for="spp-mp-<?php echo esc_attr( $skey ); ?>"><?php echo esc_html( (string) ( $def['label'] ?? $skey ) ); ?></label>
									<select id="spp-mp-<?php echo esc_attr( $skey ); ?>" class="spp-mp-setting" data-key="<?php echo esc_attr( $skey ); ?>" data-type="select"<?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The value is the fixed literal " disabled" or an empty string. ?>>
										<?php foreach ( (array) ( $def['choices'] ?? array() ) as $cval => $clabel ) : ?>
											<option value="<?php echo esc_attr( $cval ); ?>" <?php selected( $sval, (string) $cval ); ?>><?php echo esc_html( (string) $clabel ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php elseif ( $stype === 'number' ) : ?>
									<label class="spp-mp-label" for="spp-mp-<?php echo esc_attr( $skey ); ?>"><?php echo esc_html( (string) ( $def['label'] ?? $skey ) ); ?></label>
									<input type="number" id="spp-mp-<?php echo esc_attr( $skey ); ?>" class="spp-mp-setting spp-mp-number" data-key="<?php echo esc_attr( $skey ); ?>" data-type="number" value="<?php echo esc_attr( $sval ); ?>" min="<?php echo esc_attr( (string) ( $def['min'] ?? 0 ) ); ?>" max="<?php echo esc_attr( (string) ( $def['max'] ?? 100 ) ); ?>" step="<?php echo esc_attr( (string) ( $def['step'] ?? 'any' ) ); ?>" placeholder="<?php echo esc_attr( (string) ( $def['placeholder'] ?? '' ) ); ?>" style="width:7em"<?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The value is the fixed literal " disabled" or an empty string. ?> />
								<?php else : ?>
									<label class="spp-mp-toggle">
										<input type="checkbox" class="spp-mp-setting" data-key="<?php echo esc_attr( $skey ); ?>" data-type="toggle" <?php checked( $sval, '1' ); ?><?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The value is the fixed literal " disabled" or an empty string. ?> />
										<span class="spp-mp-label"><?php echo esc_html( (string) ( $def['label'] ?? $skey ) ); ?></span>
									</label>
								<?php endif; ?>
								<?php if ( ! empty( $def['help'] ) || ! empty( $def['doc'] ) ) : ?><span class="spp-mp-help"><?php echo esc_html( (string) ( $def['help'] ?? '' ) ); ?><?php if ( ! empty( $def['doc'] ) ) : ?> <a class="spp-mp-doc" href="<?php echo esc_url( (string) $def['doc'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a><?php endif; ?></span><?php endif; ?>
							</div>
						<?php endforeach; ?>

						<?php if ( $spp_mp_premium ) : ?>
							<div class="spp-mp-actions">
								<?php if ( $mp->id() === 'wcfm' ) : // Both buttons run WCFM-only handlers. ?>
								<button type="button" class="button spp-mp-backfill"><?php esc_html_e( 'Back-fill vendor links', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
								<button type="button" class="button spp-mp-resync"><?php esc_html_e( 'Re-check membership %', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
								<?php endif; ?>
								<span class="spp-mp-status" role="status" aria-live="polite"></span>
							</div>
							<?php
							if ( $mp->id() === 'wcfm' ) :
								// 3.8.5: link a vendor to an account created outside Split Pay.
								$spp_link_msg = get_transient( 'spp_wcfm_link_msg_' . get_current_user_id() );
								if ( $spp_link_msg !== false ) {
									delete_transient( 'spp_wcfm_link_msg_' . get_current_user_id() );
								}
								$spp_link_mode     = \SplitPay\Frontend\VendorConnectShortcode::current_site_mode();
								$spp_link_resolver = new \SplitPay\Integrations\Marketplace\WCFM\VendorAccountResolver();
								// Read-only on a page view: accountIdForVendor() can migrate a vendor's
								// identity-bound storage, which must never happen on a GET.
								$spp_link_identity = new \SplitPay\Frontend\VendorConnectShortcode();
								$spp_link_catalog  = new \SplitPay\Core\ConnectedAccounts();
								$spp_link_vendors  = array();
								foreach ( get_users( array( 'role' => 'wcfm_vendor', 'number' => 1000, 'orderby' => 'display_name' ) ) as $spp_link_user ) {
									$spp_link_existing = $spp_link_identity->siteScopedAccountForUser( (int) $spp_link_user->ID, $spp_link_mode );
									if ( $spp_link_existing === '' || $spp_link_catalog->getAccountById( $spp_link_existing ) === null ) {
										$spp_link_vendors[] = $spp_link_user;
									}
								}
								$spp_link_accounts = array();
								foreach ( ( new \SplitPay\Core\ConnectedAccounts() )->getStoredAccounts( $spp_link_mode ) as $spp_link_row ) {
									$spp_link_id = trim( (string) ( $spp_link_row['bsd_account_id'] ?? '' ) );
									if ( $spp_link_id !== '' && $spp_link_resolver->vendorIdForAccount( $spp_link_id ) === 0 ) {
										$spp_link_accounts[ $spp_link_id ] = $spp_link_row;
									}
								}
								?>
								<div class="spp-mp-row" id="spp-wcfm-link" style="display:block;margin-top:12px;">
									<strong><?php esc_html_e( 'Link a vendor to an existing Stripe account', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
									<p class="spp-mp-help"><?php esc_html_e( 'For accounts created outside Split Pay, for example in the Stripe Dashboard. Click Refresh from Stripe on the Connect Status tab first so the account is listed. Linking also links the vendor\'s existing products.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
									<?php if ( is_array( $spp_link_msg ) && ! empty( $spp_link_msg['message'] ) ) : ?>
										<div class="notice inline <?php echo ( $spp_link_msg['status'] ?? '' ) === 'ok' ? 'notice-success' : 'notice-error'; ?>" style="margin:8px 0;"><p><?php echo esc_html( (string) $spp_link_msg['message'] ); ?></p></div>
									<?php endif; ?>
									<?php if ( empty( $spp_link_vendors ) || empty( $spp_link_accounts ) ) : ?>
										<p class="spp-mp-help"><?php echo esc_html( empty( $spp_link_vendors ) ? __( 'Every WCFM vendor is already linked.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'No unlinked Stripe accounts are synced for this mode yet.', 'bsd-woo-stripe-connect-split-pay' ) ); ?></p>
									<?php else : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
											<input type="hidden" name="action" value="spp_wcfm_link_vendor_account" />
											<?php wp_nonce_field( 'spp_wcfm_link_vendor_account' ); ?>
											<select name="vendor_id" required>
												<option value=""><?php esc_html_e( 'Choose a vendor', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
												<?php foreach ( $spp_link_vendors as $spp_link_user ) : ?>
													<option value="<?php echo esc_attr( (string) $spp_link_user->ID ); ?>"><?php echo esc_html( $spp_link_user->display_name . ' (' . $spp_link_user->user_email . ')' ); ?></option>
												<?php endforeach; ?>
											</select>
											<select name="account_id" required>
												<option value=""><?php esc_html_e( 'Choose a Stripe account', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
												<?php foreach ( $spp_link_accounts as $spp_link_id => $spp_link_row ) :
													$spp_link_label = trim( (string) ( $spp_link_row['bsd_account_name'] ?? '' ) . ' ' . (string) ( $spp_link_row['bsd_account_email'] ?? '' ) );
												?>
													<option value="<?php echo esc_attr( $spp_link_id ); ?>"><?php echo esc_html( ( $spp_link_label !== '' ? $spp_link_label . ' - ' : '' ) . $spp_link_id ); ?></option>
												<?php endforeach; ?>
											</select>
											<button type="submit" class="button"><?php esc_html_e( 'Link vendor', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
										</form>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<?php $mp->renderSubsection(); ?>
			</div>
		<?php endforeach; ?>
	</section>
	<?php endif; ?>

</div>
<script>
jQuery(document).ready(function($) {
	$('.spp-toggle-settings-btn').on('click', function() {
		var $adv = $('#' + $(this).data('target'));
		$adv.toggleClass('spp-open');
		$(this).text($adv.hasClass('spp-open') ? 'Advanced ▴' : 'Advanced ▾');
	});

	$('.spp-sync-webhook-btn').on('click', function() {
		var btn = $(this);
		var status = btn.siblings('.spp-sync-status');
		btn.prop('disabled', true);
		status.text('Checking...').css('color', '');
		$.post(ajaxurl, {
			action: 'spp_sync_gateway_webhooks',
			gateway_id: btn.data('gateway'),
			_wpnonce: btn.data('nonce')
		}, function(r) {
			btn.prop('disabled', false);
			status.text(r.success ? (r.data.message || 'Done') : (r.data.message || 'Failed'))
				  .css('color', r.success ? '#46b450' : '#dc3232');
		}).fail(function() {
			btn.prop('disabled', false);
			status.text('Request failed.').css('color', '#dc3232');
		});
	});

	$('.spp-sync-accounts-btn').on('click', function() {
		var btn = $(this);
		var status = btn.siblings('.spp-accounts-status');
		btn.prop('disabled', true);
		status.text('Syncing accounts...').css('color', '');
		$.post(ajaxurl, {
			action: 'spp_sync_gateway_accounts',
			gateway_id: btn.data('gateway'),
			_wpnonce: btn.data('nonce')
		}, function(r) {
			btn.prop('disabled', false);
			status.text(r.success ? (r.data.message || 'Done') : (r.data.message || 'Failed'))
				  .css('color', r.success ? '#46b450' : '#dc3232');
		}).fail(function() {
			btn.prop('disabled', false);
			status.text('Request failed.').css('color', '#dc3232');
		});
	});

	$('.spp-clear-accounts-btn').on('click', function() {
		if (!confirm('Clear all synced accounts? This will not remove transfer settings.')) return;
		var btn = $(this);
		var status = btn.siblings('.spp-accounts-status');
		btn.prop('disabled', true);
		status.text('Clearing...').css('color', '');
		$.post(ajaxurl, {
			action: 'clear_accounts',
			_wpnonce: btn.data('nonce')
		}, function(r) {
			btn.prop('disabled', false);
			status.text('Accounts cleared.').css('color', '#46b450');
			setTimeout(function() { location.reload(); }, 1000);
		}).fail(function() {
			btn.prop('disabled', false);
			status.text('Request failed.').css('color', '#dc3232');
		});
	});

	function sppResetSecretGroup(wrap) {
		wrap.find('.spp-platform-key-input').val('').attr('type', 'password');
		wrap.find('.spp-secret-reveal')
			.attr('aria-pressed', 'false')
			.text('<?php echo esc_js( __( 'Show', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');
		wrap.find('.spp-save-platform-key-btn').prop('disabled', false);
	}

	function sppResetAllSecretFields() {
		$('.spp-key-field-group').each(function() {
			sppResetSecretGroup($(this));
		});
	}

	$('.spp-secret-reveal').on('click', function() {
		var reveal = $(this);
		var input = $('#' + reveal.attr('aria-controls'));
		var showing = input.attr('type') === 'text';
		input.attr('type', showing ? 'password' : 'text');
		reveal.attr('aria-pressed', showing ? 'false' : 'true')
			.text(showing ? '<?php echo esc_js( __( 'Show', 'bsd-woo-stripe-connect-split-pay' ) ); ?>' : '<?php echo esc_js( __( 'Hide', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');
	});

	$('.spp-save-platform-key-btn').on('click', function() {
		var btn = $(this);
		var wrap = btn.closest('.spp-key-field-group');
		var input = wrap.find('.spp-platform-key-input');
		var reveal = wrap.find('.spp-secret-reveal');
		var status = wrap.find('.spp-key-status');
		var key = input.val().trim();
		var option = input.data('option');
		// 3.8.8: the message box style comes from a class (is-busy / is-ok / is-error).
		function sppKeyStatus(kind, text) {
			status.removeClass('is-busy is-ok is-error').addClass('is-' + kind).text(text);
		}
		if (!key) {
			key = '';
			sppResetSecretGroup(wrap);
			sppKeyStatus('error', 'Enter a key first.');
			return;
		}
		btn.prop('disabled', true);
		sppKeyStatus('busy', 'Saving...');
		$.post(ajaxurl, {
			action: 'spp_save_gateway_key',
			option_name: option,
			key_value: key,
			_wpnonce: '<?php echo esc_js( wp_create_nonce( 'spp_save_gateway_key' ) ); ?>'
		}).done(function(r) {
			if (r.success) {
				sppKeyStatus('ok', r.data.message || 'Saved!');
				setTimeout(function() { location.reload(); }, 1000);
			} else {
				sppKeyStatus('error', (r.data && r.data.message) || 'Failed.');
			}
		}).fail(function() {
			sppKeyStatus('error', 'Request failed.');
		}).always(function() {
			key = '';
			sppResetSecretGroup(wrap);
		});
	});

	$(window).on('pageshow pagehide', sppResetAllSecretFields);

	// 3.8.0 (sc-7133/sc-7214) — marketplace card: settings, actions, plan overrides.
	// Delegated off .spp-marketplaces so it also covers the renderSubsection inputs.
	function sppMpNonce(el) { return jQuery(el).closest('.spp-marketplaces').data('nonce'); }
	function sppMpStatus(el, msg, ok) {
		jQuery(el).closest('.spp-mp-settings').find('.spp-mp-status').text(msg).css('color', ok ? '#46b450' : '#dc3232');
	}

	$('.spp-marketplaces').on('change', '.spp-mp-setting', function() {
		var el = this, val = (el.type === 'checkbox') ? (el.checked ? '1' : '0') : $(el).val();
		sppMpStatus(el, 'Saving…', true);
		$.post(ajaxurl, { action: 'spp_save_marketplace_setting', scope: 'setting', key: $(el).data('key'), value: val, _wpnonce: sppMpNonce(el) }, function(r) {
			if (r && r.success) {
				sppMpStatus(el, (r.data && r.data.message) || 'Saved', true);
				if (r.data && r.data.reload) { setTimeout(function() { location.reload(); }, 700); }
			} else { sppMpStatus(el, (r && r.data && r.data.message) || 'Failed', false); }
		}).fail(function() { sppMpStatus(el, 'Request failed.', false); });
	});

	$('.spp-marketplaces').on('change', '.spp-mp-plan-override', function() {
		var el = this, box = $(el).closest('.spp-card').find('.spp-mp-status');
		$.post(ajaxurl, { action: 'spp_save_marketplace_setting', scope: 'plan_override', plan_id: $(el).data('plan'), value: $(el).val(), _wpnonce: sppMpNonce(el) }, function(r) {
			box.text((r && r.data && r.data.message) || (r && r.success ? 'Saved' : 'Failed')).css('color', (r && r.success) ? '#46b450' : '#dc3232');
		}).fail(function() { box.text('Request failed.').css('color', '#dc3232'); });
	});

	$('.spp-marketplaces').on('click', '.spp-mp-backfill, .spp-mp-resync', function() {
		var btn = this, action = $(btn).hasClass('spp-mp-backfill') ? 'spp_wcfm_backfill_links' : 'spp_wcfm_resync_membership';
		$(btn).prop('disabled', true);
		sppMpStatus(btn, 'Working…', true);
		$.post(ajaxurl, { action: action, _wpnonce: sppMpNonce(btn) }, function(r) {
			$(btn).prop('disabled', false);
			if (r && r.success) {
				sppMpStatus(btn, (r.data && r.data.message) || 'Done', true);
				if (r.data && r.data.reload) { setTimeout(function() { location.reload(); }, 900); }
			} else { sppMpStatus(btn, (r && r.data && r.data.message) || 'Failed', false); }
		}).fail(function() { $(btn).prop('disabled', false); sppMpStatus(btn, 'Request failed.', false); });
	});

	$('.spp-marketplaces').on('click', '.spp-mp-plans-toggle', function() {
		var $adv = $('#' + $(this).data('target')), open = $adv.toggleClass('spp-open').hasClass('spp-open');
		$(this).text(open ? 'Vendor plans ▴' : 'Vendor plans ▾');
	});
});
</script>
