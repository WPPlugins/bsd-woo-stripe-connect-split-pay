<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only Split Pay database checks, shared by `wp spp verify-integrity` and
 * the Platform Status "Check data integrity" button. Nothing is written.
 *
 * @since 3.8.5
 */
final class IntegrityCheck {

	/**
	 * @return array{missing_table: string, checks: array<string,int>, error?: string}
	 *         missing_table is the first required table that does not exist yet
	 *         (fresh install, activator not run); checks is empty in that case.
	 *         error lists any database errors, '' when every query ran.
	 */
	public static function run(): array {
		global $wpdb;

		$accntTable = $wpdb->prefix . 'bsd_strp_accnt';
		$cfgTable   = $wpdb->prefix . 'bsd_strp_connected_id';
		$logTable   = $wpdb->prefix . 'bsd_scsp_transfer_log';

		foreach ( [ $accntTable, $cfgTable, $logTable ] as $tbl ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) );
			if ( $found !== $tbl ) {
				return [ 'missing_table' => $tbl, 'checks' => [] ];
			}
		}

		$checks = [];
		$errors = [];
		// Keep a failing query from printing into the AJAX/CLI output; its message
		// is still captured below.
		$previousSuppress = $wpdb->suppress_errors( true );
		// A failed query returns null, which (int) turns into 0; collect errors
		// so a check that could not run is never reported as clean.
		$count = static function ( string $sql ) use ( $wpdb, &$errors ): int {
			$value = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from $wpdb->prefix; no user input.
			if ( (string) $wpdb->last_error !== '' ) {
				$errors[] = (string) $wpdb->last_error;
			}
			return (int) $value;
		};

		// DI1: orphan transfer_destination rows
		$checks['DI1'] = $count(
			"SELECT COUNT(*) FROM $logTable l
			 LEFT JOIN $accntTable a ON l.transfer_destination = a.bsd_account_id
			 WHERE l.transfer_destination IS NOT NULL
			   AND l.transfer_destination != ''
			   AND a.bsd_account_id IS NULL"
		);

		// DI2: orphan connected_id rows
		$checks['DI2'] = $count(
			"SELECT COUNT(*) FROM $cfgTable c
			 LEFT JOIN $accntTable a ON c.bsd_connected_account_id = a.bsd_account_id
			 WHERE c.bsd_connected_account_id IS NOT NULL
			   AND a.bsd_account_id IS NULL"
		);

		// DI3: untraceable transfer_log rows (both transfer_id and charge_id empty)
		$checks['DI3'] = $count(
			"SELECT COUNT(*) FROM $logTable
			 WHERE (transfer_id IS NULL OR transfer_id = '')
			   AND (charge_id IS NULL OR charge_id = '')"
		);

		// DI4: negative amounts
		$checks['DI4'] = $count( "SELECT COUNT(*) FROM $logTable WHERE transfer_amount < 0" );

		// DI5: invalid stripe_mode
		$checks['DI5'] = $count(
			"SELECT COUNT(*) FROM $logTable
			 WHERE stripe_mode NOT IN ('test', 'live')
				OR stripe_mode IS NULL
				OR stripe_mode = ''"
		);

		$wpdb->suppress_errors( $previousSuppress );

		return [ 'missing_table' => '', 'checks' => $checks, 'error' => implode( '; ', array_unique( $errors ) ) ];
	}
}
