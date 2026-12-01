<?php

namespace SplitPay\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end shortcode [split_pay_vendor_connect].
 *
 * Renders a "Connect with Stripe" button on any public page so vendors can
 * complete Stripe Connect onboarding without needing wp-admin access. Reuses
 * the same Stripe account + accountLink onboarding flow that the admin-side
 * vendor onboarding screen uses (see includes/admin/class-bsd-sca.php).
 *
 * Usage:
 *   [split_pay_vendor_connect]
 *   [split_pay_vendor_connect button_label="Become a Vendor" connected_label="Stripe connected"]
 *
 * @since 3.7.0
 */
class VendorConnectShortcode {

	/** Literal opt-in for the WCFM identity-bound generic Connect flow. */
	public const WCFM_IDENTITY_BOUND_OPTION = 'spp_wcfm_identity_bound_generic_connect_enabled';

	/** Exact core version that implements the handoff contract below. */
	public const WCFM_IDENTITY_BOUND_VERSION = '3.8.11';

	/** Per-user proof that this site's identity map, rather than network usermeta, owns routing. */
	public const SITE_STORAGE_VERSION_KEY = 'site_storage_version';

	/** First monotonic per-user site-storage format. */
	public const SITE_STORAGE_VERSION = 1;

	/** Query keys used only on the provider-write-free WCFM dashboard landing URL. */
	private const WCFM_ROUTE_MODE_QUERY  = 'spp_wcfm_connect_mode';
	private const WCFM_ROUTE_TOKEN_QUERY = 'spp_wcfm_connect_token';

	/** @var string Last secret-key binding verdict for a forwarded connect request. */
	protected $onboardingKeySelectionReason = '';

	public function register(): void {
		add_shortcode( 'split_pay_vendor_connect', [ $this, 'render' ] );
		add_action( 'init', [ $this, 'maybeHandleConnect' ], 20 );
		// 3.8.0 — let a vendor disconnect their Stripe account from the same surface
		// (e.g. the WCFM dashboard Stripe Payouts tab). Removes only the LOCAL link so
		// Split Pay stops transferring to it; the Stripe account itself is untouched.
		add_action( 'init', [ $this, 'maybeHandleDisconnect' ], 20 );
		// 3.8.0 (sc-7133 §3c) — process the onboarding RETURN from Stripe so the
		// standard shortcode path sets is_onboard AND inserts the catalog row,
		// matching the admin onboard_success handler. Runs at 21, right after the
		// connect initiator above.
		add_action( 'init', [ $this, 'maybeHandleConnectReturn' ], 21 );
		// 3.8.0: page-independent handler for the forwardable, mode-aware connect link
		// the admin connect-links notice mints (spp_connect query var). Runs on
		// template_redirect so no merchant page setup is required.
		add_action( 'template_redirect', [ $this, 'maybeHandleForwardedConnect' ] );
		if ( self::wcfmIdentityBoundGenericConnectEnabled() ) {
			// WCFM may replace redirect_to for vendor logins. Restore only the exact,
			// signed Stripe Payouts landing URL minted by this class.
			add_filter( 'login_redirect', [ $this, 'preserveWcfmIdentityBoundLoginRedirect' ], PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Whether the additive WCFM identity-bound flow owns generic Connect requests.
	 *
	 * Every gate is literal and fail-closed. In particular, merely installing WCFM,
	 * saving the option on a Free/lapsed site, or enabling the WCFM integration
	 * without this separate option leaves the existing generic link byte-for-byte
	 * unchanged.
	 */
	public static function wcfmIdentityBoundGenericConnectEnabled(): bool {
		if ( ! function_exists( 'get_option' )
			|| get_option( self::WCFM_IDENTITY_BOUND_OPTION, '0' ) !== '1'
		) {
			return false;
		}

		$marketplaceSettings = get_option( 'spp_marketplace_settings', array() );
		if ( ! is_array( $marketplaceSettings )
			|| (string) ( $marketplaceSettings['spp_wcfm_enabled'] ?? '' ) !== '1'
			|| ! self::wcfmRuntimePresent()
		) {
			return false;
		}

		$freemius = '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs';
		if ( ! function_exists( $freemius ) ) {
			return false;
		}
		try {
			$sdk = $freemius();
			return is_object( $sdk )
				&& method_exists( $sdk, 'is__premium_only' )
				&& method_exists( $sdk, 'can_use_premium_code' )
				&& (bool) $sdk->is__premium_only()
				&& (bool) $sdk->can_use_premium_code();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** The handoff filter is true only while the exact advertised version is active. */
	public static function wcfmIdentityBoundGenericConnectHandoffActive( $active = false ): bool {
		return self::wcfmIdentityBoundGenericConnectEnabled()
			&& defined( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_VERSION' )
			&& self::wcfmIdentityBoundMarkerMatches(
				(string) constant( 'SPP_CORE_WCFM_IDENTITY_BOUND_GENERIC_CONNECT_VERSION' )
			);
	}

	/** Pure version comparison exposed for deterministic handoff regression tests. */
	public static function wcfmIdentityBoundMarkerMatches( string $marker ): bool {
		return hash_equals( self::WCFM_IDENTITY_BOUND_VERSION, $marker );
	}

	/**
	 * Exact WCFM vendor authorization shared by rendering, routing and execution.
	 *
	 * The optional Split Pay vendor role may accompany wcfm_vendor, but any other
	 * role or any privileged administrative capability fails closed.
	 *
	 * @param mixed $user Candidate WordPress user.
	 */
	public static function isAuthorizedWcfmVendorUser( $user ): bool {
		if ( ! $user instanceof \WP_User || ! function_exists( 'user_can' ) ) {
			return false;
		}

		$roles = array_values( array_unique( array_map( 'strval', (array) $user->roles ) ) );
		if ( ! in_array( 'wcfm_vendor', $roles, true ) ) {
			return false;
		}
		foreach ( $roles as $role ) {
			if ( ! in_array( $role, array( 'wcfm_vendor', 'vendor_split_pay_plugin' ), true ) ) {
				return false;
			}
		}
		if ( ! user_can( $user, 'read' ) ) {
			return false;
		}
		foreach ( array( 'manage_options', 'manage_woocommerce', 'edit_users', 'activate_plugins' ) as $capability ) {
			if ( user_can( $user, $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Pure decision for the generic-link route, used by runtime and offline tests.
	 *
	 * @return string legacy|deny_method|deny_token|login|deny_user|dashboard
	 */
	public static function classifyWcfmIdentityBoundGenericRequest(
		array $query,
		string $method,
		bool $featureActive,
		bool $tokenValid,
		bool $loggedIn,
		bool $authorizedVendor
	): string {
		if ( ! $featureActive
			|| ! isset( $query['spp_connect'] )
			|| ! is_string( $query['spp_connect'] )
			|| $query['spp_connect'] !== '1'
			|| array_key_exists( 'spp_ref', $query )
			|| ! isset( $query['spp_mode'] )
			|| ! is_string( $query['spp_mode'] )
			|| ! in_array( $query['spp_mode'], array( 'test', 'live' ), true )
		) {
			return 'legacy';
		}
		if ( ! in_array( strtoupper( $method ), array( 'GET', 'HEAD' ), true ) ) {
			return 'deny_method';
		}
		if ( ! $tokenValid ) {
			return 'deny_token';
		}
		if ( ! $loggedIn ) {
			return 'login';
		}
		return $authorizedVendor ? 'dashboard' : 'deny_user';
	}

	/** WCFM plugin + endpoint runtime required by the identity-bound landing page. */
	private static function wcfmRuntimePresent(): bool {
		$present = defined( 'WCFM_VERSION' )
			|| defined( 'WCFMmp_VERSION' )
			|| class_exists( 'WCFM', false )
			|| class_exists( 'WCFMmp', false )
			|| class_exists( 'WCFMu', false );

		return $present
			&& function_exists( 'wcfm_get_endpoint_url' )
			&& function_exists( 'get_wcfm_page' );
	}

	/**
	 * 3.8.0 — sign a forwardable connect token that carries its own EXPIRY. HMAC of
	 * "<site>|<ref>|<mode>|<exp>" with a WordPress salt, prefixed with the timestamp:
	 * stable across requests and forwards (so the merchant can email the link), yet
	 * it cannot be forged/tampered without the salt, cannot be replayed on another
	 * subsite, and stops working after $exp. Self-describing (exp travels inside the
	 * token) so refresh URLs just re-pass it.
	 *
	 * @param string $ref  Vendor reference (their existing-mode acct_ id).
	 * @param string $mode Target mode 'test'|'live'.
	 * @param int    $exp  Unix expiry timestamp.
	 */
	public static function sign_connect_token( string $ref, string $mode, int $exp ): string {
		$mode = ( $mode === 'test' ) ? 'test' : 'live';
		$payload = self::connectTokenSiteBinding() . '|' . $ref . '|' . $mode . '|' . $exp;
		return $exp . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * Validate a connect token and its expiry.
	 *
	 * Every token minted by 3.8.4 is site-bound. The second comparison preserves
	 * only an already-issued 3.8.3 token until its own embedded expiry; no current
	 * code can mint that legacy shape. This prevents an upgrade from invalidating
	 * a still-live vendor link while naturally removing the compatibility path as
	 * the old links expire.
	 */
	public static function verify_connect_token( string $ref, string $mode, string $token ): bool {
		$dot = strpos( $token, '.' );
		if ( $dot === false ) {
			return false;
		}
		$exp = (int) substr( $token, 0, $dot );
		if ( $exp <= 0 || $exp < time() ) {
			return false; // malformed or expired
		}
		if ( hash_equals( self::sign_connect_token( $ref, $mode, $exp ), $token ) ) {
			return true;
		}

		$mode   = $mode === 'test' ? 'test' : 'live';
		$legacy = $exp . '.' . hash_hmac( 'sha256', $ref . '|' . $mode . '|' . $exp, wp_salt( 'auth' ) );
		return hash_equals( $legacy, $token );
	}

	/**
	 * Sign the return from a logged-in user's account-link session. Unlike the
	 * forwardable merchant link, this binds the exact site, user, mode and acct_.
	 */
	public static function sign_user_return_token( int $userId, string $accountId, string $mode, int $exp ): string {
		$mode      = $mode === 'test' ? 'test' : 'live';
		$accountId = trim( $accountId );
		$payload   = self::connectTokenSiteBinding() . '|user_return|' . $userId . '|' . $accountId . '|' . $mode . '|' . $exp;
		return $exp . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/** Validate a logged-in account-link return token and its expiry. */
	public static function verify_user_return_token( int $userId, string $accountId, string $mode, string $token ): bool {
		$dot = strpos( $token, '.' );
		if ( $userId <= 0 || trim( $accountId ) === '' || $dot === false ) {
			return false;
		}
		$exp = (int) substr( $token, 0, $dot );
		if ( $exp <= 0 || $exp < time() ) {
			return false;
		}
		return hash_equals( self::sign_user_return_token( $userId, $accountId, $mode, $exp ), $token );
	}

	/** Current site money mode without contacting Stripe. */
	public static function current_site_mode(): string {
		$mode = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode()
			: \SplitPay\Core\TransferLogger::resolveStripeMode();
		return $mode === 'test' ? 'test' : 'live';
	}

	/** WordPress user meta is network-global on multisite. */
	private static function networkMultisite(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	/** Stable site identity included in every forwarded-connect HMAC. */
	private static function connectTokenSiteBinding(): string {
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$home   = function_exists( 'get_option' ) ? trim( (string) get_option( 'home', '' ) ) : '';
		if ( $home === '' && function_exists( 'home_url' ) ) {
			$home = trim( (string) home_url( '/' ) );
		}
		return (string) $blogId . '|' . self::normalizeConnectTokenHome( $home );
	}

	/** Site/mode-bound nonce action for the wp-admin onboarding start link. */
	public static function onboardingNonceAction( string $mode ): string {
		$mode = $mode === 'test' ? 'test' : 'live';
		return 'spp_vendor_onboarding|'
			. hash( 'sha256', self::connectTokenSiteBinding() )
			. '|' . $mode;
	}

	/** Site/mode/account-bound nonce action for every vendor disconnect link. */
	public static function disconnectNonceAction( string $mode, string $accountId ): string {
		$mode      = $mode === 'test' ? 'test' : 'live';
		$accountId = trim( $accountId );
		return 'spp_vendor_disconnect|'
			. hash( 'sha256', self::connectTokenSiteBinding() )
			. '|' . $mode . '|' . $accountId;
	}

	/** Normalize case/default-port/trailing-slash differences without merging paths. */
	private static function normalizeConnectTokenHome( string $home ): string {
		$home = trim( $home );
		$parts = $home === '' ? false : wp_parse_url( $home );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return strtolower( rtrim( $home, '/' ) );
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( $scheme === 'https' && $port === 443 ) || ( $scheme === 'http' && $port === 80 ) ) {
			$port = 0;
		}
		$path = (string) ( $parts['path'] ?? '' );
		$path = '/' . ltrim( (string) preg_replace( '#/+#', '/', $path ), '/' );
		$path = $path === '/' ? '' : rtrim( $path, '/' );
		return $scheme . '://' . $host . ( $port > 0 ? ':' . $port : '' ) . $path;
	}

	/** Forwardable-connect-link lifetime (default 7 days), filterable. */
	private static function connectTokenTtl(): int {
		$ttl = (int) apply_filters( 'spp_connect_link_ttl', 7 * DAY_IN_SECONDS );
		return $ttl > 0 ? $ttl : 7 * DAY_IN_SECONDS;
	}

	/**
	 * 3.8.0 — build a forwardable per-mode connect URL for a SPECIFIC vendor. A raw
	 * Stripe Account Link expires (~24h) and can't be static, so this points at a
	 * PERPETUAL URL on the merchant's own site that mints a fresh Stripe link per
	 * visit. Used for targeted re-onboarding of an existing vendor in a missing mode.
	 *
	 * @param string $vendorRef Vendor reference (existing-mode acct_ id; minimal PII).
	 * @param string $mode      Target mode the vendor still needs to connect in.
	 * @return string Absolute URL, or '' when $vendorRef is empty.
	 */
	public static function connectUrl( string $vendorRef, string $mode ): string {
		$vendorRef = trim( $vendorRef );
		if ( $vendorRef === '' ) {
			return '';
		}
		$mode = ( $mode === 'test' ) ? 'test' : 'live';
		$exp  = time() + self::connectTokenTtl();
		return add_query_arg(
			array(
				'spp_connect' => '1',
				'spp_ref'     => $vendorRef,
				'spp_mode'    => $mode,
				'spp_token'   => self::sign_connect_token( $vendorRef, $mode, $exp ),
			),
			home_url( '/' )
		);
	}

	/**
	 * 3.8.0 — build the GENERIC per-mode connect URL surfaced on the Connect Status
	 * tab. The same link for every vendor (no ref): any new vendor uses it to connect
	 * in that mode, and an existing logged-in vendor missing a mode uses it too. The
	 * exact account is stored in a site-scoped per-user map; email remains display/
	 * prefill metadata only. On visit the handler mints a fresh Stripe onboarding link.
	 *
	 * @param string $mode 'test'|'live'.
	 */
	public static function genericConnectUrl( string $mode ): string {
		$mode = ( $mode === 'test' ) ? 'test' : 'live';
		$exp  = time() + self::connectTokenTtl();
		return add_query_arg(
			array(
				'spp_connect' => '1',
				'spp_mode'    => $mode,
				'spp_token'   => self::sign_connect_token( '', $mode, $exp ),
			),
			home_url( '/' )
		);
	}

	/** Exact WCFM Stripe Payouts landing URL, optionally preserving a signed mode. */
	private static function wcfmIdentityBoundDashboardUrl( string $mode = '', string $token = '' ): string {
		if ( ! function_exists( 'wcfm_get_endpoint_url' ) || ! function_exists( 'get_wcfm_page' ) ) {
			return '';
		}
		$url = trim( (string) wcfm_get_endpoint_url( 'spp-stripe-connect', '', get_wcfm_page() ) );
		if ( $url === '' ) {
			return '';
		}
		if ( in_array( $mode, array( 'test', 'live' ), true ) && $token !== '' ) {
			$url = add_query_arg(
				array(
					self::WCFM_ROUTE_MODE_QUERY  => $mode,
					self::WCFM_ROUTE_TOKEN_QUERY => $token,
				),
				$url
			);
		}
		return $url;
	}

	/** A valid routed generic link keeps its requested mode on the WCFM CTA. */
	private static function wcfmIdentityBoundRequestedMode(): string {
		if ( ! self::wcfmIdentityBoundGenericConnectEnabled()
			|| ! isset( $_GET[ self::WCFM_ROUTE_MODE_QUERY ], $_GET[ self::WCFM_ROUTE_TOKEN_QUERY ] )
			|| ! is_string( $_GET[ self::WCFM_ROUTE_MODE_QUERY ] )
			|| ! is_string( $_GET[ self::WCFM_ROUTE_TOKEN_QUERY ] )
		) {
			return '';
		}
		$mode  = sanitize_text_field( wp_unslash( $_GET[ self::WCFM_ROUTE_MODE_QUERY ] ) );
		$token = sanitize_text_field( wp_unslash( $_GET[ self::WCFM_ROUTE_TOKEN_QUERY ] ) );
		return in_array( $mode, array( 'test', 'live' ), true )
			&& self::verify_connect_token( '', $mode, $token )
			? $mode
			: '';
	}

	/**
	 * Preserve only the canonical signed WCFM landing URL after authentication.
	 * Any unrelated WCFM/WordPress login redirect remains untouched.
	 *
	 * @param mixed $redirect          Redirect selected by prior filters.
	 * @param mixed $requestedRedirect Original redirect_to value.
	 * @param mixed $user              Authenticated user or WP_Error.
	 * @return mixed
	 */
	public function preserveWcfmIdentityBoundLoginRedirect( $redirect, $requestedRedirect, $user ) {
		if ( ! self::wcfmIdentityBoundGenericConnectEnabled()
			|| ! self::isAuthorizedWcfmVendorUser( $user )
			|| ! is_string( $requestedRedirect )
			|| $requestedRedirect === ''
		) {
			return $redirect;
		}

		$query = wp_parse_url( $requestedRedirect, PHP_URL_QUERY );
		$args  = array();
		if ( is_string( $query ) ) {
			parse_str( $query, $args );
		}
		$mode  = isset( $args[ self::WCFM_ROUTE_MODE_QUERY ] ) && is_string( $args[ self::WCFM_ROUTE_MODE_QUERY ] )
			? $args[ self::WCFM_ROUTE_MODE_QUERY ]
			: '';
		$token = isset( $args[ self::WCFM_ROUTE_TOKEN_QUERY ] ) && is_string( $args[ self::WCFM_ROUTE_TOKEN_QUERY ] )
			? $args[ self::WCFM_ROUTE_TOKEN_QUERY ]
			: '';
		if ( ! in_array( $mode, array( 'test', 'live' ), true )
			|| $token === ''
			|| ! self::verify_connect_token( '', $mode, $token )
		) {
			return $redirect;
		}

		$canonical = self::wcfmIdentityBoundDashboardUrl( $mode, $token );
		return $canonical !== '' && hash_equals( $canonical, $requestedRedirect )
			? $canonical
			: $redirect;
	}

	/**
	 * 3.8.0 — handle a forwarded connect link: validate the signed token, then create
	 * or REUSE (idempotent per vendor+mode) the vendor's Connect account in the TARGET
	 * mode and redirect to Stripe onboarding. Split Pay records the exact Test/Live
	 * pair for this site; email/name metadata is never treated as ownership proof.
	 */
	public function maybeHandleForwardedConnect(): void {
		if ( is_admin() ) {
			return;
		}
		if ( empty( $_GET['spp_connect'] ) || $_GET['spp_connect'] !== '1' ) {
			return;
		}

		$ref   = isset( $_GET['spp_ref'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_ref'] ) ) : '';
		$mode  = ( isset( $_GET['spp_mode'] ) && $_GET['spp_mode'] === 'test' ) ? 'test' : 'live';
		$token = isset( $_GET['spp_token'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_token'] ) ) : '';

		if ( $token === '' ) {
			wp_die( esc_html__( 'Invalid connect link.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 400 ] );
		}
		// Constant-time, EXPIRY-checked validation (ref may be '' for the generic
		// Connect Status link). The link carries its own deadline (default 7 days) so a
		// leaked/forwarded link can't be replayed forever.
		$token_valid = self::verify_connect_token( $ref, $mode, $token );
		if ( ! $token_valid ) {
			wp_die( esc_html__( 'This connect link is invalid, altered, or expired. Please ask the store owner for a fresh link.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 403 ] );
		}

		// Optional WCFM identity-bound ownership. When the literal option is absent or
		// off, classify returns `legacy` and execution continues through the exact
		// pre-existing generic/specific provider path below.
		$wcfm_decision = 'legacy';
		if ( self::wcfmIdentityBoundGenericConnectEnabled() ) {
			$query        = is_array( $_GET ) ? $_GET : array();
			$logged_in    = is_user_logged_in();
			$current_user = $logged_in ? wp_get_current_user() : null;
			$method       = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
				? $_SERVER['REQUEST_METHOD']
				: 'GET';
			$wcfm_decision = self::classifyWcfmIdentityBoundGenericRequest(
				$query,
				$method,
				true,
				$token_valid,
				$logged_in,
				self::isAuthorizedWcfmVendorUser( $current_user )
			);
		}
		if ( $wcfm_decision !== 'legacy' ) {
			if ( $wcfm_decision === 'deny_method' ) {
				wp_die( esc_html__( 'This onboarding request method is not allowed.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 405 ] );
			}
			if ( $wcfm_decision === 'deny_token' ) {
				wp_die( esc_html__( 'This connect link is invalid, altered, or expired. Please ask the store owner for a fresh link.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 403 ] );
			}
			if ( $wcfm_decision === 'deny_user' ) {
				wp_die( esc_html__( 'This onboarding link is only available to a signed-in WCFM store vendor.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 403 ] );
			}

			$dashboard_url = self::wcfmIdentityBoundDashboardUrl( $mode, $token );
			if ( $dashboard_url === '' ) {
				wp_die( esc_html__( 'The WCFM Stripe Payouts screen is temporarily unavailable.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 503 ] );
			}
			wp_safe_redirect(
				$wcfm_decision === 'login'
					? wp_login_url( $dashboard_url )
					: $dashboard_url
			);
			exit;
		}

		$secret_key = $this->resolveStripeSecretKeyForMode( $mode );
		if ( $secret_key === '' ) {
			$ambiguous_key_state = in_array(
				$this->onboardingKeySelectionReason,
				array( 'platform_conflict', 'verification_ambiguous' ),
				true
			);
			wp_die(
				$ambiguous_key_state
					? esc_html__( 'Stripe has more than one key for this mode and Split Pay could not safely verify that they belong to one platform. Please ask the site administrator to check the saved Stripe keys.', 'bsd-woo-stripe-connect-split-pay' )
					: esc_html__( 'Stripe is not yet configured for this mode by the site administrator.', 'bsd-woo-stripe-connect-split-pay' ),
				'',
				[ 'response' => 500 ]
			);
		}

		$is_generic = ( $ref === '' );
		$user_id    = get_current_user_id();

		// A SPECIFIC link carries an exact existing-account ref plus a signed target
		// mode. Login prevents anonymous use, but it does not prove that the logged-in
		// user is the intended vendor; safe distribution of this bearer link remains
		// the merchant's responsibility. The generic link stays open for new vendors
		// (rate-limited below). Bounce to login, returning to a fresh link.
		if ( ! $is_generic && $user_id === 0 ) {
			wp_safe_redirect( wp_login_url( self::connectUrl( $ref, $mode ) ) );
			exit;
		}

		// The generic link is public once shared, so rate-limit anonymous account
		// creation per IP to deter abuse (logged-in vendors dedupe to one account/mode).
		if ( $is_generic && $user_id === 0 && ! $this->connectRateLimitOk() ) {
			wp_die( esc_html__( 'Too many attempts from your network. Please wait a few minutes and try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 429 ] );
		}

		$registry = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( ! is_array( $registry ) ) {
			$registry = array();
		}
		$reg_key    = $ref . '|' . $mode;
		$account_id = '';
		$email      = '';
		$site_account_snapshot = $user_id > 0
			? ( $is_generic
				? $this->forwardedAccountForUser( $user_id, $mode )
				: ( self::userUsesSiteScopedStorage( $user_id ) ? $this->siteScopedAccountForUser( $user_id, $mode ) : '' ) )
			: '';

		if ( $is_generic ) {
			// Per-mode account for THIS visitor: a logged-in vendor reuses their own
			// site-scoped mapping; an anonymous visitor gets a fresh account.
			if ( $user_id > 0 ) {
				$account_id = $this->forwardedAccountForUser( $user_id, $mode );
				$cu         = wp_get_current_user();
				$email      = ( $cu && ! empty( $cu->user_email ) ) ? (string) $cu->user_email : '';
			}
		} else {
			// Account-specific: only the signed ref+mode registry proves reuse.
			$account_id = isset( $registry[ $reg_key ] ) ? (string) $registry[ $reg_key ] : '';
			$email      = $this->lookupVendorEmailByRef( $ref );
		}
		$account_snapshot = trim( $account_id );
		$identity_generation = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();

		try {
			$stripe = new \Stripe\StripeClient( $secret_key );

			if ( $account_id === '' ) {
				// 3.8.1: default the created account TYPE to the spp_vendor_account_type
				// setting (standard|express); an spp_account_create_args filter still wins.
				$spp_default_type = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_vendor_account_type' )
					? \BSD_Split_Pay_Stripe_Connect_Woo\spp_vendor_account_type()
					: 'standard';
				$account_args = apply_filters( 'spp_account_create_args', [ 'type' => $spp_default_type ], $is_generic ? 'connect_link_generic' : 'connect_link' );
				if ( $email !== '' && empty( $account_args['email'] ) ) {
					$account_args['email'] = $email; // onboarding convenience only; never used as account identity
				}
				$account_id = self::createConnectedAccount( $stripe, $account_args );
				if ( $account_id === '' ) {
					wp_die( esc_html__( 'Could not start Stripe onboarding. Please try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 500 ] );
				}
			}

			// The provider account was created using a key resolved before a potentially
			// slow network call. Re-resolve it under the shared key-save lock before any
			// site identity write, then keep that lock through AccountLink creation.
			$finalized = $this->withCurrentOnboardingKeyLock(
				$mode,
				$secret_key,
				$identity_generation,
				function () use ( $is_generic, $user_id, $mode, $account_id, $account_snapshot, $site_account_snapshot, $ref, $token, $stripe ): array {
					// Refresh both identities under the one outer lock. If a specific
					// link and this user's current mode slot now name different accounts,
					// neither identity is authoritative enough to merge automatically.
					if ( ! $is_generic ) {
						$registry = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
						$registry = is_array( $registry ) ? $registry : array();
						$freshRegistryAccount = trim( (string) ( $registry[ $ref . '|' . $mode ] ?? '' ) );
						$freshUserAccount = $user_id > 0 && self::userUsesSiteScopedStorage( $user_id )
							? $this->siteScopedAccountForUser( $user_id, $mode )
							: '';
						if ( $freshRegistryAccount !== '' && $freshUserAccount !== ''
							&& ! hash_equals( $freshRegistryAccount, $freshUserAccount )
						) {
							throw new \RuntimeException( 'The current vendor and connect-link accounts do not match.' );
						}
						$account_id = $freshRegistryAccount !== ''
							? $freshRegistryAccount
							: ( $freshUserAccount !== '' ? $freshUserAccount : $account_id );
					}

					// Remember the account so repeat visits reuse it. These nested helpers
					// are request-reentrant, so specific-link and user writes remain inside
					// this one key generation and cannot interleave with another request.
					if ( $is_generic ) {
						if ( $user_id > 0 ) {
							$remembered_account = $this->rememberForwardedAccountForUser( $user_id, $mode, $account_id, $account_snapshot );
							if ( $remembered_account === '' ) {
								throw new \RuntimeException( 'Could not persist the site-scoped vendor account mapping.' );
							}
							$account_id = $remembered_account;
						}
					} else {
						if ( $user_id > 0 && self::userUsesSiteScopedStorage( $user_id ) ) {
							$account_id = $this->rememberSpecificAndSiteAccount(
								$ref,
								$mode,
								$account_id,
								$user_id,
								$account_snapshot,
								$site_account_snapshot
							);
						} else {
							$account_id = $this->rememberSpecificModeAccount( $ref, $mode, $account_id, $account_snapshot );
						}
						if ( $account_id === '' ) {
							throw new \RuntimeException( 'Could not persist one consistent account mapping.' );
						}
					}

					$return_url   = home_url( '/' );
					$refresh_args = $is_generic
						? [ 'spp_connect' => '1', 'spp_mode' => $mode, 'spp_token' => $token ]
						: [ 'spp_connect' => '1', 'spp_ref' => $ref, 'spp_mode' => $mode, 'spp_token' => $token ];
					if ( $user_id > 0 && self::userUsesSiteScopedStorage( $user_id ) ) {
						$return_exp  = time() + self::connectTokenTtl();
						$return_args = array(
							'spp_event'       => 'vendor_connect_return',
							'acc_id'          => $account_id,
							'spp_mode'        => $mode,
							'spp_user_return' => '1',
							'spp_token'       => self::sign_user_return_token( $user_id, $account_id, $mode, $return_exp ),
						);
						} else {
							$return_args = array(
							'spp_event' => 'vendor_connect_return',
							'acc_id'    => $account_id,
							'spp_mode'  => $mode,
								'spp_token' => $token,
							);
							if ( ! $is_generic ) {
								$return_args['spp_ref'] = $ref;
							}
					}
					return array(
						'account_id' => $account_id,
						'url'        => self::createOnboardingLink(
							$stripe,
							$account_id,
							add_query_arg( $refresh_args, $return_url ),
							add_query_arg( $return_args, $return_url )
						),
					);
				}
			);
			if ( ! is_array( $finalized ) || empty( $finalized['url'] ) ) {
				throw new \RuntimeException( 'The Stripe platform key changed while onboarding was starting.' );
			}

			if ( ! empty( $finalized['url'] ) ) {
				$stripe_redirect_hosts = function ( $hosts ) {
					$hosts[] = 'connect.stripe.com';
					$hosts[] = 'hooks.stripe.com';
					$hosts[] = 'dashboard.stripe.com';
					$hosts[] = 'accounts.stripe.com'; // 3.8.5 (N-55): Account Links v2 (Accounts v2 onboarding) URLs.
					return $hosts;
				};
				add_filter( 'allowed_redirect_hosts', $stripe_redirect_hosts );
				wp_safe_redirect( esc_url_raw( (string) $finalized['url'] ) );
				remove_filter( 'allowed_redirect_hosts', $stripe_redirect_hosts );
				exit;
			}
			wp_die( esc_html__( 'Could not start Stripe onboarding. Please try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 500 ] );
		} catch ( \Exception $e ) {
			if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Forwarded Connect] ' . $e->getMessage() );
			} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[Split Pay Forwarded Connect] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			wp_die( esc_html( self::onboardingFailureText( $e ) ), '', [ 'response' => 500 ] );
		}
	}

	/**
	 * 3.8.5: Stripe onboarding is finished when the account accepted Stripe's terms
	 * or submitted its details. Accounts v2 accounts read through v1 may report
	 * only one of the two.
	 *
	 * @param mixed $account Stripe Account (v1 view).
	 */
	public static function onboardingSubmitted( $account ): bool {
		return is_object( $account ) && ( ! empty( $account->tos_acceptance->date ) || ! empty( $account->details_submitted ) );
	}

	/**
	 * 3.8.5: create the vendor's connected account. Newly created Stripe platforms
	 * refuse POST /v1/accounts until "Accounts v1 support" is turned on; only in
	 * that case fall back to Accounts v2 with the recipient configuration (the
	 * account receives transfers from the platform). Every other store keeps the
	 * exact v1 request it makes today.
	 *
	 * @param object $stripe  \Stripe\StripeClient.
	 * @param mixed  $v1Args  The (filtered) Accounts v1 create arguments, passed to v1 unchanged.
	 * @return string The new account ID, or '' when Stripe returned none.
	 */
	public static function createConnectedAccount( $stripe, $v1Args ): string {
		try {
			$account = $stripe->accounts->create( $v1Args );
			return ! empty( $account->id ) ? (string) $account->id : '';
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			if ( strpos( $e->getMessage(), 'feat_accounts_v1_support' ) === false ) {
				throw $e;
			}
			$v1Args = is_array( $v1Args ) ? $v1Args : array();
			// Stripe accepts a transfer-recipient Account only with the Express (or no)
			// dashboard, the platform collecting fees and losses, a contact email and a
			// country. The email falls back to the signed-in vendor; the country to the
			// platform's own (Stripe's default for v1 accounts), then the store's.
			$email = isset( $v1Args['email'] ) && is_string( $v1Args['email'] ) ? trim( $v1Args['email'] ) : '';
			if ( $email === '' && function_exists( 'wp_get_current_user' ) ) {
				$user  = wp_get_current_user();
				$email = is_object( $user ) && isset( $user->user_email ) ? trim( (string) $user->user_email ) : '';
			}
			$country = isset( $v1Args['country'] ) && is_string( $v1Args['country'] ) ? strtoupper( trim( $v1Args['country'] ) ) : '';
			if ( $country === '' ) {
				try {
					$platform = $stripe->accounts->retrieve();
					$country  = strtoupper( trim( (string) ( $platform->country ?? '' ) ) );
				} catch ( \Throwable $lookup ) {
					$country = '';
				}
			}
			if ( $country === '' && function_exists( 'get_option' ) ) {
				$country = strtoupper( trim( explode( ':', (string) get_option( 'woocommerce_default_country', '' ) )[0] ) );
			}
			$v2Args = array();
			if ( $email !== '' ) {
				$v2Args['contact_email'] = $email;
			}
			$v2Args['dashboard'] = (string) ( $v1Args['type'] ?? '' ) === 'custom' ? 'none' : 'express';
			if ( $country !== '' ) {
				$v2Args['identity'] = array( 'country' => $country );
			}
			$v2Args['defaults']      = array( 'responsibilities' => array( 'fees_collector' => 'application', 'losses_collector' => 'application' ) );
			$v2Args['configuration'] = array( 'recipient' => array( 'capabilities' => array( 'stripe_balance' => array( 'stripe_transfers' => array( 'requested' => true ) ) ) ) );
			try {
				$account = $stripe->v2->core->accounts->create( $v2Args );
			} catch ( \Throwable $e2 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Logged, or escaped where onboardingFailureText() is shown; never echoed raw.
				throw new \RuntimeException( $e->getMessage() . ' Accounts v2 fallback: ' . $e2->getMessage(), 0, $e );
			}
			return ! empty( $account->id ) ? (string) $account->id : '';
		}
	}

	/**
	 * 3.8.5: the Stripe-hosted onboarding link. Uses Account Links v1 as today;
	 * only when Stripe refuses it (an Accounts v2 account) does it ask Account
	 * Links v2 for the recipient configuration. If both fail, the v1 error is kept.
	 *
	 * @param object $stripe \Stripe\StripeClient.
	 * @return string The onboarding URL, or ''.
	 */
	public static function createOnboardingLink( $stripe, string $accountId, string $refreshUrl, string $returnUrl ): string {
		try {
			$link = $stripe->accountLinks->create( array(
				'account'     => $accountId,
				'refresh_url' => $refreshUrl,
				'return_url'  => $returnUrl,
				'type'        => 'account_onboarding',
			) );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			// Only a refusal of the request itself; never retry a network error,
			// rate limit or missing account against Account Links v2.
			$refused = ( $e instanceof \Stripe\Exception\InvalidRequestException || $e instanceof \Stripe\Exception\PermissionException )
				&& ! $e instanceof \Stripe\Exception\RateLimitException // a subclass of InvalidRequestException
				&& (string) $e->getStripeCode() !== 'resource_missing';
			if ( ! $refused ) {
				throw $e;
			}
			try {
				$link = $stripe->v2->core->accountLinks->create( array(
					'account'  => $accountId,
					'use_case' => array(
						'type'               => 'account_onboarding',
						'account_onboarding' => array(
							'configurations' => array( 'recipient' ),
							'refresh_url'    => $refreshUrl,
							'return_url'     => $returnUrl,
						),
					),
				) );
			} catch ( \Throwable $e2 ) {
				throw $e;
			}
		}
		return ! empty( $link->url ) ? (string) $link->url : '';
	}

	/**
	 * 3.8.5: the failure text shown when onboarding cannot start. Vendors see the
	 * generic sentence; a site administrator also sees Stripe's (or the local)
	 * reason, which is otherwise only in WooCommerce > Status > Logs.
	 */
	private static function onboardingFailureText( \Throwable $e ): string {
		$text = __( 'Could not start Stripe onboarding. Please try again later.', 'bsd-woo-stripe-connect-split-pay' );
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) && trim( $e->getMessage() ) !== '' ) {
			if ( strpos( $e->getMessage(), 'feat_accounts_v1_support' ) !== false ) {
				// New Stripe platforms block POST /v1/accounts until this policy is on.
				/* translators: %s: Stripe Dashboard URL. */
				$text .= ' ' . sprintf( __( 'Your Stripe account does not yet allow the connected-account creation Split Pay uses. In Stripe, turn on Accounts v1 support: %s', 'bsd-woo-stripe-connect-split-pay' ), 'https://dashboard.stripe.com/settings/developers/api-policies/feat_accounts_v1_support' );
			}
			/* translators: %s: the error message returned by Stripe or by Split Pay. */
			$text .= ' ' . sprintf( __( 'Reason (shown to administrators only): %s', 'bsd-woo-stripe-connect-split-pay' ), trim( $e->getMessage() ) );
		}
		return $text;
	}

	/**
	 * Resolve a usable platform secret key for a specific mode (not the store's active
	 * mode), reusing PlatformDetector's ordered candidates so the forwarded-connect flow
	 * keys on the SAME sources as the rest of 3.8.0.
	 */
	protected function resolveStripeSecretKeyForMode( string $mode ): string {
		$mode = ( $mode === 'test' ) ? 'test' : 'live';
		$this->onboardingKeySelectionReason = '';
		if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
			if ( $this->strictOnboardingPlatformBindingRequired( $mode ) ) {
				$candidates = \SplitPay\Core\PlatformDetector::candidateKeysByActualMode();
				$selection  = \SplitPay\Core\PlatformDetector::bindCandidateKeysToOnePlatform(
					$mode,
					$candidates[ $mode ],
					function ( string $key ): array {
						return $this->probeOnboardingPlatformIdentity( $key );
					}
				);
				$this->onboardingKeySelectionReason = (string) ( $selection['reason'] ?? '' );
				if ( ! empty( $selection['ok'] ) && ! empty( $selection['candidates'] ) ) {
					$winner = $selection['candidates'][0];
					return is_array( $winner )
						? trim( (string) ( $winner['key'] ?? '' ) )
						: trim( (string) $winner );
				}
				return '';
			}

			// Preserve the 3.8.3 contract until this exact mode has completed the
			// explicit platform-replacement flow: the first ordered non-OAuth
			// candidate is authoritative and no lower key is probed pre-emptively.
			foreach ( \SplitPay\Core\PlatformDetector::candidateKeys( $mode ) as $candidate ) {
				if ( ! empty( $candidate['key'] ) && empty( $candidate['is_oauth_scoped'] ) ) {
					$this->onboardingKeySelectionReason = 'legacy_first_candidate';
					return (string) $candidate['key'];
				}
			}
			$this->onboardingKeySelectionReason = 'no_candidates';
			return '';
		}
		if ( $this->strictOnboardingPlatformBindingRequired( $mode ) ) {
			$this->onboardingKeySelectionReason = 'verification_unavailable';
			return '';
		}

		// Exact 3.8.3 fallback when Core is unavailable: legacy SPP key first,
		// followed by the WooCommerce Stripe key for the requested settings slot.
		$wcs = get_option( 'woocommerce_stripe_settings' );
		$wcs = is_array( $wcs ) ? $wcs : array();
		$legacy = get_option( $mode === 'test' ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key', '' );
		$legacy = is_scalar( $legacy ) ? (string) $legacy : '';
		$woo    = $mode === 'test' ? ( $wcs['test_secret_key'] ?? '' ) : ( $wcs['secret_key'] ?? '' );
		$woo    = is_scalar( $woo ) ? (string) $woo : '';
		$key    = $legacy !== '' ? $legacy : $woo;
		$this->onboardingKeySelectionReason = $key !== '' ? 'legacy_first_candidate' : 'no_candidates';
		return $key;
	}

	/** Whether this exact mode opted into strict platform-bound key selection. */
	private function strictOnboardingPlatformBindingRequired( string $mode ): bool {
		if ( ! class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
			return false;
		}
		return ( new \SplitPay\Core\ConnectedAccounts() )->strictRecipientCatalogRequired( $mode );
	}

	/** Read-only platform identity probe; protected for deterministic offline QA. */
	protected function probeOnboardingPlatformIdentity( string $key ): array {
		return \SplitPay\Core\PlatformDetector::probe( $key );
	}

	/** Strict key-prefix mode with no gateway-settings fallback. */
	private function secretKeyMode( string $secretKey ): string {
		if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
			return \SplitPay\Core\PlatformDetector::secretKeyMode( $secretKey );
		}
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
	 * Look up a vendor's email by their exact existing-mode acct_ id solely to
	 * pre-fill Stripe onboarding. The signed ref registry, not this email, records
	 * the resulting Test/Live identity pair.
	 */
	private function lookupVendorEmailByRef( string $ref ): string {
		$ref = trim( $ref );
		if ( $ref === '' || ! defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
			return '';
		}
		$row = ( new \SplitPay\Core\ConnectedAccounts() )->getPreferredAccountById( $ref, 'live' );
		return is_array( $row ) ? (string) ( $row['bsd_account_email'] ?? '' ) : '';
	}

	/** Whether this user has durably crossed into this site's identity namespace. */
	public static function userUsesSiteScopedStorage( int $userId ): bool {
		if ( $userId <= 0 ) {
			return false;
		}
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$row      = is_array( $mappings ) && is_array( $mappings[ (string) $userId ] ?? null )
			? $mappings[ (string) $userId ]
			: array();
		return self::rowUsesSiteScopedStorage( $row );
	}

	/** Exact marker recognition; malformed or merely truthy values remain legacy. */
	private static function rowUsesSiteScopedStorage( array $row ): bool {
		$version = $row[ self::SITE_STORAGE_VERSION_KEY ] ?? null;
		return is_int( $version ) && $version >= self::SITE_STORAGE_VERSION;
	}

	/**
	 * Atomically migrate one opt-in WCFM user. An unmarked map row is untrusted and
	 * replaced, while an already-marked row is monotonic and never demoted.
	 */
	public function ensureIdentityBoundSiteStorageForUser( int $userId, string $mode ): bool {
		$mode = $mode === 'test' ? 'test' : 'live';
		if ( $userId <= 0 ) {
			return false;
		}
		if ( self::userUsesSiteScopedStorage( $userId ) ) {
			return true;
		}
		if ( ! self::wcfmIdentityBoundGenericConnectEnabled() || ! function_exists( 'get_user_meta' ) ) {
			return false;
		}

		$result = $this->withSitePairStateLock( function () use ( $userId, $mode ): bool {
			$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$mappings = is_array( $mappings ) ? $mappings : array();
			$userKey  = (string) $userId;
			$current  = is_array( $mappings[ $userKey ] ?? null ) ? $mappings[ $userKey ] : array();
			if ( self::rowUsesSiteScopedStorage( $current ) ) {
				return true;
			}

			$legacy = $this->freshLegacyVendorMeta( $userId );
			$row = array( self::SITE_STORAGE_VERSION_KEY => self::SITE_STORAGE_VERSION );
			if ( $legacy['account_id'] !== '' ) {
				$row[ $mode ] = $legacy['account_id'];
				if ( $legacy['is_onboard'] === '1' ) {
					$row[ 'onboarded_' . $mode ] = $legacy['account_id'];
				}
			}
			$mappings[ $userKey ] = $row;
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return false;
			}
			update_option( 'spp_connect_user_mode_accounts', $mappings, false );
			$stored = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			if ( ! is_array( $stored ) || ( $stored[ $userKey ] ?? null ) !== $row ) {
				return false;
			}
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			return true;
		} );

		return true === $result;
	}

	/** Return the authoritative account: marked site map or exact legacy account_id. */
	public function siteScopedAccountForUser( int $userId, string $mode ): string {
		$mode     = $mode === 'test' ? 'test' : 'live';
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$mappings = is_array( $mappings ) ? $mappings : array();
		$row      = is_array( $mappings[ (string) $userId ] ?? null ) ? $mappings[ (string) $userId ] : array();
		if ( self::rowUsesSiteScopedStorage( $row ) ) {
			return trim( (string) ( $row[ $mode ] ?? '' ) );
		}
		return function_exists( 'get_user_meta' )
			? trim( (string) get_user_meta( $userId, 'account_id', true ) )
			: '';
	}

	/** Exact 3.8.3 generic-link memo, unless this user has migrated to site storage. */
	private function forwardedAccountForUser( int $userId, string $mode ): string {
		$mode = $mode === 'test' ? 'test' : 'live';
		if ( self::userUsesSiteScopedStorage( $userId ) ) {
			return $this->siteScopedAccountForUser( $userId, $mode );
		}
		return function_exists( 'get_user_meta' )
			? trim( (string) get_user_meta( $userId, 'spp_connect_acct_' . $mode, true ) )
			: '';
	}

	/** Persist a generic-link account without touching standard account_id/is_onboard. */
	private function rememberForwardedAccountForUser( int $userId, string $mode, string $accountId, string $expectedExisting = '' ): string {
		$mode             = $mode === 'test' ? 'test' : 'live';
		$accountId        = trim( $accountId );
		$expectedExisting = trim( $expectedExisting );
		if ( self::userUsesSiteScopedStorage( $userId ) ) {
			return $this->rememberSiteScopedAccountForUser( $userId, $mode, $accountId, $expectedExisting );
		}
		if ( $userId <= 0 || '' === $accountId || ! function_exists( 'get_user_meta' ) || ! function_exists( 'update_user_meta' ) ) {
			return '';
		}
		$result = $this->withSitePairStateLock( function () use ( $userId, $mode, $accountId, $expectedExisting ): string {
			$key      = 'spp_connect_acct_' . $mode;
			$existing = trim( (string) get_user_meta( $userId, $key, true ) );
			if ( '' !== $existing ) {
				return $existing;
			}
			if ( '' !== $expectedExisting || ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return '';
			}
			update_user_meta( $userId, $key, $accountId );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $userId, 'user_meta' );
			}
			return trim( (string) get_user_meta( $userId, $key, true ) ) === $accountId ? $accountId : '';
		} );
		return is_string( $result ) ? $result : '';
	}

	/**
	 * Atomically migrate legacy usermeta into the site identity map. Single-site keeps
	 * its explicit-pair compatibility behavior. Multisite accepts only an exact native
	 * current-blog catalog membership and writes only the current site's option.
	 */
	private function importLegacySiteAccountForUser( int $userId, string $mode ): string {
		$result = $this->withSitePairStateLock( function () use ( $userId, $mode ): string {
			$isMultisite = self::networkMultisite();
			$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$mappings = is_array( $mappings ) ? $mappings : array();
			$userKey  = (string) $userId;
			$existing = trim( (string) ( $mappings[ $userKey ][ $mode ] ?? '' ) );
			if ( $existing !== '' ) {
				$this->mirrorLegacySiteAccount(
					$userId,
					$mode,
					$existing,
					trim( (string) ( $mappings[ $userKey ][ 'onboarded_' . $mode ] ?? '' ) ) === $existing
				);
				return $existing;
			}
			if (
				! function_exists( 'get_user_meta' )
				|| ( $isMultisite && ! self::userBelongsToCurrentSite( $userId ) )
			) {
				return '';
			}

			// A request can wait on the identity lock after WordPress has already
			// populated this user's meta cache. Evict that pre-wait snapshot before
			// treating legacy network-global keys as migration evidence.
			$legacySnapshot = $this->freshLegacyVendorMeta( $userId );
			$legacyGlobal   = $legacySnapshot['account_id'];
			$legacyMode     = $legacySnapshot[ 'spp_connect_acct_' . $mode ];
			$oppositeMode   = $mode === 'test' ? 'live' : 'test';
			$legacyOpposite = $legacySnapshot[ 'spp_connect_acct_' . $oppositeMode ];
			$legacyOnboard  = $legacySnapshot['is_onboard'] === '1';
			$legacyRaw     = $legacyMode !== '' ? $legacyMode : $legacyGlobal;

			// Pair resolution consumes both site identity options. Capture their exact
			// locked inputs, then resolve only after every request-local pair cache was
			// flushed by withSitePairStateLock().
			$registrySnapshot = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
			$registrySnapshot = is_array( $registrySnapshot ) ? $registrySnapshot : array();
			if ( $isMultisite ) {
				// Never translate an opposite-mode or unknown network-global claim. A
				// mode-specific legacy slot wins; otherwise an untyped account_id may be
				// adopted only when no explicit opposite-mode slot claims that same id.
				$legacy = $legacyMode !== '' ? $legacyMode : $legacyGlobal;
				if (
					$legacy === ''
					|| ( $legacyMode === '' && $legacyOpposite !== '' && $legacyOpposite === $legacy )
					|| ! $this->hasExactCurrentSiteCatalogMembership( $legacy, $mode )
				) {
					return '';
				}
				$onboarded = $legacyOnboard && $legacyGlobal === $legacy;
			} else {
				$normalized = $this->normalizeLegacyAccountForMode( $legacyRaw, $mode );
				$legacy     = (string) $normalized['id'];
				// An explicit opposite-mode slot is stronger evidence than the old
				// untyped global mirror. It may cross modes only when the current site's
				// exact catalog/pair registry proves the target identity; an unknown
				// legacy acct must never be relabelled Test as Live (or vice versa).
				if (
					$legacy === ''
					|| ( $legacyMode === '' && $legacyOpposite !== '' && empty( $normalized['exact'] ) )
				) {
					return '';
				}
				$globalNormalized = $this->normalizeLegacyAccountForMode( $legacyGlobal, $mode );
				$globalProvesTarget = ! empty( $globalNormalized['exact'] )
					&& (string) $globalNormalized['id'] === $legacy;
				$legacyCompatibilityMatch = empty( $globalNormalized['exact'] )
					&& (string) $globalNormalized['id'] === $legacyGlobal
					&& $legacyGlobal === $legacy;
				$onboarded = $legacyOnboard && ( $globalProvesTarget || $legacyCompatibilityMatch );
			}

			// Compare every identity input again immediately before persistence. This
			// is intentionally strict: a disconnect deleting the legacy keys, or an
			// administrator removing the exact Test/Live relation while this request
			// waited, must never be resurrected by an old onboarding page.
			$currentMappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$currentMappings = is_array( $currentMappings ) ? $currentMappings : array();
			$currentRegistry = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
			$currentRegistry = is_array( $currentRegistry ) ? $currentRegistry : array();
			$currentLegacy   = $this->freshLegacyVendorMeta( $userId );
			if (
				$currentMappings !== $mappings
				|| $currentRegistry !== $registrySnapshot
				|| $currentLegacy !== $legacySnapshot
				|| ( $isMultisite && ! self::userBelongsToCurrentSite( $userId ) )
				|| ( $isMultisite && ! $this->hasExactCurrentSiteCatalogMembership( $legacy, $mode ) )
			) {
				return '';
			}

			if ( ! isset( $mappings[ $userKey ] ) || ! is_array( $mappings[ $userKey ] ) ) {
				$mappings[ $userKey ] = array();
			}
			$mappings[ $userKey ][ $mode ] = $legacy;
			if ( $onboarded ) {
				$mappings[ $userKey ][ 'onboarded_' . $mode ] = $legacy;
			} else {
				unset( $mappings[ $userKey ][ 'onboarded_' . $mode ] );
			}
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return '';
			}
			update_option( 'spp_connect_user_mode_accounts', $mappings, false );
			$stored = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			if (
				! is_array( $stored )
				|| trim( (string) ( $stored[ $userKey ][ $mode ] ?? '' ) ) !== $legacy
				|| ( $onboarded && trim( (string) ( $stored[ $userKey ][ 'onboarded_' . $mode ] ?? '' ) ) !== $legacy )
				|| ( ! $onboarded && ! empty( $stored[ $userKey ][ 'onboarded_' . $mode ] ) )
			) {
				return '';
			}
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			$this->mirrorLegacySiteAccount( $userId, $mode, $legacy, $onboarded );
			return $legacy;
		} );

		return is_string( $result ) ? $result : '';
	}

	/** Multisite legacy identity may be claimed only by a current-blog member. */
	private static function userBelongsToCurrentSite( int $userId ): bool {
		if ( ! self::networkMultisite() ) {
			return true;
		}
		if (
			$userId <= 0
			|| ! function_exists( 'is_user_member_of_blog' )
			|| ! function_exists( 'get_current_blog_id' )
		) {
			return false;
		}
		return is_user_member_of_blog( $userId, (int) get_current_blog_id() );
	}

	/** Exact native membership in this subsite's account table; no legacy fallback. */
	private function hasExactCurrentSiteCatalogMembership( string $accountId, string $mode ): bool {
		$accountId = trim( $accountId );
		$mode      = $mode === 'test' ? 'test' : 'live';
		if ( $accountId === '' ) {
			return false;
		}
		try {
			$row = ( new \SplitPay\Core\ConnectedAccounts() )->getAccountByIdAndMode( $accountId, $mode );
			return is_array( $row )
				&& strtolower( trim( (string) ( $row['bsd_account_mode'] ?? '' ) ) ) === $mode;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Read the complete legacy vendor identity tuple after evicting user-meta cache.
	 *
	 * @return array{account_id:string,spp_connect_acct_test:string,spp_connect_acct_live:string,is_onboard:string}
	 */
	private function freshLegacyVendorMeta( int $userId ): array {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $userId, 'user_meta' );
		}
		return array(
			'account_id'            => trim( (string) get_user_meta( $userId, 'account_id', true ) ),
			'spp_connect_acct_test' => trim( (string) get_user_meta( $userId, 'spp_connect_acct_test', true ) ),
			'spp_connect_acct_live' => trim( (string) get_user_meta( $userId, 'spp_connect_acct_live', true ) ),
			'is_onboard'            => (string) get_user_meta( $userId, 'is_onboard', true ),
		);
	}

	/**
	 * Normalize a legacy untyped account into the requested mode. Known native or
	 * explicitly paired membership is exact; unknown/pre-migration ids retain the
	 * old as-is behavior; known unpaired/conflicting claims fail closed.
	 *
	 * @return array{id:string,exact:bool}
	 */
	private function normalizeLegacyAccountForMode( string $accountId, string $mode ): array {
		$accountId = trim( $accountId );
		if ( $accountId === '' ) {
			return array( 'id' => '', 'exact' => false );
		}
		try {
			$resolved = ( new \SplitPay\Core\ConnectedAccounts() )->resolveAccountIdForVendor( $accountId, $mode );
			$reason   = (string) ( $resolved['reason'] ?? '' );
			$id       = trim( (string) ( $resolved['id'] ?? '' ) );
			if ( in_array( $reason, array( 'native', 'resolved' ), true ) && $id !== '' ) {
				return array( 'id' => $id, 'exact' => true );
			}
			if ( in_array( $reason, array( 'asis', 'asis_legacy' ), true ) && $id === $accountId ) {
				return array( 'id' => $accountId, 'exact' => false );
			}
			return array( 'id' => '', 'exact' => false );
		} catch ( \Throwable $e ) {
			// Unknown/pre-migration ids are returned as-is by the resolver itself. An
			// exception means the identity evidence could not be checked, so migration
			// must fail closed and leave the legacy keys untouched for a later retry.
			return array( 'id' => '', 'exact' => false );
		}
	}

	/**
	 * Exact current-site state. Completion is valid only when the stored status
	 * contains the same acct_ as the mode slot; a stale boolean cannot cross modes.
	 *
	 * @return array{account_id:string,onboarded:bool,onboarded_account_id:string,mode:string}
	 */
	public function siteScopedVendorState( int $userId, string $mode ): array {
		$mode     = $mode === 'test' ? 'test' : 'live';
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$mappings = is_array( $mappings ) ? $mappings : array();
		$row      = is_array( $mappings[ (string) $userId ] ?? null ) ? $mappings[ (string) $userId ] : array();
		if ( self::rowUsesSiteScopedStorage( $row ) ) {
			$account = trim( (string) ( $row[ $mode ] ?? '' ) );
			$status  = trim( (string) ( $row[ 'onboarded_' . $mode ] ?? '' ) );
		} else {
			$legacy  = function_exists( 'get_user_meta' ) ? $this->freshLegacyVendorMeta( $userId ) : array();
			$account = trim( (string) ( $legacy['account_id'] ?? '' ) );
			$status  = (string) ( $legacy['is_onboard'] ?? '' ) === '1' ? $account : '';
		}

		return array(
			'account_id'          => $account,
			'onboarded'           => $account !== '' && $status === $account,
			'onboarded_account_id' => $status,
			'mode'                => $mode,
		);
	}

	/** Return marked Test/Live mappings, or the untyped 3.8.3 account in both slots. */
	public function siteScopedAccountsForUser( int $userId ): array {
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$mappings = is_array( $mappings ) ? $mappings : array();
		$row      = is_array( $mappings[ (string) $userId ] ?? null ) ? $mappings[ (string) $userId ] : array();
		if ( ! self::rowUsesSiteScopedStorage( $row ) ) {
			$legacy = function_exists( 'get_user_meta' )
				? trim( (string) get_user_meta( $userId, 'account_id', true ) )
				: '';
			return $legacy === '' ? array() : array( 'test' => $legacy, 'live' => $legacy );
		}
		$result = array();
		foreach ( array( 'test', 'live' ) as $mode ) {
			$account = trim( (string) ( $row[ $mode ] ?? '' ) );
			if ( $account !== '' ) {
				$result[ $mode ] = $account;
			}
		}
		return $result;
	}

	/**
	 * Unique marked-map claims win. Otherwise preserve the legacy account_id query,
	 * excluding users whose durable marker makes that usermeta non-authoritative.
	 */
	public static function siteScopedUserIdForAccount( string $accountId, string $mode = '' ): int {
		$accountId = trim( $accountId );
		$mode      = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : '';
		if ( $accountId === '' ) {
			return 0;
		}
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$mappings = is_array( $mappings ) ? $mappings : array();
		$claims   = array();
		foreach ( $mappings as $userId => $row ) {
			if ( ! is_array( $row ) || ! self::rowUsesSiteScopedStorage( $row ) || (int) $userId <= 0 ) {
				continue;
			}
			$modes = $mode === '' ? array( 'test', 'live' ) : array( $mode );
			foreach ( $modes as $candidateMode ) {
				if ( trim( (string) ( $row[ $candidateMode ] ?? '' ) ) === $accountId ) {
					$claims[ (int) $userId ] = true;
				}
			}
		}
		if ( count( $claims ) > 1 ) {
			return 0;
		}
		if ( count( $claims ) === 1 ) {
			return (int) array_key_first( $claims );
		}
		if ( ! class_exists( 'WP_User_Query' ) ) {
			return 0;
		}
		$query = new \WP_User_Query(
			array(
				'number'      => -1,
				'fields'      => 'ID',
				'count_total' => false,
				'meta_query'  => array( array( 'key' => 'account_id', 'value' => $accountId, 'compare' => '=' ) ),
			)
		);
		foreach ( array_map( 'intval', (array) $query->get_results() ) as $userId ) {
			if ( $userId > 0 && ! self::userUsesSiteScopedStorage( $userId ) ) {
				return $userId;
			}
		}
		return 0;
	}

	/** User ids with an exact account-bound completion status on this site/mode. */
	public static function siteScopedConnectedUserIds( string $mode = '' ): array {
		$mode     = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : self::current_site_mode();
		$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		$mappings = is_array( $mappings ) ? $mappings : array();
		$ids      = array();
		foreach ( $mappings as $userId => $row ) {
			if ( ! is_array( $row ) || ! self::rowUsesSiteScopedStorage( $row ) ) {
				continue;
			}
			$account = is_array( $row ) ? trim( (string) ( $row[ $mode ] ?? '' ) ) : '';
			$status  = is_array( $row ) ? trim( (string) ( $row[ 'onboarded_' . $mode ] ?? '' ) ) : '';
			if ( (int) $userId > 0 && $account !== '' && $status === $account ) {
				$ids[] = (int) $userId;
			}
		}
		if ( class_exists( 'WP_User_Query' ) ) {
			$query = new \WP_User_Query(
				array(
					'number'      => -1,
					'fields'      => 'ID',
					'count_total' => false,
					'meta_query'  => array( array( 'key' => 'is_onboard', 'value' => '1', 'compare' => '=' ) ),
				)
			);
			foreach ( array_map( 'intval', (array) $query->get_results() ) as $userId ) {
				if ( $userId > 0 && ! self::userUsesSiteScopedStorage( $userId ) ) {
					$ids[] = $userId;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Persist one user/account membership in this site's option namespace.
	 *
	 * The fresh read and exact readback occur under the request-reentrant site
	 * lock, so concurrent Test/Live visits merge instead of losing one mode. If a
	 * concurrent request already won this exact slot, its account remains
	 * authoritative and is returned to the caller.
	 */
	public function rememberSiteScopedAccountForUser( int $userId, string $mode, string $accountId, string $expectedExisting = '' ): string {
		$mode             = $mode === 'test' ? 'test' : 'live';
		$accountId        = trim( $accountId );
		$expectedExisting = trim( $expectedExisting );
		if ( $userId <= 0 || $accountId === '' ) {
			return '';
		}
		if ( self::wcfmIdentityBoundGenericConnectEnabled()
			&& ! self::userUsesSiteScopedStorage( $userId )
			&& ! $this->ensureIdentityBoundSiteStorageForUser( $userId, $mode )
		) {
			return '';
		}
		$result = $this->withSitePairStateLock( function () use ( $userId, $mode, $accountId, $expectedExisting ): string {
			$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$mappings = is_array( $mappings ) ? $mappings : array();
			$userKey  = (string) $userId;
			$row      = is_array( $mappings[ $userKey ] ?? null ) ? $mappings[ $userKey ] : array();
			if ( ! self::rowUsesSiteScopedStorage( $row ) ) {
				$legacy = function_exists( 'get_user_meta' ) ? $this->freshLegacyVendorMeta( $userId ) : array();
				$existing = trim( (string) ( $legacy['account_id'] ?? '' ) );
				if ( $existing !== '' ) {
					return $existing;
				}
				if ( $expectedExisting !== '' || ! function_exists( 'update_user_meta' ) ) {
					return '';
				}
				if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
					return '';
				}
				update_user_meta( $userId, 'account_id', $accountId );
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $userId, 'user_meta' );
				}
				return trim( (string) get_user_meta( $userId, 'account_id', true ) ) === $accountId ? $accountId : '';
			}
			$existing = trim( (string) ( $mappings[ $userKey ][ $mode ] ?? '' ) );
			if ( $existing !== '' ) {
				$this->mirrorLegacySiteAccount(
					$userId,
					$mode,
					$existing,
					trim( (string) ( $mappings[ $userKey ][ 'onboarded_' . $mode ] ?? '' ) ) === $existing
				);
				return $existing;
			}
			// An account observed before provider setup was concurrently disconnected.
			// Do not resurrect it from this request's stale pre-lock snapshot.
			if ( $expectedExisting !== '' ) {
				return '';
			}
			if ( ! isset( $mappings[ $userKey ] ) || ! is_array( $mappings[ $userKey ] ) ) {
				$mappings[ $userKey ] = array();
			}
			$mappings[ $userKey ][ $mode ] = $accountId;
			if ( trim( (string) ( $mappings[ $userKey ][ 'onboarded_' . $mode ] ?? '' ) ) !== $accountId ) {
				unset( $mappings[ $userKey ][ 'onboarded_' . $mode ] );
			}
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return '';
			}
			update_option( 'spp_connect_user_mode_accounts', $mappings, false );
			$stored = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			if ( ! is_array( $stored ) || trim( (string) ( $stored[ $userKey ][ $mode ] ?? '' ) ) !== $accountId ) {
				return '';
			}
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();

			// Preserve single-site downgrade/retry behaviour without writing unsafe
			// network-global account identity on multisite.
			$this->mirrorLegacySiteAccount( $userId, $mode, $accountId, false );
			return $accountId;
		} );

		return is_string( $result ) ? $result : '';
	}

	/** Mirror legacy single-site keys only after the site option was proven exact. */
	private function mirrorLegacySiteAccount( int $userId, string $mode, string $accountId, bool $onboarded ): void {
		if ( self::networkMultisite() || ! function_exists( 'update_user_meta' ) ) {
			return;
		}
		update_user_meta( $userId, 'spp_connect_acct_' . $mode, $accountId );
		update_user_meta( $userId, 'account_id', $accountId );
		update_user_meta( $userId, 'is_onboard', $onboarded ? '1' : '0' );
	}

	/**
	 * Bind completion to the exact current account. The returned changed flag lets
	 * callers fire customer automation hooks exactly once after durable readback.
	 *
	 * @return array{ok:bool,changed:bool}
	 */
	public function markSiteScopedAccountOnboarded( int $userId, string $mode, string $accountId ): array {
		$mode      = $mode === 'test' ? 'test' : 'live';
		$accountId = trim( $accountId );
		if ( $userId <= 0 || $accountId === '' ) {
			return array( 'ok' => false, 'changed' => false );
		}
		$result = $this->withSitePairStateLock( function () use ( $userId, $mode, $accountId ): array {
			$mappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$mappings = is_array( $mappings ) ? $mappings : array();
			$userKey  = (string) $userId;
			$row      = is_array( $mappings[ $userKey ] ?? null ) ? $mappings[ $userKey ] : array();
			if ( ! self::rowUsesSiteScopedStorage( $row ) ) {
				if ( ! function_exists( 'get_user_meta' ) || ! function_exists( 'update_user_meta' ) ) {
					return array( 'ok' => false, 'changed' => false );
				}
				$legacy = $this->freshLegacyVendorMeta( $userId );
				if ( $legacy['account_id'] !== $accountId ) {
					return array( 'ok' => false, 'changed' => false );
				}
				if ( $legacy['is_onboard'] === '1' ) {
					return array( 'ok' => true, 'changed' => false );
				}
				if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
					return array( 'ok' => false, 'changed' => false );
				}
				update_user_meta( $userId, 'is_onboard', '1' );
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $userId, 'user_meta' );
				}
				return (string) get_user_meta( $userId, 'is_onboard', true ) === '1'
					? array( 'ok' => true, 'changed' => true )
					: array( 'ok' => false, 'changed' => false );
			}
			if ( trim( (string) ( $mappings[ $userKey ][ $mode ] ?? '' ) ) !== $accountId ) {
				return array( 'ok' => false, 'changed' => false );
			}
			$statusKey = 'onboarded_' . $mode;
			if ( trim( (string) ( $mappings[ $userKey ][ $statusKey ] ?? '' ) ) === $accountId ) {
				return array( 'ok' => true, 'changed' => false );
			}
			$mappings[ $userKey ][ $statusKey ] = $accountId;
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return array( 'ok' => false, 'changed' => false );
			}
			update_option( 'spp_connect_user_mode_accounts', $mappings, false );
			$stored = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			if ( ! is_array( $stored ) || trim( (string) ( $stored[ $userKey ][ $statusKey ] ?? '' ) ) !== $accountId ) {
				return array( 'ok' => false, 'changed' => false );
			}
			if ( ! self::networkMultisite() && function_exists( 'update_user_meta' ) ) {
				update_user_meta( $userId, 'is_onboard', '1' );
			}
			return array( 'ok' => true, 'changed' => true );
		} );
		return is_array( $result ) ? $result : array( 'ok' => false, 'changed' => false );
	}

	/** Persist an exact signed-ref/mode result without overwriting a concurrent winner. */
	private function rememberSpecificModeAccount( string $ref, string $mode, string $accountId, string $expectedExisting = '' ): string {
		$ref              = trim( $ref );
		$mode             = $mode === 'test' ? 'test' : 'live';
		$accountId        = trim( $accountId );
		$expectedExisting = trim( $expectedExisting );
		if ( $ref === '' || $accountId === '' ) {
			return '';
		}
		$result = $this->withSitePairStateLock( function () use ( $ref, $mode, $accountId, $expectedExisting ): string {
			$registry = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
			$registry = is_array( $registry ) ? $registry : array();
			$key      = $ref . '|' . $mode;
			$existing = trim( (string) ( $registry[ $key ] ?? '' ) );
			if ( $existing !== '' ) {
				return $existing;
			}
			if ( $expectedExisting !== '' ) {
				return '';
			}

			$registry[ $key ] = $accountId;
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return '';
			}
			update_option( 'spp_connect_link_minted', $registry, false );
			$stored = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
			if ( ! is_array( $stored ) || trim( (string) ( $stored[ $key ] ?? '' ) ) !== $accountId ) {
				return '';
			}
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			return $accountId;
		} );

		return is_string( $result ) ? $result : '';
	}

	/**
	 * Persist a specific-link registry entry and its logged-in user's site slot as
	 * one locked identity mutation, rolling both options back on partial failure.
	 */
	protected function rememberSpecificAndSiteAccount(
		string $ref,
		string $mode,
		string $accountId,
		int $userId,
		string $expectedRegistry = '',
		string $expectedUser = ''
	): string {
		$ref              = trim( $ref );
		$mode             = $mode === 'test' ? 'test' : 'live';
		$accountId        = trim( $accountId );
		$expectedRegistry = trim( $expectedRegistry );
		$expectedUser     = trim( $expectedUser );
		if ( $ref === '' || $accountId === '' || $userId <= 0 ) {
			return '';
		}
		if ( ! self::userUsesSiteScopedStorage( $userId ) ) {
			return $this->rememberSpecificModeAccount( $ref, $mode, $accountId, $expectedRegistry );
		}

		$result = $this->withSitePairStateLock( function () use ( $ref, $mode, $accountId, $userId, $expectedRegistry, $expectedUser ): string {
			$registrySnapshot = \SplitPay\Core\ConnectedAccounts::freshIdentityOptionSnapshot( 'spp_connect_link_minted' );
			$mappingSnapshot  = \SplitPay\Core\ConnectedAccounts::freshIdentityOptionSnapshot( 'spp_connect_user_mode_accounts' );
			$registryExisted  = ! empty( $registrySnapshot[1] );
			$mappingExisted   = ! empty( $mappingSnapshot[1] );
			$oldRegistry = $registryExisted && is_array( $registrySnapshot[0] ) ? $registrySnapshot[0] : array();
			$oldMappings = $mappingExisted && is_array( $mappingSnapshot[0] ) ? $mappingSnapshot[0] : array();
			$registryKey = $ref . '|' . $mode;
			$userKey     = (string) $userId;
			$currentRegistry = trim( (string) ( $oldRegistry[ $registryKey ] ?? '' ) );
			$currentUser     = trim( (string) ( $oldMappings[ $userKey ][ $mode ] ?? '' ) );

			// A previously observed identity disappearing is an explicit revocation.
			if ( ( $expectedRegistry !== '' && $currentRegistry === '' )
				|| ( $expectedUser !== '' && $currentUser === '' )
			) {
				return '';
			}
			if ( $currentRegistry !== '' && $currentUser !== ''
				&& ! hash_equals( $currentRegistry, $currentUser )
			) {
				return '';
			}
			$winner = $currentRegistry !== ''
				? $currentRegistry
				: ( $currentUser !== '' ? $currentUser : $accountId );

			$newRegistry                 = $oldRegistry;
			$newRegistry[ $registryKey ] = $winner;
			$newMappings                 = $oldMappings;
			if ( ! isset( $newMappings[ $userKey ] ) || ! is_array( $newMappings[ $userKey ] ) ) {
				$newMappings[ $userKey ] = array();
			}
			$newMappings[ $userKey ][ $mode ] = $winner;
			if ( trim( (string) ( $newMappings[ $userKey ][ 'onboarded_' . $mode ] ?? '' ) ) !== $winner ) {
				unset( $newMappings[ $userKey ][ 'onboarded_' . $mode ] );
			}
			$registryChanged = $newRegistry !== $oldRegistry;
			$mappingChanged  = $newMappings !== $oldMappings;
			if ( ! $registryChanged && ! $mappingChanged ) {
				return $winner;
			}
			if ( ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation() ) {
				return '';
			}
			if ( $registryChanged ) {
				update_option( 'spp_connect_link_minted', $newRegistry, false );
			}
			if ( $mappingChanged ) {
				update_option( 'spp_connect_user_mode_accounts', $newMappings, false );
			}
			$registryOk = ! $registryChanged
				|| \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() ) === $newRegistry;
			$mappingOk = ! $mappingChanged
				|| \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() ) === $newMappings;
			if ( ! $registryOk || ! $mappingOk ) {
				if ( $registryChanged ) {
					if ( $registryExisted ) {
						update_option( 'spp_connect_link_minted', $oldRegistry, false );
					} else {
						delete_option( 'spp_connect_link_minted' );
					}
				}
				if ( $mappingChanged ) {
					if ( $mappingExisted ) {
						update_option( 'spp_connect_user_mode_accounts', $oldMappings, false );
					} else {
						delete_option( 'spp_connect_user_mode_accounts' );
					}
				}
				$registryReadback = \SplitPay\Core\ConnectedAccounts::freshIdentityOptionSnapshot( 'spp_connect_link_minted' );
				$mappingReadback  = \SplitPay\Core\ConnectedAccounts::freshIdentityOptionSnapshot( 'spp_connect_user_mode_accounts' );
				$registryRestored = $registryExisted
					? ! empty( $registryReadback[1] ) && $registryReadback[0] === $oldRegistry
					: empty( $registryReadback[1] );
				$mappingRestored = $mappingExisted
					? ! empty( $mappingReadback[1] ) && $mappingReadback[0] === $oldMappings
					: empty( $mappingReadback[1] );
				if ( ( ! $registryRestored || ! $mappingRestored )
					&& function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' )
				) {
					\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Vendor Connect] Identity rollback could not be confirmed.' );
				}
				return '';
			}

			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			$this->mirrorLegacySiteAccount( $userId, $mode, $winner, false );
			return $winner;
		} );

		return is_string( $result ) ? $result : '';
	}

	/** Run a short site financial-identity read/modify/write under the shared lock. */
	protected function withSitePairStateLock( callable $callback ) {
		$acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
		$release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
		if ( ! function_exists( $acquire ) || ! function_exists( $release ) ) {
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			return $callback();
		}
		if ( ! $acquire() ) {
			return false;
		}
		try {
			\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			return $callback();
		} finally {
			$release();
		}
	}

	/**
	 * Re-enter the shared platform-state lock and prove the exact onboarding key
	 * generation is still current before persisting identity or minting a link.
	 *
	 * Account creation is a provider call and can outlive an administrator's key
	 * save in another request. The account created by that stale request must never
	 * be written into the replacement platform's site identity map. Holding the same
	 * lock used by key saves through both the final fresh comparison and AccountLink
	 * creation also prevents a key change between those two money-identity steps.
	 *
	 * @since 3.8.4
	 * @return mixed False when the lock cannot be acquired or the key changed;
	 *               otherwise the callback result.
	 */
	protected function withCurrentOnboardingKeyLock( string $mode, string $expectedSecretKey, string $expectedIdentityGeneration, callable $callback ) {
		$mode              = $mode === 'test' ? 'test' : 'live';
		$expectedSecretKey = trim( $expectedSecretKey );
		$expectedIdentityGeneration = trim( $expectedIdentityGeneration );
		if ( $expectedSecretKey === '' ) {
			return false;
		}

		return $this->withSitePairStateLock( function () use ( $mode, $expectedSecretKey, $expectedIdentityGeneration, $callback ) {
			$currentSecretKey = $this->resolveStripeSecretKeyForMode( $mode );
			if ( $currentSecretKey === '' || ! hash_equals( $expectedSecretKey, $currentSecretKey ) ) {
				return false;
			}
			$currentGeneration = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();
			if ( ! hash_equals( $expectedIdentityGeneration, $currentGeneration ) ) {
				return false;
			}
			return $callback();
		} );
	}

	/**
	 * Remove this site's user mapping and any exact signed registry relation that
	 * contains one of those accounts. A disconnected vendor must not remain paired
	 * for routing merely because an earlier targeted onboarding link still exists.
	 */
	public function forgetSiteScopedAccountsForUser( int $userId, string $additionalAccountId = '', string $onlyMode = '' ): bool {
		$onlyMode = in_array( $onlyMode, array( 'test', 'live' ), true ) ? $onlyMode : '';
		$result = $this->withSitePairStateLock( function () use ( $userId, $additionalAccountId, $onlyMode ): bool {
			$oldMappings = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
			$oldMappings = is_array( $oldMappings ) ? $oldMappings : array();
			$newMappings = $oldMappings;
			$accountIds  = array();
			$userKey     = (string) $userId;
			$modes       = $onlyMode === '' ? array( 'test', 'live' ) : array( $onlyMode );
			$row         = is_array( $oldMappings[ $userKey ] ?? null ) ? $oldMappings[ $userKey ] : array();
			$siteStorage = self::rowUsesSiteScopedStorage( $row );
			if ( $siteStorage ) {
				foreach ( $modes as $mode ) {
					$id = trim( (string) ( $row[ $mode ] ?? '' ) );
					if ( $id !== '' ) {
						$accountIds[ $id ] = true;
					}
				}
				$additionalId = self::networkMultisite() ? '' : trim( $additionalAccountId );
				if ( $additionalId !== '' ) {
					$accountIds[ $additionalId ] = true;
				}
			} elseif ( function_exists( 'get_user_meta' ) ) {
				$legacySnapshot = $this->freshLegacyVendorMeta( $userId );
				if ( $legacySnapshot['account_id'] !== '' ) {
					$accountIds[ $legacySnapshot['account_id'] ] = true;
				}
				$additionalId = trim( $additionalAccountId );
				if ( $additionalId !== '' ) {
					$accountIds[ $additionalId ] = true;
				}
			}
			if ( $siteStorage && $onlyMode === '' ) {
				$newMappings[ $userKey ] = array(
					self::SITE_STORAGE_VERSION_KEY => (int) $row[ self::SITE_STORAGE_VERSION_KEY ],
				);
			} elseif ( $siteStorage ) {
				unset( $newMappings[ $userKey ][ $onlyMode ], $newMappings[ $userKey ][ 'onboarded_' . $onlyMode ] );
			}

			$oldRegistry = \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() );
			$oldRegistry = is_array( $oldRegistry ) ? $oldRegistry : array();
			$newRegistry = $oldRegistry;
			foreach ( $newRegistry as $registryKey => $targetId ) {
				$key       = is_scalar( $registryKey ) ? (string) $registryKey : '';
				$targetId  = is_scalar( $targetId ) ? trim( (string) $targetId ) : '';
				$separator = strrpos( $key, '|' );
				$ref       = $separator === false ? '' : trim( substr( $key, 0, $separator ) );
				if ( isset( $accountIds[ $ref ] ) || isset( $accountIds[ $targetId ] ) ) {
					unset( $newRegistry[ $registryKey ] );
				}
			}

			$mappingChanged  = $newMappings !== $oldMappings;
			$registryChanged = $newRegistry !== $oldRegistry;
			$legacyChanged = ! $siteStorage && ! empty( $accountIds );
			if ( ( $mappingChanged || $registryChanged || $legacyChanged )
				&& ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation()
			) {
				return false;
			}
			if ( $mappingChanged ) {
				update_option( 'spp_connect_user_mode_accounts', $newMappings, false );
			}
			if ( $registryChanged ) {
				update_option( 'spp_connect_link_minted', $newRegistry, false );
			}
			$mappingOk = ! $mappingChanged || \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_user_mode_accounts', array() ) === $newMappings;
			$registryOk = ! $registryChanged || \SplitPay\Core\ConnectedAccounts::freshIdentityOption( 'spp_connect_link_minted', array() ) === $newRegistry;
			if ( ! $mappingOk || ! $registryOk ) {
				// Best-effort rollback under the same lock. The caller still treats the
				// disconnect as failed even if restoration succeeds.
				if ( $mappingChanged ) {
					update_option( 'spp_connect_user_mode_accounts', $oldMappings, false );
				}
				if ( $registryChanged ) {
					update_option( 'spp_connect_link_minted', $oldRegistry, false );
				}
				return false;
			}
			if ( $mappingChanged || $registryChanged ) {
				\SplitPay\Core\ConnectedAccounts::flushExplicitModePairCache();
			}
			if ( function_exists( 'delete_user_meta' ) ) {
				if ( ! $siteStorage ) {
					// Exact 3.8.3 public disconnect semantics, including multisite.
					delete_user_meta( $userId, 'account_id' );
					delete_user_meta( $userId, 'is_onboard' );
					delete_user_meta( $userId, 'spp_connect_acct_test' );
					delete_user_meta( $userId, 'spp_connect_acct_live' );
					if ( function_exists( 'get_user_meta' )
						&& (string) get_user_meta( $userId, 'account_id', true ) !== ''
					) {
						return false;
					}
				} elseif ( ! self::networkMultisite() && $onlyMode === '' ) {
					delete_user_meta( $userId, 'account_id' );
					delete_user_meta( $userId, 'is_onboard' );
					delete_user_meta( $userId, 'spp_connect_acct_test' );
					delete_user_meta( $userId, 'spp_connect_acct_live' );
				} elseif ( ! self::networkMultisite() ) {
					delete_user_meta( $userId, 'spp_connect_acct_' . $onlyMode );
					$otherMode    = $onlyMode === 'test' ? 'live' : 'test';
					$remaining    = trim( (string) ( $newMappings[ $userKey ][ $otherMode ] ?? '' ) );
					$remainingOnboarded = $remaining !== ''
						&& trim( (string) ( $newMappings[ $userKey ][ 'onboarded_' . $otherMode ] ?? '' ) ) === $remaining;
					if ( $remaining !== '' && function_exists( 'update_user_meta' ) ) {
						update_user_meta( $userId, 'account_id', $remaining );
						update_user_meta( $userId, 'is_onboard', $remainingOnboarded ? '1' : '0' );
					} else {
						delete_user_meta( $userId, 'account_id' );
						delete_user_meta( $userId, 'is_onboard' );
					}
				}
			}
			return true;
		} );

		return true === $result;
	}

	/**
	 * Light per-IP rate limit for anonymous account creation via the public generic
	 * connect link (the link is signed but shared, so it's effectively public once the
	 * merchant distributes it). Allows a generous burst for legitimate vendors while
	 * deterring bulk abuse. Returns false when the window's allowance is exhausted.
	 */
	private function connectRateLimitOk(): bool {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '';
		$key = 'spp_connect_rl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 8 ) {
			return false;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	public function render( $atts = [] ): string {
		$atts = shortcode_atts(
			[
				'button_label'      => __( 'Connect with Stripe', 'bsd-woo-stripe-connect-split-pay' ),
				'connected_label'   => __( 'Your Stripe account is connected.', 'bsd-woo-stripe-connect-split-pay' ),
				'login_label'       => __( 'Please log in to connect your Stripe account.', 'bsd-woo-stripe-connect-split-pay' ),
				'pending_label'     => __( 'Stripe onboarding is in progress. Complete the steps with Stripe to finish.', 'bsd-woo-stripe-connect-split-pay' ),
			],
			is_array( $atts ) ? $atts : [],
			'split_pay_vendor_connect'
		);

		if ( ! is_user_logged_in() ) {
			$login_url = wp_login_url( get_permalink() ?: home_url( '/' ) );
			return '<div class="spp-vendor-connect spp-vendor-connect--logged-out">'
				. '<p>' . esc_html( $atts['login_label'] ) . '</p>'
				. '<a class="button" href="' . esc_url( $login_url ) . '">'
				. esc_html__( 'Log In', 'bsd-woo-stripe-connect-split-pay' )
				. '</a>'
				. '</div>';
		}

		$wcfm_identity_bound = self::wcfmIdentityBoundGenericConnectEnabled();
		if ( $wcfm_identity_bound ) {
			$current_user = wp_get_current_user();
			if ( ! self::isAuthorizedWcfmVendorUser( $current_user ) ) {
				return '<div class="spp-vendor-connect spp-vendor-connect--forbidden">'
					. '<p>'
					. esc_html__( 'Stripe onboarding is available only to your WCFM store vendor account.', 'bsd-woo-stripe-connect-split-pay' )
					. '</p>'
					. '</div>';
			}
		}

		$user_id    = get_current_user_id();
		$mode       = $wcfm_identity_bound ? self::wcfmIdentityBoundRequestedMode() : '';
		$mode       = $mode !== '' ? $mode : self::current_site_mode();
		if ( $wcfm_identity_bound && ! $this->ensureIdentityBoundSiteStorageForUser( $user_id, $mode ) ) {
			return '';
		}
		$site_state = $this->siteScopedVendorState( $user_id, $mode );
		$account_id = (string) $site_state['account_id'];
		$is_onboard = ! empty( $site_state['onboarded'] );

		// One-time confirmation shown after a successful disconnect.
		$notice = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag; the disconnect itself is nonce-checked in maybeHandleDisconnect().
		if ( isset( $_GET['spp_disconnected'] ) && $_GET['spp_disconnected'] === '1' ) {
			$notice = '<p class="spp-vendor-connect__notice">'
				. esc_html__( 'Your Stripe account has been disconnected. Split Pay will no longer send your payouts until you reconnect.', 'bsd-woo-stripe-connect-split-pay' )
				. '</p>';
		}

		if ( $account_id !== '' && $is_onboard ) {
			// Build off the CURRENT request URI so the WCFM dashboard endpoint path
			// (…/spp-stripe-connect/) is preserved and the vendor returns to this tab.
			$disconnect_url = esc_url(
				add_query_arg(
					[
						'spp_action'            => 'vendor_disconnect',
						'spp_mode'              => $mode,
						'acc_id'                 => $account_id,
						'_spp_disconnect_nonce' => wp_create_nonce( self::disconnectNonceAction( $mode, $account_id ) ),
					]
				)
			);
			// 3.8.0 (sc-7200): when the vendor QR feature is enabled, the
			// connected state also shows the vendor their payment QR code.
			$qr_html = class_exists( '\SplitPay\Core\VendorQr' ) ? \SplitPay\Core\VendorQr::render( $user_id ) : '';
			return '<div class="spp-vendor-connect spp-vendor-connect--connected">'
				. $notice
				. '<p>' . esc_html( $atts['connected_label'] ) . '</p>'
				. $qr_html
				. '<a class="button spp-vendor-disconnect" href="' . $disconnect_url . '">'
				. esc_html__( 'Disconnect Stripe account', 'bsd-woo-stripe-connect-split-pay' )
				. '</a>'
				. '</div>';
		}

		if ( $account_id !== '' && ! $is_onboard ) {
			$action_url = esc_url(
				add_query_arg(
					[
						'spp_action'         => 'vendor_connect',
						'spp_mode'           => $mode,
						'_spp_connect_nonce' => wp_create_nonce( 'spp_vendor_connect|' . $mode ),
					],
					get_permalink() ?: home_url( '/' )
				)
			);
			return '<div class="spp-vendor-connect spp-vendor-connect--pending">'
				. '<p>' . esc_html( $atts['pending_label'] ) . '</p>'
				. '<a class="button button-primary" href="' . $action_url . '">'
				. esc_html__( 'Resume Stripe Onboarding', 'bsd-woo-stripe-connect-split-pay' )
				. '</a>'
				. '</div>';
		}

		$action_url = esc_url(
			add_query_arg(
				[
					'spp_action'         => 'vendor_connect',
					'spp_mode'           => $mode,
					'_spp_connect_nonce' => wp_create_nonce( 'spp_vendor_connect|' . $mode ),
				],
				get_permalink() ?: home_url( '/' )
			)
		);

		return '<div class="spp-vendor-connect spp-vendor-connect--connect">'
			. $notice
			. '<a class="button button-primary" href="' . $action_url . '">'
			. esc_html( $atts['button_label'] )
			. '</a>'
			. '</div>';
	}

	public function maybeHandleConnect(): void {
		if ( is_admin() ) {
			return;
		}
		if ( empty( $_GET['spp_action'] ) || $_GET['spp_action'] !== 'vendor_connect' ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( home_url( '/' ) ) );
			exit;
		}
		$requested_mode = isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '';
		$user_id_for_storage = get_current_user_id();
		if ( self::networkMultisite()
			&& ( self::wcfmIdentityBoundGenericConnectEnabled() || self::userUsesSiteScopedStorage( $user_id_for_storage ) )
			&& ! in_array( $requested_mode, array( 'test', 'live' ), true )
		) {
			wp_die( esc_html__( 'Invalid Stripe mode. Please return to the page and try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 400 ] );
		}
		$mode = in_array( $requested_mode, array( 'test', 'live' ), true ) ? $requested_mode : self::current_site_mode();
		if ( empty( $_GET['_spp_connect_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_spp_connect_nonce'] ) ), 'spp_vendor_connect|' . $mode )
		) {
			wp_die( esc_html__( 'Invalid request. Please refresh and try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 400 ] );
		}

		$current_user = wp_get_current_user();
		// 3.7.5 static-analysis: wp_get_current_user() always returns WP_User,
		// so the redundant null/falsy check was dropped. ID===0 covers
		// anonymous visitors.
		if ( 0 === $current_user->ID ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		if ( self::wcfmIdentityBoundGenericConnectEnabled()
			&& ! self::isAuthorizedWcfmVendorUser( $current_user )
		) {
			wp_die(
				esc_html__( 'This onboarding action is only available to a signed-in WCFM store vendor.', 'bsd-woo-stripe-connect-split-pay' ),
				'',
				[ 'response' => 403 ]
			);
		}
		if ( self::wcfmIdentityBoundGenericConnectEnabled()
			&& ! $this->ensureIdentityBoundSiteStorageForUser( (int) $current_user->ID, $mode )
		) {
			wp_die( esc_html__( 'Could not start Stripe onboarding. Please try again later.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 500 ] );
		}

		$return_url  = get_permalink() ?: home_url( '/' );
		$secret_key  = $this->resolveStripeSecretKeyForMode( $mode );
		if ( $secret_key === '' ) {
			wp_die(
				esc_html__( 'Stripe is not yet configured by the site administrator.', 'bsd-woo-stripe-connect-split-pay' ),
				'',
				[ 'response' => 500 ]
			);
		}

		try {
			$stripe   = new \Stripe\StripeClient( $secret_key );
			$existing = $this->siteScopedAccountForUser( (int) $current_user->ID, $mode );
			$account_snapshot = $existing;
			$identity_generation = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();

			if ( $existing === '' ) {
				/**
				 * Filter the arguments passed to Stripe's accounts->create() when a
				 * new vendor connects via the front-end shortcode.
				 *
				 * Pre-3.7.5 (sc-7186) this hard-coded ['type' => 'standard']. 3.8.1: the
				 * default `type` now comes from the Vendor Onboarding → Account Type
				 * setting (`spp_vendor_account_type`, 'standard' | 'express'; default
				 * 'standard', so unchanged for existing installs) via
				 * spp_vendor_account_type(). This filter still runs on top and overrides
				 * that default. This call uses Stripe's Accounts v1 create endpoint; the
				 * filter can select Custom (`type` => `custom`) or adjust other parameters
				 * accepted by that endpoint. Since 3.8.5, only when a new Stripe platform refuses
				 * v1 account creation does createConnectedAccount() fall back to Accounts v2.
				 *
				 * @since 3.7.5
				 *
				 * @param array  $args    Args passed to $stripe->accounts->create().
				 * @param string $context 'shortcode' (front-end self-service) or
				 *                        'admin' (admin "Onboard new account" button).
				 *
				 * @link https://docs.stripe.com/api/accounts/create Stripe Accounts v1 create docs.
				 * @todo SPP 3.8.0 (sc-7190) — full v1 → v2 migration with capability negotiation.
				 */
				// 3.8.1: default type from the spp_vendor_account_type setting (see docblock).
				$spp_default_type = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_vendor_account_type' )
					? \BSD_Split_Pay_Stripe_Connect_Woo\spp_vendor_account_type()
					: 'standard';
				$account_args = apply_filters( 'spp_account_create_args', [ 'type' => $spp_default_type ], 'shortcode' );
				$account_id   = self::createConnectedAccount( $stripe, $account_args );
				if ( $account_id === '' ) {
					wp_die( esc_html__( 'Could not start Stripe onboarding. Please try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 500 ] );
				}
			} else {
				$account_id = $existing;
			}

			// Re-enter the key-save lock after provider account creation. The exact key
			// must still be current, and it stays locked through the identity write and
			// AccountLink creation so an old-platform account cannot cross generations.
			$finalized = $this->withCurrentOnboardingKeyLock(
				$mode,
				$secret_key,
				$identity_generation,
				function () use ( $current_user, $mode, $account_id, $account_snapshot, $return_url, $stripe ): array {
					// A concurrent winner is authoritative. A concurrent disconnect leaves
					// no mapping and stops this stale request.
					$remembered = $this->rememberSiteScopedAccountForUser(
						(int) $current_user->ID,
						$mode,
						(string) $account_id,
						(string) $account_snapshot
					);
					if ( $remembered === '' ) {
						throw new \RuntimeException( 'Could not persist the site-scoped vendor account mapping.' );
					}
					$return_exp  = time() + self::connectTokenTtl();
					return array(
						'account_id' => $remembered,
						'url'        => self::createOnboardingLink(
							$stripe,
							$remembered,
							add_query_arg( [ 'spp_action' => 'vendor_connect', 'spp_mode' => $mode, '_spp_connect_nonce' => wp_create_nonce( 'spp_vendor_connect|' . $mode ) ], $return_url ),
							add_query_arg(
								array(
									'spp_event'       => 'vendor_connect_return',
									'acc_id'          => $remembered,
									'spp_mode'        => $mode,
									'spp_user_return' => '1',
									'spp_token'       => self::sign_user_return_token( (int) $current_user->ID, $remembered, $mode, $return_exp ),
								),
								$return_url
							)
						),
					);
				}
			);
			if ( ! is_array( $finalized ) || empty( $finalized['url'] ) ) {
				throw new \RuntimeException( 'The Stripe platform key changed while onboarding was starting. Please try again.' );
			}

			if ( ! empty( $finalized['url'] ) ) {
				// Whitelist Stripe-hosted onboarding hosts so wp_safe_redirect()
				// doesn't reject them (Stripe rotates between connect.stripe.com
				// and hooks.stripe.com depending on flow).
				$stripe_redirect_hosts = function ( $hosts ) {
					$hosts[] = 'connect.stripe.com';
					$hosts[] = 'hooks.stripe.com';
					$hosts[] = 'dashboard.stripe.com';
					$hosts[] = 'accounts.stripe.com'; // 3.8.5 (N-55): Account Links v2 (Accounts v2 onboarding) URLs.
					return $hosts;
				};
				add_filter( 'allowed_redirect_hosts', $stripe_redirect_hosts );
				wp_safe_redirect( esc_url_raw( (string) $finalized['url'] ) );
				remove_filter( 'allowed_redirect_hosts', $stripe_redirect_hosts );
				exit;
			}
		} catch ( \Exception $e ) {
			// Use the global safe-log helper so the IntegrationLogGuardTest
			// regression assertion stays clean. It writes to WooCommerce's log
			// (source "split-pay"), or PHP's error log without WooCommerce.
			if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log(
					'[Split Pay Vendor Connect Shortcode] ' . $e->getMessage()
				);
			} else {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[Split Pay Vendor Connect Shortcode] ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			wp_die(
				esc_html( self::onboardingFailureText( $e ) ),
				'',
				[ 'response' => 500 ]
			);
		}
	}

	/**
	 * 3.8.0 — handle a vendor disconnecting their Stripe account from the front end
	 * (the WCFM dashboard "Stripe Payouts" tab, or any page carrying the shortcode).
	 *
	 * Removes only the current site's vendor↔account mode mapping plus exact
	 * connect-link pair memos. Single-site legacy usermeta is cleared as a downgrade
	 * mirror; multisite never touches network-global identity meta. The Stripe account
	 * itself is NOT deleted — the vendor owns it and may reconnect later. Fires
	 * spp_vendor_disconnected so marketplace adapters unlink the vendor's products,
	 * which is what actually stops transfers routing to the now-dead account.
	 */
	public function maybeHandleDisconnect(): void {
		if ( is_admin() ) {
			return;
		}
		if ( empty( $_GET['spp_action'] ) || $_GET['spp_action'] !== 'vendor_disconnect' ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( home_url( '/' ) ) );
			exit;
		}
		$requested_mode = isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '';
		$requested_acct = isset( $_GET['acc_id'] ) ? sanitize_text_field( wp_unslash( $_GET['acc_id'] ) ) : '';
		$user_id_for_storage = get_current_user_id();
		if ( self::networkMultisite()
			&& self::userUsesSiteScopedStorage( $user_id_for_storage )
			&& ! in_array( $requested_mode, array( 'test', 'live' ), true )
		) {
			wp_die( esc_html__( 'Invalid Stripe mode. Please return to the page and try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 400 ] );
		}
		$mode = in_array( $requested_mode, array( 'test', 'live' ), true ) ? $requested_mode : self::current_site_mode();
		if ( empty( $_GET['_spp_disconnect_nonce'] )
			|| $requested_acct === ''
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_GET['_spp_disconnect_nonce'] ) ),
				self::disconnectNonceAction( $mode, $requested_acct )
			)
		) {
			wp_die( esc_html__( 'Invalid request. Please refresh and try again.', 'bsd-woo-stripe-connect-split-pay' ), '', [ 'response' => 400 ] );
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		if ( ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire() ) {
			wp_die(
				esc_html( \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_busy_message() ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}

		$disconnected = false;
		try {
			// Re-read after winning the lock. A stale link cannot disconnect a newly
			// selected account, and multisite never consults network-global usermeta.
			$old_accounts = $this->siteScopedAccountsForUser( $user_id );
			$old_acct     = trim( (string) ( $old_accounts[ $mode ] ?? '' ) );
			if ( $old_acct !== $requested_acct ) {
				$old_acct = '';
			}

			if ( $old_acct !== '' && $this->forgetSiteScopedAccountsForUser( $user_id, $old_acct, $mode ) ) {
				$disconnected = true;
			}
		} finally {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release();
		}
		if ( $disconnected ) {
			/**
			 * A vendor disconnected their Stripe account on this site. Adapters (e.g. the
			 * WCFM product linker) unlink the vendor's products so no transfer routes to
			 * the now-removed account; back-fill re-links them if the vendor reconnects.
			 *
			 * This runs only after releasing the platform-state lock. Product unlinkers
			 * acquire the separate product-settings lock, and legacy databases cannot
			 * safely retain two named locks on one connection.
			 *
			 * @since 3.8.0
			 * @param int    $user_id  The vendor's user id.
			 * @param string $old_acct The acct_ id that was unlinked (may be '').
			 * @param string $mode     Exact Stripe mode that was disconnected.
			 */
			do_action( 'spp_vendor_disconnected', $user_id, $old_acct, $mode );
		}
		if ( ! $disconnected ) {
			wp_die(
				esc_html__( 'Split Pay could not safely save this disconnect. Nothing was disconnected. Please try again.', 'bsd-woo-stripe-connect-split-pay' ),
				'',
				array( 'response' => 500, 'back_link' => true )
			);
		}

		// Return to the same page/tab (minus the action args), with a flag render()
		// turns into a one-time confirmation. Built off the current request URI so
		// the WCFM dashboard endpoint path is preserved.
		$back = remove_query_arg( [ 'spp_action', '_spp_disconnect_nonce' ] );
		wp_safe_redirect( add_query_arg( 'spp_disconnected', '1', $back ) );
		exit;
	}

	/**
	 * 3.8.0 (sc-7133 §3c) — process the standard shortcode onboarding RETURN.
	 *
	 * maybeHandleConnect() sends vendors to Stripe with a return_url of
	 * ?spp_event=vendor_connect_return&acc_id=…, but nothing previously handled
	 * that return: is_onboard was never set to '1', and — unlike the admin
	 * onboard_success handler (class-bsd-sca.php) — the account was never inserted
	 * into the bsd_strp_accnt catalog. So a vendor who connected through the
	 * front-end shortcode (e.g. the WCFM dashboard Connect CTA) stayed INVISIBLE
	 * to the catalog-backed account resolution the splitter relies on, and the
	 * shortcode kept showing "Resume onboarding" forever.
	 *
	 * This mirrors the admin path exactly (acct id, business name, mode) and stores
	 * email for display/prefill only. Account identity comes from exact ids and the
	 * site-scoped signed/user pair registries, never from matching email metadata.
	 *
	 * Scope guard: a logged-in return must match the exact current-site user/mode
	 * mapping and its site-bound HMAC. Anonymous generic returns may catalog the
	 * provider account but cannot claim a network user. Pre-3.8.4 compatibility is
	 * single-site only and first imports the exact legacy account under the lock.
	 */
	public function maybeHandleConnectReturn(): void {
		if ( is_admin() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- return intent is authenticated by a site/user/account/mode HMAC, or by the legacy single-site exact mapping below.
		if ( empty( $_GET['spp_event'] ) || $_GET['spp_event'] !== 'vendor_connect_return' ) {
			return;
		}
		if ( empty( $_GET['acc_id'] ) ) {
			return;
		}
		$acc_id = sanitize_text_field( wp_unslash( $_GET['acc_id'] ) );

		$spp_token       = isset( $_GET['spp_token'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_token'] ) ) : '';
		$raw_mode        = isset( $_GET['spp_mode'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_mode'] ) ) : '';
		$is_user_return  = isset( $_GET['spp_user_return'] ) && $_GET['spp_user_return'] === '1';

		if ( $is_user_return ) {
			if ( ! is_user_logged_in() || ! in_array( $raw_mode, array( 'test', 'live' ), true ) ) {
				return;
			}
			$user_id = get_current_user_id();
			// Standard shortcode links are signed for legacy users too. The token
			// binds site/user/account/mode; recordUserConnectReturn additionally
			// requires that user's exact current account without opting in storage.
			if ( ! self::verify_user_return_token( $user_id, $acc_id, $raw_mode, $spp_token ) ) {
				return;
			}
			$this->recordUserConnectReturn( $user_id, $acc_id, $raw_mode );
			return;
		}

		// Forwardable links always include an exact signed mode. A logged-in generic
		// link is promoted to the same exact user/account return path; anonymous
		// generic returns may catalog the account but never claim a network user.
		if ( $spp_token !== '' ) {
			if ( ! in_array( $raw_mode, array( 'test', 'live' ), true ) ) {
				return;
			}
			$spp_ref = isset( $_GET['spp_ref'] ) ? sanitize_text_field( wp_unslash( $_GET['spp_ref'] ) ) : '';
			if ( ! self::verify_connect_token( $spp_ref, $raw_mode, $spp_token ) ) {
				return;
			}
			$user_id = is_user_logged_in() ? get_current_user_id() : 0;
			if ( $user_id > 0 && self::userUsesSiteScopedStorage( $user_id )
				&& $this->siteScopedAccountForUser( $user_id, $raw_mode ) === $acc_id ) {
				$this->recordUserConnectReturn( $user_id, $acc_id, $raw_mode );
			} else {
				$this->recordForwardedConnectReturn( $acc_id, $raw_mode );
			}
			return;
		}

		// Compatibility for a 3.8.3 account link. Unmarked users retain exact network
		// usermeta semantics on multisite; marked users require their site-bound token.
		if ( ! is_user_logged_in() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( self::networkMultisite() && self::userUsesSiteScopedStorage( $user_id ) ) {
			return;
		}
		$mode    = self::current_site_mode();
		if ( $this->siteScopedAccountForUser( $user_id, $mode ) !== $acc_id ) {
			return;
		}
		$this->recordUserConnectReturn( $user_id, $acc_id, $mode );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/** Complete one exact logged-in user/site/mode/account return exactly once. */
	private function recordUserConnectReturn( int $userId, string $accountId, string $mode ): void {
		$accountId = trim( $accountId );
		$mode      = $mode === 'test' ? 'test' : 'live';
		$state     = $this->siteScopedVendorState( $userId, $mode );
		if ( $accountId === '' || (string) $state['account_id'] !== $accountId || ! empty( $state['onboarded'] ) ) {
			return;
		}
		$secretKey = $this->resolveStripeSecretKeyForMode( $mode );
		if ( $secretKey === '' ) {
			return;
		}

		$lockAcquired   = false;
		$completedEvent = null;
		try {
			$stripe  = new \Stripe\StripeClient( $secretKey );
			$account = $stripe->accounts->retrieve( $accountId, array() );
			if ( ! self::onboardingSubmitted( $account ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Vendor Connect Return] ' . $accountId . ' returned before Stripe onboarding was finished; not marked connected yet.', 'info' );
				return;
			}
			if ( ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire() ) {
				$this->addPlatformStateRetryNotice();
				return;
			}
			$lockAcquired = true;
			$currentKey = $this->resolveStripeSecretKeyForMode( $mode );
			if ( $currentKey === '' || ! hash_equals( $secretKey, $currentKey ) ) {
				$this->addPlatformStateRetryNotice();
				return;
			}
			$current = $this->siteScopedVendorState( $userId, $mode );
			if ( (string) $current['account_id'] !== $accountId || ! empty( $current['onboarded'] ) ) {
				return;
			}

			$accounts = new \SplitPay\Core\ConnectedAccounts();
			if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $account ) ) {
				if ( ! $accounts->deleteAccountMembership( $accountId, $mode ) ) {
					$this->addPlatformStateRetryNotice();
				}
				return;
			}
			$name  = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $account );
			$email = ! empty( $account->email ) ? (string) $account->email : '';
			if (
				! $accounts->upsertAccountMembership( $accountId, $mode, $name, $email )
				|| null === $accounts->getAccountByIdAndMode( $accountId, $mode )
			) {
				$this->addPlatformStateRetryNotice();
				return;
			}
			$marked = $this->markSiteScopedAccountOnboarded( $userId, $mode, $accountId );
			if ( empty( $marked['ok'] ) ) {
				$this->addPlatformStateRetryNotice();
				return;
			}
			if ( ! empty( $marked['changed'] ) ) {
				$completedEvent = array( $userId, $accountId, $mode );
			}
		} catch ( \Throwable $e ) {
			if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Vendor Connect Return] ' . $e->getMessage() );
			} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[Split Pay Vendor Connect Return] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		} finally {
			if ( $lockAcquired ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release();
			}
		}
		if ( is_array( $completedEvent ) ) {
			try {
				// Product linkers and vendor-product automation acquire the separate
				// product-settings lock, which cannot be nested safely on legacy
				// single-named-lock database servers.
				do_action( 'spp_vendor_connected', $completedEvent[0] );
				do_action( 'spp_vendor_onboarding_completed', $completedEvent[0], $completedEvent[1], $completedEvent[2] );
			} catch ( \Throwable $e ) {
				if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
					\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Vendor Connect Return] ' . $e->getMessage() );
				} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( '[Split Pay Vendor Connect Return] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
		}
	}

	/**
	 * 3.8.1 (M2) — record the catalog row for a vendor returning from a forwarded /
	 * generic connect link, tagged with the link's mode. Retrieves the account with
	 * the SAME per-mode platform key the connect link used, and inserts (idempotently)
	 * only when onboarding is complete (ToS accepted) — mirroring the standard-path and
	 * admin onboard_success handlers. Fully Throwable-guarded: any failure just leaves
	 * the row to be picked up by the next "Sync all modes", never fatals the page.
	 *
	 * @param string $acc_id The connected account id returned by Stripe (acct_...).
	 * @param string $mode   The link's mode 'test'|'live' (already token-validated).
	 */
	private function recordForwardedConnectReturn( string $acc_id, string $mode ): void {
		$acc_id = trim( $acc_id );
		$mode   = ( $mode === 'test' ) ? 'test' : 'live';
		if ( $acc_id === '' || ! defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
			return;
		}

		$lock_acquired = false;
		try {
			$secret_key = $this->resolveStripeSecretKeyForMode( $mode );
			if ( $secret_key === '' ) {
				return;
			}

			$stripe  = new \Stripe\StripeClient( $secret_key );
			$account = $stripe->accounts->retrieve( $acc_id, array() );

			// Only record a COMPLETED onboarding — the same ToS gate the standard
			// return + admin onboard_success handlers use. If not complete, leave it
			// for a later sync so we don't catalog a half-onboarded account.
			if ( ! self::onboardingSubmitted( $account ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Forwarded Connect Return] ' . $acc_id . ' returned before Stripe onboarding was finished; not recorded yet.', 'info' );
				return;
			}

			$name  = \SplitPay\Core\ConnectedAccounts::resolveAccountDisplayName( $account );
			$email = ! empty( $account->email ) ? (string) $account->email : '';

			if ( ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire() ) {
				$this->addPlatformStateRetryNotice();
				return;
			}
			$lock_acquired = true;
			$current_secret_key = $this->resolveStripeSecretKeyForMode( $mode );
			if ( '' === $current_secret_key || ! hash_equals( $secret_key, $current_secret_key ) ) {
				$this->addPlatformStateRetryNotice();
				return;
			}

			$accounts = new \SplitPay\Core\ConnectedAccounts();
			if ( \SplitPay\Core\ConnectedAccounts::isRejectedAccount( $account ) ) {
				if ( ! $accounts->deleteAccountMembership( $acc_id, $mode ) ) {
					$this->addPlatformStateRetryNotice();
				}
				return;
			}
			if ( ! $accounts->upsertAccountMembership( $acc_id, $mode, $name, $email ) ) {
				$this->addPlatformStateRetryNotice();
			}
		} catch ( \Exception $e ) {
			if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Forwarded Connect Return] ' . $e->getMessage() );
			} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[Split Pay Forwarded Connect Return] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		} finally {
			if ( $lock_acquired ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release();
			}
		}
	}

	/**
	 * Queue the shared secret-free retry message for the front-end request.
	 */
	private function addPlatformStateRetryNotice(): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice(
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_busy_message(),
				'notice'
			);
		}
	}

	private function resolveStripeSecretKey(): string {
		// 3.8.1 (Caroline C-ONBOARD): resolve through the canonical, mode-aware
		// resolver (PlatformDetector::candidateKeys — reads spp_wc_stripe_{mode}_secret_key,
		// where the Integrations tab actually saves the platform key, FIRST, and skips
		// OAuth/connected-scoped keys that cannot create connected accounts). The old
		// legacy slots (stripe_*_api_secret_key / woocommerce_stripe_settings) never saw
		// that key, so onboarding failed even when correctly configured. Mode follows
		// the universal active integration, with the legacy resolver as fallback.
		$mode = function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' )
			? \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode()
			: \SplitPay\Core\TransferLogger::resolveStripeMode();
		$mode = $mode === 'test' ? 'test' : 'live';

		return $this->resolveStripeSecretKeyForMode( $mode );
	}
}
