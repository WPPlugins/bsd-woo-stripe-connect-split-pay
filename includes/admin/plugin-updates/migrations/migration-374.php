<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * 3.7.4 — reconstruct product Split Pay meta that was silently erased by the
 * legacy save handler in 3.7.3 and earlier.
 *
 * ## Why this migration exists
 *
 * Pre-3.7.4, BSD_SCSP_Main_Plugin::bsd_product_data_fields_save() unconditionally
 * overwrote / deleted the SPP product meta keys whenever the corresponding
 * $_POST entries were absent. That fired on every WooCommerce product save —
 * including:
 *
 *   - variable products' parent save (the simple-product partial's fields
 *     aren't on the form)
 *   - max_input_vars truncation on large products (PHP silently drops fields
 *     past the configured cap, default 1000)
 *   - JS render failure mid-tab (account dropdown never populated)
 *   - WC REST API / wp_update_post / programmatic third-party saves
 *
 * The result: customers who configured a vendor on a product, then saved that
 * product through any of the above paths, lost the vendor selection AND the
 * percentage / amount / shipping settings. Pre-3.7.3 the inner "if percent >0
 * and amount >0" gate hid this — most lost data looked like "the field just
 * doesn't save." 3.7.3 (sc-7201) removed the inner gate, which made
 * persistence work for the happy path AND made the underlying erasure more
 * visible. A second customer report on 2026-05-21 surfaced this is a
 * long-standing class of bug, not a 3.7.3 regression. See sc-7216.
 *
 * The 3.7.4 prevention is the bsd_spp_product_tab_rendered form-presence
 * marker (see includes/admin/partials/bsd-simple-product-table.php and both
 * save handlers). This migration is the BACKFILL: it scans the transfer log
 * for actual transfers that ran in the past, infers which product → vendor
 * mapping was active at that time, and re-applies it to products whose
 * current SPP meta is empty.
 *
 * ## What it does NOT do
 *
 *   - It does NOT overwrite any product whose current
 *     _bsd_spscwt_product_connected_account meta is non-empty. If the
 *     merchant manually re-set it after the erasure, we leave them alone.
 *   - It does NOT touch global / shipping-only / non-product transfer rows.
 *   - It does NOT guess from legacy/default, global, product-extra,
 *     multi-line, or multi-transfer rows. Ambiguous orders go on the
 *     unrecoverable list surfaced in the admin notice.
 *   - It does NOT remove the recovered marker (`_bsd_spscwt_recovered_in_374`)
 *     so a forensic audit is always possible.
 *
 * ## Recovery source
 *
 *   A single WooCommerce line plus one positive transfer row whose explicit
 *   rich type is 8/9 (product) or 10/11 (variation). Anything less specific
 *   is unsafe to turn into future routing and is ignored or recorded as
 *   unrecoverable.
 *
 * When multiple historical mappings exist for the same product (vendor
 * changed mid-life), the MOST RECENT charge_date wins. That matches the
 * pre-erasure state immediately before the destructive save.
 *
 * ## Audit trail per recovered product
 *
 *   _bsd_spscwt_pre_374_state         – snapshot of every SPP meta key
 *                                       BEFORE recovery overwrites
 *   _bsd_spscwt_recovered_in_374      – source-order date + values applied
 *
 * Both are kept indefinitely so the merchant can verify / roll back.
 *
 * ## Stats option
 *
 *   bsd_split_pay_374_recovery_stats  – orders_scanned, products_recovered,
 *                                       products_already_had_data,
 *                                       unrecoverable_orders, recovered_products
 *
 * Surfaced once via dismissible admin_notice (see
 * includes/admin/spp-374-recovery-notice.php).
 *
 * @since 3.7.4
 */

if ( ! function_exists( __NAMESPACE__ . '\\db_migration_374' ) ) {
	function db_migration_374( $table_prefix ) {
		try {
			global $wpdb;

			$log_table = $table_prefix . 'bsd_scsp_transfer_log';

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table ) ) !== $log_table ) {
				// No transfer log = no recovery data possible. Nothing to do;
				// safely mark the migration as completed so we don't re-run.
				update_option( 'bsd_split_pay_374_recovery_stats', [
					'ran_at'                 => current_time( 'mysql', true ),
					'transfer_log_present'   => false,
					'orders_scanned'         => 0,
					'products_recovered'     => 0,
					'recovered_products'     => [],
					'unrecoverable_orders'   => [],
				] );

				return true;
			}

			// Defer until WC is loaded — we need wc_get_order() for HPOS-safe
			// line-item access. The db-update controller is called on `init`,
			// which fires after WC has bootstrapped on most stacks; if it
			// hasn't, return false so the controller retries on a later request.
			if ( ! function_exists( 'wc_get_order' ) ) {
				return false;
			}
			if ( ! function_exists( __NAMESPACE__ . '\\spp_product_settings_recover_recipient' ) ) {
				return false;
			}

			$stats = [
				'ran_at'                    => current_time( 'mysql', true ),
				'transfer_log_present'      => true,
				'orders_scanned'            => 0,
				'products_already_had_data' => 0,
				'products_recovered'        => 0,
				'recovered_products'        => [],
				'unrecoverable_orders'      => [],
			];

			/*
			 * Collect the candidate orders. We only consider rows whose
			 * transfer_destination is populated. We sort newest-first so the
			 * "most recent charge_date wins" tiebreak is the natural ORDER BY.
			 * The 5000-row cap is a safety belt for very large logs — the
			 * vast majority of customer installs are well under this. If a
			 * customer needs a full historical sweep, the admin tool lets
			 * Brandon re-run via WP-CLI in chunks.
			 *
			 * transfer_type integer codes (per includes/Core/TransferEngine.php):
			 *   0  = legacy/default unknown (not recoverable)
			 *   1  = global percentage (not recoverable)
			 *   8  = product percentage
			 *   9  = product fixed amount
			 *   10 = variable-product percentage
			 *   11 = variable-product fixed amount
			 *   12 = PEWC product-extras transfer (not product routing)
			 *
			 * Only 8-11 identify the level and value semantics strongly enough to
			 * reconstruct future product routing. The entered value must also be
			 * positive; a transfer amount alone cannot disambiguate a legacy row.
			 */
			// $log_table is a constant table name ($table_prefix . 'bsd_scsp_transfer_log'); this fixed SELECT has no bindable user input.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
			$order_ids = $wpdb->get_col(
				"SELECT DISTINCT wc_order_id
				 FROM {$log_table}
				 WHERE wc_order_id IS NOT NULL
				   AND wc_order_id > 0
				   AND integration_source = 'woocommerce'
				   AND transfer_destination IS NOT NULL
				   AND transfer_destination != ''
				 ORDER BY id DESC
				 LIMIT 5000"
			);

			if ( empty( $order_ids ) ) {
				update_option( 'bsd_split_pay_374_recovery_stats', $stats );
				update_option( 'bsd_split_pay_374_recovery_notice', '1' );

				return true;
			}

			// Build product_id => most-recent recovery candidate map.
			$by_product = [];

			foreach ( $order_ids as $order_id ) {
				$order_id = (int) $order_id;
				$stats['orders_scanned']++;

				// $log_table is a constant table name ($table_prefix . 'bsd_scsp_transfer_log'); $order_id is bound via the %d placeholder in prepare().
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier; user value bound via %d placeholder.
				$transfers = $wpdb->get_results( $wpdb->prepare(
					"SELECT wc_order_id, transfer_destination, transfer_entered_value,
					        transfer_type, charge_date, transfer_amount
					 FROM {$log_table}
					 WHERE wc_order_id = %d
					   AND integration_source = 'woocommerce'
					   AND transfer_destination IS NOT NULL
					   AND transfer_destination != ''
					   AND transfer_type IN (8, 9, 10, 11)
					 ORDER BY id ASC",
					$order_id
				) );

				$transfers = array_values( array_filter(
					(array) $transfers,
					__NAMESPACE__ . '\\_spp_374_is_recoverable_transfer'
				) );

				if ( empty( $transfers ) ) {
					continue;
				}

				$order = wc_get_order( $order_id );
				if ( ! $order ) {
					// Order was deleted but the log row survived — nothing
					// we can map to a product. Skip silently.
					continue;
				}

				$items = [];
				foreach ( $order->get_items() as $item ) {
					if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
						continue;
					}
					$items[] = $item;
				}

				if ( empty( $items ) ) {
					continue;
				}

				$destinations = array_unique( array_map(
					static function ( $t ) { return $t->transfer_destination; },
					$transfers
				) );
				$transfer = $transfers[0];
				$type     = (int) $transfer->transfer_type;
				$item     = $items[0];
				$pid      = in_array( $type, [ 10, 11 ], true )
					? ( method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0 )
					: (int) $item->get_product_id();

				if ( count( $items ) !== 1 || count( $transfers ) !== 1 || $pid <= 0 ) {
					// More than one line/transfer, or a variation row without its
					// variation id, is ambiguous. Never turn it into future routing.
					if ( count( $stats['unrecoverable_orders'] ) < 50 ) {
						$stats['unrecoverable_orders'][] = [
							'order_id'     => $order_id,
							'product_ids'  => array_values( array_unique( array_map(
								static function ( $order_item ) { return (int) $order_item->get_product_id(); },
								$items
							) ) ),
							'destinations' => array_values( $destinations ),
						];
					}
					continue;
				}

				_spp_374_consider_candidate( $by_product, $pid, $transfer );
			}

			// Apply recovered candidates to products whose current SPP meta
			// is empty (we never overwrite a non-empty existing setting).
			foreach ( $by_product as $pid => $candidate ) {
				$current = get_post_meta( $pid, '_bsd_spscwt_product_connected_account', true );
				$has_value = ! is_array( $current ) && '' !== trim( (string) $current );

				if ( is_array( $current ) ) {
					foreach ( $current as $v ) {
						if ( '' !== trim( (string) $v ) ) { $has_value = true; break; }
					}
				}
				if ( $has_value ) {
					$stats['products_already_had_data']++;
					continue;
				}

				// Only explicit product codes reach this writer: 8/10 are
				// percentages and 9/11 are fixed amounts.
				$tt     = (int) $candidate['transfer_type'];
				$is_pct = in_array( $tt, [ 8, 10 ], true );
				$pt     = $is_pct ? 'percentage' : 'amount';
				$value  = (string) $candidate['transfer_entered_value'];

				$recovery = spp_product_settings_recover_recipient(
					$pid,
					$candidate['transfer_destination'],
					$pt,
					$value,
					true
				);
				if ( 'conflict' === ( $recovery['status'] ?? '' ) ) {
					$stats['products_already_had_data']++;
					continue;
				}
				if ( 'written' !== ( $recovery['status'] ?? '' ) || ! is_array( $recovery['before'] ?? null ) ) {
					throw new \RuntimeException( 'Could not atomically verify recovered product settings.' );
				}
				$before = $recovery['before']['values'];

				// Pre-recovery snapshot for forensic audit.
				update_post_meta( $pid, '_bsd_spscwt_pre_374_state', [
					'snapshot_at' => current_time( 'mysql', true ),
					'connected'   => $before['accounts'],
					'type'        => $before['transfer_types'],
					'pct'         => $before['transfer_percentages'],
					'amt'         => $before['transfer_amounts'],
					'ship_type'   => $before['shipping_types'],
					'ship_pct'    => $before['shipping_percentages'],
					'ship_amt'    => $before['shipping_amount_modern'],
				] );

				update_post_meta( $pid, '_bsd_spscwt_recovered_in_374', [
					'recovered_at'      => current_time( 'mysql', true ),
					'source_order_id'   => (int) $candidate['source_order_id'],
					'source_charge_date' => $candidate['charge_date'],
					'vendor_acct'       => $candidate['transfer_destination'],
					'entered_value'     => $value,
					'transfer_type_int' => $tt,
					'transfer_type_str' => $pt,
				] );

				$stats['products_recovered']++;

				if ( count( $stats['recovered_products'] ) < 200 ) {
					$stats['recovered_products'][] = $pid;
				}
			}

			update_option( 'bsd_split_pay_374_recovery_stats', $stats );
			update_option( 'bsd_split_pay_374_recovery_notice', '1' );

			return true;
		} catch ( \Exception $e ) {
			error_log( '[BSD Split Pay 3.7.4 recovery migration] ' . $e->getMessage() );

			return false;
		}
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\_spp_374_is_recoverable_transfer' ) ) {
	/**
	 * Whether a transfer row is specific enough to become future product routing.
	 *
	 * @param object|array $transfer Transfer log row.
	 * @return bool
	 */
	function _spp_374_is_recoverable_transfer( $transfer ): bool {
		$t           = is_object( $transfer ) ? (array) $transfer : (array) $transfer;
		$type        = (int) ( $t['transfer_type'] ?? 0 );
		$value       = $t['transfer_entered_value'] ?? null;
		$destination = trim( (string) ( $t['transfer_destination'] ?? '' ) );

		return in_array( $type, [ 8, 9, 10, 11 ], true )
			&& is_numeric( $value )
			&& (float) $value > 0
			&& strpos( $destination, 'acct_' ) === 0;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\_spp_374_consider_candidate' ) ) {
	/**
	 * Tracks the best (most recent) recovery candidate per product across
	 * the orders the migration scans. The newest charge_date wins, so the
	 * recovered value matches the vendor configuration that was active
	 * immediately before the erasure.
	 *
	 * @param array              $by_product Reference to the product => candidate map.
	 * @param int                $pid        Product ID.
	 * @param object|array       $transfer   Transfer log row (object or assoc array).
	 *
	 * @return void
	 */
	function _spp_374_consider_candidate( array &$by_product, int $pid, $transfer ): void {
		$t = is_object( $transfer ) ? (array) $transfer : (array) $transfer;
		if ( $pid <= 0 || ! _spp_374_is_recoverable_transfer( $t ) ) {
			return;
		}

		$candidate = [
			'transfer_destination'   => $t['transfer_destination'] ?? '',
			'transfer_entered_value' => $t['transfer_entered_value'] ?? '',
			'transfer_type'          => $t['transfer_type'] ?? 0,
			'charge_date'            => $t['charge_date'] ?? '0000-00-00 00:00:00',
			'source_order_id'        => $t['wc_order_id'] ?? 0,
		];

		if ( ! isset( $by_product[ $pid ] ) ) {
			$by_product[ $pid ] = $candidate;

			return;
		}

		$existing_ts = strtotime( (string) $by_product[ $pid ]['charge_date'] );
		$new_ts      = strtotime( (string) $candidate['charge_date'] );

		if ( $new_ts !== false && $new_ts > $existing_ts ) {
			$by_product[ $pid ] = $candidate;
		}
	}
}
