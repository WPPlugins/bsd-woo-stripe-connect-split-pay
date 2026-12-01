<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TransferLogger {

	/**
	 * Per-request, per-site transfer-log schema verdicts.
	 *
	 * A logger instance can survive switch_to_blog() in a multisite request. Binding
	 * the cache to both blog id and the exact database prefix prevents one site's
	 * migration state from authorizing writes on another site's older table.
	 *
	 * @var array<string,bool>
	 */
	private static array $columnExists = array();

	/** Forget transfer-log schema probes after an in-request migration. */
	public static function flushColumnCache(): void {
		self::$columnExists = array();
	}

	/**
	 * @return int|false Insert ID on success, false on failure.
	 */
	public function logTransfer( array $data ) {
		global $wpdb;
		$table = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;

		// 3.8.0 (BUG-1 hardening): recordResult() now stamps product_id, but on an
		// install that upgraded yet has NOT run migration-382 (e.g. the ALTER was
		// blocked by DB privileges, leaving the sentinel unset), the column may not
		// exist. $wpdb->insert with an unknown column FAILS the whole insert, which
		// would lose the transfer-log row for a SUCCESSFUL Stripe transfer — that
		// row both enables the future reversal and feeds retry idempotency, so a
		// dropped row risks a double-pay on the next retry. Strip product_id when
		// the column is absent so the transfer is still logged (it simply degrades
		// to the gross-ratio reversal). The column-presence check is cached per
		// request so this is one cheap query, not one per insert.
		if ( isset( $data['product_id'] ) && ! self::transferLogHasColumn( 'product_id' ) ) {
			unset( $data['product_id'] );
		}

		// 3.8.1 (T-REFUND2): same deploy->migrate guard for ordered_product_id. An
		// install that upgraded but has NOT run migration-385 (ALTER blocked by DB
		// privileges, sentinel unset) lacks the column; a stray key would fail the whole
		// $wpdb->insert and DROP the transfer-log row for a SUCCESSFUL Stripe transfer —
		// losing the reversal basis + retry-idempotency ledger and risking a double-pay.
		// Strip it when absent so the row still inserts and simply degrades to
		// product_id / gross-ratio reversal (byte-identical to pre-3.8.1).
		if ( isset( $data['ordered_product_id'] ) && ! self::transferLogHasColumn( 'ordered_product_id' ) ) {
			unset( $data['ordered_product_id'] );
		}

		// SC-7471: unlike legacy audit columns, this signed association is a
		// prerequisite for safely reversing a line-item refund. Never silently
		// strip it during a deploy->migrate window: fail the durable log write so
		// the already-idempotent transfer remains recoverable, rather than marking
		// an unrefundable sequential transfer complete.
		if ( isset( $data['sequential_contributions'] ) && ! self::transferLogHasColumn( 'sequential_contributions' ) ) {
			return false;
		}

		// 3.8.0 (debt ledger): same deploy→migrate guard for recovered_amount. An
		// install that has not yet run migration-383 lacks the column; stripping it
		// keeps the transfer row insert-able (it simply records no withheld amount).
		if ( isset( $data['recovered_amount'] ) && ! self::transferLogHasColumn( 'recovered_amount' ) ) {
			unset( $data['recovered_amount'] );
		}

		$data = array_merge(
			[
				'integration_source' => 'woocommerce',
				'source_order_id'    => null,
				// 3.7.3 (sc-7168): stripe_mode MUST be populated. The Transfers
				// admin tab queries WHERE stripe_mode = 'test'|'live', so a row
				// with NULL/empty stripe_mode is invisible to merchants. Default
				// to the WC Stripe live/test setting if the caller didn't pass
				// one through (caller-supplied value always wins).
				'stripe_mode'        => self::resolveStripeMode(),
			],
			$data
		);

		$result = $wpdb->insert( $table, $data );

		if ( ! $result ) {
			// 3.7.3 (sc-7168 hardening): silent insert failures are how the
			// "Transfers tab is empty" symptom escaped detection through several
			// releases. Surface the failure so admins can see it in the WC
			// Status > Logs view if anything goes wrong (schema mismatch, FK
			// violation, table corruption, etc.).
			self::safe_wcs_log(
				sprintf(
					'TransferLogger insert FAILED for order_id=%s, transfer_id=%s. wpdb error: %s. Payload: %s',
					$data['wc_order_id'] ?? 'unknown',
					$data['transfer_id'] ?? 'unknown',
					isset( $wpdb->last_error ) ? $wpdb->last_error : '(no last_error)',
					wp_json_encode( $data )
				)
			);

			return false;
		}

		return $wpdb->insert_id;
	}

	/**
	 * Best-effort derivation of the current Stripe mode ('test' or 'live').
	 *
	 * Matches the lookup in
	 * BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\BSD_Split_Pay_Stripe_Connect_Woo_Table_Transfers::get_stripe_mode()
	 * so write-time and read-time agree.
	 *
	 * Order (3.7.4 hotfix — Vanessa / Payment Plugins sites):
	 *   1. Payment Plugins for Stripe WooCommerce (woocommerce_stripe_api_settings)
	 *   2. Official WooCommerce Stripe gateway (woocommerce_stripe_settings)
	 *   3. Default live
	 *
	 * @since 3.7.3
	 */
	public static function resolveStripeMode( ?string $secretKey = null ): string {
		if ( ! function_exists( 'get_option' ) ) {
			return 'live';
		}

		// PT-fix-3.7.5 (security #7): if the caller has the actual secret
		// key that drove the Stripe API call, prefer its prefix as the
		// SOURCE OF TRUTH for mode. This is what Stripe itself uses to
		// route the API call (sk_test_ / rk_test_ → test mode), so the
		// log row is guaranteed to match the actual charge. The old
		// per-gateway-option lookup is retained ONLY as a fallback for
		// callers that legitimately can't supply the key (admin tab
		// filter dropdown, migration scripts, etc.).
		if ( $secretKey !== null && $secretKey !== '' ) {
			if ( strpos( $secretKey, 'sk_test_' ) === 0 || strpos( $secretKey, 'rk_test_' ) === 0 ) {
				return 'test';
			}
			if ( strpos( $secretKey, 'sk_live_' ) === 0 || strpos( $secretKey, 'rk_live_' ) === 0 ) {
				return 'live';
			}
			// fall through to settings-based resolution for unknown prefixes
		}

		// FluentCart: prefer its own settings if FC is the active integration
		// (resolveStripeMode is called from migrations + admin filters that
		// don't know which integration paid the order).
		//
		// 3.8.0 fix: FluentCart does NOT store its Stripe mode in a wp_option named
		// `fluent_cart_stripe_settings` — that lookup never matched on FluentCart
		// 1.3.28. FC keeps its mode in its own settings store, read authoritatively by
		// StripeSettingsBase::getMode() (the same source FCStripeGateway::isTestMode()
		// uses). The dead option lookup meant a FluentCart *test* store fell through to
		// the Payment-Plugins / WC branches below and was mis-reported as `live`, hiding
		// real FC test transfers (test-mode rows) on the Transfers tab. Ask the FC gateway
		// adapter directly — it is the single source of truth for FC's mode and already
		// guards class-existence + exceptions internally.
		if ( defined( 'FLUENTCART_VERSION' ) || function_exists( 'fluentCart' ) ) {
			if ( class_exists( '\\SplitPay\\Integrations\\FluentCart\\Gateways\\FCStripeGateway' ) ) {
				try {
					$fc = new \SplitPay\Integrations\FluentCart\Gateways\FCStripeGateway();
					if ( $fc->isActive() ) {
						return $fc->isTestMode() ? 'test' : 'live';
					}
				} catch ( \Throwable $e ) {
					// fall through to the legacy option read + other gateways below.
				}
			}
			// Legacy fallback (kept for safety if the adapter isn't loadable).
			$fc_settings = get_option( 'fluent_cart_stripe_settings' );
			if ( is_array( $fc_settings ) ) {
				if ( isset( $fc_settings['testmode'] ) && $fc_settings['testmode'] === 'yes' ) {
					return 'test';
				}
				if ( isset( $fc_settings['mode'] ) && $fc_settings['mode'] === 'test' ) {
					return 'test';
				}
			}
		}

		$pp_settings = get_option( 'woocommerce_stripe_api_settings' );
		if ( is_array( $pp_settings ) && ! empty( $pp_settings['mode'] ) ) {
			return ( $pp_settings['mode'] === 'test' ) ? 'test' : 'live';
		}

		$settings = get_option( 'woocommerce_stripe_settings' );
		if ( is_array( $settings ) && isset( $settings['testmode'] ) && $settings['testmode'] === 'yes' ) {
			return 'test';
		}

		return 'live';
	}

	/**
	 * Mirror of the safe_wcs_log() pattern documented in
	 * WooCommerceIntegration::safe_wcs_log() — see that method for the full
	 * fatal-regression context. Inlined so the
	 * Core layer doesn't depend on any one Integration.
	 *
	 * @since 3.7.3
	 */
	private static function safe_wcs_log( string $message ): void {
		// Extensibility (3.7.5): the effective severity/verbosity this logger
		// writes at. Default is 'info', which preserves the historical chain
		// EXACTLY — WC_Stripe_Logger::log() (an info-level entry) with the
		// ::debug() and error_log() fallbacks — so with no callback attached
		// the output is byte-identical to today. A callback may return any other
		// WC_Stripe_Logger severity method name (e.g. 'debug', 'warning',
		// 'error', 'notice') to raise or lower the level the message is recorded
		// at; an unrecognised value harmlessly falls back to the default chain.
		$level = 'info';
		if ( function_exists( 'apply_filters' ) ) {
			$level = (string) apply_filters( 'spp_log_level', $level );
		}

		if ( class_exists( '\WC_Stripe_Logger' ) ) {
			// Non-default level explicitly requested: route to that severity
			// method when WC's logger exposes it. ('info'/'log' keep the
			// canonical default chain below — unchanged behaviour.)
			if ( $level !== 'info' && $level !== 'log'
				&& $level !== '' && method_exists( '\WC_Stripe_Logger', $level ) ) {
				\WC_Stripe_Logger::{$level}( $message );
				return;
			}
			if ( method_exists( '\WC_Stripe_Logger', 'log' ) ) {
				\WC_Stripe_Logger::log( $message );
				return;
			}
			if ( method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( $message );
				return;
			}
		}
		if ( function_exists( 'error_log' ) ) {
			error_log( $message );
		}
	}

	/**
	 * Whether the transfer-log table has a given column, cached for the request.
	 * Used to defend the insert path during the deploy->migrate window (see
	 * logTransfer). 3.8.0.
	 *
	 * @param string $column Column name (fixed literals only — never user input).
	 */
	private static function transferLogHasColumn( string $column ): bool {
		global $wpdb;
		$table = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$scope = $blogId . '|' . (string) $wpdb->prefix . '|' . $column;

		if ( array_key_exists( $scope, self::$columnExists ) ) {
			return self::$columnExists[ $scope ];
		}

		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS
				 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s",
				$table,
				$column
			)
		);

		self::$columnExists[ $scope ] = ( $exists > 0 );
		return self::$columnExists[ $scope ];
	}

	/**
	 * Whether this install can durably associate a sequential global transfer
	 * with its signed per-line contribution map. Checked before provider writes.
	 */
	public function supportsSequentialContributions(): bool {
		return self::transferLogHasColumn( 'transfer_type' )
			&& self::transferLogHasColumn( 'sequential_contributions' );
	}

	/**
	 * Transfers logged for an order id, optionally scoped to one integration.
	 *
	 * IMPORTANT: WooCommerce and FluentCart write their own, independent order-id
	 * sequences into the same wc_order_id column, so ids COLLIDE across platforms
	 * on dual-platform stores. Pass $source ('woocommerce' | 'fluentcart') for any
	 * decision-making read — every in-tree caller does. The null (cross-source)
	 * form is retained only for back-compat with out-of-tree callers and must
	 * never feed a money path.
	 */
	public function getTransfersByOrderId( int $orderId, ?string $source = null ): array {
		global $wpdb;
		$table = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;

		if ( $source !== null ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE wc_order_id = %d AND integration_source = %s ORDER BY id ASC",
					$orderId,
					$source
				),
				ARRAY_A
			) ?: [];
		}

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE wc_order_id = %d ORDER BY id ASC", $orderId ),
			ARRAY_A
		) ?: [];
	}

	/**
	 * Money-path transfer inventory with a complete, canonical database read.
	 *
	 * The legacy reader above deliberately preserves its empty-on-error contract for
	 * third-party callers. Refunds cannot use that contract: an SQL failure must never
	 * look like an order with no transfers, and row order is part of the immutable
	 * reversal manifest. Every successful transfer-log row has a positive primary key;
	 * duplicates or malformed rows are therefore corruption, not skippable input.
	 *
	 * @return array<int,array<string,mixed>>
	 * @throws DeferredMoneyOperationException When the inventory is incomplete.
	 * @since 3.8.4
	 */
	public function getTransfersByOrderIdStrict( int $orderId, string $source ): array {
		global $wpdb;
		$source = strtolower( trim( $source ) );
		if ( $orderId < 1 || ! in_array( $source, array( 'woocommerce', 'fluentcart' ), true )
			|| ! is_object( $wpdb ) || ! isset( $wpdb->prefix )
			|| ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			throw new DeferredMoneyOperationException( 'Split Pay could not safely identify this refund\'s transfer records.' );
		}

		$table = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE wc_order_id = %d AND integration_source = %s ORDER BY id ASC",
				$orderId,
				$source
			),
			ARRAY_A
		);
		if ( ! is_array( $rows )
			|| ( property_exists( $wpdb, 'last_error' ) && trim( (string) $wpdb->last_error ) !== '' ) ) {
			throw new DeferredMoneyOperationException( 'Split Pay could not completely read this refund\'s transfer records.' );
		}

		$seen = array();
		$last = 0;
		foreach ( $rows as $row ) {
			$id = is_array( $row ) && isset( $row['id'] ) && is_numeric( $row['id'] )
				? (int) $row['id']
				: 0;
			if ( $id < 1 || $id <= $last || isset( $seen[ $id ] ) ) {
				throw new DeferredMoneyOperationException( 'Split Pay found malformed or non-canonical transfer records for this refund.' );
			}
			$seen[ $id ] = true;
			$last = $id;
		}
		return $rows;
	}

	public function getTransfersByChargeId( string $chargeId ): array {
		global $wpdb;
		$table = $wpdb->prefix . SPP_TRANSFER_LOG_TABLE;

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE charge_id = %s", $chargeId ),
			ARRAY_A
		) ?: [];
	}
}
