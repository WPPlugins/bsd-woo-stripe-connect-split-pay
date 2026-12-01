<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_settings_api' ) ) {
	function bsd_scsp_settings_api() {
		// BEGIN Replace legacy options - Added in v2.6
		$legacy_bsd_wc_scsp_stripe_connected_account = get_option( 'bsd_wc_scsp_stripe_connected_account' );
		$legacy_bsd_wc_scsp_transfer_percentage      = get_option( 'bsd_wc_scsp_transfer_percentage' );
		$legacy_bsd_wc_scsp_exclude_shipping         = get_option( 'bsd_wc_scsp_exclude_shipping' );
		$legacy_bsd_wc_scsp_exclude_tax              = get_option( 'bsd_wc_scsp_exclude_tax' );

		if ( $legacy_bsd_wc_scsp_stripe_connected_account ) {
			update_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account', $legacy_bsd_wc_scsp_stripe_connected_account );
			delete_option( 'bsd_wc_scsp_stripe_connected_account' );
		}

		if ( $legacy_bsd_wc_scsp_transfer_percentage ) {
			update_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', $legacy_bsd_wc_scsp_transfer_percentage );
			delete_option( 'bsd_wc_scsp_transfer_percentage' );
		}

		if ( $legacy_bsd_wc_scsp_exclude_shipping ) {
			$value = $legacy_bsd_wc_scsp_exclude_shipping == 'yes' ? true : false;
			update_option( 'bsd_split_pay_stripe_connect_woo_exclude_shipping', $value );
			delete_option( 'bsd_wc_scsp_exclude_shipping' );
		}

		if ( $legacy_bsd_wc_scsp_exclude_tax ) {
			$value = $legacy_bsd_wc_scsp_exclude_tax == 'yes' ? true : false;
			update_option( 'bsd_split_pay_stripe_connect_woo_exclude_tax', $value );
			delete_option( 'bsd_wc_scsp_exclude_tax' );
		}
		// END Replace legacy options

		// BEGIN Delete legacy Exclude Shipping and Exclude Tax settings - Added in 3.2
		delete_option( 'bsd_split_pay_stripe_connect_woo_exclude_shipping' );
		delete_option( 'bsd_split_pay_stripe_connect_woo_exclude_tax' );

		register_setting(
			'bsd_scsp_options_main',
			'bsd_trnsfr_shpng_fees',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		register_setting(
			'bsd_scsp_options_main',
			'spp_vendor_fee_allocation_enabled',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'bsd_scsp_options_main',
			'spp_wcfm_identity_bound_generic_connect_enabled',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'bsd_scsp_options_main',
			'spp_fee_routing',
			array(
				'type'              => 'array',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_fee_routing',
				'default'           => array(),
			)
		);
		// sc-6999 (PRO) — field-value → connected-account routing: route a line's
		// PRIMARY recipient by the customer's selected product/checkout field value.
		// Same Main Settings group and rendered-sentinel save model as spp_fee_routing.
		register_setting(
			'bsd_scsp_options_main',
			'spp_field_routing',
			array(
				'type'              => 'array',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_field_routing',
				'default'           => array(),
			)
		);

		/*
		 * 3.7.5 — opt-in "wipe everything on uninstall" toggle.
		 *
		 * Default is 0 (safe — preserve customer data). When set to '1' AND
		 * the user uninstalls the plugin, uninstall.php drops the three
		 * SPP custom tables (transfer_log, strp_accnt, strp_connected_id)
		 * in addition to deleting the 23 wp_options it always cleans up.
		 *
		 * Sanitized to '0'|'1' so a misconfigured POST (e.g. raw "yes")
		 * doesn't end up tested against truthy / falsy inconsistently in
		 * uninstall.php.
		 */
		register_setting(
			'bsd_scsp_options_main',
			'spp_uninstall_remove_all_data',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'vendor_onboading',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		register_setting(
			'spp_vendor_options',
			'enable_title_description',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		register_setting(
			'spp_vendor_options',
			'onboarding_title',
			array(
				'type'              => 'string',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		register_setting(
			'spp_vendor_options',
			'onboarding_description',
			array(
				'type'              => 'string',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		/*
		 * 3.8.0 (sc-7200) — Vendor Automation settings. All opt-in and
		 * default OFF: a site that never enables them behaves exactly as
		 * 3.7.x. Saved via spp_vendor_options_process() (which whitelists
		 * values); registered here so the Settings API also accepts them
		 * and they're documented alongside the other vendor options.
		 */
		register_setting(
			'spp_vendor_options',
			'spp_auto_vendor_product',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_vendor_product_split_pct',
			array(
				'type'              => 'string',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_split_pct',
				'default'           => '85',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_auto_product_on_disconnect',
			array(
				'type'              => 'string',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_disconnect_behavior',
				'default'           => 'keep',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_vendor_qr_enabled',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_vendor_tx_email_vendor',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_vendor_tx_email_customer',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_custom_success_page',
			array(
				'type'              => 'boolean',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_bool_string',
				'default'           => '0',
			)
		);
		register_setting(
			'spp_vendor_options',
			'spp_success_message',
			array(
				'type'              => 'string',
				'show_in_rest'      => false,
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
			)
		);
		// 3.8.1: the Stripe account TYPE created for vendors who onboard through the
		// front-end shortcode / connect links / the admin "Onboard new account" button.
		// 'standard' (default, unchanged behaviour) or 'express'. Read as the default
		// passed into the spp_account_create_args filter at every accounts->create()
		// site (see spp_vendor_account_type() in the main plugin file), so an operator's
		// own filter still overrides it (e.g. Custom / Accounts-v2 controller args).
		register_setting(
			'spp_vendor_options',
			'spp_vendor_account_type',
			array(
				'type'              => 'string',
				'show_in_rest'      => false,
				'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_account_type',
				'default'           => 'standard',
			)
		);

	// 3.7.5: each key field gets a MODE-SPECIFIC sanitizer so a live key can't
	// be saved into a test field (or vice-versa) — the misconfiguration behind
	// the "No such destination: … test mode, live key" transfer failures.
	register_setting(
		'spp_stripe_configuration_options',
		'stripe_test_api_public_key',
		array(
			'type'              => 'string',
			'show_in_rest'      => true,
			'sanitize_callback' => __NAMESPACE__ . '\spp_sanitize_test_publishable_key',
		)
	);
	register_setting(
		'spp_stripe_configuration_options',
		'stripe_test_api_secret_key',
		array(
			'type'              => 'string',
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\spp_sanitize_test_secret_key',
		)
	);

	register_setting(
		'spp_stripe_configuration_options',
		'stripe_api_public_key',
		array(
			'type'              => 'string',
			'show_in_rest'      => true,
			'sanitize_callback' => __NAMESPACE__ . '\spp_sanitize_live_publishable_key',
		)
	);
	register_setting(
		'spp_stripe_configuration_options',
		'stripe_api_secret_key',
		array(
			'type'              => 'string',
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\spp_sanitize_live_secret_key',
		)
	);

	// 3.8.0 (sc-7133/sc-7214) — marketplace adapter settings. Primary validation
	// happens in the spp_save_marketplace_setting AJAX handler (against the adapter
	// schema); registered here for declaration + defense-in-depth sanitization.
	register_setting(
		'spp_marketplace_options',
		'spp_marketplace_settings',
		array(
			'type'              => 'object',
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_marketplace_settings',
			'default'           => array(),
		)
	);
	register_setting(
		'spp_marketplace_options',
		'spp_wcfm_plan_transfer_overrides',
		array(
			'type'              => 'object',
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\\spp_sanitize_plan_overrides',
			'default'           => array(),
		)
	);
	}
}


if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_publishable_key' ) ) {
	/**
	 * Sanitize a Stripe publishable key without replacing a saved key on rejection.
	 *
	 * @param mixed  $value       Submitted value.
	 * @param string $option_name Option whose previous value must survive rejection.
	 * @return string
	 */
	function spp_sanitize_publishable_key( $value, $option_name = '' ) {
		$value = sanitize_text_field( $value );
		// SEC-051 (defense-in-depth, 3.7.5): reject keys far too short to be a real
		// Stripe publishable key (pk_ keys are ~100+ chars). Empty stays allowed.
		if ( '' !== $value && strlen( $value ) < 20 ) {
			add_settings_error(
				'spp_stripe_configuration_options',
				'short_publishable_key',
				__( 'The Stripe publishable key you entered is too short to be valid and was not saved. Copy the full key from your Stripe Dashboard.', 'bsd-woo-stripe-connect-split-pay' ),
				'error'
			);
			return '' !== $option_name ? (string) get_option( $option_name, '' ) : '';
		}
		if (
			! empty( $value )
			&& strpos( $value, 'pk_test_' ) !== 0
			&& strpos( $value, 'pk_live_' ) !== 0
		) {
			add_settings_error(
				'spp_stripe_configuration_options',
				'invalid_publishable_key',
				__( 'Invalid Publishable Key format. Stripe publishable keys start with "pk_test_" or "pk_live_".', 'bsd-woo-stripe-connect-split-pay' ),
				'error'
			);
			return '' !== $option_name ? (string) get_option( $option_name, '' ) : '';
		}
		return $value;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_secret_key' ) ) {
	function spp_sanitize_secret_key( $value ) {
		$value = sanitize_text_field( $value );
		// SEC-051 (defense-in-depth, 3.7.5): reject keys far too short to be a real
		// Stripe secret (sk_/rk_ keys are ~100+ chars). Stops a truncated or
		// fat-fingered key being saved as "valid". Empty stays allowed (clears field).
		if ( '' !== $value && strlen( $value ) < 20 ) {
			add_settings_error(
				'spp_stripe_configuration_options',
				'short_secret_key',
				__( 'The Stripe secret key you entered is too short to be valid and was not saved. Copy the full key from your Stripe Dashboard.', 'bsd-woo-stripe-connect-split-pay' ),
				'error'
			);
			return '';
		}
		// Four-prefix policy: Stripe issues secret keys with one of four prefixes —
		// sk_test_, sk_live_, rk_test_, rk_live_. The validator accepts ANY key that
		// starts with 'sk_' or 'rk_' (so test + live restricted-API keys both pass).
		// The user-facing error message MUST list all four prefixes — pre-3.7.5
		// (sc-7194) it omitted rk_test_, causing customers who pasted a valid
		// restricted test key to get a misleading "invalid format" error and revert
		// to sk_test_, which contradicts our docs + Stripe's RAK best practice.
		if ( ! empty( $value ) && strpos( $value, 'sk_' ) !== 0 && strpos( $value, 'rk_' ) !== 0 ) {
			add_settings_error(
				'spp_stripe_configuration_options',
				'invalid_secret_key',
				__( 'Invalid Secret Key format. Stripe secret keys start with "sk_test_", "sk_live_", "rk_test_", or "rk_live_".', 'bsd-woo-stripe-connect-split-pay' ),
				'error'
			);
		}
		return $value;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_enforce_key_mode' ) ) {
	/**
	 * Mode-prefix guard for the per-field key sanitizers (3.7.5).
	 *
	 * A key that already passed the generic format check is verified against
	 * the field it was entered in: a TEST field must hold a test-prefixed key
	 * and a LIVE field a live-prefixed key. On mismatch we add a clear settings
	 * error and return the PREVIOUSLY-saved value (so a stray paste doesn't also
	 * wipe a good key); on match (or unknown prefix, already flagged by the base
	 * validator) we return the value unchanged.
	 *
	 * This is the entry-point defence against the misconfiguration behind
	 * Stripe's "No such destination: … a similar object exists in test mode, but
	 * a live mode key was used" — a live key sitting in a test slot (or v.v.).
	 *
	 * @param string $value       Key, already generically validated (may be '').
	 * @param string $expected    'test'|'live' — the field's mode.
	 * @param string $kind        'secret'|'publishable'.
	 * @param string $option_name Option this field maps to (to restore old value).
	 * @return string
	 */
	function spp_enforce_key_mode( $value, $expected, $kind, $option_name ) {
		if ( ! is_string( $value ) || $value === '' ) {
			return '';
		}

		$key_mode = '';
		if ( strpos( $value, 'sk_test_' ) === 0 || strpos( $value, 'rk_test_' ) === 0 || strpos( $value, 'pk_test_' ) === 0 ) {
			$key_mode = 'test';
		} elseif ( strpos( $value, 'sk_live_' ) === 0 || strpos( $value, 'rk_live_' ) === 0 || strpos( $value, 'pk_live_' ) === 0 ) {
			$key_mode = 'live';
		}

		// Unknown prefix (the base validator already flagged format) or the
		// mode matches the field → accept as-is.
		if ( $key_mode === '' || $key_mode === $expected ) {
			return $value;
		}

		$field_label = ( $expected === 'test' ) ? __( 'TEST', 'bsd-woo-stripe-connect-split-pay' ) : __( 'LIVE', 'bsd-woo-stripe-connect-split-pay' );
		$key_label   = ( $key_mode === 'test' ) ? __( 'TEST', 'bsd-woo-stripe-connect-split-pay' ) : __( 'LIVE', 'bsd-woo-stripe-connect-split-pay' );
		$kind_label  = ( $kind === 'secret' ) ? __( 'secret', 'bsd-woo-stripe-connect-split-pay' ) : __( 'publishable', 'bsd-woo-stripe-connect-split-pay' );

		add_settings_error(
			'spp_stripe_configuration_options',
			'wrong_mode_' . $expected . '_' . $kind,
			sprintf(
				/* translators: 1: the key's mode (TEST/LIVE), 2: secret|publishable, 3: the field's mode (TEST/LIVE) */
				__( 'You entered a %1$s %2$s key in the %3$s %2$s key field. It was not saved — put %1$s keys in the %1$s field, or paste your %3$s key here.', 'bsd-woo-stripe-connect-split-pay' ),
				$key_label,
				$kind_label,
				$field_label
			),
			'error'
		);

		// Keep whatever was previously saved rather than wiping a good key.
		return (string) get_option( $option_name, '' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_test_secret_key' ) ) {
	/**
	 * Sanitize callback for the TEST secret key field: base validation + reject a live key.
	 *
	 * @since 3.7.5
	 * @param string $value Submitted key.
	 * @return mixed Verified key, or the exact previously-saved value on rejection.
	 */
	function spp_sanitize_test_secret_key( $value ) {
		return spp_verify_secret_key_for_option( $value, 'test', 'stripe_test_api_secret_key' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_live_secret_key' ) ) {
	/**
	 * Sanitize callback for the LIVE secret key field: base validation + reject a test key.
	 *
	 * @since 3.7.5
	 * @param string $value Submitted key.
	 * @return mixed Verified key, or the exact previously-saved value on rejection.
	 */
	function spp_sanitize_live_secret_key( $value ) {
		return spp_verify_secret_key_for_option( $value, 'live', 'stripe_api_secret_key' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_key_save_guard_begin' ) ) {
	/**
	 * Defer key-change cache effects until the new value passes exact readback.
	 *
	 * @since 3.8.2
	 * @return void
	 */
	function spp_key_save_guard_begin() {
		$GLOBALS['spp_key_save_guard_depth'] = isset( $GLOBALS['spp_key_save_guard_depth'] )
			? (int) $GLOBALS['spp_key_save_guard_depth'] + 1
			: 1;
	}

	/**
	 * Release one deferred key-save guard.
	 *
	 * @since 3.8.2
	 * @return void
	 */
	function spp_key_save_guard_end() {
		$depth = isset( $GLOBALS['spp_key_save_guard_depth'] )
			? (int) $GLOBALS['spp_key_save_guard_depth'] - 1
			: 0;
		if ( $depth > 0 ) {
			$GLOBALS['spp_key_save_guard_depth'] = $depth;
		} else {
			unset( $GLOBALS['spp_key_save_guard_depth'] );
		}
	}

	/**
	 * Whether a verified key write is awaiting exact readback.
	 *
	 * @since 3.8.2
	 * @return bool
	 */
	function spp_key_save_guard_active() {
		return ! empty( $GLOBALS['spp_key_save_guard_depth'] );
	}

	/**
	 * Build the advisory-lock name for the current WordPress site.
	 *
	 * @since 3.8.2
	 * @return string Empty when the database seam is unavailable.
	 */
	function spp_platform_state_lock_name() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) {
			return '';
		}
		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		return 'spp_' . substr( hash( 'sha256', $database . '|' . (string) $wpdb->prefix ), 0, 48 );
	}

	/**
	 * Whether this request owns the advisory lock for the current site.
	 *
	 * @since 3.8.2
	 * @return bool
	 */
	function spp_platform_state_lock_owned() {
		$name = spp_platform_state_lock_name();
		return '' !== $name
			&& isset( $GLOBALS['spp_platform_state_lock'] )
			&& is_array( $GLOBALS['spp_platform_state_lock'] )
			&& ! empty( $GLOBALS['spp_platform_state_lock']['depth'] )
			&& isset( $GLOBALS['spp_platform_state_lock']['name'] )
			&& hash_equals( (string) $GLOBALS['spp_platform_state_lock']['name'], $name );
	}

	/**
	 * Whether this database connection can retain more than one named lock.
	 *
	 * MySQL added multiple user locks in 5.7.5; MariaDB added them in 10.0.2.
	 * Unknown server strings fail closed so a nested lock cannot silently release
	 * an order/refund mutex on a legacy server.
	 *
	 * @since 3.8.2
	 * @return bool
	 */
	function spp_database_supports_multiple_named_locks() {
		if ( isset( $GLOBALS['spp_multiple_named_locks_supported'] ) ) {
			return true === $GLOBALS['spp_multiple_named_locks_supported'];
		}

		global $wpdb;
		$server = '';
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- server capability probe only; no table data is read.
				$server = (string) $wpdb->get_var( 'SELECT VERSION()' );
			} catch ( \Throwable $exception ) {
				$server = '';
			}
		}

		$supported = false;
		if ( '' !== $server ) {
			if ( false !== stripos( $server, 'mariadb' ) ) {
				preg_match( '/(\d+\.\d+(?:\.\d+)?)(?=-MariaDB\b)/i', $server, $matches );
				$version   = isset( $matches[1] ) ? (string) $matches[1] : '';
				$supported = '' !== $version && version_compare( $version, '10.0.2', '>=' );
			} else {
				preg_match( '/^\s*(\d+\.\d+(?:\.\d+)?)/', $server, $matches );
				$version   = isset( $matches[1] ) ? (string) $matches[1] : '';
				$supported = '' !== $version && version_compare( $version, '5.7.5', '>=' );
			}
		}

		$GLOBALS['spp_multiple_named_locks_supported'] = $supported;
		return $supported;
	}

	/**
	 * Enter a request-local money mutex after its database lock succeeds.
	 *
	 * @since 3.8.2
	 * @param string $name Lock name.
	 * @param string $mode Optional Stripe mode.
	 * @return void
	 */
	function spp_money_lock_enter( $name, $mode = '' ) {
		if ( ! isset( $GLOBALS['spp_money_lock_stack'] ) || ! is_array( $GLOBALS['spp_money_lock_stack'] ) ) {
			$GLOBALS['spp_money_lock_stack'] = array();
		}
		$GLOBALS['spp_money_lock_stack'][] = array(
			'name' => (string) $name,
			'mode' => in_array( $mode, array( 'test', 'live' ), true ) ? $mode : '',
		);
	}

	/**
	 * Set the Stripe mode on the active money mutex.
	 *
	 * @since 3.8.2
	 * @param string $mode 'test' or 'live'.
	 * @return void
	 */
	function spp_money_lock_set_mode( $mode ) {
		if (
			! in_array( $mode, array( 'test', 'live' ), true )
			|| empty( $GLOBALS['spp_money_lock_stack'] )
			|| ! is_array( $GLOBALS['spp_money_lock_stack'] )
		) {
			return;
		}
		$index = count( $GLOBALS['spp_money_lock_stack'] ) - 1;
		$GLOBALS['spp_money_lock_stack'][ $index ]['mode'] = $mode;
	}

	/**
	 * Leave the most recent matching request-local money mutex.
	 *
	 * @since 3.8.2
	 * @param string $name Lock name.
	 * @return void
	 */
	function spp_money_lock_leave( $name ) {
		if ( empty( $GLOBALS['spp_money_lock_stack'] ) || ! is_array( $GLOBALS['spp_money_lock_stack'] ) ) {
			return;
		}
		for ( $index = count( $GLOBALS['spp_money_lock_stack'] ) - 1; $index >= 0; --$index ) {
			if ( (string) $GLOBALS['spp_money_lock_stack'][ $index ]['name'] === (string) $name ) {
				array_splice( $GLOBALS['spp_money_lock_stack'], $index, 1 );
				break;
			}
		}
		if ( empty( $GLOBALS['spp_money_lock_stack'] ) ) {
			unset( $GLOBALS['spp_money_lock_stack'] );
		}
	}

	/**
	 * Stripe mode of the active money mutex, when known.
	 *
	 * @since 3.8.2
	 * @return string 'test', 'live', or empty.
	 */
	function spp_money_lock_mode() {
		if ( empty( $GLOBALS['spp_money_lock_stack'] ) || ! is_array( $GLOBALS['spp_money_lock_stack'] ) ) {
			return '';
		}
		$current = end( $GLOBALS['spp_money_lock_stack'] );
		return is_array( $current ) && isset( $current['mode'] )
			? (string) $current['mode']
			: '';
	}

	/**
	 * Whether acquiring another named lock would release an active money mutex.
	 *
	 * @since 3.8.2
	 * @return bool
	 */
	function spp_money_lock_blocks_nested_named_lock() {
		return ! empty( $GLOBALS['spp_money_lock_stack'] )
			&& ! spp_database_supports_multiple_named_locks();
	}

	/**
	 * Whether another named lock would release the owned platform-state lock.
	 *
	 * @since 3.8.2
	 * @return bool
	 */
	function spp_platform_lock_blocks_another_named_lock() {
		return spp_platform_state_lock_owned()
			&& ! spp_database_supports_multiple_named_locks();
	}

	/**
	 * Whether another named lock would release the owned product-settings lock.
	 *
	 * @since 3.8.4
	 * @return bool
	 */
	function spp_product_settings_lock_blocks_another_named_lock() {
		return function_exists( __NAMESPACE__ . '\\spp_product_settings_lock_owned' )
			&& spp_product_settings_lock_owned()
			&& ! spp_database_supports_multiple_named_locks();
	}

	/**
	 * Reload an option after lock acquisition without a pre-wait cache value.
	 *
	 * @since 3.8.2
	 * @param string $option_name Option to reload.
	 * @return array{0:mixed,1:bool} Raw value and existence flag.
	 */
	function spp_fresh_option_snapshot( $option_name ) {
		wp_cache_delete( $option_name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$missing = new \stdClass();
		$value   = get_option( $option_name, $missing );
		return array( $value, $missing !== $value );
	}

	/**
	 * Write an option so that its row EXISTS holding exactly $value, then verify it.
	 *
	 * WordPress's update_option() returns without touching the database when the
	 * row is absent and a register_setting() default already equals $value:
	 * get_option() answers with the registered default, so core sees "unchanged"
	 * and never creates the row. Any caller that then verifies existence fails.
	 *
	 * 3.8.4 regression (3percent.studio): spp_wcfm_identity_bound_generic_connect_enabled
	 * is registered with default '0' and never existed on upgraded sites, so every
	 * Global Transfer Settings save threw on its exact readback and rolled back.
	 *
	 * @since 3.8.4
	 * @param string          $option_name Option to persist.
	 * @param mixed           $value       Exact value that must be stored.
	 * @param bool|string|null $autoload   Autoload preference passed through to WordPress; null keeps the default.
	 * @return bool True only when a fresh read returns the row with exactly $value.
	 */
	function spp_persist_option_exact( $option_name, $value, $autoload = null ) {
		$add_autoload = false === $autoload ? 'no' : ( true === $autoload ? 'yes' : $autoload );
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$current = spp_fresh_option_snapshot( $option_name );
			if ( ! empty( $current[1] ) && $current[0] === $value ) {
				return true;
			}
			if ( empty( $current[1] ) ) {
				// Absent row: add_option() never consults registered defaults for equality.
				add_option( $option_name, $value, '', $add_autoload );
			} elseif ( null === $autoload ) {
				update_option( $option_name, $value );
			} else {
				update_option( $option_name, $value, $autoload );
			}
			$fresh = spp_fresh_option_snapshot( $option_name );
			if ( ! empty( $fresh[1] ) && $fresh[0] === $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read an option's exact stored bytes without option filters or object caches.
	 *
	 * This is used only to constrain an atomic rollback after a failed secret-key
	 * readback. Returning false leaves callers on the submitted-value comparison.
	 *
	 * @since 3.8.2
	 * @param string $option_name Option to read.
	 * @return array{0:mixed,1:bool}|false Stored bytes and existence, or false on a DB error.
	 */
	function spp_raw_option_storage_snapshot( $option_name ) {
		global $wpdb;
		if (
			! is_object( $wpdb )
			|| ! isset( $wpdb->options )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'get_var' )
		) {
			return false;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- exact option bytes are required for compare-and-restore; the option name is prepared.
			$stored = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s LIMIT 1',
					$option_name
				)
			);
		} catch ( \Throwable $exception ) {
			return false;
		}
		return array( $stored, null !== $stored );
	}

	/**
	 * Select the exact current bytes that a failed key write may safely replace.
	 *
	 * The raw value read immediately after this request's write is the compare side
	 * of the rollback. A later writer can never be overwritten because the restore
	 * uses a binary compare-and-swap against these exact bytes.
	 *
	 * @since 3.8.2
	 * @param string $option_name Option that was written.
	 * @param string $submitted   Submitted verified key.
	 * @return array{0:mixed,1:bool} Expected value and whether it is already serialized storage.
	 */
	function spp_key_rollback_expected( $option_name, $submitted ) {
		$storage = spp_raw_option_storage_snapshot( $option_name );
		if ( false === $storage || ! $storage[1] || ! is_string( $storage[0] ) ) {
			return array( $submitted, false );
		}

		return array( $storage[0], true );
	}

	/**
	 * Evict and reload every supported platform-key option source.
	 *
	 * Callers use this immediately after winning the shared lock so a value
	 * cached before the wait cannot be mistaken for the current key.
	 *
	 * @since 3.8.2
	 * @return void
	 */
	function spp_refresh_platform_key_option_cache() {
		$option_names = array(
			'spp_wc_stripe_test_secret_key',
			'spp_wc_stripe_live_secret_key',
			'spp_pp_stripe_test_secret_key',
			'spp_pp_stripe_live_secret_key',
			'spp_fc_stripe_test_secret_key',
			'spp_fc_stripe_live_secret_key',
			'stripe_test_api_secret_key',
			'stripe_api_secret_key',
			'woocommerce_stripe_settings',
			'woocommerce_stripe_api_settings',
		);
		foreach ( $option_names as $option_name ) {
			wp_cache_delete( $option_name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$missing = new \stdClass();
		foreach ( $option_names as $option_name ) {
			get_option( $option_name, $missing );
		}
	}

	/**
	 * Evict and reload site-scoped connected-account identity options.
	 *
	 * These arrays are changed with read/modify/write operations under the shared
	 * platform-state lock. A request may have cached either option before waiting
	 * for that lock, so the winning request must discard that snapshot before it
	 * merges or removes financial identity state.
	 *
	 * @since 3.8.4
	 * @return void
	 */
	function spp_refresh_identity_option_cache() {
		$option_names = array(
			'spp_connect_user_mode_accounts',
			'spp_connect_link_minted',
			'spp_connect_identity_generation',
			'spp_strict_recipient_catalog_modes',
		);
		foreach ( $option_names as $option_name ) {
			wp_cache_delete( $option_name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$missing = new \stdClass();
		foreach ( $option_names as $option_name ) {
			get_option( $option_name, $missing );
		}
	}

	/**
	 * Shared per-site mutation guard for Split Pay product-recipient settings.
	 *
	 * Bulk Editor replace, Bulk Editor append, and the normal WooCommerce product
	 * editor all mutate the same parallel post-meta arrays. This lock plus the
	 * stable/writing generation token prevents an older form from erasing a newer
	 * recipient and prevents a reader from accepting a half-written snapshot.
	 *
	 * @since 3.8.4
	 */
	function spp_product_settings_lock_name() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		$prefix   = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$blog_id  = function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '0';
		return 'spp_product_settings_' . md5( $database . '|' . $prefix . '|' . $blog_id );
	}

	/** Refresh the one option after waiting for another request's lock. */
	function spp_product_settings_generation_cache_refresh() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'spp_bulk_product_settings_generation', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/** Site-local durable undo journal used by every protected routing mutation. */
	function spp_product_settings_journal_option_name() {
		return 'spp_product_settings_mutation_journal_v1';
	}

	/** Discard every cache layer that can hide the durable mutation journal. */
	function spp_product_settings_journal_cache_refresh() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( spp_product_settings_journal_option_name(), 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/** Bound journal values to deterministic option-safe PHP data. */
	function spp_product_settings_journal_value_is_safe( $value, $depth = 0 ) {
		if ( $depth > 12 ) {
			return false;
		}
		if ( null === $value || is_scalar( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) || count( $value ) > 2000 ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( ! is_int( $key ) && ! is_string( $key ) ) {
				return false;
			}
			if ( ! spp_product_settings_journal_value_is_safe( $child, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/** Exact checksum for one versioned token-bound journal. */
	function spp_product_settings_journal_checksum( array $journal ) {
		unset( $journal['checksum'] );
		return hash( 'sha256', serialize( $journal ) );
	}

	/** Exact-key helper for durable journal structures. */
	function spp_product_settings_journal_has_exact_keys( array $value, array $expected ) {
		$actual = array_keys( $value );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected;
	}

	/** Validate one exact post-meta state without trusting its stored payload. */
	function spp_product_settings_journal_post_meta_state_is_valid( $state ) {
		if ( ! is_array( $state ) || empty( $state ) || count( $state ) > 100 ) {
			return false;
		}
		foreach ( $state as $meta_key => $value ) {
			if ( ! is_string( $meta_key ) || '' === $meta_key || strlen( $meta_key ) > 191
				|| ! is_array( $value )
				|| ! spp_product_settings_journal_has_exact_keys( $value, array( 'exists', 'value' ) )
				|| ! is_bool( $value['exists'] )
				|| ! spp_product_settings_journal_value_is_safe( $value['value'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Validate one post-meta journal entry without trusting its stored payload. */
	function spp_product_settings_journal_post_meta_entry_is_valid( array $entry ) {
		if ( ! spp_product_settings_journal_has_exact_keys( $entry, array( 'kind', 'identity', 'post_id', 'before', 'after' ) )
			|| 'post_meta' !== $entry['kind']
			|| ! is_string( $entry['identity'] )
			|| preg_match( '/^post:[1-9][0-9]*:[a-f0-9]{64}$/D', $entry['identity'] ) !== 1
			|| ! is_int( $entry['post_id'] ) || $entry['post_id'] < 1
			|| ! spp_product_settings_journal_post_meta_state_is_valid( $entry['before'] )
			|| ( null !== $entry['after'] && ! spp_product_settings_journal_post_meta_state_is_valid( $entry['after'] ) ) ) {
			return false;
		}
		$keys = array_keys( $entry['before'] );
		if ( null !== $entry['after'] && array_keys( $entry['after'] ) !== $keys ) {
			return false;
		}
		sort( $keys, SORT_STRING );
		$identity = 'post:' . $entry['post_id'] . ':' . hash( 'sha256', serialize( $keys ) );
		return hash_equals( $identity, $entry['identity'] );
	}

	/** Every option mutated by the main global-routing settings form. */
	function spp_product_settings_global_option_names() {
		$options = array(
			'coupon_adjust_transfers',
			'sending_meta',
			'spp_delayed_transfers_enabled',
			'spp_enable_vendor_debt_ledger',
			'spp_sequential_global_splits',
			'spp_vendor_fee_allocation_cutover_v1',
			'spp_vendor_fee_allocation_enabled',
			'spp_wcfm_identity_bound_generic_connect_enabled',
			'tax_transfer_type',
			'transfer_email',
			'transfer_taxes',
		);
		sort( $options, SORT_STRING );
		return $options;
	}

	/** Exact connected-account routing table owned by the global settings form. */
	function spp_product_settings_global_table_name() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! defined( 'SPP_CONNECTED_ID_TABLE' ) ) {
			return '';
		}
		$table = (string) $wpdb->prefix . (string) SPP_CONNECTED_ID_TABLE;
		return preg_match( '/^[A-Za-z0-9_]+$/D', $table ) === 1 ? $table : '';
	}

	/** Validate one complete global table/options snapshot. */
	function spp_product_settings_journal_global_state_is_valid( $state ) {
		if ( ! is_array( $state )
			|| ! spp_product_settings_journal_has_exact_keys( $state, array( 'rows', 'options', 'auto_increment' ) )
			|| ! is_array( $state['rows'] ) || count( $state['rows'] ) > 5000
			|| ! is_array( $state['options'] )
			|| array_keys( $state['options'] ) !== spp_product_settings_global_option_names()
			|| ! is_int( $state['auto_increment'] ) || $state['auto_increment'] < 1 ) {
			return false;
		}
		foreach ( $state['rows'] as $row ) {
			if ( ! is_array( $row ) || empty( $row ) || count( $row ) > 100 ) {
				return false;
			}
			foreach ( $row as $column => $value ) {
				if ( ! is_string( $column ) || preg_match( '/^[A-Za-z0-9_]+$/D', $column ) !== 1
					|| ( ! is_scalar( $value ) && null !== $value ) ) {
					return false;
				}
			}
		}
		foreach ( $state['options'] as $option ) {
			if ( ! is_array( $option )
				|| ! spp_product_settings_journal_has_exact_keys( $option, array( 'exists', 'value' ) )
				|| ! is_bool( $option['exists'] )
				|| ! spp_product_settings_journal_value_is_safe( $option['value'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Validate one complete global-routing journal entry. */
	function spp_product_settings_journal_global_entry_is_valid( array $entry ) {
		$table = spp_product_settings_global_table_name();
		if ( '' === $table
			|| ! spp_product_settings_journal_has_exact_keys( $entry, array( 'kind', 'identity', 'table', 'before', 'after' ) )
			|| 'global_settings' !== $entry['kind']
			|| ! is_string( $entry['table'] ) || ! hash_equals( $table, $entry['table'] )
			|| ! is_string( $entry['identity'] )
			|| ! spp_product_settings_journal_global_state_is_valid( $entry['before'] )
			|| ( null !== $entry['after'] && ! spp_product_settings_journal_global_state_is_valid( $entry['after'] ) ) ) {
			return false;
		}
		$identity = 'global:' . hash( 'sha256', $table . '|' . serialize( spp_product_settings_global_option_names() ) );
		return hash_equals( $identity, $entry['identity'] );
	}

	/** Exact FluentCart integration table touched by Bulk Editor replace. */
	function spp_product_settings_fluentcart_table_name() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) {
			return '';
		}
		$table = (string) $wpdb->prefix . 'fct_product_meta';
		return preg_match( '/^[A-Za-z0-9_]+$/D', $table ) === 1 ? $table : '';
	}

	/** Validate one exact FluentCart row-set state. */
	function spp_product_settings_journal_fluentcart_state_is_valid( $state ) {
		if ( ! is_array( $state )
			|| ! spp_product_settings_journal_has_exact_keys( $state, array( 'rows', 'auto_increment' ) )
			|| ! is_array( $state['rows'] ) || count( $state['rows'] ) > 10
			|| ! is_int( $state['auto_increment'] ) || $state['auto_increment'] < 1 ) {
			return false;
		}
		foreach ( $state['rows'] as $row ) {
			if ( ! is_array( $row ) || empty( $row ) || count( $row ) > 100 ) {
				return false;
			}
			foreach ( $row as $column => $value ) {
				if ( ! is_string( $column ) || preg_match( '/^[A-Za-z0-9_]+$/D', $column ) !== 1
					|| ( ! is_scalar( $value ) && null !== $value ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/** Validate one FluentCart product-integration journal entry. */
	function spp_product_settings_journal_fluentcart_entry_is_valid( array $entry ) {
		$table = spp_product_settings_fluentcart_table_name();
		if ( '' === $table
			|| ! spp_product_settings_journal_has_exact_keys( $entry, array( 'kind', 'identity', 'table', 'product_id', 'before', 'after' ) )
			|| 'fluentcart_settings' !== $entry['kind']
			|| ! is_string( $entry['table'] ) || ! hash_equals( $table, $entry['table'] )
			|| ! is_int( $entry['product_id'] ) || $entry['product_id'] < 1
			|| ! is_string( $entry['identity'] )
			|| ! spp_product_settings_journal_fluentcart_state_is_valid( $entry['before'] )
			|| ( null !== $entry['after'] && ! spp_product_settings_journal_fluentcart_state_is_valid( $entry['after'] ) ) ) {
			return false;
		}
		$identity = 'fluentcart:' . $entry['product_id'] . ':' . hash( 'sha256', $table . '|split_pay_connect' );
		return hash_equals( $identity, $entry['identity'] );
	}

	/** Validate the complete durable journal and every exact preimage entry. */
	function spp_product_settings_journal_is_valid( $journal ) {
		if ( ! is_array( $journal )
			|| ! spp_product_settings_journal_has_exact_keys(
				$journal,
				array( 'v', 'site', 'prior', 'writing', 'final', 'entries', 'checksum' )
			)
			|| 1 !== $journal['v']
			|| ! is_string( $journal['site'] )
			|| ! hash_equals( spp_product_settings_lock_name(), $journal['site'] )
			|| ! spp_product_settings_generation_is_stable( $journal['prior'] )
			|| ! is_string( $journal['writing'] )
			|| preg_match( '/^writing:[a-f0-9]{64}$/D', $journal['writing'] ) !== 1
			|| ! is_string( $journal['final'] )
			|| ( '' !== $journal['final'] && ! spp_product_settings_generation_is_stable( $journal['final'] ) )
			|| ! is_array( $journal['entries'] ) || count( $journal['entries'] ) > 1000
			|| ! is_string( $journal['checksum'] )
			|| preg_match( '/^[a-f0-9]{64}$/D', $journal['checksum'] ) !== 1
			|| ! hash_equals( spp_product_settings_journal_checksum( $journal ), $journal['checksum'] ) ) {
			return false;
		}
		$identities = array();
		foreach ( array_values( $journal['entries'] ) as $entry ) {
			if ( ! is_array( $entry )
				|| ( ! spp_product_settings_journal_post_meta_entry_is_valid( $entry )
					&& ! spp_product_settings_journal_global_entry_is_valid( $entry )
					&& ! spp_product_settings_journal_fluentcart_entry_is_valid( $entry ) )
				|| isset( $identities[ $entry['identity'] ] ) ) {
				return false;
			}
			$identities[ $entry['identity'] ] = true;
		}
		return true;
	}

	/**
	 * Fresh-read the journal.
	 *
	 * @return array|false|null Array when valid, false when absent, null when malformed.
	 */
	function spp_product_settings_journal_read() {
		$missing = new \stdClass();
		try {
			spp_product_settings_journal_cache_refresh();
			$journal = get_option( spp_product_settings_journal_option_name(), $missing );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( $journal === $missing ) {
			return false;
		}
		return spp_product_settings_journal_is_valid( $journal ) ? $journal : null;
	}

	/** Prove the durable journal is excluded from WordPress's alloptions payload. */
	function spp_product_settings_journal_autoload_is_disabled() {
		global $wpdb;
		// Lightweight offline fixtures do not model wp_options storage metadata.
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return true;
		}
		if ( ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- exact autoload policy readback for the potentially large recovery journal.
			$autoload = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT autoload FROM ' . $wpdb->options . ' WHERE option_name = %s LIMIT 1',
					spp_product_settings_journal_option_name()
				)
			);
		} catch ( \Throwable $error ) {
			return false;
		}
		return is_string( $autoload ) && in_array( strtolower( $autoload ), array( 'no', 'off', 'auto-off' ), true );
	}

	/** Persist and exact-readback one complete journal. */
	function spp_product_settings_journal_persist( array $journal ) {
		$journal['checksum'] = spp_product_settings_journal_checksum( $journal );
		if ( ! spp_product_settings_journal_is_valid( $journal ) ) {
			return false;
		}
		try {
			$existing = spp_product_settings_journal_read();
			if ( false === $existing ) {
				if ( ! add_option( spp_product_settings_journal_option_name(), $journal, '', 'no' ) ) {
					return false;
				}
			} elseif ( ! is_array( $existing ) ) {
				return false;
			} else {
				// Explicit false preserves non-autoload policy on modern WordPress and
				// converts a legacy accidental autoload value when the journal changes.
				update_option( spp_product_settings_journal_option_name(), $journal, false );
			}
			$stored = spp_product_settings_journal_read();
		} catch ( \Throwable $error ) {
			return false;
		}
		return is_array( $stored ) && $stored === $journal
			&& spp_product_settings_journal_autoload_is_disabled();
	}

	/** Delete and prove absence of a completed or pre-reserve journal. */
	function spp_product_settings_journal_clear() {
		try {
			delete_option( spp_product_settings_journal_option_name() );
			return false === spp_product_settings_journal_read();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Generate one opaque phase token without mutating local state. */
	function spp_product_settings_generation_token( $phase, $basis ) {
		$phase = (string) $phase;
		$basis = (string) $basis;
		if ( ! in_array( $phase, array( 'stable', 'writing' ), true ) || '' === $basis ) {
			return '';
		}
		$entropy = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( '', true );
		return $phase . ':' . hash( 'sha256', $basis . '|' . $entropy . '|' . microtime( true ) );
	}

	/** Replace one exact generation token and prove its uncached readback. */
	function spp_product_settings_generation_write_exact( $current, $next ) {
		$current = (string) $current;
		$next    = (string) $next;
		if ( ! spp_product_settings_lock_owned() || '' === $current || '' === $next ) {
			return false;
		}
		$fresh = spp_product_settings_generation_read_raw();
		if ( '' === $fresh || ! hash_equals( $current, $fresh ) ) {
			return false;
		}
		try {
			update_option( 'spp_bulk_product_settings_generation', $next, false );
			spp_product_settings_generation_cache_refresh();
		} catch ( \Throwable $error ) {
			return false;
		}
		$stored = spp_product_settings_generation_read_raw();
		return '' !== $stored && hash_equals( $next, $stored );
	}

	/** Append one exact post-meta preimage before that object's first mutation. */
	function spp_product_settings_journal_post_meta_preimage( $post_id, array $state ) {
		$post_id = (int) $post_id;
		if ( ! spp_product_settings_lock_owned() || $post_id < 1 || empty( $state ) ) {
			return false;
		}
		ksort( $state, SORT_STRING );
		$keys = array_keys( $state );
		$entry = array(
			'kind'     => 'post_meta',
			'identity' => 'post:' . $post_id . ':' . hash( 'sha256', serialize( $keys ) ),
			'post_id'  => $post_id,
			'before'   => $state,
			'after'    => null,
		);
		if ( ! spp_product_settings_journal_post_meta_entry_is_valid( $entry ) ) {
			return false;
		}
		$current = spp_product_settings_generation_read();
		$journal = spp_product_settings_journal_read();
		if ( ! is_array( $journal ) || ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		foreach ( $journal['entries'] as $existing ) {
			if ( hash_equals( $entry['identity'], (string) $existing['identity'] ) ) {
				// The first preimage is authoritative for the whole reserved mutation.
				return true;
			}
		}
		$journal['entries'][] = $entry;
		return spp_product_settings_journal_persist( $journal );
	}

	/** Read and compare one exact post-meta state after cache eviction. */
	function spp_product_settings_journal_post_meta_state_matches( $post_id, array $state ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || ! spp_product_settings_journal_post_meta_state_is_valid( $state ) ) {
			return false;
		}
		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
			foreach ( $state as $meta_key => $expected ) {
				$exists = function_exists( 'metadata_exists' )
					? metadata_exists( 'post', $post_id, $meta_key )
					: get_post_meta( $post_id, $meta_key, true ) !== '';
				$value = get_post_meta( $post_id, $meta_key, true );
				if ( (bool) $exists !== $expected['exists']
					|| ( $expected['exists'] && $value !== $expected['value'] )
					|| ( ! $expected['exists'] && ! in_array( $value, array( '', null ), true ) ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Persist and verify the exact postimage after one local mutation completes. */
	function spp_product_settings_journal_post_meta_postimage( $post_id, array $state ) {
		$post_id = (int) $post_id;
		if ( ! spp_product_settings_lock_owned() || $post_id < 1 || empty( $state ) ) {
			return false;
		}
		ksort( $state, SORT_STRING );
		$identity = 'post:' . $post_id . ':' . hash( 'sha256', serialize( array_keys( $state ) ) );
		$journal  = spp_product_settings_journal_read();
		$current  = spp_product_settings_generation_read_raw();
		if ( ! is_array( $journal ) || ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		$found = false;
		foreach ( $journal['entries'] as &$entry ) {
			if ( 'post_meta' === ( $entry['kind'] ?? '' ) && hash_equals( $identity, (string) ( $entry['identity'] ?? '' ) ) ) {
				$entry['after'] = $state;
				$found          = true;
				break;
			}
		}
		unset( $entry );
		return $found
			&& spp_product_settings_journal_persist( $journal )
			&& spp_product_settings_journal_post_meta_state_matches( $post_id, $state );
	}

	/** Fresh-read the complete global-routing table, options, and next row id. */
	function spp_product_settings_journal_global_state_read() {
		global $wpdb;
		$table = spp_product_settings_global_table_name();
		if ( '' === $table || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' )
			|| ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin-owned identifier; exact durable preimage requires an uncached full read.
			$rows = $wpdb->get_results( "SELECT * FROM {$table}", defined( 'ARRAY_A' ) ? constant( 'ARRAY_A' ) : 'ARRAY_A' );
			if ( ! is_array( $rows ) ) {
				return false;
			}
			$normalized_rows = array();
			foreach ( $rows as $row ) {
				if ( is_object( $row ) ) {
					$row = get_object_vars( $row );
				}
				if ( ! is_array( $row ) ) {
					return false;
				}
				ksort( $row, SORT_STRING );
				$normalized_rows[] = $row;
			}
			usort(
				$normalized_rows,
				static function ( $left, $right ) {
					return strcmp( serialize( $left ), serialize( $right ) );
				}
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- exact next-id preimage for rollback.
			$auto_increment = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);
			if ( ! is_scalar( $auto_increment ) || preg_match( '/^[1-9][0-9]*$/D', (string) $auto_increment ) !== 1 ) {
				return false;
			}
			$options = array();
			foreach ( spp_product_settings_global_option_names() as $option_name ) {
				$snapshot = spp_fresh_option_snapshot( $option_name );
				$options[ $option_name ] = array(
					'exists' => (bool) $snapshot[1],
					'value'  => $snapshot[1] ? $snapshot[0] : null,
				);
			}
			$state = array(
				'rows'           => $normalized_rows,
				'options'        => $options,
				'auto_increment' => (int) $auto_increment,
			);
			return spp_product_settings_journal_global_state_is_valid( $state ) ? $state : false;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Persist the complete global-routing preimage before its first side effect. */
	function spp_product_settings_journal_global_preimage() {
		if ( ! spp_product_settings_lock_owned() ) {
			return false;
		}
		$table   = spp_product_settings_global_table_name();
		$before  = spp_product_settings_journal_global_state_read();
		$current = spp_product_settings_generation_read_raw();
		$journal = spp_product_settings_journal_read();
		if ( '' === $table || ! is_array( $before ) || ! is_array( $journal )
			|| ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		$entry = array(
			'kind'     => 'global_settings',
			'identity' => 'global:' . hash( 'sha256', $table . '|' . serialize( spp_product_settings_global_option_names() ) ),
			'table'    => $table,
			'before'   => $before,
			'after'    => null,
		);
		if ( ! spp_product_settings_journal_global_entry_is_valid( $entry ) ) {
			return false;
		}
		foreach ( $journal['entries'] as $existing ) {
			if ( hash_equals( $entry['identity'], (string) $existing['identity'] ) ) {
				return true;
			}
		}
		$journal['entries'][] = $entry;
		return spp_product_settings_journal_persist( $journal );
	}

	/** Persist and verify the complete global-routing postimage. */
	function spp_product_settings_journal_global_postimage() {
		if ( ! spp_product_settings_lock_owned() ) {
			return false;
		}
		$after   = spp_product_settings_journal_global_state_read();
		$journal = spp_product_settings_journal_read();
		$current = spp_product_settings_generation_read_raw();
		if ( ! is_array( $after ) || ! is_array( $journal )
			|| ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		$found = false;
		foreach ( $journal['entries'] as &$entry ) {
			if ( 'global_settings' === ( $entry['kind'] ?? '' ) ) {
				$entry['after'] = $after;
				$found          = true;
				break;
			}
		}
		unset( $entry );
		if ( ! $found || ! spp_product_settings_journal_persist( $journal ) ) {
			return false;
		}
		$fresh = spp_product_settings_journal_global_state_read();
		return is_array( $fresh ) && $fresh === $after;
	}

	/** Fresh-read one FluentCart product's canonical Split Pay integration rows. */
	function spp_product_settings_journal_fluentcart_state_read( $product_id ) {
		global $wpdb;
		$product_id = (int) $product_id;
		$table      = spp_product_settings_fluentcart_table_name();
		if ( $product_id < 1 || '' === $table || ! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'get_var' )
			|| ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin table and prepared product id.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE object_id = %d AND meta_key = 'split_pay_connect'",
					$product_id
				),
				defined( 'ARRAY_A' ) ? constant( 'ARRAY_A' ) : 'ARRAY_A'
			);
			if ( ! is_array( $rows ) ) {
				return false;
			}
			$normalized_rows = array();
			foreach ( $rows as $row ) {
				if ( is_object( $row ) ) {
					$row = get_object_vars( $row );
				}
				if ( ! is_array( $row ) ) {
					return false;
				}
				ksort( $row, SORT_STRING );
				$normalized_rows[] = $row;
			}
			usort(
				$normalized_rows,
				static function ( $left, $right ) {
					return strcmp( serialize( $left ), serialize( $right ) );
				}
			);
			$auto_increment = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);
			if ( ! is_scalar( $auto_increment ) || preg_match( '/^[1-9][0-9]*$/D', (string) $auto_increment ) !== 1 ) {
				return false;
			}
			$state = array( 'rows' => $normalized_rows, 'auto_increment' => (int) $auto_increment );
			return spp_product_settings_journal_fluentcart_state_is_valid( $state ) ? $state : false;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Persist a FluentCart row-set preimage before its first local write. */
	function spp_product_settings_journal_fluentcart_preimage( $product_id ) {
		$product_id = (int) $product_id;
		$table      = spp_product_settings_fluentcart_table_name();
		$before     = spp_product_settings_journal_fluentcart_state_read( $product_id );
		$journal    = spp_product_settings_journal_read();
		$current    = spp_product_settings_generation_read_raw();
		if ( ! spp_product_settings_lock_owned() || $product_id < 1 || '' === $table
			|| ! is_array( $before ) || ! is_array( $journal )
			|| ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		$entry = array(
			'kind'       => 'fluentcart_settings',
			'identity'   => 'fluentcart:' . $product_id . ':' . hash( 'sha256', $table . '|split_pay_connect' ),
			'table'      => $table,
			'product_id' => $product_id,
			'before'     => $before,
			'after'      => null,
		);
		if ( ! spp_product_settings_journal_fluentcart_entry_is_valid( $entry ) ) {
			return false;
		}
		foreach ( $journal['entries'] as $existing ) {
			if ( hash_equals( $entry['identity'], (string) $existing['identity'] ) ) {
				return true;
			}
		}
		$journal['entries'][] = $entry;
		return spp_product_settings_journal_persist( $journal );
	}

	/** Persist and verify one FluentCart row-set postimage. */
	function spp_product_settings_journal_fluentcart_postimage( $product_id ) {
		$product_id = (int) $product_id;
		$after      = spp_product_settings_journal_fluentcart_state_read( $product_id );
		$journal    = spp_product_settings_journal_read();
		$current    = spp_product_settings_generation_read_raw();
		if ( ! spp_product_settings_lock_owned() || $product_id < 1 || ! is_array( $after )
			|| ! is_array( $journal ) || ! hash_equals( $journal['writing'], $current ) || '' !== $journal['final'] ) {
			return false;
		}
		$found = false;
		foreach ( $journal['entries'] as &$entry ) {
			if ( 'fluentcart_settings' === ( $entry['kind'] ?? '' ) && (int) $entry['product_id'] === $product_id ) {
				$entry['after'] = $after;
				$found          = true;
				break;
			}
		}
		unset( $entry );
		if ( ! $found || ! spp_product_settings_journal_persist( $journal ) ) {
			return false;
		}
		$fresh = spp_product_settings_journal_fluentcart_state_read( $product_id );
		return is_array( $fresh ) && $fresh === $after;
	}

	/** Restore one post-meta entry and exact-readback every key. */
	function spp_product_settings_journal_restore_post_meta( array $entry ) {
		if ( ! spp_product_settings_journal_post_meta_entry_is_valid( $entry ) ) {
			return false;
		}
		$post_id = (int) $entry['post_id'];
		try {
			foreach ( $entry['before'] as $meta_key => $state ) {
				if ( $state['exists'] ) {
					$value = function_exists( 'wp_slash' ) ? wp_slash( $state['value'] ) : $state['value'];
					update_post_meta( $post_id, $meta_key, $value );
				} else {
					delete_post_meta( $post_id, $meta_key );
				}
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
			return spp_product_settings_journal_post_meta_state_matches( $post_id, $entry['before'] );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Restore the complete global-routing table/options preimage and prove it. */
	function spp_product_settings_journal_restore_global( array $entry ) {
		global $wpdb;
		if ( ! spp_product_settings_journal_global_entry_is_valid( $entry )
			|| ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' )
			|| ! method_exists( $wpdb, 'insert' ) ) {
			return false;
		}
		$table  = $entry['table'];
		$before = $entry['before'];
		try {
			// Options were mutated after rows, so restore them first.
			foreach ( array_reverse( spp_product_settings_global_option_names() ) as $option_name ) {
				$state = $before['options'][ $option_name ];
				if ( $state['exists'] ) {
					// 3.8.4: update_option() alone cannot recreate a row whose value equals
					// its registered default; the exact-state check below would then fail.
					spp_persist_option_exact( $option_name, $state['value'], false );
				} else {
					delete_option( $option_name );
				}
				$fresh = spp_fresh_option_snapshot( $option_name );
				if ( (bool) $fresh[1] !== $state['exists']
					|| ( $state['exists'] && $fresh[0] !== $state['value'] ) ) {
					return false;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin-owned table; exact full rollback.
			if ( false === $wpdb->query( "DELETE FROM {$table}" ) ) {
				return false;
			}
			foreach ( $before['rows'] as $row ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- exact durable preimage restoration.
				if ( false === $wpdb->insert( $table, $row ) ) {
					return false;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifier and bounded integer.
			if ( false === $wpdb->query( "ALTER TABLE {$table} AUTO_INCREMENT = " . (int) $before['auto_increment'] ) ) {
				return false;
			}
			$fresh = spp_product_settings_journal_global_state_read();
			return is_array( $fresh ) && $fresh === $before;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Restore one FluentCart product's exact integration row-set preimage. */
	function spp_product_settings_journal_restore_fluentcart( array $entry ) {
		global $wpdb;
		if ( ! spp_product_settings_journal_fluentcart_entry_is_valid( $entry )
			|| ! is_object( $wpdb ) || ! method_exists( $wpdb, 'delete' )
			|| ! method_exists( $wpdb, 'insert' ) || ! method_exists( $wpdb, 'query' ) ) {
			return false;
		}
		try {
			if ( false === $wpdb->delete(
				$entry['table'],
				array( 'object_id' => $entry['product_id'], 'meta_key' => 'split_pay_connect' ),
				array( '%d', '%s' )
			) ) {
				return false;
			}
			foreach ( $entry['before']['rows'] as $row ) {
				if ( false === $wpdb->insert( $entry['table'], $row ) ) {
					return false;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifier and bounded integer.
			if ( false === $wpdb->query(
				"ALTER TABLE {$entry['table']} AUTO_INCREMENT = " . (int) $entry['before']['auto_increment']
			) ) {
				return false;
			}
			$fresh = spp_product_settings_journal_fluentcart_state_read( $entry['product_id'] );
			return is_array( $fresh ) && $fresh === $entry['before'];
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Restore every durable preimage in reverse mutation order. */
	function spp_product_settings_journal_restore_entries( array $journal ) {
		if ( ! spp_product_settings_journal_is_valid( $journal ) || '' !== $journal['final'] ) {
			return false;
		}
		foreach ( array_reverse( $journal['entries'] ) as $entry ) {
			if ( 'post_meta' === $entry['kind'] ) {
				$restored = spp_product_settings_journal_restore_post_meta( $entry );
			} elseif ( 'global_settings' === $entry['kind'] ) {
				$restored = spp_product_settings_journal_restore_global( $entry );
			} else {
				$restored = 'fluentcart_settings' === $entry['kind']
					&& spp_product_settings_journal_restore_fluentcart( $entry );
			}
			if ( ! $restored ) {
				return false;
			}
		}
		return true;
	}

	/** Verify every durable postimage before or after publishing a stable token. */
	function spp_product_settings_journal_verify_postimages( array $journal ) {
		if ( ! spp_product_settings_journal_is_valid( $journal ) ) {
			return false;
		}
		foreach ( $journal['entries'] as $entry ) {
			$verified = is_array( $entry['after'] ) && (
				( 'post_meta' === $entry['kind']
					&& spp_product_settings_journal_post_meta_state_matches( $entry['post_id'], $entry['after'] ) )
				|| ( 'global_settings' === $entry['kind']
					&& spp_product_settings_journal_global_state_read() === $entry['after'] )
				|| ( 'fluentcart_settings' === $entry['kind']
					&& spp_product_settings_journal_fluentcart_state_read( $entry['product_id'] ) === $entry['after'] )
			);
			if ( ! $verified ) {
				return false;
			}
		}
		return true;
	}

	/** Record that every entry was restored to its exact durable preimage. */
	function spp_product_settings_journal_mark_restored( array $journal ) {
		if ( ! spp_product_settings_journal_is_valid( $journal ) || '' !== $journal['final'] ) {
			return false;
		}
		foreach ( $journal['entries'] as &$entry ) {
			if ( ! in_array( $entry['kind'], array( 'post_meta', 'global_settings', 'fluentcart_settings' ), true ) ) {
				unset( $entry );
				return false;
			}
			$entry['after'] = $entry['before'];
		}
		unset( $entry );
		if ( ! spp_product_settings_journal_persist( $journal ) ) {
			return false;
		}
		$stored = spp_product_settings_journal_read();
		return is_array( $stored ) && spp_product_settings_journal_verify_postimages( $stored );
	}

	/** Publish a verified success or exact restoration, then clear its journal. */
	function spp_product_settings_journal_publish_stable( array $journal ) {
		if ( ! spp_product_settings_journal_is_valid( $journal ) ) {
			return '';
		}
		$current = spp_product_settings_generation_read_raw();
		if ( ! hash_equals( $journal['writing'], $current ) ) {
			return '';
		}
		if ( '' === $journal['final'] ) {
			if ( ! spp_product_settings_journal_verify_postimages( $journal ) ) {
				return '';
			}
			$journal['final'] = spp_product_settings_generation_token( 'stable', $journal['writing'] );
			if ( '' === $journal['final'] || ! spp_product_settings_journal_persist( $journal ) ) {
				return '';
			}
		} elseif ( ! spp_product_settings_journal_verify_postimages( $journal ) ) {
			return '';
		}
		if ( ! spp_product_settings_generation_write_exact( $journal['writing'], $journal['final'] ) ) {
			return '';
		}
		// If deletion fails, the exact final token lets the next lock owner clear it
		// without restoring a successfully committed mutation.
		spp_product_settings_journal_clear();
		return $journal['final'];
	}

	/** Restore one failed reserved mutation and publish only the exact preimage. */
	function spp_product_settings_generation_abort( $writing ) {
		$writing = (string) $writing;
		$current = spp_product_settings_generation_read_raw();
		$journal = spp_product_settings_journal_read();
		if ( ! spp_product_settings_lock_owned() || ! is_array( $journal )
			|| '' === $writing || ! hash_equals( $writing, $current )
			|| ! hash_equals( $writing, $journal['writing'] ) || '' !== $journal['final']
			|| ! spp_product_settings_journal_restore_entries( $journal )
			|| ! spp_product_settings_journal_mark_restored( $journal ) ) {
			return '';
		}
		$restored = spp_product_settings_journal_read();
		return is_array( $restored ) ? spp_product_settings_journal_publish_stable( $restored ) : '';
	}

	/** Recover a prior fatal request before any new reservation under this lock. */
	function spp_product_settings_generation_recover_under_lock() {
		if ( ! spp_product_settings_lock_owned() ) {
			return false;
		}
		$current = spp_product_settings_generation_read_raw();
		$journal = spp_product_settings_journal_read();
		if ( false === $journal ) {
			return spp_product_settings_generation_is_stable( $current );
		}
		if ( ! is_array( $journal ) ) {
			return false;
		}
		if ( spp_product_settings_generation_is_stable( $current ) ) {
			if ( '' !== $journal['final'] && hash_equals( $journal['final'], $current )
				&& spp_product_settings_journal_verify_postimages( $journal ) ) {
				return spp_product_settings_journal_clear();
			}
			if ( hash_equals( $journal['prior'], $current ) && empty( $journal['entries'] ) && '' === $journal['final'] ) {
				return spp_product_settings_journal_clear();
			}
			return false;
		}
		if ( ! is_string( $current ) || ! hash_equals( $journal['writing'], $current ) ) {
			return false;
		}
		if ( '' !== $journal['final'] ) {
			if ( ! spp_product_settings_journal_verify_postimages( $journal ) ) {
				return false;
			}
			if ( ! spp_product_settings_generation_write_exact( $current, $journal['final'] ) ) {
				return false;
			}
			return spp_product_settings_journal_clear();
		}
		if ( ! spp_product_settings_journal_restore_entries( $journal )
			|| ! spp_product_settings_journal_mark_restored( $journal ) ) {
			return false;
		}
		$restored = spp_product_settings_journal_read();
		return is_array( $restored ) && '' !== spp_product_settings_journal_publish_stable( $restored );
	}

	/** Acquire the request-reentrant product-settings advisory lock. */
	function spp_product_settings_lock_acquire( $timeout = 5 ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}
		$name = spp_product_settings_lock_name();
		if ( '' === $name ) {
			return false;
		}
		if ( isset( $GLOBALS['spp_product_settings_lock'] ) && is_array( $GLOBALS['spp_product_settings_lock'] ) ) {
			$owned_name = (string) ( $GLOBALS['spp_product_settings_lock']['name'] ?? '' );
			$depth      = (int) ( $GLOBALS['spp_product_settings_lock']['depth'] ?? 0 );
			if ( $depth <= 0 || ! hash_equals( $owned_name, $name ) ) {
				return false;
			}
			$current = spp_product_settings_generation_read_raw();
			$journal = spp_product_settings_journal_read();
			$stable  = spp_product_settings_generation_is_stable( $current ) && false === $journal;
			$writing = is_array( $journal ) && 0 === strpos( $current, 'writing:' )
				&& '' === $journal['final'] && hash_equals( $current, $journal['writing'] );
			if ( ! $stable && ! $writing ) {
				return false;
			}
			++$GLOBALS['spp_product_settings_lock']['depth'];
			return true;
		}
		if ( function_exists( __NAMESPACE__ . '\\spp_money_lock_blocks_nested_named_lock' ) && spp_money_lock_blocks_nested_named_lock() ) {
			return false;
		}
		if ( function_exists( __NAMESPACE__ . '\\spp_platform_lock_blocks_another_named_lock' ) && spp_platform_lock_blocks_another_named_lock() ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded advisory lock; no table data is read.
			$result = $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, min( 10, (int) $timeout ) ) )
			);
		} catch ( \Throwable $error ) {
			return false;
		}
		if ( 1 !== (int) $result ) {
			return false;
		}
		$GLOBALS['spp_product_settings_lock'] = array( 'name' => $name, 'depth' => 1 );
		try {
			spp_product_settings_generation_cache_refresh();
			if ( true !== spp_product_settings_generation_recover_under_lock() ) {
				spp_product_settings_lock_release_all();
				return false;
			}
		} catch ( \Throwable $error ) {
			spp_product_settings_lock_release_all();
			return false;
		}
		if ( empty( $GLOBALS['spp_product_settings_lock_shutdown_registered'] ) ) {
			register_shutdown_function( __NAMESPACE__ . '\\spp_product_settings_lock_release_all' );
			$GLOBALS['spp_product_settings_lock_shutdown_registered'] = true;
		}
		return true;
	}

	/** Release one reentrant claim on the product-settings lock. */
	function spp_product_settings_lock_release() {
		if ( ! isset( $GLOBALS['spp_product_settings_lock'] ) || ! is_array( $GLOBALS['spp_product_settings_lock'] ) ) {
			return;
		}
		$depth = (int) ( $GLOBALS['spp_product_settings_lock']['depth'] ?? 0 ) - 1;
		if ( $depth > 0 ) {
			$GLOBALS['spp_product_settings_lock']['depth'] = $depth;
			return;
		}
		spp_product_settings_lock_release_all();
	}

	/** Release every request-local claim on the product-settings lock. */
	function spp_product_settings_lock_release_all() {
		global $wpdb;
		if ( ! isset( $GLOBALS['spp_product_settings_lock'] ) || ! is_array( $GLOBALS['spp_product_settings_lock'] ) ) {
			return;
		}
		$name = (string) ( $GLOBALS['spp_product_settings_lock']['name'] ?? '' );
		unset( $GLOBALS['spp_product_settings_lock'] );
		if ( '' === $name || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- releases this request's advisory lock only.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		} catch ( \Throwable $error ) {
			// MySQL also releases advisory locks when the request connection closes.
		}
	}

	/** Normalize pre-3.8.4 scalar tokens into the new stable phase. */
	function spp_product_settings_generation_normalize( $value ) {
		if ( null === $value ) {
			return 'stable:0';
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( 0 === strpos( $value, 'stable:' ) ) {
			return strlen( $value ) > 7 ? $value : '';
		}
		if ( 0 === strpos( $value, 'writing:' ) ) {
			return strlen( $value ) > 8 ? $value : '';
		}
		return 'stable:' . $value;
	}

	/** Read the generation option without interpreting a durable journal. */
	function spp_product_settings_generation_read_raw() {
		try {
			$value = get_option( 'spp_bulk_product_settings_generation', null );
		} catch ( \Throwable $error ) {
			return '';
		}
		return spp_product_settings_generation_normalize( $value );
	}

	/**
	 * Read the checkout-safe optimistic-concurrency token.
	 *
	 * A stable option cannot make an unresolved journal appear complete. The only
	 * safe leftover is an exact finalized journal whose postimages still match;
	 * every other present or malformed journal is exposed as an incomplete phase.
	 */
	function spp_product_settings_generation_read() {
		$current = spp_product_settings_generation_read_raw();
		if ( ! spp_product_settings_generation_is_stable( $current ) ) {
			return $current;
		}
		$journal = spp_product_settings_journal_read();
		if ( false === $journal ) {
			return $current;
		}
		if ( is_array( $journal ) && '' !== $journal['final']
			&& hash_equals( $current, $journal['final'] )
			&& spp_product_settings_journal_verify_postimages( $journal ) ) {
			return $current;
		}
		return 'writing:blocked-journal';
	}

	/** Whether a token represents a complete, writable snapshot. */
	function spp_product_settings_generation_is_stable( $generation ) {
		return is_string( $generation ) && 0 === strpos( $generation, 'stable:' ) && strlen( $generation ) > 7;
	}

	/** Advance and read back the token while this request owns the lock. */
	function spp_product_settings_generation_advance( $current, $phase ) {
		if ( ! spp_product_settings_lock_owned() ) {
			return '';
		}
		$current = (string) $current;
		$phase   = (string) $phase;
		if ( '' === $current || ! in_array( $phase, array( 'stable', 'writing' ), true ) ) {
			return '';
		}
		$next = spp_product_settings_generation_token( $phase, $current );
		return '' !== $next && spp_product_settings_generation_write_exact( $current, $next ) ? $next : '';
	}

	/** Reserve a stable snapshot before the first metadata write. */
	function spp_product_settings_generation_reserve( $expected = '' ) {
		$current  = spp_product_settings_generation_read_raw();
		$expected = '' === (string) $expected ? $current : (string) $expected;
		if ( ! spp_product_settings_lock_owned()
			|| ! spp_product_settings_generation_is_stable( $current )
			|| ! spp_product_settings_generation_is_stable( $expected )
			|| ! hash_equals( $current, $expected )
			|| false !== spp_product_settings_journal_read() ) {
			return '';
		}
		$writing = spp_product_settings_generation_token( 'writing', $current );
		$journal = array(
			'v'        => 1,
			'site'     => spp_product_settings_lock_name(),
			'prior'    => $current,
			'writing'  => $writing,
			'final'    => '',
			'entries'  => array(),
			'checksum' => '',
		);
		if ( '' === $writing || ! spp_product_settings_journal_persist( $journal ) ) {
			return '';
		}
		if ( ! spp_product_settings_generation_write_exact( $current, $writing ) ) {
			if ( hash_equals( $current, spp_product_settings_generation_read_raw() ) ) {
				spp_product_settings_journal_clear();
			}
			return '';
		}
		return $writing;
	}

	/** Publish a complete stable snapshot after every protected write succeeds. */
	function spp_product_settings_generation_finalize( $writing ) {
		$writing = (string) $writing;
		$current = spp_product_settings_generation_read_raw();
		$journal = spp_product_settings_journal_read();
		if ( ! spp_product_settings_lock_owned() || ! is_array( $journal )
			|| 0 !== strpos( $writing, 'writing:' ) || '' === $current
			|| ! hash_equals( $writing, $current )
			|| ! hash_equals( $writing, $journal['writing'] ) ) {
			return '';
		}
		return spp_product_settings_journal_publish_stable( $journal );
	}

	/** Whether this request owns the current site's product-settings lock. */
	function spp_product_settings_lock_owned() {
		if ( ! isset( $GLOBALS['spp_product_settings_lock'] ) || ! is_array( $GLOBALS['spp_product_settings_lock'] ) ) {
			return false;
		}
		$name  = spp_product_settings_lock_name();
		$owned = (string) ( $GLOBALS['spp_product_settings_lock']['name'] ?? '' );
		return '' !== $name
			&& (int) ( $GLOBALS['spp_product_settings_lock']['depth'] ?? 0 ) > 0
			&& hash_equals( $owned, $name );
	}

	/**
	 * Reserve one exact routing mutation while the caller owns the shared lock.
	 * A marketplace callback running inside a normal product save joins that
	 * request's existing writing phase; an independent callback starts its own.
	 *
	 * @return array<string,mixed>|false
	 */
	function spp_product_settings_mutation_reserve_under_lock() {
		if ( ! spp_product_settings_lock_owned() ) {
			return false;
		}

		if ( isset( $GLOBALS['spp_product_settings_direct_mutation'] ) && is_array( $GLOBALS['spp_product_settings_direct_mutation'] ) ) {
			$state   = $GLOBALS['spp_product_settings_direct_mutation'];
			$writing = (string) ( $state['writing'] ?? '' );
			$current = spp_product_settings_generation_read();
			if ( empty( $state['authorized'] ) || ! empty( $state['failed'] ) || ! empty( $state['finalized'] )
				|| 0 !== strpos( $writing, 'writing:' ) || '' === $current || ! hash_equals( $writing, $current ) ) {
				if ( ! empty( $state['authorized'] ) && empty( $state['finalized'] ) ) {
					$GLOBALS['spp_product_settings_direct_mutation']['failed'] = true;
				}
				return false;
			}
			$GLOBALS['spp_product_settings_direct_mutation']['open_callbacks'] = (int) ( $state['open_callbacks'] ?? 0 ) + 1;
			return array( 'direct' => true, 'writing' => $writing );
		}

		$current = spp_product_settings_generation_read();
		if ( ! spp_product_settings_generation_is_stable( $current ) ) {
			return false;
		}
		$writing = spp_product_settings_generation_reserve( $current );
		return '' === $writing ? false : array( 'direct' => false, 'writing' => $writing );
	}

	/** Complete one reserved routing mutation; exact failures restore before release. */
	function spp_product_settings_mutation_complete( $claim, $success ) {
		if ( ! is_array( $claim ) || ! spp_product_settings_lock_owned() ) {
			return false;
		}
		$writing = (string) ( $claim['writing'] ?? '' );
		if ( ! empty( $claim['direct'] ) ) {
			$state = isset( $GLOBALS['spp_product_settings_direct_mutation'] ) && is_array( $GLOBALS['spp_product_settings_direct_mutation'] )
				? $GLOBALS['spp_product_settings_direct_mutation']
				: array();
			$valid = ! empty( $state['authorized'] ) && empty( $state['finalized'] )
				&& isset( $state['writing'] ) && hash_equals( (string) $state['writing'], $writing );
			spp_product_settings_direct_complete( $valid && (bool) $success );
			return $valid && (bool) $success;
		}
		if ( ! $success ) {
			spp_product_settings_generation_abort( $writing );
			return false;
		}
		return '' !== spp_product_settings_generation_finalize( $writing );
	}

	/** The eight parallel WooCommerce recipient arrays read by checkout. */
	function spp_product_settings_runtime_meta_keys() {
		return array(
			'accounts'               => '_bsd_spscwt_product_connected_account',
			'transfer_types'         => '_bsd_spscwt_product_type',
			'transfer_percentages'   => '_stripe_connect_split_pay_transfer_percentage',
			'transfer_amounts'       => '_bsd_spscwt_product_amount',
			'shipping_types'         => '_bsd_spscwt_shipping_type',
			'shipping_percentages'   => '_bsd_prod_shipping_percentage',
			'shipping_amount_modern' => '_bsd_spscwt_shipping_amount',
			'shipping_amount_legacy' => '_bsd_prod_shipping_amount',
		);
	}

	/** Convert a complete logical runtime tuple into an exact post-meta state. */
	function spp_product_settings_runtime_journal_state( array $state ) {
		$journal_state = array();
		foreach ( spp_product_settings_runtime_meta_keys() as $logical => $meta_key ) {
			if ( ! isset( $state['exists'] ) || ! is_array( $state['exists'] )
				|| ! isset( $state['values'] ) || ! is_array( $state['values'] )
				|| ! array_key_exists( $logical, $state['exists'] )
				|| ! array_key_exists( $logical, $state['values'] ) ) {
				return false;
			}
			$journal_state[ $meta_key ] = array(
				'exists' => (bool) $state['exists'][ $logical ],
				'value'  => $state['values'][ $logical ],
			);
		}
		ksort( $journal_state, SORT_STRING );
		return spp_product_settings_journal_post_meta_state_is_valid( $journal_state ) ? $journal_state : false;
	}

	/** Whether an exact durable journal is mandatory for the current write. */
	function spp_product_settings_journal_required_for_write() {
		return 0 === strpos( spp_product_settings_generation_read_raw(), 'writing:' );
	}

	/** Freshly read the exact runtime-meta state, including legacy scalar values. */
	function spp_product_settings_runtime_raw_state( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $product_id, 'post_meta' );
		}
		$state = array( 'values' => array(), 'exists' => array() );
		try {
			foreach ( spp_product_settings_runtime_meta_keys() as $logical => $meta_key ) {
				$exists = function_exists( 'metadata_exists' )
					? metadata_exists( 'post', $product_id, $meta_key )
					: get_post_meta( $product_id, $meta_key, true ) !== '';
				$value = get_post_meta( $product_id, $meta_key, true );
				if ( ! $exists && ( '' === $value || null === $value ) ) {
					$value = array();
				}
				$state['values'][ $logical ] = $value;
				$state['exists'][ $logical ] = (bool) $exists;
			}
		} catch ( \Throwable $error ) {
			return false;
		}
		return $state;
	}

	/** Freshly read all runtime arrays, preserving sparse keys and existence. */
	function spp_product_settings_runtime_state( $product_id ) {
		$state = spp_product_settings_runtime_raw_state( $product_id );
		if ( ! is_array( $state ) ) {
			return false;
		}
		foreach ( $state['values'] as $value ) {
			if ( ! is_array( $value ) ) {
				return false;
			}
			foreach ( $value as $slot => $stored_value ) {
				if ( ! is_int( $slot ) || $slot < 0 || $slot >= PHP_INT_MAX
					|| ( ! is_scalar( $stored_value ) && null !== $stored_value ) ) {
					return false;
				}
			}
		}
		foreach ( $state['values']['accounts'] as $account ) {
			if ( ! is_scalar( $account ) ) {
				return false;
			}
		}
		return $state;
	}

	/**
	 * Persist one complete runtime-array state and prove its exact fresh readback.
	 *
	 * A failed desired readback triggers an exact restoration of the original
	 * eight-array state while the lock is still held. `restored` lets the caller
	 * publish the unchanged state as stable while still reporting that its desired
	 * mutation failed.
	 *
	 * @return string written|restored|failed
	 */
	function spp_product_settings_runtime_state_write( $product_id, array $before, array $after ) {
		$product_id = (int) $product_id;
		$keys       = spp_product_settings_runtime_meta_keys();
		$journaled  = false;
		if ( spp_product_settings_journal_required_for_write() ) {
			$journal_state = spp_product_settings_runtime_journal_state( $before );
			if ( ! spp_product_settings_lock_owned() || ! is_array( $journal_state )
				|| ! spp_product_settings_journal_post_meta_preimage( $product_id, $journal_state ) ) {
				return 'failed';
			}
			$journaled = true;
		}
		$write_failed = false;
		try {
			foreach ( $keys as $logical => $meta_key ) {
				$before_exists = ! empty( $before['exists'][ $logical ] );
				$after_exists  = ! empty( $after['exists'][ $logical ] );
				$before_value  = $before['values'][ $logical ] ?? array();
				$after_value   = $after['values'][ $logical ] ?? array();
				if ( $before_exists === $after_exists && $before_value === $after_value ) {
					continue;
				}
				if ( $after_exists ) {
					update_post_meta( $product_id, $meta_key, function_exists( 'wp_slash' ) ? wp_slash( $after_value ) : $after_value );
				} else {
					delete_post_meta( $product_id, $meta_key );
				}
			}
		} catch ( \Throwable $error ) {
			$write_failed = true;
		}

		$stored = $write_failed ? false : spp_product_settings_runtime_raw_state( $product_id );
		if ( is_array( $stored ) && $stored === $after ) {
			$after_journal = $journaled ? spp_product_settings_runtime_journal_state( $after ) : false;
			if ( ! $journaled || ( is_array( $after_journal )
				&& spp_product_settings_journal_post_meta_postimage( $product_id, $after_journal ) ) ) {
				return 'written';
			}
		}

		try {
			foreach ( $keys as $logical => $meta_key ) {
				$before_exists = ! empty( $before['exists'][ $logical ] );
				$before_value  = $before['values'][ $logical ] ?? array();
				if ( $before_exists ) {
					update_post_meta( $product_id, $meta_key, function_exists( 'wp_slash' ) ? wp_slash( $before_value ) : $before_value );
				} else {
					delete_post_meta( $product_id, $meta_key );
				}
			}
		} catch ( \Throwable $error ) {
			return 'failed';
		}
		$restored = spp_product_settings_runtime_raw_state( $product_id );
		if ( ! is_array( $restored ) || $restored !== $before ) {
			return 'failed';
		}
		$before_journal = $journaled ? spp_product_settings_runtime_journal_state( $before ) : false;
		return ! $journaled || ( is_array( $before_journal )
			&& spp_product_settings_journal_post_meta_postimage( $product_id, $before_journal ) )
			? 'restored'
			: 'failed';
	}

	/**
	 * Apply a partial logical update to the eight WooCommerce runtime arrays.
	 *
	 * The complete pre-write tuple is captured first and the shared writer proves
	 * the exact fresh post-write tuple. A silent/throwing partial write is restored
	 * before this function reports failure.
	 *
	 * @param int                            $product_id Product or variation id.
	 * @param array<string,array{exists:bool,value:array}> $changes Logical fields to replace.
	 * @return string written|restored|failed
	 */
	function spp_product_settings_runtime_state_apply( $product_id, array $changes ) {
		$before = spp_product_settings_runtime_raw_state( $product_id );
		if ( ! is_array( $before ) ) {
			return 'failed';
		}
		$after = $before;
		foreach ( $changes as $logical => $change ) {
			if ( ! array_key_exists( $logical, $after['values'] )
				|| ! is_array( $change )
				|| ! array_key_exists( 'exists', $change )
				|| ! array_key_exists( 'value', $change )
				|| ! is_array( $change['value'] ) ) {
				return 'failed';
			}
			$after['exists'][ $logical ] = (bool) $change['exists'];
			$after['values'][ $logical ] = $after['exists'][ $logical ] ? $change['value'] : array();
		}
		return spp_product_settings_runtime_state_write( $product_id, $before, $after );
	}

	/**
	 * Recover one explicit recipient while preserving every unrelated runtime byte.
	 *
	 * Legacy migrations can start from scalar metadata, so the exact raw tuple is
	 * retained for rollback and every scalar field is normalized into its slot-zero
	 * array before the recovered recipient is applied. Emptiness is re-checked
	 * under the shared lock so recovery never races a normal product edit.
	 *
	 * @return array{status:string,before:array|false} written|restored|conflict|failed
	 */
	function spp_product_settings_recover_recipient( $product_id, $account_id, $transfer_type, $value, $require_empty = true ) {
		$product_id   = (int) $product_id;
		$account_id   = is_scalar( $account_id ) ? trim( (string) $account_id ) : '';
		$transfer_type = is_scalar( $transfer_type ) ? trim( (string) $transfer_type ) : '';
		$result       = array( 'status' => 'failed', 'before' => false );
		if ( $product_id <= 0 || '' === $account_id
			|| ! in_array( $transfer_type, array( 'percentage', 'amount' ), true )
			|| ! is_scalar( $value ) || ! spp_product_settings_lock_acquire() ) {
			return $result;
		}

		try {
			$before = spp_product_settings_runtime_raw_state( $product_id );
			if ( ! is_array( $before ) ) {
				return $result;
			}
			$result['before'] = $before;
			if ( $require_empty ) {
				$accounts = $before['values']['accounts'] ?? array();
				$accounts = is_array( $accounts ) ? $accounts : array( $accounts );
				foreach ( $accounts as $stored_account ) {
					if ( ! is_scalar( $stored_account ) || '' !== trim( (string) $stored_account ) ) {
						$result['status'] = 'conflict';
						return $result;
					}
				}
			}

			$after = $before;
			foreach ( $after['values'] as $logical => $stored_value ) {
				if ( is_array( $stored_value ) ) {
					continue;
				}
				if ( ! is_scalar( $stored_value ) && null !== $stored_value ) {
					return $result;
				}
				$after['values'][ $logical ] = null === $stored_value || '' === (string) $stored_value
					? array()
					: array( 0 => $stored_value );
			}
			$after['exists']['accounts']       = true;
			$after['values']['accounts']       = array( 0 => $account_id );
			$after['exists']['transfer_types'] = true;
			$after['values']['transfer_types'] = array( 0 => $transfer_type );
			$value_key                         = 'percentage' === $transfer_type ? 'transfer_percentages' : 'transfer_amounts';
			$after['exists'][ $value_key ]     = true;
			$after['values'][ $value_key ]     = array( 0 => $value );

			$claim = spp_product_settings_mutation_reserve_under_lock();
			if ( ! is_array( $claim ) ) {
				return $result;
			}
			$write_status = spp_product_settings_runtime_state_write( $product_id, $before, $after );
			$complete     = spp_product_settings_mutation_complete(
				$claim,
				in_array( $write_status, array( 'written', 'restored' ), true )
			);
			if ( $complete ) {
				$result['status'] = $write_status;
			}
			return $result;
		} finally {
			spp_product_settings_lock_release();
		}
	}

	/**
	 * Atomically write and verify an exact set of non-runtime post-meta values.
	 *
	 * Used by the variable-product copy-down card's dedicated sticky fields. The
	 * runtime arrays themselves always use spp_product_settings_runtime_state_write().
	 *
	 * @param int                                      $post_id Post id.
	 * @param array<string,array{exists:bool,value:mixed}> $changes Exact final state by meta key.
	 * @return string written|restored|failed
	 */
	function spp_product_settings_exact_meta_apply( $post_id, array $changes ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || empty( $changes ) ) {
			return 'failed';
		}
		$refresh = static function () use ( $post_id ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
		};
		$read = static function () use ( $post_id, $changes, $refresh ) {
			$refresh();
			$state = array();
			foreach ( $changes as $meta_key => $change ) {
				if ( ! is_string( $meta_key ) || '' === $meta_key
					|| ! is_array( $change ) || ! array_key_exists( 'exists', $change )
					|| ! array_key_exists( 'value', $change ) ) {
					return false;
				}
				$exists = function_exists( 'metadata_exists' )
					? metadata_exists( 'post', $post_id, $meta_key )
					: get_post_meta( $post_id, $meta_key, true ) !== '';
				$state[ $meta_key ] = array(
					'exists' => (bool) $exists,
					'value'  => get_post_meta( $post_id, $meta_key, true ),
				);
			}
			return $state;
		};

		try {
			$before = $read();
			if ( ! is_array( $before ) ) {
				return 'failed';
			}
			$journaled = false;
			if ( spp_product_settings_journal_required_for_write() ) {
				if ( ! spp_product_settings_lock_owned()
					|| ! spp_product_settings_journal_post_meta_preimage( $post_id, $before ) ) {
					return 'failed';
				}
				$journaled = true;
			}
			foreach ( $changes as $meta_key => $change ) {
				if ( ! empty( $change['exists'] ) ) {
					update_post_meta( $post_id, $meta_key, $change['value'] );
				} else {
					delete_post_meta( $post_id, $meta_key );
				}
			}
			$stored = $read();
			$expected = array();
			foreach ( $changes as $meta_key => $change ) {
				$expected[ $meta_key ] = array(
					'exists' => (bool) $change['exists'],
					'value'  => ! empty( $change['exists'] ) ? $change['value'] : '',
				);
			}
			if ( is_array( $stored ) && $stored === $expected
				&& ( ! $journaled || spp_product_settings_journal_post_meta_postimage( $post_id, $expected ) ) ) {
				return 'written';
			}
		} catch ( \Throwable $error ) {
			if ( ! isset( $before ) || ! is_array( $before ) ) {
				return 'failed';
			}
		}

		try {
			foreach ( $before as $meta_key => $state ) {
				if ( ! empty( $state['exists'] ) ) {
					update_post_meta( $post_id, $meta_key, $state['value'] );
				} else {
					delete_post_meta( $post_id, $meta_key );
				}
			}
			$restored = $read();
			return is_array( $restored ) && $restored === $before
				&& ( empty( $journaled ) || spp_product_settings_journal_post_meta_postimage( $post_id, $before ) )
				? 'restored'
				: 'failed';
		} catch ( \Throwable $error ) {
			return 'failed';
		}
	}

	/**
	 * Set the primary percentage recipient without erasing later appended slots.
	 * Link-if-empty also removes every falsey placeholder across all eight arrays.
	 *
	 * A reconnect caller may supply a completed identity/product snapshot. In that
	 * guarded mode, any exact or paired effective match outside slot zero fails
	 * before mutation, and the identity generation is checked again after reserving
	 * the product generation so the two advisory locks never need to be nested.
	 *
	 * @param array<string,mixed> $identity_guard Optional reconnect snapshot.
	 * @return string written|noop|failed
	 */
	function spp_product_settings_assign_primary_percentage( $product_id, $account_id, $percentage, $only_if_empty = false, array $identity_guard = array(), array $provenance = array() ) {
		$product_id = (int) $product_id;
		$account_id = trim( (string) $account_id );
		if ( $product_id <= 0 || '' === $account_id || ! spp_product_settings_lock_acquire() ) {
			return 'failed';
		}
		try {
			$before = spp_product_settings_runtime_state( $product_id );
			if ( ! is_array( $before ) ) {
				return 'failed';
			}
			$needs_provenance = ! empty( $provenance );
			if ( $needs_provenance ) {
				$provenance_source = isset( $provenance['source'] ) && is_scalar( $provenance['source'] )
					? trim( (string) $provenance['source'] )
					: '';
				$provenance_vendor = isset( $provenance['vendor_id'] ) ? (int) $provenance['vendor_id'] : 0;
				if ( $provenance_vendor <= 0 || '' === spp_product_settings_autolink_provenance_key( $provenance_source ) ) {
					return 'failed';
				}
			}
			$guarded = ! empty( $identity_guard );
			if ( $guarded ) {
				$expected_state      = $identity_guard['state'] ?? null;
				$expected_product    = isset( $identity_guard['product_generation'] ) && is_scalar( $identity_guard['product_generation'] )
					? trim( (string) $identity_guard['product_generation'] )
					: '';
				$expected_identity   = isset( $identity_guard['identity_generation'] ) && is_scalar( $identity_guard['identity_generation'] )
					? trim( (string) $identity_guard['identity_generation'] )
					: '';
				$target_raw          = isset( $identity_guard['target_raw'] ) && is_scalar( $identity_guard['target_raw'] )
					? trim( (string) $identity_guard['target_raw'] )
					: '';
				$target_effective    = isset( $identity_guard['target_effective'] ) && is_scalar( $identity_guard['target_effective'] )
					? trim( (string) $identity_guard['target_effective'] )
					: '';
				$effective_accounts = $identity_guard['effective_accounts'] ?? null;
				$current_product     = spp_product_settings_generation_read();
				$current_identity    = class_exists( '\\SplitPay\\Core\\ConnectedAccounts' )
					? \SplitPay\Core\ConnectedAccounts::identityMutationGeneration()
					: null;
				if ( ! is_array( $expected_state ) || $before !== $expected_state
					|| ! spp_product_settings_generation_is_stable( $expected_product )
					|| ! is_string( $current_product ) || ! hash_equals( $expected_product, $current_product )
					|| ! is_string( $current_identity ) || ! hash_equals( $expected_identity, $current_identity )
					|| '' === $target_raw || ! hash_equals( $account_id, $target_raw )
					|| '' === $target_effective || ! is_array( $effective_accounts ) ) {
					return 'failed';
				}
				foreach ( $before['values']['accounts'] as $candidate_slot => $candidate_account ) {
					if ( 0 === $candidate_slot ) {
						continue;
					}
					$candidate_account = trim( (string) $candidate_account );
					if ( in_array( $candidate_account, array( '', '0' ), true ) ) {
						continue;
					}
					$candidate_effective = isset( $effective_accounts[ $candidate_slot ] ) && is_scalar( $effective_accounts[ $candidate_slot ] )
						? trim( (string) $effective_accounts[ $candidate_slot ] )
						: '';
					if ( '' === $candidate_effective
						|| hash_equals( $account_id, $candidate_account )
						|| hash_equals( $target_effective, $candidate_effective ) ) {
						return 'failed';
					}
				}
			}
			$accounts = $before['values']['accounts'];
			if ( $only_if_empty && ! empty( array_filter( $accounts ) ) ) {
				return 'noop';
			}

			$after = $before;
			$slot  = 0;
			if ( $only_if_empty ) {
				$placeholders = array();
				foreach ( $accounts as $candidate_slot => $candidate ) {
					if ( is_scalar( $candidate ) && in_array( trim( (string) $candidate ), array( '', '0' ), true ) ) {
						$placeholders[] = $candidate_slot;
					}
				}
				if ( ! empty( $placeholders ) ) {
					foreach ( $placeholders as $placeholder ) {
						foreach ( $after['values'] as &$values ) {
							unset( $values[ $placeholder ] );
						}
						unset( $values );
					}
				}
			}

			foreach ( array( 'transfer_amounts', 'shipping_types', 'shipping_percentages', 'shipping_amount_modern', 'shipping_amount_legacy' ) as $logical ) {
				unset( $after['values'][ $logical ][ $slot ] );
			}
			$after['values']['accounts'][ $slot ]             = $account_id;
			$after['values']['transfer_types'][ $slot ]       = 'percentage';
			$after['values']['transfer_percentages'][ $slot ] = (string) $percentage;
			foreach ( array_keys( $after['values'] ) as $logical ) {
				$after['exists'][ $logical ] = ! empty( $after['values'][ $logical ] );
			}
			$after['exists']['accounts']             = true;
			$after['exists']['transfer_types']       = true;
			$after['exists']['transfer_percentages'] = true;

			$noop = $after === $before;
			if ( $noop && ! $guarded && ! $needs_provenance ) {
				return 'noop';
			}
			$claim = spp_product_settings_mutation_reserve_under_lock();
			if ( false === $claim ) {
				return 'failed';
			}
			if ( $guarded ) {
				$current_identity = \SplitPay\Core\ConnectedAccounts::identityMutationGeneration();
				if ( ! hash_equals( $expected_identity, $current_identity ) ) {
					spp_product_settings_mutation_complete( $claim, true );
					return 'failed';
				}
			}
			if ( $noop && ! $needs_provenance ) {
				return spp_product_settings_mutation_complete( $claim, true ) ? 'noop' : 'failed';
			}
			$write_result = $noop ? 'written' : spp_product_settings_runtime_state_write( $product_id, $before, $after );
			$proof_result = 'written';
			if ( $needs_provenance && 'written' === $write_result ) {
				$proof_change = spp_product_settings_autolink_provenance_change(
					$product_id,
					$provenance_source,
					$provenance_vendor,
					$account_id,
					0,
					$after
				);
				$proof_result = is_array( $proof_change )
					? spp_product_settings_exact_meta_apply( $product_id, $proof_change )
					: 'failed';
			}
			$success  = 'written' === $write_result && 'written' === $proof_result;
			$complete = spp_product_settings_mutation_complete( $claim, $success );
			return $success && $complete ? 'written' : 'failed';
		} catch ( \Throwable $error ) {
			return 'failed';
		} finally {
			spp_product_settings_lock_release();
		}
	}

	/** Atomically assign one auto-linked route and its authenticated proof. */
	function spp_product_settings_assign_primary_percentage_with_provenance( $product_id, $account_id, $percentage, $source, $vendor_id, $only_if_empty = false, array $identity_guard = array() ) {
		return spp_product_settings_assign_primary_percentage(
			$product_id,
			$account_id,
			$percentage,
			$only_if_empty,
			$identity_guard,
			array(
				'source'    => $source,
				'vendor_id' => $vendor_id,
			)
		);
	}

	/** Remove one matched recipient slot across all arrays and preserve every other raw/sparse slot. */
	function spp_product_settings_remove_primary_recipient( $product_id, $expected_account = '' ) {
		$product_id      = (int) $product_id;
		$expected_account = trim( (string) $expected_account );
		if ( $product_id <= 0 || ! spp_product_settings_lock_acquire() ) {
			return 'failed';
		}
		try {
			$before = spp_product_settings_runtime_state( $product_id );
			if ( ! is_array( $before ) ) {
				return 'failed';
			}
			$accounts = $before['values']['accounts'];
			$slot     = null;
			if ( '' !== $expected_account ) {
				foreach ( $accounts as $candidate_slot => $candidate_account ) {
					if ( is_scalar( $candidate_account )
						&& hash_equals( $expected_account, trim( (string) $candidate_account ) ) ) {
						$slot = $candidate_slot;
						break;
					}
				}
			} elseif ( array_key_exists( 0, $accounts )
				&& is_scalar( $accounts[0] )
				&& '' !== trim( (string) $accounts[0] ) ) {
				$slot = 0;
			}
			if ( null === $slot ) {
				return 'noop';
			}

			$after = $before;
			foreach ( $after['values'] as $logical => &$values ) {
				unset( $values[ $slot ] );
				$after['exists'][ $logical ] = ! empty( $values );
			}
			unset( $values );
			$claim = spp_product_settings_mutation_reserve_under_lock();
			if ( false === $claim ) {
				return 'failed';
			}
			$write_result = spp_product_settings_runtime_state_write( $product_id, $before, $after );
			$complete     = spp_product_settings_mutation_complete( $claim, in_array( $write_result, array( 'written', 'restored' ), true ) );
			return 'written' === $write_result && $complete ? 'written' : 'failed';
		} finally {
			spp_product_settings_lock_release();
		}
	}

	/** Exact per-source post-meta key for authenticated auto-link provenance. */
	function spp_product_settings_autolink_provenance_key( $source ) {
		$source = is_scalar( $source ) ? trim( (string) $source ) : '';
		if ( ! in_array( $source, array( 'wcfm', 'dokan' ), true ) ) {
			return '';
		}
		return '_bsd_spp_' . $source . '_autolink_provenance_v1';
	}

	/** Exact eight-array tuple at one recipient slot, including absent values. */
	function spp_product_settings_autolink_tuple( array $state, $slot ) {
		$slot = (int) $slot;
		if ( $slot < 0 || ! isset( $state['values'] ) || ! is_array( $state['values'] ) ) {
			return false;
		}
		$tuple = array();
		foreach ( array_keys( spp_product_settings_runtime_meta_keys() ) as $logical ) {
			$values = $state['values'][ $logical ] ?? null;
			if ( ! is_array( $values ) ) {
				return false;
			}
			$present = array_key_exists( $slot, $values );
			$value   = $present ? $values[ $slot ] : null;
			if ( $present && ! is_scalar( $value ) && null !== $value ) {
				return false;
			}
			$tuple[ $logical ] = array( 'present' => $present, 'value' => $value );
		}
		return $tuple;
	}

	/** Canonical authenticated provenance signature. */
	function spp_product_settings_autolink_provenance_signature( array $record ) {
		unset( $record['signature'] );
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $record, JSON_UNESCAPED_SLASHES )
			: json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || '' === $json || ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		return hash_hmac( 'sha256', 'spp_product_autolink_provenance_v1|' . $json, wp_salt( 'auth' ) );
	}

	/** Build one exact signed provenance post-meta change from the pending tuple. */
	function spp_product_settings_autolink_provenance_change( $product_id, $source, $vendor_id, $account_id, $slot, array $state ) {
		$product_id = (int) $product_id;
		$vendor_id  = (int) $vendor_id;
		$slot       = (int) $slot;
		$account_id = trim( (string) $account_id );
		$meta_key   = spp_product_settings_autolink_provenance_key( $source );
		$tuple      = spp_product_settings_autolink_tuple( $state, $slot );
		if ( $product_id <= 0 || $vendor_id <= 0 || $slot < 0 || '' === $account_id || '' === $meta_key
			|| ! is_array( $tuple ) || empty( $tuple['accounts']['present'] )
			|| ! is_scalar( $tuple['accounts']['value'] )
			|| ! hash_equals( $account_id, trim( (string) $tuple['accounts']['value'] ) ) ) {
			return false;
		}
		$record = array(
			'v'          => 1,
			'source'     => (string) $source,
			'product_id' => $product_id,
			'vendor_id'  => $vendor_id,
			'slot'       => $slot,
			'account_id' => $account_id,
			'tuple'      => $tuple,
		);
		$record['signature'] = spp_product_settings_autolink_provenance_signature( $record );
		$json = '' !== $record['signature']
			? ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $record, JSON_UNESCAPED_SLASHES ) : json_encode( $record, JSON_UNESCAPED_SLASHES ) )
			: false;
		return is_string( $json ) && '' !== $json
			? array( $meta_key => array( 'exists' => true, 'value' => $json ) )
			: false;
	}

	/**
	 * Persist proof only after the exact auto-linked tuple is durable under the
	 * product-settings lock. A proof failure leaves routing intact but unremovable.
	 */
	function spp_product_settings_record_autolink_provenance( $product_id, $source, $vendor_id, $account_id, $slot = 0 ) {
		$product_id = (int) $product_id;
		$vendor_id  = (int) $vendor_id;
		$slot       = (int) $slot;
		$account_id = trim( (string) $account_id );
		$meta_key   = spp_product_settings_autolink_provenance_key( $source );
		if ( $product_id <= 0 || $vendor_id <= 0 || $slot < 0 || '' === $account_id
			|| '' === $meta_key || ! spp_product_settings_lock_owned() ) {
			return false;
		}
		$state  = spp_product_settings_runtime_state( $product_id );
		$change = is_array( $state )
			? spp_product_settings_autolink_provenance_change( $product_id, $source, $vendor_id, $account_id, $slot, $state )
			: false;
		if ( ! is_array( $change ) ) {
			return false;
		}
		$claim = spp_product_settings_mutation_reserve_under_lock();
		if ( ! is_array( $claim ) ) {
			return false;
		}
		$result   = spp_product_settings_exact_meta_apply( $product_id, $change );
		$complete = spp_product_settings_mutation_complete( $claim, 'written' === $result );
		return 'written' === $result && $complete;
	}

	/** Parse and authenticate one exact provenance record; malformed values fail closed. */
	function spp_product_settings_read_autolink_provenance( $product_id, $source ) {
		$product_id = (int) $product_id;
		$meta_key   = spp_product_settings_autolink_provenance_key( $source );
		if ( $product_id <= 0 || '' === $meta_key ) {
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $product_id, 'post_meta' );
		}
		$raw = get_post_meta( $product_id, $meta_key, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}
		$record = json_decode( $raw, true );
		$keys   = array( 'v', 'source', 'product_id', 'vendor_id', 'slot', 'account_id', 'tuple', 'signature' );
		if ( ! is_array( $record ) || array_keys( $record ) !== $keys
			|| 1 !== $record['v'] || (string) $source !== $record['source']
			|| $product_id !== $record['product_id'] || ! is_int( $record['vendor_id'] ) || $record['vendor_id'] <= 0
			|| ! is_int( $record['slot'] ) || $record['slot'] < 0
			|| ! is_string( $record['account_id'] ) || '' === trim( $record['account_id'] )
			|| ! is_array( $record['tuple'] ) || ! is_string( $record['signature'] ) ) {
			return false;
		}
		$expected = spp_product_settings_autolink_provenance_signature( $record );
		return '' !== $expected && hash_equals( $expected, $record['signature'] ) ? $record : false;
	}

	/** Remove only the currently exact tuple authenticated by this source's proof. */
	function spp_product_settings_remove_proven_autolink( $product_id, $source, $vendor_id, $expected_account ) {
		$product_id      = (int) $product_id;
		$vendor_id       = (int) $vendor_id;
		$expected_account = trim( (string) $expected_account );
		if ( $product_id <= 0 || $vendor_id <= 0 || '' === $expected_account || ! spp_product_settings_lock_acquire() ) {
			return 'failed';
		}
		try {
			$record = spp_product_settings_read_autolink_provenance( $product_id, $source );
			if ( ! is_array( $record ) || $record['vendor_id'] !== $vendor_id
				|| ! hash_equals( $expected_account, $record['account_id'] ) ) {
				return 'noop';
			}
			$before = spp_product_settings_runtime_state( $product_id );
			$tuple  = is_array( $before ) ? spp_product_settings_autolink_tuple( $before, $record['slot'] ) : false;
			if ( ! is_array( $tuple ) || $tuple !== $record['tuple'] ) {
				return 'noop';
			}
			$after = $before;
			foreach ( $after['values'] as $logical => &$values ) {
				unset( $values[ $record['slot'] ] );
				$after['exists'][ $logical ] = ! empty( $values );
			}
			unset( $values );
			$claim = spp_product_settings_mutation_reserve_under_lock();
			if ( false === $claim ) {
				return 'failed';
			}
			$write_result = spp_product_settings_runtime_state_write( $product_id, $before, $after );
			$proof_result = 'written' === $write_result
				? spp_product_settings_exact_meta_apply(
					$product_id,
					array(
						spp_product_settings_autolink_provenance_key( $source ) => array( 'exists' => false, 'value' => '' ),
					)
				)
				: 'failed';
			$complete = spp_product_settings_mutation_complete(
				$claim,
				'written' === $write_result && 'written' === $proof_result
			);
			return 'written' === $write_result && 'written' === $proof_result && $complete ? 'written' : 'failed';
		} finally {
			spp_product_settings_lock_release();
		}
	}

	/** Exact 3.8.3 WCFM disconnect: inspect slot zero, then delete all three primary arrays. */
	function spp_product_settings_remove_legacy_wcfm_primary( $product_id, $expected_account = '' ) {
		$product_id      = (int) $product_id;
		$expected_account = trim( (string) $expected_account );
		if ( $product_id <= 0 || ! spp_product_settings_lock_acquire() ) {
			return 'failed';
		}
		try {
			$before = spp_product_settings_runtime_state( $product_id );
			$slot0  = is_array( $before ) && array_key_exists( 0, $before['values']['accounts'] )
				&& is_scalar( $before['values']['accounts'][0] )
				? trim( (string) $before['values']['accounts'][0] )
				: '';
			if ( '' === $slot0 || ( '' !== $expected_account && ! hash_equals( $expected_account, $slot0 ) ) ) {
				return 'noop';
			}
			$after = $before;
			foreach ( array( 'accounts', 'transfer_types', 'transfer_percentages' ) as $logical ) {
				$after['values'][ $logical ] = array();
				$after['exists'][ $logical ] = false;
			}
			$claim = spp_product_settings_mutation_reserve_under_lock();
			if ( false === $claim ) {
				return 'failed';
			}
			$write_result = spp_product_settings_runtime_state_write( $product_id, $before, $after );
			$complete = spp_product_settings_mutation_complete( $claim, in_array( $write_result, array( 'written', 'restored' ), true ) );
			return 'written' === $write_result && $complete ? 'written' : 'failed';
		} finally {
			spp_product_settings_lock_release();
		}
	}

	/** Return one common generation from every rendered direct-editor panel. */
	function spp_product_settings_posted_generation() {
		$tokens = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its product-save nonce before firing these handlers.
		if ( ! empty( $_POST['bsd_spp_product_tab_rendered'] ) ) {
			if ( ! isset( $_POST['bsd_spp_product_settings_generation'] ) || ! is_scalar( $_POST['bsd_spp_product_settings_generation'] ) ) {
				return '';
			}
			$tokens[] = trim( (string) wp_unslash( $_POST['bsd_spp_product_settings_generation'] ) );
		}
		if ( isset( $_POST['bsd_spp_variation_tab_rendered'] ) && is_array( $_POST['bsd_spp_variation_tab_rendered'] ) ) {
			$variation_tokens = isset( $_POST['bsd_spp_variation_settings_generation'] ) && is_array( $_POST['bsd_spp_variation_settings_generation'] )
				? $_POST['bsd_spp_variation_settings_generation']
				: array();
			foreach ( $_POST['bsd_spp_variation_tab_rendered'] as $variation_id => $rendered ) {
				if ( empty( $rendered ) ) {
					continue;
				}
				if ( ! isset( $variation_tokens[ $variation_id ] ) || ! is_scalar( $variation_tokens[ $variation_id ] ) ) {
					return '';
				}
				$tokens[] = trim( (string) wp_unslash( $variation_tokens[ $variation_id ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( empty( $tokens ) || '' === $tokens[0] ) {
			return '';
		}
		foreach ( $tokens as $token ) {
			if ( '' === $token || ! hash_equals( $tokens[0], $token ) ) {
				return '';
			}
		}
		return $tokens[0];
	}

	/** Show one human-readable direct-editor concurrency error. */
	function spp_product_settings_direct_error_notice( $message ) {
		if ( ! empty( $GLOBALS['spp_product_settings_direct_notice_added'] ) ) {
			return;
		}
		$GLOBALS['spp_product_settings_direct_notice_added'] = true;
		if ( class_exists( '\\WC_Admin_Meta_Boxes' ) && method_exists( '\\WC_Admin_Meta_Boxes', 'add_error' ) ) {
			\WC_Admin_Meta_Boxes::add_error( (string) $message );
		} elseif ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'spp_product_settings', 'spp_product_settings_stale', (string) $message, 'error' );
		}
	}

	/**
	 * Authorize every participating direct-save callback once per request.
	 * The lock remains held until the final WordPress shutdown callback so all
	 * variation callbacks and the variable-product copy-down are one mutation.
	 */
	function spp_product_settings_direct_authorize( $expected ) {
		$expected = (string) $expected;
		if ( isset( $GLOBALS['spp_product_settings_direct_mutation'] ) && is_array( $GLOBALS['spp_product_settings_direct_mutation'] ) ) {
			$state = $GLOBALS['spp_product_settings_direct_mutation'];
			$authorized = ! empty( $state['authorized'] )
				&& empty( $state['failed'] )
				&& empty( $state['finalized'] )
				&& isset( $state['expected'] )
				&& hash_equals( (string) $state['expected'], $expected );
			if ( $authorized ) {
				$GLOBALS['spp_product_settings_direct_mutation']['open_callbacks'] = (int) ( $state['open_callbacks'] ?? 0 ) + 1;
				return true;
			}
			if ( ! empty( $state['authorized'] ) ) {
				$GLOBALS['spp_product_settings_direct_mutation']['failed'] = true;
				spp_product_settings_direct_error_notice( __( 'Split Pay received mismatched product settings in this save. Reload the product before trying again.', 'bsd-woo-stripe-connect-split-pay' ) );
			}
			return false;
		}

		if ( ! spp_product_settings_generation_is_stable( $expected ) || ! spp_product_settings_lock_acquire() ) {
			$GLOBALS['spp_product_settings_direct_mutation'] = array( 'authorized' => false, 'expected' => $expected );
			spp_product_settings_direct_error_notice( __( 'Split Pay recipient settings could not be saved safely. Reload the product and try again.', 'bsd-woo-stripe-connect-split-pay' ) );
			return false;
		}

		$current = spp_product_settings_generation_read();
		if ( ! spp_product_settings_generation_is_stable( $current ) || ! hash_equals( $current, $expected ) ) {
			spp_product_settings_lock_release();
			$GLOBALS['spp_product_settings_direct_mutation'] = array( 'authorized' => false, 'expected' => $expected );
			spp_product_settings_direct_error_notice( __( 'Split Pay recipient settings changed after this page loaded. Reload the product before saving those settings.', 'bsd-woo-stripe-connect-split-pay' ) );
			return false;
		}

		$writing = spp_product_settings_generation_reserve( $expected );
		if ( '' === $writing ) {
			spp_product_settings_lock_release();
			$GLOBALS['spp_product_settings_direct_mutation'] = array( 'authorized' => false, 'expected' => $expected );
			spp_product_settings_direct_error_notice( __( 'Split Pay could not reserve this product update. Nothing was changed; reload the product and try again.', 'bsd-woo-stripe-connect-split-pay' ) );
			return false;
		}

		$GLOBALS['spp_product_settings_direct_mutation'] = array(
			'authorized' => true,
			'expected'   => $expected,
			'writing'    => $writing,
			'finalized'  => false,
			'failed'     => false,
			'open_callbacks' => 1,
		);
		return true;
	}

	/** Mark one authorized direct-save callback complete after all of its writes. */
	function spp_product_settings_direct_complete( $success = true ) {
		if ( ! isset( $GLOBALS['spp_product_settings_direct_mutation'] ) || ! is_array( $GLOBALS['spp_product_settings_direct_mutation'] ) ) {
			return;
		}
		$state = $GLOBALS['spp_product_settings_direct_mutation'];
		if ( empty( $state['authorized'] ) || ! empty( $state['finalized'] ) ) {
			return;
		}
		$GLOBALS['spp_product_settings_direct_mutation']['open_callbacks'] = max( 0, (int) ( $state['open_callbacks'] ?? 0 ) - 1 );
		if ( ! $success ) {
			$GLOBALS['spp_product_settings_direct_mutation']['failed'] = true;
		}
	}

	/** Finish a normal direct save, restoring fatal or incomplete mutations exactly. */
	function spp_product_settings_direct_finalize() {
		if ( ! isset( $GLOBALS['spp_product_settings_direct_mutation'] ) || ! is_array( $GLOBALS['spp_product_settings_direct_mutation'] ) ) {
			return;
		}
		$state = $GLOBALS['spp_product_settings_direct_mutation'];
		if ( empty( $state['authorized'] ) || ! empty( $state['finalized'] ) ) {
			return;
		}
		$fatal       = error_get_last();
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
		$complete = empty( $state['failed'] )
			&& (int) ( $state['open_callbacks'] ?? 0 ) === 0
			&& ( ! is_array( $fatal ) || ! in_array( (int) ( $fatal['type'] ?? 0 ), $fatal_types, true ) );
		if ( $complete ) {
			$stable = spp_product_settings_generation_finalize( (string) ( $state['writing'] ?? '' ) );
		} else {
			$stable = spp_product_settings_generation_abort( (string) ( $state['writing'] ?? '' ) );
		}
		$GLOBALS['spp_product_settings_direct_mutation']['stable'] = $stable;
		$GLOBALS['spp_product_settings_direct_mutation']['finalized'] = true;
		spp_product_settings_lock_release_all();
	}

	if ( function_exists( 'add_action' ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\\spp_product_settings_direct_finalize', PHP_INT_MAX );
	}

	/**
	 * Hand the product editor the generation its own variation save produced (3.8.10).
	 *
	 * Pressing Update with unsaved variation edits makes WooCommerce save those
	 * variations by AJAX first and then submit the product form. That AJAX save
	 * advances the settings generation, so the form's tokens (rendered before it)
	 * read as stale and the Update showed "recipient settings changed after this
	 * page loaded" for a change the same page had just made. This finishes the
	 * AJAX save's mutation early and tells the page which token it moved from and
	 * to, so bsd-spscwa.js can move exactly those inputs forward. A token another
	 * request moved is never handed off, so real conflicts are still refused.
	 *
	 * @return array{from:string,to:string}|array{} The hand-off, or empty when there is none.
	 */
	function spp_product_settings_variation_ajax_handoff() {
		spp_product_settings_direct_finalize();
		$state = $GLOBALS['spp_product_settings_direct_mutation'] ?? null;
		if ( ! is_array( $state ) || empty( $state['authorized'] ) || empty( $state['finalized'] ) || ! empty( $state['failed'] ) ) {
			return array();
		}
		$from = (string) ( $state['expected'] ?? '' );
		$to   = (string) ( $state['stable'] ?? '' );
		if ( ! spp_product_settings_generation_is_stable( $from )
			|| ! spp_product_settings_generation_is_stable( $to )
			|| hash_equals( $from, $to )
			|| ! hash_equals( $to, (string) spp_product_settings_generation_read() ) ) {
			return array();
		}
		if ( ! headers_sent() ) {
			header( 'X-SPP-Settings-Generation-From: ' . $from );
			header( 'X-SPP-Settings-Generation: ' . $to );
		}
		return array(
			'from' => $from,
			'to'   => $to,
		);
	}

	if ( function_exists( 'add_action' ) ) {
		add_action( 'woocommerce_ajax_save_product_variations', __NAMESPACE__ . '\\spp_product_settings_variation_ajax_handoff', PHP_INT_MAX );
	}

	/**
	 * Acquire the per-site lock for platform keys, identities, and account caches.
	 *
	 * The lock is request-reentrant so a key save can call the identity helpers
	 * without releasing its protection. MySQL releases advisory locks
	 * automatically if the request loses its database connection.
	 *
	 * @since 3.8.2
	 * @param int $timeout Maximum seconds to wait for another request.
	 * @return bool True when this request owns the lock.
	 */
	function spp_platform_state_lock_acquire( $timeout = 5 ) {
		global $wpdb;
		if (
			! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'get_var' )
		) {
			return false;
		}

		$name    = spp_platform_state_lock_name();
		$timeout = max( 0, min( 10, (int) $timeout ) );
		if ( '' === $name ) {
			return false;
		}
		if (
			isset( $GLOBALS['spp_platform_state_lock'] )
			&& is_array( $GLOBALS['spp_platform_state_lock'] )
			&& ! empty( $GLOBALS['spp_platform_state_lock']['name'] )
			&& ! empty( $GLOBALS['spp_platform_state_lock']['depth'] )
		) {
			if ( ! hash_equals( (string) $GLOBALS['spp_platform_state_lock']['name'], $name ) ) {
				return false;
			}
			++$GLOBALS['spp_platform_state_lock']['depth'];
			return true;
		}
		if ( spp_money_lock_blocks_nested_named_lock()
			|| spp_product_settings_lock_blocks_another_named_lock() ) {
			return false;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded advisory lock; no table data is read.
			$result = $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout )
			);
		} catch ( \Throwable $exception ) {
			return false;
		}
		if ( 1 !== (int) $result ) {
			return false;
		}

		$GLOBALS['spp_platform_state_lock'] = array(
			'name'  => $name,
			'depth' => 1,
		);
		try {
			spp_refresh_platform_key_option_cache();
			spp_refresh_identity_option_cache();
		} catch ( \Throwable $exception ) {
			spp_platform_state_lock_release_all();
			return false;
		}
		if ( empty( $GLOBALS['spp_platform_state_lock_shutdown_registered'] ) ) {
			register_shutdown_function( __NAMESPACE__ . '\spp_platform_state_lock_release_all' );
			$GLOBALS['spp_platform_state_lock_shutdown_registered'] = true;
		}
		return true;
	}

	/**
	 * Release one request-local claim on the platform-state lock.
	 *
	 * @since 3.8.2
	 * @return void
	 */
	function spp_platform_state_lock_release() {
		if (
			! isset( $GLOBALS['spp_platform_state_lock'] )
			|| ! is_array( $GLOBALS['spp_platform_state_lock'] )
		) {
			return;
		}

		$depth = isset( $GLOBALS['spp_platform_state_lock']['depth'] )
			? (int) $GLOBALS['spp_platform_state_lock']['depth'] - 1
			: 0;
		if ( $depth > 0 ) {
			$GLOBALS['spp_platform_state_lock']['depth'] = $depth;
			return;
		}

		spp_platform_state_lock_release_all();
	}

	/**
	 * Release the database advisory lock regardless of request-local depth.
	 *
	 * @since 3.8.2
	 * @return void
	 */
	function spp_platform_state_lock_release_all() {
		if (
			! isset( $GLOBALS['spp_platform_state_lock'] )
			|| ! is_array( $GLOBALS['spp_platform_state_lock'] )
		) {
			return;
		}

		$name = isset( $GLOBALS['spp_platform_state_lock']['name'] )
			? (string) $GLOBALS['spp_platform_state_lock']['name']
			: '';
		unset( $GLOBALS['spp_platform_state_lock'] );
		if ( '' === $name ) {
			return;
		}

		global $wpdb;
		if (
			! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'get_var' )
		) {
			return;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- release of this request's advisory lock; no table data is read.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		} catch ( \Throwable $exception ) {
			// The connection itself releases the advisory lock at request end.
			return;
		}
	}

	/**
	 * Make the surrounding Settings API update a no-op after this sanitizer.
	 *
	 * WordPress reads the old value only after sanitize_option() returns. Returning
	 * a pre-verification snapshot is therefore unsafe if another request saved a
	 * newer key while verification ran. This one-shot filter returns WordPress's
	 * own freshly read old value, so the outer update cannot overwrite it.
	 *
	 * @since 3.8.2
	 * @param string $option_name Option currently being sanitized.
	 * @return void
	 */
	function spp_guard_outer_option_update( $option_name ) {
		$option_hook     = 'pre_update_option_' . $option_name;
		$option_callback = null;
		$option_callback = static function ( $new_value, $old_value ) use ( $option_hook, &$option_callback ) {
			remove_filter( $option_hook, $option_callback, PHP_INT_MAX );
			return $old_value;
		};
		add_filter( $option_hook, $option_callback, PHP_INT_MAX, 2 );

		$global_callback = null;
		$global_callback = static function ( $new_value, $updated_option, $old_value ) use ( $option_name, &$global_callback ) {
			if ( $option_name !== $updated_option ) {
				return $new_value;
			}
			remove_filter( 'pre_update_option', $global_callback, PHP_INT_MAX );
			return $old_value;
		};
		add_filter( 'pre_update_option', $global_callback, PHP_INT_MAX, 3 );
	}

	/**
	 * Shared, secret-free message for a serialized state-operation conflict.
	 *
	 * @since 3.8.2
	 * @return string
	 */
	function spp_platform_state_busy_message() {
		return __( 'Another Split Pay settings operation is still running. Nothing was changed; please try again.', 'bsd-woo-stripe-connect-split-pay' );
	}

	/**
	 * Restore and independently verify an option snapshot after a failed write.
	 *
	 * @since 3.8.2
	 * @param string      $option_name       Option being restored.
	 * @param mixed       $old_raw           Exact prior value.
	 * @param bool        $old_exists        Whether the option previously existed.
	 * @param string|null $sanitize_callback Sanitizer to suspend during rollback.
	 * @param mixed       $expected_current  Exact candidate this request is allowed to replace.
	 * @param bool        $require_expected  Whether to restore with an atomic candidate comparison.
	 * @param bool        $expected_is_stored Whether expected_current is already serialized DB storage.
	 * @return bool True only when readback exactly matches the prior state.
	 */
	function spp_restore_option_snapshot(
		$option_name,
		$old_raw,
		$old_exists,
		$sanitize_callback = null,
		$expected_current = null,
		$require_expected = false,
		$expected_is_stored = false
	) {
		$filter_removed = false;
		try {
			$missing = new \stdClass();
			if ( $require_expected ) {
				global $wpdb;
				if (
					! is_object( $wpdb )
					|| ! isset( $wpdb->options )
					|| ! method_exists( $wpdb, 'prepare' )
					|| ! method_exists( $wpdb, 'query' )
				) {
					return false;
				}

				$expected_storage = $expected_is_stored
					? (string) $expected_current
					: maybe_serialize( $expected_current );
				if ( $old_exists ) {
					$sql = $wpdb->prepare(
						'UPDATE ' . $wpdb->options . ' SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
						maybe_serialize( $old_raw ),
						$option_name,
						$expected_storage
					);
				} else {
					$sql = $wpdb->prepare(
						'DELETE FROM ' . $wpdb->options . ' WHERE option_name = %s AND BINARY option_value = BINARY %s',
						$option_name,
						$expected_storage
					);
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared atomic compare-and-restore followed by explicit cache invalidation prevents overwriting a newer request.
				$affected = $wpdb->query( $sql );
				if ( false === $affected ) {
					return false;
				}
			} else {
				$current_snapshot = spp_fresh_option_snapshot( $option_name );
				$current          = $current_snapshot[1] ? $current_snapshot[0] : $missing;
				if ( ! $old_exists && $current === $missing ) {
					return true;
				}
				if ( $old_exists && $current !== $missing ) {
					$current_matches = is_string( $old_raw ) && is_string( $current )
						? hash_equals( $old_raw, $current )
						: $old_raw === $current;
					if ( $current_matches ) {
						return true;
					}
				}
				if ( is_string( $sanitize_callback ) && '' !== $sanitize_callback ) {
					$filter_removed = remove_filter( 'sanitize_option_' . $option_name, $sanitize_callback );
				}

				if ( $old_exists ) {
					update_option( $option_name, $old_raw );
				} else {
					delete_option( $option_name );
				}
			}

			$restored_snapshot = spp_fresh_option_snapshot( $option_name );
			$restored          = $restored_snapshot[1] ? $restored_snapshot[0] : $missing;
			if ( ! $old_exists ) {
				return $restored === $missing;
			}
			if ( $restored === $missing ) {
				return false;
			}
			if ( is_string( $old_raw ) && is_string( $restored ) ) {
				return hash_equals( $old_raw, $restored );
			}
			return $old_raw === $restored;
		} catch ( \Throwable $exception ) {
			return false;
		} finally {
			if ( $filter_removed ) {
				add_filter( 'sanitize_option_' . $option_name, $sanitize_callback );
			}
		}
	}

	/**
	 * Invalidate the durable webhook observation and TTL for one mode.
	 *
	 * An empty mode retains the compatibility behavior for callers that need to
	 * invalidate both modes.
	 *
	 * @since 3.8.2
	 * @param string $mode Optional 'test' or 'live'.
	 * @return bool True only after exact option and transient readback.
	 */
	function spp_flush_webhook_health_cache( $mode = '' ) {
		$modes   = in_array( $mode, array( 'test', 'live' ), true )
			? array( $mode )
			: array( 'test', 'live' );
		$cleared = true;
		$missing = new \stdClass();
		foreach ( $modes as $cache_mode ) {
			$option = 'spp_webhook_health_' . $cache_mode;
			delete_option( $option );
			if ( get_option( $option, $missing ) !== $missing ) {
				$cleared = false;
			}

			$transient = 'spp_webhook_health_ttl_' . $cache_mode;
			delete_transient( $transient );
			if ( false !== get_transient( $transient ) ) {
				$cleared = false;
			}
		}
		return $cleared;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_store_verified_platform_identity' ) ) {
	/**
	 * Persist the secret-free identity returned by the shared key validator.
	 *
	 * Every touched identity option is snapshotted first. A failed or partial
	 * write is rolled back so key-save failures cannot replace the last verified
	 * platform identity.
	 *
	 * @since 3.8.2
	 * @param array<string,mixed> $verification       PlatformKeyValidator result.
	 * @param bool|null           $rollback_confirmed Receives whether a failed identity write was exactly restored.
	 * @param string              $source             Exact option/accessor source that supplied the verified key.
	 * @param string              $secret_key         Exact verified key; only its one-way fingerprint is persisted.
	 * @return bool True only after exact per-mode identity readback.
	 */
	function spp_store_verified_platform_identity(
		array $verification,
		&$rollback_confirmed = null,
		$source = '',
		$secret_key = ''
	) {
		$rollback_confirmed = true;
		$mode               = isset( $verification['mode'] ) ? (string) $verification['mode'] : '';
		$account_id         = isset( $verification['account_id'] ) ? trim( (string) $verification['account_id'] ) : '';
		$source             = is_string( $source ) ? trim( $source ) : '';
		$secret_key         = is_string( $secret_key ) ? trim( $secret_key ) : '';
		if (
			empty( $verification['ok'] )
			|| ! in_array( $mode, array( 'test', 'live' ), true )
			|| '' === $account_id
			|| '' === $source
			|| '' === $secret_key
		) {
			return false;
		}
		if ( ! class_exists( '\SplitPay\Core\ReadinessEvaluator' ) ) {
			return false;
		}
		if ( ! spp_platform_state_lock_acquire() ) {
			return false;
		}
		try {
			return spp_store_verified_platform_identity_locked(
				$verification,
				$rollback_confirmed,
				$source,
				$secret_key
			);
		} finally {
			spp_platform_state_lock_release();
		}
	}

	/**
	 * Persist platform identity while the caller owns the platform-state lock.
	 *
	 * @since 3.8.2
	 * @param array<string,mixed> $verification       PlatformKeyValidator result.
	 * @param bool|null           $rollback_confirmed Receives exact rollback status.
	 * @param string              $source             Verified key source.
	 * @param string              $secret_key         Verified key.
	 * @return bool
	 */
	function spp_store_verified_platform_identity_locked(
		array $verification,
		&$rollback_confirmed,
		$source,
		$secret_key
	) {
		$mode         = (string) $verification['mode'];
		$account_id   = trim( (string) $verification['account_id'] );
		$option_names = array(
			'spp_platform_identities_by_mode',
			'spp_platform_account_id',
			'spp_platform_account_name',
			'spp_platform_account_email',
			'spp_platform_confirmed_mode',
		);
		$snapshots    = array();
		foreach ( $option_names as $option_name ) {
			$snapshots[ $option_name ] = spp_fresh_option_snapshot( $option_name );
		}
		$restore_snapshots = static function () use ( $snapshots ) {
			$restored = true;
			foreach ( $snapshots as $option_name => $snapshot ) {
				$option_restored = spp_restore_option_snapshot( $option_name, $snapshot[0], $snapshot[1] );
				$restored        = $option_restored && $restored;
			}
			return $restored;
		};

		$detection = array(
			'ok'                 => true,
			'can_list_connected' => true,
			'mode'               => $mode,
			'account_id'         => $account_id,
			'name'               => isset( $verification['name'] ) ? (string) $verification['name'] : '',
			'email'              => isset( $verification['email'] ) ? (string) $verification['email'] : '',
			'source'             => $source,
			'secret_key'         => $secret_key,
		);

		try {
			\SplitPay\Core\ReadinessEvaluator::storePlatformIdentity( $detection );
			$identities        = get_option( 'spp_platform_identities_by_mode', array() );
			$stored            = is_array( $identities ) && isset( $identities[ $mode ] ) && is_array( $identities[ $mode ] )
				? $identities[ $mode ]
				: array();
			$expected_identity = array(
				'key_source'      => $source,
				'key_fingerprint' => hash( 'sha256', $secret_key ),
				'account_id'      => $account_id,
				'name'            => $detection['name'],
				'email'           => $detection['email'],
			);
			$stored_identity   = array(
				'key_source'      => isset( $stored['key_source'] ) ? (string) $stored['key_source'] : '',
				'key_fingerprint' => isset( $stored['key_fingerprint'] ) ? (string) $stored['key_fingerprint'] : '',
				'account_id'      => isset( $stored['account_id'] ) ? (string) $stored['account_id'] : '',
				'name'            => isset( $stored['name'] ) ? (string) $stored['name'] : '',
				'email'           => isset( $stored['email'] ) ? (string) $stored['email'] : '',
			);
			if (
				$stored_identity === $expected_identity
				&& (string) get_option( 'spp_platform_account_id', '' ) === $account_id
				&& (string) get_option( 'spp_platform_account_name', '' ) === $detection['name']
				&& (string) get_option( 'spp_platform_account_email', '' ) === $detection['email']
				&& (string) get_option( 'spp_platform_confirmed_mode', '' ) === $mode
			) {
				return true;
			}
		} catch ( \Throwable $exception ) {
			$rollback_confirmed = $restore_snapshots();
			return false;
		}

		$rollback_confirmed = $restore_snapshots();
		return false;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_store_verified_integration_identity' ) ) {
	/**
	 * Persist a verified PP/FluentCart identity without replacing the WC mode identity.
	 *
	 * The evaluator stores only a one-way key fingerprint. This wrapper snapshots
	 * the shared identity option and restores it exactly after any failed write or
	 * readback so a rejected save cannot discard the prior integration identity.
	 *
	 * @since 3.8.2
	 * @param string              $gateway_id        Gateway adapter id.
	 * @param string              $source            Exact key option name.
	 * @param string              $secret_key        Exact verified key; never persisted raw here.
	 * @param array<string,mixed> $verification      PlatformKeyValidator result.
	 * @param bool|null           $rollback_confirmed Receives whether a failed write was exactly restored.
	 * @return bool True only after exact integration-identity readback.
	 */
	function spp_store_verified_integration_identity(
		$gateway_id,
		$source,
		$secret_key,
		array $verification,
		&$rollback_confirmed = null
	) {
		$rollback_confirmed = true;
		$gateway_id         = is_string( $gateway_id ) ? trim( $gateway_id ) : '';
		$source             = is_string( $source ) ? trim( $source ) : '';
		$secret_key         = is_string( $secret_key ) ? trim( $secret_key ) : '';
		$mode               = isset( $verification['mode'] ) ? (string) $verification['mode'] : '';
		$account_id         = isset( $verification['account_id'] ) ? trim( (string) $verification['account_id'] ) : '';
		$sources            = array(
			'wc_stripe_payment_plugins' => array(
				'test' => 'spp_pp_stripe_test_secret_key',
				'live' => 'spp_pp_stripe_live_secret_key',
			),
			'fluentcart_stripe'         => array(
				'test' => 'spp_fc_stripe_test_secret_key',
				'live' => 'spp_fc_stripe_live_secret_key',
			),
		);
		if (
			empty( $verification['ok'] )
			|| ! isset( $sources[ $gateway_id ][ $mode ] )
			|| $sources[ $gateway_id ][ $mode ] !== $source
			|| '' === $secret_key
			|| '' === $account_id
			|| ! class_exists( '\SplitPay\Core\ReadinessEvaluator' )
		) {
			return false;
		}
		if ( ! spp_platform_state_lock_acquire() ) {
			return false;
		}
		try {
			return spp_store_verified_integration_identity_locked(
				$gateway_id,
				$source,
				$secret_key,
				$verification,
				$rollback_confirmed
			);
		} finally {
			spp_platform_state_lock_release();
		}
	}

	/**
	 * Persist integration identity while the caller owns the platform-state lock.
	 *
	 * @since 3.8.2
	 * @param string              $gateway_id        Gateway adapter id.
	 * @param string              $source            Verified key option.
	 * @param string              $secret_key        Verified key.
	 * @param array<string,mixed> $verification      PlatformKeyValidator result.
	 * @param bool|null           $rollback_confirmed Receives exact rollback status.
	 * @return bool
	 */
	function spp_store_verified_integration_identity_locked(
		$gateway_id,
		$source,
		$secret_key,
		array $verification,
		&$rollback_confirmed
	) {
		$mode        = (string) $verification['mode'];
		$account_id  = trim( (string) $verification['account_id'] );
		$option_name = 'spp_platform_identities_by_mode';
		$snapshot    = spp_fresh_option_snapshot( $option_name );
		$old_raw     = $snapshot[0];
		$old_exists  = $snapshot[1];
		$detection   = array(
			'ok'                 => true,
			'can_list_connected' => true,
			'mode'               => $mode,
			'account_id'         => $account_id,
			'name'               => isset( $verification['name'] ) ? (string) $verification['name'] : '',
			'email'              => isset( $verification['email'] ) ? (string) $verification['email'] : '',
		);

		try {
			if (
				\SplitPay\Core\ReadinessEvaluator::storeIntegrationIdentity(
					$gateway_id,
					$mode,
					$source,
					$secret_key,
					$detection
				)
			) {
				return true;
			}
		} catch ( \Throwable $exception ) {
			$rollback_confirmed = spp_restore_option_snapshot( $option_name, $old_raw, $old_exists );
			return false;
		}

		$rollback_confirmed = spp_restore_option_snapshot( $option_name, $old_raw, $old_exists );
		return false;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_verify_secret_key_for_option' ) ) {
	/**
	 * Verify a secret key before the Settings API may persist it.
	 *
	 * An empty field means "leave the saved key alone". A typed key must pass the
	 * same read-only platform identity probe as the Integrations AJAX save path.
	 * On any rejection the previous option value is returned unchanged.
	 *
	 * @since 3.8.2
	 * @param mixed  $value       Submitted value.
	 * @param string $expected    'test' or 'live'.
	 * @param string $option_name Option being sanitized.
	 * @return mixed Exact previous value on a no-op or rejection; verified string on success.
	 */
	function spp_verify_secret_key_for_option( $value, $expected, $option_name ) {
		// WordPress sanitizes a first-time option twice: update_option() sanitizes,
		// then delegates to add_option(), which sanitizes again. Reuse the verified
		// in-request decision without another provider call or cleanup listener.
		// Store only a one-way digest; the submitted secret never enters globals.
		$value      = trim( sanitize_text_field( is_string( $value ) ? $value : '' ) );
		$value_hash = hash( 'sha256', $value );
		$pending    = isset( $GLOBALS['spp_key_save_pending'] )
			&& is_array( $GLOBALS['spp_key_save_pending'] )
			&& isset( $GLOBALS['spp_key_save_pending'][ $option_name ] )
			? (string) $GLOBALS['spp_key_save_pending'][ $option_name ]
			: '';
		if ( '' !== $pending && hash_equals( $pending, $value_hash ) ) {
			return $value;
		}

		$missing    = new \stdClass();
		$snapshot   = spp_fresh_option_snapshot( $option_name );
		$old_raw    = $snapshot[0];
		$old_exists = $snapshot[1];
		$old_return = $old_exists ? $old_raw : false;

		// Secret fields render blank. Leaving one blank is a no-op, not a request
		// to erase an already-working platform key.
		if ( '' === $value ) {
			spp_guard_outer_option_update( $option_name );
			return $old_return;
		}

		try {
			$verification = \SplitPay\Core\PlatformKeyValidator::verify( $value, $expected );
		} catch ( \Throwable $exception ) {
			$verification = array(
				'ok'   => false,
				'code' => 'unverifiable',
			);
		}
		if ( empty( $verification['ok'] ) ) {
			// 3.8.8: one plain-words message per failure reason, shared with the
			// Integrations AJAX save (BSD_SCA::save_gateway_key).
			$message = \SplitPay\Core\PlatformKeyValidator::message( $verification, $expected );
			add_settings_error(
				'spp_stripe_configuration_options',
				'spp_unverified_secret_key_' . $expected,
				$message,
				'error'
			);
			spp_guard_outer_option_update( $option_name );
			return $old_return;
		}

		// Provider verification is read-only and deliberately happens before the
		// bounded database lock. Re-read the option only after acquiring the lock.
		if ( ! spp_platform_state_lock_acquire() ) {
			add_settings_error(
				'spp_stripe_configuration_options',
				'spp_platform_state_busy',
				spp_platform_state_busy_message(),
				'error'
			);
			spp_guard_outer_option_update( $option_name );
			$current_snapshot = spp_fresh_option_snapshot( $option_name );
			return $current_snapshot[1] ? $current_snapshot[0] : false;
		}
		$locked_snapshot = spp_fresh_option_snapshot( $option_name );
		$old_raw         = $locked_snapshot[0];
		$old_exists      = $locked_snapshot[1];
		$old_return      = $old_exists ? $old_raw : false;

		// A verified unchanged key is a successful no-op and must not clear caches.
		if ( is_string( $old_raw ) && hash_equals( $old_raw, $value ) ) {
			$identity_rollback = true;
			if ( ! spp_store_verified_platform_identity( $verification, $identity_rollback, $option_name, $value ) ) {
				add_settings_error(
					'spp_stripe_configuration_options',
					$identity_rollback ? 'spp_platform_identity_save_failed' : 'spp_platform_identity_rollback_unconfirmed',
					$identity_rollback
						? __( 'The key was verified, but its platform identity could not be saved safely. The previous identity was kept.', 'bsd-woo-stripe-connect-split-pay' )
						: __( 'The key could not be saved safely, and storage could not confirm restoration. Account data or caches may have changed; verify the saved key before retrying.', 'bsd-woo-stripe-connect-split-pay' ),
					'error'
				);
			}
			spp_guard_outer_option_update( $option_name );
			return $old_return;
		}

		// Write synchronously while the sanitizer is active. The digest makes the
		// nested sanitize pass a no-op, and the outer Settings API write then sees
		// the exact value already stored. This also detects a storage failure that
		// emits neither updated_option nor added_option.
		if ( ! isset( $GLOBALS['spp_key_save_pending'] ) || ! is_array( $GLOBALS['spp_key_save_pending'] ) ) {
			$GLOBALS['spp_key_save_pending'] = array();
		}
		$GLOBALS['spp_key_save_pending'][ $option_name ] = $value_hash;
		spp_key_save_guard_begin();
		$accepted                    = false;
		$saved                       = false;
		$cleanup_ok                  = false;
		$identity_ok                 = false;
		$restored                    = false;
		$state_restored              = true;
		$cleanup_snapshot            = null;
		$rollback_expected           = $value;
		$rollback_expected_is_stored = false;
		$failure_code                = 'spp_secret_key_readback_failed';
		$failure_message             = __( 'The key could not be saved safely. The previous key was restored and verified.', 'bsd-woo-stripe-connect-split-pay' );
		$sanitize_callback           = ( false !== strpos( $option_name, '_test_' ) )
			? __NAMESPACE__ . '\spp_sanitize_test_secret_key'
			: __NAMESPACE__ . '\spp_sanitize_live_secret_key';
		try {
			update_option( $option_name, $value );
			$stored_snapshot              = spp_fresh_option_snapshot( $option_name );
			$stored_raw                   = $stored_snapshot[1] ? $stored_snapshot[0] : $missing;
			$rollback_target              = spp_key_rollback_expected( $option_name, $value );
			$rollback_expected            = $rollback_target[0];
			$rollback_expected_is_stored  = $rollback_target[1];
			$saved                        = is_string( $stored_raw ) && hash_equals( $value, $stored_raw );
			if ( $saved ) {
				$cleanup_ok = spp_cleanup_after_platform_key_change_with_context(
					$option_name,
					$cleanup_snapshot,
					isset( $verification['account_id'] ) ? (string) $verification['account_id'] : ''
				);
				if ( ! $cleanup_ok ) {
					$failure_code    = 'spp_secret_key_cleanup_failed';
					$failure_message = __( 'The key was verified, but old connected-account state could not be cleared safely. The previous key was restored.', 'bsd-woo-stripe-connect-split-pay' );
					$state_restored  = ! is_array( $cleanup_snapshot )
						|| empty( $cleanup_snapshot['mutated'] )
						|| true === ( $cleanup_snapshot['restore_ok'] ?? false );
				} else {
					$identity_rollback = true;
					$identity_ok       = spp_store_verified_platform_identity( $verification, $identity_rollback, $option_name, $value );
					if ( ! $identity_ok ) {
						$failure_code     = 'spp_platform_identity_save_failed';
						$failure_message  = __( 'The key was verified, but its platform identity could not be saved safely. The previous key and identity were restored.', 'bsd-woo-stripe-connect-split-pay' );
						$cleanup_restored = is_array( $cleanup_snapshot )
							&& spp_restore_platform_key_cleanup_state( $cleanup_snapshot );
						$state_restored   = $identity_rollback && $cleanup_restored;
					}
				}
			}
			$accepted = $saved && $cleanup_ok && $identity_ok;
			if ( ! $accepted ) {
				$restored = spp_restore_option_snapshot(
					$option_name,
					$old_raw,
					$old_exists,
					$sanitize_callback,
					$rollback_expected,
					true,
					$rollback_expected_is_stored
				);
			}
		} catch ( \Throwable $exception ) {
			if ( is_array( $cleanup_snapshot ) && ! empty( $cleanup_snapshot['mutated'] ) ) {
				$state_restored = spp_restore_platform_key_cleanup_state( $cleanup_snapshot );
			}
			$restored = spp_restore_option_snapshot(
				$option_name,
				$old_raw,
				$old_exists,
				$sanitize_callback,
				$rollback_expected,
				true,
				$rollback_expected_is_stored
			);
		} finally {
			unset( $GLOBALS['spp_key_save_pending'][ $option_name ] );
			if ( empty( $GLOBALS['spp_key_save_pending'] ) ) {
				unset( $GLOBALS['spp_key_save_pending'] );
			}
			spp_key_save_guard_end();
		}

		// The lock remains held until WordPress finishes its surrounding
		// update_option() call; the one-shot filter makes that outer write a no-op.
		spp_guard_outer_option_update( $option_name );
		if ( ! $accepted ) {
			add_settings_error(
				'spp_stripe_configuration_options',
				( $restored && $state_restored ) ? $failure_code : 'spp_secret_key_rollback_unconfirmed',
				( $restored && $state_restored )
					? $failure_message
					: __( 'The key could not be saved safely, and storage could not confirm restoration. Account data or caches may have changed; verify the saved key before retrying.', 'bsd-woo-stripe-connect-split-pay' ),
				'error'
			);
			return $old_return;
		}

		spp_finalize_external_platform_key_transients( $cleanup_snapshot );
		return $value;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_capture_platform_key_cleanup_state' ) ) {
	/**
	 * Snapshot every row and cache value that a changed-key cleanup may mutate.
	 *
	 * @since 3.8.2
	 * @param string $option_name Key option that changed.
	 * @return array<string,mixed>|false
	 */
	function spp_capture_platform_key_cleanup_state( $option_name ) {
		global $wpdb;
		$table    = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$all_rows = $wpdb->get_results( 'SELECT * FROM ' . $table, 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- exact current rows are required; constant identifier only.
		if ( ! is_array( $all_rows ) ) {
			return false;
		}

		$is_test       = false !== strpos( $option_name, '_test_' );
		$mode          = $is_test ? 'test' : 'live';
		$legacy_option = $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key';
		$rows          = array();
		$cleared_modes = array( $mode, '', 'unknown' );
		foreach ( $all_rows as $row ) {
			if ( ! is_array( $row ) ) {
				return false;
			}
			$row_mode = isset( $row['bsd_account_mode'] ) ? trim( (string) $row['bsd_account_mode'] ) : '';
			if ( in_array( $row_mode, $cleared_modes, true ) ) {
				$rows[] = $row;
			}
		}

		$option_names = array(
			'is_all_sca_fetched',
			'last_fetched_account',
			'spp_webhook_health_' . $mode,
			'spp_connect_user_mode_accounts',
			'spp_connect_link_minted',
			'spp_connect_identity_generation',
			'spp_strict_recipient_catalog_modes',
		);
		if ( $legacy_option !== $option_name ) {
			$option_names[] = $legacy_option;
		}

		$options    = array();
		$transients = array();
		foreach ( $option_names as $cache_option ) {
			$option_snapshot          = spp_fresh_option_snapshot( $cache_option );
			$options[ $cache_option ] = array(
				'exists' => $option_snapshot[1],
				'value'  => $option_snapshot[0],
			);
		}

		$external_object_cache = function_exists( 'wp_using_ext_object_cache' )
			&& wp_using_ext_object_cache();
		foreach ( array( 'spp_ifae_notice', 'spp_webhook_health_ttl_' . $mode ) as $transient ) {
			$value                    = get_transient( $transient );
			$value_name               = '_transient_' . $transient;
			$time_name                = '_transient_timeout_' . $transient;
			$raw_value                = $external_object_cache
				? array( null, false )
				: spp_fresh_option_snapshot( $value_name );
			$raw_time                 = $external_object_cache
				? array( null, false )
				: spp_fresh_option_snapshot( $time_name );
			$transients[ $transient ] = array(
				'exists'      => false !== $value,
				'value'       => $value,
				'external'    => $external_object_cache,
				'raw_value'   => array(
					'exists' => $raw_value[1],
					'value'  => $raw_value[0],
				),
				'raw_timeout' => array(
					'exists' => $raw_time[1],
					'value'  => $raw_time[0],
				),
			);
		}

		return array(
			'table'                 => $table,
			'mode'                  => $mode,
			'rows'                  => $rows,
			'options'               => $options,
			'transients'            => $transients,
			'external_object_cache' => $external_object_cache,
			'mutated'               => false,
			'restore_ok'            => null,
		);
	}

	/**
	 * Restore and verify a changed-key cleanup snapshot.
	 *
	 * @since 3.8.2
	 * @param array<string,mixed> $snapshot Cleanup snapshot.
	 * @return bool True only after rows, options and transient values match.
	 */
	function spp_restore_platform_key_cleanup_state( array $snapshot ) {
		global $wpdb;
		$ok    = true;
		$table = isset( $snapshot['table'] ) ? (string) $snapshot['table'] : '';
		$mode  = isset( $snapshot['mode'] ) ? (string) $snapshot['mode'] : '';
		$rows  = isset( $snapshot['rows'] ) && is_array( $snapshot['rows'] ) ? $snapshot['rows'] : array();

		$current_rows = '' !== $table && in_array( $mode, array( 'test', 'live' ), true )
			? $wpdb->get_results( 'SELECT * FROM ' . $table, 'ARRAY_A' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- exact current rows are required; constant identifier only.
			: null;
		if ( ! is_array( $current_rows ) ) {
			$ok = false;
		} else {
			$row_key = static function ( array $row ) {
				if ( isset( $row['bsd_sat_id'] ) && '' !== (string) $row['bsd_sat_id'] ) {
					return 'pk:' . (string) $row['bsd_sat_id'];
				}
				if ( isset( $row['bsd_account_id'] ) && '' !== (string) $row['bsd_account_id'] ) {
					return 'account:' . (string) $row['bsd_account_id'];
				}
				$normalized = $row;
				ksort( $normalized );
				return 'row:' . hash( 'sha256', serialize( $normalized ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- internal scalar DB snapshot comparison only.
			};
			$current_by_key = array();
			foreach ( $current_rows as $current_row ) {
				if ( ! is_array( $current_row ) ) {
					$ok = false;
					continue;
				}
				$current_by_key[ $row_key( $current_row ) ] = $current_row;
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					$ok = false;
					continue;
				}
				$key = $row_key( $row );
				if ( isset( $current_by_key[ $key ] ) ) {
					if ( $current_by_key[ $key ] !== $row ) {
						$ok = false;
					}
					continue;
				}
				if ( false === $wpdb->insert( $table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- exact missing snapshot rows must be restored without deleting concurrent rows.
					$ok = false;
					continue;
				}
				$current_by_key[ $key ] = $row;
			}
		}

		foreach ( (array) ( $snapshot['options'] ?? array() ) as $option_name => $option_snapshot ) {
			$exists = ! empty( $option_snapshot['exists'] );
			$value  = $option_snapshot['value'] ?? null;
			if ( ! spp_restore_option_snapshot( (string) $option_name, $value, $exists ) ) {
				$ok = false;
			}
		}

		foreach ( (array) ( $snapshot['transients'] ?? array() ) as $transient => $transient_snapshot ) {
			$exists = ! empty( $transient_snapshot['exists'] );
			$value  = $transient_snapshot['value'] ?? false;
			if ( ! empty( $snapshot['external_object_cache'] ) ) {
				$current_value = get_transient( (string) $transient );
				if ( $exists ? $current_value !== $value : false !== $current_value ) {
					$ok = false;
				}
				continue;
			}
			if ( $exists ) {
				$raw_timeout = $transient_snapshot['raw_timeout']['value'] ?? 0;
				$expiration  = is_numeric( $raw_timeout ) ? max( 0, (int) $raw_timeout - time() ) : 0;
				set_transient( (string) $transient, $value, $expiration );
			} else {
				delete_transient( (string) $transient );
			}

			if ( empty( $transient_snapshot['external'] ) ) {
				$raw_parts = array(
					'raw_value'   => '_transient_',
					'raw_timeout' => '_transient_timeout_',
				);
				foreach ( $raw_parts as $part => $prefix ) {
					$raw_snapshot = isset( $transient_snapshot[ $part ] ) && is_array( $transient_snapshot[ $part ] )
						? $transient_snapshot[ $part ]
						: array(
							'exists' => false,
							'value'  => null,
						);
					if (
						! spp_restore_option_snapshot(
							$prefix . $transient,
							$raw_snapshot['value'] ?? null,
							! empty( $raw_snapshot['exists'] )
						)
					) {
						$ok = false;
					}
				}
			}

			$restored_value = get_transient( (string) $transient );
			if ( $exists ? $restored_value !== $value : false !== $restored_value ) {
				$ok = false;
			}
		}

		$all_restored_rows = '' !== $table ? $wpdb->get_results( 'SELECT * FROM ' . $table, 'ARRAY_A' ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- exact restoration readback is required; constant identifier only.
		$restored_rows     = array();
		if ( ! is_array( $all_restored_rows ) ) {
			$restored_rows = null;
		} else {
			foreach ( $all_restored_rows as $row ) {
				if ( ! is_array( $row ) ) {
					$restored_rows = null;
					break;
				}
				$row_mode = isset( $row['bsd_account_mode'] ) ? trim( (string) $row['bsd_account_mode'] ) : '';
				if ( in_array( $row_mode, array( $mode, '', 'unknown' ), true ) ) {
					$restored_rows[] = $row;
				}
			}
		}
		$normalize_rows = static function ( $candidate_rows ) {
			if ( ! is_array( $candidate_rows ) ) {
				return null;
			}
			$normalized = array();
			foreach ( $candidate_rows as $row ) {
				if ( ! is_array( $row ) ) {
					return null;
				}
				ksort( $row );
				$normalized[] = serialize( $row ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- internal scalar DB snapshot comparison only.
			}
			sort( $normalized, SORT_STRING );
			return $normalized;
		};
		if ( $normalize_rows( $restored_rows ) !== $normalize_rows( $rows ) ) {
			$ok = false;
		}

		return $ok;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_invalidate_identity_for_platform_switch' ) ) {
	/**
	 * Invalidate site identities only when a verified key belongs to a different
	 * Stripe platform account, while preserving ordinary key rotation in place.
	 *
	 * The surrounding cleanup snapshot owns rollback. This helper therefore fails
	 * closed on malformed options or any incomplete readback and never attempts to
	 * infer vendor identity from email/name metadata.
	 *
	 * @since 3.8.4
	 */
	function spp_invalidate_identity_for_platform_switch( $mode, $new_platform_id, $gateway_id = '', $source = '' ) {
		$mode            = is_string( $mode ) ? trim( $mode ) : '';
		$new_platform_id = is_string( $new_platform_id ) ? trim( $new_platform_id ) : '';
		$gateway_id      = is_string( $gateway_id ) ? trim( $gateway_id ) : '';
		$source          = is_string( $source ) ? trim( $source ) : '';
		if ( ! in_array( $mode, array( 'test', 'live' ), true )
			|| ! preg_match( '/^acct_[A-Za-z0-9]+$/', $new_platform_id )
		) {
			return false;
		}

		$identity_snapshot = spp_fresh_option_snapshot( 'spp_platform_identities_by_mode' );
		$identities        = ! empty( $identity_snapshot[1] ) && is_array( $identity_snapshot[0] )
			? $identity_snapshot[0]
			: array();
		$old_platform_id   = isset( $identities[ $mode ] ) && is_array( $identities[ $mode ] )
			? trim( (string) ( $identities[ $mode ]['account_id'] ?? '' ) )
			: '';
		if ( $gateway_id !== '' ) {
			$integration_record = isset( $identities['integrations'][ $gateway_id ][ $mode ][ $source ] )
				&& is_array( $identities['integrations'][ $gateway_id ][ $mode ][ $source ] )
				? $identities['integrations'][ $gateway_id ][ $mode ][ $source ]
				: array();
			$integration_platform_id = trim( (string) ( $integration_record['account_id'] ?? '' ) );
			if ( $integration_platform_id !== '' ) {
				$old_platform_id = $integration_platform_id;
			}
		}
		if ( $old_platform_id === '' || hash_equals( $old_platform_id, $new_platform_id ) ) {
			return true;
		}

		$mapping_snapshot = spp_fresh_option_snapshot( 'spp_connect_user_mode_accounts' );
		$registry_snapshot = spp_fresh_option_snapshot( 'spp_connect_link_minted' );
		$strict_snapshot = spp_fresh_option_snapshot( 'spp_strict_recipient_catalog_modes' );
		if ( ( ! empty( $mapping_snapshot[1] ) && ! is_array( $mapping_snapshot[0] ) )
			|| ( ! empty( $registry_snapshot[1] ) && ! is_array( $registry_snapshot[0] ) )
			|| ( ! empty( $strict_snapshot[1] ) && ! is_array( $strict_snapshot[0] ) )
		) {
			return false;
		}
		$mappings = ! empty( $mapping_snapshot[1] ) ? $mapping_snapshot[0] : array();
		$registry = ! empty( $registry_snapshot[1] ) ? $registry_snapshot[0] : array();
		$strict   = ! empty( $strict_snapshot[1] ) ? $strict_snapshot[0] : array();

		foreach ( $mappings as $user_id => $row ) {
			if ( ! is_array( $row ) ) {
				return false;
			}
			unset( $row[ $mode ], $row[ 'onboarded_' . $mode ] );
			if ( empty( $row ) ) {
				unset( $mappings[ $user_id ] );
			} else {
				$mappings[ $user_id ] = $row;
			}
		}
		// Every explicit registry entry represents a Test/Live relation. Replacing
		// either platform generation invalidates the whole relation, in both directions.
		$registry        = array();
		$strict[ $mode ] = $new_platform_id;

		if ( ! class_exists( '\\SplitPay\\Core\\ConnectedAccounts' )
			|| ! \SplitPay\Core\ConnectedAccounts::beginIdentityMutation()
		) {
			return false;
		}
		update_option( 'spp_connect_user_mode_accounts', $mappings, false );
		update_option( 'spp_connect_link_minted', $registry, false );
		update_option( 'spp_strict_recipient_catalog_modes', $strict, false );

		$stored_mappings = spp_fresh_option_snapshot( 'spp_connect_user_mode_accounts' );
		$stored_registry = spp_fresh_option_snapshot( 'spp_connect_link_minted' );
		$stored_strict   = spp_fresh_option_snapshot( 'spp_strict_recipient_catalog_modes' );
		return ! empty( $stored_mappings[1] ) && $stored_mappings[0] === $mappings
			&& ! empty( $stored_registry[1] ) && $stored_registry[0] === $registry
			&& ! empty( $stored_strict[1] ) && $stored_strict[0] === $strict;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_cleanup_after_platform_key_change' ) ) {
	/**
	 * Clear only same-mode SPP key state after a verified changed-key readback.
	 *
	 * @since 3.8.2
	 * @param string                   $option_name Key option that changed.
	 * @param array<string,mixed>|null $snapshot    Captured state for caller rollback.
	 * @return bool True only when the account table and same-mode caches clear.
	 */
	function spp_cleanup_after_platform_key_change( $option_name, &$snapshot = null ) {
		return spp_cleanup_after_platform_key_change_with_context( $option_name, $snapshot );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_cleanup_after_platform_key_change_with_context' ) ) {
	/**
	 * Context-aware 3.8.4 platform-key cleanup.
	 *
	 * This additive entry point keeps spp_cleanup_after_platform_key_change() at
	 * its exact 3.8.3 signature for existing integrations and named arguments.
	 *
	 * @since 3.8.4
	 * @param string                   $option_name    Key option that changed.
	 * @param array<string,mixed>|null $snapshot       Captured state for caller rollback.
	 * @param string                   $new_platform_id Verified platform account id.
	 * @param string                   $gateway_id      Integration gateway id, when any.
	 * @param string                   $source          Credential source, when any.
	 * @return bool True only when cleanup and any required identity invalidation complete.
	 */
	function spp_cleanup_after_platform_key_change_with_context(
		$option_name,
		&$snapshot = null,
		$new_platform_id = '',
		$gateway_id = '',
		$source = ''
	) {
		$snapshot = spp_capture_platform_key_cleanup_state( $option_name );
		if ( false === $snapshot ) {
			return false;
		}

		$is_test       = false !== strpos( $option_name, '_test_' );
		$mode          = $is_test ? 'test' : 'live';
		$legacy_option = $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key';
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;

		$snapshot['mutated'] = true;
		foreach ( array( $mode, '', 'unknown' ) as $cleared_mode ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- selected-mode and unverified account caches must be invalidated after exact key readback.
			if ( false === $wpdb->delete( $table, array( 'bsd_account_mode' => $cleared_mode ), array( '%s' ) ) ) {
				$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
				return false;
			}
		}

		$missing = new \stdClass();
		$rows    = $wpdb->get_results( 'SELECT * FROM ' . $table, 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- exact selected-mode deletion readback is required; constant identifier only.
		if ( ! is_array( $rows ) ) {
			$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
			return false;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
				return false;
			}
			$row_mode = isset( $row['bsd_account_mode'] ) ? trim( (string) $row['bsd_account_mode'] ) : '';
			if ( in_array( $row_mode, array( $mode, '', 'unknown' ), true ) ) {
				$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
				return false;
			}
		}

		if ( $legacy_option !== $option_name ) {
			delete_option( $legacy_option );
			if ( get_option( $legacy_option, $missing ) !== $missing ) {
				$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
				return false;
			}
		}

		delete_option( 'is_all_sca_fetched' );
		if ( get_option( 'is_all_sca_fetched', $missing ) !== $missing ) {
			$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
			return false;
		}
		delete_option( 'last_fetched_account' );
		if ( get_option( 'last_fetched_account', $missing ) !== $missing ) {
			$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
			return false;
		}

		$webhook_option = 'spp_webhook_health_' . $mode;
		delete_option( $webhook_option );
		if ( get_option( $webhook_option, $missing ) !== $missing ) {
			$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
			return false;
		}

		foreach ( array( 'spp_ifae_notice', 'spp_webhook_health_ttl_' . $mode ) as $transient ) {
			if ( ! empty( $snapshot['external_object_cache'] ) ) {
				continue;
			}
			delete_transient( $transient );
			if ( false !== get_transient( $transient ) ) {
				$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
				return false;
			}
		}
		// The legacy two-argument API never had verified platform identity context.
		// Preserve its exact cleanup behavior and invoke the new identity boundary
		// only for the context-aware 3.8.4 entry point.
		if ( trim( (string) $new_platform_id ) === '' ) {
			return true;
		}
		if ( ! spp_invalidate_identity_for_platform_switch( $mode, $new_platform_id, $gateway_id, $source ) ) {
			$snapshot['restore_ok'] = spp_restore_platform_key_cleanup_state( $snapshot );
			return false;
		}
		return true;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_finalize_external_platform_key_transients' ) ) {
	/**
	 * Clear external-cache transients only after the key transaction commits.
	 *
	 * WordPress exposes no portable way to read an external object-cache TTL.
	 * Deferring deletion means every failure path leaves the original value and
	 * expiration untouched; a successful key change can safely discard both.
	 *
	 * @since 3.8.2
	 * @param array<string,mixed>|null $snapshot Cleanup snapshot.
	 * @return void
	 */
	function spp_finalize_external_platform_key_transients( $snapshot ) {
		if (
			! is_array( $snapshot )
			|| empty( $snapshot['external_object_cache'] )
			|| ! isset( $snapshot['mode'] )
			|| ! in_array( $snapshot['mode'], array( 'test', 'live' ), true )
		) {
			return;
		}
		foreach ( array( 'spp_ifae_notice', 'spp_webhook_health_ttl_' . $snapshot['mode'] ) as $transient ) {
			delete_transient( $transient );
		}
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_test_publishable_key' ) ) {
	/**
	 * Sanitize callback for the TEST publishable key field: base validation + reject a live key.
	 *
	 * @since 3.7.5
	 * @param string $value Submitted key.
	 * @return string Sanitized key, or the previously-saved key on mode mismatch.
	 */
	function spp_sanitize_test_publishable_key( $value ) {
		return spp_enforce_key_mode( spp_sanitize_publishable_key( $value, 'stripe_test_api_public_key' ), 'test', 'publishable', 'stripe_test_api_public_key' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_live_publishable_key' ) ) {
	/**
	 * Sanitize callback for the LIVE publishable key field: base validation + reject a test key.
	 *
	 * @since 3.7.5
	 * @param string $value Submitted key.
	 * @return string Sanitized key, or the previously-saved key on mode mismatch.
	 */
	function spp_sanitize_live_publishable_key( $value ) {
		return spp_enforce_key_mode( spp_sanitize_publishable_key( $value, 'stripe_api_public_key' ), 'live', 'publishable', 'stripe_api_public_key' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_fee_routing' ) ) {
	/**
	 * Sanitize native WooCommerce order-fee routing rows.
	 *
	 * @since 3.8.2
	 * @param mixed $value Submitted row array.
	 * @return mixed Sanitized rows, or the exact previous value on rejection/omission.
	 */
	function spp_sanitize_fee_routing( $value ) {
		$existing_rules = get_option( 'spp_fee_routing', array() );
		$rendered       = isset( $_POST['spp_fee_routing_rendered'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['spp_fee_routing_rendered'] ) );
		if ( ! $rendered ) {
			return $existing_rules;
		}
		if ( ! is_array( $value ) ) {
			// The card was rendered but contains no named rows: an intentional clear.
			return array();
		}
		$value = wp_unslash( $value );

		$normalize_row = static function ( $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
			$fee_name = isset( $row['fee_name'] ) ? sanitize_text_field( $row['fee_name'] ) : '';
			$account  = isset( $row['account'] ) ? sanitize_text_field( $row['account'] ) : '';
			$percent  = ( isset( $row['percent'] ) && $row['percent'] !== '' ) ? (float) $row['percent'] : 100.0;
			if ( $fee_name === '' || $account === '' || $percent <= 0 ) {
				return null;
			}
			return array(
				'fee_name' => $fee_name,
				'account'  => $account,
				'percent'  => min( 100.0, $percent ),
			);
		};

		$existing_route_counts = array();
		foreach ( is_array( $existing_rules ) ? $existing_rules : array() as $existing_row ) {
			if ( ! is_array( $existing_row ) ) {
				continue;
			}
			$existing_account = trim( (string) ( $existing_row['account'] ?? '' ) );
			if ( $existing_account !== '' ) {
				$existing_route_counts[ $existing_account ] = ( $existing_route_counts[ $existing_account ] ?? 0 ) + 1;
			}
		}
		$mode = function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' )
			? spp_universal_display_mode()
			: (
				class_exists( '\SplitPay\Core\TransferLogger' )
					? \SplitPay\Core\TransferLogger::resolveStripeMode()
					: 'test'
			);

		$clean = array();
		foreach ( $value as $row ) {
			$row = $normalize_row( $row );
			if ( null === $row ) {
				continue;
			}
			$route_key         = $row['account'];
			$is_existing_route = ( $existing_route_counts[ $route_key ] ?? 0 ) > 0;
			if ( $is_existing_route ) {
				$existing_route_counts[ $route_key ]--;
			}
			if (
				! $is_existing_route
				&& class_exists( '\SplitPay\Core\ReadinessEvaluator' )
				&& \SplitPay\Core\ReadinessEvaluator::isNewInactiveRecipient(
					$row['account'],
					'',
					$mode
				)
			) {
				add_settings_error(
					'bsd_scsp_options_main',
					'spp_inactive_fee_recipient_' . md5( $row['account'] ),
					sprintf(
						/* translators: %s: Stripe connected-account id. */
						__( 'Split Pay did not save these fee-routing changes because %s has an inactive transfers capability. The previously saved rules were kept unchanged.', 'bsd-woo-stripe-connect-split-pay' ),
						$row['account']
					),
					'error'
				);
				return $existing_rules;
			}
			$clean[] = $row;
		}
		return $clean;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_sanitize_field_routing' ) ) {
	/**
	 * Sanitize the field-value → connected-account routing card (sc-6999, PRO).
	 *
	 * Option shape: array{enabled:'0'|'1', field_label:string,
	 * rules:array<int,array{match:string,account:string}>}.
	 *
	 * Save model mirrors spp_sanitize_fee_routing: without the rendered sentinel
	 * (free build, lapsed license, another settings screen, partial POST) the
	 * EXACT saved option is preserved, so no save outside the fully-entitled card
	 * can change or clear routing. Duplicate match rows are kept as entered; the
	 * runtime lookup applies first-normalized-duplicate-wins deterministically.
	 *
	 * @since 3.8.2
	 * @param mixed $value Submitted card array.
	 * @return mixed Sanitized card, or the exact previous value on rejection/omission.
	 */
	function spp_sanitize_field_routing( $value ) {
		$existing = get_option( 'spp_field_routing', array() );
		$rendered = isset( $_POST['spp_field_routing_rendered'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['spp_field_routing_rendered'] ) );
		if ( ! $rendered ) {
			return $existing;
		}
		if ( ! is_array( $value ) ) {
			// A rendered card ALWAYS posts at least its field_label input, so a
			// non-array here is a malformed submission — exact no-op, never a clear.
			return $existing;
		}
		$value = wp_unslash( $value );

		$enabled     = ( isset( $value['enabled'] ) && '1' === (string) $value['enabled'] ) ? '1' : '0';
		$field_label = ( isset( $value['field_label'] ) && is_scalar( $value['field_label'] ) )
			? sanitize_text_field( (string) $value['field_label'] )
			: '';

		// Existing recipients keep their save eligibility even when now inactive —
		// only a NEWLY introduced, definitively-inactive recipient rejects the save.
		$existing_route_counts = array();
		$existing_rules        = ( is_array( $existing ) && isset( $existing['rules'] ) && is_array( $existing['rules'] ) )
			? $existing['rules']
			: array();
		foreach ( $existing_rules as $existing_row ) {
			if ( ! is_array( $existing_row ) ) {
				continue;
			}
			$existing_account = trim( (string) ( $existing_row['account'] ?? '' ) );
			if ( $existing_account !== '' ) {
				$existing_route_counts[ $existing_account ] = ( $existing_route_counts[ $existing_account ] ?? 0 ) + 1;
			}
		}
		$mode = function_exists( __NAMESPACE__ . '\\spp_universal_display_mode' )
			? spp_universal_display_mode()
			: (
				class_exists( '\SplitPay\Core\TransferLogger' )
					? \SplitPay\Core\TransferLogger::resolveStripeMode()
					: 'test'
			);

		$clean = array();
		$rows  = ( isset( $value['rules'] ) && is_array( $value['rules'] ) ) ? $value['rules'] : array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$match   = ( isset( $row['match'] ) && is_scalar( $row['match'] ) ) ? sanitize_text_field( (string) $row['match'] ) : '';
			$account = ( isset( $row['account'] ) && is_scalar( $row['account'] ) ) ? sanitize_text_field( (string) $row['account'] ) : '';
			if ( $match === '' || $account === '' ) {
				continue;
			}
			$is_existing_route = ( $existing_route_counts[ $account ] ?? 0 ) > 0;
			if ( $is_existing_route ) {
				$existing_route_counts[ $account ]--;
			}
			if (
				! $is_existing_route
				&& class_exists( '\SplitPay\Core\ReadinessEvaluator' )
				&& \SplitPay\Core\ReadinessEvaluator::isNewInactiveRecipient( $account, '', $mode )
			) {
				add_settings_error(
					'bsd_scsp_options_main',
					'spp_inactive_field_recipient_' . md5( $account ),
					sprintf(
						/* translators: %s: Stripe connected-account id. */
						__( 'Split Pay did not save these field-routing changes because %s has an inactive transfers capability. The previously saved rules were kept unchanged.', 'bsd-woo-stripe-connect-split-pay' ),
						$account
					),
					'error'
				);
				return $existing;
			}
			$clean[] = array(
				'match'   => $match,
				'account' => $account,
			);
		}

		return array(
			'enabled'     => $enabled,
			'field_label' => $field_label,
			'rules'       => $clean,
		);
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_settings_int_sanitize' ) ) {
	function bsd_scsp_settings_int_sanitize( $input ) {
		if ( is_array( $input ) ) {
			$input['quantity'] = absint( $input['quantity'] );

			if ( $input['quantity'] > 100 ) {
				$input['quantity'] = 100;
			}
		} else {
			$input = floatval( $input );

			if ( $input > 100 ) {
				$input = 100;
			}
		}

		return $input;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_split_pct' ) ) {
	/**
	 * Sanitize the vendor-share percentage for auto-created products
	 * (3.8.0): a float in (0, 100]; anything else falls back to the
	 * previously-saved value (or the default 85).
	 *
	 * @param mixed $value Raw POSTed value.
	 * @return string Canonical percentage string.
	 */
	function spp_sanitize_split_pct( $value ): string {
		$pct = is_numeric( $value ) ? (float) $value : 0.0;
		if ( $pct > 0 && $pct <= 100 ) {
			return (string) $pct;
		}
		return (string) get_option( 'spp_vendor_product_split_pct', '85' );
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_disconnect_behavior' ) ) {
	/**
	 * Sanitize the disconnect behavior for auto-created vendor products
	 * (3.8.0): 'keep' (default) or 'draft'.
	 *
	 * @param mixed $value Raw POSTed value.
	 * @return string 'keep'|'draft'.
	 */
	function spp_sanitize_disconnect_behavior( $value ): string {
		return in_array( $value, array( 'keep', 'draft' ), true ) ? $value : 'keep';
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_account_type' ) ) {
	/**
	 * Sanitize the vendor connected-account type (3.8.1): 'standard' (default) or
	 * 'express'. Any other value falls back to 'standard' so a malformed POST can
	 * never pass an invalid `type` to Stripe's accounts->create().
	 *
	 * @param mixed $value Raw POSTed value.
	 * @return string 'standard'|'express'.
	 */
	function spp_sanitize_account_type( $value ): string {
		return in_array( $value, array( 'standard', 'express' ), true ) ? $value : 'standard';
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_bool_string' ) ) {
	/**
	 * Normalise a boolean-shaped form value to the literal strings '0' or '1'.
	 *
	 * Used by the spp_uninstall_remove_all_data option (3.7.5). Accepting
	 * '1'/'on'/'true'/true → '1', everything else → '0'. The destructive
	 * uninstall.php branch tests `=== '1'` to decide whether to drop the
	 * custom tables, so the canonical-form requirement is enforced here at
	 * the sanitize-callback layer.
	 *
	 * @param mixed $value Raw POSTed value from the settings form.
	 * @return string Literal '0' or '1'.
	 */
	function spp_sanitize_bool_string( $value ): string {
		if ( true === $value || 1 === $value || '1' === $value || 'on' === $value || 'true' === $value || 'yes' === $value ) {
			return '1';
		}
		return '0';
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_marketplace_settings' ) ) {
	/**
	 * Sanitize the shared spp_marketplace_settings option (3.8.0): an array of
	 * sanitize_key'd sub-keys → text values. The AJAX handler enforces the
	 * per-key type/choice rules; this is the options-layer safety net.
	 *
	 * @param mixed $value
	 * @return array
	 */
	function spp_sanitize_marketplace_settings( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ sanitize_key( $k ) ] = sanitize_text_field( (string) $v );
		}
		return $out;
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_sanitize_plan_overrides' ) ) {
	/**
	 * Sanitize spp_wcfm_plan_transfer_overrides (3.8.0): plan post id → a transfer
	 * % string in [0,100]. Invalid / out-of-range / empty entries are dropped.
	 *
	 * @param mixed $value
	 * @return array
	 */
	function spp_sanitize_plan_overrides( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $planId => $pct ) {
			$planId = (int) $planId;
			if ( $planId <= 0 || $pct === '' ) {
				continue;
			}
			$p = (float) $pct;
			if ( $p < 0 || $p > 100 ) {
				continue;
			}
			$out[ $planId ] = (string) $p;
		}
		return $out;
	}
}
