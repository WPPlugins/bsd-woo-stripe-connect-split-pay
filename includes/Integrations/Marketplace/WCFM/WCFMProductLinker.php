<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

use SplitPay\Frontend\VendorConnectShortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * sc-7133 #2 — auto-link a vendor's products to their connected Stripe account so
 * splits route with no admin action, writing the same numeric-indexed parallel
 * meta a manual product split uses:
 *   _bsd_spscwt_product_connected_account = [0 => acct_…]
 *   _bsd_spscwt_product_type              = [0 => 'percentage']
 *   _stripe_connect_split_pay_transfer_percentage = [0 => '<pct>']
 *
 * WCFM frontend-dashboard saves never render SPP's product tab, so the
 * WCFMCompat shutdown shim does NOT re-fire there — the canonical WCFM action
 * `after_wcfm_products_manage_meta_save` is the PRIMARY path. The
 * spp_before_save_product_accounts filter trio is a secondary net for vendor
 * products edited from the WP admin screen (where SPP's tab IS present).
 *
 * @since 3.8.0
 */
class WCFMProductLinker {

	private VendorAccountResolver $resolver;
	private WCFMMembershipCommission $commission;
	private WCFMIntegration $adapter;

	/** @var array<string,array{vendor_id:int,account_id:string,percentage:float}> */
	private array $injected = [];

	public function __construct( VendorAccountResolver $resolver, WCFMMembershipCommission $commission, WCFMIntegration $adapter ) {
		$this->resolver   = $resolver;
		$this->commission = $commission;
		$this->adapter    = $adapter;
	}

	public function registerHooks(): void {
		if ( $this->adapter->settingValue( 'spp_wcfm_autolink_products' ) !== '1' ) {
			return;
		}
		// Primary: WCFM frontend dashboard product save. WCFM assigns an
		// admin-selected vendor at priority 490 and has save callbacks through 500.
		add_action( 'after_wcfm_products_manage_meta_save', [ $this, 'onWcfmProductSave' ], 501, 2 );

		// Secondary: WP-admin product save of a vendor product (SPP tab present →
		// the normal save chain runs these filters).
		add_filter( 'spp_before_save_product_accounts', [ $this, 'filterAccounts' ], 20, 2 );
		add_filter( 'spp_before_save_product_types', [ $this, 'filterTypes' ], 20, 2 );
		add_filter( 'spp_before_save_product_transfer_percentage', [ $this, 'filterPercentage' ], 20, 2 );

		// Net for wp-admin: an admin creating/editing a vendor product never opens
		// SPP's product tab, so the filters above don't fire (their block is gated on
		// the posted account field). WooCommerce's CRUD save hooks fire on every
		// product save regardless. linkProduct is idempotent — it no-ops on an
		// already-linked product and never overrides a manual split (hasLink guard) —
		// so this only fills a still-unlinked vendor product.
		add_action( 'woocommerce_new_product', [ $this, 'onProductSaved' ], 20, 1 );
		add_action( 'woocommerce_update_product', [ $this, 'onProductSaved' ], 20, 1 );

		// WCFM Marketplace assigns the vendor on this same outer hook at priority
		// 500. Run one final link attempt after that assignment has been persisted.
		add_action( 'woocommerce_process_product_meta', [ $this, 'onAdminProductSaved' ], 501, 1 );

		// Back-fill: when a vendor connects Stripe AFTER creating products.
		add_action( 'spp_vendor_connected', [ $this, 'onVendorConnected' ], 10, 1 );
		add_action( 'spp_wcfm_backfill_product', [ $this, 'backfillProduct' ], 10, 1 );
	}

	/** @param int|string $productId */
	public function onWcfmProductSave( $productId, $formData = [] ): void {
		$this->linkProduct( (int) $productId );
	}

	/**
	 * WooCommerce CRUD save-complete net (woocommerce_new_product /
	 * woocommerce_update_product) for a vendor product saved from wp-admin without
	 * SPP's tab being touched. Idempotent + manual-split-safe via linkProduct.
	 *
	 * @param int|string $productId
	 */
	public function onProductSaved( $productId ): void {
		// These CRUD hooks can fire inside woocommerce_process_product_meta before
		// WCFM's priority-500 vendor assignment. The final callback below owns that
		// path so this early nested callback cannot link the previous/no vendor.
		if ( function_exists( 'doing_action' ) && doing_action( 'woocommerce_process_product_meta' ) ) {
			return;
		}
		$this->linkProduct( (int) $productId );
	}

	/** @param int|string $productId */
	public function onAdminProductSaved( $productId ): void {
		$this->linkProduct( (int) $productId );
	}

	/** @param int|string $userId */
	public function onVendorConnected( $userId ): void {
		$this->backfillVendor( (int) $userId );
	}

	/**
	 * Resolve + write the vendor link for a product that has none. Respects an
	 * existing split (never overrides). Returns the linked acct id, or '' when
	 * nothing was linked (no vendor, or vendor not connected → left unlinked +
	 * flagged so the back-fill and the card warning can find it).
	 */
	public function linkProduct( int $productId ): string {
		if ( $productId <= 0
			|| ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire' )
			|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
			return '';
		}
		try {
			// Resolve only after winning the same lock used by append. If a
			// disconnect raced this callback, its later unlink is therefore the final
			// serialized product decision rather than an overwritten intermediate one.
			$vendorId = $this->resolver->vendorIdForProduct( $productId );
			if ( $vendorId <= 0 ) {
				return '';
			}
			$acct = $this->resolver->accountIdForVendor( $vendorId, '' );
			if ( $acct === '' ) {
				update_post_meta( $productId, '_bsd_spp_wcfm_unlinked', $vendorId );
				return '';
			}
			if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_assign_primary_percentage_with_provenance' ) ) {
				return '';
			}
			$key     = $this->injectionKey( $productId );
			$pending = $this->injected[ $key ] ?? null;
			$pendingMatches = $this->pendingInjectionMatchesCurrent( $productId, $pending, $vendorId, $acct );
			$percentage     = $pendingMatches
				? (float) $pending['percentage']
				: $this->defaultPercent( $vendorId );
			$result = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_assign_primary_percentage_with_provenance(
				$productId,
				$acct,
				$percentage,
				'wcfm',
				$vendorId,
				! $pendingMatches
			);
			if ( $result !== 'written' ) {
				return '';
			}
			unset( $this->injected[ $key ] );
			delete_post_meta( $productId, '_bsd_spp_wcfm_unlinked' );
			return $acct;
		} finally {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_release();
		}
	}

	// --- spp_before_save_product_* filter net (WP admin product screen) -------

	public function filterAccounts( $accounts, $productId ) {
		$productId = (int) $productId;
		if ( $this->nonEmpty( $accounts ) || $this->hasLink( $productId ) ) {
			return $accounts; // a manual split was posted, or already linked → respect it
		}
		$vendorId = $this->resolver->vendorIdForProduct( $productId );
		if ( $vendorId <= 0 ) {
			return $accounts;
		}
		$acct = $this->resolver->accountIdForVendor( $vendorId, '' );
		if ( $acct === '' ) {
			update_post_meta( $productId, '_bsd_spp_wcfm_unlinked', $vendorId );
			return $accounts;
		}
		delete_post_meta( $productId, '_bsd_spp_wcfm_unlinked' );
		$percentage = $this->defaultPercent( $vendorId );
		$this->injected[ $this->injectionKey( $productId ) ] = array(
			'vendor_id'  => $vendorId,
			'account_id' => $acct,
			'percentage' => $percentage,
		);
		return array( 0 => $acct );
	}

	public function filterTypes( $types, $productId ) {
		$productId = (int) $productId;
		$key = $this->injectionKey( $productId );
		if ( ! isset( $this->injected[ $key ] ) || $this->nonEmpty( $types ) ) {
			return $types;
		}
		return array( 0 => 'percentage' );
	}

	public function filterPercentage( $pcts, $productId ) {
		$productId = (int) $productId;
		$key = $this->injectionKey( $productId );
		if ( ! isset( $this->injected[ $key ] ) || $this->nonEmpty( $pcts ) ) {
			return $pcts;
		}
		return array( 0 => (string) $this->injected[ $key ]['percentage'] );
	}

	// --- back-fill ------------------------------------------------------------

	/**
	 * Link every still-unlinked product of a vendor. Large catalogs are deferred
	 * to Action Scheduler (one action per product) so the onboarding return /
	 * AJAX request isn't blocked.
	 *
	 * @return int Products linked synchronously (0 when deferred or none).
	 */
	public function backfillVendor( int $userId ): int {
		if ( $userId <= 0 ) {
			return 0;
		}
		$products = $this->resolver->productsForVendor( $userId );
		if ( empty( $products ) ) {
			return 0;
		}
		if ( count( $products ) > 50 && function_exists( 'as_enqueue_async_action' ) ) {
			foreach ( $products as $pid ) {
				as_enqueue_async_action( 'spp_wcfm_backfill_product', array( (int) $pid ), 'split-pay' );
			}
			return 0;
		}
		$linked = 0;
		foreach ( $products as $pid ) {
			if ( $this->linkProduct( (int) $pid ) !== '' ) {
				$linked++;
			}
		}
		return $linked;
	}

	/** Action Scheduler callback for a single deferred product. */
	public function backfillProduct( $productId ): void {
		$this->linkProduct( (int) $productId );
	}

	// --- disconnect → unlink --------------------------------------------------

	/**
	 * A vendor disconnected their Stripe account: strip the auto-linked split from
	 * their products so no transfer routes to the dead account, and re-flag them
	 * unlinked (the card warning surfaces them; the back-fill re-links on reconnect).
	 *
	 * @param int|string $userId
	 * @param string     $oldAcct The acct_ id that was removed (may be '').
	 */
	public function onVendorDisconnected( $userId, $oldAcct = '' ): void {
		$this->unlinkVendor( (int) $userId, (string) $oldAcct );
	}

	/**
	 * Clear the SPP split on a vendor's products. Only products pointing at the
	 * disconnected account are touched — a manual split to a different account is
	 * left alone. An empty $oldAcct unlinks any linked product of the vendor (safe
	 * fallback when the old id wasn't captured).
	 *
	 * @return int Products unlinked.
	 */
	public function unlinkVendor( int $userId, string $oldAcct = '' ): int {
		if ( $userId <= 0 ) {
			return 0;
		}
		$count       = 0;
		$siteStorage = VendorConnectShortcode::userUsesSiteScopedStorage( $userId );
		foreach ( $this->resolver->productsForVendor( $userId ) as $pid ) {
			$pid = (int) $pid;
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $pid, 'post_meta' );
			}
			$proofRaw = get_post_meta( $pid, '_bsd_spp_wcfm_autolink_provenance_v1', true );
			// Unmarked rows with no provenance retain exact 3.8.3 slot-zero
			// cleanup regardless of the current auto-link toggle. A present proof
			// (including malformed/tampered data) and every site-scoped route must
			// pass authenticated tuple verification before removal.
			$proofRequired = $siteStorage || ( is_scalar( $proofRaw ) && '' !== (string) $proofRaw );
			$remover = $proofRequired
				? '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_remove_proven_autolink'
				: '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_remove_legacy_wcfm_primary';
			if ( $pid <= 0
				|| ! function_exists( $remover )
				|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
				continue;
			}
			try {
				$result = $proofRequired
					? $remover( $pid, 'wcfm', $userId, $oldAcct )
					: $remover( $pid, $oldAcct );
				if ( $result !== 'written' ) {
					continue;
				}
				update_post_meta( $pid, '_bsd_spp_wcfm_unlinked', $userId );
				++$count;
			} finally {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_release();
			}
		}
		return $count;
	}

	// --- helpers --------------------------------------------------------------

	private function hasLink( int $productId ): bool {
		$v = get_post_meta( $productId, '_bsd_spscwt_product_connected_account', true );
		return is_array( $v ) && ! empty( array_filter( $v ) );
	}

	private function nonEmpty( $v ): bool {
		return is_array( $v ) ? ! empty( array_filter( $v ) ) : ! empty( $v );
	}

	/** Prove the normal settings save persisted this request's exact filter injection. */
	private function pendingInjectionMatchesCurrent( int $productId, $pending, int $vendorId, string $accountId ): bool {
		if ( ! is_array( $pending )
			|| (int) ( $pending['vendor_id'] ?? 0 ) !== $vendorId
			|| (string) ( $pending['account_id'] ?? '' ) !== $accountId
			|| ! isset( $pending['percentage'] )
		) {
			return false;
		}
		$accounts = get_post_meta( $productId, '_bsd_spscwt_product_connected_account', true );
		$types    = get_post_meta( $productId, '_bsd_spscwt_product_type', true );
		$pcts     = get_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage', true );
		return is_array( $accounts ) && is_array( $types ) && is_array( $pcts )
			&& array_key_exists( 0, $accounts ) && array_key_exists( 0, $types ) && array_key_exists( 0, $pcts )
			&& (string) $accounts[0] === $accountId
			&& (string) $types[0] === 'percentage'
			&& (string) $pcts[0] === (string) $pending['percentage'];
	}

	/** One filter chain must never consume another subsite's same-numbered product memo. */
	private function injectionKey( int $productId ): string {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return $blogId . '|' . $prefix . '|' . $productId;
	}

	/**
	 * Placeholder transfer % stored at link time. In wcfm_membership mode the
	 * runtime spp_product_recipient_transfer filter overrides this, so it's only
	 * cosmetic — but we seed it with the membership-derived % when resolvable so
	 * the product UI shows a sensible number, else the global default %, else 100.
	 */
	private function defaultPercent( int $vendorId ): float {
		$source = $this->adapter->settingValue( 'spp_commission_source' );
		$pct    = null;
		if ( $source === 'wcfm_membership' ) {
			$pct = $this->commission->transferPercentForVendor( $vendorId );
		}
		if ( $pct === null ) {
			// 3.8.4 — explicit default vendor share (Integrations → WCFM card). Before
			// it existed the linker fell through to the legacy scalar global option,
			// which modern global routes never populate, and seeded 100%.
			$configured = trim( $this->adapter->settingValue( 'spp_wcfm_autolink_percent' ) );
			if ( $configured !== '' && is_numeric( $configured ) && (float) $configured > 0 && (float) $configured <= 100 ) {
				$pct = (float) $configured;
			}
		}
		if ( $pct === null ) {
			$global = get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', '' );
			if ( $global !== '' && (float) $global > 0 ) {
				$pct = (float) $global;
			}
		}
		if ( $pct === null ) {
			$pct = 100.0;
		}

		/**
		 * Filter the vendor share (%) Split Pay assigns when it auto-links a WCFM
		 * vendor product. Return a number greater than 0 and at most 100; any other
		 * value keeps the resolved default.
		 *
		 * @since 3.8.4
		 *
		 * @param float  $pct      Resolved default share.
		 * @param int    $vendorId WCFM vendor user id.
		 * @param string $source   Commission source setting ('manual' or 'wcfm_membership').
		 */
		$filtered = apply_filters( 'spp_wcfm_autolink_default_percent', $pct, $vendorId, $source );
		if ( is_numeric( $filtered ) && (float) $filtered > 0 && (float) $filtered <= 100 ) {
			return (float) $filtered;
		}
		return (float) $pct;
	}
}
