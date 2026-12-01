<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An idempotent money operation that did not complete and remains retryable.
 *
 * Callers may safely enqueue the same operation when a lock/key race prevented
 * provider work or when at least one refund reversal failed. Every replay keeps
 * the operation's original provider idempotency identity.
 */
final class DeferredMoneyOperationException extends \RuntimeException {}
