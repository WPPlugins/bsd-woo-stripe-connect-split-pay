<?php

namespace SplitPay\Integrations\FluentCart\Adapters;

use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\TransferableItem;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCOrderAdapter implements OrderAdapterInterface {

	private object $order;
	private object $transaction;

	public function __construct( object $order, object $transaction ) {
		$this->order       = $order;
		$this->transaction = $transaction;
	}

	public function getOrderId(): int {
		return (int) $this->order->id;
	}

	private function getOrderItemsFromDb(): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}fct_order_items WHERE order_id = %d",
				$this->order->id
			)
		) ?: [];
	}

	private function centsToDecimal( $cents ): float {
		return (float) $cents / 100.0;
	}

	private function getProductSplitPaySettings( int $productId ): array {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->prefix}fct_product_meta WHERE object_id = %d AND object_type = 'product_integration' AND meta_key = 'split_pay_connect' LIMIT 1",
			$productId
		) );

		if ( ! empty( $raw ) ) {
			$data = json_decode( $raw, true );
			if ( is_array( $data ) && ! empty( $data['connected_account'] ) ) {
				return [
					'connected_accounts'   => [ 0 => $data['connected_account'] ],
					'transfer_types'       => [ 0 => $data['transfer_type'] ?? 'percentage' ],
					'transfer_percentages' => [ 0 => $data['transfer_percentage'] ?? '' ],
					'transfer_amounts'     => [ 0 => $data['transfer_amount'] ?? '' ],
					'shipping_types'       => [ 0 => $data['shipping_transfer_type'] ?? 'none' ],
					'shipping_percentages' => [ 0 => $data['shipping_transfer_percentage'] ?? '' ],
					'shipping_amounts'     => [ 0 => $data['shipping_transfer_amount'] ?? '' ],
				];
			}
		}

		$accts = get_post_meta( $productId, '_bsd_spscwt_product_connected_account', true );
		if ( empty( array_filter( (array) $accts ) ) ) {
			$accts = [];
		}
		if ( ! empty( $accts ) && is_array( $accts ) ) {
			return [
				'connected_accounts'   => $accts,
				'transfer_types'       => get_post_meta( $productId, '_bsd_spscwt_product_type', true ) ?: [],
				'transfer_percentages' => get_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage', true ) ?: [],
				'transfer_amounts'     => get_post_meta( $productId, '_bsd_spscwt_product_amount', true ) ?: [],
				'shipping_types'       => get_post_meta( $productId, '_bsd_spscwt_shipping_type', true ) ?: [],
				'shipping_percentages' => get_post_meta( $productId, '_bsd_prod_shipping_percentage', true ) ?: [],
				'shipping_amounts'     => get_post_meta( $productId, '_bsd_spscwt_shipping_amount', true ) ?: [],
			];
		}

		return [
			'connected_accounts'   => [],
			'transfer_types'       => [],
			'transfer_percentages' => [],
			'transfer_amounts'     => [],
			'shipping_types'       => [],
			'shipping_percentages' => [],
			'shipping_amounts'     => [],
		];
	}

	/** @return TransferableItem[] */
	public function getItems(): array {
		$items      = [];
		$orderItems = $this->getOrderItemsFromDb();

		if ( empty( $orderItems ) ) {
			return $items;
		}

		// FluentCart writes a RENEWAL child order's item with line_total = the
		// ENTIRE charged amount — the recurring total INCLUDING exclusive tax
		// (SubscriptionService::recordRenewalPayment sets line_total to the
		// transaction total and subtotal/unit_price to total − tax) — whereas a
		// first order's line_total is tax-exclusive. Splitting the raw renewal
		// value over-paid the vendor by split% × tax on every cycle. The order
		// row's own `type` column is the ground truth for this shape difference
		// (Status::ORDER_TYPE_RENEWAL), so the tax netting below is scoped to it:
		// first-order rows are already tax-exclusive and would double-subtract.
		$isRenewal = ( (string) ( $this->order->type ?? '' ) === 'renewal' );

		foreach ( $orderItems as $orderItem ) {
			$productId = (int) ( $orderItem->post_id ?? 0 );

			if ( $productId === 0 ) {
				continue;
			}

			$settings = $this->getProductSplitPaySettings( $productId );

			$connectedAccounts   = $settings['connected_accounts'];
			$transferTypes       = $settings['transfer_types'];
			$transferPercentages = $settings['transfer_percentages'];
			$transferAmounts     = $settings['transfer_amounts'];

			$shippingTransferSettings = [
				'types'       => is_array( $settings['shipping_types'] ) ? $settings['shipping_types'] : [],
				'percentages' => is_array( $settings['shipping_percentages'] ) ? $settings['shipping_percentages'] : [],
				'amounts'     => is_array( $settings['shipping_amounts'] ) ? $settings['shipping_amounts'] : [],
			];

			$transferLevel = empty( $connectedAccounts ) ? 'global' : 'product';

			$quantity      = (int) ( $orderItem->quantity ?? 1 );
			$lineTotalRaw  = (int) ( $orderItem->line_total ?? 0 );
			if ( $isRenewal ) {
				// Net the renewal's recorded tax out of the split base so it matches
				// first-order semantics (tax-exclusive). Shipping folded into a
				// physical subscription's recurring total is NOT separable —
				// FluentCart records no per-renewal shipping breakdown (the item's
				// shipping_charge and the child order's shipping_total stay 0).
				$lineTotalRaw = max( 0, $lineTotalRaw - (int) ( $orderItem->tax_amount ?? 0 ) );
			}
			$lineTotal = $this->centsToDecimal( $lineTotalRaw );
			$unitPrice = $this->centsToDecimal( $orderItem->unit_price ?? 0 );

			// coupon_adjusted_line_total is left at its null default: FluentCart has
			// no per-line WC_Order_Item snapshot, so TransferCalculator falls back to
			// the parseCoupons/getCoupons path below. FC reads discount_type from its
			// own fct_applied_coupons table (not WC_Coupon), so it is NOT exposed to
			// the WPML-localized-discount_type bug the P0 snapshot guards against.
			$transferableItem = new TransferableItem(
				$productId,
				'fluent-products',
				$quantity,
				$unitPrice,
				$lineTotal,
				0.0,
				[],
				0.0,
				is_array( $connectedAccounts ) ? $connectedAccounts : [],
				is_array( $transferTypes ) ? $transferTypes : [],
				is_array( $transferPercentages ) ? $transferPercentages : [],
				is_array( $transferAmounts ) ? $transferAmounts : [],
				$shippingTransferSettings,
				$transferLevel,
				null,
				$productId
			);
			$transferableItem->order_item_id = (int) ( $orderItem->id ?? 0 );
			$items[] = $transferableItem;
		}

		return apply_filters( 'spp_fc_order_transferable_items', $items, $this->order );
	}

	public function getSubtotal(): float {
		return $this->centsToDecimal( $this->order->subtotal ?? $this->order->total_amount ?? 0 );
	}

	public function getShippingTotal(): float {
		return $this->centsToDecimal( $this->order->shipping_total ?? 0 );
	}

	public function getShippingMethods(): array {
		return [];
	}

	public function getTaxItems(): array {
		return [];
	}

	public function getCoupons(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'fct_applied_coupons';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE order_id = %d",
				$this->order->id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	public function getCurrency(): string {
		if ( ! empty( $this->order->currency ) ) {
			return strtolower( $this->order->currency );
		}

		return 'usd';
	}

	public function getCustomerInfo(): array {
		$customer = $this->order->customer ?? null;

		if ( $customer === null ) {
			return [
				'first_name' => '',
				'last_name'  => '',
				'email'      => '',
			];
		}

		$fullName  = $customer->full_name ?? '';
		$nameParts = explode( ' ', trim( $fullName ), 2 );

		return [
			'first_name' => $nameParts[0] ?? '',
			'last_name'  => $nameParts[1] ?? '',
			'email'      => $customer->email ?? '',
		];
	}

	/** @return mixed */
	public function getOrderMeta( string $key ) {
		global $wpdb;

		$table = $wpdb->prefix . 'fct_order_meta';

		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s LIMIT 1",
				$this->order->id,
				$key
			)
		);
	}

	/** Return every canonical row for uniqueness-sensitive money metadata. */
	public function getOrderMetaValuesFresh( string $key ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'fct_order_meta';
		$values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s ORDER BY id ASC",
				$this->order->id,
				$key
			)
		);
		if ( ! is_array( $values ) ) {
			throw new \RuntimeException( 'FluentCart returned malformed order metadata.' );
		}
		return array_values( $values );
	}

	public function setOrderMeta( string $key, $value ): void {
		global $wpdb;

		$table    = $wpdb->prefix . 'fct_order_meta';
		$existing = $this->getOrderMeta( $key );

		if ( $existing !== null ) {
			$wpdb->update(
				$table,
				[ 'meta_value' => $value ],
				[
					'order_id' => $this->order->id,
					'meta_key' => $key,
				]
			);
		} else {
			$wpdb->insert(
				$table,
				[
					'order_id'   => $this->order->id,
					'meta_key'   => $key,
					'meta_value' => $value,
				]
			);
		}
	}

	public function addOrderNote( string $note ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'fct_activity';

		$wpdb->insert(
			$table,
			[
				'status'      => 'success',
				'log_type'    => 'activity',
				'module_type' => 'FluentCart\\App\\Models\\Order',
				'module_id'   => $this->order->id,
				'module_name' => 'Split Pay',
				'title'       => 'Split Pay Transfer',
				'content'     => $note,
				'read_status' => 'unread',
				'created_by'  => 'Split Pay Plugin',
				'created_at'  => current_time( 'mysql', true ),
				'updated_at'  => current_time( 'mysql', true ),
			]
		);
	}

	public function isTransferProcessed(): bool {
		return $this->getOrderMeta( 'spp_transfer_processed' ) === '1';
	}

	public function markTransferProcessed(): void {
		$this->setOrderMeta( 'spp_transfer_processed', '1' );
	}
}
