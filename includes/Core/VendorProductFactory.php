<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Auto vendor product factory (3.8.0, sc-7200).
 *
 * When a vendor completes Stripe Connect onboarding this factory creates
 * ONE WooCommerce product for them — virtual, hidden from the catalog,
 * sold individually — and assigns their connected account to it at the
 * configured vendor-share percentage via the same product meta the manual
 * product tab writes (WCProductAdapter::saveProductSplitPaySettings()).
 *
 * If a supported "name your price" plugin is active, its enable-meta is
 * stamped on the product so payers can enter any amount. The split math
 * needs no NYP-specific handling: since 3.7.3 the engine reads the order
 * line-item subtotal, which already reflects the customer-chosen price.
 *
 * Idempotency: on a single-site install the created product id is stored per
 * Stripe mode in user meta (`spp_vendor_product_id_test` / `..._live`) and a
 * reverse marker (`_spp_vendor_user_id`, `_spp_vendor_mode`) is stored on the
 * product. WordPress user meta is network-global, so multisite installs use
 * only the current-blog product markers. Re-running onboarding updates the
 * existing product instead of creating a second one, and recreates it only
 * if the stored product was deleted.
 *
 * @since 3.8.0
 */
class VendorProductFactory {

	/** User-meta key prefix; suffixed with the Stripe mode (test|live). */
	private const USER_META_PRODUCT_ID = 'spp_vendor_product_id_';

	/** Product marker meta (reverse lookup + audit trail). */
	private const PRODUCT_META_USER = '_spp_vendor_user_id';
	private const PRODUCT_META_MODE = '_spp_vendor_mode';
	private const PRODUCT_META_AUTO = '_spp_auto_created';

	/**
	 * `spp_vendor_onboarding_completed` listener.
	 *
	 * @param int    $user_id    Vendor's WP user id.
	 * @param string $account_id Stripe connected account id (acct_...).
	 * @param string $mode       'test' or 'live'.
	 */
	public static function handleOnboardingCompleted( $user_id, $account_id, $mode ): void {
		if ( ! VendorAutomation::isAutoProductEnabled() ) {
			return;
		}
		self::createOrUpdateForVendor( (int) $user_id, (string) $account_id, (string) $mode );
	}

	/**
	 * Create the vendor's product, or update the existing one (re-onboard /
	 * reconnect). Returns the product id, or 0 on failure.
	 */
	public static function createOrUpdateForVendor( int $user_id, string $account_id, string $mode ): int {
		if ( $user_id <= 0 || $account_id === '' || ! class_exists( '\WC_Product_Simple' ) ) {
			return 0;
		}
		$mode = ( $mode === 'test' ) ? 'test' : 'live';

		$product_id = self::findExistingProductId( $user_id, $mode );

		if ( $product_id > 0 ) {
			$identity_guard = self::reconnectIdentityGuard( $product_id, $account_id, $mode );
			if ( ! is_array( $identity_guard ) ) {
				return 0;
			}
			// Re-onboard / reconnect: refresh the account assignment, and
			// republish if a previous disconnect drafted the product. Keep both
			// actions inside the same product critical section so a concurrent
			// disconnect cannot remove the recipient between assignment and publish.
			$acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire';
			$release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_release';
			if ( ! function_exists( $acquire ) || ! function_exists( $release ) || ! $acquire() ) {
				return 0;
			}
			try {
				if ( ! self::assignSplit( $product_id, $account_id, $identity_guard ) ) {
					return 0;
				}
				$post = get_post( $product_id );
				if ( ! $post ) {
					return 0;
				}
				if ( 'publish' !== $post->post_status ) {
					$updated = wp_update_post(
						[
							'ID'          => $product_id,
							'post_status' => 'publish',
						]
					);
					if ( ! $updated || ( function_exists( 'is_wp_error' ) && is_wp_error( $updated ) ) ) {
						return 0;
					}
					$post = get_post( $product_id );
					if ( ! $post || 'publish' !== $post->post_status ) {
						return 0;
					}
				}
			} finally {
				$release();
			}
		} else {
			$acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire';
			$release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_release';
			if ( ! function_exists( $acquire ) || ! function_exists( $release ) || ! $acquire() ) {
				return 0;
			}
			try {
				$final_status = 'publish';
				$product_id   = self::createProduct( $user_id, $mode, $final_status );
				if ( $product_id <= 0 ) {
					return 0;
				}
				self::applyNameYourPrice( $product_id );
				if ( ! self::assignSplit( $product_id, $account_id ) ) {
					// createProduct() intentionally keeps the page drafted until its
					// recipient assignment has been proved complete.
					return 0;
				}
				if ( 'draft' !== $final_status ) {
					$updated = wp_update_post(
						[
							'ID'          => $product_id,
							'post_status' => $final_status,
						]
					);
					if ( ! $updated || ( function_exists( 'is_wp_error' ) && is_wp_error( $updated ) ) ) {
						return 0;
					}
					$post = get_post( $product_id );
					if ( ! $post || $final_status !== (string) $post->post_status ) {
						return 0;
					}
				}
			} finally {
				$release();
			}
		}

		// User meta is network-global. A numeric post id from another subsite can
		// identify an unrelated current-blog product, so retain this legacy cache
		// only for single-site installs. Product-side markers are site-scoped.
		if ( ! self::networkMultisite() ) {
			update_user_meta( $user_id, self::USER_META_PRODUCT_ID . $mode, $product_id );
		}

		/**
		 * Fires after the vendor's auto product has been created or updated
		 * and assigned to their connected account.
		 *
		 * @since 3.8.0
		 *
		 * @param int    $product_id Product id.
		 * @param int    $user_id    Vendor user id.
		 * @param string $account_id Connected account id.
		 * @param string $mode       'test' or 'live'.
		 */
		do_action( 'spp_vendor_product_ready', $product_id, $user_id, $account_id, $mode );

		return $product_id;
	}

	/**
	 * `spp_vendor_disconnected` listener — unassign the vendor's account
	 * from their auto product (and optionally draft it) so payers can't
	 * keep paying a product whose transfers would fail.
	 *
	 * @param int    $user_id    Vendor's WP user id.
	 * @param string $account_id The account id that was disconnected.
	 */
	public static function handleVendorDisconnected( $user_id, $account_id ): void {
		self::handleVendorDisconnectedForMode( $user_id, $account_id, '' );
	}

	/**
	 * Mode-aware disconnect listener used by the 3.8.4 action binding.
	 *
	 * Kept separate from handleVendorDisconnected() so existing subclasses retain
	 * the exact public method contract shipped in 3.8.3.
	 *
	 * @param int    $user_id    Vendor's WP user id.
	 * @param string $account_id The account id that was disconnected.
	 * @param string $mode       Exact disconnected mode when known. Empty preserves
	 *                           the conservative legacy two-mode behavior.
	 */
	public static function handleVendorDisconnectedForMode( $user_id, $account_id, $mode = '' ): void {
		if ( ! VendorAutomation::isAutoProductEnabled() ) {
			return;
		}
		$user_id    = (int) $user_id;
		$account_id = (string) $account_id;
		$mode       = in_array( $mode, [ 'test', 'live' ], true ) ? (string) $mode : '';
		if ( $user_id <= 0 ) {
			return;
		}

		$behavior = VendorAutomation::getDisconnectBehavior();

		$modes = $mode !== '' ? [ $mode ] : [ 'test', 'live' ];
		foreach ( $modes as $product_mode ) {
			$product_id = self::findExistingProductId( $user_id, $product_mode );
			if ( $product_id <= 0 || ! get_post( $product_id ) ) {
				continue;
			}
			$acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire';
			$release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_release';
			$remove  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_remove_primary_recipient';
			if ( ! function_exists( $acquire ) || ! function_exists( $release ) || ! function_exists( $remove ) || ! $acquire() ) {
				continue;
			}
			try {
				if ( 'written' !== $remove( $product_id, $account_id ) ) {
					continue;
				}
				if ( 'draft' === $behavior ) {
					wp_update_post(
						[
							'ID'          => $product_id,
							'post_status' => 'draft',
						]
					);
				}
			} finally {
				$release();
			}
		}
	}

	/**
	 * The vendor's product id for a mode, validating that the stored post
	 * still exists and is a product. Single-site installs can use the legacy
	 * user-meta cache; multisite always uses a current-blog reverse lookup.
	 * Returns 0 when nothing usable exists.
	 */
	public static function findExistingProductId( int $user_id, string $mode ): int {
		$mode = $mode === 'test' ? 'test' : 'live';
		if ( ! self::networkMultisite() ) {
			$product_id = (int) get_user_meta( $user_id, self::USER_META_PRODUCT_ID . $mode, true );
			if ( $product_id > 0 ) {
				$post = get_post( $product_id );
				if ( $post && 'product' === $post->post_type && 'trash' !== $post->post_status ) {
					return $product_id;
				}
			}
		}

		// Backstop: reverse lookup by the product-side marker meta.
		$found = get_posts(
			[
				'post_type'      => 'product',
				'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::PRODUCT_META_USER,
						'value' => (string) $user_id,
					],
					[
						'key'   => self::PRODUCT_META_MODE,
						'value' => $mode,
					],
				],
			]
		);

		return ! empty( $found ) ? (int) $found[0] : 0;
	}

	/** WordPress user meta is shared by every site in a multisite network. */
	private static function networkMultisite(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                           */
	/* ------------------------------------------------------------------ */

	private static function createProduct( int $user_id, string $mode, string &$final_status = 'publish' ): int {
		$user         = get_userdata( $user_id );
		$display_name = ( $user && $user->display_name !== '' ) ? $user->display_name : sprintf( 'Vendor #%d', $user_id );

		$args = [
			/* translators: %s: vendor display name. */
			'title'             => sprintf( __( 'Send money to %s', 'bsd-woo-stripe-connect-split-pay' ), $display_name ),
			'status'            => 'publish',
			// Reachable via its URL / QR code but hidden from the shop catalog.
			'catalog_visibility' => 'hidden',
			// A money transfer ships nothing.
			'virtual'           => true,
			'sold_individually' => true,
			// Base price is a placeholder; with a name-your-price plugin the
			// customer-chosen amount overrides it (and the 3.7.3 line-subtotal
			// fix makes the split follow that amount).
			'price'             => '1.00',
		];

		/**
		 * Filter the auto vendor product arguments before creation.
		 *
		 * @since 3.8.0
		 *
		 * @param array  $args    title/status/catalog_visibility/virtual/sold_individually/price.
		 * @param int    $user_id Vendor user id.
		 * @param string $mode    'test' or 'live'.
		 */
		$args = apply_filters( 'spp_vendor_product_args', $args, $user_id, $mode );
		$final_status = isset( $args['status'] ) && is_scalar( $args['status'] )
			? (string) $args['status']
			: 'publish';

		try {
			$product = new \WC_Product_Simple();
			$product->set_name( (string) $args['title'] );
			// Never expose a payment page before its recipient tuple has been
			// written and read back. createOrUpdateForVendor() restores the exact
			// filtered status while holding the same product-settings lock.
			$product->set_status( 'draft' );
			$product->set_catalog_visibility( (string) $args['catalog_visibility'] );
			$product->set_virtual( (bool) $args['virtual'] );
			$product->set_sold_individually( (bool) $args['sold_individually'] );
			$product->set_regular_price( (string) $args['price'] );
			$product_id = $product->save();
		} catch ( \Exception $e ) {
			if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
				\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( '[Split Pay Vendor Product] create failed: ' . $e->getMessage() );
			}
			return 0;
		}

		if ( $product_id <= 0 ) {
			return 0;
		}

		update_post_meta( $product_id, self::PRODUCT_META_USER, (string) $user_id );
		update_post_meta( $product_id, self::PRODUCT_META_MODE, $mode );
		update_post_meta( $product_id, self::PRODUCT_META_AUTO, '1' );

		return $product_id;
	}

	/**
	 * Stamp "name your price" enable-meta for the detected NYP plugin.
	 *
	 * Detection is best-effort and the meta map is filterable via
	 * `spp_apply_nyp_meta` so sites can correct/extend it for their NYP
	 * plugin version without core changes.
	 */
	private static function applyNameYourPrice( int $product_id ): void {
		$detected = '';
		$nyp_meta = [];

		if ( defined( 'WPCNP_VERSION' ) || class_exists( 'WPCleverWpcnp' ) ) {
			// WPC Name Your Price for WooCommerce (WPClever).
			$detected = 'wpc-name-your-price';
			$nyp_meta = [ 'wpcnp_status' => 'enable' ];
		} elseif ( class_exists( 'WC_Name_Your_Price' ) ) {
			// Name Your Price (kathyisawesome / WooCommerce official).
			$detected = 'wc-name-your-price';
			$nyp_meta = [ '_nyp' => 'yes' ];
		}

		/**
		 * Filter the name-your-price meta stamped on auto vendor products.
		 *
		 * Return an empty array to skip NYP entirely, or the exact
		 * meta_key => meta_value pairs your NYP plugin expects.
		 *
		 * @since 3.8.0
		 *
		 * @param array  $nyp_meta   meta_key => value pairs to set.
		 * @param int    $product_id The product id.
		 * @param string $detected   Detected plugin slug ('' when none).
		 */
		$nyp_meta = apply_filters( 'spp_apply_nyp_meta', $nyp_meta, $product_id, $detected );

		if ( is_array( $nyp_meta ) ) {
			foreach ( $nyp_meta as $key => $value ) {
				update_post_meta( $product_id, $key, $value );
			}
		}
	}

	/**
	 * Resolve one existing product against a completed connected-identity snapshot.
	 *
	 * The platform and product locks cannot be nested on legacy database servers.
	 * Read both generations and the exact product tuple while holding only the
	 * platform lock; the guarded product writer verifies this same snapshot after it
	 * wins the product lock and reserves the product generation before writing.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function reconnectIdentityGuard( int $product_id, string $account_id, string $mode ): ?array {
		$platform_acquire  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
		$platform_release  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
		$generation_read   = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read';
		$generation_stable = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
		$generation_fresh  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_cache_refresh';
		$state_read        = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_runtime_state';
		if ( ! function_exists( $platform_acquire ) || ! function_exists( $platform_release )
			|| ! function_exists( $generation_read ) || ! function_exists( $generation_stable )
			|| ! function_exists( $generation_fresh ) || ! function_exists( $state_read )
			|| ! class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) || ! $platform_acquire() ) {
			return null;
		}

		try {
			$generation_fresh();
			$product_generation = (string) $generation_read();
			if ( ! $generation_stable( $product_generation ) ) {
				return null;
			}
			$state = $state_read( $product_id );
			if ( ! is_array( $state ) ) {
				return null;
			}

			$identity_generation = ConnectedAccounts::identityMutationGeneration();
			$resolver             = new ConnectedAccounts();
			$target               = $resolver->resolveAccountIdForVendor( $account_id, $mode );
			$target_effective      = trim( (string) ( $target['id'] ?? '' ) );
			if ( '' === $target_effective ) {
				return null;
			}

			$effective_accounts = array();
			foreach ( $state['values']['accounts'] as $slot => $stored_account ) {
				$stored_account = trim( (string) $stored_account );
				if ( in_array( $stored_account, array( '', '0' ), true ) ) {
					continue;
				}
				$resolved = $resolver->resolveAccountIdForVendor( $stored_account, $mode );
				$effective = trim( (string) ( $resolved['id'] ?? '' ) );
				if ( '' === $effective ) {
					return null;
				}
				$effective_accounts[ $slot ] = $effective;
			}

			$identity_after = ConnectedAccounts::identityMutationGeneration();
			$generation_fresh();
			$product_after = (string) $generation_read();
			if ( ! hash_equals( $identity_generation, $identity_after )
				|| ! $generation_stable( $product_after )
				|| ! hash_equals( $product_generation, $product_after ) ) {
				return null;
			}

			return array(
				'identity_generation' => $identity_generation,
				'product_generation'  => $product_generation,
				'state'               => $state,
				'target_raw'          => $account_id,
				'target_effective'    => $target_effective,
				'effective_accounts'  => $effective_accounts,
			);
		} catch ( \Throwable $error ) {
			return null;
		} finally {
			$platform_release();
		}
	}

	private static function assignSplit( int $product_id, string $account_id, array $identity_guard = array() ): bool {
		$pct = VendorAutomation::getVendorSplitPct();
		$assign = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_assign_primary_percentage';
		if ( ! function_exists( $assign ) ) {
			return false;
		}
		return in_array( $assign( $product_id, $account_id, $pct, false, $identity_guard ), [ 'written', 'noop' ], true );
	}
}
