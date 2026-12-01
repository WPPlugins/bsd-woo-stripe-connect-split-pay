<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

use SplitPay\Contracts\MarketplaceAdapterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WCFM (WC Lovers) marketplace adapter.
 *
 * Augmentation layer over the existing WooCommerce integration: Split Pay keeps
 * owning the Stripe Connect money rail while WCFM stays the system of record for
 * vendor identity, dashboards, registration and commission display. This class
 * is the WCFM-specific implementation of MarketplaceAdapterInterface — detection
 * + status + settings schema + the (PRO-gated) behaviour bindings.
 *
 * Detection deliberately agrees with WooCommerce\WCFMCompat::interceptingMarketplaceActive()
 * for the WCFM family and is keyed on the plugins' version constants, which are
 * defined at file-load time (before any plugins_loaded callback), so present()
 * is reliable at the early priority the registry binds on.
 *
 * Component detection is split THREE ways because a store may run any subset:
 *   - WCFM core (Frontend Manager)      — WCFM_VERSION / class WCFM
 *   - WCFM Marketplace (multivendor)    — WCFMmp_VERSION / class WCFMmp
 *   - WCFM Memberships (paid plans)     — class WCFM_Memberships (+ kin)
 *
 * @since 3.8.0
 */
class WCFMIntegration implements MarketplaceAdapterInterface {

	/** Single shared option holding every marketplace adapter's settings. */
	public const SETTINGS_OPTION = 'spp_marketplace_settings';

	/**
	 * Default of every settingsSchema() key, without the translated labels.
	 * settingValue() runs from registerHooks() on plugins_loaded:6, before
	 * WordPress 6.7 allows translations to load, so it must not build the schema.
	 * Keep in step with settingsSchema(); a regression test compares the two.
	 */
	public const SETTING_DEFAULTS = [
		'spp_wcfm_enabled'           => '0',
		'spp_wcfm_auto_assign_role'  => '1',
		'spp_wcfm_autolink_products' => '1',
		'spp_wcfm_autolink_percent'  => '',
		'spp_commission_source'      => 'manual',
		'spp_wcfm_native_plan_rules' => '0',
		'spp_wcfm_payout_mode'       => 'warn',
		'spp_wcfm_mark_lines_paid'   => '0',
	];

	/** In-depth WCFM integration docs. Per-feature anchors deep-link from the card. */
	public const DOCS_PAGE = 'https://docs.splitpayplugin.com/features/integrations-and-compatibility/wcfm-marketplace/';

	/** WCFM checkout gateways that pay vendors directly from the Woo charge. */
	private const PAYOUT_CHECKOUT_GATEWAYS = [ 'stripe_split', 'wirecard' ];

	public function id(): string {
		return 'wcfm';
	}

	public function label(): string {
		return 'WCFM';
	}

	public function docsUrl(): string {
		return self::DOCS_PAGE;
	}

	/**
	 * WCFM family present? Mirrors the WCFM portion of
	 * WCFMCompat::interceptingMarketplaceActive(). Version constants resolve at
	 * file-load time so this is correct at every hook priority.
	 */
	public function present(): bool {
		return defined( 'WCFM_VERSION' )
			|| defined( 'WCFMmp_VERSION' )
			|| class_exists( 'WCFM', false )
			|| class_exists( 'WCFMmp', false )
			|| class_exists( 'WCFMu', false );
	}

	/**
	 * Each WCFM module detected separately so the card shows one chip per module.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function detectComponents(): array {
		$core_present = defined( 'WCFM_VERSION' ) || class_exists( 'WCFM', false );
		$mp_present   = defined( 'WCFMmp_VERSION' ) || class_exists( 'WCFMmp', false );
		$mem_present  = $this->membershipsPresent();

		return [
			[
				'key'     => 'wcfm_core',
				'label'   => __( 'Frontend Manager', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $core_present,
				'version' => $this->constOr( [ 'WCFM_VERSION' ] ),
			],
			[
				'key'     => 'wcfm_marketplace',
				'label'   => __( 'Marketplace', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $mp_present,
				'version' => $this->constOr( [ 'WCFMmp_VERSION' ] ),
			],
			[
				'key'     => 'wcfm_memberships',
				'label'   => __( 'Memberships', 'bsd-woo-stripe-connect-split-pay' ),
				'present' => $mem_present,
				'version' => $this->constOr( [ 'WCFMvm_VERSION', 'WCFM_membership_VERSION', 'WCFMMS_VERSION' ] ),
			],
		];
	}

	/**
	 * Status rows for the card's `.spp-checks` list. Behaviour-derived rows
	 * (vendors connected X/Y, products auto-linked N, double-pay warnings) are
	 * layered in as the sc-7133 / sc-7214 / coexistence work lands; the
	 * foundation surfaces only what it can report truthfully without behaviour.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function statusChecks(): array {
		$checks = [];
		$pro    = $this->isPremium();

		// Master-switch-off UX guard: the card and every sub-setting below render and
		// stay editable even while the integration is disabled (spp_wcfm_enabled
		// defaults OFF and gates registerHooks()), so a configured sub-setting binds
		// nothing at runtime. Surface that unmistakably rather than let the admin think
		// their changes took effect.
		if ( $this->settingValue( 'spp_wcfm_enabled' ) !== '1' && $this->hasConfiguredSubSettings() ) {
			$checks[] = [
				'label' => __( 'WCFM integration is OFF — these settings have no effect until you enable it.', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => 'warn',
				'value' => __( 'Disabled', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'   => self::DOCS_PAGE,
			];
		}

		// Role auto-assign (behaviour only runs under PRO).
		$roleOn = $pro && $this->settingValue( 'spp_wcfm_auto_assign_role' ) === '1';
		$checks[] = [
			'label' => __( 'Auto-assign Split Pay vendor role', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => $roleOn ? 'ok' : 'off',
			'value' => $pro
				? ( $roleOn ? __( 'On', 'bsd-woo-stripe-connect-split-pay' ) : __( 'Off', 'bsd-woo-stripe-connect-split-pay' ) )
				: __( 'Requires Split Pay PRO', 'bsd-woo-stripe-connect-split-pay' ),
		];

		// Vendors connected to Stripe — factual counts regardless of licence.
		$totalVendors     = $this->countVendors();
		$connectedVendors = $this->countConnectedVendors();
		$checks[] = [
			'label' => __( 'Vendors connected to Stripe', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => ( $totalVendors > 0 && $connectedVendors < $totalVendors ) ? 'warn' : 'ok',
			'value' => sprintf( '%d / %d', $connectedVendors, $totalVendors ),
			'doc'   => self::DOCS_PAGE . '#vendor-onboarding',
		];

		// Products linked to a vendor account.
		$checks[] = [
			'label' => __( 'Products linked to a vendor account', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => 'info',
			'value' => (string) $this->countLinkedProducts(),
		];

		// Unconnected-vendor products (auto-link flagged them).
		$unlinked = $this->countUnlinkedProducts();
		if ( $unlinked > 0 ) {
			$checks[] = [
				'label' => __( 'Products with an unconnected vendor', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => 'warn',
				/* translators: %d: number of products. */
				'value' => sprintf( _n( '%d product — vendor has no Stripe account', '%d products — vendors have no Stripe account', $unlinked, 'bsd-woo-stripe-connect-split-pay' ), $unlinked ),
				'doc'   => self::DOCS_PAGE . '#vendor-onboarding',
			];
		}

			// Connected-but-not-payout-ready surfacing from the last explicit account
			// check. Rendering is provider-free; unknown capability remains neutral.
		$notReady = $this->countAccountsNotPayoutReady();
		if ( $notReady > 0 ) {
			$checks[] = [
				'label' => __( 'Connected vendor accounts not payout-ready', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => 'warn',
				/* translators: %d: number of connected accounts. */
				'value' => sprintf( _n( '%d account has not finished Stripe onboarding (transfers disabled) — payouts to it are skipped until the vendor completes setup', '%d accounts have not finished Stripe onboarding (transfers disabled) — payouts to them are skipped until the vendors complete setup', $notReady, 'bsd-woo-stripe-connect-split-pay' ), $notReady ),
				'doc'   => 'https://dashboard.stripe.com/connect/accounts/overview',
			];
		}

		// Commission source.
		$source = $this->settingValue( 'spp_commission_source' );
		$checks[] = [
			'label' => __( 'Commission source', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => 'info',
			'value' => ( $source === 'wcfm_membership' )
				? __( 'WCFM membership tier', 'bsd-woo-stripe-connect-split-pay' )
				: __( 'Manual per-vendor %', 'bsd-woo-stripe-connect-split-pay' ),
			'doc'   => self::DOCS_PAGE . '#commission-source',
		];

		// 3.8.4 — auto-link default share. In manual mode with auto-link on, a blank
		// default (and no legacy scalar global %) links every new vendor product at
		// 100%, so the platform keeps nothing on those items. Say so plainly.
		if ( $pro
			&& $source !== 'wcfm_membership'
			&& $this->settingValue( 'spp_wcfm_enabled' ) === '1'
			&& $this->settingValue( 'spp_wcfm_autolink_products' ) === '1'
		) {
			$configured = trim( $this->settingValue( 'spp_wcfm_autolink_percent' ) );
			$legacy     = (string) get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage', '' );
			$effective  = ( $configured !== '' && is_numeric( $configured ) && (float) $configured > 0 && (float) $configured <= 100 )
				? (float) $configured
				: ( ( $legacy !== '' && (float) $legacy > 0 ) ? (float) $legacy : 100.0 );
			$checks[] = [
				'label' => __( 'Default vendor share for auto-linked products', 'bsd-woo-stripe-connect-split-pay' ),
				'state' => $effective >= 100.0 ? 'warn' : 'ok',
				'value' => $effective >= 100.0
					? __( '100% — new vendor products are linked so the vendor receives everything. Set a default vendor share if your platform keeps a commission.', 'bsd-woo-stripe-connect-split-pay' )
					/* translators: %s: vendor share percentage. */
					: sprintf( __( '%s%% to the vendor on each newly linked product', 'bsd-woo-stripe-connect-split-pay' ), rtrim( rtrim( number_format( $effective, 2, '.', '' ), '0' ), '.' ) ),
				'doc'   => self::DOCS_PAGE . '#setup',
			];
		}

		// sc-7214 #7 — fallback + warn: in membership mode, connected vendors that
		// have products but no resolvable membership % (no active plan / fixed-amount
		// commission) silently fall back to the manual/global %. Surface that.
		if ( $source === 'wcfm_membership' ) {
			$missing = $this->countVendorsMissingMembershipPercent();
			if ( $missing > 0 ) {
				$checks[] = [
					'label' => __( 'Vendors with products but no resolvable membership %', 'bsd-woo-stripe-connect-split-pay' ),
					'state' => 'warn',
					/* translators: %d: number of vendors. */
					'value' => sprintf( _n( '%d vendor — falling back to the manual/global %% (no active plan or fixed-amount commission)', '%d vendors — falling back to the manual/global %% (no active plan or fixed-amount commission)', $missing, 'bsd-woo-stripe-connect-split-pay' ), $missing ),
					'doc'   => self::DOCS_PAGE . '#commission-source',
				];
			}
		}

		// WCFM Memberships availability.
		$mem_present = $this->membershipsPresent();
		$checks[] = [
			'label' => __( 'WCFM Memberships module', 'bsd-woo-stripe-connect-split-pay' ),
			'state' => $mem_present ? 'ok' : 'off',
			'value' => $mem_present
				? __( 'Available', 'bsd-woo-stripe-connect-split-pay' )
				: __( 'Not installed — membership-based commission unavailable', 'bsd-woo-stripe-connect-split-pay' ),
			'doc'   => self::DOCS_PAGE . '#commission-source',
		];

		// Double-pay detection — always on and HONEST: payoutPathActive() reports
		// WCFM's true stored config rather than a third-party-filtered view. The row's
		// state/label are MODE-AWARE so it conveys whether the coexistence mode is
		// handling the risk rather than only ever alarming:
		//   guard     → warn — scheduled/by-order automatic withdrawals are blocked;
		//                      manual withdrawals remain available.
		//   reconcile → warn — scheduled/by-order automatic withdrawals are blocked;
		//                      manual withdrawals remain available.
		//   warn/off  → warn — the double-pay risk stands.
		$reconciler = new WCFMPayoutReconciler( $this );
		$payout     = $reconciler->payoutPathActive();
		if ( $payout['active'] ) {
			$mode = $reconciler->mode();
			if ( 'reconcile' === $mode ) {
				$row = [
					'label' => __( 'WCFM scheduled/by-order automatic withdrawals blocked (Reconcile active)', 'bsd-woo-stripe-connect-split-pay' ),
					'state' => 'warn',
				];
			} elseif ( 'guard' === $mode ) {
				$row = [
					'label' => __( 'WCFM scheduled/by-order automatic withdrawals blocked (Guard active)', 'bsd-woo-stripe-connect-split-pay' ),
					'state' => 'warn',
				];
			} else {
				$row = [
					'label' => __( 'WCFM payout path active — double-pay risk', 'bsd-woo-stripe-connect-split-pay' ),
					'state' => 'warn',
				];
			}
			$row['value'] = implode( '; ', $payout['reasons'] );
			if ( in_array( $mode, [ 'reconcile', 'guard' ], true ) ) {
				$row['value'] .= '; ' . __( 'Manual withdrawals and WCFM checkout-gateway behavior remain available.', 'bsd-woo-stripe-connect-split-pay' );
			}
			$row['doc']   = self::DOCS_PAGE . '#coexistence';
			$checks[]     = $row;
		}

		return $checks;
	}

	/** WCFM "Store Vendor" count (no user rows fetched). */
	private function countVendors(): int {
		if ( ! class_exists( 'WP_User_Query' ) ) {
			return 0;
		}
		$q = new \WP_User_Query( [ 'role' => 'wcfm_vendor', 'number' => 1, 'fields' => 'ID', 'count_total' => true ] );
		return (int) $q->get_total();
	}

	/** WCFM vendors that have an account_id (connected to Stripe). */
	private function countConnectedVendors(): int {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return count( $this->siteConnectedVendorIds() );
		}
		if ( ! class_exists( 'WP_User_Query' ) ) {
			return 0;
		}
		$q = new \WP_User_Query( [
			'role'        => 'wcfm_vendor',
			'number'      => 1,
			'fields'      => 'ID',
			'count_total' => true,
			'meta_query'  => [ [ 'key' => 'account_id', 'value' => '', 'compare' => '!=' ] ],
		] );
		return (int) $q->get_total();
	}

	/** Products carrying a connected-account split. */
	private function countLinkedProducts(): int {
		if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
			return ( new \SplitPay\Core\ConnectedAccounts() )->getProductCountByIntegration( 'product' );
		}
		return 0;
	}

	/** Products the linker flagged because their vendor isn't connected. */
	private function countUnlinkedProducts(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_bsd_spp_wcfm_unlinked'" );
	}

	/**
	 * Connected WCFM vendors that have products but whose membership % can't be
	 * resolved (no active plan / fixed-amount commission) — i.e. those silently
	 * falling back to the manual/global % in wcfm_membership mode. Bounded scan
	 * (status-card display only): looks at up to 200 connected vendors.
	 */
	private function countVendorsMissingMembershipPercent(): int {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$ids = array_slice( $this->siteConnectedVendorIds(), 0, 200 );
		} else {
			if ( ! class_exists( 'WP_User_Query' ) ) {
				return 0;
			}
			$q = new \WP_User_Query( [
				'role'       => 'wcfm_vendor',
				'number'     => 200,
				'fields'     => 'ID',
				'meta_query' => [ [ 'key' => 'account_id', 'value' => '', 'compare' => '!=' ] ],
			] );
			$ids = $q->get_results();
		}
		if ( empty( $ids ) ) {
			return 0;
		}
		global $wpdb;
		$commission = new WCFMMembershipCommission();
		$missing    = 0;
		foreach ( $ids as $uid ) {
			$uid         = (int) $uid;
			$hasProducts = (bool) $wpdb->get_var( $wpdb->prepare(
				"SELECT 1 FROM {$wpdb->posts} WHERE post_author = %d AND post_type = 'product' AND post_status IN ('publish','pending','draft','private') LIMIT 1",
				$uid
			) );
			if ( $hasProducts && $commission->transferPercentForVendor( $uid ) === null ) {
				$missing++;
			}
		}
		return $missing;
	}

	/** Exact current-subsite WCFM vendors; never network-global account usermeta. */
	private function siteConnectedVendorIds(): array {
		$ids = array();
		foreach ( \SplitPay\Frontend\VendorConnectShortcode::siteScopedConnectedUserIds() as $userId ) {
			$user = get_userdata( $userId );
			if ( $user instanceof \WP_User && in_array( 'wcfm_vendor', (array) $user->roles, true ) ) {
				$ids[] = (int) $userId;
			}
		}
		return $ids;
	}

	/**
	 * Count cataloged accounts (current charge mode) whose last stored `transfers`
	 * capability is definitively inactive. Unknown and absent observations stay
	 * neutral, and rendering never calls Stripe.
	 */
	private function countAccountsNotPayoutReady(): int {
		if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_universal_display_mode' ) ) {
			$mode = \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_universal_display_mode();
		} else {
			$mode = (string) get_option( 'spp_platform_confirmed_mode', '' );
			if ( ! in_array( $mode, array( 'test', 'live' ), true ) ) {
				$wcs  = get_option( 'woocommerce_stripe_settings' );
				$mode = ( is_array( $wcs ) && ( $wcs['testmode'] ?? 'yes' ) === 'no' ) ? 'live' : 'test';
			}
		}
		$caps     = get_option( 'spp_account_caps', array() );
		$caps     = is_array( $caps ) ? $caps : array();
		$accounts = ( new \SplitPay\Core\ConnectedAccounts() )->getStoredAccounts( $mode );
		$notReady = 0;
		foreach ( $accounts as $row ) {
			$acct = (string) ( $row['bsd_account_id'] ?? '' );
			$state = $acct !== '' && isset( $caps[ $acct ] ) && is_array( $caps[ $acct ] )
				? (string) ( $caps[ $acct ][ $mode ] ?? '' )
				: '';
			if ( in_array( $state, array( 'present-inactive', 'inactive' ), true ) ) {
				$notReady++;
			}
		}
		return $notReady;
	}

	/**
	 * Settings schema for the generic card shell. Keys are sub-keys of the shared
	 * SETTINGS_OPTION array. Every control is PRO-gated.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function settingsSchema(): array {
		return [
			// 3.8.0 (audit fix #6, CEO decision 2026-07-01): the DEFINITIVE master
			// switch. Marketplace behavior is fully opt-in — presence of WCFM alone
			// binds nothing, so a site that updates sees zero change until an admin
			// deliberately enables the integration here. Every sub-setting below
			// only takes effect once this is on.
			'spp_wcfm_enabled' => [
				'type'    => 'toggle',
				'label'   => __( 'Enable the WCFM integration', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Master switch. While off, Split Pay changes nothing about your WCFM marketplace — no vendor roles, product links, dashboard buttons or commission sync. Turn on to activate the settings below.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE,
				'default' => '0',
				'pro'     => true,
			],
			'spp_wcfm_auto_assign_role' => [
				'type'    => 'toggle',
				'label'   => __( 'Auto-assign Split Pay vendor role', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Give every new WCFM vendor the Split Pay vendor role so Stripe Connect onboarding triggers automatically.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#vendor-onboarding',
				'default' => '1',
				'pro'     => true,
			],
			'spp_wcfm_autolink_products' => [
				'type'    => 'toggle',
				'label'   => __( 'Auto-link new vendor products to Stripe', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'When a vendor saves a product, link it to that vendor\'s connected Stripe account automatically.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#setup',
				'default' => '1',
				'pro'     => true,
			],
			// 3.8.4 — explicit default share for auto-linked products. Before this
			// setting existed the linker fell through to the legacy scalar global
			// percentage option, which modern global routes never populate, and
			// therefore seeded every auto-linked product at 100% (vendor keeps all).
			// Blank preserves that legacy default byte-for-byte; existing product
			// links are never rewritten by this setting.
			'spp_wcfm_autolink_percent' => [
				'type'        => 'number',
				'label'       => __( 'Default vendor share for auto-linked products (%)', 'bsd-woo-stripe-connect-split-pay' ),
				'help'        => __( 'Percentage of each product price transferred to the vendor when Split Pay auto-links a new vendor product under "Manual per-vendor %". Leave blank to keep the previous default of 100% (the vendor receives everything). Existing product links are not changed. Developers can adjust the resolved value with the spp_wcfm_autolink_default_percent filter.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'         => self::DOCS_PAGE . '#setup',
				'default'     => '',
				'placeholder' => '100',
				'min'         => 0.01,
				'max'         => 100,
				'step'        => 0.01,
				'pro'         => true,
			],
			'spp_commission_source' => [
				'type'    => 'select',
				'label'   => __( 'Commission source', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Where each vendor\'s transfer % comes from. WCFM membership = 100 − the vendor\'s current plan commission %, resolved at order time. In membership mode the per-product, global and bulk transfer fields are locked.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#commission-source',
				'choices' => [
					'manual'         => __( 'Manual per-vendor %', 'bsd-woo-stripe-connect-split-pay' ),
					'wcfm_membership' => __( 'WCFM membership tier', 'bsd-woo-stripe-connect-split-pay' ),
				],
				'default' => 'manual',
				'pro'     => true,
			],
			// 3.8.5 — opt-in native rule reader. Off keeps every upgraded site's
			// membership math byte-identical to 3.8.4 (see WCFMMembershipCommission).
			'spp_wcfm_native_plan_rules' => [
				'type'    => 'toggle',
				'label'   => __( 'Read WCFM Marketplace commission rules', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Resolve the vendor\'s merchandise share from WCFM Marketplace percentage rules, including "Commission For" and commission tax. A Split Pay plan override takes priority, then the vendor profile rule, then the membership plan. Unsupported fixed or tiered rules keep the product\'s configured split. Tax and shipping still follow Split Pay settings. Only used with "WCFM membership tier". Off keeps the previous reader.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#commission-source',
				'default' => '0',
				'pro'     => true,
			],
			'spp_wcfm_payout_mode' => [
				'type'    => 'select',
				'label'   => __( 'WCFM payout coexistence', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'How Split Pay handles WCFM\'s own payout paths. Warn = detect only. Reconcile and Guard = block WCFM\'s scheduled and order-status automatic withdrawals without changing its stored settings; manual withdrawals and WCFM checkout-gateway behavior remain available.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#coexistence',
				'choices' => [
					'warn'      => __( 'Detect & warn (default)', 'bsd-woo-stripe-connect-split-pay' ),
					'reconcile' => __( 'Reconcile (block scheduled/by-order automatic withdrawals)', 'bsd-woo-stripe-connect-split-pay' ),
					'guard'     => __( 'Guard (block scheduled/by-order automatic withdrawals)', 'bsd-woo-stripe-connect-split-pay' ),
				],
				'default' => 'warn',
				'pro'     => true,
			],
			// 3.8.5 — opt-in. Off keeps every upgraded site's WCFM paid state
			// untouched, exactly as in 3.8.4 (see WCFMPayoutReconciler).
			'spp_wcfm_mark_lines_paid' => [
				'type'    => 'toggle',
				'label'   => __( 'Mark WCFM order lines paid', 'bsd-woo-stripe-connect-split-pay' ),
				'help'    => __( 'Reconcile and Guard only. When Split Pay\'s transfer for a vendor\'s order line succeeds, mark that line paid in WCFM. Skipped for vendors who get shipping or tax through WCFM, because Split Pay does not pay those parts. WCFM does not recalculate a paid line after a refund or item edit, and hides the vendor\'s Refund Request button for it. Off leaves WCFM\'s paid status untouched.', 'bsd-woo-stripe-connect-split-pay' ),
				'doc'     => self::DOCS_PAGE . '#coexistence',
				'default' => '0',
				'pro'     => true,
			],
		];
	}

	/**
	 * Bind behaviour hooks. Called once, only when present() is true.
	 *
	 * Foundation: no behaviour is bound yet — the card ships visible and
	 * status-only. The sc-7133 (role sync / product linker / dashboard CTA),
	 * sc-7214 (membership commission) and coexistence (payout reconciler)
	 * bindings slot in here behind the same PRO gate.
	 */
	public function registerHooks(): void {
		if ( ! $this->isPremium() ) {
			return;
		}

		// 3.8.0 (audit fix #6): master switch, default OFF. Presence of WCFM no
		// longer binds any behavior — an upgrading marketplace site is byte-
		// identical to 3.7.x until an admin enables the integration on the
		// Integrations tab. The card, status checks and coexistence notices render
		// regardless (they live outside this method), so it stays discoverable.
		if ( $this->settingValue( 'spp_wcfm_enabled' ) !== '1' ) {
			return;
		}

		// WCFM's Stripe Split Pay and Wirecard checkout gateways disburse vendor
		// money inside process_payment(). Stop Split Pay before gateway/charge lookup
		// and retain the item/global gates as defense in depth for direct engine calls.
		add_filter( 'spp_should_process_order_transfers', [ $this, 'skipSplitPayForWcfmGateway' ], PHP_INT_MAX, 2 );
		add_filter( 'spp_order_items', [ $this, 'skipItemsForWcfmGateway' ], PHP_INT_MAX, 2 );
		add_filter( 'spp_process_global_transfers', [ $this, 'skipGlobalsForWcfmGateway' ], PHP_INT_MAX, 3 );

		$resolver   = new VendorAccountResolver();
		$membership = new WCFMMembershipCommission( $resolver );

		// sc-7133 #1 — vendor role auto-assign + hook-independent reconciler.
		if ( $this->settingValue( 'spp_wcfm_auto_assign_role' ) === '1' ) {
			( new WCFMRoleSync() )->registerHooks();
		}

		// sc-7133 #2 — product auto-link + back-fill (self-gated on its setting).
		$linker = new WCFMProductLinker( $resolver, $membership, $this );
		$linker->registerHooks();
		// A vendor disconnecting their Stripe account must always unlink their
		// products (so transfers stop routing to the removed account), regardless of
		// whether the auto-link setting is on.
		add_action( 'spp_vendor_disconnected', [ $linker, 'onVendorDisconnected' ], 10, 3 );

		// sc-7133 #3 — in-dashboard "Connect with Stripe" CTA.
		( new WCFMDashboard() )->registerHooks();

		// §4 coexistence — warn (default) / reconcile / guard, bound per the setting.
		( new WCFMPayoutReconciler( $this ) )->registerHooks();

		// sc-7214 — runtime membership-% override, bound ONLY in wcfm_membership mode
		// so manual-mode orders stay byte-identical to today.
		if ( $this->settingValue( 'spp_commission_source' ) === 'wcfm_membership' ) {
			add_filter( 'spp_product_recipient_transfer', [ $membership, 'applyToRecipientRow' ], 10, 4 );
			// sc-7214 audit trail — record the resolved membership % on the order at
			// transfer time so refunds (and any per-vendor WCFM commission divergence)
			// can be reconciled against what actually paid.
			add_action( 'spp_transfer_succeeded', [ $membership, 'noteResolvedCommission' ], 10, 1 );
			// A membership upgrade/downgrade just busts the per-vendor memo — no
			// product meta is ever rewritten.
			add_action( 'wcfm_membership_subscription_complete', [ $membership, 'bustCache' ] );
			add_action( 'wcfm_membership_data_reset', [ $membership, 'bustCache' ] );
		}
	}

	/**
	 * Make WCFM checkout-gateway orders a durable Split Pay no-op before any
	 * provider lookup. WCFM owns the payout rail for these exact gateway slugs.
	 *
	 * @param mixed $process Whether Split Pay would otherwise process the order.
	 * @param mixed $order   WooCommerce order.
	 * @return bool
	 */
	public function skipSplitPayForWcfmGateway( $process, $order = null ): bool {
		if ( ! $process || ! $this->isPayoutCheckoutGatewayOrder( $order ) ) {
			return (bool) $process;
		}

		if ( method_exists( $order, 'get_meta' )
			&& method_exists( $order, 'update_meta_data' )
			&& method_exists( $order, 'delete_meta_data' )
			&& method_exists( $order, 'save' )
		) {
			$changed = false;
			if ( empty( $order->get_meta( 'is_transfer_process_done', true ) ) ) {
				$order->update_meta_data( 'is_transfer_process_done', '1' );
				if ( method_exists( $order, 'add_order_note' ) ) {
					$order->add_order_note(
						__( 'Split Pay: WCFM\'s checkout gateway owns this order\'s vendor payout, so no separate Split Pay transfer was attempted.', 'bsd-woo-stripe-connect-split-pay' )
					);
				}
				$changed = true;
			}

			foreach ( [ 'spp_has_failed_transfers', '_spp_pending_delayed_transfer', '_spp_pending_charge_id', '_spp_pending_charge_settlement' ] as $metaKey ) {
				if ( ! empty( $order->get_meta( $metaKey, true ) ) ) {
					$order->delete_meta_data( $metaKey );
					$changed = true;
				}
			}
			if ( $changed ) {
				$order->save();
			}
		}

		return false;
	}

	/**
	 * Empty Split Pay's product-recipient plan when WCFM's checkout gateway already
	 * pays the vendor.
	 *
	 * @param mixed $items Order item transfer inputs.
	 * @param mixed $order WooCommerce order.
	 * @return mixed
	 */
	public function skipItemsForWcfmGateway( $items, $order = null ) {
		return $this->isPayoutCheckoutGatewayOrder( $order ) ? [] : $items;
	}

	/**
	 * Veto both global transfer loops when WCFM's checkout gateway already pays
	 * the vendor.
	 *
	 * @param mixed $process           Engine default.
	 * @param mixed $orderId           WooCommerce order ID.
	 * @param mixed $integrationSource Integration source (unused).
	 * @return bool
	 */
	public function skipGlobalsForWcfmGateway( $process, $orderId = 0, $integrationSource = '' ): bool {
		if ( ! $process || 'woocommerce' !== (string) $integrationSource || ! function_exists( 'wc_get_order' ) ) {
			return (bool) $process;
		}
		return ! $this->isPayoutCheckoutGatewayOrder( wc_get_order( (int) $orderId ) );
	}

	/** Whether WCFM's selected checkout gateway itself disburses vendor money. */
	private function isPayoutCheckoutGatewayOrder( $order ): bool {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_payment_method' ) ) {
			return false;
		}
		return in_array( (string) $order->get_payment_method(), self::PAYOUT_CHECKOUT_GATEWAYS, true );
	}

	/**
	 * Adapter-owned subsection (WCFM Vendor Plans → commission % → derived
	 * transfer %). Populated with the sc-7214 work; nothing to render yet.
	 */
	public function renderSubsection(): void {
		$mem_present = $this->membershipsPresent();
		if ( ! $mem_present ) {
			return;
		}

		$plans = ( new WCFMMembershipCommission() )->allPlans();
		if ( empty( $plans ) ) {
			return;
		}

		$source         = $this->settingValue( 'spp_commission_source' );
		$membership_mode = ( $source === 'wcfm_membership' );
		$dash           = '—';
		?>
		<button type="button" class="spp-linkbtn spp-mp-plans-toggle" data-target="spp-wcfm-plans" style="margin-top:10px"><?php esc_html_e( 'Vendor plans ▾', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
		<div id="spp-wcfm-plans" class="spp-adv">
			<p class="spp-help" style="margin-bottom:8px">
				<?php esc_html_e( 'Each WCFM membership tier and the vendor transfer % it implies (100 − the plan commission %).', 'bsd-woo-stripe-connect-split-pay' ); ?>
				<?php if ( ! $membership_mode ) : ?>
					<?php esc_html_e( 'Set “Commission source” to “WCFM membership tier” to apply these automatically at order time.', 'bsd-woo-stripe-connect-split-pay' ); ?>
				<?php endif; ?>
			</p>
			<table class="spp-vtable">
				<thead><tr>
					<th><?php esc_html_e( 'Plan', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Commission %', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Vendor transfer %', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
					<th><?php esc_html_e( 'Override', 'bsd-woo-stripe-connect-split-pay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $plans as $plan ) :
					$commission = $plan['commission'];
					$transfer   = $plan['transfer'];
					$override   = $plan['override'];
				?>
					<tr>
						<td><span class="spp-vname"><?php echo esc_html( (string) $plan['name'] ); ?></span></td>
						<td><?php echo $commission === null ? esc_html( $dash ) : esc_html( rtrim( rtrim( number_format( (float) $commission, 2 ), '0' ), '.' ) . '%' ); ?></td>
						<td>
							<?php if ( $transfer === null ) : ?>
								<span class="spp-vmode-off"><?php esc_html_e( 'manual fallback', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
							<?php else : ?>
								<strong><?php echo esc_html( rtrim( rtrim( number_format( (float) $transfer, 2 ), '0' ), '.' ) . '%' ); ?></strong>
							<?php endif; ?>
						</td>
						<td>
							<?php
							$ov_display = ( $override === null ) ? '' : rtrim( rtrim( number_format( (float) $override, 2 ), '0' ), '.' );
							if ( $this->isPremium() ) :
								$ph = ( $transfer === null ) ? '' : rtrim( rtrim( number_format( (float) $transfer, 2 ), '0' ), '.' );
								?>
								<input type="number" class="spp-mp-plan-override" data-plan="<?php echo esc_attr( (string) $plan['id'] ); ?>" min="0" max="100" step="0.01" value="<?php echo esc_attr( $ov_display ); ?>" placeholder="<?php echo esc_attr( $ph ); ?>" />
							<?php else : ?>
								<?php echo $override === null ? esc_html( $dash ) : esc_html( $ov_display . '%' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Read a setting from the shared option, falling back to the schema default
	 * when the key was never saved. A saved '0' (toggle turned off) is preserved.
	 */
	public function settingValue( string $key ): string {
		$default = array_key_exists( $key, self::SETTING_DEFAULTS ) ? (string) self::SETTING_DEFAULTS[ $key ] : '';
		$opts    = get_option( self::SETTINGS_OPTION, [] );
		if ( ! is_array( $opts ) || ! array_key_exists( $key, $opts ) ) {
			return $default;
		}
		return (string) $opts[ $key ];
	}

	/**
	 * With the master switch OFF, has any WCFM sub-setting been configured to a
	 * non-default value? Those controls stay editable on the card but bind nothing
	 * (registerHooks() early-returns while disabled), so a non-default sub-setting is
	 * a silent no-op the card should warn about. The master switch itself is excluded.
	 */
	private function hasConfiguredSubSettings(): bool {
		foreach ( $this->settingsSchema() as $key => $def ) {
			if ( $key === 'spp_wcfm_enabled' ) {
				continue;
			}
			$default = isset( $def['default'] ) ? (string) $def['default'] : '';
			if ( $this->settingValue( $key ) !== $default ) {
				return true;
			}
		}
		return false;
	}

	/** Premium-licence gate used by every behaviour binding. */
	private function isPremium(): bool {
		if ( ! function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
			return false;
		}
		$fs = \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs();
		return $fs->is__premium_only() && $fs->can_use_premium_code();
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

	/**
	 * Whether the WCFM Memberships plugin (wc-multivendor-membership) is active.
	 * Its real main class is WCFMvm / constant WCFMvm_VERSION (verified against the
	 * shipped plugin in the integration env) — the older WCFM_Membership* names are
	 * kept as cross-version fallbacks.
	 */
	private function membershipsPresent(): bool {
		return $this->anyClass( [ 'WCFMvm', 'WCFM_Membership', 'WCFM_Memberships', 'WCFMmp_Membership' ] )
			|| $this->constDefined( [ 'WCFMvm_VERSION', 'WCFM_membership_VERSION', 'WCFMMS_VERSION' ] );
	}
}
