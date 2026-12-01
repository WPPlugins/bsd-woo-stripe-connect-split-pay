<?php

namespace SplitPay\Integrations\WooCommerce\Gateways;

use SplitPay\Contracts\GatewayAdapterInterface;
use SplitPay\Core\PlatformDetector;
use SplitPay\Core\StripeService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GenericStripeGateway — the universal Stripe gateway adapter (3.8.0).
 *
 * Supersedes the per-gateway adapters (WCStripeGateway / WooStripePaymentGateway)
 * as the fallthrough for ANY Stripe-backed WooCommerce gateway where the merchant
 * uses their OWN Stripe keys (official WC-Stripe, Payment Plugins, and most
 * third-party Stripe gateways). An adapter's only jobs are to supply (a) the
 * platform secret key and (b) the charge id — every money-safety guarantee lives
 * below this seam in {@see \SplitPay\Core\TransferEngine}, so a generic adapter
 * that feeds the engine correctly inherits all of them for free.
 *
 * It cannot (by Stripe's design, not a code limit) cover non-Stripe gateways
 * (PayPal/Square — no Stripe charge to use as source_transaction) or WooPayments
 * (charge lives in a WooPayments-managed account, not the merchant's platform).
 * Those resolve no usable charge in the platform account; the integration skips
 * WooCommerce Payments up front and the engine's charge-not-in-platform-account
 * backstop catches anything else.
 *
 * Key + charge id both come from the SINGLE platform key
 * ({@see PlatformDetector::platformKey()}), which resolves through the existing
 * fallback chain (canonical SPP key → legacy → WC-Stripe settings), so no
 * existing install breaks.
 *
 * @since 3.8.0
 */
class GenericStripeGateway implements GatewayAdapterInterface {

	public function getId(): string {
		return 'spp_generic_stripe';
	}

	public function getName(): string {
		return 'Stripe (universal)';
	}

	public function isActive(): bool {
		// "Active" when SPP has a usable platform key in either mode — that is
		// all this adapter needs to drive transfers for any Stripe gateway.
		return PlatformDetector::platformKey( 'live' ) !== '' || PlatformDetector::platformKey( 'test' ) !== '';
	}

	public function isTestMode(): bool {
		$key = $this->platformSecretKey();
		if ( $key !== '' ) {
			// The key prefix is the single source of truth for mode everywhere
			// else (transfer log, account-mode reconciler).
			return PlatformDetector::secretKeyMode( $key ) === 'test';
		}
		return $this->resolveMode() === 'test';
	}

	public function getSecretKey(): string {
		return $this->platformSecretKey();
	}

	/**
	 * The single platform key (optional interface method probed by
	 * handlePaymentComplete + TransferEngine via method_exists). Same value as
	 * getSecretKey() — there is one platform key per mode for the generic adapter.
	 */
	public function getTransferSecretKey(): string {
		return $this->platformSecretKey();
	}

	/**
	 * 3.8.1 — the platform key for an EXPLICIT mode, so "Sync connected accounts"
	 * can pull BOTH modes' vendors in one click. The caller asks for one specific
	 * mode and must get that mode's key or nothing, otherwise the same key would be
	 * returned for both modes and the batch would be listed (and tagged) twice.
	 *
	 * @param string $mode 'test' | 'live'.
	 */
	public function getTransferSecretKeyForMode( string $mode ): string {
		return (string) PlatformDetector::platformKey( 'test' === $mode ? 'test' : 'live' );
	}

	public function getPublicKey(): string {
		// Unused on the transfer path; the generic adapter does not own a
		// publishable key. Return '' rather than guess a possibly-wrong value.
		return '';
	}

	public function getWebhookSecret(): string {
		// The generic adapter does not own a webhook endpoint/secret; SPP's
		// non-order webhook events arrive on the shared WC-Stripe endpoint and
		// are consumed by the de-hijack listener, not here.
		return '';
	}

	public function resolveChargeId( $eventOrTransaction ): string {
		// JSON-string event (PaymentIntent webhook payload) → hop to latest_charge.
		if ( is_string( $eventOrTransaction ) ) {
			$decoded = json_decode( $eventOrTransaction );
			if ( ! $decoded || empty( $decoded->data->object->id ) ) {
				return '';
			}
			return $this->latestChargeFromIntentId( (string) $decoded->data->object->id );
		}

		// WC_Order → gateway-agnostic order resolution (txn id → known meta keys
		// → broad ch_/pi_/py_ scan), hopping a PaymentIntent ref to its charge.
		if ( $eventOrTransaction instanceof \WC_Order ) {
			$ref = $this->chargeRefFromOrder( $eventOrTransaction );
			if ( $ref === '' ) {
				return '';
			}
			if ( strpos( $ref, 'pi_' ) === 0 ) {
				$charge = $this->latestChargeFromIntentId( $ref );
				return $charge !== '' ? $charge : $ref;
			}
			return $ref;
		}

		// PaymentIntent object / array carrying latest_charge.
		if ( is_object( $eventOrTransaction ) && ! empty( $eventOrTransaction->latest_charge ) ) {
			return (string) $eventOrTransaction->latest_charge;
		}
		if ( is_array( $eventOrTransaction ) && ! empty( $eventOrTransaction['latest_charge'] ) ) {
			return (string) $eventOrTransaction['latest_charge'];
		}

		return '';
	}

	public function getPlatformAccountId(): string {
		// Prefer the persisted, confirmed identity (PlatformDetector / migration)
		// so this is a cheap option read on the hot path.
		$persisted = (string) get_option( 'spp_platform_account_id', '' );
		if ( $persisted !== '' ) {
			return $persisted;
		}

		$secretKey = $this->platformSecretKey();
		if ( $secretKey === '' ) {
			return '';
		}
		try {
			$account = ( new StripeService( $secretKey ) )->retrieveAccount( 'self' );
			return $account->id ?? '';
		} catch ( \Exception $e ) {
			$this->log( 'getPlatformAccountId exception: ' . $e->getMessage() );
			return '';
		}
	}

	public function supportsWebhookSync(): bool {
		// Webhook endpoint sync is the specific gateways' responsibility (they
		// own the WC-Stripe endpoint). The generic adapter does not sync one.
		return false;
	}

	public function getWebhookEndpointId(): string {
		return '';
	}

	/* ---------------------------------------------------------------
	 *  Internals
	 * ------------------------------------------------------------- */

	/**
	 * The single platform secret key for the resolved mode, falling back to the
	 * other mode if the preferred one is unset. Pure option reads (no network) —
	 * safe in the hot transfer path.
	 */
	private function platformSecretKey(): string {
		$mode = $this->resolveMode();
		$key  = PlatformDetector::platformKey( $mode );
		if ( $key !== '' ) {
			return $key;
		}
		$other = ( $mode === 'live' ) ? 'test' : 'live';
		return PlatformDetector::platformKey( $other );
	}

	/**
	 * Resolve the operating mode ('test'|'live'). Prefers an active gateway's
	 * own mode flag (so we match the store's real mode), then falls back to
	 * whichever SPP platform key is configured, preferring live.
	 */
	private function resolveMode(): string {
		$wcs = get_option( 'woocommerce_stripe_settings' );
		if ( is_array( $wcs ) && isset( $wcs['testmode'] ) ) {
			return $wcs['testmode'] === 'yes' ? 'test' : 'live';
		}
		$pp = get_option( 'woocommerce_stripe_api_settings' );
		if ( is_array( $pp ) && isset( $pp['mode'] ) ) {
			return $pp['mode'] === 'test' ? 'test' : 'live';
		}
		if ( PlatformDetector::platformKey( 'live' ) !== '' ) {
			return 'live';
		}
		if ( PlatformDetector::platformKey( 'test' ) !== '' ) {
			return 'test';
		}
		return 'live';
	}

	/**
	 * Resolve a raw Stripe charge/PaymentIntent reference from an order's meta —
	 * gateway-agnostic. Transaction id first, then an ordered list of meta keys
	 * known across Stripe gateways, then a broad `^(ch|pi|py)_` scan over all
	 * order meta (behind a filter so a site can disable the broad scan).
	 */
	private function chargeRefFromOrder( \WC_Order $order ): string {
		$ref = (string) $order->get_transaction_id();
		if ( $ref !== '' && self::isStripeChargeRef( $ref ) ) {
			return $ref;
		}

		$meta_keys = apply_filters(
			'spp_order_charge_meta_keys',
			array(
				'_stripe_charge_id',
				'_transaction_id',
				'_stripe_intent_id',
				'_payment_intent_id',
				'_stripe_source_id',
			),
			$order
		);
		foreach ( $meta_keys as $key ) {
			$val = (string) $order->get_meta( $key, true );
			if ( $val !== '' && self::isStripeChargeRef( $val ) ) {
				return $val;
			}
		}

		if ( apply_filters( 'spp_scan_order_meta_for_charge', true, $order ) ) {
			foreach ( $order->get_meta_data() as $meta ) {
				$value = is_object( $meta ) && isset( $meta->value ) ? $meta->value : null;
				if ( is_string( $value ) && self::isStripeChargeRef( $value ) ) {
					return $value;
				}
			}
		}

		return '';
	}

	private function latestChargeFromIntentId( string $intentId ): string {
		$secretKey = $this->platformSecretKey();
		if ( $secretKey === '' ) {
			return '';
		}
		try {
			$pi = ( new StripeService( $secretKey ) )->retrievePaymentIntent( $intentId );
			return (string) ( $pi->latest_charge ?? '' );
		} catch ( \Exception $e ) {
			$this->log( 'latestChargeFromIntentId exception: ' . $e->getMessage() );
			return '';
		}
	}

	/** True for a Stripe charge (ch_), PaymentIntent (pi_) or legacy charge (py_) ref. */
	public static function isStripeChargeRef( string $ref ): bool {
		return (bool) preg_match( '/^(ch|pi|py)_/', $ref );
	}

	private function log( string $message ): void {
		self::safe_wcs_log( '[Split Pay GenericStripeGateway] ' . $message );
	}

	/**
	 * See WCStripeGateway::safe_wcs_log() for the full rationale (guards
	 * \WC_Stripe_Logger::log() against Payment-Plugins-only sites).
	 *
	 * @since 3.8.0
	 */
	private static function safe_wcs_log( string $message ): void {
		if ( class_exists( '\WC_Stripe_Logger' ) ) {
			if ( method_exists( '\WC_Stripe_Logger', 'log' ) ) {
				\WC_Stripe_Logger::log( $message );
				return;
			}
			if ( method_exists( '\WC_Stripe_Logger', 'debug' ) ) {
				\WC_Stripe_Logger::debug( $message );
				return;
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( $message ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
