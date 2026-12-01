<?php
/**
 * First-run setup wizard (3.8.0).
 *
 * A hidden admin page (registered in menus.php under the non-menu options.php
 * parent) that guides a NEW install from zero to a first successful transfer.
 * It is deliberately thin: each step reuses an already-validated surface or AJAX
 * endpoint rather than duplicating save logic —
 *   - key entry → the Integrations tab (save_gateway_key, with its validator),
 *   - confirm platform account → spp_universal_optin (PlatformDetector::detect),
 *   - routing → Global Transfer Settings or per-product Split Pay settings,
 *   - readiness → spp_preflight_check (the same capability policy as runtime),
 *   - finish → spp_wizard_finish (server-side readiness gate, then completion).
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( __NAMESPACE__ . '\\spp_render_setup_wizard' ) ) {
	/**
	 * Render the setup wizard page.
	 */
	function spp_render_setup_wizard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bsd-woo-stripe-connect-split-pay' ) );
		}

		$ctx       = function_exists( __NAMESPACE__ . '\\spp_universal_migration_context' )
			? spp_universal_migration_context()
			: array( 'platform' => array( 'connected' => false, 'id' => '', 'name' => '' ), 'gateways' => array(), 'universal_key' => '', 'mode' => 'test' );
		$readiness = class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
			? \SplitPay\Core\ReadinessEvaluator::local( (string) ( $ctx['mode'] ?? 'test' ) )
			: array();
		$platform  = array(
			'connected' => ! empty( $readiness['platform']['identity_verified'] ),
			'id'        => (string) ( $readiness['platform']['account_id'] ?? '' ),
			'name'      => (string) ( $readiness['platform']['name'] ?? '' ),
		);
		$has_key   = ! empty( $readiness['key']['detected'] );
		$integrations = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' );
		$splits_url   = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=main' );
		$status_url   = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=status' );
		$optin_nc     = wp_create_nonce( 'spp_universal_optin' );
		$prefl_nc     = wp_create_nonce( 'spp_preflight_check' );
		$finish_nc    = wp_create_nonce( 'spp_wizard_finish' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Set up Split Pay', 'bsd-woo-stripe-connect-split-pay' ); ?></h1>
			<p class="description" style="max-width:760px"><?php esc_html_e( 'Four steps to a verified automatic vendor transfer. Saving a key, verifying the platform identity, connecting a recipient, and proving routing readiness are separate states.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>

			<style>
				.spp-wiz{max-width:760px}
				.spp-wiz-step{background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:6px;padding:16px 20px;margin:14px 0}
				.spp-wiz-step h2{margin:0 0 6px;font-size:15px}
				.spp-wiz-num{display:inline-block;width:22px;height:22px;line-height:22px;text-align:center;background:#2271b1;color:#fff;border-radius:50%;font-size:12px;margin-right:8px}
				.spp-wiz-ok{color:#1a7f37;font-weight:700}
				.spp-warn{color:#8a6100;font-weight:700}
				.spp-muted{color:#646970}
				#spp-wiz-detect-result,#spp-wiz-preflight-result{margin-top:10px}
				#spp-wiz-preflight-result .spp-pf-row{padding:3px 0}
			</style>

			<div class="spp-wiz">

				<div class="spp-wiz-step">
					<h2><span class="spp-wiz-num">1</span><?php esc_html_e( 'Add your platform secret key', 'bsd-woo-stripe-connect-split-pay' ); ?>
						<?php if ( $has_key ) : ?><span class="spp-wiz-ok">&#10003;</span><?php endif; ?>
					</h2>
					<p class="spp-muted"><?php esc_html_e( 'Paste your Stripe platform secret key on the Integrations tab (we validate the prefix and confirm it can act as a platform).', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( $integrations ); ?>"><?php echo $has_key ? esc_html__( 'Review key on Integrations', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Open Integrations tab', 'bsd-woo-stripe-connect-split-pay' ); ?></a></p>
				</div>

				<div class="spp-wiz-step">
					<h2><span class="spp-wiz-num">2</span><?php esc_html_e( 'Confirm your platform account', 'bsd-woo-stripe-connect-split-pay' ); ?>
						<?php if ( ! empty( $platform['connected'] ) ) : ?><span class="spp-wiz-ok">&#10003;</span><?php endif; ?>
					</h2>
					<?php if ( ! empty( $platform['connected'] ) ) : ?>
						<p><?php esc_html_e( 'Detected:', 'bsd-woo-stripe-connect-split-pay' ); ?>
							<strong><?php echo esc_html( $platform['name'] !== '' ? $platform['name'] : $platform['id'] ); ?></strong>
							<code><?php echo esc_html( $platform['id'] ); ?></code></p>
					<?php else : ?>
						<p class="spp-muted"><?php esc_html_e( 'Once your key is saved, detect and confirm your Stripe platform account.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
						<p><button type="button" class="button button-primary" id="spp-wiz-detect" data-nonce="<?php echo esc_attr( $optin_nc ); ?>"><?php esc_html_e( 'Detect my account', 'bsd-woo-stripe-connect-split-pay' ); ?></button></p>
						<div id="spp-wiz-detect-result"></div>
					<?php endif; ?>
				</div>

				<div class="spp-wiz-step">
					<h2><span class="spp-wiz-num">3</span><?php esc_html_e( 'Sync accounts &amp; configure routing', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
					<p class="spp-muted"><?php esc_html_e( 'Sync connected accounts, then configure either a global split or one or more per-product splits. Product-only routing is valid.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<p>
						<a class="button" href="<?php echo esc_url( $integrations ); ?>"><?php esc_html_e( 'Sync accounts', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
						<a class="button" href="<?php echo esc_url( $splits_url ); ?>"><?php esc_html_e( 'Set default split', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
					</p>
				</div>

				<div class="spp-wiz-step">
					<h2><span class="spp-wiz-num">4</span><?php esc_html_e( 'Check readiness &amp; finish', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
					<p class="spp-muted"><?php esc_html_e( 'Run a readiness check — it predicts whether a real transfer would succeed, using the same checks the transfer engine applies.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<p>
						<button type="button" class="button" id="spp-wiz-preflight" data-nonce="<?php echo esc_attr( $prefl_nc ); ?>"><?php esc_html_e( 'Run readiness check', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
						<button type="button" class="button button-primary" id="spp-wiz-finish" data-nonce="<?php echo esc_attr( $finish_nc ); ?>" style="margin-left:6px" disabled aria-disabled="true"><?php esc_html_e( 'Finish setup', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
						<a href="<?php echo esc_url( $status_url ); ?>" id="spp-wiz-skip" class="spp-muted" style="margin-left:10px"><?php esc_html_e( 'Skip for now', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
					</p>
					<p class="spp-muted"><?php esc_html_e( 'Skip exits without marking setup complete. Routing remains not ready, and you can resume this four-step wizard from Platform Status.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<div id="spp-wiz-preflight-result"></div>
				</div>
			</div>
		</div>

		<script>
		( function () {
			var ajaxurl = window.ajaxurl || '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
			var finish = document.getElementById( 'spp-wiz-finish' );

			function post( action, nonce, cb ) {
				var fd = new FormData();
				fd.append( 'action', action );
				fd.append( '_wpnonce', nonce );
				fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd } )
					.then( function ( r ) { return r.json(); } ).then( function ( j ) { cb( null, j ); } )
					.catch( function ( e ) { cb( e ); } );
			}

			var detect = document.getElementById( 'spp-wiz-detect' );
			if ( detect ) {
				detect.addEventListener( 'click', function () {
					detect.disabled = true;
					var out = document.getElementById( 'spp-wiz-detect-result' );
					out.textContent = <?php echo wp_json_encode( __( 'Detecting…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					post( 'spp_universal_optin', detect.getAttribute( 'data-nonce' ), function ( err, j ) {
						if ( ! err && j && j.success ) { location.reload(); }
						else { detect.disabled = false; out.textContent = ( j && j.data && j.data.message ) ? j.data.message : <?php echo wp_json_encode( __( 'Could not detect your platform account. Add your key on the Integrations tab first.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>; }
					} );
				} );
			}

			var pf = document.getElementById( 'spp-wiz-preflight' );
			if ( pf ) {
				pf.addEventListener( 'click', function () {
					pf.disabled = true;
					var out = document.getElementById( 'spp-wiz-preflight-result' );
					out.textContent = <?php echo wp_json_encode( __( 'Running readiness check…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					post( 'spp_preflight_check', pf.getAttribute( 'data-nonce' ), function ( err, j ) {
						pf.disabled = false;
						if ( finish ) {
							finish.disabled = true;
							finish.setAttribute( 'aria-disabled', 'true' );
						}
						if ( err || ! j || ! j.success || ! j.data || ! j.data.rows ) { out.textContent = <?php echo wp_json_encode( __( 'Readiness check failed to run.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>; pf.focus(); return; }
						out.textContent = '';
						j.data.rows.forEach( function ( row ) {
							var d = document.createElement( 'div' ); d.className = 'spp-pf-row';
							var icon = document.createElement( 'span' );
							icon.className = row.ok ? 'spp-wiz-ok' : 'spp-warn';
							icon.textContent = row.ok ? '\u2713' : '\u26a0';
							d.appendChild( icon );
							d.appendChild( document.createTextNode( ' ' + row.label ) );
							out.appendChild( d );
						} );
						if ( finish && j.data.ready ) {
							finish.disabled = false;
							finish.setAttribute( 'aria-disabled', 'false' );
							finish.focus();
						} else {
							pf.focus();
						}
					} );
				} );
			}

			if ( finish ) {
				finish.addEventListener( 'click', function () {
					finish.disabled = true;
					finish.setAttribute( 'aria-disabled', 'true' );
					post( 'spp_wizard_finish', finish.getAttribute( 'data-nonce' ), function ( err, j ) {
						if ( ! err && j && j.success && j.data && j.data.redirect ) {
							window.location.href = j.data.redirect;
							return;
						}
						var out = document.getElementById( 'spp-wiz-preflight-result' );
						out.textContent = ( j && j.data && j.data.message )
							? j.data.message
							: <?php echo wp_json_encode( __( 'Setup is not ready to finish.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
						finish.disabled = true;
						finish.setAttribute( 'aria-disabled', 'true' );
						if ( pf ) {
							pf.focus();
						}
					} );
				} );
			}
		}() );
		</script>
		<?php
	}
}
