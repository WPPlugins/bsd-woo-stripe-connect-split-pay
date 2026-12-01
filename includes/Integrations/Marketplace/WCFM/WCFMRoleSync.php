<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * sc-7133 #1 — give every WCFM "Store Vendor" (role wcfm_vendor) the Split Pay
 * vendor role so Stripe Connect onboarding triggers. This is the wall Vanessa
 * hit: WCFM-registered vendors never received our role, so onboarding never
 * fired and splits never ran.
 *
 * WCFM's registration-complete hooks (wcfmmp_new_store_created /
 * wcfm_membership_subscription_complete) live in the Memberships plugin and only
 * fire on the membership flow — so a hook-INDEPENDENT reconciler on wp_login and
 * dashboard load is the robustness net that keeps payout correctness from hinging
 * on one fragile hook (admin-created vendors, hook drift, vendors predating this
 * release are all caught).
 *
 * @since 3.8.0
 */
class WCFMRoleSync {

	private const SPP_ROLE  = 'vendor_split_pay_plugin';
	private const WCFM_ROLE = 'wcfm_vendor';

	public function registerHooks(): void {
		// Event-driven: WCFM membership registration / paid-plan completion.
		add_action( 'wcfmmp_new_store_created', [ $this, 'onVendorCreated' ], 10, 1 );
		add_action( 'wcfm_membership_subscription_complete', [ $this, 'onVendorCreated' ], 10, 1 );

		// Hook-independent reconciler — cheap (one role check) + idempotent.
		add_action( 'wp_login', [ $this, 'onLogin' ], 10, 2 );
		add_action( 'before_wcfm_load_views', [ $this, 'onDashboardLoad' ], 5 );
	}

	/** @param int|string $memberId WCFM vendor user id. */
	public function onVendorCreated( $memberId ): void {
		$this->ensureRole( (int) $memberId );
	}

	/**
	 * @param string       $userLogin
	 * @param \WP_User|null $user
	 */
	public function onLogin( $userLogin, $user = null ): void {
		if ( $user instanceof \WP_User ) {
			$this->ensureRole( (int) $user->ID );
		}
	}

	/** @param string $endpoint Current dashboard endpoint (unused). */
	public function onDashboardLoad( $endpoint = '' ): void {
		$uid = get_current_user_id();
		if ( $uid > 0 ) {
			$this->ensureRole( $uid );
		}
	}

	/**
	 * If the user holds the WCFM vendor role but not ours, add ours. Safe to call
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
		if ( in_array( self::WCFM_ROLE, $roles, true ) && ! in_array( self::SPP_ROLE, $roles, true ) ) {
			$this->ensureRoleRegistered();
			$user->add_role( self::SPP_ROLE );
		}
	}

	/**
	 * Guarantee the Split Pay vendor role is REGISTERED before we assign it.
	 *
	 * SPP otherwise only registers the role under the vendor-onboarding setting
	 * (BSD_SCA::sps_add_roles). A PRO site running the WCFM integration WITHOUT
	 * that setting enabled would have add_role() attach the capability while
	 * WP_User::$roles silently drops it (an unregistered role is filtered out by
	 * get_role_caps) — so the vendor would never actually carry our role and
	 * role-based lookups would miss them. Registering it here (mirroring
	 * sps_add_roles' capabilities) makes the integration self-sufficient.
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
