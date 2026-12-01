<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-vendor outstanding-debt ledger (3.8.0 — "auto refund reclaim via net balances").
 *
 * ## Why this exists
 *
 * When a refund's transfer reversal fails because the vendor's connected Stripe
 * balance is too low (`balance_insufficient` — the vendor was paid, then withdrew
 * the funds), Split Pay historically swallowed the failure and the platform ate the
 * loss. This ledger instead records the un-reversed SHORTFALL as per-vendor debt and
 * deducts it from the vendor's FUTURE transfers until cleared. Stripe explicitly
 * endorses this reconciliation model ("reduce subsequent transfer amounts") for
 * separate charges and transfers.
 *
 * ## Bucketing
 *
 * Debt is keyed on `(account_id, stripe_mode, currency)` so a USD debt never touches a
 * EUR transfer and a TEST debt never claws from a LIVE one. A vendor can legitimately
 * carry independent debt in several buckets.
 *
 * ## Money-safety model (see VendorDebtLedgerTest + the design doc)
 *
 *  - **Balance lives in SQL**, never wp_options, so the decrement can be made atomic.
 *  - **Reserve / confirm / cancel split.** `reserveRecovery()` atomically reduces the
 *    outstanding balance BEFORE the Stripe transfer is created, so two concurrent
 *    orders for the same vendor cannot both claim the same debt (the first reserves it,
 *    the second sees zero). `confirmRecovery()` makes it permanent in the audit log
 *    once the transfer is confirmed sent; `cancelReservation()` restores it if the
 *    transfer never happened. We prefer "vendor never over-charged" over "platform
 *    never under-recovers": a reservation lost to a mid-flight fatal is the platform's
 *    recoverable loss, whereas a double-deduction is vendor harm.
 *  - **Atomicity via a per-bucket named lock** (`spp_debt_<hash>`), the same GET_LOCK
 *    idiom the transfer engine already uses for the per-order lock. Holding the order
 *    lock and the debt lock at once cannot deadlock: a debt lock is always acquired and
 *    released inside a single call and we never take an order lock while holding one.
 *  - **Idempotency via UNIQUE `dedup_key`** on the append-only events table — mirrors
 *    TransferEngine::reversalIdempotencyKey. A re-fired refund records the shortfall at
 *    most once; a re-fired transfer confirms its recovery at most once.
 *  - **Never negative.** Every decrement is clamped to the current balance.
 *
 * @since 3.8.0
 */
class VendorDebtLedger {

	/** Option that gates the whole feature. Default OFF (opt-in). */
	public const OPTION_ENABLED = 'spp_enable_vendor_debt_ledger';

	/** Per-request cache of the "do the ledger tables exist?" probe. */
	private static ?bool $tablesExist = null;

	/** Per-request proof that both financial tables support transactions. */
	private static ?bool $transactionalTables = null;

	/**
	 * True when the merchant has opted into the outstanding-debt ledger. Default OFF,
	 * so an existing install sees ZERO behaviour change until this is switched on.
	 */
	public static function isEnabled(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		return get_option( self::OPTION_ENABLED, '0' ) === '1';
	}

	/**
	 * Record an un-reversible refund shortfall as outstanding debt for a vendor.
	 * Idempotent on $dedupKey: a re-fired refund/dispute that reverses the same
	 * transfer records the shortfall at most once.
	 *
	 * @param int    $shortfallMinor Amount still owed back to the platform, in the
	 *                               currency's minor units (> 0).
	 * @param string $dedupKey       Deterministic key, e.g.
	 *                               `debt_rec_<order>_<refundId|"d">_<transferId>`.
	 * @return bool True if newly recorded; false if a duplicate or if the
	 *              operation could not be committed atomically.
	 */
	public static function recordShortfall(
		string $accountId,
		string $stripeMode,
		string $currency,
		int $shortfallMinor,
		string $dedupKey,
		?int $orderId = null,
		?string $transferId = null,
		?int $refundId = null
	): bool {
		if ( $shortfallMinor < 1
			|| preg_match( '/^acct_[A-Za-z0-9]+$/D', $accountId ) !== 1
			|| ! in_array( $stripeMode, array( 'test', 'live' ), true )
			|| preg_match( '/^[a-z]{3}$/D', strtolower( trim( $currency ) ) ) !== 1
			|| $dedupKey === '' || strlen( $dedupKey ) > 191
			|| preg_match( '/^[A-Za-z0-9_:-]+$/D', $dedupKey ) !== 1
			|| ( null !== $orderId && $orderId < 1 )
			|| ( null !== $transferId && preg_match( '/^tr_[A-Za-z0-9]+$/D', $transferId ) !== 1 )
			|| ( null !== $refundId && $refundId < 1 )
			|| ! self::hasTransactionalTables() ) {
			return false;
		}
		$currency = self::normCurrency( $currency );

		return (bool) self::withBucketLock( $accountId, $stripeMode, $currency, function () use (
			$accountId, $stripeMode, $currency, $shortfallMinor, $dedupKey, $orderId, $transferId, $refundId
		) {
			if ( self::eventExists( $dedupKey ) ) {
				return false; // already recorded — replayed refund/webhook.
			}
			global $wpdb;
			$debt = self::debtTable();
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return false;
			}

			$committed = false;
			try {
				$now = self::now();

				// The balance and its dedup event are one financial fact. Commit
				// both or neither so a failed event write cannot make a retry
				// increment the same debt twice.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
				$bucketWritten = $wpdb->query( $wpdb->prepare(
					"INSERT INTO {$debt}
						(account_id, stripe_mode, currency, outstanding_minor, total_recorded_minor, total_recovered_minor, date_created, date_modified)
					 VALUES (%s, %s, %s, %d, %d, 0, %s, %s)
					 ON DUPLICATE KEY UPDATE
						outstanding_minor = outstanding_minor + VALUES(outstanding_minor),
						total_recorded_minor = total_recorded_minor + VALUES(total_recorded_minor),
						date_modified = VALUES(date_modified)",
					$accountId, $stripeMode, $currency, $shortfallMinor, $shortfallMinor, $now, $now
				) );
				if ( false === $bucketWritten ) {
					return false;
				}

				$balanceAfter = self::readOutstanding( $accountId, $stripeMode, $currency );
				if ( ! self::writeEvent( 'record', $accountId, $stripeMode, $currency, $shortfallMinor, $balanceAfter, $dedupKey, $orderId, $transferId, $refundId, 'Refund shortfall recorded (vendor balance insufficient to fully reverse).' ) ) {
					return false;
				}
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					return false;
				}
				$committed = true;
				return true;
			} catch ( \Throwable $e ) {
				return false;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
			}
		}, true );
	}

	/**
	 * Confirm that an idempotent ledger event already exists.
	 *
	 * A false recordShortfall() result can mean either a safe duplicate or an
	 * unavailable/failed ledger. Money callers use this readback to distinguish
	 * those outcomes without treating uncertainty as completed work.
	 */
	public static function hasRecordedEvent( string $dedupKey ): bool {
		return $dedupKey !== '' && self::hasTables() && self::eventExists( $dedupKey );
	}

	/**
	 * Freshly prove one exact refund-shortfall audit event.
	 *
	 * `recordShortfall()` returning false is intentionally ambiguous (duplicate,
	 * unavailable storage, or failed transaction). Reversal recovery may call this
	 * accessor after a crash to distinguish an absent event from the exact financial
	 * fact that was already committed. Null means only "not present"; malformed,
	 * conflicting, or unreadable data throws so it can never be treated as completed.
	 *
	 * @return array<string,mixed>|null
	 * @throws \UnexpectedValueException On query failure or identity mismatch.
	 * @since 3.8.4
	 */
	public static function confirmedShortfallEvent(
		string $dedupKey,
		string $accountId,
		string $stripeMode,
		string $currency,
		int $amountMinor,
		int $orderId,
		string $transferId,
		?int $refundId
	): ?array {
		$currency = self::normCurrency( $currency );
		if ( $dedupKey === '' || strlen( $dedupKey ) > 191
			|| preg_match( '/^[A-Za-z0-9_:-]+$/D', $dedupKey ) !== 1
			|| preg_match( '/^acct_[A-Za-z0-9]+$/D', $accountId ) !== 1
			|| ! in_array( $stripeMode, array( 'test', 'live' ), true )
			|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
			|| $amountMinor < 1 || $orderId < 1
			|| preg_match( '/^tr_[A-Za-z0-9]+$/D', $transferId ) !== 1
			|| ( null !== $refundId && $refundId < 1 ) ) {
			throw new \UnexpectedValueException( 'Split Pay received an invalid debt-shortfall proof request.' );
		}
		if ( ! self::hasTables() ) {
			return null;
		}

		global $wpdb;
		$events = self::eventsTable();
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is a constant table identifier.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT dedup_key, event_type, account_id, stripe_mode, currency, amount_minor,
				        related_order_id, related_transfer_id, related_refund_id
				 FROM {$events} WHERE dedup_key = %s LIMIT 1",
				$dedupKey
			),
			ARRAY_A
		);
		if ( property_exists( $wpdb, 'last_error' ) && trim( (string) $wpdb->last_error ) !== '' ) {
			throw new \UnexpectedValueException( 'Split Pay could not read its debt-shortfall audit event.' );
		}
		if ( null === $row ) {
			return null;
		}
		if ( ! is_array( $row ) ) {
			throw new \UnexpectedValueException( 'Split Pay found an invalid debt-shortfall audit event.' );
		}

		$storedRefund = array_key_exists( 'related_refund_id', $row ) && null !== $row['related_refund_id'] && '' !== $row['related_refund_id']
			? ( is_numeric( $row['related_refund_id'] ) ? (int) $row['related_refund_id'] : -1 )
			: null;
		if ( ! isset( $row['dedup_key'], $row['event_type'], $row['account_id'], $row['stripe_mode'], $row['currency'], $row['amount_minor'], $row['related_order_id'], $row['related_transfer_id'] )
			|| ! hash_equals( $dedupKey, (string) $row['dedup_key'] )
			|| (string) $row['event_type'] !== 'record'
			|| ! hash_equals( $accountId, (string) $row['account_id'] )
			|| ! hash_equals( $stripeMode, (string) $row['stripe_mode'] )
			|| ! hash_equals( $currency, self::normCurrency( (string) $row['currency'] ) )
			|| ! is_numeric( $row['amount_minor'] ) || (int) $row['amount_minor'] !== $amountMinor
			|| ! is_numeric( $row['related_order_id'] ) || (int) $row['related_order_id'] !== $orderId
			|| ! hash_equals( $transferId, (string) $row['related_transfer_id'] )
			|| $storedRefund !== $refundId ) {
			throw new \UnexpectedValueException( 'Split Pay found a conflicting debt-shortfall audit event.' );
		}

		return array(
			'dedup_key'          => $dedupKey,
			'event_type'         => 'record',
			'account_id'         => $accountId,
			'stripe_mode'        => $stripeMode,
			'currency'           => $currency,
			'amount_minor'       => $amountMinor,
			'related_order_id'   => $orderId,
			'related_transfer_id'=> $transferId,
			'related_refund_id'  => $refundId,
		);
	}

	/**
	 * Return the durable audit fact for one confirmed debt recovery.
	 *
	 * This deliberately does not consult OPTION_ENABLED: turning future recovery off
	 * must not erase proof that an earlier order leg was already satisfied through
	 * debt withholding. Callers use the related transfer id to distinguish a partial
	 * recovery paired with a real Stripe transfer from a fully-withheld payout where
	 * no provider transfer exists.
	 *
	 * @return array{account_id:string,stripe_mode:string,currency:string,amount_minor:int,related_order_id:int,related_transfer_id:string}|null
	 * @since 3.8.4
	 */
	public static function confirmedRecoveryEvent( string $dedupKey ): ?array {
		if ( strpos( $dedupKey, 'rcv_debt_' ) !== 0 || ! self::hasTables() ) {
			return null;
		}

		global $wpdb;
		$events = self::eventsTable();
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is a constant table identifier.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT account_id, stripe_mode, currency, amount_minor, related_order_id, related_transfer_id
				 FROM {$events}
				 WHERE dedup_key = %s AND event_type = 'recover'
				 LIMIT 1",
				$dedupKey
			),
			ARRAY_A
		);
		if ( property_exists( $wpdb, 'last_error' ) && trim( (string) $wpdb->last_error ) !== '' ) {
			throw new \UnexpectedValueException( 'Split Pay could not read its confirmed debt-recovery audit event.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		$accountId = trim( (string) ( $row['account_id'] ?? '' ) );
		$stripeMode = trim( (string) ( $row['stripe_mode'] ?? '' ) );
		$currency = self::normCurrency( (string) ( $row['currency'] ?? '' ) );
		$amount = isset( $row['amount_minor'] ) && is_numeric( $row['amount_minor'] )
			? (int) $row['amount_minor']
			: 0;
		$orderId = isset( $row['related_order_id'] ) && is_numeric( $row['related_order_id'] )
			? (int) $row['related_order_id']
			: 0;
		if ( $accountId === '' || $stripeMode === '' || $amount < 1 || $orderId < 1 ) {
			throw new \UnexpectedValueException( 'Split Pay found an invalid confirmed debt-recovery audit event.' );
		}

		return array(
			'account_id'          => $accountId,
			'stripe_mode'         => $stripeMode,
			'currency'            => $currency,
			'amount_minor'        => $amount,
			'related_order_id'    => $orderId,
			'related_transfer_id' => trim( (string) ( $row['related_transfer_id'] ?? '' ) ),
		);
	}

	/**
	 * True when one stable transfer attempt already restored its reservation after
	 * a definitive provider failure. A duplicate delivery of that same attempt
	 * must not reserve or send again; a genuine retry advances the transfer
	 * idempotency salt and therefore receives a different operation key.
	 */
	public static function reservationWasCancelled( string $reserveDedupKey ): bool {
		if (
			strpos( $reserveDedupKey, 'rsv_' ) !== 0
			|| ! self::hasTables()
		) {
			return false;
		}
		$suffix = substr( $reserveDedupKey, 4 );
		return self::eventExists( 'cnl_' . $suffix )
			&& ! self::eventExists( 'rcv_' . $suffix );
	}

	/**
	 * Atomically reserve up to $wantMinor of a vendor's outstanding debt against an
	 * imminent transfer, reducing the balance immediately so concurrent orders cannot
	 * double-claim it. Pair EVERY non-zero return with exactly one confirmRecovery()
	 * (transfer sent) OR cancelReservation() (transfer never happened).
	 *
	 * Applies the `spp_debt_recovery_max_fraction` filter (default 1.0 = up to 100% of
	 * the transfer) so an integrator can cap how much of any single payout is withheld.
	 *
	 * @return int Amount actually reserved, 0..$wantMinor.
	 */
	public static function reserveRecovery( string $accountId, string $stripeMode, string $currency, int $wantMinor ): int {
		return self::reserveRecoveryForOperation( $accountId, $stripeMode, $currency, $wantMinor );
	}

	/**
	 * Reserve recovery under a durable operation identity and audit context.
	 *
	 * @internal
	 */
	public static function reserveRecoveryForOperation(
		string $accountId,
		string $stripeMode,
		string $currency,
		int $wantMinor,
		string $dedupKey = '',
		array $ctx = array()
	): int {
		if ( $wantMinor < 1 || $accountId === '' || ! self::hasTransactionalTables() ) {
			return 0;
		}
		$currency = self::normCurrency( $currency );

		// Cap the recoverable slice of THIS transfer (default: the whole thing).
		if ( function_exists( 'apply_filters' ) ) {
			$fraction = (float) apply_filters( 'spp_debt_recovery_max_fraction', 1.0, $accountId, $currency, $wantMinor );
			$fraction = max( 0.0, min( 1.0, $fraction ) );
			$wantMinor = (int) floor( $wantMinor * $fraction );
		}
		if ( $wantMinor < 1 ) {
			return 0;
		}

		$applied = self::withBucketLock( $accountId, $stripeMode, $currency, function () use (
			$accountId, $stripeMode, $currency, $wantMinor, $dedupKey, $ctx
		) {
			if ( $dedupKey !== '' ) {
				$existing = self::eventAmount( $dedupKey );
				if ( null !== $existing ) {
					if ( self::reservationWasCancelled( $dedupKey ) ) {
						return 0;
					}
					return max( 0, $existing );
				}
			}

			$outstanding = self::readOutstanding( $accountId, $stripeMode, $currency );
			$take        = (int) min( $outstanding, $wantMinor );
			if ( $take < 1 ) {
				return 0;
			}
			global $wpdb;
			$debt = self::debtTable();
			if ( $dedupKey !== '' && false === $wpdb->query( 'START TRANSACTION' ) ) {
				return 0;
			}
			$committed = ( $dedupKey === '' );
			try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
				$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE {$debt} SET outstanding_minor = outstanding_minor - %d, date_modified = %s
				 WHERE account_id = %s AND stripe_mode = %s AND currency = %s AND outstanding_minor >= %d",
				$take, self::now(), $accountId, $stripeMode, $currency, $take
				) );
				if ( 1 !== (int) $updated ) {
					return 0;
				}
				if ( $dedupKey !== '' ) {
					$balanceAfter = self::readOutstanding( $accountId, $stripeMode, $currency );
					if ( ! self::writeEvent(
						'reserve',
						$accountId,
						$stripeMode,
						$currency,
						$take,
						$balanceAfter,
						$dedupKey,
						isset( $ctx['order_id'] ) ? (int) $ctx['order_id'] : null,
						null,
						null,
						'Debt reserved against one idempotent transfer attempt.'
					) ) {
						return 0;
					}
					if ( false === $wpdb->query( 'COMMIT' ) ) {
						return 0;
					}
					$committed = true;
				}
				return $take;
			} catch ( \Throwable $e ) {
				return 0;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
			}
		}, true );

		return is_int( $applied ) ? $applied : 0;
	}

	/**
	 * Commit a reservation as a confirmed paydown (the transfer was sent at the reduced
	 * amount). Writes the `recover` audit event and bumps lifetime recovered. Idempotent
	 * on $dedupKey (e.g. `rcv_<transfer-idempotency-key>`), so a Stripe-deduped double
	 * delivery confirms the same recovery only once. Does NOT re-touch outstanding —
	 * reserveRecovery() already reduced it.
	 */
	public static function confirmRecovery( string $dedupKey, int $reservedMinor, array $ctx = [] ): void {
		self::confirmRecoveryChecked( $dedupKey, $reservedMinor, $ctx );
	}

	/**
	 * Confirm recovery and report whether every durable write completed.
	 *
	 * @internal
	 */
	public static function confirmRecoveryChecked( string $dedupKey, int $reservedMinor, array $ctx = [] ): bool {
		if ( $reservedMinor < 1 || ! self::hasTransactionalTables() ) {
			return false;
		}
		$accountId  = (string) ( $ctx['account_id'] ?? '' );
		$stripeMode = (string) ( $ctx['stripe_mode'] ?? '' );
		$currency   = self::normCurrency( (string) ( $ctx['currency'] ?? '' ) );
		if ( $accountId === '' ) {
			return false;
		}

		$confirmed = self::withBucketLock( $accountId, $stripeMode, $currency, function () use ( $accountId, $stripeMode, $currency, $reservedMinor, $dedupKey, $ctx ) {
			if ( self::eventExists( $dedupKey ) ) {
				return true; // already confirmed.
			}
			global $wpdb;
			$debt = self::debtTable();
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return false;
			}
			$committed = false;
			try {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
				$updated = $wpdb->query( $wpdb->prepare(
					"UPDATE {$debt} SET total_recovered_minor = total_recovered_minor + %d, date_modified = %s
					 WHERE account_id = %s AND stripe_mode = %s AND currency = %s",
					$reservedMinor, self::now(), $accountId, $stripeMode, $currency
				) );
				if ( 1 !== (int) $updated ) {
					return false;
				}
				$balanceAfter = self::readOutstanding( $accountId, $stripeMode, $currency );
				if ( ! self::writeEvent(
					'recover', $accountId, $stripeMode, $currency, $reservedMinor, $balanceAfter, $dedupKey,
					isset( $ctx['order_id'] ) ? (int) $ctx['order_id'] : null,
					isset( $ctx['transfer_id'] ) ? (string) $ctx['transfer_id'] : null,
					null,
					'Debt recovered by reducing a future transfer.'
				) ) {
					return false;
				}
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					return false;
				}
				$committed = true;
				return true;
			} catch ( \Throwable $e ) {
				return false;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
			}
		}, true );
		return true === $confirmed;
	}

	/**
	 * Restore a reservation to outstanding when the transfer was NOT sent (Stripe threw).
	 * No audit event — a reserve+cancel pair nets to zero.
	 */
	public static function cancelReservation( string $accountId, string $stripeMode, string $currency, int $reservedMinor ): void {
		self::cancelReservationChecked( $accountId, $stripeMode, $currency, $reservedMinor );
	}

	/**
	 * Restore a reservation and report whether every durable write completed.
	 *
	 * @internal
	 */
	public static function cancelReservationChecked(
		string $accountId,
		string $stripeMode,
		string $currency,
		int $reservedMinor,
		string $dedupKey = '',
		array $ctx = array()
	): bool {
		if ( $reservedMinor < 1 || $accountId === '' || ! self::hasTransactionalTables() ) {
			return false;
		}
		$currency = self::normCurrency( $currency );
		$cancelled = self::withBucketLock( $accountId, $stripeMode, $currency, function () use (
			$accountId, $stripeMode, $currency, $reservedMinor, $dedupKey, $ctx
		) {
			if ( $dedupKey !== '' && self::eventExists( $dedupKey ) ) {
				return true;
			}
			global $wpdb;
			$debt = self::debtTable();
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return false;
			}
			$committed = false;
			try {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
				$updated = $wpdb->query( $wpdb->prepare(
					"UPDATE {$debt} SET outstanding_minor = outstanding_minor + %d, date_modified = %s
					 WHERE account_id = %s AND stripe_mode = %s AND currency = %s",
					$reservedMinor, self::now(), $accountId, $stripeMode, $currency
				) );
				if ( 1 !== (int) $updated ) {
					return false;
				}
				if ( $dedupKey !== '' ) {
					$balanceAfter = self::readOutstanding( $accountId, $stripeMode, $currency );
					if ( ! self::writeEvent(
						'cancel',
						$accountId,
						$stripeMode,
						$currency,
						$reservedMinor,
						$balanceAfter,
						$dedupKey,
						isset( $ctx['order_id'] ) ? (int) $ctx['order_id'] : null,
						null,
						null,
						'Debt reservation restored after a definitive transfer failure.'
					) ) {
						return false;
					}
				}
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					return false;
				}
				$committed = true;
				return true;
			} catch ( \Throwable $e ) {
				return false;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
			}
		}, true );
		return true === $cancelled;
	}

	/**
	 * Admin write-off: zero a bucket's outstanding debt (e.g. the vendor left the
	 * platform). Ledger-only — moves NO money. Writes a `writeoff` audit event.
	 */
	public static function writeOff( string $accountId, string $stripeMode, string $currency, array $ctx = [] ): void {
		self::writeOffChecked( $accountId, $stripeMode, $currency, $ctx );
	}

	/**
	 * Write off one debt bucket and report whether the transaction committed.
	 *
	 * @internal
	 * @return bool True when the bucket was already clear or the balance and audit
	 *              event were committed atomically.
	 */
	public static function writeOffChecked( string $accountId, string $stripeMode, string $currency, array $ctx = [] ): bool {
		if ( $accountId === '' || ! self::hasTransactionalTables() ) {
			return false;
		}
		$currency = self::normCurrency( $currency );
		$written_off = self::withBucketLock( $accountId, $stripeMode, $currency, function () use ( $accountId, $stripeMode, $currency, $ctx ) {
			$outstanding = self::readOutstanding( $accountId, $stripeMode, $currency );
			if ( $outstanding < 1 ) {
				return true;
			}
			global $wpdb;
			$debt = self::debtTable();
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return false;
			}
			$committed = false;
			try {
				$now = self::now();
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
				$updated = $wpdb->query( $wpdb->prepare(
					"UPDATE {$debt} SET outstanding_minor = 0, date_modified = %s
					 WHERE account_id = %s AND stripe_mode = %s AND currency = %s
					   AND outstanding_minor = %d",
					$now, $accountId, $stripeMode, $currency, $outstanding
				) );
				if ( 1 !== (int) $updated ) {
					return false;
				}

				$dedup = 'debt_wo_' . $accountId . '_' . $stripeMode . '_' . $currency . '_' . $now;
				if ( ! self::writeEvent(
					'writeoff',
					$accountId,
					$stripeMode,
					$currency,
					$outstanding,
					0,
					$dedup,
					null,
					null,
					null,
					(string) ( $ctx['note'] ?? 'Outstanding debt written off by admin.' )
				) ) {
					return false;
				}
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					return false;
				}
				$committed = true;
				return true;
			} catch ( \Throwable $e ) {
				return false;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
			}
		} );
		return true === $written_off;
	}

	/** Current outstanding debt for one bucket, in minor units. */
	public static function outstandingFor( string $accountId, string $stripeMode, string $currency ): int {
		if ( ! self::hasTables() ) {
			return 0;
		}
		return self::readOutstanding( $accountId, $stripeMode, self::normCurrency( $currency ) );
	}

	/**
	 * All buckets that currently owe something, newest-touched first. For the admin card.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function allOutstanding(): array {
		if ( ! self::hasTables() ) {
			return [];
		}
		global $wpdb;
		$debt = self::debtTable();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
		$rows = $wpdb->get_results( "SELECT * FROM {$debt} WHERE outstanding_minor > 0 ORDER BY date_modified DESC", ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

	private static function readOutstanding( string $accountId, string $stripeMode, string $currency ): int {
		global $wpdb;
		$debt = self::debtTable();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $debt is a constant table identifier.
		$val = $wpdb->get_var( $wpdb->prepare(
			"SELECT outstanding_minor FROM {$debt} WHERE account_id = %s AND stripe_mode = %s AND currency = %s",
			$accountId, $stripeMode, $currency
		) );
		return $val === null ? 0 : (int) $val;
	}

	private static function eventExists( string $dedupKey ): bool {
		if ( $dedupKey === '' ) {
			return false;
		}
		global $wpdb;
		$events = self::eventsTable();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is a constant table identifier.
		$found = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$events} WHERE dedup_key = %s LIMIT 1", $dedupKey
		) );
		return $found !== null;
	}

	/** Return a durable operation amount, or null when the event does not exist. */
	private static function eventAmount( string $dedupKey ): ?int {
		if ( $dedupKey === '' ) {
			return null;
		}
		global $wpdb;
		$events = self::eventsTable();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is a constant table identifier.
		$found = $wpdb->get_var( $wpdb->prepare(
			"SELECT amount_minor FROM {$events} WHERE dedup_key = %s LIMIT 1", $dedupKey
		) );
		return null === $found ? null : max( 0, (int) $found );
	}

	private static function writeEvent(
		string $type, string $accountId, string $stripeMode, string $currency,
		int $amountMinor, int $balanceAfter, string $dedupKey,
		?int $orderId, ?string $transferId, ?int $refundId, string $note
	): bool {
		global $wpdb;
		$events = self::eventsTable();
		// INSERT IGNORE so a racing duplicate dedup_key can never fatal the caller.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is a constant table identifier.
		$written = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$events}
				(account_id, stripe_mode, currency, event_type, amount_minor, balance_after_minor, dedup_key, related_order_id, related_transfer_id, related_refund_id, note, date_created)
			 VALUES (%s, %s, %s, %s, %d, %d, %s, %s, %s, %s, %s, %s)",
			$accountId, $stripeMode, $currency, $type, $amountMinor, $balanceAfter, $dedupKey,
			$orderId === null ? null : (string) $orderId,
			$transferId === null ? '' : $transferId,
			$refundId === null ? null : (string) $refundId,
			$note, self::now()
		) );
		return false !== $written && $written > 0;
	}

	/**
	 * Run $fn while holding a per-bucket MySQL named lock. Returns $fn's value, or null
	 * if the lock could not be acquired (callers treat null as "did nothing" — for
	 * reserveRecovery that conservatively means deduct nothing rather than risk a
	 * double-deduction).
	 *
	 * On legacy MySQL, a second GET_LOCK would release the order/refund mutex.
	 * Money-path callers therefore run their atomic SQL while retaining that outer
	 * mutex; reserveRecovery trusts a deduction only when its guarded UPDATE affects
	 * exactly one row.
	 *
	 * @param bool $outerMoneyLockIsSufficient Whether an active money mutex may replace this lock on single-lock servers.
	 * @return mixed
	 */
	private static function withBucketLock(
		string $accountId,
		string $stripeMode,
		string $currency,
		callable $fn,
		bool $outerMoneyLockIsSufficient = false
	) {
		global $wpdb;
		$nested_lock_blocked = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_money_lock_blocks_nested_named_lock';
		if ( function_exists( $nested_lock_blocked ) && $nested_lock_blocked() ) {
			return $outerMoneyLockIsSufficient ? $fn() : null;
		}
		$platform_lock_blocked = '\BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\spp_platform_lock_blocks_another_named_lock';
		if ( function_exists( $platform_lock_blocked ) && $platform_lock_blocked() ) {
			return null;
		}
		$lock = 'spp_debt_' . md5( $accountId . '|' . $stripeMode . '|' . $currency );
		$got  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		if ( 1 !== $got ) {
			return null;
		}
		try {
			return $fn();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function now(): string {
		return function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
	}

	private static function normCurrency( string $currency ): string {
		$currency = strtolower( trim( $currency ) );
		return $currency !== '' ? $currency : 'usd';
	}

	private static function debtTable(): string {
		global $wpdb;
		return $wpdb->prefix . SPP_VENDOR_DEBT_TABLE;
	}

	private static function eventsTable(): string {
		global $wpdb;
		return $wpdb->prefix . SPP_VENDOR_DEBT_EVENTS_TABLE;
	}

	/**
	 * True once both ledger tables exist. Cached per request. Lets every public method
	 * degrade to a safe no-op during the deploy→migrate window (before migration-383
	 * has run) instead of fataling on a missing table.
	 */
	private static function hasTables(): bool {
		if ( self::$tablesExist !== null ) {
			return self::$tablesExist;
		}
		if ( ! defined( 'SPP_VENDOR_DEBT_TABLE' ) || ! defined( 'SPP_VENDOR_DEBT_EVENTS_TABLE' ) ) {
			return self::$tablesExist = false;
		}
		global $wpdb;
		$debt   = self::debtTable();
		$events = self::eventsTable();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table identifiers, no user input.
		$haveDebt   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $debt ) ) === $debt;
		$haveEvents = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $events ) ) === $events;
		return self::$tablesExist = ( $haveDebt && $haveEvents );
	}

	/**
	 * Both balance and event writes must participate in the same transaction.
	 * Fail closed on legacy/non-transactional table engines rather than claiming
	 * a rollback that MyISAM cannot provide.
	 */
	private static function hasTransactionalTables(): bool {
		if ( self::$transactionalTables !== null ) {
			return self::$transactionalTables;
		}
		if (
			! function_exists( 'get_option' )
			|| '1.1' !== get_option( 'bsd_split_pay_383_vendor_debt_ledger', false )
		) {
			return self::$transactionalTables = false;
		}
		if ( ! self::hasTables() ) {
			return self::$transactionalTables = false;
		}
		global $wpdb;
		foreach ( [ self::debtTable(), self::eventsTable() ] as $table ) {
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES
					 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
					$table
				)
			);
			if ( ! in_array( strtolower( (string) $engine ), [ 'innodb', 'xtradb' ], true ) ) {
				return self::$transactionalTables = false;
			}
		}
		return self::$transactionalTables = true;
	}

	/** Test seam: reset the per-request table-existence cache. */
	public static function resetTableCache(): void {
		self::$tablesExist         = null;
		self::$transactionalTables = null;
	}
}
