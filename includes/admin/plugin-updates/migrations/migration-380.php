<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_acquire' ) ) {
	require_once dirname( __DIR__, 2 ) . '/settings-api.php';
}

/**
 * 3.8.0 — Universal Stripe Gateway: promote the legacy secret key into the
 * canonical single-platform-key option.
 *
 * ## Why this migration exists
 *
 * 3.8.0 introduces ONE canonical platform secret key per mode —
 * `spp_wc_stripe_{test,live}_secret_key` — consumed by the new
 * {@see \SplitPay\Core\PlatformDetector::platformKey()} and the generic gateway
 * adapter. Many legacy installs only ever populated the older
 * `stripe_{test_,}api_secret_key` options. Without this promotion,
 * a generic-adapter install would resolve an empty canonical key and the
 * fallback chain — while still correct — would do extra work on every transfer.
 *
 * What it does (idempotent, sentinel-gated by the controller):
 *   1. For each mode, if the CANONICAL key is empty but the LEGACY key exists,
 *      COPY legacy → canonical. We **copy, never move**: the legacy option is
 *      still read as a fallback by both the new resolver and the old per-gateway
 *      key chain, and deleting it could break a live site mid-request.
 *
 * Platform identity is intentionally not probed here. Database migrations run
 * during `init`, where a provider request would make ordinary page rendering
 * depend on Stripe. The explicit Check/Finish actions own read-only verification.
 *
 * @since 3.8.0
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_380' ) ) {
	function db_migration_380( $table_prefix ) {
		$lock_acquired = false;
		try {
			if ( ! spp_platform_state_lock_acquire() ) {
				return false;
			}
			$lock_acquired = true;

			// 1. Copy (never move) legacy → canonical, per mode, only when the
			//    canonical slot is empty so we never clobber an explicit SPP key.
			$key_map = array(
				array( 'canonical' => 'spp_wc_stripe_test_secret_key', 'legacy' => 'stripe_test_api_secret_key' ),
				array( 'canonical' => 'spp_wc_stripe_live_secret_key', 'legacy' => 'stripe_api_secret_key' ),
			);
			foreach ( $key_map as $pair ) {
				$canonical_snapshot = spp_fresh_option_snapshot( $pair['canonical'] );
				$legacy_snapshot    = spp_fresh_option_snapshot( $pair['legacy'] );
				$canonical          = $canonical_snapshot[1] ? $canonical_snapshot[0] : null;
				$legacy             = $legacy_snapshot[1] ? $legacy_snapshot[0] : null;
				if (
					( ! $canonical_snapshot[1] || '' === $canonical )
					&& is_string( $legacy )
					&& '' !== $legacy
				) {
					update_option( $pair['canonical'], $legacy );
					$stored = spp_fresh_option_snapshot( $pair['canonical'] );
					if (
						! $stored[1]
						|| ! is_string( $stored[0] )
						|| ! hash_equals( $legacy, $stored[0] )
					) {
						return false;
					}
				}
			}

			return true;
		} catch ( \Throwable $e ) {
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-380] failed.' );
			}
			return false;
		} finally {
			if ( $lock_acquired ) {
				spp_platform_state_lock_release();
			}
		}
	}
}
