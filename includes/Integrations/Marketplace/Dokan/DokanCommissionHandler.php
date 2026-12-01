<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

use SplitPay\Core\ConnectedAccounts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve a product's transfer % from DOKAN's own commission engine — the Dokan
 * analog of WCFMMembershipCommission. Used only in the auto-link path (when Split
 * Pay, not Dokan Stripe Express, is the payout rail and commission_source=dokan).
 *
 * Dokan's commission can be flat / percentage / combine / category and varies per
 * product + vendor, so rather than parse settings we ask Dokan directly:
 *   transfer% = get_earning_by_product( product, 'seller' ) / price × 100
 * resolved at RUNTIME (never written into product meta) so it always reflects the
 * vendor's current Dokan commission and a commission change needs no meta rewrite.
 *
 * Owns BOTH the percentage math and the spp_product_recipient_transfer callback the
 * adapter binds only when spp_dokan_commission_source === 'dokan'.
 *
 * @since 3.8.0
 */
class DokanCommissionHandler {

	private ?VendorAccountResolver $resolver;
	private ?ConnectedAccounts $accounts;

	/** @var array<string,float|null> per-request memo: site scope + productId => transfer% (or null). */
	private array $productCache = [];

	public function __construct( ?VendorAccountResolver $resolver = null, ?ConnectedAccounts $accounts = null ) {
		$this->resolver = $resolver;
		$this->accounts = $accounts;
	}

	/**
	 * The product's seller transfer % per Dokan's commission, or null when it can't
	 * be expressed cleanly (no Dokan, no price, error) — caller then falls back to
	 * the manual value.
	 */
	public function transferPercentForProduct( int $productId ): ?float {
		if ( $productId <= 0 ) {
			return null;
		}
		$cacheKey = $this->productCacheKey( $productId );
		if ( array_key_exists( $cacheKey, $this->productCache ) ) {
			return $this->productCache[ $cacheKey ];
		}

		$pct     = null;
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : null;
		$dokan   = function_exists( 'dokan' ) ? dokan() : null;

		// dokan()->commission resolves through a __get container magic method, so
		// isset() on it is ALWAYS false — read it directly and null-check the result.
		$commission = is_object( $dokan ) ? $dokan->commission : null;
		if ( $product && is_object( $commission ) && method_exists( $commission, 'get_earning_by_product' ) ) {
			$price = (float) $product->get_price();
			if ( $price > 0 ) {
				try {
					$earning = $commission->get_earning_by_product( $product, 'seller' );
					if ( is_numeric( $earning ) ) {
						$pct = max( 0.0, min( 100.0, ( (float) $earning / $price ) * 100 ) );
					}
				} catch ( \Throwable $e ) {
					$pct = null; // version mismatch / unexpected return → manual fallback
				}
			}
		}

		$this->productCache[ $cacheKey ] = $pct;
		return $pct;
	}

	/**
	 * Scope request-local commission memoization to the current subsite.
	 *
	 * Product ids can collide across multisite tables. The active blog id and
	 * table prefix keep one shared handler instance safe across switch_to_blog().
	 */
	private function productCacheKey( int $productId ): string {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return $blogId . '|' . $prefix . '|' . $productId;
	}

	/** Drop the per-request memo. */
	public function bustCache(): void {
		$this->productCache = [];
	}

	/**
	 * spp_product_recipient_transfer callback (bound only in dokan commission mode).
	 *
	 * Replaces a percentage-type recipient's % with the product's CURRENT Dokan-
	 * derived transfer %, rescaling the transfer amount + partial tax, and
	 * mode-normalizes the destination using the stripe_mode threaded into $settings.
	 * A null Dokan result leaves the row exactly as the manual calculation produced
	 * it.
	 *
	 * @param array $row      Transfer row from TransferCalculator.
	 * @param mixed $item     The TransferableItem (unused; kept for parity).
	 * @param mixed $idx      Recipient index (unused).
	 * @param array $settings Global settings (carries stripe_mode).
	 * @return array
	 */
	public function applyToRecipientRow( $row, $item, $idx, $settings ) {
		if ( ! is_array( $row ) ) {
			return $row;
		}

		$productId = (int) ( $row['product_id'] ?? 0 );
		$newPct    = $this->transferPercentForProduct( $productId );
		if ( $newPct === null ) {
			return $row; // no clean Dokan % → manual fallback
		}

		$wasPercentage = ( $row['transfer_type'] ?? 'percentage' ) === 'percentage';
		$productPrice  = (float) ( $row['product_price'] ?? 0 );
		$oldPct        = (float) ( $row['transfer_percentage_or_amount'] ?? 0 );

		$row['transfer_type']                 = 'percentage';
		$row['transfer_amount']               = $productPrice * ( $newPct / 100 );
		$row['transfer_percentage_or_amount'] = $newPct;

		if ( $wasPercentage && $oldPct > 0 ) {
			$row['account_wise_tax'] = (float) ( $row['account_wise_tax'] ?? 0 ) * ( $newPct / $oldPct );
		}

		$mode = (string) ( $settings['stripe_mode'] ?? '' );
		if ( ( $mode === 'test' || $mode === 'live' ) && ! empty( $row['connected_acc_id'] ) ) {
			$accounts = $this->accounts ?: ( $this->accounts = new ConnectedAccounts() );
			$resolved = $accounts->resolveAccountIdForVendor( (string) $row['connected_acc_id'], $mode );
			// Empty is an intentional fail-closed result for an unpaired mode.
			$row['connected_acc_id'] = (string) ( $resolved['id'] ?? '' );
		}

		return $row;
	}
}
