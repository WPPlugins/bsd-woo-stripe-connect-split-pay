<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

use SplitPay\Core\ConnectedAccounts;
use SplitPay\Frontend\VendorConnectShortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Dokan vendor↔account bridge — the Dokan implementation of the same
 * chokepoint WCFM\VendorAccountResolver defines. The core transfer engine is
 * identity-blind; everything Dokan resolves "who is the vendor of this product,
 * and which connected Stripe account does their split pay into" through here.
 *
 * accountIdForVendor() runs a 3-step PRECEDENCE CHAIN so a Dokan vendor (e.g. a
 * KegSwappa brewery) can connect Stripe ONCE:
 *
 *   1. EXPLICIT  — the vendor's current-site Split Pay mode mapping (cataloged
 *                  in bsd_strp_accnt and mode-normalized). Identical to WCFM, and it
 *                  wins so a vendor can deliberately route wholesale to a
 *                  DIFFERENT account than their Dokan retail payouts.
 *   2. AUTO-ADOPT — else the vendor's existing Dokan Stripe Express acct_,
 *                  imported into the catalog so it behaves like any Split Pay
 *                  account (mode-tagged, dropdown-visible, refund-reversible).
 *                  Gated by the adapter's "adopt Dokan connections" setting
 *                  (default on) and single-site only because Dokan usermeta is
 *                  network-global; the import is same-charge-mode so a live-only
 *                  Dokan account is never used for a test charge.
 *   3. UNCONNECTED — else '' (the caller surfaces the per-mode connect CTA).
 *                  Never guess an id.
 *
 * @since 3.8.0
 */
class VendorAccountResolver {

	/** Set when a vendor explicitly disconnects; blocks silent auto-re-adoption. */
	private const ADOPT_OPTOUT_META = '_spp_dokan_adopt_optout';

	private ConnectedAccounts $accounts;
	private bool $autoAdopt;

	public function __construct( ?ConnectedAccounts $accounts = null, bool $autoAdopt = true ) {
		$this->accounts  = $accounts ?: new ConnectedAccounts();
		$this->autoAdopt = $autoAdopt;
	}

	/**
	 * Vendor user id that owns a product. Dokan stores the vendor as the WP
	 * post_author; dokan_get_vendor_by_product() honours that, the
	 * dokan_get_vendor_by_product filter, and the variation→parent fallback.
	 */
	public function vendorIdForProduct( int $productId ): int {
		if ( $productId <= 0 ) {
			return 0;
		}
		if ( function_exists( 'dokan_get_vendor_by_product' ) ) {
			$vendorId = (int) dokan_get_vendor_by_product( $productId, true );
			if ( $vendorId > 0 ) {
				return $vendorId;
			}
		}
		$author = (int) get_post_field( 'post_author', $productId );
		return $author > 0 ? $author : 0;
	}

	/**
	 * The acct_ id to transfer to for a vendor in a given charge mode, or '' when
	 * the vendor has no usable connected account. Runs the 3-step chain above.
	 *
	 * @param int    $userId
	 * @param string $mode 'test'|'live'|'' (empty skips mode normalization).
	 */
	public function accountIdForVendor( int $userId, string $mode = '' ): string {
		if ( $userId <= 0 ) {
			return '';
		}

		$siteStorage = VendorConnectShortcode::userUsesSiteScopedStorage( $userId );
		$siteMode    = in_array( $mode, array( 'test', 'live' ), true )
			? $mode
			: VendorConnectShortcode::current_site_mode();

		// 1. EXPLICIT — marked users are site-exclusive; unmarked users retain 3.8.3 usermeta.
		$storedId = $siteStorage
			? ( new VendorConnectShortcode() )->siteScopedAccountForUser( $userId, $siteMode )
			: trim( (string) get_user_meta( $userId, 'account_id', true ) );
		if ( $storedId !== '' && $this->accounts->getAccountById( $storedId ) !== null ) {
			return $this->normalize( $storedId, $mode );
		}
		if ( $siteStorage ) {
			return '';
		}

		// 2. AUTO-ADOPT — the vendor's existing Dokan Stripe Express account.
		if ( $this->autoAdopt ) {
			$adopted = $this->adoptDokanAccount( $userId, $mode );
			if ( $adopted !== '' ) {
				return $adopted;
			}
		}

		// 3. UNCONNECTED — caller shows the connect link. Never guess.
		return '';
	}

	/** Whether a vendor has a usable (cataloged or adoptable) connected account. */
	public function vendorHasAccount( int $userId ): bool {
		return $this->accountIdForVendor( $userId, '' ) !== '';
	}

	/**
	 * Product ids owned by a vendor — for back-filling the supplier link when a
	 * vendor connects Stripe after a product references them. Dokan products are
	 * authored by the vendor (post_author), so an author query is the native lookup.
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

	// --- internals ------------------------------------------------------------

	/** Mode-normalize a known stored acct (no-op when $mode is blank). */
	private function normalize( string $storedId, string $mode ): string {
		if ( $mode === 'test' || $mode === 'live' ) {
			$resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $mode );
			return (string) ( $resolved['id'] ?? $storedId );
		}
		return $storedId;
	}

	/**
	 * Adopt the vendor's existing Dokan Stripe Express account: read its acct_,
	 * import it into the bsd_strp_accnt catalog (so it's a first-class Split Pay
	 * account), persist account_id so future lookups hit step 1, and return the
	 * mode-normalized id. '' when the vendor has no readable Dokan acct_.
	 */
	private function adoptDokanAccount( int $userId, string $mode ): string {
		// A vendor who explicitly disconnected has opted out of auto-adoption — don't
		// silently re-link their Dokan account, so the disconnect sticks. An explicit
		// Split Pay reconnection still wins (it sets account_id, resolved at step 1).
		if ( get_user_meta( $userId, self::ADOPT_OPTOUT_META, true ) ) {
			return '';
		}
		$acct = $this->readDokanStripeAccount( $userId, $mode );
		if ( $acct === '' ) {
			return '';
		}
		if ( ! \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire() ) {
			$money_mode = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_money_lock_mode();
			if ( in_array( $money_mode, array( 'test', 'live' ), true )
				&& $this->evictUserMetaCache( $userId )
				&& ! get_user_meta( $userId, self::ADOPT_OPTOUT_META, true )
			) {
				// Never omit a configured payout because account-catalog persistence
				// is busy. The active order mutex and mode-specific Dokan source are
				// sufficient for this transfer; a later request can catalog it.
				return $this->readDokanStripeAccount( $userId, $money_mode );
			}
			return '';
		}
		try {
			if ( ! $this->evictUserMetaCache( $userId ) ) {
				return '';
			}
			// Re-read both opt-out and Dokan state after waiting: disconnect or a
			// parallel adoption may have won while this request was acquiring the lock.
			if ( get_user_meta( $userId, self::ADOPT_OPTOUT_META, true ) ) {
				return '';
			}
			$acct = $this->readDokanStripeAccount( $userId, $mode );
			if ( $acct === '' ) {
				return '';
			}

			// Import fresh. Lite can't prove the Dokan acct's Stripe mode, so we tag it
			// with the requested charge mode when known — a genuine wrong tag is caught
			// by the live Stripe error + 404 backstop and self-heals on success, exactly
			// like every other cataloged account (see ConnectedAccounts::setAccountMode).
			$user              = get_userdata( $userId );
			$name              = $user instanceof \WP_User ? (string) $user->display_name : '';
			$email             = $user instanceof \WP_User ? (string) $user->user_email : '';
			$already_cataloged = $this->accounts->getAccountById( $acct ) !== null;
			if ( ! $this->catalog( $acct, $name, $email, $mode ) ) {
				return '';
			}

			// Exact 3.8.3 adoption storage. Marked users never reach this branch.
			update_user_meta( $userId, 'account_id', $acct );
			update_user_meta( $userId, 'is_onboard', '1' );
			if ( trim( (string) get_user_meta( $userId, 'account_id', true ) ) !== $acct
				|| (string) get_user_meta( $userId, 'is_onboard', true ) !== '1'
			) {
				return '';
			}
			return $already_cataloged ? $this->normalize( $acct, $mode ) : $acct;
		} finally {
			\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release();
		}
	}

	/**
	 * Evict WordPress' whole per-user meta bucket before post-lock identity reads.
	 *
	 * wp_cache_delete() may return false simply because the bucket was not cached,
	 * which is still a successful freshness operation; only an unavailable or
	 * throwing cache primitive is treated as unverifiable.
	 */
	private function evictUserMetaCache( int $userId ): bool {
		if ( $userId <= 0 || ! function_exists( 'wp_cache_delete' ) ) {
			return false;
		}
		try {
			wp_cache_delete( $userId, 'user_meta' );
			return true;
		} catch ( \Throwable $exception ) {
			return false;
		}
	}

	/**
	 * spp_vendor_disconnected handler (bound by DokanIntegration): record that this
	 * vendor opted out of having their Dokan Stripe Express account auto-adopted, so
	 * an explicit disconnect sticks instead of being silently re-linked on the next
	 * transfer. A later Split Pay reconnection still works (it sets account_id, which
	 * resolves at step 1 ahead of adoption) — this only gates the auto-adopt step.
	 *
	 * @param int|string $userId
	 */
	public static function onVendorDisconnected( $userId ): void {
		$userId = (int) $userId;
		if (
			$userId > 0
			&& ! VendorConnectShortcode::userUsesSiteScopedStorage( $userId )
			&& \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_acquire()
		) {
			try {
				update_user_meta( $userId, self::ADOPT_OPTOUT_META, '1' );
			} finally {
				\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_state_lock_release();
			}
		}
	}

	/**
	 * The vendor's connected Stripe `acct_` id as stored by Dokan Pro, or '' when
	 * none is readable. A value is accepted ONLY when it begins `acct_`.
	 *
	 * Resolution order — confirmed against Dokan Pro 5.0.6 / Stripe Express module
	 * 3.11.2 (see reference_dokan_api_names memory):
	 *
	 *   1. Stripe Express (current, module ≥3.9.7) — an ARRAY under the mode-keyed
	 *      user meta `_dokan_stripe_express_account_info` (live) /
	 *      `_dokan_stripe_express_test_account_info` (test), field ['account_id'].
	 *      We read the variant matching SPLIT PAY's charge $mode so a test charge
	 *      never resolves a live acct: Dokan's own UserMeta::get_stripe_account_id()
	 *      keys off DOKAN's gateway testmode, which can differ from ours.
	 *   2. Stripe Express (pre-3.9.7) — the deprecated FLAT string meta
	 *      `_dokan_stripe_express_account_id` / `_dokan_stripe_express_test_account_id`.
	 *   3. Legacy "Stripe Connect" module — `dokan_connected_vendor_id`.
	 *
	 * When $mode is '' (a mode-agnostic probe) both Express variants are tried, and
	 * — as a last convenience — the closed-source accessor is used when loadable.
	 *
	 * @param int    $userId
	 * @param string $mode 'test'|'live'|'' (empty probes both modes).
	 */
	private function readDokanStripeAccount( int $userId, string $mode = '' ): string {
		// 1. Stripe Express account_info array (current storage), mode-aligned.
		foreach ( $this->expressMetaVariants( '_dokan_stripe_express_%s_account_info', '_dokan_stripe_express_account_info', $mode ) as $key ) {
			$info = get_user_meta( $userId, $key, true );
			if ( is_array( $info ) && isset( $info['account_id'] ) && is_string( $info['account_id'] ) && strpos( $info['account_id'], 'acct_' ) === 0 ) {
				return $info['account_id'];
			}
		}

		// 2. Deprecated flat Stripe Express meta (pre-module-3.9.7 onboarding).
		foreach ( $this->expressMetaVariants( '_dokan_stripe_express_%s_account_id', '_dokan_stripe_express_account_id', $mode ) as $key ) {
			$val = get_user_meta( $userId, $key, true );
			if ( is_string( $val ) && strpos( $val, 'acct_' ) === 0 ) {
				return $val;
			}
		}

		// 3. Legacy "Stripe Connect" module.
		$legacy = get_user_meta( $userId, 'dokan_connected_vendor_id', true );
		if ( is_string( $legacy ) && strpos( $legacy, 'acct_' ) === 0 ) {
			return $legacy;
		}

		// Final convenience: the closed-source accessor (keys off Dokan's own mode).
		if ( $mode === '' && class_exists( '\\WeDevs\\DokanPro\\Modules\\StripeExpress\\Support\\UserMeta' ) ) {
			$acct = \WeDevs\DokanPro\Modules\StripeExpress\Support\UserMeta::get_stripe_account_id( $userId );
			if ( is_string( $acct ) && strpos( $acct, 'acct_' ) === 0 ) {
				return $acct;
			}
		}

		return '';
	}

	/**
	 * The Stripe Express meta keys to probe for a mode, most-specific first. Dokan
	 * prefixes the test-mode key with `test_` (Helper::meta_key), so 'test' →
	 * `_dokan_stripe_express_test_*`, 'live' → `_dokan_stripe_express_*`, and ''
	 * (mode-agnostic) tries both.
	 *
	 * @return string[]
	 */
	private function expressMetaVariants( string $testTemplate, string $liveKey, string $mode ): array {
		$testKey = sprintf( $testTemplate, 'test' );
		if ( $mode === 'test' ) {
			return array( $testKey );
		}
		if ( $mode === 'live' ) {
			return array( $liveKey );
		}
		return array( $liveKey, $testKey );
	}

	/**
	 * Insert an adopted account into bsd_strp_accnt when absent. The Dokan adapter
	 * owns this adoption write (mirrors how onboarding catalogs an account). The
	 * mode is stamped via the column-guarded ConnectedAccounts::setAccountMode so
	 * a pre-migration-377 schema never fatals.
	 */
	private function catalog( string $acct, string $name, string $email, string $mode ): bool {
		if ( $mode === 'test' || $mode === 'live' ) {
			return $this->accounts->upsertAccountMembership( $acct, $mode, $name, $email )
				&& null !== $this->accounts->getAccountByIdAndMode( $acct, $mode );
		}

		// Dokan's mode-agnostic lookup cannot prove Test or Live. Preserve the
		// legacy unknown membership until an authoritative mode sync promotes it.
		if ( $this->accounts->getAccountById( $acct ) !== null ) {
			return true;
		}
		global $wpdb;
		$data = array( 'bsd_account_id' => $acct );
		if ( $name !== '' ) {
			$data['bsd_account_name'] = $name;
		}
		if ( $email !== '' ) {
			$data['bsd_account_email'] = $email;
		}
		return false !== $wpdb->insert( $wpdb->prefix . SPP_STRP_ACCNT_TABLE, $data )
			&& null !== $this->accounts->getAccountById( $acct );
	}
}
