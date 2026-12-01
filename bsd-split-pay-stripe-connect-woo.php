<?php

/**
 * Plugin Name: Split Pay for Stripe Connect
 * Plugin URI:        https://splitpayplugin.com/
 * Description:       Split payments made in WooCommerce stores between a Stripe Connected Account and a Stripe Platform Account
 * Version:           3.8.11
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * Author:            ionNebula
 * Author URI:        https://ionnebula.com
 * License:           GPL-3.0+
 * License URI:       http://www.gnu.org/licenses/gpl-3.0
 * Text Domain:       bsd-woo-stripe-connect-split-pay
 * Domain Path:       /languages
 *
 * WC requires at least: 7.9
 * WC tested up to: 11.3
 *
 * @package     bspscw
 */
namespace BSD_Split_Pay_Stripe_Connect_Woo;

// If this file is called directly, abort.
if ( !defined( 'WPINC' ) ) {
    die;
}
if ( !function_exists( 'add_action' ) ) {
    echo 'Hello! I\'m just a plugin. There\'s nothing I can do when called directly.';
    exit;
}
/*
 * Plugin constants.
 *
 * Hoisted out of the cold-load `else` branch below so PHPStan can statically
 * see the defines and other call sites referencing SPP_PLUGIN_URI / URL /
 * DIR / etc. don't trip the "constant not found" check (audit P1.2 — 203
 * findings). The `! defined()` guards are kept so a hot-load (plugin file
 * re-included for any reason) is a no-op.
 *
 * Runtime behavior is unchanged: in the cold load these run BEFORE the
 * Freemius init below (which used to also include them); in the hot load
 * they short-circuit on the guards. All callers see the same values they
 * always did.
 */
if ( !defined( 'SPP_PLUGIN_VER' ) ) {
    if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
        define( 'SPP_PLUGIN_VER', (string) time() );
    } else {
        define( 'SPP_PLUGIN_VER', '3.8.11' );
    }
}
if ( !defined( 'SPP_PLUGIN_MAIN_FILE_PATH' ) ) {
    define( 'SPP_PLUGIN_MAIN_FILE_PATH', __FILE__ );
}
// A co-installed Free/PRO peer reaches this file after the shared class is
// already loaded. Register its exact entrypoint before Freemius can alter the
// active basename so both channels receive the same downgrade protection.
if ( class_exists( '\\SplitPay\\Core\\PluginDowngradeGuard', false ) ) {
    \SplitPay\Core\PluginDowngradeGuard::register( __FILE__ );
}
if ( !defined( 'SPP_CORE_VENDOR_FEE_ALLOCATION_CAPABILITY_VERSION' ) ) {
    define( 'SPP_CORE_VENDOR_FEE_ALLOCATION_CAPABILITY_VERSION', '3.8.4' );
}
// Active ownership is order-scoped. A site-wide marker would be false for
// legacy/in-progress orders that intentionally retain their pre-upgrade plan.
if ( !defined( 'SPP_CORE_VENDOR_FEE_ALLOCATION_FILTER_REGISTERED' ) ) {
    define( 'SPP_CORE_VENDOR_FEE_ALLOCATION_FILTER_REGISTERED', true );
    add_filter(
        'spp_core_vendor_fee_allocation_active',
        static function ( $active = false, $order = null ) {
            return ( class_exists( '\\SplitPay\\Core\\TransferEngine' ) ? \SplitPay\Core\TransferEngine::coreOwnsVendorFeeAllocationForOrder( $order ) : false );
        },
        PHP_INT_MAX,
        2
    );
}
/**
 * 3.7.5 (sc-7242b): WooCommerce HPOS + Cart/Checkout-Blocks compatibility — declared
 * here at file-scope (not inside a class method) so each plugin instance declares
 * for its own __FILE__.
 *
 * The legacy declaration inside `BSD_SCA::spp_hpos_declare_compatibility()` and
 * `WooCommerceIntegration::declareHposCompatibility()` both pass
 * SPP_PLUGIN_MAIN_FILE_PATH — but that constant is `defined()`-guarded, so on a
 * normal PRO+FREE co-install the constant resolves to whichever main file loaded
 * first (alphabetically PRO: `split-pay-plugin-pro/...`). FREE's class method
 * therefore declared compatibility against the wrong file path, leaving FREE
 * unflagged. WC's incompatibility tracker matches the declaration against the
 * basename of the active-plugin file, so FREE showed up as "Incompatible plugin
 * detected" on every PRO+FREE site even though SPP is fully HPOS-aware.
 *
 * Declaring here at file-scope uses the literal __FILE__ of THIS plugin file —
 * which is correct whether this is PRO or FREE — and bypasses the shared
 * constant entirely.
 */
add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );
if ( !defined( 'SPP_PLUGIN_DIR' ) ) {
    define( 'SPP_PLUGIN_DIR', __DIR__ );
}
if ( !defined( 'SPP_PLUGIN_URL' ) ) {
    define( 'SPP_PLUGIN_URL', __FILE__ );
}
if ( !defined( 'SPP_PLUGIN_URI' ) ) {
    define( 'SPP_PLUGIN_URI', plugin_dir_url( __FILE__ ) );
}
if ( !defined( 'SPP_PLUGIN_ASSETS' ) ) {
    define( 'SPP_PLUGIN_ASSETS', plugin_dir_url( __FILE__ ) . 'assets' );
}
if ( !defined( 'SPP_PLUGIN_BASE_NAME' ) ) {
    define( 'SPP_PLUGIN_BASE_NAME', plugin_basename( __FILE__ ) );
}
if ( !defined( 'SPP_PLUGIN_INCLUDES' ) ) {
    define( 'SPP_PLUGIN_INCLUDES', SPP_PLUGIN_DIR . '/includes' );
}
if ( !defined( 'SPP_PLUGIN_UPGRADE_URL' ) ) {
    define( 'SPP_PLUGIN_UPGRADE_URL', '?billing_cycle=annual&page=bsd-split-pay-stripe-connect-woo-pricing' );
}
if ( !defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
    define( 'SPP_STRP_ACCNT_TABLE', 'bsd_strp_accnt' );
}
if ( !defined( 'SPP_ALLOWED_HTML_TAGS' ) ) {
    define( 'SPP_ALLOWED_HTML_TAGS', array(
        'a' => array(
            'href'   => array(),
            'target' => array(),
        ),
    ) );
}
if ( !defined( 'SPP_SCA_PER_PAGE' ) ) {
    define( 'SPP_SCA_PER_PAGE', 100 );
}
/*
 * SPP_TEST_CONNECT_ID and SPP_LIVE_CONNECT_ID stay defined for any third-party
 * code that reads them, but are empty since 3.8.8. They held a Stripe OAuth
 * client id of the previous owner's platform, which Stripe no longer accepts
 * ("Standard OAuth is disabled for this account"). Onboarding uses accountLinks,
 * and the 3.8.5 OAuth flow in includes/admin/class-bsd-sca.php uses the store's
 * own saved client id.
 *
 * @deprecated 3.7.0 Use the accountLinks onboarding flow.
 */
if ( !defined( 'SPP_TEST_CONNECT_ID' ) ) {
    define( 'SPP_TEST_CONNECT_ID', '' );
}
if ( !defined( 'SPP_LIVE_CONNECT_ID' ) ) {
    define( 'SPP_LIVE_CONNECT_ID', '' );
}
if ( !defined( 'SPP_TRANSFER_LOG_TABLE' ) ) {
    define( 'SPP_TRANSFER_LOG_TABLE', 'bsd_scsp_transfer_log' );
}
if ( !defined( 'SPP_CONNECTED_ID_TABLE' ) ) {
    define( 'SPP_CONNECTED_ID_TABLE', 'bsd_strp_connected_id' );
}
// 3.8.0 — per-vendor outstanding-debt ledger (auto refund reclaim via net balances).
// SPP_VENDOR_DEBT_TABLE holds one running-balance row per (account, mode, currency);
// SPP_VENDOR_DEBT_EVENTS_TABLE is the append-only audit + idempotency log.
if ( !defined( 'SPP_VENDOR_DEBT_TABLE' ) ) {
    define( 'SPP_VENDOR_DEBT_TABLE', 'bsd_scsp_vendor_debt' );
}
if ( !defined( 'SPP_VENDOR_DEBT_EVENTS_TABLE' ) ) {
    define( 'SPP_VENDOR_DEBT_EVENTS_TABLE', 'bsd_scsp_vendor_debt_events' );
}
// Begin Freemius.
if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
    bsdwcscsp_fs()->set_basename( false, __FILE__ );
} else {
    // 3.7.5 static-analysis: outer if/else above already gates on
    // function_exists( ...\bsdwcscsp_fs ), so the duplicate inner
    // guard `if ( ! function_exists( ... ) )` was dead.
    /** Create a helper function for easy SDK access. */
    function bsdwcscsp_fs() {
        global $bsdwcscsp_fs;
        if ( !isset( $bsdwcscsp_fs ) ) {
            // Include Freemius SDK.
            require_once __DIR__ . '/freemius/start.php';
            $bsdwcscsp_fs = fs_dynamic_init( array(
                'id'               => '5491',
                'slug'             => 'bsd-split-pay-stripe-connect-woo',
                'premium_slug'     => 'split-pay-plugin-pro',
                'type'             => 'plugin',
                'public_key'       => 'pk_87287c4bbc0e070483f667959b2a1',
                'is_premium'       => false,
                'premium_suffix'   => 'PRO',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'menu'             => array(
                    'slug'       => 'bsd-split-pay-stripe-connect-woo-settings',
                    'first-path' => 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings',
                    'support'    => false,
                ),
                'is_live'          => true,
                'is_org_compliant' => true,
            ) );
        }
        return $bsdwcscsp_fs;
    }

    // Init Freemius.
    bsdwcscsp_fs();
    // Signal that SDK was initiated.
    do_action( 'bsdwcscsp_fs_loaded' );
    // End Freemius.
    // SPP constants are now defined unconditionally at file scope above
    // (audit P1.2 — hoisted out of this else-branch so PHPStan can see
    // them). The `! defined()` guards make the hoist runtime-safe.
    function bsdwcscsp_fs_custom_icon() {
        return SPP_PLUGIN_DIR . '/assets/bsd-split-pay-stripe-connect-woo-icon-300x300.png';
    }

    /**
     * Guarded \WC_Stripe_Logger::log() shim — 3.7.4 (sc-7193).
     *
     * Mirrors the pattern in BSD_SCSP_Main_Plugin::safe_wcs_log() and
     * SplitPay\Integrations\WooCommerce\WooCommerceIntegration::safe_wcs_log(),
     * but exposed at namespace scope so admin / Frontend / non-class files
     * can call a single helper instead of duplicating the class_exists +
     * method_exists chain at every log site.
     *
     * Bare \WC_Stripe_Logger::log() calls cause a fatal on sites that run
     * Payment Plugins' Stripe gateway (woo-stripe-payment) WITHOUT the
     * official WooCommerce Stripe Payment Gateway. That class either does
     * not exist or implements log() as a removed-in-9.7 method depending
     * on the gateway combination. 3.7.1 + 3.7.3 fixed the bulk of the
     * call sites in the legacy main class + namespaced Core/ +
     * Integrations/ trees; this helper closes the remaining gap in
     * includes/admin/class-bsd-sca.php and any other admin/Frontend file
     * that needs to log without owning a class instance.
     *
     * 3.8.5: WooCommerce Stripe's logger drops everything unless its own
     * "Log debug messages" setting is on (off by default), which silently lost
     * the Stripe reason behind failed vendor onboarding. Write to WooCommerce's
     * own log (WooCommerce > Status > Logs, source "split-pay") whenever
     * WooCommerce is loaded; PHP's error log remains the last fallback.
     *
     * @param string $message Log message.
     * @param string $level   'error' (default), 'warning' or 'info'.
     * @return void
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
        function spp_safe_wcs_log(  $message, $level = 'error'  ) {
            if ( function_exists( 'wc_get_logger' ) ) {
                $logger = wc_get_logger();
                $level = ( in_array( $level, array('error', 'warning', 'info'), true ) ? $level : 'error' );
                if ( is_object( $logger ) && method_exists( $logger, $level ) ) {
                    $logger->{$level}( (string) $message, array(
                        'source' => 'split-pay',
                    ) );
                    return;
                }
            }
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( (string) $message );
        }

    }
    /**
     * Per-order Stripe-idempotency attempt counter — 3.7.5 (sc-YA8).
     *
     * Advances the implicit initial `a1` generation to `a2`, then `a3`, etc.
     * Initial deliveries never call this helper; they read the current generation
     * without writing. The value is appended to every Stripe Transfer idempotency
     * key SPP creates for a genuine retry so it cannot collide with the prior
     * attempt's cached request fingerprint.
     *
     * Without this suffix, Stripe rejects a retry whose params changed at all
     * (even by a single rounding cent) with `idempotency_key_in_use` — observed
     * in production on a live store, 2026-05: the destination
     * accounts lacked the `transfers` capability so the first attempt failed
     * 3×, the order then moved Processing → Completed, SPP retried, all 3
     * collided on the prior keys, and the real error was masked by the
     * idempotency error in the order notes.
     *
     * Legacy transfer_controller batches call this helper. The modern engine
     * keeps initial deliveries read-only at a1 and advances only from its genuine
     * retry entry points through TransferEngine::bumpAttemptSalt().
     *
     * @param int $order_id WC / FluentCart order id.
     * @return string e.g. "a2", "a3". Always non-empty.
     * @throws \SplitPay\Core\DeferredMoneyOperationException When durable retry
     *         metadata cannot be read, written, or verified.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\spp_bump_idem_attempt' ) ) {
        function spp_bump_idem_attempt(  $order_id  ) {
            $order_id = (int) $order_id;
            $order = ( function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null );
            $read = static function () use($order, $order_id) {
                if ( $order && method_exists( $order, 'get_meta' ) ) {
                    if ( method_exists( $order, 'read_meta_data' ) ) {
                        $order->read_meta_data( true );
                    }
                    return $order->get_meta( '_spp_idem_attempt', true );
                }
                if ( function_exists( 'get_post_meta' ) ) {
                    return get_post_meta( $order_id, '_spp_idem_attempt', true );
                }
                throw new \RuntimeException('No durable order-meta reader is available.');
            };
            $write = static function ( string $value ) use($order, $order_id) : void {
                if ( $order && method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save' ) ) {
                    $order->update_meta_data( '_spp_idem_attempt', $value );
                    if ( false === $order->save() ) {
                        throw new \RuntimeException('WooCommerce returned false while saving retry metadata.');
                    }
                    return;
                }
                if ( function_exists( 'update_post_meta' ) ) {
                    if ( false === update_post_meta( $order_id, '_spp_idem_attempt', $value ) ) {
                        throw new \RuntimeException('WordPress could not save retry metadata.');
                    }
                    return;
                }
                throw new \RuntimeException('No durable order-meta writer is available.');
            };
            // The retained legacy controller is unhooked, but if third-party code
            // still reaches it, use the exact modern fail-closed semantics: missing
            // meta represents initial a1, so the first genuine bump is always a2.
            return \SplitPay\Core\TransferEngine::advanceAttemptSalt( $order_id, $read, $write );
        }

    }
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\spp_vendor_account_type' ) ) {
        /**
         * The Stripe account TYPE to create for vendors who onboard (3.8.1).
         *
         * Reads the `spp_vendor_account_type` setting (Vendor Onboarding tab),
         * whitelisted to 'standard' (default) or 'express'. This is the DEFAULT value
         * the three accounts->create() sites pass into the `spp_account_create_args`
         * filter, so an operator's own filter still overrides it (e.g. Custom /
         * Accounts-v2 `controller` args). An unset or malformed option resolves to
         * 'standard' — byte-identical to pre-3.8.1 behaviour.
         *
         * @return string 'standard'|'express'.
         */
        function spp_vendor_account_type() {
            $type = ( function_exists( 'get_option' ) ? get_option( 'spp_vendor_account_type', 'standard' ) : 'standard' );
            return ( in_array( $type, array('standard', 'express'), true ) ? $type : 'standard' );
        }

    }
    // Load plugin icon from custom path.
    bsdwcscsp_fs()->add_filter( 'plugin_icon', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs_custom_icon' );
    /**
     * Plugin uninstall cleanup — Freemius `after_uninstall` hook.
     *
     * Freemius blocks plugins that ship a top-level `uninstall.php` because it
     * pre-empts FS's own uninstall lifecycle (the feedback survey, etc.).
     * Registering the cleanup against `after_uninstall` runs at the same
     * lifecycle moment (right after WordPress fires the uninstall hook) but
     * routes through FS so the feedback survey + telemetry still fire.
     *
     * Scope of deletion: every wp_option SPP writes during its lifetime + the
     * diagnostic cron hook. Sourced from plugin-testing-suite scope.yml +
     * 3.7.5-NEW additions (spp_deauthorized_accounts, spp_uninstall_remove_all_data).
     *
     * Destructive opt-in: when the customer has selected destructive cleanup
     * under Settings → Split Pay (the `spp_uninstall_remove_all_data='1'`
     * flag), this also drops the five SPP-owned custom tables. Eligible
     * namespaced vendor metadata is removed only when every multisite site opts
     * in. Read the flag BEFORE the option sweep so it survives long enough to be
     * honoured here.
     *
     * Multisite (3.7.5 — sc-MULTISITE-UNINSTALL): WordPress fires the uninstall
     * hook ONCE — in the context of the single blog where the network admin
     * triggers deletion (the primary blog), NOT once per blog. So a naive
     * `delete_option()` + `$wpdb->prefix` DROP would purge only that one blog and
     * leave every OTHER subsite's options (including Stripe secret keys) and the
     * five per-blog custom tables as orphans — a data-minimisation breach
     * (PCI-DSS / GDPR) mirroring the per-blog activation loop in
     * includes/activate.php. We therefore iterate every blog under
     * `switch_to_blog()` and run the same per-blog cleanup in each, so options +
     * tables are removed network-wide. `delete_site_option()` (run once) covers
     * the network-wide variant some installs use for sitewide options.
     *
     * @since 3.7.5
     * @return void
     */
    function bsdwcscsp_fs_uninstall_cleanup() {
        // The canonical option-key inventory. Mirrors the executable source
        // inventory used by plugin-testing-suite. Any new wp_option SPP introduces
        // MUST be added here AND to the suite scope.yml at the same time.
        $spp_options_to_delete = array(
            // 3.7.4 / 3.7.5 migration sentinels — guard idempotent migrations.
            'bsd_split_pay_375_reconciled_stripe_mode',
            'bsd_split_pay_376_transfer_log_indexes',
            'bsd_split_pay_377_added_account_mode',
            'bsd_split_pay_377_modes_detected',
            'bsd_split_pay_374_recovery_notice',
            'bsd_split_pay_374_recovery_stats',
            // 3.7.5 — per-site mode-mismatch admin-notice state written by
            // includes/admin/spp-mode-mismatch-notice.php (SPP_MODE_MISMATCH_OPTION).
            // Dismissible via the persist-dismiss AJAX, but if never dismissed it
            // would survive uninstall — add it so removal is data-minimal.
            'bsd_spp_mode_mismatch_notices',
            // 3.8.0 — incompatible-gateway (charge-not-in-platform) notice state
            // written by includes/admin/spp-incompatible-gateway-notice.php.
            'bsd_spp_incompatible_gateway_notices',
            // Plugin settings (set via Settings → Split Pay).
            'bsd_split_pay_stripe_connect_woo_back_end',
            'bsd_split_pay_stripe_connect_woo_exclude_shipping',
            'bsd_split_pay_stripe_connect_woo_exclude_tax',
            'bsd_split_pay_stripe_connect_woo_stripe_connected_account',
            'bsd_split_pay_stripe_connect_woo_transfer_percentage',
            // Schema-version sentinels written by includes/activate.php +
            // includes/admin/plugin-updates/class-db-updates.php.
            'bsd_log_table_created',
            'bsd_log_table_integration_source',
            'bsd_connected_id_table_created',
            'bsd_stripe_account_tbl_ver',
            'bsd_wc_scsp_db_version',
            'bsd_migration',
            // Misc SPP-owned wp_options (legacy + onboarding).
            'spp_account_countries',
            'spp_account_id_table',
            // Legacy scalar global-routing inputs retained for upgrade import by
            // ConnectedIdSchemaReconciler. Split Pay owns both values, so leaving
            // them behind would silently resurrect routing after reinstall.
            'bsd_spscwt_type',
            'bsd_spscwt_amount',
            'spp_delayed_transfers_enabled',
            'spp_platform_country',
            'spp_setting_redirect',
            'spp_vendor_roles',
            'spp_keys_copied',
            // 3.7.5 NEW — AccountLifecycleHandler's deauthorized-accounts list.
            'spp_deauthorized_accounts',
            // 3.8.0 NEW — confirmed Stripe PLATFORM identity persisted by
            // PlatformDetector (BSD_SCA::store_platform_identity + migration-380).
            'spp_platform_account_id',
            'spp_platform_account_name',
            'spp_platform_account_email',
            'spp_platform_confirmed_mode',
            // 3.8.2 — independently verified Test/Live platform identities.
            'spp_platform_identities_by_mode',
            // 3.8.0 NEW — migration-380 sentinel (legacy → canonical key promote).
            'bsd_split_pay_380_keys_promoted',
            // 3.8.0 NEW — Universal Stripe system opt-in flag (Status-tab migration).
            'spp_universal_gateway_optin',
            // 3.8.0 NEW — first-run setup wizard state.
            'spp_wizard_completed',
            'spp_wizard_redirected',
            // 3.8.0 NEW — WCFM marketplace adapter (sc-7133/sc-7214): the shared
            // adapter settings option + per-plan transfer-% overrides.
            'spp_marketplace_settings',
            'spp_wcfm_plan_transfer_overrides',
            // 3.7.5 NEW — destructive-wipe opt-in flag. Always cleared so a
            // reinstall starts with the safe default ('0').
            'spp_uninstall_remove_all_data',
            // PT-fix-3.7.5 (security #259): Stripe secret-key options that
            // the source audit found weren't being cleared. Customer expects
            // secret keys wiped when plugin is uninstalled (PCI-DSS, GDPR
            // data minimisation). These are the 6 secret-key options +
            // 3 corresponding public-key options + the leftover misc options
            // from the pre-3.7.5 era. Added unconditionally (not just under
            // the destructive-wipe gate) because secrets-cleanup is the
            // minimum expected behavior on plugin removal.
            'stripe_test_api_secret_key',
            'stripe_test_api_public_key',
            'stripe_api_secret_key',
            'stripe_api_public_key',
            'spp_wc_stripe_test_secret_key',
            'spp_wc_stripe_live_secret_key',
            'spp_pp_stripe_test_secret_key',
            'spp_pp_stripe_live_secret_key',
            'spp_fc_stripe_test_secret_key',
            'spp_fc_stripe_live_secret_key',
            // Other SPP-owned options the source audit found unswept.
            'bsd_last_page',
            'sps_test_webhook_update',
            'sps_webhook_update',
            'last_fetched_account',
            'is_all_sca_fetched',
            'sending_meta',
            'transfer_taxes',
            'tax_transfer_type',
            'transfer_email',
            'coupon_adjust_transfers',
            'vendor_onboading',
            // note: documented misspelling, preserved for backcompat
            'enable_title_description',
            'onboarding_title',
            'onboarding_description',
            'bsd_trnsfr_shpng_fees',
            // 3.8.4 — reset the request-generation token on every uninstall so an
            // onboarding request begun before removal can never resume after reinstall.
            'spp_connect_identity_generation',
            // Marketplace account-capability cache (admin/class-bsd-sca.php).
            'spp_account_caps',
            // 3.8.x — further options the data-minimization test found written but
            // unswept (admin/class-bsd-sca.php, class-db-updates.php, DokanDashboard.php).
            'spp_connect_platform',
            'bsd_spp_380_modes_reverified',
            'spp_vendor_product_split_pct',
            'spp_auto_product_on_disconnect',
            'spp_success_message',
            // 3.8.1 — vendor connected-account type (standard | express).
            'spp_vendor_account_type',
            'bsd_split_pay_382_added_product_id',
            'spp_dokan_endpoint_flushed',
            // 3.8.x — vendor debt ledger (auto refund reclaim) options the
            // data-minimization test found written but unswept: the admin
            // enable toggle (admin/class-bsd-sca.php) + the 383 schema/migration
            // sentinel (includes/activate.php + class-db-updates.php).
            'spp_enable_vendor_debt_ledger',
            'spp_sequential_global_splits',
            'spp_shipping_class_split',
            'spp_bulk_product_settings_generation',
            'spp_product_settings_mutation_journal_v1',
            'bsd_split_pay_383_vendor_debt_ledger',
            // 3.8.4 — one-time "repair account mode from the transfer log" sentinel
            // (includes/admin/plugin-updates/class-db-updates.php). Was written but
            // not swept; the data-minimization test flagged it as an orphan.
            'bsd_split_pay_384_mode_repair_from_log',
            // 3.8.1 (T-REFUND2) — one-time "added ordered_product_id to the transfer
            // log" schema-migration sentinel (migration-385 / class-db-updates.php).
            'bsd_split_pay_385_added_ordered_product_id',
            // 3.8.4 (SC-7471) — signed per-line sequential contribution column
            // migration sentinel.
            'bsd_split_pay_387_sequential_contributions',
            // 3.8.3 (F1) — one-time "backfill the per-mode verified platform
            // identity from the saved key" sentinel / attempt counter
            // (migration-386 / class-db-updates.php).
            'bsd_split_pay_386_platform_identity_backfill',
            // 3.8.1 (Talha) — opt-in native order-fee routing map (fee name => account).
            'spp_fee_routing',
            'spp_vendor_fee_allocation_enabled',
            'spp_vendor_fee_allocation_cutover_v1',
            // 3.8.2 (sc-6999) — field-value → connected-account routing card
            // {enabled, field_label, rules[{match,account}]}.
            'spp_field_routing',
            // 3.8.2 release-gate reconciliation — legacy, readiness, payout, and
            // vendor-setting options that are present in the executable inventory.
            'bsd_spp_380_reverify_cursor',
            'bsd_wc_scsp_exclude_shipping',
            'bsd_wc_scsp_exclude_tax',
            'bsd_wc_scsp_stripe_connected_account',
            'bsd_wc_scsp_transfer_percentage',
            'spp_auto_vendor_product',
            'spp_custom_success_page',
            'spp_failed_payouts',
            'spp_last_stripe_event_at_live',
            'spp_last_stripe_event_at_test',
            'spp_vendor_qr_enabled',
            'spp_vendor_tx_email_customer',
            'spp_vendor_tx_email_vendor',
            'spp_webhook_health_live',
            'spp_webhook_health_test',
            // 3.8.5 — Stripe OAuth client IDs (public identifiers) for connecting existing accounts.
            'spp_connect_oauth_client_id_test',
            'spp_connect_oauth_client_id_live',
            // 3.9.0 — opt-in error reports (includes/Core/ErrorReports.php): the
            // yes/no answer, the random report id, the unsent queue, heartbeat time.
            'spp_error_reports_consent',
            'spp_error_reports_install_id',
            'spp_error_reports_queue',
            'spp_error_reports_heartbeat',
            'spp_error_reports_lock',
        );
        // Site-scoped authentication material for order-meta money journals. Keep it
        // when financial data is retained so a reinstall can still authenticate and
        // finish pending records; erase it with the journals' owning data only after
        // this individual site explicitly opts into destructive cleanup. It is never
        // a network option and therefore is intentionally absent from the site-option
        // sweep below.
        $spp_options_remove_on_opt_in = array(
            'spp_money_operation_signing_key_v1',
            // A signed legacy migration scope is retained with pending financial
            // state on a normal uninstall. The same explicit destructive-data choice
            // that removes its HMAC key also removes the scope.
            'spp_vendor_fee_allocation_legacy_scope_v1',
            // Sequential plans and line-contribution records remain in the retained
            // transfer/order data after a normal uninstall. Preserve their HMAC key
            // too so a reinstall can still authenticate and safely refund them. This
            // site-scoped key is erased only when that individual blog explicitly
            // selects destructive data removal.
            'spp_sequential_signing_key',
            // 3.8.4 connected-identity state is authoritative routing data, not an
            // ephemeral cache. Keep the exact site map, explicit-pair registry, strict
            // post-platform-replacement policy, and literal WCFM opt-in whenever the
            // account/financial tables are retained. Removing only part of this bundle
            // would change routing after reinstall, especially on multisite. The
            // request-generation token remains in the always-remove list above so stale
            // in-flight onboarding is still invalidated.
            'spp_connect_link_minted',
            'spp_connect_user_mode_accounts',
            'spp_strict_recipient_catalog_modes',
            'spp_wcfm_identity_bound_generic_connect_enabled',
        );
        // Dismissals are ephemeral and never need to outlive the plugin. Vendor
        // identity/routing metadata is retained with the financial tables by
        // default, then removed only under the explicit destructive opt-in.
        $spp_user_meta_always_remove = array(
            'spp_config_incomplete_notice_dismissed',
            'spp_marketplace_coexist_notice_dismissed',
            'spp_no_transfer_source_notice_dismissed',
            'spp_pewc_beta_notice_dismissed',
            'spp_stale_marketplace_notice_dismissed',
            'spp_universal_migration_notice_dismissed'
        );
        $spp_user_meta_remove_on_opt_in = array(
            '_register_vendor_split_pay_plugin',
            '_spp_dokan_adopt_optout',
            'spp_connect_acct_live',
            'spp_connect_acct_test',
            'spp_vendor_product_id_live',
            'spp_vendor_product_id_test'
        );
        // Marketplace auto-link proof and pending-link diagnostics are wholly
        // plugin-owned post meta. Retain them with product routing by default so a
        // reinstall can still authenticate an automatic assignment; remove only on
        // an exact destructive opt-in after generation/journal recovery is proven
        // complete. Product routing and Dokan supplier fields intentionally remain.
        $spp_post_meta_remove_on_opt_in = array(
            '_bsd_spp_wcfm_autolink_provenance_v1',
            '_bsd_spp_dokan_autolink_provenance_v1',
            '_bsd_spp_wcfm_unlinked',
            '_bsd_spp_dokan_unlinked'
        );
        // Legacy `account_id`, `failed_account_id`, and `is_onboard` keys are
        // intentionally retained: their generic names do not prove Split Pay
        // ownership, so a network-wide delete could erase another plugin's data.
        $spp_remove_vendor_user_meta = true;
        // Per-blog cleanup. Runs in whatever blog context is current when called
        // (the loop below switches blogs on multisite). Reads the destructive-wipe
        // opt-in PER BLOG — it's a per-blog option, so each subsite honours its own
        // setting — and operates on that blog's `$wpdb->prefix` tables.
        $spp_recovery_option_inventory = array('spp_bulk_product_settings_generation', 'spp_product_settings_mutation_journal_v1');
        $spp_global_options = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_global_option_names';
        if ( function_exists( $spp_global_options ) ) {
            $spp_recovery_option_inventory = array_merge( $spp_recovery_option_inventory, $spp_global_options() );
        }
        $spp_preserve_network_recovery_state = false;
        $spp_purge_current_blog = static function () use(
            $spp_options_to_delete,
            $spp_options_remove_on_opt_in,
            $spp_post_meta_remove_on_opt_in,
            $spp_recovery_option_inventory,
            &$spp_remove_vendor_user_meta,
            &$spp_preserve_network_recovery_state
        ) {
            // Destructive-wipe opt-in — captured BEFORE the option sweep so the
            // toggle survives long enough to be honoured here.
            $spp_should_drop_tables = get_option( 'spp_uninstall_remove_all_data', '0' ) === '1';
            $spp_recovery_verified = false;
            $spp_lock_acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire';
            $spp_lock_release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_release';
            $spp_generation_raw = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read_raw';
            $spp_generation_stable = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
            $spp_journal_read = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_journal_read';
            if ( function_exists( $spp_lock_acquire ) && function_exists( $spp_lock_release ) && function_exists( $spp_generation_raw ) && function_exists( $spp_generation_stable ) && function_exists( $spp_journal_read ) && $spp_lock_acquire() ) {
                try {
                    $spp_recovery_verified = $spp_generation_stable( $spp_generation_raw() ) && false === $spp_journal_read();
                } finally {
                    $spp_lock_release();
                }
            }
            if ( !$spp_recovery_verified ) {
                // Keep every owning state needed for an exact 3.8.4 reinstall recovery.
                // Plugin removal itself blocks transfers, so retaining is safer than
                // deleting the only proof or dropping a table it must restore.
                $spp_should_drop_tables = false;
                $spp_remove_vendor_user_meta = false;
                $spp_preserve_network_recovery_state = true;
            }
            if ( !$spp_should_drop_tables ) {
                // User meta is shared network-wide. Retain it unless every site
                // independently selected destructive cleanup.
                $spp_remove_vendor_user_meta = false;
            }
            foreach ( $spp_options_to_delete as $spp_option_key ) {
                if ( !$spp_recovery_verified && in_array( $spp_option_key, $spp_recovery_option_inventory, true ) ) {
                    continue;
                }
                delete_option( $spp_option_key );
            }
            if ( $spp_should_drop_tables ) {
                foreach ( $spp_options_remove_on_opt_in as $spp_option_key ) {
                    delete_option( $spp_option_key );
                }
                foreach ( $spp_post_meta_remove_on_opt_in as $spp_post_meta_key ) {
                    delete_post_meta_by_key( $spp_post_meta_key );
                }
            }
            // Conditional table drop — destructive, opt-in only.
            // Drop ONLY these custom tables — never wp_postmeta or wp_options
            // (the option sweep above and policy-based user-meta sweep below
            // handle their respective data).
            // IF EXISTS keeps the call atomic on partially-bootstrapped installs.
            // Literals (not the SPP_* constants) so this works even when the main
            // plugin file's constants aren't defined in the uninstall context.
            if ( $spp_should_drop_tables ) {
                global $wpdb;
                $spp_tables_to_drop = array(
                    $wpdb->prefix . 'bsd_scsp_transfer_log',
                    $wpdb->prefix . 'bsd_strp_accnt',
                    $wpdb->prefix . 'bsd_strp_connected_id',
                    // 3.8.x — vendor debt ledger (auto refund reclaim). These hold
                    // per-vendor outstanding-debt balances + the append-only audit
                    // trail; drop them with the rest so uninstall leaves no orphaned
                    // financial data (SPP_VENDOR_DEBT_TABLE / SPP_VENDOR_DEBT_EVENTS_TABLE).
                    $wpdb->prefix . 'bsd_scsp_vendor_debt',
                    $wpdb->prefix . 'bsd_scsp_vendor_debt_events',
                );
                foreach ( $spp_tables_to_drop as $spp_table_name ) {
                    // $spp_table_name is built from $wpdb->prefix plus a hard-coded
                    // literal — no user input enters this string.
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
                    $wpdb->query( "DROP TABLE IF EXISTS `{$spp_table_name}`" );
                }
            }
            // The diagnostic snapshot tool schedules this per-site event when
            // used. The deferred-money hook may exist in either WP-Cron or Action
            // Scheduler; clear both stores so uninstall cannot leave an orphaned
            // payout/reversal callback that no longer has plugin code to handle it.
            wp_clear_scheduled_hook( 'spp_diag_cleanup' );
            wp_clear_scheduled_hook( 'spp_internal_retry_deferred_money_operation' );
            // 3.9.0 opt-in error reports: the hourly send, per site.
            wp_clear_scheduled_hook( 'spp_error_reports_send' );
            if ( function_exists( 'as_unschedule_all_actions' ) ) {
                as_unschedule_all_actions( 'spp_internal_retry_deferred_money_operation' );
            }
        };
        if ( is_multisite() ) {
            // WordPress fires uninstall ONCE (on the primary blog), so we must
            // iterate every blog ourselves or every OTHER subsite's options +
            // tables (incl. Stripe secret keys) leak as orphans. get_sites()
            // returns site objects; switch each, purge, then restore.
            $spp_blog_ids = ( function_exists( 'get_sites' ) ? get_sites( array(
                'fields' => 'ids',
                'number' => 0,
            ) ) : array() );
            if ( empty( $spp_blog_ids ) ) {
                // No evaluated site means no proven network-wide consent.
                $spp_remove_vendor_user_meta = false;
            }
            foreach ( $spp_blog_ids as $spp_blog_id ) {
                switch_to_blog( (int) $spp_blog_id );
                $spp_purge_current_blog();
                restore_current_blog();
            }
            // Network-wide (sitewide) option variants some installs use. A
            // network option is single-instance, so clear these once, outside
            // the per-blog loop. delete_site_option() is a no-op when absent.
            foreach ( $spp_options_to_delete as $spp_option_key ) {
                if ( $spp_preserve_network_recovery_state && in_array( $spp_option_key, $spp_recovery_option_inventory, true ) ) {
                    continue;
                }
                delete_site_option( $spp_option_key );
            }
        } else {
            $spp_purge_current_blog();
        }
        // User metadata is network-global, so remove it once after all per-blog
        // flags have been evaluated. One safe-default site vetoes removal of
        // shared vendor identities needed by that site.
        foreach ( $spp_user_meta_always_remove as $spp_user_meta_key ) {
            delete_metadata(
                'user',
                0,
                $spp_user_meta_key,
                '',
                true
            );
        }
        if ( $spp_remove_vendor_user_meta ) {
            foreach ( $spp_user_meta_remove_on_opt_in as $spp_user_meta_key ) {
                delete_metadata(
                    'user',
                    0,
                    $spp_user_meta_key,
                    '',
                    true
                );
            }
        }
    }

    bsdwcscsp_fs()->add_action( 'after_uninstall', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs_uninstall_cleanup' );
    // Includes.
    include 'includes/init.php';
    include 'includes/admin/settings-api.php';
    include 'includes/admin/init.php';
    include 'includes/activate.php';
    include 'includes/class-bsd-split-pay-stripe-connect-woo.php';
    include 'includes/admin/menus.php';
    include 'includes/admin/options-page.php';
    include 'includes/admin/class-bsd-sca.php';
    include 'includes/admin/spp-validation-notices.php';
    include 'includes/admin/spp-374-recovery-notice.php';
    include 'includes/admin/spp-per-product-recovery.php';
    include 'includes/admin/spp-mode-mismatch-notice.php';
    include 'includes/admin/spp-incompatible-gateway-notice.php';
    include 'includes/admin/spp-universal-migration.php';
    include 'includes/admin/wizard.php';
    require_once __DIR__ . '/includes/autoloader.php';
    // 3.9.0: opt-in error reports to ionNebula. Sends nothing until an
    // administrator says yes (WordPress.org guideline 7); see the class docblock.
    \SplitPay\Core\ErrorReports::boot();
    // 3.7.5 payments-grade CLI tooling (sc-PAYMENTS-GRADE-CLI 2026-05-24):
    // `wp spp verify-integrity`, `wp spp dump-transfer-log`, `wp spp retry-failed-transfers`.
    // File self-guards on `defined('WP_CLI') && WP_CLI`, so loading it
    // unconditionally is safe — no-op outside the WP-CLI runtime.
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once __DIR__ . '/includes/Cli/SppCommands.php';
    }
    // Hooks.
    register_activation_hook( __FILE__, 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_activate_plugin' );
    $spp_network_plugins = ( function_exists( 'is_multisite' ) && is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array() );
    if ( is_array( $spp_network_plugins ) && isset( $spp_network_plugins[plugin_basename( __FILE__ )] ) ) {
        add_action(
            'wp_initialize_site',
            'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_initialize_new_multisite_blog',
            20,
            2
        );
    }
    unset($spp_network_plugins);
    add_action( 'init', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\bsd_scsp_db_update' );
    add_action( 'admin_init', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\bsd_scsp_admin_init' );
    add_action( 'admin_menu', 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\bsd_scsp_admin_menus' );
    // Consider moving the following functions to a separate class.
    /**
     * Check for the existence of WooCommerce and any other requirements.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_check_requirements' ) ) {
        function bsd_scsp_check_requirements() {
            if ( !function_exists( 'is_plugin_active' ) ) {
                require_once ABSPATH . '/wp-admin/includes/plugin.php';
            }
            $wc_active = is_plugin_active( 'woocommerce/woocommerce.php' );
            $fc_active = is_plugin_active( 'fluent-cart/fluent-cart.php' );
            // The boot requirement is a CART, not a specific Stripe gateway plugin.
            // The old gate additionally required one of two named gateway plugins,
            // and its Payment Plugins path was WRONG (PP's main file is
            // stripe-payments.php; the slug-named woo-stripe-payment.php never
            // existed) — so on every PP-ONLY site the whole plugin refused to boot:
            // no $bsd_sca (the product-panel partial then fatals → truncated admin
            // footer → WooCommerce's media "Choose file" dies as collateral) and no
            // AJAX handlers (saving the platform key → generic "request failed").
            // Root-caused on a Payment-Plugins-only production site, 2026-07. Sites also
            // running the official gateway passed via the other branch, hiding it
            // for years. And since the 3.8.0 universal trigger fires transfers on
            // ANY order carrying a platform-account Stripe charge, gateway presence
            // is setup GUIDANCE (Status tab + config notice), not a boot condition.
            if ( !$wc_active && !$fc_active ) {
                add_action( 'admin_notices', 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' );
                return false;
            }
            return true;
        }

    }
    global $bsd_sca, $bsd_stripe_account_tbl_ver;
    $bsd_stripe_account_tbl_ver = '1.0';
    /**
     * Begins execution of the plugin.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\run_BSD_Split_Pay_Stripe_Connect_Woo' ) ) {
        function run_BSD_Split_Pay_Stripe_Connect_Woo() {
            if ( bsd_scsp_check_requirements() ) {
                global $bsd_sca;
                $plugin = new Inc\BSD_SCSP_Main_Plugin();
                $plugin->run();
                $bsd_sca = new Inc\Admin\BSD_SCA();
                $bsd_sca->run();
            }
        }

    }
    run_BSD_Split_Pay_Stripe_Connect_Woo();
    // 3.7.5 (sc-7195): co-installed-plugin detector. Loaded unconditionally —
    // the detector file only defines functions and binds to admin_notices /
    // network_admin_notices, both of which only fire in admin context anyway.
    // (The previous is_admin() gate meant the functions weren't defined in
    // wp-cli contexts, which made the detector hard to test programmatically
    // and would also silently fail if something fired admin_notices outside
    // the normal admin-page lifecycle.) The notice handler itself gates on
    // current_user_can('activate_plugins'), so non-admins still see nothing.
    $_spp_coinstall = __DIR__ . '/includes/admin/co-installed-detector.php';
    if ( is_readable( $_spp_coinstall ) ) {
        require_once $_spp_coinstall;
    }
    // 3.8.x: marketplace walling-off notices — a stale-marketplace-settings cleanup
    // prompt (settings left behind after a marketplace is deactivated) and a
    // multi-marketplace coexistence warning. Loaded unconditionally; its handlers
    // only bind to admin_notices / admin_post and each gates on manage_options.
    $_spp_mp_walling = __DIR__ . '/includes/admin/spp-marketplace-walling.php';
    if ( is_readable( $_spp_mp_walling ) ) {
        require_once $_spp_mp_walling;
    }
    // 3.7.5: WCFM Multivendor compatibility shim. Detects WCFM and installs
    // a shutdown-action fallback that re-emits the SPP save action when WCFM's
    // intercepting save pipeline swallowed woocommerce_process_product_meta.
    // Registered at plugins_loaded:5 — BEFORE the integration registry binds
    // anything at :30 — so the markSaved listener is in place before any
    // save handler from SPP or anyone else runs. No-op on non-WCFM sites.
    add_action( 'plugins_loaded', function () {
        \SplitPay\Integrations\WooCommerce\WCFMCompat::register();
    }, 5 );
    // 3.8.0 (sc-7133): marketplace adapter registry — a parallel to the payment
    // IntegrationRegistry that governs UI + identity behaviour only and NEVER
    // touches the money path (a marketplace can't be mistaken for a gateway).
    // Bootstrapped at plugins_loaded:6 — right after the WCFMCompat save-shim
    // (:5), before the integration registry (:30). Adapter present()/registerHooks()
    // key on plugin version constants, which are defined before any plugins_loaded
    // callback fires, so detection is reliable at this early priority.
    add_action( 'plugins_loaded', function () {
        $marketplaces = \SplitPay\Core\MarketplaceRegistry::getInstance();
        $marketplaces->register( new \SplitPay\Integrations\Marketplace\WCFM\WCFMIntegration() );
        $marketplaces->register( new \SplitPay\Integrations\Marketplace\Dokan\DokanIntegration() );
        /**
         * Register additional marketplace adapters (Dokan, WC Vendors, …) on the
         * shared MarketplaceRegistry. Parity with spp_register_integrations.
         *
         * @since 3.8.0
         *
         * @param \SplitPay\Core\MarketplaceRegistry $marketplaces Shared registry.
         */
        do_action( 'spp_register_marketplaces', $marketplaces );
        /**
         * Filter the marketplace registry before adapter hooks are bound. Parity
         * with spp_integrations.
         *
         * @since 3.8.0
         *
         * @param \SplitPay\Core\MarketplaceRegistry $marketplaces Shared registry.
         */
        $marketplaces = apply_filters( 'spp_marketplaces', $marketplaces );
        foreach ( $marketplaces->getPresent() as $adapter ) {
            $adapter->registerHooks();
        }
    }, 6 );
    add_action( 'plugins_loaded', function () {
        // A pre-seeded opt-in (including a compatibility handoff from 3.8.3) gets
        // one atomic, add-only activation boundary before any integration hooks can
        // process an order. Existing valid boundaries are returned unchanged. A
        // transient persistence failure must not erase the literal opt-in: core
        // quarantines ownerless orders until a later request records the boundary.
        $fee_allocation_class_ready = class_exists( '\\SplitPay\\Core\\VendorFeeAllocation' );
        $fee_allocation_cutover_ready = false;
        if ( get_option( 'spp_vendor_fee_allocation_enabled', '0' ) === '1' ) {
            if ( $fee_allocation_class_ready ) {
                try {
                    $fee_allocation_cutover_ready = \SplitPay\Core\VendorFeeAllocation::recordCutover( false ) > 0;
                } catch ( \Throwable $error ) {
                    $fee_allocation_cutover_ready = false;
                }
            }
        }
        if ( get_option( 'spp_vendor_fee_allocation_enabled', '0' ) === '1' && !$fee_allocation_cutover_ready ) {
            if ( function_exists( 'add_settings_error' ) ) {
                add_settings_error(
                    'bsd_scsp_options_main',
                    'spp_vendor_fee_cutover_unverified',
                    esc_html__( 'Stripe-fee allocation is paused because Split Pay could not save and verify the new-order activation boundary. The enabled setting was preserved and Split Pay will retry automatically; affected transfers remain stopped until the boundary is verified.', 'bsd-woo-stripe-connect-split-pay' ),
                    'error'
                );
            }
        }
        // Freeze ordinary 3.8.4 eligibility when Woo creates the order. Creation
        // time alone is not durable evidence: an order created while an older core
        // is temporarily installed must remain on that older core's economics after
        // a later re-upgrade. The authenticated legacy scope is the only intentional
        // markerless exception.
        if ( $fee_allocation_class_ready && !defined( 'SPP_VENDOR_FEE_ELIGIBILITY_HOOK_REGISTERED' ) ) {
            define( 'SPP_VENDOR_FEE_ELIGIBILITY_HOOK_REGISTERED', true );
            add_action(
                'woocommerce_new_order',
                array('\\SplitPay\\Core\\VendorFeeAllocation', 'markWooOrderEligible'),
                PHP_INT_MAX,
                2
            );
        }
        $registry = \SplitPay\Core\IntegrationRegistry::getInstance();
        $registry->register( new \SplitPay\Integrations\WooCommerce\WooCommerceIntegration() );
        $registry->register( new \SplitPay\Integrations\FluentCart\FluentCartIntegration() );
        /**
         * Allow third-party plugins to register additional integrations on the
         * shared IntegrationRegistry. Fires after the bundled WooCommerce and
         * FluentCart integrations are registered but before each integration's
         * hooks are bound.
         *
         * @since 3.7.0
         *
         * @param \SplitPay\Core\IntegrationRegistry $registry Shared registry.
         */
        do_action( 'spp_register_integrations', $registry );
        /**
         * Allow third-party code to filter the registry (e.g. to swap or remove
         * an integration) before hooks are bound.
         *
         * @since 3.7.0
         *
         * @param \SplitPay\Core\IntegrationRegistry $registry Shared registry.
         */
        $registry = apply_filters( 'spp_integrations', $registry );
        \SplitPay\Core\DeferredMoneyOperationScheduler::register();
        foreach ( $registry->getActive() as $integration ) {
            $integration->registerHooks();
            if ( is_admin() ) {
                $integration->registerAdminUI();
            }
        }
        ( new \SplitPay\Frontend\VendorConnectShortcode() )->register();
        // Capability discovery and active ownership are deliberately separate. The
        // filter is always available for an exact runtime query, while the legacy
        // constant is advertised only when the literal default-off option, Premium
        // entitlement, WCFM master switch and WCFM endpoint runtime are all active.
        if ( !defined( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_FILTER_REGISTERED' ) ) {
            define( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_FILTER_REGISTERED', true );
            add_filter(
                'spp_core_wcfm_identity_bound_generic_connect_active',
                [\SplitPay\Frontend\VendorConnectShortcode::class, 'wcfmIdentityBoundGenericConnectHandoffActive'],
                PHP_INT_MAX,
                1
            );
        }
        if ( \SplitPay\Frontend\VendorConnectShortcode::wcfmIdentityBoundGenericConnectEnabled() && !defined( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_VERSION' ) ) {
            define( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_VERSION', \SplitPay\Frontend\VendorConnectShortcode::WCFM_IDENTITY_BOUND_VERSION );
        }
        // 3.8.0 (sc-7200): Vendor Automation — auto vendor product, payment
        // QR codes, transaction emails, custom order-received message.
        // Premium-gated internally; every feature is additionally behind its
        // own opt-in setting (default OFF), so with nothing enabled this
        // registers no behavior-changing hooks.
        \SplitPay\Core\VendorAutomation::register();
    }, 30 );
    /**
     * Display a message advising WooCommerce is required.
     */
    if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsd_scsp_missing_wc_notice' ) ) {
        function bsd_scsp_missing_wc_notice() {
            $class = 'notice notice-error';
            $message = __( 'The Split Pay Plugin requires either WooCommerce with a Stripe gateway plugin, or FluentCart with Stripe configured.', 'bsd-woo-stripe-connect-split-pay' );
            printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
        }

    }
}