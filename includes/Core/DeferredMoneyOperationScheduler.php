<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Durable, secret-free replay queue for incomplete idempotent money operations.
 *
 * Only scalar identifiers, normalized amounts, and internal completion-marker
 * names enter Action Scheduler/WP-Cron. Keys, provider objects, account ids,
 * customer data, and raw error messages are never serialized.
 */
final class DeferredMoneyOperationScheduler {

	public const HOOK = 'spp_internal_retry_deferred_money_operation';
	private const GROUP_PREFIX = 'spp-';
	private const MAX_ATTEMPTS = 12;

	/** @var array<string,mixed>|null */
	private static ?array $currentPayload = null;

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'dispatch' ], 10, 1 );
	}

	/**
	 * Normalize a caller payload to the only fields allowed in the durable queue.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>|null
	 */
	public static function normalizePayload( array $payload ): ?array {
		$allowedKeys = [
			'v',
			'integration',
			'kind',
			'order_id',
			'refund_id',
			'refund_total',
			'order_total',
			'automatic',
			'retry_initialized',
			'retry_attempt',
			'retry_auto_attempt',
			'attempt',
			'completion_meta',
			'operation_id',
		];
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowedKeys, true ) ) {
				return null;
			}
		}

		if (
			( isset( $payload['v'] ) && ( ! is_int( $payload['v'] ) || 1 !== $payload['v'] ) )
			|| ! self::isScalarIdentifier( $payload['integration'] ?? null )
			|| ! self::isScalarIdentifier( $payload['kind'] ?? null )
			|| ! self::isNonNegativeInteger( $payload['order_id'] ?? null )
			|| ( isset( $payload['refund_id'] ) && ! self::isNonNegativeInteger( $payload['refund_id'] ) )
			|| ( isset( $payload['attempt'] ) && ! self::isNonNegativeInteger( $payload['attempt'] ) )
			|| ( isset( $payload['automatic'] ) && ! self::isBooleanFlag( $payload['automatic'] ) )
			|| ( isset( $payload['retry_initialized'] ) && ! self::isBooleanFlag( $payload['retry_initialized'] ) )
			|| ( isset( $payload['retry_attempt'] ) && ! self::isNonNegativeInteger( $payload['retry_attempt'] ) )
			|| ( isset( $payload['retry_auto_attempt'] ) && ! self::isNonNegativeInteger( $payload['retry_auto_attempt'] ) )
		) {
			return null;
		}

		$integration = trim( (string) $payload['integration'] );
		$kind        = trim( (string) $payload['kind'] );
		$orderId     = (int) $payload['order_id'];
		if (
			! in_array( $integration, [ 'woocommerce', 'fluentcart' ], true )
			|| ! in_array( $kind, [ 'transfer', 'retry', 'refund', 'engine_refund' ], true )
			|| $orderId <= 0
		) {
			return null;
		}

		$refundId = isset( $payload['refund_id'] ) ? (int) $payload['refund_id'] : 0;
		if ( 'refund' === $kind && ( 'woocommerce' !== $integration || $refundId <= 0 ) ) {
			return null;
		}

		$refundTotal = self::normalizeAmount( $payload['refund_total'] ?? '' );
		$orderTotal  = self::normalizeAmount( $payload['order_total'] ?? '' );
		if ( 'engine_refund' === $kind && ( '' === $refundTotal || '' === $orderTotal ) ) {
			return null;
		}

		$completionMeta = [];
		if ( isset( $payload['completion_meta'] ) ) {
			if ( ! is_array( $payload['completion_meta'] ) ) {
				return null;
			}
			foreach ( $payload['completion_meta'] as $key ) {
				if ( ! is_string( $key ) ) {
					return null;
				}
				$key = trim( $key );
				if ( 1 !== preg_match( '/^_?spp_[A-Za-z0-9_]{1,180}$/', $key ) ) {
					return null;
				}
				$completionMeta[] = $key;
			}
		}
		$completionMeta = array_values( array_unique( $completionMeta ) );
		sort( $completionMeta, SORT_STRING );

		$attempt = isset( $payload['attempt'] ) ? (int) $payload['attempt'] : 0;
		if ( $attempt > self::MAX_ATTEMPTS ) {
			return null;
		}

		$retryAttempt     = isset( $payload['retry_attempt'] ) ? (int) $payload['retry_attempt'] : 0;
		$retryAutoAttempt = isset( $payload['retry_auto_attempt'] ) ? (int) $payload['retry_auto_attempt'] : 0;
		if ( $retryAttempt > 1000000 || $retryAutoAttempt > 1000000 ) {
			return null;
		}
		if ( 'retry' !== $kind && ( $retryAttempt > 0 || $retryAutoAttempt > 0 ) ) {
			return null;
		}
		// A durable Woo transfer journal may need to resume the original a1
		// generation. Zero still means "not reserved"; every positive generation
		// is exact replay state and must be preserved without forced rotation.
		if ( $retryAutoAttempt > 0 && empty( $payload['automatic'] ) ) {
			return null;
		}

		$operationId = '';
		if ( isset( $payload['operation_id'] ) ) {
			if ( ! self::isScalarIdentifier( $payload['operation_id'] ) ) {
				return null;
			}
			$operationId = trim( (string) $payload['operation_id'] );
			if ( 1 !== preg_match( '/^[A-Za-z0-9:_-]{1,128}$/', $operationId ) ) {
				return null;
			}
		}
		if ( '' === $operationId ) {
			$operationId = 'spp_' . hash(
				'sha256',
				implode(
					'|',
					[
						$integration,
						$kind,
						(string) $orderId,
						(string) $refundId,
						$refundTotal,
						$orderTotal,
						empty( $payload['retry_initialized'] ) ? '0' : '1',
						(string) $retryAttempt,
						(string) $retryAutoAttempt,
						implode( ',', $completionMeta ),
					]
				)
			);
		}

		return [
			'v'               => 1,
			'integration'     => $integration,
			'kind'            => $kind,
			'order_id'        => $orderId,
			'refund_id'       => $refundId,
			'refund_total'    => $refundTotal,
			'order_total'     => $orderTotal,
			'automatic'       => empty( $payload['automatic'] ) ? 0 : 1,
			'retry_initialized' => empty( $payload['retry_initialized'] ) ? 0 : 1,
			'retry_attempt'   => $retryAttempt,
			'retry_auto_attempt' => $retryAutoAttempt,
			'attempt'         => $attempt,
			'completion_meta' => $completionMeta,
			'operation_id'    => $operationId,
		];
	}

	/**
	 * Enqueue the next bounded attempt.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function enqueue( array $payload ): bool {
		$normalized = self::normalizePayload( $payload );
		if ( null === $normalized ) {
			return false;
		}

		$attempt = max( 1, (int) $normalized['attempt'] );
		if (
			null !== self::$currentPayload
			&& self::sameOperation( self::$currentPayload, $normalized )
		) {
			$attempt = max( $attempt, (int) self::$currentPayload['attempt'] + 1 );
		}
		if ( $attempt > self::MAX_ATTEMPTS ) {
			return false;
		}
		$normalized['attempt'] = $attempt;

		$delay = min( 300, 15 * ( 2 ** min( 5, $attempt - 1 ) ) );
		$args  = [ $normalized ];
		$when  = time() + $delay;
		$group = self::actionGroup( $normalized );

		if ( function_exists( 'as_schedule_single_action' ) ) {
			if (
				function_exists( 'as_has_scheduled_action' )
				&& as_has_scheduled_action( self::HOOK, $args, $group )
			) {
				return true;
			}
			$actionId = as_schedule_single_action(
				$when,
				self::HOOK,
				$args,
				$group,
				true
			);
			if ( is_int( $actionId ) && $actionId > 0 ) {
				return true;
			}
		}

		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		if (
			function_exists( 'wp_next_scheduled' )
			&& false !== wp_next_scheduled( self::HOOK, $args )
		) {
			return true;
		}
		return false !== wp_schedule_single_event( $when, self::HOOK, $args );
	}

	/**
	 * Action Scheduler/WP-Cron callback.
	 *
	 * @param mixed $payload
	 */
	public static function dispatch( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}
		$normalized = self::normalizePayload( $payload );
		if (
			null === $normalized
			|| (int) $normalized['attempt'] < 1
			|| (int) $normalized['attempt'] > self::MAX_ATTEMPTS
		) {
			return;
		}

		self::$currentPayload = $normalized;
		$integration         = null;
		try {
			$integration = IntegrationRegistry::getInstance()->getById(
				(string) $normalized['integration']
			);
			if (
				null === $integration
				|| ! method_exists( $integration, 'retryDeferredMoneyOperation' )
			) {
				throw new \RuntimeException( 'Split Pay deferred money integration is unavailable.' );
			}
			$integration->retryDeferredMoneyOperation( $normalized );
		} catch ( DeferredMoneyOperationException $exception ) {
			// One-off Action Scheduler and WP-Cron jobs are consumed even when
			// their callback throws. Only the dedicated pre-money/incomplete
			// signal may schedule N+1; unknown exceptions stay failed for manual
			// review because blindly replaying an ambiguous provider outcome can
			// duplicate a money movement.
			$queued = false;
			try {
				$queued = self::enqueue( $normalized );
			} catch ( \Throwable $schedulingException ) {
				// The original failure remains the actionable cause. A failed
				// enqueue is still visible as a failed scheduler action.
			}
			if (
				! $queued
				&& is_object( $integration )
				&& method_exists( $integration, 'onDeferredMoneyOperationExhausted' )
			) {
				try {
					$integration->onDeferredMoneyOperationExhausted( $normalized );
				} catch ( \Throwable $noticeException ) {
					// Preserve the original money-operation failure. The failed
					// scheduler action remains visible even if its integration
					// cannot persist the additional order-level recovery note.
				}
			}
			throw $exception;
		} finally {
			self::$currentPayload = null;
		}
	}

	/**
	 * Action Scheduler's unique flag is scoped by hook + group, not arguments.
	 * Give each operation attempt its own deterministic group so exact duplicates
	 * collapse while unrelated operations and a running attempt's N+1 can coexist.
	 *
	 * @param array<string,mixed> $payload Normalized payload.
	 */
	private static function actionGroup( array $payload ): string {
		return self::GROUP_PREFIX . substr(
			hash(
				'sha256',
				(string) $payload['operation_id'] . '|' . (string) $payload['attempt']
			),
			0,
			24
		);
	}

	/**
	 * @param mixed $value
	 */
	private static function normalizeAmount( $value ): string {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) ) {
			return '';
		}
		if ( ! is_numeric( $value ) ) {
			return '';
		}
		$amount = (float) $value;
		if ( ! is_finite( $amount ) || $amount <= 0 ) {
			return '';
		}
		return rtrim( rtrim( number_format( $amount, 8, '.', '' ), '0' ), '.' );
	}

	/**
	 * @param mixed $value
	 */
	private static function isScalarIdentifier( $value ): bool {
		return is_string( $value ) || is_int( $value );
	}

	/**
	 * @param mixed $value
	 */
	private static function isNonNegativeInteger( $value ): bool {
		if ( is_int( $value ) ) {
			return $value >= 0;
		}
		return is_string( $value )
			&& 1 === preg_match( '/^(?:0|[1-9][0-9]*)$/', $value );
	}

	/**
	 * @param mixed $value
	 */
	private static function isBooleanFlag( $value ): bool {
		return in_array( $value, [ 0, 1, '0', '1', false, true ], true );
	}

	/**
	 * @param array<string,mixed> $left
	 * @param array<string,mixed> $right
	 */
	private static function sameOperation( array $left, array $right ): bool {
		unset( $left['attempt'], $right['attempt'] );
		return $left === $right;
	}
}
