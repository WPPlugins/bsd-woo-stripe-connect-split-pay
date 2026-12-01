<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * 3.8.0 — add `product_id` to the transfer-log table (bsd_scsp_transfer_log).
 *
 * ## Why this migration exists
 *
 * The refund-reversal path (WooCommerceIntegration::handleRefund and
 * TransferEngine::processRefund) historically reversed EVERY transfer logged
 * for an order by a single gross ratio (refund_total / order_total). On a
 * multi-vendor order a LINE-ITEM refund of one vendor's product therefore
 * clawed back money from EVERY vendor proportionally instead of only the
 * refunded vendor (BUG-1). Fixing that needs the log to know WHICH product
 * each product-level transfer row belongs to, so a line refund can be matched
 * to its exact rows.
 *
 * The log table shipped with no product column:
 *
 *   id | wc_order_id | … | transfer_id | transfer_destination | …
 *
 * This migration adds `product_id BIGINT UNSIGNED NOT NULL DEFAULT 0`.
 *
 *   0  = no single product (global / global-shipping rows) OR a legacy row
 *        written before this column existed. Both correctly DEGRADE to the
 *        original gross-ratio reversal — no behaviour change for them.
 *   >0 = the product (or variation) id this transfer was computed for, so a
 *        line-item refund reverses ONLY this product's transfer(s).
 *
 * We do a raw guarded ALTER TABLE here (mirrors migration-376 / migration-377)
 * rather than dbDelta, whose after-the-fact column handling on existing tables
 * is unreliable. The information_schema guard makes re-runs a no-op; the
 * controller sentinel (bsd_split_pay_382_added_product_id) prevents
 * re-inclusion; a downgrade leaves the column present, defaulted 0, and unused.
 *
 * @since 3.8.0
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_382' ) ) {
	function db_migration_382( $table_prefix ) {
		try {
			global $wpdb;

			$table = $table_prefix . 'bsd_scsp_transfer_log';

			// Table may not exist yet on a brand-new install where activate.php
			// already created it WITH the column; nothing to do in that case.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return true;
			}

			$column = $wpdb->get_var( $wpdb->prepare(
				'SELECT COLUMN_NAME FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE()
				   AND table_name = %s
				   AND column_name = %s',
				$table,
				'product_id'
			) );

			if ( null === $column ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE $table ADD COLUMN product_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER transfer_id" );
			}
			if ( class_exists( '\\SplitPay\\Core\\TransferLogger' ) ) {
				\SplitPay\Core\TransferLogger::flushColumnCache();
			}

			return true;
		} catch ( \Exception $e ) {
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-382] failed: ' . $e->getMessage() );
			}
			return false;
		}
	}
}
