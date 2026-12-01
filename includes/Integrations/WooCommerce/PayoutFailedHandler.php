<?php
declare( strict_types=1 );

namespace SplitPay\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Failed-vendor-bank-payout (payout.failed) webhook handler — observability /
 * reconciliation surface for a connected vendor whose automatic Stripe payout
 * to their bank bounced (sc-PAYOUT-FAIL, 3.8.0).
 *
 * BUSINESS PROBLEM
 * ----------------
 * SPP uses Stripe's "separate charges and transfers" model: on a sale it creates
 * a TRANSFER that credits the vendor's CONNECTED-account Stripe balance. Stripe
 * then pays that balance out to the vendor's BANK on the connected account's own
 * payout schedule (`payout_schedule`, typically automatic daily/weekly). That
 * second hop — connected balance → bank — is `payout.failed`'s subject.
 *
 * When the vendor's bank rejects the payout (closed account, no account, invalid
 * account number, debit-not-authorized, bank-account-restricted, …) Stripe:
 *   - marks the Payout `status: failed` with a `failure_code` / `failure_message`,
 *   - RETURNS the funds to the vendor's CONNECTED Stripe balance.
 *
 * So — and this is the crux that makes this handler DIFFERENT from
 * ChargeFailedHandler / DisputeHandler — NO money is lost and the PLATFORM is
 * unaffected. The transfer SPP logged really did succeed; the money is sitting,
 * recoverable, in the vendor's Stripe balance. The only thing wrong is that the
 * vendor was not paid OUT to their bank. SPP previously had zero visibility into
 * this: the transfer log shows "success" (correctly), the vendor quietly goes
 * unpaid, and the merchant only learns of it when the vendor complains.
 *
 * WHY THIS HANDLER MOVES NO MONEY (deliberate, load-bearing)
 * ----------------------------------------------------------
 * It would be a BUG to reverse the vendor's transfer here. The vendor is still
 * rightfully owed the money — it is in their Stripe balance awaiting a working
 * bank destination. Reversing would claw back funds the vendor has earned and
 * make the problem worse. This handler therefore does pure OBSERVABILITY:
 *   1. Increment the `payout_failed` counter (suite observability).
 *   2. Record the failed payout against its connected account in the
 *      `spp_failed_payouts` option (drives an admin reconciliation banner /
 *      vendor follow-up: "fix your bank details; Stripe will retry").
 *   3. Log a clear admin line via the canonical WC Stripe log channel.
 *
 * WHY ACCOUNT-SCOPED, NOT AN ORDER NOTE
 * -------------------------------------
 * ChargeFailedHandler / DisputeHandler hang their observability on a single WC
 * ORDER because a charge/dispute maps 1:1 to an order. A PAYOUT does NOT: it
 * aggregates many balance transactions (many — or zero — orders) over a payout
 * period, and the event arrives on the CONNECTED account (`event.account`), not a
 * charge. The correct primitive is therefore the ACCOUNT, mirroring
 * AccountLifecycleHandler (which likewise keys connected-account events off
 * `event.account` into a wp_option, not an order). No order note is written.
 *
 * DELIVERY PRECONDITION (documented, not enforced here)
 * -----------------------------------------------------
 * `payout.failed` on a vendor account is a CONNECT event. The merchant's Stripe
 * webhook endpoint must (a) listen to events on connected accounts and (b) have
 * `payout.failed` enabled for SPP to ever receive it — same as every other event
 * this listener handles. Shipping the handler makes SPP READY to act the moment
 * the event is enabled; it does not (and cannot) self-subscribe.
 *
 * SAFETY / IDEMPOTENCY
 * --------------------
 * Records are keyed by the Stripe payout id. A re-delivered `payout.failed` for
 * the SAME payout (Stripe's at-least-once delivery + retries) is a no-op: the
 * record is not duplicated and the counter does not re-fire. Mirrors
 * AccountLifecycleHandler's "increment only on a genuinely new entry" idempotency.
 *
 * @package SplitPay
 * @since 3.8.0
 */

class PayoutFailedHandler {

	/**
	 * wp_option holding the recent failed-payout records (newest first, capped).
	 * Autoloaded:false — sparse, read only by the admin reconciliation surface.
	 */
	private const OPTION_KEY = 'spp_failed_payouts';

	/** Cap the stored history so a pathological run of failures can't bloat the option. */
	private const MAX_RECORDS = 100;

	/**
	 * Stripe webhook event types this handler accepts. Consumed by the webhook
	 * dispatcher (check_for_webhook) to decide whether to delegate to us.
	 *
	 * @return string[]
	 */
	public static function handledEventTypes(): array {
		return [
			'payout.failed',
		];
	}

	/**
	 * Process a payout.failed webhook payload.
	 *
	 * Called from the webhook entry point AFTER signature verification has passed.
	 * Idempotent: re-delivery of the same payout id is a no-op. Moves NO money.
	 *
	 * @param string $eventType Expected 'payout.failed'.
	 * @param object $eventBody json_decode'd webhook body — a Stripe Event object.
	 * @return array{status:string, message?:string, account_id?:string, payout_id?:string, failure_code?:string}
	 */
	public static function handle( string $eventType, $eventBody ): array {
		if ( 'payout.failed' !== $eventType ) {
			return [ 'status' => 'ignored', 'message' => 'Unhandled event type: ' . $eventType ];
		}

		$payout = $eventBody->data->object ?? null;
		if ( ! $payout || ( isset( $payout->object ) && 'payout' !== $payout->object ) ) {
			return [ 'status' => 'error', 'message' => 'Missing or non-payout event object' ];
		}

		$payoutId = (string) ( $payout->id ?? '' );
		if ( '' === $payoutId ) {
			return [ 'status' => 'error', 'message' => 'Missing payout id' ];
		}

		// Connect event: the connected (vendor) account the payout belongs to is on
		// the event's top-level `account`. Empty ⇒ a PLATFORM payout (no connected
		// vendor); still worth recording, attributed to the platform.
		$accountId      = isset( $eventBody->account ) && is_string( $eventBody->account ) ? $eventBody->account : '';
		$failureCode    = (string) ( $payout->failure_code ?? '' );
		$failureMessage = (string) ( $payout->failure_message ?? '' );
		$amount         = (int) ( $payout->amount ?? 0 ); // smallest currency unit
		$currency       = strtoupper( (string) ( $payout->currency ?? '' ) );
		$display_amount = 'unknown';
		if ( $amount > 0 && preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$major_unit     = \SplitPay\Core\CurrencyHelper::fromStripeAmount( $amount, $currency );
			$minor_unit     = \SplitPay\Core\CurrencyHelper::toStripeAmount( 1.0, $currency );
			$display_amount = number_format( $major_unit, 1 === $minor_unit ? 0 : ( 1000 === $minor_unit ? 3 : 2 ) ) . ' ' . $currency;
		}

		// Idempotency: a re-delivery of the SAME payout id records nothing twice and
		// does not re-increment the counter.
		if ( self::hasFailedPayout( $payoutId ) ) {
			return [ 'status' => 'already_handled', 'message' => 'Payout already recorded', 'payout_id' => $payoutId ];
		}

		self::recordFailedPayout( [
			'payout_id'       => $payoutId,
			'account_id'      => $accountId,
			'failure_code'    => $failureCode,
			'failure_message' => $failureMessage,
			'amount'          => $amount,
			'currency'        => $currency,
			'arrival_date'    => (int) ( $payout->arrival_date ?? 0 ),
			'recorded_at'     => function_exists( 'current_time' ) ? (string) current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' ),
		] );

		// Observability counter — fires exactly once per NEW failed payout (guarded
		// by the hasFailedPayout() check above so a re-delivery never re-increments).
		if ( function_exists( 'do_action' ) ) {
			do_action( 'pts_increment_counter', 'payout_failed' );
		}

		self::logAdmin( sprintf(
			/* translators: 1: connected Stripe account id (acct_…) or "platform", 2: payout id (po_…), 3: failure reason, 4: amount + currency. */
			'[Split Pay] Vendor bank payout FAILED for %1$s (payout %2$s, reason: %3$s, amount: %4$s). '
			. 'The transferred funds bounced back to the vendor\'s Stripe balance and are NOT lost — the vendor was simply not paid out to their bank. '
			. 'No platform action recovers money here; the vendor must fix their bank/payout details in Stripe (Stripe retries automatically once corrected).',
			'' === $accountId ? 'the platform account' : 'connected account ' . $accountId,
			$payoutId,
			'' !== $failureCode ? $failureCode . ( '' !== $failureMessage ? ' — ' . $failureMessage : '' ) : ( '' !== $failureMessage ? $failureMessage : 'unspecified' ),
			$display_amount
		) );

		return [
			'status'       => 'recorded',
			'account_id'   => $accountId,
			'payout_id'    => $payoutId,
			'failure_code' => $failureCode,
		];
	}

	/**
	 * Append a failed-payout record (newest first), capped at MAX_RECORDS.
	 * Idempotent at the call site via hasFailedPayout(); this is the raw writer.
	 */
	public static function recordFailedPayout( array $record ): void {
		$list = self::failedPayouts();
		array_unshift( $list, $record );
		if ( count( $list ) > self::MAX_RECORDS ) {
			$list = array_slice( $list, 0, self::MAX_RECORDS );
		}
		update_option( self::OPTION_KEY, $list, false );
	}

	/**
	 * All recorded failed payouts (newest first).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function failedPayouts(): array {
		$list = get_option( self::OPTION_KEY, [] );
		return is_array( $list ) ? $list : [];
	}

	/** Whether a payout id has already been recorded (idempotency guard). */
	public static function hasFailedPayout( string $payoutId ): bool {
		foreach ( self::failedPayouts() as $rec ) {
			if ( (string) ( $rec['payout_id'] ?? '' ) === $payoutId ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Recorded failed payouts for one connected account (drives a per-vendor admin
	 * banner: "this vendor has a failing bank payout — ask them to fix it").
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function failedPayoutsForAccount( string $accountId ): array {
		return array_values( array_filter(
			self::failedPayouts(),
			static fn ( $rec ) => (string) ( $rec['account_id'] ?? '' ) === $accountId
		) );
	}

	/**
	 * Log through the canonical \BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log
	 * helper (WooCommerce log, source "split-pay"; PHP error log without
	 * WooCommerce). Mirrors AccountLifecycleHandler::logAdmin.
	 */
	private static function logAdmin( string $message ): void {
		if ( function_exists( '\\BSD_Split_Pay_Stripe_Connect_Woo\\spp_safe_wcs_log' ) ) {
			\BSD_Split_Pay_Stripe_Connect_Woo\spp_safe_wcs_log( $message );
			return;
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( $message ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
