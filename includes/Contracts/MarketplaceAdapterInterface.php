<?php

namespace SplitPay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract every marketplace adapter (WCFM, Dokan, WC Vendors, …) implements.
 *
 * Deliberately PARALLEL TO — but separate from — IntegrationInterface. An
 * IntegrationInterface (WooCommerce / FluentCart) feeds the transfer pipeline
 * via IntegrationRegistry::getActiveGateways() and therefore moves real money.
 * A marketplace adapter governs UI + identity behaviour ONLY: who the vendor of
 * a product is, what their commission rate is, where their Connect CTA renders.
 * Keeping the two in different registries makes it impossible by construction
 * for a marketplace to be mistaken for a payment gateway in the money path.
 *
 * Coexistence philosophy: Split Pay owns the money rail; the marketplace plugin
 * owns identity, dashboards, registration and commission *display*. An adapter
 * READS three things from its marketplace (vendor-of-product, vendor's tier,
 * plan commission %), optionally WRITES one thing back (a "paid" marker for
 * reconciliation), and otherwise leaves the marketplace untouched. The same
 * contract is what lets Dokan / WC Vendors drop in later as one new class each.
 *
 * @since 3.8.0
 */
interface MarketplaceAdapterInterface {

	/** Stable machine id, e.g. 'wcfm'. Keys the registry + setting storage. */
	public function id(): string;

	/** Human label for the card header, e.g. 'WCFM'. */
	public function label(): string;

	/** Documentation URL for the card's "Learn more" link. */
	public function docsUrl(): string;

	/**
	 * Whether this marketplace plugin is present on the site at all. Gates both
	 * whether the card renders and whether registerHooks() binds behaviour.
	 *
	 * MUST be keyed primarily on load-time signals (plugin version constants,
	 * which are defined before ANY plugins_loaded callback fires) so it returns
	 * the right answer at every hook priority — including the early priority the
	 * registry is bootstrapped on.
	 */
	public function present(): bool;

	/**
	 * Each sub-component of the marketplace detected SEPARATELY, so the card can
	 * show one chip per module. One row per component:
	 *   [ 'key' => string, 'label' => string, 'present' => bool, 'version' => string ]
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function detectComponents(): array;

	/**
	 * Status rows for the card's `.spp-checks` list. One row per check:
	 *   [ 'label' => string, 'state' => 'ok'|'warn'|'off'|'info', 'value' => string ]
	 * A 'warn' row renders as the double-pay / missing-account warning style.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function statusChecks(): array;

	/**
	 * Settings schema consumed by the generic card shell. Keyed by the setting's
	 * sub-key inside the shared `spp_marketplace_settings` option:
	 *   [ 'type'    => 'toggle'|'select',
	 *     'label'   => string,
	 *     'help'    => string,             // optional
	 *     'choices' => array<string,string>, // selects only
	 *     'default' => string,
	 *     'pro'     => bool ]              // gate behind a premium licence
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function settingsSchema(): array;

	/**
	 * Bind behaviour hooks. Called once, only when present() is true. Any
	 * premium-only behaviour is PRO-gated inside the implementation.
	 */
	public function registerHooks(): void;

	/**
	 * Render the adapter-owned collapsible subsection HTML (e.g. WCFM's Vendor
	 * Plans → commission % → derived transfer % table). Echoes directly.
	 */
	public function renderSubsection(): void;
}
