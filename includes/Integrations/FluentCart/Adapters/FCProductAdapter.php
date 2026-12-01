<?php

namespace SplitPay\Integrations\FluentCart\Adapters;

use SplitPay\Contracts\ProductAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCProductAdapter implements ProductAdapterInterface {

	public function getConnectedAccounts( int $productId ): array {
		$integration = $this->getIntegrationSettings( $productId );
		if ( $integration !== null && ! empty( $integration['connected_account'] ) ) {
			return [ 0 => $integration['connected_account'] ];
		}

		$accounts = get_post_meta( $productId, '_bsd_spscwt_product_connected_account', true );

		return is_array( $accounts ) ? $accounts : [];
	}

	public function getTransferType( int $productId ): array {
		$integration = $this->getIntegrationSettings( $productId );
		if ( $integration !== null && ! empty( $integration['transfer_type'] ) ) {
			return [ 0 => $integration['transfer_type'] ];
		}

		$types = get_post_meta( $productId, '_bsd_spscwt_product_type', true );

		return is_array( $types ) ? $types : [];
	}

	public function getTransferPercentage( int $productId ): array {
		$integration = $this->getIntegrationSettings( $productId );
		if ( $integration !== null && isset( $integration['transfer_percentage'] ) && $integration['transfer_percentage'] !== '' ) {
			return [ 0 => $integration['transfer_percentage'] ];
		}

		$percentages = get_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage', true );

		return is_array( $percentages ) ? $percentages : [];
	}

	public function getTransferAmount( int $productId ): array {
		$integration = $this->getIntegrationSettings( $productId );
		if ( $integration !== null && isset( $integration['transfer_amount'] ) && $integration['transfer_amount'] !== '' ) {
			return [ 0 => $integration['transfer_amount'] ];
		}

		$amounts = get_post_meta( $productId, '_bsd_spscwt_product_amount', true );

		return is_array( $amounts ) ? $amounts : [];
	}

	public function getShippingTransferSettings( int $productId ): array {
		$integration = $this->getIntegrationSettings( $productId );
		if ( $integration !== null && ! empty( $integration['shipping_transfer_type'] ) && $integration['shipping_transfer_type'] !== 'none' ) {
			return [
				'types'       => [ 0 => $integration['shipping_transfer_type'] ],
				'percentages' => [ 0 => $integration['shipping_transfer_percentage'] ?? '' ],
				'amounts'     => [ 0 => $integration['shipping_transfer_amount'] ?? '' ],
			];
		}

		$types       = get_post_meta( $productId, '_bsd_spscwt_shipping_type', true );
		$percentages = get_post_meta( $productId, '_bsd_prod_shipping_percentage', true );
		$amounts     = get_post_meta( $productId, '_bsd_spscwt_shipping_amount', true );

		return [
			'types'       => is_array( $types ) ? $types : [],
			'percentages' => is_array( $percentages ) ? $percentages : [],
			'amounts'     => is_array( $amounts ) ? $amounts : [],
		];
	}

	private function getIntegrationSettings( int $productId ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'fct_product_meta';

		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
			return null;
		}

		$row = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$table} WHERE object_id = %d AND object_type = 'product_integration' AND meta_key = 'split_pay_connect' LIMIT 1",
				$productId
			)
		);

		if ( empty( $row ) ) {
			return null;
		}

		$data = json_decode( $row, true );
		if ( ! is_array( $data ) || empty( $data['connected_account'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Keep the FluentCart `fct_product_meta` 'split_pay_connect' JSON row — the
	 * source every read PREFERS (getIntegrationSettings() here and
	 * FCOrderAdapter::getProductSplitPaySettings()) — in sync with a metabox save.
	 *
	 * Historically only the Bulk Editor wrote this row (class-bsd-sca.php), while
	 * the metabox save() wrote ONLY WP post_meta. Reads always prefer the JSON row,
	 * so a bulk-editor-touched FC product permanently SHADOWED later metabox edits:
	 * the new vendor/percentage/amount were invisible to both the editor render AND
	 * the order/transfer path (money kept going to the stale vendor). Mirroring the
	 * bulk-editor JSON shape (class-bsd-sca.php:1557-1589) makes the metabox the
	 * single winner — its edit is what BOTH render and the transfer path read.
	 *
	 * Slot 0 is authoritative for the single-row JSON shape FluentCart stores (the
	 * bulk editor likewise persists only the first slot to the JSON row). When the
	 * metabox clears the vendor (no account), the JSON row is DELETED so reads fall
	 * back cleanly to post_meta / global — never resurrecting a stale JSON vendor.
	 *
	 * @param int                  $productId The fluent-products post id.
	 * @param array<string,mixed>  $settings  The same parallel arrays passed to
	 *                                         saveProductSplitPaySettings().
	 */
	private function writeIntegrationSettings( int $productId, array $settings ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'fct_product_meta';

		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
			return;
		}

		$accounts = is_array( $settings['connected_accounts'] ?? null ) ? array_values( $settings['connected_accounts'] ) : [];
		$account  = '';
		foreach ( $accounts as $candidate ) {
			if ( trim( (string) $candidate ) !== '' ) {
				$account = trim( (string) $candidate );
				break;
			}
		}

		// No vendor selected in the metabox → remove the shadowing JSON row so reads
		// fall back to post_meta / global instead of resurrecting a stale vendor.
		if ( $account === '' ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE object_id = %d AND object_type = 'product_integration' AND meta_key = 'split_pay_connect'",
					$productId
				)
			);

			return;
		}

		$first = static function ( $value ) {
			if ( is_array( $value ) ) {
				return reset( $value );
			}

			return $value;
		};

		$shippingType = (string) ( $first( $settings['shipping_types'] ?? '' ) ?: '' );

		$json = wp_json_encode( [
			'name'                         => 'Split Pay Transfer',
			'connected_account'            => $account,
			'transfer_type'                => (string) ( $first( $settings['transfer_types'] ?? '' ) ?: '' ),
			'transfer_percentage'          => (string) ( $first( $settings['transfer_percentages'] ?? '' ) ?? '' ),
			'transfer_amount'              => (string) ( $first( $settings['transfer_amounts'] ?? '' ) ?? '' ),
			'shipping_transfer_type'       => $shippingType !== '' ? $shippingType : 'none',
			'shipping_transfer_percentage' => (string) ( $first( $settings['shipping_percentages'] ?? '' ) ?? '' ),
			'shipping_transfer_amount'     => (string) ( $first( $settings['shipping_amounts'] ?? '' ) ?? '' ),
			'enabled'                      => true,
			'conditionals'                 => [],
		] );

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE object_id = %d AND object_type = 'product_integration' AND meta_key = 'split_pay_connect' LIMIT 1",
				$productId
			)
		);

		if ( $existing ) {
			$wpdb->update(
				$table,
				[ 'meta_value' => $json, 'updated_at' => current_time( 'mysql' ) ],
				[ 'id' => $existing ]
			);
		} else {
			$wpdb->insert(
				$table,
				[
					'object_id'   => $productId,
					'object_type' => 'product_integration',
					'meta_key'    => 'split_pay_connect',
					'meta_value'  => $json,
					'created_at'  => current_time( 'mysql' ),
					'updated_at'  => current_time( 'mysql' ),
				]
			);
		}
	}

	public function saveProductSplitPaySettings( int $productId, array $settings ): void {
		$accounts = apply_filters(
			'spp_before_save_product_accounts',
			$settings['connected_accounts'] ?? [],
			$productId
		);

		if ( empty( $accounts ) ) {
			delete_post_meta( $productId, '_bsd_spscwt_product_connected_account' );
		} else {
			update_post_meta( $productId, '_bsd_spscwt_product_connected_account', $accounts );
		}

		$types = apply_filters(
			'spp_before_save_product_types',
			$settings['transfer_types'] ?? [],
			$productId
		);

		if ( empty( $types ) ) {
			delete_post_meta( $productId, '_bsd_spscwt_product_type' );
		} else {
			update_post_meta( $productId, '_bsd_spscwt_product_type', $types );
		}

		$percentages = apply_filters(
			'spp_before_save_product_transfer_percentage',
			$settings['transfer_percentages'] ?? null,
			$productId
		);

		if ( $percentages === null ) {
			delete_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage' );
		} else {
			update_post_meta( $productId, '_stripe_connect_split_pay_transfer_percentage', $percentages );
		}

		$amounts = apply_filters(
			'spp_before_save_product_transfer_amount',
			$settings['transfer_amounts'] ?? [],
			$productId
		);

		if ( empty( $amounts ) ) {
			delete_post_meta( $productId, '_bsd_spscwt_product_amount' );
		} else {
			update_post_meta( $productId, '_bsd_spscwt_product_amount', $amounts );
		}

		$shippingTypes = apply_filters(
			'spp_before_save_product_shipping_transfer_type',
			$settings['shipping_types'] ?? [],
			$productId
		);

		if ( empty( $shippingTypes ) ) {
			delete_post_meta( $productId, '_bsd_spscwt_shipping_type' );
			delete_post_meta( $productId, '_bsd_prod_shipping_percentage' );
			delete_post_meta( $productId, '_bsd_spscwt_shipping_amount' );
		} else {
			update_post_meta( $productId, '_bsd_spscwt_shipping_type', $shippingTypes );
		}

		$shippingPercentages = apply_filters(
			'spp_before_save_product_shipping_transfer_percentage',
			$settings['shipping_percentages'] ?? null,
			$productId
		);

		if ( $shippingPercentages === null ) {
			delete_post_meta( $productId, '_bsd_prod_shipping_percentage' );
		} else {
			update_post_meta( $productId, '_bsd_prod_shipping_percentage', $shippingPercentages );
		}

		$shippingAmounts = apply_filters(
			'spp_before_save_product_shipping_transfer_amount',
			$settings['shipping_amounts'] ?? [],
			$productId
		);

		if ( empty( $shippingAmounts ) ) {
			delete_post_meta( $productId, '_bsd_spscwt_shipping_amount' );
		} else {
			update_post_meta( $productId, '_bsd_spscwt_shipping_amount', $shippingAmounts );
		}

		// Keep the FluentCart JSON row (the source both render and the transfer path
		// PREFER) in lock-step with this metabox save, using the SAME post-filter
		// values just written to post_meta. Without this, a bulk-editor-written JSON
		// row permanently shadows the metabox edit (read/write split-brain), routing
		// money to the stale vendor.
		$this->writeIntegrationSettings( $productId, [
			'connected_accounts'   => is_array( $accounts ) ? $accounts : [],
			'transfer_types'       => is_array( $types ) ? $types : [],
			'transfer_percentages' => is_array( $percentages ) ? $percentages : [],
			'transfer_amounts'     => is_array( $amounts ) ? $amounts : [],
			'shipping_types'       => is_array( $shippingTypes ) ? $shippingTypes : [],
			'shipping_percentages' => is_array( $shippingPercentages ) ? $shippingPercentages : [],
			'shipping_amounts'     => is_array( $shippingAmounts ) ? $shippingAmounts : [],
		] );
	}
}
