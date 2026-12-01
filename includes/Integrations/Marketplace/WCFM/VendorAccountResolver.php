<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

use SplitPay\Core\ConnectedAccounts;
use SplitPay\Frontend\VendorConnectShortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The vendor↔account bridge — the single chokepoint that answers "who is the
 * vendor of this product, and which connected Stripe account does their split
 * pay into."
 *
 * The core transfer engine is identity-blind: it never asks who a line item's
 * vendor is. Split Pay 3.8.4 stores the onboarding vendor/account relation in a
 * site-local mode map (legacy usermeta is single-site migration input only).
 * Everything WCFM
 * resolves vendor + account through here, so adding another marketplace later
 * means re-implementing only this contract.
 *
 * @since 3.8.0
 */
class VendorAccountResolver {

	private ConnectedAccounts $accounts;

	public function __construct( ?ConnectedAccounts $accounts = null ) {
		$this->accounts = $accounts ?: new ConnectedAccounts();
	}

	/**
	 * Vendor user id that owns a product. Prefers WCFM's own resolver
	 * (wcfm_get_vendor_id_by_post, which honours the wcfm_vendor_id_by_post
	 * filter), then the WP post author (WCFM's native-marketplace storage — there
	 * is no _wcfmmp_author meta), then 0.
	 */
	public function vendorIdForProduct( int $productId ): int {
		if ( $productId <= 0 ) {
			return 0;
		}
		if ( function_exists( 'wcfm_get_vendor_id_by_post' ) ) {
			$vendorId = (int) wcfm_get_vendor_id_by_post( $productId );
			if ( $vendorId > 0 ) {
				return $vendorId;
			}
		}
		$author = (int) get_post_field( 'post_author', $productId );
		if ( $author > 0 ) {
			return $author;
		}
		// Defensive (3.8.0 hardening): an incomplete/stale persistent object cache can
		// momentarily yield 0 for post_author; drop the cached post object + re-read once.
		clean_post_cache( $productId );
		$author = (int) get_post_field( 'post_author', $productId );
		return $author > 0 ? $author : 0;
	}

	/**
	 * Reverse lookup: the vendor (user id) who holds a connected Stripe account, by the
	 * acct_ id. A robustness fallback for vendorIdForProduct — a linked product always
	 * carries its connected acct_ id, and one exact current-site vendor mapping can
	 * identify its owner even when the product→author path is momentarily unavailable.
	 * Duplicate site claims fail closed. Returns 0 when unknown.
	 */
	public function vendorIdForAccount( string $acctId ): int {
		$acctId = trim( $acctId );
		if ( $acctId === '' ) {
			return 0;
		}
		return VendorConnectShortcode::siteScopedUserIdForAccount( $acctId );
	}

	/**
	 * The acct_ id to transfer to for a vendor in a given charge mode, or '' when
	 * the vendor has no usable connected account.
	 *
	 * Reads the vendor's exact current-site/mode mapping, confirms it exists in the
	 * bsd_strp_accnt catalog (the shortcode→catalog flow guarantees a
	 * front-end-connected vendor has a row), then mode-normalizes via
	 * resolveAccountIdForVendor so one saved split pays correctly in Test and Live.
	 *
	 * @param int    $userId
	 * @param string $mode 'test'|'live'|'' (empty skips mode normalization).
	 */
	public function accountIdForVendor( int $userId, string $mode = '' ): string {
		if ( $userId <= 0 ) {
			return '';
		}
		$identity = new VendorConnectShortcode();
		$siteMode = in_array( $mode, array( 'test', 'live' ), true )
			? $mode
			: VendorConnectShortcode::current_site_mode();
		if ( VendorConnectShortcode::wcfmIdentityBoundGenericConnectEnabled()
			&& ! VendorConnectShortcode::userUsesSiteScopedStorage( $userId )
			&& ! $identity->ensureIdentityBoundSiteStorageForUser( $userId, $siteMode )
		) {
			return '';
		}
		$storedId = $identity->siteScopedAccountForUser( $userId, $siteMode );
		if ( $storedId === '' ) {
			return '';
		}
		if ( $this->accounts->getAccountById( $storedId ) === null ) {
			return ''; // connected but not yet cataloged — leave unlinked, never guess
		}
		if ( $mode === 'test' || $mode === 'live' ) {
			$resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $mode );
			return (string) ( $resolved['id'] ?? $storedId );
		}
		return $storedId;
	}

	/** Whether a vendor has a usable (cataloged) connected account in any mode. */
	public function vendorHasAccount( int $userId ): bool {
		return $this->accountIdForVendor( $userId, '' ) !== '';
	}

	/**
	 * Product ids owned by a vendor — for back-filling
	 * _bsd_spscwt_product_connected_account when a vendor connects Stripe after
	 * creating products. WCFM products are authored by the vendor (post_author),
	 * so an author query is the reliable native lookup.
	 *
	 * @return int[]
	 */
	public function productsForVendor( int $userId ): array {
		if ( $userId <= 0 ) {
			return [];
		}
		$ids = get_posts( [
			'post_type'      => 'product',
			'post_status'    => [ 'publish', 'pending', 'draft', 'private' ],
			'author'         => $userId,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		] );
		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}
}
