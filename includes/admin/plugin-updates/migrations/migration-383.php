<?php
/**
 * Debt-ledger schema reconciliation for the 3.8.2 reliability release.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * 3.8.0 — per-vendor outstanding-debt ledger (auto refund reclaim via net balances).
 *
 * ## Why this migration exists
 *
 * When a refund's transfer reversal fails with Stripe `balance_insufficient` (the
 * vendor was paid and withdrew the funds), Split Pay now records the un-reversed
 * shortfall as per-vendor debt and deducts it from the vendor's FUTURE transfers
 * until cleared (see VendorDebtLedger). That needs persistent storage:
 *
 *  1. `bsd_scsp_vendor_debt`        — one running-balance row per (account, mode,
 *     currency), with a UNIQUE bucket key so the atomic decrement is race-safe.
 *  2. `bsd_scsp_vendor_debt_events` — append-only audit + idempotency log, with a
 *     UNIQUE `dedup_key` so a replayed refund/transfer is recorded at most once.
 *
 * It also adds `recovered_amount` to the transfer log. `transfer_amount` records the
 * NET amount the vendor actually received; `recovered_amount` records how much of the
 * computed payout was withheld to pay down prior debt. Storing both keeps the
 * retry-idempotency multiset (which reconstructs the gross = net + recovered) and the
 * refund-reversal math (which reverses only the net the vendor got) BOTH correct.
 *
 * dbDelta reconciles both tables without dropping rows. Existing non-InnoDB tables
 * are converted in place only after their required schema is present. The migration
 * returns true only after independently verifying both engines, every required
 * column, the primary keys, auto-increment, and the two idempotency-critical UNIQUE
 * keys, plus all eight transfer-log money definitions. The caller may therefore
 * write bsd_split_pay_383_vendor_debt_ledger only after the ledger and transfer log
 * are safe to use.
 *
 * @since 3.8.0
 */
if ( ! function_exists( __NAMESPACE__ . '\\db_migration_383' ) ) {
	/**
	 * Reconcile and verify the debt-ledger storage for one site.
	 *
	 * @param string $table_prefix Current site's WordPress table prefix.
	 * @return bool True only when the complete transactional schema is ready.
	 */
	function db_migration_383( $table_prefix ) {
		try {
			global $wpdb;
			$charset_collate = $wpdb->get_charset_collate();

			$debt   = $table_prefix . 'bsd_scsp_vendor_debt';
			$events = $table_prefix . 'bsd_scsp_vendor_debt_events';

			if ( ! function_exists( 'dbDelta' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}

			$schemas = array(
				$debt   => array(
					'sql'     => "CREATE TABLE {$debt} (
						id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
						account_id varchar(50) NOT NULL DEFAULT '',
						stripe_mode varchar(5) NOT NULL DEFAULT '',
						currency varchar(3) NOT NULL DEFAULT '',
						outstanding_minor bigint(20) NOT NULL DEFAULT 0,
						total_recorded_minor bigint(20) NOT NULL DEFAULT 0,
						total_recovered_minor bigint(20) NOT NULL DEFAULT 0,
						date_created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
						date_modified datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
						PRIMARY KEY  (id),
						UNIQUE KEY uq_bucket (account_id, stripe_mode, currency)
					) ENGINE=InnoDB {$charset_collate};",
					'columns' => array(
						'id'                    => array( 'bigint', false, null, true, true ),
						'account_id'            => array( 'varchar', false, '', false, false, 50 ),
						'stripe_mode'           => array( 'varchar', false, '', false, false, 5 ),
						'currency'              => array( 'varchar', false, '', false, false, 3 ),
						'outstanding_minor'     => array( 'bigint', false, '0', false, false ),
						'total_recorded_minor'  => array( 'bigint', false, '0', false, false ),
						'total_recovered_minor' => array( 'bigint', false, '0', false, false ),
						'date_created'          => array( 'datetime', false, '0000-00-00 00:00:00', false, false ),
						'date_modified'         => array( 'datetime', false, '0000-00-00 00:00:00', false, false ),
					),
					'unique'  => array(
						'uq_bucket' => array( 'account_id', 'stripe_mode', 'currency' ),
					),
				),
				$events => array(
					'sql'     => "CREATE TABLE {$events} (
						id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
						account_id varchar(50) NOT NULL DEFAULT '',
						stripe_mode varchar(5) NOT NULL DEFAULT '',
						currency varchar(3) NOT NULL DEFAULT '',
						event_type varchar(16) NOT NULL DEFAULT '',
						amount_minor bigint(20) NOT NULL DEFAULT 0,
						balance_after_minor bigint(20) NOT NULL DEFAULT 0,
						dedup_key varchar(191) NOT NULL DEFAULT '',
						related_order_id bigint(20) unsigned NULL,
						related_transfer_id varchar(50) NOT NULL DEFAULT '',
						related_refund_id bigint(20) unsigned NULL,
						note varchar(255) NOT NULL DEFAULT '',
						date_created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
						PRIMARY KEY  (id),
						UNIQUE KEY uq_dedup (dedup_key)
					) ENGINE=InnoDB {$charset_collate};",
					'columns' => array(
						'id'                  => array( 'bigint', false, null, true, true ),
						'account_id'          => array( 'varchar', false, '', false, false, 50 ),
						'stripe_mode'         => array( 'varchar', false, '', false, false, 5 ),
						'currency'            => array( 'varchar', false, '', false, false, 3 ),
						'event_type'          => array( 'varchar', false, '', false, false, 16 ),
						'amount_minor'        => array( 'bigint', false, '0', false, false ),
						'balance_after_minor' => array( 'bigint', false, '0', false, false ),
						'dedup_key'           => array( 'varchar', false, '', false, false, 191 ),
						'related_order_id'    => array( 'bigint', true, null, false, true ),
						'related_transfer_id' => array( 'varchar', false, '', false, false, 50 ),
						'related_refund_id'   => array( 'bigint', true, null, false, true ),
						'note'                => array( 'varchar', false, '', false, false, 255 ),
						'date_created'        => array( 'datetime', false, '0000-00-00 00:00:00', false, false ),
					),
					'unique'  => array(
						'uq_dedup' => array( 'dedup_key' ),
					),
				),
			);

			foreach ( $schemas as $schema ) {
				dbDelta( $schema['sql'] );
			}

			$normalize_default = static function ( $actual_default, $expected_default ) {
				if (
					is_string( $actual_default )
					&& strlen( $actual_default ) >= 2
					&& "'" === $actual_default[0]
					&& "'" === $actual_default[ strlen( $actual_default ) - 1 ]
				) {
					// MariaDB 10.2+ exposes quoted string literals through
					// information_schema; MySQL exposes the same defaults
					// without those wrapper quotes.
					$actual_default = substr( $actual_default, 1, -1 );
				}
				if (
					null === $expected_default
					&& is_string( $actual_default )
					&& 'NULL' === strtoupper( $actual_default )
				) {
					// MariaDB exposes an absent nullable-column default as
					// the literal string NULL; MySQL returns SQL NULL.
					$actual_default = null;
				}
				return $actual_default;
			};

			$verify_schema = static function ( $table, $schema, $verify_engine = true ) use ( $wpdb, $normalize_default ) {
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
					return false;
				}

				if ( $verify_engine ) {
					$engine = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT ENGINE FROM information_schema.TABLES
							 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
							$table
						)
					);
					if ( 'innodb' !== strtolower( (string) $engine ) ) {
						return false;
					}
				}

				$column_rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLUMN_TYPE,
						        IS_NULLABLE, COLUMN_DEFAULT, EXTRA
						   FROM information_schema.COLUMNS
						  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
						$table
					),
					ARRAY_A
				);
				if ( ! is_array( $column_rows ) ) {
					return false;
				}

				$columns = array();
				foreach ( $column_rows as $column ) {
					$columns[ $column['COLUMN_NAME'] ] = $column;
				}

				foreach ( $schema['columns'] as $name => $expected ) {
					if ( ! isset( $columns[ $name ] ) ) {
						return false;
					}
					$column         = $columns[ $name ];
					$actual_default = $normalize_default( $column['COLUMN_DEFAULT'], $expected[2] );
					if (
						strtolower( (string) $column['DATA_TYPE'] ) !== $expected[0]
						|| ( $expected[1] ? 'YES' : 'NO' ) !== strtoupper( (string) $column['IS_NULLABLE'] )
						|| ( null === $expected[2] ? null !== $actual_default : (string) $expected[2] !== (string) $actual_default )
						|| ( $expected[3] && false === stripos( (string) $column['EXTRA'], 'auto_increment' ) )
						|| ( $expected[4] && false === stripos( (string) $column['COLUMN_TYPE'], 'unsigned' ) )
						|| ( isset( $expected[5] ) && (int) $expected[5] !== (int) $column['CHARACTER_MAXIMUM_LENGTH'] )
					) {
						return false;
					}
				}

				$index_rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
						   FROM information_schema.STATISTICS
						  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
						  ORDER BY INDEX_NAME, SEQ_IN_INDEX',
						$table
					),
					ARRAY_A
				);
				if ( ! is_array( $index_rows ) ) {
					return false;
				}

				$indexes = array();
				foreach ( $index_rows as $index ) {
					if ( 0 !== (int) $index['NON_UNIQUE'] ) {
						continue;
					}
					$indexes[ $index['INDEX_NAME'] ][ (int) $index['SEQ_IN_INDEX'] ] = $index['COLUMN_NAME'];
				}
				if ( array( 'id' ) !== array_values( $indexes['PRIMARY'] ?? array() ) ) {
					return false;
				}
				foreach ( $schema['unique'] as $name => $expected_columns ) {
					if ( array_values( $indexes[ $name ] ?? array() ) !== $expected_columns ) {
						return false;
					}
				}
				return true;
			};

			// Do not make either table runtime-eligible until both required
			// schemas are present. dbDelta never deletes merchant rows.
			foreach ( $schemas as $table => $schema ) {
				if ( ! $verify_schema( $table, $schema, false ) ) {
					return false;
				}
			}

			foreach ( $schemas as $table => $schema ) {
				$engine = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT ENGINE FROM information_schema.TABLES
						 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
						$table
					)
				);
				if ( 'innodb' !== strtolower( (string) $engine ) ) {
					// ALTER ... ENGINE rebuilds the table in place and preserves
					// all rows; a failed conversion leaves the sentinel unset.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant plugin-owned table identifier.
					if ( false === $wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" ) ) {
						return false;
					}
				}
				if ( ! $verify_schema( $table, $schema, true ) ) {
					return false;
				}
			}

			// 3. Transfer-log money columns. Three-decimal currencies (KWD, BHD,
			// TND) must round-trip their full minor-unit precision.
			$log = $table_prefix . 'bsd_scsp_transfer_log';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) !== $log ) {
				return false;
			}
			$money_columns = array(
				'charge_amount',
				'transfer_amount',
				'recovered_amount',
				'transfer_tax_value',
				'transfer_entered_value',
				'item_total',
				'item_transfer_amount',
				'item_tax_total',
			);
			$verify_money_columns = static function () use ( $wpdb, $log, $money_columns, $normalize_default ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT COLUMN_NAME, DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE,
						        IS_NULLABLE, COLUMN_DEFAULT
						   FROM information_schema.COLUMNS
						  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
						$log
					),
					ARRAY_A
				);
				if ( ! is_array( $rows ) ) {
					return false;
				}
				$columns = array();
				foreach ( $rows as $column ) {
					$columns[ $column['COLUMN_NAME'] ] = $column;
				}
				foreach ( $money_columns as $name ) {
					if ( ! isset( $columns[ $name ] ) ) {
						return false;
					}
					$column = $columns[ $name ];
					if (
						'decimal' !== strtolower( (string) $column['DATA_TYPE'] )
						|| 13 !== (int) $column['NUMERIC_PRECISION']
						|| 3 !== (int) $column['NUMERIC_SCALE']
					) {
						return false;
					}
				}
				$recovered     = $columns['recovered_amount'];
				$actual_default = $normalize_default( $recovered['COLUMN_DEFAULT'], '0' );
				return (
					'NO' === strtoupper( (string) $recovered['IS_NULLABLE'] )
					&& is_scalar( $actual_default )
					&& 1 === preg_match( '/^[+-]?0+(?:\.0+)?$/D', trim( (string) $actual_default ) )
				);
			};
			if ( ! $verify_money_columns() ) {
				// A partial dbDelta schema widens the existing columns in place;
				// it never deletes transfer-log rows.
				dbDelta(
					"CREATE TABLE {$log} (
						charge_amount decimal(13,3),
						transfer_amount decimal(13,3),
						recovered_amount decimal(13,3) NOT NULL DEFAULT 0,
						transfer_tax_value decimal(13,3),
						transfer_entered_value decimal(13,3),
						item_total decimal(13,3),
						item_transfer_amount decimal(13,3),
						item_tax_total decimal(13,3)
					) {$charset_collate};"
				);
				if ( ! $verify_money_columns() ) {
					return false;
				}
			}
			if ( class_exists( '\\SplitPay\\Core\\TransferLogger' ) ) {
				\SplitPay\Core\TransferLogger::flushColumnCache();
			}

			return true;
		} catch ( \Throwable $e ) {
			if ( class_exists( '\WC_Stripe_Logger' ) && method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( '[SPP migration-383] failed: ' . $e->getMessage() );
			}
			return false;
		}
	}
}
