<?php

namespace SplitPay\Core;

use SplitPay\Contracts\GatewayAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 3.8.0 — per-integration Stripe mode + connection model.
 *
 * Each payment integration (WooCommerce Stripe, Payment Plugins for Stripe, FluentCart
 * Stripe, …) can INDEPENDENTLY be in test or live mode with its own keys, so a single
 * global "active Stripe mode" is wrong. This reports each ACTIVE gateway's own mode (from
 * the gateway adapter's isTestMode()) and whether the platform is connected (a usable
 * secret key exists) in EACH mode — using the same per-integration key options the
 * Integrations tab shows, so the answers never disagree.
 *
 * Pure: option reads + one ConnectedAccounts::countByMode() call. No Stripe calls, no DB
 * writes. Built on IntegrationRegistry, so adding an integration = registering its adapter
 * (plus, at most, one row in the filterable source map below). Degrades to an empty
 * snapshot when the registry/adapters aren't loaded.
 *
 * @since 3.8.0
 */
final class IntegrationModes {

	/**
	 * Gateway id (GatewayAdapterInterface::getId()) → [ test_option, live_option ].
	 *
	 * This is the shipped extension boundary used by readiness when it resolves
	 * an integration's effective transfer key. Keeping the filter here gives
	 * every readiness consumer the same provider-free option projection.
	 *
	 * @internal
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function keyOptions(): array {
		$map = array(
			'wc_stripe'                 => array( 'spp_wc_stripe_test_secret_key', 'spp_wc_stripe_live_secret_key' ),
			'wc_stripe_payment_plugins' => array( 'spp_pp_stripe_test_secret_key', 'spp_pp_stripe_live_secret_key' ),
			'fluentcart_stripe'         => array( 'spp_fc_stripe_test_secret_key', 'spp_fc_stripe_live_secret_key' ),
		);
		return function_exists( 'apply_filters' )
			? (array) apply_filters( 'spp_integration_key_options', $map )
			: $map;
	}

	/**
	 * Gateway id → the transfer-log `integration_source` value its rows carry. Filterable.
	 *
	 * @return array<string,string>
	 */
	private static function sourceMap(): array {
		$map = array(
			'wc_stripe'                 => 'woocommerce',
			'wc_stripe_payment_plugins' => 'woocommerce',
			'spp_generic_stripe'        => 'woocommerce',
			'fluentcart_stripe'         => 'fluentcart',
		);
		return (array) apply_filters( 'spp_integration_source_map', $map );
	}

	/**
	 * Is the platform connected (a usable secret key exists) for $gatewayId in $mode?
	 * Use the same provider-free effective-key projection as readiness and runtime.
	 */
	private static function connectedInMode( string $gatewayId, string $mode ): bool {
		$readiness = ReadinessEvaluator::integrationLocal(
			$gatewayId,
			$mode,
			ReadinessEvaluator::fromState( array( 'mode' => $mode ) )
		);
		return ! empty( $readiness['key']['detected'] );
	}

	/**
	 * Per-integration snapshot — one entry per ACTIVE gateway.
	 *
	 * @return array<int,array{id:string,name:string,source:string,active:bool,mode:string,connected_test:bool,connected_live:bool,synced_test:bool,synced_live:bool}>
	 */
	public static function snapshot(): array {
		if ( ! class_exists( '\\SplitPay\\Core\\IntegrationRegistry' ) ) {
			return array();
		}
		try {
			$gateways = IntegrationRegistry::getInstance()->getActiveGateways();
		} catch ( \Throwable $e ) {
			return array();
		}
		if ( empty( $gateways ) ) {
			return array();
		}

		// Synced-account counts are store-wide (accounts aren't tagged per integration),
		// so compute once and expose as a secondary diagnostic only.
		$counts = array( 'test' => 0, 'live' => 0 );
		if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
			try {
				$c              = ( new ConnectedAccounts() )->countByMode();
				$counts['test'] = (int) ( $c['test'] ?? 0 );
				$counts['live'] = (int) ( $c['live'] ?? 0 );
			} catch ( \Throwable $e ) {
				$counts = array( 'test' => 0, 'live' => 0 );
			}
		}

		$sources = self::sourceMap();
		$out     = array();
		$seen    = array();
		foreach ( $gateways as $gw ) {
			if ( ! $gw instanceof GatewayAdapterInterface || ! $gw->isActive() ) {
				continue;
			}
			$id = $gw->getId();
			if ( $id === '' || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'             => $id,
				'name'           => $gw->getName(),
				'source'         => $sources[ $id ] ?? 'woocommerce',
				'active'         => true,
				'mode'           => $gw->isTestMode() ? 'test' : 'live',
				'connected_test' => self::connectedInMode( $id, 'test' ),
				'connected_live' => self::connectedInMode( $id, 'live' ),
				'synced_test'    => $counts['test'] > 0,
				'synced_live'    => $counts['live'] > 0,
			);
		}
		return $out;
	}

	/**
	 * Active integrations NOT connected (no usable platform key) in $mode — drives the
	 * Transfers-tab "some transfer data may be missing" warning.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function unconnectedIn( string $mode ): array {
		$mode = ( $mode === 'test' ) ? 'test' : 'live';
		$key  = 'connected_' . $mode;
		return array_values( array_filter(
			self::snapshot(),
			static function ( $row ) use ( $key ) {
				return empty( $row[ $key ] );
			}
		) );
	}

	/**
	 * Validate a request's selected view mode. Returns 'test'|'live' when the
	 * `stripe_mode` param is a valid choice; otherwise the platform-key-authoritative
	 * default (so the CSV export and any param-less caller agree with the tabs). The
	 * Transfers list table layers a richer "mode that actually has rows" default on top
	 * of this for the initial view — see its get_stripe_mode().
	 *
	 * @param array<string,mixed> $request Usually $_REQUEST.
	 */
	public static function resolveViewMode( array $request ): string {
		$req = isset( $request['stripe_mode'] ) ? sanitize_text_field( wp_unslash( $request['stripe_mode'] ) ) : '';
		if ( $req === 'test' || $req === 'live' ) {
			return $req;
		}
		if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' ) ) {
			$m = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode();
			if ( $m === 'test' || $m === 'live' ) {
				return $m;
			}
		}
		return 'live';
	}
}
