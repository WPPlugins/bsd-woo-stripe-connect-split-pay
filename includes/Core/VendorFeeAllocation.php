<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exact, deterministic allocation of a charge's Stripe fee across WooCommerce
 * connected-account transfer legs.
 *
 * This class owns the opt-in/cutover gates and pure fee allocation. Its only
 * persistence primitive is the site option cutover; TransferEngine owns every
 * order/provider side effect and supplies verified BalanceTransaction evidence.
 */
final class VendorFeeAllocation {

	public const OPTION = 'spp_vendor_fee_allocation_enabled';
	public const CUTOVER_OPTION = 'spp_vendor_fee_allocation_cutover_v1';
	public const LEGACY_MIGRATION_SCOPE_OPTION = 'spp_vendor_fee_allocation_legacy_scope_v1';
	public const ORDER_ELIGIBILITY_META = '_spp_vendor_fee_allocation_eligibility_v1';
	public const VERSION = '1';

	private const MONEY_SIGNING_KEY_OPTION = 'spp_money_operation_signing_key_v1';
	private const LEGACY_SCOPE_SIGNATURE_DOMAIN = 'spp-vendor-fee-allocation-legacy-scope-v1';
	private const ORDER_ELIGIBILITY_SIGNATURE_DOMAIN = 'spp-vendor-fee-allocation-eligibility-v1';

	/** The feature is active only for the literal persisted opt-in value. */
	public static function isEnabled(): bool {
		return function_exists( 'get_option' )
			&& get_option( self::OPTION, '0' ) === '1';
	}

	/**
	 * Whether core may claim a brand-new order for this PRO-only feature.
	 *
	 * A saved owner/snapshot is intentionally not checked here: once an order has
	 * durably entered the fee-allocation path it must replay that exact decision
	 * even if the setting is later disabled or the license subsequently lapses.
	 */
	public static function mayClaimNewOrder(): bool {
		if ( ! self::isEnabled() ) {
			return false;
		}
		$freemius = '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs';
		if ( ! function_exists( $freemius ) ) {
			return false;
		}
		try {
			$sdk = $freemius();
			return is_object( $sdk )
				&& (bool) $sdk->is__premium_only()
				&& (bool) $sdk->can_use_premium_code();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Read the immutable activation boundary for the current enabled period.
	 *
	 * Missing or malformed state fails closed: no ownerless order may enter the
	 * fee-allocation path until the enabling transition has been durably recorded.
	 */
	public static function cutoverTimestamp(): int {
		if ( ! function_exists( 'get_option' ) ) {
			return 0;
		}
		$raw = get_option( self::CUTOVER_OPTION, '' );
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : 0;
		}
		if ( ! is_string( $raw ) || preg_match( '/^[1-9][0-9]*$/D', $raw ) !== 1 ) {
			return 0;
		}
		$value = (int) $raw;
		return $value > 0 && (string) $value === $raw ? $value : 0;
	}

	/**
	 * Durably record the boundary for an enabled period and verify exact readback.
	 *
	 * The first enabled load uses the add-only path. An explicit off-to-on
	 * transition passes $replace=true so orders created while the feature was off
	 * can never be retrofitted. Replacement is monotonic even if the wall clock
	 * moves backwards or two transitions occur in the same second.
	 */
	public static function recordCutover( bool $replace = false, ?int $timestamp = null ): int {
		if ( ! function_exists( 'get_option' ) ) {
			return 0;
		}
		$existing = self::cutoverTimestamp();
		if ( ! $replace && $existing > 0 ) {
			return $existing;
		}
		$candidate = $timestamp ?? time();
		if ( $candidate < 1 ) {
			return 0;
		}
		if ( $replace && $existing >= $candidate ) {
			if ( $existing === PHP_INT_MAX ) {
				return 0;
			}
			$candidate = $existing + 1;
		}
		$encoded = (string) $candidate;

		if ( $replace ) {
			if ( ! function_exists( 'update_option' ) ) {
				return 0;
			}
			update_option( self::CUTOVER_OPTION, $encoded, false );
			return self::cutoverTimestamp() === $candidate ? $candidate : 0;
		}

		if ( ! function_exists( 'add_option' ) ) {
			return 0;
		}
		$added = add_option( self::CUTOVER_OPTION, $encoded, '', 'no' );
		$fresh = self::cutoverTimestamp();
		if ( $added ) {
			return $fresh === $candidate ? $candidate : 0;
		}
		// Another request may have won the atomic add. Its positive boundary is
		// authoritative; an existing malformed value remains a hard failure.
		return $fresh;
	}

	/**
	 * Sign one Woo order at creation time for the currently enabled period.
	 *
	 * A later core version may trust only this marker, never creation time alone.
	 * Therefore an order created while an older core is temporarily installed
	 * cannot become fee-adjusted merely because the site later upgrades again.
	 *
	 * @param int   $orderId Woo order id supplied by woocommerce_new_order.
	 * @param mixed $order   Optional Woo order object supplied by modern Woo.
	 */
	public static function markWooOrderEligible( int $orderId, $order = null ): bool {
		if ( $orderId < 1 || ! self::mayClaimNewOrder() ) {
			return false;
		}
		if ( ! is_object( $order ) ) {
			if ( ! function_exists( 'wc_get_order' ) ) {
				return false;
			}
			try {
				$order = wc_get_order( $orderId );
			} catch ( \Throwable $error ) {
				return false;
			}
		}
		$cutover = self::cutoverTimestamp();
		$created = self::orderCreatedTimestamp( $order );
		if ( self::orderId( $order ) !== $orderId || $cutover < 1 || $created <= $cutover ) {
			return false;
		}

		$record = array(
			'v' => 1,
			'created_at' => $created,
			'order_id' => $orderId,
			'integration' => 'woocommerce',
			'cutover_timestamp' => $cutover,
			'signature' => '',
		);
		$record['signature'] = self::orderEligibilitySignature( $record, true );
		if ( $record['signature'] === '' ) {
			return false;
		}

		$state = self::orderEligibilityState( $order );
		if ( $state['present'] ) {
			return $state['record'] !== null
				&& self::sameOrderEligibilityRecord( $record, $state['record'] );
		}
		$encoded = self::canonicalJson( $record );
		if ( $encoded === '' || ! self::writeOrderMetaAddOnly( $order, self::ORDER_ELIGIBILITY_META, $encoded ) ) {
			return false;
		}
		$fresh = self::orderEligibilityState( $order );
		return $fresh['record'] !== null
			&& self::sameOrderEligibilityRecord( $record, $fresh['record'] );
	}

	/** Extract an exact Woo order creation timestamp without guessing. */
	private static function orderCreatedTimestamp( $order ): int {
		try {
			if ( is_object( $order ) && method_exists( $order, 'getCreatedTimestamp' ) ) {
				$created = $order->getCreatedTimestamp();
				return is_int( $created ) && $created > 0 ? $created : 0;
			}
			if ( is_object( $order ) && method_exists( $order, 'get_date_created' ) ) {
				$date = $order->get_date_created();
				if ( $date instanceof \DateTimeInterface ) {
					$created = $date->getTimestamp();
					return is_int( $created ) && $created > 0 ? $created : 0;
				}
			}
		} catch ( \Throwable $error ) {
			return 0;
		}
		return 0;
	}

	/** Exact positive order id without coercing an unrelated object. */
	private static function orderId( $order ): int {
		try {
			if ( is_object( $order ) && method_exists( $order, 'getOrderId' ) ) {
				$id = $order->getOrderId();
				return is_int( $id ) && $id > 0 ? $id : 0;
			}
			if ( is_object( $order ) && method_exists( $order, 'get_id' ) ) {
				$id = $order->get_id();
				return is_int( $id ) && $id > 0 ? $id : 0;
			}
		} catch ( \Throwable $error ) {
			return 0;
		}
		return 0;
	}

	/**
	 * Whether core may claim this exact ownerless Woo order.
	 *
	 * Strictly-greater-than is intentional: Woo timestamps have one-second
	 * precision, so an order sharing the enabling second cannot be proven to have
	 * been created after the opt-in and remains on legacy economics.
	 */
	/** @return array{claim:bool,legacy_scope:array<string,mixed>|null,blocked:bool} */
	public static function claimContextForOrder( $order ): array {
		$cutover = self::cutoverTimestamp();
		$created = self::orderCreatedTimestamp( $order );
		if ( $created < 1 ) {
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => false );
		}
		$mayClaimNewOrder = self::mayClaimNewOrder();
		$scopeState = self::legacyMigrationScopeState();
		if ( $scopeState['present'] && $scopeState['scope'] === null ) {
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => true );
		}
		if ( $mayClaimNewOrder && $cutover > 0 && $created > $cutover ) {
			$eligibility = self::orderEligibilityState( $order );
			if ( $eligibility['present'] && $eligibility['record'] === null ) {
				return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => true );
			}
			if ( $eligibility['record'] !== null
				&& (int) $eligibility['record']['cutover_timestamp'] === $cutover
				&& (int) $eligibility['record']['created_at'] === $created
				&& (int) $eligibility['record']['order_id'] === self::orderId( $order ) ) {
				return array( 'claim' => true, 'legacy_scope' => null, 'blocked' => false );
			}
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => false );
		}
		if ( $scopeState['present'] ) {
			// Once an immutable migration policy exists it is the only authority for
			// legacy orders. Invalid state or an order mismatch may never fall back to
			// a mutable compatibility callback.
			$authenticatedScope = $scopeState['scope'];
			if ( $created > (int) $authenticatedScope['cutover_timestamp'] ) {
				// The signed scope proves only its exact pre-cutover population. It must
				// not let a later ownerless order bypass quarantine while the current
				// enabled period has no readable activation boundary.
				return array(
					'claim' => false,
					'legacy_scope' => null,
					'blocked' => $mayClaimNewOrder && $cutover < 1,
				);
			}
			$containsTarget = self::orderContainsLegacyScopeProduct( $order, $authenticatedScope );
			if ( $containsTarget !== true ) {
				return array(
					'claim' => false,
					'legacy_scope' => null,
					'blocked' => ( $mayClaimNewOrder && $cutover < 1 ) || $containsTarget === null,
				);
			}
			$scope = self::legacyMigrationScopeForOrder( $order, $authenticatedScope );
			return array(
				'claim' => $scope !== null,
				'legacy_scope' => $scope,
				'blocked' => $scope === null,
			);
		}
		// A literal, entitled opt-in with no verified activation boundary is an
		// incomplete money-policy transition, not permission to fall back silently
		// to the legacy gross transfer. Bootstrap keeps retrying the add-only write;
		// until it succeeds, stop before provider work. A signed legacy scope above
		// and an already-owned order in TransferEngine remain exact exceptions.
		if ( $mayClaimNewOrder && $cutover < 1 ) {
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => true );
		}
		if ( ! $mayClaimNewOrder || $cutover < 1 ) {
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => false );
		}
		if ( ! function_exists( 'apply_filters' ) ) {
			return array( 'claim' => false, 'legacy_scope' => null, 'blocked' => false );
		}
		/**
		 * Permit a compatibility bridge to claim one provably legacy order after an
		 * upgrade boundary. Default false preserves every existing site's behavior;
		 * the normal option, Premium entitlement, strict freshness inventory, signed
		 * owner and final provider-zero proof still apply before any money operation.
		 *
		 * @since 3.8.4
		 * @param bool  $claim   Whether this exact pre-cutover order may enter core.
		 * @param mixed $order   Woo order or core Woo order adapter.
		 * @param int   $cutover Current immutable enabled-period boundary.
		 */
		$claim = apply_filters(
			'spp_core_vendor_fee_allocation_claim_legacy_order',
			false,
			$order,
			$cutover
		) === true;
		return array( 'claim' => $claim, 'legacy_scope' => null, 'blocked' => false );
	}

	/** Whether core may claim this exact ownerless Woo order. */
	public static function mayClaimOrder( $order ): bool {
		$context = self::claimContextForOrder( $order );
		return $context['claim'] === true;
	}

	/**
	 * Install one immutable, site-scoped compatibility policy using the existing
	 * durable money-proof key. Conflicting or malformed state is never replaced.
	 *
	 * @param array<string,mixed> $criteria Exact unsigned v1 criteria.
	 */
	public static function installLegacyMigrationScope( array $criteria ): bool {
		if ( ! function_exists( 'get_option' )
			|| ! self::legacyMigrationScopeCriteriaValid( $criteria )
			|| (int) $criteria['cutover_timestamp'] !== self::cutoverTimestamp() ) {
			return false;
		}
		$signature = self::legacyMigrationScopeSignature( $criteria );
		if ( $signature === '' ) {
			return false;
		}
		$record = $criteria;
		$record['signature'] = $signature;

		$missing = new \stdClass();
		$current = get_option( self::LEGACY_MIGRATION_SCOPE_OPTION, $missing );
		if ( $current !== $missing ) {
			return self::sameLegacyMigrationScope( $record, $current );
		}
		if ( ! function_exists( 'add_option' ) ) {
			return false;
		}
		$added = add_option( self::LEGACY_MIGRATION_SCOPE_OPTION, $record, '', 'no' );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::LEGACY_MIGRATION_SCOPE_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$stored = get_option( self::LEGACY_MIGRATION_SCOPE_OPTION, $missing );
		return ( $added || $stored !== $missing )
			&& self::sameLegacyMigrationScope( $record, $stored );
	}

	/** Return the one authenticated site scope, or null for absent/invalid state. */
	public static function legacyMigrationScope(): ?array {
		$state = self::legacyMigrationScopeState();
		return $state['scope'];
	}

	/** @return array{present:bool,scope:array<string,mixed>|null} */
	private static function legacyMigrationScopeState(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return array( 'present' => false, 'scope' => null );
		}
		$missing = new \stdClass();
		$record = get_option( self::LEGACY_MIGRATION_SCOPE_OPTION, $missing );
		if ( $record === $missing ) {
			return array( 'present' => false, 'scope' => null );
		}
		return array(
			'present' => true,
			'scope' => is_array( $record ) && self::legacyMigrationScopeRecordValid( $record )
				? $record
				: null,
		);
	}

	/** @return array{present:bool,record:array<string,mixed>|null} */
	private static function orderEligibilityState( $order ): array {
		$values = self::readOrderMetaValues( $order, self::ORDER_ELIGIBILITY_META );
		if ( $values === null ) {
			return array( 'present' => true, 'record' => null );
		}
		if ( empty( $values ) ) {
			return array( 'present' => false, 'record' => null );
		}
		if ( count( $values ) !== 1 ) {
			return array( 'present' => true, 'record' => null );
		}
		$record = array_values( $values )[0];
		if ( is_string( $record ) ) {
			$decoded = json_decode( $record, true );
			if ( ! is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
				return array( 'present' => true, 'record' => null );
			}
			$record = $decoded;
		}
		return array(
			'present' => true,
			'record' => is_array( $record ) && self::orderEligibilityRecordValid( $record )
				? $record
				: null,
		);
	}

	/** @return array<int,mixed>|null Null means the read itself was uncertain. */
	private static function readOrderMetaValues( $order, string $key ): ?array {
		try {
			if ( is_object( $order ) && method_exists( $order, 'getOrderMetaValuesFresh' ) ) {
				$rawValues = $order->getOrderMetaValuesFresh( $key );
				if ( ! is_array( $rawValues ) ) {
					return null;
				}
			} elseif ( is_object( $order ) && method_exists( $order, 'getOrderMetaFresh' ) ) {
				$value = $order->getOrderMetaFresh( $key );
				$rawValues = in_array( $value, array( '', null ), true ) ? array() : array( $value );
			} else {
				if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
					return null;
				}
				if ( method_exists( $order, 'read_meta_data' ) ) {
					$order->read_meta_data( true );
				}
				$rawValues = $order->get_meta( $key, false, 'edit' );
				if ( ! is_array( $rawValues ) ) {
					return null;
				}
			}
			$values = array();
			foreach ( $rawValues as $raw ) {
				if ( is_object( $raw ) && method_exists( $raw, 'get_data' ) ) {
					$data = $raw->get_data();
					if ( ! is_array( $data ) || (string) ( $data['key'] ?? '' ) !== $key
						|| ! array_key_exists( 'value', $data ) ) {
						return null;
					}
					$raw = $data['value'];
				}
				$values[] = $raw;
			}
			return $values;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function writeOrderMetaAddOnly( $order, string $key, string $encoded ): bool {
		try {
			if ( is_object( $order ) && method_exists( $order, 'setOrderMeta' ) ) {
				$order->setOrderMeta( $key, $encoded );
				return true;
			}
			if ( ! is_object( $order ) || ! method_exists( $order, 'add_meta_data' ) ) {
				return false;
			}
			$order->add_meta_data( $key, $encoded, true );
			if ( method_exists( $order, 'save_meta_data' ) ) {
				$order->save_meta_data();
			} elseif ( method_exists( $order, 'save' ) ) {
				$order->save();
			} else {
				return false;
			}
			return true;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private static function orderEligibilityRecordValid( array $record ): bool {
		if ( ! self::hasExactKeys(
			$record,
			array( 'v', 'created_at', 'order_id', 'integration', 'cutover_timestamp', 'signature' )
		) || ! is_int( $record['v'] ) || $record['v'] !== 1
			|| ! is_int( $record['created_at'] ) || $record['created_at'] < 1
			|| ! is_int( $record['order_id'] ) || $record['order_id'] < 1
			|| ! is_string( $record['integration'] ) || $record['integration'] !== 'woocommerce'
			|| ! is_int( $record['cutover_timestamp'] ) || $record['cutover_timestamp'] < 1
			|| ! is_string( $record['signature'] )
			|| preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
			return false;
		}
		$signature = $record['signature'];
		$expected = self::orderEligibilitySignature( $record, false );
		return $expected !== '' && hash_equals( $expected, $signature );
	}

	private static function orderEligibilitySignature( array $record, bool $createKey ): string {
		unset( $record['signature'] );
		$encoded = self::canonicalJson( $record );
		$key = $createKey ? self::durableMoneySigningKey() : self::existingMoneySigningKey();
		if ( $encoded === '' || $key === '' || ! is_int( $record['order_id'] ?? null ) ) {
			return '';
		}
		return hash_hmac(
			'sha256',
			'v1|' . self::ORDER_ELIGIBILITY_SIGNATURE_DOMAIN . '|'
				. $record['order_id'] . '|' . $encoded,
			$key
		);
	}

	private static function sameOrderEligibilityRecord( array $left, array $right ): bool {
		if ( ! self::orderEligibilityRecordValid( $left ) || ! self::orderEligibilityRecordValid( $right ) ) {
			return false;
		}
		$leftJson = self::canonicalJson( $left );
		$rightJson = self::canonicalJson( $right );
		return $leftJson !== '' && $rightJson !== '' && hash_equals( $leftJson, $rightJson );
	}

	/**
	 * Match only cheap, provider-free order facts before core takes ownership.
	 * The complete transfer manifest is verified separately immediately before
	 * owner persistence.
	 */
	public static function legacyMigrationScopeForOrder( $order, ?array $authenticatedScope = null ): ?array {
		$scope = $authenticatedScope ?? self::legacyMigrationScope();
		if ( $scope === null
			|| ! self::legacyMigrationScopeRecordValid( $scope )
			|| self::orderCreatedTimestamp( $order ) > (int) $scope['cutover_timestamp']
			|| self::orderCreatedTimestamp( $order ) < 1
			|| ! self::legacyScopeOrderFieldMatches( $order, 'gateway', (string) $scope['gateway'] )
			|| ! self::legacyScopeOrderFieldMatches( $order, 'currency', (string) $scope['currency'] ) ) {
			return null;
		}

		if ( $scope['require_zero_shipping'] === true ) {
			try {
				$shipping = method_exists( $order, 'getShippingTotal' )
					? $order->getShippingTotal()
					: ( method_exists( $order, 'get_shipping_total' ) ? $order->get_shipping_total() : null );
				if ( ! is_numeric( $shipping )
					|| CurrencyHelper::toStripeAmount( (float) $shipping, (string) $scope['currency'] ) !== 0 ) {
					return null;
				}
			} catch ( \Throwable $error ) {
				return null;
			}
		}

		return self::orderContainsLegacyScopeProduct( $order, $scope ) === true ? $scope : null;
	}

	/** True/false for a complete read; null when product membership is unreadable. */
	private static function orderContainsLegacyScopeProduct( $order, array $scope ): ?bool {
		try {
			$items = method_exists( $order, 'getItems' )
				? $order->getItems()
				: ( method_exists( $order, 'get_items' ) ? $order->get_items() : null );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( ! is_array( $items ) || empty( $items ) || count( $items ) > 1000 ) {
			return null;
		}
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				return null;
			}
			$productId = isset( $item->product_id )
				? (int) $item->product_id
				: ( method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0 );
			$orderedId = isset( $item->ordered_product_id )
				? (int) $item->ordered_product_id
				: ( method_exists( $item, 'get_variation_id' ) && (int) $item->get_variation_id() > 0
					? (int) $item->get_variation_id()
					: $productId );
			if ( $productId < 1 || $orderedId < 1 ) {
				return null;
			}
			if ( $productId === (int) $scope['product_id']
				&& $orderedId === (int) $scope['ordered_product_id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Authenticate the current scope and bind it to the complete request-local
	 * manifest immediately before the order owner is persisted.
	 *
	 * @param array<string,mixed> $scope
	 * @param array<int,array<string,mixed>> $manifestEntries
	 * @param array{legs:array<int,array<string,int|string>>,total_gross:int} $preparedPlan
	 * @param array<string,int|string> $balanceEvidence
	 */
	public static function legacyMigrationScopeMatchesManifest(
		array $scope,
		$order,
		string $gateway,
		string $stripeMode,
		string $integration,
		array $manifestEntries,
		array $preparedPlan,
		array $balanceEvidence
	): bool {
		$current = self::legacyMigrationScopeForOrder( $order );
		if ( $current === null || ! self::sameLegacyMigrationScope( $scope, $current )
			|| ! hash_equals( (string) $scope['gateway'], $gateway )
			|| ! hash_equals( (string) $scope['stripe_mode'], $stripeMode )
			|| ! hash_equals( (string) $scope['integration'], $integration )
			|| ! isset( $balanceEvidence['amount_minor'], $balanceEvidence['currency'] )
			|| ! is_int( $balanceEvidence['amount_minor'] ) || $balanceEvidence['amount_minor'] < 1
			|| ! is_string( $balanceEvidence['currency'] )
			|| ! hash_equals( (string) $scope['currency'], strtolower( $balanceEvidence['currency'] ) )
			|| empty( $manifestEntries ) || count( $manifestEntries ) > 250 ) {
			return false;
		}

		$active = array();
		$productSubtotalCount = 0;
		foreach ( array_values( $manifestEntries ) as $entry ) {
			if ( ! is_array( $entry )
				|| ! isset( $entry['_vendor_fee_scope_kind'], $entry['_vendor_fee_active'] )
				|| ! is_string( $entry['_vendor_fee_scope_kind'] )
				|| ! is_int( $entry['_vendor_fee_active'] )
				|| ! in_array( $entry['_vendor_fee_active'], array( 0, 1 ), true ) ) {
				return false;
			}
			$kind = $entry['_vendor_fee_scope_kind'];
			if ( $kind === 'product-subtotal' ) {
				++$productSubtotalCount;
			}
			if ( $scope['require_no_product_extras'] === true && $kind === 'product-extra' ) {
				return false;
			}
			if ( $scope['require_zero_shipping'] === true && $kind === 'product-shipping' ) {
				return false;
			}
			if ( $entry['_vendor_fee_active'] !== 1 ) {
				continue;
			}
			if ( $scope['require_no_global_transfers'] === true
				&& in_array( $kind, array( 'global-subtotal', 'global-shipping' ), true ) ) {
				return false;
			}
			if ( $scope['require_zero_shipping'] === true && $kind === 'global-shipping' ) {
				return false;
			}
			$active[] = $entry;
		}
		if ( $productSubtotalCount !== 1 || count( $active ) !== 1 || ! isset( $preparedPlan['legs'] )
			|| ! is_array( $preparedPlan['legs'] ) || count( $preparedPlan['legs'] ) !== 1 ) {
			return false;
		}
		$entry = $active[0];
		$leg = array_values( $preparedPlan['legs'] )[0];
		if ( ! is_array( $leg )
			|| ! is_int( $preparedPlan['total_gross'] ?? null )
			|| (int) $preparedPlan['total_gross'] !== (int) ( $leg['gross_minor'] ?? -1 )
			|| (string) ( $entry['_vendor_fee_scope_kind'] ?? '' ) !== 'product-subtotal'
			|| (int) ( $entry['_vendor_fee_scope_product_id'] ?? 0 ) !== (int) $scope['product_id']
			|| (int) ( $entry['_vendor_fee_scope_ordered_product_id'] ?? 0 ) !== (int) $scope['ordered_product_id']
			|| ! hash_equals( (string) $scope['destination'], (string) ( $entry['_vendor_fee_destination'] ?? '' ) )
			|| ! hash_equals( (string) $scope['transfer_type'], (string) ( $entry['_vendor_fee_scope_type'] ?? '' ) )
			|| self::percentageMillionths( $entry['_vendor_fee_scope_entered_value'] ?? null )
				!== (int) $scope['transfer_percentage_millionths']
			|| ! isset( $entry['leg_id'], $entry['_vendor_fee_gross_minor'] )
			|| ! is_string( $entry['leg_id'] ) || ! is_int( $entry['_vendor_fee_gross_minor'] )
			|| ! hash_equals( (string) $entry['leg_id'], (string) ( $leg['leg_id'] ?? '' ) )
			|| ! hash_equals( (string) $scope['destination'], (string) ( $leg['destination'] ?? '' ) )
			|| (int) $entry['_vendor_fee_gross_minor'] !== (int) ( $leg['gross_minor'] ?? -1 ) ) {
			return false;
		}
		$expectedGross = self::percentageAmountMinor(
			$balanceEvidence['amount_minor'],
			(int) $scope['transfer_percentage_millionths']
		);
		if ( $expectedGross < 1 || $expectedGross !== (int) $entry['_vendor_fee_gross_minor'] ) {
			return false;
		}
		if ( $scope['require_zero_vendor_debt'] === true ) {
			try {
				if ( VendorDebtLedger::isEnabled()
					&& VendorDebtLedger::outstandingFor(
						(string) $scope['destination'],
						(string) $scope['stripe_mode'],
						(string) $scope['currency']
					) > 0 ) {
					return false;
				}
			} catch ( \Throwable $error ) {
				return false;
			}
		}
		return true;
	}

	private static function legacyScopeOrderFieldMatches( $order, string $field, string $expected ): bool {
		try {
			if ( $field === 'gateway' ) {
				$actual = method_exists( $order, 'getPaymentMethod' )
					? $order->getPaymentMethod()
					: ( method_exists( $order, 'get_payment_method' ) ? $order->get_payment_method() : null );
			} else {
				$actual = method_exists( $order, 'getCurrency' )
					? $order->getCurrency()
					: ( method_exists( $order, 'get_currency' ) ? $order->get_currency() : null );
			}
		} catch ( \Throwable $error ) {
			return false;
		}
		return is_string( $actual ) && hash_equals( $expected, strtolower( trim( $actual ) ) );
	}

	private static function legacyMigrationScopeCriteriaValid( array $criteria ): bool {
		$keys = array(
			'v', 'created_at', 'integration', 'cutover_timestamp', 'gateway',
			'stripe_mode', 'currency', 'product_id', 'ordered_product_id',
			'destination', 'transfer_type', 'transfer_percentage_millionths',
			'require_zero_shipping', 'require_no_product_extras',
			'require_no_global_transfers', 'require_zero_vendor_debt',
		);
		if ( ! self::hasExactKeys( $criteria, $keys ) ) {
			return false;
		}
		return is_int( $criteria['v'] ) && $criteria['v'] === 1
			&& is_int( $criteria['created_at'] ) && $criteria['created_at'] > 0
			&& is_string( $criteria['integration'] ) && $criteria['integration'] === 'woocommerce'
			&& is_int( $criteria['cutover_timestamp'] ) && $criteria['cutover_timestamp'] > 0
			&& is_string( $criteria['gateway'] ) && preg_match( '/^[a-z0-9_-]{1,64}$/D', $criteria['gateway'] ) === 1
			&& is_string( $criteria['stripe_mode'] ) && in_array( $criteria['stripe_mode'], array( 'test', 'live' ), true )
			&& is_string( $criteria['currency'] ) && preg_match( '/^[a-z]{3}$/D', $criteria['currency'] ) === 1
			&& is_int( $criteria['product_id'] ) && $criteria['product_id'] > 0
			&& is_int( $criteria['ordered_product_id'] ) && $criteria['ordered_product_id'] > 0
			&& is_string( $criteria['destination'] )
			&& preg_match( '/^acct_[A-Za-z0-9]+$/D', $criteria['destination'] ) === 1
			&& is_string( $criteria['transfer_type'] ) && $criteria['transfer_type'] === 'percentage'
			&& is_int( $criteria['transfer_percentage_millionths'] )
			&& $criteria['transfer_percentage_millionths'] > 0
			&& $criteria['transfer_percentage_millionths'] <= 100000000
			&& is_bool( $criteria['require_zero_shipping'] )
			&& is_bool( $criteria['require_no_product_extras'] )
			&& is_bool( $criteria['require_no_global_transfers'] )
			&& is_bool( $criteria['require_zero_vendor_debt'] );
	}

	private static function legacyMigrationScopeRecordValid( array $record ): bool {
		if ( ! array_key_exists( 'signature', $record ) || ! is_string( $record['signature'] )
			|| preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
			return false;
		}
		$signature = $record['signature'];
		unset( $record['signature'] );
		return self::legacyMigrationScopeCriteriaValid( $record )
			&& ( $expected = self::legacyMigrationScopeSignature( $record ) ) !== ''
			&& hash_equals( $expected, $signature );
	}

	private static function legacyMigrationScopeSignature( array $criteria ): string {
		$key = self::existingMoneySigningKey();
		$encoded = self::canonicalJson( $criteria );
		if ( $key === '' || $encoded === '' ) {
			return '';
		}
		return hash_hmac(
			'sha256',
			'v1|' . self::LEGACY_SCOPE_SIGNATURE_DOMAIN . '|' . $encoded,
			$key
		);
	}

	private static function existingMoneySigningKey(): string {
		if ( ! function_exists( 'get_option' ) ) {
			return '';
		}
		$key = get_option( self::MONEY_SIGNING_KEY_OPTION, null );
		return is_string( $key ) && preg_match( '/^[a-f0-9]{64}$/D', $key ) === 1 ? $key : '';
	}

	/** Read or atomically create the same site-scoped key used by core money proofs. */
	private static function durableMoneySigningKey(): string {
		$key = self::existingMoneySigningKey();
		if ( $key !== '' ) {
			return $key;
		}
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) ) {
			return '';
		}
		$missing = new \stdClass();
		$stored = get_option( self::MONEY_SIGNING_KEY_OPTION, $missing );
		if ( $stored !== $missing ) {
			// Never replace malformed state: existing financial records may depend on
			// the bytes that should have been here.
			return '';
		}
		try {
			$candidate = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $error ) {
			return '';
		}
		$added = add_option( self::MONEY_SIGNING_KEY_OPTION, $candidate, '', 'no' );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::MONEY_SIGNING_KEY_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$readback = get_option( self::MONEY_SIGNING_KEY_OPTION, $missing );
		if ( ! is_string( $readback ) || preg_match( '/^[a-f0-9]{64}$/D', $readback ) !== 1
			|| ( $added && ! hash_equals( $candidate, $readback ) ) ) {
			return '';
		}
		return $readback;
	}

	private static function sameLegacyMigrationScope( $left, $right ): bool {
		if ( ! is_array( $left ) || ! is_array( $right )
			|| ! self::legacyMigrationScopeRecordValid( $left )
			|| ! self::legacyMigrationScopeRecordValid( $right ) ) {
			return false;
		}
		$leftJson = self::canonicalJson( $left );
		$rightJson = self::canonicalJson( $right );
		return $leftJson !== '' && $rightJson !== '' && hash_equals( $leftJson, $rightJson );
	}

	private static function canonicalJson( array $value ): string {
		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( self::canonicalize( $value ) )
			: json_encode( self::canonicalize( $value ) );
		return is_string( $encoded ) ? $encoded : '';
	}

	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$isList = empty( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $isList ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}
		return $value;
	}

	private static function hasExactKeys( array $value, array $expected ): bool {
		$actual = array_keys( $value );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected;
	}

	private static function percentageMillionths( $value ): int {
		if ( ! is_string( $value ) || preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value ) !== 1 ) {
			return 0;
		}
		$percentage = (float) $value;
		if ( ! is_finite( $percentage ) || $percentage <= 0.0 || $percentage > 100.0 ) {
			return 0;
		}
		$millionths = (int) round( $percentage * 1000000, 0, PHP_ROUND_HALF_UP );
		return $millionths > 0 && $millionths <= 100000000 ? $millionths : 0;
	}

	private static function percentageAmountMinor( int $amountMinor, int $percentageMillionths ): int {
		$denominator = 100000000;
		if ( $amountMinor < 1 || $percentageMillionths < 1 || $percentageMillionths > $denominator ) {
			return 0;
		}
		$whole = intdiv( $amountMinor, $denominator );
		$remainder = $amountMinor % $denominator;
		$base = $whole * $percentageMillionths;
		$fraction = intdiv(
			( $remainder * $percentageMillionths ) + intdiv( $denominator, 2 ),
			$denominator
		);
		return $base <= PHP_INT_MAX - $fraction ? $base + $fraction : 0;
	}

	/**
	 * Normalize and authenticate the BalanceTransaction used as fee evidence.
	 *
	 * @param mixed $balanceTransaction Stripe object or an equivalent test double.
	 * @return array<string,int|string>|null
	 */
	public static function balanceTransactionEvidence(
		$balanceTransaction,
		string $expectedBalanceTransactionId,
		string $expectedChargeId
	): ?array {
		$id       = trim( (string) self::field( $balanceTransaction, 'id' ) );
		$type     = trim( (string) self::field( $balanceTransaction, 'type' ) );
		$currency = strtolower( trim( (string) self::field( $balanceTransaction, 'currency' ) ) );
		$source   = self::field( $balanceTransaction, 'source' );
		if ( is_object( $source ) || is_array( $source ) ) {
			$source = self::field( $source, 'id' );
		}
		$source  = trim( (string) $source );
		$amount  = self::field( $balanceTransaction, 'amount' );
		$fee     = self::field( $balanceTransaction, 'fee' );
		$net     = self::field( $balanceTransaction, 'net' );
		$created = self::field( $balanceTransaction, 'created' );

		if ( $id === '' || ! hash_equals( $expectedBalanceTransactionId, $id )
			|| preg_match( '/^txn_[A-Za-z0-9]+$/D', $id ) !== 1
			|| $type !== 'charge'
			|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
			|| $source === '' || ! hash_equals( $expectedChargeId, $source )
			|| ! is_int( $amount ) || ! is_int( $fee ) || ! is_int( $net ) || ! is_int( $created )
			|| $amount < 1 || $fee < 0 || $fee > $amount || $net !== $amount - $fee || $created < 1 ) {
			return null;
		}

		return array(
			'balance_transaction_id' => $id,
			'charge_id'              => $source,
			'currency'               => $currency,
			'amount_minor'           => $amount,
			'fee_minor'              => $fee,
			'net_minor'              => $net,
			'created'                => $created,
		);
	}

	/**
	 * Allocate an exact fee across transfer legs using capped largest remainder.
	 * Every leg retains at least its runtime minimum transfer amount and the
	 * allocated shares conserve the exact fee. Ties are stable by plan position,
	 * then immutable leg id. Callers that omit minimum_minor retain the historic
	 * one-minor-unit floor.
	 *
	 * @param array<int,array{leg_id:string,position:int,destination:string,gross_minor:int,minimum_minor?:int}> $legs
	 * @return array<int,array{leg_id:string,position:int,destination:string,gross_minor:int,minimum_minor:int,fee_minor:int,net_minor:int}>
	 */
	public static function allocate( int $feeMinor, array $legs ): array {
		if ( $feeMinor < 0 || count( $legs ) > 250 ) {
			throw new \InvalidArgumentException( 'Invalid Stripe fee allocation input.' );
		}
		if ( empty( $legs ) ) {
			return array();
		}

		$rows          = array();
		$seenLegs      = array();
		$seenPositions = array();
		$totalCapacity = 0;
		foreach ( array_values( $legs ) as $leg ) {
			if ( ! is_array( $leg )
				|| ! isset( $leg['leg_id'], $leg['position'], $leg['destination'], $leg['gross_minor'] )
				|| ! is_string( $leg['leg_id'] )
				|| preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $leg['leg_id'] ) !== 1
				|| ! is_int( $leg['position'] ) || $leg['position'] < 0
				|| ! is_string( $leg['destination'] ) || trim( $leg['destination'] ) === ''
				|| ! is_int( $leg['gross_minor'] ) || $leg['gross_minor'] < 1
				|| ( isset( $leg['minimum_minor'] ) && ( ! is_int( $leg['minimum_minor'] ) || $leg['minimum_minor'] < 1 ) )
				|| isset( $seenLegs[ $leg['leg_id'] ] )
				|| isset( $seenPositions[ $leg['position'] ] ) ) {
				throw new \InvalidArgumentException( 'Invalid Stripe fee allocation leg.' );
			}
			$minimum = $leg['minimum_minor'] ?? 1;
			if ( $leg['gross_minor'] < $minimum ) {
				throw new \UnexpectedValueException( 'A transfer leg is below its runtime minimum amount.' );
			}
			$capacity = $leg['gross_minor'] - $minimum;
			if ( $totalCapacity > PHP_INT_MAX - $capacity ) {
				throw new \OverflowException( 'Stripe fee allocation exceeds integer capacity.' );
			}
			$totalCapacity += $capacity;
			$seenLegs[ $leg['leg_id'] ] = true;
			$seenPositions[ $leg['position'] ] = true;
			$rows[] = array(
				'leg_id'        => $leg['leg_id'],
				'position'      => $leg['position'],
				'destination'   => trim( $leg['destination'] ),
				'gross_minor'   => $leg['gross_minor'],
				'minimum_minor' => $minimum,
				'capacity'      => $capacity,
				'fee_minor'     => 0,
			);
		}
		if ( $feeMinor > $totalCapacity ) {
			throw new \UnexpectedValueException( 'The Stripe fee exceeds the safely allocatable transfer amount.' );
		}

		$remaining = $feeMinor;
		while ( $remaining > 0 ) {
			$active = array();
			$totalWeight = 0;
			foreach ( $rows as $index => $row ) {
				$remainingCapacity = $row['capacity'] - $row['fee_minor'];
				if ( $remainingCapacity < 1 ) {
					continue;
				}
				if ( $totalWeight > PHP_INT_MAX - $row['gross_minor'] ) {
					throw new \OverflowException( 'Stripe fee allocation exceeds integer capacity.' );
				}
				$totalWeight += $row['gross_minor'];
				$active[ $index ] = array( 'capacity' => $remainingCapacity, 'remainder' => 0 );
			}
			if ( empty( $active ) || $totalWeight < 1 ) {
				throw new \UnexpectedValueException( 'The Stripe fee could not be allocated exactly.' );
			}

			$allocatedThisRound = 0;
			foreach ( $active as $index => &$candidate ) {
				$share = self::floorProductRatio( $remaining, $rows[ $index ]['gross_minor'], $totalWeight );
				$grant = min( $candidate['capacity'], $share['quotient'] );
				if ( $grant > 0 ) {
					$rows[ $index ]['fee_minor'] += $grant;
					$candidate['capacity']       -= $grant;
					$allocatedThisRound          += $grant;
				}
				$candidate['remainder'] = $share['remainder'];
			}
			unset( $candidate );
			$remaining -= $allocatedThisRound;
			if ( $remaining < 1 ) {
				break;
			}

			$ranked = array_keys( $active );
			usort( $ranked, static function ( int $left, int $right ) use ( $active, $rows ): int {
				$remainderOrder = $active[ $right ]['remainder'] <=> $active[ $left ]['remainder'];
				if ( $remainderOrder !== 0 ) {
					return $remainderOrder;
				}
				$positionOrder = $rows[ $left ]['position'] <=> $rows[ $right ]['position'];
				return $positionOrder !== 0
					? $positionOrder
					: strcmp( $rows[ $left ]['leg_id'], $rows[ $right ]['leg_id'] );
			} );
			$remainderProgress = 0;
			foreach ( $ranked as $index ) {
				if ( $remaining < 1 ) {
					break;
				}
				if ( $active[ $index ]['capacity'] < 1 ) {
					continue;
				}
				++$rows[ $index ]['fee_minor'];
				--$remaining;
				++$remainderProgress;
			}
			if ( $allocatedThisRound === 0 && $remainderProgress === 0 ) {
				throw new \UnexpectedValueException( 'The Stripe fee could not be allocated exactly.' );
			}
		}

		$result = array();
		$allocated = 0;
		foreach ( $rows as $row ) {
			$allocated += $row['fee_minor'];
			$net = $row['gross_minor'] - $row['fee_minor'];
			if ( $net < $row['minimum_minor'] ) {
				throw new \UnexpectedValueException( 'A Stripe fee allocation produced an invalid transfer.' );
			}
			$result[] = array(
				'leg_id'        => $row['leg_id'],
				'position'      => $row['position'],
				'destination'   => $row['destination'],
				'gross_minor'   => $row['gross_minor'],
				'minimum_minor' => $row['minimum_minor'],
				'fee_minor'     => $row['fee_minor'],
				'net_minor'     => $net,
			);
		}
		if ( $allocated !== $feeMinor ) {
			throw new \UnexpectedValueException( 'The Stripe fee allocation did not conserve the exact fee.' );
		}
		return $result;
	}

	/** @return array{quotient:int,remainder:int} */
	private static function floorProductRatio( int $left, int $right, int $divisor ): array {
		if ( $left < 0 || $right < 0 || $divisor < 1 ) {
			throw new \InvalidArgumentException( 'Invalid integer ratio.' );
		}
		if ( $left !== 0 && $right > intdiv( PHP_INT_MAX, $left ) ) {
			throw new \OverflowException( 'Stripe fee allocation exceeds integer capacity.' );
		}
		$product = $left * $right;
		return array(
			'quotient'  => intdiv( $product, $divisor ),
			'remainder' => $product % $divisor,
		);
	}

	/** @param mixed $object */
	private static function field( $object, string $name ) {
		if ( is_array( $object ) ) {
			return array_key_exists( $name, $object ) ? $object[ $name ] : null;
		}
		if ( ! is_object( $object ) ) {
			return null;
		}
		try {
			return $object->{$name} ?? null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
