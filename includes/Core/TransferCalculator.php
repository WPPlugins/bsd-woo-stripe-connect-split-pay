<?php

namespace SplitPay\Core;

use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\TransferableItem;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TransferCalculator {

	private OrderAdapterInterface $orderAdapter;
	private array $settings;

	public function __construct( OrderAdapterInterface $orderAdapter, array $globalSettings ) {
		$this->orderAdapter = $orderAdapter;
		$this->settings     = array_merge(
			[
				'transfer_taxes'          => '0',
				'tax_transfer_type'       => 'partial',
				'coupon_adjust_transfers' => '0',
			],
			$globalSettings
		);
	}

	/**
	 * @param array $globalAccounts Rows from the connected-accounts table (bsd_connected_id_table).
	 * @return array Transfer plan with keys: total_global_transfer_amount, product_transfers,
	 *               global_shipping_amount, product_shipping_transfers, global_tax_total, all_taxes_array.
	 */
	public function calculate( array $globalAccounts ): array {
		$items   = $this->orderAdapter->getItems();
		$coupons = $this->parseCoupons();

		$fixedCartDiscount     = $coupons['fixed_cart'];
		$percentDiscount       = $coupons['percent'];
		$productCouponMap      = $coupons['product_discounts'];
		$shippingTotal         = $this->orderAdapter->getShippingTotal();
		$globalShippingAmount  = $shippingTotal;
		$allTaxesArray         = $this->orderAdapter->getTaxItems();
		$taxTransferType       = $this->settings['tax_transfer_type'];

		$globalDiscountedTotal = 0.0;
		$globalTax             = 0.0;
		$productTransfers      = [];
		$productShippingXfers  = [];
		$merchandiseTotal      = 0.0;
		$merchandiseTaxTotal   = 0.0;
		$merchandiseLines      = [];

		// Proportional basis for distributing a cart-wide fixed_cart discount across
		// ALL line items (global + product). Previously fixed_cart was subtracted only
		// from the global pool (below), so a PRODUCT-split order carrying a fixed_cart
		// coupon computed each product transfer on the FULL pre-discount line — and the
		// transfer then exceeded the discounted source charge, so Stripe rejected EVERY
		// transfer ("must not exceed the source amount"). Distributing the discount
		// per-item keeps each transfer base <= the discounted charge.
		$totalLineBasis = 0.0;
		foreach ( $items as $basisItem ) {
			$totalLineBasis += (float) $basisItem->line_total;
		}

		foreach ( $items as $item ) {
			$discountedLine = $this->applyItemCoupons( $item, $productCouponMap, $percentDiscount, $fixedCartDiscount, $totalLineBasis );
			$itemTaxTotal   = $this->sumTaxData( $item->tax_data );
			$isGlobalLine   = empty( $item->connected_accounts );
			// Sequential global splitting operates on merchandise only. Synthetic
			// fee rows have their own independent transfer path and must not enlarge
			// or consume this residual pool.
			if ( $item->product_type !== 'fee' ) {
				$merchandiseTotal    += $discountedLine;
				$merchandiseTaxTotal += $itemTaxTotal;
				$merchandiseLines[]   = [
					'order_item_id'     => isset( $item->order_item_id ) ? $item->order_item_id : 0,
					'ordered_product_id' => $item->ordered_product_id,
					'amount'            => (float) max( 0.0, $discountedLine ),
					// Preserve the exact 3.8.3 global-tax eligibility: product-split
					// lines contribute principal to sequential mode but not tax to the
					// legacy global-tax pool.
					'global_tax'        => $isGlobalLine ? (float) max( 0.0, $itemTaxTotal ) : 0.0,
				];
			}

			if ( $isGlobalLine ) {
				$globalDiscountedTotal += $discountedLine;

				// Global (non-product-split) item: its shipping belongs to the global
				// shipping pool — leave $globalShippingAmount untouched.
				$globalTax += $itemTaxTotal;
				continue;
			}

			$accountResults = $this->calculateProductAccountTransfers( $item, $discountedLine, $itemTaxTotal, $taxTransferType );

			if ( $taxTransferType === 'all' && ! empty( $accountResults ) ) {
				$accountResults = $this->redistributeTaxAll( $accountResults, $itemTaxTotal );
			}

			foreach ( $accountResults as $ar ) {
				$productTransfers[] = $ar;
			}

			// Remove from the global shipping pool ONLY the shipping actually
			// allocated to this product's per-product shipping transfers — NOT the
			// item's full shipping_cost. Modern WooCommerce (WC_Order::
			// get_item_shipping_amount) gives EVERY item a non-zero shipping_cost,
			// so subtracting the full cost for a product-split item that has NO
			// per-product shipping setting would silently drain the global pool and
			// strand that shipping on the platform (it goes to no vendor). By
			// subtracting only the transferred amount, a product item with no
			// per-product shipping leaves the global shipping pool intact (matching
			// pre-F2 behaviour), while a configured one excludes exactly its share —
			// so SUM(global shipping)+SUM(per-product shipping) == order shipping and
			// nothing is double-counted or stranded.
			$shippingResults = $this->calculateProductShippingTransfers( $item );
			foreach ( $shippingResults as $sr ) {
				$productShippingXfers[]  = $sr;
				$globalShippingAmount   -= (float) $sr['transfer_amount'];
			}
		}

		// fixed_cart is now distributed per-item in applyItemCoupons(); no separate
		// global-pool subtraction (that double-counted the global portion and never
		// reduced product transfer bases).

		$subtotal = $this->orderAdapter->getSubtotal();
		if ( $globalDiscountedTotal > $subtotal ) {
			$globalDiscountedTotal = $subtotal;
		}

		if ( $globalDiscountedTotal < 0 ) {
			$globalDiscountedTotal = 0.0;
		}

		return [
			'total_global_transfer_amount' => (float) $globalDiscountedTotal,
			'product_transfers'            => $productTransfers,
			'global_shipping_amount'       => (float) $globalShippingAmount,
			'product_shipping_transfers'   => $productShippingXfers,
			'global_tax_total'             => (float) $globalTax,
			'all_taxes_array'              => $allTaxesArray,
			// Audit-only inputs for opt-in sequential global subtotal splitting.
			// Existing gross fields and all shipping fields remain unchanged.
			'eligible_merchandise_total'   => (float) max( 0.0, $merchandiseTotal ),
			'eligible_merchandise_tax'     => (float) max( 0.0, $merchandiseTaxTotal ),
			// Exact ordered-line bases for SC-7471's signed sequential refund
			// attribution. Gross mode never reads this audit-only field.
			'eligible_merchandise_lines'   => $merchandiseLines,
		];
	}

	private function parseCoupons(): array {
		$fixedCart       = 0.0;
		$percentAmount  = 0.0;
		$productMap     = [];
		$coupons        = $this->orderAdapter->getCoupons();

		if ( $this->settings['coupon_adjust_transfers'] !== '1' ) {
			return [
				'fixed_cart'        => $fixedCart,
				'percent'           => $percentAmount,
				'product_discounts' => $productMap,
			];
		}

		foreach ( $coupons as $coupon ) {
			$type       = $coupon['discount_type'] ?? '';
			$discount   = (float) ( $coupon['discount'] ?? 0 );
			$amount     = (float) ( $coupon['discount_amount'] ?? 0 );
			$productIds = $coupon['product_ids'] ?? [];

			if ( empty( $productIds ) && $type === 'fixed_cart' ) {
				$fixedCart += $discount;
			} elseif ( empty( $productIds ) && $type === 'percent' ) {
				$percentAmount = $amount;
			} elseif ( ! empty( $productIds ) ) {
				foreach ( $productIds as $pid ) {
					$productMap[ $pid ] = $discount;
				}
			}
		}

		return [
			'fixed_cart'        => $fixedCart,
			'percent'           => $percentAmount,
			'product_discounts' => $productMap,
		];
	}

	private function applyItemCoupons( TransferableItem $item, array $productCouponMap, float $percentDiscount, float $fixedCartDiscount = 0.0, float $totalLineBasis = 0.0 ): float {
		// P0 (Issue 1): prefer WooCommerce's authoritative per-line
		// POST-coupon snapshot over re-parsing the live coupon. Gated on BOTH the
		// setting AND a non-null snapshot — the WC adapter always provides one, so
		// gating on the field alone would silently change behaviour for
		// coupon_adjust_transfers='0' stores. When taken, this bypasses the entire
		// parse-based distribution below (the snapshot is already net of every WC
		// coupon type), so the localized-discount_type / deleted-coupon /
		// multi-percent / percent-vs-fixed-asymmetry bugs cannot under-distribute.
		// The math below remains the FALLBACK for FluentCart and any null-snapshot
		// item.
		if ( $this->settings['coupon_adjust_transfers'] === '1' && $item->coupon_adjusted_line_total !== null ) {
			return max( 0.0, $item->coupon_adjusted_line_total );
		}

		$lineTotal = $item->line_total - $item->product_discount;

		if ( isset( $productCouponMap[ $item->product_id ] ) ) {
			$lineTotal -= $productCouponMap[ $item->product_id ];
		}

		if ( $percentDiscount > 0 ) {
			$lineTotal -= $item->line_total * ( $percentDiscount / 100 );
		}

		// This item's proportional share of a cart-wide fixed_cart discount, by line
		// value. Applies to product-split items too, so the transfer base never exceeds
		// the discounted source charge.
		if ( $fixedCartDiscount > 0 && $totalLineBasis > 0 ) {
			$lineTotal -= $fixedCartDiscount * ( (float) $item->line_total / $totalLineBasis );
		}

		return max( 0.0, $lineTotal );
	}

	private function sumTaxData( array $taxData ): float {
		$total = 0.0;
		foreach ( $taxData as $val ) {
			$total += (float) $val;
		}
		return $total;
	}

	/**
	 * Indexes to keep for a line item after collapsing byte-identical recipient
	 * rows (Issue 1). Two rows with the same (stored account id, type, value) can
	 * only be an accidental duplicate — a real second split to the same vendor
	 * differs in percentage/amount and therefore survives. Keeps the FIRST (lowest
	 * key) occurrence of each tuple. Returns a map of surviving idx => true so both
	 * the account-transfer and shipping-transfer passes drop the same rows in
	 * lockstep. Folds on the STORED id (pre mode-resolution) — deliberately does
	 * NOT collapse two distinct stored ids that resolve to the same destination
	 * (that mirrors the product path's existing no-destination-dedup contract).
	 *
	 * @return array<int|string,true>
	 */
	private function survivingAccountIndexes( TransferableItem $item ): array {
		$seen      = [];
		$surviving = [];

		foreach ( $item->connected_accounts as $idx => $accountId ) {
			// 3.8.0 (Issue 2 guard): a blank slot (empty stored account id) is not a
			// payable recipient — e.g. a parent blank-slot array that slipped through
			// (a:N:{i:…;s:0:"";}). Drop it here so BOTH the account and shipping passes
			// (which key off $surviving) skip it in lockstep and no empty-destination
			// transfer row is ever emitted.
			if ( '' === (string) $accountId ) {
				continue;
			}

			$type  = $item->transfer_types[ $idx ] ?? 'percentage';
			$value = ( $type === 'percentage' )
				? ( $item->transfer_percentages[ $idx ] ?? 0 )
				: ( $item->transfer_amounts[ $idx ] ?? 0 );

			$key = (string) $accountId . '|' . (string) $type . '|' . (string) $value;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ]      = true;
			$surviving[ $idx ] = true;
		}

		return $surviving;
	}

	/**
	 * Per-account transfer amounts for a single product-level item.
	 */
	private function calculateProductAccountTransfers(
		TransferableItem $item,
		float $discountedLine,
		float $itemTaxTotal,
		string $taxTransferType
	): array {
		$results = [];

		$surviving = $this->survivingAccountIndexes( $item );

		foreach ( $item->connected_accounts as $idx => $accountId ) {
			// Issue 1 (variable-product duplicate rows): a product-save bug could
			// persist byte-identical recipient rows on the parallel meta arrays. Each
			// such row would mint its OWN idempotency key (…_pp_0, …_pp_1) so Stripe
			// would NOT dedupe them — a silent double-pay. Collapse identical
			// (account|type|value) rows to their first occurrence before any transfer
			// is computed. A genuine second split to the same vendor differs in
			// percentage/amount → different key → preserved.
			if ( ! isset( $surviving[ $idx ] ) ) {
				continue;
			}

			$transferType = $item->transfer_types[ $idx ] ?? 'percentage';
			$accountTax   = 0.0;
			$transferAmt  = 0.0;
			$pctOrAmt     = 0.0;

			if ( $transferType === 'percentage' ) {
				$pct         = (float) ( $item->transfer_percentages[ $idx ] ?? 0 );
				$pctOrAmt    = $pct;
				$pctFactor   = $pct / 100;
				$transferAmt = $discountedLine * $pctFactor;

				if ( $taxTransferType === 'partial' ) {
					$accountTax = $itemTaxTotal * $pctFactor;
				}
			} else {
				$fixedAmt = (float) ( $item->transfer_amounts[ $idx ] ?? 0 );
				$totalFixed = $fixedAmt * $item->quantity;
				$pctOrAmt   = $totalFixed;

				if ( $discountedLine <= 0 ) {
					continue;
				}

				$transferAmt = min( $totalFixed, $discountedLine );

				if ( $taxTransferType === 'partial' && $item->unit_price > 0 ) {
					$accountTax = ( $fixedAmt / $item->unit_price ) * $itemTaxTotal;
				}
			}

			$row = [
				'product_id'                    => $item->product_id,
				'order_item_id'                 => isset( $item->order_item_id ) ? $item->order_item_id : 0,
				// T-REFUND2: carry the ORDERED line id alongside the RESOLVED product_id
				// so the log row (and thus refund reversal) can match on the id the
				// customer actually ordered. See TransferableItem::$ordered_product_id.
				'ordered_product_id'            => $item->ordered_product_id,
				'connected_acc_id'              => $accountId,
				'transfer_amount'               => (float) $transferAmt,
				'transfer_type'                 => $transferType,
				'transfer_percentage_or_amount' => $pctOrAmt,
				'account_wise_tax'              => (float) $accountTax,
				'product_type'                  => $item->product_type,
				'product_price'                 => $discountedLine,
				// 3.8.0 (F8): display-only columns for the Transfers tab (Item
				// Total / Item Tax). NOT used in any transfer-amount math.
				'item_total'                    => (float) $discountedLine,
				'item_tax_total'                => (float) $itemTaxTotal,
			];

			/**
			 * Filter a single product→recipient transfer row immediately before it
			 * joins the plan. This is PURE MATH, pre-Stripe, OUTSIDE the order lock /
			 * idempotency salt / transfer-create — so an override may change the
			 * percentage (and, via the threaded stripe_mode in $settings, the
			 * destination account) WITHOUT disturbing exactly-once / refund-reversal
			 * semantics.
			 *
			 * Core ships this as a PASS-THROUGH no-op so the engine edit is
			 * gate-agnostic and safe even with no marketplace present. The WCFM
			 * adapter (sc-7214) binds it only when spp_commission_source ===
			 * 'wcfm_membership' to resolve the vendor's transfer % from their
			 * current membership tier (100 − plan commission).
			 *
			 * @since 3.8.0
			 *
			 * @param array            $row      Transfer row: product_id, connected_acc_id,
			 *                                   transfer_amount, transfer_type,
			 *                                   transfer_percentage_or_amount, account_wise_tax,
			 *                                   product_type, product_price.
			 * @param TransferableItem $item     The line item being split.
			 * @param int|string       $idx      Recipient index within the item.
			 * @param array            $settings Global transfer settings (incl. stripe_mode).
			 */
			$filtered = apply_filters( 'spp_product_recipient_transfer', $row, $item, $idx, $this->settings );

			// Money-path guard: a malformed override can never corrupt the plan
			// structure — fall back to the unfiltered row unless the result is a
			// well-formed array carrying the two keys the rest of the pipeline reads.
			if ( is_array( $filtered ) && isset( $filtered['connected_acc_id'], $filtered['transfer_amount'] ) ) {
				// Preserve the exact 3.8.3 filter contract: a valid callback owns the
				// returned row, including any fields it deliberately omits. Only the
				// new 3.8.4 order-line identity is appended when absent so two separate
				// lines for the same product retain distinct manifest identities.
				if ( ! array_key_exists( 'order_item_id', $filtered ) ) {
					$filtered['order_item_id'] = $row['order_item_id'];
				}
				$results[] = $filtered;
			} else {
				$results[] = $row;
			}
		}

		return $results;
	}

	/**
	 * When tax_transfer_type = 'all', redistribute tax proportionally
	 * based on each account's share of the total product transfer.
	 */
	private function redistributeTaxAll( array $accountResults, float $itemTaxTotal ): array {
		$totalTransferForProduct = 0.0;
		foreach ( $accountResults as $ar ) {
			$totalTransferForProduct += $ar['transfer_amount'];
		}

		if ( $totalTransferForProduct <= 0 ) {
			return $accountResults;
		}

		foreach ( $accountResults as &$ar ) {
			$ratio                = $ar['transfer_amount'] / $totalTransferForProduct;
			$ar['account_wise_tax'] = $itemTaxTotal * $ratio;
		}
		unset( $ar );

		return $accountResults;
	}

	private function calculateProductShippingTransfers( TransferableItem $item ): array {
		$results          = [];
		$remainingShip    = $item->shipping_cost;
		$originalShipping = $item->shipping_cost;

		if ( $remainingShip <= 0 ) {
			return $results;
		}

		$surviving = $this->survivingAccountIndexes( $item );

		foreach ( $item->connected_accounts as $idx => $accountId ) {
			// Stay 1:1 with the deduped account rows (see calculateProductAccountTransfers).
			if ( ! isset( $surviving[ $idx ] ) ) {
				continue;
			}

			// 3.8.0 fix: shipping settings are stored as PARALLEL named arrays
			// ({types,percentages,amounts}) by WCOrderAdapter/FCOrderAdapter, indexed
			// by the same $idx as connected_accounts. The prior read of
			// shipping_transfer_settings[$idx] expected a per-row associative shape that
			// the adapters never produce, so every WooCommerce per-product shipping
			// transfer silently resolved to 0. Read the parallel arrays by $idx.
			$shipType = $item->shipping_transfer_settings['types'][ $idx ] ?? ( $item->transfer_types[ $idx ] ?? 'percentage' );
			$shipPct  = (float) ( $item->shipping_transfer_settings['percentages'][ $idx ] ?? 0 );
			$shipAmt  = (float) ( $item->shipping_transfer_settings['amounts'][ $idx ] ?? 0 );

			$transferShipCost = 0.0;
			$pctOrAmt         = 0.0;

			if ( $shipType === 'percentage' && $shipPct > 0 ) {
				$pctOrAmt         = $shipPct;
				$transferShipCost = $originalShipping * ( $shipPct / 100 );
				$transferShipCost = min( $transferShipCost, $remainingShip );
			} elseif ( $shipType === 'amount' && $shipAmt > 0 ) {
				$pctOrAmt         = $shipAmt;
				$transferShipCost = min( $shipAmt, $remainingShip );
			}

			if ( $transferShipCost <= 0 ) {
				continue;
			}

			$transferShipCost = (float) number_format( $transferShipCost, 2, '.', '' );
			$remainingShip   -= $transferShipCost;

			$results[] = [
				'product_id'                    => $item->product_id,
				// T-REFUND2: carry the ORDERED line id alongside the RESOLVED product_id
				// so a per-product shipping refund can match on the ordered id too. Routed
				// by KIND first in reversal, but kept for parity with the subtotal row.
				'ordered_product_id'            => $item->ordered_product_id,
				// Email-only identity: keep legacy shipping journal/manifest keys unchanged.
				'email_order_item_id'           => $item->order_item_id,
				'connected_acc_id'              => $accountId,
				'transfer_amount'               => $transferShipCost,
				'transfer_type'                 => $shipType,
				'transfer_percentage_or_amount' => $pctOrAmt,
			];
		}

		return $results;
	}
}
