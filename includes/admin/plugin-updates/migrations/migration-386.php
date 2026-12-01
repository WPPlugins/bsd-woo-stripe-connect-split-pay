<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_acquire' ) ) {
	require_once dirname( __DIR__, 2 ) . '/settings-api.php';
}

/**
 * 3.8.3 — backfill the per-mode verified platform identity on upgrade (F1).
 *
 * ## Why this migration exists
 *
 * 3.8.2 changed BSD_SCA::is_stripe_enabled_and_configured() — the gate that
 * renders the Global Transfer Settings / Main / Transfers tabs as `.grayed-tab`
 * (pointer-events: none) — to require
 * {@see \SplitPay\Core\ReadinessEvaluator::local()}['platform']['identity_verified'],
 * i.e. an identity in `spp_platform_identities_by_mode` bound to the exact key
 * source + fingerprint that resolves for the mode. That option is new in 3.8.2.
 * 3.8.0/3.8.1 only ever stored the platform keys (and, after an explicit
 * opt-in, the scalar `spp_platform_account_id` / `spp_platform_confirmed_mode`),
 * so every upgraded site with a working key rendered a non-interactive settings
 * tab until the merchant re-pasted the key, re-ran the wizard, or opted into the
 * universal key (release smoke 3.8.2, finding F1; same class as sc-7242).
 *
 * ## What it does (idempotent; sentinel-gated by the controller)
 *
 * For each Stripe mode that has a saved platform key but no identity bound to
 * that key, run the SAME read-only {@see \SplitPay\Core\PlatformDetector::detect()}
 * that "Run readiness check" performs (GET /v1/account + GET /v1/accounts?limit=1
 * with the saved key — no writes to Stripe) and persist the verified result via
 * {@see \SplitPay\Core\ReadinessEvaluator::storePlatformIdentity()} — exactly
 * the function the key-save, wizard, and universal opt-in paths use. The mode
 * the admin currently sees is processed LAST so the legacy confirmed-mode
 * projection ends on that mode (no visible mode flip after upgrade).
 *
 * ## Fail-soft contract
 *
 *  - Never fatal, never blocks money: the detector guards every provider call
 *    and this function only ever returns a strict bool.
 *  - No saved key in either mode → nothing to backfill → true.
 *  - Provider calls happen only during an admin page request or under WP-CLI.
 *    Front-end, AJAX, cron, and REST requests return false WITHOUT writing so
 *    the controller simply retries on the next admin request — ordinary page
 *    rendering never waits on Stripe (the migration-380 design rule).
 *  - A mode whose key cannot be verified (rotated/invalid key, OAuth-scoped
 *    WC-Stripe key, network error) is left exactly as it was: the tab stays
 *    gated as today and every existing repair path (re-save key, readiness
 *    check, wizard, universal opt-in) still works. Attempts are bounded: after
 *    three admin-request attempts the controller sets the sentinel anyway, so a
 *    site with a dead key never probes Stripe on every admin load.
 *
 * @since 3.8.3
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_386' ) ) {
	/**
	 * @param string $table_prefix Unused; kept for the controller's uniform signature.
	 * @return bool True when the controller may set the completion sentinel.
	 */
	function db_migration_386( $table_prefix ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- uniform migration signature.
		$max_attempts = 3;

		// Only an admin page request or WP-CLI may spend a provider round-trip
		// inside `init`. Anything else retries later without touching the DB.
		$is_cli   = defined( 'WP_CLI' ) && WP_CLI;
		$is_ajax  = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();
		$is_cron  = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		$is_admin = function_exists( 'is_admin' ) && is_admin() && ! $is_ajax && ! $is_cron;
		if ( ! $is_cli && ! $is_admin ) {
			return false;
		}

		if (
			! class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' )
			|| ! class_exists( '\\SplitPay\\Core\\PlatformDetector' )
			|| ! method_exists( '\\SplitPay\\Core\\ReadinessEvaluator', 'backfillPlatformIdentity' )
		) {
			return false;
		}

		$lock_acquired = false;
		$pending       = false;
		try {
			if ( ! spp_platform_state_lock_acquire() ) {
				return false;
			}
			$lock_acquired = true;

			// The admin's current mode last, so the legacy `spp_platform_confirmed_mode`
			// projection written by storePlatformIdentity() ends on that mode.
			$display_mode = function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' )
				? spp_universal_display_mode()
				: 'test';
			$display_mode = ( 'live' === $display_mode ) ? 'live' : 'test';
			$modes        = ( 'live' === $display_mode ) ? array( 'test', 'live' ) : array( 'live', 'test' );

			foreach ( $modes as $mode ) {
				$result = \SplitPay\Core\ReadinessEvaluator::backfillPlatformIdentity( $mode );
				if ( ! in_array( $result, array( 'no_key', 'verified', 'stored' ), true ) ) {
					$pending = true;
				}
			}
		} catch ( \Throwable $e ) {
			$pending = true;
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-386] platform identity backfill failed.' );
			}
		} finally {
			if ( $lock_acquired ) {
				spp_platform_state_lock_release();
			}
		}

		if ( ! $pending ) {
			return true;
		}

		// Bounded retry: count this attempt in the sentinel option itself (the
		// controller overwrites it with 'done' once this returns true).
		$attempts = get_option( 'bsd_split_pay_386_platform_identity_backfill', 0 );
		$attempts = is_numeric( $attempts ) ? (int) $attempts + 1 : 1;
		update_option( 'bsd_split_pay_386_platform_identity_backfill', $attempts );

		return $attempts >= $max_attempts;
	}
}
