<?php

namespace SplitPay\Integrations\WooCommerce\Adapters;

use SplitPay\Contracts\ProductAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProductSettingsWriteRestoredException extends \RuntimeException {}

class WCProductAdapter implements ProductAdapterInterface {

	public function getConnectedAccounts( int $productId ): array {
		$value = get_post_meta( $productId, '_bsd_spscwt_product_connected_account', true );
		return is_array( $value ) ? $value : [];
	}

	public function getTransferType( int $productId ): array {
		$value = get_post_meta( $productId, '_bsd_spscwt_product_type', true );
		return is_array( $value ) ? $value : [];
	}

	public function getTransferPercentage( int $productId ): array {
		$value = get_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage', true );
		return is_array( $value ) ? $value : [];
	}

	public function getTransferAmount( int $productId ): array {
		$value = get_post_meta( $productId, '_bsd_spscwt_product_amount', true );
		return is_array( $value ) ? $value : [];
	}

	public function getShippingTransferSettings( int $productId ): array {
		$types       = get_post_meta( $productId, '_bsd_spscwt_shipping_type', true );
		$percentages = get_post_meta( $productId, '_bsd_prod_shipping_percentage', true );
		$amounts     = get_post_meta( $productId, '_bsd_spscwt_shipping_amount', true );

		return [
			'types'       => is_array( $types ) ? $types : [],
			'percentages' => is_array( $percentages ) ? $percentages : [],
			'amounts'     => is_array( $amounts ) ? $amounts : [],
		];
	}

	public function saveProductSplitPaySettings( int $productId, array $settings ): void {
		$accounts   = $settings['connected_accounts'] ?? null;
		$types      = $settings['transfer_types'] ?? null;
		$pcts       = $settings['transfer_percentages'] ?? null;
		$amounts    = $settings['transfer_amounts'] ?? null;
		$ship_types = $settings['shipping_types'] ?? null;
		$ship_pcts  = $settings['shipping_percentages'] ?? null;
		$ship_amts  = $settings['shipping_amounts'] ?? null;

		$accounts   = apply_filters( 'spp_before_save_product_accounts', $accounts, $productId );
		$types      = apply_filters( 'spp_before_save_product_types', $types, $productId );
		$pcts       = apply_filters( 'spp_before_save_product_transfer_percentage', $pcts, $productId );
		$amounts    = apply_filters( 'spp_before_save_product_transfer_amount', $amounts, $productId );
		$ship_types = apply_filters( 'spp_before_save_product_shipping_transfer_type', $ship_types, $productId );
		$ship_pcts  = apply_filters( 'spp_before_save_product_shipping_transfer_percentage', $ship_pcts, $productId );
		$ship_amts  = apply_filters( 'spp_before_save_product_shipping_transfer_amount', $ship_amts, $productId );

		$changes = [];
		if ( $accounts !== null ) {
			$changes['accounts'] = [ 'exists' => true, 'value' => $accounts ];
		}
		$changes['transfer_types']       = [ 'exists' => ! empty( $types ), 'value' => empty( $types ) ? [] : $types ];
		$changes['transfer_percentages'] = [ 'exists' => $pcts !== null, 'value' => $pcts === null ? [] : $pcts ];
		$changes['transfer_amounts']     = [ 'exists' => ! empty( $amounts ), 'value' => empty( $amounts ) ? [] : $amounts ];
		$changes['shipping_types']       = [ 'exists' => ! empty( $ship_types ), 'value' => empty( $ship_types ) ? [] : $ship_types ];
		$changes['shipping_percentages'] = [ 'exists' => $ship_pcts !== null, 'value' => $ship_pcts === null ? [] : $ship_pcts ];
		$changes['shipping_amount_modern'] = [ 'exists' => ! empty( $ship_amts ), 'value' => empty( $ship_amts ) ? [] : $ship_amts ];

		$apply = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_runtime_state_apply';
		$result = function_exists( $apply ) ? $apply( $productId, $changes ) : 'failed';
		if ( 'restored' === $result ) {
			throw new ProductSettingsWriteRestoredException( 'Split Pay restored the previous product recipient settings after a write failure.' );
		}
		if ( 'written' !== $result ) {
			throw new \RuntimeException( 'Split Pay could not verify the complete product recipient settings update.' );
		}
	}
}
