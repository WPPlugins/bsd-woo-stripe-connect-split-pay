<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GatewayCompatibility — scans the site's enabled WooCommerce payment gateways
 * and classifies each for Split Pay compatibility (3.8.0).
 *
 * Two layers, matching how the engine actually behaves:
 *
 *   1. {@see scan()} — a cheap, signature-based pass (NO Stripe call) that runs
 *      on render. It answers "could this gateway's charges be split?" from the
 *      gateway's id / class / title:
 *        - WooPayments → INCOMPATIBLE (charge settles in a WooPayments-managed
 *          Stripe account, not the merchant's platform — no source_transaction).
 *        - Official WC Stripe (`stripe`) + any `stripe_*` method (Payment
 *          Plugins et al.) → COMPATIBLE (Stripe, merchant's own keys).
 *        - Anything else that smells of Stripe → UNKNOWN (we can't be sure the
 *          charge lands in the merchant's account without a real order).
 *        - Everything else (PayPal/Square/…) → INCOMPATIBLE (no Stripe charge).
 *
 *   2. {@see verdictForOrderCharge()} — the empirical truth used by the "Verify
 *      against Stripe" action: take a real recent order from the gateway, resolve
 *      its charge, and check it actually exists in the merchant's platform
 *      account. This is the SAME test the TransferEngine applies per transaction,
 *      so a green verify means a green split.
 *
 * Signature classification can be optimistic (a gateway can look like Stripe but
 * settle into a different account); the empirical verify is what downgrades a
 * COMPATIBLE/UNKNOWN to INCOMPATIBLE when a charge isn't in the platform account.
 *
 * @since 3.8.0
 */
class GatewayCompatibility {

	const COMPATIBLE   = 'compatible';
	const INCOMPATIBLE = 'incompatible';
	const UNKNOWN      = 'unknown';

	/**
	 * Classify every ENABLED WooCommerce gateway. Signature-based, no Stripe call.
	 *
	 * @return array<int,array{id:string,title:string,verdict:string,verifiable:bool,reason:string}>
	 */
	public static function scan( bool $enabled_only = false ): array {
		$rows = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
			return $rows;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( ! is_array( $gateways ) ) {
			return $rows;
		}
		foreach ( $gateways as $gateway ) {
			$enabled = ( isset( $gateway->enabled ) && $gateway->enabled === 'yes' );
			// Show ALL registered gateways by default (a compatibility audit wants
			// to know about a method even before it is switched on), tagging each
			// with its enabled state. Pass true to restrict to active methods.
			if ( $enabled_only && ! $enabled ) {
				continue;
			}
			$row              = self::classify( $gateway );
			$row['enabled']   = $enabled;
			$pl               = self::pluginForGateway( $gateway );
			$row['plugin']    = $pl['name'];
			$row['plugin_id'] = $pl['slug'];
			$rows[]           = $row;
		}
		return $rows;
	}

	/** @var array<string,string>|null cache of plugin-dir → display Name. */
	private static $plugin_names = null;

	/**
	 * Identify the plugin a gateway object belongs to, from its defining class
	 * file path (…/plugins/<slug>/…). Lets the UI group methods under their plugin
	 * instead of listing ~100 flat rows.
	 *
	 * @return array{slug:string,name:string}
	 */
	private static function pluginForGateway( $gateway ): array {
		$slug = '';
		try {
			$file = (string) ( new \ReflectionClass( $gateway ) )->getFileName();
			if ( preg_match( '#[/\\\\]plugins[/\\\\]([^/\\\\]+)[/\\\\]#', $file, $m ) ) {
				$slug = $m[1];
			} elseif ( strpos( $file, 'woocommerce' ) !== false ) {
				$slug = 'woocommerce';
			}
		} catch ( \Throwable $e ) {
			$slug = '';
		}
		if ( $slug === '' ) {
			return array( 'slug' => 'other', 'name' => __( 'Other', 'bsd-woo-stripe-connect-split-pay' ) );
		}
		return array( 'slug' => $slug, 'name' => self::pluginName( $slug ) );
	}

	/** Map a plugin directory slug to its human Name (from get_plugins, cached). */
	private static function pluginName( string $slug ): string {
		if ( self::$plugin_names === null ) {
			self::$plugin_names = array();
			if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'get_plugins' ) ) {
				foreach ( get_plugins() as $file => $data ) {
					$dir = explode( '/', $file )[0];
					if ( ! isset( self::$plugin_names[ $dir ] ) ) {
						self::$plugin_names[ $dir ] = ! empty( $data['Name'] ) ? (string) $data['Name'] : $dir;
					}
				}
			}
		}
		if ( $slug === 'woocommerce' ) {
			return __( 'WooCommerce (built-in)', 'bsd-woo-stripe-connect-split-pay' );
		}
		return self::$plugin_names[ $slug ] ?? $slug;
	}

	/**
	 * Classify one gateway object from its signature.
	 *
	 * @param object $gateway A WC_Payment_Gateway instance.
	 * @return array{id:string,title:string,verdict:string,verifiable:bool,reason:string}
	 */
	public static function classify( $gateway ): array {
		$id    = isset( $gateway->id ) ? (string) $gateway->id : '';
		$title = '';
		if ( ! empty( $gateway->method_title ) ) {
			$title = (string) $gateway->method_title;
		} elseif ( ! empty( $gateway->title ) ) {
			$title = wp_strip_all_tags( (string) $gateway->title );
		} else {
			$title = $id;
		}
		$class = is_object( $gateway ) ? get_class( $gateway ) : '';

		// WooPayments — a Stripe gateway, but NOT compatible: the charge lives in
		// a WooPayments-managed account, so it can never be a transfer source.
		if ( $id === 'woocommerce_payments' || strpos( $id, 'woocommerce_payments' ) === 0
			|| stripos( $class, 'WCPay' ) !== false || stripos( $class, 'WC_Payment_Gateway_WCPay' ) !== false ) {
			return self::row( $id, $title, self::INCOMPATIBLE, false,
				__( 'WooCommerce Payments settles into a WooPayments-managed Stripe account, not your platform account — its charges cannot be used as a transfer source, so Split Pay skips them.', 'bsd-woo-stripe-connect-split-pay' ) );
		}

		// Official WooCommerce Stripe gateway.
		if ( $id === 'stripe' || stripos( $class, 'WC_Stripe' ) !== false ) {
			return self::row( $id, $title, self::COMPATIBLE, true,
				__( 'Official WooCommerce Stripe gateway, using your own Stripe keys — Split Pay splits its charges automatically.', 'bsd-woo-stripe-connect-split-pay' ) );
		}

		// Payment Plugins for Stripe + any `stripe_*` payment method. Every Payment
		// Plugins gateway id is prefixed `stripe_`, so this covers current and
		// future ones without a hardcoded list.
		if ( strpos( $id, 'stripe_' ) === 0 || stripos( $class, 'PaymentPlugins' ) !== false ) {
			return self::row( $id, $title, self::COMPATIBLE, true,
				__( 'Stripe payment method (Payment Plugins / Stripe), using your own Stripe keys — Split Pay splits its charges automatically.', 'bsd-woo-stripe-connect-split-pay' ) );
		}

		// Smells of Stripe but we can't confirm the account from the signature.
		if ( strpos( $id, 'stripe' ) !== false || stripos( $class, 'stripe' ) !== false || stripos( $title, 'stripe' ) !== false ) {
			return self::row( $id, $title, self::UNKNOWN, true,
				__( 'Looks Stripe-backed. Split Pay will split its charges automatically as long as they land in your Stripe account — use “Verify against Stripe” to confirm with a recent order.', 'bsd-woo-stripe-connect-split-pay' ) );
		}

		// Not a Stripe gateway.
		return self::row( $id, $title, self::INCOMPATIBLE, false,
			__( 'Not a Stripe gateway — Split Pay only splits Stripe charges, so orders paid this way are left untouched.', 'bsd-woo-stripe-connect-split-pay' ) );
	}

	/**
	 * Empirical verdict for a single gateway id: find a recent order placed with
	 * it, resolve the Stripe charge, and check it exists IN the platform account
	 * bound to $stripe. This is the same retrieve-in-platform-account test the
	 * engine gates every transfer on.
	 *
	 * @param string        $gatewayId WC gateway id.
	 * @param StripeService $stripe    Service bound to the platform key.
	 * @return array{checked:bool,verdict:?string,charge:string,order_id:int,reason:string}
	 */
	public static function verdictForOrderCharge( string $gatewayId, StripeService $stripe ): array {
		$result = array( 'checked' => false, 'verdict' => null, 'charge' => '', 'order_id' => 0, 'reason' => '' );

		if ( $gatewayId === '' || ! function_exists( 'wc_get_orders' ) ) {
			return $result;
		}

		// Recent paid-ish orders, newest first. We deliberately do NOT rely on
		// wc_get_orders' `payment_method` query arg — it is not honoured on every
		// WC / HPOS setup (it silently returns ALL orders) — and instead match the
		// gateway id in PHP, which is reliable either way. Drafts/pending are
		// excluded: they carry no charge.
		$order_ids = wc_get_orders( array(
			'limit'   => 30,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => array( 'processing', 'completed', 'on-hold', 'refunded' ),
			'return'  => 'ids',
		) );

		$resolver = class_exists( '\\SplitPay\\Integrations\\WooCommerce\\Gateways\\GenericStripeGateway' )
			? new \SplitPay\Integrations\WooCommerce\Gateways\GenericStripeGateway()
			: null;

		$matched = 0;
		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( $oid );
			// wc_get_order can return a WC_Order_Refund (no get_payment_method);
			// only real orders carry a payment method to match.
			if ( ! $order instanceof \WC_Order || $order->get_payment_method() !== $gatewayId ) {
				continue;
			}
			$matched++;
			$charge = $resolver ? (string) $resolver->resolveChargeId( $order ) : '';
			// A concrete charge id — ch_ (card) or py_ (non-card: WeChat, Alipay,
			// ACH, …). resolveChargeId has already hopped any pi_ to its latest
			// charge, so a remaining pi_ means the hop failed (skip it).
			if ( $charge === '' || ! preg_match( '/^(ch|py)_/', $charge ) ) {
				continue;
			}
			$result['checked']  = true;
			$result['charge']   = $charge;
			$result['order_id'] = (int) $oid;
			try {
				$stripe->retrieveCharge( $charge );
				$result['verdict'] = self::COMPATIBLE;
				$result['reason']  = sprintf(
					/* translators: %d = order id. */
					__( 'Verified: the charge from order #%d is in your Stripe account, so transfers will fire.', 'bsd-woo-stripe-connect-split-pay' ),
					(int) $oid
				);
			} catch ( \Stripe\Exception\InvalidRequestException $e ) {
				$code = method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '';
				if ( $code === 'resource_missing' || ( method_exists( $e, 'getHttpStatus' ) && (int) $e->getHttpStatus() === 404 ) ) {
					$result['verdict'] = self::INCOMPATIBLE;
					$result['reason']  = sprintf(
						/* translators: %d = order id. */
						__( 'The charge from order #%d is NOT in your Stripe account (it settled elsewhere), so it cannot be split.', 'bsd-woo-stripe-connect-split-pay' ),
						(int) $oid
					);
				} else {
					$result['reason'] = __( 'Could not verify the recent charge against Stripe.', 'bsd-woo-stripe-connect-split-pay' );
				}
			} catch ( \Throwable $e ) {
				$result['reason'] = __( 'Could not verify the recent charge against Stripe.', 'bsd-woo-stripe-connect-split-pay' );
			}
			return $result;
		}

		$result['reason'] = $matched > 0
			? __( 'Recent orders from this method carried no resolvable Stripe charge id to verify.', 'bsd-woo-stripe-connect-split-pay' )
			: __( 'No recent paid order from this method yet, so it can’t be verified against Stripe.', 'bsd-woo-stripe-connect-split-pay' );
		return $result;
	}

	/**
	 * Verify a gateway against Stripe WITHOUT necessarily needing an order. Two
	 * paths, most-confident first:
	 *   A. By key (no order) — read the gateway's own Stripe secret key and compare
	 *      its account to the platform account. Same account → compatible; different
	 *      → incompatible. Works for any gateway storing a readable sk_/rk_ key.
	 *   B. By charge (needs a recent order) — the empirical fallback for gateways
	 *      that don't expose a key ({@see verdictForOrderCharge}).
	 * Neither possible → verdict null + a note the caller surfaces ("can't auto-
	 * confirm yet — place a test order").
	 *
	 * @return array{verdict:?string,reason:string,method:string,verified:bool}
	 */
	public static function verify( string $gatewayId, StripeService $platformStripe, string $platformAccountId ): array {
		$out = array( 'verdict' => null, 'reason' => '', 'method' => '', 'verified' => false );

		// A. By key — no order required.
		$gateway = self::gatewayById( $gatewayId );
		if ( $gateway && $platformAccountId !== '' ) {
			$gwKey = self::findGatewayStripeKey( $gateway, $gatewayId );
			if ( $gwKey !== '' ) {
				// Resolve the key's account once per distinct key. A "Verify all"
				// pass over a Stripe plugin's ~40 sub-methods otherwise fires the
				// same retrieveAccount call dozens of times, since they all share
				// one key — memoise so it costs a single Stripe round-trip.
				$acct_id = self::accountIdForKey( $gwKey );
				if ( $acct_id !== null ) {
					if ( $acct_id !== '' ) {
						$same            = ( $acct_id === $platformAccountId );
						$out['verdict']  = $same ? self::COMPATIBLE : self::INCOMPATIBLE;
						$out['verified'] = true;
						$out['method']   = 'key';
						$out['reason']   = $same
							? __( 'Verified by key — configured with the same Stripe account as your platform key, so its charges split. No order needed.', 'bsd-woo-stripe-connect-split-pay' )
							: __( 'Configured with a DIFFERENT Stripe account than your platform key, so its charges are not in your account and cannot be split.', 'bsd-woo-stripe-connect-split-pay' );
						return $out;
					}
					// $acct_id === '' → resolved but account had no id; fall through.
				}
				// $acct_id === null → unreadable/invalid key; fall through to charge.
			}
		}

		// B. By charge — needs a recent order.
		$v = self::verdictForOrderCharge( $gatewayId, $platformStripe );
		if ( ! empty( $v['checked'] ) && ! empty( $v['verdict'] ) ) {
			return array(
				'verdict'  => $v['verdict'],
				'reason'   => $v['reason'],
				'method'   => 'order',
				'verified' => true,
			);
		}

		// Neither path possible — honest note.
		$out['reason'] = __( 'Can’t auto-confirm yet: this gateway exposes no readable Stripe key and has no recent paid order to check. It splits automatically if its charges land in your account — place one test order with it and re-run Verify to confirm.', 'bsd-woo-stripe-connect-split-pay' );
		return $out;
	}

	/** Resolve a registered WC gateway object by id, or null. */
	private static function gatewayById( string $id ) {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
			return null;
		}
		$gws = WC()->payment_gateways()->payment_gateways();
		return ( is_array( $gws ) && isset( $gws[ $id ] ) ) ? $gws[ $id ] : null;
	}

	/** @var array<string,?string> per-request memo: secret key → account id ('' = resolved-no-id, null = invalid). */
	private static $key_account_cache = array();

	/**
	 * The Stripe account id a secret key authenticates as, memoised per request.
	 * Returns '' when the key resolved but carried no id, or null when the key is
	 * unreadable/invalid. Memoising matters at scale: a single "Verify" pass over a
	 * Stripe plugin's ~40 sub-methods shares ONE key, so without this it would fire
	 * the identical retrieveAccount call dozens of times.
	 */
	private static function accountIdForKey( string $key ): ?string {
		if ( ! array_key_exists( $key, self::$key_account_cache ) ) {
			try {
				$acct                            = ( new StripeService( $key ) )->retrieveAccount( 'self' );
				self::$key_account_cache[ $key ] = isset( $acct->id ) ? (string) $acct->id : '';
			} catch ( \Throwable $e ) {
				self::$key_account_cache[ $key ] = null;
			}
		}
		return self::$key_account_cache[ $key ];
	}

	/**
	 * Best-effort: find a Stripe secret key (sk_/rk_) this gateway authenticates
	 * with, so Method A can confirm it WITHOUT an order. Scans, in order:
	 *   1. the gateway object's loaded `settings` array;
	 *   2. its own `woocommerce_<id>_settings` option;
	 *   3. for a SUB-gateway that inherits a shared key, the family settings derived
	 *      from each cumulative id-token prefix — both WC-namespaced
	 *      (`woocommerce_<prefix>_settings`, `…_api_settings`) and the vendor's own
	 *      (`<prefix>_settings`, `<prefix>_api_settings`). This catches the official
	 *      WC-Stripe sub-methods (share `woocommerce_stripe_settings`), Payment
	 *      Plugins' shared API settings, and vendor options like
	 *      `china_payments_settings` (from id `china_payments_stripe_wechat`) —
	 *      without hardcoding any one plugin.
	 * Every pool is scanned one level deep, since some plugins nest the key in a
	 * sub-array. The gateway's OWN settings are matched first, so a configured
	 * gateway always wins over a borrowed family key. Returns '' when no key is
	 * reachable → the caller falls back to the charge (order) method.
	 *
	 * NOTE: borrowing a family key assumes the family shares one Stripe account (the
	 * norm). If it doesn't, Method A may be optimistic — but the engine's per-transfer
	 * retrieve-in-platform-account gate is the real money-safety net, so a UI
	 * false-positive never misfires a split.
	 */
	private static function findGatewayStripeKey( $gateway, string $id ): string {
		$pools        = array();
		$scalar_names = array();
		if ( is_object( $gateway ) && isset( $gateway->settings ) && is_array( $gateway->settings ) ) {
			$pools[] = $gateway->settings;
		}

		// The gateway's own option first, then family options + standalone scalar key
		// options derived from each cumulative id-token prefix (stripe → stripe_cc;
		// china → china_payments → …; fkwcs → fkwcs_stripe → …).
		$option_names = array( 'woocommerce_' . $id . '_settings' );
		$acc          = '';
		foreach ( explode( '_', $id ) as $tok ) {
			$acc            = ( $acc === '' ) ? $tok : ( $acc . '_' . $tok );
			$option_names[] = 'woocommerce_' . $acc . '_settings';
			$option_names[] = 'woocommerce_' . $acc . '_api_settings';
			$option_names[] = $acc . '_settings';
			$option_names[] = $acc . '_api_settings';
			// Conventional standalone key options (FunnelKit's fkwcs_test_secret_key,
			// etc.). A Stripe account id is mode-independent, so any of the account's
			// keys (test or live) resolves to the same acct_ — no mode logic needed.
			$scalar_names[] = $acc . '_test_secret_key';
			$scalar_names[] = $acc . '_secret_key';
			$scalar_names[] = $acc . '_live_secret_key';
		}
		foreach ( array_unique( $option_names ) as $on ) {
			$opt = get_option( $on );
			if ( is_array( $opt ) ) {
				$pools[] = $opt;
			}
		}

		// Array pools first (one level deep), then standalone scalar key options.
		foreach ( $pools as $pool ) {
			$hit = self::firstStripeSecretIn( $pool );
			if ( $hit !== '' ) {
				return $hit;
			}
		}
		foreach ( array_unique( $scalar_names ) as $sn ) {
			$val = get_option( $sn );
			if ( is_string( $val ) && self::looksLikeStripeSecret( $val ) ) {
				return $val;
			}
		}
		return '';
	}

	/** True if a string is a Stripe secret/restricted key (sk_/rk_, test or live). */
	private static function looksLikeStripeSecret( string $val ): bool {
		return (bool) preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]/', $val );
	}

	/** First sk_/rk_ secret in an array pool, scanned one level deep, or ''. */
	private static function firstStripeSecretIn( $pool ): string {
		if ( ! is_array( $pool ) ) {
			return '';
		}
		foreach ( $pool as $value ) {
			if ( is_string( $value ) && self::looksLikeStripeSecret( $value ) ) {
				return $value;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $inner ) {
					if ( is_string( $inner ) && self::looksLikeStripeSecret( $inner ) ) {
						return $inner;
					}
				}
			}
		}
		return '';
	}

	/**
	 * @return array{id:string,title:string,verdict:string,verifiable:bool,reason:string}
	 */
	private static function row( string $id, string $title, string $verdict, bool $verifiable, string $reason ): array {
		return array(
			'id'         => $id,
			'title'      => $title,
			'verdict'    => $verdict,
			'verifiable' => $verifiable,
			'reason'     => $reason,
		);
	}
}
