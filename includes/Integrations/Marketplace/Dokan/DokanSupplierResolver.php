<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fires the per-product Supplier Vendor transfer — the engine half of the
 * headline Dokan feature.
 *
 * Rather than merge the supplier into a product's saved recipient arrays (which
 * would collide with manual splits and the dashboard re-index), it INJECTS the
 * supplier as one extra recipient on each order item at transfer time via the
 * spp_order_items filter. The supplier therefore rides the existing, fully-tested
 * product transfer pass: the engine mode-normalizes the injected account to the
 * charge mode (resolveAccountIdForVendor), skips ≤0 amounts, logs the transfer,
 * and reverses it on refund — all unchanged. Resolution is fresh per charge, so a
 * vendor who connects later (or whose Dokan account we auto-adopt) just works.
 *
 * The supplier's vendor + payment come from the dedicated meta DokanSupplierField
 * stores; this never reads or writes Dokan's own ledger.
 *
 * @since 3.8.0
 */
class DokanSupplierResolver {

	private VendorAccountResolver $resolver;

	/**
	 * acct_ ids injected as a Dokan supplier during this request, so the transfer
	 * created for each can be tagged in Stripe metadata (see tagSupplierTransferMeta).
	 *
	 * @var array<string,true> site scope + acct_ id => true
	 */
	private array $supplierAccounts = array();

	public function __construct( VendorAccountResolver $resolver ) {
		$this->resolver = $resolver;
	}

	public function registerHooks(): void {
		add_filter( 'spp_order_items', [ $this, 'injectSuppliers' ], 10, 2 );
		// Mark the supplier's transfer with Stripe metadata so it's distinguishable
		// in the Stripe dashboard and the Transfers tab — WITHOUT a distinct
		// integration_source. Dokan orders are WooCommerce orders sharing Woo's
		// order-id space, and 3.8.0 scopes refund reversals to
		// integration_source='woocommerce', so the source must stay 'woocommerce'
		// or reversal/debt-ledger matching would break. This is context only.
		add_filter( 'spp_product_wise_meta_data', [ $this, 'tagSupplierTransferMeta' ], 10, 3 );
	}

	/**
	 * @param mixed $items TransferableItem[]
	 * @param mixed $order WC_Order (unused)
	 * @return mixed
	 */
	public function injectSuppliers( $items, $order = null ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}
		foreach ( $items as $item ) {
			if ( is_object( $item ) && isset( $item->product_id ) ) {
				$this->injectSupplier( $item );
			}
		}
		return $items;
	}

	/** Append the product's configured supplier as one index-aligned recipient row. */
	private function injectSupplier( $item ): void {
		$productId = (int) $item->product_id;
		// The supplier is configured per PRODUCT. For a variation order-item the
		// item's product_id is the variation, so read the config off the parent.
		$supplierSrc = $this->supplierSourceId( $productId );
		if ( $supplierSrc === 0 ) {
			return;
		}
		$vendorId = (int) get_post_meta( $supplierSrc, '_bsd_spp_dokan_supplier_vendor_id', true );
		// Safety: a supplier must be a DIFFERENT vendor than the one listing the
		// product. If they're the same, Dokan already pays them — injecting a
		// supplier transfer would double-pay. Skip.
		if ( $vendorId === $this->resolver->vendorIdForProduct( $productId ) ) {
			return;
		}
		$value = (float) get_post_meta( $supplierSrc, '_bsd_spp_dokan_supplier_value', true );
		if ( $value <= 0 ) {
			return;
		}
		// Pass '' so the engine's product pass mode-normalizes to the charge mode,
		// exactly like a manual product row. '' = vendor connected in no usable mode.
		$acct = $this->resolver->accountIdForVendor( $vendorId, '' );
		if ( $acct === '' ) {
			return; // not connected → no transfer (status check + dashboard CTA surface it)
		}
		// Remember this is a supplier destination so its transfer gets tagged.
		$this->supplierAccounts[ $this->supplierAccountKey( $acct ) ] = true;

		$type = get_post_meta( $supplierSrc, '_bsd_spp_dokan_supplier_type', true );
		$type = ( $type === 'percentage' ) ? 'percentage' : 'amount';

		$accts = is_array( $item->connected_accounts ) ? $item->connected_accounts : [];
		$idx   = empty( $accts ) ? 0 : ( (int) max( array_map( 'intval', array_keys( $accts ) ) ) + 1 );

		$item->connected_accounts[ $idx ]   = $acct;
		$item->transfer_types[ $idx ]       = $type;
		$item->transfer_percentages[ $idx ] = ( $type === 'percentage' ) ? (string) $value : '';
		$item->transfer_amounts[ $idx ]     = ( $type === 'percentage' ) ? '' : (string) $value;

		// A supplier-only product had no manual accounts → flip it to product-level so
		// the product pass processes it (WC path gates the pass on connected_accounts,
		// but keep the flag consistent for any integration that reads transfer_level).
		if ( isset( $item->transfer_level ) && $item->transfer_level === 'global' ) {
			$item->transfer_level = 'product';
		}
	}

	/**
	 * The product id the supplier config lives on: the order item's own product
	 * when it carries supplier meta, else its parent (the supplier is set once on
	 * the parent of a variable product, not per variation). 0 when neither has a
	 * supplier configured.
	 */
	private function supplierSourceId( int $productId ): int {
		if ( $productId <= 0 ) {
			return 0;
		}
		if ( (int) get_post_meta( $productId, '_bsd_spp_dokan_supplier_vendor_id', true ) > 0 ) {
			return $productId;
		}
		$parent = (int) get_post_field( 'post_parent', $productId );
		if ( $parent > 0 && (int) get_post_meta( $parent, '_bsd_spp_dokan_supplier_vendor_id', true ) > 0 ) {
			return $parent;
		}
		return 0;
	}

	/**
	 * Stamp `spp_context = dokan_supplier` on the Stripe metadata of a transfer
	 * whose destination we injected as a supplier this request. Fires on the
	 * per-product transfer metadata filter (spp_product_wise_meta_data); the
	 * generic `split_pay` stamp and integration_source are untouched.
	 *
	 * @param mixed $metadata  array<string,scalar>
	 * @param mixed $orderId   int (unused — matched by destination account)
	 * @param mixed $accountId string destination acct_ for this transfer
	 * @return mixed
	 */
	public function tagSupplierTransferMeta( $metadata, $orderId = 0, $accountId = '' ) {
		if (
			is_array( $metadata )
			&& is_string( $accountId )
			&& isset( $this->supplierAccounts[ $this->supplierAccountKey( $accountId ) ] )
		) {
			$metadata['spp_context'] = 'dokan_supplier';
		}
		return $metadata;
	}

	/** Keep a reused integration instance from carrying supplier context across subsites. */
	private function supplierAccountKey( string $accountId ): string {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return $blogId . '|' . $prefix . '|' . $accountId;
	}
}
