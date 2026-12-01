<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PlatformDetector — the one reusable, side-effect-free answer to
 * "is this secret key a real Stripe PLATFORM key, and what account is it?".
 *
 * 3.8.0 (Universal Stripe Gateway): the detection logic used to live inline
 * inside BSD_SCA::get_initial_accounts(). It is lifted here so the engine, the
 * key migration, the onboarding sync, and (later) the wizard/preflight all
 * answer the question identically, and so every Stripe call goes through
 * {@see StripeService} (SDK-collision-safe — never `new \Stripe\StripeClient`).
 *
 * This service is PURE: it reads wp_options and calls Stripe, but it NEVER
 * writes to the DB. Persisting the confirmed identity is the caller's job.
 *
 * The candidate key order is the historical, back-compat order:
 *   1. canonical SPP key   — spp_wc_stripe_{test,live}_secret_key
 *   2. legacy SPP key      — stripe_{test_,}api_secret_key
 *   3. WC Stripe settings  — woocommerce_stripe_settings.{test_secret_key,secret_key}
 *      (flagged OAuth-scoped: a key the merchant connected via "Connect with
 *      Stripe" cannot list connected accounts, which is the actionable notice
 *      case below.)
 *
 * @since 3.8.0
 */
class PlatformDetector {

	/**
	 * Stripe's rejection when a key belongs to a connected account under another
	 * platform (so it cannot enumerate connected accounts). Matched
	 * case-insensitively as a substring — the full message includes the account
	 * id and varies, but this clause is stable.
	 */
	private const OAUTH_SCOPED_NEEDLE = "connected accounts of your platform's connected accounts";

	/**
	 * Return the Stripe mode encoded by an actual secret/restricted key prefix.
	 *
	 * This intentionally has no settings fallback: when a caller is about to
	 * stamp provider data with a mode, only the key that made the Stripe request
	 * is authoritative. Unknown or malformed prefixes therefore return ''.
	 *
	 * @since 3.8.4
	 * @return string 'test'|'live'|''
	 */
	public static function secretKeyMode( string $secretKey ): string {
		$secretKey = trim( $secretKey );
		if ( strpos( $secretKey, 'sk_test_' ) === 0 || strpos( $secretKey, 'rk_test_' ) === 0 ) {
			return 'test';
		}
		if ( strpos( $secretKey, 'sk_live_' ) === 0 || strpos( $secretKey, 'rk_live_' ) === 0 ) {
			return 'live';
		}
		return '';
	}

	/**
	 * Probe a single secret key. Pure — no DB writes, no notices.
	 *
	 * @param string $secretKey Stripe secret key (sk_/rk_, test or live).
	 * @return array{
	 *   ok:bool, account_id:string, name:string, email:string, country:string,
	 *   mode:string, controller_type:?string, can_list_connected:bool,
	 *   is_oauth_scoped:bool, error:string, failure:string
	 * }
	 *
	 * `failure` (3.8.8) is a fixed, secret-free reason code for a failed probe,
	 * so the settings screens can say what is wrong instead of one general
	 * message: connected_account_key, linked_to_platform, connect_not_enabled,
	 * missing_permission, key_rejected, provider_unreachable or unknown. It is ''
	 * when the probe succeeded. `error` keeps its historical value.
	 */
	public static function probe( string $secretKey ): array {
		$result = array(
			'ok'                 => false,
			'account_id'         => '',
			'name'               => '',
			'email'              => '',
			'country'            => '',
			'mode'               => '',
			'controller_type'    => null,
			'can_list_connected' => false,
			'is_oauth_scoped'    => false,
			'error'              => '',
			'failure'            => '',
		);

		$secretKey = trim( $secretKey );
		if ( $secretKey === '' ) {
			$result['error']   = 'empty_key';
			$result['failure'] = 'unknown';
			return $result;
		}

		// Mode is derived only from the key prefix. Do not fall back to a gateway
		// setting when the actual credential has an unknown/malformed prefix.
		$result['mode'] = self::secretKeyMode( $secretKey );

		// Which Stripe call was in flight, so a failure can be classified: an
		// error while LISTING connected accounts (after the key read its own
		// account) means the account itself can't act as a Connect platform.
		$stage = 'account';
		try {
			$service = new StripeService( $secretKey );
			$account = $service->retrieveAccount( 'self' );

			$result['account_id'] = isset( $account->id ) ? (string) $account->id : '';
			$result['email']      = ! empty( $account->email ) ? (string) $account->email : '';
			$result['country']    = ! empty( $account->country ) ? (string) $account->country : '';
			$result['name']       = self::resolveAccountName( $account );

			$controller = isset( $account->controller ) ? $account->controller : null;
			$ctype      = is_object( $controller ) && isset( $controller->type ) ? (string) $controller->type : null;
			$result['controller_type'] = $ctype;

			// "account"   === self-controlled standalone account (a potential platform).
			// "application" === a connected account under another platform; its keys
			//                  cannot list connected accounts, so it is NOT a platform.
			if ( $ctype !== null && $ctype !== 'account' ) {
				$result['error']   = 'not_a_platform_account';
				$result['failure'] = 'connected_account_key';
				return $result;
			}

			// The definitive test: can this key enumerate connected accounts?
			$stage = 'list';
			$list  = $service->listAccounts( array( 'limit' => 1 ) );
			if ( ! $list || ! is_array( $list->data ) ) {
				$result['error']   = 'list_unavailable';
				$result['failure'] = 'unknown';
				return $result;
			}

			$result['can_list_connected'] = true;
			$result['ok']                 = true;
			return $result;
		} catch ( \Throwable $e ) {
			$msg             = (string) $e->getMessage();
			$result['error'] = $msg;
			if ( stripos( $msg, self::OAUTH_SCOPED_NEEDLE ) !== false ) {
				$result['is_oauth_scoped'] = true;
			}
			$result['failure'] = self::classifyFailure( $e, $stage );
			return $result;
		}
	}

	/**
	 * Turn a failed Stripe call into a fixed, secret-free reason code.
	 *
	 * Uses the exception class and HTTP status only, never the provider message
	 * text (except the long-standing OAuth-scoped needle), so the result is safe
	 * to show and stable across Stripe wording changes. `instanceof` against a
	 * class that isn't loaded is simply false, so this is safe even when another
	 * plugin's copy of the Stripe SDK won.
	 *
	 * @since 3.8.8
	 * @param \Throwable $e     What the Stripe call threw.
	 * @param string     $stage 'account' (reading the key's own account) or 'list'
	 *                          (listing connected accounts).
	 * @return string connected_account_key|linked_to_platform|connect_not_enabled|
	 *                missing_permission|key_rejected|provider_unreachable|unknown
	 */
	public static function classifyFailure( \Throwable $e, string $stage ): string {
		if ( stripos( (string) $e->getMessage(), self::OAUTH_SCOPED_NEEDLE ) !== false ) {
			// The account is itself connected under another platform (a vendor's
			// Standard account, or one made through WooCommerce's Stripe setup).
			return 'linked_to_platform';
		}
		if ( $e instanceof \Stripe\Exception\ApiConnectionException
			|| $e instanceof \Stripe\Exception\RateLimitException ) {
			return 'provider_unreachable';
		}
		if ( $e instanceof \Stripe\Exception\AuthenticationException ) {
			return 'key_rejected';
		}
		if ( $e instanceof \Stripe\Exception\PermissionException ) {
			return 'missing_permission';
		}
		if ( $e instanceof \Stripe\Exception\ApiErrorException ) {
			$status = (int) $e->getHttpStatus();
			if ( $status >= 500 ) {
				return 'provider_unreachable';
			}
			if ( $status === 401 ) {
				return 'key_rejected';
			}
			if ( $status === 403 ) {
				return 'missing_permission';
			}
			if ( $stage === 'list' && $e instanceof \Stripe\Exception\InvalidRequestException ) {
				// The key read its own account but Stripe refused the Connect
				// call: Connect isn't turned on for this account.
				return 'connect_not_enabled';
			}
		}
		return 'unknown';
	}

	/**
	 * The ordered candidate platform keys for a mode. Pure option reads.
	 *
	 * @param string $mode 'test' | 'live'.
	 * @return array<int,array{source:string,key:string,is_oauth_scoped:bool}>
	 */
	public static function candidateKeys( string $mode ): array {
		$is_test = ( $mode === 'test' );
		$wcs     = get_option( 'woocommerce_stripe_settings' );
		$wcs     = is_array( $wcs ) ? $wcs : array();

		$candidates = array(
			array(
				'source'          => $is_test ? 'spp_wc_stripe_test_secret_key' : 'spp_wc_stripe_live_secret_key',
				'key'             => self::stringValue( get_option( $is_test ? 'spp_wc_stripe_test_secret_key' : 'spp_wc_stripe_live_secret_key', '' ) ),
				'is_oauth_scoped' => false,
			),
			array(
				'source'          => $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key',
				'key'             => self::stringValue( get_option( $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key', '' ) ),
				'is_oauth_scoped' => false,
			),
			array(
				'source'          => 'woocommerce_stripe_settings.' . ( $is_test ? 'test_secret_key' : 'secret_key' ),
				'key'             => self::stringValue( $is_test ? ( $wcs['test_secret_key'] ?? '' ) : ( $wcs['secret_key'] ?? '' ) ),
				'is_oauth_scoped' => true,
			),
		);

		// 3.8.0.x: APPEND-ONLY — auto-detect the platform key from the merchant's
		// OTHER Stripe gateway plugins so a Payment-Plugins-only or FluentCart-only
		// site (no official WC-Stripe gateway, nothing pasted into the SPP slots)
		// still resolves a platform key. These sit AFTER the three above, so any
		// site that already resolves a key gets the identical first match — this
		// can only ADD detection where there was none, never change an existing one.

		// Payment Plugins for Stripe stores its secret key in its own option
		// (woocommerce_stripe_api_settings), keyed secret_key_test / secret_key_live.
		$pp = get_option( 'woocommerce_stripe_api_settings' );
		if ( is_array( $pp ) ) {
			$candidates[] = array(
				'source'          => 'woocommerce_stripe_api_settings.' . ( $is_test ? 'secret_key_test' : 'secret_key_live' ),
				'key'             => self::stringValue( $is_test ? ( $pp['secret_key_test'] ?? '' ) : ( $pp['secret_key_live'] ?? '' ) ),
				'is_oauth_scoped' => false,
			);
		}

		// FluentCart exposes its Stripe secret key only via its own settings class,
		// not a plain option — read it through the FC gateway adapter, and only when
		// FluentCart's OWN mode matches the requested mode. Fully Throwable-guarded so
		// a missing/absent FluentCart can never affect the (unchanged) candidates above.
		try {
			if ( class_exists( '\\SplitPay\\Integrations\\FluentCart\\Gateways\\FCStripeGateway' ) ) {
				$fc = new \SplitPay\Integrations\FluentCart\Gateways\FCStripeGateway();
				if ( $fc->isActive() && $fc->isTestMode() === $is_test ) {
					$candidates[] = array(
						'source'          => 'fluentcart_stripe.secret_key',
						'key'             => (string) $fc->getSecretKey(),
						'is_oauth_scoped' => false,
					);
				}
			}
		} catch ( \Throwable $e ) {
			// FluentCart not usable in this request — ignore; the candidates above stand.
		}

		return $candidates;
	}

	/**
	 * Classify every configured candidate by its actual key prefix.
	 *
	 * Correctly slotted candidates retain the normal source precedence. A valid
	 * key pasted into the opposite slot remains usable only as a fallback for
	 * its real mode. Duplicate values are returned once per actual mode.
	 *
	 * @since 3.8.4
	 * @return array{test:array<int,array{source:string,key:string,is_oauth_scoped:bool}>,live:array<int,array{source:string,key:string,is_oauth_scoped:bool}>}
	 */
	public static function candidateKeysByActualMode(): array {
		$matched   = array( 'test' => array(), 'live' => array() );
		$misplaced = array( 'test' => array(), 'live' => array() );

		foreach ( array( 'test', 'live' ) as $requestedMode ) {
			foreach ( self::candidateKeys( $requestedMode ) as $candidate ) {
				$key        = isset( $candidate['key'] ) ? trim( (string) $candidate['key'] ) : '';
				$actualMode = self::secretKeyMode( $key );
				if ( $key === '' || $actualMode === '' ) {
					continue;
				}
				$candidate['key'] = $key;
				if ( $actualMode === $requestedMode ) {
					$matched[ $actualMode ][] = $candidate;
				} else {
					$misplaced[ $actualMode ][] = $candidate;
				}
			}
		}

		$out = array( 'test' => array(), 'live' => array() );
		foreach ( array( 'test', 'live' ) as $mode ) {
			$seen = array();
			foreach ( array_merge( $matched[ $mode ], $misplaced[ $mode ] ) as $candidate ) {
				$key = (string) $candidate['key'];
				if ( isset( $seen[ $key ] ) ) {
					// Preserve source precedence, but never discard a stronger safety
					// classification from another source holding the identical secret.
					// In particular, a key copied into Split Pay's canonical slot can
					// also be Woo Stripe's OAuth-scoped connected-account credential.
					$position = (int) $seen[ $key ] - 1;
					if ( ! empty( $candidate['is_oauth_scoped'] ) && isset( $out[ $mode ][ $position ] ) ) {
						$out[ $mode ][ $position ]['is_oauth_scoped'] = true;
					}
					continue;
				}
				// One-based so isset() remains true for the first (zero-indexed) row.
				$seen[ $key ] = count( $out[ $mode ] ) + 1;
				$out[ $mode ][] = $candidate;
			}
		}

		return $out;
	}

	/**
	 * Bind several same-mode credentials to one verified Stripe platform identity.
	 *
	 * A single candidate from a source that is not normally OAuth-scoped preserves
	 * the historical no-probe path. A candidate from the WooCommerce Stripe settings
	 * source is probed instead of being rejected merely because that source can also
	 * contain an OAuth-scoped key. With several candidates, every potentially usable
	 * definitively non-platform probes are excluded; a transient/indeterminate probe
	 * fails the whole selection closed, because it could conceal another still-usable
	 * platform. Successful candidates retain their original source precedence and are
	 * returned only when they all identify the same platform account.
	 *
	 * @since 3.8.4
	 * @param string        $mode       Expected mode, test or live.
	 * @param array         $candidates Candidate rows or raw keys.
	 * @param callable|null $probe      Optional offline/test seam; defaults to probe().
	 * @param bool          $requireProbe Require even one normally trusted candidate
	 *                                    to prove platform identity before mutation.
	 * @return array{ok:bool,candidates:array,reason:string,platform_id:string}
	 */
	public static function bindCandidateKeysToOnePlatform( string $mode, array $candidates, $probe = null, bool $requireProbe = false ): array {
		$mode = strtolower( trim( $mode ) );
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return array( 'ok' => false, 'candidates' => array(), 'reason' => 'invalid_mode', 'platform_id' => '' );
		}

		$normalized = array();
		$seen       = array();
		foreach ( $candidates as $candidate ) {
			$is_row = is_array( $candidate );
			$key    = $is_row
				? trim( (string) ( $candidate['key'] ?? '' ) )
				: ( is_scalar( $candidate ) ? trim( (string) $candidate ) : '' );
			if ( $key === '' || self::secretKeyMode( $key ) !== $mode ) {
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				$position = (int) $seen[ $key ] - 1;
				if ( ! empty( $candidate['is_oauth_scoped'] ) ) {
					if ( is_array( $normalized[ $position ] ?? null ) ) {
						$normalized[ $position ]['is_oauth_scoped'] = true;
					} else {
						$normalized[ $position ] = array(
							'key'             => $key,
							'is_oauth_scoped' => true,
						);
					}
				}
				continue;
			}
			$seen[ $key ] = count( $normalized ) + 1;

			if ( $is_row ) {
				$candidate['key'] = $key;
				$normalized[]     = $candidate;
			} else {
				$normalized[] = $key;
			}
		}

		if ( ! $requireProbe && count( $normalized ) === 1 ) {
			$only = $normalized[0];
			if ( ! is_array( $only ) || empty( $only['is_oauth_scoped'] ) ) {
				return array(
					'ok'          => true,
					'candidates'  => $normalized,
					'reason'      => 'single_candidate',
					'platform_id' => '',
				);
			}
		}
		if ( empty( $normalized ) ) {
			return array( 'ok' => false, 'candidates' => array(), 'reason' => 'no_candidates', 'platform_id' => '' );
		}

		$probe = is_callable( $probe ) ? $probe : array( self::class, 'probe' );
		$usable       = array();
		$platform_ids = array();
		$ambiguous    = false;
		foreach ( $normalized as $candidate ) {
			$key = is_array( $candidate ) ? (string) $candidate['key'] : (string) $candidate;
			try {
				$result = call_user_func( $probe, $key );
			} catch ( \Throwable $exception ) {
				$ambiguous = true;
				continue;
			}
			if ( ! is_array( $result ) ) {
				$ambiguous = true;
				continue;
			}

			$account_id = trim( (string) ( $result['account_id'] ?? '' ) );
			$is_usable  = ! empty( $result['ok'] )
				&& ! empty( $result['can_list_connected'] )
				&& (string) ( $result['mode'] ?? '' ) === $mode
				&& $account_id !== '';
			if ( $is_usable ) {
				$usable[]                    = $candidate;
				$platform_ids[ $account_id ] = true;
				continue;
			}

			$controller = $result['controller_type'] ?? null;
			$error      = (string) ( $result['error'] ?? '' );
			$probe_mode = (string) ( $result['mode'] ?? '' );
			$definitive = ! empty( $result['is_oauth_scoped'] )
				|| ( $controller !== null && $controller !== '' && $controller !== 'account' )
				|| ( $probe_mode !== '' && $probe_mode !== $mode )
				|| in_array( $error, array( 'empty_key', 'mode_mismatch', 'not_a_platform_account' ), true );
			if ( ! $definitive ) {
				$ambiguous = true;
			}
		}

		if ( $ambiguous ) {
			return array( 'ok' => false, 'candidates' => array(), 'reason' => 'verification_ambiguous', 'platform_id' => '' );
		}
		if ( count( $platform_ids ) > 1 ) {
			return array( 'ok' => false, 'candidates' => array(), 'reason' => 'platform_conflict', 'platform_id' => '' );
		}
		if ( empty( $usable ) || empty( $platform_ids ) ) {
			return array( 'ok' => false, 'candidates' => array(), 'reason' => 'no_usable_candidates', 'platform_id' => '' );
		}

		return array(
			'ok'          => true,
			'candidates'  => $usable,
			'reason'      => 'verified',
			'platform_id' => (string) array_key_first( $platform_ids ),
		);
	}

	/**
	 * Treat malformed option values as absent instead of emitting conversion
	 * warnings or ever serializing them into a key candidate.
	 *
	 * @param mixed $value
	 */
	private static function stringValue( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Walk the candidate keys for a mode and return the first that probes as a
	 * usable platform key. If none works, return the best failure (preferring an
	 * OAuth-scoped failure, which has an actionable "paste your platform key"
	 * remedy) plus `saw_oauth_failure` so callers can raise that notice.
	 *
	 * Pure — no DB writes.
	 *
	 * @param string $mode 'test' | 'live'.
	 * @return array probe()-shaped, plus: source:string, saw_oauth_failure:bool,
	 *               and (on success) secret_key:string.
	 */
	public static function detect( string $mode ): array {
		$best              = null;
		$saw_oauth_failure = false;

		$mode       = ( $mode === 'test' ) ? 'test' : 'live';
		$candidates = self::candidateKeysByActualMode();
		foreach ( $candidates[ $mode ] as $cand ) {
			if ( $cand['key'] === '' ) {
				continue;
			}

			$probe           = self::probe( $cand['key'] );
			$probe['source'] = $cand['source'];

			if ( $probe['ok'] && (string) ( $probe['mode'] ?? '' ) === $mode ) {
				$probe['secret_key']        = $cand['key'];
				$probe['saw_oauth_failure'] = $saw_oauth_failure;
				return $probe;
			}
			if ( $probe['ok'] ) {
				// A misplaced opposite-mode key may be a valid platform key, but it
				// cannot verify the mode requested by this caller. Keep searching
				// the remaining candidates for a correctly matched key.
				$probe['ok']                 = false;
				$probe['can_list_connected'] = false;
				$probe['error']              = 'mode_mismatch';
			}

			// Mirror the historical gate: only treat it as the actionable
			// OAuth-scoped failure when the candidate was the WC-Stripe-connected
			// key AND Stripe returned the specific "connected accounts of your
			// platform's connected accounts" rejection.
			if ( $cand['is_oauth_scoped'] && $probe['is_oauth_scoped'] ) {
				$saw_oauth_failure = true;
			}

			// Prefer an OAuth-scoped failure as the representative one.
			if ( $best === null || ( $probe['is_oauth_scoped'] && ! $best['is_oauth_scoped'] ) ) {
				$best = $probe;
			}
		}

		if ( $best === null ) {
			$best          = self::probe( '' );
			$best['source'] = '';
		}
		$best['saw_oauth_failure'] = $saw_oauth_failure;
		$best['secret_key']        = '';
		return $best;
	}

	/**
	 * The single canonical platform-key accessor for new code (engine + generic
	 * adapter). Returns the first configured candidate whose own prefix matches
	 * the requested mode — deliberately WITHOUT a network probe, so it is safe
	 * in the hot transfer path. Correctly slotted sources keep their historical
	 * precedence; a mis-slotted matching key is only a final fallback.
	 *
	 * @param string $mode 'test' | 'live'.
	 * @return string The platform secret key, or '' if none is configured.
	 */
	public static function platformKey( string $mode ): string {
		$mode       = ( $mode === 'test' ) ? 'test' : 'live';
		$candidates = self::candidateKeysByActualMode();
		return ! empty( $candidates[ $mode ][0]['key'] )
			? (string) $candidates[ $mode ][0]['key']
			: '';
	}

	/**
	 * Best-effort human name for a Stripe account object.
	 *
	 * @param object $account
	 * @return string
	 */
	private static function resolveAccountName( $account ): string {
		return ConnectedAccounts::resolveAccountDisplayName( $account );
	}
}
