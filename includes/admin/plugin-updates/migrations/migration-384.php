<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\spp_platform_state_lock_acquire' ) ) {
	require_once dirname( __DIR__, 2 ) . '/settings-api.php';
}

/**
 * 3.8.0 — offline, key-free repair of a stale `bsd_account_mode` tag from the
 * transfer log.
 *
 * ## Why this migration exists
 *
 * migration-377 adds the `bsd_account_mode` column (default '') but never
 * backfills it. The runtime backfills — reconcile_account_modes() /
 * reverify_account_modes_380() — re-derive the mode from a LIVE Stripe
 * `accounts->all()` listing, so they need a usable Stripe key, the SDK, and the
 * account to appear in the listing. When none of those is available (no live key
 * configured at upgrade time, connected-scoped key, transient API error), a row
 * that was mis-tagged 'test' by the buggy 3.7.5.1 per-account-retrieve reconcile
 * stays 'test', and get_stored_accounts('live') hides it → the product dropdown
 * shows "TEST-mode account, unavailable in LIVE mode" for an account that is
 * actually live.
 *
 * This migration repairs that WITHOUT any Stripe call, using the store's own
 * transfer log as ground truth: every row in bsd_scsp_transfer_log records the
 * `stripe_mode` a real, succeeded transfer fired in. For an untagged legacy row,
 * we read its MOST RECENT successful transfer and adopt that proven mode. An
 * explicit Test or Live membership is never re-tagged, because the same Stripe
 * account id can legitimately belong to both mode catalogs.
 *
 * Safety / idempotency:
 *   - Only touches rows whose tag is ''. Explicit 'test' and 'live' rows are
 *     trusted memberships and never changed. An account with no successful
 *     transfers stays '' (still selectable — '' is always included by
 *     get_stored_accounts).
 *   - Re-running is a no-op (the WHERE filter naturally re-converges) and the
 *     caller also guards it behind the bsd_split_pay_384_mode_repair_from_log
 *     sentinel.
 *   - Runs AFTER migration-377 (column guaranteed to exist) and complements the
 *     listing-based reconcile/reverify, which still refine the tag when a live
 *     key is later available.
 *
 * @since 3.8.0
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_384' ) ) {
	function db_migration_384( $table_prefix ) {
		$lock_acquired = false;
		try {
			if ( ! spp_platform_state_lock_acquire() ) {
				return false;
			}
			$lock_acquired = true;

			global $wpdb;

			$accnt_table = $table_prefix . 'bsd_strp_accnt';
			$log_table   = $table_prefix . 'bsd_scsp_transfer_log';

			// Both tables must exist; the column must be present (added by 377).
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $accnt_table ) ) !== $accnt_table
				|| $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table ) ) !== $log_table ) {
				return true;
			}

			$has_mode = $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s',
				$accnt_table,
				'bsd_account_mode'
			) );
			if ( ! $has_mode ) {
				return true;
			}

			// Only an untagged legacy row is safe to repair. An explicit Test or
			// Live membership may be one half of a legitimate dual-mode account.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				"SELECT bsd_sat_id, bsd_account_id, bsd_account_mode
				   FROM $accnt_table
				  WHERE bsd_account_mode = ''",
				ARRAY_A
			);
			if ( empty( $rows ) ) {
				return true;
			}

			foreach ( $rows as $row ) {
				$account_id = isset( $row['bsd_account_id'] ) ? trim( (string) $row['bsd_account_id'] ) : '';
				if ( $account_id === '' || strpos( $account_id, 'acct_' ) !== 0 ) {
					continue;
				}

				// A provider can expose the same acct_ id in both modes. Never let
				// one recent transfer collapse a cache that already represents both,
				// or local success history that proves both memberships.
				$known_modes = $wpdb->get_col( $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT DISTINCT bsd_account_mode FROM $accnt_table WHERE bsd_account_id = %s AND bsd_account_mode IN ('test', 'live')",
					$account_id
				) ) ?: array();
				$logged_modes = $wpdb->get_col( $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT DISTINCT stripe_mode FROM $log_table WHERE transfer_destination = %s AND transfer_id <> '' AND stripe_mode IN ('test', 'live')",
					$account_id
				) ) ?: array();
				if ( count( array_unique( $known_modes ) ) > 1 || count( array_unique( $logged_modes ) ) > 1 ) {
					continue;
				}

				// Most recent SUCCESSFUL transfer (non-empty transfer_id) for this
				// destination — its stripe_mode is the account's proven mode.
				$observed = $wpdb->get_var( $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT stripe_mode
					   FROM $log_table
					  WHERE transfer_destination = %s
					    AND transfer_id <> ''
					    AND stripe_mode IN ('test', 'live')
					  ORDER BY date_created DESC
					  LIMIT 1",
					$account_id
				) );

				if ( $observed === 'test' || $observed === 'live' ) {
					if ( (string) $row['bsd_account_mode'] !== $observed ) {
						$updated = $wpdb->update(
							$accnt_table,
							array( 'bsd_account_mode' => $observed ),
							array( 'bsd_sat_id' => (int) $row['bsd_sat_id'] )
						);
						if ( false === $updated ) {
							return false;
						}
					}
				}
			}

			return true;
		} catch ( \Exception $e ) {
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-384] failed: ' . $e->getMessage() );
			}
			return false;
		} finally {
			if ( $lock_acquired ) {
				spp_platform_state_lock_release();
			}
		}
	}
}
