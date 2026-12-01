<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * 3.8.1 (T-REFUND2) — add `ordered_product_id` to the transfer-log table
 * (bsd_scsp_transfer_log).
 *
 * ## Why this migration exists
 *
 * migration-382 added `product_id` so a line-item refund reverses only the
 * refunded product's transfer rows (BUG-1). But `product_id` stores the
 * RESOLVED meta id — the post WCOrderAdapter read the split config FROM — which
 * for a WPML-translated product, a parent-inherited variable-product split, or a
 * WCML variation DIFFERS from the id the customer actually ordered. The
 * refund-reversal matcher (TransferEngine::buildLineRefundMap) keys its
 * per-product fraction map by the ORDERED id
 * (WC_Order_Item_Product::get_variation_id() else get_product_id()). So when
 * resolved != ordered, the log row's `product_id` is NOT a key in the map and the
 * reversal clawed back nothing for that vendor (money-latent).
 *
 * Re-keying the map by the resolved id cannot fix it: two variation lines that
 * both inherit the SAME parent split log the SAME resolved `product_id`, so a
 * summed-fraction re-key would over-reverse. The correct fix persists the ORDERED
 * id ALSO and matches on it first.
 *
 * This migration adds `ordered_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0`
 * AFTER `product_id`, mirroring it exactly:
 *
 *   0  = a row written before this column existed, a column-absent (pre-migration)
 *        install, or a row (global / global-shipping / PEWC) with no single ordered
 *        line. All correctly DEGRADE to the product_id / gross-ratio reversal — no
 *        behaviour change for them.
 *   >0 = the ORDERED product (or variation) id the refund side reports, so a
 *        line-item refund reverses ONLY the ordered line's transfer(s), even when
 *        the config was read from a different (parent / default-language / WCML-
 *        source) post id.
 *
 * We do a raw guarded ALTER TABLE here (mirrors migration-382), rather than
 * dbDelta, whose after-the-fact column handling on existing tables is unreliable.
 * The information_schema guard makes re-runs a no-op; the controller sentinel
 * (bsd_split_pay_385_added_ordered_product_id) prevents re-inclusion; a downgrade
 * leaves the column present, defaulted 0, and unused.
 *
 * @since 3.8.1
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_385' ) ) {
	function db_migration_385( $table_prefix ) {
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
				'ordered_product_id'
			) );

			if ( null === $column ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE $table ADD COLUMN ordered_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER product_id" );
			}
			if ( class_exists( '\\SplitPay\\Core\\TransferLogger' ) ) {
				\SplitPay\Core\TransferLogger::flushColumnCache();
			}

			return true;
		} catch ( \Exception $e ) {
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-385] failed: ' . $e->getMessage() );
			}
			return false;
		}
	}
}
