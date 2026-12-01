<?php

namespace SplitPay\Integrations\WooCommerce\Adapters;

use Automattic\WooCommerce\Utilities\OrderUtil;
use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\TransferableItem;
use SplitPay\Core\CurrencyHelper;
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
final class ProductSettingsSnapshotException extends \RuntimeException {
}

class WCOrderAdapter implements OrderAdapterInterface {
    /**
     * 3.8.5: WooCommerce refund ids made before this order's first successful
     * Split Pay transfer (e.g. while "Delay transfers until Completed" held it).
     * Their amounts are excluded from that transfer, and later refunds reverse
     * relative to what was actually paid. Absent on orders with no such refund.
     */
    public const PRETRANSFER_REFUNDS_META = '_spp_pretransfer_refund_ids';

    /**
     * 3.8.7: what the order's shipping charged each shipping class, saved at checkout when
     * "Split product shipping by shipping class" is on (shippingClassCharges()).
     */
    public const SHIPPING_CLASS_CHARGES_META = '_spp_shipping_class_charges';

    /** @var array<string,mixed>|null */
    private $preTransferRefundBasis = null;

    private \WC_Order $order;

    private string $requestBody;

    public function __construct( \WC_Order $order, string $requestBody = '' ) {
        $this->order = $order;
        $this->requestBody = $requestBody;
    }

    public function getOrderId() : int {
        return $this->order->get_id();
    }

    /** Exact persisted gateway slug used by signed legacy-migration scopes. */
    public function getPaymentMethod() : string {
        return (string) $this->order->get_payment_method();
    }

    /** Exact persisted Woo order creation time used by post-opt-in money gates. */
    public function getCreatedTimestamp() : int {
        $date = $this->order->get_date_created();
        if ( !$date instanceof \DateTimeInterface ) {
            return 0;
        }
        $timestamp = $date->getTimestamp();
        return ( is_int( $timestamp ) && $timestamp > 0 ? $timestamp : 0 );
    }

    /** @return TransferableItem[] */
    public function getItems() : array {
        $snapshot_generation = $this->beginProductSettingsSnapshot();
        $items = [];
        // F2 (per-product shipping): WooCommerce stores shipping at the ORDER
        // level, never per line item, so the adapter must DERIVE each item's
        // shipping from its shipping class — exactly as the pre-3.7.0 engine did
        // (class-bsd-split-pay-stripe-connect-woo.php:869-1090). Without this every
        // TransferableItem carried shipping_cost = 0.0 and
        // TransferCalculator::calculateProductShippingTransfers() returned [] for
        // every item, so per-product shipping transfers never fired.
        //
        // We resolve the order's selected flat-rate method instances ONCE (legacy
        // :869-887) and reuse them for every line.
        //
        // M2 (T-APPORTION): the per-item shipping BASE is an order-level largest-
        // remainder (Hamilton) apportionment computed ONCE in apportionShipping()
        // (integer minor units), so the per-item bases sum EXACTLY to
        // toStripeAmount(get_shipping_total()). The former independent per-row
        // rounding drifted ±1–2 cents from the shipping collected (3×6.33=18.99 came
        // up EUR 0.01 short; 6×3.17=19.02 came up EUR 0.02 over). The Stripe source-
        // amount invariant remains enforced downstream by construction —
        // TransferCalculator subtracts each product item's shipping_cost from the
        // global pool and caps each per-product shipping transfer at the item's OWN
        // shipping (min(..., $remainingShip)) — so SUM(global shipping) +
        // SUM(per-product shipping) <= get_shipping_total() <= charge.
        $shipping_data = $this->resolveSelectedShippingMethods();
        $apportioned_shipping = $this->apportionShipping();
        // sc-6999 (PRO): field-value → connected-account routing rules, resolved
        // ONCE per order (null unless the premium build has the feature enabled
        // with a usable identifier + rules — see resolveFieldRouting()). The
        // order-level checkout-field fallback is resolved lazily, at most once,
        // only when some line has no line-item match (null = not yet resolved).
        $field_routing = $this->resolveFieldRouting();
        $order_field_route = null;
        foreach ( $this->order->get_items() as $item ) {
            if ( function_exists( 'wc_pb_is_bundled_order_item' ) && wc_pb_is_bundled_order_item( $item ) ) {
                continue;
            }
            $product = $item->get_product();
            if ( !$product ) {
                continue;
            }
            $product_id = $item->get_product_id();
            $meta_id = $product_id;
            $wpml_element_type = 'product';
            if ( $product->is_type( 'variation' ) || $product->is_type( 'subscription_variation' ) ) {
                $meta_id = $product->get_id();
                $wpml_element_type = 'product_variation';
            }
            // T-REFUND2: snapshot the ORDERED id NOW — the variation id for a
            // variation ($product->get_id()), else the product id — BEFORE any of the
            // resolution blocks below (parent-inheritance, WPML/Polylang, WCML) can
            // re-point $meta_id to a DIFFERENT post that carries the split config.
            // $meta_id is the RESOLVED id the config is read from; $ordered_meta_id is
            // the id the refund side reports for this same line via
            // WC_Order_Item_Product::get_variation_id()/get_product_id() (see
            // buildLineRefundMap()). For WPML translations, parent-inherited variable
            // splits, and WCML variations these diverge, and the refund matcher keys
            // its fraction map by the ORDERED id — so the log row must carry it to
            // match. A no-op ($ordered_meta_id === $meta_id) on every non-translated,
            // per-variation-configured store.
            $ordered_meta_id = $meta_id;
            $quantity = $item->get_quantity();
            // 3.7.3 fix (Carlos Lozano / sc-7170): use the order LINE ITEM subtotal as
            // the source of truth for product price, not $product->get_price(). The
            // product's get_price() returns the BASE / default price configured on the
            // product (e.g. $1 for a "Name Your Price" / WPC NYP product), not what
            // the customer actually paid. Customer-chosen-price plugins (WPC Name Your
            // Price, WooCommerce Name Your Price, Subscriptions with custom prices,
            // dynamic-pricing rules, etc.) all capture the final price in the line-
            // item subtotal. Reading $product->get_price() caused percentage transfers
            // to be computed against the $1 base, so 80% of a $100 chosen-price order
            // transferred only $0.80 instead of $80. Symptom reported by Carlos Lozano
            // on May 19 2026 for his WPC Name Your Price marketplace setup.
            $line_subtotal = (float) $item->get_subtotal();
            $product_price = ( $quantity > 0 ? $line_subtotal / $quantity : (float) $product->get_price() );
            $wapf_meta = $item->get_meta( '_wapf_meta', true );
            if ( !empty( $wapf_meta ) && !empty( $wapf_meta['settings'] ) ) {
                $formatted_meta = $item->get_all_formatted_meta_data();
                foreach ( $formatted_meta as $formatted ) {
                    if ( isset( $wapf_meta['settings'][$formatted->key][0]['field'] ) ) {
                        $field_key = $wapf_meta['settings'][$formatted->key][0]['field'];
                        if ( isset( $wapf_meta['fields'][$field_key]['values'][0]['calc_price'] ) ) {
                            // APFW custom field add-on already part of the line subtotal
                            // for current WC versions, but keep the legacy add-back for
                            // older configurations where the addon stores extras separately.
                            $apfw_extra = (float) $wapf_meta['fields'][$field_key]['values'][0]['calc_price'];
                            $line_from_addon = ($product_price + $apfw_extra) * $quantity;
                            if ( $line_from_addon > $line_subtotal ) {
                                $product_price = $product_price + $apfw_extra;
                            }
                        }
                    }
                }
            }
            // Issue 2: a WPML/Polylang TRANSLATION of a product is
            // a separate post with its own (usually empty) postmeta, so reading the split
            // meta off the ordered translation id finds nothing and no transfer fires.
            //
            // FALLBACK, NOT OVERRIDE: the ordered post's own config ALWAYS wins. We only
            // resolve to the default-language source when the ORDERED post carries no
            // connected-account config of its own. This preserves byte-identical behavior
            // for every store that already pays a vendor — including WPML "Translatable"
            // setups where the merchant deliberately configured the split fields on the
            // secondary-language post the customer actually orders (the plugin's save path
            // writes meta to whichever post the merchant edits, with no translation
            // awareness), and per-language configurations where each locale routes to a
            // different vendor. Only the reported case — ordered translation EMPTY but the
            // default-language original configured — is redirected.
            //
            // Read-only: saved meta is never mutated or synced, so upgrade and downgrade
            // leave every field exactly as saved. Strict no-op (same id, identical seven
            // reads) when neither WPML nor Polylang is active.
            $ordered_state = $this->runtimeProductSettingsState( $meta_id );
            $ordered_accounts = $ordered_state['values']['accounts'];
            if ( empty( array_filter( (array) $ordered_accounts ) ) ) {
                $ordered_accounts = [];
            }
            // 3.8.0 (variation → parent inheritance): a variable product's split is
            // normally configured per-VARIATION (the dedicated per-variation fields,
            // which always win — read above). But the SPP product tab can be exposed
            // on variable products (the Dokan adapter adds show_if_variable), letting a
            // merchant set the split on the PARENT. If the ordered VARIATION carries no
            // split of its own, inherit the parent product's split so a parent-level
            // configuration still pays out. Read-only fallback (variation config always
            // wins); a no-op for variations that have their own split or for non-variations.
            if ( empty( $ordered_accounts ) && ($product->is_type( 'variation' ) || $product->is_type( 'subscription_variation' )) ) {
                $parent_id = (int) $product->get_parent_id();
                if ( $parent_id > 0 ) {
                    $parent_state = $this->runtimeProductSettingsState( $parent_id );
                    $parent_accounts = $parent_state['values']['accounts'];
                    // Treat an all-blank-slot array (e.g. a:2:{i:989870;s:0:"";i:0;s:0:"";})
                    // as EMPTY: it is a non-empty PHP array so a bare ! empty() would adopt
                    // it as a usable parent config and emit empty-destination transfers.
                    if ( !empty( array_filter( (array) $parent_accounts ) ) ) {
                        $meta_id = $parent_id;
                        $ordered_accounts = $parent_accounts;
                    }
                }
            }
            if ( empty( $ordered_accounts ) ) {
                $meta_id = self::resolveMetaSourceId( $meta_id, $wpml_element_type );
                // Compose the two fallbacks: if translation resolution landed on a
                // default-language VARIATION that itself carries no split, inherit its
                // parent product's split — so a parent-configured split on a WPML store
                // still pays out for a secondary-language order. Latent (no-op for the
                // variations-based store, whose splits live on the variations); guarded the
                // same blank-slot way as above.
                $resolved_state = $this->runtimeProductSettingsState( $meta_id );
                $resolved_accounts = $resolved_state['values']['accounts'];
                if ( empty( array_filter( (array) $resolved_accounts ) ) ) {
                    $resolved_parent = (int) wp_get_post_parent_id( $meta_id );
                    if ( $resolved_parent > 0 ) {
                        $resolved_parent_state = $this->runtimeProductSettingsState( $resolved_parent );
                        if ( !empty( array_filter( (array) $resolved_parent_state['values']['accounts'] ) ) ) {
                            $meta_id = $resolved_parent;
                        }
                    }
                }
            }
            $runtime_settings = $this->runtimeProductSettingsState( $meta_id );
            $connected_accounts = $runtime_settings['values']['accounts'];
            $transfer_types = $runtime_settings['values']['transfer_types'];
            $transfer_percentages = $runtime_settings['values']['transfer_percentages'];
            $transfer_amounts = $runtime_settings['values']['transfer_amounts'];
            if ( empty( array_filter( (array) $connected_accounts ) ) ) {
                $connected_accounts = [];
            }
            // sc-6999 (PRO): conditional destination. When the customer's selected
            // field value maps to a rule, ONLY the FIRST nonempty product-recipient
            // slot's DESTINATION changes — the slot's array key and every aligned
            // percentage/fixed/tax/shipping value stay untouched, so the transfer
            // AMOUNT math is byte-identical either way. Products with no product-
            // level split are never routed (no invented amounts or recipients:
            // transfer_level stays 'global' below and the global pass is unchanged).
            // Precedence: mapped line value → mapped order value → existing
            // destination. Malformed metadata or any throw is an exact no-op.
            // Refund-safe with zero refund changes: reversals read the executed
            // transfer_destination back from the log rows, never recomputed.
            if ( null !== $field_routing && !empty( $connected_accounts ) && is_array( $connected_accounts ) ) {
                try {
                    $spp_fv_routed = $this->lineFieldRoute( $item, $field_routing );
                    if ( '' === $spp_fv_routed ) {
                        if ( null === $order_field_route ) {
                            $order_field_route = $this->orderFieldRoute( $field_routing );
                        }
                        $spp_fv_routed = $order_field_route;
                    }
                    if ( '' !== $spp_fv_routed ) {
                        foreach ( $connected_accounts as $spp_fv_slot => $spp_fv_existing ) {
                            if ( is_scalar( $spp_fv_existing ) && '' !== trim( (string) $spp_fv_existing ) ) {
                                $connected_accounts[$spp_fv_slot] = $spp_fv_routed;
                                break;
                                // First nonempty slot ONLY; sparse keys preserved.
                            }
                        }
                    }
                } catch ( \Throwable $e ) {
                    // Exact no-op: routing must never change money behavior on error.
                }
            }
            $shipping_types = $runtime_settings['values']['shipping_types'];
            $shipping_percentages = $runtime_settings['values']['shipping_percentages'];
            if ( $product->is_type( 'variation' ) || $product->is_type( 'subscription_variation' ) ) {
                $shipping_amounts = $runtime_settings['values']['shipping_amount_legacy'];
                $has_legacy_shipping_amount = false;
                if ( is_array( $shipping_amounts ) ) {
                    foreach ( $shipping_amounts as $shipping_amount ) {
                        if ( is_scalar( $shipping_amount ) && '' !== trim( (string) $shipping_amount ) ) {
                            $has_legacy_shipping_amount = true;
                            break;
                        }
                    }
                }
                if ( !$has_legacy_shipping_amount ) {
                    // 3.8.1 copied product-level defaults to the modern key.
                    // Preserve those existing routes until the variation is saved
                    // again, when both compatibility keys are synchronized.
                    $shipping_amounts = $runtime_settings['values']['shipping_amount_modern'];
                }
            } else {
                $shipping_amounts = $runtime_settings['values']['shipping_amount_modern'];
            }
            $transfer_level = ( empty( $connected_accounts ) ? 'global' : 'product' );
            $get_taxes = $item->get_taxes();
            $tax_total = [];
            if ( is_array( $get_taxes ) && isset( $get_taxes['total'] ) && is_array( $get_taxes['total'] ) ) {
                $tax_total = $get_taxes['total'];
                foreach ( $tax_total as $tax_amount ) {
                    if ( !is_numeric( $tax_amount ) || !is_finite( (float) $tax_amount ) ) {
                        $tax_total = [];
                        break;
                    }
                }
            }
            // Prefer the line subtotal exactly so coupons applied by WC don't double-up.
            $line_total = ( $line_subtotal > 0 ? $line_subtotal : $product_price * $quantity );
            $product_discount = 0.0;
            // F1 (PEWC — Product Extras for WooCommerce / Product Add-Ons Ultimate):
            // PEWC folds each paid add-on field's price INTO the product's line price
            // (it set_price()s the cart item), so the add-on is already part of
            // $line_total above. The PEWC pass in TransferEngine pays those add-ons
            // SEPARATELY to each add-on group's `spp_connected_accounts` vendor, so the
            // add-on amount is netted out of the product/global split base here — the
            // add-on money is therefore allocated EXACTLY ONCE: the transfer sum stays
            // <= the charge, only the add-on's DESTINATION moves to the group vendor.
            // The SAME field prices are netted here and transferred there
            // (paidProductExtraFields()), so the two can never diverge. No-op unless
            // PEWC is active.
            $paid_extras_total = $this->sumPaidProductExtras( $item );
            if ( $paid_extras_total > 0 ) {
                $line_total = max( 0.0, $line_total - $paid_extras_total );
            }
            // P0 (Issue 1, WPML-localized coupon): the authoritative
            // per-line POST-coupon, ex-tax base is WooCommerce's own stored line
            // total — the SAME value the refund-reversal path trusts (TransferEngine
            // origBase). When coupon_adjust_transfers='1', TransferCalculator uses
            // this snapshot instead of re-parsing the live WC_Coupon, so a localized
            // discount_type ('percentuale'), a deleted/edited coupon, multiple
            // stacked percent coupons, and the percent/fixed asymmetry can no longer
            // under-distribute the discount and over-transfer past the charge.
            // Whole-line (never per-unit, so the fixed-amount min() branch stays
            // correct); net the PEWC paid extras for symmetry with $line_total above
            // (those are paid separately to the add-on group vendor).
            $coupon_adjusted_line_total = max( 0.0, (float) $item->get_total() - $paid_extras_total );
            // Legacy-exact per-item shipping derivation. $product_price here already
            // includes any APFW (_wapf_meta) add-back applied above, matching the
            // legacy [fee] base which multiplied the APFW-adjusted price by qty
            // (class-bsd-...php:1023 then :1056).
            $shipping_cost = $this->deriveProductWiseShippingCost(
                $item,
                $product,
                $quantity,
                $product_price,
                $shipping_data,
                $apportioned_shipping
            );
            // 3.8.5: exclude what the customer was refunded before the first transfer,
            // so a held (delayed) or not-yet-paid transfer never pays out refunded goods.
            $pre = $this->preTransferRefundBasis();
            if ( $pre['ids'] !== [] ) {
                $pre_line = $pre['lines'][(int) $item->get_id()] ?? null;
                $keep = $this->preTransferKeep( $item );
                $line_total = $line_total * $keep;
                $coupon_adjusted_line_total = $coupon_adjusted_line_total * $keep;
                foreach ( $tax_total as $rate_id => $tax_amount ) {
                    $refunded_tax = (float) ($pre_line['tax_by_rate'][$rate_id] ?? 0.0);
                    $tax_total[$rate_id] = max( 0.0, abs( (float) $tax_amount ) - $refunded_tax ) * $pre['gross_keep'];
                }
                // Only whole refunded units reduce the quantity used by per-unit fixed splits.
                $paid_line = abs( (float) $item->get_total() );
                if ( null !== $pre_line && $pre_line['qty'] > 0 && $quantity > 0 && $paid_line > 0 ) {
                    $whole_units = (int) floor( $pre_line['principal'] / ($paid_line / $quantity) + 1.0E-9 );
                    $quantity = max( 0, $quantity - min( $pre_line['qty'], $whole_units ) );
                }
                $shipping_cost = $shipping_cost * $pre['shipping_keep'] * $pre['gross_keep'];
                $this->announcePreTransferRefunds( $pre );
            }
            $transferableItem = new TransferableItem(
                $meta_id,
                $product->get_type(),
                $quantity,
                $product_price,
                $line_total,
                $product_discount,
                $tax_total,
                $shipping_cost,
                ( is_array( $connected_accounts ) ? $connected_accounts : [] ),
                ( is_array( $transfer_types ) ? $transfer_types : [] ),
                ( is_array( $transfer_percentages ) ? $transfer_percentages : [] ),
                ( is_array( $transfer_amounts ) ? $transfer_amounts : [] ),
                [
                    'types'       => ( is_array( $shipping_types ) ? $shipping_types : [] ),
                    'percentages' => ( is_array( $shipping_percentages ) ? $shipping_percentages : [] ),
                    'amounts'     => ( is_array( $shipping_amounts ) ? $shipping_amounts : [] ),
                ],
                $transfer_level,
                $coupon_adjusted_line_total,
                // T-REFUND2: the ORDERED line id (pre-resolution), so a line-item refund
                // reverses the correct vendor even when the config was read from a
                // different (parent / default-language / WCML-source) post id.
                $ordered_meta_id
            );
            // SC-7471: the exact order-line id (not merely product id), so two
            // lines containing the same product remain independently refundable in
            // a sequential global transfer. Assign after construction to preserve
            // TransferableItem's exact 3.8.3 public constructor contract.
            $transferableItem->order_item_id = (int) $item->get_id();
            $items[] = $transferableItem;
        }
        // Native order-fee routing (opt-in, Talha). WooCommerce keeps ORDER-LEVEL fees
        // as WC_Order_Item_Fee objects under get_items('fee') — NOT get_items()
        // (line_item), so the loop above never sees them and a fee could not be routed
        // to a vendor. When the merchant maps a fee NAME to a connected account via the
        // spp_fee_routing option (Global Transfer Settings tab), emit one synthetic
        // PRODUCT-level TransferableItem per matching fee line so it rides the normal
        // product-transfer pass — the SAME ceiling / idempotency / refund machinery as
        // a real product split, with NO engine or calculator change. The synthetic item
        // is shaped exactly like a real percentage product split (one account, one
        // percentage, product_id 0, no shipping, no tax), so TransferCalculator handles
        // it identically.
        //
        // STRICT NO-OP when unconfigured: an empty/absent option yields no rules, the
        // fee loop matches nothing, and $items is returned exactly as before.
        $fee_items = $this->order->get_items( 'fee' );
        // Read the routing option ONLY when the order actually carries fee lines — the
        // overwhelming majority of orders have none, so this stays a zero-read no-op for
        // them and getItems() takes on no option read on the common path.
        $fee_routing = ( !empty( $fee_items ) ? get_option( 'spp_fee_routing', array() ) : array() );
        if ( is_array( $fee_routing ) && !empty( $fee_routing ) ) {
            // Normalise the saved rules into a lookup: lower-cased, trimmed fee name =>
            // [ account (stored id), percent ]. Incomplete rows (no name / no account)
            // and non-positive percentages are dropped here; the first rule wins per
            // fee name so a duplicated row can never emit a second transfer on one fee.
            $fee_rules = array();
            foreach ( $fee_routing as $rule ) {
                if ( !is_array( $rule ) ) {
                    continue;
                }
                $rule_name = ( isset( $rule['fee_name'] ) ? trim( (string) $rule['fee_name'] ) : '' );
                $rule_account = ( isset( $rule['account'] ) ? trim( (string) $rule['account'] ) : '' );
                if ( $rule_name === '' || $rule_account === '' ) {
                    continue;
                }
                $rule_percent = ( isset( $rule['percent'] ) && $rule['percent'] !== '' ? (float) $rule['percent'] : 100.0 );
                if ( $rule_percent <= 0 ) {
                    continue;
                }
                if ( $rule_percent > 100 ) {
                    $rule_percent = 100.0;
                }
                $rule_key = strtolower( $rule_name );
                if ( !isset( $fee_rules[$rule_key] ) ) {
                    $fee_rules[$rule_key] = array(
                        'account' => $rule_account,
                        'percent' => $rule_percent,
                    );
                }
            }
            if ( !empty( $fee_rules ) ) {
                foreach ( $fee_items as $fee ) {
                    if ( !$fee instanceof \WC_Order_Item_Fee ) {
                        continue;
                    }
                    // Ex-tax fee amount (v1 ignores fee tax). Guard: SKIP fees with
                    // total <= 0 — WooCommerce uses NEGATIVE fees as discounts, so a
                    // zero/negative fee must never emit a transfer.
                    $fee_total = (float) $fee->get_total() * $this->preTransferKeep( $fee );
                    if ( $fee_total <= 0 ) {
                        continue;
                    }
                    $fee_key = strtolower( trim( (string) $fee->get_name() ) );
                    if ( !isset( $fee_rules[$fee_key] ) ) {
                        continue;
                    }
                    $fee_rule = $fee_rules[$fee_key];
                    $items[] = new TransferableItem(
                        0,
                        // product_id — synthetic fee, no product.
                        'fee',
                        // product_type.
                        1,
                        // quantity.
                        $fee_total,
                        // unit_price (unused by the percentage path; qty 1).
                        $fee_total,
                        // line_total — the fee, ex-tax.
                        0.0,
                        // product_discount.
                        array(),
                        // tax_data — v1 routes the fee ex-tax.
                        0.0,
                        // shipping_cost — a fee has none.
                        array($fee_rule['account']),
                        // connected_accounts — the configured vendor.
                        array('percentage'),
                        // transfer_types.
                        array($fee_rule['percent']),
                        // transfer_percentages — configured % (default 100).
                        array(),
                        // transfer_amounts.
                        array(
                            'types'       => array(),
                            'percentages' => array(),
                            'amounts'     => array(),
                        ),
                        'product',
                        // transfer_level — rides the product pass.
                        null,
                        // coupon_adjusted_line_total — no snapshot for a fee.
                        0
                    );
                }
            }
        }
        /**
         * Lets marketplace adapters append per-item recipients at transfer time
         * WITHOUT mutating saved product meta — e.g. the Dokan adapter injects a
         * product's "Supplier Vendor" as an extra recipient row, resolved fresh in
         * the charge mode. Mutate the public TransferableItem arrays in place
         * (connected_accounts + the index-aligned transfer_types/percentages/amounts).
         *
         * @since 3.8.0
         * @param TransferableItem[] $items
         * @param \WC_Order          $order
         */
        $items = apply_filters( 'spp_order_items', $items, $this->order );
        $this->finishProductSettingsSnapshot( $snapshot_generation );
        if ( !is_array( $items ) ) {
            throw new ProductSettingsSnapshotException('Split Pay could not build a valid product recipient snapshot.');
        }
        return $items;
    }

    /** Start a fresh stable generation before reading any checkout routing tuple. */
    private function beginProductSettingsSnapshot() : string {
        $refresh = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_cache_refresh';
        $read = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read';
        $stable = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
        try {
            if ( !function_exists( $refresh ) || !function_exists( $read ) || !function_exists( $stable ) ) {
                throw new \RuntimeException('Product settings consistency helpers are unavailable.');
            }
            $refresh();
            $generation = (string) $read();
            if ( !$stable( $generation ) ) {
                throw new \RuntimeException('Product settings are currently being written.');
            }
            return $generation;
        } catch ( \Throwable $error ) {
            throw new ProductSettingsSnapshotException('Split Pay product recipient settings are changing.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Third argument is the previous Throwable, not rendered output.
        }
    }

    /**
     * Fresh complete raw state for one possible runtime source.
     *
     * Pre-3.8.4 metadata can legitimately be scalar because the public save
     * filters were historically persisted verbatim. Checkout must retain the
     * 3.8.3 read contract: scalar account state still participates in source and
     * transfer-level selection, while each non-array routing field is passed to
     * TransferableItem as an empty array. Promoting a scalar to slot zero here
     * would invent a recipient or amount that 3.8.3 never executed.
     */
    private function runtimeProductSettingsState( int $product_id ) : array {
        $read = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_runtime_raw_state';
        try {
            $state = ( function_exists( $read ) ? $read( $product_id ) : false );
            if ( !is_array( $state ) ) {
                throw new \RuntimeException('Product settings tuple is unavailable.');
            }
            return $state;
        } catch ( \Throwable $error ) {
            throw new ProductSettingsSnapshotException('Split Pay could not read a complete product recipient settings tuple.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Third argument is the previous Throwable, not rendered output.
        }
    }

    /** Prove no writer started or completed while the checkout tuple was read. */
    private function finishProductSettingsSnapshot( string $expected ) : void {
        $refresh = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_cache_refresh';
        $read = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read';
        $stable = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
        try {
            if ( !function_exists( $refresh ) || !function_exists( $read ) || !function_exists( $stable ) ) {
                throw new \RuntimeException('Product settings consistency helpers are unavailable.');
            }
            $refresh();
            $current = (string) $read();
            if ( !$stable( $current ) || !hash_equals( $expected, $current ) ) {
                throw new \RuntimeException('Product settings generation changed during the read.');
            }
        } catch ( \Throwable $error ) {
            throw new ProductSettingsSnapshotException('Split Pay product recipient settings changed while the order was being prepared.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Third argument is the previous Throwable, not rendered output.
        }
    }

    /**
     * sc-6999: canonical normalization for every field-routing comparison — the
     * field identifier, rule match values, and line/order meta candidates all go
     * through THIS function, so saved rules and runtime matching can never
     * diverge (the admin sanitizer and tests reuse it — hence public static).
     *
     * Content-only comparison: strips tags (formatted display values may carry
     * markup injected by formatted-meta filters, e.g. WCCF's empty-notice span),
     * decodes HTML entities, collapses all whitespace runs including U+00A0 from
     * &nbsp; (PCRE \s does not match NBSP even with /u), trims, and lowercases.
     * Non-scalar input (arrays/objects from multi-value fields) normalizes to ''
     * and '' never matches — so multi-value and malformed meta are structural
     * no-ops, not accidents.
     */
    public static function normalizeFieldRoutingValue( $value ) : string {
        if ( !is_scalar( $value ) ) {
            return '';
        }
        $value = (string) $value;
        $value = wp_strip_all_tags( $value );
        $value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $collapsed = preg_replace( '/[\\s\\x{00A0}]+/u', ' ', $value );
        if ( is_string( $collapsed ) ) {
            $value = $collapsed;
        }
        $value = trim( $value );
        return ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value ) );
    }

    /**
     * sc-6999 (PRO): resolve the enabled field-routing configuration ONCE per
     * getItems() call, or null when routing cannot apply (disabled, no
     * identifier, no usable rules, malformed option, or any throw).
     *
     * The runtime gate is deliberately the BUILD-level is__premium_only() check
     * alone — NOT can_use_premium_code() — for two reasons: (1) the Freemius
     * free-build processor strips every is__premium_only() block, so the
     * processed Free package contains no active routing runtime at all; (2) an
     * installed PRO build whose entitlement lapsed must keep executing its
     * already-saved rules — silently re-routing vendors' money back to the
     * default account on license expiry is the failure mode this avoids (the
     * settings card goes read-only instead; see tab-main.php).
     *
     * @return array{label:string,rules:array<string,string>}|null
     */
    private function resolveFieldRouting() : ?array {
        if ( !function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            return null;
        }
        try {
        } catch ( \Throwable $e ) {
            return null;
        }
        return null;
    }

    /**
     * sc-6999: the routed account for one order line, or '' when no rule
     * matches. Two scans, deterministic order:
     *
     *  1. RAW line meta (get_meta_data()): the identifier matches the raw meta
     *     KEY (e.g. WCCF's hidden `_wccf_pf_<key>` or an add-on plugin's own
     *     key) and the rule matches the raw scalar VALUE (e.g. `castle_hill`).
     *  2. FORMATTED meta (get_all_formatted_meta_data() — the same API the APF
     *     handling in getItems() uses): the identifier matches the DISPLAY KEY
     *     (the field's human label, e.g. "Nearest Store" as injected by WCCF's
     *     formatted-meta filter) and the rule matches the raw value OR the
     *     display value — so both `castle_hill` and `Castle Hill` rules work.
     *
     * First matching meta entry wins; non-scalar values never match (they
     * normalize to '').
     */
    private function lineFieldRoute( $item, array $routing ) : string {
        if ( !is_object( $item ) ) {
            return '';
        }
        if ( method_exists( $item, 'get_meta_data' ) ) {
            foreach ( (array) $item->get_meta_data() as $meta ) {
                $route = $this->routeFromRawMetaEntry( $meta, $routing );
                if ( '' !== $route ) {
                    return $route;
                }
            }
        }
        if ( method_exists( $item, 'get_all_formatted_meta_data' ) ) {
            foreach ( (array) $item->get_all_formatted_meta_data() as $formatted ) {
                if ( !is_object( $formatted ) ) {
                    continue;
                }
                $display_key = self::normalizeFieldRoutingValue( $formatted->display_key ?? $formatted->key ?? '' );
                if ( $display_key !== $routing['label'] ) {
                    continue;
                }
                foreach ( array($formatted->value ?? null, $formatted->display_value ?? null) as $raw_candidate ) {
                    $candidate = self::normalizeFieldRoutingValue( $raw_candidate );
                    if ( '' !== $candidate && isset( $routing['rules'][$candidate] ) ) {
                        return $routing['rules'][$candidate];
                    }
                }
            }
        }
        return '';
    }

    /**
     * sc-6999: checkout-field fallback — the routed account from ORDER-level
     * metadata, or '' when none maps. Read via the order object's own meta API
     * (HPOS-safe: WC_Order::get_meta_data() is backed by whichever meta table
     * the store uses — never a direct postmeta query), scanning the order meta
     * ONCE so the identifier can match case-insensitively. Checkout Field
     * Editor-class plugins store the customer's choice in order meta under the
     * field's meta key; a match here logically routes every line of the order
     * that had no line-item match (line-level wins per line).
     */
    private function orderFieldRoute( array $routing ) : string {
        if ( !method_exists( $this->order, 'get_meta_data' ) ) {
            return '';
        }
        foreach ( (array) $this->order->get_meta_data() as $meta ) {
            $route = $this->routeFromRawMetaEntry( $meta, $routing );
            if ( '' !== $route ) {
                return $route;
            }
        }
        return '';
    }

    /**
     * sc-6999: one raw meta entry (WC_Meta_Data or compatible object) against
     * the routing config — shared by the line scan and the order-meta fallback
     * so both sides normalize and match identically. Returns the routed account
     * or ''.
     */
    private function routeFromRawMetaEntry( $meta, array $routing ) : string {
        if ( !is_object( $meta ) ) {
            return '';
        }
        if ( method_exists( $meta, 'get_data' ) ) {
            $data = $meta->get_data();
        } else {
            $data = array(
                'key'   => $meta->key ?? null,
                'value' => $meta->value ?? null,
            );
        }
        if ( !is_array( $data ) ) {
            return '';
        }
        if ( self::normalizeFieldRoutingValue( $data['key'] ?? '' ) !== $routing['label'] ) {
            return '';
        }
        $candidate = self::normalizeFieldRoutingValue( $data['value'] ?? '' );
        if ( '' !== $candidate && isset( $routing['rules'][$candidate] ) ) {
            return $routing['rules'][$candidate];
        }
        return '';
    }

    /**
     * Collect the shipping-zone flat-rate method instances matching the method id
     * the customer actually selected on this order. Ports the legacy resolution at
     * class-bsd-split-pay-stripe-connect-woo.php:869-887 (selected method id +
     * WC_Data_Store('shipping-zone')->get_zones()). Returns an array of method
     * objects whose ->instance_settings carry the per-class costs. Resolved once
     * per getItems() call and shared across all line items.
     *
     * @return array<int,object>
     */
    private function resolveSelectedShippingMethods() : array {
        // Pure performance / no-op guard: an order with no shipping line can never
        // produce a per-item shipping cost, so skip the zone queries entirely.
        if ( (float) $this->order->get_shipping_total() <= 0 ) {
            return [];
        }
        $selected_method_id = '';
        foreach ( $this->order->get_shipping_methods() as $shipping_method ) {
            $selected_method_id = $shipping_method->get_method_id();
        }
        if ( $selected_method_id === '' || !class_exists( '\\WC_Data_Store' ) ) {
            return [];
        }
        $shipping_data = [];
        try {
            $data_store = \WC_Data_Store::load( 'shipping-zone' );
            $raw_zones = $data_store->get_zones();
            foreach ( $raw_zones as $raw_zone ) {
                $zone = new \WC_Shipping_Zone($raw_zone);
                foreach ( $zone->get_shipping_methods() as $index => $method ) {
                    if ( isset( $method->id ) && $method->id == $selected_method_id ) {
                        $shipping_data[$index] = $method;
                    }
                }
            }
        } catch ( \Throwable $e ) {
            return [];
        }
        return $shipping_data;
    }

    /**
     * Per-item shipping cost derived from the product's shipping class, reproducing
     * the legacy money math verbatim (class-bsd-...php:983-1079): the matched
     * flat-rate method's instance_settings['class_cost_<id>'] resolved through the
     * [qty] (rate*qty), [fee ...] (fee shortcode) and literal (ctype_digit) forms,
     * only when the method type is 'class'; then (M1 / T-SHIP1) the NATIVE
     * itemShippingShare() port — used unless the order object carries a genuine
     * third-party get_item_shipping_amount() override (WC core has none; the
     * WooCommerce-Analytics subclass method is reproduced byte-for-byte by the port).
     *
     * NOTE on the [fee] base: legacy fed the fee handler $product_price * $quantity
     * where $product_price already carried the APFW (_wapf_meta) extra (:1023 then
     * :1056). We therefore receive the already-APFW-adjusted unit price from
     * getItems() and multiply by quantity here, so APFW + [fee]-class stores match
     * legacy exactly. We do NOT reproduce the legacy bug where :1056 left
     * $product_price doubled-by-qty for the PRODUCT transfer base too (:1108) —
     * shipping is isolated here.
     *
     * @param \WC_Order_Item_Product $item
     * @param \WC_Product            $product
     * @param int                    $quantity
     * @param float                  $unit_price           APFW-adjusted unit price (pre-qty).
     * @param array<int,object>      $shipping_data
     * @param array<int,int>         $apportioned_shipping order_item_id => shipping base in
     *                                                     minor units (M2 / apportionShipping()).
     */
    private function deriveProductWiseShippingCost(
        $item,
        $product,
        int $quantity,
        float $unit_price,
        array $shipping_data,
        array $apportioned_shipping
    ) : float {
        $product_wise_shipping_cost = 0.0;
        $shipping_class_id = $product->get_shipping_class_id();
        if ( !empty( $shipping_class_id ) ) {
            foreach ( $shipping_data as $data ) {
                $settings_key = 'class_cost_' . $shipping_class_id;
                if ( !isset( $data->instance_settings[$settings_key] ) ) {
                    continue;
                }
                $class_cost = $data->instance_settings[$settings_key];
                $class_cost_type = $data->instance_settings['type'] ?? '';
                if ( $class_cost_type !== 'class' ) {
                    continue;
                }
                $qty_post = strpos( $class_cost, '[qty]' );
                $fee_post = strpos( $class_cost, '[fee' );
                if ( $qty_post !== false ) {
                    // Legacy quirk preserved verbatim (:1051): the rate is the
                    // first 2 characters of the class-cost string.
                    $rate = substr( $class_cost, 0, 2 );
                    $product_wise_shipping_cost = (float) $rate * $quantity;
                } elseif ( $fee_post !== false ) {
                    $line_price = $unit_price * $quantity;
                    $product_wise_shipping_cost = $this->resolveFeeShortcode( $class_cost, $line_price );
                } elseif ( ctype_digit( (string) $class_cost ) ) {
                    $product_wise_shipping_cost = (float) $class_cost;
                }
            }
        }
        // M2 (T-APPORTION): the per-item shipping BASE is the order-level largest-
        // remainder (Hamilton) apportionment computed ONCE per order in
        // apportionShipping() (integer minor units), so the per-item bases sum EXACTLY
        // to the shipping charged — no independent per-row rounding drift. Non-shippable
        // items (needs_shipping() === false) are excluded from the denominator and are
        // absent from the map, so they derive 0.0 and cannot dilute the shippable
        // items' shares. This supersedes the former per-item itemShippingShare() call as
        // the live money path (itemShippingShare() is retained as the byte-for-byte
        // parity reference for the WooCommerce-Analytics OrderTraits helper).
        //
        // A GENUINE third-party get_item_shipping_amount() override still wins — it owns
        // its own apportionment — but the WC-Analytics subclass is NOT such an override.
        // EXACT class match, not instanceof: a real subclass extending the Admin
        // override must keep its override, and ::class on an undefined class does not
        // autoload (so referencing the Order FQCN is safe when Analytics is absent).
        if ( get_class( $this->order ) !== \Automattic\WooCommerce\Admin\Overrides\Order::class && method_exists( $this->order, 'get_item_shipping_amount' ) ) {
            $product_wise_shipping_cost = (float) $this->order->get_item_shipping_amount( $item );
        } else {
            $order_item_id = ( is_object( $item ) && method_exists( $item, 'get_id' ) ? (int) $item->get_id() : 0 );
            $product_wise_shipping_cost = ( isset( $apportioned_shipping[$order_item_id] ) ? CurrencyHelper::fromStripeAmount( (int) $apportioned_shipping[$order_item_id], $this->getCurrency() ) : 0.0 );
        }
        return ( $product_wise_shipping_cost > 0 ? $product_wise_shipping_cost : 0.0 );
    }

    /**
     * Self-contained port of Automattic\WooCommerce\Admin\Overrides\OrderTraits::
     * get_item_shipping_amount() — the per-item share of the order's shipping charge,
     * = order_shipping_total ÷ total_item_quantity × line_quantity.
     *
     * Same operands, same operand ORDER, same float semantics as the trait, so on any
     * store where WooCommerce Analytics supplies that method the output is
     * byte-identical; where Analytics is off it repairs 0.00 → the correct share.
     *
     * Do NOT cast the operands: get_item_count() is declared @return int|string and
     * passes through the woocommerce_get_item_count filter, and the quantity passes
     * through woocommerce_stock_amount — either can legitimately be fractional or a
     * numeric string, and casting silently changes payouts on decimal-quantity stores.
     * Divide BEFORE multiply, exactly as OrderTraits does: ($total * $qty) / $items
     * differs in the last ULP and, after number_format(...,2) downstream, can flip a
     * half-cent.
     */
    private function itemShippingShare( $item ) : float {
        // get_item_count() / get_shipping_total() are core WC_Abstract_Order methods
        // (always present in production). Guard for stripped test/mock order objects so
        // the port degrades to 0.0 instead of fatalling — never triggers on a real order.
        if ( !is_object( $this->order ) || !method_exists( $this->order, 'get_item_count' ) || !method_exists( $this->order, 'get_shipping_total' ) || !is_object( $item ) || !method_exists( $item, 'get_quantity' ) ) {
            return 0.0;
        }
        $product_qty = $item->get_quantity( 'edit' );
        // EDIT ctx, as OrderTraits.
        $order_items = $this->order->get_item_count();
        // CALL core — keeps the filters.
        if ( empty( $order_items ) ) {
            return 0.0;
            // empty(), so 0/0.0/'' short-circuit.
        }
        $total = (float) $this->order->get_shipping_total();
        // VIEW ctx, as OrderTraits.
        return $total / $order_items * $product_qty;
        // divide BEFORE multiply — OrderTraits.
    }

    /**
     * M2 (T-APPORTION): order-level largest-remainder (Hamilton) apportionment of the
     * order's shipping charge across the SHIPPABLE line items, in integer minor units,
     * so the per-item shipping BASES sum EXACTLY to toStripeAmount(get_shipping_total())
     * — in both directions, with no rounding bias. Independent per-row rounding used to
     * leave orders ±1–2 cents off the shipping collected (3×6.33=18.99 short;
     * 6×3.17=19.02 over).
     *
     * Computed ONCE per getItems() call because the leftover distribution needs every
     * item's quantity AND the order shipping total simultaneously in scope —
     * TransferCalculator sees one item at a time and structurally cannot do this.
     *
     *   shipping_minor = toStripeAmount( get_shipping_total() )
     *   denominator    = SUM( qty_i ) over the SAME items getItems() iterates that also
     *                    needs_shipping() (virtual/downloadable EXCLUDED)
     *   base_i         = intdiv( shipping_minor * qty_i, denominator )
     *   leftover       = shipping_minor - SUM( base_i )        (0 <= leftover < item count)
     *   distribute leftover ONE minor unit at a time to the largest fractional
     *   remainders; ties broken by ASCENDING order_item_id (deterministic and
     *   reproducible for refund reversal).
     *
     * Uses the same currency (getCurrency()) the calculator/engine use downstream, so
     * the minor-unit round-trip through fromStripeAmount() in
     * deriveProductWiseShippingCost() is exact:
     * SUM( toStripeAmount( base_i-as-float ) ) == toStripeAmount( get_shipping_total() ).
     *
     * @return array<int,int> order_item_id => shipping base in minor units.
     */
    private function apportionShipping() : array {
        $shares = [];
        if ( !is_object( $this->order ) || !method_exists( $this->order, 'get_shipping_total' ) ) {
            return $shares;
        }
        $shipping_total = (float) $this->order->get_shipping_total();
        if ( $shipping_total <= 0 ) {
            return $shares;
            // Free shipping (U4): every item derives 0.0, no rows emitted.
        }
        $shipping_minor = CurrencyHelper::toStripeAmount( $shipping_total, $this->getCurrency() );
        if ( $shipping_minor <= 0 ) {
            return $shares;
        }
        // Collect the SHIPPABLE items in the SAME order and with the SAME skips as
        // getItems() (bundled children and unresolvable products excluded), gated on
        // needs_shipping() so virtual/downloadable items are excluded from the
        // denominator and derive 0.0 (a stripped mock without needs_shipping() is
        // treated as shippable, preserving pre-M2 behavior for such objects).
        $rows = [];
        $denominator = 0.0;
        $all_integer = true;
        foreach ( $this->order->get_items() as $item ) {
            if ( function_exists( 'wc_pb_is_bundled_order_item' ) && wc_pb_is_bundled_order_item( $item ) ) {
                continue;
            }
            $product = $item->get_product();
            if ( !$product ) {
                continue;
            }
            if ( method_exists( $product, 'needs_shipping' ) && !$product->needs_shipping() ) {
                continue;
            }
            $qty = (float) $item->get_quantity();
            if ( $qty <= 0 ) {
                continue;
            }
            if ( floor( $qty ) !== $qty ) {
                $all_integer = false;
            }
            $rows[] = [
                'id'   => (int) $item->get_id(),
                'qty'  => $qty,
                'base' => 0,
                'rem'  => 0.0,
            ];
            $denominator += $qty;
        }
        // 3.8.7 (opt-in): weight each line by the shipping its class was charged instead of by quantity.
        $class_weights = $this->shippingClassWeights( $rows, $shipping_minor );
        if ( null !== $class_weights ) {
            $rows = array_map( static fn( $row ) => array_replace( $row, [
                'qty' => $class_weights[$row['id']],
            ] ), $rows );
            $denominator = array_sum( $class_weights );
            $all_integer = false;
        }
        if ( empty( $rows ) || $denominator <= 0 ) {
            return $shares;
        }
        $assigned = 0;
        if ( $all_integer ) {
            // Exact integer arithmetic — no float — for every integer-quantity order
            // (the overwhelming common case, and every U1–U5 shape).
            $denom_int = (int) round( $denominator );
            foreach ( $rows as $k => $row ) {
                $numerator = $shipping_minor * (int) $row['qty'];
                $rows[$k]['base'] = intdiv( $numerator, $denom_int );
                $rows[$k]['rem'] = (float) ($numerator % $denom_int);
                // exact integer remainder as sort key
                $assigned += $rows[$k]['base'];
            }
        } else {
            // Fractional quantities (decimal-quantity stores): float largest-remainder.
            // The SUM invariant still holds exactly (the full leftover is distributed);
            // only the tie ORDER uses the float remainder.
            foreach ( $rows as $k => $row ) {
                $exact = $shipping_minor * $row['qty'] / $denominator;
                $rows[$k]['base'] = (int) floor( $exact );
                $rows[$k]['rem'] = $exact - $rows[$k]['base'];
                $assigned += $rows[$k]['base'];
            }
        }
        $leftover = $shipping_minor - $assigned;
        // 0 <= leftover < count($rows), by construction.
        if ( $leftover > 0 ) {
            // Largest fractional remainder first; ties → ascending order_item_id.
            $order_keys = array_keys( $rows );
            usort( $order_keys, function ( $a, $b ) use($rows) {
                if ( $rows[$a]['rem'] == $rows[$b]['rem'] ) {
                    return $rows[$a]['id'] <=> $rows[$b]['id'];
                }
                return $rows[$b]['rem'] <=> $rows[$a]['rem'];
            } );
            for ($i = 0; $i < $leftover; $i++) {
                $rows[$order_keys[$i]]['base'] += 1;
            }
        }
        foreach ( $rows as $row ) {
            $shares[$row['id']] = (int) $row['base'];
        }
        return $shares;
    }

    /**
     * 3.8.7: what the order's flat-rate shipping (calculation type "Per class") charged each shipping
     * class, worked out the way WooCommerce does (class-wc-shipping-flat-rate.php): the base cost once,
     * plus each class's cost once for that class's items. Code that changes these charges at checkout
     * (for example free shipping per supplier) reports what it charged through the
     * spp_shipping_class_charges filter. Null unless the charges add up exactly to the order's shipping.
     *
     * @return array{v:int,base:int,classes:array<string,int>,lines:array<int,array{0:string,1:float}>}|null
     */
    public static function shippingClassCharges( \WC_Order $order ) : ?array {
        $shipping = $order->get_shipping_methods();
        $line = ( count( $shipping ) === 1 ? reset( $shipping ) : null );
        $method = ( $line && 'flat_rate' === $line->get_method_id() ? \WC_Shipping_Zones::get_shipping_method( (int) $line->get_instance_id() ) : null );
        if ( !$method instanceof \WC_Shipping_Flat_Rate || 'class' !== $method->get_option( 'type', 'class' ) ) {
            return null;
        }
        $currency = $order->get_currency();
        // Bound to the shipping method (same object and scope as Closure::call) to run WooCommerce's own [qty]/[cost]/[fee] evaluation.
        $evaluate = ( function ( $cost, float $qty, float $sum ) use($currency) : int {
            $cost = trim( (string) $cost );
            return ( '' === $cost ? 0 : CurrencyHelper::toStripeAmount( (float) $this->evaluate_cost( $cost, [
                'qty'  => $qty,
                'cost' => $sum,
            ] ), $currency ) );
        } )->bindTo( $method, $method );
        // The same shippable lines apportionShipping() splits, grouped by shipping class slug.
        $groups = [];
        $lines = [];
        foreach ( $order->get_items() as $id => $item ) {
            $product = $item->get_product();
            $qty = (float) $item->get_quantity();
            if ( function_exists( 'wc_pb_is_bundled_order_item' ) && wc_pb_is_bundled_order_item( $item ) || !$product || method_exists( $product, 'needs_shipping' ) && !$product->needs_shipping() || $qty <= 0 ) {
                continue;
            }
            $slug = (string) $product->get_shipping_class();
            $groups[$slug]['qty'] = ($groups[$slug]['qty'] ?? 0) + $qty;
            $groups[$slug]['cost'] = ($groups[$slug]['cost'] ?? 0) + (float) $item->get_total();
            $lines[(int) $id] = [$slug, $qty];
        }
        if ( !$lines ) {
            return null;
        }
        $classes = [];
        foreach ( $groups as $slug => $group ) {
            $term = ( '' !== $slug ? get_term_by( 'slug', $slug, 'product_shipping_class' ) : false );
            $cost = ( $term ? $method->get_option( 'class_cost_' . $term->term_id, $method->get_option( 'class_cost_' . $slug, '' ) ) : $method->get_option( 'no_class_cost', '' ) );
            $classes[$slug] = $evaluate( $cost, $group['qty'], $group['cost'] );
        }
        $base = $evaluate( $method->get_option( 'cost', '' ), (float) array_sum( array_column( $groups, 'qty' ) ), (float) array_sum( array_column( $groups, 'cost' ) ) );
        /**
         * What the order's shipping actually charged each shipping class, in minor units (cents).
         *
         * @since 3.8.7
         * @param array<string,int> $classes Shipping class slug ('' = no class) => charge, from the flat-rate settings.
         * @param \WC_Order         $order
         */
        $classes = apply_filters( 'spp_shipping_class_charges', $classes, $order );
        $record = [
            'v'       => 1,
            'base'    => $base,
            'classes' => $classes,
            'lines'   => $lines,
        ];
        return ( self::validShippingClassRecord( $record ) && !array_diff_key( $classes, $groups ) && $base + array_sum( $classes ) === CurrencyHelper::toStripeAmount( (float) $order->get_shipping_total(), $currency ) ? $record : null );
    }

    /** 3.8.7: a shipping-class record has the exact shape shippingClassCharges() saves. */
    private static function validShippingClassRecord( $record ) : bool {
        // No class charge and no line may fail its check (array_filter keeps the failing ones).
        return is_array( $record ) && 1 === ($record['v'] ?? 0) && is_int( $record['base'] ?? null ) && $record['base'] >= 0 && is_array( $record['classes'] ?? null ) && !empty( $record['lines'] ) && is_array( $record['lines'] ) && !array_filter( $record['classes'], static fn( $cents ) => !is_int( $cents ) || $cents < 0 ) && !array_filter( $record['lines'], static fn( $line, $id ) => !is_int( $id ) || $id <= 0 || !is_array( $line ) || 2 !== count( $line ) || !isset( $line[0], $line[1] ) || !is_string( $line[0] ) || !array_key_exists( $line[0], $record['classes'] ) || !is_numeric( $line[1] ) || $line[1] <= 0, ARRAY_FILTER_USE_BOTH );
    }

    /**
     * 3.8.7: per-line shipping weights (minor units) from the record saved at checkout: the base cost
     * split by quantity across all lines, plus each class's charge split by quantity within the class,
     * after shipping refunded before the first transfer. Null keeps the quantity split: no record, or
     * the order's shipping or shippable lines changed since checkout.
     *
     * @param array<int,array<string,mixed>> $rows Shippable rows built by apportionShipping().
     * @return array<int,float>|null order_item_id => weight.
     */
    private function shippingClassWeights( array $rows, int $shipping_minor ) : ?array {
        $record = $this->getOrderMeta( self::SHIPPING_CLASS_CHARGES_META );
        if ( !self::validShippingClassRecord( $record ) || $record['base'] + array_sum( $record['classes'] ) !== $shipping_minor || array_column( $rows, 'qty', 'id' ) != array_map( static fn( $line ) => (float) $line[1], $record['lines'] ) ) {
            return null;
        }
        [$classes, $base] = $this->shippingClassChargesAfterPreTransferRefunds( $record );
        $class_qty = [];
        foreach ( $record['lines'] as $line ) {
            $class_qty[$line[0]] = ($class_qty[$line[0]] ?? 0) + (float) $line[1];
        }
        $total_qty = array_sum( $class_qty );
        // array_map over one array keeps its keys: order_item_id => weight.
        $weights = array_map( static fn( $line ) => $base * $line[1] / $total_qty + $classes[$line[0]] * $line[1] / $class_qty[$line[0]], $record['lines'] );
        return ( array_sum( $weights ) > 0 ? $weights : null );
    }

    /**
     * 3.8.7: class charges left after the refunds Split Pay deducts before the first transfer (the same
     * frozen list preTransferRefundBasis() uses), oldest first. A refund's shipping comes off the classes
     * of the lines it refunds, then the base cost; a shipping-only refund comes off the one class whose
     * charge it equals; any rest comes off every class in proportion, then the base cost.
     *
     * @return array{0:array<string,int>,1:int} [ classes, base ]
     */
    private function shippingClassChargesAfterPreTransferRefunds( array $record ) : array {
        [
            'classes' => $classes,
            'base'    => $base,
        ] = $record;
        $refunds = [];
        foreach ( ( $this->preTransferRefundBasis()['ids'] ? (array) $this->order->get_refunds() : [] ) as $refund ) {
            $refunds[(int) $refund->get_id()] = $refund;
        }
        // The deducted ids still present on the order, in the list's ascending (oldest first) order.
        foreach ( array_intersect( $this->preTransferRefundBasis()['ids'], array_keys( $refunds ) ) as $refund_id ) {
            $left = CurrencyHelper::toStripeAmount( abs( (float) $refunds[$refund_id]->get_shipping_total() ), $this->getCurrency() );
            $items = $refunds[$refund_id]->get_items( 'line_item' );
            $match = ( $items ? [] : array_keys( $classes, $left, true ) );
            // Shipping-only refund: the one class whose charge it equals.
            $target = ( 1 === count( $match ) ? $match : [] );
            foreach ( $items as $refund_item ) {
                $line = $record['lines'][(int) $refund_item->get_meta( '_refunded_item_id' )] ?? null;
                if ( null !== $line ) {
                    $target[$line[0]] = $line[0];
                }
            }
            $left = self::takeShippingCharge( $classes, array_values( $target ), $left );
            $cut = ( $target ? min( $base, $left ) : 0 );
            $base -= $cut;
            $left = self::takeShippingCharge( $classes, array_keys( $classes ), $left - $cut );
            $base -= min( $base, $left );
        }
        return [$classes, $base];
    }

    /** 3.8.7: take $amount minor units from the named classes in proportion to what they have left; returns the rest. */
    private static function takeShippingCharge( array &$classes, array $names, int $amount ) : int {
        $pool = array_sum( array_intersect_key( $classes, array_flip( $names ) ) );
        // $names: distinct keys of $classes.
        $taken = 0;
        if ( $amount <= 0 || $pool <= 0 ) {
            return $amount;
        }
        $take = min( $amount, $pool );
        foreach ( [true, false] as $proportional ) {
            // In proportion, then any cents left, class by class.
            foreach ( $names as $name ) {
                $part = ( $proportional ? intdiv( $take * $classes[$name], $pool ) : min( $take - $taken, $classes[$name] ) );
                $classes[$name] -= $part;
                $taken += $part;
            }
        }
        return $amount - $taken;
    }

    /**
     * Self-contained port of the legacy [fee ...] shortcode handler
     * (class-bsd-...php:274-303 fee()), so the adapter does not depend on that
     * shortcode being registered. Resolves [fee percent="" min_fee="" max_fee=""]
     * against the line price (unit_price*qty, matching the legacy product_price*qty
     * passed at :1056). The min_fee/max_fee clamps mirror legacy's truthiness test
     * (:294/298 guard on the raw attr) by clamping whenever the parsed attribute is
     * present and non-zero.
     */
    private function resolveFeeShortcode( string $class_cost, float $line_price ) : float {
        $percent = 0.0;
        $min_fee = 0.0;
        $max_fee = 0.0;
        if ( preg_match( '/percent="?([0-9.]+)"?/', $class_cost, $m ) ) {
            $percent = (float) $m[1];
        }
        if ( preg_match( '/min_fee="?([0-9.]+)"?/', $class_cost, $m ) ) {
            $min_fee = (float) $m[1];
        }
        if ( preg_match( '/max_fee="?([0-9.]+)"?/', $class_cost, $m ) ) {
            $max_fee = (float) $m[1];
        }
        $calculated_fee = ( $percent > 0 ? $line_price * ($percent / 100) : 0.0 );
        if ( $min_fee > 0 && $calculated_fee < $min_fee ) {
            $calculated_fee = $min_fee;
        }
        if ( $max_fee > 0 && $calculated_fee > $max_fee ) {
            $calculated_fee = $max_fee;
        }
        return (float) $calculated_fee;
    }

    /**
     * Whether PEWC (Product Extras for WooCommerce / Product Add-Ons Ultimate,
     * Plugin Republic) is active. Gates the whole PEWC port; mirrors the legacy
     * gate at class-bsd-split-pay-stripe-connect-woo.php:2653.
     */
    private function isPewcActive() : bool {
        if ( !function_exists( 'is_plugin_active' ) ) {
            if ( !defined( 'ABSPATH' ) || !file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
                return false;
            }
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return function_exists( 'is_plugin_active' ) && is_plugin_active( 'product-extras-for-woocommerce/product-extras-for-woocommerce.php' );
    }

    /**
     * The PEWC add-on fields on one order item that BOTH carry a per-group
     * recipient (`spp_connected_accounts` on the add-on group post) AND a positive
     * price — i.e. exactly the fields the PEWC pass will pay separately, and
     * therefore the fields whose price must be netted out of the product/global
     * split base. SINGLE SOURCE OF TRUTH so the net-out (getItems) and the transfer
     * pass (getProductExtraTransfers) can never diverge.
     *
     * Reads the byte-identical legacy structure PEWC stores on the order item —
     * `$item['product_extras']['groups'][<group>][<field>]` carrying `group_id`,
     * `price`, `value` (class-bsd-...:2656-2664) — and the same per-group meta key
     * `spp_connected_accounts` (class-bsd-...:2666). Nothing is re-keyed or written.
     *
     * @return array<int,array{group_id:int,field_slot:int,price:float,account:string,label:string}>
     */
    private function paidProductExtraFields( \WC_Order_Item $item ) : array {
        $fields = [];
        $extras = $item['product_extras'] ?? null;
        if ( !is_array( $extras ) || empty( $extras['groups'] ) || !is_array( $extras['groups'] ) ) {
            return $fields;
        }
        $field_slot = 0;
        foreach ( $extras['groups'] as $group ) {
            if ( !is_array( $group ) ) {
                continue;
            }
            foreach ( $group as $field ) {
                if ( !is_array( $field ) || !isset( $field['group_id'], $field['price'] ) ) {
                    continue;
                }
                $group_id = (int) $field['group_id'];
                $price = (float) $field['price'];
                if ( $price <= 0 ) {
                    continue;
                }
                $account = (string) get_post_meta( $group_id, 'spp_connected_accounts', true );
                if ( $account === '' ) {
                    // No recipient on this add-on group → legacy fired no transfer
                    // (class-bsd-...:2675 required a non-empty spp_connected_accounts),
                    // so this add-on stays inside the product/global split. Do NOT net.
                    continue;
                }
                $fields[] = [
                    'group_id'   => $group_id,
                    'field_slot' => $field_slot,
                    'price'      => $price,
                    'account'    => $account,
                    'label'      => ( isset( $field['value'] ) ? (string) $field['value'] : '' ),
                ];
                ++$field_slot;
            }
        }
        return $fields;
    }

    /**
     * Sum of the PAID PEWC add-on prices on one item — the amount netted out of the
     * product/global split base in getItems(). 0.0 unless PEWC is active.
     */
    private function sumPaidProductExtras( \WC_Order_Item $item ) : float {
        if ( !$this->isPewcActive() ) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ( $this->paidProductExtraFields( $item ) as $f ) {
            $sum += (float) $f['price'];
        }
        return $sum;
    }

    /**
     * PEWC add-on transfers for this order — a faithful port of the legacy pass
     * (class-bsd-split-pay-stripe-connect-woo.php:2649-2714). One row per add-on
     * field that has a positive price and a per-group recipient. The raw field
     * `price` is transferred AS-IS (no qty multiply, no tax, no coupon, no cap),
     * exactly as legacy did; the same price has already been netted out of the
     * product/global base in getItems(), so the money is allocated once. The engine
     * converts the price to minor units and runs each row through
     * executeTransfer()/recordResult() — inheriting refund reversal + retry
     * idempotency. Returns [] for every non-PEWC store.
     *
     * WCOrderAdapter-only (NOT on OrderAdapterInterface); the engine calls it via
     * method_exists(), so FluentCart and other adapters are unaffected.
     *
     * @since 3.8.0
     * @return array<int,array{order_item_id:int,product_id:int,variation_id:int,group_id:int,field_slot:int,connected_acc_id:string,price:float,group_title:string,label:string}>
     */
    public function getProductExtraTransfers() : array {
        $rows = [];
        if ( !$this->isPewcActive() ) {
            return $rows;
        }
        foreach ( $this->order->get_items() as $item ) {
            if ( !$item instanceof \WC_Order_Item ) {
                continue;
            }
            foreach ( $this->paidProductExtraFields( $item ) as $f ) {
                $group_post = get_post( (int) $f['group_id'] );
                $rows[] = [
                    'order_item_id'    => ( method_exists( $item, 'get_id' ) ? (int) $item->get_id() : 0 ),
                    'product_id'       => ( method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0 ),
                    'variation_id'     => ( method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0 ),
                    'group_id'         => (int) $f['group_id'],
                    'field_slot'       => (int) $f['field_slot'],
                    'connected_acc_id' => (string) $f['account'],
                    'price'            => (float) $f['price'] * $this->preTransferKeep( $item ),
                    'group_title'      => ( $group_post && isset( $group_post->post_title ) ? (string) $group_post->post_title : '' ),
                    'label'            => (string) $f['label'],
                ];
            }
        }
        return $rows;
    }

    public function getSubtotal() : float {
        return (float) $this->order->get_subtotal();
    }

    public function getShippingTotal() : float {
        $pre = $this->preTransferRefundBasis();
        if ( $pre['ids'] !== [] ) {
            return max( 0.0, (float) $this->order->get_shipping_total() - $pre['shipping'] ) * $pre['gross_keep'];
        }
        return (float) $this->order->get_shipping_total();
    }

    public function getShippingMethods() : array {
        $methods = [];
        foreach ( $this->order->get_shipping_methods() as $method ) {
            $methods[] = [
                'method_id'    => $method->get_method_id(),
                'method_title' => $method->get_method_title(),
                'total'        => (float) $method->get_total(),
            ];
        }
        return $methods;
    }

    public function getTaxItems() : array {
        $taxes = [];
        foreach ( $this->order->get_items( 'tax' ) as $tx_item ) {
            $rate_id = $tx_item->get_rate_id();
            $taxes[$rate_id] = [
                'tax_total'      => (float) $tx_item->get_tax_total(),
                'tax_ship_total' => (float) $tx_item->get_shipping_tax_total(),
            ];
        }
        $pre = $this->preTransferRefundBasis();
        if ( $pre['ids'] !== [] ) {
            foreach ( $taxes as $rate_id => $tax ) {
                $refunded = $pre['tax_items'][$rate_id] ?? [
                    'tax_total'      => 0.0,
                    'tax_ship_total' => 0.0,
                ];
                $taxes[$rate_id]['tax_total'] = max( 0.0, $tax['tax_total'] - $refunded['tax_total'] ) * $pre['gross_keep'];
                $taxes[$rate_id]['tax_ship_total'] = max( 0.0, $tax['tax_ship_total'] - $refunded['tax_ship_total'] ) * $pre['gross_keep'];
            }
        }
        return $taxes;
    }

    /**
     * FALLBACK ONLY (as of 3.8.0 P0). TransferCalculator now prefers each item's
     * coupon_adjusted_line_total snapshot (WC_Order_Item::get_total()) for the
     * transfer base, so this live-coupon re-parse is consulted only for
     * null-snapshot items. NOTE the live-coupon hazards this path carries — kept
     * here for the fallback's sake: $original = new WC_Coupon($code) reads the
     * LIVE coupon, so a deleted/edited coupon or a WPML-localized discount_type
     * (e.g. 'percentuale') yields no usable type/amount. The snapshot path is
     * immune to all of these.
     */
    public function getCoupons() : array {
        $coupons = [];
        foreach ( $this->order->get_coupons() as $coupon ) {
            $code = $coupon->get_code();
            $original = new \WC_Coupon($code);
            $coupons[] = [
                'code'            => $code,
                'discount_type'   => $original->get_discount_type(),
                'discount'        => (float) $coupon->get_discount(),
                'discount_amount' => (float) $original->get_amount(),
                'product_ids'     => $original->get_product_ids(),
            ];
        }
        return $coupons;
    }

    public function getCurrency() : string {
        return ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'usd' );
    }

    public function getCustomerInfo() : array {
        return [
            'first_name' => $this->order->get_billing_first_name(),
            'last_name'  => $this->order->get_billing_last_name(),
            'email'      => $this->order->get_billing_email(),
        ];
    }

    public function isTransferProcessed() : bool {
        $value = $this->getOrderMeta( 'is_transfer_process_done' );
        return !empty( $value );
    }

    /**
     * Read `is_transfer_process_done` FRESH from the database, bypassing the
     * persistent object cache (Redis on Cloudways) that get_meta()/get_post_meta()
     * are served from. 3.7.5 (sc-DUP-XFER).
     *
     * This is the load-bearing guard for the duplicate-transfer fix: the second of
     * two near-simultaneous webhook deliveries built its WCOrderAdapter from a
     * cached wc_get_order() object whose meta still said "not done", so the
     * pre-3.7.5 outside-the-lock guard let both deliveries run transfers and the
     * vendor was paid twice (order 2288). TransferEngine now calls this INSIDE the
     * per-order MySQL lock, so the winner of the lock has already committed the
     * done-flag by the time the loser reads it straight from the table.
     *
     * Direct SELECT against the canonical meta table (HPOS `wc_orders_meta` or
     * legacy `postmeta`) is the one read WordPress/WooCommerce do not cache. Falls
     * back to the cached read if $wpdb is unavailable (e.g. unit tests).
     */
    public function isTransferProcessedFresh() : bool {
        global $wpdb;
        if ( !isset( $wpdb ) || !is_object( $wpdb ) ) {
            return $this->isTransferProcessed();
        }
        $orderId = $this->order->get_id();
        if ( $this->isHposEnabled() ) {
            $table = $wpdb->prefix . 'wc_orders_meta';
            $value = $wpdb->get_var( $wpdb->prepare( 
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is a $wpdb->prefix-derived constant identifier, not user input.
                "SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s ORDER BY id DESC LIMIT 1",
                $orderId,
                'is_transfer_process_done'
             ) );
        } else {
            $table = $wpdb->postmeta;
            $value = $wpdb->get_var( $wpdb->prepare( 
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb->postmeta is a core table identifier, not user input.
                "SELECT meta_value FROM {$table} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1",
                $orderId,
                'is_transfer_process_done'
             ) );
        }
        return !empty( $value );
    }

    public function markTransferProcessed() : void {
        $this->setOrderMeta( 'is_transfer_process_done', '1' );
    }

    public function addOrderNote( string $note ) : void {
        $this->order->add_order_note( $note );
    }

    /** @return mixed */
    public function getOrderMeta( string $key ) {
        if ( $this->isHposEnabled() ) {
            return $this->order->get_meta( $key, true );
        }
        return get_post_meta( $this->order->get_id(), $key, true );
    }

    public function setOrderMeta( string $key, $value ) : void {
        if ( $this->isHposEnabled() ) {
            $this->order->update_meta_data( $key, $value );
            $saved = $this->order->save();
            if ( false === $saved ) {
                throw new \RuntimeException('WooCommerce returned false while saving order metadata.');
            }
            return;
        }
        update_post_meta( $this->order->get_id(), $key, $value );
    }

    /**
     * Force a canonical WooCommerce datastore reload before reading safety meta.
     *
     * @since 3.8.4
     * @return mixed
     */
    public function getOrderMetaFresh( string $key ) {
        if ( method_exists( $this->order, 'read_meta_data' ) ) {
            $this->order->read_meta_data( true );
        }
        return $this->order->get_meta( $key, true );
    }

    /**
     * Return every fresh row for uniqueness-sensitive authenticated metadata.
     *
     * The ordinary single-value accessor is retained unchanged for legacy callers;
     * new money gates use this method so a duplicate valid/tampered row cannot be
     * hidden behind WooCommerce's first-value projection.
     *
     * @since 3.8.4
     * @return array<int,mixed>
     */
    public function getOrderMetaValuesFresh( string $key ) : array {
        if ( method_exists( $this->order, 'read_meta_data' ) ) {
            $this->order->read_meta_data( true );
        }
        $rows = $this->order->get_meta( $key, false, 'edit' );
        if ( !is_array( $rows ) ) {
            throw new \RuntimeException('WooCommerce returned malformed order metadata.');
        }
        $values = array();
        foreach ( $rows as $row ) {
            if ( !is_object( $row ) || !method_exists( $row, 'get_data' ) ) {
                throw new \RuntimeException('WooCommerce returned a malformed order metadata row.');
            }
            $data = $row->get_data();
            if ( !is_array( $data ) || (string) ($data['key'] ?? '') !== $key || !array_key_exists( 'value', $data ) ) {
                throw new \RuntimeException('WooCommerce returned a mismatched order metadata row.');
            }
            $values[] = $data['value'];
        }
        return $values;
    }

    /**
     * 3.8.5: refunds made before this order's first successful transfer. While no
     * transfer has succeeded, every current refund qualifies and the list is saved
     * on the order; once one has, or once this attempt's transfer plan is saved,
     * the saved list is final, so later refunds are reversed by the refund handler
     * instead of being excluded here.
     *
     * @return array<string,mixed> See refundBasis().
     */
    private function preTransferRefundBasis() : array {
        if ( null !== $this->preTransferRefundBasis ) {
            return $this->preTransferRefundBasis;
        }
        $refunds = ( method_exists( $this->order, 'get_refunds' ) ? (array) $this->order->get_refunds() : [] );
        if ( $refunds === [] ) {
            return $this->preTransferRefundBasis = self::refundBasis( $this->order, [] );
        }
        $stored = self::storedPreTransferRefundIds( $this->order );
        if ( $this->hasSuccessfulTransfer() || $this->currentAttemptPlanSaved() ) {
            $ids = $stored;
        } else {
            $ids = [];
            foreach ( $refunds as $refund ) {
                $ids[] = (int) $refund->get_id();
            }
            sort( $ids );
            if ( $ids !== $stored ) {
                $this->setOrderMeta( self::PRETRANSFER_REFUNDS_META, $ids );
                $this->getOrderMetaFresh( self::PRETRANSFER_REFUNDS_META );
                if ( self::storedPreTransferRefundIds( $this->order ) !== $ids ) {
                    throw new \RuntimeException('Split Pay could not save the refunds to deduct before this order\'s first transfer.');
                }
            }
        }
        return $this->preTransferRefundBasis = self::refundBasis( $this->order, $ids );
    }

    /**
     * Share of an order line (product or fee) still to be paid after refunds made
     * before the first transfer: 1.0 when there are none.
     *
     * @param object $item WC_Order_Item.
     */
    private function preTransferKeep( $item ) : float {
        $pre = $this->preTransferRefundBasis();
        if ( $pre['ids'] === [] || !is_object( $item ) || !method_exists( $item, 'get_id' ) ) {
            return 1.0;
        }
        $pre_line = $pre['lines'][(int) $item->get_id()] ?? null;
        $paid = ( method_exists( $item, 'get_total' ) ? abs( (float) $item->get_total() ) : 0.0 );
        $line = ( null === $pre_line ? 1.0 : (( $paid > 0 ? max( 0.0, 1.0 - $pre_line['principal'] / $paid ) : 0.0 )) );
        return $line * $pre['gross_keep'];
    }

    /** One order note per distinct set of deducted refunds, written when the transfer plan is built. */
    private function announcePreTransferRefunds( array $pre ) : void {
        $noted = $this->getOrderMeta( '_spp_pretransfer_refund_note_ids' );
        if ( is_array( $noted ) && array_values( array_map( 'intval', $noted ) ) === $pre['ids'] ) {
            return;
        }
        $this->setOrderMeta( '_spp_pretransfer_refund_note_ids', $pre['ids'] );
        $this->addOrderNote( sprintf( 
            /* translators: 1: refund ids, 2: refunded amount. */
            __( 'Split Pay: refund(s) %1$s (%2$s) were made before any vendor transfer on this order, so they are left out of any transfers it sends.', 'bsd-woo-stripe-connect-split-pay' ),
            '#' . implode( ', #', $pre['ids'] ),
            ( function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $pre['total'], [
                'currency' => $this->order->get_currency(),
            ] ) ) : (string) $pre['total'] )
         ) );
    }

    /** 3.8.5: total refunded before this order's first transfer (0.0 when none). */
    public function preTransferRefundTotal() : float {
        return (float) $this->preTransferRefundBasis()['total'];
    }

    /**
     * 3.8.5: the amounts Stripe may show as already refunded on this charge when the
     * deducted refunds are consistent: all recorded manually (0), all sent through
     * the gateway, or all of them known to Stripe.
     *
     * @return float[]
     */
    public function preTransferRefundAllowances() : array {
        $basis = $this->preTransferRefundBasis();
        return array_values( array_unique( [0.0, (float) $basis['gateway_total'], (float) $basis['total']] ) );
    }

    /** True once any Split Pay transfer for this order has succeeded (or a pre-3.7 run completed it). */
    private function hasSuccessfulTransfer() : bool {
        if ( $this->isTransferProcessed() ) {
            return true;
        }
        if ( !defined( 'SPP_TRANSFER_LOG_TABLE' ) || !class_exists( 'SplitPay\\Core\\TransferLogger' ) ) {
            return false;
        }
        // Strict read: an unreadable log stops the run instead of looking like "no transfers".
        foreach ( ( new \SplitPay\Core\TransferLogger() )->getTransfersByOrderIdStrict( (int) $this->order->get_id(), 'woocommerce' ) as $row ) {
            if ( strpos( (string) ($row['transfer_id'] ?? ''), 'tr_' ) === 0 ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 3.8.5: whether TransferEngine already saved the transfer plan for this
     * order's current attempt (it does so before any Stripe call). A replay of that
     * attempt must send the identical plan, so the deducted refunds must not change
     * under it. A genuine retry starts a new attempt without a saved plan. Read raw:
     * an unreadable value keeps the saved list, and the engine refuses that plan.
     */
    private function currentAttemptPlanSaved() : bool {
        $plans = $this->getOrderMetaFresh( '_spp_transfer_attempt_manifest_v1' );
        if ( empty( $plans ) ) {
            return false;
        }
        $plans = ( is_string( $plans ) ? json_decode( $plans, true ) : $plans );
        return !is_array( $plans ) || array_key_exists( 'a' . max( 1, (int) $this->getOrderMeta( '_spp_idem_attempt' ) ), $plans );
    }

    /** @return int[] The saved pre-transfer refund ids for an order (read only). */
    public static function storedPreTransferRefundIds( $order ) : array {
        $stored = ( is_object( $order ) && method_exists( $order, 'get_meta' ) ? $order->get_meta( self::PRETRANSFER_REFUNDS_META, true ) : [] );
        if ( !is_array( $stored ) ) {
            return [];
        }
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $stored ) ) ) );
        sort( $ids );
        return $ids;
    }

    /**
     * Totals of the given refunds on an order: per ordered line (principal, tax,
     * tax per rate, quantity), shipping, order-level tax items, and the grand
     * total. 'gross_keep' scales everything for the part of those refunds that was
     * not allocated to lines or shipping (an amount-only refund); 'shipping_keep'
     * is the share of order shipping that was not refunded.
     *
     * @param int[] $ids
     * @return array<string,mixed>
     */
    public static function refundBasis( $order, array $ids ) : array {
        $basis = [
            'ids'           => [],
            'lines'         => [],
            'shipping'      => 0.0,
            'tax_items'     => [],
            'total'         => 0.0,
            'gateway_total' => 0.0,
            'gross_keep'    => 1.0,
            'shipping_keep' => 1.0,
        ];
        if ( $ids === [] || !is_object( $order ) || !method_exists( $order, 'get_refunds' ) ) {
            return $basis;
        }
        $wanted = array_flip( array_map( 'intval', $ids ) );
        $allocated = 0.0;
        foreach ( (array) $order->get_refunds() as $refund ) {
            if ( !is_object( $refund ) || !isset( $wanted[(int) $refund->get_id()] ) ) {
                continue;
            }
            $basis['ids'][] = (int) $refund->get_id();
            $basis['total'] += abs( (float) $refund->get_total() );
            if ( method_exists( $refund, 'get_refunded_payment' ) && $refund->get_refunded_payment() ) {
                $basis['gateway_total'] += abs( (float) $refund->get_total() );
            }
            $shipping = abs( (float) $refund->get_shipping_total() ) + abs( (float) $refund->get_shipping_tax() );
            $basis['shipping'] += abs( (float) $refund->get_shipping_total() );
            $allocated += $shipping;
            foreach ( $refund->get_items( ['line_item', 'fee'] ) as $refund_item ) {
                $line = (int) $refund_item->get_meta( '_refunded_item_id' );
                if ( $line <= 0 ) {
                    continue;
                }
                $entry = $basis['lines'][$line] ?? [
                    'principal'   => 0.0,
                    'tax'         => 0.0,
                    'qty'         => 0,
                    'tax_by_rate' => [],
                ];
                $entry['principal'] += abs( (float) $refund_item->get_total() );
                $entry['tax'] += abs( (float) $refund_item->get_total_tax() );
                $entry['qty'] += abs( (int) $refund_item->get_quantity() );
                $taxes = $refund_item->get_taxes();
                foreach ( (array) ($taxes['total'] ?? []) as $rate_id => $amount ) {
                    $entry['tax_by_rate'][$rate_id] = ($entry['tax_by_rate'][$rate_id] ?? 0.0) + abs( (float) $amount );
                }
                $allocated += abs( (float) $refund_item->get_total() ) + abs( (float) $refund_item->get_total_tax() );
                $basis['lines'][$line] = $entry;
            }
            foreach ( $refund->get_items( 'tax' ) as $tax_item ) {
                $rate_id = $tax_item->get_rate_id();
                $entry = $basis['tax_items'][$rate_id] ?? [
                    'tax_total'      => 0.0,
                    'tax_ship_total' => 0.0,
                ];
                $entry['tax_total'] += abs( (float) $tax_item->get_tax_total() );
                $entry['tax_ship_total'] += abs( (float) $tax_item->get_shipping_tax_total() );
                $basis['tax_items'][$rate_id] = $entry;
            }
        }
        $order_total = abs( (float) $order->get_total() );
        $order_shipping = abs( (float) $order->get_shipping_total() );
        $unallocated = max( 0.0, $basis['total'] - $allocated );
        $remaining = $order_total - ($basis['total'] - $unallocated);
        if ( $unallocated > 0.005 && $remaining > 0 ) {
            $basis['gross_keep'] = max( 0.0, 1.0 - $unallocated / $remaining );
        }
        if ( $order_shipping > 0 ) {
            $basis['shipping_keep'] = max( 0.0, 1.0 - $basis['shipping'] / $order_shipping );
        }
        sort( $basis['ids'] );
        return $basis;
    }

    public function getRawOrder() : \WC_Order {
        return $this->order;
    }

    public function getRequestBody() : string {
        return $this->requestBody;
    }

    /**
     * Map a (possibly translated) product/variation post id to the id of its
     * DEFAULT-LANGUAGE source post, so Split Pay can read the split meta the
     * merchant configured on the original product when the ordered TRANSLATION
     * carries no config of its own.
     *
     * Called only as a FALLBACK by getItems(): the ordered post's own
     * connected-account meta is checked first and, when present, is used verbatim
     * (ordered-post config always wins). This method is reached solely when the
     * ordered post has no connected-account config, so re-pointing $meta_id to the
     * source also makes downstream vendor resolution (Dokan post_author / WCFM)
     * and the TransferableItem identity agree on the post that actually carries the
     * configuration — which is correct, because the empty ordered post is not the
     * authoritative product in that case.
     *
     * WPML and Polylang each store a product's translations as separate posts with
     * independent postmeta. Resolution is READ-ONLY: it never writes or syncs meta
     * to translations, which keeps every saved field untouched on upgrade and
     * downgrade (syncing on save would duplicate fields onto posts the merchant
     * never edited and could silently re-key or orphan them, so read-time
     * resolution is the field-preserving choice).
     *
     * No-op contract: when neither WPML nor Polylang is active the original id is
     * returned unchanged, so non-translated stores execute exactly as before.
     *
     * @param int    $metaId      The ordered product or variation post id.
     * @param string $elementType WPML element type for $metaId: 'product' or
     *                            'product_variation'. (Ignored by Polylang, which
     *                            keys purely on post id + language.)
     * @return int The default-language source post id, or $metaId if none resolves.
     */
    public static function resolveMetaSourceId( int $metaId, string $elementType ) : int {
        if ( $metaId <= 0 ) {
            return $metaId;
        }
        // WPML: translate the ordered id to the site's default language. Passing
        // $returnOriginalIfMissing = true guarantees a non-empty result (the id
        // itself when no translation exists), so a default-language or non-WPML
        // product round-trips to the same id. The id is used ONLY as a
        // get_post_meta() key by the caller — never to rebuild a product object —
        // so the known WPML caveat about variation objects returning parent
        // attributes does not apply.
        if ( has_filter( 'wpml_object_id' ) && has_filter( 'wpml_default_language' ) ) {
            $defaultLang = apply_filters( 'wpml_default_language', null );
            if ( !empty( $defaultLang ) ) {
                $resolved = apply_filters(
                    'wpml_object_id',
                    $metaId,
                    $elementType,
                    true,
                    $defaultLang
                );
                if ( !empty( $resolved ) && (int) $resolved > 0 ) {
                    return (int) $resolved;
                }
            }
        }
        // Polylang: fetch the post's default-language counterpart. pll_get_post()
        // returns the same id for a default-language post, and false/null/0 when the
        // post has no translation in the requested language — in which case we keep
        // the original id.
        if ( function_exists( 'pll_get_post' ) && function_exists( 'pll_default_language' ) ) {
            $defaultLang = pll_default_language();
            if ( !empty( $defaultLang ) ) {
                $resolved = pll_get_post( $metaId, $defaultLang );
                if ( !empty( $resolved ) && (int) $resolved > 0 ) {
                    return (int) $resolved;
                }
            }
        }
        // WCML secondary fallback (variations only): when wpml_object_id could not
        // resolve — WPML core inactive but WooCommerce Multilingual present, or the
        // icl_translations link is missing/broken — WCML still stamps every
        // translated variation with its default-language SOURCE variation id in
        // _wcml_duplicate_of_variation (e.g. en var 990945 -> de var 989870 on the
        // translated store). Read it as a last resort so a secondary-language order
        // still resolves to the original variation's split config. Read-only, like
        // the rest of this resolver.
        if ( $elementType === 'product_variation' ) {
            $wcmlSource = (int) get_post_meta( $metaId, '_wcml_duplicate_of_variation', true );
            if ( $wcmlSource > 0 && $wcmlSource !== $metaId ) {
                return $wcmlSource;
            }
        }
        return $metaId;
    }

    private function isHposEnabled() : bool {
        return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
    }

}
