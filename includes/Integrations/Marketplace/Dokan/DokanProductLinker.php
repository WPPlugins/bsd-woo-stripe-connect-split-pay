<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Auto-link a vendor's OWN products to their connected Stripe account — the Dokan
 * analog of WCFMProductLinker.
 *
 * IMPORTANT Dokan difference: this is OFF by default. In WCFM, Split Pay tends to
 * be the payout rail, so linking a vendor's product to their account is correct.
 * In Dokan, Dokan Stripe Express normally already pays the vendor, so auto-linking
 * the SAME vendor would double-pay. Only enable when Split Pay (not Dokan) is the
 * primary payout rail. The per-product Supplier Vendor field (DokanSupplierField)
 * is the always-safe Dokan feature and is separate from this.
 *
 * When enabled it writes the same numeric-indexed parallel meta a manual product
 * split uses:
 *   _bsd_spscwt_product_connected_account = [0 => acct_…]
 *   _bsd_spscwt_product_type              = [0 => 'percentage']
 *   _stripe_connect_split_pay_transfer_percentage = [0 => '<pct>']
 *
 * @since 3.8.0
 */
class DokanProductLinker {

	private VendorAccountResolver $resolver;
	private DokanIntegration $adapter;

	/** @var array<string,array{vendor_id:int,account_id:string,percentage:float}> */
	private array $injected = [];

	public function __construct( VendorAccountResolver $resolver, DokanIntegration $adapter ) {
		$this->resolver = $resolver;
		$this->adapter  = $adapter;
	}

	public function registerHooks(): void {
		if ( $this->adapter->settingValue( 'spp_dokan_autolink_products' ) !== '1' ) {
			return;
		}
		// Primary: Dokan frontend dashboard product save (fires after meta is written).
		add_action( 'dokan_process_product_meta', [ $this, 'onDokanProductSave' ], 20, 1 );
		add_action( 'dokan_new_product_added', [ $this, 'onDokanProductSave' ], 20, 1 );
		add_action( 'dokan_product_updated', [ $this, 'onDokanProductSave' ], 20, 1 );

		// sc-7414: the three Dokan hooks above only fire on the VENDOR DASHBOARD
		// save. When an ADMIN creates or edits a vendor product in wp-admin, none of
		// them run, so the product was left with no SPP split meta at all and a
		// purchase transferred nothing — silently. These two WooCommerce CRUD hooks
		// are what wp-admin's Update button actually fires. This mirrors the 3.8.2
		// fix already shipping in WCFMProductLinker::registerHooks() for the
		// identical symptom Vanessa reported on WCFM (her #5).
		add_action( 'woocommerce_new_product', [ $this, 'onDokanProductSave' ], 20, 1 );
		add_action( 'woocommerce_update_product', [ $this, 'onDokanProductSave' ], 20, 1 );

		// Secondary: WP-admin product save of a vendor product (SPP tab present →
		// the normal save chain runs these filters).
		add_filter( 'spp_before_save_product_accounts', [ $this, 'filterAccounts' ], 20, 2 );
		add_filter( 'spp_before_save_product_types', [ $this, 'filterTypes' ], 20, 2 );
		add_filter( 'spp_before_save_product_transfer_percentage', [ $this, 'filterPercentage' ], 20, 2 );

		// Back-fill: when a vendor connects Stripe AFTER creating products.
		add_action( 'spp_vendor_connected', [ $this, 'onVendorConnected' ], 10, 1 );
		add_action( 'spp_dokan_backfill_product', [ $this, 'backfillProduct' ], 10, 1 );
	}

	/** @param int|string $productId */
	public function onDokanProductSave( $productId ): void {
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
	 * flagged so the back-fill and the card can find it).
	 */
	public function linkProduct( int $productId ): string {
		if ( $productId <= 0
			|| ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_lock_acquire' )
			|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
			return '';
		}
		try {
			$vendorId = $this->resolver->vendorIdForProduct( $productId );
			if ( $vendorId <= 0 ) {
				return '';
			}
			$acct = $this->resolver->accountIdForVendor( $vendorId, '' );
			if ( $acct === '' ) {
				update_post_meta( $productId, '_bsd_spp_dokan_unlinked', $vendorId );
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
				: $this->defaultPercent( $vendorId, $productId );
			$result = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_assign_primary_percentage_with_provenance(
				$productId,
				$acct,
				$percentage,
				'dokan',
				$vendorId,
				! $pendingMatches
			);
			if ( $result !== 'written' ) {
				return '';
			}
			unset( $this->injected[ $key ] );
			delete_post_meta( $productId, '_bsd_spp_dokan_unlinked' );
			return $acct;
		} finally {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_release();
		}
	}

	// --- spp_before_save_product_* filter net (WP admin product screen) -------

	public function filterAccounts( $accounts, $productId ) {
		$productId = (int) $productId;
		if ( $this->nonEmpty( $accounts ) || $this->hasLink( $productId ) ) {
			return $accounts;
		}
		$vendorId = $this->resolver->vendorIdForProduct( $productId );
		if ( $vendorId <= 0 ) {
			return $accounts;
		}
		$acct = $this->resolver->accountIdForVendor( $vendorId, '' );
		if ( $acct === '' ) {
			update_post_meta( $productId, '_bsd_spp_dokan_unlinked', $vendorId );
			return $accounts;
		}
		delete_post_meta( $productId, '_bsd_spp_dokan_unlinked' );
		$percentage = $this->defaultPercent( $vendorId, $productId );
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
	 * Link every still-unlinked product of a vendor. Large catalogs are deferred to
	 * Action Scheduler so the onboarding return / AJAX request isn't blocked.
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
				as_enqueue_async_action( 'spp_dokan_backfill_product', array( (int) $pid ), 'split-pay' );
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

	// --- disconnect -> unlink --------------------------------------------------

	/**
	 * A Dokan auto-linked product stores one mode-agnostic account id. Any exact
	 * vendor disconnect therefore unlinks it conservatively; keeping it for the
	 * opposite mode could still route in the disconnected active mode because the
	 * account catalog outlives the user mapping. Reconnect/back-fill restores it.
	 *
	 * @param int|string $userId
	 * @param string     $oldAcct Disconnected acct_ id.
	 * @param string     $mode    Disconnected mode (audit context only).
	 */
	public function onVendorDisconnected( $userId, $oldAcct = '', $mode = '' ): void {
		$this->unlinkVendor( (int) $userId, (string) $oldAcct );
	}

	/** Remove only this vendor's products that still point at the disconnected id. */
	public function unlinkVendor( int $userId, string $oldAcct = '' ): int {
		if ( $userId <= 0 ) {
			return 0;
		}
		$count = 0;
		$remover = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_remove_proven_autolink';
		foreach ( $this->resolver->productsForVendor( $userId ) as $productId ) {
			$productId = (int) $productId;
			if ( $productId <= 0
				|| ! function_exists( $remover )
				|| ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_product_settings_lock_acquire() ) {
				continue;
			}
			try {
				$result = $remover( $productId, 'dokan', $userId, $oldAcct );
				if ( $result !== 'written' ) {
					continue;
				}
				update_post_meta( $productId, '_bsd_spp_dokan_unlinked', $userId );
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
	 * Placeholder transfer % stored at link time. In dokan commission-source mode
	 * the runtime spp_product_recipient_transfer filter overrides this, so it's only
	 * cosmetic — but we seed it with the Dokan-derived % when resolvable so the
	 * product UI shows a sensible number, else the global default %, else 100.
	 */
	private function defaultPercent( int $vendorId, int $productId ): float {
		if ( $this->adapter->settingValue( 'spp_dokan_commission_source' ) === 'dokan' ) {
			$pct = ( new DokanCommissionHandler( $this->resolver ) )->transferPercentForProduct( $productId );
			if ( $pct !== null ) {
				return $pct;
			}
		}
		$global = get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', '' );
		if ( $global !== '' && (float) $global > 0 ) {
			return (float) $global;
		}
		return 100.0;
	}
}
