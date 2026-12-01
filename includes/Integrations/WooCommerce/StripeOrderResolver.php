<?php

namespace SplitPay\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the WooCommerce order that a Stripe charge / PaymentIntent belongs to.
 *
 * sc-7418. The three async webhook handlers (ChargeFailedHandler, DisputeHandler,
 * LateChargeRecoveryHandler) each looked the order up with ONLY
 * WC_Stripe_Helper::get_order_by_source_id(), which reads `_stripe_source_id` — a
 * meta key from Stripe's legacy Sources API. A modern WooCommerce Stripe checkout
 * uses PaymentIntents and frequently never writes it, so on those stores the lookup
 * matched nothing and all three handlers returned 'order_not_found' in silence: a
 * late-settling payment never split (Michael McHugh, CR-MICHAEL-10074 — an
 * auto-cancelled unpaid order charged hours later, no split and no emails), a
 * later-failing payment was never clawed back, and a dispute was not handled at all.
 *
 * The working chain already existed in this plugin — webhook_for_this_site() has
 * used charge-id → intent-id → source-id since 3.7.6 (sc-WEBHOOK-ORDER-RES), and
 * that is why inbound events are accepted at all. This is that same chain, in one
 * place, so the handlers stop carrying a second and weaker one.
 *
 * WHY ITS OWN CLASS rather than a method on WooCommerceIntegration: the handlers
 * are loaded and driven independently of that 2,100-line class, and making them
 * depend on it to resolve an order id is coupling they do not need. It is also not
 * theoretical — with the method living there, running the webhook and dispute test
 * files in ISOLATION died with "Class WooCommerceIntegration not found", while the
 * full suite stayed green because some earlier test happened to load it. A tiny,
 * dependency-free class removes that whole failure mode.
 *
 * @since 3.8.2
 */
class StripeOrderResolver {

	/**
	 * @param string $chargeId ch_… (may be '')
	 * @param string $piId     pi_… (may be '')
	 * @return \WC_Order|null
	 */
	public static function resolve( string $chargeId, string $piId = '' ) {
		if ( ! class_exists( '\WC_Stripe_Helper' ) ) {
			return null;
		}

		// 1) Charge id → _stripe_charge_id / _transaction_id. This is where a modern
		//    PaymentIntents checkout actually records the charge.
		if ( $chargeId !== '' && is_callable( array( '\\WC_Stripe_Helper', 'get_order_by_charge_id' ) ) ) {
			$order = \WC_Stripe_Helper::get_order_by_charge_id( $chargeId );
			if ( $order ) {
				return $order;
			}
		}

		// 2) PaymentIntent id → _stripe_intent_id, stamped at order creation. Covers
		//    the window before a charge id has been written back to the order.
		if ( $piId !== '' && is_callable( array( '\\WC_Stripe_Helper', 'get_order_by_intent_id' ) ) ) {
			$order = \WC_Stripe_Helper::get_order_by_intent_id( $piId );
			if ( $order ) {
				return $order;
			}
		}

		// 3) Legacy Sources lookup, kept LAST rather than removed: it is still the
		//    only match on older stores whose orders carry _stripe_source_id. Every
		//    helper is is_callable-guarded because older WooCommerce Stripe releases
		//    ship only this one, and a hard call would fatal the webhook.
		if ( is_callable( array( '\\WC_Stripe_Helper', 'get_order_by_source_id' ) ) ) {
			foreach ( array( $chargeId, $piId ) as $ref ) {
				if ( $ref === '' ) {
					continue;
				}
				$order = \WC_Stripe_Helper::get_order_by_source_id( $ref );
				if ( $order ) {
					return $order;
				}
			}
		}

		return null;
	}
}
