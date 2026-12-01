<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reconcile the connected-ID table for the current WordPress site.
 *
 * This is the single owner of the table's schema. It deliberately operates on
 * only the current $wpdb->prefix; multisite iteration remains the activation
 * hook's responsibility.
 *
 * @since 3.8.2
 * @internal
 */
final class ConnectedIdSchemaReconciler {

	/**
	 * A failed repair must not look like the legacy "1" migration state.
	 *
	 * Versions before 3.8.2 interpret an exact "1" as permission to rewrite the
	 * first routing row. This non-numeric marker keeps a failed repair retryable
	 * without making a later rollback destructive.
	 */
	private const FAILURE_SENTINEL = 'spp-3.8.2-reconcile-failed';

	/** @var object */
	private $database;

	/** @var callable */
	private $db_delta;

	/** @var callable */
	private $get_option;

	/** @var callable */
	private $update_option;

	/** @var callable|null */
	private $delete_option;

	/**
	 * @param object   $database      WordPress wpdb instance.
	 * @param callable $db_delta      WordPress dbDelta-compatible callable.
	 * @param callable $get_option    WordPress get_option-compatible callable.
	 * @param callable $update_option WordPress update_option-compatible callable.
	 * @param callable|null $delete_option WordPress delete_option-compatible callable.
	 */
	public function __construct( $database, callable $db_delta, callable $get_option, callable $update_option, $delete_option = null ) {
		$this->database      = $database;
		$this->db_delta      = $db_delta;
		$this->get_option    = $get_option;
		$this->update_option = $update_option;
		$this->delete_option = is_callable( $delete_option ) ? $delete_option : null;
	}

	/**
	 * WordPress entry point used by activation and both legacy admin callers.
	 *
	 * @return array<string,mixed> Structured, secret-free reconciliation result.
	 */
	public static function reconcile(): array {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) {
			return self::failureResult( '', false, false, array( 'database_unavailable' ) );
		}

		$runner = new self(
			$wpdb,
			static function ( $sql ) {
				if ( ! function_exists( 'dbDelta' ) ) {
					throw new \RuntimeException( 'dbdelta_unavailable' );
				}
				return dbDelta( $sql );
			},
			static function ( $name, $default = false ) {
				return get_option( $name, $default );
			},
			static function ( $name, $value ) {
				return update_option( $name, $value );
			},
			static function ( $name ) {
				return delete_option( $name );
			}
		);

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		return $runner->reconcileCurrentSite();
	}

	/**
	 * Reconcile and verify the table represented by this instance's wpdb prefix.
	 *
	 * @return array<string,mixed> Structured reconciliation result.
	 */
	public function reconcileCurrentSite(): array {
		$table_name          = '';
		$existed_before      = false;
		$previous_version    = false;
		$legacy_imported     = false;
		$lock_name           = null;
		$lock_acquired       = false;
		$lock_release_needed = false;
		$lock_release_failed = false;
		$result              = null;

		try {
			$table_name          = (string) $this->database->prefix . SPP_CONNECTED_ID_TABLE;
			$database_name       = isset( $this->database->dbname ) ? (string) $this->database->dbname : '';
			$lock_name           = 'spp_cid_schema_' . md5( $database_name . "\0" . $table_name );
			$lock_release_needed = true;
			$lock_acquired       = $this->acquireSchemaLock( $lock_name );
			if ( ! $lock_acquired ) {
				// Another request owns the entire schema/import/certification
				// transaction. Do not overwrite its sentinel while it works.
				$lock_release_needed = false;
				$lock_name           = null;
				$result              = self::failureResult(
					$table_name,
					false,
					false,
					array( 'schema_lock_unavailable' ),
					false
				);
			} else {
				// Read all state only after winning the lock. The sentinel is
				// made non-current before any DDL or legacy-rule import, so no
				// failure can leave a partially reconciled table certified.
				$previous_version    = $this->readOption( 'bsd_connected_id_table_created', false );
				$existed_before      = $this->tableExists( $table_name );
				$invalidation_errors = array();
				if ( ! $this->invalidateCurrentSentinel( $invalidation_errors ) ) {
					$result = self::failureResult(
						$table_name,
						$existed_before,
						false,
						$invalidation_errors,
						$previous_version
					);
				} else {
					$result = $this->reconcileLocked( $table_name, $existed_before, $previous_version, $legacy_imported );
				}
			}
		} catch ( \Throwable $exception ) {
			$result = $lock_acquired
				? $this->failureResultForCurrentSite(
					$table_name,
					$existed_before,
					$legacy_imported,
					array( 'reconcile_exception' ),
					$previous_version
				)
				: self::failureResult(
					$table_name,
					$existed_before,
					$legacy_imported,
					array( 'reconcile_exception' ),
					$previous_version
				);
		} finally {
			if ( $lock_release_needed && null !== $lock_name ) {
				try {
					$lock_release_failed = ! $this->releaseSchemaLock( $lock_name );
				} catch ( \Throwable $exception ) {
					$lock_release_failed = true;
				}
			}
		}

		if ( $lock_release_failed ) {
			$errors   = is_array( $result ) && isset( $result['errors'] ) && is_array( $result['errors'] )
				? $result['errors']
				: array();
			$errors[] = 'schema_lock_release_failed';
			// Lock ownership is no longer certain. Do not mutate the shared
			// sentinel outside the serialized transaction; any schema failure
			// already invalidated it while the lock was held.
			$result = self::failureResult(
				$table_name,
				$existed_before,
				$legacy_imported || ( is_array( $result ) && ! empty( $result['legacy_imported'] ) ),
				$errors,
				$previous_version
			);
		}

		return is_array( $result )
			? $result
			: self::failureResult(
				$table_name,
				$existed_before,
				false,
				array( 'reconcile_result_unavailable' ),
				$previous_version
			);
	}

	/**
	 * Reconcile while holding the current site's schema lock.
	 *
	 * @param mixed $previous_version
	 * @return array<string,mixed>
	 */
	private function reconcileLocked( string $table_name, bool $existed_before, $previous_version, bool &$legacy_imported ): array {
		$legacy_imported = false;

		if ( $existed_before ) {
			$preflight_errors = $this->destructiveChangeErrors( $table_name );
			if ( ! empty( $preflight_errors ) ) {
				return $this->failureResultForCurrentSite(
					$table_name,
					true,
					false,
					$preflight_errors,
					$previous_version
				);
			}
		}

		try {
			call_user_func( $this->db_delta, $this->schemaSql( $table_name ) );
		} catch ( \Throwable $exception ) {
			$error = 'dbdelta_unavailable' === $exception->getMessage()
				? 'dbdelta_unavailable'
				: 'dbdelta_exception';
			return $this->failureResultForCurrentSite(
				$table_name,
				$existed_before,
				false,
				array( $error ),
				$previous_version
			);
		}

		$errors = $this->schemaErrors( $table_name );
		if ( ! empty( $errors ) ) {
			$errors = $this->repairDefinitionErrors( $table_name, $errors );
			if ( ! empty( $errors ) ) {
				return $this->failureResultForCurrentSite(
					$table_name,
					$existed_before,
					false,
					$errors,
					$previous_version
				);
			}
		}

		// Preserve the pre-table scalar settings import, but only when this call
		// genuinely created an empty table. A missing or stale sentinel on an
		// existing table must never replay or infer a business-rule write.
		if ( ! $existed_before ) {
			$row_count = $this->rowCount( $table_name );
			if ( null === $row_count ) {
				return $this->failureResultForCurrentSite(
					$table_name,
					false,
					false,
					array( 'new_table_row_count_unavailable' ),
					$previous_version
				);
			}

			if ( 0 === $row_count ) {
				$legacy_imported = $this->importLegacyScalarRule( $table_name );
				if ( null === $legacy_imported ) {
					return $this->failureResultForCurrentSite(
						$table_name,
						false,
						false,
						array( 'legacy_import_failed' ),
						$previous_version
					);
				}
			}
		}

		// Verify again immediately before certification. This keeps a failed or
		// concurrently altered table non-current rather than trusting dbDelta's
		// change list or the presence of column names alone.
		$errors = $this->schemaErrors( $table_name );
		if ( ! empty( $errors ) ) {
			return $this->failureResultForCurrentSite(
				$table_name,
				$existed_before,
				(bool) $legacy_imported,
				$errors,
				$previous_version
			);
		}

		$this->writeOption( 'bsd_connected_id_table_created', '1.1' );
		if ( '1.1' !== (string) $this->readOption( 'bsd_connected_id_table_created', false ) ) {
			return $this->failureResultForCurrentSite(
				$table_name,
				$existed_before,
				(bool) $legacy_imported,
				array( 'sentinel_write_failed' ),
				$previous_version
			);
		}

		return array(
			'ok'                => true,
			'table'             => $table_name,
			'existed_before'    => $existed_before,
			'previous_sentinel' => $previous_version,
			'legacy_imported'   => (bool) $legacy_imported,
			'errors'            => array(),
			'cached'            => false,
		);
	}

	/**
	 * Acquire one bounded, connection-owned lock for reconciliation.
	 */
	private function acquireSchemaLock( string $lock_name ): bool {
		if ( ! method_exists( $this->database, 'prepare' ) || ! method_exists( $this->database, 'get_var' ) ) {
			return false;
		}

		$acquired = $this->database->get_var(
			$this->database->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name )
		);

		return '1' === (string) $acquired;
	}

	/**
	 * Release the reconciliation lock. MySQL also releases it with the connection.
	 */
	private function releaseSchemaLock( string $lock_name ): bool {
		if ( ! method_exists( $this->database, 'prepare' ) || ! method_exists( $this->database, 'get_var' ) ) {
			return false;
		}

		$released = $this->database->get_var(
			$this->database->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name )
		);

		return '1' === (string) $released;
	}

	/**
	 * Canonical connected-ID table definition.
	 */
	private function schemaSql( string $table_name ): string {
		$charset_collate = $this->database->get_charset_collate();

		return 'CREATE TABLE ' . $table_name . " (
			bsd_connected_id bigint(20) NOT NULL AUTO_INCREMENT,
			bsd_connected_account_id varchar(55) DEFAULT '' NOT NULL,
			bsd_spscwt_type varchar(50) DEFAULT '' NOT NULL,
			bsd_spscwt_percentage_amount double DEFAULT 0 NOT NULL,
			bsd_global_shipping_type varchar(50) DEFAULT '' NOT NULL,
			bsd_global_shipping_percentage_amount double DEFAULT 0 NOT NULL,
			PRIMARY KEY  (bsd_connected_id)
		) $charset_collate;";
	}

	private function tableExists( string $table_name ): bool {
		$like = method_exists( $this->database, 'esc_like' )
			? $this->database->esc_like( $table_name )
			: addcslashes( $table_name, '_%\\' );

		return $table_name === $this->database->get_var(
			$this->database->prepare( 'SHOW TABLES LIKE %s', $like )
		);
	}

	private function rowCount( string $table_name ): ?int {
		$quoted_table = $this->quoteIdentifier( $table_name );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
		$count = $this->database->get_var( "SELECT COUNT(*) FROM {$quoted_table}" );

		return null === $count ? null : (int) $count;
	}

	/**
	 * Refuse schema conversions that can alter an existing routing value.
	 *
	 * dbDelta() can silently narrow a varchar in non-strict MySQL/MariaDB mode.
	 * Widening a varchar is safe; narrowing is allowed only when every stored
	 * value fits. Other type conversions on a populated table stay unresolved
	 * instead of risking coercion of money-routing data.
	 *
	 * @return array<int,string>
	 */
	private function destructiveChangeErrors( string $table_name ): array {
		$quoted_table = $this->quoteIdentifier( $table_name );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
		$rows = $this->database->get_results( "SHOW FULL COLUMNS FROM {$quoted_table}", ARRAY_A );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array( 'preflight_columns_unavailable' );
		}

		$columns = array();
		foreach ( $rows as $row ) {
			$normalized = $this->normalizeRow( $row );
			if ( isset( $normalized['field'] ) ) {
				$columns[ (string) $normalized['field'] ] = $normalized;
			}
		}

		// dbDelta cannot safely replace an unexpected primary key: it first
		// attempts to add ours, which fails and can leave later DDL ambiguous.
		// An absent primary key remains repairable after ID data is validated.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
		$index_rows = $this->database->get_results( "SHOW INDEX FROM {$quoted_table} WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( ! is_array( $index_rows ) ) {
			return array( 'preflight_primary_key_unavailable' );
		}
		$primary = array();
		foreach ( $index_rows as $index_row ) {
			$normalized = $this->normalizeRow( $index_row );
			if ( 'PRIMARY' === strtoupper( (string) ( $normalized['key_name'] ?? '' ) ) ) {
				$primary[] = $normalized;
			}
		}
		if (
			! empty( $primary )
			&& (
				1 !== count( $primary )
				|| 'bsd_connected_id' !== (string) ( $primary[0]['column_name'] ?? '' )
				|| 1 !== (int) ( $primary[0]['seq_in_index'] ?? 0 )
				|| 0 !== (int) ( $primary[0]['non_unique'] ?? 1 )
			)
		) {
			return array( 'unsafe_primary_key_shape' );
		}

		$row_count = $this->rowCount( $table_name );
		if ( null === $row_count ) {
			return array( 'preflight_row_count_unavailable' );
		}
		if ( 0 === $row_count ) {
			return array();
		}

		// MariaDB can reinterpret an existing numeric zero as the next sequence
		// value while AUTO_INCREMENT is added. Refuse that lossy conversion;
		// the routing row must remain byte-for-byte identifiable.
		if (
			isset( $columns['bsd_connected_id'] )
			&& false === stripos( (string) ( $columns['bsd_connected_id']['extra'] ?? '' ), 'auto_increment' )
		) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are fixed plugin schema names.
			$zero_ids = $this->database->get_var( "SELECT COUNT(*) FROM {$quoted_table} WHERE `bsd_connected_id` = 0" );
			if ( null === $zero_ids ) {
				return array( 'preflight_zero_id_count_unavailable' );
			}
			if ( (int) $zero_ids > 0 ) {
				return array( 'lossy_auto_increment:bsd_connected_id' );
			}
		}

		// Let dbDelta add a missing primary key only when every populated row
		// already has a unique ID. Otherwise MariaDB emits an avoidable failed
		// ALTER before the later repair guard can reject the same data.
		if ( empty( $primary ) && isset( $columns['bsd_connected_id'] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are fixed plugin schema names.
			$distinct_ids = $this->database->get_var( "SELECT COUNT(DISTINCT `bsd_connected_id`) FROM {$quoted_table}" );
			if ( null === $distinct_ids || $row_count !== (int) $distinct_ids ) {
				return array( 'unsafe_primary_key_data' );
			}
		}

		$expected = array(
			'bsd_connected_id'                         => array( 'types' => array( 'bigint(20)', 'bigint' ) ),
			'bsd_connected_account_id'                 => array( 'varchar' => 55 ),
			'bsd_spscwt_type'                          => array( 'varchar' => 50 ),
			'bsd_spscwt_percentage_amount'             => array( 'types' => array( 'double' ) ),
			'bsd_global_shipping_type'                 => array( 'varchar' => 50 ),
			'bsd_global_shipping_percentage_amount'    => array( 'types' => array( 'double' ) ),
		);

		$errors = array();
		foreach (
			array(
				'bsd_connected_id',
				'bsd_connected_account_id',
				'bsd_spscwt_type',
				'bsd_spscwt_percentage_amount',
			) as $core_column
		) {
			if ( ! isset( $columns[ $core_column ] ) ) {
				$errors[] = 'unsafe_missing_core_column:' . $core_column;
			}
		}

		foreach ( $expected as $name => $definition ) {
			if ( ! isset( $columns[ $name ] ) ) {
				continue;
			}

			$column = $columns[ $name ];
			$type   = strtolower( preg_replace( '/\s+/', '', (string) ( $column['type'] ?? '' ) ) );

			if ( isset( $definition['varchar'] ) ) {
				if ( ! preg_match( '/^varchar\((\d+)\)$/', $type, $matches ) ) {
					$errors[] = 'unsafe_type_change:' . $name;
				} elseif ( (int) $matches[1] > (int) $definition['varchar'] ) {
					$quoted_column = $this->quoteIdentifier( $name );
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- both identifiers are fixed plugin schema names.
					$max_length = $this->database->get_var( "SELECT MAX(CHAR_LENGTH({$quoted_column})) FROM {$quoted_table}" );
					if ( null === $max_length ) {
						$errors[] = 'preflight_length_unavailable:' . $name;
					} elseif ( (int) $max_length > (int) $definition['varchar'] ) {
						$errors[] = 'lossy_narrowing:' . $name;
					}
				}
			} elseif ( ! in_array( $type, $definition['types'], true ) ) {
				$errors[] = 'unsafe_type_change:' . $name;
			}

			if ( 'NO' !== strtoupper( (string) ( $column['null'] ?? '' ) ) ) {
				$quoted_column = $this->quoteIdentifier( $name );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- both identifiers are fixed plugin schema names.
				$null_count = $this->database->get_var( "SELECT COUNT(*) FROM {$quoted_table} WHERE {$quoted_column} IS NULL" );
				if ( null === $null_count ) {
					$errors[] = 'preflight_nullability_unavailable:' . $name;
				} elseif ( (int) $null_count > 0 ) {
					$errors[] = 'lossy_nullability:' . $name;
				}
			}
		}

		return array_values( array_unique( $errors ) );
	}

	/**
	 * Import the original scalar global rule only for a newly created empty table.
	 *
	 * @return bool|null True when imported, false when no complete legacy rule
	 *                   exists, null when the insert failed.
	 */
	private function importLegacyScalarRule( string $table_name ) {
		$account_id = $this->readOption( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account', '' );
		$type       = $this->readOption( 'bsd_spscwt_type', '' );

		if ( empty( $account_id ) || empty( $type ) ) {
			return false;
		}

		$value = 'percentage' === $type
			? $this->readOption( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', 0 )
			: $this->readOption( 'bsd_spscwt_amount', 0 );

		$inserted = $this->database->insert(
			$table_name,
			array(
				'bsd_connected_account_id'     => $account_id,
				'bsd_spscwt_type'                => $type,
				'bsd_spscwt_percentage_amount'   => $value,
			),
			array(
				'%s',
				'%s',
				'%f',
			)
		);

		return false === $inserted ? null : true;
	}

	/**
	 * Verify every required definition plus the exact primary-key shape.
	 *
	 * @return array<int,string> Stable error identifiers.
	 */
	private function schemaErrors( string $table_name ): array {
		$quoted_table = $this->quoteIdentifier( $table_name );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
		$rows = $this->database->get_results( "SHOW FULL COLUMNS FROM {$quoted_table}", ARRAY_A );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array( 'table_or_columns_missing' );
		}

		$columns = array();
		foreach ( $rows as $row ) {
			$normalized = $this->normalizeRow( $row );
			if ( isset( $normalized['field'] ) ) {
				$columns[ (string) $normalized['field'] ] = $normalized;
			}
		}

		$expected = array(
			'bsd_connected_id' => array(
				'types'   => array( 'bigint(20)', 'bigint' ),
				'default' => null,
			),
			'bsd_connected_account_id' => array(
				'types'   => array( 'varchar(55)' ),
				'default' => '',
			),
			'bsd_spscwt_type' => array(
				'types'   => array( 'varchar(50)' ),
				'default' => '',
			),
			'bsd_spscwt_percentage_amount' => array(
				'types'   => array( 'double' ),
				'default' => 0,
			),
			'bsd_global_shipping_type' => array(
				'types'   => array( 'varchar(50)' ),
				'default' => '',
			),
			'bsd_global_shipping_percentage_amount' => array(
				'types'   => array( 'double' ),
				'default' => 0,
			),
		);

		$errors = array();
		foreach ( $expected as $name => $definition ) {
			if ( ! isset( $columns[ $name ] ) ) {
				$errors[] = 'column_missing:' . $name;
				continue;
			}

			$column = $columns[ $name ];
			$type   = strtolower( preg_replace( '/\s+/', '', (string) ( $column['type'] ?? '' ) ) );
			if ( ! in_array( $type, $definition['types'], true ) ) {
				$errors[] = 'column_type:' . $name;
			}
			if ( 'NO' !== strtoupper( (string) ( $column['null'] ?? '' ) ) ) {
				$errors[] = 'column_nullability:' . $name;
			}
			if ( ! $this->defaultMatches( $column['default'] ?? null, $definition['default'] ) ) {
				$errors[] = 'column_default:' . $name;
			}
			$extra          = strtolower( trim( (string) ( $column['extra'] ?? '' ) ) );
			$expected_extra = 'bsd_connected_id' === $name ? 'auto_increment' : '';
			if ( $extra !== $expected_extra ) {
				$errors[] = 'column_extra:' . $name;
			}
		}

		if (
			isset( $columns['bsd_connected_id'] )
			&& false === stripos( (string) ( $columns['bsd_connected_id']['extra'] ?? '' ), 'auto_increment' )
		) {
			$errors[] = 'column_auto_increment:bsd_connected_id';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
		$index_rows = $this->database->get_results( "SHOW INDEX FROM {$quoted_table} WHERE Key_name = 'PRIMARY'", ARRAY_A );
		$primary    = array();
		if ( is_array( $index_rows ) ) {
			foreach ( $index_rows as $index_row ) {
				$normalized = $this->normalizeRow( $index_row );
				if ( 'PRIMARY' === strtoupper( (string) ( $normalized['key_name'] ?? '' ) ) ) {
					$primary[] = $normalized;
				}
			}
		}
		if (
			1 !== count( $primary )
			|| 'bsd_connected_id' !== (string) ( $primary[0]['column_name'] ?? '' )
			|| 1 !== (int) ( $primary[0]['seq_in_index'] ?? 0 )
			|| 0 !== (int) ( $primary[0]['non_unique'] ?? 1 )
		) {
			$errors[] = 'primary_key:bsd_connected_id';
		}

		return array_values( array_unique( $errors ) );
	}

	/**
	 * Repair definition details dbDelta does not compare, then re-verify.
	 *
	 * The destructive-change preflight has already rejected populated type
	 * coercions and nullable columns containing NULL. One ALTER keeps related
	 * auto-increment and primary-key repairs together.
	 *
	 * @param array<int,string> $errors
	 * @return array<int,string>
	 */
	private function repairDefinitionErrors( string $table_name, array $errors ): array {
		$definitions = array(
			'bsd_connected_id'                      => 'bigint(20) NOT NULL AUTO_INCREMENT',
			'bsd_connected_account_id'              => "varchar(55) DEFAULT '' NOT NULL",
			'bsd_spscwt_type'                       => "varchar(50) DEFAULT '' NOT NULL",
			'bsd_spscwt_percentage_amount'          => 'double DEFAULT 0 NOT NULL',
			'bsd_global_shipping_type'              => "varchar(50) DEFAULT '' NOT NULL",
			'bsd_global_shipping_percentage_amount' => 'double DEFAULT 0 NOT NULL',
		);

		$columns_to_modify = array();
		foreach ( $errors as $error ) {
			if (
				preg_match( '/^column_(?:type|nullability|default|auto_increment|extra):(.+)$/', $error, $matches )
				&& isset( $definitions[ $matches[1] ] )
			) {
				$columns_to_modify[ $matches[1] ] = true;
			}
		}

		$repair_primary = in_array( 'primary_key:bsd_connected_id', $errors, true );
		if ( empty( $columns_to_modify ) && ! $repair_primary ) {
			return $errors;
		}

		$quoted_table = $this->quoteIdentifier( $table_name );
		$clauses      = array();
		foreach ( array_keys( $columns_to_modify ) as $column ) {
			$clauses[] = 'MODIFY COLUMN ' . $this->quoteIdentifier( $column ) . ' ' . $definitions[ $column ];
		}

		if ( $repair_primary ) {
			// Adding a primary key cannot be lossless when IDs are NULL/duplicate.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are fixed plugin schema names.
			$distinct_ids = $this->database->get_var( "SELECT COUNT(DISTINCT `bsd_connected_id`) FROM {$quoted_table}" );
			if ( null === $distinct_ids || $this->rowCount( $table_name ) !== (int) $distinct_ids ) {
				return array_values( array_unique( array_merge( $errors, array( 'unsafe_primary_key_data' ) ) ) );
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is the current wpdb prefix plus a plugin constant.
			$primary_rows = $this->database->get_results( "SHOW INDEX FROM {$quoted_table} WHERE Key_name = 'PRIMARY'", ARRAY_A );
			if ( is_array( $primary_rows ) && ! empty( $primary_rows ) ) {
				return array_values( array_unique( array_merge( $errors, array( 'unsafe_primary_key_shape' ) ) ) );
			}
			$clauses[] = 'ADD PRIMARY KEY (`bsd_connected_id`)';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- all identifiers and definitions come from the fixed schema map above.
		$repaired = $this->database->query( "ALTER TABLE {$quoted_table} " . implode( ', ', $clauses ) );
		if ( false === $repaired ) {
			return array_values( array_unique( array_merge( $errors, array( 'schema_repair_failed' ) ) ) );
		}

		return $this->schemaErrors( $table_name );
	}

	/**
	 * @param mixed $actual
	 * @param mixed $expected
	 */
	private function defaultMatches( $actual, $expected ): bool {
		if ( null === $expected ) {
			return null === $actual;
		}
		if ( is_int( $expected ) ) {
			return is_numeric( $actual ) && (float) $expected === (float) $actual;
		}
		return (string) $expected === (string) $actual;
	}

	/**
	 * Normalize wpdb ARRAY_A rows and object-shaped test/database rows.
	 *
	 * @param mixed $row
	 * @return array<string,mixed>
	 */
	private function normalizeRow( $row ): array {
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $row as $key => $value ) {
			$normalized[ strtolower( (string) $key ) ] = $value;
		}
		return $normalized;
	}

	private function quoteIdentifier( string $identifier ): string {
		return '`' . str_replace( '`', '``', $identifier ) . '`';
	}

	/**
	 * @param mixed $default
	 * @return mixed
	 */
	private function readOption( string $name, $default = false ) {
		return call_user_func( $this->get_option, $name, $default );
	}

	/**
	 * @param mixed $value
	 */
	private function writeOption( string $name, $value ): void {
		call_user_func( $this->update_option, $name, $value );
	}

	/**
	 * Make the schema sentinel provably non-current before any reconciliation.
	 *
	 * The normal path stores a downgrade-safe marker. If that write is rejected,
	 * deleting the option is an equally safe fallback because both current and
	 * legacy plugin versions then retry without authorizing the old first-row
	 * shipping mutation.
	 *
	 * @param array<int,string> $errors Errors appended by reference.
	 */
	private function invalidateCurrentSentinel( array &$errors ): bool {
		try {
			$this->writeOption( 'bsd_connected_id_table_created', self::FAILURE_SENTINEL );
		} catch ( \Throwable $exception ) {
			$errors[] = 'sentinel_invalidation_exception';
		}

		try {
			$stored = $this->readOption( 'bsd_connected_id_table_created', false );
			if ( self::FAILURE_SENTINEL === (string) $stored ) {
				return true;
			}
		} catch ( \Throwable $exception ) {
			$errors[] = 'sentinel_invalidation_read_exception';
		}

		try {
			if ( is_callable( $this->delete_option ) ) {
				call_user_func( $this->delete_option, 'bsd_connected_id_table_created' );
			}
		} catch ( \Throwable $exception ) {
			$errors[] = 'sentinel_delete_exception';
		}

		try {
			$stored = $this->readOption( 'bsd_connected_id_table_created', false );
			if ( ! in_array( (string) $stored, array( '1', '1.1' ), true ) ) {
				return true;
			}
		} catch ( \Throwable $exception ) {
			$errors[] = 'sentinel_invalidation_read_exception';
		}

		$errors[] = 'sentinel_invalidation_failed';
		return false;
	}

	/**
	 * Return a failure without leaving a stale current sentinel behind.
	 *
	 * The failure marker is deliberately not "1": older plugin versions treat
	 * that exact legacy state as permission to overwrite the first routing row.
	 *
	 * @param array<int,string> $errors
	 * @param mixed             $previous_version
	 * @return array<string,mixed>
	 */
	private function failureResultForCurrentSite(
		string $table_name,
		bool $existed_before,
		bool $legacy_imported,
		array $errors,
		$previous_version = false
	): array {
		$this->invalidateCurrentSentinel( $errors );

		return self::failureResult(
			$table_name,
			$existed_before,
			$legacy_imported,
			$errors,
			$previous_version
		);
	}

	/**
	 * @param mixed $previous_version
	 * @param array<int,string> $errors
	 * @return array<string,mixed>
	 */
	private static function failureResult(
		string $table_name,
		bool $existed_before,
		bool $legacy_imported,
		array $errors,
		$previous_version = false
	): array {
		return array(
			'ok'                => false,
			'table'             => $table_name,
			'existed_before'    => $existed_before,
			'previous_sentinel' => $previous_version,
			'legacy_imported'   => $legacy_imported,
			'errors'            => array_values( array_unique( $errors ) ),
			'cached'            => false,
		);
	}
}
