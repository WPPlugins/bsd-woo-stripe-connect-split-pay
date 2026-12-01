<?php
/**
 * Connect Status tab (3.8.0).
 *
 * One clear place to answer "are my vendors connected, in both Stripe modes?". Shows a
 * three-column matrix (Account / Test / Live) with a green check or red X per cell, an
 * overall pass/fail banner, copy-paste GENERIC connect links per mode for onboarding new
 * (or under-connected) vendors, and — when Stripe Connect isn't usable on the platform
 * account yet — links to the real setup docs. Replaces the old perpetual connect-links
 * admin notice.
 *
 * Stripe data is read-only at render time (vendorsByMode() + local readiness caches).
 * The explicit Refresh action re-syncs. Capability/nonce-guarded local forms let an
 * administrator confirm or remove an exact Test/Live identity pair without calling Stripe.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

// phpcs:ignoreFile
defined( 'ABSPATH' ) || exit;

global $bsd_sca;

$spp_docs = array(
	'prereq'   => 'https://docs.splitpayplugin.com/getting-started/stripe-connect-prerequisites/',
	'keys'     => 'https://docs.splitpayplugin.com/getting-started/integrations-tab/',
	'vendors'  => 'https://docs.splitpayplugin.com/features/connecting-vendor-stripe-accounts/',
	'errors'   => 'https://docs.splitpayplugin.com/support/common-errors/',
);

$spp_active_mode = ! empty( $bsd_sca ) ? $bsd_sca->active_stripe_mode() : 'live';

$spp_accounts     = class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ? new \SplitPay\Core\ConnectedAccounts() : null;
$spp_account_rows = $spp_accounts ? $spp_accounts->getStoredAccounts() : array();
$spp_vendors      = $spp_accounts ? $spp_accounts->vendorsByMode( $spp_account_rows ) : array();
$spp_mode_accounts = array( 'test' => array(), 'live' => array() );
foreach ( $spp_account_rows as $spp_account_row ) {
	$spp_row_mode = strtolower( trim( (string) ( $spp_account_row['bsd_account_mode'] ?? '' ) ) );
	$spp_row_id   = trim( (string) ( $spp_account_row['bsd_account_id'] ?? '' ) );
	if ( $spp_row_id !== '' && isset( $spp_mode_accounts[ $spp_row_mode ] ) ) {
		$spp_mode_accounts[ $spp_row_mode ][ $spp_row_id ] = $spp_account_row;
	}
}
$spp_registered_pairs = $spp_accounts ? $spp_accounts->registeredModePairs() : array();
$spp_pair_status       = isset( $_GET['spp_pair_status'] )
	? sanitize_key( wp_unslash( $_GET['spp_pair_status'] ) )
	: '';

$spp_platform = get_option( 'spp_connect_platform', array() );
$spp_platform = is_array( $spp_platform ) ? $spp_platform : array();

// The canonical render-time result is option/DB-only. Stripe is contacted only
// by the explicit Refresh/Check actions below.
$spp_readiness = array(
	'test' => class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::local( 'test' ) : array(),
	'live' => class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::local( 'live' ) : array(),
);
$spp_has_key = array(
	'test' => ! empty( $spp_readiness['test']['key']['detected'] ),
	'live' => ! empty( $spp_readiness['live']['key']['detected'] ),
);

// Per-mode platform status: 'ok' | 'pending' (key present, never synced) | 'oauth_scoped'
// | 'error' | 'no_key'. A mode is "usable" (we can mint connect links + expect transfers)
// unless it's definitively broken.
$spp_pstatus = function ( $mode ) use ( $spp_platform, $spp_has_key, $spp_readiness ) {
	if ( ! $spp_has_key[ $mode ] ) {
		return 'no_key';
	}
	if ( ! empty( $spp_readiness[ $mode ]['platform']['identity_verified'] ) ) {
		return 'ok';
	}
	$st = isset( $spp_platform[ $mode ] ) ? (string) $spp_platform[ $mode ] : 'pending';
	// A historical sync flag cannot independently prove the currently selected
	// key's identity. Keep it neutral unless it is a definitive failure.
	return in_array( $st, array( 'oauth_scoped', 'error' ), true ) ? $st : 'pending';
};
$spp_mode_usable = function ( $mode ) use ( $spp_pstatus ) {
	return in_array( $spp_pstatus( $mode ), array( 'ok', 'pending' ), true );
};

// Per (acct id, mode) connection state for the matrix.
//   'ok'         verified platform identity + transfers active
//   'incomplete' present but transfers capability not active (onboarding unfinished)
//   'unknown'    present but identity/capability has not been verified
//   'none'       not connected in this mode
$spp_cell_state = function ( $acctId, $mode ) use ( $spp_readiness ) {
	$acctId = (string) $acctId;
	if ( $acctId === '' ) {
		return 'none';
	}
	$recipient = $spp_readiness[ $mode ]['recipients'][ $acctId ] ?? array();
	if ( ! empty( $recipient['ready'] ) ) {
		return 'ok';
	}
	if ( ( $recipient['capability'] ?? 'unknown' ) === 'inactive' ) {
		return 'incomplete';
	}
	return 'unknown';
};

// 3.8.1 (M6): only judge the modes that actually have a platform key configured.
// A live-only store (no test key) must NOT be flagged for "not connected in both
// modes" — there is no test platform to connect vendors in. The overall state and
// the banner copy below are both computed over $spp_check_modes only.
$spp_check_modes = array();
foreach ( array( 'test', 'live' ) as $spp_m ) {
	if ( $spp_has_key[ $spp_m ] ) {
		$spp_check_modes[] = $spp_m;
	}
}

// Human label for the checked mode(s), used in the pass/fail banner.
$spp_mode_names = array(
	'test' => __( 'Test', 'bsd-woo-stripe-connect-split-pay' ),
	'live' => __( 'Live', 'bsd-woo-stripe-connect-split-pay' ),
);
if ( count( $spp_check_modes ) >= 2 ) {
	$spp_checked_label = __( 'both Test and Live mode', 'bsd-woo-stripe-connect-split-pay' );
} elseif ( count( $spp_check_modes ) === 1 ) {
	/* translators: %s: the single configured Stripe mode (Test or Live). */
	$spp_checked_label = sprintf( __( '%s mode', 'bsd-woo-stripe-connect-split-pay' ), $spp_mode_names[ $spp_check_modes[0] ] );
} else {
	$spp_checked_label = '';
}

// Overall: use the same routed-recipient truth as preflight. Unrouted historical
// accounts remain visible in the matrix without making transfer readiness red.
$spp_all_ok = ! empty( $spp_check_modes );
foreach ( $spp_check_modes as $spp_m ) {
	if ( empty( $spp_readiness[ $spp_m ]['ready'] ) ) {
		$spp_all_ok = false;
		break;
	}
}

// Generic connect links (same for everyone, per mode).
$spp_link = array( 'test' => '', 'live' => '' );
if ( class_exists( '\\SplitPay\\Frontend\\VendorConnectShortcode' ) ) {
	foreach ( array( 'test', 'live' ) as $m ) {
		if ( $spp_mode_usable( $m ) ) {
			$spp_link[ $m ] = \SplitPay\Frontend\VendorConnectShortcode::genericConnectUrl( $m );
		}
	}
}

$spp_integrations_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' );
$spp_any_broken       = ( $spp_pstatus( 'test' ) === 'oauth_scoped' || $spp_pstatus( 'test' ) === 'error'
	|| $spp_pstatus( 'live' ) === 'oauth_scoped' || $spp_pstatus( 'live' ) === 'error' );
$spp_no_keys          = ( ! $spp_has_key['test'] && ! $spp_has_key['live'] );

// Helper to render a status cell.
$spp_render_cell = function ( $state, $acctId ) {
	$acctId = (string) $acctId;
	if ( $state === 'ok' ) {
		echo '<span class="spp-cs-cell spp-cs-ok"><span class="dashicons dashicons-yes-alt"></span> ' . esc_html__( 'Connected', 'bsd-woo-stripe-connect-split-pay' ) . '</span>';
		if ( $acctId !== '' ) {
			echo '<span class="spp-cs-id">' . esc_html( $acctId ) . '</span>';
		}
	} elseif ( $state === 'incomplete' ) {
		echo '<span class="spp-cs-cell spp-cs-warn"><span class="dashicons dashicons-warning"></span> ' . esc_html__( 'Onboarding incomplete', 'bsd-woo-stripe-connect-split-pay' ) . '</span>';
		if ( $acctId !== '' ) {
			echo '<span class="spp-cs-id">' . esc_html( $acctId ) . '</span>';
		}
	} elseif ( $state === 'unknown' ) {
		echo '<span class="spp-cs-cell spp-cs-warn"><span class="dashicons dashicons-warning"></span> ' . esc_html__( 'Readiness unknown', 'bsd-woo-stripe-connect-split-pay' ) . '</span>';
		if ( $acctId !== '' ) {
			echo '<span class="spp-cs-id">' . esc_html( $acctId ) . '</span>';
		}
	} else {
		echo '<span class="spp-cs-cell spp-cs-no"><span class="dashicons dashicons-dismiss"></span> ' . esc_html__( 'Not connected', 'bsd-woo-stripe-connect-split-pay' ) . '</span>';
	}
};
?>
<style>
/* 3.8.0 Connect Status tab — self-contained (the .spp-int card rules live inline in
   the Integrations partial, which doesn't load on this tab). */
.spp-connect-status { max-width: 960px; margin-top: 18px; }
.spp-connect-status .spp-card { background:#fff; border:1px solid #dcdcde; border-radius:8px; padding:18px 22px; margin:0 0 16px; }
.spp-connect-status .spp-card-head { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:6px; }
.spp-connect-status .spp-card-head h3 { margin:0; font-size:15px; color:#1d2327; }
.spp-connect-status h3 .dashicons { vertical-align:text-bottom; }
.spp-connect-status .spp-help { margin:2px 0 0; color:#646970; font-size:12.5px; }
.spp-connect-status .spp-sub { margin:2px 0 0; color:#50575e; font-size:13px; }
.spp-connect-status .spp-badge { display:inline-block; padding:2px 10px; border-radius:11px; font-size:11px; font-weight:700; white-space:nowrap; }
.spp-connect-status .spp-badge-no { background:#fce8e8; color:#b32d2e; }

/* overall banner */
.spp-cs-banner { display:flex; align-items:center; gap:10px; font-size:14px; font-weight:600; }
.spp-cs-banner .dashicons { font-size:22px; width:22px; height:22px; }
.spp-cs-banner-ok { border-left:4px solid #22a447; color:#135e2b; }
.spp-cs-banner-ok .dashicons { color:#22a447; }
.spp-cs-banner-no { border-left:4px solid #d63638; color:#8a1f21; }
.spp-cs-banner-no .dashicons { color:#d63638; }

/* setup / docs boxes */
.spp-cs-setup { border-left:4px solid #2271b1; }
.spp-cs-setup h3 { margin:0 0 6px; font-size:15px; color:#1d2327; }
.spp-cs-setup.spp-cs-setup-warn { border-left-color:#dba617; }
.spp-cs-steps { margin:8px 0 0 18px; color:#3c434a; font-size:13px; line-height:1.7; }

/* connect links */
.spp-clink { margin:12px 0 0; }
.spp-clink label { display:block; font-size:12px; font-weight:600; color:#1d2327; margin-bottom:4px; }
.spp-clink-row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.spp-clink-input { flex:1 1 420px; min-width:280px; font-family:Menlo,Consolas,monospace; font-size:12px; padding:5px 8px; }
.spp-specific-link .spp-clink-input { flex-basis:180px; min-width:0; width:100%; }

/* status matrix */
.spp-cs-table { margin-top:10px; }
.spp-cs-table th, .spp-cs-table td { padding:10px 12px; vertical-align:top; }
.spp-cs-name { display:block; font-weight:600; color:#1d2327; }
.spp-cs-email { display:block; color:#646970; font-size:12px; margin-top:1px; }
.spp-cs-id { display:block; font-family:Menlo,Consolas,monospace; font-size:11px; color:#646970; margin-top:3px; word-break:break-all; }
.spp-cs-cell { display:inline-flex; align-items:center; gap:5px; font-weight:600; font-size:13px; }
.spp-cs-cell .dashicons { font-size:18px; width:18px; height:18px; }
.spp-cs-ok { color:#135e2b; }
.spp-cs-ok .dashicons { color:#22a447; }
.spp-cs-warn { color:#8a6100; }
.spp-cs-warn .dashicons { color:#dba617; }
.spp-cs-info { color:#50575e; }
.spp-cs-info .dashicons { color:#72aee6; }
.spp-cs-no { color:#8a1f21; }
.spp-cs-no .dashicons { color:#d63638; }
</style>
<div class="spp-int spp-connect-status">

	<div class="spp-card">
		<div class="spp-card-head">
			<h3><?php esc_html_e( 'Connect Status', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
		</div>
		<p class="spp-help"><?php esc_html_e( 'See which vendors are connected in Test and Live mode, and share connect links to onboard new ones. A vendor must be connected in the same mode as the order to be paid out.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
	</div>

	<?php if ( $spp_no_keys ) : ?>
		<div class="spp-card spp-cs-setup">
			<h3><span class="dashicons dashicons-info"></span> <?php esc_html_e( 'Finish setting up Stripe Connect', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
			<p class="spp-sub"><?php esc_html_e( 'Split Pay can\'t see your Stripe platform yet because no platform secret key is configured. Add your key, then come back here to connect vendors.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<ol class="spp-cs-steps">
				<li><?php printf(
					/* translators: %s: link to the Stripe Connect prerequisites doc. */
					wp_kses_post( __( 'Make sure Stripe Connect is enabled on your platform Stripe account — see %s.', 'bsd-woo-stripe-connect-split-pay' ) ),
					'<a href="' . esc_url( $spp_docs['prereq'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Stripe Connect prerequisites', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
				); ?></li>
				<li><?php printf(
					/* translators: 1: link to the Integrations tab, 2: link to the integrations doc. */
					wp_kses_post( __( 'Paste your platform secret key on the %1$s (details in the %2$s).', 'bsd-woo-stripe-connect-split-pay' ) ),
					'<a href="' . esc_url( $spp_integrations_url ) . '">' . esc_html__( 'Integrations tab', 'bsd-woo-stripe-connect-split-pay' ) . '</a>',
					'<a href="' . esc_url( $spp_docs['keys'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Integrations guide', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
				); ?></li>
				<li><?php esc_html_e( 'Return to this tab and click “Refresh from Stripe”.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
			</ol>
		</div>
	<?php elseif ( $spp_any_broken ) : ?>
		<div class="spp-card spp-cs-setup spp-cs-setup-warn">
			<h3><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Stripe Connect isn\'t usable with your current key', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
			<p class="spp-sub"><?php esc_html_e( 'Your Stripe key can\'t manage connected accounts. Usually this means Stripe Connect isn\'t enabled on your platform account, or the key you pasted belongs to a connected account rather than your platform.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<p>
				<?php foreach ( array( 'test', 'live' ) as $m ) {
					$st = $spp_pstatus( $m );
					if ( $st === 'oauth_scoped' || $st === 'error' ) {
						echo '<span class="spp-badge spp-badge-no" style="margin-right:8px;">' . esc_html( strtoupper( $m ) ) . ': '
							. esc_html( $st === 'oauth_scoped' ? __( 'connected-account key', 'bsd-woo-stripe-connect-split-pay' ) : __( 'cannot list accounts', 'bsd-woo-stripe-connect-split-pay' ) )
							. '</span>';
					}
				} ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $spp_docs['prereq'] ); ?>" target="_blank" rel="noopener" class="button"><?php esc_html_e( 'Connect prerequisites', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
				<a href="<?php echo esc_url( $spp_docs['errors'] ); ?>" target="_blank" rel="noopener" class="button"><?php esc_html_e( 'Common errors', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
				<a href="<?php echo esc_url( $spp_integrations_url ); ?>" class="button"><?php esc_html_e( 'Re-check keys on Integrations', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( ! $spp_no_keys ) : ?>
		<?php // Overall pass/fail banner. ?>
		<div class="spp-card spp-cs-banner <?php echo $spp_all_ok ? 'spp-cs-banner-ok' : 'spp-cs-banner-no'; ?>">
			<?php if ( $spp_all_ok ) : ?>
				<span class="dashicons dashicons-yes-alt"></span>
				<span><?php
					/* translators: %s: "both Test and Live mode" or e.g. "Live mode" — only the modes with a configured platform key. */
					printf( esc_html__( 'All routed recipients are ready in %s.', 'bsd-woo-stripe-connect-split-pay' ), esc_html( $spp_checked_label ) );
				?></span>
			<?php else : ?>
				<span class="dashicons dashicons-dismiss"></span>
				<span><?php
					/* translators: %s: "both Test and Live mode" or e.g. "Live mode" — only the modes with a configured platform key. */
					printf( esc_html__( 'Routing is not fully ready in %s. Run the readiness check, then review the recipients below.', 'bsd-woo-stripe-connect-split-pay' ), esc_html( $spp_checked_label ) );
				?></span>
			<?php endif; ?>
		</div>

		<?php // Endpoint presence and received-event history are deliberately separate
		      // observations. Neither proves URL, Connect scope, event set, or delivery. ?>
		<div class="spp-card">
			<div class="spp-card-head"><h3><?php esc_html_e( 'Webhook observations', 'bsd-woo-stripe-connect-split-pay' ); ?></h3></div>
			<p class="spp-help"><?php esc_html_e( 'For information only: this card does not start or stop splitting. Card orders split when WooCommerce records the payment (or when the order is completed, if transfers are delayed); webhooks matter for bank payments that settle later, refunds made in the Stripe Dashboard, and disputes.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<p class="spp-help"><?php esc_html_e( 'Endpoint presence and the last event received are separate observations. They do not prove the expected URL, Connect scope, required event set, or current delivery health.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<table class="spp-cs-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Mode', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Endpoint', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Last Stripe event received', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $spp_check_modes as $spp_wm ) :
					$spp_wh    = get_option( 'spp_webhook_health_' . $spp_wm, array( 'verdict' => 'unknown' ) );
					$spp_wh    = is_array( $spp_wh ) ? $spp_wh : array( 'verdict' => 'unknown' );
					$spp_wh_v  = isset( $spp_wh['verdict'] ) ? $spp_wh['verdict'] : 'unknown';
					$spp_wh_ts = ( ! empty( $bsd_sca ) && method_exists( $bsd_sca, 'spp_last_webhook_event_ts' ) ) ? (int) $bsd_sca->spp_last_webhook_event_ts( $spp_wm ) : 0;
				?>
					<tr>
						<td><span class="spp-cs-name"><?php echo esc_html( $spp_mode_names[ $spp_wm ] ); ?></span></td>
						<td>
							<?php if ( $spp_wh_v === 'configured' ) : ?>
								<span class="spp-cs-cell spp-cs-warn"><span class="dashicons dashicons-info-outline"></span> <?php esc_html_e( 'Endpoint record found (not delivery proof)', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php if ( ! empty( $spp_wh['endpoint_id'] ) ) : ?><span class="spp-cs-id"><?php echo esc_html( $spp_wh['endpoint_id'] ); ?></span><?php endif; ?>
							<?php elseif ( $spp_wh_v === 'missing' ) : ?>
								<span class="spp-cs-cell spp-cs-warn"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'No endpoint record found', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
									<span class="spp-cs-id"><?php esc_html_e( 'Review the gateway on the Integrations tab, then use its webhook check.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
							<?php else :
								// 3.8.8: "unknown" is not a problem, so it gets a neutral
								// info style and says why it is unknown. Before, every
								// unknown read "Could not verify" with a warning icon, even
								// when nothing had been checked yet, and customers took it
								// for the reason payments weren't splitting.
								$spp_wh_reason = isset( $spp_wh['reason'] ) ? (string) $spp_wh['reason'] : 'never_checked';
								?>
								<span class="spp-cs-cell spp-cs-info"><span class="dashicons dashicons-info-outline"></span> <?php esc_html_e( 'Not checked', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php if ( 'no_key' === $spp_wh_reason ) : ?>
									<span class="spp-cs-email"><?php esc_html_e( 'There is no secret key for this mode yet.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php elseif ( 'unverifiable' === $spp_wh_reason ) : ?>
									<span class="spp-cs-email"><?php esc_html_e( 'This key can\'t read your webhook settings in Stripe (a restricted key often can\'t). This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php else : ?>
									<span class="spp-cs-email"><?php esc_html_e( 'Not looked up yet. This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $spp_wh_ts > 0 ) : ?>
								<span class="spp-cs-name" style="font-weight:400;"><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $spp_wh_ts ) ); ?></span>
								<span class="spp-cs-email"><?php
									/* translators: %s: human-readable time-ago, e.g. "3 days". */
									printf( esc_html__( '%s ago', 'bsd-woo-stripe-connect-split-pay' ), esc_html( human_time_diff( $spp_wh_ts, time() ) ) );
								?></span>
							<?php else : ?>
								<span class="spp-cs-email"><?php esc_html_e( 'No events recorded yet.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php // Generic per-mode connect links. ?>
		<div class="spp-card">
			<div class="spp-card-head"><h3><?php esc_html_e( 'Connect links (share with vendors)', 'bsd-woo-stripe-connect-split-pay' ); ?></h3></div>
			<p class="spp-help"><strong><?php esc_html_e( 'Links expire 7 days after this page is loaded.', 'bsd-woo-stripe-connect-split-pay' ); ?></strong> <?php esc_html_e( 'Copy a fresh link each time you send one; for a permanent sign-up page, place the [split_pay_vendor_connect] shortcode on it instead.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<p class="spp-help"><?php esc_html_e( 'The generic link works for a new vendor in that mode. It automatically pairs Test and Live only when the vendor is logged in to this site. For an existing vendor missing one mode, use their account-specific link in the table below.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<p class="spp-help"><?php esc_html_e( 'Anyone using an account-specific missing-mode link must log in to this site first. Being logged in and having the signed link authorizes the exact account pairing; it does not verify which vendor is using the link.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<p class="spp-help"><strong><?php esc_html_e( 'Safety:', 'bsd-woo-stripe-connect-split-pay' ); ?></strong> <?php esc_html_e( 'Opening a copied vendor URL starts onboarding and may create persistent Stripe connected-account state. Send each account-specific link only to the correct vendor.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

			<?php foreach ( array( 'live' => __( 'Live mode connect link', 'bsd-woo-stripe-connect-split-pay' ), 'test' => __( 'Test mode connect link', 'bsd-woo-stripe-connect-split-pay' ) ) as $m => $lbl ) : ?>
				<div class="spp-clink">
					<label for="spp-connect-link-<?php echo esc_attr( $m ); ?>"><?php echo esc_html( $lbl ); ?></label>
					<?php if ( $spp_link[ $m ] !== '' ) : ?>
						<div class="spp-clink-row">
							<input id="spp-connect-link-<?php echo esc_attr( $m ); ?>" type="text" readonly class="spp-clink-input" value="<?php echo esc_url( $spp_link[ $m ] ); ?>" onfocus="this.select();" />
							<button type="button" class="button spp-clink-copy" data-clip="<?php echo esc_attr( $spp_link[ $m ] ); ?>"><?php esc_html_e( 'Copy onboarding link', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
						</div>
					<?php else : ?>
						<p class="spp-sub"><?php esc_html_e( 'Add this mode\'s platform key on the Integrations tab to enable its connect link.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<p class="spp-help" style="margin-top:10px;"><?php printf(
				/* translators: %s: link to the vendor-onboarding doc. */
				wp_kses_post( __( 'More onboarding options are in %s.', 'bsd-woo-stripe-connect-split-pay' ) ),
				'<a href="' . esc_url( $spp_docs['vendors'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Connecting vendor Stripe accounts', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
			); ?></p>
		</div>

		<?php
		// 3.8.5: connect a Stripe account that already exists (Stripe Connect OAuth).
		$spp_oauth_msg    = get_transient( 'spp_oauth_msg_' . get_current_user_id() );
		if ( $spp_oauth_msg !== false ) {
			delete_transient( 'spp_oauth_msg_' . get_current_user_id() );
		}
		$spp_oauth_class = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\BSD_SCA';
		$spp_oauth_ids   = array(
			'test' => class_exists( $spp_oauth_class ) ? $spp_oauth_class::spp_oauth_client_id( 'test' ) : '',
			'live' => class_exists( $spp_oauth_class ) ? $spp_oauth_class::spp_oauth_client_id( 'live' ) : '',
		);
		$spp_oauth_redirect = class_exists( $spp_oauth_class ) ? $spp_oauth_class::spp_oauth_redirect_uri() : '';
		?>
		<div class="spp-card" id="spp-oauth-connect">
			<div class="spp-card-head"><h3><?php esc_html_e( 'Connect an existing Stripe account', 'bsd-woo-stripe-connect-split-pay' ); ?></h3></div>
			<p class="spp-help"><?php esc_html_e( 'The connect links above always create a new Stripe account. Use this instead when the account already exists, for example your own account. Finish the connection in this browser: sign in to Stripe with the account you want to connect and approve it. The account is then listed under Connected accounts below.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<?php if ( is_array( $spp_oauth_msg ) && ! empty( $spp_oauth_msg['message'] ) ) : ?>
				<div class="notice inline <?php echo ( $spp_oauth_msg['status'] ?? '' ) === 'error' ? 'notice-error' : 'notice-success'; ?>" style="margin:10px 0 12px;"><p><?php echo esc_html( (string) $spp_oauth_msg['message'] ); ?></p></div>
			<?php endif; ?>
			<ol class="spp-help" style="margin-left:18px;">
				<li><?php
					printf(
						/* translators: %s: link to Stripe's OAuth settings. */
						wp_kses_post( __( 'In Stripe, open %s, turn on OAuth for Standard accounts, and add this redirect URI in both Test and Live mode:', 'bsd-woo-stripe-connect-split-pay' ) ),
						'<a href="https://dashboard.stripe.com/settings/connect/onboarding-options/oauth" target="_blank" rel="noopener">' . esc_html__( 'Settings → Connect → Onboarding options → OAuth', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
					);
				?><br /><code style="user-select:all;"><?php echo esc_html( $spp_oauth_redirect ); ?></code></li>
				<li><?php esc_html_e( 'Copy the Test and Live client IDs (they start with ca_) from the same page, paste them here and save.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
				<li><?php esc_html_e( 'Click Connect existing account for the mode you need and sign in with the account you want to connect.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
			</ol>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-top:8px;">
				<input type="hidden" name="action" value="spp_oauth_client_ids" />
				<?php wp_nonce_field( 'spp_oauth_client_ids' ); ?>
				<label><span class="spp-cs-name"><?php esc_html_e( 'Test client ID', 'bsd-woo-stripe-connect-split-pay' ); ?></span><br />
					<input type="text" name="client_id_test" value="<?php echo esc_attr( $spp_oauth_ids['test'] ); ?>" placeholder="ca_..." autocomplete="off" style="min-width:260px;" /></label>
				<label><span class="spp-cs-name"><?php esc_html_e( 'Live client ID', 'bsd-woo-stripe-connect-split-pay' ); ?></span><br />
					<input type="text" name="client_id_live" value="<?php echo esc_attr( $spp_oauth_ids['live'] ); ?>" placeholder="ca_..." autocomplete="off" style="min-width:260px;" /></label>
				<button type="submit" class="button"><?php esc_html_e( 'Save client IDs', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
			</form>
			<p style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;">
				<?php foreach ( array( 'live' => __( 'Connect existing account (Live)', 'bsd-woo-stripe-connect-split-pay' ), 'test' => __( 'Connect existing account (Test)', 'bsd-woo-stripe-connect-split-pay' ) ) as $spp_om => $spp_ol ) :
					$spp_o_ready = $spp_oauth_ids[ $spp_om ] !== '' && ! empty( $spp_has_key[ $spp_om ] );
					if ( $spp_o_ready ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=spp_oauth_connect_start&spp_mode=' . $spp_om ), 'spp_oauth_connect_start' ) ); ?>"><?php echo esc_html( $spp_ol ); ?></a>
					<?php else : ?>
						<span class="button" aria-disabled="true" style="opacity:.55;cursor:not-allowed;" title="<?php echo esc_attr( $spp_om === 'live' ? __( 'Needs the Live client ID and the Live platform secret key.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Needs the Test client ID and the Test platform secret key.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>"><?php echo esc_html( $spp_ol ); ?></span>
					<?php endif;
				endforeach; ?>
			</p>
		</div>

		<?php // Exact-ID pairing repair for accounts that already exist in both modes. ?>
		<div class="spp-card">
			<div class="spp-card-head"><h3><?php esc_html_e( 'Pair existing Test and Live accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></h3></div>
			<p class="spp-help"><?php esc_html_e( 'Use this only after confirming the exact Test and Live account IDs belong to the same vendor. Names and email addresses are not enough to prove ownership.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

			<?php if ( $spp_pair_status !== '' ) : ?>
				<div class="notice inline <?php echo $spp_pair_status === 'paired' || $spp_pair_status === 'unpaired' ? 'notice-success' : 'notice-error'; ?>" style="margin:10px 0 12px;"><p>
					<?php if ( $spp_pair_status === 'paired' ) : ?>
						<?php esc_html_e( 'The exact Test and Live account IDs are now paired for routing.', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php elseif ( $spp_pair_status === 'unpaired' ) : ?>
						<?php esc_html_e( 'The exact registry confirmation was removed.', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php elseif ( $spp_pair_status === 'conflict' ) : ?>
						<?php esc_html_e( 'That pair conflicts with another confirmed account relation, so nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'The pair was not changed. Select exact accounts already synced in their matching modes.', 'bsd-woo-stripe-connect-split-pay' ); ?>
					<?php endif; ?>
				</p></div>
			<?php endif; ?>

			<?php if ( ! empty( $spp_mode_accounts['test'] ) && ! empty( $spp_mode_accounts['live'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-top:12px;">
					<input type="hidden" name="action" value="spp_confirm_account_pair" />
					<?php wp_nonce_field( 'spp_confirm_account_pair' ); ?>
					<label><span class="spp-cs-name"><?php esc_html_e( 'Test account', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
						<select name="test_account_id" required>
							<option value=""><?php esc_html_e( 'Select Test account', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
							<?php foreach ( $spp_mode_accounts['test'] as $spp_pair_id => $spp_pair_row ) :
								$spp_pair_name  = trim( (string) ( $spp_pair_row['bsd_account_name'] ?? '' ) );
								$spp_pair_email = trim( (string) ( $spp_pair_row['bsd_account_email'] ?? '' ) );
								$spp_pair_label = trim( $spp_pair_name . ( $spp_pair_email !== '' ? ' - ' . $spp_pair_email : '' ) );
								$spp_pair_label = ( $spp_pair_label !== '' ? $spp_pair_label . ' - ' : '' ) . $spp_pair_id;
							?>
								<option value="<?php echo esc_attr( $spp_pair_id ); ?>"><?php echo esc_html( $spp_pair_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><span class="spp-cs-name"><?php esc_html_e( 'Live account', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
						<select name="live_account_id" required>
							<option value=""><?php esc_html_e( 'Select Live account', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
							<?php foreach ( $spp_mode_accounts['live'] as $spp_pair_id => $spp_pair_row ) :
								$spp_pair_name  = trim( (string) ( $spp_pair_row['bsd_account_name'] ?? '' ) );
								$spp_pair_email = trim( (string) ( $spp_pair_row['bsd_account_email'] ?? '' ) );
								$spp_pair_label = trim( $spp_pair_name . ( $spp_pair_email !== '' ? ' - ' . $spp_pair_email : '' ) );
								$spp_pair_label = ( $spp_pair_label !== '' ? $spp_pair_label . ' - ' : '' ) . $spp_pair_id;
							?>
								<option value="<?php echo esc_attr( $spp_pair_id ); ?>"><?php echo esc_html( $spp_pair_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Confirm exact pair', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
				</form>
			<?php else : ?>
				<p class="spp-sub" style="margin-top:10px;"><?php esc_html_e( 'Sync at least one exact Test account and one exact Live account before confirming a pair.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<?php endif; ?>

			<?php if ( ! empty( $spp_registered_pairs ) ) : ?>
				<table class="spp-cs-table widefat striped">
					<thead><tr><th><?php esc_html_e( 'Confirmed Test ID', 'bsd-woo-stripe-connect-split-pay' ); ?></th><th><?php esc_html_e( 'Confirmed Live ID', 'bsd-woo-stripe-connect-split-pay' ); ?></th><th><?php esc_html_e( 'Action', 'bsd-woo-stripe-connect-split-pay' ); ?></th></tr></thead>
					<tbody><?php foreach ( $spp_registered_pairs as $spp_registered_pair ) : ?>
						<tr>
							<td><span class="spp-cs-id"><?php echo esc_html( $spp_registered_pair['test'] ); ?></span></td>
							<td><span class="spp-cs-id"><?php echo esc_html( $spp_registered_pair['live'] ); ?></span></td>
							<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="spp_remove_account_pair" />
								<input type="hidden" name="test_account_id" value="<?php echo esc_attr( $spp_registered_pair['test'] ); ?>" />
								<input type="hidden" name="live_account_id" value="<?php echo esc_attr( $spp_registered_pair['live'] ); ?>" />
								<?php wp_nonce_field( 'spp_remove_account_pair' ); ?>
								<button type="submit" class="button"><?php esc_html_e( 'Remove confirmation', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
							</form></td>
						</tr>
					<?php endforeach; ?></tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php // Status matrix. ?>
		<div class="spp-card">
			<div class="spp-card-head">
				<h3><?php esc_html_e( 'Connected accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></h3>
				<span>
					<button type="button" class="button button-primary" id="spp-cs-refresh" data-nonce="<?php echo esc_attr( wp_create_nonce( 'spp_sync_all_modes' ) ); ?>"><?php esc_html_e( 'Refresh from Stripe', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
					<span id="spp-cs-refresh-status" class="spp-sub" style="margin-left:8px;"></span>
				</span>
			</div>

			<?php if ( empty( $spp_vendors ) ) : ?>
				<p class="spp-sub"><?php esc_html_e( 'No connected vendor accounts yet. Share a connect link above, then click “Refresh from Stripe”.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
			<?php else : ?>
				<table class="spp-cs-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Account Name / ID', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
						<th><?php esc_html_e( 'Test Mode', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
						<th><?php esc_html_e( 'Live Mode', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $spp_vendors as $v ) :
						$test_id = (string) ( $v['test'] ?? '' );
						$live_id = (string) ( $v['live'] ?? '' );
						$unk_id  = (string) ( $v['unknown'] ?? '' );
						$name    = $v['name'] !== '' ? $v['name'] : ( $v['email'] !== '' ? $v['email'] : __( '(unnamed vendor)', 'bsd-woo-stripe-connect-split-pay' ) );
						$test_connect_url = '';
						$live_connect_url = '';
						if ( class_exists( '\\SplitPay\\Frontend\\VendorConnectShortcode' ) ) {
							if ( $test_id === '' && $live_id !== '' && $spp_mode_usable( 'test' ) ) {
								$test_connect_url = \SplitPay\Frontend\VendorConnectShortcode::connectUrl( $live_id, 'test' );
							}
							if ( $live_id === '' && $test_id !== '' && $spp_mode_usable( 'live' ) ) {
								$live_connect_url = \SplitPay\Frontend\VendorConnectShortcode::connectUrl( $test_id, 'live' );
							}
						}
					?>
						<tr>
							<td>
								<span class="spp-cs-name"><?php echo esc_html( $name ); ?></span>
								<?php if ( $v['email'] !== '' && $v['name'] !== '' ) : ?>
									<span class="spp-cs-email"><?php echo esc_html( $v['email'] ); ?></span>
								<?php endif; ?>
								<?php if ( $test_id === '' && $live_id === '' && $unk_id !== '' ) : ?>
									<span class="spp-cs-id"><?php echo esc_html( $unk_id ); ?> · <?php esc_html_e( 'unverified — click Refresh', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php $spp_render_cell( $spp_cell_state( $test_id, 'test' ), $test_id ); ?>
								<?php if ( $test_connect_url !== '' ) : ?>
									<div class="spp-clink spp-specific-link" style="margin-top:8px;">
										<label for="spp-missing-test-<?php echo esc_attr( substr( md5( $live_id ), 0, 12 ) ); ?>"><?php esc_html_e( 'This vendor\'s Test link', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
										<div class="spp-clink-row"><input id="spp-missing-test-<?php echo esc_attr( substr( md5( $live_id ), 0, 12 ) ); ?>" type="text" readonly class="spp-clink-input" value="<?php echo esc_url( $test_connect_url ); ?>" onfocus="this.select();" /><button type="button" class="button spp-clink-copy" data-clip="<?php echo esc_attr( $test_connect_url ); ?>"><?php esc_html_e( 'Copy Test link', 'bsd-woo-stripe-connect-split-pay' ); ?></button></div>
									</div>
								<?php endif; ?>
							</td>
							<td>
								<?php $spp_render_cell( $spp_cell_state( $live_id, 'live' ), $live_id ); ?>
								<?php if ( $live_connect_url !== '' ) : ?>
									<div class="spp-clink spp-specific-link" style="margin-top:8px;">
										<label for="spp-missing-live-<?php echo esc_attr( substr( md5( $test_id ), 0, 12 ) ); ?>"><?php esc_html_e( 'This vendor\'s Live link', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
										<div class="spp-clink-row"><input id="spp-missing-live-<?php echo esc_attr( substr( md5( $test_id ), 0, 12 ) ); ?>" type="text" readonly class="spp-clink-input" value="<?php echo esc_url( $live_connect_url ); ?>" onfocus="this.select();" /><button type="button" class="button spp-clink-copy" data-clip="<?php echo esc_attr( $live_connect_url ); ?>"><?php esc_html_e( 'Copy Live link', 'bsd-woo-stripe-connect-split-pay' ); ?></button></div>
									</div>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
	<?php endif; ?>

</div>

<script>
( function () {
	// Copy-to-clipboard for the connect links.
	document.querySelectorAll( '.spp-clink-copy' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var val = btn.getAttribute( 'data-clip' ) || '';
			var done = function () {
				var prev = btn.textContent;
				btn.textContent = <?php echo wp_json_encode( __( 'Copied — opening may create a Stripe account', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
				setTimeout( function () { btn.textContent = prev; }, 1500 );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( val ).then( done ).catch( function () {
					var i = btn.parentNode.querySelector( '.spp-clink-input' ); if ( i ) { i.focus(); i.select(); document.execCommand( 'copy' ); done(); }
				} );
			} else {
				var i = btn.parentNode.querySelector( '.spp-clink-input' ); if ( i ) { i.focus(); i.select(); try { document.execCommand( 'copy' ); } catch ( e ) {} done(); }
			}
		} );
	} );

	// Refresh from Stripe → reuse the sync_all_modes AJAX, then reload.
	var refresh = document.getElementById( 'spp-cs-refresh' );
	if ( refresh ) {
		var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var nonce   = refresh.getAttribute( 'data-nonce' );
		var statusEl = document.getElementById( 'spp-cs-refresh-status' );
		refresh.addEventListener( 'click', function () {
			refresh.disabled = true;
			if ( statusEl ) { statusEl.textContent = <?php echo wp_json_encode( __( 'Checking Stripe…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>; }
			var fd = new FormData();
			fd.append( 'action', 'spp_sync_all_modes' );
			fd.append( '_wpnonce', nonce );
			fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } )
				.then( function ( r ) { return r.json(); } )
				.then( function () { window.location.reload(); } )
				.catch( function () {
					refresh.disabled = false;
					if ( statusEl ) { statusEl.textContent = <?php echo wp_json_encode( __( 'Could not reach Stripe. Try again.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>; }
				} );
		} );
	}
} )();
</script>
