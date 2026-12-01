<?php

namespace SplitPay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TransferableItem {

	public int $product_id;
	public string $product_type;
	public int $quantity;
	public float $unit_price;
	public float $line_total;
	public float $product_discount;
	public array $tax_data;
	public float $shipping_cost;
	public array $connected_accounts;
	public array $transfer_types;
	public array $transfer_percentages;
	public array $transfer_amounts;
	public array $shipping_transfer_settings;
	public string $transfer_level;
	/**
	 * WooCommerce's authoritative per-line POST-coupon, ex-tax total (whole line,
	 * net of PEWC paid extras). When non-null AND coupon_adjust_transfers === '1',
	 * TransferCalculator uses this directly as the transfer base instead of
	 * re-parsing the live coupon — robust to WPML-localized discount_type strings
	 * (e.g. 'percentuale'), coupon deletion/edit, multiple stacked coupons, and the
	 * percent/fixed-cart asymmetry. Null for adapters that don't provide a snapshot
	 * (FluentCart), which fall back to the parseCoupons math.
	 */
	public ?float $coupon_adjusted_line_total;
	/**
	 * T-REFUND2: the id of the line the customer actually ORDERED — the variation
	 * id for a variation, else the product id — captured BEFORE any resolution
	 * (parent-inheritance / WPML / WCML) re-points $product_id to the post that
	 * carries the split config. $product_id is the RESOLVED meta id (which the
	 * config is read from); this is the ORDERED id the refund side reports via
	 * WC_Order_Item_Product::get_variation_id()/get_product_id(). They differ for
	 * WPML translations, parent-inherited variable splits, and WCML variations, and
	 * the refund matcher keys its per-product fraction map by the ORDERED id — so
	 * the log row must carry this to match. Defaults to 0 for adapters that don't
	 * supply it (FluentCart), which then degrades to product_id / gross-ratio
	 * matching exactly as before.
	 */
	public int $ordered_product_id;
	/**
	 * WooCommerce order-item id for this exact purchased line. Unlike
	 * ordered_product_id, this remains unique when the same product appears in
	 * two separate order lines. Sequential global splits use it only for their
	 * immutable line-contribution/refund map. Adapters without Woo-style line
	 * refunds leave it at 0.
	 */
	public int $order_item_id = 0;

	public function __construct(
		int $product_id = 0,
		string $product_type = '',
		int $quantity = 0,
		float $unit_price = 0.0,
		float $line_total = 0.0,
		float $product_discount = 0.0,
		array $tax_data = [],
		float $shipping_cost = 0.0,
		array $connected_accounts = [],
		array $transfer_types = [],
		array $transfer_percentages = [],
		array $transfer_amounts = [],
		array $shipping_transfer_settings = [],
		string $transfer_level = '',
		?float $coupon_adjusted_line_total = null,
		int $ordered_product_id = 0
	) {
		$this->product_id                = $product_id;
		$this->product_type              = $product_type;
		$this->quantity                  = $quantity;
		$this->unit_price                = $unit_price;
		$this->line_total                = $line_total;
		$this->product_discount          = $product_discount;
		$this->tax_data                  = $tax_data;
		$this->shipping_cost             = $shipping_cost;
		$this->connected_accounts        = $connected_accounts;
		$this->transfer_types            = $transfer_types;
		$this->transfer_percentages      = $transfer_percentages;
		$this->transfer_amounts          = $transfer_amounts;
		$this->shipping_transfer_settings = $shipping_transfer_settings;
		$this->transfer_level            = $transfer_level;
		$this->coupon_adjusted_line_total = $coupon_adjusted_line_total;
		$this->ordered_product_id        = $ordered_product_id;

		// PHP preserves extra positional arguments for user-defined methods even
		// though they are absent from Reflection. Accept an internal 17th value as
		// the additive 3.8.4 line identity without changing the exact 3.8.3 public
		// constructor signature used by third-party child classes.
		$arguments = func_get_args();
		if ( isset( $arguments[16] ) ) {
			$this->order_item_id = (int) $arguments[16];
		}
	}
}
