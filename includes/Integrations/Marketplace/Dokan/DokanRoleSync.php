<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Give every Dokan vendor (role `seller`) the Split Pay vendor role so the Stripe
 * Connect onboarding CTA appears and role-based vendor lookups find them — the
 * Dokan analog of WCFMRoleSync.
 *
 * Dokan's registration-complete signal is dokan_new_seller_created (admin- and
 * frontend-created vendors both fire it; 2 args), with dokan_new_vendor as the
 * programmatic-create signal. As in WCFM, a hook-INDEPENDENT reconciler on
 * wp_login + dashboard render is the robustness net so payout correctness never
 * hinges on one hook (vendors predating this release, hook drift, etc.).
 *
 * @since 3.8.0
 */
class DokanRoleSync {

	private const SPP_ROLE   = 'vendor_split_pay_plugin';
	private const DOKAN_ROLE = 'seller';

	public function registerHooks(): void {
		// Event-driven: Dokan vendor registration / programmatic create.
		add_action( 'dokan_new_seller_created', [ $this, 'onVendorCreated' ], 20, 1 );
		add_action( 'dokan_new_vendor', [ $this, 'onVendorCreated' ], 20, 1 );

		// Hook-independent reconciler — cheap (one role check) + idempotent.
		add_action( 'wp_login', [ $this, 'onLogin' ], 10, 2 );
		add_action( 'dokan_dashboard_content_before', [ $this, 'onDashboardLoad' ], 5 );
	}

	/** @param int|string $vendorId Dokan vendor user id. */
	public function onVendorCreated( $vendorId ): void {
		$this->ensureRole( (int) $vendorId );
	}

	/**
	 * @param string        $userLogin
	 * @param \WP_User|null $user
	 */
	public function onLogin( $userLogin, $user = null ): void {
		if ( $user instanceof \WP_User ) {
			$this->ensureRole( (int) $user->ID );
		}
	}

	public function onDashboardLoad(): void {
		$uid = get_current_user_id();
		if ( $uid > 0 ) {
			$this->ensureRole( $uid );
		}
	}

	/**
	 * If the user holds the Dokan vendor role but not ours, add ours. Safe to call
	 * repeatedly — add_role is a no-op when the role is already present.
	 */
	public function ensureRole( int $userId ): void {
		if ( $userId <= 0 ) {
			return;
		}
		$user = get_userdata( $userId );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$roles = (array) $user->roles;
		if ( in_array( self::DOKAN_ROLE, $roles, true ) && ! in_array( self::SPP_ROLE, $roles, true ) ) {
			$this->ensureRoleRegistered();
			$user->add_role( self::SPP_ROLE );
		}
	}

	/**
	 * Guarantee the Split Pay vendor role is REGISTERED before we assign it. SPP
	 * otherwise only registers it under the vendor-onboarding setting; a PRO site
	 * running the Dokan integration without that setting would have add_role()
	 * attach a capability that WP_User::$roles silently drops (unregistered roles
	 * are filtered out). Registering it here (mirroring BSD_SCA::sps_add_roles and
	 * WCFMRoleSync) makes the integration self-sufficient.
	 */
	private function ensureRoleRegistered(): void {
		if ( get_role( self::SPP_ROLE ) === null ) {
			add_role(
				self::SPP_ROLE,
				__( 'Vendor (Split Pay Plugin)', 'bsd-woo-stripe-connect-split-pay' ),
				array( 'read' => true, 'level_0' => true, 'spp_custom_menu' => true )
			);
		}
	}
}
