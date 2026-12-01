<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Secret-free validation for Stripe platform keys entered in wp-admin.
 *
 * This is intentionally separate from runtime key selection: saving a key is an
 * explicit admin action, so it may perform read-only provider calls before any
 * option is changed. The returned array never contains the submitted key or a
 * provider error message.
 *
 * @since 3.8.2
 */
final class PlatformKeyValidator {

	/**
	 * Failure codes verify() can return (besides 'verified'), each with its own
	 * plain-words message in message(). 3.8.8 split the old single
	 * 'provider_verification_failed' code into the specific reasons; it is still
	 * returned when Stripe's answer fits none of them.
	 */
	public const FAILURE_CODES = array(
		'invalid_format',
		'wrong_mode',
		'connected_account_key',
		'linked_to_platform',
		'connect_not_enabled',
		'missing_permission',
		'key_rejected',
		'provider_unreachable',
		'provider_verification_failed',
	);

	/**
	 * Verify syntax, mode, platform identity and connected-account access.
	 *
	 * @param string $secret_key   Submitted Stripe secret or restricted key.
	 * @param string $expected_mode 'test' or 'live'.
	 * @return array{ok:bool,code:string,mode:string,account_id:string,name:string,email:string}
	 */
	public static function verify( string $secret_key, string $expected_mode ): array {
		$result = array(
			'ok'         => false,
			'code'       => 'invalid_format',
			'mode'       => '',
			'account_id' => '',
			'name'       => '',
			'email'      => '',
		);

		$secret_key = trim( $secret_key );
		if ( strlen( $secret_key ) < 20 ) {
			return $result;
		}

		if ( strpos( $secret_key, 'sk_test_' ) === 0 || strpos( $secret_key, 'rk_test_' ) === 0 ) {
			$result['mode'] = 'test';
		} elseif ( strpos( $secret_key, 'sk_live_' ) === 0 || strpos( $secret_key, 'rk_live_' ) === 0 ) {
			$result['mode'] = 'live';
		} else {
			return $result;
		}

		if ( ! in_array( $expected_mode, array( 'test', 'live' ), true ) || $result['mode'] !== $expected_mode ) {
			$result['code'] = 'wrong_mode';
			return $result;
		}

		try {
			$probe = PlatformDetector::probe( $secret_key );
		} catch ( \Throwable $e ) {
			$result['code'] = 'provider_verification_failed';
			return $result;
		}

		$controller_type = isset( $probe['controller_type'] ) ? $probe['controller_type'] : null;
		$account_id      = isset( $probe['account_id'] ) ? trim( (string) $probe['account_id'] ) : '';
		if ( $controller_type !== null && $controller_type !== 'account' ) {
			$result['code'] = 'connected_account_key';
			return $result;
		}
		if (
			empty( $probe['ok'] )
			|| empty( $probe['can_list_connected'] )
			|| $account_id === ''
		) {
			$result['code'] = self::codeForProbeFailure( isset( $probe['failure'] ) ? (string) $probe['failure'] : '' );
			return $result;
		}

		$result['ok']         = true;
		$result['code']       = 'verified';
		$result['account_id'] = $account_id;
		$result['name']       = isset( $probe['name'] ) ? (string) $probe['name'] : '';
		$result['email']      = isset( $probe['email'] ) ? (string) $probe['email'] : '';
		return $result;
	}

	/**
	 * The one message shown for a rejected key, on both the Integrations AJAX
	 * save and the Stripe settings form save.
	 *
	 * Each says what is wrong and how to fix it in plain words. None contains the
	 * key or Stripe's own error text.
	 *
	 * @since 3.8.8
	 * @param array  $verification A verify() result (only 'code' and 'mode' are read).
	 * @param string $field_mode   'test' or 'live': the field the key was pasted into.
	 */
	public static function message( array $verification, string $field_mode ): string {
		$code     = isset( $verification['code'] ) ? (string) $verification['code'] : '';
		$key_mode = isset( $verification['mode'] ) ? (string) $verification['mode'] : '';
		$kept     = __( 'The previous key was kept.', 'bsd-woo-stripe-connect-split-pay' );

		switch ( $code ) {
			case 'invalid_format':
				return __( 'That doesn\'t look like a Stripe secret key. It should start with sk_live_ or sk_test_ (a publishable key, pk_, won\'t work here).', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'wrong_mode':
				if ( 'live' === $key_mode && 'test' === $field_mode ) {
					return __( 'That is a Live key, but this is the Test key field, so it was not saved. Paste it into the Live field, or use your Test key (sk_test_) here.', 'bsd-woo-stripe-connect-split-pay' );
				}
				if ( 'test' === $key_mode && 'live' === $field_mode ) {
					return __( 'That is a Test key, but this is the Live key field, so it was not saved. Paste it into the Test field, or use your Live key (sk_live_) here.', 'bsd-woo-stripe-connect-split-pay' );
				}
				return __( 'That Stripe secret key belongs to the other mode and was not saved.', 'bsd-woo-stripe-connect-split-pay' );

			case 'connected_account_key':
				return __( 'This key belongs to a connected account (for example a vendor\'s), not to your own Stripe account. Use the secret key of the main Stripe account your store takes payments with.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'linked_to_platform':
				return __( 'This Stripe account is linked under another platform, so it can\'t manage vendor accounts. This happens with vendor accounts and with Stripe accounts created through WooCommerce. Use your own main account\'s secret key; if that account was created through WooCommerce, create a new standalone Stripe account and turn on Connect.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'connect_not_enabled':
				return __( 'This Stripe account can\'t manage vendor accounts yet. Turn on Connect for it in your Stripe Dashboard, then save the key again.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'missing_permission':
				return __( 'This key is missing a permission Split Pay needs. Use your standard secret key (it starts with sk_live_ or sk_test_) instead of a restricted key.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'key_rejected':
				return __( 'Stripe didn\'t accept this key. It may be mistyped, deleted or rolled. Copy the current secret key from your Stripe Dashboard (Developers > API keys).', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			case 'provider_unreachable':
				return __( 'Split Pay couldn\'t reach Stripe just now, so the key wasn\'t checked. Try again in a minute.', 'bsd-woo-stripe-connect-split-pay' ) . ' ' . $kept;

			default:
				return __( 'Stripe could not verify this as a platform key that can list connected accounts. The previous key was kept.', 'bsd-woo-stripe-connect-split-pay' );
		}
	}

	/**
	 * Map a PlatformDetector::probe() failure reason to a verify() code.
	 */
	private static function codeForProbeFailure( string $failure ): string {
		$known = array(
			'connected_account_key',
			'linked_to_platform',
			'connect_not_enabled',
			'missing_permission',
			'key_rejected',
			'provider_unreachable',
		);
		return in_array( $failure, $known, true ) ? $failure : 'provider_verification_failed';
	}
}
