<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


if ( ! class_exists( 'BSD_Split_Pay_Stripe_Connect_Woo_Plugin_Updates' ) ) :

	class BSD_Split_Pay_Stripe_Connect_Woo_Plugin_Updates {

		private $option;

		private $options = [];

		public function __construct() {
			require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

			$db_option  = get_option( 'bsd_split_pay_stripe_connect_woo_back_end' );
			$db_version = null;

			if ( $db_option ) {
				$db_option  = maybe_unserialize( $db_option );
				$db_version = isset( $db_option['db_version'] ) ? $db_option['db_version'] : null;
			}

			// Get legacy options - Added in v2.6
			$legacy_option = null;
			if ( ! $db_version || $db_version == '0.0.0' ) {
				$legacy_option = get_option( 'bsd_wc_scsp_db_version' );
			}

			if ( $legacy_option ) {
				$this->options['db_version'] = $legacy_option;
			} else {
				$this->options['db_version'] = $db_version;
			}
		}

		public function bsd_scsp_check_for_db_updates() {
			$db_version = null;

			if ( ! $this->options['db_version'] ) {
				$db_version                  = '0.0.0';
				$this->options['db_version'] = $db_version;

				update_option( 'bsd_split_pay_stripe_connect_woo_back_end', $this->options );
			} else {
				$db_version = $this->options['db_version'];
			}

			$this->db_update_controller( $db_version );
		}

		private function update_db_version( $new_version ) {
			try {
				$this->options['db_version'] = $new_version;
				update_option( 'bsd_split_pay_stripe_connect_woo_back_end', $this->options );

				return true;
			} catch ( Exception $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[BSD Split Pay for Stripe Connect] Error updating database version.' ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

				return false;
			}
		}

		/**
		 * An upgrade step could not finish, so the remaining steps wait for the next
		 * request. Counted in the opt-in error reports (3.9.0) so a release that
		 * fails to upgrade stores shows up without a customer telling us. A no-op
		 * unless the store said yes.
		 */
		private function stopped( string $step ): void {
			if ( class_exists( '\\SplitPay\\Core\\ErrorReports' ) ) {
				\SplitPay\Core\ErrorReports::record( 'error', 'upgrade_step_failed', $step );
			}
		}

		private function db_update_controller( $db_version ) {
			global $wpdb;
			$table_prefix = $wpdb->prefix;

			/*
			 * 3.7.4 hardening: every migration include uses an absolute
			 * path anchored on __DIR__. Previously the controller used
			 * `include 'migrations/migration-XXX.php'` which only resolves
			 * when the working directory happens to be the same directory
			 * as this controller file. Under wp-cron / CLI / some hosting
			 * stacks (Cloudways' Breeze cron prefetcher being one) PHP's
			 * cwd is different and every include silently emits a Warning
			 * and a Fatal on the subsequent call to the missing function.
			 * Switching to __DIR__ makes the controller robust regardless
			 * of caller context. Also affects pre-existing 100/200/373
			 * migrations — those have always had the same latent bug,
			 * just never surfaced because the controller is normally
			 * triggered from an `init` hook with cwd = ABSPATH where
			 * include_path resolution happened to work via PHP's path
			 * fallback.
			 */
			$migrations_dir = __DIR__ . '/migrations/';

			/*
			 * 3.7.4 hardening: include_once (not include) for every migration.
			 * Two production scenarios would have fataled on the prior
			 * `include` form:
			 *   1. A WordPress request that hits this controller twice in the
			 *      same PHP process — e.g. a custom hook that re-triggers
			 *      bsd_scsp_check_for_db_updates after `init`, or a unit-test
			 *      harness exercising upgrade paths. PHP fatals with
			 *      "Cannot redeclare BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\db_migration_XXX".
			 *   2. opcache misses on shared-host stacks that briefly serve
			 *      two requests in the same worker process during a deploy.
			 * include_once + the per-migration function_exists guards added
			 * in 3.7.4 (and backported here for 100/200/373) make duplicate
			 * inclusion a true no-op.
			 */
			if ( version_compare( $db_version, '1.0.0', '<' ) ) {
				include_once $migrations_dir . 'migration-100.php';

				if ( true === db_migration_100( $table_prefix ) ) {
					$this->update_db_version( '1.0.0' );
				} else {
					$this->stopped( 'migration_100' );
					return;
				}
			}

			if ( version_compare( $db_version, '2.0.0', '<' ) ) {
				include_once $migrations_dir . 'migration-200.php';

				if ( true === db_migration_200( $table_prefix ) ) {
					$this->update_db_version( '2.0.0' );
				} else {
					$this->stopped( 'migration_200' );
					return;
				}
			}

			// 3.7.3 (sc-7168 / Michael Burgess): backfill stripe_mode + date_created
			// for transfer-log rows written by the 3.7.0–3.7.2 namespaced engine,
			// which omitted those columns and so were invisible to the Transfers tab.
			if ( version_compare( $db_version, '3.7.3', '<' ) ) {
				include_once $migrations_dir . 'migration-373.php';

				if ( true === db_migration_373( $table_prefix ) ) {
					$this->update_db_version( '3.7.3' );
				} else {
					$this->stopped( 'migration_373' );
					return;
				}
			}

			// 3.7.4 (sc-7216): reconstruct product → vendor Split Pay meta
			// silently erased by the legacy bsd_product_data_fields_save()
			// handler in 3.7.3 and earlier. The 3.7.4 release also adds the
			// bsd_spp_product_tab_rendered form-presence marker that prevents
			// future erasure; this migration is the one-time backfill for
			// data already lost. See migration-374.php for full design notes.
			if ( version_compare( $db_version, '3.7.4', '<' ) ) {
				include_once $migrations_dir . 'migration-374.php';

				if ( true === db_migration_374( $table_prefix ) ) {
					$this->update_db_version( '3.7.4' );
				} else {
					$this->stopped( 'migration_374' );
					return;
				}
			}

			// SC-7438: repair and independently verify the connected-ID schema
			// once for every 3.8.2 upgrade, even when an older release wrote the
			// current-looking 1.1 sentinel before its DDL was actually complete.
			// The existing backend db_version field makes this retryable without
			// adding a new option or running metadata/DDL queries on routine
			// requests after the first successful 3.8.2 pass.
			if ( version_compare( $db_version, '3.8.2', '<' ) ) {
				$result = \SplitPay\Core\ConnectedIdSchemaReconciler::reconcile();
				if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
					$this->stopped( 'connected_id_schema_382' );
					return;
				}

				$this->update_db_version( '3.8.2' );
				$stored = get_option( 'bsd_split_pay_stripe_connect_woo_back_end', array() );
				$stored = maybe_unserialize( $stored );
				if ( ! is_array( $stored ) || '3.8.2' !== ( $stored['db_version'] ?? '' ) ) {
					$this->stopped( 'connected_id_schema_382' );
					return;
				}
			}

			// 3.7.4 hotfix (Vanessa / profplaza.nl): align transfer-log stripe_mode
			// with Payment Plugins + unified resolveStripeMode() (see migration-375.php).
			if ( ! get_option( 'bsd_split_pay_375_reconciled_stripe_mode', false ) ) {
				include_once $migrations_dir . 'migration-375.php';

				if ( true !== db_migration_375( $table_prefix ) ) {
					$this->stopped( 'migration_375' );
					return;
				}
			}

			// 3.7.5 — add missing indexes to bsd_scsp_transfer_log so the
			// Transfers tab is usable on sites with > 1000 transfers.
			// Pre-fix measured 5.2s TTFB at 1000 rows (full table scan); post-fix
			// is sub-200ms because every WHERE filter now hits an index.
			// See migration-376.php for the full rationale.
			if ( ! get_option( 'bsd_split_pay_376_transfer_log_indexes', false ) ) {
				include_once $migrations_dir . 'migration-376.php';

				if ( true === db_migration_376( $table_prefix ) ) {
					update_option( 'bsd_split_pay_376_transfer_log_indexes', true );
				} else {
					$this->stopped( 'migration_376' );
					return;
				}
			}

			// 3.7.5 — add bsd_account_mode to the connected-accounts cache so
			// each synced/onboarded account records which Stripe mode (test vs
			// live) it was connected in. Foundation for the mode-mismatch fix
			// (dropdown filtering + pre-emptive transfer guard) that stops a
			// live key being used against a test-mode destination, and vice
			// versa. See migration-377.php for the full rationale.
			if ( ! get_option( 'bsd_split_pay_377_added_account_mode', false ) ) {
				include_once $migrations_dir . 'migration-377.php';

				if ( true === db_migration_377( $table_prefix ) ) {
					update_option( 'bsd_split_pay_377_added_account_mode', true );
					// The column now exists; if ConnectedAccounts already probed
					// (and cached) its absence earlier in THIS request, forget that
					// verdict so getAccountMode()/setAccountMode() re-probe and see
					// the new column instead of no-oping for the rest of the request.
					if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
						\SplitPay\Core\ConnectedAccounts::flushModeColumnCache();
					}
					if ( class_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\BSD_SCA' ) ) {
						\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\BSD_SCA::flush_mode_column_cache();
					}
				} else {
					$this->stopped( 'migration_377' );
					return;
				}
			}

			// 3.8.0 — Universal Stripe Gateway: promote the legacy
			// stripe_*_api_secret_key into the canonical
			// spp_wc_stripe_*_secret_key option (copy, never move) so the
			// single-platform-key resolver + generic gateway adapter have a
			// canonical key on legacy installs. Provider identity is verified only
			// by an explicit Check/Finish action. See migration-380.php.
			if ( ! get_option( 'bsd_split_pay_380_keys_promoted', false ) ) {
				include_once $migrations_dir . 'migration-380.php';

				if ( true === db_migration_380( $table_prefix ) ) {
					update_option( 'bsd_split_pay_380_keys_promoted', true );
				} else {
					$this->stopped( 'migration_380' );
					return;
				}
			}

			// 3.8.0 — add product_id to the transfer-log table so the refund-
			// reversal path can match a line-item refund to the exact product's
			// transfer rows and reverse ONLY those (BUG-1), instead of spreading
			// every refund across all of an order's transfers by the gross ratio.
			// Global / global-shipping rows and legacy pre-3.8.0 rows keep
			// product_id = 0 and degrade to the gross-ratio reversal (correct for
			// them). See migration-382.php.
			if ( ! get_option( 'bsd_split_pay_382_added_product_id', false ) ) {
				include_once $migrations_dir . 'migration-382.php';

				if ( true === db_migration_382( $table_prefix ) ) {
					update_option( 'bsd_split_pay_382_added_product_id', true );
				} else {
					$this->stopped( 'migration_382' );
					return;
				}
			}

			// 3.8.0 — create the per-vendor outstanding-debt ledger tables
			// (bsd_scsp_vendor_debt + _events) and add recovered_amount to the
			// transfer log, so a refund whose reversal fails for balance_insufficient
			// can be reclaimed from the vendor's future transfers. The versioned
			// sentinel forces a one-time repair of legacy prematurely-true values.
			// See migration-383.php.
			if (
				version_compare( $db_version, '3.8.2', '<' )
				|| '1.1' !== get_option( 'bsd_split_pay_383_vendor_debt_ledger', false )
			) {
				include_once $migrations_dir . 'migration-383.php';

				if ( true === db_migration_383( $table_prefix ) ) {
					update_option( 'bsd_split_pay_383_vendor_debt_ledger', '1.1' );
				} else {
					delete_option( 'bsd_split_pay_383_vendor_debt_ledger' );
					$this->stopped( 'migration_383' );
					return;
				}
			}

			// 3.8.0 — offline, key-free repair of a legacy untagged
			// bsd_account_mode value from the transfer log. Only rows still tagged
			// '' adopt the mode of their most recent successful transfer; explicit
			// Test/Live memberships are preserved because one acct_ id can
			// legitimately appear in both catalogs. Runs after migration-377 and
			// complements the listing-based reconcile/reverify. See migration-384.php.
			if ( ! get_option( 'bsd_split_pay_384_mode_repair_from_log', false ) ) {
				include_once $migrations_dir . 'migration-384.php';

				if ( true === db_migration_384( $table_prefix ) ) {
					update_option( 'bsd_split_pay_384_mode_repair_from_log', true );
					// Mode tags changed in-place; clear any cached column/mode probes
					// so the same request re-reads the corrected tags.
					if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
						\SplitPay\Core\ConnectedAccounts::flushModeColumnCache();
					}
					if ( class_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\BSD_SCA' ) ) {
						\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\BSD_SCA::flush_mode_column_cache();
					}
				} else {
					$this->stopped( 'migration_384' );
					return;
				}
			}

			// 3.8.1 (T-REFUND2) — add ordered_product_id to the transfer-log table so
			// refund reversal can match a line-item refund to the id the customer
			// ORDERED, not the RESOLVED id the split config was read from. These
			// diverge for WPML translations, parent-inherited variable-product splits,
			// and WCML variations — where matching on product_id alone reversed nothing
			// for the vendor. Rows/installs without the ordered id (global / shipping /
			// PEWC / legacy / pre-migration) keep 0 and degrade to product_id /
			// gross-ratio reversal (correct for them). See migration-385.php.
			if ( ! get_option( 'bsd_split_pay_385_added_ordered_product_id', false ) ) {
				include_once $migrations_dir . 'migration-385.php';

				if ( true === db_migration_385( $table_prefix ) ) {
					update_option( 'bsd_split_pay_385_added_ordered_product_id', true );
				} else {
					$this->stopped( 'migration_385' );
					return;
				}
			}

			// 3.8.4 (SC-7471) — a successful sequential global-subtotal row must
			// carry its signed per-order-line principal contribution map in the
			// transfer log. Refunds fail closed without this association, so the
			// schema migration is retryable and must finish before such a transfer.
			if ( ! get_option( 'bsd_split_pay_387_sequential_contributions', false ) ) {
				include_once $migrations_dir . 'migration-387.php';

				if ( true === db_migration_387( $table_prefix ) ) {
					update_option( 'bsd_split_pay_387_sequential_contributions', true );
				} else {
					$this->stopped( 'migration_387' );
					return;
				}
			}

			// 3.8.3 (F1) — backfill the per-mode verified platform identity that
			// 3.8.2's tab gate (is_stripe_enabled_and_configured →
			// ReadinessEvaluator::local()['platform']['identity_verified']) requires
			// but that 3.8.0/3.8.1 never wrote: for every mode with a saved platform
			// key and no key-bound identity, run the read-only PlatformDetector
			// probe and persist it. Runs only in admin/WP-CLI requests; a mode that
			// cannot be verified is left untouched and attempts are capped at three
			// (the option holds the attempt count until it becomes 'done'). See
			// migration-386.php.
			if ( 'done' !== get_option( 'bsd_split_pay_386_platform_identity_backfill', '' ) ) {
				include_once $migrations_dir . 'migration-386.php';

				if ( true === db_migration_386( $table_prefix ) ) {
					update_option( 'bsd_split_pay_386_platform_identity_backfill', 'done' );
				} else {
					$this->stopped( 'migration_386' );
					return;
				}
			}

			// Insert next migration
		}

	}

endif; // class_exists check
