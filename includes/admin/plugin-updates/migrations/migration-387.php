<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Add the durable signed line-contribution association used by sequential
 * global-subtotal refunds. The information_schema verification after ALTER is
 * intentional: a falsey/ignored DDL result must not write the completion
 * sentinel, because sequential transfers fail closed until this column exists.
 *
 * @since 3.8.4
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_387' ) ) {
	function db_migration_387( $table_prefix ) {
		try {
			global $wpdb;

			$table = $table_prefix . 'bsd_scsp_transfer_log';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return true;
			}

			$column = $wpdb->get_var( $wpdb->prepare(
				'SELECT COLUMN_NAME FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE()
				   AND table_name = %s
				   AND column_name = %s',
				$table,
				'sequential_contributions'
			) );

			if ( null === $column ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant plugin table; no user-controlled identifier.
				$result = $wpdb->query( "ALTER TABLE $table ADD COLUMN sequential_contributions LONGTEXT NULL AFTER ordered_product_id" );
				if ( false === $result ) {
					return false;
				}
			}

			$verified = $wpdb->get_var( $wpdb->prepare(
				'SELECT COLUMN_NAME FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE()
				   AND table_name = %s
				   AND column_name = %s',
				$table,
				'sequential_contributions'
			) );

			$complete = 'sequential_contributions' === $verified;
			if ( $complete && class_exists( '\\SplitPay\\Core\\TransferLogger' ) ) {
				// A checkout/admin path may have cached the pre-migration negative
				// verdict earlier in this request. Force its next schema gate to
				// re-probe the just-updated per-blog table.
				\SplitPay\Core\TransferLogger::flushColumnCache();
			}
			return $complete;
		} catch ( \Throwable $e ) {
			if ( class_exists( '\\WC_Stripe_Logger' ) && method_exists( '\\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-387] failed: ' . $e->getMessage() );
			}
			return false;
		}
	}
}
