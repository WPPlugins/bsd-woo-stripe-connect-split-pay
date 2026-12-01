<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

use Exception;
use WP_Query;
if ( !defined( 'ABSPATH' ) ) {
    exit( 'Sorry!' );
}
// Exit if accessed directly
require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
final class SPP_Product_Settings_Row_Restored_Exception extends \RuntimeException {
}

if ( !class_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\BSD_SCA' ) ) {
    class BSD_SCA {
        public $log_prefix = '[BSD Split Pay for Stripe Connect] ';

        /**
         * 3.8.0: per-request cache for the bsd_account_mode column-existence probe.
         * Class static (flushable) — NOT a function-level static — so a migration that
         * ADDS the column mid-request can flush it and the dropdown path re-probes,
         * mirroring ConnectedAccounts::flushModeColumnCache() (commit f075f41).
         *
         * @var array<string,bool>
         */
        private static $mode_column_exists = array();

        /**
         * Forget the cached column-existence verdict so the next
         * account_mode_column_exists() call re-probes. Called from class-db-updates
         * right after migration-377/384 touch the column in the same request.
         *
         * @since 3.8.0
         * @return void
         */
        public static function flush_mode_column_cache() {
            self::$mode_column_exists = array();
        }

        public function run() {
            add_action( 'admin_init', array($this, 'bsd_connect_standard_account') );
            // add_action( 'admin_init', array( $this, 'spp_no_keys_redirect_rule' ) );
            add_action( 'admin_init', array($this, 'spp_redirect_to_settings') );
            // Stripe-backed account discovery and mode verification must never run
            // as a side effect of loading an admin page. The explicit Sync and
            // readiness actions below own provider reads.
            add_action( 'wp_ajax_fetch_accounts', array($this, 'fetch_accounts') );
            add_action( 'wp_ajax_clear_accounts', array($this, 'clear_accounts') );
            add_action( 'wp_ajax_add_custom_account', array($this, 'add_custom_account') );
            add_action( 'admin_init', array($this, 'store_selected_accounts'), 10 );
            add_action( 'admin_init', array($this, 'spp_vendor_options_process'), 12 );
            add_action( 'plugins_loaded', array($this, 'update_log_table') );
            add_action( 'plugins_loaded', array($this, 'update_log_table_integration_source') );
            add_action( 'plugins_loaded', array($this, 'update_account_id_table') );
            add_action( 'admin_notices', array($this, 'sps_admin_notices') );
            add_action( 'wp_ajax_fetch_more_filter', array($this, 'add_more_bulk_editor_filter') );
            add_action( 'wp_ajax_fetch_search_result', array($this, 'product_search_data') );
            add_action( 'wp_ajax_save_product_bulk_edit', array($this, 'save_product_bulk_edit_data') );
            add_action( 'wp_ajax_spp_bulk_append_recipient', array($this, 'spp_bulk_append_recipient') );
            $transfer_email = get_option( 'transfer_email', false );
            if ( $transfer_email == '1' ) {
                add_filter(
                    'wc_get_template',
                    array($this, 'sps_get_woocommerce_template'),
                    10,
                    5
                );
                add_filter( 'woocommerce_email_classes', array($this, 'add_transfer_success_order_woocommerce_email') );
            }
            // Use the woocommerce email template under this plugin directory.
            add_filter(
                'pre_update_option',
                array($this, 'filter_masked_key'),
                10,
                3
            );
            // 3.8.0 (notice sweep): stripe_key_notice_cb is retired. It duplicated the
            // "configuration incomplete" notice (both said "configure your keys"), it
            // wasn't dismissible at all, it rendered on every admin screen, and it
            // only understood the LEGACY key options — so a universal-key site saw a
            // permanent, un-closable warning about keys it had already configured.
            // spp_configuration_incomplete_notice() carries the key guidance now
            // (canonical-aware, screen-scoped, persistently dismissible).
            add_action( 'wp_ajax_sync_webhooks', array($this, 'sync_webhooks') );
            // 3.8.1 (T-WEBHOOK): invalidate the cached webhook-health verdict the instant any
            // platform secret key changes, so the Status tab / Stripe-configuration page
            // re-validates against Stripe on the very next load (opportunistic + transient —
            // no cron). Registered on both the settings-API keys (stripe_*_api_secret_key)
            // and the Integrations-tab keys (spp_wc_stripe_*_secret_key). filter_masked_key
            // short-circuits re-saves of masked values, so these fire only on real changes.
            foreach ( array(
                'stripe_test_api_secret_key',
                'stripe_api_secret_key',
                'spp_wc_stripe_test_secret_key',
                'spp_wc_stripe_live_secret_key'
            ) as $spp_key_opt ) {
                add_action( 'update_option_' . $spp_key_opt, array($this, 'flush_webhook_health_cache') );
                add_action( 'add_option_' . $spp_key_opt, array($this, 'flush_webhook_health_cache') );
            }
            // 3.8.1 (T-WEBHOOK): fallback "last Stripe event received" stamp on the
            // Stripe-driven success path, so a dead webhook reads as a stale date, not an
            // absence, on the Status tab.
            add_action( 'spp_transfer_succeeded', array($this, 'stamp_last_stripe_event') );
            add_action( 'wp_ajax_spp_sync_gateway_webhooks', array($this, 'sync_gateway_webhooks') );
            add_action( 'wp_ajax_spp_sync_gateway_accounts', array($this, 'sync_gateway_accounts') );
            // 3.8.0 — sync connected accounts for BOTH modes (whichever platform
            // keys exist), tagging each by the listing key's mode. Mode-agnostic:
            // the site's charge mode doesn't affect what we sync/show.
            add_action( 'wp_ajax_spp_sync_all_modes', array($this, 'sync_all_modes') );
            add_action( 'wp_ajax_spp_save_gateway_key', array($this, 'save_gateway_key') );
            // 3.8.1 (M3/M4) — first-class "Reset / reconnect Split Pay accounts"
            // danger-zone control: TRUNCATE the accounts cache + re-sync from Stripe,
            // so merchants have a safe alternative to uninstall/reinstall (which also
            // wipes their saved keys).
            add_action( 'wp_ajax_spp_reset_accounts', array($this, 'spp_reset_accounts') );
            // 3.8.0 (Universal Stripe Gateway): opt into the single-platform-key
            // model + the Connection/Status tab's readiness preflight.
            add_action( 'wp_ajax_spp_universal_optin', array($this, 'spp_universal_optin') );
            add_action( 'wp_ajax_spp_preflight_check', array($this, 'spp_preflight_check') );
            // 3.8.5 — Platform Status: the read-only `wp spp verify-integrity` checks,
            // and clearing an account from the disconnected-account block list.
            add_action( 'wp_ajax_spp_integrity_check', array($this, 'spp_integrity_check') );
            add_action( 'admin_post_spp_unblock_account', array($this, 'spp_unblock_account') );
            // 3.8.0 — empirically verify each gateway's compatibility against Stripe.
            add_action( 'wp_ajax_spp_verify_gateway_compat', array($this, 'spp_verify_gateway_compat') );
            // 3.8.0 — mark the first-run setup wizard complete.
            add_action( 'wp_ajax_spp_wizard_finish', array($this, 'spp_wizard_finish') );
            // 3.8.0 (sc-7133/sc-7214) — marketplace adapter settings + actions
            // (WCFM card on the Integrations tab). All PRO-gated in the handlers.
            add_action( 'wp_ajax_spp_save_marketplace_setting', array($this, 'spp_save_marketplace_setting') );
            add_action( 'wp_ajax_spp_rescan_marketplaces', array($this, 'spp_rescan_marketplaces') );
            add_action( 'wp_ajax_spp_wcfm_backfill_links', array($this, 'spp_wcfm_backfill_links') );
            // 3.8.5: an administrator links a WCFM vendor to a Stripe account that was
            // created outside Split Pay (for example in the Stripe Dashboard).
            add_action( 'admin_post_spp_wcfm_link_vendor_account', array($this, 'spp_wcfm_link_vendor_account') );
            add_action( 'wp_ajax_spp_wcfm_resync_membership', array($this, 'spp_wcfm_resync_membership') );
            // 3.8.0 (debt ledger): admin write-off of a vendor's outstanding debt
            // (e.g. the vendor left the platform). Ledger-only — moves no money.
            add_action( 'admin_post_spp_debt_writeoff', array($this, 'spp_debt_writeoff') );
            // 3.8.4: capability/nonce-guarded exact-ID repair for historical Test
            // and Live accounts. Email/name are never treated as ownership proof.
            add_action( 'admin_post_spp_confirm_account_pair', array($this, 'spp_confirm_account_pair') );
            add_action( 'admin_post_spp_remove_account_pair', array($this, 'spp_remove_account_pair') );
            // 3.8.5: connect a Stripe account that already exists (Stripe Connect
            // OAuth, Standard accounts). Administrators only; the connected account
            // then arrives through the same sync as "Refresh from Stripe".
            add_action( 'admin_post_spp_oauth_client_ids', array($this, 'spp_oauth_client_ids') );
            add_action( 'admin_post_spp_oauth_connect_start', array($this, 'spp_oauth_connect_start') );
            add_action( 'admin_post_spp_oauth_connect_return', array($this, 'spp_oauth_connect_return') );
            // 3.7.5 (PT-7): AJAX endpoint for persistent dismissal of SPP
            // admin notices when the user clicks the native "X" close button.
            add_action( 'wp_ajax_spp_persist_dismiss_notice', array($this, 'persist_dismiss_notice') );
            // 3.7.5 (PT-7): Print the small JS shim that wires the native
            // dismiss-button click to the AJAX endpoint above. Loaded on
            // every admin page so the notices stay dismissed across reloads.
            add_action( 'admin_footer', array($this, 'persist_dismiss_notice_js') );
            add_action( 'admin_notices', array($this, 'spp_notice_for_unsupport_product_types') );
            // 3.8.0: retired the stale "Split Pay v3.7.0: New Integrations tab"
            // upgrade announcement (3 versions old). The Connection/Status tab +
            // the 3.8.0 "meet the Universal Stripe system" notice replace it.
        }

        /**
         * 3.7.5 (PT-7) — persistent-dismiss endpoint.
         *
         * The native WordPress "X" close button on `is-dismissible` notices
         * only hides the DOM node for the current page. We capture that click
         * in JS and POST here so the dismissal sticks across page reloads.
         *
         * Each notice that wants to persist sets a `data-spp-persist-dismiss`
         * attribute to an identifier. The identifier maps to the storage
         * location below — option, user_meta, or (in future) transient.
         *
         * Only an explicit allowlist is honoured, so this can't be used to
         * blow away arbitrary options.
         */
        public function persist_dismiss_notice() {
            check_ajax_referer( 'spp_persist_dismiss_notice', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => 'caps',
                ], 403 );
            }
            $id = ( isset( $_POST['notice_id'] ) ? sanitize_key( wp_unslash( $_POST['notice_id'] ) ) : '' );
            if ( $id === '' ) {
                wp_send_json_error( [
                    'message' => 'no_id',
                ] );
            }
            // option-key dismissals (per-site).
            $option_keys = array('bsd_split_pay_374_recovery_notice', 'bsd_spp_mode_mismatch_notices', 'bsd_spp_incompatible_gateway_notices');
            // user-meta dismissals (per-user).
            $user_meta_keys = array(
                // 3.8.0 — "meet the Universal Stripe system" upgrade notice.
                'spp_universal_migration_notice_dismissed',
                // 3.8.x — marketplace walling-off notices (stale settings / coexistence).
                'spp_stale_marketplace_notice_dismissed',
                'spp_marketplace_coexist_notice_dismissed',
                // 3.8.0 — "Product Extras (PEWC) integration is in Beta" heads-up.
                'spp_pewc_beta_notice_dismissed',
                // 3.8.0 (notice sweep) — the "configuration incomplete" setup nag.
                'spp_config_incomplete_notice_dismissed',
                // sc-7420 — "no enabled payment method can fund a transfer" warning.
                'spp_no_transfer_source_notice_dismissed',
            );
            if ( in_array( $id, $option_keys, true ) ) {
                delete_option( $id );
                wp_send_json_success( [
                    'dismissed' => $id,
                    'storage'   => 'option',
                ] );
            }
            if ( in_array( $id, $user_meta_keys, true ) ) {
                update_user_meta( get_current_user_id(), $id, true );
                wp_send_json_success( [
                    'dismissed' => $id,
                    'storage'   => 'user_meta',
                ] );
            }
            wp_send_json_error( [
                'message' => 'unknown_id',
            ] );
        }

        /**
         * 3.7.5 (PT-7) — JS shim that wires the native "X" dismiss button on
         * any notice carrying `data-spp-persist-dismiss="<id>"` to our AJAX
         * endpoint above. Printed in the admin footer on every admin page so
         * the dismissal works no matter where the notice surfaces.
         */
        public function persist_dismiss_notice_js() {
            $nonce = wp_create_nonce( 'spp_persist_dismiss_notice' );
            $ajax = admin_url( 'admin-ajax.php' );
            ?>
			<script>
			( function () {
				if ( window.sppPersistDismissBound ) { return; }
				window.sppPersistDismissBound = true;
				var ajaxUrl = <?php 
            echo wp_json_encode( $ajax );
            ?>;
				var nonce   = <?php 
            echo wp_json_encode( $nonce );
            ?>;

				/*
				 * 3.7.5 (PT-7 v2 hardening): use **document-level capture-phase
				 * delegation** for the dismiss click. The previous per-button
				 * `addEventListener( 'click', … )` was silently bypassed on any
				 * site that also runs StellarWP's notice-dismiss.js (shipped by
				 * Event Tickets / Event Tickets Plus / The Events Calendar) —
				 * that script attaches its own click handler that
				 * `stopImmediatePropagation()`s, so any later bubble-phase
				 * listener on the button never fires and the dismissal is
				 * never persisted server-side.
				 *
				 * A capture-phase listener on `document` runs before ANY of
				 * those third-party handlers can intervene, regardless of
				 * load order or stopPropagation use, AND removes the timing
				 * race for the .notice-dismiss button being injected
				 * asynchronously by wp-admin/js/common.js.
				 *
				 * Confirmed on docker pts-dev-spp-wp-1 with
				 * event-tickets-plus 6.9.2 active — the dispatch URL never
				 * reached admin-ajax.php before this fix.
				 */
				function dispatch( noticeId ) {
					try {
						var fd = new FormData();
						fd.append( 'action', 'spp_persist_dismiss_notice' );
						fd.append( '_wpnonce', nonce );
						fd.append( 'notice_id', noticeId );
						var sent = false;
						if ( typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function' ) {
							try { sent = !! navigator.sendBeacon( ajaxUrl, fd ); } catch ( _ ) { sent = false; }
						}
						if ( ! sent ) {
							fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd, keepalive: true } );
						}
					} catch ( e ) {}
				}

				document.addEventListener( 'click', function ( ev ) {
					var btn = ev.target;
					if ( ! btn || ! btn.classList || ! btn.classList.contains( 'notice-dismiss' ) ) {
						return;
					}
					// Walk up to find the persist-dismiss notice container.
					var notice = btn.closest( '[data-spp-persist-dismiss]' );
					if ( ! notice ) { return; }
					var id = notice.dataset.sppPersistDismiss;
					if ( ! id ) { return; }
					if ( notice.dataset.sppPersistFired === '1' ) { return; }
					notice.dataset.sppPersistFired = '1';
					dispatch( id );
				}, true /* capture */ );

				/*
				 * Also mark each notice with sppPersistBound=1 for back-compat
				 * with the v1 source-presence regression test
				 * (PtBugRegressionTest::test_admin_footer_js_marks_bound).
				 */
				function markBound() {
					var nodes = document.querySelectorAll( '[data-spp-persist-dismiss]' );
					for ( var i = 0; i < nodes.length; i++ ) {
						nodes[ i ].dataset.sppPersistBound = '1';
					}
				}
				if ( document.readyState === 'loading' ) {
					document.addEventListener( 'DOMContentLoaded', markBound );
				} else {
					markBound();
				}
			} )();
			</script>
			<?php 
        }

        public function spp_notice_for_unsupport_product_types() {
            global $pagenow;
            if ( $pagenow == 'post-new.php' || $pagenow == 'edit.php' || $pagenow == 'post.php' ) {
                if ( isset( $_GET['post'] ) && !empty( $_GET['post'] ) && 'product' === get_post_type( wp_unslash( $_GET['post'] ) ) ) {
                    $product = wc_get_product( wp_unslash( $_GET['post'] ) );
                    // sc-7301: the Split Pay product-data tab renders ONLY for product
                    // types whose CSS show_if_<type> class is actually emitted on the tab
                    // (WooCommerceIntegration::registerProductDataTab() / bsd_product_data_tab()
                    // set ['show_if_simple']; the Dokan adapter adds 'show_if_variable').
                    // 'grouped' and 'external' were previously whitelisted here as
                    // "supported" — which SUPPRESSED the unsupported-type notice — yet the
                    // tab carries no show_if_grouped / show_if_external class, so it never
                    // renders for them, and Split Pay transfers do not apply to those types
                    // at all (grouped products are containers whose purchasable children
                    // carry their own Split Pay config; external/affiliate products redirect
                    // off-site and never process payment through WooCommerce). Keeping them
                    // on the list left those merchants with neither a tab NOR a warning
                    // (silent absence). This list must match the types the tab is visible
                    // for, so the notice fires for grouped/external and the messaging
                    // reflects reality.
                    $supported_product_types = array(
                        'simple',
                        'variable',
                        // 3.8.5: WooCommerce Subscriptions reveals show_if_simple panels on its
                        // simple 'subscription' type, so the tab shows and the engine routes
                        // those lines by the same product settings (proven on a real charge).
                        'subscription',
                    );
                    // Every product type: also supported wherever the Split Pay tab now
                    // shows (bookings, events, courses, ...), from the same list the tab uses.
                    $spp_tab_shows = function_exists( __NAMESPACE__ . '\\spp_product_tab_shows_for_type' ) && spp_product_tab_shows_for_type( (string) $product->get_type() );
                    if ( !$spp_tab_shows && !in_array( $product->get_type(), $supported_product_types ) ) {
                        $list_of_compatible_wc_plugins = '<a href="https://docs.splitpayplugin.com/features/integrations-and-compatibility" target="_blank" rel="noopener noreferrer">list of compatible WooCommerce plugins</a>';
                        $support_link = '<a href="https://splitpayplugin.com/support/" target="_blank" rel="noopener noreferrer">reach out to support</a>';
                        ?>
							<div class="notice notice-warning">
								<p>
									<?php 
                        printf( 
                            /* translators: 1: compatible-products documentation link, 2: support link. */
                            esc_html__( "The Split Pay Plugin only works with some products out of the box. We've detected that you're using plugins to create different types of WooCommerce products that are not yet supported. Please review our %1\$s or %2\$s to request a custom integration.", 'bsd-woo-stripe-connect-split-pay' ),
                            wp_kses_post( $list_of_compatible_wc_plugins ),
                            wp_kses_post( $support_link )
                         );
                        ?>
								</p>
							</div>
						<?php 
                    }
                }
            }
        }

        /**
         * Retained for extensions that called the former automatic key-copy routine.
         *
         * @deprecated 3.8.2 Automatic Stripe-key copying is intentionally retired.
         */
        public function required_plugin_update_things() {
        }

        public function sync_webhooks() {
            // audit P1.4 — function-scope defaults for variables that the
            // later wp_send_json() call reads. The original code initialized
            // them inside the nonce-check branch, so a control-flow path
            // where the branch was skipped (impossible in practice but
            // statically undecidable) reached the reads undefined.
            $errors = array();
            $successes = array();
            $webhook_observations = array();
            $send_ajax_data = array(
                'success' => false,
                'message' => 'Something Wrong!!!',
                'data'    => array(),
            );
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json() calls wp_die() internally — explicit `die;` below was unreachable.
                wp_send_json( $send_ajax_data, 403 );
            }
            $security_valid = isset( $_POST['security'] ) && wp_verify_nonce( wp_unslash( $_POST['security'] ), 'spp_sync_webhook' );
            if ( !$security_valid ) {
                wp_die( '-1', '', array(
                    'response' => 403,
                ) );
            }
            if ( $security_valid ) {
                $checked_sources = array();
                $source_missing = new \stdClass();
                foreach ( array('woocommerce_stripe_settings', 'stripe_test_api_secret_key', 'stripe_api_secret_key') as $source_option ) {
                    $source_value = get_option( $source_option, $source_missing );
                    $checked_sources[$source_option] = array(
                        'exists' => $source_missing !== $source_value,
                        'value'  => ( $source_missing !== $source_value ? $source_value : null ),
                    );
                }
                $woocommerce_stripe_settings = ( $checked_sources['woocommerce_stripe_settings']['exists'] ? $checked_sources['woocommerce_stripe_settings']['value'] : false );
                $errors = array();
                $successes = array();
                if ( isset( $woocommerce_stripe_settings['enabled'] ) && $woocommerce_stripe_settings['enabled'] == 'yes' ) {
                    $test_webhook_data = array();
                    $webhook_data = array();
                    $webhook_url = site_url( '/?wc-api=wc_stripe' );
                    // --- TEST MODE ---
                    $stripe_key = ( $checked_sources['stripe_test_api_secret_key']['exists'] ? $checked_sources['stripe_test_api_secret_key']['value'] : false );
                    $test_endpoint_id = '';
                    $webhook_observations['test'] = array(
                        'verdict'     => 'unknown',
                        'endpoint_id' => '',
                        'reason'      => ( empty( $stripe_key ) ? 'no_key' : 'unverifiable' ),
                    );
                    if ( !empty( $woocommerce_stripe_settings['test_webhook_data'] ) ) {
                        $test_webhook_data = $woocommerce_stripe_settings['test_webhook_data'];
                        if ( isset( $test_webhook_data['id'] ) && !empty( $test_webhook_data['id'] ) ) {
                            $test_endpoint_id = $test_webhook_data['id'];
                        }
                    }
                    if ( !empty( $stripe_key ) ) {
                        $test_secret_key = ( isset( $woocommerce_stripe_settings['test_secret_key'] ) ? $woocommerce_stripe_settings['test_secret_key'] : '' );
                        if ( !empty( $test_secret_key ) ) {
                            try {
                                $wc_plugin_stripe = new \Stripe\StripeClient($test_secret_key);
                                $wc_plugin_account_obj = $wc_plugin_stripe->accounts->retrieve( null, array() );
                                $our_stripe_obj = new \Stripe\StripeClient($stripe_key);
                                $our_account_obj = $our_stripe_obj->accounts->retrieve( null, array() );
                                if ( $wc_plugin_account_obj && $our_account_obj ) {
                                    if ( $wc_plugin_account_obj->id != $our_account_obj->id ) {
                                        $woo_stripe_settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' );
                                        /* translators: %s: opening anchor tag (with URL) for the WooCommerce Stripe Payment Gateway plugin settings; closing tag is appended. */
                                        $errors['test_mode'][] = sprintf( __( 'API keys do not match the account connected to the %1$sWooCommerce Stripe Payment Gateway plugin%2$s.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . $woo_stripe_settings_url . '" target="_blank" rel="noopener noreferrer">', '</a>' );
                                    }
                                }
                            } catch ( \Exception $e ) {
                                $error_message = $e->getMessage();
                                \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                                $errors['test_mode'][] = $error_message;
                            }
                        }
                        if ( !isset( $errors['test_mode'][0] ) ) {
                            $stripe = new \Stripe\StripeClient($stripe_key);
                            $existing_webhook_response = null;
                            if ( !empty( $test_endpoint_id ) ) {
                                try {
                                    $existing_webhook_response = $stripe->webhookEndpoints->retrieve( $test_endpoint_id, array() );
                                    if ( !$this->webhook_endpoint_matches_site( $existing_webhook_response, $webhook_url ) ) {
                                        $existing_webhook_response = null;
                                    }
                                } catch ( \Exception $e ) {
                                    \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': test retrieve by ID failed, will try URL fallback: ' . $e->getMessage() );
                                    $existing_webhook_response = null;
                                }
                            }
                            $list_error = null;
                            if ( !$existing_webhook_response ) {
                                $existing_webhook_response = $this->find_webhook_endpoint_by_url( $stripe, $webhook_url, $list_error );
                            }
                            if ( null !== $list_error ) {
                                $errors['test_mode'][] = __( 'Split Pay couldn\'t read your webhook settings in Stripe with this key (a restricted key often can\'t), so the webhook was not checked. This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' );
                            } elseif ( $existing_webhook_response ) {
                                // 3.8.1: READ-ONLY. This used to append transfer.created/
                                // reversed/updated to WooCommerce Stripe's endpoint — events
                                // nothing in SPP consumes — and the write made WC Stripe's
                                // own enabled_events reconcile see the endpoint as modified,
                                // so it recreated it (new signing secret) on its next plugin
                                // update. Transfers are order-driven and never need those
                                // events; verifying the endpoint EXISTS is the entire job.
                                // The found endpoint object feeds successes[] (the JS shows
                                // its ✅ off successes.<mode>.length).
                                $successes['test_mode'][] = $existing_webhook_response;
                                $webhook_observations['test'] = array(
                                    'verdict'     => 'configured',
                                    'endpoint_id' => ( isset( $existing_webhook_response->id ) ? (string) $existing_webhook_response->id : '' ),
                                    'reason'      => 'matched',
                                );
                            } else {
                                $errors['test_mode'][] = __( 'No webhook endpoint found for this site. Please reconnect Stripe in the WooCommerce Stripe Payment Gateway settings to create a webhook endpoint, then check again.', 'bsd-woo-stripe-connect-split-pay' );
                                $webhook_observations['test'] = array(
                                    'verdict'     => 'missing',
                                    'endpoint_id' => '',
                                    'reason'      => 'no_match',
                                );
                            }
                        }
                    }
                    // --- LIVE MODE ---
                    $webhook_url = site_url( '/?wc-api=wc_stripe' );
                    $stripe_key = ( $checked_sources['stripe_api_secret_key']['exists'] ? $checked_sources['stripe_api_secret_key']['value'] : false );
                    $live_endpoint_id = '';
                    $webhook_observations['live'] = array(
                        'verdict'     => 'unknown',
                        'endpoint_id' => '',
                        'reason'      => ( empty( $stripe_key ) ? 'no_key' : 'unverifiable' ),
                    );
                    if ( isset( $woocommerce_stripe_settings['webhook_data'] ) && !empty( $woocommerce_stripe_settings['webhook_data'] ) ) {
                        $webhook_data = $woocommerce_stripe_settings['webhook_data'];
                        if ( isset( $webhook_data['id'] ) && !empty( $webhook_data['id'] ) ) {
                            $live_endpoint_id = $webhook_data['id'];
                        }
                    }
                    if ( !empty( $stripe_key ) ) {
                        $wc_stripe_secret_key = ( isset( $woocommerce_stripe_settings['secret_key'] ) ? $woocommerce_stripe_settings['secret_key'] : '' );
                        if ( !empty( $wc_stripe_secret_key ) ) {
                            try {
                                $wc_plugin_stripe = new \Stripe\StripeClient($wc_stripe_secret_key);
                                $wc_plugin_account_obj = $wc_plugin_stripe->accounts->retrieve( null, array() );
                                $our_stripe_obj = new \Stripe\StripeClient($stripe_key);
                                $our_account_obj = $our_stripe_obj->accounts->retrieve( null, array() );
                                if ( $wc_plugin_account_obj && $our_account_obj ) {
                                    if ( $wc_plugin_account_obj->id != $our_account_obj->id ) {
                                        $woo_stripe_settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' );
                                        /* translators: %s: opening anchor tag (with URL) for the WooCommerce Stripe Payment Gateway plugin settings; closing tag is appended. */
                                        $errors['live_mode'][] = sprintf( __( 'API keys do not match the account connected to the %1$sWooCommerce Stripe Payment Gateway plugin%2$s.', 'bsd-woo-stripe-connect-split-pay' ), '<a href="' . $woo_stripe_settings_url . '" target="_blank" rel="noopener noreferrer">', '</a>' );
                                    }
                                }
                            } catch ( \Exception $e ) {
                                $error_message = $e->getMessage();
                                \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                                $errors['live_mode'][] = $error_message;
                            }
                        }
                        if ( !isset( $errors['live_mode'][0] ) ) {
                            $stripe = new \Stripe\StripeClient($stripe_key);
                            $existing_webhook_response = null;
                            if ( !empty( $live_endpoint_id ) ) {
                                try {
                                    $existing_webhook_response = $stripe->webhookEndpoints->retrieve( $live_endpoint_id, array() );
                                    if ( !$this->webhook_endpoint_matches_site( $existing_webhook_response, $webhook_url ) ) {
                                        $existing_webhook_response = null;
                                    }
                                } catch ( \Exception $e ) {
                                    \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': live retrieve by ID failed, will try URL fallback: ' . $e->getMessage() );
                                    $existing_webhook_response = null;
                                }
                            }
                            $list_error = null;
                            if ( !$existing_webhook_response ) {
                                $existing_webhook_response = $this->find_webhook_endpoint_by_url( $stripe, $webhook_url, $list_error );
                            }
                            if ( null !== $list_error ) {
                                $errors['live_mode'][] = __( 'Split Pay couldn\'t read your webhook settings in Stripe with this key (a restricted key often can\'t), so the webhook was not checked. This does not affect splitting.', 'bsd-woo-stripe-connect-split-pay' );
                            } elseif ( $existing_webhook_response ) {
                                // 3.8.1: READ-ONLY — see the test-mode block above.
                                $successes['live_mode'][] = $existing_webhook_response;
                                $webhook_observations['live'] = array(
                                    'verdict'     => 'configured',
                                    'endpoint_id' => ( isset( $existing_webhook_response->id ) ? (string) $existing_webhook_response->id : '' ),
                                    'reason'      => 'matched',
                                );
                            } else {
                                $errors['live_mode'][] = __( 'No webhook endpoint found for this site. Please reconnect Stripe in the WooCommerce Stripe Payment Gateway settings to create a webhook endpoint, then check again.', 'bsd-woo-stripe-connect-split-pay' );
                                $webhook_observations['live'] = array(
                                    'verdict'     => 'missing',
                                    'endpoint_id' => '',
                                    'reason'      => 'no_match',
                                );
                            }
                        }
                    }
                }
            }
            // Rendering is provider-free. Persist the read-only explicit
            // Check results only if every source still matches the check.
            if ( !spp_platform_state_lock_acquire() ) {
                $send_ajax_data = array(
                    'success' => false,
                    'message' => spp_platform_state_busy_message(),
                    'data'    => array(),
                );
                wp_send_json( $send_ajax_data, 409 );
            }
            $sources_unchanged = true;
            try {
                foreach ( $checked_sources as $source_option => $checked_source ) {
                    $current_source = spp_fresh_option_snapshot( $source_option );
                    if ( (bool) $checked_source['exists'] !== (bool) $current_source[1] || $current_source[1] && $checked_source['value'] !== $current_source[0] ) {
                        $sources_unchanged = false;
                        break;
                    }
                }
                if ( $sources_unchanged ) {
                    $this->persist_webhook_health_observations( $webhook_observations );
                }
            } finally {
                spp_platform_state_lock_release();
            }
            if ( !$sources_unchanged ) {
                $send_ajax_data = array(
                    'success' => false,
                    'message' => __( 'Stripe settings changed while the webhook check was running. Nothing was saved; check again.', 'bsd-woo-stripe-connect-split-pay' ),
                    'data'    => array(),
                );
                wp_send_json( $send_ajax_data, 409 );
            }
            $send_ajax_data = array(
                'success' => true,
                'message' => '',
                'data'    => array(
                    'error_messages' => $errors,
                    'successes'      => $successes,
                ),
            );
            // wp_send_json() terminates — `die;` was unreachable.
            wp_send_json( $send_ajax_data );
        }

        /**
         * Persist secret-free webhook observations produced by an explicit check.
         *
         * Provider errors and missing keys stay neutral. Page rendering only reads
         * this snapshot, so a stale success is never presented as a current check.
         *
         * @param array<string,array<string,string>> $observations Mode-keyed results.
         */
        private function persist_webhook_health_observations( array $observations ) : void {
            foreach ( $observations as $mode => $observation ) {
                if ( !in_array( $mode, array('test', 'live'), true ) ) {
                    continue;
                }
                $option_key = 'spp_webhook_health_' . $mode;
                $verdict = ( isset( $observation['verdict'] ) ? (string) $observation['verdict'] : 'unknown' );
                $reason = ( isset( $observation['reason'] ) ? (string) $observation['reason'] : 'unverifiable' );
                $verdict = ( in_array( $verdict, array('configured', 'missing', 'unknown'), true ) ? $verdict : 'unknown' );
                $reason = ( in_array( $reason, array(
                    'matched',
                    'no_match',
                    'no_key',
                    'unverifiable'
                ), true ) ? $reason : 'unverifiable' );
                $endpoint_id = ( 'configured' === $verdict && isset( $observation['endpoint_id'] ) ? (string) $observation['endpoint_id'] : '' );
                $result = array(
                    'verdict'     => $verdict,
                    'endpoint_id' => $endpoint_id,
                    'checked_at'  => time(),
                    'reason'      => $reason,
                );
                update_option( $option_key, $result, false );
                set_transient( 'spp_webhook_health_ttl_' . $mode, 1, 12 * HOUR_IN_SECONDS );
            }
        }

        /**
         * A stored endpoint ID is evidence only when it still identifies this
         * site's enabled WooCommerce Stripe endpoint.
         *
         * @param mixed  $endpoint  Stripe webhook endpoint object.
         * @param string $target_url Expected site endpoint URL.
         */
        private function webhook_endpoint_matches_site( $endpoint, string $target_url ) : bool {
            return is_object( $endpoint ) && isset( $endpoint->url ) && (string) $endpoint->url === $target_url && (!isset( $endpoint->status ) || 'disabled' !== (string) $endpoint->status);
        }

        private function find_webhook_endpoint_by_url( $stripe, $target_url, &$list_error = null ) {
            // 3.8.1 (T-WEBHOOK): the optional by-ref $list_error lets a caller distinguish a
            // genuine "no matching endpoint" (returns null, $list_error stays null) from a
            // listing failure — restricted key, network error — (returns null, $list_error set).
            // The webhook-health re-validation needs that distinction to FAIL SOFT. The two
            // existing 2-arg callers (sync_webhooks test/live) pass no third argument and are
            // entirely unaffected.
            $list_error = null;
            try {
                $webhooks = $stripe->webhookEndpoints->all( array(
                    'limit' => 100,
                ) );
                if ( $webhooks && is_array( $webhooks->data ) ) {
                    foreach ( $webhooks->data as $endpoint ) {
                        if ( $this->webhook_endpoint_matches_site( $endpoint, (string) $target_url ) ) {
                            return $endpoint;
                        }
                    }
                }
            } catch ( \Throwable $e ) {
                $list_error = $e;
                \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': find_webhook_endpoint_by_url error: ' . $e->getMessage() );
            }
            return null;
        }

        /**
         * 3.8.1 (T-WEBHOOK) — opportunistic, fail-soft re-validation of whether a LIVE,
         * enabled Stripe webhook endpoint matching THIS site's WooCommerce Stripe endpoint
         * URL actually exists, for one mode. Replaces the permanently-"1" sps_webhook_update /
         * sps_test_webhook_update flags, which stayed green even after every endpoint had been
         * deleted in the Stripe dashboard (the false-green this fix kills).
         *
         * Verdicts:
         *   'configured' — an enabled endpoint matching site_url('/?wc-api=wc_stripe') exists.
         *   'missing'    — the key listed endpoints successfully but none matched, so a cached
         *                  "configured" flag is provably stale → surface the warning.
         *   'unknown'    — no key for this mode, or the check could not complete (restricted
         *                  key / network / SDK error). FAIL SOFT: never reported as "broken";
         *                  the last known-good verdict is preserved.
         *
         * Cadence: the durable verdict lives in an option; a 12h "re-check due" transient gates
         * the API call, so at most one webhookEndpoints->all() runs per mode per 12h on an SPP
         * settings page load (worst case ~2 calls/day across both modes). A platform-key change
         * drops the gate (flush_webhook_health_cache) so the next load re-checks immediately —
         * no cron (which has no precedent in this repo).
         *
         * @param string $mode  'test' | 'live'.
         * @param bool   $force Bypass the 12h gate (used right after a key change).
         * @return array{verdict:string,endpoint_id:string,checked_at:int,reason:string}
         */
        public function spp_webhook_health( string $mode, bool $force = false ) : array {
            $mode = ( $mode === 'test' ? 'test' : 'live' );
            $option_key = 'spp_webhook_health_' . $mode;
            $gate_key = 'spp_webhook_health_ttl_' . $mode;
            $stored = get_option( $option_key, array() );
            if ( !is_array( $stored ) || !isset( $stored['verdict'] ) ) {
                $stored = array(
                    'verdict'     => 'unknown',
                    'endpoint_id' => '',
                    'checked_at'  => 0,
                    'reason'      => 'never_checked',
                );
            }
            // Opportunistic gate: within 12h of the last check, return the stored verdict
            // without touching Stripe.
            if ( !$force && false !== get_transient( $gate_key ) ) {
                return $stored;
            }
            // Resolve THIS mode's platform secret key from the SAME options the webhook writer
            // (sync_webhooks) uses — the endpoint belongs to the WooCommerce Stripe account.
            $secret = ( $mode === 'test' ? (string) get_option( 'stripe_test_api_secret_key', '' ) : (string) get_option( 'stripe_api_secret_key', '' ) );
            if ( $secret === '' ) {
                $secret = ( $mode === 'test' ? (string) get_option( 'spp_wc_stripe_test_secret_key', '' ) : (string) get_option( 'spp_wc_stripe_live_secret_key', '' ) );
            }
            if ( $secret === '' ) {
                // No key → genuinely unknowable in this mode. Not "broken".
                $result = array(
                    'verdict'     => 'unknown',
                    'endpoint_id' => '',
                    'checked_at'  => time(),
                    'reason'      => 'no_key',
                );
                update_option( $option_key, $result, false );
                set_transient( $gate_key, 1, 12 * HOUR_IN_SECONDS );
                return $result;
            }
            // Trap 1: match on site_url('/?wc-api=wc_stripe'), NOT home_url(). The writer and
            // the existing matcher both use site_url(); a home_url() match would false-alarm
            // wherever WP Address != Site Address — the exact false alarm this must avoid.
            $target_url = site_url( '/?wc-api=wc_stripe' );
            $result = $stored;
            $result['checked_at'] = time();
            try {
                if ( !class_exists( '\\Stripe\\StripeClient' ) && file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                    require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
                }
                $stripe = new \Stripe\StripeClient($secret);
                $list_error = null;
                // Reuse the EXISTING matcher — same webhookEndpoints->all(['limit'=>100]) call,
                // same disabled-endpoint skip. The by-ref $list_error tells a real "no endpoint"
                // (→ missing) apart from a permission/API failure (→ keep previous verdict).
                $endpoint = $this->find_webhook_endpoint_by_url( $stripe, $target_url, $list_error );
                if ( null !== $list_error ) {
                    // Trap 2: restricted key / API error → FAIL SOFT. Keep the previous verdict;
                    // never downgrade a healthy endpoint to "broken".
                    $result['reason'] = 'unverifiable';
                    \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': webhook health (' . $mode . ') unverifiable — keeping previous verdict "' . $result['verdict'] . '": ' . $list_error->getMessage() );
                } elseif ( $endpoint && !empty( $endpoint->id ) ) {
                    $result = array(
                        'verdict'     => 'configured',
                        'endpoint_id' => (string) $endpoint->id,
                        'checked_at'  => time(),
                        'reason'      => 'matched',
                    );
                } else {
                    $result = array(
                        'verdict'     => 'missing',
                        'endpoint_id' => '',
                        'checked_at'  => time(),
                        'reason'      => 'no_match',
                    );
                }
            } catch ( \Throwable $e ) {
                // Any client-construction / SDK error → FAIL SOFT, same as above.
                $result['reason'] = 'unverifiable';
                \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': webhook health (' . $mode . ') check errored — keeping previous verdict "' . $result['verdict'] . '": ' . $e->getMessage() );
            }
            update_option( $option_key, $result, false );
            set_transient( $gate_key, 1, 12 * HOUR_IN_SECONDS );
            return $result;
        }

        /**
         * 3.8.1 (T-WEBHOOK) — best-effort "last Stripe event received" timestamp for a mode,
         * so a silently-dead webhook reads as a STALE date rather than an absence. Primary
         * source is the WooCommerce Stripe gateway's own webhook-monitoring option for the very
         * endpoint we validate; falls back to Split Pay's own last-event stamp
         * (stamp_last_stripe_event) in case the gateway option name shifts between versions.
         *
         * @param string $mode 'test' | 'live'.
         * @return int Unix timestamp, or 0 if nothing has been recorded yet.
         */
        public function spp_last_webhook_event_ts( string $mode ) : int {
            $mode = ( $mode === 'test' ? 'test' : 'live' );
            // 3.8.1 fix: the gateway option is written by WC_Stripe_Webhook_State as
            // wc_stripe_wh_last_success_at / wc_stripe_wh_test_last_success_at — the
            // previously-read names (wc_stripe_last_webhook_success_at) have never
            // existed in ANY WooCommerce Stripe release, so this signal was dead on
            // every store. Straight rename, no read-both: dead names stay dead.
            $cands = ( $mode === 'test' ? array('wc_stripe_wh_test_last_success_at', 'spp_last_stripe_event_at_test') : array('wc_stripe_wh_last_success_at', 'spp_last_stripe_event_at_live') );
            $ts = 0;
            foreach ( $cands as $opt ) {
                $v = (int) get_option( $opt, 0 );
                if ( $v > $ts ) {
                    $ts = $v;
                }
            }
            return $ts;
        }

        /**
         * 3.8.1 (T-WEBHOOK) — record when Split Pay last acted on a real Stripe event, as a
         * fallback "last event received" signal for the Status tab (see spp_last_webhook_event_ts).
         * Hooked on spp_transfer_succeeded (fires on the Stripe-driven payment-complete path).
         * Debounced to at most one write per 5 minutes to avoid per-transfer option churn.
         *
         * @return void
         */
        public function stamp_last_stripe_event() {
            $mode = $this->active_stripe_mode();
            $mode = ( $mode === 'test' ? 'test' : 'live' );
            $opt = 'spp_last_stripe_event_at_' . $mode;
            $now = time();
            $prev = (int) get_option( $opt, 0 );
            if ( $now - $prev >= 300 ) {
                update_option( $opt, $now, false );
            }
        }

        /**
         * Invalidate the durable webhook observation and TTL for the changed key's
         * mode. A direct call without an option hook invalidates both modes.
         *
         * @return void
         */
        public function flush_webhook_health_cache() {
            if ( function_exists( __NAMESPACE__ . '\\spp_key_save_guard_active' ) && spp_key_save_guard_active() ) {
                return;
            }
            $hook = ( function_exists( 'current_filter' ) ? (string) current_filter() : '' );
            $mode = ( '' === $hook ? '' : (( false !== strpos( $hook, 'test' ) ? 'test' : 'live' )) );
            spp_flush_webhook_health_cache( $mode );
        }

        public function sync_gateway_webhooks() {
            check_ajax_referer( 'spp_sync_webhook', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => 'Insufficient permissions.',
                ], 403 );
            }
            $gateway_id = sanitize_text_field( wp_unslash( $_POST['gateway_id'] ?? '' ) );
            if ( empty( $gateway_id ) ) {
                wp_send_json_error( [
                    'message' => 'No gateway specified.',
                ] );
            }
            $registry = \SplitPay\Core\IntegrationRegistry::getInstance();
            $gateway = null;
            foreach ( $registry->getActiveGateways() as $gw ) {
                if ( $gw->getId() === $gateway_id ) {
                    $gateway = $gw;
                    break;
                }
            }
            if ( !$gateway ) {
                wp_send_json_error( [
                    'message' => 'Gateway not found or not active.',
                ] );
            }
            require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
            $key_map = [
                'wc_stripe'                 => ['spp_wc_stripe_test_secret_key', 'spp_wc_stripe_live_secret_key'],
                'wc_stripe_payment_plugins' => ['spp_pp_stripe_test_secret_key', 'spp_pp_stripe_live_secret_key'],
                'fluentcart_stripe'         => ['spp_fc_stripe_test_secret_key', 'spp_fc_stripe_live_secret_key'],
            ];
            if ( $gateway_id === 'wc_stripe' ) {
                $test_key = get_option( 'spp_wc_stripe_test_secret_key', '' );
                if ( empty( $test_key ) ) {
                    $test_key = get_option( 'stripe_test_api_secret_key', '' );
                }
                $live_key = get_option( 'spp_wc_stripe_live_secret_key', '' );
                if ( empty( $live_key ) ) {
                    $live_key = get_option( 'stripe_api_secret_key', '' );
                }
            } elseif ( isset( $key_map[$gateway_id] ) ) {
                $test_key = get_option( $key_map[$gateway_id][0], '' );
                $live_key = get_option( $key_map[$gateway_id][1], '' );
            } else {
                $test_key = '';
                $live_key = '';
            }
            $keys_to_try = [];
            if ( !empty( $test_key ) ) {
                $keys_to_try['Test'] = $test_key;
            }
            if ( !empty( $live_key ) ) {
                $keys_to_try['Live'] = $live_key;
            }
            if ( empty( $keys_to_try ) ) {
                wp_send_json_error( [
                    'message' => 'No gateway-specific secret keys configured. Save the key you want this read-only Woo webhook check to use.',
                ] );
            }
            $results = [];
            foreach ( $keys_to_try as $mode_label => $key ) {
                $results[$mode_label] = $this->verify_webhooks_for_key( $key );
            }
            $parts = [];
            foreach ( $results as $mode_label => $r ) {
                if ( $r['error'] ) {
                    $parts[] = $mode_label . ': ' . $r['error'];
                } elseif ( $r['found'] > 0 ) {
                    $parts[] = $mode_label . ': found ' . $r['found'] . ' matching WooCommerce Stripe webhook endpoint(s)';
                } else {
                    $parts[] = $mode_label . ': no matching WooCommerce Stripe webhook endpoint found on this key';
                }
            }
            wp_send_json_success( [
                'message' => implode( ' — ', $parts ),
            ] );
        }

        /**
         * 3.8.1: READ-ONLY replacement for the old sync_webhooks_for_key(). The old
         * code appended transfer.created/reversed/updated to EVERY webhook endpoint
         * the key could list (no URL filter — including other sites' and other
         * integrations' endpoints on a shared Stripe account). Nothing in SPP
         * consumes those events, transfers are order-driven, and on WooCommerce
         * Stripe the write flagged the endpoint as modified so the gateway
         * recreated it (rotating the signing secret) on its next plugin update.
         * Now: list and count only enabled endpoints whose URL exactly matches this
         * site's WooCommerce Stripe endpoint — zero writes of any kind.
         */
        private function verify_webhooks_for_key( string $secretKey ) : array {
            try {
                $stripe = new \Stripe\StripeClient($secretKey);
                $webhooks = $stripe->webhookEndpoints->all( [
                    'limit' => 20,
                ] );
                $target_url = site_url( '/?wc-api=wc_stripe' );
                $found = 0;
                foreach ( $webhooks->data as $endpoint ) {
                    if ( $this->webhook_endpoint_matches_site( $endpoint, $target_url ) ) {
                        $found++;
                    }
                }
                return [
                    'found' => $found,
                    'error' => null,
                ];
            } catch ( \Stripe\Exception\PermissionException $e ) {
                return [
                    'found' => 0,
                    'error' => 'Restricted key — cannot read webhooks',
                ];
            } catch ( \Throwable $e ) {
                return [
                    'found' => 0,
                    'error' => $e->getMessage(),
                ];
            }
        }

        public function sync_gateway_accounts() {
            check_ajax_referer( 'spp_sync_accounts', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => 'Insufficient permissions.',
                ], 403 );
            }
            $gateway_id = sanitize_text_field( wp_unslash( $_POST['gateway_id'] ?? '' ) );
            if ( empty( $gateway_id ) ) {
                wp_send_json_error( [
                    'message' => 'No gateway specified.',
                ] );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json_error( array(
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            $registry = \SplitPay\Core\IntegrationRegistry::getInstance();
            $gateway = null;
            foreach ( $registry->getActiveGateways() as $gw ) {
                if ( $gw->getId() === $gateway_id ) {
                    $gateway = $gw;
                    break;
                }
            }
            if ( !$gateway ) {
                spp_platform_state_lock_release();
                wp_send_json_error( [
                    'message' => 'Gateway not found or not active.',
                ] );
                return;
            }
            /*
             * 3.8.1 — sync EVERY mode this gateway has a platform key for, not just the
             * mode the gateway happens to be toggled to.
             *
             * Stripe's accounts->all() is mode-scoped: a test key only ever lists
             * test-mode accounts and a live key only live. Listing a single
             * current-mode key therefore structurally cannot see the other mode's
             * vendors — a live store whose vendors onboarded in test got a bare
             * "Synced 0" and no hint that they existed. Reading both of the gateway's
             * key slots fixes that in one click.
             *
             * The cache identity is (account id, mode): Stripe may return distinct ids
             * or the same acct_ id in both batches, and both memberships remain valid.
             * Gateways that don't expose a per-mode key (or only have one slot filled)
             * degrade to exactly the previous single-mode behaviour.
             */
            $raw_keys = [];
            if ( method_exists( $gateway, 'getTransferSecretKeyForMode' ) ) {
                foreach ( ['test', 'live'] as $spp_mode ) {
                    $spp_key = (string) $gateway->getTransferSecretKeyForMode( $spp_mode );
                    // Dedupe by key: an adapter may resolve the same key for both modes,
                    // and listing it twice would double-count the same accounts.
                    if ( '' !== $spp_key && !in_array( $spp_key, $raw_keys, true ) ) {
                        $raw_keys[] = $spp_key;
                    }
                }
            }
            if ( empty( $raw_keys ) ) {
                $spp_single = ( method_exists( $gateway, 'getTransferSecretKey' ) ? (string) $gateway->getTransferSecretKey() : '' );
                if ( '' !== $spp_single ) {
                    $raw_keys[] = $spp_single;
                }
            }
            // Classify by the credential's own prefix, never the adapter slot or the
            // store's active-mode setting. Unknown formats are not safe to stamp.
            if ( !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                spp_platform_state_lock_release();
                wp_send_json_error( array(
                    'message' => 'Stripe key mode verification is unavailable. Reload Split Pay and try again.',
                ) );
                return;
            }
            $keys = array(
                'test' => array(),
                'live' => array(),
            );
            foreach ( $raw_keys as $spp_key ) {
                $spp_actual_mode = \SplitPay\Core\PlatformDetector::secretKeyMode( $spp_key );
                if ( $spp_actual_mode !== '' ) {
                    $keys[$spp_actual_mode][] = $spp_key;
                }
            }
            $keys['test'] = array_values( array_unique( $keys['test'] ) );
            $keys['live'] = array_values( array_unique( $keys['live'] ) );
            if ( empty( $keys['test'] ) && empty( $keys['live'] ) ) {
                spp_platform_state_lock_release();
                wp_send_json_error( [
                    'message' => 'Platform secret key not configured. Enter your Stripe secret key in the gateway settings on the Integrations tab.',
                ] );
                return;
            }
            require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
            $accounts = new \SplitPay\Core\ConnectedAccounts();
            $synced = array();
            $errors = array();
            $successful_modes = array();
            $authoritative_ids = array();
            foreach ( array('test', 'live') as $sync_mode ) {
                if ( empty( $keys[$sync_mode] ) ) {
                    continue;
                }
                // 3.7.5: every account returned by accounts->all() belongs to the
                // mode of the key that made the call, so the key PREFIX is the source
                // of truth for this batch — not the slot it was read from (this also
                // self-heals a live key pasted into the test slot). Stamp it on both
                // insert and update, so re-syncing repairs any stale/blank mode.
                $mode_key = $sync_mode;
                $catalog = $this->spp_list_complete_account_catalog( $sync_mode, $keys[$sync_mode] );
                if ( empty( $catalog['complete'] ) ) {
                    $errors[] = $mode_key . ': ' . (( $catalog['error'] !== '' ? $catalog['error'] : 'connected-account catalog could not be checked' ));
                    continue;
                }
                $listed_ids = array();
                $synced_ids = array();
                $mode_write_ok = true;
                foreach ( $catalog['data'] as $acct ) {
                    try {
                        $account_id = ( isset( $acct->id ) ? trim( (string) $acct->id ) : '' );
                        if ( $account_id === '' ) {
                            continue;
                        }
                        if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $acct ) ) {
                            if ( !$accounts->deleteAccountMembership( $account_id, $sync_mode ) ) {
                                $errors[] = $mode_key . ': rejected-account cache cleanup failed';
                                $mode_write_ok = false;
                            }
                            continue;
                        }
                        // Provider membership remains authoritative even if refreshing
                        // this row's local metadata fails later in the pass.
                        $listed_ids[$account_id] = true;
                        $written = $accounts->upsertAccountMembership(
                            $account_id,
                            $sync_mode,
                            \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $acct ),
                            (string) ($acct->email ?? '')
                        );
                        if ( $written ) {
                            $synced_ids[$account_id] = true;
                        } else {
                            $errors[] = $mode_key . ': connected-account cache write failed';
                            $mode_write_ok = false;
                        }
                    } catch ( \Throwable $e ) {
                        $errors[] = $mode_key . ': ' . $e->getMessage();
                        $mode_write_ok = false;
                    }
                }
                $synced[$mode_key] = count( $synced_ids );
                if ( $mode_write_ok ) {
                    if ( $this->account_mode_column_exists() && !$accounts->pruneModeToAccountIds( $sync_mode, array_keys( $listed_ids ) ) ) {
                        $errors[] = $mode_key . ': stale connected-account cache cleanup failed';
                        continue;
                    }
                    $successful_modes[$mode_key] = true;
                    if ( $this->account_mode_column_exists() ) {
                        $authoritative_ids[$mode_key] = array_keys( $listed_ids );
                    }
                }
            }
            // Blank/unknown rows predate mode-aware storage. They are safe to remove
            // only after BOTH catalogs are complete and writable; otherwise one may be
            // the only remaining evidence for the unlisted mode.
            if ( isset( $authoritative_ids['test'], $authoritative_ids['live'] ) && !$accounts->pruneUnverifiedMemberships() ) {
                $errors[] = 'legacy unverified connected-account cache cleanup failed';
            }
            // Every attempted mode errored or failed to persist → this is a failure,
            // not a successful zero-account synchronization.
            if ( empty( $successful_modes ) && !empty( $errors ) ) {
                spp_platform_state_lock_release();
                wp_send_json_error( [
                    'message' => 'Account synchronization failed: ' . implode( ' | ', $errors ),
                ] );
                return;
            }
            // Report per mode actually attempted, so "0" is never ambiguous: the
            // merchant can see the other mode was checked too.
            $parts = [];
            foreach ( $synced as $spp_mode_label => $spp_count ) {
                $parts[] = sprintf( '%d %s', $spp_count, $spp_mode_label );
            }
            $message = sprintf( 'Synced %s connected account(s).', implode( ' and ', $parts ) );
            if ( !empty( $errors ) ) {
                $message .= ' Some modes could not be checked — ' . implode( ' | ', $errors );
            }
            spp_platform_state_lock_release();
            wp_send_json_success( [
                'message' => $message,
            ] );
            return;
        }

        /**
         * 3.8.0 — sync connected accounts for EVERY mode whose platform key exists,
         * tagging each account by the mode of the key that listed it (listAccounts is
         * mode-scoped, so that is authoritative). Powers the per-vendor dual-mode UI:
         * both test and live vendors are pulled in regardless of the site's charge
         * mode. listAccounts() goes through StripeService (SDK-collision-safe).
         */
        public function sync_all_modes() {
            check_ajax_referer( 'spp_sync_all_modes', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => 'Insufficient permissions.',
                ], 403 );
            }
            $result = $this->do_sync_all_modes();
            if ( isset( $result['error'] ) ) {
                wp_send_json_error( [
                    'message' => $result['error'],
                ] );
            }
            wp_send_json_success( $result );
        }

        /**
         * 3.8.1 — the account-sync body, extracted from sync_all_modes() so both the
         * AJAX handler above AND the "Reset / reconnect" danger-zone control run the
         * identical sync without re-checking the AJAX nonce or emitting JSON. Returns
         * the same payload sync_all_modes() sent before (message/synced/platform), or
         * array( 'error' => <msg> ) when no platform key is configured.
         *
         * @return array
         */
        private function do_sync_all_modes() : array {
            if ( !spp_platform_state_lock_acquire() ) {
                return array(
                    'error' => spp_platform_state_busy_message(),
                );
            }
            try {
                return $this->do_sync_all_modes_locked();
            } finally {
                spp_platform_state_lock_release();
            }
        }

        /**
         * Synchronize all configured modes while owning the platform-state lock.
         *
         * @since 3.8.2
         * @return array
         */
        private function do_sync_all_modes_locked() : array {
            if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) && file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
            }
            // 3.8.1 (M2): resolve each mode's platform key through PlatformDetector so a
            // Refresh reads the SAME ordered sources the connect link itself uses
            // (canonical SPP → legacy SPP → WC-Stripe → Payment-Plugins → FluentCart).
            // The old inline resolution here was NARROWER — it ignored the
            // Payment-Plugins / FluentCart test-key slots — so an account genuinely
            // connected in test never materialized on Refresh.
            $keys = array();
            $candidates_by_mode = array(
                'test' => array(),
                'live' => array(),
            );
            if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                $by_actual_mode = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
                foreach ( array('test', 'live') as $m ) {
                    $candidates_by_mode[$m] = $by_actual_mode[$m];
                    $k = ( !empty( $by_actual_mode[$m][0]['key'] ) ? (string) $by_actual_mode[$m][0]['key'] : '' );
                    if ( $k !== '' ) {
                        $keys[$m] = $k;
                    }
                }
            } else {
                // Core should always be loaded here. If it is not, preserve the
                // historical option fallback but still classify each credential by its
                // own prefix; a slot label alone is never evidence of Stripe mode.
                $wc = get_option( 'woocommerce_stripe_settings' );
                $wc = ( is_array( $wc ) ? $wc : array() );
                $fallback = array(
                    'test' => array(get_option( 'spp_wc_stripe_test_secret_key', '' ), get_option( 'stripe_test_api_secret_key', '' ), $wc['test_secret_key'] ?? ''),
                    'live' => array(get_option( 'spp_wc_stripe_live_secret_key', '' ), get_option( 'stripe_api_secret_key', '' ), $wc['secret_key'] ?? ''),
                );
                $matched = array(
                    'test' => array(),
                    'live' => array(),
                );
                $misplaced = array(
                    'test' => array(),
                    'live' => array(),
                );
                foreach ( $fallback as $slot_mode => $slot_keys ) {
                    foreach ( $slot_keys as $slot_key ) {
                        $slot_key = ( is_scalar( $slot_key ) ? trim( (string) $slot_key ) : '' );
                        $actual = '';
                        if ( strpos( $slot_key, 'sk_test_' ) === 0 || strpos( $slot_key, 'rk_test_' ) === 0 ) {
                            $actual = 'test';
                        } elseif ( strpos( $slot_key, 'sk_live_' ) === 0 || strpos( $slot_key, 'rk_live_' ) === 0 ) {
                            $actual = 'live';
                        }
                        if ( $actual === '' ) {
                            continue;
                        }
                        if ( $actual === $slot_mode ) {
                            $matched[$actual][] = $slot_key;
                        } else {
                            $misplaced[$actual][] = $slot_key;
                        }
                    }
                }
                foreach ( array('test', 'live') as $actual ) {
                    $candidates = array_values( array_unique( array_merge( $matched[$actual], $misplaced[$actual] ) ) );
                    if ( !empty( $candidates ) ) {
                        $candidates_by_mode[$actual] = $candidates;
                        $keys[$actual] = $candidates[0];
                    }
                }
            }
            if ( empty( $keys ) ) {
                return array(
                    'error' => __( 'No Stripe platform key configured yet — add your secret key first.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            // Preserve 3.8.3 key precedence by default: the first complete catalog wins,
            // and lower candidates are only an additive fallback after that candidate
            // definitively fails. Bind every configured key to one platform only after
            // this exact mode completed the explicit platform-replacement flow.
            foreach ( array_keys( $keys ) as $mode ) {
                if ( !$this->spp_strict_catalog_mode_enabled( $mode ) ) {
                    continue;
                }
                $selection = $this->spp_platform_bound_catalog_candidates( $mode, $candidates_by_mode[$mode] );
                if ( empty( $selection['ok'] ) ) {
                    return array(
                        'error' => (string) $selection['error'],
                    );
                }
                $candidates_by_mode[$mode] = $selection['candidates'];
            }
            $accounts = new \SplitPay\Core\ConnectedAccounts();
            $synced = array(
                'test' => 0,
                'live' => 0,
            );
            // 3.8.0 — the Connect Status tab reads these. Capture each account's transfers
            // capability (the Account objects we list already carry it — zero extra calls) and
            // classify each mode's PLATFORM status so the tab can render the right docs box.
            $caps = get_option( 'spp_account_caps', array() );
            if ( !is_array( $caps ) ) {
                $caps = array();
            }
            $platform = array(
                'test' => ( isset( $keys['test'] ) ? 'pending' : 'no_key' ),
                'live' => ( isset( $keys['live'] ) ? 'pending' : 'no_key' ),
            );
            // 3.8.1 (M4): remember the COMPLETE per-mode listed id-set so phantom /
            // deleted rows can be pruned after the upsert. Only a mode we listed
            // successfully AND completely (no pagination truncation) is eligible.
            $prune = array();
            foreach ( array_keys( $keys ) as $mode ) {
                $catalog = $this->spp_list_complete_account_catalog( $mode, $candidates_by_mode[$mode] );
                if ( empty( $catalog['complete'] ) ) {
                    // A key that can't enumerate connected accounts: OAuth/connected-scoped
                    // (Connect not set up with THIS key) vs a generic error. Both mean the
                    // tab should surface setup docs; keep them distinct for the message.
                    $platform[$mode] = ( !empty( $catalog['saw_oauth_failure'] ) ? 'oauth_scoped' : 'error' );
                    continue;
                }
                $platform[$mode] = 'ok';
                $listed_ids = array();
                $mode_written_ids = array();
                $mode_write_ok = true;
                if ( !empty( $catalog['data'] ) ) {
                    foreach ( $catalog['data'] as $acct ) {
                        $aid = ( isset( $acct->id ) ? trim( (string) $acct->id ) : '' );
                        if ( $aid === '' ) {
                            continue;
                        }
                        if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $acct ) ) {
                            if ( !$accounts->deleteAccountMembership( $aid, $mode ) ) {
                                $platform[$mode] = 'error';
                                $mode_write_ok = false;
                            }
                            continue;
                        }
                        $name = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $acct );
                        $email = ( !empty( $acct->email ) ? $acct->email : '' );
                        // Provider membership is authoritative for pruning even if this
                        // request cannot persist/refresh its local cache row.
                        $listed_ids[$aid] = true;
                        $written = $accounts->upsertAccountMembership(
                            $aid,
                            $mode,
                            $name,
                            (string) $email
                        );
                        if ( !$written ) {
                            $platform[$mode] = 'error';
                            $mode_write_ok = false;
                            continue;
                        }
                        $mode_written_ids[$aid] = true;
                        // Capabilities are independent per mode. Seeing an account in one
                        // listing does not prove it is absent from the other listing.
                        if ( !isset( $caps[$aid] ) || !is_array( $caps[$aid] ) ) {
                            $caps[$aid] = array(
                                'test' => 'unverified',
                                'live' => 'unverified',
                            );
                        }
                        $capability = $this->spp_transfers_capability_of( $acct );
                        $caps[$aid][$mode] = ( $capability === 'active' ? 'active' : (( $capability === 'inactive' ? 'present-inactive' : 'unverified' )) );
                    }
                }
                $synced[$mode] = count( $mode_written_ids );
                // The helper returns only a complete listing. Failed/truncated candidates
                // never reach this branch, so authoritative pruning is safe.
                if ( $mode_write_ok ) {
                    $prune[$mode] = array_keys( $listed_ids );
                    foreach ( $caps as $aid => $state ) {
                        if ( !isset( $listed_ids[(string) $aid] ) ) {
                            if ( !is_array( $caps[$aid] ) ) {
                                $caps[$aid] = array(
                                    'test' => 'unverified',
                                    'live' => 'unverified',
                                );
                            }
                            $caps[$aid][$mode] = 'absent';
                        }
                    }
                }
            }
            // 3.8.1 (M4): drop stored rows for any mode we listed completely that Stripe
            // no longer returns (deleted / rejected / phantom). The upsert-only refresh
            // left these orphaned forever. Modes that errored, are OAuth-scoped, or have
            // no key are never in $prune, so they are never touched. Requires the mode
            // column (rows are pruned strictly by their own mode tag), and every delete
            // is guarded so a prune failure can never break the sync.
            if ( !empty( $prune ) && $this->account_mode_column_exists() ) {
                foreach ( $prune as $mode => $keep_ids ) {
                    try {
                        if ( !$accounts->pruneModeToAccountIds( $mode, $keep_ids ) ) {
                            $platform[$mode] = 'error';
                        }
                    } catch ( \Throwable $e ) {
                        $platform[$mode] = 'error';
                    }
                }
            }
            if ( isset( $prune['test'], $prune['live'] ) && !$accounts->pruneUnverifiedMemberships() ) {
                $platform['test'] = 'error';
                $platform['live'] = 'error';
            }
            update_option( 'spp_account_caps', $caps, false );
            update_option( 'spp_connect_platform', $platform, false );
            $successful_modes = array_filter( array_keys( $keys ), static function ( $mode ) use($platform) {
                return isset( $platform[$mode] ) && $platform[$mode] === 'ok';
            } );
            if ( empty( $successful_modes ) ) {
                return array(
                    'error'    => __( 'Connected accounts could not be synchronized. Check the configured platform key and try again.', 'bsd-woo-stripe-connect-split-pay' ),
                    'synced'   => $synced,
                    'platform' => $platform,
                );
            }
            return array(
                'message'  => sprintf( 
                    /* translators: 1: live account count, 2: test account count. */
                    __( 'Synced %1$d live and %2$d test connected account(s).', 'bsd-woo-stripe-connect-split-pay' ),
                    $synced['live'],
                    $synced['test']
                 ),
                'synced'   => $synced,
                'platform' => $platform,
            );
        }

        /**
         * Select only catalog credentials that are proven to belong to one platform.
         *
         * One distinct credential preserves the historical catalog/fallback behavior.
         * With several credentials, each usable platform key is probed read-only and
         * its self account id becomes the binding. A complete catalog may be trusted
         * for mutation/pruning only when all usable credentials share that identity.
         *
         * @since 3.8.4
         * @param string $mode       Expected actual key-prefix mode.
         * @param array  $candidates PlatformDetector candidate rows (or raw keys).
         * @return array{ok:bool,candidates:array,error:string}
         */
        protected function spp_platform_bound_catalog_candidates( string $mode, array $candidates, bool $require_probe = false ) : array {
            if ( !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                $selection = array(
                    'ok'         => false,
                    'candidates' => array(),
                    'reason'     => 'verification_ambiguous',
                );
            } else {
                $selection = \SplitPay\Core\PlatformDetector::bindCandidateKeysToOnePlatform(
                    $mode,
                    $candidates,
                    function ( string $key ) : array {
                        return $this->spp_probe_catalog_platform_identity( $key );
                    },
                    $require_probe
                );
            }
            if ( !empty( $selection['ok'] ) ) {
                return array(
                    'ok'         => true,
                    'candidates' => (array) $selection['candidates'],
                    'error'      => '',
                );
            }
            $conflict = (string) ($selection['reason'] ?? '') === 'platform_conflict';
            return array(
                'ok'         => false,
                'candidates' => array(),
                'error'      => ( $conflict ? sprintf( 
                    /* translators: %s: Stripe mode, either Test or Live. */
                    __( 'Configured Stripe keys for %s mode point to different platform accounts. Make the keys consistent, then refresh connected accounts again. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                    ucfirst( $mode )
                 ) : sprintf( 
                    /* translators: %s: Stripe mode, either Test or Live. */
                    __( 'Configured Stripe keys for %s mode could not be verified as one platform account. Check or remove stale keys, then refresh connected accounts again. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                    ucfirst( $mode )
                 ) ),
            );
        }

        /**
         * Read-only platform probe for catalog-candidate binding.
         *
         * Kept as a narrow factory method so the multi-credential safety contract is
         * deterministic in the offline regression suite.
         *
         * @since 3.8.4
         * @return array<string,mixed>
         */
        protected function spp_probe_catalog_platform_identity( string $key ) : array {
            return \SplitPay\Core\PlatformDetector::probe( $key );
        }

        /** Whether this exact Stripe mode has adopted strict replacement semantics. */
        protected function spp_strict_catalog_mode_enabled( string $mode ) : bool {
            if ( !class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
                return false;
            }
            return ( new \SplitPay\Core\ConnectedAccounts() )->strictRecipientCatalogRequired( $mode );
        }

        /**
         * Verify every configured mode before a destructive reset clears the cache.
         *
         * Normal Sync performs the same check inside do_sync_all_modes_locked(). Reset
         * must do it earlier because it truncates the table before invoking that sync.
         *
         * @since 3.8.4
         * @return array{ok:bool,error:string}
         */
        protected function spp_preflight_catalog_platform_bindings() : array {
            if ( !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                return array(
                    'ok'    => false,
                    'error' => __( 'Stripe platform verification is unavailable. Reload Split Pay and try again. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            $candidates_by_mode = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
            $has_candidates = false;
            foreach ( array('test', 'live') as $mode ) {
                $candidates = ( isset( $candidates_by_mode[$mode] ) && is_array( $candidates_by_mode[$mode] ) ? $candidates_by_mode[$mode] : array() );
                if ( empty( $candidates ) ) {
                    continue;
                }
                $has_candidates = true;
                if ( $this->spp_strict_catalog_mode_enabled( $mode ) ) {
                    $selection = $this->spp_platform_bound_catalog_candidates( $mode, $candidates, true );
                    if ( empty( $selection['ok'] ) ) {
                        return array(
                            'ok'    => false,
                            'error' => (string) $selection['error'],
                        );
                    }
                    $candidates = $selection['candidates'];
                }
                // Reset is destructive, so before TRUNCATE require one candidate to
                // enumerate the complete catalog. In legacy mode candidates remain in
                // their historical order and a lower key is tried only after failure.
                $catalog = $this->spp_list_complete_account_catalog( $mode, $candidates );
                if ( empty( $catalog['complete'] ) ) {
                    return array(
                        'ok'    => false,
                        'error' => sprintf( 
                            /* translators: %s: Stripe mode, either Test or Live. */
                            __( 'Connected accounts for %s mode could not be read completely. Check the configured platform key, then try again. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                            ucfirst( $mode )
                         ),
                    );
                }
            }
            return ( $has_candidates ? array(
                'ok'    => true,
                'error' => '',
            ) : array(
                'ok'    => false,
                'error' => __( 'No Stripe platform key configured yet — add your secret key first. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
            ) );
        }

        /**
         * 3.8.1 (M3/M4) — first-class "Reset / reconnect Split Pay accounts" control
         * (Global Transfer Settings danger zone). Clears the connected-accounts cache
         * exactly like save_gateway_key does after a key change — TRUNCATE bsd_strp_accnt
         * + drop the fetch-state flags/notice — then immediately re-runs the mode-aware
         * sync so the dropdowns repopulate from Stripe. It deliberately does NOT touch the
         * saved platform secret keys (unlike save_gateway_key, which scrubs the legacy key
         * it just replaced): a reset reconnects from the SAME Stripe configuration, so the
         * keys must survive. This is the safe alternative to uninstall/reinstall, which
         * would also delete the merchant's saved Stripe keys.
         */
        public function spp_reset_accounts() {
            check_ajax_referer( 'spp_reset_accounts', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => __( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ),
                ] );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json_error( array(
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            try {
                $preflight = $this->spp_preflight_catalog_platform_bindings();
                if ( empty( $preflight['ok'] ) ) {
                    spp_platform_state_lock_release();
                    wp_send_json_error( array(
                        'message' => (string) $preflight['error'],
                    ) );
                    return;
                }
                // Mirror save_gateway_key's TRUNCATE + resync-flag reset (no legacy-key
                // scrub — the reset keeps the platform keys so accounts can reconnect).
                delete_option( 'is_all_sca_fetched' );
                delete_option( 'last_fetched_account' );
                delete_transient( 'spp_ifae_notice' );
                global $wpdb;
                // Table name is a hardcoded plugin constant ($wpdb->prefix . SPP_STRP_ACCNT_TABLE); no user input. TRUNCATE has no bindable parameters, so prepare() does not apply.
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant identifier only, no bindable params.
                $wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . SPP_STRP_ACCNT_TABLE );
                // Re-run the mode-aware sync so the account dropdowns repopulate at once.
                $result = $this->do_sync_all_modes();
            } catch ( \Throwable $e ) {
                spp_platform_state_lock_release();
                wp_send_json_error( [
                    'message' => 'Reset failed: ' . $e->getMessage(),
                ] );
                return;
            }
            if ( isset( $result['error'] ) ) {
                // Accounts were cleared, but there is no platform key to re-sync from —
                // still a successful reset from the merchant's point of view.
                spp_platform_state_lock_release();
                wp_send_json_success( [
                    'message' => __( 'Connected accounts cleared.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $result['error'],
                ] );
                return;
            }
            spp_platform_state_lock_release();
            wp_send_json_success( array_merge( array(
                'message' => __( 'Split Pay accounts were reset and re-synced from Stripe.', 'bsd-woo-stripe-connect-split-pay' ),
            ), $result ) );
            return;
        }

        /**
         * Reject only a newly introduced recipient whose cached active-mode state is
         * definitive. Existing invalid selections remain saveable, while missing or
         * unverified capability data preserves the historic runtime eligibility.
         */
        private function spp_is_new_inactive_recipient( string $account_id, string $existing_id, string $mode ) : bool {
            return class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) && \SplitPay\Core\ReadinessEvaluator::isNewInactiveRecipient( $account_id, $existing_id, $mode );
        }

        /**
         * Reject only a newly introduced account whose exact catalog membership is in
         * the opposite Stripe mode and has no unambiguous explicit pair. Already-saved
         * rows and legacy/unknown ids retain their historical behavior.
         */
        private function spp_is_new_unpaired_recipient( string $account_id, string $existing_id, string $mode ) : bool {
            return class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) && ( new \SplitPay\Core\ConnectedAccounts() )->isNewUnpairedModeSelection( $account_id, $existing_id, $mode );
        }

        /**
         * Enumerate one mode's complete connected-account catalog from the first
         * usable candidate in source precedence order.
         *
         * A site may retain several credentials for the same Stripe mode (canonical
         * Split Pay, legacy, WooCommerce Stripe, and other gateway slots). They are
         * alternative routes to the one platform catalog, not catalogs that must all
         * succeed. Buffer a candidate's pages before returning it so a later-page
         * error cannot mix a partial catalog into local writes; then try the next
         * candidate. Once one candidate completes, lower-priority credentials are
         * not called. This prevents an OAuth/connected-scoped WooCommerce key from
         * forcing endless repair retries when the canonical platform key works.
         *
         * @since 3.8.4
         * @param string $mode       Expected actual key-prefix mode.
         * @param array  $candidates PlatformDetector candidate rows (or raw keys).
         * @return array{complete:bool,key:string,data:array,error:string,saw_oauth_failure:bool}
         */
        protected function spp_list_complete_account_catalog( string $mode, array $candidates ) : array {
            $result = array(
                'complete'          => false,
                'key'               => '',
                'data'              => array(),
                'error'             => '',
                'saw_oauth_failure' => false,
            );
            if ( !in_array( $mode, array('test', 'live'), true ) || !class_exists( '\\SplitPay\\Core\\StripeService' ) ) {
                return $result;
            }
            foreach ( $candidates as $candidate ) {
                $key = ( is_array( $candidate ) ? (string) ($candidate['key'] ?? '') : (( is_scalar( $candidate ) ? (string) $candidate : '' )) );
                $key = trim( $key );
                $actual_mode = '';
                if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                    $actual_mode = \SplitPay\Core\PlatformDetector::secretKeyMode( $key );
                } elseif ( strpos( $key, 'sk_test_' ) === 0 || strpos( $key, 'rk_test_' ) === 0 ) {
                    $actual_mode = 'test';
                } elseif ( strpos( $key, 'sk_live_' ) === 0 || strpos( $key, 'rk_live_' ) === 0 ) {
                    $actual_mode = 'live';
                }
                if ( $key === '' || $actual_mode !== $mode ) {
                    continue;
                }
                $params = array(
                    'limit' => 100,
                );
                $data = array();
                $seen_cursor = array();
                $guard = 0;
                try {
                    $service = $this->spp_account_catalog_service( $key );
                    do {
                        $accts = $service->listAccounts( $params );
                        if ( !$accts || !isset( $accts->data ) || !is_array( $accts->data ) ) {
                            throw new \RuntimeException('Connected-account catalog was not enumerable.');
                        }
                        foreach ( $accts->data as $account ) {
                            $data[] = $account;
                        }
                        $has_more = !empty( $accts->has_more );
                        if ( !$has_more ) {
                            return array(
                                'complete'          => true,
                                'key'               => $key,
                                'data'              => $data,
                                'error'             => '',
                                'saw_oauth_failure' => $result['saw_oauth_failure'],
                            );
                        }
                        $page_data = $accts->data;
                        $last = end( $page_data );
                        $next = ( is_object( $last ) && !empty( $last->id ) ? (string) $last->id : '' );
                        if ( $next === '' || isset( $seen_cursor[$next] ) ) {
                            throw new \RuntimeException('Connected-account pagination did not advance.');
                        }
                        $seen_cursor[$next] = true;
                        $params['starting_after'] = $next;
                        ++$guard;
                    } while ( $guard < 50 );
                    throw new \RuntimeException('Connected-account pagination exceeded the safe page limit.');
                } catch ( \Throwable $e ) {
                    // This candidate is unavailable or incomplete. Discard every buffered
                    // page and try the next actual-mode candidate in precedence order.
                    $result['error'] = (string) $e->getMessage();
                    if ( is_array( $candidate ) && !empty( $candidate['is_oauth_scoped'] ) && false !== stripos( $result['error'], "connected accounts of your platform's connected accounts" ) ) {
                        $result['saw_oauth_failure'] = true;
                    }
                    continue;
                }
            }
            return $result;
        }

        /**
         * Construct the SDK-collision-safe catalog reader. Kept as a narrow factory
         * so the candidate short-circuit/pagination contract is testable offline.
         *
         * @since 3.8.4
         */
        protected function spp_account_catalog_service( string $key ) {
            return new \SplitPay\Core\StripeService($key);
        }

        /**
         * Verify one manually entered account against a complete, mode-authoritative
         * connected-account catalog before changing the exact local membership.
         *
         * Per-account retrieve is deliberately insufficient here: Stripe can resolve
         * the same acct_ ID across modes even when it is connected in only one. A
         * complete accounts list for the selected mode is the acceptance authority.
         *
         * @since 3.8.4
         * @return array{success:bool,status:string,account_name:string,account_email:string}
         */
        protected function spp_store_manual_account_from_catalog( string $account_id, string $mode, array $candidates ) : array {
            $result = array(
                'success'       => false,
                'status'        => 'catalog_unavailable',
                'account_name'  => '',
                'account_email' => '',
            );
            $catalog = $this->spp_list_complete_account_catalog( $mode, $candidates );
            if ( empty( $catalog['complete'] ) ) {
                return $result;
            }
            $matched = null;
            foreach ( (array) $catalog['data'] as $account ) {
                $id = ( is_object( $account ) ? (string) ($account->id ?? '') : (( is_array( $account ) ? (string) ($account['id'] ?? '') : '' )) );
                if ( trim( $id ) === $account_id ) {
                    $matched = $account;
                    break;
                }
            }
            if ( null === $matched ) {
                $result['status'] = 'not_found';
                return $result;
            }
            $accounts = new \SplitPay\Core\ConnectedAccounts();
            if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $matched ) ) {
                $result['status'] = ( $accounts->deleteAccountMembership( $account_id, $mode ) ? 'rejected' : 'write_failed' );
                return $result;
            }
            $account_name = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $matched );
            $account_email = ( is_object( $matched ) ? (string) ($matched->email ?? '') : (( is_array( $matched ) ? (string) ($matched['email'] ?? '') : '' )) );
            if ( !$accounts->upsertAccountMembership(
                $account_id,
                $mode,
                $account_name,
                $account_email
            ) ) {
                $result['status'] = 'write_failed';
                return $result;
            }
            return array(
                'success'       => true,
                'status'        => 'added',
                'account_name'  => $account_name,
                'account_email' => $account_email,
            );
        }

        /**
         * 3.8.0 — verify just-saved global connected accounts against Stripe.
         *
         * For each selected acct_ id we enumerate the platform's connected accounts in
         * every mode whose key exists — the AUTHORITATIVE per-mode source. (A per-account
         * retrieve can falsely resolve an id cross-mode, which is exactly what mis-tagged
         * live accounts as 'test'; see reverify_account_modes_380. listAccounts with a
         * mode's key returns ONLY that mode's accounts.) From each listed Account object
         * we read the transfers capability, yielding a per-mode state:
         *   active           — present AND transfers-active (properly connected)
         *   present-inactive — present but transfers not active yet (onboarding incomplete)
         *   absent           — not connected in that mode
         *   unverified       — that mode's key is not configured, so we cannot say
         * States are cached in the spp_account_caps option (acct_id => {test,live}) for the
         * connect-links notice, the stored mode tag is corrected from Stripe truth, and any
         * saved account not transfers-active in the ACTIVE mode raises a settings warning.
         * A separately cached, definitively inactive new selection is rejected before this
         * verifier runs; existing and unknown selections retain store-and-warn behavior.
         * Throttled with a short transient so rapid re-saves don't re-hit Stripe.
         *
         * @param array<int,string> $accountIds Selected acct_ ids.
         */
        public function verify_selected_accounts_380( array $accountIds ) {
            try {
                $ids = array();
                foreach ( $accountIds as $a ) {
                    $a = trim( (string) $a );
                    if ( $a !== '' ) {
                        $ids[$a] = true;
                    }
                }
                $ids = array_keys( $ids );
                if ( empty( $ids ) ) {
                    return;
                }
                // Throttle: a short transient keyed on the id-set so a double-save (or the
                // settings API re-firing admin_init) doesn't re-hit Stripe within the window.
                sort( $ids );
                $lock = 'spp_verify_saved_' . md5( implode( ',', $ids ) );
                if ( get_transient( $lock ) ) {
                    return;
                }
                set_transient( $lock, 1, 60 );
                if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) && file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                    require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
                }
                if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) || !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                    return;
                }
                // Candidate credentials are grouped by the mode encoded in their own
                // prefix. For each mode, use the first candidate that can enumerate the
                // complete catalog; a stale higher-priority key may fall back, while a
                // lower-priority OAuth/connected-scoped key is never called after a
                // canonical platform key succeeds.
                $by_actual_mode = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
                if ( empty( $by_actual_mode['test'] ) && empty( $by_actual_mode['live'] ) ) {
                    return;
                }
                // Authoritative per-mode account lists (acct_id => Account object). A key that
                // cannot enumerate (OAuth/connected-scoped) drops that mode to 'unverifiable'.
                $listed = array(
                    'test' => array(),
                    'live' => array(),
                );
                $rejected = array(
                    'test' => array(),
                    'live' => array(),
                );
                $keys = array();
                foreach ( array('test', 'live') as $mode ) {
                    $catalog = $this->spp_list_complete_account_catalog( $mode, $by_actual_mode[$mode] );
                    if ( empty( $catalog['complete'] ) ) {
                        continue;
                    }
                    $keys[$mode] = (string) $catalog['key'];
                    if ( !empty( $catalog['data'] ) ) {
                        foreach ( $catalog['data'] as $a ) {
                            if ( empty( $a->id ) ) {
                                continue;
                            }
                            $id = (string) $a->id;
                            if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $a ) ) {
                                $rejected[$mode][$id] = true;
                                continue;
                            }
                            $listed[$mode][$id] = $a;
                        }
                    }
                }
                if ( empty( $keys ) ) {
                    return;
                }
                $active = $this->active_stripe_mode();
                $active = ( in_array( $active, array('test', 'live'), true ) ? $active : 'live' );
                $caps = get_option( 'spp_account_caps', array() );
                if ( !is_array( $caps ) ) {
                    $caps = array();
                }
                $accounts = new \SplitPay\Core\ConnectedAccounts();
                $cacheWriteOk = true;
                foreach ( $rejected as $mode => $accountIds ) {
                    foreach ( array_keys( $accountIds ) as $accountId ) {
                        if ( !$accounts->deleteAccountMembership( $accountId, $mode ) ) {
                            $cacheWriteOk = false;
                        }
                    }
                }
                foreach ( $ids as $acctId ) {
                    $state = ( isset( $caps[$acctId] ) && is_array( $caps[$acctId] ) ? array_merge( array(
                        'test' => 'unverified',
                        'live' => 'unverified',
                    ), $caps[$acctId] ) : array(
                        'test' => 'unverified',
                        'live' => 'unverified',
                    ) );
                    $displayName = $acctId;
                    foreach ( array('test', 'live') as $mode ) {
                        if ( !isset( $keys[$mode] ) ) {
                            continue;
                            // no usable key for this mode → leave 'unverified'
                        }
                        if ( isset( $listed[$mode][$acctId] ) ) {
                            $acct = $listed[$mode][$acctId];
                            $cap = $this->spp_transfers_capability_of( $acct );
                            $state[$mode] = ( $cap === 'active' ? 'active' : (( $cap === 'inactive' ? 'present-inactive' : 'unverified' )) );
                            $nm = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $acct );
                            if ( $nm !== '' && $nm !== $acctId ) {
                                $displayName = $nm;
                            }
                            if ( !$accounts->upsertAccountMembership(
                                $acctId,
                                $mode,
                                $nm,
                                (string) ($acct->email ?? '')
                            ) ) {
                                $cacheWriteOk = false;
                            }
                        } else {
                            $state[$mode] = 'absent';
                        }
                    }
                    $caps[$acctId] = array(
                        'test' => $state['test'],
                        'live' => $state['live'],
                    );
                    // Warn (never block) if not transfers-active in the ACTIVE mode.
                    if ( isset( $keys[$active] ) && $state[$active] !== 'active' ) {
                        $other = ( $active === 'live' ? 'test' : 'live' );
                        if ( $state[$active] === 'absent' && $state[$other] === 'active' ) {
                            $msg = sprintf(
                                /* translators: 1: account name/id, 2: active mode, 3: other mode. */
                                __( 'Split Pay: %1$s is connected in %3$s mode but not in %2$s mode (your store\'s active mode). It was saved, but payouts to it in %2$s mode will fail until it is onboarded in %2$s mode — use the connect link in the notice above to get them connected.', 'bsd-woo-stripe-connect-split-pay' ),
                                $displayName,
                                $active,
                                $other
                            );
                        } elseif ( $state[$active] === 'present-inactive' ) {
                            $msg = sprintf( 
                                /* translators: 1: account name/id, 2: active mode. */
                                __( 'Split Pay: %1$s is connected in %2$s mode but its Stripe onboarding is incomplete (the transfers capability is not active yet), so payouts will fail until it is finished. It was saved.', 'bsd-woo-stripe-connect-split-pay' ),
                                $displayName,
                                $active
                             );
                        } elseif ( $state[$active] === 'unverified' ) {
                            $msg = sprintf( 
                                /* translators: 1: account name/id, 2: active mode. */
                                __( 'Split Pay: %1$s was saved, but Stripe did not return a definitive transfers-capability state in %2$s mode. Readiness remains unknown; Split Pay preserves the existing runtime behavior and blocks only a definitively inactive capability.', 'bsd-woo-stripe-connect-split-pay' ),
                                $displayName,
                                $active
                             );
                        } else {
                            $msg = sprintf( 
                                /* translators: 1: account name/id, 2: active mode. */
                                __( 'Split Pay: %1$s is not currently able to receive transfers in %2$s mode (your store\'s active mode). It was saved, but payouts to it will fail until it is connected and finishes Stripe onboarding in %2$s mode.', 'bsd-woo-stripe-connect-split-pay' ),
                                $displayName,
                                $active
                             );
                        }
                        add_settings_error(
                            'bsd_scsp_options_main',
                            'spp_acct_' . md5( $acctId ),
                            esc_html( $msg ),
                            'warning'
                        );
                    }
                }
                update_option( 'spp_account_caps', $caps, false );
                if ( !$cacheWriteOk ) {
                    // A provider read succeeded but the exact account-mode cache did not.
                    // Allow the next settings save to retry immediately instead of hiding
                    // the persistence failure behind the normal one-minute throttle.
                    delete_transient( $lock );
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( '\\WC_Stripe_Logger' ) && method_exists( '\\WC_Stripe_Logger', 'debug' ) ) {
                    \WC_Stripe_Logger::debug( '[SPP verify_selected_accounts_380] ' . $e->getMessage() );
                }
            }
        }

        /**
         * Read a Stripe Account object's `transfers` capability: 'active' | 'inactive' |
         * 'unknown'. Mirrors TransferEngine::resolveTransfersCapability but on an
         * already-listed Account (no extra retrieve, no cross-mode ambiguity). Tolerates
         * both the StripeObject and plain-array capability shapes (sc-SDK-COLLISION).
         *
         * @param mixed $account Stripe Account object/array.
         */
        private function spp_transfers_capability_of( $account ) : string {
            $caps = ( isset( $account->capabilities ) ? $account->capabilities : null );
            if ( $caps === null ) {
                return 'unknown';
            }
            $t = ( is_array( $caps ) ? $caps['transfers'] ?? null : $caps->transfers ?? null );
            if ( $t === null || $t === '' ) {
                return 'unknown';
            }
            return ( $t === 'active' ? 'active' : 'inactive' );
        }

        public function save_gateway_key() {
            check_ajax_referer( 'spp_save_gateway_key', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [
                    'message' => 'Insufficient permissions.',
                ], 403 );
            }
            $option_raw = wp_unslash( $_POST['option_name'] ?? '' );
            $key_raw = wp_unslash( $_POST['key_value'] ?? '' );
            $option = ( is_string( $option_raw ) ? sanitize_text_field( $option_raw ) : '' );
            $key = ( is_string( $key_raw ) ? trim( sanitize_text_field( $key_raw ) ) : '' );
            $allowed = [
                'spp_wc_stripe_test_secret_key',
                'spp_wc_stripe_live_secret_key',
                'spp_pp_stripe_test_secret_key',
                'spp_pp_stripe_live_secret_key',
                'spp_fc_stripe_test_secret_key',
                'spp_fc_stripe_live_secret_key'
            ];
            if ( !in_array( $option, $allowed, true ) ) {
                wp_send_json_error( [
                    'message' => __( 'Invalid option.', 'bsd-woo-stripe-connect-split-pay' ),
                ] );
            }
            $integration_gateway_ids = array(
                'spp_pp_stripe_test_secret_key' => 'wc_stripe_payment_plugins',
                'spp_pp_stripe_live_secret_key' => 'wc_stripe_payment_plugins',
                'spp_fc_stripe_test_secret_key' => 'fluentcart_stripe',
                'spp_fc_stripe_live_secret_key' => 'fluentcart_stripe',
            );
            $integration_gateway_id = ( isset( $integration_gateway_ids[$option] ) ? $integration_gateway_ids[$option] : '' );
            if ( '' === $key ) {
                wp_send_json_success( array(
                    'message' => '',
                ) );
            }
            $field_mode = ( false !== strpos( $option, '_test_' ) ? 'test' : 'live' );
            try {
                $verification = \SplitPay\Core\PlatformKeyValidator::verify( $key, $field_mode );
            } catch ( \Throwable $exception ) {
                $verification = array(
                    'ok'   => false,
                    'code' => 'unverifiable',
                );
            }
            if ( empty( $verification['ok'] ) ) {
                // 3.8.8: one plain-words message per failure reason, shared with the
                // settings-form save (spp_verify_secret_key_for_option).
                $message = \SplitPay\Core\PlatformKeyValidator::message( $verification, $field_mode );
                wp_send_json_error( [
                    'message' => $message,
                ] );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json_error( array(
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            $platform_state_lock_acquired = true;
            try {
                $snapshot = spp_fresh_option_snapshot( $option );
                $old_raw = $snapshot[0];
                $old_exists = $snapshot[1];
                $missing = new \stdClass();
                if ( is_string( $old_raw ) && hash_equals( $old_raw, $key ) ) {
                    $identity_rollback = true;
                    $identity_ok = ( $integration_gateway_id !== '' ? spp_store_verified_integration_identity(
                        $integration_gateway_id,
                        $option,
                        $key,
                        $verification,
                        $identity_rollback
                    ) : spp_store_verified_platform_identity(
                        $verification,
                        $identity_rollback,
                        $option,
                        $key
                    ) );
                    if ( !$identity_ok ) {
                        spp_platform_state_lock_release();
                        $platform_state_lock_acquired = false;
                        wp_send_json_error( [
                            'message' => ( $identity_rollback ? __( 'The key was verified, but its platform identity could not be saved safely. The previous identity was kept.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'The key could not be saved safely, and storage could not confirm restoration. Account data or caches may have changed; verify the saved key before retrying.', 'bsd-woo-stripe-connect-split-pay' ) ),
                        ] );
                        return;
                    }
                    spp_platform_state_lock_release();
                    $platform_state_lock_acquired = false;
                    wp_send_json_success( [
                        'message' => __( 'Key verified. The saved key was already current.', 'bsd-woo-stripe-connect-split-pay' ),
                    ] );
                    return;
                }
                $saved = false;
                $cleanup_ok = false;
                $identity_ok = false;
                $accepted = false;
                $restored = false;
                $state_restored = true;
                $cleanup_snapshot = null;
                $rollback_expected = $key;
                $rollback_expected_is_stored = false;
                $failure_message = __( 'The key could not be saved safely. The previous key was restored and verified.', 'bsd-woo-stripe-connect-split-pay' );
                spp_key_save_guard_begin();
                try {
                    update_option( $option, $key );
                    $stored_snapshot = spp_fresh_option_snapshot( $option );
                    $stored_raw = ( $stored_snapshot[1] ? $stored_snapshot[0] : $missing );
                    $rollback_target = spp_key_rollback_expected( $option, $key );
                    $rollback_expected = $rollback_target[0];
                    $rollback_expected_is_stored = $rollback_target[1];
                    $saved = is_string( $stored_raw ) && hash_equals( $key, $stored_raw );
                    if ( $saved ) {
                        $cleanup_ok = spp_cleanup_after_platform_key_change_with_context(
                            $option,
                            $cleanup_snapshot,
                            ( isset( $verification['account_id'] ) ? (string) $verification['account_id'] : '' ),
                            $integration_gateway_id,
                            $option
                        );
                        if ( !$cleanup_ok ) {
                            $failure_message = __( 'The key was verified, but old connected-account state could not be cleared safely. The previous key was restored.', 'bsd-woo-stripe-connect-split-pay' );
                            $state_restored = !is_array( $cleanup_snapshot ) || empty( $cleanup_snapshot['mutated'] ) || true === ($cleanup_snapshot['restore_ok'] ?? false);
                        } else {
                            $identity_rollback = true;
                            $identity_ok = ( $integration_gateway_id !== '' ? spp_store_verified_integration_identity(
                                $integration_gateway_id,
                                $option,
                                $key,
                                $verification,
                                $identity_rollback
                            ) : spp_store_verified_platform_identity(
                                $verification,
                                $identity_rollback,
                                $option,
                                $key
                            ) );
                            if ( !$identity_ok ) {
                                $failure_message = __( 'The key was verified, but its platform identity could not be saved safely. The previous key and identity were restored.', 'bsd-woo-stripe-connect-split-pay' );
                                $cleanup_restored = is_array( $cleanup_snapshot ) && spp_restore_platform_key_cleanup_state( $cleanup_snapshot );
                                $state_restored = $identity_rollback && $cleanup_restored;
                            }
                        }
                    }
                    $accepted = $saved && $cleanup_ok && $identity_ok;
                    if ( !$accepted ) {
                        $restored = spp_restore_option_snapshot(
                            $option,
                            $old_raw,
                            $old_exists,
                            null,
                            $rollback_expected,
                            true,
                            $rollback_expected_is_stored
                        );
                    }
                } catch ( \Throwable $exception ) {
                    if ( is_array( $cleanup_snapshot ) && !empty( $cleanup_snapshot['mutated'] ) ) {
                        $state_restored = spp_restore_platform_key_cleanup_state( $cleanup_snapshot );
                    }
                    $restored = spp_restore_option_snapshot(
                        $option,
                        $old_raw,
                        $old_exists,
                        null,
                        $rollback_expected,
                        true,
                        $rollback_expected_is_stored
                    );
                } finally {
                    spp_key_save_guard_end();
                }
                if ( !$accepted ) {
                    spp_platform_state_lock_release();
                    $platform_state_lock_acquired = false;
                    wp_send_json_error( [
                        'message' => ( $restored && $state_restored ? $failure_message : __( 'The key could not be saved safely, and storage could not confirm restoration. Account data or caches may have changed; verify the saved key before retrying.', 'bsd-woo-stripe-connect-split-pay' ) ),
                    ] );
                    return;
                }
                spp_finalize_external_platform_key_transients( $cleanup_snapshot );
                spp_platform_state_lock_release();
                $platform_state_lock_acquired = false;
                wp_send_json_success( [
                    'message' => __( 'Key saved. Connected-accounts cache cleared — use Sync connected accounts to refresh it.', 'bsd-woo-stripe-connect-split-pay' ),
                ] );
                return;
            } finally {
                if ( $platform_state_lock_acquired ) {
                    spp_platform_state_lock_release();
                }
            }
        }

        /**
         * 3.8.0 — premium gate shared by the marketplace AJAX handlers.
         */
        /**
         * sc-7302 — true when the premium-gated settings checkboxes are rendered
         * ENABLED (and therefore actually submitted with the settings form).
         *
         * MUST mirror the render gate exactly: tab-main.php emits `disabled` on each
         * money-option checkbox when `! $can_use_premium_code`, where
         * $can_use_premium_code = is__premium_only() && can_use_premium_code()
         * (tab-main.php:802-808). A disabled checkbox is NEVER posted, so the save
         * handler must NOT treat its absence as "unchecked -> write 0" for free /
         * lapsed-license users: that silently force-zeroes a value that may have been
         * set programmatically or under a prior premium license. When the checkboxes
         * are NOT writable, the stored value is PRESERVED. When they ARE writable, the
         * normal "absent == off" convention applies (a genuine user uncheck).
         */
        private function spp_settings_checkboxes_writable() : bool {
            if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
                return false;
            }
            return \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
        }

        /**
         * Persist the fee-allocation checkbox with an exact off-to-on cutover.
         *
         * An on-to-on save deliberately never replaces the existing boundary. If a
         * newly enabled period cannot persist and read back its boundary, the feature
         * is forced back off before this request can finish.
         */
        private function spp_save_vendor_fee_allocation_toggle( bool $checked, bool $was_enabled ) : bool {
            $option = 'spp_vendor_fee_allocation_enabled';
            if ( !$checked ) {
                update_option( $option, '0' );
                if ( get_option( $option, '0' ) === '0' ) {
                    return true;
                }
                // Treat the settings write as one transition. If its exact readback is
                // uncertain, restore the previous literal state rather than silently
                // accepting a partial change.
                update_option( $option, ( $was_enabled ? '1' : '0' ) );
                if ( function_exists( 'add_settings_error' ) ) {
                    add_settings_error(
                        'bsd_scsp_options_main',
                        'spp_vendor_fee_option_unverified',
                        esc_html__( 'Split Pay could not save and verify the Stripe-fee allocation setting. Its previous state was preserved where possible; review the setting before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ),
                        'error'
                    );
                }
                return false;
            }
            $cutover_ready = $was_enabled && $this->spp_vendor_fee_cutover_is_valid();
            if ( !$was_enabled && class_exists( '\\SplitPay\\Core\\VendorFeeAllocation' ) ) {
                try {
                    $cutover_ready = \SplitPay\Core\VendorFeeAllocation::recordCutover( true ) > 0;
                } catch ( \Throwable $error ) {
                    $cutover_ready = false;
                }
            }
            if ( !$cutover_ready ) {
                update_option( $option, '0' );
                if ( get_option( $option, '0' ) !== '0' && function_exists( 'delete_option' ) ) {
                    delete_option( $option );
                }
                if ( function_exists( 'add_settings_error' ) ) {
                    add_settings_error(
                        'bsd_scsp_options_main',
                        'spp_vendor_fee_cutover_unverified',
                        esc_html__( 'Stripe-fee allocation stayed off because Split Pay could not save and verify the new-order activation boundary. Please try enabling it again.', 'bsd-woo-stripe-connect-split-pay' ),
                        'error'
                    );
                }
                return false;
            }
            update_option( $option, '1' );
            if ( get_option( $option, '0' ) === '1' ) {
                return true;
            }
            // The cutover may already have advanced. Restore the prior toggle only;
            // a later retry safely records a newer monotonic boundary.
            update_option( $option, ( $was_enabled ? '1' : '0' ) );
            if ( function_exists( 'add_settings_error' ) ) {
                add_settings_error(
                    'bsd_scsp_options_main',
                    'spp_vendor_fee_option_unverified',
                    esc_html__( 'Split Pay could not save and verify the Stripe-fee allocation setting. Its previous state was preserved where possible; review the setting before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ),
                    'error'
                );
            }
            return false;
        }

        private function spp_marketplace_is_premium() : bool {
            return function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
        }

        /**
         * 3.8.0 — union of every registered marketplace adapter's settings schema,
         * keyed by option sub-key. The allowlist the save handler validates against.
         */
        private function spp_marketplace_schema() : array {
            $schema = array();
            if ( class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) ) {
                foreach ( \SplitPay\Core\MarketplaceRegistry::getInstance()->getAll() as $adapter ) {
                    $schema = array_merge( $schema, $adapter->settingsSchema() );
                }
            }
            return $schema;
        }

        /**
         * 3.8.0 (sc-7133/sc-7214) — save a single marketplace setting (validated
         * against the adapter schema) into the shared spp_marketplace_settings option,
         * or a per-plan transfer-% override into spp_wcfm_plan_transfer_overrides.
         */
        public function spp_save_marketplace_setting() {
            check_ajax_referer( 'spp_marketplace', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            if ( !$this->spp_marketplace_is_premium() ) {
                wp_send_json_error( array(
                    'message' => __( 'This is a Split Pay PRO feature.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $scope = sanitize_text_field( wp_unslash( $_POST['scope'] ?? 'setting' ) );
            // Per-plan transfer-% override.
            if ( $scope === 'plan_override' ) {
                $planId = (int) ($_POST['plan_id'] ?? 0);
                $raw = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
                if ( $planId <= 0 ) {
                    wp_send_json_error( array(
                        'message' => __( 'Invalid plan.', 'bsd-woo-stripe-connect-split-pay' ),
                    ) );
                }
                $overrides = get_option( 'spp_wcfm_plan_transfer_overrides', array() );
                $overrides = ( is_array( $overrides ) ? $overrides : array() );
                if ( $raw === '' ) {
                    unset($overrides[$planId]);
                } else {
                    $v = (float) $raw;
                    if ( $v < 0 || $v > 100 ) {
                        wp_send_json_error( array(
                            'message' => __( 'Transfer % must be between 0 and 100.', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                    }
                    $overrides[$planId] = (string) $v;
                }
                update_option( 'spp_wcfm_plan_transfer_overrides', $overrides );
                wp_send_json_success( array(
                    'message' => __( 'Saved.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            // Schema-backed toggle / select.
            $key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
            $value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
            $schema = $this->spp_marketplace_schema();
            if ( !isset( $schema[$key] ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Unknown setting.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $def = $schema[$key];
            $type = $def['type'] ?? 'toggle';
            if ( $type === 'toggle' ) {
                $value = ( $value === '1' || $value === 'on' || $value === 'true' ? '1' : '0' );
            } elseif ( $type === 'select' ) {
                $choices = array_keys( $def['choices'] ?? array() );
                if ( !in_array( $value, $choices, true ) ) {
                    wp_send_json_error( array(
                        'message' => __( 'Invalid choice.', 'bsd-woo-stripe-connect-split-pay' ),
                    ) );
                }
            } elseif ( $type === 'number' ) {
                // 3.8.4 — bounded numeric setting; blank clears it back to the schema default.
                $value = trim( $value );
                if ( $value !== '' ) {
                    if ( !is_numeric( $value ) ) {
                        wp_send_json_error( array(
                            'message' => __( 'Enter a number.', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                    }
                    $num = (float) $value;
                    $min = ( isset( $def['min'] ) ? (float) $def['min'] : 0.0 );
                    $max = ( isset( $def['max'] ) ? (float) $def['max'] : 100.0 );
                    if ( $num < $min || $num > $max ) {
                        wp_send_json_error( array(
                            'message' => sprintf( __( 'Enter a number between %1$s and %2$s.', 'bsd-woo-stripe-connect-split-pay' ), $min, $max ),
                        ) );
                    }
                    $value = rtrim( rtrim( number_format(
                        $num,
                        4,
                        '.',
                        ''
                    ), '0' ), '.' );
                }
            }
            $opts = get_option( 'spp_marketplace_settings', array() );
            $opts = ( is_array( $opts ) ? $opts : array() );
            $opts[$key] = $value;
            update_option( 'spp_marketplace_settings', $opts );
            // Changing the master switch, commission source or payout mode rebinds
            // hooks on the next page load, so ask the UI to reload to reflect it.
            $reload = in_array( $key, array(
                'spp_wcfm_enabled',
                'spp_dokan_enabled',
                'spp_commission_source',
                'spp_wcfm_payout_mode'
            ), true );
            wp_send_json_success( array(
                'message' => __( 'Saved.', 'bsd-woo-stripe-connect-split-pay' ),
                'reload'  => $reload,
            ) );
        }

        /**
         * 3.8.0 — re-scan for marketplace plugins. Detection is live (no server cache),
         * so this just asks the UI to reload the freshly-rendered cards.
         */
        public function spp_rescan_marketplaces() {
            check_ajax_referer( 'spp_marketplace', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            wp_send_json_success( array(
                'message' => __( 'Marketplaces rescanned.', 'bsd-woo-stripe-connect-split-pay' ),
                'reload'  => true,
            ) );
        }

        /**
         * 3.8.0 (sc-7133 #2) — retry auto-linking every product the linker flagged as
         * having an unconnected vendor (now that more vendors may have connected).
         */
        public function spp_wcfm_backfill_links() {
            check_ajax_referer( 'spp_marketplace', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            if ( !$this->spp_marketplace_is_premium() ) {
                wp_send_json_error( array(
                    'message' => __( 'This is a Split Pay PRO feature.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $adapter = ( class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) ? \SplitPay\Core\MarketplaceRegistry::getInstance()->getById( 'wcfm' ) : null );
            if ( !$adapter instanceof \SplitPay\Integrations\Marketplace\WCFM\WCFMIntegration || !$adapter->present() ) {
                wp_send_json_error( array(
                    'message' => __( 'WCFM is not active.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            global $wpdb;
            $flagged = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_bsd_spp_wcfm_unlinked'" );
            if ( empty( $flagged ) ) {
                wp_send_json_success( array(
                    'message' => __( 'No unlinked vendor products to back-fill.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $resolver = new \SplitPay\Integrations\Marketplace\WCFM\VendorAccountResolver();
            $membership = new \SplitPay\Integrations\Marketplace\WCFM\WCFMMembershipCommission($resolver);
            $linker = new \SplitPay\Integrations\Marketplace\WCFM\WCFMProductLinker($resolver, $membership, $adapter);
            $linked = 0;
            foreach ( $flagged as $pid ) {
                if ( $linker->linkProduct( (int) $pid ) !== '' ) {
                    $linked++;
                }
            }
            wp_send_json_success( array(
                'message' => sprintf( 
                    /* translators: %d: number of products linked. */
                    _n(
                        '%d product linked to its vendor.',
                        '%d products linked to their vendors.',
                        $linked,
                        'bsd-woo-stripe-connect-split-pay'
                    ),
                    $linked
                 ),
                'reload'  => true,
            ) );
        }

        /**
         * 3.8.5 — link a WCFM vendor to an already-synced Stripe account that was
         * created outside Split Pay, then back-fill that vendor's products. The
         * administrator asserts ownership; an existing link is never overwritten.
         */
        public function spp_wcfm_link_vendor_account() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ), '', array(
                    'response' => 403,
                ) );
            }
            check_admin_referer( 'spp_wcfm_link_vendor_account' );
            $back = static function ( string $status, string $message ) {
                set_transient( 'spp_wcfm_link_msg_' . get_current_user_id(), array(
                    'status'  => $status,
                    'message' => $message,
                ), 10 * MINUTE_IN_SECONDS );
                wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations#spp-wcfm-link' ) );
                exit;
            };
            $adapter = ( class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) ? \SplitPay\Core\MarketplaceRegistry::getInstance()->getById( 'wcfm' ) : null );
            if ( !$this->spp_marketplace_is_premium() || !$adapter instanceof \SplitPay\Integrations\Marketplace\WCFM\WCFMIntegration || !$adapter->present() ) {
                $back( 'error', __( 'Linking vendors needs Split Pay PRO with WCFM active.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $vendor_id = ( isset( $_POST['vendor_id'] ) ? absint( $_POST['vendor_id'] ) : 0 );
            $account_id = ( isset( $_POST['account_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) ) : '' );
            $user = ( $vendor_id > 0 ? get_userdata( $vendor_id ) : false );
            if ( !$user || !in_array( 'wcfm_vendor', (array) $user->roles, true ) ) {
                $back( 'error', __( 'Choose a WCFM vendor.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $mode = \SplitPay\Frontend\VendorConnectShortcode::current_site_mode();
            $row = ( new \SplitPay\Core\ConnectedAccounts() )->getAccountById( $account_id );
            $row_mode = ( is_array( $row ) ? strtolower( trim( (string) ($row['bsd_account_mode'] ?? '') ) ) : '' );
            if ( !is_array( $row ) || !in_array( $row_mode, array($mode, '', 'unknown'), true ) ) {
                $back( 'error', __( 'That account is not synced for this Stripe mode. Click Refresh from Stripe on the Connect Status tab first.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $resolver = new \SplitPay\Integrations\Marketplace\WCFM\VendorAccountResolver();
            $owner = $resolver->vendorIdForAccount( $account_id );
            if ( $owner > 0 && $owner !== $vendor_id ) {
                /* translators: %s: Stripe account ID. */
                $back( 'error', sprintf( __( '%s is already linked to another vendor.', 'bsd-woo-stripe-connect-split-pay' ), $account_id ) );
            }
            // Check every other holder and save under one platform lock, so two links
            // for one account cannot both pass (the resolver answers 0 for two holders).
            if ( !spp_platform_state_lock_acquire() ) {
                $back( 'error', __( 'The link could not be saved. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            if ( $this->spp_wcfm_account_claimed_by_other( $account_id, $vendor_id ) ) {
                spp_platform_state_lock_release();
                /* translators: %s: Stripe account ID. */
                $back( 'error', sprintf( __( '%s is already linked to another vendor.', 'bsd-woo-stripe-connect-split-pay' ), $account_id ) );
            }
            $saved = ( new \SplitPay\Frontend\VendorConnectShortcode() )->rememberSiteScopedAccountForUser( $vendor_id, $mode, $account_id );
            spp_platform_state_lock_release();
            if ( $saved !== $account_id ) {
                $back( 'error', ( $saved !== '' ? sprintf( __( '%1$s is already linked to %2$s, so nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ), $user->display_name, $saved ) : __( 'The link could not be saved. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) ) );
            }
            $linker = new \SplitPay\Integrations\Marketplace\WCFM\WCFMProductLinker($resolver, new \SplitPay\Integrations\Marketplace\WCFM\WCFMMembershipCommission($resolver), $adapter);
            $linked = $linker->backfillVendor( $vendor_id );
            $back( 'ok', sprintf(
                /* translators: 1: vendor name, 2: Stripe account ID, 3: number of products linked. */
                __( 'Linked %1$s to %2$s. Products linked now: %3$d (large catalogs finish in the background).', 'bsd-woo-stripe-connect-split-pay' ),
                $user->display_name,
                $account_id,
                $linked
            ) );
        }

        /**
         * 3.8.5 — whether a user other than $vendor_id holds $account_id in this site's
         * Test or Live identity slot or in legacy vendor meta. Call under the platform
         * lock; reads are fresh.
         */
        private function spp_wcfm_account_claimed_by_other( string $account_id, int $vendor_id ) : bool {
            $mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
            foreach ( ( is_array( $mappings ) ? $mappings : array() ) as $user_id => $row ) {
                if ( (int) $user_id !== $vendor_id && is_array( $row ) && (trim( (string) ($row['test'] ?? '') ) === $account_id || trim( (string) ($row['live'] ?? '') ) === $account_id) ) {
                    return true;
                }
            }
            $others = get_users( array(
                'number'      => 1,
                'fields'      => 'ID',
                'count_total' => false,
                'exclude'     => array($vendor_id),
                'meta_query'  => array(
                    'relation' => 'OR',
                    array(
                        'key'   => 'account_id',
                        'value' => $account_id,
                    ),
                    array(
                        'key'   => 'spp_connect_acct_test',
                        'value' => $account_id,
                    ),
                    array(
                        'key'   => 'spp_connect_acct_live',
                        'value' => $account_id,
                    ),
                ),
            ) );
            return !empty( $others );
        }

        /**
         * 3.8.0 (sc-7214) — confirm membership-tier resolution. The transfer % is
         * resolved live at order time (nothing is cached server-side between requests),
         * so this reports how many plans resolve cleanly and busts nothing destructive.
         */
        public function spp_wcfm_resync_membership() {
            check_ajax_referer( 'spp_marketplace', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            if ( !$this->spp_marketplace_is_premium() ) {
                wp_send_json_error( array(
                    'message' => __( 'This is a Split Pay PRO feature.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $adapter = ( class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) ? \SplitPay\Core\MarketplaceRegistry::getInstance()->getById( 'wcfm' ) : null );
            if ( !$adapter instanceof \SplitPay\Integrations\Marketplace\WCFM\WCFMIntegration || !$adapter->present() ) {
                wp_send_json_error( array(
                    'message' => __( 'WCFM is not active.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $membership = new \SplitPay\Integrations\Marketplace\WCFM\WCFMMembershipCommission();
            $plans = $membership->allPlans();
            $resolved = 0;
            foreach ( $plans as $p ) {
                if ( isset( $p['transfer'] ) && $p['transfer'] !== null ) {
                    $resolved++;
                }
            }
            wp_send_json_success( array(
                'message' => sprintf( 
                    /* translators: 1: resolved plan count, 2: total plan count. */
                    __( '%1$d of %2$d membership plans resolve to a transfer %%.', 'bsd-woo-stripe-connect-split-pay' ),
                    $resolved,
                    count( $plans )
                 ),
                'reload'  => true,
            ) );
        }

        public function stripe_key_notice_cb() {
            $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            if ( isset( $woocommerce_stripe_settings['enabled'] ) && $woocommerce_stripe_settings['enabled'] == 'yes' ) {
                $test_mode = $woocommerce_stripe_settings['testmode'];
                if ( $test_mode == 'yes' ) {
                    $stripe_api_public_key = get_option( 'stripe_test_api_public_key', false );
                    $stripe_api_secret_key = get_option( 'stripe_test_api_secret_key', false );
                } else {
                    $stripe_api_public_key = get_option( 'stripe_api_public_key', false );
                    $stripe_api_secret_key = get_option( 'stripe_api_secret_key', false );
                }
                if ( empty( $stripe_api_public_key ) && empty( $stripe_api_secret_key ) ) {
                    ?>
						<div class="notice notice-warning">
							<p><?php 
                    echo wp_kses_post( __( '<b>Split Pay Plugin</b>', 'bsd-woo-stripe-connect-split-pay' ) );
                    ?></p>
							<p>
							<?php 
                    $tab_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' );
                    echo wp_kses_post( sprintf(
                        /* translators: 1: opening anchor tag (with URL) to the Stripe configuration tab, 2: closing anchor tag, 3: opening anchor tag to the documentation, 4: closing anchor tag. */
                        __( ' In order for Transfers to work, please %1$sconfigure your Stripe API keys.%2$s Read our %3$sdocumentation%4$s for details.', 'bsd-woo-stripe-connect-split-pay' ),
                        '<a href="' . esc_url( $tab_url ) . '">',
                        '</a>',
                        '<a href="https://docs.splitpayplugin.com/getting-started/quick-start" target="_blank" rel="noopener noreferrer">',
                        '</a>'
                    ) );
                    ?></p>
						</div>
					<?php 
                }
            }
        }

        public function filter_masked_key( $value, $option, $old_value ) {
            if ( $option == 'stripe_test_api_public_key' || $option == 'stripe_test_api_secret_key' || $option == 'stripe_api_public_key' || $option == 'stripe_api_secret_key' ) {
                if ( is_string( $value ) && strpos( $value, '******' ) !== false ) {
                    return $old_value;
                }
            }
            return $value;
        }

        public function spp_no_keys_redirect_rule() {
            if ( isset( $_GET['page'] ) && $_GET['page'] == 'bsd-split-pay-stripe-connect-woo-settings' && isset( $_GET['tab'] ) && $_GET['tab'] != 'stripe-configuration' ) {
                $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
                if ( isset( $woocommerce_stripe_settings['enabled'] ) && $woocommerce_stripe_settings['enabled'] == 'yes' ) {
                    $testmode = '';
                    if ( isset( $woocommerce_stripe_settings['testmode'] ) ) {
                        $testmode = $woocommerce_stripe_settings['testmode'];
                    }
                    $stripe_test_api_public_key = get_option( 'stripe_test_api_public_key', false );
                    $stripe_test_api_secret_key = get_option( 'stripe_test_api_secret_key', false );
                    $stripe_api_public_key = get_option( 'stripe_api_public_key', false );
                    $stripe_api_secret_key = get_option( 'stripe_api_secret_key', false );
                    if ( $testmode == 'yes' ) {
                        if ( empty( $stripe_test_api_public_key ) && empty( $stripe_test_api_secret_key ) ) {
                            wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' ) );
                            die;
                        }
                    } elseif ( empty( $stripe_api_public_key ) && empty( $stripe_api_secret_key ) ) {
                        wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' ) );
                        die;
                    }
                }
            }
        }

        public function spp_redirect_to_settings() {
            // sc-7415: admin-ajax.php fires admin_init, so WITHOUT this guard the
            // post-install redirect below consumed spp_setting_redirect during the
            // merchant's very first AJAX call — typically saving their Stripe key.
            // The key never reached the database and the UI hung on "Saving…".
            // (devjamy / sfz4.com.) The guard already existed further down, where it
            // protects the 3.8.0 wizard redirect; it simply sat BELOW the two
            // branches that also needed it. Moved to the top so it covers all three.
            if ( wp_doing_ajax() || !is_admin() ) {
                return;
            }
            $spp_setting_redirect = get_option( 'spp_setting_redirect', false );
            if ( $spp_setting_redirect == '1' ) {
                delete_option( 'spp_setting_redirect' );
                wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' ) );
                die;
            }
            if ( $spp_setting_redirect == '2' ) {
                delete_option( 'spp_setting_redirect' );
                $woo_stripe_settings_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=main' );
                wp_safe_redirect( $woo_stripe_settings_url );
                die;
            }
            // 3.8.0 — first-run setup wizard launch. STRICTLY one-shot and
            // fresh-installs-only, so it can never loop or nag: upgraders (an
            // existing Stripe setup is detected) get the migration notice instead,
            // and `spp_wizard_redirected` is set on the very first admin_init pass
            // regardless of outcome. Never fires on AJAX or on the wizard page.
            if ( wp_doing_ajax() || !is_admin() ) {
                return;
            }
            if ( get_option( 'spp_wizard_completed', '' ) === '1' || get_option( 'spp_wizard_redirected', '' ) === '1' ) {
                return;
            }
            $spp_wiz_page = ( isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '' );
            // Direct wizard visits must consume the same one-shot flag as the
            // automatic redirect, otherwise Skip bounces straight back once.
            if ( !$this->spp_persist_wizard_flag( 'spp_wizard_redirected' ) ) {
                return;
            }
            if ( $spp_wiz_page === 'spp-setup-wizard' ) {
                return;
            }
            $spp_wiz_ctx = ( function_exists( __NAMESPACE__ . '\\spp_universal_migration_context' ) ? spp_universal_migration_context() : array(
                'has_existing_setup' => true,
            ) );
            if ( !empty( $spp_wiz_ctx['has_existing_setup'] ) ) {
                return;
                // upgrade install → the "meet the Universal Stripe system" notice handles it
            }
            wp_safe_redirect( admin_url( 'admin.php?page=spp-setup-wizard' ) );
            exit;
        }

        /**
         * Mark the first-run setup wizard complete only after the canonical,
         * read-only provider check proves the configured routing ready.
         */
        public function spp_wizard_finish() {
            check_ajax_referer( 'spp_wizard_finish', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            if ( !class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Readiness evaluator unavailable. Setup remains incomplete.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 503 );
            }
            $mode = ( function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' ) ? spp_universal_display_mode() : $this->active_stripe_mode() );
            $readiness = $this->spp_refresh_active_integration_readiness( $mode );
            $rows = $this->spp_readiness_rows( $readiness );
            if ( empty( $readiness['ready'] ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Setup is not ready to finish. Review the checks below or skip and resume later.', 'bsd-woo-stripe-connect-split-pay' ),
                    'rows'    => $rows,
                ), 409 );
            }
            if ( !$this->spp_persist_wizard_flag( 'spp_wizard_completed' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Setup is ready, but WordPress could not save completion. Nothing was marked complete; please try again.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 500 );
            }
            wp_send_json_success( array(
                'redirect' => admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=status' ),
            ) );
        }

        /**
         * Persist and read back a wizard flag before it controls navigation or success.
         */
        private function spp_persist_wizard_flag( string $option ) : bool {
            update_option( $option, '1' );
            return '1' === (string) get_option( $option, '' );
        }

        /**
         * WC email classes filter callback.
         * Transfer orde email class added in email list.
         */
        public function add_transfer_success_order_woocommerce_email( $email_classes ) {
            require SPP_PLUGIN_DIR . '/includes/admin/class-wc-transfer-order-email.php';
            // add the email class to the list of email classes that WooCommerce loads
            $email_classes['WC_Transfer_Order_Email'] = new WC_Transfer_Order_Email();
            return $email_classes;
        }

        /**
         * Change path for transfer email templates.
         */
        public function sps_get_woocommerce_template(
            $located,
            $template_name,
            $args,
            $template_path,
            $default_path
        ) {
            $plugin_dir_path = SPP_PLUGIN_DIR . '/wc-templates/';
            if ( file_exists( $plugin_dir_path . $template_name ) ) {
                if ( isset( $args['email']->id ) && $args['email']->id == 'wc_tarnsfer_order' ) {
                    $located = $plugin_dir_path . $template_name;
                }
                if ( isset( $args['email_obj']->id ) && $args['email_obj']->id == 'wc_tarnsfer_order' ) {
                    $located = $plugin_dir_path . $template_name;
                }
            }
            return $located;
        }

        public function save_product_bulk_edit_data() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json() terminates — `die;` was unreachable.
                wp_send_json( array(
                    'success' => false,
                ), 403 );
            }
            // Get the raw POST data
            $jsonInput = file_get_contents( 'php://input' );
            // Decode the JSON data
            $data = json_decode( $jsonInput, true );
            if ( !is_array( $data ) || empty( $data ) ) {
                wp_die( '-1', '', array(
                    'response' => 403,
                ) );
            }
            $get_security_key = count( $data ) - 1;
            $security = '';
            $generation = '';
            if ( isset( $data[$get_security_key]['security'] ) && is_string( $data[$get_security_key]['security'] ) && $data[$get_security_key]['security'] !== '' ) {
                $security = $data[$get_security_key]['security'];
            }
            if ( isset( $data[$get_security_key]['generation'] ) && is_string( $data[$get_security_key]['generation'] ) ) {
                $generation = $data[$get_security_key]['generation'];
            }
            if ( wp_verify_nonce( $security, 'ajax-security' ) ) {
                if ( !$this->spp_bulk_product_settings_lock_acquire() ) {
                    wp_send_json( array(
                        'success' => false,
                        'message' => __( 'Another Split Pay product update is still running. Try again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                    ), 409 );
                }
                $save_error = '';
                $next_generation = '';
                $writing_generation = '';
                try {
                    $current_generation = $this->spp_bulk_product_settings_generation_read();
                    if ( $generation === '' || 0 !== strpos( $current_generation, 'stable:' ) || !hash_equals( $current_generation, $generation ) ) {
                        $save_error = __( 'These Bulk Editor results changed after this page loaded. Reload the results before saving so newer recipient rows are not overwritten.', 'bsd-woo-stripe-connect-split-pay' );
                    } else {
                        $writing_generation = $this->spp_bulk_product_settings_generation_reserve( $current_generation );
                        if ( $writing_generation === '' ) {
                            $save_error = __( 'Split Pay could not safely reserve this product update. Nothing was changed; reload the results and try again.', 'bsd-woo-stripe-connect-split-pay' );
                        }
                    }
                    if ( $save_error === '' ) {
                        try {
                            foreach ( $data as $dk ) {
                                if ( !is_array( $dk ) || !isset( $dk['product_id'] ) ) {
                                    // The last element is the security / generation envelope,
                                    // not a product row — skip non-row entries.
                                    continue;
                                }
                                $this->spp_persist_bulk_edit_row( $dk );
                            }
                        } catch ( SPP_Product_Settings_Row_Restored_Exception $error ) {
                            $save_error = __( 'Split Pay could not save every selected row.', 'bsd-woo-stripe-connect-split-pay' );
                        } catch ( \Throwable $error ) {
                            $save_error = __( 'Split Pay could not save every selected row. Review these products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' );
                        }
                        if ( $save_error !== '' ) {
                            $rolled_back_generation = $this->spp_bulk_product_settings_generation_abort( $writing_generation );
                            if ( '' !== $rolled_back_generation ) {
                                $next_generation = $rolled_back_generation;
                                $save_error = __( 'Split Pay could not save every selected row, so the Bulk Editor changes were rolled back.', 'bsd-woo-stripe-connect-split-pay' );
                            }
                        }
                        if ( $save_error === '' ) {
                            $next_generation = $this->spp_bulk_product_settings_generation_finalize( $writing_generation );
                            if ( $next_generation === '' ) {
                                $save_error = __( 'The product rows were saved, but Split Pay could not verify the completed update. Review these products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' );
                            }
                        }
                    }
                } finally {
                    $this->spp_bulk_product_settings_lock_release();
                }
                if ( $save_error !== '' ) {
                    wp_send_json( array(
                        'success' => false,
                        'message' => $save_error,
                    ), 409 );
                }
            } else {
                wp_die( '-1', '', array(
                    'response' => 403,
                ) );
            }
            // wp_send_json() terminates — `die;` was unreachable.
            wp_send_json( array(
                'success'    => true,
                'generation' => $next_generation,
            ) );
        }

        /** Restore already-verified Woo rows after a later Bulk Editor row fails. */
        private function spp_bulk_restore_replace_rows( array $written_rows ) : bool {
            if ( !function_exists( __NAMESPACE__ . '\\spp_product_settings_runtime_state_write' ) ) {
                return false;
            }
            foreach ( array_reverse( $written_rows ) as $row_state ) {
                if ( !is_array( $row_state ) || 'woo' !== ($row_state['kind'] ?? '') || !isset( $row_state['id'], $row_state['before'], $row_state['after'] ) || !is_array( $row_state['before'] ) || !is_array( $row_state['after'] ) || 'written' !== spp_product_settings_runtime_state_write( (int) $row_state['id'], $row_state['after'], $row_state['before'] ) ) {
                    return false;
                }
            }
            return true;
        }

        /** Use the same variation shipping-key fallback as the checkout adapter. */
        private function spp_bulk_editor_variation_shipping_amounts( int $variation_id ) : array {
            $legacy = get_post_meta( $variation_id, '_bsd_prod_shipping_amount', true );
            $legacy = ( is_array( $legacy ) ? $legacy : array() );
            foreach ( $legacy as $value ) {
                if ( is_scalar( $value ) && trim( (string) $value ) !== '' ) {
                    return $legacy;
                }
            }
            $modern = get_post_meta( $variation_id, '_bsd_spscwt_shipping_amount', true );
            return ( is_array( $modern ) ? $modern : array() );
        }

        /** Serialize Split Pay's Bulk Editor replace and append mutations per site. */
        private function spp_bulk_product_settings_lock_acquire( int $timeout = 5 ) : bool {
            return function_exists( __NAMESPACE__ . '\\spp_product_settings_lock_acquire' ) && spp_product_settings_lock_acquire( $timeout );
        }

        private function spp_bulk_product_settings_lock_release() : void {
            if ( function_exists( __NAMESPACE__ . '\\spp_product_settings_lock_release' ) ) {
                spp_product_settings_lock_release();
            }
        }

        /** Read the site-local optimistic-concurrency token used by both bulk paths. */
        private function spp_bulk_product_settings_generation_read() : string {
            return ( function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_read' ) ? (string) spp_product_settings_generation_read() : '' );
        }

        /** Reserve a stable generation before a protected metadata write. */
        private function spp_bulk_product_settings_generation_reserve( string $expected = '' ) : string {
            return ( function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_reserve' ) ? (string) spp_product_settings_generation_reserve( $expected ) : '' );
        }

        /** Publish the complete post-write generation. */
        private function spp_bulk_product_settings_generation_finalize( string $writing ) : string {
            return ( function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_finalize' ) ? (string) spp_product_settings_generation_finalize( $writing ) : '' );
        }

        /** Restore a failed protected mutation before returning its error. */
        private function spp_bulk_product_settings_generation_abort( string $writing ) : string {
            return ( function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_abort' ) ? (string) spp_product_settings_generation_abort( $writing ) : '' );
        }

        /**
         * Preview or apply a recipient-row append to the WooCommerce rows currently
         * selected in the Bulk Editor. This is intentionally separate from the
         * existing replace handler so ordinary bulk edits keep their legacy behavior.
         *
         * @since 3.8.4
         */
        public function spp_bulk_append_recipient() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'You do not have permission to edit these products.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            check_ajax_referer( 'ajax-security', 'security' );
            if ( !$this->spp_settings_checkboxes_writable() ) {
                wp_send_json_error( array(
                    'message' => __( 'Appending a recipient requires Split Pay Pro.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            $operation = ( isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : 'preview' );
            if ( !in_array( $operation, array('preview', 'apply'), true ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Invalid append operation.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 400 );
            }
            $targets = $this->spp_bulk_append_decode_json_field( 'targets' );
            if ( !is_array( $targets ) || empty( $targets ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Select at least one WooCommerce product or variation.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 400 );
            }
            $normalized = $this->spp_bulk_append_normalize_rule( array(
                'account_id'     => ( isset( $_POST['account_id'] ) ? wp_unslash( $_POST['account_id'] ) : '' ),
                'transfer_type'  => ( isset( $_POST['transfer_type'] ) ? wp_unslash( $_POST['transfer_type'] ) : '' ),
                'transfer_value' => ( isset( $_POST['transfer_value'] ) ? wp_unslash( $_POST['transfer_value'] ) : '' ),
                'shipping_type'  => ( isset( $_POST['shipping_type'] ) ? wp_unslash( $_POST['shipping_type'] ) : '' ),
                'shipping_value' => ( isset( $_POST['shipping_value'] ) ? wp_unslash( $_POST['shipping_value'] ) : '' ),
            ) );
            if ( !empty( $normalized['error'] ) ) {
                wp_send_json_error( array(
                    'message' => $normalized['error'],
                ), 400 );
            }
            $rule = $normalized['rule'];
            if ( $operation === 'preview' ) {
                $identity_snapshot = $this->spp_bulk_append_identity_snapshot( $rule['account_id'] );
                if ( $identity_snapshot['error'] !== '' ) {
                    wp_send_json_error( array(
                        'message' => $identity_snapshot['error'],
                    ), 409 );
                }
                if ( !$this->spp_bulk_product_settings_lock_acquire() ) {
                    wp_send_json_error( array(
                        'message' => __( 'Another Split Pay product update is still running. Try again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                    ), 409 );
                }
                $preview_error = '';
                try {
                    $this->spp_bulk_append_refresh_post_meta_cache( $targets );
                    $preview_generation = $this->spp_bulk_product_settings_generation_read();
                    $current_identity_generation = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();
                    if ( !hash_equals( $identity_snapshot['generation'], $current_identity_generation ) ) {
                        $preview_error = __( 'The connected-account list changed while this preview was prepared. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' );
                    } else {
                        $plan = $this->spp_bulk_append_build_plan( $targets, $rule );
                        if ( !hash_equals( $identity_snapshot['generation'], \SplitPay\Core\ConnectedAccounts::identityMutationGeneration() ) ) {
                            $preview_error = __( 'The connected-account list changed while this preview was prepared. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' );
                        } else {
                            $public_plan = $this->spp_bulk_append_public_plan(
                                $plan,
                                $rule,
                                $preview_generation,
                                $identity_snapshot['generation']
                            );
                        }
                    }
                } finally {
                    $this->spp_bulk_product_settings_lock_release();
                }
                if ( $preview_error !== '' ) {
                    wp_send_json_error( array(
                        'message' => $preview_error,
                    ), 409 );
                }
                if ( !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_is_stable' ) || !spp_product_settings_generation_is_stable( $preview_generation ) ) {
                    wp_send_json_error( array(
                        'message' => __( 'Another Split Pay product update is incomplete. Try again after it finishes.', 'bsd-woo-stripe-connect-split-pay' ),
                    ), 409 );
                }
                if ( empty( $plan['counts']['selected'] ) ) {
                    wp_send_json_error( array(
                        'message' => __( 'Select at least one valid WooCommerce product or variation.', 'bsd-woo-stripe-connect-split-pay' ),
                    ), 400 );
                }
                wp_send_json_success( $public_plan );
            }
            $fingerprints = $this->spp_bulk_append_decode_json_field( 'fingerprints' );
            $fingerprints = ( is_array( $fingerprints ) ? $fingerprints : array() );
            $preview_generation = ( isset( $_POST['preview_generation'] ) && is_scalar( $_POST['preview_generation'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_generation'] ) ) : '' );
            $preview_identity_generation = ( isset( $_POST['preview_identity_generation'] ) && is_scalar( $_POST['preview_identity_generation'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_identity_generation'] ) ) : '' );
            $preview_token = ( isset( $_POST['preview_token'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_token'] ) ) : '' );
            if ( !hash_equals( $this->spp_bulk_append_preview_token(
                $targets,
                $rule,
                $fingerprints,
                $preview_generation,
                $preview_identity_generation
            ), $preview_token ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Preview these rows again before applying the append.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 409 );
            }
            $identity_snapshot = $this->spp_bulk_append_identity_snapshot( $rule['account_id'] );
            if ( $identity_snapshot['error'] !== '' || !hash_equals( $preview_identity_generation, $identity_snapshot['generation'] ) ) {
                $message = ( $identity_snapshot['error'] !== '' ? $identity_snapshot['error'] : __( 'The connected-account list changed after this preview. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ) );
                wp_send_json_error( array(
                    'message' => $message,
                ), 409 );
            }
            $resolution = ( isset( $_POST['conflict_resolution'] ) ? sanitize_key( wp_unslash( $_POST['conflict_resolution'] ) ) : '' );
            if ( !$this->spp_bulk_product_settings_lock_acquire() ) {
                wp_send_json_error( array(
                    'message' => __( 'Another Split Pay product update is still running. Try again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 409 );
            }
            try {
                $this->spp_bulk_append_refresh_post_meta_cache( $targets );
                $current_generation = $this->spp_bulk_product_settings_generation_read();
                $current_identity_generation = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();
                if ( !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_is_stable' ) || !spp_product_settings_generation_is_stable( $preview_generation ) || !hash_equals( $preview_generation, $current_generation ) || !hash_equals( $preview_identity_generation, $current_identity_generation ) ) {
                    $result = array(
                        'success' => false,
                        'message' => __( 'A Split Pay product setting changed after this preview. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                    );
                } else {
                    // Reserve the shared generation before resolving effective account
                    // identities. beginIdentityMutation() checks the same generation on
                    // both sides of its own pre-write token, so no identity writer can
                    // cross this plan/write boundary even on a single-lock database.
                    $writing_generation = $this->spp_bulk_product_settings_generation_reserve( $preview_generation );
                    if ( $writing_generation === '' ) {
                        $result = array(
                            'success' => false,
                            'message' => __( 'Split Pay could not safely reserve this append. Nothing was changed; reload the results and try again.', 'bsd-woo-stripe-connect-split-pay' ),
                        );
                    } elseif ( !hash_equals( $preview_identity_generation, \SplitPay\Core\ConnectedAccounts::identityMutationGeneration() ) ) {
                        $finalized = $this->spp_bulk_product_settings_generation_finalize( $writing_generation ) !== '';
                        $result = array(
                            'success' => false,
                            'message' => ( $finalized ? __( 'The connected-account list changed after this preview. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Split Pay could not verify the product-settings state. Review the selected products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ) ),
                        );
                    } else {
                        // Re-read every target after reservation, then compare the preview
                        // fingerprints before the first metadata write.
                        $this->spp_bulk_append_refresh_post_meta_cache( $targets );
                        $plan = $this->spp_bulk_append_build_plan( $targets, $rule );
                        $result = $this->spp_bulk_append_apply_plan(
                            $plan,
                            $rule,
                            $resolution,
                            $fingerprints,
                            $preview_generation,
                            $writing_generation,
                            $preview_identity_generation
                        );
                    }
                }
            } finally {
                $this->spp_bulk_product_settings_lock_release();
            }
            if ( empty( $result['success'] ) ) {
                $error_data = array(
                    'message' => $result['message'],
                );
                if ( array_key_exists( 'rollback_verified', $result ) ) {
                    $error_data['rollback_verified'] = (bool) $result['rollback_verified'];
                }
                wp_send_json_error( $error_data, 409 );
            }
            wp_send_json_success( $result );
        }

        /** Decode one JSON string from the AJAX form without accepting PHP arrays. */
        private function spp_bulk_append_decode_json_field( string $field ) {
            if ( !isset( $_POST[$field] ) || !is_string( $_POST[$field] ) ) {
                return null;
            }
            return json_decode( wp_unslash( $_POST[$field] ), true );
        }

        /** Normalize one new row while preserving zero as a valid configured value. */
        private function spp_bulk_append_normalize_rule( array $raw ) : array {
            $account_id = trim( sanitize_text_field( (string) ($raw['account_id'] ?? '') ) );
            $type = sanitize_key( (string) ($raw['transfer_type'] ?? '') );
            $ship_type = sanitize_key( (string) ($raw['shipping_type'] ?? '') );
            $ship_type = ( $ship_type === 'none' ? '' : $ship_type );
            if ( !preg_match( '/^acct_[A-Za-z0-9]+$/', $account_id ) ) {
                return array(
                    'error' => __( 'Choose a valid connected Stripe account.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            if ( !in_array( $type, array('percentage', 'amount'), true ) ) {
                return array(
                    'error' => __( 'Choose Percentage or Fixed Amount.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            if ( !in_array( $ship_type, array('', 'percentage', 'amount'), true ) ) {
                return array(
                    'error' => __( 'Choose a valid shipping transfer type.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            $value = $this->spp_bulk_append_decimal( $raw['transfer_value'] ?? '' );
            if ( $value === null || $type === 'percentage' && $this->spp_bulk_append_percentage_exceeds_hundred( $value ) ) {
                return array(
                    'error' => __( 'Enter a non-negative transfer value; percentages cannot exceed 100.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            $ship_value = '';
            if ( $ship_type !== '' ) {
                $ship_value = $this->spp_bulk_append_decimal( $raw['shipping_value'] ?? '' );
                if ( $ship_value === null || $ship_type === 'percentage' && $this->spp_bulk_append_percentage_exceeds_hundred( $ship_value ) ) {
                    return array(
                        'error' => __( 'Enter a non-negative shipping value; percentages cannot exceed 100.', 'bsd-woo-stripe-connect-split-pay' ),
                    );
                }
            }
            return array(
                'error' => '',
                'rule'  => array(
                    'account_id'          => $account_id,
                    'transfer_type'       => $type,
                    'transfer_percentage' => ( $type === 'percentage' ? $value : '' ),
                    'transfer_amount'     => ( $type === 'amount' ? $value : '' ),
                    'shipping_type'       => $ship_type,
                    'shipping_percentage' => ( $ship_type === 'percentage' ? $ship_value : '' ),
                    'shipping_amount'     => ( $ship_type === 'amount' ? $ship_value : '' ),
                ),
            );
        }

        /** Return a stable plain-decimal string, or null for invalid/negative input. */
        private function spp_bulk_append_decimal( $value ) : ?string {
            if ( !is_scalar( $value ) ) {
                return null;
            }
            $value = trim( (string) $value );
            if ( $value === '' || strlen( $value ) > 40 || !preg_match( '/^(?:\\d+(?:\\.\\d*)?|\\.\\d+)$/D', $value ) ) {
                return null;
            }
            list( $whole, $fraction ) = array_pad( explode( '.', $value, 2 ), 2, '' );
            $whole = ltrim( $whole, '0' );
            $whole = ( $whole === '' ? '0' : $whole );
            $fraction = rtrim( $fraction, '0' );
            $normal = ( $fraction === '' ? $whole : $whole . '.' . $fraction );
            $float = (float) $normal;
            return ( is_finite( $float ) && $float >= 0 ? $normal : null );
        }

        private function spp_bulk_append_percentage_exceeds_hundred( string $value ) : bool {
            list( $whole, $fraction ) = array_pad( explode( '.', $value, 2 ), 2, '' );
            $whole = ltrim( $whole, '0' );
            $whole = ( $whole === '' ? '0' : $whole );
            if ( strlen( $whole ) > 3 || strlen( $whole ) === 3 && strcmp( $whole, '100' ) > 0 ) {
                return true;
            }
            return $whole === '100' && trim( $fraction, '0' ) !== '';
        }

        /** Verify the account is still in the selected-mode catalog and not inactive. */
        private function spp_bulk_append_account_error( string $account_id ) : string {
            $mode = $this->active_stripe_mode();
            $accounts = apply_filters( 'spp_get_stored_accounts', $this->get_stored_accounts( $mode ), 'bulk_editor' );
            $found = false;
            foreach ( ( is_array( $accounts ) ? $accounts : array() ) as $account ) {
                $candidate = ( is_array( $account ) ? $account['bsd_account_id'] ?? '' : (( is_object( $account ) ? $account->bsd_account_id ?? '' : '' )) );
                if ( trim( (string) $candidate ) === $account_id ) {
                    $found = true;
                    break;
                }
            }
            if ( !$found ) {
                return __( 'That connected account is no longer available in the store\'s active Stripe mode. Sync accounts, then try again.', 'bsd-woo-stripe-connect-split-pay' );
            }
            if ( $this->spp_is_new_unpaired_recipient( $account_id, '', $mode ) ) {
                return __( 'That connected account is not safely paired to the store\'s active Stripe mode. Pair or sync the account, then try again.', 'bsd-woo-stripe-connect-split-pay' );
            }
            if ( !class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ) {
                return __( 'Split Pay could not verify that connected account. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' );
            }
            if ( \SplitPay\Core\ReadinessEvaluator::recipientCapability( $account_id, $mode ) === 'inactive' ) {
                return __( 'That connected account cannot receive transfers right now. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' );
            }
            return '';
        }

        /**
         * Read one completed connected-identity snapshot without nesting the product
         * advisory lock. Identity writers own the platform lock and advance their
         * generation before changing any pair state, so winning and releasing that
         * lock proves the returned generation represents a completed mutation.
         *
         * @return array{generation:string,error:string}
         */
        private function spp_bulk_append_identity_snapshot( string $account_id ) : array {
            if ( !class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) || !function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_acquire' ) || !function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_release' ) || !spp_platform_state_lock_acquire() ) {
                return array(
                    'generation' => '',
                    'error'      => __( 'Another connected-account update is still running. Try again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            try {
                if ( function_exists( __NAMESPACE__ . '\\spp_refresh_identity_option_cache' ) ) {
                    spp_refresh_identity_option_cache();
                }
                $generation = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();
                $error = $this->spp_bulk_append_account_error( $account_id );
            } catch ( \Throwable $exception ) {
                $generation = '';
                $error = __( 'Split Pay could not verify the connected-account list. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' );
            } finally {
                spp_platform_state_lock_release();
            }
            return array(
                'generation' => $generation,
                'error'      => $error,
            );
        }

        /** Build a complete, provider-free plan before any product meta is changed. */
        private function spp_bulk_append_build_plan( array $targets, array $rule ) : array {
            $items = array();
            $seen = array();
            $counts = array(
                'selected'        => 0,
                'simple'          => 0,
                'variation'       => 0,
                'append'          => 0,
                'already_present' => 0,
                'conflict'        => 0,
                'blocked'         => 0,
            );
            $before_rows = 0;
            $after_rows = 0;
            $mode = $this->active_stripe_mode();
            $resolver = ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ? new \SplitPay\Core\ConnectedAccounts() : null );
            $resolved_ids = array();
            $resolve_id = static function ( string $stored_id ) use($resolver, $mode, &$resolved_ids) : string {
                $stored_id = trim( $stored_id );
                if ( $stored_id === '' ) {
                    return '';
                }
                if ( array_key_exists( $stored_id, $resolved_ids ) ) {
                    return $resolved_ids[$stored_id];
                }
                if ( !is_object( $resolver ) ) {
                    $resolved_ids[$stored_id] = '';
                    return '';
                }
                try {
                    $result = $resolver->resolveAccountIdForVendor( $stored_id, $mode );
                    $id = trim( (string) ($result['id'] ?? '') );
                } catch ( \Throwable $error ) {
                    $id = '';
                }
                $resolved_ids[$stored_id] = $id;
                return $id;
            };
            $selected_effective_id = $resolve_id( (string) ($rule['account_id'] ?? '') );
            $has_global_product_rule = $this->spp_bulk_append_has_global_product_rule();
            foreach ( $targets as $target ) {
                $id = ( is_array( $target ) ? absint( $target['id'] ?? 0 ) : 0 );
                $type = ( is_array( $target ) ? sanitize_key( (string) ($target['type'] ?? '') ) : '' );
                if ( $id <= 0 || isset( $seen[$id] ) ) {
                    continue;
                }
                $seen[$id] = true;
                ++$counts['selected'];
                $state = $this->spp_bulk_append_read_state( $id, $type, $has_global_product_rule );
                if ( !empty( $state['error'] ) ) {
                    ++$counts['blocked'];
                    if ( isset( $state['product_type'] ) && isset( $counts[$state['product_type']] ) ) {
                        ++$counts[$state['product_type']];
                    }
                    $blocked_rows = ( array_key_exists( 'before_rows', $state ) ? $state['before_rows'] : null );
                    if ( is_int( $blocked_rows ) ) {
                        $before_rows += $blocked_rows;
                        $after_rows += $blocked_rows;
                    }
                    $items[] = array(
                        'id'          => $id,
                        'type'        => $type,
                        'title'       => $state['title'] ?? '#' . $id,
                        'status'      => 'blocked',
                        'message'     => $state['error'],
                        'before_rows' => $blocked_rows,
                        'after_rows'  => $blocked_rows,
                        'fingerprint' => '',
                        'mergeable'   => false,
                    );
                    continue;
                }
                ++$counts[$state['product_type']];
                $placeholder_slots = ( isset( $state['placeholder_slots'] ) && is_array( $state['placeholder_slots'] ) ? $state['placeholder_slots'] : array() );
                $before = max( 0, count( $state['values']['accounts'] ) - count( $placeholder_slots ) );
                $matches = array();
                $identity_unresolved = $selected_effective_id === '';
                foreach ( $state['values']['accounts'] as $slot => $existing_account ) {
                    if ( !is_scalar( $existing_account ) || in_array( trim( (string) $existing_account ), array('', '0'), true ) ) {
                        continue;
                    }
                    $existing_effective_id = $resolve_id( (string) $existing_account );
                    if ( $existing_effective_id === '' ) {
                        $identity_unresolved = true;
                        break;
                    }
                    if ( $existing_effective_id === $selected_effective_id ) {
                        $matches[] = $slot;
                    }
                }
                if ( $identity_unresolved ) {
                    ++$counts['blocked'];
                    $before_rows += $before;
                    $after_rows += $before;
                    $items[] = array(
                        'id'           => $id,
                        'type'         => $type,
                        'product_type' => $state['product_type'],
                        'title'        => $state['title'],
                        'status'       => 'blocked',
                        'message'      => __( 'An existing recipient could not be matched safely to the store\'s active Stripe mode. Sync or pair the accounts before appending.', 'bsd-woo-stripe-connect-split-pay' ),
                        'before_rows'  => $before,
                        'after_rows'   => $before,
                        'fingerprint'  => '',
                        'mergeable'    => false,
                    );
                    continue;
                }
                $status = 'append';
                $message = __( 'A new recipient row will be added.', 'bsd-woo-stripe-connect-split-pay' );
                $mergeable = true;
                $after = $before + 1;
                if ( !empty( $matches ) ) {
                    $identical = false;
                    foreach ( $matches as $slot ) {
                        if ( $this->spp_bulk_append_existing_row_matches( $state, $slot, $rule ) ) {
                            $identical = true;
                            break;
                        }
                    }
                    if ( $identical && count( $matches ) === 1 ) {
                        $status = 'already_present';
                        $message = __( 'This exact recipient row is already present; it will not be duplicated.', 'bsd-woo-stripe-connect-split-pay' );
                    } else {
                        $status = 'conflict';
                        $mergeable = count( $matches ) === 1;
                        $message = ( $mergeable ? __( 'This recipient already has different settings. Choose Merge or Skip.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'This recipient appears in more than one existing row. It can be skipped, but Split Pay will not guess which row to merge.', 'bsd-woo-stripe-connect-split-pay' ) );
                    }
                    $after = $before;
                }
                ++$counts[$status];
                $before_rows += $before;
                $after_rows += $after;
                $items[] = array(
                    'id'           => $id,
                    'type'         => $type,
                    'product_type' => $state['product_type'],
                    'title'        => $state['title'],
                    'status'       => $status,
                    'message'      => $message,
                    'before_rows'  => $before,
                    'after_rows'   => $after,
                    'fingerprint'  => $state['fingerprint'],
                    'mergeable'    => $mergeable,
                    'matches'      => $matches,
                    'state'        => $state,
                );
            }
            return array(
                'items'       => $items,
                'counts'      => $counts,
                'before_rows' => $before_rows,
                'after_rows'  => $after_rows,
            );
        }

        /** Read all eight parallel arrays without reindexing or sanitizing stored rows. */
        private function spp_bulk_append_read_state( int $id, string $submitted_type, bool $block_global_fallback = false ) : array {
            $post = get_post( $id );
            $title = ( is_object( $post ) && isset( $post->post_title ) && (string) $post->post_title !== '' ? (string) $post->post_title : '#' . $id );
            if ( !is_object( $post ) ) {
                return array(
                    'error' => __( 'This product no longer exists.', 'bsd-woo-stripe-connect-split-pay' ),
                    'title' => $title,
                );
            }
            $post_type = (string) ($post->post_type ?? '');
            $product_type = '';
            if ( $post_type === 'product' && $submitted_type === 'simple' ) {
                $product = ( function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null );
                if ( !is_object( $product ) || !method_exists( $product, 'is_type' ) || !$product->is_type( 'simple' ) ) {
                    return array(
                        'error' => __( 'Only simple WooCommerce products can be selected here.', 'bsd-woo-stripe-connect-split-pay' ),
                        'title' => $title,
                    );
                }
                $product_type = 'simple';
            } elseif ( $post_type === 'product_variation' && $submitted_type === 'variable' ) {
                $product = ( function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null );
                if ( !is_object( $product ) || !method_exists( $product, 'is_type' ) || !$product->is_type( 'variation' ) ) {
                    return array(
                        'error' => __( 'This WooCommerce variation is no longer available.', 'bsd-woo-stripe-connect-split-pay' ),
                        'title' => $title,
                    );
                }
                $product_type = 'variation';
            } else {
                return array(
                    'error' => __( 'Only simple WooCommerce products and displayed variations can receive this append.', 'bsd-woo-stripe-connect-split-pay' ),
                    'title' => $title,
                );
            }
            $raw_accounts = get_post_meta( $id, '_bsd_spscwt_product_connected_account', true );
            $blocked_context = array(
                'title'        => $title,
                'product_type' => $product_type,
                'before_rows'  => ( is_array( $raw_accounts ) ? count( $raw_accounts ) : null ),
            );
            $inherited_source = $this->spp_bulk_append_inherited_source_id(
                $id,
                $product_type,
                $post,
                $raw_accounts
            );
            if ( $inherited_source !== 0 ) {
                return array_merge( $blocked_context, array(
                    'error' => __( 'This row currently inherits its Split Pay recipients. Add an explicit split to it first so appending cannot replace the inherited recipients.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            if ( $block_global_fallback && !$this->spp_bulk_append_accounts_have_runtime_value( $raw_accounts ) ) {
                return array_merge( $blocked_context, array(
                    'error' => __( 'This row currently uses a store-wide product split. Add explicit product recipients first so appending cannot replace that existing split.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $meta_keys = array(
                'accounts'               => '_bsd_spscwt_product_connected_account',
                'transfer_types'         => '_bsd_spscwt_product_type',
                'transfer_percentages'   => '_stripe_connect_split_pay_transfer_percentage',
                'transfer_amounts'       => '_bsd_spscwt_product_amount',
                'shipping_types'         => '_bsd_spscwt_shipping_type',
                'shipping_percentages'   => '_bsd_prod_shipping_percentage',
                'shipping_amount_modern' => '_bsd_spscwt_shipping_amount',
                'shipping_amount_legacy' => '_bsd_prod_shipping_amount',
            );
            $values = $exists = array();
            foreach ( $meta_keys as $logical => $meta_key ) {
                $exists[$logical] = ( function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $id, $meta_key ) : get_post_meta( $id, $meta_key, true ) !== '' );
                $value = get_post_meta( $id, $meta_key, true );
                if ( $value === '' || $value === null ) {
                    $value = array();
                }
                if ( !is_array( $value ) ) {
                    return array_merge( $blocked_context, array(
                        'error' => __( 'This product has malformed Split Pay rows. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                    ) );
                }
                foreach ( array_keys( $value ) as $slot ) {
                    if ( !is_int( $slot ) || $slot < 0 || $slot >= PHP_INT_MAX ) {
                        return array_merge( $blocked_context, array(
                            'error' => __( 'This product has malformed Split Pay row keys. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                    }
                }
                foreach ( $value as $stored_value ) {
                    if ( !is_scalar( $stored_value ) && $stored_value !== null ) {
                        return array_merge( $blocked_context, array(
                            'error' => __( 'This product has malformed Split Pay row values. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                    }
                }
                $values[$logical] = $value;
            }
            foreach ( $values['accounts'] as $account ) {
                if ( !is_scalar( $account ) ) {
                    return array_merge( $blocked_context, array(
                        'error' => __( 'This product has a malformed recipient row. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ),
                    ) );
                }
            }
            $state = array(
                'id'             => $id,
                'submitted_type' => $submitted_type,
                'product_type'   => $product_type,
                'title'          => $title,
                'meta_keys'      => $meta_keys,
                'values'         => $values,
                'exists'         => $exists,
            );
            $state['placeholder_slots'] = array();
            foreach ( $values['accounts'] as $slot => $account ) {
                if ( is_scalar( $account ) && in_array( trim( (string) $account ), array('', '0'), true ) ) {
                    $state['placeholder_slots'][] = $slot;
                }
            }
            $state['fingerprint'] = $this->spp_bulk_append_state_fingerprint( $state );
            return $state;
        }

        /** Whether a positive store-wide subtotal rule currently pays product lines. */
        private function spp_bulk_append_has_global_product_rule() : bool {
            // Sequential global rows intentionally operate on all merchandise lines,
            // including lines that also have product recipients. Only gross-mode global
            // subtotal rows are suppressed when the first explicit product row is added.
            if ( $this->spp_bulk_append_sequential_globals_enabled() ) {
                return false;
            }
            if ( !class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
                return true;
            }
            try {
                $rows = ( new \SplitPay\Core\ConnectedAccounts() )->getGlobalAccounts();
            } catch ( \Throwable $error ) {
                return true;
            }
            if ( !is_array( $rows ) ) {
                return true;
            }
            foreach ( $rows as $row ) {
                if ( !is_array( $row ) ) {
                    continue;
                }
                $account = trim( (string) ($row['bsd_connected_account_id'] ?? '') );
                $type = (string) ($row['bsd_spscwt_type'] ?? '');
                $value = $row['bsd_spscwt_percentage_amount'] ?? null;
                if ( $account !== '' && in_array( $type, array('percentage', 'amount'), true ) && is_numeric( $value ) && is_finite( (float) $value ) && (float) $value > 0 ) {
                    return true;
                }
            }
            return false;
        }

        /** Mirror TransferEngine's licensed sequential opt-in without touching money paths. */
        protected function spp_bulk_append_sequential_globals_enabled() : bool {
            return $this->spp_settings_checkboxes_writable() && get_option( 'spp_sequential_global_splits', '0' ) === '1';
        }

        /** Return the effective fallback source that an append would otherwise replace. */
        private function spp_bulk_append_inherited_source_id(
            int $id,
            string $product_type,
            $post,
            $raw_accounts
        ) : int {
            if ( $this->spp_bulk_append_accounts_have_runtime_value( $raw_accounts ) ) {
                return 0;
            }
            if ( $product_type === 'variation' ) {
                $parent_id = ( is_object( $post ) ? (int) ($post->post_parent ?? 0) : 0 );
                if ( $parent_id > 0 && $this->spp_bulk_append_accounts_have_runtime_value( $this->spp_bulk_append_fresh_accounts( $parent_id ) ) ) {
                    return $parent_id;
                }
            }
            $adapter = '\\SplitPay\\Integrations\\WooCommerce\\Adapters\\WCOrderAdapter';
            if ( !class_exists( $adapter ) || !method_exists( $adapter, 'resolveMetaSourceId' ) ) {
                return -1;
            }
            $element_type = ( $product_type === 'variation' ? 'product_variation' : 'product' );
            try {
                $source_id = (int) $adapter::resolveMetaSourceId( $id, $element_type );
            } catch ( \Throwable $error ) {
                return -1;
            }
            if ( $source_id <= 0 || $source_id === $id ) {
                return 0;
            }
            if ( $this->spp_bulk_append_accounts_have_runtime_value( $this->spp_bulk_append_fresh_accounts( $source_id ) ) ) {
                return $source_id;
            }
            if ( $product_type === 'variation' ) {
                $source_post = get_post( $source_id );
                $source_parent = ( is_object( $source_post ) ? (int) ($source_post->post_parent ?? 0) : 0 );
                if ( $source_parent > 0 && $this->spp_bulk_append_accounts_have_runtime_value( $this->spp_bulk_append_fresh_accounts( $source_parent ) ) ) {
                    return $source_parent;
                }
            }
            return 0;
        }

        /** Fresh account-array read for any parent or translated inheritance source. */
        private function spp_bulk_append_fresh_accounts( int $id ) {
            if ( $id <= 0 ) {
                return array();
            }
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( $id, 'post_meta' );
            }
            return get_post_meta( $id, '_bsd_spscwt_product_connected_account', true );
        }

        /** Match checkout's default array_filter() test for an explicit recipient. */
        private function spp_bulk_append_accounts_have_runtime_value( $accounts ) : bool {
            return !empty( array_filter( (array) $accounts ) );
        }

        private function spp_bulk_append_state_fingerprint( array $state ) : string {
            return hash( 'sha256', serialize( array(
                $state['id'],
                $state['product_type'],
                $state['meta_keys'],
                $state['values'],
                $state['exists']
            ) ) );
        }

        /** Compare effective runtime values, including the variation shipping fallback. */
        private function spp_bulk_append_existing_row_matches( array $state, $slot, array $rule ) : bool {
            $values = $state['values'];
            $type = (string) ($values['transfer_types'][$slot] ?? '');
            $ship = (string) ($values['shipping_types'][$slot] ?? '');
            $ship = ( $ship === 'none' ? '' : $ship );
            $legacy_nonempty = $this->spp_bulk_append_array_has_value( $values['shipping_amount_legacy'] );
            $ship_amounts = ( $state['product_type'] === 'variation' && $legacy_nonempty ? $values['shipping_amount_legacy'] : $values['shipping_amount_modern'] );
            $transfer_value = ( $type === 'percentage' ? $this->spp_bulk_append_decimal( $values['transfer_percentages'][$slot] ?? '' ) : (( $type === 'amount' ? $this->spp_bulk_append_decimal( $values['transfer_amounts'][$slot] ?? '' ) : null )) );
            $shipping_value = ( $ship === '' ? '' : (( $ship === 'percentage' ? $this->spp_bulk_append_decimal( $values['shipping_percentages'][$slot] ?? '' ) : (( $ship === 'amount' ? $this->spp_bulk_append_decimal( $ship_amounts[$slot] ?? '' ) : null )) )) );
            $expected_transfer = ( $rule['transfer_type'] === 'percentage' ? $rule['transfer_percentage'] : $rule['transfer_amount'] );
            $expected_shipping = ( $rule['shipping_type'] === 'percentage' ? $rule['shipping_percentage'] : (( $rule['shipping_type'] === 'amount' ? $rule['shipping_amount'] : '' )) );
            return $type === $rule['transfer_type'] && $transfer_value !== null && $transfer_value === $expected_transfer && $ship === $rule['shipping_type'] && $shipping_value !== null && $shipping_value === $expected_shipping;
        }

        private function spp_bulk_append_array_has_value( array $values ) : bool {
            foreach ( $values as $value ) {
                if ( is_scalar( $value ) && trim( (string) $value ) !== '' ) {
                    return true;
                }
            }
            return false;
        }

        /** Discard any target meta snapshot that predates the shared lock. */
        private function spp_bulk_append_refresh_post_meta_cache( array $targets ) : void {
            if ( !function_exists( 'wp_cache_delete' ) ) {
                return;
            }
            $seen = array();
            foreach ( $targets as $target ) {
                $id = ( is_array( $target ) ? absint( $target['id'] ?? 0 ) : 0 );
                if ( $id > 0 && !isset( $seen[$id] ) ) {
                    wp_cache_delete( $id, 'post_meta' );
                    $seen[$id] = true;
                }
            }
        }

        /** Remove internal state from a preview while returning exact counts/fingerprints. */
        private function spp_bulk_append_public_plan(
            array $plan,
            array $rule,
            string $generation,
            string $identity_generation = ''
        ) : array {
            $public_items = array();
            $fingerprints = array();
            foreach ( $plan['items'] as $item ) {
                $public_items[] = array_diff_key( $item, array_flip( array('state', 'matches') ) );
                if ( !empty( $item['fingerprint'] ) ) {
                    $fingerprints[(string) $item['id']] = $item['fingerprint'];
                }
            }
            $targets = array_map( static function ( array $item ) : array {
                return array(
                    'id'   => (int) $item['id'],
                    'type' => (string) $item['type'],
                );
            }, $plan['items'] );
            return array(
                'items'               => $public_items,
                'counts'              => $plan['counts'],
                'before_rows'         => $plan['before_rows'],
                'after_rows'          => $plan['after_rows'],
                'fingerprints'        => $fingerprints,
                'generation'          => $generation,
                'identity_generation' => $identity_generation,
                'preview_token'       => $this->spp_bulk_append_preview_token(
                    $targets,
                    $rule,
                    $fingerprints,
                    $generation,
                    $identity_generation
                ),
            );
        }

        private function spp_bulk_append_preview_token(
            array $targets,
            array $rule,
            array $fingerprints,
            string $generation,
            string $identity_generation = ''
        ) : string {
            $canonical_targets = array();
            foreach ( $targets as $target ) {
                if ( is_array( $target ) ) {
                    $canonical_targets[] = array(
                        'id'   => absint( $target['id'] ?? 0 ),
                        'type' => sanitize_key( (string) ($target['type'] ?? '') ),
                    );
                }
            }
            return hash( 'sha256', serialize( array(
                $canonical_targets,
                $rule,
                $fingerprints,
                $generation,
                $identity_generation
            ) ) );
        }

        /** Apply a fully preflighted plan, rolling every touched product back on failure. */
        private function spp_bulk_append_apply_plan(
            array $plan,
            array $rule,
            string $resolution,
            array $fingerprints,
            string $preview_generation,
            string $reserved_generation = '',
            ?string $identity_generation = null
        ) : array {
            if ( empty( $plan['counts']['selected'] ) ) {
                return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'Select at least one valid WooCommerce product or variation.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            if ( !empty( $plan['counts']['blocked'] ) ) {
                return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'At least one selected row is not safe to update. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            if ( !empty( $plan['counts']['conflict'] ) && !in_array( $resolution, array('merge', 'skip'), true ) ) {
                return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'Choose Merge or Skip for the existing recipient rows.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $operations = array();
            foreach ( $plan['items'] as $item ) {
                $expected = ( isset( $fingerprints[(string) $item['id']] ) ? (string) $fingerprints[(string) $item['id']] : '' );
                if ( $expected === '' ) {
                    return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'Preview these rows again before applying the append.', 'bsd-woo-stripe-connect-split-pay' ) );
                }
                if ( !hash_equals( $expected, (string) $item['fingerprint'] ) && $item['status'] !== 'already_present' ) {
                    return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'One of these products changed after the preview. Preview again; nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ) );
                }
                if ( $item['status'] === 'conflict' && $resolution === 'merge' && empty( $item['mergeable'] ) ) {
                    return $this->spp_bulk_append_abort_reserved( $reserved_generation, __( 'A product has multiple rows for this recipient, so Split Pay cannot merge it automatically. Choose Skip or edit that product directly.', 'bsd-woo-stripe-connect-split-pay' ) );
                }
                if ( $item['status'] === 'append' || $item['status'] === 'conflict' && $resolution === 'merge' ) {
                    $operations[] = array(
                        'before' => $item['state'],
                        'after'  => $this->spp_bulk_append_mutated_state( $item, $rule ),
                    );
                }
            }
            $writing_generation = $reserved_generation;
            if ( $writing_generation === '' && !empty( $operations ) ) {
                $writing_generation = $this->spp_bulk_product_settings_generation_reserve( $preview_generation );
                if ( $writing_generation === '' ) {
                    return array(
                        'success' => false,
                        'message' => __( 'Split Pay could not safely reserve this append. Nothing was changed; reload the results and try again.', 'bsd-woo-stripe-connect-split-pay' ),
                    );
                }
            }
            $written = array();
            foreach ( $operations as $operation ) {
                try {
                    $before_journal = $this->spp_bulk_append_journal_state( $operation['before'] );
                    $write_verified = is_array( $before_journal ) && function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_post_meta_preimage' ) && spp_product_settings_journal_post_meta_preimage( (int) $operation['before']['id'], $before_journal ) && $this->spp_bulk_append_write_state( $operation['after'] );
                } catch ( \Throwable $error ) {
                    $write_verified = false;
                }
                if ( !$write_verified ) {
                    $generation_finalized = $writing_generation !== '' && $this->spp_bulk_product_settings_generation_abort( $writing_generation ) !== '';
                    $rollback_verified = $generation_finalized;
                    return array(
                        'success'           => false,
                        'rollback_verified' => $rollback_verified,
                        'message'           => ( $rollback_verified && $generation_finalized ? __( 'WordPress could not save every selected product, so the append was rolled back.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'WordPress could not save or fully restore every selected product. Review the selected products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ) ),
                    );
                }
                $written[] = $operation['before'];
            }
            if ( $identity_generation !== null && !hash_equals( $identity_generation, \SplitPay\Core\ConnectedAccounts::identityMutationGeneration() ) ) {
                $generation_finalized = $writing_generation !== '' && $this->spp_bulk_product_settings_generation_abort( $writing_generation ) !== '';
                $rollback_verified = $generation_finalized;
                return array(
                    'success'           => false,
                    'rollback_verified' => $rollback_verified,
                    'message'           => ( $rollback_verified && $generation_finalized ? __( 'The connected-account list changed, so the append was rolled back. Preview again.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'The account list changed and Split Pay could not fully verify restoration. Review the selected products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ) ),
                );
            }
            if ( $writing_generation !== '' && $this->spp_bulk_product_settings_generation_finalize( $writing_generation ) === '' ) {
                return array(
                    'success' => false,
                    'message' => __( 'The recipient rows may have been saved, but Split Pay could not verify the completed update. Review the selected products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            return array(
                'success'         => true,
                'message'         => sprintf(
                    /* translators: 1: rows written, 2: already present, 3: conflicts skipped. */
                    __( 'Done. %1$d row(s) updated, %2$d already present, %3$d skipped.', 'bsd-woo-stripe-connect-split-pay' ),
                    count( $operations ),
                    (int) $plan['counts']['already_present'],
                    ( $resolution === 'skip' ? (int) $plan['counts']['conflict'] : 0 )
                ),
                'updated'         => count( $operations ),
                'already_present' => (int) $plan['counts']['already_present'],
                'skipped'         => ( $resolution === 'skip' ? (int) $plan['counts']['conflict'] : 0 ),
            );
        }

        /** Finalize a pre-reserved generation when validation failed before writes. */
        private function spp_bulk_append_abort_reserved( string $writing_generation, string $message ) : array {
            if ( $writing_generation === '' ) {
                return array(
                    'success' => false,
                    'message' => $message,
                );
            }
            if ( $this->spp_bulk_product_settings_generation_finalize( $writing_generation ) !== '' ) {
                return array(
                    'success' => false,
                    'message' => $message,
                );
            }
            return array(
                'success' => false,
                'message' => __( 'Split Pay could not verify the product-settings state. Review the selected products before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ),
            );
        }

        /** Copy the raw arrays, then append or merge exactly one slot. */
        private function spp_bulk_append_mutated_state( array $item, array $rule ) : array {
            $state = $item['state'];
            $values = $state['values'];
            if ( $item['status'] === 'append' ) {
                $placeholder_slots = ( isset( $state['placeholder_slots'] ) && is_array( $state['placeholder_slots'] ) ? $state['placeholder_slots'] : array() );
                if ( !empty( $placeholder_slots ) ) {
                    $slot = reset( $placeholder_slots );
                    foreach ( $placeholder_slots as $placeholder_slot ) {
                        foreach ( $values as &$array ) {
                            unset($array[$placeholder_slot]);
                        }
                        unset($array);
                    }
                } else {
                    $slot = -1;
                    foreach ( $values as $array ) {
                        foreach ( array_keys( $array ) as $key ) {
                            $slot = max( $slot, (int) $key );
                        }
                    }
                    ++$slot;
                }
            } else {
                $slot = reset( $item['matches'] );
            }
            $legacy_nonempty = $this->spp_bulk_append_array_has_value( $values['shipping_amount_legacy'] );
            $modern_nonempty = $this->spp_bulk_append_array_has_value( $values['shipping_amount_modern'] );
            if ( $item['status'] === 'append' ) {
                $values['accounts'][$slot] = $rule['account_id'];
            }
            $values['transfer_types'][$slot] = $rule['transfer_type'];
            $values['transfer_percentages'][$slot] = $rule['transfer_percentage'];
            $values['transfer_amounts'][$slot] = $rule['transfer_amount'];
            $values['shipping_types'][$slot] = $rule['shipping_type'];
            $values['shipping_percentages'][$slot] = $rule['shipping_percentage'];
            if ( $state['product_type'] === 'variation' && !$legacy_nonempty && $modern_nonempty ) {
                // Keep the modern array authoritative. A first nonblank legacy value
                // would switch the entire variation to the legacy array at checkout.
                $values['shipping_amount_modern'][$slot] = $rule['shipping_amount'];
                $values['shipping_amount_legacy'][$slot] = '';
            } else {
                $values['shipping_amount_modern'][$slot] = $rule['shipping_amount'];
                if ( $state['product_type'] === 'variation' ) {
                    $values['shipping_amount_legacy'][$slot] = $rule['shipping_amount'];
                    if ( $legacy_nonempty && !$this->spp_bulk_append_array_has_value( $values['shipping_amount_legacy'] ) ) {
                        // Keep the legacy array authoritative when an explicit merge
                        // removes its last active fixed amount. The zero is inactive for
                        // a percentage/none row but prevents stale modern values in other
                        // slots from suddenly becoming effective at checkout.
                        $values['shipping_amount_legacy'][$slot] = '0';
                    }
                }
            }
            $state['values'] = $values;
            foreach ( array_keys( $values ) as $logical ) {
                if ( $logical !== 'shipping_amount_legacy' || $state['product_type'] === 'variation' ) {
                    $state['exists'][$logical] = true;
                }
            }
            $state['fingerprint'] = $this->spp_bulk_append_state_fingerprint( $state );
            return $state;
        }

        /** Write one state and verify an exact readback before moving to the next row. */
        private function spp_bulk_append_write_state( array $state ) : bool {
            foreach ( $state['meta_keys'] as $logical => $meta_key ) {
                if ( $logical === 'shipping_amount_legacy' && $state['product_type'] !== 'variation' ) {
                    continue;
                }
                $value = ( function_exists( 'wp_slash' ) ? wp_slash( $state['values'][$logical] ) : $state['values'][$logical] );
                update_post_meta( $state['id'], $meta_key, $value );
            }
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( (int) $state['id'], 'post_meta' );
            }
            $readback = $this->spp_bulk_append_read_state( (int) $state['id'], (string) $state['submitted_type'] );
            $journal_state = $this->spp_bulk_append_journal_state( $state );
            return empty( $readback['error'] ) && hash_equals( $state['fingerprint'], $readback['fingerprint'] ) && is_array( $journal_state ) && function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_post_meta_postimage' ) && spp_product_settings_journal_post_meta_postimage( (int) $state['id'], $journal_state );
        }

        /** Convert one append tuple into the exact post-meta keys it can mutate. */
        private function spp_bulk_append_journal_state( array $state ) {
            if ( empty( $state['id'] ) || !isset( $state['meta_keys'], $state['values'], $state['exists'] ) || !is_array( $state['meta_keys'] ) || !is_array( $state['values'] ) || !is_array( $state['exists'] ) ) {
                return false;
            }
            $journal_state = array();
            foreach ( $state['meta_keys'] as $logical => $meta_key ) {
                if ( 'shipping_amount_legacy' === $logical && 'variation' !== ($state['product_type'] ?? '') ) {
                    continue;
                }
                if ( !is_string( $meta_key ) || '' === $meta_key || !array_key_exists( $logical, $state['values'] ) || !array_key_exists( $logical, $state['exists'] ) ) {
                    return false;
                }
                $journal_state[$meta_key] = array(
                    'exists' => (bool) $state['exists'][$logical],
                    'value'  => $state['values'][$logical],
                );
            }
            ksort( $journal_state, SORT_STRING );
            return $journal_state;
        }

        /** Restore every touched key, then prove the complete pre-request state. */
        private function spp_bulk_append_restore_states( array $states ) : bool {
            $restore_clean = true;
            foreach ( $states as $state ) {
                foreach ( $state['meta_keys'] as $logical => $meta_key ) {
                    if ( $logical === 'shipping_amount_legacy' && $state['product_type'] !== 'variation' ) {
                        continue;
                    }
                    try {
                        if ( !empty( $state['exists'][$logical] ) ) {
                            $value = ( function_exists( 'wp_slash' ) ? wp_slash( $state['values'][$logical] ) : $state['values'][$logical] );
                            update_post_meta( $state['id'], $meta_key, $value );
                        } else {
                            delete_post_meta( $state['id'], $meta_key );
                        }
                    } catch ( \Throwable $error ) {
                        $restore_clean = false;
                    }
                }
            }
            foreach ( $states as $state ) {
                try {
                    if ( function_exists( 'wp_cache_delete' ) ) {
                        wp_cache_delete( (int) $state['id'], 'post_meta' );
                    }
                    $readback = $this->spp_bulk_append_read_state( (int) $state['id'], (string) $state['submitted_type'] );
                    if ( !empty( $readback['error'] ) || !hash_equals( (string) $state['fingerprint'], (string) $readback['fingerprint'] ) ) {
                        $restore_clean = false;
                    }
                } catch ( \Throwable $error ) {
                    $restore_clean = false;
                }
            }
            return $restore_clean;
        }

        /**
         * Persist ONE bulk-editor row.
         *
         * Extracted from save_product_bulk_edit_data() so the per-row gating /
         * persistence is unit-testable without a `php://input` stream (the AJAX
         * handler still loops and calls this for every submitted product row).
         *
         * sc-7202 (defect #10) — value-only edits must persist:
         * The old code gated the ENTIRE per-row save on a non-empty
         * `connected_account` in the SUBMISSION. So a merchant who edited only the
         * transfer % / shipping for a product (without re-picking the vendor), or
         * whose vendor select posted '' because it was mode-filtered out of the
         * dropdown, lost those numeric edits entirely — the row was skipped.
         *
         * Now: when the submitted vendor list is empty we FALL BACK to the product's
         * already-saved vendor (if any) and persist the submitted %/amount/shipping
         * edits against it. This never wipes an existing vendor (an empty submission
         * can only PRESERVE the stored vendor, never clear it), and the normal
         * vendor-set path is unchanged (a non-empty submitted vendor still wins). The
         * pre-existing wrong-mode preservation guard is retained verbatim.
         *
         * @param array $dk One decoded bulk-editor row.
         */
        private function spp_persist_bulk_edit_row( array $dk ) {
            $prod_id = $dk['product_id'];
            $product_type = ( isset( $dk['product_type'] ) ? $dk['product_type'] : '' );
            $spp_shipping_amount_submitted = array_key_exists( 'shipping_transfer_amount', $dk );
            // Normalise the submitted account list (may be absent / [''] when the
            // vendor select was mode-filtered, or when only numbers were edited).
            $submitted_accounts = ( isset( $dk['connected_account'] ) && is_array( $dk['connected_account'] ) ? $dk['connected_account'] : array() );
            $prod_valid_connected_account = array();
            foreach ( $submitted_accounts as $dkk => $dvv ) {
                $dk['transfer_type'][$dkk] = sanitize_text_field( ( isset( $dk['transfer_type'][$dkk] ) ? $dk['transfer_type'][$dkk] : '' ) );
                $dk['transfer_type_percentage'][$dkk] = sanitize_text_field( ( isset( $dk['transfer_type_percentage'][$dkk] ) ? $dk['transfer_type_percentage'][$dkk] : '' ) );
                $dk['transfer_type_amount'][$dkk] = sanitize_text_field( ( isset( $dk['transfer_type_amount'][$dkk] ) ? $dk['transfer_type_amount'][$dkk] : '' ) );
                /* Shipping */
                $dk['shipping_transfer_type'][$dkk] = sanitize_text_field( ( isset( $dk['shipping_transfer_type'][$dkk] ) ? $dk['shipping_transfer_type'][$dkk] : '' ) );
                $dk['shipping_transfer_percentage'][$dkk] = sanitize_text_field( ( isset( $dk['shipping_transfer_percentage'][$dkk] ) ? $dk['shipping_transfer_percentage'][$dkk] : '' ) );
                $dk['shipping_transfer_amount'][$dkk] = sanitize_text_field( ( isset( $dk['shipping_transfer_amount'][$dkk] ) ? $dk['shipping_transfer_amount'][$dkk] : '' ) );
                $prod_valid_connected_account[$dkk] = sanitize_text_field( $dvv );
            }
            $spp_submitted_nonempty = array_filter( $prod_valid_connected_account, static function ( $v ) {
                return trim( (string) $v ) !== '';
            } );
            // 3.7.5 (data-loss guard): the bulk grid auto-submits EVERY rendered
            // product. A vendor whose Stripe mode != the store's active mode is
            // filtered out of its dropdown, so that select posts ''. Without this
            // guard the update below would overwrite the saved mapping with [''] and
            // silently wipe the vendor (the sc-7201 class). If the submitted vendor
            // list is effectively empty but the product already has a saved vendor
            // that is merely the WRONG MODE (filtered out, not user-cleared), skip
            // this product. An intentional clear of an in-mode vendor still works:
            // its mode matches the store, so this guard no-ops.
            if ( empty( $spp_submitted_nonempty ) ) {
                $spp_existing_accts = get_post_meta( $prod_id, '_bsd_spscwt_product_connected_account', true );
                if ( is_array( $spp_existing_accts ) && !empty( array_filter( $spp_existing_accts, static function ( $v ) {
                    return trim( (string) $v ) !== '';
                } ) ) ) {
                    $spp_store_mode = ( class_exists( '\\SplitPay\\Core\\TransferLogger' ) ? \SplitPay\Core\TransferLogger::resolveStripeMode() : '' );
                    $spp_ca_guard = new \SplitPay\Core\ConnectedAccounts();
                    foreach ( $spp_existing_accts as $spp_existing_acct ) {
                        $spp_existing_acct = trim( (string) $spp_existing_acct );
                        if ( $spp_existing_acct === '' ) {
                            continue;
                        }
                        $spp_existing_mode = $spp_ca_guard->getAccountMode( $spp_existing_acct );
                        if ( $spp_existing_mode !== '' && $spp_store_mode !== '' && $spp_existing_mode !== $spp_store_mode ) {
                            // Saved vendor is wrong-mode → the grid filtered it out, the
                            // user didn't clear it → preserve it (and skip the row, since
                            // we cannot re-key the submitted numbers to a hidden vendor).
                            return;
                        }
                    }
                    // sc-7202: the submitted vendor list is empty but the product HAS a
                    // saved (in-mode) vendor — this is a value-only edit (the merchant
                    // changed just the % / shipping). Re-use the saved vendor so the
                    // numeric edits below persist against it instead of being dropped.
                    // This can only PRESERVE the existing vendor, never wipe it.
                    $prod_valid_connected_account = array();
                    $reindex = 0;
                    foreach ( $spp_existing_accts as $spp_existing_acct ) {
                        $spp_existing_acct = trim( (string) $spp_existing_acct );
                        if ( $spp_existing_acct === '' ) {
                            continue;
                        }
                        $prod_valid_connected_account[$reindex] = $spp_existing_acct;
                        // Carry through whatever numeric values the row submitted for this
                        // slot (default to '' so the parallel meta arrays stay key-aligned).
                        $dk['transfer_type'][$reindex] = ( isset( $dk['transfer_type'][$reindex] ) ? sanitize_text_field( $dk['transfer_type'][$reindex] ) : '' );
                        $dk['transfer_type_percentage'][$reindex] = ( isset( $dk['transfer_type_percentage'][$reindex] ) ? sanitize_text_field( $dk['transfer_type_percentage'][$reindex] ) : '' );
                        $dk['transfer_type_amount'][$reindex] = ( isset( $dk['transfer_type_amount'][$reindex] ) ? sanitize_text_field( $dk['transfer_type_amount'][$reindex] ) : '' );
                        $dk['shipping_transfer_type'][$reindex] = ( isset( $dk['shipping_transfer_type'][$reindex] ) ? sanitize_text_field( $dk['shipping_transfer_type'][$reindex] ) : '' );
                        $dk['shipping_transfer_percentage'][$reindex] = ( isset( $dk['shipping_transfer_percentage'][$reindex] ) ? sanitize_text_field( $dk['shipping_transfer_percentage'][$reindex] ) : '' );
                        $dk['shipping_transfer_amount'][$reindex] = ( isset( $dk['shipping_transfer_amount'][$reindex] ) ? sanitize_text_field( $dk['shipping_transfer_amount'][$reindex] ) : '' );
                        $reindex++;
                    }
                } else {
                    // No submitted vendor AND no saved vendor — nothing to attach the
                    // numbers to; there is no row to persist.
                    return;
                }
            }
            $spp_guard_existing = null;
            $spp_guard_mode = $this->active_stripe_mode();
            if ( 'fc_product' === $product_type ) {
                $spp_guard_existing = array();
                try {
                    if ( class_exists( '\\SplitPay\\Integrations\\FluentCart\\Adapters\\FCProductAdapter' ) ) {
                        $spp_fc_adapter = new \SplitPay\Integrations\FluentCart\Adapters\FCProductAdapter();
                        $spp_guard_existing = $spp_fc_adapter->getConnectedAccounts( (int) $prod_id );
                        if ( !$spp_shipping_amount_submitted ) {
                            $spp_existing_shipping = $spp_fc_adapter->getShippingTransferSettings( (int) $prod_id );
                            if ( is_array( $spp_existing_shipping['amounts'] ?? null ) ) {
                                $dk['shipping_transfer_amount'] = $spp_existing_shipping['amounts'];
                            }
                        }
                    }
                    if ( class_exists( '\\SplitPay\\Integrations\\FluentCart\\Gateways\\FCStripeGateway' ) ) {
                        $spp_fc_gateway = new \SplitPay\Integrations\FluentCart\Gateways\FCStripeGateway();
                        $spp_guard_mode = ( $spp_fc_gateway->isTestMode() ? 'test' : 'live' );
                    }
                } catch ( \Throwable $e ) {
                    // Fail closed for definitively inactive new choices. An
                    // unreadable FC route must never be assumed previously saved.
                    $spp_guard_existing = array();
                }
            }
            if ( class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) && \SplitPay\Core\ReadinessEvaluator::hasNewInactiveProductRecipient(
                $prod_valid_connected_account,
                (int) $prod_id,
                $spp_guard_existing,
                $spp_guard_mode
            ) ) {
                return;
            }
            if ( empty( $prod_valid_connected_account ) ) {
                return;
            }
            // Ensure the sibling parallel meta arrays exist for every account key, so
            // update_post_meta never stores a partially-keyed array.
            $spp_meta_keys = array(
                'transfer_type',
                'transfer_type_percentage',
                'transfer_type_amount',
                'shipping_transfer_type',
                'shipping_transfer_percentage',
                'shipping_transfer_amount'
            );
            foreach ( $spp_meta_keys as $spp_meta_key ) {
                if ( !isset( $dk[$spp_meta_key] ) || !is_array( $dk[$spp_meta_key] ) ) {
                    $dk[$spp_meta_key] = array();
                }
                foreach ( array_keys( $prod_valid_connected_account ) as $spp_slot ) {
                    if ( !isset( $dk[$spp_meta_key][$spp_slot] ) ) {
                        $dk[$spp_meta_key][$spp_slot] = '';
                    }
                }
            }
            if ( in_array( $product_type, array('simple', 'variable'), true ) ) {
                $changes = array(
                    'accounts'             => array(
                        'exists' => true,
                        'value'  => $prod_valid_connected_account,
                    ),
                    'transfer_types'       => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type'],
                    ),
                    'transfer_percentages' => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type_percentage'],
                    ),
                    'transfer_amounts'     => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type_amount'],
                    ),
                    'shipping_types'       => array(
                        'exists' => true,
                        'value'  => $dk['shipping_transfer_type'],
                    ),
                    'shipping_percentages' => array(
                        'exists' => true,
                        'value'  => $dk['shipping_transfer_percentage'],
                    ),
                );
                $shipping_logical = ( 'simple' === $product_type ? 'shipping_amount_modern' : 'shipping_amount_legacy' );
                $changes[$shipping_logical] = array(
                    'exists' => true,
                    'value'  => $dk['shipping_transfer_amount'],
                );
                $before = ( function_exists( __NAMESPACE__ . '\\spp_product_settings_runtime_state' ) ? spp_product_settings_runtime_state( (int) $prod_id ) : false );
                if ( !is_array( $before ) ) {
                    throw new \RuntimeException('Split Pay could not verify the complete Bulk Editor row.');
                }
                $after = $before;
                foreach ( $changes as $logical => $change ) {
                    $after['exists'][$logical] = (bool) $change['exists'];
                    $after['values'][$logical] = $change['value'];
                }
                $result = ( function_exists( __NAMESPACE__ . '\\spp_product_settings_runtime_state_write' ) ? spp_product_settings_runtime_state_write( (int) $prod_id, $before, $after ) : 'failed' );
                if ( 'restored' === $result ) {
                    throw new SPP_Product_Settings_Row_Restored_Exception('Split Pay restored a Bulk Editor row after a write failure.');
                }
                if ( 'written' !== $result ) {
                    throw new \RuntimeException('Split Pay could not verify or restore the complete Bulk Editor row.');
                }
                return array(
                    'kind'   => 'woo',
                    'id'     => (int) $prod_id,
                    'before' => $before,
                    'after'  => $after,
                );
            } elseif ( 'fc_product' === $product_type ) {
                $fc_post_meta = array(
                    '_bsd_spscwt_product_connected_account'         => array(
                        'exists' => true,
                        'value'  => $prod_valid_connected_account,
                    ),
                    '_bsd_spscwt_product_type'                      => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type'],
                    ),
                    '_stripe_connect_split_pay_transfer_percentage' => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type_percentage'],
                    ),
                    '_bsd_spscwt_product_amount'                    => array(
                        'exists' => true,
                        'value'  => $dk['transfer_type_amount'],
                    ),
                    '_bsd_spscwt_shipping_type'                     => array(
                        'exists' => true,
                        'value'  => $dk['shipping_transfer_type'],
                    ),
                    '_bsd_prod_shipping_percentage'                 => array(
                        'exists' => true,
                        'value'  => $dk['shipping_transfer_percentage'],
                    ),
                );
                $fc_post_result = ( function_exists( __NAMESPACE__ . '\\spp_product_settings_exact_meta_apply' ) ? spp_product_settings_exact_meta_apply( (int) $prod_id, $fc_post_meta ) : 'failed' );
                if ( 'restored' === $fc_post_result ) {
                    throw new SPP_Product_Settings_Row_Restored_Exception('Split Pay restored a FluentCart Bulk Editor row after a write failure.');
                }
                if ( 'written' !== $fc_post_result ) {
                    throw new \RuntimeException('Split Pay could not verify or restore the FluentCart post-meta row.');
                }
            } else {
                throw new \RuntimeException('Split Pay received an unsupported Bulk Editor row type.');
            }
            if ( $product_type === 'fc_product' ) {
                global $wpdb;
                $fc_meta_table = $wpdb->prefix . 'fct_product_meta';
                if ( !function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_fluentcart_preimage' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_fluentcart_postimage' ) || !spp_product_settings_journal_fluentcart_preimage( (int) $prod_id ) ) {
                    throw new \RuntimeException('Split Pay could not preserve the FluentCart integration preimage.');
                }
                $fc_acct = reset( $prod_valid_connected_account );
                $fc_ttype = ( isset( $dk['transfer_type'][0] ) ? $dk['transfer_type'][0] : '' );
                $fc_pct = ( isset( $dk['transfer_type_percentage'][0] ) ? $dk['transfer_type_percentage'][0] : '' );
                $fc_amt = ( isset( $dk['transfer_type_amount'][0] ) ? $dk['transfer_type_amount'][0] : '' );
                $fc_stype = ( isset( $dk['shipping_transfer_type'][0] ) ? $dk['shipping_transfer_type'][0] : '' );
                $fc_spct = ( isset( $dk['shipping_transfer_percentage'][0] ) ? $dk['shipping_transfer_percentage'][0] : '' );
                $fc_samt = ( isset( $dk['shipping_transfer_amount'][0] ) ? $dk['shipping_transfer_amount'][0] : '' );
                $fc_json = wp_json_encode( [
                    'name'                         => 'Split Pay Transfer',
                    'connected_account'            => $fc_acct,
                    'transfer_type'                => $fc_ttype,
                    'transfer_percentage'          => $fc_pct,
                    'transfer_amount'              => $fc_amt,
                    'shipping_transfer_type'       => ( $fc_stype ?: 'none' ),
                    'shipping_transfer_percentage' => $fc_spct,
                    'shipping_transfer_amount'     => $fc_samt,
                    'enabled'                      => true,
                    'conditionals'                 => [],
                ] );
                $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$fc_meta_table} WHERE object_id = %d AND meta_key = 'split_pay_connect' LIMIT 1", $prod_id ) );
                if ( $exists ) {
                    $fc_written = $wpdb->update( $fc_meta_table, [
                        'meta_value' => $fc_json,
                        'updated_at' => current_time( 'mysql' ),
                    ], [
                        'id' => $exists,
                    ] );
                } else {
                    $fc_written = $wpdb->insert( $fc_meta_table, [
                        'object_id'   => $prod_id,
                        'object_type' => 'product_integration',
                        'meta_key'    => 'split_pay_connect',
                        'meta_value'  => $fc_json,
                        'created_at'  => current_time( 'mysql' ),
                        'updated_at'  => current_time( 'mysql' ),
                    ] );
                }
                if ( false === $fc_written || !spp_product_settings_journal_fluentcart_postimage( (int) $prod_id ) ) {
                    throw new \RuntimeException('Split Pay could not verify the FluentCart integration row.');
                }
                return array(
                    'kind' => 'fc',
                );
            }
        }

        public function add_more_bulk_editor_filter() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json_error() terminates — `die;` was unreachable.
                wp_send_json_error( 'Unauthorized', 403 );
            }
            check_ajax_referer( 'ajax-security', 'security' );
            $data_id = ( isset( $_POST['count'] ) ? absint( wp_unslash( $_POST['count'] ) ) + 1 : 1 );
            $args = array(
                'taxonomy'   => 'product_cat',
                'orderby'    => 'name',
                'order'      => 'ASC',
                'hide_empty' => false,
            );
            $product_categories = get_terms( $args );
            $html = '';
            ob_start();
            ?>
			<div class="find-product-list__row more-<?php 
            echo (int) $data_id;
            ?>">
				<div class="row">
					<div class="find-product-list__col find-product-list__col_1">
						<select name="filter_name[]" class="pwbe-filter-field pwbe-filter-name filter-name" data-id="<?php 
            echo (int) $data_id;
            ?>">
							<option value="categories" data-type="categories"><?php 
            echo esc_html__( 'Category', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="post_title" data-type="string"><?php 
            echo esc_html__( 'Product name', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="sku" data-type="string"><?php 
            echo esc_html__( 'SKU', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="pa" data-type="string"><?php 
            echo esc_html__( 'Product Attribute', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
						</select>
					</div>

					<div class="find-product-list__col find-product-list__col_2 category-fields category-fields-<?php 
            echo (int) $data_id;
            ?>">
						<select name="filter_cat_type[]" class="pwbe-filter-field pwbe-filter-type filter-cat-type" data-id="<?php 
            echo (int) $data_id;
            ?>">
							<option value="is_any_of"><?php 
            echo esc_html__( 'is any of', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="is_none_of"><?php 
            echo esc_html__( 'is none of', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
						</select>
					</div>

					<div class="find-product-list__col find-product-list__col_2 product-fields product-fields-<?php 
            echo (int) $data_id;
            ?>">
						<select name="filter_product_type[]" class="pwbe-filter-field pwbe-filter-type filter-product-type" data-id="<?php 
            echo (int) $data_id;
            ?>">
							<option value="contains"><?php 
            echo esc_html__( 'contains', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="does_not_contain"><?php 
            echo esc_html__( 'does not contain', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="is"><?php 
            echo esc_html__( 'is', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="is_not"><?php 
            echo esc_html__( 'is not', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="begins_with"><?php 
            echo esc_html__( 'begins with', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
							<option value="ends_with"><?php 
            echo esc_html__( 'ends with', 'bsd-woo-stripe-connect-split-pay' );
            ?></option>
						</select>
					</div>

					<div class="find-product-list__col find-product-list__col_2 product-fields product-fields-<?php 
            echo (int) $data_id;
            ?>">
						<input type="text" name="search_text[]" value="" data-id="<?php 
            echo (int) $data_id;
            ?>" size="40" class="pro-filter-input" />
					</div>

					<?php 
            if ( !empty( $product_categories ) && !is_wp_error( $product_categories ) ) {
                ?>
						<div class="find-product-list__col find-product-list__col_3 category-fields category-fields-<?php 
                echo (int) $data_id;
                ?>">
							<select name="filter_categories[]" multiple="true" class="pwbe-filter-field pwbe-filter-name pwbe-filter-select filter-categories" data-id="<?php 
                echo (int) $data_id;
                ?>">
								<?php 
                foreach ( $product_categories as $terms ) {
                    ?>
									<option value="<?php 
                    echo (int) $terms->term_id;
                    ?>"><?php 
                    echo esc_html( $terms->name );
                    ?></option>
								<?php 
                }
                ?>
							</select>
						</div>
					<?php 
            }
            ?>
					<div class="find-product-list__btns-pls-mns">
						<button class="find-plus add_more" data-id="<?php 
            echo (int) $data_id;
            ?>">+</button>
						<button class="find-minus remove_more" data-id="<?php 
            echo (int) $data_id;
            ?>">-</button>
					</div>
					<div class="find-product-list__btns">
						<button class="btn-link add_more" data-id="<?php 
            echo (int) $data_id;
            ?>">
							+ <?php 
            echo esc_html__( 'Add a filter', 'bsd-woo-stripe-connect-split-pay' );
            ?></button>
						<button class="btn-link remove_more" data-id="<?php 
            echo (int) $data_id;
            ?>">
							- <?php 
            echo esc_html__( 'Remove', 'bsd-woo-stripe-connect-split-pay' );
            ?></button>
					</div>
				</div>
			</div>
			<?php 
            $html .= ob_get_contents();
            ob_end_clean();
            // wp_send_json_success() terminates — `die();` was unreachable.
            wp_send_json_success( $html );
        }

        public function product_search_data() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json_error() terminates — `die;` was unreachable.
                wp_send_json_error( 'Unauthorized', 403 );
            }
            $security_valid = isset( $_POST['security'] ) && wp_verify_nonce( wp_unslash( $_POST['security'] ), 'ajax-security' );
            if ( !$security_valid ) {
                wp_die( '-1', '', array(
                    'response' => 403,
                ) );
            }
            if ( $security_valid ) {
                if ( !$this->spp_bulk_product_settings_lock_acquire() ) {
                    wp_send_json_error( array(
                        'message' => __( 'Split Pay product settings are being updated. Try the search again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                    ), 409 );
                }
                // The partial terminates with wp_send_json_success(). The shared lock
                // registers a shutdown release, so its generation and every rendered row
                // are one consistent snapshot even across a concurrent append/save.
                require_once SPP_PLUGIN_DIR . '/includes/admin/partials/spp-product-serach-data-html.php';
                $this->spp_bulk_product_settings_lock_release();
            }
        }

        public function get_product_title_sku_result( $pro_query = array(), $get_tax_products_id = array(), $all_variation = true ) {
            global $wpdb;
            $common_where = '';
            $products_ids = $results = array();
            if ( !empty( $pro_query ) ) {
                foreach ( $pro_query as $key => $value ) {
                    if ( !empty( $value['pa'] ) ) {
                        continue;
                    }
                    // audit P1.4 — default before the conditional branches that
                    // may not assign $field_name. The inner switch reads
                    // $field_name unconditionally.
                    $field_name = 'p.post_name';
                    if ( !empty( $value['title'] ) ) {
                        $field_name = 'p.post_name';
                    }
                    if ( !empty( $value['sku'] ) ) {
                        $field_name = 'pm.meta_key = "_sku" AND pm.meta_value';
                    }
                    foreach ( $value as $key2 => $data ) {
                        $value = $data['value'];
                        switch ( $data['condition'] ) {
                            case 'is':
                                $common_where .= " AND {$field_name} = '" . esc_sql( $value ) . "'";
                                break;
                            case 'is_not':
                                $common_where .= " AND {$field_name} != '" . esc_sql( $value ) . "'";
                                break;
                            case 'contains':
                                $common_where .= " AND {$field_name} LIKE '%" . sanitize_title( $value ) . "%'";
                                break;
                            case 'does_not_contain':
                                $common_where .= " AND {$field_name} NOT LIKE '%" . sanitize_title( $value ) . "%'";
                                break;
                            case 'begins_with':
                                $common_where .= " AND {$field_name} LIKE '" . sanitize_title( $value ) . "%'";
                                break;
                            case 'ends_with':
                                $common_where .= " AND {$field_name} LIKE '%" . sanitize_title( $value ) . "'";
                                break;
                        }
                    }
                }
            }
            $query = "SELECT DISTINCT  p.ID, p.post_parent  FROM {$wpdb->posts} p ";
            /*
            			if ( ! empty( $categories ) ) {
            				$query .= "LEFT JOIN {$wpdb->term_relationships} tr ON (p.ID = tr.object_id)";
            			}
            
            			if ( ! empty( $categories ) ) {
            				foreach ( $categories as $key => $cat ) {
            					$query .= "AND ( ( tr.term_taxonomy_id ".$cat["condition"]." (".implode(",", $cat["value"]).") ) ) ";
            				}
            			} */
            $query .= " JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id WHERE 1=1 ";
            $tax_query = '';
            if ( !empty( $get_tax_products_id ) ) {
                $tax_query = " AND ( \n\t\t\t\t\t\t( \n\t\t\t\t\t\t\tp.ID NOT IN (\n\t\t\t\t\t\t\t\t\t\tSELECT object_id\n\t\t\t\t\t\t\t\t\t\tFROM {$wpdb->term_relationships} tr\n\t\t\t\t\t\t\t\t\t\tWHERE tr.term_taxonomy_id IN (" . implode( ',', array_map( 'absint', $get_tax_products_id ) ) . ')
									)
						)
					)';
            }
            $query .= " AND (p.post_type = 'product' OR p.post_type = 'product_variation') AND p.post_status = 'publish' {$common_where} {$tax_query}";
            // $query is built from core table refs ($wpdb->posts/postmeta) plus values already sanitized inline (absint on IDs, sanitize_title on attribute values); there are no remaining unescaped user inputs to bind.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- values pre-sanitized with absint()/sanitize_title() before concatenation.
            $products_ids = $wpdb->get_results( $query, ARRAY_A );
            foreach ( $products_ids as $id ) {
                if ( $all_variation ) {
                    $results[] = $id['ID'];
                    $results[] = $id['post_parent'];
                } else {
                    $results[$id['post_parent']][] = $id['ID'];
                }
            }
            if ( $all_variation && !empty( $results ) ) {
                $results = array_unique( $results );
            }
            return $results;
        }

        public function get_product_from_attribute_search( $pro_query = array(), $all_variation = true ) {
            global $wpdb;
            $common_where = '';
            $products_ids = $results = array();
            if ( !empty( $pro_query ) ) {
                foreach ( $pro_query as $key => $value ) {
                    $field_name = 'pm.meta_key like "%attribute_pa_%" AND pm.meta_value';
                    foreach ( $value as $key2 => $data ) {
                        $value = $data['value'];
                        switch ( $data['condition'] ) {
                            case 'is':
                                $common_where .= " AND {$field_name} = '" . sanitize_title( $value ) . "' ";
                                break;
                            case 'is_not':
                                $common_where .= " AND {$field_name} != '" . sanitize_title( $value ) . "'";
                                break;
                            case 'contains':
                                $common_where .= " AND {$field_name} LIKE '%" . sanitize_title( $value ) . "%'";
                                break;
                            case 'does_not_contain':
                                $common_where .= " AND {$field_name} NOT LIKE '%" . sanitize_title( $value ) . "%'";
                                break;
                            case 'begins_with':
                                $common_where .= " AND {$field_name} LIKE '" . sanitize_title( $value ) . "%'";
                                break;
                            case 'ends_with':
                                $common_where .= " AND {$field_name} LIKE '%" . sanitize_title( $value ) . "'";
                                break;
                        }
                    }
                }
            }
            $query = "SELECT p.ID, p.post_parent  FROM {$wpdb->posts} p\n            JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id\n            WHERE (p.post_type = 'product' OR p.post_type = 'product_variation') AND p.post_status = 'publish' {$common_where} ";
            // $query uses core table refs ($wpdb->posts/postmeta); the only interpolated values come from sanitize_title() above, so there are no unescaped user inputs to bind.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- values pre-sanitized with sanitize_title() before concatenation.
            $products_ids = $wpdb->get_results( $query, ARRAY_A );
            foreach ( $products_ids as $id ) {
                if ( $all_variation ) {
                    $results[] = $id['ID'];
                    $results[] = $id['post_parent'];
                } else {
                    $results[$id['post_parent']][] = $id['ID'];
                }
            }
            if ( $all_variation && !empty( $results ) ) {
                $results = array_unique( $results );
            }
            return $results;
        }

        public function get_taxonomy_product_ids( $cat = array() ) {
            global $wpdb;
            $products_ids = $results = array();
            if ( $cat['condition'] == 'IN' ) {
                $query = "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->term_relationships} tr ON (p.ID = tr.object_id) WHERE 1=1 AND (  tr.term_taxonomy_id IN (" . implode( ',', array_map( 'absint', $cat['value'] ) ) . ") )  AND p.post_type = 'product' AND p.post_status = 'publish' GROUP BY p.ID ORDER BY p.ID DESC";
            } else {
                $query = "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->term_relationships} tr ON (p.ID = tr.object_id) WHERE 1=1 AND ( \n\t\t\t\t\t\t( \n\t\t\t\t\t\t\tp.ID NOT IN (\n\t\t\t\t\t\t\t\t\t\tSELECT object_id\n\t\t\t\t\t\t\t\t\t\tFROM {$wpdb->term_relationships} tr\n\t\t\t\t\t\t\t\t\t\tWHERE tr.term_taxonomy_id IN (" . implode( ',', array_map( 'absint', $cat['value'] ) ) . ")\n\t\t\t\t\t\t\t\t\t)\n\t\t\t\t\t\t)\n\t\t\t\t\t)  AND p.post_type = 'product' AND p.post_status = 'publish' GROUP BY p.ID ORDER BY p.ID DESC";
            }
            // $query uses core table refs ($wpdb->posts/term_relationships); the only interpolated values are term IDs mapped through absint(), so there are no unescaped user inputs to bind.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- term IDs pre-sanitized with absint() before concatenation.
            $products_ids = $wpdb->get_results( $query, ARRAY_A );
            foreach ( $products_ids as $id ) {
                $results[] = $id['ID'];
            }
            if ( !empty( $results ) ) {
                $results = array_unique( $results );
            }
            return $results;
        }

        public function sps_admin_notices() {
            if ( isset( $_GET['msg'] ) && $_GET['msg'] == 'ob_failed' ) {
                $stored_ob_failed = get_transient( 'ob_failed' );
                // 3.8.1 (Larry L1c): a raw Stripe on-behalf-of / OAuth-scoped rejection
                // is inscrutable to merchants — swap in SPP's actionable remedy string
                // so the failure notice tells them exactly what to do (paste a platform
                // key). Our own friendly messages don't carry the signature, so they
                // pass through untouched.
                if ( !empty( $stored_ob_failed ) && $this->spp_is_oauth_scoped_error( (string) $stored_ob_failed ) ) {
                    $stored_ob_failed = $this->spp_platform_key_remedy();
                }
                if ( !empty( $stored_ob_failed ) ) {
                    ?>
					<div class="notice notice-warning is-dismissible">
						<p><?php 
                    echo esc_html( $stored_ob_failed );
                    ?> </p>
					</div>
					<?php 
                } else {
                    ?>
					<div class="notice notice-warning is-dismissible">
						<p>Account failed to connect. Please contact the site administrator for details. </p>
					</div>
					<?php 
                }
            }
            if ( isset( $_GET['msg'] ) && $_GET['msg'] == 'ob_success' ) {
                ?>
				<div class="notice notice-success is-dismissible">
					<p>Account successfully connected. </p>
				</div>
				<?php 
            }
            if ( current_user_can( 'manage_woocommerce' ) ) {
                $this->spp_configuration_incomplete_notice();
            }
        }

        private function spp_configuration_incomplete_notice() {
            // 3.8.0 (notice sweep): this nag used to render on EVERY non-SPP admin
            // screen, dismissible without persistence — so the X only hid it for one
            // page view and it was back on the next load, forever. Scope it to the
            // few screens where setup guidance belongs and honor a persistent
            // per-user dismissal (the Status tab + setup wizard carry the same
            // readiness information for anyone who dismissed it).
            $screen = get_current_screen();
            $allowed = array('dashboard', 'plugins', 'woocommerce_page_wc-settings');
            if ( !$screen || !in_array( $screen->id, $allowed, true ) ) {
                return;
            }
            if ( get_user_meta( get_current_user_id(), 'spp_config_incomplete_notice_dismissed', true ) ) {
                return;
            }
            $issues = array();
            $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            $test_mode = isset( $woocommerce_stripe_settings['testmode'] ) && $woocommerce_stripe_settings['testmode'] === 'yes';
            if ( $test_mode ) {
                // 3.8.0: the canonical spp_wc_* slots count as configured — the
                // universal key model made the legacy option only ONE of the valid
                // homes for the key, and flagging a configured site "incomplete"
                // was the top source of notice fatigue.
                if ( empty( get_option( 'stripe_test_api_secret_key', '' ) ) && empty( get_option( 'spp_wc_stripe_test_secret_key', '' ) ) ) {
                    $issues[] = __( 'Stripe Test Secret Key is not configured.', 'bsd-woo-stripe-connect-split-pay' );
                }
            } else {
                if ( empty( get_option( 'stripe_api_secret_key', '' ) ) && empty( get_option( 'spp_wc_stripe_live_secret_key', '' ) ) ) {
                    $issues[] = __( 'Stripe Live Secret Key is not configured.', 'bsd-woo-stripe-connect-split-pay' );
                }
            }
            // 3.8.0 (notice sweep): the "webhook is not synced" item was dropped from
            // this nag. Since the engine went order-driven, an unsynced SPP webhook
            // does NOT stop transfers — so "Transfers will not work until: webhook
            // not synced" was factually wrong and nagged every Payment-Plugins and
            // universal-key site forever (nothing ever sets the legacy sync flags
            // there). Webhook readiness lives on the Connection/Status tab.
            if ( !empty( $issues ) ) {
                $settings_url = admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' );
                ?>
				<div class="notice notice-warning is-dismissible" data-spp-persist-dismiss="spp_config_incomplete_notice_dismissed">
					<p>
						<strong><?php 
                esc_html_e( 'Split Pay Plugin:', 'bsd-woo-stripe-connect-split-pay' );
                ?></strong>
						<?php 
                esc_html_e( 'Your configuration is incomplete. Transfers will not work until the following are resolved:', 'bsd-woo-stripe-connect-split-pay' );
                ?>
					</p>
					<ul style="list-style: disc; margin-left: 20px;">
						<?php 
                foreach ( $issues as $issue ) {
                    ?>
							<li><?php 
                    echo esc_html( $issue );
                    ?></li>
						<?php 
                }
                ?>
					</ul>
					<p><a href="<?php 
                echo esc_url( $settings_url );
                ?>" class="button button-small"><?php 
                esc_html_e( 'Go to Split Pay Settings', 'bsd-woo-stripe-connect-split-pay' );
                ?></a></p>
				</div>
				<?php 
            }
        }

        public function sps_custom_menus() {
            if ( current_user_can( 'spp_custom_menu' ) && !current_user_can( 'manage_woocommerce' ) ) {
                add_menu_page(
                    __( 'Stripe Connect', 'bsd-woo-stripe-connect-split-pay' ),
                    __( 'Stripe Connect', 'bsd-woo-stripe-connect-split-pay' ),
                    'spp_custom_menu',
                    'split-pay-stripe-connect',
                    array($this, 'sps_connect_menu_page_cb'),
                    'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" height="10" width="10" viewBox="0 0 384 512"><path fill="#ffffff" d="M155.3 154.6c0-22.3 18.6-30.9 48.4-30.9 43.4 0 98.5 13.3 141.9 36.7V26.1C298.3 7.2 251.1 0 203.8 0 88.1 0 11 60.4 11 161.4c0 157.9 216.8 132.3 216.8 200.4 0 26.4-22.9 34.9-54.7 34.9-47.2 0-108.2-19.5-156.1-45.5v128.5a396.1 396.1 0 0 0 156 32.4c118.6 0 200.3-51 200.3-153.6 0-170.2-218-139.7-218-203.9z"/></svg>' )
                );
                remove_menu_page( 'index.php' );
                remove_menu_page( 'profile.php' );
            }
        }

        public function sps_connect_menu_page_cb() {
            require_once SPP_PLUGIN_DIR . '/includes/admin/partials/sps-connect-menu-page-html.php';
        }

        public function sps_woocommerce_disable_admin_bar( $show ) {
            if ( current_user_can( 'spp_custom_menu' ) && !current_user_can( 'manage_woocommerce' ) ) {
                $show = false;
            }
            return $show;
        }

        public function sps_woocommerce_login_redirect( $redirect, $user ) {
            $dashboard = admin_url( '/admin.php?page=split-pay-stripe-connect' );
            if ( $user->has_cap( 'spp_custom_menu' ) && !$user->has_cap( 'manage_woocommerce' ) ) {
                $redirect = $dashboard;
            }
            return $redirect;
        }

        public function sps_login_redirect( $redirect, $requested_redirect_to, $user ) {
            if ( !is_wp_error( $user ) ) {
                $dashboard = admin_url( '/admin.php?page=split-pay-stripe-connect' );
                if ( $user->has_cap( 'spp_custom_menu' ) && !$user->has_cap( 'manage_woocommerce' ) ) {
                    $redirect = $dashboard;
                }
            }
            return $redirect;
        }

        public function sps_add_roles() {
            $capabilities = array(
                'read'            => true,
                'level_0'         => true,
                'spp_custom_menu' => true,
            );
            add_role( 'vendor_split_pay_plugin', esc_html__( 'Vendor (Split Pay Plugin)', 'bsd-woo-stripe-connect-split-pay' ), $capabilities );
        }

        public function sps_register_form_fields() {
            ?>
			<p class="rvspp_wrapper">
				<input name="register_vendor_split_pay_plugin" type="checkbox" id="register_vendor_split_pay_plugin" value="1">
				<label for="register_vendor_split_pay_plugin"><?php 
            esc_html_e( 'Register as a Vendor', 'bsd-woo-stripe-connect-split-pay' );
            ?></label>
			</p>
			<style>
				.rvspp_wrapper {
					width: 100%;
				}
			</style>
			<?php 
        }

        public function sps_save_register_fields( $user_id ) {
            if ( isset( $_POST['register_vendor_split_pay_plugin'] ) ) {
                update_user_meta( $user_id, '_register_vendor_split_pay_plugin', sanitize_text_field( wp_unslash( $_POST['register_vendor_split_pay_plugin'] ) ) );
                $u = new \WP_User($user_id);
                // Remove role
                $u->remove_role( 'subscriber' );
                // Add role
                $u->add_role( 'vendor_split_pay_plugin' );
            }
        }

        /**
         * Resolve the best available display name from a Stripe Account object.
         * Falls through: settings.dashboard.display_name → business_profile.name
         *   → company.name → individual first+last → account ID.
         */
        private function resolve_account_display_name( $acc ) {
            return \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $acc );
        }

        /**
         * Update an existing account row if the stored name/email can be improved.
         * Returns true if the row was updated, false otherwise.
         */
        private function maybe_update_account_row(
            $row,
            $account_id,
            $account_name,
            $account_email
        ) {
            global $wpdb;
            $update_data = array();
            $update_where = array(
                'bsd_account_id' => $account_id,
            );
            $stored_name = ( isset( $row['bsd_account_name'] ) ? $row['bsd_account_name'] : '' );
            $stored_name_is_bad = empty( $stored_name ) || $stored_name === $account_id;
            if ( $stored_name_is_bad && !empty( $account_name ) ) {
                $update_data['bsd_account_name'] = $account_name;
            } elseif ( $stored_name === $account_id && empty( $account_name ) ) {
                $update_data['bsd_account_name'] = '';
            }
            if ( empty( $row['bsd_account_email'] ) && !empty( $account_email ) ) {
                $update_data['bsd_account_email'] = $account_email;
            }
            if ( !empty( $update_data ) ) {
                $wpdb->update( $wpdb->prefix . SPP_STRP_ACCNT_TABLE, $update_data, $update_where );
                return true;
            }
            return false;
        }

        private function stp_retrieve_keys() {
            // Get settings from WooCommerce Stripe Gateway plugin
            $data = null;
            $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            $woocommerce_stripe_settings = ( is_array( $woocommerce_stripe_settings ) ? $woocommerce_stripe_settings : array() );
            $mode = ( isset( $woocommerce_stripe_settings['testmode'] ) ? ( $woocommerce_stripe_settings['testmode'] === 'yes' ? 'test' : 'live' ) : $this->active_stripe_mode() );
            // 3.8.1 (Larry L1b): prefer a REAL platform key. Walk PlatformDetector's
            // ordered candidates and take the first non-empty one that is NOT flagged
            // OAuth/connected-scoped, so admin onboarding doesn't grab a "Connect with
            // Stripe" key (which cannot create connected accounts). Falls back to the
            // historical per-mode legacy option only when no normalized, non-scoped
            // candidate exists.
            $stripe_key = '';
            if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                foreach ( \SplitPay\Core\PlatformDetector::candidateKeys( $mode ) as $cand ) {
                    if ( !empty( $cand['key'] ) && empty( $cand['is_oauth_scoped'] ) ) {
                        $stripe_key = (string) $cand['key'];
                        break;
                    }
                }
            }
            if ( $stripe_key === '' ) {
                $fallback_key = ( $mode === 'test' ? get_option( 'stripe_test_api_secret_key', false ) : get_option( 'stripe_api_secret_key', false ) );
                $fallback_key = ( is_scalar( $fallback_key ) ? trim( (string) $fallback_key ) : '' );
                $fallback_mode = '';
                if ( strpos( $fallback_key, 'sk_test_' ) === 0 || strpos( $fallback_key, 'rk_test_' ) === 0 ) {
                    $fallback_mode = 'test';
                } elseif ( strpos( $fallback_key, 'sk_live_' ) === 0 || strpos( $fallback_key, 'rk_live_' ) === 0 ) {
                    $fallback_mode = 'live';
                }
                $stripe_key = ( $fallback_mode === $mode ? $fallback_key : '' );
            }
            // Get our settings and theirs
            $data = array(
                'connectedKey'      => get_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account' ),
                'bsd_spscwt_type'   => get_option( 'bsd_spscwt_type' ),
                'percentage'        => get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage' ),
                'bsd_spscwt_amount' => get_option( 'bsd_spscwt_amount' ),
                'secret_key'        => $stripe_key,
            );
            return $data;
        }

        /**
         * Lock platform state and then resolve the key used by an onboarding action.
         *
         * Key saves clear the connected-account catalog. Serializing the provider
         * action and its local writes prevents a return request from restoring a row
         * after a newer key has completed its cleanup.
         *
         * @since 3.8.2
         * @return string
         */
        private function spp_locked_onboarding_secret_key() {
            if ( !spp_platform_state_lock_acquire() ) {
                set_transient( 'ob_failed', spp_platform_state_busy_message(), 120 );
                wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                exit;
            }
            $data_keys = $this->stp_retrieve_keys();
            return ( is_array( $data_keys ) && isset( $data_keys['secret_key'] ) ? (string) $data_keys['secret_key'] : '' );
        }

        public function onboarding_account_cb() {
            global $wpdb;
            $current_user = wp_get_current_user();
            $onboarding_action = ( isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '' );
            if ( in_array( $onboarding_action, array(
                'onboarding',
                'onboard_success',
                'onboard_failure',
                'disconnect_onboarding'
            ), true ) && !current_user_can( 'spp_custom_menu' ) ) {
                return;
            }
            if ( isset( $_GET['action'] ) && $_GET['action'] == 'onboarding' ) {
                $requested_onboard_mode = ( isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '' );
                $onboarding_nonce = ( isset( $_GET['_spp_onboarding_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_spp_onboarding_nonce'] ) ) : '' );
                $onboarding_nonce_action = ( class_exists( '\\SplitPay\\Frontend\\VendorConnectShortcode' ) && in_array( $requested_onboard_mode, array('test', 'live'), true ) ? \SplitPay\Frontend\VendorConnectShortcode::onboardingNonceAction( $requested_onboard_mode ) : '' );
                if ( $onboarding_nonce_action === '' || !wp_verify_nonce( $onboarding_nonce, $onboarding_nonce_action ) ) {
                    return;
                }
                $stripe_key = $this->spp_locked_onboarding_secret_key();
                try {
                    $onboard_mode = ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::secretKeyMode( $stripe_key ) : '' );
                    if ( $onboard_mode === '' || $onboard_mode !== $requested_onboard_mode ) {
                        throw new \RuntimeException(__( 'The Stripe mode changed before onboarding started. Reload this page and try again.', 'bsd-woo-stripe-connect-split-pay' ));
                    }
                    // $random_email = $this->get_random_email();
                    // 3.7.5 static-analysis: wp_get_current_user() always returns
                    // WP_User; ID > 0 guards anonymous visitors.
                    if ( $current_user->ID > 0 ) {
                        // 3.8.1 (Larry L1a): a key scoped to a connected account (an
                        // OAuth "Connect with Stripe" key) or one whose controller/type
                        // is not a platform account cannot create new connected accounts
                        // — Stripe answers with a raw on-behalf-of/permissions error.
                        // Probe first and fail with an actionable message instead of
                        // calling create() and surfacing Stripe's raw error.
                        if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                            $spp_probe = \SplitPay\Core\PlatformDetector::probe( (string) $stripe_key );
                            if ( !empty( $spp_probe['is_oauth_scoped'] ) || isset( $spp_probe['controller_type'] ) && $spp_probe['controller_type'] !== null && $spp_probe['controller_type'] !== 'account' ) {
                                set_transient( 'ob_failed', $this->spp_platform_key_create_remedy(), 120 );
                                wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                                exit;
                            }
                        }
                        $stripe = new \Stripe\StripeClient($stripe_key);
                        $identity = new \SplitPay\Frontend\VendorConnectShortcode();
                        $existing_site_account = $identity->siteScopedAccountForUser( (int) $current_user->ID, $onboard_mode );
                        /**
                         * Filter the arguments passed to Stripe's accounts->create() when
                         * an admin clicks the "Onboard a new connected account" button.
                         *
                         * See VendorConnectShortcode.php for the rationale (sc-7186). This
                         * filter changes only parameters accepted by the Accounts v1 create
                         * endpoint. Since 3.8.5, only a new platform's refusal of v1 creation falls back
                         * to Accounts v2 (VendorConnectShortcode::createConnectedAccount()).
                         *
                         * @since 3.7.5
                         *
                         * @param array  $args    Args passed to $stripe->accounts->create().
                         * @param string $context 'admin' (this site) or 'shortcode' (front-end).
                         *
                         * @link https://docs.stripe.com/api/accounts/create
                         * @todo SPP 3.8.0 (sc-7190) — full v1 → v2 migration.
                         */
                        // 3.8.1: default the account TYPE to the spp_vendor_account_type setting
                        // (standard|express); an spp_account_create_args filter still overrides.
                        $spp_default_type = ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_vendor_account_type' ) ? \BSD_Split_Pay_Stripe_Connect_Woo\spp_vendor_account_type() : 'standard' );
                        $account_id = $existing_site_account;
                        if ( $account_id === '' ) {
                            $account_create_args = apply_filters( 'spp_account_create_args', array(
                                'type' => $spp_default_type,
                            ), 'admin' );
                            $account_id = \SplitPay\Frontend\VendorConnectShortcode::createConnectedAccount( $stripe, $account_create_args );
                        }
                        if ( $account_id !== '' ) {
                            $account_id = $identity->rememberSiteScopedAccountForUser(
                                (int) $current_user->ID,
                                $onboard_mode,
                                $account_id,
                                $existing_site_account
                            );
                            if ( $account_id === '' ) {
                                throw new \RuntimeException(__( 'The connected account could not be saved safely. Please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            $return_exp = time() + 7 * DAY_IN_SECONDS;
                            $return_token = \SplitPay\Frontend\VendorConnectShortcode::sign_user_return_token(
                                (int) $current_user->ID,
                                $account_id,
                                $onboard_mode,
                                $return_exp
                            );
                            $return_args = array(
                                'page'            => 'split-pay-stripe-connect',
                                'acc_id'          => $account_id,
                                'spp_mode'        => $onboard_mode,
                                'spp_user_return' => '1',
                                'spp_token'       => $return_token,
                            );
                            $account_link_obj = array(
                                'url' => \SplitPay\Frontend\VendorConnectShortcode::createOnboardingLink(
                                    $stripe,
                                    $account_id,
                                    add_query_arg( array_merge( $return_args, array(
                                        'action' => 'onboard_failure',
                                    ) ), admin_url( '/admin.php' ) ),
                                    add_query_arg( array_merge( $return_args, array(
                                        'action' => 'onboard_success',
                                    ) ), admin_url( '/admin.php' ) )
                                ),
                            );
                            if ( !empty( $account_link_obj ) && isset( $account_link_obj['url'] ) && !empty( $account_link_obj['url'] ) ) {
                                // Whitelist Stripe-hosted onboarding hosts so wp_safe_redirect()
                                // doesn't reject them.
                                $spp_stripe_hosts = function ( $hosts ) {
                                    $hosts[] = 'connect.stripe.com';
                                    $hosts[] = 'hooks.stripe.com';
                                    $hosts[] = 'dashboard.stripe.com';
                                    $hosts[] = 'accounts.stripe.com';
                                    // 3.8.5 (N-55): Account Links v2 (Accounts v2 onboarding) URLs.
                                    return $hosts;
                                };
                                add_filter( 'allowed_redirect_hosts', $spp_stripe_hosts );
                                wp_safe_redirect( esc_url_raw( $account_link_obj['url'] ) );
                                remove_filter( 'allowed_redirect_hosts', $spp_stripe_hosts );
                                die;
                            }
                        }
                    }
                } catch ( \Exception $e ) {
                    $error_message = $e->getMessage();
                    \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                    set_transient( 'ob_failed', $error_message, 120 );
                    wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                    exit;
                }
            } elseif ( isset( $_GET['action'] ) && $_GET['action'] == 'onboard_success' ) {
                $stripe_key = $this->spp_locked_onboarding_secret_key();
                if ( isset( $_GET['acc_id'] ) && !empty( $_GET['acc_id'] ) ) {
                    $onboard_acc_id = sanitize_text_field( wp_unslash( $_GET['acc_id'] ) );
                    try {
                        $onboard_mode = ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::secretKeyMode( $stripe_key ) : '' );
                        if ( $onboard_mode === '' ) {
                            throw new \RuntimeException(__( 'The Stripe key mode could not be verified, so the connected account was not saved.', 'bsd-woo-stripe-connect-split-pay' ));
                        }
                        $return_mode = ( isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '' );
                        $return_token = ( isset( $_GET['spp_token'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_token'] ) ) : '' );
                        $bound_return = $return_mode === $onboard_mode && \SplitPay\Frontend\VendorConnectShortcode::verify_user_return_token(
                            (int) $current_user->ID,
                            $onboard_acc_id,
                            $onboard_mode,
                            $return_token
                        );
                        if ( function_exists( 'is_multisite' ) && is_multisite() || $return_token !== '' ) {
                            if ( !$bound_return ) {
                                throw new \RuntimeException(__( 'This onboarding return does not belong to this site, mode, user, or account.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                        }
                        $identity = new \SplitPay\Frontend\VendorConnectShortcode();
                        $site_account = $this->spp_validated_onboarding_return_account(
                            $identity,
                            (int) $current_user->ID,
                            $onboard_mode,
                            $onboard_acc_id,
                            $return_token,
                            $bound_return
                        );
                        if ( $site_account !== $onboard_acc_id ) {
                            throw new \RuntimeException(__( 'This onboarding return does not belong to this site, mode, user, or account.', 'bsd-woo-stripe-connect-split-pay' ));
                        }
                        $stripe = new \Stripe\StripeClient($stripe_key);
                        $account_obj = $stripe->accounts->retrieve( $onboard_acc_id, array() );
                        $provider_account_id = ( is_object( $account_obj ) && isset( $account_obj->id ) ? trim( (string) $account_obj->id ) : '' );
                        if ( $provider_account_id !== $onboard_acc_id ) {
                            throw new \RuntimeException(__( 'Stripe did not return the expected connected account. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ));
                        }
                        $accounts = new \SplitPay\Core\ConnectedAccounts();
                        if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $account_obj ) ) {
                            if ( !$accounts->deleteAccountMembership( $onboard_acc_id, $onboard_mode ) ) {
                                throw new \RuntimeException(__( 'Stripe rejected this connected account, and its old saved entry could not be cleared. Please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            throw new \RuntimeException(__( 'Stripe rejected this connected account, so it was not added to Split Pay.', 'bsd-woo-stripe-connect-split-pay' ));
                        }
                        if ( $this->spp_provider_onboarding_is_completed( $account_obj, $onboard_acc_id ) ) {
                            $account_id = $onboard_acc_id;
                            $account_name = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $account_obj );
                            $account_email = (string) ($account_obj->email ?? '');
                            // 3.7.5: stamp the Stripe mode this account was onboarded
                            // in (derived from the key prefix of the secret key that
                            // created it) so it only appears in the matching mode's
                            // dropdowns and can't be paid with a wrong-mode key.
                            if ( !$accounts->upsertAccountMembership(
                                $account_id,
                                $onboard_mode,
                                $account_name,
                                $account_email
                            ) || null === $accounts->getAccountByIdAndMode( $account_id, $onboard_mode ) ) {
                                throw new \RuntimeException(__( 'The connected account could not be saved safely. Nothing was changed; please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            if ( $site_account !== $account_id ) {
                                throw new \RuntimeException(__( 'This onboarding return is stale. The site account was not changed.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            $marked = $identity->markSiteScopedAccountOnboarded( (int) $current_user->ID, $onboard_mode, $account_id );
                            if ( empty( $marked['ok'] ) ) {
                                throw new \RuntimeException(__( 'The connected account status could not be saved safely. Please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            spp_platform_state_lock_release();
                            /**
                             * Fires when a vendor completes Stripe Connect onboarding.
                             *
                             * Fired by both this admin onboard_success path and the
                             * front-end shortcode return handler (VendorConnectShortcode).
                             * 3.8.0 vendor automation (auto product, QR) listens here.
                             * This fires only after releasing the platform-state lock because
                             * its listeners acquire the separate product-settings lock.
                             *
                             * @since 3.8.0
                             *
                             * @param int    $user_id    Vendor's WP user id.
                             * @param string $account_id Connected account id (acct_...).
                             * @param string $mode       'test' or 'live'.
                             */
                            if ( !empty( $marked['changed'] ) ) {
                                do_action(
                                    'spp_vendor_onboarding_completed',
                                    (int) $current_user->ID,
                                    (string) $account_id,
                                    (string) $onboard_mode
                                );
                            }
                            wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_success' ) );
                            exit;
                        }
                    } catch ( \Exception $e ) {
                        $error_message = $e->getMessage();
                        \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                        set_transient( 'ob_failed', $error_message, 120 );
                        wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                        exit;
                    }
                }
            } elseif ( isset( $_GET['action'] ) && $_GET['action'] == 'onboard_failure' ) {
                if ( isset( $_GET['acc_id'] ) && !empty( $_GET['acc_id'] ) ) {
                    $failed_acc_id = sanitize_text_field( wp_unslash( $_GET['acc_id'] ) );
                    $return_mode = ( isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '' );
                    $return_token = ( isset( $_GET['spp_token'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_token'] ) ) : '' );
                    // Failure/refresh URLs are destructive: unlike the success-only legacy
                    // compatibility path, they must always carry the expiring exact return
                    // signature and must fail before even acquiring the platform lock.
                    if ( !in_array( $return_mode, array('test', 'live'), true ) || $return_token === '' || !\SplitPay\Frontend\VendorConnectShortcode::verify_user_return_token(
                        (int) $current_user->ID,
                        $failed_acc_id,
                        $return_mode,
                        $return_token
                    ) ) {
                        return;
                    }
                    $stripe_key = $this->spp_locked_onboarding_secret_key();
                    $failed_mode = ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::secretKeyMode( $stripe_key ) : '' );
                    $bound_return = $failed_mode !== '' && $return_mode === $failed_mode;
                    $identity = new \SplitPay\Frontend\VendorConnectShortcode();
                    $site_account = $this->spp_validated_onboarding_return_account(
                        $identity,
                        (int) $current_user->ID,
                        $failed_mode,
                        $failed_acc_id,
                        $return_token,
                        $bound_return
                    );
                    if ( $site_account !== $failed_acc_id ) {
                        set_transient( 'ob_failed', __( 'This onboarding return is invalid or stale. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ), 120 );
                        wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                        exit;
                    }
                    if ( !$this->spp_onboarding_failure_is_pending(
                        $identity,
                        (int) $current_user->ID,
                        $failed_mode,
                        $failed_acc_id
                    ) ) {
                        set_transient( 'ob_failed', __( 'This onboarding failure link is stale. The connected account was not changed.', 'bsd-woo-stripe-connect-split-pay' ), 120 );
                        wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                        exit;
                    }
                    $stripe = new \Stripe\StripeClient($stripe_key);
                    $account_obj = $stripe->accounts->retrieve( $failed_acc_id, array() );
                    $provider_account_id = ( is_object( $account_obj ) && isset( $account_obj->id ) ? trim( (string) $account_obj->id ) : '' );
                    if ( $provider_account_id !== $failed_acc_id ) {
                        set_transient( 'ob_failed', __( 'Stripe did not return the expected connected account. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ), 120 );
                        wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                        exit;
                    }
                    if ( $this->spp_provider_onboarding_is_completed( $account_obj, $failed_acc_id ) ) {
                        set_transient( 'ob_failed', __( 'Stripe reports that onboarding already completed, so the account was not deleted. Return to the Connect page to finish syncing it.', 'bsd-woo-stripe-connect-split-pay' ), 120 );
                        wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                        exit;
                    }
                    if ( !empty( $account_obj ) ) {
                        try {
                            $stripe->accounts->delete( $failed_acc_id, array() );
                            if ( !$identity->forgetSiteScopedAccountsForUser( (int) $current_user->ID, $failed_acc_id, $failed_mode ) ) {
                                throw new \RuntimeException(__( 'The failed onboarding account could not be cleared safely. Please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                            }
                            // This legacy diagnostic key is network-global user meta. It is not
                            // consumed by the current-site failure flow, so never leak it across
                            // subsites; retain the historical single-site write only.
                            if ( !is_multisite() ) {
                                update_user_meta( $current_user->ID, 'failed_account_id', $failed_acc_id );
                            }
                            // update_user_meta($current_user->ID, "is_onboard", "0");
                            wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                            exit;
                        } catch ( \Exception $e ) {
                            $error = $e->getError();
                            $error_type = $error->type;
                            $error_message = $error->message;
                            $error_request_log_url = $error->request_log_url;
                            \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_type ' . wp_json_encode( $error_type ) );
                            \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                            \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_request_log_url ' . wp_json_encode( $error_request_log_url ) );
                            set_transient( 'ob_failed', $error_message, 120 );
                            wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                            exit;
                        }
                    }
                }
            } elseif ( isset( $_GET['action'] ) && $_GET['action'] == 'disconnect_onboarding' ) {
                if ( !spp_platform_state_lock_acquire() ) {
                    set_transient( 'ob_failed', spp_platform_state_busy_message(), 120 );
                    wp_safe_redirect( admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' ) );
                    exit;
                }
                $redirect_url = admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_disconnect_success' );
                $disconnect_event = null;
                try {
                    $mode = ( isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '' );
                    $account_id = ( isset( $_GET['acc_id'] ) ? sanitize_text_field( wp_unslash( $_GET['acc_id'] ) ) : '' );
                    $nonce = ( isset( $_GET['_spp_disconnect_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_spp_disconnect_nonce'] ) ) : '' );
                    if ( !in_array( $mode, array('test', 'live'), true ) || $account_id === '' || !wp_verify_nonce( $nonce, \SplitPay\Frontend\VendorConnectShortcode::disconnectNonceAction( $mode, $account_id ) ) ) {
                        throw new \RuntimeException(__( 'This disconnect request is invalid or stale. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ));
                    }
                    $identity = new \SplitPay\Frontend\VendorConnectShortcode();
                    $accounts = $identity->siteScopedAccountsForUser( (int) $current_user->ID );
                    if ( trim( (string) ($accounts[$mode] ?? '') ) !== $account_id ) {
                        throw new \RuntimeException(__( 'This disconnect request is stale. Nothing was changed.', 'bsd-woo-stripe-connect-split-pay' ));
                    }
                    if ( !$identity->forgetSiteScopedAccountsForUser( (int) $current_user->ID, $account_id, $mode ) ) {
                        throw new \RuntimeException(__( 'The connected account could not be disconnected safely. Nothing was changed; please try again.', 'bsd-woo-stripe-connect-split-pay' ));
                    }
                    $disconnect_event = array((int) $current_user->ID, (string) $account_id, (string) $mode);
                } catch ( \Throwable $exception ) {
                    $error_message = $exception->getMessage();
                    \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                    set_transient( 'ob_failed', $error_message, 120 );
                    $redirect_url = admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' );
                } finally {
                    spp_platform_state_lock_release();
                }
                if ( is_array( $disconnect_event ) ) {
                    try {
                        /**
                         * Fires after the platform-state lock is released. Product unlinkers
                         * acquire the separate product-settings lock, which cannot be nested
                         * safely on legacy single-named-lock database servers.
                         *
                         * @since 3.8.0
                         * @param int    $user_id    Vendor's WP user id.
                         * @param string $account_id The disconnected account id.
                         * @param string $mode       Exact Stripe mode that was disconnected.
                         */
                        do_action(
                            'spp_vendor_disconnected',
                            $disconnect_event[0],
                            $disconnect_event[1],
                            $disconnect_event[2]
                        );
                    } catch ( \Throwable $exception ) {
                        $error_message = $exception->getMessage();
                        \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $this->log_prefix . ': error_message ' . wp_json_encode( $error_message ) );
                        set_transient( 'ob_failed', $error_message, 120 );
                        $redirect_url = admin_url( '/admin.php?page=split-pay-stripe-connect&msg=ob_failed' );
                    }
                }
                wp_safe_redirect( $redirect_url );
                exit;
            }
        }

        /**
         * Authenticate an onboarding return against an existing exact site mapping.
         *
         * Current links require the site/user/account/mode return signature and the
         * mapping written before Stripe was opened. A tokenless pre-3.8.4 return is
         * accepted only on single-site when an exact site or legacy mapping already
         * names this account. Legacy import may run only after that exact read-only
         * comparison, so an arbitrary acct_ query value can never mint a mapping.
         *
         * @since 3.8.4
         */
        private function spp_validated_onboarding_return_account(
            \SplitPay\Frontend\VendorConnectShortcode $identity,
            int $user_id,
            string $mode,
            string $account_id,
            string $return_token,
            bool $bound_return
        ) : string {
            if ( !in_array( $mode, array('test', 'live'), true ) ) {
                return '';
            }
            $account_id = trim( $account_id );
            if ( $user_id <= 0 || $account_id === '' ) {
                return '';
            }
            $site_accounts = $identity->siteScopedAccountsForUser( $user_id );
            $site_account = trim( (string) ($site_accounts[$mode] ?? '') );
            if ( $return_token !== '' ) {
                return ( $bound_return && $site_account === $account_id ? $site_account : '' );
            }
            if ( function_exists( 'is_multisite' ) && is_multisite() ) {
                return '';
            }
            if ( $site_account === $account_id ) {
                return $site_account;
            }
            if ( !function_exists( 'get_user_meta' ) ) {
                return '';
            }
            $legacy_mode_account = trim( (string) get_user_meta( $user_id, 'spp_connect_acct_' . $mode, true ) );
            $opposite_mode = ( $mode === 'test' ? 'live' : 'test' );
            $legacy_opposite_account = trim( (string) get_user_meta( $user_id, 'spp_connect_acct_' . $opposite_mode, true ) );
            $legacy_account = ( $legacy_mode_account !== '' ? $legacy_mode_account : trim( (string) get_user_meta( $user_id, 'account_id', true ) ) );
            if ( $legacy_account !== $account_id ) {
                return '';
            }
            if ( $legacy_mode_account === '' && $legacy_opposite_account !== '' ) {
                try {
                    $resolved = ( new \SplitPay\Core\ConnectedAccounts() )->resolveAccountIdForVendor( $account_id, $mode );
                    $reason = (string) ($resolved['reason'] ?? '');
                    $resolved_id = trim( (string) ($resolved['id'] ?? '') );
                    if ( !in_array( $reason, array('native', 'resolved'), true ) || $resolved_id !== $account_id ) {
                        return '';
                    }
                } catch ( \Throwable $exception ) {
                    return '';
                }
            }
            $imported = $identity->siteScopedAccountForUser( $user_id, $mode );
            return ( $imported === $account_id ? $imported : '' );
        }

        /** A refresh/failure URL may delete only its still-pending exact account. */
        private function spp_onboarding_failure_is_pending(
            \SplitPay\Frontend\VendorConnectShortcode $identity,
            int $user_id,
            string $mode,
            string $account_id
        ) : bool {
            if ( !in_array( $mode, array('test', 'live'), true ) || $user_id <= 0 || $account_id === '' ) {
                return false;
            }
            $state = $identity->siteScopedVendorState( $user_id, $mode );
            return (string) ($state['account_id'] ?? '') === $account_id && empty( $state['onboarded'] );
        }

        /** Exact provider proof used before a failure URL may delete an account. */
        private function spp_provider_onboarding_is_completed( $account, string $expected_account_id ) : bool {
            $provider_account_id = ( is_object( $account ) && isset( $account->id ) ? trim( (string) $account->id ) : '' );
            return $provider_account_id !== '' && hash_equals( trim( $expected_account_id ), $provider_account_id ) && \SplitPay\Frontend\VendorConnectShortcode::onboardingSubmitted( $account );
        }

        public function get_random_email( $username_length = 6 ) {
            $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $randomName = '';
            for ($j = 0; $j < $username_length; $j++) {
                $randomName .= $characters[wp_rand( 0, strlen( $characters ) - 1 )];
            }
            $fullAddress = $randomName . '@' . 'mailinator.com';
            return $fullAddress;
        }

        public function get_stripe_mode() {
            $stripe_mode = 'live';
            $woo_stripe_settings = get_option( 'woocommerce_stripe_settings' );
            if ( isset( $woo_stripe_settings['testmode'] ) ) {
                $stripe_mode = ( $woo_stripe_settings['testmode'] == 'yes' ? 'test' : 'live' );
            }
            return $stripe_mode;
        }

        /**
         * The Stripe mode an account is being connected in *right now*.
         *
         * Used to stamp bsd_strp_accnt.bsd_account_mode at every sync /
         * onboard / manual-add insert (3.7.5). The key prefix is the source
         * of truth — an `sk_test_`/`rk_test_` key produces test-mode Connect
         * accounts no matter what the testmode flag says, and vice-versa — so
         * we read the actual secret key SCA uses (stp_retrieve_keys(), which
         * resolves the active mode's candidate) and classify by prefix. If the
         * key is missing or unrecognised, there is no verified mode to stamp.
         *
         * @since 3.7.5
         * @return string 'test'|'live'|''
         */
        public function current_connect_mode() {
            $keys = $this->stp_retrieve_keys();
            $secret_key = ( is_array( $keys ) && !empty( $keys['secret_key'] ) ? $keys['secret_key'] : '' );
            if ( is_string( $secret_key ) && class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                $actual_mode = \SplitPay\Core\PlatformDetector::secretKeyMode( $secret_key );
                if ( $actual_mode !== '' ) {
                    return $actual_mode;
                }
            }
            return '';
        }

        /**
         * One-time backfill of bsd_account_mode for accounts cached before the
         * column existed (migration-377). For each undetected ('') row we ask
         * Stripe which mode the account actually lives in: retrieve it with the
         * platform's TEST key (success ⇒ test) then the LIVE key (success ⇒
         * live); if neither key can see it, mark 'unknown'. The key prefix that
         * successfully resolves the account is the source of truth — Stripe
         * itself rejects a cross-mode retrieve with resource_missing.
         *
         * Safety / cost controls:
         *   - Sentinel option `bsd_split_pay_377_modes_detected` short-circuits
         *     once every row is resolved (set only when no '' rows remain).
         *   - A 90s transient lock bounds work to one pass per 90s, so large
         *     sites backfill over a few admin loads instead of hammering Stripe
         *     on every page.
         *   - Capped at 25 retrieves per pass.
         *   - If NO platform key is configured we bail WITHOUT marking anything
         *     and WITHOUT setting the sentinel, so reconciliation resumes once a
         *     key is entered. Read-only against Stripe; wrapped so it can never
         *     fatal an admin page.
         *
         * @since 3.7.5
         * @return void
         */
        public function reconcile_account_modes() {
            try {
                if ( get_option( 'bsd_split_pay_377_modes_detected', false ) ) {
                    return;
                }
                if ( function_exists( 'current_user_can' ) && !current_user_can( 'manage_woocommerce' ) ) {
                    return;
                }
                // Throttle: at most one pass per 90s while incomplete.
                if ( get_transient( 'spp_377_reconcile_lock' ) ) {
                    return;
                }
                set_transient( 'spp_377_reconcile_lock', 1, 90 );
                global $wpdb;
                $table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
                // Column must exist (migration-377 runs first); bail quietly if not.
                $has_col = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS
					 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', $table, 'bsd_account_mode' ) );
                if ( (int) $has_col === 0 ) {
                    return;
                }
                // Gather candidate platform keys for each mode (deduped, non-empty).
                $wc = get_option( 'woocommerce_stripe_settings' );
                $wc = ( is_array( $wc ) ? $wc : array() );
                $test_keys = array_values( array_unique( array_filter( array((string) get_option( 'spp_wc_stripe_test_secret_key', '' ), (string) get_option( 'stripe_test_api_secret_key', '' ), ( isset( $wc['test_secret_key'] ) ? (string) $wc['test_secret_key'] : '' )) ) ) );
                $live_keys = array_values( array_unique( array_filter( array((string) get_option( 'spp_wc_stripe_live_secret_key', '' ), (string) get_option( 'stripe_api_secret_key', '' ), ( isset( $wc['secret_key'] ) ? (string) $wc['secret_key'] : '' )) ) ) );
                // No key at all → can't detect anything; leave rows '' and retry
                // on a future load once a key is configured.
                if ( empty( $test_keys ) && empty( $live_keys ) ) {
                    return;
                }
                $rows = $wpdb->get_results( "SELECT bsd_sat_id, bsd_account_id FROM {$table} WHERE bsd_account_mode = '' LIMIT 25", ARRAY_A );
                // Nothing left to detect → mark complete so we stop checking.
                if ( empty( $rows ) ) {
                    update_option( 'bsd_split_pay_377_modes_detected', '1' );
                    return;
                }
                if ( file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                    require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
                }
                if ( !class_exists( '\\Stripe\\StripeClient' ) ) {
                    return;
                    // SDK unavailable; try again next pass.
                }
                foreach ( $rows as $row ) {
                    $account_id = ( isset( $row['bsd_account_id'] ) ? trim( (string) $row['bsd_account_id'] ) : '' );
                    $sat_id = (int) $row['bsd_sat_id'];
                    // Blank/garbage id can't be resolved — flag unknown so it
                    // stops blocking the sentinel.
                    if ( $account_id === '' || strpos( $account_id, 'acct_' ) !== 0 ) {
                        $wpdb->update( $table, array(
                            'bsd_account_mode' => 'unknown',
                        ), array(
                            'bsd_sat_id' => $sat_id,
                        ) );
                        continue;
                    }
                    $detected = $this->detect_account_mode( $account_id, $test_keys, $live_keys );
                    $wpdb->update( $table, array(
                        'bsd_account_mode' => $detected,
                    ), array(
                        'bsd_sat_id' => $sat_id,
                    ) );
                }
                // Finalize as soon as no undetected rows remain (every account is
                // now test/live/unknown). For > 25 blanks a single pass can't
                // clear them all, so the sentinel stays unset and the next
                // eligible pass (after the lock expires) continues — the
                // empty-rows branch above is the other place it completes.
                $remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE bsd_account_mode = ''" );
                if ( $remaining === 0 ) {
                    update_option( 'bsd_split_pay_377_modes_detected', '1' );
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( '\\WC_Stripe_Logger' ) && method_exists( '\\WC_Stripe_Logger', 'debug' ) ) {
                    \WC_Stripe_Logger::debug( '[SPP reconcile_account_modes] ' . $e->getMessage() );
                }
            }
        }

        /**
         * 3.8.0 — re-derive EVERY connected account's mode directly from Stripe and
         * correct any tag that was stamped from the sync-time key instead of the
         * account's real mode. This is the durable fix for the live/test
         * false-"mismatch": a live account wrongly cached as 'test'
         * gets re-tagged 'live' here. One-time, throttled (60s),
         * cursor-paged (25/pass). Only overwrites with a DEFINITIVE test/live
         * answer — never blanks a known tag to 'unknown' when that mode's key isn't
         * configured. Self-heal on transfer success keeps it correct afterwards.
         */
        public function reverify_account_modes_380() {
            try {
                if ( get_option( 'bsd_spp_380_modes_reverified', false ) ) {
                    return;
                }
                if ( function_exists( 'current_user_can' ) && !current_user_can( 'manage_woocommerce' ) ) {
                    return;
                }
                if ( get_transient( 'spp_380_reverify_lock' ) ) {
                    return;
                }
                set_transient( 'spp_380_reverify_lock', 1, 60 );
                global $wpdb;
                $table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
                $has_col = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS
					 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', $table, 'bsd_account_mode' ) );
                if ( (int) $has_col === 0 ) {
                    return;
                }
                // All configured platform keys, classified by PREFIX (sk_test_/sk_live_)
                // — not by which option slot they sit in, so a mis-slotted key can't
                // mislead us.
                $wc = get_option( 'woocommerce_stripe_settings' );
                $wc = ( is_array( $wc ) ? $wc : array() );
                $cand = array(
                    (string) get_option( 'spp_wc_stripe_test_secret_key', '' ),
                    (string) get_option( 'spp_wc_stripe_live_secret_key', '' ),
                    (string) get_option( 'stripe_test_api_secret_key', '' ),
                    (string) get_option( 'stripe_api_secret_key', '' ),
                    ( isset( $wc['test_secret_key'] ) ? (string) $wc['test_secret_key'] : '' ),
                    ( isset( $wc['secret_key'] ) ? (string) $wc['secret_key'] : '' )
                );
                $keys = array();
                // key => prefix-mode
                foreach ( array_unique( array_filter( $cand ) ) as $k ) {
                    $pm = ( strpos( $k, 'sk_test_' ) === 0 || strpos( $k, 'rk_test_' ) === 0 ? 'test' : (( strpos( $k, 'sk_live_' ) === 0 || strpos( $k, 'rk_live_' ) === 0 ? 'live' : '' )) );
                    if ( $pm !== '' ) {
                        $keys[$k] = $pm;
                    }
                }
                if ( empty( $keys ) ) {
                    return;
                    // no keys yet — retry on a later load
                }
                if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) && file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                    require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
                }
                if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) ) {
                    return;
                }
                // AUTHORITATIVE: a platform key's accounts.all() lists ONLY its own
                // mode's connected accounts. A per-account retrieve can falsely see an
                // account across modes (verified on a real store: a live vendor's id
                // resolved under a test key too) — which is exactly what mis-tagged a
                // live account as 'test'. Build acct_id => mode from the lists, then
                // correct stored rows. Keys that error (OAuth/connected-scoped) skip.
                $auth = array();
                // acct_id => mode
                $labels = array();
                // acct_id => array(name,email)
                $email_name = array();
                // email   => good org name (live accounts carry these)
                // 3.8.0 (Issue 3 hardening): track whether EVERY configured key listed
                // successfully. If a key throws (transient API error / connected-scoped),
                // we still apply what the successful listings prove, but we do NOT mark
                // the reverify complete — a later load retries the missing mode so a
                // transiently-unlistable account is never permanently left on a stale tag.
                $all_listed = true;
                foreach ( $keys as $key => $mode ) {
                    try {
                        $accts = ( new \SplitPay\Core\StripeService($key) )->listAccounts( array(
                            'limit' => 100,
                        ) );
                    } catch ( \Throwable $e ) {
                        $all_listed = false;
                        // this mode could not be enumerated this pass
                        continue;
                    }
                    if ( !$accts || empty( $accts->data ) ) {
                        continue;
                    }
                    foreach ( $accts->data as $a ) {
                        $id = ( isset( $a->id ) ? (string) $a->id : '' );
                        if ( $id === '' ) {
                            continue;
                        }
                        // 3.8.0 (Issue 3 hardening): seen-in-both → 'unknown'. A platform
                        // key's accounts.all() lists only its own mode, but a cross-mode
                        // leak (the same id surfacing under more than one mode's listing)
                        // must NOT let the last-iterated key win and force a possibly-wrong
                        // tag. Mirror detect_account_mode()'s contract: ambiguous → 'unknown'
                        // (still dropdown-included, never mislabeled).
                        if ( !isset( $auth[$id] ) ) {
                            $auth[$id] = $mode;
                        } elseif ( $auth[$id] !== $mode ) {
                            $auth[$id] = 'unknown';
                        }
                        $nm = '';
                        if ( !empty( $a->business_profile->name ) ) {
                            $nm = (string) $a->business_profile->name;
                        } elseif ( !empty( $a->settings->dashboard->display_name ) ) {
                            $nm = (string) $a->settings->dashboard->display_name;
                        }
                        $em = ( !empty( $a->email ) ? (string) $a->email : '' );
                        $labels[$id] = array(
                            'name'  => $nm,
                            'email' => $em,
                        );
                        if ( $nm !== '' && $em !== '' && empty( $email_name[$em] ) ) {
                            $email_name[$em] = $nm;
                        }
                    }
                }
                if ( empty( $auth ) ) {
                    return;
                    // couldn't list (only connected-scoped keys) — retry next load
                }
                $platform_id = (string) get_option( 'spp_platform_account_id', '' );
                $fixed = 0;
                $fixed_ids = array();
                // accounts whose mode was re-tagged this pass
                $rows = $wpdb->get_results( "SELECT bsd_sat_id, bsd_account_id, bsd_account_name, bsd_account_mode FROM {$table}", ARRAY_A );
                foreach ( (array) $rows as $r ) {
                    $sat = (int) $r['bsd_sat_id'];
                    $id = trim( (string) $r['bsd_account_id'] );
                    $nm = (string) $r['bsd_account_name'];
                    if ( $id === '' ) {
                        continue;
                    }
                    // Drop the platform's OWN account if it was mis-stored as a vendor
                    // (name === id signature, or the known platform id) — it can never
                    // be paid and clutters the mode dropdowns.
                    if ( $nm === $id || $platform_id !== '' && $id === $platform_id ) {
                        $wpdb->delete( $table, array(
                            'bsd_sat_id' => $sat,
                        ) );
                        $fixed++;
                        continue;
                    }
                    if ( isset( $auth[$id] ) && (string) $r['bsd_account_mode'] !== $auth[$id] ) {
                        $wpdb->update( $table, array(
                            'bsd_account_mode' => $auth[$id],
                        ), array(
                            'bsd_sat_id' => $sat,
                        ) );
                        $fixed++;
                        $fixed_ids[$id] = true;
                    }
                    // Backfill a blank label: own Stripe name → live twin's name (by
                    // email) → email, so test rows stop rendering as " - email".
                    if ( $nm === '' ) {
                        $best = '';
                        if ( isset( $labels[$id] ) ) {
                            $best = $labels[$id]['name'];
                            if ( $best === '' && $labels[$id]['email'] !== '' && !empty( $email_name[$labels[$id]['email']] ) ) {
                                $best = $email_name[$labels[$id]['email']];
                            }
                            if ( $best === '' ) {
                                $best = $labels[$id]['email'];
                            }
                        }
                        if ( $best !== '' ) {
                            $wpdb->update( $table, array(
                                'bsd_account_name' => $best,
                            ), array(
                                'bsd_sat_id' => $sat,
                            ) );
                        }
                    }
                }
                // 3.8.0 (Issue 3 hardening): clear ONLY the mismatch-banner entries whose
                // account was actually re-tagged this pass, instead of nuking the whole
                // option — a still-valid mismatch for a DIFFERENT vendor must keep warning.
                if ( !empty( $fixed_ids ) ) {
                    $notices = get_option( 'bsd_spp_mode_mismatch_notices', array() );
                    if ( is_array( $notices ) && $notices ) {
                        $changed = false;
                        foreach ( $notices as $nk => $nv ) {
                            $acct = ( isset( $nv['account'] ) ? (string) $nv['account'] : '' );
                            if ( $acct !== '' && isset( $fixed_ids[$acct] ) ) {
                                unset($notices[$nk]);
                                $changed = true;
                            }
                        }
                        if ( $changed ) {
                            if ( $notices ) {
                                update_option( 'bsd_spp_mode_mismatch_notices', $notices, false );
                            } else {
                                delete_option( 'bsd_spp_mode_mismatch_notices' );
                            }
                        }
                    }
                }
                // Mark complete ONLY when every configured key listed successfully — a
                // partial pass (a mode that couldn't be enumerated) must retry on a
                // later load rather than freeze a possibly-stale tag forever.
                if ( $all_listed ) {
                    update_option( 'bsd_spp_380_modes_reverified', '1' );
                    delete_option( 'bsd_spp_380_reverify_cursor' );
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( '\\WC_Stripe_Logger' ) && method_exists( '\\WC_Stripe_Logger', 'debug' ) ) {
                    \WC_Stripe_Logger::debug( '[SPP reverify_account_modes_380] ' . $e->getMessage() );
                }
            }
        }

        /**
         * Resolve one account's Stripe mode from the MODE-AUTHORITATIVE
         * `accounts->all()` listing — a test key lists ONLY test-mode connected
         * accounts and a live key ONLY live-mode ones, so list membership is
         * proof of mode. We deliberately do NOT use a per-account retrieve():
         * a platform's TEST key can successfully retrieve a genuinely LIVE
         * connected account (verified in production — a live vendor's id
         * resolved under the test key too), which is exactly what stamped a
         * live account as 'test' and produced the false live/test transfer
         * "mismatch". See reverify_account_modes_380() for the same authority.
         *
         * Return contract (NEVER positively assert a mode we can't prove, but
         * NEVER return '' — the reconcile backfill selects WHERE bsd_account_mode
         * = '' and only finalizes its sentinel when no '' rows remain, so a '' here
         * would re-list accounts on every admin load forever):
         *   'test'|'live' — id is in exactly one successfully-listed mode.
         *   'unknown'     — anything we cannot positively prove this pass: proven
         *                   absent from both listable modes, ambiguous (seen in
         *                   both — a cross-mode leak), or a needed mode could not
         *                   be enumerated. 'unknown' is treated as "don't block /
         *                   behave as pre-3.7.5" by every reader, lets the loop
         *                   terminate, and is overwritten by setAccountMode() on
         *                   the first successful transfer (self-heal) or by
         *                   reverify_account_modes_380().
         *
         * @since 3.7.5
         * @param string   $account_id Stripe Connect account id (acct_…).
         * @param string[] $test_keys  Candidate test-mode secret keys.
         * @param string[] $live_keys  Candidate live-mode secret keys.
         * @return string 'test'|'live'|'unknown'
         */
        private function detect_account_mode( $account_id, array $test_keys, array $live_keys ) {
            $seen_test = $this->account_listed_in_mode( $account_id, $test_keys );
            $seen_live = $this->account_listed_in_mode( $account_id, $live_keys );
            // 'present' | 'absent' | 'unknown' (could not enumerate that mode).
            if ( $seen_test === 'present' && $seen_live !== 'present' ) {
                return 'test';
            }
            if ( $seen_live === 'present' && $seen_test !== 'present' ) {
                return 'live';
            }
            // Could not positively prove a single mode (proven-absent in both,
            // seen in both = cross-mode leak, or a mode unenumerable). Return
            // 'unknown' — never '' — so the backfill loop terminates and the
            // transfer-success self-heal / reverify pass tags it correctly.
            return 'unknown';
        }

        /**
         * Is $account_id present in the connected-account list of ANY of $keys?
         * Uses the MODE-AUTHORITATIVE accounts->all() listing (mode-scoped) via
         * StripeService::listAccounts() — routing through StripeService (instead of
         * a raw new \Stripe\StripeClient) keeps the SDK-collision guard effective,
         * matching reverify_account_modes_380(). Pages until the id is found or the
         * list is exhausted.
         *
         * @since 3.7.5.1
         * @param string   $account_id
         * @param string[] $keys Candidate secret keys for ONE mode.
         * @return string 'present'|'absent'|'unknown' ('unknown' = no key could enumerate this mode)
         */
        private function account_listed_in_mode( $account_id, array $keys ) {
            if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) && file_exists( SPP_PLUGIN_DIR . '/includes/vendor/autoload.php' ) ) {
                require_once SPP_PLUGIN_DIR . '/includes/vendor/autoload.php';
            }
            if ( !class_exists( '\\SplitPay\\Core\\StripeService' ) ) {
                return 'unknown';
                // SDK unavailable — cannot enumerate this mode.
            }
            foreach ( $keys as $key ) {
                try {
                    $service = new \SplitPay\Core\StripeService($key);
                    $params = array(
                        'limit' => 100,
                    );
                    $guard = 0;
                    do {
                        $accts = $service->listAccounts( $params );
                        if ( $accts && !empty( $accts->data ) ) {
                            foreach ( $accts->data as $a ) {
                                if ( isset( $a->id ) && (string) $a->id === $account_id ) {
                                    return 'present';
                                }
                            }
                        }
                        $has_more = $accts && !empty( $accts->has_more ) && !empty( $accts->data );
                        if ( $has_more ) {
                            $last = end( $accts->data );
                            $params['starting_after'] = ( isset( $last->id ) ? $last->id : null );
                        }
                    } while ( $has_more && !empty( $params['starting_after'] ) && ++$guard < 50 );
                    // This key successfully enumerated its whole mode and the id
                    // was not in it → authoritative 'absent' for this mode.
                    return 'absent';
                } catch ( \Throwable $e ) {
                    // OAuth/connected-scoped or auth error: this key can't list.
                    // Try the next candidate before giving up on the mode.
                    continue;
                }
            }
            return 'unknown';
        }

        public function export_to_csv() {
            if ( isset( $_GET['action'] ) && $_GET['action'] == 'export_to_csv' ) {
                if ( check_admin_referer( 'action=export_to_csv', 'security' ) ) {
                    global $wpdb;
                    $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                    // 3.8.0: export the SAME view the admin is looking at — the selected Test/Live
                    // mode (from the Transfers switcher) plus any active integration_source +
                    // search filters, so the CSV equals the on-screen table.
                    $stripe_mode = ( class_exists( '\\SplitPay\\Core\\IntegrationModes' ) ? \SplitPay\Core\IntegrationModes::resolveViewMode( $_REQUEST ) : $this->get_stripe_mode() );
                    $export_where = '';
                    $export_args = array();
                    $export_src = ( isset( $_REQUEST['integration_source'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['integration_source'] ) ) : '' );
                    if ( $export_src !== '' ) {
                        $export_where .= ' AND integration_source = %s';
                        $export_args[] = $export_src;
                    }
                    $export_search = ( isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '' );
                    if ( $export_search !== '' ) {
                        $export_where .= ' AND transfer_destination LIKE %s';
                        $export_args[] = '%' . $wpdb->esc_like( $export_search ) . '%';
                    }
                    $sql = "SELECT COUNT(id) FROM {$table_name} WHERE stripe_mode = %s" . $export_where;
                    // $table_name is the constant log table; every user value is a bound placeholder.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table identifier; user values bound via placeholders.
                    $result = $wpdb->get_var( $wpdb->prepare( $sql, array_merge( array($stripe_mode), $export_args ) ) );
                    if ( !empty( $result ) ) {
                        $total_rows = $result;
                        $per_page = 50;
                        $total_pages = ceil( $total_rows / $per_page );
                        if ( !empty( $total_pages ) ) {
                            $this->download_send_headers( 'stripe_transfer_log_' . $stripe_mode . '_' . gmdate( 'Y-m-d' ) . '.csv' );
                            for ($i = 0; $i <= $total_pages; $i++) {
                                $paged = $i;
                                $offset = $paged * $per_page;
                                $orderby = 'id';
                                $order = 'desc';
                                $sql = "SELECT\n\t\t\t\t\t\t\t\t\twc_order_id,\n\t\t\t\t\t\t\t\t\tcharge_date,\n\t\t\t\t\t\t\t\t\tintegration_source,\n\t\t\t\t\t\t\t\t\ttransfer_type,\n\t\t\t\t\t\t\t\t\ttransfer_type as level,\n\t\t\t\t\t\t\t\t\ttransfer_entered_value,\n\t\t\t\t\t\t\t\t\ttransfer_type as entered_variable,\n\t\t\t\t\t\t\t\t\titem_total,\n\t\t\t\t\t\t\t\t\t(transfer_amount - transfer_tax_value) as item_transfer_amount,\n\t\t\t\t\t\t\t\t\titem_tax_total,\n\t\t\t\t\t\t\t\t\ttax_transfer_type,\n\t\t\t\t\t\t\t\t\ttransfer_tax_value,\n\t\t\t\t\t\t\t\t\ttransfer_amount,\n\t\t\t\t\t\t\t\t\ttransfer_destination,\n\t\t\t\t\t\t\t\t\ttransfer_id,\n\t\t\t\t\t\t\t\t\tcharge_id\n\t\t\t\t\t\t\t\tFROM {$table_name}\n\t\t\t\t\t\t\t\tWHERE stripe_mode = %s" . $export_where . "\n\t\t\t\t\t\t\t\tORDER BY " . sanitize_sql_orderby( $orderby . ' ' . $order ) . '
								LIMIT %d OFFSET %d';
                                // $table_name is the constant log table; ORDER BY runs through sanitize_sql_orderby(); every user value is bound via prepare() placeholders.
                                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table identifier + sanitize_sql_orderby(); user values bound via placeholders.
                                $query_results = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array($stripe_mode), $export_args, array($per_page, $offset) ) ), ARRAY_A );
                                if ( $paged == 0 ) {
                                    $column_header = array(
                                        'Order ID',
                                        'Date',
                                        'Source',
                                        'Item',
                                        'Level',
                                        'Value',
                                        'Variable',
                                        'Item Total',
                                        'Item Transfer Amount',
                                        'Item Tax',
                                        'Tax Transfer Type',
                                        'Tax Transfer Amount',
                                        'Total Transfer Amount',
                                        'Connected Account',
                                        'Stripe Transfer ID',
                                        'Stripe Charge ID'
                                    );
                                    // Raw CSV file output (text/csv download via download_send_headers()
                                    // above) — not HTML. HTML-escaping here would corrupt the CSV
                                    // data, and there is no HTML/XSS surface in a downloaded CSV.
                                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                    echo $this->array2csv( $query_results, $column_header, true );
                                } else {
                                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                    echo $this->array2csv( $query_results, array(), false );
                                }
                            }
                        }
                    }
                    die;
                    // wp_redirect(admin_url('admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=transfers')); die;
                }
            }
        }

        public function array2csv( array &$array, $column_header, $is_header = false ) {
            if ( count( $array ) == 0 ) {
                return null;
            }
            ob_start();
            $df = fopen( 'php://output', 'w' );
            if ( $is_header ) {
                fputcsv( $df, $column_header );
            }
            foreach ( $array as $row ) {
                $tt = (int) $row['transfer_type'];
                $transfer_type = '';
                switch ( $tt ) {
                    case 0:
                        $transfer_type = 'Subtotal';
                        break;
                    case 1:
                    case 2:
                    case 5:
                    case 8:
                    case 9:
                    case 10:
                    case 11:
                        $transfer_type = 'Subtotal';
                        break;
                    case 3:
                    case 4:
                    case 6:
                    case 7:
                        $transfer_type = 'Shipping';
                        break;
                }
                $entered_variable = '';
                switch ( $tt ) {
                    case 0:
                        $entered_variable = ( !empty( $row['transfer_entered_value'] ) ? 'Percentage' : '' );
                        break;
                    case 1:
                    case 3:
                    case 5:
                    case 6:
                    case 8:
                    case 10:
                        $entered_variable = 'Percentage';
                        break;
                    case 2:
                    case 4:
                    case 7:
                    case 9:
                    case 11:
                        $entered_variable = 'Fixed';
                        break;
                }
                $level = '';
                switch ( $tt ) {
                    case 0:
                        $level = ( !empty( $row['transfer_entered_value'] ) ? 'Product' : '' );
                        break;
                    case 1:
                    case 2:
                    case 3:
                    case 4:
                        $level = 'Global';
                        break;
                    case 5:
                    case 6:
                    case 7:
                    case 8:
                    case 9:
                        $level = 'Product';
                        break;
                    case 10:
                    case 11:
                        $level = 'Variable';
                        break;
                }
                $source_labels = [
                    'woocommerce' => 'WooCommerce',
                    'fluentcart'  => 'FluentCart',
                ];
                $source_val = $source_labels[$row['integration_source'] ?? ''] ?? $row['integration_source'] ?? '';
                $tax_type_labels = [
                    'all'          => 'All (100%)',
                    'proportional' => 'Proportional',
                    ''             => '',
                ];
                $tax_type_val = $tax_type_labels[$row['tax_transfer_type'] ?? ''] ?? $row['tax_transfer_type'] ?? '';
                $refectored_row = array(
                    'wc_order_id'            => $row['wc_order_id'],
                    'charge_date'            => $row['charge_date'],
                    'integration_source'     => $source_val,
                    'transfer_type'          => $transfer_type,
                    'level'                  => $level,
                    'transfer_entered_value' => $row['transfer_entered_value'],
                    'entered_variable'       => $entered_variable,
                    'item_total'             => $row['item_total'] ?? '',
                    'item_transfer_amount'   => $row['item_transfer_amount'] ?? '',
                    'item_tax_total'         => $row['item_tax_total'] ?? '',
                    'tax_transfer_type'      => $tax_type_val,
                    'transfer_tax_value'     => $row['transfer_tax_value'] ?? '',
                    'transfer_amount'        => $row['transfer_amount'],
                    'transfer_destination'   => $row['transfer_destination'],
                    'transfer_id'            => $row['transfer_id'],
                    'charge_id'              => $row['charge_id'],
                );
                fputcsv( $df, $refectored_row );
            }
            // $df is the PHP output stream (fopen 'php://output'), not a filesystem path; WP_Filesystem cannot operate on php://output. fclose is the correct paired close.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a real file.
            fclose( $df );
            return ob_get_clean();
        }

        public function download_send_headers( $filename ) {
            // disable caching
            $now = gmdate( 'D, d M Y H:i:s' );
            header( 'Expires: Tue, 03 Jul 2001 06:00:00 GMT' );
            header( 'Cache-Control: max-age=0, no-cache, must-revalidate, proxy-revalidate' );
            header( "Last-Modified: {$now} GMT" );
            // force download
            header( 'Content-Type: application/force-download' );
            header( 'Content-Type: application/octet-stream' );
            header( 'Content-Type: application/download' );
            // disposition / encoding on response body
            header( "Content-Disposition: attachment;filename={$filename}" );
            header( 'Content-Transfer-Encoding: binary' );
        }

        public function update_connected_id_table() {
            \SplitPay\Core\ConnectedIdSchemaReconciler::reconcile();
        }

        public function update_log_table() {
            $bsd_log_table_created = get_option( 'bsd_log_table_created', false );
            if ( empty( $bsd_log_table_created ) ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                try {
                    // Schema migration: $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        // 3.8.3 (F2): re-activation after a retain-uninstall keeps the
                        // table (column already present) but sweeps this flag; only
                        // ALTER when the column is genuinely missing so the step is
                        // silent instead of logging "Duplicate column name".
                        if ( !$this->spp_table_has_column( $table_name, 'transfer_type' ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier.
                            $wpdb->query( 'ALTER TABLE ' . $table_name . ' ADD `transfer_type` tinyint(2) NOT NULL AFTER `stripe_mode`' );
                        }
                        update_option( 'bsd_log_table_created', '1.1' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
            if ( !empty( $bsd_log_table_created ) && $bsd_log_table_created == '1.1' ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                try {
                    // Schema migration: $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        if ( !$this->spp_table_has_column( $table_name, 'transfer_entered_value' ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier.
                            $wpdb->query( 'ALTER TABLE ' . $table_name . ' ADD `transfer_entered_value` decimal(10,2) NULL AFTER `transfer_amount`' );
                        }
                        update_option( 'bsd_log_table_created', '1.2' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
            if ( !empty( $bsd_log_table_created ) && $bsd_log_table_created == '1.2' ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                try {
                    // Schema migration: $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        if ( !$this->spp_table_has_column( $table_name, 'transfer_tax_value' ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier.
                            $wpdb->query( 'ALTER TABLE ' . $table_name . ' ADD `transfer_tax_value` decimal(10,2) NULL AFTER `transfer_amount`' );
                        }
                        update_option( 'bsd_log_table_created', '1.3' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
            if ( !empty( $bsd_log_table_created ) && $bsd_log_table_created == '1.3' ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                try {
                    // Schema migration: $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        // Same statement as before, minus any column that already exists.
                        $spp_add_clauses = array();
                        foreach ( array(
                            'item_total'           => 'ADD column `item_total` decimal(10,2) NULL AFTER `transfer_entered_value`',
                            'item_transfer_amount' => 'ADD column `item_transfer_amount` decimal(10,2) NULL AFTER `transfer_entered_value`',
                            'item_tax_total'       => 'ADD column `item_tax_total` decimal(10,2) NULL AFTER `transfer_entered_value`',
                            'tax_transfer_type'    => 'ADD column `tax_transfer_type` char(5) NOT NULL AFTER `transfer_entered_value`',
                        ) as $spp_column => $spp_clause ) {
                            if ( !$this->spp_table_has_column( $table_name, $spp_column ) ) {
                                $spp_add_clauses[] = $spp_clause;
                            }
                        }
                        if ( !empty( $spp_add_clauses ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); no bindable user input.
                            $wpdb->query( 'ALTER TABLE ' . $table_name . ' ' . implode( ', ', $spp_add_clauses ) );
                        }
                        update_option( 'bsd_log_table_created', '1.4' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
        }

        public function update_log_table_integration_source() {
            $bsd_log_table_integration_source = get_option( 'bsd_log_table_integration_source', false );
            if ( empty( $bsd_log_table_integration_source ) ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
                try {
                    // Schema migration: $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        // 3.8.3 (F2): add only the column(s) genuinely missing so a
                        // re-activation after a retain-uninstall (table kept, flag
                        // swept) stays silent instead of logging "Duplicate column name".
                        $spp_add_clauses = array();
                        if ( !$this->spp_table_has_column( $table_name, 'integration_source' ) ) {
                            $spp_add_clauses[] = "ADD COLUMN `integration_source` VARCHAR(30) DEFAULT 'woocommerce' NOT NULL";
                        }
                        if ( !$this->spp_table_has_column( $table_name, 'source_order_id' ) ) {
                            $spp_add_clauses[] = 'ADD COLUMN `source_order_id` VARCHAR(50) DEFAULT NULL';
                        }
                        if ( !empty( $spp_add_clauses ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier.
                            $wpdb->query( "ALTER TABLE {$table_name} " . implode( ', ', $spp_add_clauses ) );
                        }
                        update_option( 'bsd_log_table_integration_source', '1.0' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
        }

        public function update_account_id_table() {
            $spp_account_id_table = get_option( 'spp_account_id_table', false );
            if ( empty( $spp_account_id_table ) ) {
                global $wpdb;
                $table_name = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
                try {
                    // Schema migration: $table_name is the constant account table ($wpdb->prefix . SPP_STRP_ACCNT_TABLE); SHOW/ALTER take a constant identifier with no bindable user input.
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                    if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) == $table_name ) {
                        // 3.8.3 (F2): silent when the column already exists (re-activation
                        // after a retain-uninstall keeps the table but sweeps the flag).
                        if ( !$this->spp_table_has_column( $table_name, 'bsd_account_email' ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL on constant table identifier.
                            $wpdb->query( 'ALTER TABLE ' . $table_name . ' ADD `bsd_account_email` varchar(255) DEFAULT "" NOT NULL AFTER `bsd_account_name`' );
                        }
                        update_option( 'spp_account_id_table', '1.1' );
                    }
                } catch ( \Exception $e ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        error_log( '[BSD Split Pay for Stripe Connect Activation] Error updating database table: ' . $table_name );
                    }
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
        }

        /**
         * 3.8.3 (F2) — does a column already exist on one of our tables?
         *
         * The legacy plugins_loaded schema steps above ran `ALTER TABLE … ADD`
         * purely on a swept wp_option flag; after a retain-mode uninstall
         * (tables kept, options removed) re-activation re-ran every ADD and
         * wpdb logged "Duplicate column name" for each. Uncached on purpose: it
         * is called only from those one-shot steps.
         *
         * @param string $table_name Full (prefixed) table name.
         * @param string $column     Column name.
         * @return bool
         */
        private function spp_table_has_column( $table_name, $column ) {
            global $wpdb;
            try {
                return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS
					 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', $table_name, $column ) ) > 0;
            } catch ( \Throwable $e ) {
                // Unknown → behave exactly as before (attempt the ALTER).
                return false;
            }
        }

        public function create_connect_id_table() {
            \SplitPay\Core\ConnectedIdSchemaReconciler::reconcile();
        }

        /**
         * Validate the percentage fields on one global-routing row without
         * coercion. Returning false causes the entire submitted row to be
         * preserved rather than partially replacing its prior economics.
         *
         * @param array<string,mixed> $row Submitted/filtered settings row.
         */
        private function spp_global_row_percentages_are_valid( array $row ) : bool {
            $subtotalType = $row['bsd_spscwt_type'] ?? '';
            $shippingType = $row['bsd_global_shipping_type'] ?? '';
            if ( !is_string( $subtotalType ) || !in_array( $subtotalType, array('percentage', 'amount'), true ) || !is_string( $shippingType ) || !in_array( $shippingType, array('', 'percentage', 'amount'), true ) ) {
                return false;
            }
            if ( $subtotalType === 'percentage' && \SplitPay\Core\CurrencyHelper::normalizePercentage( $row['percentage_or_amount'] ?? null ) === null ) {
                return false;
            }
            if ( $shippingType === 'percentage' && \SplitPay\Core\CurrencyHelper::normalizePercentage( $row['bsd_global_shipping_percentage_amount'] ?? null ) === null ) {
                return false;
            }
            return true;
        }

        /** Match wpdb `%f`'s finite scalar coercion without accepting opaque values. */
        private function spp_legacy_global_number( $value, &$normalized ) : bool {
            if ( null === $value ) {
                $number = 0.0;
            } elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || is_string( $value ) ) {
                $number = (float) $value;
            } else {
                return false;
            }
            if ( function_exists( 'is_finite' ) && !is_finite( $number ) ) {
                return false;
            }
            $normalized = $number;
            return true;
        }

        /** Match wpdb's exhausted-format `%s` coercion for legacy shipping fields. */
        private function spp_legacy_global_string( $value, &$normalized ) : bool {
            if ( null === $value ) {
                $normalized = '';
                return true;
            }
            if ( !is_bool( $value ) && !is_int( $value ) && !is_float( $value ) && !is_string( $value ) ) {
                return false;
            }
            if ( is_float( $value ) && function_exists( 'is_finite' ) && !is_finite( $value ) ) {
                return false;
            }
            $normalized = (string) $value;
            return true;
        }

        /**
         * Reproduce the exact 3.8.3 row-level mutation predicates before coercion.
         *
         * The legacy loop used isset()/empty() before it ever called wpdb. A public
         * filter could therefore make one row a no-op by omitting (or setting null)
         * any required value without suppressing valid sibling rows. Only rows that
         * passed one of these predicates reached a database mutation.
         *
         * @param array<string,mixed> $row Submitted/filtered settings row.
         * @return string delete, mutate, or skip.
         */
        private function spp_legacy_global_row_action( array $row ) : string {
            if ( isset( $row['account_id'] ) && empty( $row['account_id'] ) ) {
                return ( isset( $row['id'] ) && !empty( $row['id'] ) ? 'delete' : 'skip' );
            }
            if ( isset( $row['account_id'] ) && !empty( $row['account_id'] ) && isset( $row['bsd_spscwt_type'] ) && !empty( $row['bsd_spscwt_type'] ) && isset( $row['percentage_or_amount'] ) ) {
                return 'mutate';
            }
            return 'skip';
        }

        /** Canonicalize one filtered row to the exact legacy wpdb scalar contract. */
        private function spp_legacy_global_row( array $row ) {
            if ( !array_key_exists( 'account_id', $row ) || !is_scalar( $row['account_id'] ) ) {
                return false;
            }
            $row['account_id'] = (string) $row['account_id'];
            if ( '' === $row['account_id'] ) {
                return ( isset( $row['id'] ) && is_scalar( $row['id'] ) && (int) $row['id'] > 0 ? $row : false );
            }
            if ( !isset( $row['bsd_spscwt_type'] ) || !is_scalar( $row['bsd_spscwt_type'] ) || '' === (string) $row['bsd_spscwt_type'] || !array_key_exists( 'percentage_or_amount', $row ) ) {
                return false;
            }
            $row['bsd_spscwt_type'] = (string) $row['bsd_spscwt_type'];
            if ( !$this->spp_legacy_global_number( $row['percentage_or_amount'], $row['percentage_or_amount'] ) ) {
                return false;
            }
            $shipping_type = $row['bsd_global_shipping_type'] ?? '';
            if ( !$this->spp_legacy_global_string( $shipping_type, $shipping_type ) ) {
                return false;
            }
            $row['bsd_global_shipping_type'] = $shipping_type;
            if ( !array_key_exists( 'bsd_global_shipping_percentage_amount', $row ) ) {
                $row['bsd_global_shipping_percentage_amount'] = '';
            }
            if ( !$this->spp_legacy_global_string( $row['bsd_global_shipping_percentage_amount'], $row['bsd_global_shipping_percentage_amount'] ) ) {
                return false;
            }
            return $row;
        }

        /** Exact positive fee cutover required by the runtime evidence gate. */
        private function spp_vendor_fee_cutover_is_valid() : bool {
            $cutover = get_option( 'spp_vendor_fee_allocation_cutover_v1', '' );
            if ( is_int( $cutover ) ) {
                return $cutover > 0;
            }
            return is_string( $cutover ) && preg_match( '/^[1-9][0-9]*$/D', $cutover ) === 1 && (string) (int) $cutover === $cutover;
        }

        /** Derive the same intended sequential/fee economics the runtime will use. */
        private function spp_global_rows_require_strict_economics( bool $writable ) : bool {
            $sequential = ( $writable ? isset( $_POST['spp_sequential_global_splits'] ) && wp_unslash( $_POST['spp_sequential_global_splits'] ) === '1' : get_option( 'spp_sequential_global_splits', '0' ) === '1' );
            $fee_was_enabled = get_option( 'spp_vendor_fee_allocation_enabled', '0' ) === '1';
            $fee_enabled = ( $writable ? isset( $_POST['spp_vendor_fee_allocation_enabled'] ) && wp_unslash( $_POST['spp_vendor_fee_allocation_enabled'] ) === '1' : $fee_was_enabled );
            $fee_evidence_required = $fee_enabled && ($this->spp_vendor_fee_cutover_is_valid() || $writable && !$fee_was_enabled);
            return $sequential || $fee_evidence_required;
        }

        /** Reject an invalid percentage row and retain its stored rule unchanged. */
        private function spp_reject_invalid_global_percentage_row( array &$rows, $rowKey ) : void {
            unset($rows[$rowKey]);
            if ( function_exists( 'add_settings_error' ) ) {
                add_settings_error(
                    'bsd_scsp_options_main',
                    'spp_invalid_percentage_' . md5( (string) $rowKey ),
                    esc_html__( 'Split Pay did not save this row because each percentage must be a number from 0 through 100. The previously saved row was kept.', 'bsd-woo-stripe-connect-split-pay' ),
                    'error'
                );
            }
        }

        public function store_selected_accounts() {
            // 3.7.5 static-analysis: $_POST always exists in PHP.
            if ( !empty( $_POST ) ) {
                if ( isset( $_POST['_wpnonce'] ) && wp_verify_nonce( $_POST['_wpnonce'], 'bsd_scsp_options_main-options' ) ) {
                    if ( isset( $_POST['option_page'] ) && wp_unslash( $_POST['option_page'] ) === 'bsd_scsp_options_main' ) {
                        // This admin_init handler performs direct DB writes, option writes,
                        // and invokes a public settings filter. A valid settings nonce does
                        // not grant authority by itself; fail before every mutation/filter.
                        if ( !current_user_can( 'manage_options' ) ) {
                            return;
                        }
                        if ( !function_exists( __NAMESPACE__ . '\\spp_product_settings_lock_acquire' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_read' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_reserve' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_finalize' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_generation_abort' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_global_preimage' ) || !function_exists( __NAMESPACE__ . '\\spp_product_settings_journal_global_postimage' ) || !spp_product_settings_lock_acquire() ) {
                            add_settings_error(
                                'bsd_scsp_options_main',
                                'spp_global_settings_busy',
                                esc_html__( 'Another Split Pay routing update is still running. Nothing was saved; try again in a moment.', 'bsd-woo-stripe-connect-split-pay' ),
                                'error'
                            );
                            return;
                        }
                        $global_settings_generation = spp_product_settings_generation_reserve( spp_product_settings_generation_read() );
                        if ( $global_settings_generation === '' ) {
                            spp_product_settings_lock_release();
                            add_settings_error(
                                'bsd_scsp_options_main',
                                'spp_global_settings_incomplete',
                                esc_html__( 'Another Split Pay routing update is incomplete. Nothing was saved; review it before trying again.', 'bsd-woo-stripe-connect-split-pay' ),
                                'error'
                            );
                            return;
                        }
                        $global_settings_write_complete = false;
                        $global_settings_failure = false;
                        try {
                            global $wpdb;
                            $table_prefix = $wpdb->prefix;
                            $table_name = $table_prefix . SPP_CONNECTED_ID_TABLE;
                            if ( !spp_product_settings_journal_global_preimage() ) {
                                throw new \RuntimeException('Split Pay could not preserve the global-routing preimage.');
                            }
                            $insert_array = array();
                            $spp_cb_writable = $this->spp_settings_checkboxes_writable();
                            $spp_strict_global_rows = $this->spp_global_rows_require_strict_economics( $spp_cb_writable );
                            if ( isset( $_POST['bsd_split_pay_stripe_connect_woo_stripe_connected_account'] ) && !empty( $_POST['bsd_split_pay_stripe_connect_woo_stripe_connected_account'] ) && isset( $_POST['bsd_spscwt_type'] ) && !empty( $_POST['bsd_spscwt_type'] ) ) {
                                foreach ( wp_unslash( $_POST['bsd_split_pay_stripe_connect_woo_stripe_connected_account'] ) as $bspscwsca_key => $bspscwsca_value ) {
                                    $percentage_or_amount = '0';
                                    $bsd_global_shipping_percentage_amount = '0';
                                    $insert_array[$bspscwsca_key]['account_id'] = sanitize_text_field( $bspscwsca_value );
                                    if ( isset( $_POST['bsd_connected_acc_primary_id'][$bspscwsca_key] ) && !empty( $_POST['bsd_connected_acc_primary_id'][$bspscwsca_key] ) ) {
                                        $insert_array[$bspscwsca_key]['id'] = sanitize_text_field( wp_unslash( $_POST['bsd_connected_acc_primary_id'][$bspscwsca_key] ) );
                                    }
                                    if ( !empty( $insert_array[$bspscwsca_key]['account_id'] ) ) {
                                        if ( isset( $_POST['bsd_spscwt_type'][$bspscwsca_key] ) && !empty( $_POST['bsd_spscwt_type'][$bspscwsca_key] ) ) {
                                            $insert_array[$bspscwsca_key]['bsd_spscwt_type'] = sanitize_text_field( wp_unslash( $_POST['bsd_spscwt_type'][$bspscwsca_key] ) );
                                        }
                                        if ( ($insert_array[$bspscwsca_key]['bsd_spscwt_type'] ?? '') == 'percentage' ) {
                                            if ( isset( $_POST['bsd_split_pay_stripe_connect_woo_transfer_percentage'][$bspscwsca_key] ) ) {
                                                $percentage_or_amount = sanitize_text_field( wp_unslash( $_POST['bsd_split_pay_stripe_connect_woo_transfer_percentage'][$bspscwsca_key] ) );
                                            }
                                        } elseif ( ($insert_array[$bspscwsca_key]['bsd_spscwt_type'] ?? '') == 'amount' ) {
                                            if ( isset( $_POST['bsd_spscwt_amount'][$bspscwsca_key] ) ) {
                                                $percentage_or_amount = sanitize_text_field( wp_unslash( $_POST['bsd_spscwt_amount'][$bspscwsca_key] ) );
                                            }
                                        }
                                        if ( $percentage_or_amount === '' ) {
                                            $percentage_or_amount = '0';
                                        }
                                        if ( isset( $_POST['bsd_global_shipping_type'][$bspscwsca_key] ) && !empty( $_POST['bsd_global_shipping_type'][$bspscwsca_key] ) ) {
                                            $insert_array[$bspscwsca_key]['bsd_global_shipping_type'] = sanitize_text_field( wp_unslash( $_POST['bsd_global_shipping_type'][$bspscwsca_key] ) );
                                        }
                                        if ( isset( $insert_array[$bspscwsca_key]['bsd_global_shipping_type'] ) && $insert_array[$bspscwsca_key]['bsd_global_shipping_type'] == 'percentage' ) {
                                            if ( isset( $_POST['bsd_global_shipping_percentage'][$bspscwsca_key] ) ) {
                                                $bsd_global_shipping_percentage_amount = sanitize_text_field( wp_unslash( $_POST['bsd_global_shipping_percentage'][$bspscwsca_key] ) );
                                            }
                                        } elseif ( isset( $insert_array[$bspscwsca_key]['bsd_global_shipping_type'] ) && $insert_array[$bspscwsca_key]['bsd_global_shipping_type'] == 'amount' ) {
                                            if ( isset( $_POST['bsd_global_shipping_amount'][$bspscwsca_key] ) ) {
                                                $bsd_global_shipping_percentage_amount = sanitize_text_field( wp_unslash( $_POST['bsd_global_shipping_amount'][$bspscwsca_key] ) );
                                            }
                                        }
                                        if ( $bsd_global_shipping_percentage_amount === '' ) {
                                            $bsd_global_shipping_percentage_amount = '0';
                                        }
                                        $insert_array[$bspscwsca_key]['percentage_or_amount'] = $percentage_or_amount;
                                        $insert_array[$bspscwsca_key]['bsd_global_shipping_percentage_amount'] = $bsd_global_shipping_percentage_amount;
                                    }
                                }
                                if ( !empty( $insert_array ) ) {
                                    // Recipient identity checks intentionally precede the public filter.
                                    // The complete filtered form is canonicalized and validated as one
                                    // unit below, before the first database mutation.
                                    foreach ( $insert_array as $row_key => $row ) {
                                        $account_id = trim( (string) ($row['account_id'] ?? '') );
                                        $row_id = ( isset( $row['id'] ) ? (int) $row['id'] : 0 );
                                        $existing = '';
                                        if ( $account_id !== '' && $row_id > 0 ) {
                                            $existing = (string) $wpdb->get_var( $wpdb->prepare( "SELECT bsd_connected_account_id FROM {$table_name} WHERE bsd_connected_id = %d LIMIT 1", $row_id ) );
                                        }
                                        $active_mode = $this->active_stripe_mode();
                                        if ( $this->spp_is_new_unpaired_recipient( $account_id, $existing, $active_mode ) ) {
                                            unset($insert_array[$row_key]);
                                            $msg = sprintf( 
                                                /* translators: 1: Stripe connected-account id, 2: active mode. */
                                                __( 'Split Pay did not select %1$s because it is not paired for %2$s mode. The previously saved selection, if any, was kept.', 'bsd-woo-stripe-connect-split-pay' ),
                                                $account_id,
                                                $active_mode
                                             );
                                            add_settings_error(
                                                'bsd_scsp_options_main',
                                                'spp_unpaired_recipient_' . md5( $account_id ),
                                                esc_html( $msg ),
                                                'error'
                                            );
                                            continue;
                                        }
                                        if ( $this->spp_is_new_inactive_recipient( $account_id, $existing, $active_mode ) ) {
                                            unset($insert_array[$row_key]);
                                            $msg = sprintf( 
                                                /* translators: %s: Stripe connected-account id. */
                                                __( 'Split Pay did not select %s because its transfers capability is inactive. The previously saved selection, if any, was kept.', 'bsd-woo-stripe-connect-split-pay' ),
                                                $account_id
                                             );
                                            add_settings_error(
                                                'bsd_scsp_options_main',
                                                'spp_inactive_recipient_' . md5( $account_id ),
                                                esc_html( $msg ),
                                                'error'
                                            );
                                        }
                                    }
                                    $insert_array = apply_filters( 'spp_global_connect_id_settings', $insert_array );
                                    if ( !is_array( $insert_array ) ) {
                                        throw new \RuntimeException('Split Pay global settings filter returned an invalid value.');
                                    }
                                    $canonical_rows = array();
                                    foreach ( $insert_array as $irk_key => $irk ) {
                                        if ( !is_array( $irk ) ) {
                                            throw new \RuntimeException('Split Pay global settings filter returned a malformed row.');
                                        }
                                        $row_action = $this->spp_legacy_global_row_action( $irk );
                                        if ( 'skip' === $row_action ) {
                                            continue;
                                        }
                                        if ( 'delete' === $row_action ) {
                                            // empty('0') and empty(false) were deletion candidates in
                                            // 3.8.3; normalize them to the canonical empty sentinel.
                                            $irk['account_id'] = '';
                                        }
                                        $canonical = $this->spp_legacy_global_row( $irk );
                                        if ( false === $canonical ) {
                                            throw new \RuntimeException('Split Pay global settings filter returned an incomplete or non-finite row.');
                                        }
                                        $is_delete = 'delete' === $row_action;
                                        if ( $spp_strict_global_rows && !$is_delete && !$this->spp_global_row_percentages_are_valid( $canonical ) ) {
                                            throw new \RuntimeException('Split Pay strict global economics rejected a filtered row.');
                                        }
                                        if ( $spp_strict_global_rows && !$is_delete ) {
                                            if ( 'percentage' === $canonical['bsd_spscwt_type'] ) {
                                                $canonical['percentage_or_amount'] = \SplitPay\Core\CurrencyHelper::normalizePercentage( $canonical['percentage_or_amount'] );
                                            }
                                            if ( 'percentage' === $canonical['bsd_global_shipping_type'] ) {
                                                $canonical['bsd_global_shipping_percentage_amount'] = \SplitPay\Core\CurrencyHelper::normalizePercentage( $canonical['bsd_global_shipping_percentage_amount'] );
                                            }
                                        }
                                        $canonical_rows[$irk_key] = $canonical;
                                    }
                                    foreach ( $canonical_rows as $irk ) {
                                        if ( isset( $irk['account_id'] ) && empty( $irk['account_id'] ) ) {
                                            if ( isset( $irk['id'] ) && !empty( $irk['id'] ) ) {
                                                $deleted = $wpdb->delete( $table_name, array(
                                                    'bsd_connected_id' => $irk['id'],
                                                ), array('%d') );
                                                if ( false === $deleted ) {
                                                    throw new \RuntimeException('Split Pay could not delete a global routing row.');
                                                }
                                            }
                                        }
                                        if ( isset( $irk['account_id'] ) && !empty( $irk['account_id'] ) && isset( $irk['bsd_spscwt_type'] ) && !empty( $irk['bsd_spscwt_type'] ) && isset( $irk['percentage_or_amount'] ) ) {
                                            if ( isset( $irk['id'] ) && !empty( $irk['id'] ) ) {
                                                $spp_update = array(
                                                    'bsd_connected_account_id'              => $irk['account_id'],
                                                    'bsd_spscwt_type'                       => $irk['bsd_spscwt_type'],
                                                    'bsd_spscwt_percentage_amount'          => $irk['percentage_or_amount'],
                                                    'bsd_global_shipping_type'              => ( isset( $irk['bsd_global_shipping_type'] ) ? $irk['bsd_global_shipping_type'] : '' ),
                                                    'bsd_global_shipping_percentage_amount' => ( isset( $irk['bsd_global_shipping_percentage_amount'] ) ? $irk['bsd_global_shipping_percentage_amount'] : '' ),
                                                );
                                                if ( !$spp_cb_writable ) {
                                                    // Fixed and shipping controls are not writable in this
                                                    // form state. Preserve their stored values instead of
                                                    // interpreting omitted/disabled inputs as replacements.
                                                    unset($spp_update['bsd_global_shipping_type'], $spp_update['bsd_global_shipping_percentage_amount']);
                                                    $spp_existing_rule = $wpdb->get_row( $wpdb->prepare( "SELECT bsd_spscwt_type, bsd_spscwt_percentage_amount FROM {$table_name} WHERE bsd_connected_id = %d LIMIT 1", (int) $irk['id'] ) );
                                                    if ( is_object( $spp_existing_rule ) && 'amount' === ($spp_existing_rule->bsd_spscwt_type ?? '') ) {
                                                        $spp_update['bsd_spscwt_type'] = 'amount';
                                                        $spp_update['bsd_spscwt_percentage_amount'] = $spp_existing_rule->bsd_spscwt_percentage_amount;
                                                    }
                                                }
                                                $updated = $wpdb->update(
                                                    $table_name,
                                                    $spp_update,
                                                    array(
                                                        'bsd_connected_id' => $irk['id'],
                                                    ),
                                                    array('%s', '%s', '%f'),
                                                    array('%d')
                                                );
                                                if ( false === $updated ) {
                                                    throw new \RuntimeException('Split Pay could not update a global routing row.');
                                                }
                                            } else {
                                                $inserted = $wpdb->insert( $table_name, array(
                                                    'bsd_connected_account_id'              => $irk['account_id'],
                                                    'bsd_spscwt_type'                       => $irk['bsd_spscwt_type'],
                                                    'bsd_spscwt_percentage_amount'          => $irk['percentage_or_amount'],
                                                    'bsd_global_shipping_type'              => ( isset( $irk['bsd_global_shipping_type'] ) ? $irk['bsd_global_shipping_type'] : '' ),
                                                    'bsd_global_shipping_percentage_amount' => ( isset( $irk['bsd_global_shipping_percentage_amount'] ) ? $irk['bsd_global_shipping_percentage_amount'] : '' ),
                                                ), array('%s', '%s', '%f') );
                                                if ( false === $inserted ) {
                                                    throw new \RuntimeException('Split Pay could not insert a global routing row.');
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                            if ( isset( $_POST['bsd_connected_acc_primary_remove_ids'] ) && !empty( $_POST['bsd_connected_acc_primary_remove_ids'] ) ) {
                                $remove_connected_ids = explode( ', ', sanitize_text_field( wp_unslash( $_POST['bsd_connected_acc_primary_remove_ids'] ) ) );
                                // 3.7.5 static-analysis: explode() of a non-empty string is always non-empty array.
                                foreach ( $remove_connected_ids as $rcik ) {
                                    if ( false === $wpdb->delete( $table_name, array(
                                        'bsd_connected_id' => $rcik,
                                    ), array('%d') ) ) {
                                        throw new \RuntimeException('Split Pay could not remove a global routing row.');
                                    }
                                }
                            }
                            // sc-7302: these money-option checkboxes render `disabled` on the
                            // free / lapsed-license tier (tab-main.php) and a disabled checkbox
                            // is NEVER submitted. The historic "absent == off -> write '0'"
                            // convention therefore force-zeroed any stored '1' on every save for
                            // those users. Only honour the "absent means the user unchecked it"
                            // branch when the checkbox was actually rendered ENABLED (writable);
                            // otherwise PRESERVE the stored value (no write). When writable, the
                            // normal uncheck -> '0' behaviour is unchanged.
                            if ( $spp_cb_writable ) {
                                $toggle_options = array(
                                    'sending_meta',
                                    'transfer_taxes',
                                    'transfer_email',
                                    'coupon_adjust_transfers',
                                    'spp_sequential_global_splits',
                                    'spp_shipping_class_split',
                                    'spp_delayed_transfers_enabled',
                                    'spp_enable_vendor_debt_ledger',
                                    'spp_vendor_fee_allocation_enabled',
                                    'spp_wcfm_identity_bound_generic_connect_enabled'
                                );
                                $vendor_fee_was_enabled = get_option( 'spp_vendor_fee_allocation_enabled', '0' ) === '1';
                                foreach ( $toggle_options as $toggle_option ) {
                                    $checked = isset( $_POST[$toggle_option] ) && wp_unslash( $_POST[$toggle_option] ) === '1';
                                    if ( $toggle_option === 'spp_vendor_fee_allocation_enabled' ) {
                                        if ( !$this->spp_save_vendor_fee_allocation_toggle( $checked, $vendor_fee_was_enabled ) ) {
                                            throw new \RuntimeException('Split Pay could not verify the fee-allocation transition.');
                                        }
                                        continue;
                                    }
                                    // 3.8.4: create-or-update. A plain WordPress option update silently skips
                                    // the write when the row is absent and the registered default already
                                    // equals the value, which failed this exact readback on every save.
                                    $toggle_persisted = spp_persist_option_exact( $toggle_option, ( $checked ? '1' : '0' ) );
                                    $fresh_toggle = spp_fresh_option_snapshot( $toggle_option );
                                    if ( !$toggle_persisted || empty( $fresh_toggle[1] ) || $fresh_toggle[0] !== (( $checked ? '1' : '0' )) ) {
                                        throw new \RuntimeException(sprintf(
                                            'Split Pay could not verify a global routing option (%s: exists=%s, stored=%s, expected=%s).',
                                            $toggle_option,
                                            ( empty( $fresh_toggle[1] ) ? 'no' : 'yes' ),
                                            ( is_scalar( $fresh_toggle[0] ) ? var_export( $fresh_toggle[0], true ) : gettype( $fresh_toggle[0] ) ),
                                            ( $checked ? '1' : '0' )
                                        ));
                                    }
                                }
                                // Fallback matches the engine/calculator default. Only these two
                                // values are meaningful; forged values cannot create a third mode.
                                $tax_transfer_type = ( isset( $_POST['tax_transfer_type'] ) ? sanitize_text_field( wp_unslash( $_POST['tax_transfer_type'] ) ) : 'partial' );
                                if ( !in_array( $tax_transfer_type, array('partial', 'all'), true ) ) {
                                    $tax_transfer_type = 'partial';
                                }
                                $tax_type_persisted = spp_persist_option_exact( 'tax_transfer_type', $tax_transfer_type );
                                $fresh_tax_type = spp_fresh_option_snapshot( 'tax_transfer_type' );
                                if ( !$tax_type_persisted || empty( $fresh_tax_type[1] ) || $fresh_tax_type[0] !== $tax_transfer_type ) {
                                    throw new \RuntimeException('Split Pay could not verify the tax routing option.');
                                }
                            }
                            $global_settings_write_complete = spp_product_settings_journal_global_postimage();
                            if ( !$global_settings_write_complete ) {
                                throw new \RuntimeException('Split Pay could not verify the complete global-routing postimage.');
                            }
                        } catch ( \Throwable $error ) {
                            $global_settings_write_complete = false;
                            $global_settings_failure = true;
                            // 3.8.4 — a restored save must leave a diagnosable trace. The admin
                            // notice stays generic; the exact reason goes to WooCommerce → Logs.
                            if ( function_exists( 'wc_get_logger' ) ) {
                                try {
                                    wc_get_logger()->error( 'Global Transfer Settings save was rolled back: ' . $error->getMessage(), array(
                                        'source' => 'split-pay',
                                    ) );
                                } catch ( \Throwable $log_error ) {
                                    // Logging must never mask the restore itself.
                                }
                            }
                        } finally {
                            $global_settings_finalized = ( $global_settings_write_complete ? spp_product_settings_generation_finalize( $global_settings_generation ) !== '' : spp_product_settings_generation_abort( $global_settings_generation ) !== '' );
                            spp_product_settings_lock_release();
                            if ( $global_settings_failure ) {
                                add_settings_error(
                                    'bsd_scsp_options_main',
                                    'spp_global_settings_restored',
                                    ( $global_settings_finalized ? esc_html__( 'Split Pay could not save the complete routing form, so its previous settings were restored.', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Split Pay could not save or fully restore the routing form. Review these settings before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ) ),
                                    'error'
                                );
                            } elseif ( !$global_settings_finalized ) {
                                add_settings_error(
                                    'bsd_scsp_options_main',
                                    'spp_global_settings_unverified',
                                    esc_html__( 'Split Pay saved the form but could not verify a complete routing state. Review the settings before processing new orders.', 'bsd-woo-stripe-connect-split-pay' ),
                                    'error'
                                );
                            }
                        }
                    }
                }
            }
        }

        /**
         * 3.8.0 (debt ledger): admin "Mark cleared" action for the Status-tab
         * outstanding-debt card. Zeroes ONE (account, mode, currency) debt bucket and
         * writes a writeoff audit event. Ledger-only — it moves NO money — so it is safe
         * to expose behind a nonce + manage_woocommerce capability. Redirects back to the
         * Status tab. Mirrors the admin_post pattern used by the marketplace cleanup.
         */
        public function spp_debt_writeoff() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            check_admin_referer( 'spp_debt_writeoff' );
            $account = ( isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '' );
            $mode = ( isset( $_POST['stripe_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['stripe_mode'] ) ) : '' );
            $currency = ( isset( $_POST['currency'] ) ? sanitize_text_field( wp_unslash( $_POST['currency'] ) ) : '' );
            $cleared = false;
            if ( $account !== '' && class_exists( '\\SplitPay\\Core\\VendorDebtLedger' ) ) {
                $cleared = \SplitPay\Core\VendorDebtLedger::writeOffChecked(
                    $account,
                    $mode,
                    $currency,
                    [
                        'note' => 'Written off from the Status tab by ' . wp_get_current_user()->user_login . '.',
                    ]
                );
            }
            wp_safe_redirect( add_query_arg( array(
                'page'           => 'bsd-split-pay-stripe-connect-woo-settings',
                'tab'            => 'status',
                'spp_debt_clear' => ( $cleared ? '1' : '0' ),
            ), admin_url( 'admin.php' ) ) );
            exit;
        }

        /**
         * Confirm one exact Test/Live account pair from Connect Status.
         * This changes local routing identity only; it does not call Stripe.
         */
        public function spp_confirm_account_pair() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            check_admin_referer( 'spp_confirm_account_pair' );
            $testId = ( isset( $_POST['test_account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['test_account_id'] ) ) : '' );
            $liveId = ( isset( $_POST['live_account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['live_account_id'] ) ) : '' );
            $result = ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ? ( new \SplitPay\Core\ConnectedAccounts() )->confirmModePair( $testId, $liveId ) : array(
                'success' => false,
                'reason'  => 'unavailable',
            ) );
            $status = ( !empty( $result['success'] ) ? 'paired' : (( ($result['reason'] ?? '') === 'conflict' ? 'conflict' : 'invalid' )) );
            $this->spp_account_pair_redirect( $status );
        }

        /**
         * 3.8.5 — the redirect URI the platform must register in Stripe (Connect
         * settings → Onboarding options → OAuth) for existing-account connection.
         */
        public static function spp_oauth_redirect_uri() : string {
            return admin_url( 'admin-post.php?action=spp_oauth_connect_return' );
        }

        /** 3.8.5 — the saved Stripe OAuth client ID (ca_…) for a mode, or ''. */
        public static function spp_oauth_client_id( string $mode ) : string {
            $id = trim( (string) get_option( ( $mode === 'live' ? 'spp_connect_oauth_client_id_live' : 'spp_connect_oauth_client_id_test' ), '' ) );
            return ( preg_match( '/^ca_[A-Za-z0-9]{10,}$/', $id ) ? $id : '' );
        }

        /**
         * 3.8.5 — the platform secret key for a mode: exactly the key "Refresh from
         * Stripe" lists accounts with (do_sync_all_modes_locked), so the account the
         * code exchange connects is the one the following sync imports.
         */
        public static function spp_oauth_platform_key( string $mode ) : string {
            if ( !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                return '';
            }
            $by_mode = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
            $first = $by_mode[( $mode === 'live' ? 'live' : 'test' )][0] ?? array();
            return ( !empty( $first['key'] ) ? trim( (string) $first['key'] ) : '' );
        }

        private function spp_oauth_back( string $status, string $message = '' ) {
            if ( $message !== '' ) {
                set_transient( 'spp_oauth_msg_' . get_current_user_id(), array(
                    'status'  => $status,
                    'message' => $message,
                ), 10 * MINUTE_IN_SECONDS );
            }
            wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=connect-status&spp_oauth=' . rawurlencode( $status ) . '#spp-oauth-connect' ) );
            exit;
        }

        /** 3.8.5 — save the Test/Live Stripe OAuth client IDs (public identifiers, not secrets). */
        public function spp_oauth_client_ids() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ), '', array(
                    'response' => 403,
                ) );
            }
            check_admin_referer( 'spp_oauth_client_ids' );
            $ids = array();
            foreach ( array('test', 'live') as $mode ) {
                $raw = ( isset( $_POST['client_id_' . $mode] ) ? trim( sanitize_text_field( wp_unslash( $_POST['client_id_' . $mode] ) ) ) : '' );
                if ( $raw !== '' && !preg_match( '/^ca_[A-Za-z0-9]{10,}$/', $raw ) ) {
                    $this->spp_oauth_back( 'error', __( 'That is not a Stripe OAuth client ID. It starts with ca_ and is shown in Stripe under Settings → Connect → Onboarding options → OAuth.', 'bsd-woo-stripe-connect-split-pay' ) );
                }
                $ids[$mode] = $raw;
            }
            update_option( 'spp_connect_oauth_client_id_test', $ids['test'], false );
            update_option( 'spp_connect_oauth_client_id_live', $ids['live'], false );
            $this->spp_oauth_back( 'saved', __( 'Stripe OAuth client IDs saved.', 'bsd-woo-stripe-connect-split-pay' ) );
        }

        /** 3.8.5 — send the administrator to Stripe's OAuth screen for an existing account. */
        public function spp_oauth_connect_start() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ), '', array(
                    'response' => 403,
                ) );
            }
            check_admin_referer( 'spp_oauth_connect_start' );
            $mode = ( isset( $_GET['spp_mode'] ) && $_GET['spp_mode'] === 'live' ? 'live' : 'test' );
            $client_id = self::spp_oauth_client_id( $mode );
            if ( $client_id === '' ) {
                $this->spp_oauth_back( 'error', ( $mode === 'live' ? __( 'Save the Live OAuth client ID first.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Save the Test OAuth client ID first.', 'bsd-woo-stripe-connect-split-pay' ) ) );
            }
            if ( self::spp_oauth_platform_key( $mode ) === '' ) {
                $this->spp_oauth_back( 'error', ( $mode === 'live' ? __( 'Save your Live platform secret key on the Integrations tab first.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Save your Test platform secret key on the Integrations tab first.', 'bsd-woo-stripe-connect-split-pay' ) ) );
            }
            $state = wp_generate_password( 40, false, false );
            set_transient( 'spp_oauth_state_' . hash( 'sha256', $state ), array(
                'user' => get_current_user_id(),
                'mode' => $mode,
            ), 30 * MINUTE_IN_SECONDS );
            $url = 'https://connect.stripe.com/oauth/authorize?' . http_build_query(
                array(
                    'response_type'  => 'code',
                    'client_id'      => $client_id,
                    'scope'          => 'read_write',
                    'stripe_landing' => 'login',
                    'state'          => $state,
                    'redirect_uri'   => self::spp_oauth_redirect_uri(),
                ),
                '',
                '&',
                PHP_QUERY_RFC3986
            );
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed Stripe host built above.
            wp_redirect( $url );
            exit;
        }

        /** 3.8.5 — Stripe returns here; exchange the code and list the newly connected account. */
        public function spp_oauth_connect_return() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ), '', array(
                    'response' => 403,
                ) );
            }
            $state = ( isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '' );
            $slot = 'spp_oauth_state_' . hash( 'sha256', $state );
            // Consume the state exactly once: Stripe revokes the connection when one
            // authorization code is redeemed twice, so a repeated or parallel callback
            // must never reach the exchange below.
            $ctx = false;
            if ( $state !== '' && spp_platform_state_lock_acquire() ) {
                $ctx = get_transient( $slot );
                if ( !delete_transient( $slot ) ) {
                    $ctx = false;
                }
                spp_platform_state_lock_release();
            }
            if ( !is_array( $ctx ) || (int) ($ctx['user'] ?? 0) !== get_current_user_id() ) {
                $this->spp_oauth_back( 'error', __( 'This Stripe response expired or was not started from this site. Start the connection again.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $mode = ( ($ctx['mode'] ?? '') === 'live' ? 'live' : 'test' );
            if ( !empty( $_GET['error'] ) ) {
                $why = ( isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_text_field( wp_unslash( $_GET['error'] ) ) );
                /* translators: %s: reason returned by Stripe. */
                $this->spp_oauth_back( 'error', sprintf( __( 'Stripe did not connect the account: %s', 'bsd-woo-stripe-connect-split-pay' ), $why ) );
            }
            $code = ( isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '' );
            $secret = self::spp_oauth_platform_key( $mode );
            if ( $code === '' || $secret === '' ) {
                $this->spp_oauth_back( 'error', __( 'Stripe did not return an authorization code, or the platform key for this mode is missing. Start the connection again.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            try {
                $token = ( new \Stripe\StripeClient($secret) )->oauth->token( array(
                    'grant_type' => 'authorization_code',
                    'code'       => $code,
                ) );
                $account = (string) ($token->stripe_user_id ?? '');
                $is_live = !empty( $token->livemode );
            } catch ( \Throwable $e ) {
                \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Existing Account Connect] ' . $e->getMessage() );
                /* translators: %s: reason returned by Stripe. */
                $this->spp_oauth_back( 'error', sprintf( __( 'Stripe did not connect the account: %s', 'bsd-woo-stripe-connect-split-pay' ), $e->getMessage() ) );
            }
            if ( $account === '' || (( $is_live ? 'live' : 'test' )) !== $mode ) {
                $this->spp_oauth_back( 'error', __( 'Stripe connected an account in the other mode. Start the connection again from the matching Test or Live button.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            $sync = $this->do_sync_all_modes();
            $listed = null;
            if ( !isset( $sync['error'] ) && class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
                foreach ( ( new \SplitPay\Core\ConnectedAccounts() )->getStoredAccounts( $mode ) as $row ) {
                    if ( (string) ($row['bsd_account_id'] ?? '') === $account ) {
                        $listed = $row;
                        break;
                    }
                }
            }
            if ( !is_array( $listed ) ) {
                $why = ( isset( $sync['error'] ) ? (string) $sync['error'] : __( 'the account list did not include it yet', 'bsd-woo-stripe-connect-split-pay' ) );
                /* translators: 1: Stripe account ID, 2: reason. */
                $this->spp_oauth_back( 'error', sprintf( __( 'Stripe connected %1$s, but Split Pay could not list it yet (%2$s). Click Refresh from Stripe below.', 'bsd-woo-stripe-connect-split-pay' ), $account, $why ) );
            }
            $label = trim( (string) ($listed['bsd_account_name'] ?? '') . ' ' . (string) ($listed['bsd_account_email'] ?? '') );
            $label = ( $label !== '' ? $label . ' (' . $account . ')' : $account );
            $this->spp_oauth_back( 'connected', ( $mode === 'live' ? sprintf( __( 'Connected %s in Live mode. It is listed under Connected accounts below and can now be chosen as a recipient.', 'bsd-woo-stripe-connect-split-pay' ), $label ) : sprintf( __( 'Connected %s in Test mode. It is listed under Connected accounts below and can now be chosen as a recipient.', 'bsd-woo-stripe-connect-split-pay' ), $label ) ) );
        }

        /** Remove one exact registry confirmation without touching Stripe. */
        public function spp_remove_account_pair() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            check_admin_referer( 'spp_remove_account_pair' );
            $testId = ( isset( $_POST['test_account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['test_account_id'] ) ) : '' );
            $liveId = ( isset( $_POST['live_account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['live_account_id'] ) ) : '' );
            $result = ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ? ( new \SplitPay\Core\ConnectedAccounts() )->removeModePair( $testId, $liveId ) : array(
                'success' => false,
            ) );
            $this->spp_account_pair_redirect( ( !empty( $result['success'] ) ? 'unpaired' : 'invalid' ) );
        }

        /** Redirect back to the only screen that owns account pairing. */
        private function spp_account_pair_redirect( string $status ) {
            wp_safe_redirect( add_query_arg( array(
                'page'            => 'bsd-split-pay-stripe-connect-woo-settings',
                'tab'             => 'connect-status',
                'spp_pair_status' => $status,
            ), admin_url( 'admin.php' ) ) );
            exit;
        }

        public function spp_vendor_options_process() {
            // 3.7.5 static-analysis: $_POST always exists in PHP.
            if ( !empty( $_POST ) && isset( $_POST['option_page'] ) && sanitize_key( wp_unslash( $_POST['option_page'] ) ) === 'spp_vendor_options' ) {
                // This handler is registered on admin_init, so reject an otherwise
                // valid vendor-settings POST before any option, role, filter, or DB work.
                if ( !current_user_can( 'manage_options' ) ) {
                    return;
                }
                $vendor_options_nonce = ( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '' );
                if ( wp_verify_nonce( $vendor_options_nonce, 'spp_vendor_options-options' ) ) {
                    if ( isset( $_POST['vendor_onboading'] ) && $_POST['vendor_onboading'] == '1' ) {
                        update_option( 'vendor_onboading', '1' );
                    } else {
                        update_option( 'vendor_onboading', '0' );
                    }
                    if ( isset( $_POST['enable_title_description'] ) && $_POST['enable_title_description'] == '1' ) {
                        update_option( 'enable_title_description', '1' );
                    } else {
                        update_option( 'enable_title_description', '0' );
                    }
                    if ( isset( $_POST['onboarding_title'] ) && !empty( $_POST['onboarding_title'] ) ) {
                        update_option( 'onboarding_title', sanitize_text_field( wp_unslash( $_POST['onboarding_title'] ) ) );
                    } else {
                        update_option( 'onboarding_title', '' );
                    }
                    if ( isset( $_POST['onboarding_description'] ) && !empty( $_POST['onboarding_description'] ) ) {
                        update_option( 'onboarding_description', sanitize_textarea_field( wp_unslash( $_POST['onboarding_description'] ) ) );
                    } else {
                        update_option( 'onboarding_description', '' );
                    }
                    if ( isset( $_POST['vendor_onboading'] ) && $_POST['vendor_onboading'] == '1' ) {
                        $old_vendor_roles = get_option( 'spp_vendor_roles', array() );
                        if ( !is_array( $old_vendor_roles ) ) {
                            $old_vendor_roles = array();
                        }
                        $new_vendor_roles = array();
                        if ( isset( $_POST['spp_vendor_roles'] ) && is_array( $_POST['spp_vendor_roles'] ) ) {
                            $new_vendor_roles = array_map( 'sanitize_text_field', wp_unslash( $_POST['spp_vendor_roles'] ) );
                        }
                        $roles_to_remove = array_diff( $old_vendor_roles, $new_vendor_roles );
                        foreach ( $roles_to_remove as $role_slug ) {
                            $role = get_role( $role_slug );
                            if ( $role ) {
                                $role->remove_cap( 'spp_custom_menu' );
                            }
                        }
                        $roles_to_add = array_diff( $new_vendor_roles, $old_vendor_roles );
                        foreach ( $roles_to_add as $role_slug ) {
                            $role = get_role( $role_slug );
                            if ( $role ) {
                                $role->add_cap( 'spp_custom_menu' );
                            }
                        }
                        update_option( 'spp_vendor_roles', $new_vendor_roles );
                    }
                    // 3.8.0 (sc-7200): Vendor Automation settings — all opt-in,
                    // default OFF. Saved with the same checkbox convention as the
                    // options above ('1' when checked, '0' otherwise).
                    $automation_checkboxes = array(
                        'spp_auto_vendor_product',
                        'spp_vendor_qr_enabled',
                        'spp_vendor_tx_email_vendor',
                        'spp_vendor_tx_email_customer',
                        'spp_custom_success_page'
                    );
                    foreach ( $automation_checkboxes as $checkbox_key ) {
                        if ( isset( $_POST[$checkbox_key] ) && $_POST[$checkbox_key] == '1' ) {
                            update_option( $checkbox_key, '1' );
                        } else {
                            update_option( $checkbox_key, '0' );
                        }
                    }
                    if ( isset( $_POST['spp_vendor_product_split_pct'] ) && $_POST['spp_vendor_product_split_pct'] !== '' ) {
                        $split_pct = (float) $_POST['spp_vendor_product_split_pct'];
                        if ( $split_pct > 0 && $split_pct <= 100 ) {
                            update_option( 'spp_vendor_product_split_pct', (string) $split_pct );
                        }
                    }
                    if ( isset( $_POST['spp_auto_product_on_disconnect'] ) ) {
                        $disconnect_behavior = sanitize_text_field( wp_unslash( $_POST['spp_auto_product_on_disconnect'] ) );
                        if ( in_array( $disconnect_behavior, array('keep', 'draft'), true ) ) {
                            update_option( 'spp_auto_product_on_disconnect', $disconnect_behavior );
                        }
                    }
                    // 3.8.1: the vendor connected-account type (standard | express).
                    if ( isset( $_POST['spp_vendor_account_type'] ) ) {
                        $account_type = sanitize_text_field( wp_unslash( $_POST['spp_vendor_account_type'] ) );
                        if ( in_array( $account_type, array('standard', 'express'), true ) ) {
                            update_option( 'spp_vendor_account_type', $account_type );
                        }
                    }
                    if ( isset( $_POST['spp_success_message'] ) ) {
                        update_option( 'spp_success_message', sanitize_textarea_field( wp_unslash( $_POST['spp_success_message'] ) ) );
                    }
                }
            }
        }

        /**
         * Legacy "connect standard account" entry point (?bsd_action=connect_standard_account).
         *
         * 3.8.8: it used to send the admin to Stripe OAuth with a client id compiled into the
         * plugin (SPP_TEST_CONNECT_ID / SPP_LIVE_CONNECT_ID) that belonged to the previous
         * owner's Stripe platform. Stripe answers that id with HTTP 400 "Standard OAuth is
         * disabled for this account", and nothing handled the ?bsd_action=get_code return, so
         * the flow was dead for every store. Old links now land on the 3.8.5 OAuth section,
         * which uses the store's own saved client id.
         */
        public function bsd_connect_standard_account() {
            if ( isset( $_GET['bsd_action'] ) && $_GET['bsd_action'] == 'connect_standard_account' ) {
                if ( !is_user_logged_in() || !current_user_can( 'spp_custom_menu' ) ) {
                    return;
                }
                wp_safe_redirect( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=connect-status#spp-oauth-connect' ) );
                exit;
            }
        }

        public function get_initial_accounts() {
            global $wpdb;
            // Constant table name ($wpdb->prefix . SPP_STRP_ACCNT_TABLE); no user input and nothing bindable in this fixed SELECT.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
            $account_results = $wpdb->get_results( 'select * from ' . $wpdb->prefix . SPP_STRP_ACCNT_TABLE . ' limit 100', ARRAY_A );
            if ( empty( $account_results ) ) {
                $woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
                if ( !empty( $woocommerce_stripe_settings ) ) {
                    $is_test_mode = isset( $woocommerce_stripe_settings['testmode'] ) && $woocommerce_stripe_settings['testmode'] == 'yes';
                    /*
                     * 3.8.0 (Universal Stripe Gateway): the candidate-key probe
                     * loop that used to live here — try each candidate platform
                     * key in priority order, gate on controller.type === 'account',
                     * confirm it can list connected accounts, and remember an
                     * OAuth-scoped failure for the friendly notice — now lives in
                     * the reusable, SDK-collision-safe PlatformDetector::detect().
                     * Behaviour is unchanged: same candidate order (canonical SPP
                     * key → legacy stripe_*_api_secret_key → woocommerce_stripe_
                     * settings), same platform gate, same "paste your platform
                     * secret key" notice. The connected-account list + insert loop
                     * below is unchanged.
                     */
                    $mode = ( $is_test_mode ? 'test' : 'live' );
                    $detection = \SplitPay\Core\PlatformDetector::detect( $mode );
                    $accounts = null;
                    $used_secret_key = '';
                    $saw_oauth_failure = !empty( $detection['saw_oauth_failure'] );
                    if ( !empty( $detection['ok'] ) && !empty( $detection['secret_key'] ) ) {
                        $used_secret_key = (string) $detection['secret_key'];
                        // 3.8.0: persist the confirmed PLATFORM identity so the
                        // status card / preflight (and support) can read it later
                        // without another Stripe round-trip.
                        $this->store_platform_identity( $detection );
                        // List the connected accounts with the validated key, via
                        // StripeService (collision-safe), for the insert loop below.
                        try {
                            $accounts = ( new \SplitPay\Core\StripeService($used_secret_key) )->listAccounts( array(
                                'limit' => SPP_SCA_PER_PAGE,
                            ) );
                        } catch ( \Throwable $e ) {
                            $accounts = null;
                        }
                    }
                    if ( $accounts !== null && !empty( $used_secret_key ) ) {
                        // 3.7.5: the working candidate key's prefix is the source
                        // of truth for the mode of every account it just listed.
                        $initial_mode = \SplitPay\Core\TransferLogger::resolveStripeMode( $used_secret_key );
                        $account_id = '';
                        foreach ( $accounts->data as $acc ) {
                            $account_id = $acc->id;
                            $account_name = $this->resolve_account_display_name( $acc );
                            $account_email = ( !empty( $acc->email ) ? $acc->email : '' );
                            $wpdb->query( 
                                // Data bound via prepare() placeholders; only the constant table name ($wpdb->prefix . SPP_STRP_ACCNT_TABLE) is concatenated.
                                $wpdb->prepare( 
                                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table identifier; data bound via %s placeholders.
                                    'insert into ' . $wpdb->prefix . SPP_STRP_ACCNT_TABLE . ' (bsd_account_id, bsd_account_name, bsd_account_email, bsd_account_mode) values (%s, %s, %s, %s)',
                                    array(
                                        $account_id,
                                        $account_name,
                                        $account_email,
                                        $initial_mode
                                    )
                                 )
                             );
                        }
                        if ( !empty( $account_id ) ) {
                            update_option( 'last_fetched_account', $account_id );
                        }
                        if ( !$accounts->has_more ) {
                            update_option( 'is_all_sca_fetched', true );
                        }
                    } else {
                        // No candidate key worked. If the OAuth-scoped key
                        // returned the specific "can't list connected
                        // accounts" rejection, surface the friendly
                        // actionable notice instead of nothing.
                        if ( $saw_oauth_failure ) {
                            set_transient( 'spp_ifae_notice', $this->spp_platform_key_remedy(), 120 );
                            add_action( 'admin_notices', array($this, 'initial_fetch_acc_exceptions') );
                        }
                    }
                }
            }
        }

        /**
         * Persist the confirmed Stripe PLATFORM identity from a PlatformDetector
         * result. 3.8.0 — additive: lets the Connection-Status card / preflight
         * (and support) read who the platform is without another Stripe call.
         * The legacy scalar projection and per-mode map are uninstall-declared.
         *
         * @param array $detection PlatformDetector::detect()/probe() result.
         * @return bool True only after exact identity readback.
         */
        private function store_platform_identity( array $detection ) {
            $account_id = ( isset( $detection['account_id'] ) && is_string( $detection['account_id'] ) ? trim( $detection['account_id'] ) : '' );
            $source = ( isset( $detection['source'] ) && is_string( $detection['source'] ) ? trim( $detection['source'] ) : '' );
            $secret_key = ( isset( $detection['secret_key'] ) && is_string( $detection['secret_key'] ) ? trim( $detection['secret_key'] ) : '' );
            if ( '' === $account_id || !function_exists( __NAMESPACE__ . '\\spp_store_verified_platform_identity' ) ) {
                return false;
            }
            $rollback_confirmed = true;
            return spp_store_verified_platform_identity(
                $detection,
                $rollback_confirmed,
                $source,
                $secret_key
            );
        }

        /**
         * 3.8.1 — the canonical "your key can't manage connected accounts, paste your
         * platform key" remedy. Centralized so the initial-fetch notice and the
         * onboarding-failure notice (Larry L1c) surface identical, actionable guidance
         * instead of Stripe's raw OAuth/connected-scoped error.
         *
         * @return string
         */
        private function spp_platform_key_remedy() : string {
            return __( 'The Stripe key on file (from the WooCommerce Stripe Gateway connection) cannot list connected accounts. Paste your platform secret key from Stripe Dashboard > Developers > API keys into the Live/Test Mode Secret Key field on the Integrations tab.', 'bsd-woo-stripe-connect-split-pay' );
        }

        /**
         * 3.8.1 (Larry L1a) — remedy shown when the saved key can't CREATE a new
         * connected account (OAuth/connected-scoped or non-platform controller).
         *
         * @return string
         */
        private function spp_platform_key_create_remedy() : string {
            return __( 'The saved Stripe key is scoped to a connected account and can\'t create new accounts — paste your platform secret key, or add an existing acct_… id via “Add new account”.', 'bsd-woo-stripe-connect-split-pay' );
        }

        /**
         * 3.8.1 (Larry L1c) — true when a Stripe error message carries the
         * OAuth/connected-scoped ("on behalf of" / "connected accounts of your
         * platform's connected accounts") signature, meaning the saved key belongs to
         * a connected account rather than the platform. Kept narrow so SPP's own
         * friendly messages never match and get double-rewritten.
         *
         * @param string $msg Raw Stripe error message.
         * @return bool
         */
        private function spp_is_oauth_scoped_error( string $msg ) : bool {
            if ( $msg === '' ) {
                return false;
            }
            $needles = array("connected accounts of your platform's connected accounts", 'on_behalf_of', 'on behalf of');
            foreach ( $needles as $needle ) {
                if ( stripos( $msg, $needle ) !== false ) {
                    return true;
                }
            }
            return false;
        }

        /**
         * 3.8.0 — opt into the Universal Stripe system (Connection/Status card).
         * Confirms the platform account with a REAL PlatformDetector::detect(),
         * persists the identity, and sets the opt-in flag. Non-destructive: the
         * per-gateway keys are left untouched as the fallback chain.
         */
        public function spp_universal_optin() {
            check_ajax_referer( 'spp_universal_optin', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            if ( !class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Platform detector unavailable.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $mode = spp_universal_display_mode();
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json_error( array(
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            $detection = \SplitPay\Core\PlatformDetector::detect( $mode );
            if ( empty( $detection['ok'] ) || empty( $detection['account_id'] ) ) {
                $msg = ( !empty( $detection['saw_oauth_failure'] ) ? __( 'The Stripe key on file cannot list connected accounts. Paste your platform secret key on the Integrations tab, then try again.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Could not confirm a platform key. Add your platform secret key on the Integrations tab, then try again.', 'bsd-woo-stripe-connect-split-pay' ) );
                spp_platform_state_lock_release();
                wp_send_json_error( array(
                    'message' => $msg,
                ) );
                return;
            }
            $option_names = array(
                'spp_platform_identities_by_mode',
                'spp_platform_account_id',
                'spp_platform_account_name',
                'spp_platform_account_email',
                'spp_platform_confirmed_mode',
                SPP_UNIVERSAL_OPTIN_OPTION
            );
            $snapshots = array();
            try {
                foreach ( $option_names as $option_name ) {
                    $snapshots[$option_name] = spp_fresh_option_snapshot( $option_name );
                }
            } catch ( \Throwable $exception ) {
                spp_platform_state_lock_release();
                wp_send_json_error( array(
                    'message' => __( 'The key was verified, but its platform identity could not be saved safely. The previous identity was kept.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 500 );
                return;
            }
            $restore_snapshots = static function () use($snapshots) {
                $restored = true;
                foreach ( $snapshots as $option_name => $snapshot ) {
                    $option_restored = function_exists( __NAMESPACE__ . '\\spp_restore_option_snapshot' ) && spp_restore_option_snapshot( $option_name, $snapshot[0], $snapshot[1] );
                    $restored = $option_restored && $restored;
                }
                return $restored;
            };
            $accepted = false;
            try {
                if ( $this->store_platform_identity( $detection ) ) {
                    update_option( SPP_UNIVERSAL_OPTIN_OPTION, '1' );
                    $accepted = '1' === get_option( SPP_UNIVERSAL_OPTIN_OPTION, '' );
                }
            } catch ( \Throwable $exception ) {
                $accepted = false;
            }
            if ( !$accepted ) {
                $restored = $restore_snapshots();
                spp_platform_state_lock_release();
                wp_send_json_error( array(
                    'message' => ( $restored ? __( 'The key was verified, but its platform identity could not be saved safely. The previous identity was kept.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'The key could not be saved safely, and storage could not confirm restoration. Account data or caches may have changed; verify the saved key before retrying.', 'bsd-woo-stripe-connect-split-pay' ) ),
                ), 500 );
                return;
            }
            spp_platform_state_lock_release();
            wp_send_json_success( array(
                'platform_id'   => (string) $detection['account_id'],
                'platform_name' => (string) ($detection['name'] ?? ''),
                'mode'          => (string) ($detection['mode'] ?? $mode),
            ) );
            return;
        }

        /**
         * 3.8.5 — Platform Status "Check data integrity": the same read-only
         * database checks as `wp spp verify-integrity`. Writes nothing.
         */
        public function spp_integrity_check() {
            check_ajax_referer( 'spp_integrity_check', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            $result = \SplitPay\Core\IntegrityCheck::run();
            if ( $result['missing_table'] !== '' ) {
                wp_send_json_success( array(
                    'rows' => array(array(
                        'ok'    => true,
                        'label' => __( 'Split Pay has not created its database tables yet, so there is nothing to check.', 'bsd-woo-stripe-connect-split-pay' ),
                    )),
                ) );
            }
            if ( ($result['error'] ?? '') !== '' ) {
                wp_send_json_success( array(
                    'rows' => array(array(
                        'ok'    => false,
                        'label' => sprintf( __( 'The checks could not run: %s', 'bsd-woo-stripe-connect-split-pay' ), $result['error'] ),
                    )),
                ) );
            }
            $rows = array();
            foreach ( array(
                'DI1',
                'DI2',
                'DI3',
                'DI4',
                'DI5'
            ) as $id ) {
                $count = (int) ($result['checks'][$id] ?? 0);
                if ( $count <= 0 ) {
                    continue;
                }
                switch ( $id ) {
                    case 'DI1':
                        /* translators: %d: number of transfer records. */
                        $label = _n(
                            '%d transfer record names a Stripe account that is not in the synced account list. Usually harmless (the account was removed); re-sync accounts on the Integrations tab.',
                            '%d transfer records name a Stripe account that is not in the synced account list. Usually harmless (the account was removed); re-sync accounts on the Integrations tab.',
                            $count,
                            'bsd-woo-stripe-connect-split-pay'
                        );
                        break;
                    case 'DI2':
                        /* translators: %d: number of saved recipient rows. */
                        $label = _n(
                            '%d saved recipient row names a Stripe account that is not in the synced account list. Re-sync accounts on the Integrations tab, then check that recipient.',
                            '%d saved recipient rows name a Stripe account that is not in the synced account list. Re-sync accounts on the Integrations tab, then check those recipients.',
                            $count,
                            'bsd-woo-stripe-connect-split-pay'
                        );
                        break;
                    case 'DI3':
                        /* translators: %d: number of transfer records. */
                        $label = _n(
                            '%d transfer record has neither a Stripe transfer ID nor a charge ID, so it cannot be matched to Stripe.',
                            '%d transfer records have neither a Stripe transfer ID nor a charge ID, so they cannot be matched to Stripe.',
                            $count,
                            'bsd-woo-stripe-connect-split-pay'
                        );
                        break;
                    case 'DI4':
                        /* translators: %d: number of transfer records. */
                        $label = _n(
                            '%d transfer record has a negative amount.',
                            '%d transfer records have a negative amount.',
                            $count,
                            'bsd-woo-stripe-connect-split-pay'
                        );
                        break;
                    default:
                        /* translators: %d: number of transfer records. */
                        $label = _n(
                            '%d transfer record is not marked Test or Live.',
                            '%d transfer records are not marked Test or Live.',
                            $count,
                            'bsd-woo-stripe-connect-split-pay'
                        );
                        break;
                }
                $rows[] = array(
                    'ok'    => false,
                    'label' => sprintf( $label, $count ),
                );
            }
            if ( empty( $rows ) ) {
                $rows[] = array(
                    'ok'    => true,
                    'label' => __( 'All 5 checks passed.', 'bsd-woo-stripe-connect-split-pay' ),
                );
            }
            wp_send_json_success( array(
                'rows' => $rows,
            ) );
        }

        /**
         * 3.8.5 — Platform Status: take one account off the list Split Pay fills
         * when Stripe reports the account disconnected from the platform
         * (account.application.deauthorized). Moves no money; transfers to it
         * resume on later orders.
         */
        public function spp_unblock_account() {
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'Insufficient permissions.', 'bsd-woo-stripe-connect-split-pay' ) );
            }
            check_admin_referer( 'spp_unblock_account' );
            $account = ( isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '' );
            $done = false;
            if ( preg_match( '/^acct_[A-Za-z0-9]+$/', $account ) === 1 && class_exists( '\\SplitPay\\Integrations\\WooCommerce\\AccountLifecycleHandler' ) ) {
                \SplitPay\Integrations\WooCommerce\AccountLifecycleHandler::markAuthorized( $account );
                $done = !\SplitPay\Integrations\WooCommerce\AccountLifecycleHandler::isDeauthorized( $account );
            }
            wp_safe_redirect( add_query_arg( array(
                'page'        => 'bsd-split-pay-stripe-connect-woo-settings',
                'tab'         => 'status',
                'spp_unblock' => ( $done ? '1' : '0' ),
            ), admin_url( 'admin.php' ) ) );
            exit;
        }

        /**
         * Explicit read-only readiness preflight for Status and the wizard.
         */
        public function spp_preflight_check() {
            check_ajax_referer( 'spp_preflight_check', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            if ( !class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Readiness evaluator unavailable.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 503 );
            }
            $mode = ( function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' ) ? spp_universal_display_mode() : $this->active_stripe_mode() );
            // 3.8.3 (F1): a check that verifies the platform must also leave the
            // verified identity behind. Until 3.8.2 this handler reported
            // "Platform identity verified" from the live probe while the tab gate
            // (is_stripe_enabled_and_configured → ReadinessEvaluator::local()) kept
            // reading an empty per-mode identity map on 3.8.0/3.8.1 upgrades, so
            // the Global Transfer Settings tab stayed non-interactive. Persist first
            // (only when a key is saved and no key-bound identity exists), then
            // refresh as before. Fail-soft: a busy lock or failed probe changes
            // nothing and the refresh below still reports the provider truth.
            $this->spp_backfill_platform_identity( $mode );
            $readiness = $this->spp_refresh_active_integration_readiness( $mode );
            wp_send_json_success( array(
                'rows'          => $this->spp_readiness_rows( $readiness ),
                'ready'         => !empty( $readiness['ready'] ),
                'routing_scope' => (string) ($readiness['routing']['scope'] ?? 'none'),
            ) );
        }

        /**
         * 3.8.3 (F1) — persist the mode's platform identity when a platform key is
         * saved but no identity bound to that key exists yet (3.8.0/3.8.1
         * upgrades). Read-only toward Stripe (the same PlatformDetector::detect()
         * the readiness check and universal opt-in use); lock-guarded like every
         * other identity write; never throws.
         *
         * @param string $mode test|live.
         * @return string ReadinessEvaluator::backfillPlatformIdentity() result, or
         *                'unavailable' / 'busy' when nothing was attempted.
         */
        private function spp_backfill_platform_identity( $mode ) {
            if ( !class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) || !method_exists( '\\SplitPay\\Core\\ReadinessEvaluator', 'backfillPlatformIdentity' ) || !function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_acquire' ) ) {
                return 'unavailable';
            }
            if ( !spp_platform_state_lock_acquire() ) {
                return 'busy';
            }
            try {
                return \SplitPay\Core\ReadinessEvaluator::backfillPlatformIdentity( (string) $mode );
            } catch ( \Throwable $e ) {
                return 'unverified';
            } finally {
                spp_platform_state_lock_release();
            }
        }

        /**
         * Project the canonical result into the small secret-free UI row contract.
         *
         * @param array<string,mixed> $readiness
         * @return array<int,array{ok:bool,state:string,label:string}>
         */
        private function spp_readiness_rows( array $readiness ) : array {
            $identity_ok = !empty( $readiness['platform']['identity_verified'] );
            $account = (string) ($readiness['platform']['name'] ?? '');
            if ( $account === '' ) {
                $account = (string) ($readiness['platform']['account_id'] ?? '');
            }
            $scope = (string) ($readiness['routing']['scope'] ?? 'none');
            $recipient_state = (string) ($readiness['recipient_state'] ?? 'unknown');
            $rows = array();
            $rows[] = array(
                'ok'    => $identity_ok,
                'state' => ( $identity_ok ? 'active' : 'unknown' ),
                'label' => ( $identity_ok ? ( '' !== $account ? sprintf( 
                    /* translators: %s: verified platform name or account id. */
                    __( 'Platform identity verified — %s', 'bsd-woo-stripe-connect-split-pay' ),
                    $account
                 ) : __( 'Platform identity verified for every active integration.', 'bsd-woo-stripe-connect-split-pay' ) ) : __( 'Platform identity is not verified for the selected mode.', 'bsd-woo-stripe-connect-split-pay' ) ),
            );
            $rows[] = array(
                'ok'    => $recipient_state === 'active',
                'state' => ( in_array( $recipient_state, array('active', 'inactive'), true ) ? $recipient_state : 'unknown' ),
                'label' => ( $recipient_state === 'active' ? __( 'Every routed recipient has the active transfers capability.', 'bsd-woo-stripe-connect-split-pay' ) : (( $recipient_state === 'inactive' ? __( 'At least one routed recipient has an inactive transfers capability.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Routed-recipient capability is unknown or no recipient is routed.', 'bsd-woo-stripe-connect-split-pay' ) )) ),
            );
            $rows[] = array(
                'ok'    => $scope !== 'none',
                'state' => ( $scope !== 'none' ? 'active' : 'unknown' ),
                'label' => ( $scope === 'both' ? __( 'Global and per-product routing are configured.', 'bsd-woo-stripe-connect-split-pay' ) : (( $scope === 'global' ? __( 'Global routing is configured.', 'bsd-woo-stripe-connect-split-pay' ) : (( $scope === 'product' ? __( 'Per-product routing is configured.', 'bsd-woo-stripe-connect-split-pay' ) : __( 'No global or per-product routing is configured.', 'bsd-woo-stripe-connect-split-pay' ) )) )) ),
            );
            return $rows;
        }

        /**
         * Refresh every active gateway that executes in the selected mode.
         *
         * @return array<string,mixed>
         */
        private function spp_refresh_active_integration_readiness( string $mode ) : array {
            $gateway_ids = array();
            if ( class_exists( '\\SplitPay\\Core\\IntegrationModes' ) ) {
                foreach ( \SplitPay\Core\IntegrationModes::snapshot() as $integration ) {
                    if ( !empty( $integration['active'] ) && (string) ($integration['mode'] ?? '') === $mode ) {
                        $gateway_ids[] = (string) ($integration['id'] ?? '');
                    }
                }
            }
            return \SplitPay\Core\ReadinessEvaluator::integrationsRefresh( $mode, $gateway_ids );
        }

        /**
         * 3.8.0 — scan the site's enabled payment gateways and (when a platform
         * key is configured) empirically verify each Stripe-ish one against a
         * recent real charge, so the Status tab's compatibility table reflects the
         * SAME test the engine applies per transaction.
         */
        public function spp_verify_gateway_compat() {
            check_ajax_referer( 'spp_verify_gateway_compat', '_wpnonce' );
            if ( !current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ),
                ), 403 );
            }
            if ( !class_exists( '\\SplitPay\\Core\\GatewayCompatibility' ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Compatibility scanner unavailable.', 'bsd-woo-stripe-connect-split-pay' ),
                ) );
            }
            $rows = \SplitPay\Core\GatewayCompatibility::scan();
            $mode = spp_universal_display_mode();
            $secret = ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::platformKey( $mode ) : '' );
            $svc = null;
            if ( $secret !== '' && class_exists( '\\SplitPay\\Core\\StripeService' ) ) {
                try {
                    $svc = new \SplitPay\Core\StripeService($secret);
                } catch ( \Throwable $e ) {
                    $svc = null;
                }
            }
            $message = '';
            $verified = 0;
            if ( $svc !== null ) {
                // Resolve the platform account once for the no-order key comparison.
                $platform_acct = (string) get_option( 'spp_platform_account_id', '' );
                if ( $platform_acct === '' ) {
                    try {
                        $platform_acct = (string) $svc->retrieveAccount( 'self' )->id;
                    } catch ( \Throwable $e ) {
                        $platform_acct = '';
                    }
                }
                foreach ( $rows as &$r ) {
                    if ( empty( $r['verifiable'] ) ) {
                        continue;
                    }
                    $v = \SplitPay\Core\GatewayCompatibility::verify( (string) $r['id'], $svc, $platform_acct );
                    if ( !empty( $v['verdict'] ) ) {
                        $r['verdict'] = $v['verdict'];
                        $r['reason'] = $v['reason'];
                        $r['verified'] = !empty( $v['verified'] );
                        $verified++;
                    } elseif ( !empty( $v['reason'] ) ) {
                        $r['note'] = $v['reason'];
                    }
                }
                unset($r);
                if ( 0 === $verified ) {
                    $message = __( 'Checked against Stripe — none of your Stripe methods could be auto-confirmed yet (no readable key and no recent order). Place a test order with one, then Verify again.', 'bsd-woo-stripe-connect-split-pay' );
                }
            } else {
                $message = __( 'No platform secret key is configured yet, so there is nothing to check against Stripe. Add your platform key on the Integrations tab — then Verify confirms each method against a recent real charge.', 'bsd-woo-stripe-connect-split-pay' );
                foreach ( $rows as &$r ) {
                    if ( !empty( $r['verifiable'] ) ) {
                        $r['note'] = __( 'Needs your platform key to verify.', 'bsd-woo-stripe-connect-split-pay' );
                    }
                }
                unset($r);
            }
            wp_send_json_success( array(
                'rows'     => $rows,
                'verified' => $svc !== null,
                'message'  => $message,
            ) );
        }

        public function initial_fetch_acc_exceptions() {
            $notice = get_transient( 'spp_ifae_notice' );
            if ( !empty( $notice ) ) {
                delete_transient( 'spp_ifae_notice' );
                echo '<div class="notice notice-error is-dismissible">
                    <p><strong>Split Pay for Stripe Connect</strong>: ' . esc_html( $notice ) . '</p>
                </div>';
            }
        }

        /**
         * @since 3.7.5 Optional $mode filter. When 'test' or 'live' is passed,
         *        returns accounts connected in that mode PLUS any legacy /
         *        not-yet-detected rows (bsd_account_mode '' or 'unknown') so
         *        nothing silently disappears before the reconciler tags them.
         *        Null (default) preserves the old "return everything" behaviour
         *        for callers that aren't mode-aware.
         *
         * @param string|null $mode 'test'|'live'|null
         * @return array
         */
        public function get_stored_accounts( $mode = null ) {
            $requested_mode = ( $mode === 'test' || $mode === 'live' ? $mode : null );
            return ( new \SplitPay\Core\ConnectedAccounts() )->getStoredAccounts( $requested_mode );
        }

        /**
         * Whether the bsd_account_mode column exists yet (migration-377). Cached
         * per-request. Guards the mode-filtered queries from fataling on the
         * brief window between upgrade and the migration running, or if the
         * ALTER was ever rejected by the host.
         *
         * @since 3.7.5
         * @return bool
         */
        private function account_mode_column_exists() {
            global $wpdb;
            $blog_id = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 );
            $cache_key = $blog_id . '|' . (string) $wpdb->prefix;
            if ( array_key_exists( $cache_key, self::$mode_column_exists ) ) {
                return self::$mode_column_exists[$cache_key];
            }
            $table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
            self::$mode_column_exists[$cache_key] = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', $table, 'bsd_account_mode' ) );
            return self::$mode_column_exists[$cache_key];
        }

        /**
         * The Stripe mode the store is operating in *right now*, for filtering
         * account dropdowns + the mode badge. Uses the canonical
         * TransferLogger::resolveStripeMode() (Payment-Plugins-aware, then WC
         * Stripe) so the dropdowns match what the transfer engine will actually
         * use; falls back to the gateway testmode flag if Core isn't loaded.
         *
         * @since 3.7.5
         * @return string 'test'|'live'
         */
        public function active_stripe_mode() {
            // 3.8.0: prefer the platform-key-authoritative mode — the SAME signal the
            // Platform Status tab uses (which mode actually has a configured platform key) —
            // so every single-mode admin surface agrees with it. A single gateway's test/live
            // toggle can disagree with where the keys (and charges) actually live, which is
            // what made the Transfers tab show "LIVE" on a test-keyed store. Falls back to the
            // legacy key/gateway-settings resolution when that helper isn't loaded.
            if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' ) ) {
                $m = spp_universal_display_mode();
                if ( $m === 'test' || $m === 'live' ) {
                    return $m;
                }
            }
            if ( class_exists( '\\SplitPay\\Core\\TransferLogger' ) ) {
                $mode = \SplitPay\Core\TransferLogger::resolveStripeMode();
                if ( $mode === 'test' || $mode === 'live' ) {
                    return $mode;
                }
            }
            return $this->get_stripe_mode();
        }

        /**
         * Prominent, self-contained badge showing the store's active Stripe
         * mode: green "● LIVE MODE" / amber "● TEST MODE". Inline-styled so it
         * renders identically on every admin tab regardless of stylesheet load
         * order. Use near the account dropdowns so a merchant always knows
         * which mode's accounts they're looking at (3.7.5).
         *
         * @since 3.7.5
         * @param string|null $mode Force a mode; defaults to active_stripe_mode().
         * @return string HTML.
         */
        public function mode_badge( $mode = null ) {
            $mode = ( $mode === 'test' || $mode === 'live' ? $mode : $this->active_stripe_mode() );
            $is_live = $mode === 'live';
            $bg = ( $is_live ? '#dff5e6' : '#fff3d4' );
            $fg = ( $is_live ? '#0a7a2f' : '#8a5a00' );
            $dot = ( $is_live ? '#16a34a' : '#d99100' );
            $label = ( $is_live ? esc_html__( 'LIVE MODE', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'TEST MODE', 'bsd-woo-stripe-connect-split-pay' ) );
            $title = ( $is_live ? esc_attr__( 'Split Pay is operating in Stripe LIVE mode. Only live-mode connected accounts can receive transfers.', 'bsd-woo-stripe-connect-split-pay' ) : esc_attr__( 'Split Pay is operating in Stripe TEST mode. Only test-mode connected accounts can receive transfers.', 'bsd-woo-stripe-connect-split-pay' ) );
            return sprintf(
                '<span class="spp-mode-badge spp-mode-badge--%1$s" title="%2$s" style="display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;background:%3$s;color:%4$s;font-weight:700;font-size:12px;line-height:1.6;letter-spacing:.04em;vertical-align:middle;">' . '<span aria-hidden="true" style="width:9px;height:9px;border-radius:50%%;background:%5$s;display:inline-block;"></span>%6$s</span>',
                esc_attr( $mode ),
                $title,
                $bg,
                $fg,
                $dot,
                $label
            );
        }

        /**
         * Fetch a single cached account row by its Stripe id (incl. its mode).
         *
         * @since 3.7.5
         * @param string $account_id
         * @return array|null
         */
        public function get_account_row_by_id( $account_id ) {
            if ( !is_string( $account_id ) || $account_id === '' ) {
                return null;
            }
            global $wpdb;
            $table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE bsd_account_id = %s", $account_id ), ARRAY_A );
            return ( $row ?: null );
        }

        /**
         * Fetch the preferred cached account row for an explicit Stripe mode.
         *
         * Kept separate so get_account_row_by_id() retains its exact 3.8.3
         * signature and legacy query behavior for third-party callers.
         *
         * @since 3.8.4
         * @param string $account_id
         * @param string $mode 'test'|'live'.
         * @return array|null
         */
        public function get_account_row_by_id_for_mode( $account_id, $mode = '' ) {
            if ( !is_string( $account_id ) || $account_id === '' ) {
                return null;
            }
            $preferred_mode = ( $mode === 'test' ? 'test' : 'live' );
            return ( new \SplitPay\Core\ConnectedAccounts() )->getPreferredAccountById( $account_id, $preferred_mode );
        }

        /**
         * Build the display label for one account row.
         *
         * @since 3.7.5
         * @param array  $row   Account row.
         * @param string $style 'full' = "Name - email" (Global Settings tab),
         *                       'name' = "Name" or id (product tables).
         * @return string
         */
        private function compose_account_label( $row, $style = 'full' ) {
            $id = ( isset( $row['bsd_account_id'] ) ? trim( (string) $row['bsd_account_id'] ) : '' );
            $name = ( isset( $row['bsd_account_name'] ) ? (string) $row['bsd_account_name'] : '' );
            $email = ( isset( $row['bsd_account_email'] ) ? (string) $row['bsd_account_email'] : '' );
            $has_name = $name !== '' && $name !== $id;
            $has_email = $email !== '';
            if ( $style === 'name' ) {
                return ( $has_name ? $name : $id );
            }
            // 'full'
            if ( $has_name && $has_email ) {
                return $name . ' - ' . $email;
            }
            if ( $has_name ) {
                return $name;
            }
            if ( $has_email ) {
                return $email;
            }
            return $id;
        }

        /**
         * Human label for a saved account that is NOT in the current
         * mode-filtered dropdown list — distinguishes "wrong Stripe mode" from
         * "not synced". Keeps a saved selection visible + labelled so it never
         * silently disappears (which would let the next save wipe the vendor
         * mapping — the sc-7201 "vendor disappears" data-loss class).
         *
         * @since 3.7.5
         * @param string $saved_id
         * @param string $active_mode 'test'|'live'|''
         * @return string Unescaped label (caller must esc_html()).
         */
        public function unavailable_account_label( $saved_id, $active_mode = '' ) {
            $saved_id = trim( (string) $saved_id );
            $row = $this->get_account_row_by_id_for_mode( $saved_id, $active_mode );
            $base = ( $row ? $this->compose_account_label( $row, 'name' ) : $saved_id );
            if ( $row && $base !== $saved_id ) {
                $base .= ' (' . $saved_id . ')';
            }
            $acct_mode = ( $row && !empty( $row['bsd_account_mode'] ) ? $row['bsd_account_mode'] : '' );
            if ( in_array( $acct_mode, array('test', 'live'), true ) && in_array( $active_mode, array('test', 'live'), true ) && $acct_mode !== $active_mode ) {
                return sprintf(
                    /* translators: 1: account label, 2: account's Stripe mode, 3: store's active mode */
                    __( '%1$s — %2$s-mode account, unavailable in %3$s mode', 'bsd-woo-stripe-connect-split-pay' ),
                    $base,
                    strtoupper( $acct_mode ),
                    strtoupper( $active_mode )
                );
            }
            return sprintf( 
                /* translators: %s = saved account id/name */
                __( '%s (not in synced accounts — re-sync or re-select)', 'bsd-woo-stripe-connect-split-pay' ),
                $base
             );
        }

        public function fetch_accounts() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json() terminates — `die;` was unreachable.
                wp_send_json( array(
                    'is_finished' => true,
                ), 403 );
            }
            if ( !isset( $_POST['security'] ) || !wp_verify_nonce( wp_unslash( $_POST['security'] ), 'ajax-security' ) ) {
                wp_send_json( array(
                    'is_finished' => true,
                    'reason'      => 'invalid_nonce',
                ), 403 );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json( array(
                    'is_finished' => true,
                    'message'     => spp_platform_state_busy_message(),
                ), 409 );
            }
            global $wpdb;
            // audit P1.4 — collector arrays for the Stripe-API pagination loop.
            // Init here so the outer-scope reads further down (the
            // new_account_ids payload at line ~2456) always see a value, even
            // when the Stripe API returns zero accounts.
            $get_all_accounts = array();
            $accIndex = 0;
            $page = ( isset( $_POST['page'] ) && !empty( $_POST['page'] ) ? absint( $_POST['page'] ) : 2 );
            $per_page = SPP_SCA_PER_PAGE;
            $offset = $per_page * $page;
            $send_ajax_data = array(
                'is_finished'  => false,
                'current_page' => $page,
                'offset'       => $offset,
                'per_page'     => $per_page,
            );
            if ( isset( $_POST['security'] ) && wp_verify_nonce( wp_unslash( $_POST['security'] ), 'ajax-security' ) ) {
                $data_keys = $this->stp_retrieve_keys();
                $secret_key = ( is_array( $data_keys ) && isset( $data_keys['secret_key'] ) ? (string) $data_keys['secret_key'] : '' );
                // 3.7.5: mode of the key paginating this fetch = mode of every
                // account it returns (stamped on insert below).
                $fetch_mode = ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::secretKeyMode( $secret_key ) : '' );
                if ( $secret_key !== '' && in_array( $fetch_mode, array('test', 'live'), true ) ) {
                    try {
                        $stripe = new \Stripe\StripeClient($secret_key);
                        $last_fetched_account = get_option( 'last_fetched_account', false );
                        $account_args = array(
                            'limit' => $per_page,
                        );
                        if ( $last_fetched_account ) {
                            $account_args['starting_after'] = $last_fetched_account;
                        }
                        $accounts = $stripe->accounts->all( $account_args );
                        if ( $accounts && is_array( $accounts->data ) ) {
                            $accIndex = 0;
                            $get_all_accounts = array();
                            $account_id = '';
                            $connectedAccounts = new \SplitPay\Core\ConnectedAccounts();
                            foreach ( $accounts->data as $acc ) {
                                $account_id = ( isset( $acc->id ) ? trim( (string) $acc->id ) : '' );
                                if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $acc ) ) {
                                    if ( !$connectedAccounts->deleteAccountMembership( $account_id, $fetch_mode ) ) {
                                        throw new \RuntimeException(__( 'A rejected connected account could not be removed from the local cache. Synchronization stopped before advancing the account cursor; please retry.', 'bsd-woo-stripe-connect-split-pay' ));
                                    }
                                    continue;
                                }
                                $account_name = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $acc );
                                $account_email = ( !empty( $acc->email ) ? $acc->email : '' );
                                $account_country = ( !empty( $acc->country ) ? $acc->country : '' );
                                if ( !empty( $account_country ) ) {
                                    $countries_map = get_option( 'spp_account_countries', array() );
                                    $countries_map[$account_id] = $account_country;
                                    update_option( 'spp_account_countries', $countries_map );
                                }
                                $before = $connectedAccounts->getAccountByIdAndMode( $account_id, $fetch_mode );
                                if ( !$connectedAccounts->upsertAccountMembership(
                                    $account_id,
                                    $fetch_mode,
                                    (string) $account_name,
                                    (string) $account_email
                                ) ) {
                                    throw new \RuntimeException(__( 'A connected account could not be saved. Synchronization stopped before advancing the account cursor; please retry.', 'bsd-woo-stripe-connect-split-pay' ));
                                }
                                $changed = !$before || (string) ($before['bsd_account_name'] ?? '') !== (string) $account_name || (string) ($before['bsd_account_email'] ?? '') !== (string) $account_email;
                                if ( $changed ) {
                                    $get_all_accounts[$accIndex]['account_id'] = $account_id;
                                    $get_all_accounts[$accIndex]['account_name'] = $account_name;
                                    $get_all_accounts[$accIndex]['account_email'] = $account_email;
                                    ++$accIndex;
                                }
                            }
                            if ( $account_id !== '' ) {
                                update_option( 'last_fetched_account', $account_id );
                            }
                        }
                        if ( $accounts->has_more ) {
                            $send_ajax_data = array(
                                'is_finished'     => false,
                                'current_page'    => $page + 1,
                                'offset'          => $page * $per_page,
                                'per_page'        => $per_page,
                                'new_account_ids' => $get_all_accounts,
                            );
                        } else {
                            $send_ajax_data = array(
                                'is_finished' => true,
                                'message'     => __( 'All accounts synchronized.', 'bsd-woo-stripe-connect-split-pay' ),
                            );
                            if ( !empty( $get_all_accounts ) ) {
                                $send_ajax_data['new_account_ids'] = $get_all_accounts;
                            }
                            update_option( 'is_all_sca_fetched', true );
                        }
                    } catch ( \Exception $e ) {
                        $send_ajax_data = array(
                            'is_finished' => true,
                            'message'     => $e->getMessage(),
                        );
                    }
                } else {
                    $send_ajax_data = array(
                        'is_finished' => true,
                        'message'     => __( 'A valid Stripe platform key for the active mode is required before accounts can be synchronized.', 'bsd-woo-stripe-connect-split-pay' ),
                    );
                }
            }
            // wp_send_json() terminates — `die;` was unreachable.
            spp_platform_state_lock_release();
            wp_send_json( $send_ajax_data );
            return;
        }

        public function add_custom_account() {
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                // wp_send_json() terminates — `die;` was unreachable.
                wp_send_json( array(
                    'success' => false,
                ), 403 );
            }
            $security_valid = isset( $_POST['security'] ) && wp_verify_nonce( wp_unslash( $_POST['security'] ), 'ajax-security' );
            if ( !$security_valid ) {
                wp_die( '-1', '', array(
                    'response' => 403,
                ) );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json( array(
                    'success' => false,
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            if ( $security_valid ) {
                if ( isset( $_POST['account_id'] ) && !empty( $_POST['account_id'] ) ) {
                    $account_id = sanitize_text_field( wp_unslash( $_POST['account_id'] ) );
                    // 3.7.5: a manually-entered connected account must be a Stripe Connect
                    // account id ('acct_…'). Reject anything else up front so a typo/paste
                    // error can't seed a junk cache row that then fails every transfer.
                    if ( strpos( $account_id, 'acct_' ) !== 0 ) {
                        spp_platform_state_lock_release();
                        wp_send_json( array(
                            'success' => false,
                            'message' => esc_html__( 'Please enter a valid Stripe Connect account ID — it should start with "acct_".', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                        return;
                    }
                    $data_keys = $this->stp_retrieve_keys();
                    $secret_key = ( is_array( $data_keys ) && !empty( $data_keys['secret_key'] ) ? (string) $data_keys['secret_key'] : '' );
                    $custom_mode = ( $secret_key !== '' && class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ? \SplitPay\Core\PlatformDetector::secretKeyMode( $secret_key ) : '' );
                    if ( $custom_mode === '' ) {
                        spp_platform_state_lock_release();
                        wp_send_json( array(
                            'success' => false,
                            'message' => esc_html__( 'Add a valid Stripe platform key for this mode before saving a connected account.', 'bsd-woo-stripe-connect-split-pay' ),
                        ) );
                        return;
                    }
                    $candidates_by_mode = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
                    $verification = $this->spp_store_manual_account_from_catalog( $account_id, $custom_mode, (array) ($candidates_by_mode[$custom_mode] ?? array()) );
                    if ( empty( $verification['success'] ) ) {
                        $status = (string) ($verification['status'] ?? 'catalog_unavailable');
                        if ( $status === 'rejected' ) {
                            $message = esc_html__( 'Stripe rejected this connected account, so it was not added.', 'bsd-woo-stripe-connect-split-pay' );
                        } elseif ( $status === 'not_found' ) {
                            $message = esc_html__( 'Stripe does not list this account as connected to your platform in this mode, so it was not saved.', 'bsd-woo-stripe-connect-split-pay' );
                        } elseif ( $status === 'write_failed' ) {
                            $message = esc_html__( 'The connected account cache could not be updated safely. Please try again.', 'bsd-woo-stripe-connect-split-pay' );
                        } else {
                            $message = esc_html__( 'Stripe could not complete the connected-account list for this mode, so the account was not saved. Please try again.', 'bsd-woo-stripe-connect-split-pay' );
                        }
                        spp_platform_state_lock_release();
                        wp_send_json( array(
                            'success' => false,
                            'message' => $message,
                        ) );
                        return;
                    }
                    $account_name = (string) $verification['account_name'];
                    $account_email = (string) $verification['account_email'];
                    // wp_send_json() terminates — `die;` was unreachable.
                    spp_platform_state_lock_release();
                    wp_send_json( array(
                        'success'       => true,
                        'account_name'  => $account_name,
                        'account_email' => $account_email,
                    ) );
                    return;
                }
            }
            spp_platform_state_lock_release();
            return;
        }

        public function clear_accounts() {
            // PT-fix-3.7.5 (security #1A): fully reworked. Previous version:
            //   1. Returned success:true even when nonce failed and DELETE did nothing
            //      — Integrations-tab button silently never worked for merchants
            //   2. Accepted only 'ajax-security' nonce (no 'spp_clear_accounts'),
            //      so the actual "Clear Synced Accounts" UI button never matched
            //   3. The `delete from {table}` had no WHERE clause — any caller
            //      who knew the legacy nonce mass-wiped the connected-accounts
            //      table for the whole site
            // New behaviour: accept EITHER the legacy 'ajax-security' nonce OR the
            // modern 'spp_clear_accounts' nonce (UI button uses the modern one;
            // retain legacy for back-compat with old AJAX callers). Return
            // success only after the DELETE has been issued. Use wp_send_json_error
            // for non-OK paths so the JS can react.
            if ( !current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( array(
                    'reason' => 'insufficient_caps',
                ), 403 );
            }
            $nonce = ( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '' );
            if ( empty( $nonce ) && isset( $_POST['security'] ) ) {
                $nonce = sanitize_text_field( wp_unslash( $_POST['security'] ) );
            }
            $nonce_valid = $nonce && (wp_verify_nonce( $nonce, 'spp_clear_accounts' ) || wp_verify_nonce( $nonce, 'ajax-security' ));
            if ( !$nonce_valid ) {
                wp_send_json_error( array(
                    'reason' => 'invalid_nonce',
                ), 403 );
            }
            if ( !spp_platform_state_lock_acquire() ) {
                wp_send_json_error( array(
                    'reason'  => 'platform_state_busy',
                    'message' => spp_platform_state_busy_message(),
                ), 409 );
            }
            global $wpdb;
            // `bsd_strp_accnt` is a per-site cache of Stripe accounts. Truncating
            // the whole table IS the intended semantics of "Clear Synced Accounts".
            // Documented here so a future reviewer doesn't add a phantom WHERE.
            $deleted = $wpdb->query( 
                // Constant table name ($wpdb->prefix . SPP_STRP_ACCNT_TABLE); unconditional DELETE (clear cache) has no bindable parameters.
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
                'DELETE FROM ' . $wpdb->prefix . SPP_STRP_ACCNT_TABLE
             );
            delete_option( 'last_fetched_account' );
            delete_option( 'is_all_sca_fetched' );
            delete_option( 'spp_account_countries' );
            delete_option( 'spp_platform_country' );
            spp_platform_state_lock_release();
            wp_send_json_success( array(
                'deleted_rows' => (int) $deleted,
            ) );
            return;
        }

        public function create_table() {
            global $wpdb, $bsd_stripe_account_tbl_ver;
            $bsd_stripe_account_tbl_installed_ver = get_option( 'bsd_stripe_account_tbl_ver' );
            if ( $bsd_stripe_account_tbl_installed_ver != $bsd_stripe_account_tbl_ver ) {
                $charset_collate = $wpdb->get_charset_collate();
                $sql = 'CREATE TABLE IF NOT EXISTS ' . $wpdb->prefix . SPP_STRP_ACCNT_TABLE . " (\n\t\t\t\t\tbsd_sat_id bigint(20) NOT NULL AUTO_INCREMENT,\n\t\t\t\t\tbsd_account_id varchar(55) DEFAULT '' NOT NULL,\n\t\t\t\t\tbsd_account_name varchar(55) DEFAULT '' NOT NULL,\n\t\t\t\t\tbsd_account_email varchar(255) DEFAULT '' NOT NULL,\n\t\t\t\t\tbsd_account_mode varchar(10) DEFAULT '' NOT NULL,\n\t\t\t\t\tPRIMARY KEY  (bsd_sat_id)\n\t\t\t\t) {$charset_collate};";
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                dbDelta( $sql );
                add_option( 'bsd_stripe_account_tbl_ver', $bsd_stripe_account_tbl_ver );
                $bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account' );
                // 3.7.5: stamp the legacy seed account with the current mode.
                $seed_id = trim( (string) $bsd_split_pay_stripe_connect_woo_stripe_connected_account );
                $seed_mode = $this->current_connect_mode();
                if ( strpos( $seed_id, 'acct_' ) === 0 && in_array( $seed_mode, array('test', 'live'), true ) ) {
                    ( new \SplitPay\Core\ConnectedAccounts() )->upsertAccountMembership(
                        $seed_id,
                        $seed_mode,
                        null,
                        null
                    );
                }
            }
        }

        public function is_stripe_enabled_and_configured() {
            if ( !class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ) {
                return false;
            }
            $mode = ( function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' ) ? spp_universal_display_mode() : $this->active_stripe_mode() );
            $readiness = \SplitPay\Core\ReadinessEvaluator::local( $mode );
            // This legacy method controls access to the settings needed to repair
            // routing, so it intentionally gates on verified platform configuration,
            // not the final routing-ready flag (which would make an empty Main tab
            // impossible to configure). Recipient truth is enforced by the choices
            // and preflight that consume this exact same result.
            return !empty( $readiness['key']['detected'] ) && !empty( $readiness['platform']['identity_verified'] );
        }

    }

}