<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

use SplitPay\Contracts\MarketplaceAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dokan (weDevs) marketplace adapter.
 *
 * Augmentation layer over the WooCommerce integration, parallel to WCFMIntegration
 * — but with one decisive difference in coexistence posture:
 *
 *   WCFM:  Split Pay tends to REPLACE the marketplace's payout (auto-link a
 *          vendor's products to their Split Pay account so Split Pay pays them).
 *   DOKAN: Dokan Stripe Express (separate charges & transfers) is normally the
 *          PRIMARY payout rail and keeps paying each vendor their commission
 *          untouched. Split Pay's job here is the SUPPLIER transfer — an extra,
 *          independent Stripe Transfer to a per-product "Supplier Vendor"
 *          (e.g. a brewery wholesaling through a bottle-shop's listing) fired
 *          from the same charge, never touching Dokan's commission ledger.
 *
 * So the Dokan-specific defaults differ from WCFM: product auto-link is OFF by
 * default (it would double-pay the vendor Dokan already pays), payout coexistence
 * defaults to "coexist" (do nothing — both rails are meant to run), and the
 * always-relevant feature is the per-product Supplier Vendor field + transfer.
 *
 * Detection agrees with WooCommerce\WCFMCompat's Dokan branch and is keyed on the
 * version constant (defined at file-load, before any plugins_loaded callback) so
 * present() is reliable at the early priority the registry binds on.
 *
 * @since 3.8.0
 */
class DokanIntegration implements MarketplaceAdapterInterface {

	/** Single shared option holding every marketplace adapter's settings. */
	public const SETTINGS_OPTION = 'spp_marketplace_settings';

	/**
	 * Default of every settingsSchema() key, without the translated labels.
	 * settingValue() runs from registerHooks() on plugins_loaded:6, before
	 * WordPress 6.7 allows translations to load, so it must not build the schema.
	 * Keep in step with settingsSchema(); a regression test compares the two.
	 */
	public const SETTING_DEFAULTS = [
		'spp_dokan_enabled'           => '0',
		'spp_dokan_enable_supplier'   => '1',
		'spp_dokan_adopt_connections' => '1',
		'spp_dokan_auto_assign_role'  => '1',
		'spp_dokan_autolink_products' => '0',
		'spp_dokan_commission_source' => 'manual',
		'spp_dokan_payout_mode'       => 'coexist',
	];

	/** In-depth Dokan integration docs. Per-feature anchors deep-link from the card. */
	public const DOCS_PAGE = 'https://docs.splitpayplugin.com/features/integrations-and-compatibility/dokan-marketplace/';

	public function id(): string {
		return 'dokan';
	}

	public function label(): string {
		return 'Dokan';
	}

	public function docsUrl(): string {
		return self::DOCS_PAGE;
	}

	/**
	 * Dokan present? Mirrors the Dokan branch of
	 * WCFMCompat::interceptingMarketplaceActive(). DOKAN_PLUGIN_VERSION is defined
	 * at file-load time so this is correct at every hook priority.
	 */
	public function present(): bool {
		return defined( 'DOKAN_PLUGIN_VERSION' )
			|| defined( 'WEDOCS_DOKAN_PLUGIN_VERSION' )
			|| class_exists( 'WeDevs_Dokan', false );
	}

	/**
	 * Dokan PRO present (beyond Dokan Lite)? The Pro-only surfaces (Stripe Express
	 * vendor connections, payout reconcile/guard) are verified against Dokan Pro
	 * 5.0.6 / Stripe Express module 3.11.2 and ship as fully supported. Detection
	 * keys off load-time constants + the main class so it's correct at any hook
	 * priority; drives the Dokan Pro chip in detectComponents().
	 */
	public function proPresent(): bool {
		return $this->constDefined( [ 'DOKAN_PRO_PLUGIN_VERSION', 'DOKAN_PRO_FILE' ] )
			|| $this->anyClass( [ 'Dokan_Pro', '\\WeDevs\\DokanPro\\Module' ] );
	}

	/**
	 * Each Dokan layer detected separately so the card shows one chip per layer.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function detectComponents(): array {
		$core_present = defined( 'DOKAN_PLUGIN_VERSION' ) || class_exists( 'WeDevs_Dokan', false );
		$pro_present  = $this->proPresent();
		$express      = $this->stripeExpressPresent();

		return [
			[
				'key'     => 'dokan_core',
				'label'   => __( 'Dokan core', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $core_present,
				'version' => $this->constOr( [ 'DOKAN_PLUGIN_VERSION' ] ),
			],
			[
				'key'     => 'dokan_pro',
				'label'   => __( 'Dokan Pro', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $pro_present,
				'version' => $this->constOr( [ 'DOKAN_PRO_PLUGIN_VERSION' ] ),
			],
			[
				'key'     => 'dokan_stripe_express',
				'label'   => __( 'Stripe Express', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $express,
				'version' => '',
			],
		];
	}

	/**
	 * Status rows for the card's `.spp-checks` list — only what can be reported
	 * truthfully. Dokan's own payout path is shown as INFO, not a warning, because
	 * Dokan paying the primary vendor is BY DESIGN here (Split Pay only adds the
	 * supplier transfer) — it becomes a warning only when product auto-link is on.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function statusChecks(): array {
		$checks = [];
		$pro    = $this->isPremium();

		// Supplier transfers — the headline Dokan feature.
		$supplierOn = $pro && $this->settingValue( 'spp_dokan_enable_supplier' ) === '1';
		$checks[]   = [
			'label' => __( 'Per-product Supplier Vendor transfers', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => $supplierOn ? 'ok' : 'off',
			'value' => $pro
				? ( $supplierOn ? __( 'On', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Off', 'bsd-woo-stripe-connect-split-pay' ) )
				: __( 'Requires Split Pay PRO', 'bsd-woo-stripe-connect-split-pay' ),
			'doc'   => self::DOCS_PAGE . '#supplier-vendor-transfers',
		];

		// Legacy Stripe Connect incompatibility — direct charges leave no platform
		// charge to fund a supplier transfer.
		if ( $this->supplierTransfersBlocked() ) {
			$checks[] = [
				'label' => __( 'Legacy Stripe Connect detected — supplier transfers unavailable', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => 'warn',
				'value' => __( 'The legacy module charges directly on the vendor account (no platform charge). Switch to Dokan Stripe Express to use supplier transfers.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'   => self::DOCS_PAGE . '#compatibility',
			];
		}

		// Products with a Supplier Vendor configured.
		$checks[] = [
			'label' => __( 'Products with a Supplier Vendor', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => 'info',
			'value' => (string) $this->countSupplierProducts(),
			'doc'   => self::DOCS_PAGE . '#supplier-vendor-transfers',
		];

		// Vendors connected to Stripe (Split Pay account_id present) — factual.
		$totalVendors     = $this->countVendors();
		$connectedVendors = $this->countConnectedVendors();
		$checks[]         = [
			'label' => __( 'Vendors connected to Stripe', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => ( $totalVendors > 0 && $connectedVendors < $totalVendors ) ? 'warn' : 'ok',
			'value' => sprintf( '%d / %d', $connectedVendors, $totalVendors ),
			'doc'   => self::DOCS_PAGE . '#vendor-onboarding',
		];

		// Adopt-existing-Dokan-connections toggle.
		$adoptOn  = $pro && $this->settingValue( 'spp_dokan_adopt_connections' ) === '1';
		$checks[] = [
			'label' => __( 'Adopt vendors\' Dokan Stripe Express connections', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => $adoptOn ? 'ok' : 'off',
			'value' => $adoptOn
				? __( 'On — vendors connect once', 'bsd-woo-stripe-connect-split-pay' )
				: __( 'Off — vendors connect via Split Pay', 'bsd-woo-stripe-connect-split-pay' ),
			'doc'   => self::DOCS_PAGE . '#adopting-stripe-connections',
		];

		// Products auto-linked to a vendor account (only meaningful when auto-link on).
		if ( $pro && $this->settingValue( 'spp_dokan_autolink_products' ) === '1' ) {
			$checks[] = [
				'label' => __( 'Products linked to a vendor account', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => 'info',
				'value' => (string) $this->countLinkedProducts(),
				'doc'   => self::DOCS_PAGE . '#auto-linking-products',
			];
		}

		// Dokan payout path — INFO when coexisting (the norm), WARN only if Split Pay
		// also pays the vendor (auto-link on) so both rails would pay the same vendor.
		$payout = ( new DokanPayoutReconciler( $this ) )->payoutPathActive();
		if ( $payout['active'] ) {
			$autolink   = $pro && $this->settingValue( 'spp_dokan_autolink_products' ) === '1';
			$coexisting = $this->settingValue( 'spp_dokan_payout_mode' ) === 'coexist';
			$checks[]   = [
				'label' => ( $autolink && ! $coexisting )
					? __( 'Dokan payout path active — double-pay risk', 'bsd-woo-stripe-connect-split-pay' )
					: __( 'Dokan payout path active — pays primary vendors', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => ( $autolink && ! $coexisting ) ? 'warn' : 'info',
				'value' => implode( '; ', $payout['reasons'] ),
				'doc'   => self::DOCS_PAGE . '#avoiding-double-payouts',
			];
		}

		return $checks;
	}

	/**
	 * Settings schema for the generic card shell. Keys are sub-keys of the shared
	 * SETTINGS_OPTION array. Every control is PRO-gated. Defaults reflect the Dokan
	 * coexistence posture (supplier on, adopt on, auto-link OFF, coexist).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function settingsSchema(): array {
		return [
			// 3.8.0 (audit fix #6, CEO decision 2026-07-01): the DEFINITIVE master
			// switch. Marketplace behavior is fully opt-in — presence of Dokan alone
			// binds nothing, so a site that updates sees zero change until an admin
			// deliberately enables the integration here. Every sub-setting below
			// only takes effect once this is on.
			'spp_dokan_enabled' => [
				'type'    => 'toggle',
				'label'   => __( 'Enable the Dokan integration', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Master switch. While off, Split Pay changes nothing about your Dokan marketplace — no supplier transfers, vendor roles, adopted connections or dashboard buttons. Turn on to activate the settings below.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE,
				'default' => '0',
				'pro'     => true,
			],
			'spp_dokan_enable_supplier' => [
				'type'    => 'toggle',
				'label'   => __( 'Per-product Supplier Vendor transfers', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Adds a “Supplier Vendor” field to each product. On order completion, Split Pay fires an independent Stripe Transfer to that vendor (e.g. a brewery wholesaling through a bottle-shop listing) from the same charge — Dokan still pays the listing vendor as normal.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#supplier-vendor-transfers',
				'default' => '1',
				'pro'     => true,
			],
			'spp_dokan_adopt_connections' => [
				'type'    => 'toggle',
				'label'   => __( 'Adopt vendors\' Dokan Stripe Express connections', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'When a vendor is already connected via Dokan Stripe Express, reuse that Stripe account for Split Pay transfers so they connect once. Turn off to require a separate Split Pay connection.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#adopting-stripe-connections',
				'default' => '1',
				'pro'     => true,
			],
			'spp_dokan_auto_assign_role' => [
				'type'    => 'toggle',
				'label'   => __( 'Auto-assign Split Pay vendor role', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Give every Dokan vendor the Split Pay vendor role so the Stripe Connect onboarding CTA appears in their dashboard.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#vendor-onboarding',
				'default' => '1',
				'pro'     => true,
			],
			'spp_dokan_autolink_products' => [
				'type'    => 'toggle',
				'label'   => __( 'Auto-link vendor products to Stripe', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Only enable if Split Pay (not Dokan Stripe Express) pays your vendors. When a vendor saves a product, link it to that vendor\'s connected account. Leave OFF when Dokan handles vendor payouts, or both rails would pay the same vendor.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#auto-linking-products',
				'default' => '0',
				'pro'     => true,
			],
			'spp_dokan_commission_source' => [
				'type'    => 'select',
				'label'   => __( 'Commission source (auto-link)', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'When auto-link is on, where each vendor\'s transfer % comes from. Dokan = 100 − Dokan\'s commission for the product, resolved at order time.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#commission-source',
				'choices' => [
					'manual' => __( 'Manual per-vendor %', 'bsd-woo-stripe-connect-split-pay' ),
					'dokan'  => __( 'Dokan commission', 'bsd-woo-stripe-connect-split-pay' ),
				],
				'default' => 'manual',
				'pro'     => true,
			],
			'spp_dokan_payout_mode' => [
				'type'    => 'select',
				'label'   => __( 'Dokan payout coexistence', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'How Split Pay treats Dokan\'s own payouts. Coexist leaves Dokan to pay primary vendors (default). Detect & warn reports a second payout path. Reconcile adds an order note only. Guard suppresses Dokan Stripe Express auto-disbursement for guarded orders.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#avoiding-double-payouts',
				'choices' => [
					'coexist'   => __( 'Coexist — Dokan pays primary (default)', 'bsd-woo-stripe-connect-split-pay' ),
					'warn'      => __( 'Detect & warn', 'bsd-woo-stripe-connect-split-pay' ),
					'reconcile' => __( 'Add reconciliation order note', 'bsd-woo-stripe-connect-split-pay' ),
					'guard'     => __( 'Neutralize Dokan payouts', 'bsd-woo-stripe-connect-split-pay' ),
				],
				'default' => 'coexist',
				'pro'     => true,
			],
		];
	}

	/**
	 * Bind behaviour hooks. Called once, only when present() is true. Everything is
	 * PRO-gated and self-gated on its setting so a free site (or a disabled feature)
	 * leaves order processing byte-identical to today.
	 */
	public function registerHooks(): void {
		if ( ! $this->isPremium() ) {
			return;
		}

		// 3.8.0 (audit fix #6): master switch, default OFF. Presence of Dokan no
		// longer binds any behavior — an upgrading marketplace site is byte-
		// identical to 3.7.x until an admin enables the integration on the
		// Integrations tab. (Dokan sub-orders carry no Stripe charge, so with the
		// master off they still naturally no-op in the universal trigger — the
		// explicit skipSubOrders guard below is defense-in-depth for the enabled
		// state.) The card, status checks and coexistence notices render
		// regardless, so it stays discoverable.
		if ( $this->settingValue( 'spp_dokan_enabled' ) !== '1' ) {
			return;
		}

		$autoAdopt = $this->settingValue( 'spp_dokan_adopt_connections' ) === '1';
		$resolver  = new VendorAccountResolver( null, $autoAdopt );

		// Skip Dokan SUB-ORDERS in the money path — the Stripe charge lives on the
		// parent, so the parent is processed once and sub-orders are skipped. Bound
		// whenever Dokan is active, independent of the supplier feature.
		add_filter( 'spp_should_process_order_transfers', [ $this, 'skipSubOrders' ], 10, 2 );

		// Store-wide GLOBAL transfers make no sense on a marketplace order: Dokan already splits
		// the charge to pay the listing vendor, so a flat store-wide % would draw from the same
		// charge and fail ("must not exceed the source amount"). Suppress the global pass on Dokan
		// orders — per-product and Supplier Vendor transfers are unaffected. Bound at the master-
		// switch tier so it applies whenever the integration is on, regardless of the supplier feature.
		add_filter( 'spp_process_global_transfers', [ $this, 'suppressGlobalOnDokanOrders' ], 10, 3 );

		// A vendor's explicit "Disconnect Stripe account" must stick — opt them out of
		// auto-adoption so the next sale doesn't silently re-link their Dokan account.
		add_action( 'spp_vendor_disconnected', [ VendorAccountResolver::class, 'onVendorDisconnected' ] );

		// Vendor role auto-assign + hook-independent reconciler.
		if ( $this->settingValue( 'spp_dokan_auto_assign_role' ) === '1' ) {
			( new DokanRoleSync() )->registerHooks();
		}

		// In-dashboard "Connect with Stripe" / "Disconnect" CTA.
		( new DokanDashboard( $resolver ) )->registerHooks();

		// Supplier Vendor per-product field + the runtime resolver that fires the
		// independent transfer. The headline Dokan feature. Suppressed under a
		// legacy-Stripe-Connect-only store (direct charges → no platform charge to
		// transfer from); statusChecks() surfaces why.
		if ( $this->settingValue( 'spp_dokan_enable_supplier' ) === '1' && ! $this->supplierTransfersBlocked() ) {
			( new DokanSupplierField( $resolver, $this ) )->registerHooks();
			( new DokanSupplierResolver( $resolver ) )->registerHooks();
		}

		// Product auto-link + back-fill — OFF by default (would double-pay a Dokan
		// vendor). Self-gated on its setting. Disconnect cleanup is registered even
		// after the setting is turned off so an older auto-link cannot keep routing.
		$productLinker = new DokanProductLinker( $resolver, $this );
		$productLinker->registerHooks();
		add_action( 'spp_vendor_disconnected', [ $productLinker, 'onVendorDisconnected' ], 10, 3 );

		// Coexistence with Dokan's own payouts (coexist / warn / reconcile / guard).
		( new DokanPayoutReconciler( $this ) )->registerHooks();

		// Dokan-commission → transfer % for the auto-link path, bound only in
		// commission_source = dokan so manual-mode orders are unchanged.
		if ( $this->settingValue( 'spp_dokan_commission_source' ) === 'dokan' ) {
			$commission = new DokanCommissionHandler( $resolver );
			add_filter( 'spp_product_recipient_transfer', [ $commission, 'applyToRecipientRow' ], 12, 4 );
		}
	}

	/**
	 * Skip transfer processing for Dokan SUB-ORDERS (spp_should_process_order_transfers).
	 * Dokan splits a checkout into per-vendor sub-orders, but the Stripe charge stays
	 * on the PARENT — so the parent processes every line item once and each sub-order
	 * (which carries no charge) is skipped, closing any double-fire window.
	 *
	 * @param bool  $process
	 * @param mixed $order WC_Order
	 * @return bool
	 */
	public function skipSubOrders( $process, $order = null ): bool {
		if ( $process && function_exists( 'dokan_is_sub_order' ) && is_object( $order ) && dokan_is_sub_order( $order ) ) {
			// dokan_is_sub_order() is a bare get_parent_id() !== 0 check (Dokan Lite
			// 5.0.4, Order/functions.php) — it matches ANY WooCommerce child order,
			// including charged balance/deposit orders created by unrelated plugins.
			// Skipping those silently un-splits real money (the gate fires before
			// any note or marker, and every retry path funnels back through it).
			// Only honor the parent-id heuristic when the child order carries a
			// positive Dokan fingerprint: a resolvable Dokan seller (canonical) or
			// Dokan's own vendor meta.
			$is_dokan_child = false;
			if ( function_exists( 'dokan_get_seller_id_by_order' ) ) {
				$is_dokan_child = ( (int) dokan_get_seller_id_by_order( $order ) > 0 );
			}
			if ( ! $is_dokan_child && method_exists( $order, 'get_meta' ) ) {
				$is_dokan_child = ( '' !== (string) $order->get_meta( '_dokan_vendor_id', true ) );
			}
			if ( $is_dokan_child ) {
				return false;
			}
		}
		return (bool) $process;
	}

	/**
	 * spp_process_global_transfers gate: veto the store-wide GLOBAL transfer for Dokan orders.
	 * Dokan's own gateway (Stripe Express) already splits the charge to pay the listing vendor,
	 * so a flat store-wide % drawn from the same charge would double-pay or exceed the source
	 * amount and fail. Only the global pass is vetoed — per-product and Supplier Vendor transfers
	 * (the intended marketplace mechanism) still run. A non-Dokan order returns the engine default.
	 *
	 * @param mixed $process           bool — engine default (true).
	 * @param mixed $orderId           int  — the order being processed (the parent for a split).
	 * @param mixed $integrationSource string (unused; Dokan orders are detected by order meta).
	 * @return bool
	 */
	public function suppressGlobalOnDokanOrders( $process, $orderId = 0, $integrationSource = '' ): bool {
		return ( $process && $this->isDokanOrder( (int) $orderId ) ) ? false : (bool) $process;
	}

	/**
	 * Whether an order is a Dokan order. The engine processes the PARENT order (sub-orders are
	 * skipped by skipSubOrders), so cover both a single-vendor order (carries `_dokan_vendor_id`)
	 * and a multi-vendor parent (carries Dokan's `has_sub_order` marker), with a seller-resolve
	 * fallback. Conservative: only a positive fingerprint returns true, so non-Dokan orders on a
	 * Dokan store are never mistaken for marketplace orders.
	 */
	private function isDokanOrder( int $orderId ): bool {
		if ( $orderId <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}
		if ( '' !== (string) $order->get_meta( '_dokan_vendor_id', true ) ) {
			return true;
		}
		if ( '' !== (string) $order->get_meta( 'has_sub_order', true ) ) {
			return true;
		}
		if ( function_exists( 'dokan_get_seller_id_by_order' ) && (int) dokan_get_seller_id_by_order( $order ) > 0 ) {
			return true;
		}
		return false;
	}

	/**
	 * Adapter-owned subsection: the Dokan money-flow rule that keeps a 3-way split
	 * balanced (Dokan commission must cover the supplier cut + the platform fee).
	 */
	public function renderSubsection(): void {
		if ( $this->settingValue( 'spp_dokan_enable_supplier' ) !== '1' ) {
			return;
		}
		?>
		<button type="button" class="spp-linkbtn spp-mp-plans-toggle" data-target="spp-dokan-help" style="margin-top:10px"><?php esc_html_e( 'How the 3-way split works ▾', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
		<div id="spp-dokan-help" class="spp-adv">
			<p class="spp-help" style="margin-bottom:8px">
				<?php esc_html_e( 'Dokan Stripe Express uses separate charges & transfers: the platform holds the charge, Dokan pays the listing vendor their share and retains its commission on the platform balance. Split Pay fires the Supplier Vendor\'s wholesale transfer from that same charge.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</p>
			<p class="spp-help">
				<strong><?php esc_html_e( 'Money-flow rule:', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
				<?php esc_html_e( 'set each product\'s Dokan commission ≥ (Supplier Payment + your platform fee). Dokan pays the listing vendor the rest; Split Pay transfers the supplier; whatever remains is your platform fee. We never write to Dokan\'s commission, sub-order, or withdrawal tables.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</p>
		</div>
		<?php
	}

	// --- counts ---------------------------------------------------------------

	/** Dokan "Vendor" (role seller) count (no user rows fetched). */
	private function countVendors(): int {
		if ( ! class_exists( 'WP_User_Query' ) ) {
			return 0;
		}
		$q = new \WP_User_Query( [ 'role' => 'seller', 'number' => 1, 'fields' => 'ID', 'count_total' => true ] );
		return (int) $q->get_total();
	}

	/** Dokan vendors that have an account_id (connected to Stripe via Split Pay). */
	private function countConnectedVendors(): int {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$count = 0;
			foreach ( \SplitPay\Frontend\VendorConnectShortcode::siteScopedConnectedUserIds() as $userId ) {
				$user = get_userdata( $userId );
				if ( $user instanceof \WP_User && in_array( 'seller', (array) $user->roles, true ) ) {
					++$count;
				}
			}
			return $count;
		}
		if ( ! class_exists( 'WP_User_Query' ) ) {
			return 0;
		}
		$q = new \WP_User_Query( [
			'role'        => 'seller',
			'number'      => 1,
			'fields'      => 'ID',
			'count_total' => true,
			'meta_query'  => [ [ 'key' => 'account_id', 'value' => '', 'compare' => '!=' ] ],
		] );
		return (int) $q->get_total();
	}

	/** Products carrying any connected-account split. */
	private function countLinkedProducts(): int {
		if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
			return ( new \SplitPay\Core\ConnectedAccounts() )->getProductCountByIntegration( 'product' );
		}
		return 0;
	}

	/** Products that have a Supplier Vendor configured. */
	private function countSupplierProducts(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			"SELECT COUNT( DISTINCT post_id ) FROM {$wpdb->postmeta} WHERE meta_key = '_bsd_spp_dokan_supplier_vendor_id' AND meta_value != '' AND meta_value != '0'"
		);
	}

	// --- settings + detection helpers (mirror WCFMIntegration) ----------------

	/**
	 * Read a setting from the shared option, falling back to the schema default
	 * when the key was never saved. A saved '0' (toggle off) is preserved.
	 */
	public function settingValue( string $key ): string {
		$default = array_key_exists( $key, self::SETTING_DEFAULTS ) ? (string) self::SETTING_DEFAULTS[ $key ] : '';
		$opts    = get_option( self::SETTINGS_OPTION, [] );
		if ( ! is_array( $opts ) || ! array_key_exists( $key, $opts ) ) {
			return $default;
		}
		return (string) $opts[ $key ];
	}

	/** Premium-licence gate used by every behaviour binding. */
	private function isPremium(): bool {
		if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
			return false;
		}
		$fs = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs();
		return $fs->is__premium_only() && $fs->can_use_premium_code();
	}

	/** Whether the modern Dokan Stripe EXPRESS module is present (Pro). It charges
	 *  on the PLATFORM account (separate charges & transfers) — the model our
	 *  supplier transfer needs. Class + constant confirmed against Dokan Pro 5.0.6
	 *  (Stripe Express module 3.11.2); the module defines DOKAN_STRIPE_EXPRESS_FILE
	 *  (there is no *_VERSION constant). */
	public function stripeExpressPresent(): bool {
		return $this->anyClass( [
			'\\WeDevs\\DokanPro\\Modules\\StripeExpress\\Module',
			'WeDevs\\DokanPro\\Modules\\StripeExpress\\Module',
		] ) || $this->constDefined( [ 'DOKAN_STRIPE_EXPRESS_FILE' ] );
	}

	/** Whether the LEGACY Dokan "Stripe Connect" module is present. It makes DIRECT
	 *  charges on the vendor account (credential `_stripe_connect_access_key`), so
	 *  there is NO platform charge to source a supplier transfer from. */
	public function legacyStripeConnectPresent(): bool {
		return $this->anyClass( [
			'Dokan_Stripe_Connect',
			'\\WeDevs\\DokanPro\\Modules\\Stripe\\Module',
			'WeDevs\\DokanPro\\Modules\\Stripe\\Module',
		] );
	}

	/**
	 * Supplier transfers are BLOCKED when only the legacy Stripe Connect module is
	 * active (direct charges → no platform charge to `source_transaction` from).
	 * Conservative: blocks only when legacy is present AND Express is NOT — an
	 * uncertain/unknown setup is left to run (the engine + Stripe reject a genuine
	 * cross-account charge anyway).
	 */
	public function supplierTransfersBlocked(): bool {
		return $this->legacyStripeConnectPresent() && ! $this->stripeExpressPresent();
	}

	/** First defined constant in $names cast to string, else $fallback. */
	private function constOr( array $names, string $fallback = '' ): string {
		foreach ( $names as $n ) {
			if ( defined( $n ) ) {
				return (string) constant( $n );
			}
		}
		return $fallback;
	}

	/** Whether any constant in $names is defined. */
	private function constDefined( array $names ): bool {
		foreach ( $names as $n ) {
			if ( defined( $n ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether any class in $names exists (no autoload — detection only). */
	private function anyClass( array $names ): bool {
		foreach ( $names as $n ) {
			if ( class_exists( $n, false ) ) {
				return true;
			}
		}
		return false;
	}
}
