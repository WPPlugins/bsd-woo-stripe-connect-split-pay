<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One secret-free, capability-aware readiness result for Split Pay admin UI.
 *
 * local() reads only options and stored account/routing rows. refresh() is the
 * explicit, read-only Stripe check used by the Check and Finish actions. Neither
 * method writes account, routing, key, webhook, or onboarding state.
 *
 * @since 3.8.2
 */
final class ReadinessEvaluator {

	private const PLATFORM_IDENTITIES_OPTION = 'spp_platform_identities_by_mode';
	private const INTEGRATION_IDENTITIES_KEY = 'integrations';
	private const PRODUCT_ROUTE_CACHE_LIMIT  = 4;
	private const SITE_STORAGE_VERSION_KEY   = 'site_storage_version';
	private const SITE_STORAGE_VERSION       = 1;

	/**
	 * Request-local render cache. Entries retain the exact wpdb object so an
	 * object id cannot be reused for a different test/site context.
	 *
	 * @var array<int,array{wpdb:object,prefix:string,context:string,ids:array<int,string>}>
	 */
	private static $product_route_cache = array();

	/** @var bool */
	private static $product_route_cache_hooks_registered = false;

	/**
	 * Build the render-safe snapshot without contacting Stripe.
	 *
	 * @param string $mode test|live.
	 * @return array<string,mixed>
	 */
	public static function local( string $mode ): array {
		$mode         = self::mode( $mode );
		$mode_key     = self::modeKey( $mode );
		$key_detected = $mode_key['key'] !== '';
		$key_source   = $key_detected ? $mode_key['source'] : '';

		$account_rows = array();
		$global_ids   = array();
		$unresolved   = array( 'global' => array(), 'product' => array() );
		$accounts     = null;
		global $wpdb;
		if ( is_object( $wpdb ) ) {
			try {
				$accounts = new ConnectedAccounts();
				foreach ( $accounts->getStoredAccounts( $mode ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$account_id = trim( (string) ( $row['bsd_account_id'] ?? '' ) );
					if ( $account_id === '' ) {
						continue;
					}
					$account_rows[] = array(
						'account_id' => $account_id,
						'name'       => (string) ( $row['bsd_account_name'] ?? '' ),
						'email'      => (string) ( $row['bsd_account_email'] ?? '' ),
						'mode'       => (string) ( $row['bsd_account_mode'] ?? '' ),
						'stored'     => true,
					);
				}
				$global_ids = self::globalAccountIdsFromRows( $accounts->getGlobalAccounts() );
			} catch ( \Throwable $e ) {
				$account_rows = array();
				$global_ids   = array();
			}
		}

		$caps = get_option( 'spp_account_caps', array() );
		$caps = is_array( $caps ) ? $caps : array();
		foreach ( $account_rows as &$row ) {
			$account_id        = (string) $row['account_id'];
			$row['capability'] = self::storedCapability( $caps, $account_id, $mode );
		}
		unset( $row );

		$platform_identity = self::storedPlatformIdentity(
			$mode,
			$key_source,
			(string) $mode_key['key']
		);
		$platform_id       = (string) $platform_identity['account_id'];
		$stored_ids        = array_column( $account_rows, 'account_id' );
		$product_ids       = array_merge(
			self::productAccountIds( $stored_ids, $mode ),
			self::feeAccountIdsFromRules(
				function_exists( 'get_option' ) ? get_option( 'spp_fee_routing', array() ) : array()
			),
			// sc-6999: every ENABLED conditional (field-routing) destination joins
			// the default product destinations, preserving SC-7441's rule that
			// readiness cannot turn green while a possible routed recipient is
			// inactive.
			self::fieldRoutingAccountIdsFromRules(
				function_exists( 'get_option' ) ? get_option( 'spp_field_routing', array() ) : array()
			)
		);
		$product_ids       = array_values( array_unique( $product_ids ) );

		// Routing stores one vendor id, while a vendor has distinct test/live ids.
		// Project each saved id to the account the transfer engine resolves for this
		// mode so readiness judges the same destination that money execution uses.
		if ( $accounts instanceof ConnectedAccounts ) {
			$routing_sets = array( 'global' => $global_ids, 'product' => $product_ids );
			foreach ( $routing_sets as $routingScope => &$ids ) {
				foreach ( $ids as &$account_id ) {
					try {
						$resolved   = $accounts->resolveAccountIdForVendor( (string) $account_id, $mode );
						if ( ! empty( $resolved['id'] ) ) {
							$account_id = (string) $resolved['id'];
						} else {
							$unresolved[ $routingScope ][] = (string) $account_id;
							$account_id = '';
						}
					} catch ( \Throwable $e ) {
						// Resolver failure is uncertainty, never proof that an opposite-mode
						// saved id is safe. Keep the original id only in the unresolved audit
						// list and remove it from the ready routing set.
						$unresolved[ $routingScope ][] = (string) $account_id;
						$account_id = '';
					}
				}
				unset( $account_id );
			}
			unset( $ids );
			$global_ids  = $routing_sets['global'];
			$product_ids = $routing_sets['product'];
		}

		return self::fromState(
			array(
				'mode'                => $mode,
				'key_detected'        => $key_detected,
				'key_source'          => $key_source,
				'identity_verified'   => $platform_id !== '',
				'platform'            => array(
					'account_id'      => $platform_id,
					'name'            => (string) $platform_identity['name'],
					'email'           => (string) $platform_identity['email'],
					'country'         => '',
					'controller_type' => null,
				),
				'accounts'            => $account_rows,
				'global_account_ids'  => $global_ids,
				'product_account_ids' => $product_ids,
				'unresolved_global_account_ids'  => $unresolved['global'],
				'unresolved_product_account_ids' => $unresolved['product'],
			)
		);
	}

	/**
	 * Reject only a newly introduced recipient whose stored selected-mode
	 * capability is definitively inactive. Unknown remains runtime-eligible and
	 * an already-saved invalid selection remains saveable.
	 */
	public static function isNewInactiveRecipient( string $account_id, string $existing_id, string $mode ): bool {
		$account_id = trim( $account_id );
		$existing_id = trim( $existing_id );
		if ( $account_id === '' || $account_id === $existing_id ) {
			return false;
		}

		return self::recipientCapability( $account_id, $mode ) === 'inactive';
	}

	/**
	 * Return the stored, provider-free transfers capability for one recipient.
	 *
	 * Routing stores a vendor id that may resolve to a different test/live
	 * account id. Resolve it exactly as the transfer engine does, then consult
	 * only the last explicitly refreshed capability snapshot.
	 */
	public static function recipientCapability( string $account_id, string $mode ): string {
		$account_id = trim( $account_id );
		$mode       = self::mode( $mode );
		if ( $account_id === '' ) {
			return 'unknown';
		}

		$effective_id = $account_id;
		try {
			$resolved = ( new ConnectedAccounts() )->resolveAccountIdForVendor( $account_id, $mode );
			if ( ! empty( $resolved['id'] ) ) {
				$effective_id = (string) $resolved['id'];
			} elseif ( array_key_exists( 'id', $resolved ) ) {
				return 'unknown';
			}
		} catch ( \Throwable $e ) {
			return 'unknown';
		}

		$caps = function_exists( 'get_option' ) ? get_option( 'spp_account_caps', array() ) : array();
		$caps = is_array( $caps ) ? $caps : array();
		$state = self::storedCapability( $caps, $effective_id, $mode );
		if ( $state === 'unknown' && $effective_id !== $account_id ) {
			$state = self::storedCapability( $caps, $account_id, $mode );
		}
		return $state;
	}

	/**
	 * True when an actual admin submission introduces any definitively inactive
	 * product recipient. Existing recipients may be reordered and existing
	 * inactive recipients remain saveable; unknown remains eligible.
	 *
	 * Callers reject the whole seven-array split mutation on true so account,
	 * percentage, fixed, and shipping slots can never become misaligned.
	 *
	 * @param mixed $accounts          Submitted account slots.
	 * @param mixed $existing_accounts Optional integration-native stored slots.
	 */
	public static function hasNewInactiveProductRecipient(
		$accounts,
		int $product_id,
		$existing_accounts = null,
		?string $mode = null
	): bool {
		if ( ! is_array( $accounts ) ) {
			return false;
		}
		$existing = is_array( $existing_accounts )
			? $existing_accounts
			: (
				function_exists( 'get_post_meta' )
					? get_post_meta( $product_id, '_bsd_spscwt_product_connected_account', true )
					: array()
			);
		$existing = is_array( $existing ) ? $existing : array();
		$existing_counts = array();
		foreach ( $existing as $existing_id ) {
			$existing_id = trim( (string) $existing_id );
			if ( $existing_id !== '' ) {
				$existing_counts[ $existing_id ] = ( $existing_counts[ $existing_id ] ?? 0 ) + 1;
			}
		}
		$mode = null !== $mode
			? self::mode( $mode )
			: (
				function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' )
					? self::mode( \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode() )
					: ( class_exists( TransferLogger::class ) ? TransferLogger::resolveStripeMode() : 'test' )
			);

		foreach ( $accounts as $account_id ) {
			$account_id = trim( (string) $account_id );
			if ( $account_id === '' ) {
				continue;
			}
			if ( ( $existing_counts[ $account_id ] ?? 0 ) > 0 ) {
				$existing_counts[ $account_id ]--;
				continue;
			}
			if ( ! self::isNewInactiveRecipient( $account_id, '', $mode ) ) {
				continue;
			}
			if ( function_exists( '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_flag_inactive_recipient_rejected' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_flag_inactive_recipient_rejected( $account_id );
			} elseif ( function_exists( 'add_settings_error' ) ) {
				add_settings_error(
					'bsd_scsp_options_main',
					'spp_inactive_product_recipient_' . md5( $account_id ),
					sprintf(
						/* translators: %s: Stripe connected-account id. */
						__( 'Split Pay did not save this routing change because %s has an inactive transfers capability. Existing product routing was kept unchanged.', 'bsd-woo-stripe-connect-split-pay' ),
						$account_id
					),
					'error'
				);
			}
			return true;
		}
		return false;
	}

	/**
	 * Refresh identity and every stored/routed recipient from Stripe.
	 *
	 * This method deliberately keeps PlatformDetector's secret-bearing result in a
	 * local variable and projects only explicit display fields into the return value.
	 *
	 * @param string $mode test|live.
	 * @return array<string,mixed>
	 */
	public static function refresh( string $mode ): array {
		$mode     = self::mode( $mode );
		$snapshot = self::local( $mode );

		try {
			$detection = PlatformDetector::detect( $mode );
		} catch ( \Throwable $e ) {
			$detection = array( 'ok' => false, 'source' => '', 'error' => 'probe_failed' );
		}

		return self::refreshWithDetection( $snapshot, $detection, $mode );
	}

	/**
	 * Project stored readiness through one integration's effective transfer key.
	 *
	 * Rendering stays provider-free. A mode identity may be reused only when the
	 * integration will execute with that mode's exact key. A distinct PP or
	 * FluentCart override requires its own source/fingerprint-bound identity.
	 * Its mode-global recipient capabilities remain neutral until equivalent
	 * per-key recipient evidence exists.
	 *
	 * @param string                   $gateway_id   Gateway adapter id.
	 * @param string                   $mode         test|live.
	 * @param array<string,mixed>|null $mode_snapshot Optional already-collected mode snapshot.
	 * @return array<string,mixed>
	 */
	public static function integrationLocal(
		string $gateway_id,
		string $mode,
		?array $mode_snapshot = null
	): array {
		$mode       = self::mode( $mode );
		$snapshot   = $mode_snapshot === null ? self::local( $mode ) : $mode_snapshot;
		$effective  = self::effectiveIntegrationKey( $gateway_id, $mode );
		$mode_key   = self::modeKey( $mode );
		$shares_key = $effective['key'] !== ''
			&& $mode_key['key'] !== ''
			&& hash_equals( $mode_key['key'], $effective['key'] );
		$integration_identity = self::storedIntegrationIdentity(
			$gateway_id,
			$mode,
			$effective['source'],
			$effective['key']
		);

		return self::projectIntegrationSnapshot(
			$snapshot,
			$gateway_id,
			$mode,
			$effective,
			$shares_key,
			$integration_identity
		);
	}

	/**
	 * Explicit-action provider check for one integration's effective key.
	 *
	 * This method performs Stripe reads and must never be called while rendering.
	 * It does not persist identity, key, account, routing, or capability state.
	 *
	 * @param string                   $gateway_id Gateway adapter id.
	 * @param string                   $mode       test|live.
	 * @param array<string,mixed>|null $mode_snapshot Optional already-collected mode snapshot.
	 * @return array<string,mixed>
	 */
	public static function integrationRefresh(
		string $gateway_id,
		string $mode,
		?array $mode_snapshot = null
	): array {
		$mode       = self::mode( $mode );
		$snapshot   = $mode_snapshot === null ? self::local( $mode ) : $mode_snapshot;
		$effective  = self::effectiveIntegrationKey( $gateway_id, $mode );
		$mode_key   = self::modeKey( $mode );
		$shares_key = $effective['key'] !== ''
			&& $mode_key['key'] !== ''
			&& hash_equals( $mode_key['key'], $effective['key'] );

		if ( $effective['key'] === '' ) {
			return self::projectIntegrationSnapshot(
				$snapshot,
				$gateway_id,
				$mode,
				$effective,
				false
			);
		}

		$refreshed = self::refreshEffectiveKey( $snapshot, $mode, $effective );
		$refreshed['integration'] = array(
			'gateway_id'      => $gateway_id,
			'key_source'      => $effective['source'],
			'shares_mode_key' => $shares_key,
			'identity_scope'  => $shares_key ? 'mode' : 'integration',
		);

		return $refreshed;
	}

	/**
	 * Aggregate active integration projections for one mode.
	 *
	 * Supplying no gateway ids preserves the historic one-mode result. When ids
	 * are supplied, every executable integration must be ready; one distinct or
	 * missing effective key prevents the aggregate platform/readiness from going
	 * green while retaining each secret-free per-integration fact.
	 *
	 * @param string                   $mode test|live.
	 * @param array<int,mixed>         $gateway_ids Active gateway ids in this mode.
	 * @param array<string,mixed>|null $mode_snapshot Optional already-collected mode snapshot.
	 * @return array<string,mixed>
	 */
	public static function integrationsLocal(
		string $mode,
		array $gateway_ids,
		?array $mode_snapshot = null
	): array {
		$mode      = self::mode( $mode );
		$aggregate = $mode_snapshot === null ? self::local( $mode ) : $mode_snapshot;
		$ids       = self::ids( $gateway_ids );
		if ( empty( $ids ) ) {
			return $aggregate;
		}

		$aggregate['integrations'] = array();
		$all_keys                  = true;
		$all_identities            = true;
		$all_ready                 = true;
		$capabilities              = array();
		$platform_ids              = array();
		foreach ( $ids as $gateway_id ) {
			$integration = self::integrationLocal( $gateway_id, $mode, $aggregate );
			$aggregate['integrations'][ $gateway_id ] = array(
				'gateway_id'  => $gateway_id,
				'key'         => $integration['key'],
				'platform'    => $integration['platform'],
				'ready'       => ! empty( $integration['ready'] ),
				'integration' => $integration['integration'],
			);
			$all_keys       = $all_keys && ! empty( $integration['key']['detected'] );
			$platform_id    = trim( self::stringValue( $integration['platform']['account_id'] ?? '' ) );
			$identity_ok    = ! empty( $integration['platform']['identity_verified'] ) && $platform_id !== '';
			$all_identities = $all_identities && $identity_ok;
			$all_ready      = $all_ready && ! empty( $integration['ready'] );
			if ( $identity_ok ) {
				$platform_ids[] = $platform_id;
			}
			foreach ( (array) ( $aggregate['routing']['recipient_ids'] ?? array() ) as $account_id ) {
				$capabilities[ $account_id ][] = self::capability(
					self::stringValue( $integration['recipients'][ $account_id ]['capability'] ?? 'unknown' )
				);
			}
		}
		$platform_ids      = array_values( array_unique( $platform_ids ) );
		$identity_conflict = count( $platform_ids ) > 1;

		if ( ! $all_keys ) {
			$aggregate['key'] = array(
				'detected' => false,
				'source'   => '',
			);
		}
		if ( ! $all_identities || $identity_conflict ) {
			$aggregate['platform'] = self::unverifiedPlatform( $mode );
		}
		foreach ( $capabilities as $account_id => $states ) {
			if ( isset( $aggregate['recipients'][ $account_id ] ) ) {
				$aggregate['recipients'][ $account_id ]['capability'] = self::aggregate( $states );
			}
		}
		if ( ! $all_ready || ! $all_identities || $identity_conflict ) {
			$aggregate = self::derive( $aggregate );
		}
		$aggregate['ready'] = ! empty( $aggregate['ready'] )
			&& $all_ready
			&& ! $identity_conflict;

		return $aggregate;
	}

	/**
	 * Explicitly refresh every active integration in one mode and combine the
	 * secret-free results. One failing integration keeps the aggregate unready.
	 *
	 * @param string                   $mode test|live.
	 * @param array<int,mixed>         $gateway_ids Active gateway ids in this mode.
	 * @param array<string,mixed>|null $mode_snapshot Optional already-collected mode snapshot.
	 * @return array<string,mixed>
	 */
	public static function integrationsRefresh(
		string $mode,
		array $gateway_ids,
		?array $mode_snapshot = null
	): array {
		$mode = self::mode( $mode );
		$ids  = self::ids( $gateway_ids );
		if ( empty( $ids ) ) {
			return self::refresh( $mode );
		}

		$base    = $mode_snapshot === null ? self::local( $mode ) : $mode_snapshot;
		$results = self::integrationRefreshResults( $base, $ids, $mode );

		return self::aggregateIntegrationRefreshes( $base, $results, $mode );
	}

	/**
	 * Refresh each unique effective key once, then project that provider result
	 * back to every gateway that uses it. Key fingerprints are request-local and
	 * never enter the returned secret-free result.
	 *
	 * The optional callback exists only to keep the grouping contract
	 * deterministic in tests; production always uses refreshEffectiveKey().
	 *
	 * @param array<string,mixed> $base
	 * @param array<int,string>   $ids
	 * @param string              $mode
	 * @param callable|null       $refresh_effective_key
	 * @return array<string,array<string,mixed>>
	 */
	private static function integrationRefreshResults(
		array $base,
		array $ids,
		string $mode,
		?callable $refresh_effective_key = null
	): array {
		$mode_key = self::modeKey( $mode );
		$cache    = array();
		$results  = array();

		foreach ( $ids as $gateway_id ) {
			$effective  = self::effectiveIntegrationKey( $gateway_id, $mode );
			$shares_key = $effective['key'] !== ''
				&& $mode_key['key'] !== ''
				&& hash_equals( $mode_key['key'], $effective['key'] );
			if ( $effective['key'] === '' ) {
				$results[ $gateway_id ] = self::projectIntegrationSnapshot(
					$base,
					$gateway_id,
					$mode,
					$effective,
					false
				);
				continue;
			}

			$fingerprint = self::integrationKeyFingerprint( $effective['key'] );
			if ( ! isset( $cache[ $fingerprint ] ) ) {
				$cache[ $fingerprint ] = $refresh_effective_key === null
					? self::refreshEffectiveKey( $base, $mode, $effective )
					: $refresh_effective_key( $base, $mode, $effective );
			}

			$result        = $cache[ $fingerprint ];
			$result['key'] = array(
				'detected' => true,
				'source'   => $effective['source'],
			);
			$result['integration'] = array(
				'gateway_id'      => $gateway_id,
				'key_source'      => $effective['source'],
				'shares_mode_key' => $shares_key,
				'identity_scope'  => $shares_key ? 'mode' : 'integration',
			);
			$results[ $gateway_id ] = $result;
		}

		return $results;
	}

	/**
	 * Run the provider platform/list/recipient reads for one effective key.
	 *
	 * @param array<string,mixed>             $snapshot
	 * @param string                          $mode
	 * @param array{source:string,key:string} $effective
	 * @return array<string,mixed>
	 */
	private static function refreshEffectiveKey( array $snapshot, string $mode, array $effective ): array {
		try {
			$detection = PlatformDetector::probe( $effective['key'] );
		} catch ( \Throwable $e ) {
			$detection = array( 'ok' => false, 'error' => 'probe_failed' );
		}
		$detection['source']     = $effective['source'];
		$detection['secret_key'] = $effective['key'];

		return self::refreshWithDetection( $snapshot, $detection, $mode );
	}

	/**
	 * Deterministically combine per-integration refresh results.
	 *
	 * @param array<string,mixed>              $base
	 * @param array<string,array<string,mixed>> $results
	 * @return array<string,mixed>
	 */
	private static function aggregateIntegrationRefreshes(
		array $base,
		array $results,
		string $mode
	): array {
		$aggregate      = $base;
		$all_keys       = true;
		$all_identities = true;
		$all_ready      = true;
		$key_sources    = array();
		$platform_ids   = array();
		$first_platform = null;
		$capabilities   = array();

		$aggregate['integrations'] = array();
		foreach ( $results as $gateway_id => $result ) {
			$key          = is_array( $result['key'] ?? null ) ? $result['key'] : array();
			$platform_raw = is_array( $result['platform'] ?? null ) ? $result['platform'] : array();
			$platform_id  = trim( self::stringValue( $platform_raw['account_id'] ?? '' ) );
			$platform     = array(
				'identity_verified' => ! empty( $platform_raw['identity_verified'] ) && $platform_id !== '',
				'account_id'        => $platform_id,
				'name'              => self::stringValue( $platform_raw['name'] ?? '' ),
				'email'             => self::stringValue( $platform_raw['email'] ?? '' ),
				'country'           => self::stringValue( $platform_raw['country'] ?? '' ),
				'controller_type'   => is_scalar( $platform_raw['controller_type'] ?? null )
					? (string) $platform_raw['controller_type']
					: null,
				'mode'              => $mode,
			);
			$integration_raw = is_array( $result['integration'] ?? null ) ? $result['integration'] : array();
			$integration     = array(
				'gateway_id'      => (string) $gateway_id,
				'key_source'      => self::stringValue( $integration_raw['key_source'] ?? '' ),
				'shares_mode_key' => ! empty( $integration_raw['shares_mode_key'] ),
				'identity_scope'  => self::stringValue( $integration_raw['identity_scope'] ?? '' ),
			);
			$ready = ! empty( $result['ready'] );

			$aggregate['integrations'][ $gateway_id ] = array(
				'gateway_id'  => (string) $gateway_id,
				'key'         => array(
					'detected' => ! empty( $key['detected'] ),
					'source'   => self::stringValue( $key['source'] ?? '' ),
				),
				'platform'    => $platform,
				'ready'       => $ready,
				'integration' => $integration,
			);

			$all_keys       = $all_keys && ! empty( $key['detected'] );
			$all_identities = $all_identities && ! empty( $platform['identity_verified'] );
			$all_ready      = $all_ready && $ready;
			if ( ! empty( $key['detected'] ) ) {
				$key_sources[] = self::stringValue( $key['source'] ?? '' );
			}
			if ( ! empty( $platform['identity_verified'] ) ) {
				$platform_ids[] = self::stringValue( $platform['account_id'] ?? '' );
				if ( null === $first_platform ) {
					$first_platform = $platform;
				}
			}

			foreach ( (array) ( $base['routing']['recipient_ids'] ?? array() ) as $account_id ) {
				$capabilities[ $account_id ][] = self::capability(
					self::stringValue( $result['recipients'][ $account_id ]['capability'] ?? 'unknown' )
				);
			}
		}

		$key_sources      = array_values( array_unique( array_filter( $key_sources ) ) );
		$aggregate['key'] = array(
			'detected' => $all_keys,
			'source'   => 1 === count( $key_sources ) ? $key_sources[0] : '',
		);

		$platform_ids = array_values( array_unique( array_filter( $platform_ids ) ) );
		if ( $all_identities && count( $platform_ids ) === 1 && is_array( $first_platform ) ) {
			$aggregate['platform'] = $first_platform;
			$aggregate['platform']['identity_verified'] = true;
			$aggregate['platform']['mode']              = $mode;
		} else {
			$aggregate['platform'] = self::unverifiedPlatform( $mode );
		}

		foreach ( $capabilities as $account_id => $states ) {
			if ( isset( $aggregate['recipients'][ $account_id ] ) ) {
				$aggregate['recipients'][ $account_id ]['capability'] = self::aggregate( $states );
			}
		}

		$aggregate          = self::derive( $aggregate );
		$aggregate['ready'] = ! empty( $aggregate['ready'] ) && $all_ready;
		return $aggregate;
	}

	/**
	 * Persist one verified identity without discarding the other Stripe mode.
	 *
	 * The four historic scalar options remain a last-confirmed compatibility
	 * projection for existing callers. Readiness itself uses the per-mode map.
	 *
	 * @param array<string,mixed> $detection PlatformDetector result.
	 */
	public static function storePlatformIdentity( array $detection ): bool {
		$mode = self::stringValue( $detection['mode'] ?? '' );
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) || ! self::detectionMatchesMode( $detection, $mode ) ) {
			return false;
		}
		$account_id = trim( self::stringValue( $detection['account_id'] ?? '' ) );
		$source     = trim( self::stringValue( $detection['source'] ?? '' ) );
		$secret_key = trim( self::stringValue( $detection['secret_key'] ?? '' ) );
		if ( $source === '' || $secret_key === '' ) {
			return false;
		}

		$identities = get_option( self::PLATFORM_IDENTITIES_OPTION, array() );
		$identities = is_array( $identities ) ? $identities : array();
		$identity   = array(
			'key_source'      => $source,
			'key_fingerprint' => self::integrationKeyFingerprint( $secret_key ),
			'account_id'      => $account_id,
			'name'            => self::stringValue( $detection['name'] ?? '' ),
			'email'           => self::stringValue( $detection['email'] ?? '' ),
		);
		$identities[ $mode ] = $identity;

		update_option( self::PLATFORM_IDENTITIES_OPTION, $identities );
		self::writeLegacyIdentity( $identity, $mode );
		return true;
	}

	/**
	 * Backfill one mode's verified platform identity from its saved platform key.
	 *
	 * 3.8.3 (F1): since 3.8.2 the settings tabs gate on local()['platform']
	 * ['identity_verified'], i.e. the per-mode identity map this class owns —
	 * which 3.8.0/3.8.1 never wrote. A site upgrading with a saved platform key
	 * therefore had no identity bound to that key until the merchant re-pasted
	 * it. When a key is saved for the mode and no identity bound to that exact
	 * key source + fingerprint is stored, run the same read-only
	 * PlatformDetector::detect() the explicit readiness check performs and
	 * persist its verified result through storePlatformIdentity().
	 *
	 * The caller owns the platform-state lock. This method never throws: a
	 * failed or mismatched probe leaves every option untouched and reports the
	 * outcome, so money paths and rendering are never blocked by it.
	 *
	 * @param string        $mode   test|live.
	 * @param callable|null $detect Optional detector, tests only; production
	 *                              always uses PlatformDetector::detect().
	 * @return string no_key|verified|stored|unverified|store_failed
	 */
	public static function backfillPlatformIdentity( string $mode, ?callable $detect = null ): string {
		$mode = self::mode( $mode );
		try {
			$mode_key = self::modeKey( $mode );
			if ( $mode_key['key'] === '' ) {
				return 'no_key';
			}
			$stored = self::storedPlatformIdentity( $mode, $mode_key['source'], $mode_key['key'] );
			if ( $stored['account_id'] !== '' ) {
				return 'verified';
			}

			$detection = $detect === null ? PlatformDetector::detect( $mode ) : $detect( $mode );
			if ( ! is_array( $detection ) || ! self::detectionMatchesMode( $detection, $mode ) ) {
				return 'unverified';
			}
			if ( ! self::storePlatformIdentity( $detection ) ) {
				return 'store_failed';
			}

			// Read back through the exact render-time binding so the caller's
			// "stored" means the tab gate will see it on the next request.
			$stored = self::storedPlatformIdentity( $mode, $mode_key['source'], $mode_key['key'] );
			return $stored['account_id'] !== '' ? 'stored' : 'store_failed';
		} catch ( \Throwable $e ) {
			return 'unverified';
		}
	}

	/**
	 * Persist one verified integration identity, bound to its exact effective key.
	 *
	 * The raw key is never stored. A one-way fingerprint is retained only inside
	 * the identity option so render-time reads can reject stale source/key pairs.
	 *
	 * @param string              $gateway_id Gateway adapter id.
	 * @param string              $mode       test|live.
	 * @param string              $source     Exact option/accessor source.
	 * @param string              $secret_key Exact verified secret key.
	 * @param array<string,mixed> $detection  PlatformDetector-compatible result.
	 */
	public static function storeIntegrationIdentity(
		string $gateway_id,
		string $mode,
		string $source,
		string $secret_key,
		array $detection
	): bool {
		$gateway_id = trim( $gateway_id );
		$source     = trim( $source );
		$secret_key = trim( $secret_key );
		if (
			$gateway_id === ''
			|| ! in_array( $mode, array( 'test', 'live' ), true )
			|| $source === ''
			|| $secret_key === ''
			|| ! self::detectionMatchesMode( $detection, $mode )
		) {
			return false;
		}

		$record = array(
			'key_fingerprint' => self::integrationKeyFingerprint( $secret_key ),
			'account_id'      => trim( self::stringValue( $detection['account_id'] ?? '' ) ),
			'name'            => self::stringValue( $detection['name'] ?? '' ),
			'email'           => self::stringValue( $detection['email'] ?? '' ),
		);
		$identities = get_option( self::PLATFORM_IDENTITIES_OPTION, array() );
		$identities = is_array( $identities ) ? $identities : array();
		$integration_identities = isset( $identities[ self::INTEGRATION_IDENTITIES_KEY ] )
			&& is_array( $identities[ self::INTEGRATION_IDENTITIES_KEY ] )
			? $identities[ self::INTEGRATION_IDENTITIES_KEY ]
			: array();
		if ( ! isset( $integration_identities[ $gateway_id ] ) || ! is_array( $integration_identities[ $gateway_id ] ) ) {
			$integration_identities[ $gateway_id ] = array();
		}

		// One source is authoritative for a gateway/mode. Replacing this node
		// prevents a retired source from remaining eligible after a mapping change.
		$integration_identities[ $gateway_id ][ $mode ] = array(
			$source => $record,
		);
		$identities[ self::INTEGRATION_IDENTITIES_KEY ] = $integration_identities;
		update_option( self::PLATFORM_IDENTITIES_OPTION, $identities );

		$stored = get_option( self::PLATFORM_IDENTITIES_OPTION, array() );
		$stored_record = is_array( $stored )
			&& isset( $stored[ self::INTEGRATION_IDENTITIES_KEY ][ $gateway_id ][ $mode ][ $source ] )
			&& is_array( $stored[ self::INTEGRATION_IDENTITIES_KEY ][ $gateway_id ][ $mode ][ $source ] )
			? $stored[ self::INTEGRATION_IDENTITIES_KEY ][ $gateway_id ][ $mode ][ $source ]
			: array();
		return $stored_record === $record;
	}

	/**
	 * Deterministic composer used by local()/refresh() and the regression suite.
	 * Input is deliberately projected; unknown keys (including secret_key) are
	 * ignored rather than copied into the result.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	public static function fromState( array $state ): array {
		$mode      = self::mode( (string) ( $state['mode'] ?? 'live' ) );
		$platform  = is_array( $state['platform'] ?? null ) ? $state['platform'] : array();
		$recipients = array();

		foreach ( (array) ( $state['accounts'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$account_id = trim( (string) ( $row['account_id'] ?? '' ) );
			if ( $account_id === '' ) {
				continue;
			}
			$recipients[ $account_id ] = array(
				'account_id' => $account_id,
				'name'       => (string) ( $row['name'] ?? '' ),
				'email'      => (string) ( $row['email'] ?? '' ),
				'mode'       => (string) ( $row['mode'] ?? '' ),
				'stored'     => array_key_exists( 'stored', $row ) ? (bool) $row['stored'] : true,
				'configured' => array_key_exists( 'stored', $row ) ? (bool) $row['stored'] : true,
				'routed'     => false,
				'capability' => self::capability( (string) ( $row['capability'] ?? 'unknown' ) ),
				'selectable' => true,
				'ready'      => false,
			);
		}

		$global_ids              = self::ids( (array) ( $state['global_account_ids'] ?? array() ) );
		$product_ids             = self::ids( (array) ( $state['product_account_ids'] ?? array() ) );
		$unresolved_global_ids   = self::ids( (array) ( $state['unresolved_global_account_ids'] ?? array() ) );
		$unresolved_product_ids  = self::ids( (array) ( $state['unresolved_product_account_ids'] ?? array() ) );
		$unresolved_ids          = array_values( array_unique( array_merge( $unresolved_global_ids, $unresolved_product_ids ) ) );
		$routed_ids  = array_values( array_unique( array_merge( $global_ids, $product_ids ) ) );
		sort( $routed_ids );
		sort( $unresolved_ids );

		foreach ( $routed_ids as $account_id ) {
			if ( ! isset( $recipients[ $account_id ] ) ) {
				$recipients[ $account_id ] = array(
					'account_id' => $account_id,
					'name'       => '',
					'email'      => '',
					'mode'       => '',
					'stored'     => false,
					'configured' => false,
					'routed'     => true,
					'capability' => 'unknown',
					'selectable' => true,
					'ready'      => false,
				);
			} else {
				$recipients[ $account_id ]['routed'] = true;
			}
		}

		$scope = 'none';
		$hasGlobalRoute  = ! empty( $global_ids ) || ! empty( $unresolved_global_ids );
		$hasProductRoute = ! empty( $product_ids ) || ! empty( $unresolved_product_ids );
		if ( $hasGlobalRoute && $hasProductRoute ) {
			$scope = 'both';
		} elseif ( $hasGlobalRoute ) {
			$scope = 'global';
		} elseif ( $hasProductRoute ) {
			$scope = 'product';
		}

		$snapshot = array(
			'mode'       => $mode,
			'key'        => array(
				'detected' => ! empty( $state['key_detected'] ),
				'source'   => ! empty( $state['key_detected'] ) ? (string) ( $state['key_source'] ?? '' ) : '',
			),
			'platform'   => array(
				'identity_verified' => ! empty( $state['identity_verified'] ),
				'account_id'        => (string) ( $platform['account_id'] ?? '' ),
				'name'              => (string) ( $platform['name'] ?? '' ),
				'email'             => (string) ( $platform['email'] ?? '' ),
				'country'           => (string) ( $platform['country'] ?? '' ),
				'controller_type'   => $platform['controller_type'] ?? null,
				'mode'              => $mode,
			),
			'recipients' => $recipients,
			'routing'    => array(
				'scope'         => $scope,
				'global'        => $hasGlobalRoute,
				'product'       => $hasProductRoute,
				'recipient_ids' => $routed_ids,
				'unresolved_ids' => $unresolved_ids,
			),
			'recipient_state'  => 'unknown',
			'configured_state' => 'unknown',
			'ready'            => false,
		);

		return self::derive( $snapshot );
	}

	/**
	 * Recalculate all derived fields after a provider refresh.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private static function derive( array $snapshot ): array {
		$identity_ok = ! empty( $snapshot['platform']['identity_verified'] );
		$all_states  = array();
		$routed      = array();

		foreach ( $snapshot['recipients'] as $account_id => &$recipient ) {
			$capability              = self::capability( (string) ( $recipient['capability'] ?? 'unknown' ) );
			$recipient['capability'] = $capability;
			$recipient['selectable'] = $capability !== 'inactive';
			$recipient['ready']      = $identity_ok && $capability === 'active';
			$all_states[]            = $capability;
			if ( ! empty( $recipient['routed'] ) ) {
				$routed[] = $capability;
			}
		}
		unset( $recipient );

		$snapshot['configured_state'] = self::aggregate( $all_states );
		$snapshot['recipient_state']  = self::aggregate( $routed );

		$all_routed_ready = ! empty( $snapshot['routing']['recipient_ids'] )
			&& empty( $snapshot['routing']['unresolved_ids'] );
		foreach ( $snapshot['routing']['recipient_ids'] as $account_id ) {
			if ( empty( $snapshot['recipients'][ $account_id ]['ready'] ) ) {
				$all_routed_ready = false;
				break;
			}
		}

		$snapshot['ready'] = ! empty( $snapshot['key']['detected'] )
			&& $identity_ok
			&& $snapshot['routing']['scope'] !== 'none'
			&& $all_routed_ready;

		return $snapshot;
	}

	/**
	 * Apply an explicit provider result and refresh routed recipient capability.
	 *
	 * Callers are restricted to refresh()/integrationRefresh(); render-time paths
	 * never reach this provider-aware helper.
	 *
	 * @param array<string,mixed> $snapshot  Stored readiness snapshot.
	 * @param array<string,mixed> $detection Provider detection result.
	 * @param string              $mode      test|live.
	 * @return array<string,mixed>
	 */
	private static function refreshWithDetection(
		array $snapshot,
		array $detection,
		string $mode
	): array {
		if ( ! empty( $detection['source'] ) ) {
			$snapshot['key']['detected'] = true;
			$snapshot['key']['source']   = self::stringValue( $detection['source'] );
		}

		$identity_ok = self::detectionMatchesMode( $detection, $mode );
		$snapshot['platform'] = $identity_ok
			? array(
				'identity_verified' => true,
				'account_id'        => self::stringValue( $detection['account_id'] ?? '' ),
				'name'              => self::stringValue( $detection['name'] ?? '' ),
				'email'             => self::stringValue( $detection['email'] ?? '' ),
				'country'           => self::stringValue( $detection['country'] ?? '' ),
				'controller_type'   => $detection['controller_type'] ?? null,
				'mode'              => $mode,
			)
			: self::unverifiedPlatform( $mode );

		$secret = $identity_ok ? trim( self::stringValue( $detection['secret_key'] ?? '' ) ) : '';
		if ( $secret !== '' ) {
			try {
				$service = new StripeService( $secret );
				foreach ( $snapshot['routing']['recipient_ids'] as $account_id ) {
					if ( ! isset( $snapshot['recipients'][ $account_id ] ) ) {
						continue;
					}
					$snapshot['recipients'][ $account_id ]['capability'] = TransferEngine::resolveTransfersCapability( $service, (string) $account_id );
				}
			} catch ( \Throwable $e ) {
				foreach ( $snapshot['routing']['recipient_ids'] as $account_id ) {
					if ( isset( $snapshot['recipients'][ $account_id ] ) ) {
						$snapshot['recipients'][ $account_id ]['capability'] = 'unknown';
					}
				}
			}
		} else {
			foreach ( $snapshot['routing']['recipient_ids'] as $account_id ) {
				if ( isset( $snapshot['recipients'][ $account_id ] ) ) {
					$snapshot['recipients'][ $account_id ]['capability'] = 'unknown';
				}
			}
		}

		// $secret and $detection never enter the result.
		return self::derive( $snapshot );
	}

	/**
	 * Project one integration's key/identity scope into a mode snapshot.
	 *
	 * @param array<string,mixed>             $snapshot       Stored readiness snapshot.
	 * @param string                          $gateway_id      Gateway adapter id.
	 * @param string                          $mode            test|live.
	 * @param array{source:string,key:string} $effective       Effective transfer key.
	 * @param bool                            $shares_mode_key Whether the exact mode key is shared.
	 * @param array{account_id:string,name:string,email:string}|null $integration_identity Exact stored integration identity.
	 * @return array<string,mixed>
	 */
	private static function projectIntegrationSnapshot(
		array $snapshot,
		string $gateway_id,
		string $mode,
		array $effective,
		bool $shares_mode_key,
		?array $integration_identity = null
	): array {
		$snapshot['mode'] = $mode;
		$snapshot['key']  = array(
			'detected' => $effective['key'] !== '',
			'source'   => $effective['key'] !== '' ? $effective['source'] : '',
		);
		$integration_account_id = is_array( $integration_identity )
			? trim( self::stringValue( $integration_identity['account_id'] ?? '' ) )
			: '';
		if ( $integration_account_id !== '' ) {
			$snapshot['platform'] = array(
				'identity_verified' => true,
				'account_id'        => $integration_account_id,
				'name'              => self::stringValue( $integration_identity['name'] ?? '' ),
				'email'             => self::stringValue( $integration_identity['email'] ?? '' ),
				'country'           => '',
				'controller_type'   => null,
				'mode'              => $mode,
			);
			if ( ! $shares_mode_key ) {
				// Account rows/capabilities are currently mode-global. A distinct
				// platform key must not inherit another integration's cached green
				// recipient checks until that state is bound to this exact key.
				foreach ( $snapshot['recipients'] as &$recipient ) {
					$recipient['capability'] = 'unknown';
				}
				unset( $recipient );
			}
		} elseif ( ! $shares_mode_key ) {
			$snapshot['platform'] = self::unverifiedPlatform( $mode );
		}
		$snapshot['integration'] = array(
			'gateway_id'      => $gateway_id,
			'key_source'      => $effective['key'] !== '' ? $effective['source'] : '',
			'shares_mode_key' => $shares_mode_key,
			'identity_scope'  => $shares_mode_key ? 'mode' : 'integration',
		);

		return self::derive( $snapshot );
	}

	/**
	 * Resolve the exact readiness-key chain shipped for one integration and mode.
	 * This intentionally does not model every money-path compatibility fallback.
	 * Raw keys remain private and are used only for equality or an explicit probe.
	 *
	 * @param string $gateway_id Gateway adapter id.
	 * @param string $mode       test|live.
	 * @return array{source:string,key:string}
	 */
	private static function effectiveIntegrationKey( string $gateway_id, string $mode ): array {
		$is_test     = $mode === 'test';
		$option_map  = IntegrationModes::keyOptions();
		$option_pair = $option_map[ $gateway_id ] ?? null;
		$option_name = is_array( $option_pair )
			? trim( self::stringValue( $option_pair[ $is_test ? 0 : 1 ] ?? '' ) )
			: '';
		$override    = $option_name !== ''
			? array(
				'source' => $option_name,
				'key'    => self::stringValue( get_option( $option_name, '' ) ),
			)
			: null;

		if ( $gateway_id === 'wc_stripe' ) {
			$candidates = array();
			if ( $override !== null ) {
				$candidates[] = $override;
			}
			$candidates[] = array(
					'source' => $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key',
					'key'    => self::stringValue( get_option( $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key', '' ) ),
			);
		} elseif ( $gateway_id === 'wc_stripe_payment_plugins' ) {
			// This adapter's transfer accessor is override-only. Do not infer its
			// payment key as transfer-eligible when the SPP override is empty.
			$candidates = $override !== null ? array( $override ) : array();
		} elseif ( $gateway_id === 'fluentcart_stripe' ) {
			if ( $override !== null && trim( $override['key'] ) !== '' ) {
				return $override;
			}
			return self::modeKey( $mode );
		} else {
			if ( $override !== null && trim( $override['key'] ) !== '' ) {
				return $override;
			}
			return self::modeKey( $mode );
		}

		foreach ( $candidates as $candidate ) {
			$key = trim( self::stringValue( $candidate['key'] ?? '' ) );
			if ( $key !== '' ) {
				return array(
					'source' => self::stringValue( $candidate['source'] ?? '' ),
					'key'    => $key,
				);
			}
		}
		return array( 'source' => '', 'key' => '' );
	}

	/**
	 * Resolve the first stored candidate for one mode without probing Stripe.
	 *
	 * @param string $mode test|live.
	 * @return array{source:string,key:string}
	 */
	private static function modeKey( string $mode ): array {
		try {
			$candidates = PlatformDetector::candidateKeysByActualMode();
			foreach ( $candidates[ $mode ] ?? array() as $candidate ) {
				$key = trim( self::stringValue( $candidate['key'] ?? '' ) );
				if ( $key === '' ) {
					continue;
				}
				return array(
					'source' => self::stringValue( $candidate['source'] ?? '' ),
					'key'    => $key,
				);
			}
		} catch ( \Throwable $e ) {
			return array( 'source' => '', 'key' => '' );
		}
		return array( 'source' => '', 'key' => '' );
	}

	/**
	 * Return a secret-free unverified identity projection.
	 *
	 * @param string $mode test|live.
	 * @return array<string,mixed>
	 */
	private static function unverifiedPlatform( string $mode ): array {
		return array(
			'identity_verified' => false,
			'account_id'        => '',
			'name'              => '',
			'email'             => '',
			'country'           => '',
			'controller_type'   => null,
			'mode'              => $mode,
		);
	}

	/**
	 * A successful probe is valid only for the mode the caller requested.
	 *
	 * @param array<string,mixed> $detection
	 */
	private static function detectionMatchesMode( array $detection, string $mode ): bool {
		return ! empty( $detection['ok'] )
			&& ! empty( $detection['can_list_connected'] )
			&& trim( self::stringValue( $detection['account_id'] ?? '' ) ) !== ''
			&& self::stringValue( $detection['mode'] ?? '' ) === $mode;
	}

	/**
	 * Resolve one stored mode only when its exact key source and fingerprint
	 * still match. Historic unbound identities remain visible through the legacy
	 * scalar options for compatibility, but cannot make readiness green.
	 *
	 * @return array{account_id:string,name:string,email:string}
	 */
	private static function storedPlatformIdentity(
		string $mode,
		string $source,
		string $secret_key
	): array {
		$source     = trim( $source );
		$secret_key = trim( $secret_key );
		if ( $source === '' || $secret_key === '' ) {
			return self::emptyIdentity();
		}

		$identities = get_option( self::PLATFORM_IDENTITIES_OPTION, array() );
		$record     = is_array( $identities )
			&& isset( $identities[ $mode ] )
			&& is_array( $identities[ $mode ] )
			? $identities[ $mode ]
			: array();
		$stored_source = trim( self::stringValue( $record['key_source'] ?? '' ) );
		$fingerprint   = trim( self::stringValue( $record['key_fingerprint'] ?? '' ) );
		if (
			$stored_source === ''
			|| $fingerprint === ''
			|| ! hash_equals( $stored_source, $source )
			|| ! hash_equals( $fingerprint, self::integrationKeyFingerprint( $secret_key ) )
		) {
			return self::emptyIdentity();
		}

		return array(
			'account_id' => trim( self::stringValue( $record['account_id'] ?? '' ) ),
			'name'       => self::stringValue( $record['name'] ?? '' ),
			'email'      => self::stringValue( $record['email'] ?? '' ),
		);
	}

	/**
	 * Resolve an identity only when gateway, mode, source, and key all match.
	 *
	 * @return array{account_id:string,name:string,email:string}
	 */
	private static function storedIntegrationIdentity(
		string $gateway_id,
		string $mode,
		string $source,
		string $secret_key
	): array {
		$gateway_id = trim( $gateway_id );
		$source     = trim( $source );
		$secret_key = trim( $secret_key );
		if (
			$gateway_id === ''
			|| ! in_array( $mode, array( 'test', 'live' ), true )
			|| $source === ''
			|| $secret_key === ''
		) {
			return self::emptyIdentity();
		}

		$identities   = get_option( self::PLATFORM_IDENTITIES_OPTION, array() );
		$integrations = is_array( $identities )
			&& isset( $identities[ self::INTEGRATION_IDENTITIES_KEY ] )
			&& is_array( $identities[ self::INTEGRATION_IDENTITIES_KEY ] )
			? $identities[ self::INTEGRATION_IDENTITIES_KEY ]
			: array();
		$gateway      = isset( $integrations[ $gateway_id ] ) && is_array( $integrations[ $gateway_id ] )
			? $integrations[ $gateway_id ]
			: array();
		$modes        = isset( $gateway[ $mode ] ) && is_array( $gateway[ $mode ] )
			? $gateway[ $mode ]
			: array();
		$record       = isset( $modes[ $source ] ) && is_array( $modes[ $source ] )
			? $modes[ $source ]
			: array();
		$stored_fingerprint = self::stringValue( $record['key_fingerprint'] ?? '' );
		$expected_fingerprint = self::integrationKeyFingerprint( $secret_key );
		if (
			$stored_fingerprint === ''
			|| ! hash_equals( $stored_fingerprint, $expected_fingerprint )
		) {
			return self::emptyIdentity();
		}

		$account_id = trim( self::stringValue( $record['account_id'] ?? '' ) );
		if ( $account_id === '' ) {
			return self::emptyIdentity();
		}
		return array(
			'account_id' => $account_id,
			'name'       => self::stringValue( $record['name'] ?? '' ),
			'email'      => self::stringValue( $record['email'] ?? '' ),
		);
	}

	/**
	 * Produce the non-reversible key binding stored with an integration identity.
	 */
	private static function integrationKeyFingerprint( string $secret_key ): string {
		return hash( 'sha256', trim( $secret_key ) );
	}

	/**
	 * @return array{account_id:string,name:string,email:string}
	 */
	private static function emptyIdentity(): array {
		return array(
			'account_id' => '',
			'name'       => '',
			'email'      => '',
		);
	}

	/**
	 * @param array{account_id:string,name:string,email:string} $identity
	 */
	private static function writeLegacyIdentity( array $identity, string $mode ): void {
		update_option( 'spp_platform_account_id', $identity['account_id'] );
		update_option( 'spp_platform_account_name', $identity['name'] );
		update_option( 'spp_platform_account_email', $identity['email'] );
		update_option( 'spp_platform_confirmed_mode', $mode );
	}

	/**
	 * Normalize cached states without ever promoting uncertainty to active.
	 *
	 * @param array<string,mixed> $caps
	 */
	private static function storedCapability( array $caps, string $account_id, string $mode ): string {
		$account = isset( $caps[ $account_id ] ) && is_array( $caps[ $account_id ] )
			? $caps[ $account_id ]
			: array();
		$stored  = self::stringValue( $account[ $mode ] ?? '' );
		if ( $stored === 'active' ) {
			return 'active';
		}
		if ( $stored === 'present-inactive' || $stored === 'inactive' || $stored === 'absent' ) {
			return 'inactive';
		}
		return 'unknown';
	}

	private static function capability( string $state ): string {
		return in_array( $state, array( 'active', 'inactive' ), true ) ? $state : 'unknown';
	}

	/**
	 * @param array<int,string> $states
	 */
	private static function aggregate( array $states ): string {
		if ( empty( $states ) ) {
			return 'unknown';
		}
		if ( in_array( 'inactive', $states, true ) ) {
			return 'inactive';
		}
		if ( in_array( 'unknown', $states, true ) ) {
			return 'unknown';
		}
		return 'active';
	}

	private static function mode( string $mode ): string {
		return $mode === 'test' ? 'test' : 'live';
	}

	/**
	 * Malformed options are absent readiness facts, never printable arrays.
	 *
	 * @param mixed $value
	 */
	private static function stringValue( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param array<int,mixed> $values
	 * @return array<int,string>
	 */
	private static function ids( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			$value = trim( self::stringValue( $value ) );
			if ( $value !== '' ) {
				$out[] = $value;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Keep only global recipients whose row can execute a positive subtotal or
	 * shipping transfer. This mirrors the two TransferEngine passes without
	 * treating a selected-but-zero row as configured routing.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,string>
	 */
	private static function globalAccountIdsFromRows( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$account_id = trim( self::stringValue( $row['bsd_connected_account_id'] ?? '' ) );
			if ( $account_id === '' ) {
				continue;
			}

			$product_rule = self::ruleIsPositive(
				$row['bsd_spscwt_type'] ?? '',
				$row['bsd_spscwt_percentage_amount'] ?? '',
				$row['bsd_spscwt_percentage_amount'] ?? ''
			);
			$shipping_rule = self::ruleIsPositive(
				$row['bsd_global_shipping_type'] ?? '',
				$row['bsd_global_shipping_percentage_amount'] ?? '',
				$row['bsd_global_shipping_percentage_amount'] ?? ''
			);
			if ( $product_rule || $shipping_rule ) {
				$ids[] = $account_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Native Woo fee routing emits a synthetic product recipient only for a
	 * named fee, non-empty destination, and positive percentage. Keep the same
	 * defaults and first-match semantics without inspecting any order.
	 *
	 * @param mixed $rules
	 * @return array<int,string>
	 */
	private static function feeAccountIdsFromRules( $rules ): array {
		if ( ! is_array( $rules ) ) {
			return array();
		}

		$ids   = array();
		$names = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$name       = strtolower( trim( self::stringValue( $rule['fee_name'] ?? '' ) ) );
			$account_id = trim( self::stringValue( $rule['account'] ?? '' ) );
			if ( $name === '' || $account_id === '' || isset( $names[ $name ] ) ) {
				continue;
			}

			$raw_percent = $rule['percent'] ?? '';
			$percent     = $raw_percent === '' ? 100 : $raw_percent;
			if ( ! self::positiveNumber( $percent ) ) {
				continue;
			}

			$names[ $name ] = true;
			$ids[]          = $account_id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * sc-6999: connected accounts referenced by ENABLED field-value routing
	 * rules — included alongside the default product destinations so readiness
	 * cannot turn green while a possible routed recipient is inactive (the
	 * SC-7441 rule). A disabled card contributes nothing: a rule that cannot
	 * fire must not block readiness. Duplicate-match rows are skipped
	 * first-wins, mirroring the runtime lookup; the simpler strtolower dedupe
	 * here can only OVER-include accounts relative to the runtime's normalizer,
	 * which is the fail-safe direction for a readiness check.
	 *
	 * @param mixed $option Raw spp_field_routing option value.
	 * @return array<int,string>
	 */
	private static function fieldRoutingAccountIdsFromRules( $option ): array {
		if ( ! is_array( $option ) ) {
			return array();
		}
		$enabled = isset( $option['enabled'] ) && is_scalar( $option['enabled'] ) ? (string) $option['enabled'] : '0';
		if ( '1' !== $enabled ) {
			return array();
		}
		$rules = ( isset( $option['rules'] ) && is_array( $option['rules'] ) ) ? $option['rules'] : array();

		$ids     = array();
		$matches = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$match      = strtolower( trim( self::stringValue( $rule['match'] ?? '' ) ) );
			$account_id = trim( self::stringValue( $rule['account'] ?? '' ) );
			if ( $match === '' || $account_id === '' || isset( $matches[ $match ] ) ) {
				continue;
			}
			$matches[ $match ] = true;
			$ids[]             = $account_id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Read executable product/variation routes in a bounded number of queries.
	 * Only published Woo/FluentCart products can create a current route; stale
	 * draft, private, and trashed metadata must not block readiness. PEWC groups
	 * are configuration records rather than storefront products, so their status
	 * remains governed by the PEWC runtime gate. Dokan supplier metadata is read
	 * only from those published Woo products, and its stored-only account
	 * precedence remains mode-agnostic to match supplier injection.
	 *
	 * @param array<int,string> $stored_account_ids
	 * @return array<int,string>
	 */
	private static function productAccountIds( array $stored_account_ids = array(), string $mode = 'live' ): array {
		global $wpdb;
		if ( ! is_object( $wpdb )
			|| empty( $wpdb->postmeta )
			|| empty( $wpdb->posts )
			|| ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}

		$postmeta_rows   = array();
		$fluent_rows     = array();
		$user_meta_rows  = array();
		$dokan_runtime   = self::dokanSupplierRuntime();
		$pewc_enabled    = self::pewcRuntimeEnabled();
		$stored_ids      = self::ids( $stored_account_ids );
		$mode            = self::mode( $mode );
		$is_multisite    = function_exists( 'is_multisite' ) && is_multisite();
		$site_user_accounts = array();
		$site_storage_users = array();
		$site_mappings = ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		if ( is_array( $site_mappings ) ) {
			foreach ( $site_mappings as $user_id => $row ) {
				$version = is_array( $row ) ? ( $row[ self::SITE_STORAGE_VERSION_KEY ] ?? null ) : null;
				if ( (int) $user_id <= 0 || ! is_int( $version ) || $version < self::SITE_STORAGE_VERSION ) {
					continue;
				}
				$site_storage_users[ (int) $user_id ] = true;
				$account_id = trim( self::stringValue( $row[ $mode ] ?? '' ) );
				if ( $account_id !== '' ) {
					$site_user_accounts[ (int) $user_id ] = $account_id;
				}
			}
		}
		sort( $stored_ids, SORT_STRING );
		self::registerProductRouteCacheInvalidation();
		$posts_last_changed = function_exists( 'wp_cache_get_last_changed' )
			? (string) wp_cache_get_last_changed( 'posts' )
			: '';
		$users_last_changed = ! empty( $dokan_runtime['enabled'] )
			&& function_exists( 'wp_cache_get_last_changed' )
			? (string) wp_cache_get_last_changed( 'users' )
			: '';
		$cache_context = hash(
			'sha256',
			serialize(
				array(
					'stored_ids'         => $stored_ids,
					'mode'               => $mode,
						'multisite'          => $is_multisite,
						'site_user_accounts' => $site_user_accounts,
						'site_storage_users'  => $site_storage_users,
					'dokan'              => $dokan_runtime,
					'pewc'               => $pewc_enabled,
					'posts_last_changed' => $posts_last_changed,
					'users_last_changed' => $users_last_changed,
				)
			)
		);
		$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		foreach ( self::$product_route_cache as $entry ) {
			if (
				$entry['wpdb'] === $wpdb
				&& $entry['prefix'] === $prefix
				&& hash_equals( $entry['context'], $cache_context )
			) {
				return $entry['ids'];
			}
		}

		try {
			$postmeta_rows = $wpdb->get_results(
				"SELECT pm.meta_id, pm.post_id, p.post_type, p.post_status, pm.meta_key, pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE (
					p.post_type IN ('product', 'product_variation', 'fluent-products')
					AND p.post_status = 'publish'
					AND pm.meta_key IN (
							'_bsd_spscwt_product_connected_account',
							'_bsd_spscwt_product_type',
							'_stripe_connect_split_pay_transfer_percentage',
							'_bsd_spscwt_product_amount',
							'_bsd_spscwt_shipping_type',
							'_bsd_prod_shipping_percentage',
							'_bsd_spscwt_shipping_amount',
							'_bsd_prod_shipping_amount',
							'_bsd_spp_dokan_supplier_vendor_id',
							'_bsd_spp_dokan_supplier_type',
							'_bsd_spp_dokan_supplier_value'
						)
					)
					OR (
						p.post_type = 'pewc_group'
						AND pm.meta_key = 'spp_connected_accounts'
					)
				ORDER BY pm.meta_id ASC",
				ARRAY_A
			);

			$fluent_table = $wpdb->prefix . 'fct_product_meta';
			if ( method_exists( $wpdb, 'get_var' )
				&& method_exists( $wpdb, 'prepare' )
				&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $fluent_table ) ) === $fluent_table ) {
				// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- identifier is the trusted wpdb prefix plus a fixed plugin table suffix.
				$fluent_rows = $wpdb->get_results(
					"SELECT fm.id AS meta_id, fm.object_id AS post_id, p.post_type, p.post_status, fm.meta_value
					FROM {$fluent_table} fm
					INNER JOIN {$wpdb->posts} p ON p.ID = fm.object_id
					WHERE p.post_type = 'fluent-products'
						AND p.post_status = 'publish'
						AND fm.object_type = 'product_integration'
						AND fm.meta_key = 'split_pay_connect'
					ORDER BY fm.id ASC",
					ARRAY_A
				);
			}

			if ( ! empty( $dokan_runtime['enabled'] )
				&& ! empty( $wpdb->usermeta )
				&& method_exists( $wpdb, 'get_results' ) ) {
				$user_meta_rows = $wpdb->get_results(
					"SELECT umeta_id, user_id, meta_key, meta_value
					FROM {$wpdb->usermeta}
					WHERE meta_key IN (
						'account_id',
						'_spp_dokan_adopt_optout',
						'_dokan_stripe_express_account_info',
						'_dokan_stripe_express_test_account_info',
						'_dokan_stripe_express_account_id',
						'_dokan_stripe_express_test_account_id',
						'dokan_connected_vendor_id'
					)
					ORDER BY umeta_id ASC",
					ARRAY_A
				);
			}
		} catch ( \Throwable $e ) {
			return array();
		}

		$ids = self::productAccountIdsFromRows(
			(array) $postmeta_rows,
			(array) $fluent_rows,
			array(
				'pewc_enabled'           => $pewc_enabled,
				'dokan_supplier_enabled' => ! empty( $dokan_runtime['enabled'] ),
				'dokan_auto_adopt'       => ! empty( $dokan_runtime['auto_adopt'] ),
				'stored_account_ids'     => $stored_ids,
				'user_meta_rows'         => (array) $user_meta_rows,
				'site_user_accounts'     => $site_user_accounts,
				'site_storage_users'      => $site_storage_users,
				'multisite'              => $is_multisite,
			)
		);

		self::$product_route_cache[] = array(
			'wpdb'    => $wpdb,
			'prefix'  => $prefix,
			'context' => $cache_context,
			'ids'     => $ids,
		);
		if ( count( self::$product_route_cache ) > self::PRODUCT_ROUTE_CACHE_LIMIT ) {
			array_shift( self::$product_route_cache );
		}
		return $ids;
	}

	/**
	 * Invalidate the render memo whenever its post/user routing inputs change in
	 * this request. Last-changed values above cover normal WordPress cache
	 * invalidation; these hooks also cover metadata writes that do not advance a
	 * core last-changed key.
	 */
	private static function registerProductRouteCacheInvalidation(): void {
		if ( self::$product_route_cache_hooks_registered || ! function_exists( 'add_action' ) ) {
			return;
		}

		$flush = static function (): void {
			self::$product_route_cache = array();
		};
		foreach (
			array(
				'added_post_meta',
				'updated_post_meta',
				'deleted_post_meta',
				'transition_post_status',
				'clean_post_cache',
				'added_user_meta',
				'updated_user_meta',
				'deleted_user_meta',
				'switch_blog',
			) as $hook
		) {
			add_action( $hook, $flush, PHP_INT_MAX, 0 );
		}
		self::$product_route_cache_hooks_registered = true;
	}

	/**
	 * Deterministically project queried postmeta and FluentCart rows into the
	 * recipient ids whose configured slot can execute.
	 *
	 * @param array<int,array<string,mixed>> $postmeta_rows
	 * @param array<int,array<string,mixed>> $fluent_rows
	 * @param array<string,mixed>             $runtime
	 * @return array<int,string>
	 */
	private static function productAccountIdsFromRows(
		array $postmeta_rows,
		array $fluent_rows,
		array $runtime = array()
	): array {
		$products = array();
		$ids      = array();
		foreach ( $postmeta_rows as $row ) {
			$post_type = self::stringValue( $row['post_type'] ?? '' );
			$meta_key  = self::stringValue( $row['meta_key'] ?? '' );
			if ( $post_type === 'pewc_group' ) {
				if ( ! empty( $runtime['pewc_enabled'] ) && $meta_key === 'spp_connected_accounts' ) {
					$account_id = trim( self::stringValue( $row['meta_value'] ?? '' ) );
					if ( $account_id !== '' ) {
						$ids[] = $account_id;
					}
				}
				continue;
			}

			if ( ! self::isRoutingProduct( $row ) ) {
				continue;
			}

			$post_id  = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id <= 0 || $meta_key === '' ) {
				continue;
			}
			if ( ! isset( $products[ $post_id ] ) ) {
				$products[ $post_id ] = array(
					'post_type'                => $post_type,
					'meta'                     => array(),
					'supplier'                 => array(),
					'legacy_shipping_nonempty' => false,
				);
			}
			if ( in_array(
				$meta_key,
				array(
					'_bsd_spp_dokan_supplier_vendor_id',
					'_bsd_spp_dokan_supplier_type',
					'_bsd_spp_dokan_supplier_value',
				),
				true
			) ) {
				if ( ! array_key_exists( $meta_key, $products[ $post_id ]['supplier'] ) ) {
					$products[ $post_id ]['supplier'][ $meta_key ] = self::stringValue( $row['meta_value'] ?? '' );
				}
				continue;
			}
			if ( ! array_key_exists( $meta_key, $products[ $post_id ]['meta'] ) ) {
				$products[ $post_id ]['meta'][ $meta_key ] = self::parallelArray( $row['meta_value'] ?? '' );
				if ( $meta_key === '_bsd_prod_shipping_amount' ) {
					$products[ $post_id ]['legacy_shipping_nonempty'] = self::metaValueIsNonempty( $row['meta_value'] ?? '' );
				}
			}
		}

		$fluent = array();
		foreach ( $fluent_rows as $row ) {
			if ( ! self::isRoutingProduct( $row )
				|| self::stringValue( $row['post_type'] ?? '' ) !== 'fluent-products' ) {
				continue;
			}
			$post_id = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id <= 0 || isset( $fluent[ $post_id ] ) ) {
				continue;
			}
			$fluent[ $post_id ] = self::stringValue( $row['meta_value'] ?? '' );
			if ( ! isset( $products[ $post_id ] ) ) {
				$products[ $post_id ] = array(
					'post_type'                => 'fluent-products',
					'meta'                     => array(),
					'supplier'                 => array(),
					'legacy_shipping_nonempty' => false,
				);
			}
		}

		$user_meta = self::dokanUserMetaMap( (array) ( $runtime['user_meta_rows'] ?? array() ) );
		foreach ( $products as $post_id => $product ) {
			$post_type                = (string) $product['post_type'];
			$meta                     = (array) $product['meta'];
			$legacy_shipping_nonempty = ! empty( $product['legacy_shipping_nonempty'] );

			if ( $post_type === 'fluent-products' && isset( $fluent[ $post_id ] ) ) {
				$data       = json_decode( $fluent[ $post_id ], true );
				$account_id = is_array( $data )
					? trim( self::stringValue( $data['connected_account'] ?? '' ) )
					: '';
				if ( $account_id !== '' ) {
					if ( self::ruleIsPositive(
						$data['transfer_type'] ?? 'percentage',
						$data['transfer_percentage'] ?? '',
						$data['transfer_amount'] ?? ''
					) ) {
						$ids[] = $account_id;
					}
					// A valid FC integration row is authoritative even when its
					// selected rule is zero. FC runtime also skips shipping after
					// a zero product transfer, so shipping-only is not routing.
					continue;
				}
			}

			$allow_shipping        = $post_type !== 'fluent-products';
			$allow_legacy_shipping = $post_type === 'product_variation';
			$ids = array_merge(
				$ids,
				self::postmetaAccountIds(
					$meta,
					$allow_shipping,
					$allow_legacy_shipping,
					$legacy_shipping_nonempty
				)
			);

			if ( ! empty( $runtime['dokan_supplier_enabled'] ) && $post_type !== 'fluent-products' ) {
				$supplier  = (array) ( $product['supplier'] ?? array() );
				$vendor_id = (int) ( $supplier['_bsd_spp_dokan_supplier_vendor_id'] ?? 0 );
				$value     = $supplier['_bsd_spp_dokan_supplier_value'] ?? '';
				if ( $vendor_id > 0
					&& self::positiveNumber( $value ) ) {
					$account_id = self::dokanSupplierAccountId(
						$vendor_id,
						$user_meta,
						self::ids( (array) ( $runtime['stored_account_ids'] ?? array() ) ),
						! empty( $runtime['dokan_auto_adopt'] ),
							(array) ( $runtime['site_user_accounts'] ?? array() ),
							! empty( $runtime['multisite'] ),
							(array) ( $runtime['site_storage_users'] ?? array() )
					);
					if ( $account_id !== '' ) {
						$ids[] = $account_id;
					}
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function isRoutingProduct( array $row ): bool {
		return in_array(
			self::stringValue( $row['post_type'] ?? '' ),
			array( 'product', 'product_variation', 'fluent-products' ),
			true
		) && self::stringValue( $row['post_status'] ?? '' ) === 'publish';
	}

	/**
	 * @param array<string,array<mixed>> $meta
	 * @param bool                       $allow_shipping
	 * @param bool                       $allow_legacy_shipping
	 * @param bool                       $legacy_shipping_nonempty
	 * @return array<int,string>
	 */
	private static function postmetaAccountIds(
		array $meta,
		bool $allow_shipping,
		bool $allow_legacy_shipping,
		bool $legacy_shipping_nonempty
	): array {
		$accounts = $meta['_bsd_spscwt_product_connected_account'] ?? array();
		$types    = $meta['_bsd_spscwt_product_type'] ?? array();
		$percents = $meta['_stripe_connect_split_pay_transfer_percentage'] ?? array();
		$amounts  = $meta['_bsd_spscwt_product_amount'] ?? array();
		$ship_types    = $meta['_bsd_spscwt_shipping_type'] ?? array();
		$ship_percents = $meta['_bsd_prod_shipping_percentage'] ?? array();
		$ship_amounts  = $meta['_bsd_spscwt_shipping_amount'] ?? array();
		if ( $allow_legacy_shipping && $legacy_shipping_nonempty ) {
			// Variation/subscription-variation runtime prefers the legacy array
			// when it contains at least one non-blank scalar, otherwise modern.
			$ship_amounts = $meta['_bsd_prod_shipping_amount'] ?? array();
		}

		if ( ! is_array( $accounts ) ) {
			return array();
		}

		$ids = array();
		foreach ( $accounts as $slot => $value ) {
			$account_id = trim( self::stringValue( $value ) );
			if ( $account_id === '' ) {
				continue;
			}

			$product_rule = self::ruleIsPositive(
				self::slot( $types, $slot ),
				self::slot( $percents, $slot ),
				self::slot( $amounts, $slot )
			);
			$shipping_rule = $allow_shipping && self::ruleIsPositive(
				self::slot( $ship_types, $slot ),
				self::slot( $ship_percents, $slot ),
				self::slot( $ship_amounts, $slot )
			);
			if ( $product_rule || $shipping_rule ) {
				$ids[] = $account_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function dokanUserMetaMap( array $rows ): array {
		$users = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user_id  = (int) ( $row['user_id'] ?? 0 );
			$meta_key = self::stringValue( $row['meta_key'] ?? '' );
			if ( $user_id <= 0 || $meta_key === '' || isset( $users[ $user_id ][ $meta_key ] ) ) {
				continue;
			}
			$users[ $user_id ][ $meta_key ] = $row['meta_value'] ?? '';
		}
		return $users;
	}

	/**
	 * Read-only mirror of Dokan VendorAccountResolver's destination precedence.
	 *
	 * @param array<int,array<string,mixed>> $user_meta
	 * @param array<int,string>              $stored_account_ids
	 */
	private static function dokanSupplierAccountId(
		int $vendor_id,
		array $user_meta,
		array $stored_account_ids,
		bool $auto_adopt,
		array $site_user_accounts = array(),
		bool $multisite = false,
		array $site_storage_users = array()
	): string {
		$meta = (array) ( $user_meta[ $vendor_id ] ?? array() );

		$site_storage = ! empty( $site_storage_users[ $vendor_id ] );
		$explicit = $site_storage
			? trim( self::stringValue( $site_user_accounts[ $vendor_id ] ?? '' ) )
			: trim( self::stringValue( maybe_unserialize( $meta['account_id'] ?? '' ) ) );
		if ( $explicit !== '' && in_array( $explicit, $stored_account_ids, true ) ) {
			return $explicit;
		}
		if ( $site_storage ) {
			return '';
		}
		if ( ! $auto_adopt || ! empty( maybe_unserialize( $meta['_spp_dokan_adopt_optout'] ?? '' ) ) ) {
			return '';
		}

		// Supplier injection calls accountIdForVendor() mode-agnostically. Mirror
		// its live-then-test Express precedence; local() mode-normalizes the result
		// through ConnectedAccounts before judging the selected mode.
		foreach ( array( '_dokan_stripe_express_account_info', '_dokan_stripe_express_test_account_info' ) as $info_key ) {
			$info = maybe_unserialize( $meta[ $info_key ] ?? '' );
			if ( is_array( $info ) ) {
				$account_id = trim( self::stringValue( $info['account_id'] ?? '' ) );
				if ( strpos( $account_id, 'acct_' ) === 0 ) {
					return $account_id;
				}
			}
		}

		foreach ( array( '_dokan_stripe_express_account_id', '_dokan_stripe_express_test_account_id' ) as $flat_key ) {
			$account_id = trim( self::stringValue( maybe_unserialize( $meta[ $flat_key ] ?? '' ) ) );
			if ( strpos( $account_id, 'acct_' ) === 0 ) {
				return $account_id;
			}
		}

		$account_id = trim( self::stringValue( maybe_unserialize( $meta['dokan_connected_vendor_id'] ?? '' ) ) );
		return strpos( $account_id, 'acct_' ) === 0 ? $account_id : '';
	}

	/**
	 * Stored-only Dokan feature state. Detection mirrors the adapter hook gates
	 * without instantiating its resolver (which may adopt/catalog an account).
	 *
	 * @return array{enabled:bool,auto_adopt:bool}
	 */
	private static function dokanSupplierRuntime(): array {
		$settings = function_exists( 'get_option' )
			? get_option( 'spp_marketplace_settings', array() )
			: array();
		$settings = is_array( $settings ) ? $settings : array();

		$present = defined( 'DOKAN_PLUGIN_VERSION' )
			|| defined( 'WEDOCS_DOKAN_PLUGIN_VERSION' )
			|| class_exists( 'WeDevs_Dokan', false );
		$legacy = class_exists( 'Dokan_Stripe_Connect', false )
			|| class_exists( '\WeDevs\DokanPro\Modules\Stripe\Module', false )
			|| class_exists( 'WeDevs\DokanPro\Modules\Stripe\Module', false );
		$express = defined( 'DOKAN_STRIPE_EXPRESS_FILE' )
			|| class_exists( '\WeDevs\DokanPro\Modules\StripeExpress\Module', false )
			|| class_exists( 'WeDevs\DokanPro\Modules\StripeExpress\Module', false );
		$premium = false;
		if ( function_exists( '\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs' ) ) {
			try {
				$fs      = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs();
				$premium = is_object( $fs )
					&& method_exists( $fs, 'is__premium_only' )
					&& method_exists( $fs, 'can_use_premium_code' )
					&& $fs->is__premium_only()
					&& $fs->can_use_premium_code();
			} catch ( \Throwable $e ) {
				$premium = false;
			}
		}

		$master   = self::stringValue( $settings['spp_dokan_enabled'] ?? '0' ) === '1';
		$supplier = self::stringValue( $settings['spp_dokan_enable_supplier'] ?? '1' ) === '1';
		$adopt    = self::stringValue( $settings['spp_dokan_adopt_connections'] ?? '1' ) === '1';

		return array(
			'enabled'    => $present && $premium && $master && $supplier && ! ( $legacy && ! $express ),
			'auto_adopt' => $adopt,
		);
	}

	private static function pewcRuntimeEnabled(): bool {
		$plugin = 'product-extras-for-woocommerce/product-extras-for-woocommerce.php';
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin ) ) {
			return true;
		}

		$active = function_exists( 'get_option' ) ? get_option( 'active_plugins', array() ) : array();
		if ( is_array( $active ) && in_array( $plugin, $active, true ) ) {
			return true;
		}

		$network = function_exists( 'get_site_option' )
			? get_site_option( 'active_sitewide_plugins', array() )
			: array();
		return is_array( $network ) && isset( $network[ $plugin ] );
	}

	/**
	 * @param array<mixed> $values
	 * @param int|string   $slot
	 * @return mixed
	 */
	private static function slot( array $values, $slot ) {
		return array_key_exists( $slot, $values ) ? $values[ $slot ] : '';
	}

	/**
	 * @param mixed $type
	 * @param mixed $percentage
	 * @param mixed $amount
	 */
	private static function ruleIsPositive( $type, $percentage, $amount ): bool {
		$type = self::stringValue( $type );
		if ( $type === 'percentage' ) {
			return self::positiveNumber( $percentage );
		}
		if ( $type === 'amount' ) {
			return self::positiveNumber( $amount );
		}
		return false;
	}

	/**
	 * @param mixed $value
	 */
	private static function positiveNumber( $value ): bool {
		return is_scalar( $value )
			&& is_numeric( $value )
			&& is_finite( (float) $value )
			&& (float) $value > 0;
	}

	/**
	 * Decode only serialized arrays; malformed/scalar metadata cannot configure
	 * an index-aligned route.
	 *
	 * @param mixed $value
	 * @return array<mixed>
	 */
	private static function parallelArray( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || $value === '' ) {
			return array();
		}

		$decoded = maybe_unserialize( $value );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Match WCOrderAdapter's exact variation shipping precedence: the legacy key
	 * wins only when its array contains at least one non-blank scalar value.
	 *
	 * @param mixed $value
	 */
	private static function metaValueIsNonempty( $value ): bool {
		$value = maybe_unserialize( $value );
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( is_scalar( $item ) && trim( (string) $item ) !== '' ) {
				return true;
			}
		}
		return false;
	}
}
