<?php

namespace SplitPay\Core;

use SplitPay\Contracts\MarketplaceAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry of marketplace adapters — a singleton parallel to IntegrationRegistry
 * that is deliberately NOT part of the payment / transfer pipeline.
 *
 * IntegrationRegistry::getActiveGateways() feeds the money path; anything in it
 * can move funds. A marketplace adapter must never land there, so it lives in
 * this separate registry instead. Adding Dokan / WC Vendors later is one new
 * class + one register() call — the card shell and behaviour binding are generic.
 *
 * Bootstrapped from the main plugin file on plugins_loaded:6 (right after the
 * WCFMCompat save-shim at :5), with parity extension hooks
 * `spp_register_marketplaces` / `spp_marketplaces` mirroring the integration
 * registry's `spp_register_integrations` / `spp_integrations`.
 *
 * @since 3.8.0
 */
class MarketplaceRegistry {

	private static ?self $instance = null;

	/** @var MarketplaceAdapterInterface[] keyed by adapter id. */
	private array $adapters = [];

	private function __construct() {}

	public static function getInstance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function register( MarketplaceAdapterInterface $adapter ): void {
		$this->adapters[ $adapter->id() ] = $adapter;
	}

	/** @return MarketplaceAdapterInterface[] All registered adapters, present or not. */
	public function getAll(): array {
		return $this->adapters;
	}

	/**
	 * Adapters whose marketplace plugin is actually present on this site — the
	 * set the Marketplaces UI section renders and whose hooks get bound.
	 *
	 * @return MarketplaceAdapterInterface[]
	 */
	public function getPresent(): array {
		return array_filter(
			$this->adapters,
			static fn( MarketplaceAdapterInterface $a ) => $a->present()
		);
	}

	public function getById( string $id ): ?MarketplaceAdapterInterface {
		return $this->adapters[ $id ] ?? null;
	}

	/**
	 * Whether a given adapter's marketplace plugin is actually present on this site.
	 *
	 * Convenience for code OUTSIDE the registry — admin partials, settings tabs,
	 * notices — that must gate marketplace-specific UI on the marketplace really
	 * being active. Both adapters are register()ed unconditionally at bootstrap, so
	 * getById() always returns the object; present() is what reflects the live
	 * plugin-version constants. Without this gate a stale saved setting (e.g. a
	 * `wcfm_membership` commission source left behind after WCFM is deactivated)
	 * would keep driving a read-only lock / "WCFM tier" notice on a store where
	 * WCFM is no longer present — the cross-mode bleed this guards against.
	 *
	 * Static + self-instantiating so plain partials need no handle on the singleton.
	 * Avoids the `?->` null-safe operator to stay PHP 7.4-compatible.
	 *
	 * @since 3.8.0
	 */
	public static function isActive( string $id ): bool {
		$adapter = self::getInstance()->getById( $id );

		return $adapter !== null && $adapter->present();
	}
}
