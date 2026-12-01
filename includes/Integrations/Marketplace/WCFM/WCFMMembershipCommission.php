<?php

namespace SplitPay\Integrations\Marketplace\WCFM;

use SplitPay\Core\ConnectedAccounts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * sc-7214 — resolve a vendor's transfer % from their CURRENT WCFM membership
 * tier: transfer% = 100 − (plan commission %). Resolved at RUNTIME (never written
 * into product meta) so it's always the vendor's current plan, a plan change
 * needs no mass meta rewrite, and the exactly-once / refund-reversal machinery is
 * never disturbed.
 *
 * Confirmed WCFM surface: user meta `wcfm_membership` → plan post id (CPT
 * `wcfm_memberships`) → post meta `commission` = ['type'=>'percent'|'fixed','value'=>'15'].
 *
 * This class owns BOTH the percentage math and the spp_product_recipient_transfer
 * filter callback (applyToRecipientRow) that the adapter binds only when
 * spp_commission_source === 'wcfm_membership'.
 *
 * @since 3.8.0
 */
class WCFMMembershipCommission {

	public const PLAN_CPT         = 'wcfm_memberships';
	public const USER_PLAN_META   = 'wcfm_membership';
	public const PLAN_COMMISSION  = 'commission';
	public const OVERRIDES_OPTION = 'spp_wcfm_plan_transfer_overrides';
	/** 3.8.5 — WCFM card toggle: read WCFM Marketplace's own commission rule shape, direction and tax. */
	public const NATIVE_RULES_SETTING = 'spp_wcfm_native_plan_rules';

	private ?VendorAccountResolver $resolver;
	private ?ConnectedAccounts $accounts;

	/** @var array<string,float|null> per-request memo: site scope + userId => transfer% (or null). */
	private array $vendorCache = [];

	public function __construct( ?VendorAccountResolver $resolver = null, ?ConnectedAccounts $accounts = null ) {
		$this->resolver = $resolver;
		$this->accounts = $accounts;
	}

	/**
	 * The vendor's transfer % (100 − plan commission), or null when there's no
	 * resolvable active plan / percentage-type commission — the caller then falls
	 * back to the manual per-vendor value.
	 */
	public function transferPercentForVendor( int $userId ): ?float {
		if ( $userId <= 0 ) {
			return null;
		}
		$cacheKey = $this->vendorCacheKey( $userId );
		if ( array_key_exists( $cacheKey, $this->vendorCache ) ) {
			return $this->vendorCache[ $cacheKey ];
		}
		$planId = $this->vendorPlanId( $userId );
		if ( self::nativeRulesEnabled() ) {
			// 3.8.5 (opt-in) — an explicit Split Pay plan override wins; otherwise
			// use the same profile/plan precedence as WCFM Marketplace itself
			// (class-wcfmmp-vendor.php, wcfmmp_get_vendor_commission_rule): a vendor-specific
			// rule saved on the profile wins; the membership plan applies only while the
			// profile says "By Global Rule". WCFM Membership copies the plan's rule into the
			// profile when a vendor joins or changes plan, so both normally agree; mirroring
			// the order preserves WCFM's choice of commission rule.
			$pct = $this->planOverride( $planId );
			if ( $pct === null ) {
				$hasProfileRule = false;
				$pct = $this->perVendorOverridePercent( $userId, $hasProfileRule );
				// An unsupported explicit profile rule is not "By Global Rule".
				// Preserve the configured product fallback instead of inventing a plan %.
				if ( ! $hasProfileRule ) {
					$pct = $planId > 0 ? $this->transferPercentForPlan( $planId ) : null;
				}
			}
		} else {
			$pct = $planId > 0 ? $this->transferPercentForPlan( $planId ) : null;

			// 3.8.1 (V7): when no membership plan resolves a percentage, honor a WCFM
			// PER-VENDOR manual commission override (Store Manager → Commission Setup) —
			// the same per-vendor rate WCFM itself applies. Previously such vendors fell
			// straight through to the manual/global %, so Split Pay disagreed with WCFM's
			// own admin/commission records. Membership plan still takes precedence.
			if ( $pct === null ) {
				$pct = $this->perVendorOverridePercent( $userId );
			}
		}

		$this->vendorCache[ $cacheKey ] = $pct;
		return $pct;
	}

	/**
	 * Scope request-local commission memoization to the current subsite.
	 *
	 * User ids and membership-plan post ids can collide across a multisite
	 * network while plan post meta and overrides remain site-local. Including both
	 * WordPress' blog id and active table prefix prevents one long-running request
	 * from reusing another subsite's percentage after switch_to_blog().
	 */
	private function vendorCacheKey( int $userId ): string {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return $blogId . '|' . $prefix . '|' . $userId;
	}

	/**
	 * 3.8.1 (V7): transfer % derived from a WCFM PER-VENDOR manual commission
	 * override, or null when the vendor has no straight percentage override.
	 *
	 * Reads the SAME source WCFM reads — the vendor's `wcfmmp_profile_settings`
	 * user meta, sub-key `commission` (source-confirmed in WCFM Marketplace 3.7.3:
	 * class-wcfmmp-product.php:346-349 and class-wcfmmp-vendor.php:972-974 both read
	 * `$vendor_data['commission']['commission_mode' | 'commission_percent']`, default
	 * mode 'global'). WCFM's `commission_percent` is the ADMIN cut (e.g. a 25% setting
	 * yields "Admin Fee = 25% of the line"), so the vendor's transfer % = 100 − it —
	 * identical to the membership-plan semantic above.
	 *
	 * Returns null (→ caller falls back to the manual/global %) unless the vendor has
	 * an explicit percentage override. Mode 'global' means "use the store-wide rate"
	 * (not a per-vendor override) and 'fixed'/tiered modes can't be expressed as a pure
	 * transfer %, so those still fall through. Mode 'percent_fixed' ("Percent + Fixed")
	 * IS honored when its Fixed field is left blank/0 — WCFM shows the same Commission
	 * Percent(%) input for both 'percent' and 'percent_fixed' (class-wcfmmp-vendor.php:1041),
	 * so entering a plain "25%" under "Percent + Fixed" is a common way to set a per-vendor
	 * %; with zero fixed it is mathematically identical to mode 'percent'. A NON-zero fixed
	 * still returns null (a % + flat fee has no single transfer %), unchanged.
	 */
	private function perVendorOverridePercent( int $userId, bool &$hasProfileRule = false ): ?float {
		$hasProfileRule = false;
		$settings = get_user_meta( $userId, 'wcfmmp_profile_settings', true );
		if ( ! is_array( $settings ) || ! isset( $settings['commission'] ) || ! is_array( $settings['commission'] ) ) {
			return null;
		}
		$commission = $settings['commission'];
		if ( self::nativeRulesEnabled() ) {
			$hasProfileRule = (string) ( $commission['commission_mode'] ?? 'global' ) !== 'global'
				|| array_key_exists( 'type', $commission ) || array_key_exists( 'value', $commission );
			$rule = self::commissionRule( $commission );
			return $rule === null ? null : self::vendorSharePercent( $rule );
		}
		$mode       = (string) ( $commission['commission_mode'] ?? 'global' );
		if ( $mode === 'percent_fixed' ) {
			// Honor only when the flat component is absent/zero — else it isn't a pure %.
			$fixed = isset( $commission['commission_fixed'] ) ? (float) $commission['commission_fixed'] : 0.0;
			if ( 0.0 !== $fixed ) {
				return null;
			}
		} elseif ( $mode !== 'percent' ) {
			return null;
		}
		if ( ! isset( $commission['commission_percent'] ) || $commission['commission_percent'] === '' ) {
			return null;
		}
		$adminPct = (float) $commission['commission_percent'];
		if ( $adminPct < 0 || $adminPct > 100 ) {
			return null;
		}
		return max( 0.0, min( 100.0, 100.0 - $adminPct ) );
	}

	/** The vendor's active membership plan post id, or 0. */
	public function vendorPlanId( int $userId ): int {
		$planId = (int) get_user_meta( $userId, self::USER_PLAN_META, true );
		return $planId > 0 ? $planId : 0;
	}

	/**
	 * Transfer % for a plan: a per-plan admin override if set, else 100 −
	 * commission%. null when the plan's commission isn't a clean percentage.
	 */
	public function transferPercentForPlan( int $planId ): ?float {
		$override = $this->planOverride( $planId );
		if ( $override !== null ) {
			return $override;
		}
		if ( self::nativeRulesEnabled() ) {
			$rule = $planId > 0 ? self::commissionRule( get_post_meta( $planId, self::PLAN_COMMISSION, true ) ) : null;
			return $rule === null ? null : self::vendorSharePercent( $rule );
		}
		$commission = $this->planCommissionPercent( $planId );
		if ( $commission === null ) {
			return null;
		}
		return max( 0.0, min( 100.0, 100.0 - $commission ) );
	}

	/** The plan's commission percentage, or null when its type !== 'percent'. */
	public function planCommissionPercent( int $planId ): ?float {
		if ( $planId <= 0 ) {
			return null;
		}
		$commission = get_post_meta( $planId, self::PLAN_COMMISSION, true );
		if ( ! is_array( $commission ) ) {
			return null;
		}
		if ( self::nativeRulesEnabled() ) {
			$rule = self::commissionRule( $commission );
			return $rule === null ? null : (float) $rule['percent'];
		}
		$type = (string) ( $commission['type'] ?? '' );
		// A fixed-amount commission can't be expressed as a transfer % — fall back.
		if ( $type !== 'percent' && $type !== 'percentage' ) {
			return null;
		}
		if ( ! isset( $commission['value'] ) || $commission['value'] === '' ) {
			return null;
		}
		return (float) $commission['value'];
	}

	/**
	 * 3.8.5 — whether the WCFM card toggle "Read WCFM Marketplace commission rules"
	 * is on. Off (the default, and every upgraded site) keeps the pre-3.8.5 readers
	 * byte-for-byte: legacy type/value plans, 100 − commission_percent for profile
	 * overrides, no commission tax, plan before profile.
	 */
	public static function nativeRulesEnabled(): bool {
		$opts = get_option( 'spp_marketplace_settings', [] );
		return is_array( $opts ) && ( $opts[ self::NATIVE_RULES_SETTING ] ?? '0' ) === '1';
	}

	/**
	 * 3.8.5 — normalize a WCFM commission array into a clean percentage rule
	 * ['percent' => float, 'tax' => float, 'legacy' => bool], or null when it is not
	 * a pure percentage (fixed, tiered, "by global rule", blank, malformed).
	 *
	 * Two storage shapes exist and BOTH are read:
	 *  - legacy WCFM Membership (no WCFM Marketplace): ['type' => 'percent', 'value' => '15']
	 *  - WCFM Marketplace — the membership PLAN meta (the plan editor's commission
	 *    fields are replaced through `membership_manager_fields_commission`,
	 *    class-wcfmmp-frontend.php) AND the vendor profile override:
	 *    ['commission_mode' => 'percent'|'percent_fixed', 'commission_percent' => '15',
	 *     'commission_fixed' => '', 'tax_enable' => 'yes', 'tax_percent' => '21', ...]
	 *
	 * @param mixed $commission Raw post/user meta value.
	 */
	private static function commissionRule( $commission ): ?array {
		if ( ! is_array( $commission ) ) {
			return null;
		}
		if ( array_key_exists( 'type', $commission ) || array_key_exists( 'value', $commission ) ) {
			$type = (string) ( $commission['type'] ?? '' );
			// A fixed-amount commission can't be expressed as a transfer % — fall back.
			if ( ( $type !== 'percent' && $type !== 'percentage' ) || ! isset( $commission['value'] ) || $commission['value'] === '' ) {
				return null;
			}
			return [ 'percent' => (float) $commission['value'], 'tax' => 0.0, 'legacy' => true ];
		}
		$mode = (string) ( $commission['commission_mode'] ?? 'global' );
		if ( $mode === 'percent_fixed' ) {
			// "Percent + Fixed" with the flat component absent/zero is mathematically a pure %.
			$fixed = isset( $commission['commission_fixed'] ) ? (float) $commission['commission_fixed'] : 0.0;
			if ( 0.0 !== $fixed ) {
				return null;
			}
		} elseif ( $mode !== 'percent' ) {
			return null;
		}
		if ( ! isset( $commission['commission_percent'] ) || ! is_numeric( $commission['commission_percent'] ) ) {
			return null;
		}
		$percent = (float) $commission['commission_percent'];
		if ( $percent < 0 || $percent > 100 ) {
			return null;
		}
		$tax = 0.0;
		// WCFM stores tax_enable only while the checkbox is on (posted as 'yes').
		if ( ! empty( $commission['tax_enable'] ) && isset( $commission['tax_percent'] ) && is_numeric( $commission['tax_percent'] ) ) {
			$tax = max( 0.0, (float) $commission['tax_percent'] );
		}
		return [ 'percent' => $percent, 'tax' => $tax, 'legacy' => false ];
	}

	/**
	 * 3.8.5 — the vendor's share (%) of the ex-tax merchandise line implied by a rule,
	 * or null when the rule cannot be expressed as a 0–100 % share (the caller then
	 * keeps its existing fallback instead of paying a clamped 0 %).
	 *
	 * Legacy shape keeps its 3.8.0 semantic (transfer% = 100 − value). For the WCFM
	 * Marketplace shape the meaning of `commission_percent` depends on WCFM's global
	 * "Commission For" setting (`wcfm_commission_options[commission_for]`, exposed by
	 * WCFM through the `wcfm_is_admin_fee_mode` filter): in ADMIN mode it is the
	 * platform's fee and WCFM's commission tax is charged on that fee; in VENDOR mode
	 * it is the vendor's own share and the commission tax is deducted from it. This
	 * mirrors wcfmmp_generate_commission_cost() and
	 * wcfmmp_commission_deducted_tax_admin_mode_handler() in WCFM Marketplace 3.8.3.
	 * Example: admin 15% + 21% commission tax → vendor share 81.85% (100 − 15 × 1.21).
	 * With the product VAT routed in full to the vendor (Tax Transfer "All") this is
	 * exactly WCFM's ledger amount; when WCFM taxes the VAT component too (vendor mode
	 * with tax, or VAT kept by the platform) the merchandise share still matches and
	 * only the tax-on-VAT part differs.
	 */
	private static function vendorSharePercent( array $rule ): ?float {
		if ( ! empty( $rule['legacy'] ) ) {
			return max( 0.0, min( 100.0, 100.0 - (float) $rule['percent'] ) );
		}
		$options  = get_option( 'wcfm_commission_options', [] );
		$adminFee = (bool) apply_filters(
			'wcfm_is_admin_fee_mode',
			is_array( $options ) && ( $options['commission_for'] ?? 'vendor' ) === 'admin'
		);
		$share = $adminFee
			? 100.0 - (float) $rule['percent'] * ( 1.0 + (float) $rule['tax'] / 100.0 )
			: (float) $rule['percent'] * ( 1.0 - (float) $rule['tax'] / 100.0 );
		return ( $share < 0.0 || $share > 100.0 ) ? null : $share;
	}

	/** Per-plan transfer % override (admin-set), or null. */
	public function planOverride( int $planId ): ?float {
		$overrides = get_option( self::OVERRIDES_OPTION, [] );
		if ( ! is_array( $overrides ) || ! isset( $overrides[ $planId ] ) || $overrides[ $planId ] === '' ) {
			return null;
		}
		return (float) $overrides[ $planId ];
	}

	/**
	 * Every membership plan with its commission % + derived transfer % — drives
	 * the Vendor Plans subsection.
	 *
	 * @return array<int,array<string,mixed>> { id, name, commission, transfer, override }
	 */
	public function allPlans(): array {
		$plans = get_posts( [
			'post_type'      => self::PLAN_CPT,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		] );

		$out = [];
		foreach ( (array) $plans as $p ) {
			$id    = (int) $p->ID;
			$out[] = [
				'id'         => $id,
				'name'       => get_the_title( $id ),
				'commission' => $this->planCommissionPercent( $id ),
				'transfer'   => $this->transferPercentForPlan( $id ),
				'override'   => $this->planOverride( $id ),
			];
		}
		return $out;
	}

	/** Drop the per-request memo — membership-change events call this. */
	public function bustCache(): void {
		$this->vendorCache = [];
	}

	/**
	 * spp_product_recipient_transfer callback (bound only in wcfm_membership mode).
	 *
	 * Replaces a percentage-type recipient's % with the vendor's CURRENT
	 * membership-derived transfer %, rescaling the transfer amount + partial tax,
	 * and mode-normalizes the destination account using the stripe_mode threaded
	 * into $settings. A null membership result (no plan / fixed commission) leaves
	 * the row exactly as the manual calculation produced it.
	 *
	 * @param array  $row      Transfer row from TransferCalculator.
	 * @param mixed  $item     The TransferableItem (unused here; kept for parity).
	 * @param mixed  $idx      Recipient index (unused).
	 * @param array  $settings Global settings (carries stripe_mode).
	 * @return array
	 */
	public function applyToRecipientRow( $row, $item, $idx, $settings ) {
		if ( ! is_array( $row ) ) {
			return $row;
		}
		// Only percentage splits get the membership %, fixed-amount splits don't.
		$resolver = $this->resolver ?: ( $this->resolver = new VendorAccountResolver() );
		$vendorId = $resolver->vendorIdForProduct( (int) ( $row['product_id'] ?? 0 ) );
		if ( $vendorId <= 0 && ! empty( $row['connected_acc_id'] ) ) {
			// Robustness fallback (3.8.0 hardening): a linked product always carries its
			// connected account, so resolve the vendor from it when the product→author
			// path misses — the tier override can't then silently leave the placeholder %.
			$vendorId = $resolver->vendorIdForAccount( (string) $row['connected_acc_id'] );
		}
		if ( $vendorId <= 0 ) {
			return $row;
		}

		$newPct = $this->transferPercentForVendor( $vendorId );
		if ( $newPct === null ) {
			return $row; // no resolvable plan (none / fixed-amount commission) → manual fallback
		}

		// The membership tier is the SOURCE OF TRUTH in this mode: force this recipient
		// to the membership %, CONVERTING any fixed-amount split to a percentage so a
		// manual amount can never silently bypass the tier (sc-7214 #8 — protections).
		$wasPercentage = ( $row['transfer_type'] ?? 'percentage' ) === 'percentage';
		$productPrice  = (float) ( $row['product_price'] ?? 0 );
		$oldPct        = (float) ( $row['transfer_percentage_or_amount'] ?? 0 );

		$row['transfer_type']                 = 'percentage';
		$row['transfer_amount']               = $productPrice * ( $newPct / 100 );
		$row['transfer_percentage_or_amount'] = $newPct;

		// Rescale partial tax for a percentage row (account_wise_tax was itemTax×oldPct/100).
		// A converted amount row has no clean ratio to rescale from, so its existing
		// (amount-based) tax allocation is left as-is — the principal transfer is correct.
		if ( $wasPercentage && $oldPct > 0 ) {
			$row['account_wise_tax'] = (float) ( $row['account_wise_tax'] ?? 0 ) * ( $newPct / $oldPct );
		}

		// Mode-normalize the destination on this per-product path (closes a real
		// test/live gap): map the stored acct to the same vendor's acct in the
		// charge mode threaded through $settings.
		$mode = (string) ( $settings['stripe_mode'] ?? '' );
		if ( ( $mode === 'test' || $mode === 'live' ) && ! empty( $row['connected_acc_id'] ) ) {
			$accounts = $this->accounts ?: ( $this->accounts = new ConnectedAccounts() );
			$resolved = $accounts->resolveAccountIdForVendor( (string) $row['connected_acc_id'], $mode );
			// Empty is an intentional fail-closed result for an unpaired mode.
			$row['connected_acc_id'] = (string) ( $resolved['id'] ?? '' );
		}

		return $row;
	}

	/**
	 * sc-7214 audit trail — on a successful transfer in wcfm_membership mode, record
	 * the membership-derived transfer % that was applied (and the plan it came from)
	 * as an order note. This closes the "silent fallback / no audit" gap: a later
	 * refund, or a divergence between the plan commission and a per-vendor WCFM
	 * commission override, can be reconciled against what actually paid.
	 *
	 * Bound to spp_transfer_succeeded ONLY in membership mode. Money-safe by design:
	 * it runs AFTER the transfer has already succeeded, is wrapped so it can never
	 * throw back into the transfer path, and is deduped per (order, destination) so a
	 * replayed webhook can't repeat the note.
	 *
	 * @param array $payload spp_transfer_succeeded payload (order_id, destination, amount, transfer_id).
	 */
	public function noteResolvedCommission( $payload ): void {
		try {
			if ( ! is_array( $payload ) || ! function_exists( 'wc_get_order' ) ) {
				return;
			}
			$orderId = (int) ( $payload['order_id'] ?? 0 );
			$dest    = (string) ( $payload['destination'] ?? '' );
			if ( $orderId <= 0 || $dest === '' ) {
				return;
			}
			$resolver = $this->resolver ?: ( $this->resolver = new VendorAccountResolver() );
			$vendorId = $resolver->vendorIdForAccount( $dest );
			if ( $vendorId <= 0 ) {
				return;
			}
			$pct = $this->transferPercentForVendor( $vendorId );
			if ( $pct === null ) {
				return; // manual fallback — the standard transfer note already records it
			}
			$order = wc_get_order( $orderId );
			if ( ! $order ) {
				return;
			}
			// Dedup per (order, destination) so a replayed webhook can't repeat the note.
			$noted = $order->get_meta( '_spp_wcfm_audit_noted' );
			$noted = is_array( $noted ) ? $noted : array();
			if ( in_array( $dest, $noted, true ) ) {
				return;
			}
			$noted[] = $dest;
			$order->update_meta_data( '_spp_wcfm_audit_noted', $noted );
			$order->save();

			$planId   = $this->vendorPlanId( $vendorId );
			$planName = $planId > 0 ? get_the_title( $planId ) : '';
			$comm     = $planId > 0 ? $this->planCommissionPercent( $planId ) : null;
			$fmt      = static function ( $n ) {
				return rtrim( rtrim( number_format( (float) $n, 2 ), '0' ), '.' );
			};

			$order->add_order_note( sprintf(
				/* translators: 1: Stripe account id, 2: transfer %, 3: plan name, 4: plan commission % */
				__( 'Split Pay (WCFM): %1$s was paid at the membership transfer rate of %2$s%% — from plan "%3$s" (commission %4$s%%), resolved live at order time.', 'bsd-woo-stripe-connect-split-pay' ),
				$dest,
				$fmt( $pct ),
				$planName !== '' ? $planName : '—',
				$comm !== null ? $fmt( $comm ) : '—'
			) );
		} catch ( \Throwable $e ) {
			// An audit note must never disturb the (already-successful) transfer.
			return;
		}
	}
}
