<?php

namespace SplitPay\Core;

use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\PaymentIntent;
use Stripe\StripeClient;
use Stripe\Transfer;
use Stripe\TransferReversal;
use Stripe\Account;
use Stripe\Exception\ApiErrorException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StripeService {
	/** Maximum fully-validated pages for a bounded Transfer inventory. */
	private const TRANSFER_INVENTORY_PAGE_LIMIT = 1000;

	/**
	 * Sentinel returned by createTransfer()/createTransferReversal() when Stripe
	 * reports the idempotency key is already in use by a concurrent in-flight
	 * request (`idempotency_key_in_use`). The provider outcome and object id are
	 * still unknown at that point. Callers must therefore preserve the exact
	 * request identity and retry/reconcile it; this sentinel is never proof of a
	 * successful money movement. 3.7.5 (sc-DUP-XFER), corrected in 3.8.4.
	 */
	public const IDEMPOTENT_REPLAY_FLAG = 'spp_idempotent_replay';

	private string $secretKey;
	private StripeClient $client;
	/** @var array<string,string> Metadata for the current journaled reversal call. */
	private array $reversalMetadataContext = array();

	public function __construct( string $secretKey ) {
		$this->secretKey = $secretKey;
		// 3.7.5 (hardening): Stripe-recommended automatic retries on transient
		// network/5xx errors. Safe ONLY because every money-moving call below now
		// carries a deterministic idempotency key, so an SDK retry can never
		// double-create.
		//
		// CONFIGURED PER-CLIENT, NOT GLOBALLY. The earlier shape called
		// \Stripe\Stripe::setMaxNetworkRetries()/setApiVersion() — process-global
		// statics that would silently change retry + API-version behaviour for
		// EVERY other plugin sharing stripe-php in the same WP request (the official
		// WooCommerce Stripe gateway, other Stripe plugins). Passing the config to
		// THIS StripeClient instead scopes it to SPP's own calls. `stripe_version`
		// already defaults per-client to the bundled SDK's pinned version
		// (\Stripe\Util\ApiVersion::CURRENT), so we don't need to set it — that
		// default alone prevents account-default-version drift for our requests.
		//
		// 3.7.5 (sc-SDK-COLLISION, found on Cloudways staging): `max_network_retries`
		// is a VALID StripeClient config key only on newer stripe-php (we bundle
		// 19.4.0, which accepts it). But WordPress loads ONE \Stripe\StripeClient per
		// request and the FIRST plugin to register the class wins — on a site that also
		// runs an older Stripe plugin (e.g. Payment Plugins' woo-stripe-payment bundles
		// stripe-php 13.18.0), THAT older class is what `new StripeClient()` constructs,
		// and 13.x's BaseStripeClient::DEFAULT_CONFIG does NOT include
		// `max_network_retries` — so passing it throws
		// `InvalidArgumentException: Found unknown key(s) in configuration array:
		// 'max_network_retries'` and EVERY SPP transfer fatals. We therefore only pass
		// the key when the actually-loaded SDK supports it; otherwise we construct
		// without it (retries default to 0 — the deterministic idempotency keys keep
		// every money call exactly-once-safe regardless of retry count). We never fall
		// back to the global setMaxNetworkRetries() static (that would re-introduce the
		// cross-plugin mutation the per-client config was added to avoid).
		$this->client = new StripeClient( self::buildClientConfig( $this->secretKey ) );
	}

	/**
	 * The secret key this service was constructed with. Exists so consumers that
	 * only hold the service (not the gateway) can resolve the key's MODE — e.g.
	 * TransferEngine::processRefund() scoping debt-ledger buckets to test/live.
	 * Read-only; never echo or log the returned value.
	 */
	public function getSecretKey(): string {
		return $this->secretKey;
	}

	/**
	 * Build the StripeClient config array for the ACTUALLY-LOADED stripe-php version.
	 * Always includes api_key; includes max_network_retries only when the loaded
	 * SDK's StripeClient accepts it as a config key (see sc-SDK-COLLISION note in
	 * __construct). Static + side-effect-free so it is unit-testable.
	 *
	 * @return array<string,mixed>
	 */
	public static function buildClientConfig( string $secretKey ): array {
		$config = [ 'api_key' => $secretKey ];
		if ( self::supportsPerClientMaxRetries() ) {
			$config['max_network_retries'] = 2;
		}
		return $config;
	}

	/**
	 * True when the loaded stripe-php's StripeClient accepts `max_network_retries`
	 * as a constructor config key. Detected from BaseStripeClient::DEFAULT_CONFIG
	 * (the authoritative allow-list the SDK validates incoming config against).
	 * Falls back to false (the safe choice — omit the key) if that constant can't
	 * be read on an unexpected SDK shape.
	 */
	private static function supportsPerClientMaxRetries(): bool {
		if ( ! class_exists( '\\Stripe\\BaseStripeClient' ) ) {
			// Pre-StripeClient SDKs (stripe-php < 7) have no per-client config at all.
			return false;
		}
		if ( ! defined( '\\Stripe\\BaseStripeClient::DEFAULT_CONFIG' ) ) {
			return false;
		}
		$default = \Stripe\BaseStripeClient::DEFAULT_CONFIG;
		// Defensive: PHPStan narrows DEFAULT_CONFIG to array from the bundled SDK's
		// stub, but the whole point of this probe is that a DIFFERENT stripe-php
		// version may win the per-request autoload at runtime (the Cloudways
		// staging collision, sc-SDK-COLLISION). The is_array() guard stays so a
		// malformed/older constant shape degrades to "unsupported" rather than fatals.
		// @phpstan-ignore-next-line -- defensive: constant shape is SDK-version-dependent at runtime.
		return is_array( $default ) && array_key_exists( 'max_network_retries', $default );
	}

	public function createTransfer(
		int $amount,
		string $currency,
		string $sourceTransaction,
		string $destination,
		string $description = '',
		array $metadata = [],
		string $idempotencyKey = ''
	): Transfer {
		$params = [
			'amount'             => $amount,
			'currency'           => $currency,
			'source_transaction' => $sourceTransaction,
			'destination'        => $destination,
		];

		if ( $description !== '' ) {
			$params['description'] = $description;
		}

		// 3.8.0 — stamp a definitive Split Pay identifier on EVERY transfer this
		// plugin creates. createTransfer() is the single chokepoint for both the
		// WooCommerce and FluentCart transfer paths, so this guarantees 100%
		// coverage and lets SPP's own transfers be recognised with certainty (WCFM
		// payout reconciliation / coexistence, Stripe-side reporting) instead of
		// via a metadata heuristic. It does NOT touch the idempotency key (composed
		// separately and salted per attempt), so exactly-once semantics are
		// unchanged: ambiguous outcomes replay the exact pending key, while a fresh
		// key is allocated only after a definitive failure has been proven.
		$metadata['split_pay'] = '1';
		$params['metadata']    = $metadata;

		$opts = [];
		if ( $idempotencyKey !== '' ) {
			$opts['idempotency_key'] = $idempotencyKey;
		}

		try {
			return $this->client->transfers->create( $params, $opts );
		} catch ( ApiErrorException $e ) {
			// 3.7.5 (sc-DUP-XFER / YA-8): a concurrent same-key request is still
			// in flight, so Stripe returns `idempotency_key_in_use`. The outcome and
			// real transfer id are unknown here. Return an explicit sentinel so the
			// caller preserves the exact key and reconciles/replays it; the sentinel
			// must never be logged, hooked, or counted as successful/completed.
			if ( self::isIdempotencyKeyInUse( $e ) ) {
				return Transfer::constructFrom( [
					'id'                          => '',
					'amount'                      => $amount,
					'destination'                 => $destination,
					self::IDEMPOTENT_REPLAY_FLAG  => true,
				] );
			}
			throw $e;
		}
	}

	public function createTransferReversal( string $transferId, ?int $amount = null, string $idempotencyKey = '' ): TransferReversal {
		$params = [];

		if ( $amount !== null ) {
			$params['amount'] = $amount;
		}
		if ( ! empty( $this->reversalMetadataContext ) ) {
			$params['metadata'] = $this->reversalMetadataContext;
		}

		$opts = [];
		if ( $idempotencyKey !== '' ) {
			$opts['idempotency_key'] = $idempotencyKey;
		}

		try {
			return $this->client->transfers->createReversal( $transferId, $params, $opts );
		} catch ( ApiErrorException $e ) {
			// 3.7.5 (sc-DUP-REFUND): a concurrent same-key reversal is in flight.
			// The provider outcome and reversal id are still unknown. Return an
			// explicit sentinel so callers preserve the exact operation and reconcile;
			// it must never count toward reversal completion or debt resolution.
			if ( self::isIdempotencyKeyInUse( $e ) ) {
				return TransferReversal::constructFrom( [
					'id'                          => '',
					'transfer'                    => $transferId,
					'amount'                      => $amount ?? 0,
					self::IDEMPOTENT_REPLAY_FLAG  => true,
				] );
			}
			throw $e;
		}
	}

	/**
	 * Create a reversal carrying the durable operation metadata needed for exact
	 * provider reconciliation. This is intentionally a new method instead of a
	 * fourth argument on createTransferReversal(): existing subclasses and test
	 * doubles with the shipped three-argument override remain signature-compatible.
	 * The virtual call below still reaches such overrides.
	 *
	 * @param array<string,string> $metadata Provider reconciliation metadata.
	 */
	public function createTransferReversalForOperation(
		string $transferId,
		?int $amount,
		string $idempotencyKey,
		array $metadata
	): TransferReversal {
		$previous = $this->reversalMetadataContext;
		$this->reversalMetadataContext = $metadata;
		try {
			return $this->createTransferReversal( $transferId, $amount, $idempotencyKey );
		} finally {
			$this->reversalMetadataContext = $previous;
		}
	}

	/**
	 * Return every exact journaled reversal for one provider operation. The nested
	 * reversal list is manually paged and completeness is mandatory; null means the
	 * caller must not rotate or write a new idempotency key.
	 *
	 * @return string[]|null Unique exact reversal ids, or null when incomplete.
	 */
	public function findExactTransferReversals(
		string $transferId,
		int $amount,
		string $currency,
		int $orderId,
		string $integration,
		string $operationId,
		string $amountMode,
		string $refundIdentityHash = ''
	): ?array {
		$transferId  = trim( $transferId );
		$currency    = strtolower( trim( $currency ) );
		$integration = strtolower( trim( $integration ) );
		$operationId = trim( $operationId );
		$amountMode  = trim( $amountMode );
		$refundIdentityHash = trim( $refundIdentityHash );
		if (
			strpos( $transferId, 'tr_' ) !== 0
			|| $amount < 1
			|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
			|| $orderId < 1
			|| ! in_array( $integration, array( 'woocommerce', 'fluentcart' ), true )
				|| preg_match( '/^spp_rev_[a-f0-9]{48}$/D', $operationId ) !== 1
				|| ! in_array( $amountMode, array( 'explicit', 'omitted' ), true )
				|| ( $refundIdentityHash !== '' && preg_match( '/^[a-f0-9]{64}$/D', $refundIdentityHash ) !== 1 )
			) {
			return null;
		}

		$params      = array( 'limit' => 100 );
		$matches     = array();
		$seenCursors = array();
		$scanned     = 0;
		try {
			do {
				$collection = $this->client->transfers->allReversals( $transferId, $params );
					if ( ! ( $collection instanceof \Stripe\Collection ) ) {
						return null;
					}
					$data = $collection->data ?? null;
					if ( ! is_array( $data ) || ! isset( $collection->has_more ) || ! is_bool( $collection->has_more ) ) {
						return null;
					}

					foreach ( $data as $reversal ) {
						if ( ++$scanned > 1000 ) {
							return null;
						}
						$identity = self::strictTransferReversalObject( $reversal );
						if ( null === $identity || ! hash_equals( $transferId, $identity['transfer'] ) ) {
							return null;
						}
						if (
							$identity['amount'] === $amount
							&& $identity['currency'] === $currency
							&& self::strictMetadataValue( $identity['metadata'], 'split_pay' ) === '1'
							&& self::strictMetadataValue( $identity['metadata'], 'spp_integration' ) === $integration
							&& self::strictMetadataValue( $identity['metadata'], 'spp_order_id' ) === (string) $orderId
							&& self::strictMetadataValue( $identity['metadata'], 'spp_operation_id' ) === $operationId
							&& self::strictMetadataValue( $identity['metadata'], 'spp_reversal_amount_mode' ) === $amountMode
							&& ( $refundIdentityHash === ''
								|| self::strictMetadataValue( $identity['metadata'], 'spp_refund_identity' ) === $refundIdentityHash )
						) {
							if ( isset( $matches[ $identity['id'] ] ) ) {
								return null;
							}
							$matches[ $identity['id'] ] = true;
					}
				}

				if ( ! $collection->has_more ) {
					break;
				}
				if ( empty( $data ) || $scanned >= 1000 ) {
					return null;
				}
				$last = end( $data );
					$lastIdentity = self::strictTransferReversalObject( $last );
					if ( null === $lastIdentity ) {
						return null;
					}
					$cursor = $lastIdentity['id'];
					if ( isset( $seenCursors[ $cursor ] ) ) {
					return null;
				}
				$seenCursors[ $cursor ] = true;
				$params['starting_after'] = $cursor;
			} while ( true );

			$ids = array_keys( $matches );
			sort( $ids, SORT_STRING );
			return $ids;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Read one transfer reversal used as exact provider proof. */
	public function retrieveTransferReversalForProof( string $transferId, string $reversalId ): TransferReversal {
		return $this->client->transfers->retrieveReversal( $transferId, $reversalId, array() );
	}

	/** Read one parent transfer used as exact reversal proof. */
	public function retrieveTransferForProof( string $transferId ): Transfer {
		return $this->client->transfers->retrieve( $transferId, array() );
	}

	/**
	 * Read the documented Transfer::source_transaction union without relying on
	 * StripeObject string coercion. A null/empty value is a legitimate
	 * available-balance transfer and is returned as an empty string so inventory
	 * callers can skip it. Any other malformed shape returns null and must make a
	 * money inventory incomplete rather than looking like an unrelated transfer.
	 *
	 * @param mixed $sourceTransaction Charge id string, expanded Charge, or null.
	 */
	public static function transferSourceTransactionId( $sourceTransaction ): ?string {
		if ( $sourceTransaction === null || $sourceTransaction === '' ) {
			return '';
		}
		if ( is_string( $sourceTransaction ) ) {
			$sourceTransaction = trim( $sourceTransaction );
			return self::isRealOpaqueId( $sourceTransaction, 'ch' ) ? $sourceTransaction : null;
		}
		if ( ! ( $sourceTransaction instanceof Charge ) ) {
			return null;
		}
		$id = isset( $sourceTransaction->id ) && is_string( $sourceTransaction->id )
			? trim( $sourceTransaction->id )
			: '';
		return self::isRealOpaqueId( $id, 'ch' ) ? $id : null;
	}

	/** Strictly read Transfer::destination (account id or expanded Account). */
	public static function transferDestinationAccountId( $destination ): ?string {
		if ( is_string( $destination ) ) {
			$destination = trim( $destination );
			return self::isRealOpaqueId( $destination, 'acct' ) ? $destination : null;
		}
		if ( ! ( $destination instanceof Account ) ) {
			return null;
		}
		$id = isset( $destination->id ) && is_string( $destination->id )
			? trim( $destination->id )
			: '';
		return self::isRealOpaqueId( $id, 'acct' ) ? $id : null;
	}

	/** Strictly read TransferReversal::transfer (transfer id or expanded Transfer). */
	public static function reversalParentTransferId( $transfer ): ?string {
		if ( is_string( $transfer ) ) {
			$transfer = trim( $transfer );
			return self::isRealOpaqueId( $transfer, 'tr' ) ? $transfer : null;
		}
		if ( ! ( $transfer instanceof Transfer ) ) {
			return null;
		}
		$id = isset( $transfer->id ) && is_string( $transfer->id ) ? trim( $transfer->id ) : '';
		return self::isRealOpaqueId( $id, 'tr' ) ? $id : null;
	}

	/**
	 * Normalize the exact Stripe 19.x Transfer shape used as money proof.
	 * Numeric strings and generic look-alike objects are deliberately rejected.
	 *
	 * @param mixed $transfer Candidate Stripe object.
	 * @return array{id:string,amount:int,currency:string,created:int,source_transaction:string,destination:string,metadata:mixed}|null
	 */
	public static function strictTransferObject( $transfer ): ?array {
		if ( ! ( $transfer instanceof Transfer ) ) {
			return null;
		}
		$id = isset( $transfer->id ) && is_string( $transfer->id ) ? trim( $transfer->id ) : '';
		$amount = isset( $transfer->amount ) && is_int( $transfer->amount ) ? $transfer->amount : 0;
		$currency = isset( $transfer->currency ) && is_string( $transfer->currency )
			? strtolower( trim( $transfer->currency ) )
			: '';
		$created = isset( $transfer->created ) && is_int( $transfer->created ) ? $transfer->created : 0;
		$source = self::transferSourceTransactionId( $transfer->source_transaction ?? null );
		$destination = self::transferDestinationAccountId( $transfer->destination ?? null );
		if (
			! self::isRealOpaqueId( $id, 'tr' )
			|| $amount < 1
			|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
			|| $created < 1
			|| $source === null
			|| $destination === null
		) {
			return null;
		}
		return array(
			'id'                 => $id,
			'amount'             => $amount,
			'currency'           => $currency,
			'created'            => $created,
			'source_transaction' => $source,
			'destination'        => $destination,
			'metadata'           => $transfer->metadata ?? null,
		);
	}

	/**
	 * Normalize the exact Stripe 19.x TransferReversal shape used as money proof.
	 * Generic look-alike objects and numeric strings are rejected.
	 *
	 * @param mixed $reversal Candidate Stripe object.
	 * @return array{id:string,transfer:string,amount:int,currency:string,created:int,metadata:mixed}|null
	 */
	public static function strictTransferReversalObject( $reversal ): ?array {
		if ( ! ( $reversal instanceof TransferReversal ) ) {
			return null;
		}
		$id = isset( $reversal->id ) && is_string( $reversal->id ) ? trim( $reversal->id ) : '';
		$parent = self::reversalParentTransferId( $reversal->transfer ?? null );
		$amount = isset( $reversal->amount ) && is_int( $reversal->amount ) ? $reversal->amount : 0;
		$currency = isset( $reversal->currency ) && is_string( $reversal->currency )
			? strtolower( trim( $reversal->currency ) )
			: '';
		$created = isset( $reversal->created ) && is_int( $reversal->created ) ? $reversal->created : 0;
		if ( ! self::isRealOpaqueId( $id, 'trr' ) || null === $parent || $parent === ''
			|| $amount < 1 || preg_match( '/^[a-z]{3}$/D', $currency ) !== 1 || $created < 1 ) {
			return null;
		}
		$metadata = $reversal->metadata ?? null;
		if ( ! is_array( $metadata ) && ! ( $metadata instanceof \Stripe\StripeObject ) ) {
			return null;
		}
		return array(
			'id'       => $id,
			'transfer' => $parent,
			'amount'   => $amount,
			'currency' => $currency,
			'created'  => $created,
			'metadata' => $metadata,
		);
	}

	/** A mandatory Stripe metadata value must exist as a non-empty string. */
	public static function strictMetadataValue( $metadata, string $key ): ?string {
		if ( is_array( $metadata ) ) {
			if ( ! array_key_exists( $key, $metadata ) || ! is_string( $metadata[ $key ] ) ) {
				return null;
			}
			$value = trim( $metadata[ $key ] );
			return $value === '' ? null : $value;
		}
		if ( $metadata instanceof \Stripe\StripeObject ) {
			if ( ! isset( $metadata->{$key} ) || ! is_string( $metadata->{$key} ) ) {
				return null;
			}
			$value = trim( $metadata->{$key} );
			return $value === '' ? null : $value;
		}
		return null;
	}

	/** True when a metadata container explicitly contains a key of any type. */
	private static function metadataHasKey( $metadata, string $key ): bool {
		if ( is_array( $metadata ) ) {
			return array_key_exists( $key, $metadata );
		}
		if ( $metadata instanceof \Stripe\StripeObject ) {
			return isset( $metadata->{$key} );
		}
		return false;
	}

	/** Require an exact provider resource prefix; Stripe Charge ids may use ch_ or py_. */
	private static function isRealOpaqueId( string $id, string $prefix ): bool {
		if ( $prefix === 'ch' ) {
			return preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $id ) === 1;
		}
		return preg_match( '/^' . preg_quote( $prefix, '/' ) . '_[A-Za-z0-9]+$/D', $id ) === 1;
	}

	/**
	 * Strictly read a Stripe expandable resource union (id string, expanded
	 * object->id, or null). Empty is returned only for a legitimate absent value;
	 * arrays, scalars, and expanded objects without a usable string id are
	 * malformed and return null.
	 *
	 * @param mixed $resource Stripe expandable resource value.
	 */
	public static function expandableResourceId( $resource ): ?string {
		if ( $resource === null || $resource === '' ) {
			return '';
		}
		if ( is_string( $resource ) ) {
			$resource = trim( $resource );
			return $resource === '' ? '' : $resource;
		}
		if ( is_object( $resource ) && isset( $resource->id ) && is_string( $resource->id ) ) {
			$id = trim( $resource->id );
			return $id === '' ? null : $id;
		}
		return null;
	}

	/**
	 * Return the exact amount that Stripe still permits this transfer to reverse.
	 *
	 * Distinct partial refunds can independently round up by one minor unit. The
	 * provider's `amount_reversed` is the authoritative cumulative counter, so
	 * callers cap each new partial reversal to the money that actually remains.
	 * A malformed provider response throws and leaves the refund retryable instead
	 * of guessing at a money amount.
	 *
	 * @since 3.8.4
	 */
	public function transferReversalState( string $transferId ): array {
		$transferId = trim( $transferId );
		if ( ! self::isRealOpaqueId( $transferId, 'tr' ) ) {
			throw new \InvalidArgumentException( 'A valid Stripe transfer ID is required.' );
		}

		$transfer = $this->client->transfers->retrieve( $transferId, array() );
		$identity = self::strictTransferObject( $transfer );
		$reversed = isset( $transfer->amount_reversed ) && is_int( $transfer->amount_reversed )
			? $transfer->amount_reversed
			: -1;
		if ( null === $identity || ! hash_equals( $transferId, $identity['id'] )
			|| $reversed < 0 || $reversed > $identity['amount'] ) {
			throw new \UnexpectedValueException( 'Stripe returned an invalid transfer reversal balance.' );
		}

		return array(
			'id'              => $identity['id'],
			'amount'          => $identity['amount'],
			'amount_reversed' => $reversed,
			'remaining'       => $identity['amount'] - $reversed,
			'currency'        => $identity['currency'],
			'destination'     => $identity['destination'],
			'source_transaction' => $identity['source_transaction'],
		);
	}

	/**
	 * True when a Stripe API exception is the `idempotency_key_in_use` error
	 * (HTTP 409) — a concurrent request is still creating the same object under
	 * this idempotency key. Checks the structured error code first, then falls
	 * back to a message match for SDK builds that don't populate the code.
	 *
	 * @since 3.7.5
	 */
	private static function isIdempotencyKeyInUse( ApiErrorException $e ): bool {
		$code = method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '';
		if ( $code === '' ) {
			$err = method_exists( $e, 'getError' ) ? $e->getError() : null;
			if ( $err && isset( $err->code ) ) {
				$code = (string) $err->code;
			}
		}
		if ( $code === 'idempotency_key_in_use' ) {
			return true;
		}
		return stripos( $e->getMessage(), 'idempotent' ) !== false
			&& stripos( $e->getMessage(), 'in-progress' ) !== false;
	}

	/**
	 * The connected account's AVAILABLE balance in one currency, in Stripe minor units.
	 *
	 * 3.8.0 (debt ledger): a transfer reversal only succeeds if the connected account's
	 * available balance covers it; when it doesn't, Stripe returns `balance_insufficient`.
	 * To reverse "what's there now" before recording the remainder as debt, we query the
	 * connected account's own balance (the `stripe_account` header scopes the call to the
	 * vendor) and sum the `available` buckets for this currency. Returns 0 on any error
	 * or missing currency — the caller then conservatively records the full shortfall as
	 * debt rather than attempting a partial reversal it can't size.
	 *
	 * @param string $accountId Connected account id (acct_…).
	 * @param string $currency  ISO currency code.
	 */
	public function retrieveConnectedAvailable( string $accountId, string $currency ): int {
		if ( $accountId === '' ) {
			return 0;
		}
		$currency = strtolower( trim( $currency ) );
		try {
			$balance = $this->client->balance->retrieve( [], [ 'stripe_account' => $accountId ] );
			$available = $balance->available ?? [];
			$sum = 0;
			foreach ( $available as $bucket ) {
				$cur = is_array( $bucket ) ? ( $bucket['currency'] ?? '' ) : ( $bucket->currency ?? '' );
				if ( strtolower( (string) $cur ) === $currency ) {
					$amt = is_array( $bucket ) ? ( $bucket['amount'] ?? 0 ) : ( $bucket->amount ?? 0 );
					$sum += (int) $amt;
				}
			}
			return max( 0, $sum );
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * True when a Stripe API exception is the `balance_insufficient` error — the
	 * connected account's available balance is too low to reverse the transfer. Mirrors
	 * isIdempotencyKeyInUse(): structured code first, message fallback. Accepts any
	 * Throwable so the two reversal loops (which catch \Exception) can call it directly.
	 *
	 * @since 3.8.0
	 */
	public static function isBalanceInsufficient( \Throwable $e ): bool {
		$code = method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '';
		if ( $code === '' && method_exists( $e, 'getError' ) ) {
			$err = $e->getError();
			if ( $err && isset( $err->code ) ) {
				$code = (string) $err->code;
			}
		}
		if ( $code === 'balance_insufficient' ) {
			return true;
		}
		return stripos( $e->getMessage(), 'insufficient' ) !== false
			&& stripos( $e->getMessage(), 'balance' ) !== false;
	}

	public function retrievePaymentIntent( string $id ): PaymentIntent {
		return $this->client->paymentIntents->retrieve( $id );
	}

	public function retrieveCharge( string $id ): Charge {
		return $this->client->charges->retrieve( $id );
	}

	/**
	 * Strictly prove a Charge is the exact captured, wholly-unrefunded source the
	 * order may fund transfers from. Missing fields, numeric strings, a changed
	 * charge id, or a currency mismatch are uncertainty and therefore fail closed.
	 *
	 * @param mixed $charge Candidate provider object.
	 * @return array{id:string,amount:int,currency:string,created:int}|null
	 */
	public static function strictTransferSourceCharge( $charge, string $expectedId, string $orderCurrency, $allowedRefundedMinor = 0 ): ?array {
		// 3.8.5: one or more exact refunded amounts (Stripe minor units) that the caller
		// already deducted from the transfer; 0 (nothing refunded) is always allowed.
		$allowedRefunded = array( 0 );
		foreach ( (array) $allowedRefundedMinor as $allowedValue ) {
			if ( ! is_int( $allowedValue ) || $allowedValue < 0 ) {
				return null;
			}
			$allowedRefunded[] = $allowedValue;
		}
		$expectedId   = trim( $expectedId );
		$orderCurrency = strtolower( trim( $orderCurrency ) );
		if ( ! ( $charge instanceof Charge )
			|| ! self::isRealOpaqueId( $expectedId, 'ch' )
			|| preg_match( '/^[a-z]{3}$/D', $orderCurrency ) !== 1 ) {
			return null;
		}
		$id = isset( $charge->id ) && is_string( $charge->id ) ? trim( $charge->id ) : '';
		$status = isset( $charge->status ) && is_string( $charge->status ) ? trim( $charge->status ) : '';
		$currency = isset( $charge->currency ) && is_string( $charge->currency )
			? strtolower( trim( $charge->currency ) )
			: '';
		$amount = isset( $charge->amount ) && is_int( $charge->amount ) ? $charge->amount : 0;
		$created = isset( $charge->created ) && is_int( $charge->created ) ? $charge->created : 0;
		$captured = isset( $charge->captured ) && is_bool( $charge->captured ) ? $charge->captured : null;
		$refunded = isset( $charge->refunded ) && is_bool( $charge->refunded ) ? $charge->refunded : null;
		$amountRefunded = isset( $charge->amount_refunded ) && is_int( $charge->amount_refunded )
			? $charge->amount_refunded
			: null;
		if ( ! hash_equals( $expectedId, $id )
			|| $status !== 'succeeded'
			|| true !== $captured
			|| false !== $refunded
			|| ! is_int( $amountRefunded )
			|| ! in_array( $amountRefunded, $allowedRefunded, true )
			|| ! hash_equals( $orderCurrency, $currency )
			|| $amount < 1
			|| $amountRefunded >= $amount
			|| $created < 1 ) {
			return null;
		}
		$proof = array(
			'id'       => $id,
			'amount'   => $amount,
			'currency' => $currency,
			'created'  => $created,
		);
		if ( $amountRefunded > 0 ) {
			$proof['refunded'] = $amountRefunded;
		}
		return $proof;
	}

	/**
	 * sc-7410: read a charge's balance transaction — the authority on which
	 * currency the PLATFORM actually settled that charge in. Stripe requires a
	 * transfer funded by `source_transaction` to be denominated in that currency,
	 * not the order's, so a cross-currency store cannot pay a vendor without it.
	 *
	 * Added as a NEW method rather than an `expand` parameter on retrieveCharge()
	 * so no existing signature changes — test doubles that subclass this service
	 * and override retrieveCharge() keep working untouched.
	 */
	public function retrieveBalanceTransaction( string $id ): BalanceTransaction {
		return $this->client->balanceTransactions->retrieve( $id );
	}

	public function retrieveAccount( string $id = 'self' ): Account {
		if ( $id === 'self' ) {
			return $this->client->accounts->retrieve();
		}

		return $this->client->accounts->retrieve( $id );
	}

	/**
	 * List the platform's connected accounts.
	 *
	 * 3.8.0: thin wrapper over `accounts->all()` so PlatformDetector (and the
	 * onboarding sync) can confirm a key is a usable PLATFORM key — i.e. it can
	 * actually enumerate connected accounts — without constructing its own
	 * \Stripe\StripeClient. Keeping every Stripe client behind StripeService is
	 * what makes the SDK-collision guard (see __construct, sc-SDK-COLLISION)
	 * effective: a stray `new \Stripe\StripeClient(...)` elsewhere bypasses it.
	 *
	 * A key whose account is a connected account under another platform throws
	 * here ("...cannot access the connected accounts of your platform's
	 * connected accounts"); callers treat that as "not a platform key".
	 *
	 * @param array<string,mixed> $params e.g. [ 'limit' => 1 ].
	 * @return \Stripe\Collection<Account>
	 */
	public function listAccounts( array $params = array() ): \Stripe\Collection {
		return $this->client->accounts->all( $params );
	}

	/**
	 * M5 (T-RETRY / 3.8.1): sum every Stripe transfer already created against a
	 * charge (source_transaction == $chargeId), returned as
	 * `[ 'total' => <minor units>, 'byDest' => [ destination => <minor units> ],
	 *    'byDestAmounts' => [ destination => [ amount => count ] ],
	 *    'sppOperations' => [ strict Split Pay provider identities... ] ]`,
	 * or NULL when the list call fails (the caller fails CLOSED on null and aborts
	 * the retry rather than proceeding on an unverified ceiling).
	 *
	 * This is the AUTHORITATIVE already-transferred total that seeds the retry
	 * ceiling: the transfer log can under-count (one row can front several real
	 * Stripe transfers), and seeding a ceiling from an under-count grants phantom
	 * headroom that re-authorises a double-pay. Uses the SAME per-instance
	 * StripeClient as every other call here — no static SDK use, no `new
	 * StripeClient` — so it honours the SDK-collision guard (see __construct) and
	 * is the read-only counterpart to createTransfer()/retrieveCharge(). Auto-pages
	 * so a charge with more than one page of transfers is fully summed.
	 *
	 * 3.8.1 hotfix (order-756 field failure): GET /v1/transfers does NOT accept
	 * `source_transaction` as a LIST filter on current Stripe API versions — the
	 * pinned 2026-02-25.clover rejects it with `parameter_unknown`, so the shipped
	 * call threw on EVERY invocation, this method returned null on EVERY site, and
	 * the fail-closed caller blocked EVERY retry ("could not be verified with
	 * Stripe just now"). The field still exists on the Transfer OBJECT — only the
	 * server-side filter is gone. So: list transfers created since the charge (a
	 * transfer funded by a charge can never predate it; 60s skew buffer) and
	 * filter client-side on `source_transaction`. The gate's keyed money tests
	 * exercise the retry ceiling through the in-memory spy, which is why this
	 * never surfaced there — a real-Stripe retry leg is the missing coverage.
	 *
	 * FAIL-CLOSED INVARIANT (unchanged): a PARTIAL sum is never returned. If the
	 * scan cap is hit before the created-window is exhausted, return null — a
	 * truncated total would grant phantom headroom and re-open the double-pay
	 * hole this ceiling exists to close.
	 *
	 * `total` / `byDest` / `byDestAmounts` intentionally include EVERY transfer
	 * against the source charge. They are the charge-ceiling inventory only. The
	 * `sppOperations` list is a separate success-proof inventory and contains only
	 * transfers carrying the complete mandatory Split Pay identity. The legacy
	 * inventory contains only the exact 3.8.0-3.8.3 shape (`split_pay=1` with none
	 * of the 3.8.4 operation-identity keys); it is never success proof by itself.
	 * Keeping these authorities separate prevents an unrelated same-charge Transfer
	 * from being mistaken for a completed Split Pay leg during a fresh-key retry.
	 *
	 * @return array{total:int,byDest:array<string,int>,byDestAmounts:array<string,array<int,int>>,sppOperations:array<int,array{id:string,destination:string,amount:int,currency:string,integration:string,order_id:int,operation_id:string}>,legacySplitPayTransfers:array<int,array{id:string,destination:string,amount:int,currency:string}>}|null
	 */
	public function sumTransfersForCharge( string $chargeId ): ?array {
		$chargeId = trim( $chargeId );
		if ( ! self::isRealOpaqueId( $chargeId, 'ch' ) ) {
			return null;
		}

		try {
			// Bound the scan by the charge's own creation time. If the charge can't
			// be read, fail closed — an unbounded scan of a busy platform could hit
			// the cap and we must never return a partial sum.
			$charge = $this->client->charges->retrieve( $chargeId );
			if ( ! ( $charge instanceof Charge )
				|| ! isset( $charge->id, $charge->created )
				|| ! is_string( $charge->id )
				|| ! hash_equals( $chargeId, trim( $charge->id ) )
				|| ! is_int( $charge->created )
				|| $charge->created < 1 ) {
				return null;
			}

			$total          = 0;
			$byDest         = array();
			$byDestAmounts  = array();
			$sppOperations          = array();
			$legacySplitPayTransfers = array();
			$seenOperations         = array();
			$params = array(
				'created' => array(
					'gte' => max( 0, $charge->created - 60 ),
					'lte' => time() + 300,
				),
				'limit'   => 100,
			);
			$seenIds = array();
			$seenCursors = array();
			$pageCount = 0;
			do {
				if ( ++$pageCount > self::TRANSFER_INVENTORY_PAGE_LIMIT ) {
					return null;
				}
				$collection = $this->client->transfers->all( $params );
				if ( ! ( $collection instanceof \Stripe\Collection )
					|| ! isset( $collection->data, $collection->has_more )
					|| ! is_array( $collection->data )
					|| ! is_bool( $collection->has_more ) ) {
					return null;
				}
				$data = $collection->data;
				foreach ( $data as $tr ) {
					$identity = self::strictTransferObject( $tr );
					if ( $identity === null || isset( $seenIds[ $identity['id'] ] ) ) {
						return null;
					}
					$seenIds[ $identity['id'] ] = true;
					if ( $identity['source_transaction'] !== $chargeId ) {
						continue;
					}
					$amt  = $identity['amount'];
					$dest = $identity['destination'];
					if ( $total > PHP_INT_MAX - $amt || ( $byDest[ $dest ] ?? 0 ) > PHP_INT_MAX - $amt ) {
						return null;
					}
					$total += $amt;
					$byDest[ $dest ] = ( $byDest[ $dest ] ?? 0 ) + $amt;
					$byDestAmounts[ $dest ][ $amt ] = ( $byDestAmounts[ $dest ][ $amt ] ?? 0 ) + 1;

					$metadata = $identity['metadata'];
					$splitPay = self::strictMetadataValue( $metadata, 'split_pay' );
					$hasIntegrationKey = self::metadataHasKey( $metadata, 'spp_integration' );
					$hasOrderKey       = self::metadataHasKey( $metadata, 'spp_order_id' );
					$hasOperationKey   = self::metadataHasKey( $metadata, 'spp_operation_id' );
					$hasReservedIdentity = $hasIntegrationKey || $hasOrderKey || $hasOperationKey;
					if ( null === $splitPay ) {
						// No Split Pay marker means this is an unrelated transfer. It
						// consumes charge headroom but is never success proof for a leg.
						// A malformed marker or orphaned 3.8.4 identity key is ambiguous,
						// so it makes the provider inventory incomplete instead.
						if ( self::metadataHasKey( $metadata, 'split_pay' ) || $hasReservedIdentity ) {
							return null;
						}
						continue;
					}
					if ( $splitPay !== '1' ) {
						if ( $hasReservedIdentity ) {
							return null;
						}
						continue;
					}
					if ( ! $hasReservedIdentity ) {
						// Stock 3.8.3 stamped split_pay=1 at the StripeService
						// chokepoint, but it did not yet stamp an integration, order, or
						// operation id. Expose this strict historical shape separately;
						// only the exact legacy Woo retry importer may authenticate it
						// against one local row bearing this exact transfer id.
						$legacySplitPayTransfers[] = array(
							'id'          => $identity['id'],
							'destination' => $dest,
							'amount'      => $amt,
							'currency'    => $identity['currency'],
						);
						continue;
					}

					$integration = self::strictMetadataValue( $metadata, 'spp_integration' );
					$metadataOrder = self::strictMetadataValue( $metadata, 'spp_order_id' );
					$operationId = self::strictMetadataValue( $metadata, 'spp_operation_id' );
					if ( ! in_array( $integration, array( 'woocommerce', 'fluentcart' ), true )
						|| null === $metadataOrder
						|| preg_match( '/^[1-9][0-9]*$/D', $metadataOrder ) !== 1
						|| ( $integration === 'woocommerce'
							&& ( null === $operationId || preg_match( '/^spp_[a-f0-9]{48}$/D', $operationId ) !== 1 ) ) ) {
						// A transfer that declares itself to be Split Pay but lacks its
						// complete operation identity makes success absence unprovable.
						return null;
					}
					$operationId = null === $operationId ? '' : $operationId;
					$operationKey = $integration . '|' . $metadataOrder . '|'
						. ( $operationId !== '' ? $operationId : $identity['id'] );
					if ( isset( $seenOperations[ $operationKey ] ) ) {
						return null;
					}
					$seenOperations[ $operationKey ] = true;
					$sppOperations[] = array(
						'id'           => $identity['id'],
						'destination'  => $dest,
						'amount'       => $amt,
						'currency'     => $identity['currency'],
						'integration'  => $integration,
						'order_id'     => (int) $metadataOrder,
						'operation_id' => $operationId,
					);
				}
				if ( ! $collection->has_more ) {
					break;
				}
				if ( empty( $data ) ) {
					return null;
				}
				$last = end( $data );
				$lastIdentity = self::strictTransferObject( $last );
				$cursor = is_array( $lastIdentity ) ? $lastIdentity['id'] : '';
				if ( $cursor === '' || isset( $seenCursors[ $cursor ] ) ) {
					return null;
				}
				$seenCursors[ $cursor ] = true;
				$params['starting_after'] = $cursor;
			} while ( true );
			ksort( $byDest, SORT_STRING );
			ksort( $byDestAmounts, SORT_STRING );
			foreach ( $byDestAmounts as &$amountCounts ) {
				ksort( $amountCounts, SORT_NUMERIC );
			}
			unset( $amountCounts );
			usort( $sppOperations, static function ( array $a, array $b ): int {
				return strcmp( $a['id'], $b['id'] );
			} );
			usort( $legacySplitPayTransfers, static function ( array $a, array $b ): int {
				return strcmp( $a['id'], $b['id'] );
			} );
			return array(
				'total'                   => $total,
				'byDest'                  => $byDest,
				'byDestAmounts'           => $byDestAmounts,
				'sppOperations'           => $sppOperations,
				'legacySplitPayTransfers' => $legacySplitPayTransfers,
			);
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Return every exact WooCommerce transfer carrying one durable operation id.
	 *
	 * The transfer list API cannot filter by source_transaction or metadata, so
	 * this performs a complete charge-time-bounded scan and filters locally. Null
	 * means completeness could not be proven; callers must never treat it as none.
	 *
	 * @since 3.8.4
	 * @return string[]|null Unique exact transfer ids, or null when incomplete.
	 */
	public function findExactWooTransfers(
		string $chargeId,
		string $destination,
		int $amount,
		string $currency,
		int $orderId,
		string $operationId
	): ?array {
		return $this->findExactWooTransfersInCreatedRange(
			$chargeId,
			$destination,
			$amount,
			$currency,
			$orderId,
			$operationId,
			0,
			time() + 300
		);
	}

	/**
	 * Exact Woo operation inventory bounded to the only time window in which the
	 * journaled idempotency key may have created a Transfer. The provider-side
	 * destination filter, explicit created range, complete cursor pagination, and
	 * local mandatory-metadata filter replace the old arbitrary 1000-row cutoff.
	 */
	public function findExactWooTransfersBounded(
		string $chargeId,
		string $destination,
		int $amount,
		string $currency,
		int $orderId,
		string $operationId,
		int $journalCreatedAt,
		int $replayHorizon
	): ?array {
		if ( $journalCreatedAt < 1 || $replayHorizon < 1 || $replayHorizon > 86400 ) {
			return null;
		}
		return $this->findExactWooTransfersInCreatedRange(
			$chargeId,
			$destination,
			$amount,
			$currency,
			$orderId,
			$operationId,
			max( 0, $journalCreatedAt - 300 ),
			$journalCreatedAt + $replayHorizon + 300
		);
	}

	/** @return string[]|null */
	private function findExactWooTransfersInCreatedRange(
		string $chargeId,
		string $destination,
		int $amount,
		string $currency,
		int $orderId,
		string $operationId,
		int $createdGte,
		int $createdLte
	): ?array {
		$chargeId    = trim( $chargeId );
		$destination = trim( $destination );
		$currency    = strtolower( trim( $currency ) );
		$operationId = trim( $operationId );
		if (
			! self::isRealOpaqueId( $chargeId, 'ch' )
			|| ! self::isRealOpaqueId( $destination, 'acct' )
				|| $amount < 1
				|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
				|| $orderId < 1
				|| preg_match( '/^spp_[a-f0-9]{48}$/D', $operationId ) !== 1
				|| $createdGte < 0
				|| $createdLte < 1
			) {
				return null;
		}

		try {
			$charge = $this->client->charges->retrieve( $chargeId );
			if ( ! ( $charge instanceof Charge )
				|| ! isset( $charge->id, $charge->created )
				|| ! is_string( $charge->id )
				|| ! hash_equals( $chargeId, trim( $charge->id ) )
				|| ! is_int( $charge->created )
				|| $charge->created < 1 ) {
				return null;
			}

			$rangeStart = max( $charge->created, $createdGte );
			if ( $rangeStart > $createdLte ) {
				return null;
			}
			$params = array(
				'created'     => array( 'gte' => $rangeStart, 'lte' => $createdLte ),
				'destination' => $destination,
				'limit'       => 100,
			);
			$matches = array();
			$seenIds = array();
			$seenCursors = array();
			$pageCount = 0;
			do {
				if ( ++$pageCount > self::TRANSFER_INVENTORY_PAGE_LIMIT ) {
					return null;
				}
				$collection = $this->client->transfers->all( $params );
				if ( ! ( $collection instanceof \Stripe\Collection )
					|| ! isset( $collection->data, $collection->has_more )
					|| ! is_array( $collection->data )
					|| ! is_bool( $collection->has_more ) ) {
					return null;
				}
				$data = $collection->data;
				foreach ( $data as $transfer ) {
					$identity = self::strictTransferObject( $transfer );
					if ( $identity === null || isset( $seenIds[ $identity['id'] ] ) ) {
						return null;
					}
					$seenIds[ $identity['id'] ] = true;
					if ( $identity['source_transaction'] !== $chargeId ) {
						continue;
					}
					if ( $identity['amount'] !== $amount
						|| $identity['currency'] !== $currency
						|| ! hash_equals( $destination, $identity['destination'] ) ) {
						continue;
					}

					$splitPay = self::strictMetadataValue( $identity['metadata'], 'split_pay' );
					$integration = self::strictMetadataValue( $identity['metadata'], 'spp_integration' );
					$metadataOrder = self::strictMetadataValue( $identity['metadata'], 'spp_order_id' );
					$metadataOperation = self::strictMetadataValue( $identity['metadata'], 'spp_operation_id' );
					if ( $splitPay === null || $integration === null || $metadataOrder === null || $metadataOperation === null ) {
						return null;
					}
					if ( $splitPay !== '1' || $integration !== 'woocommerce' || $metadataOrder !== (string) $orderId
						|| preg_match( '/^spp_[a-f0-9]{48}$/D', $metadataOperation ) !== 1 ) {
						return null;
					}
					if ( hash_equals( $operationId, $metadataOperation ) ) {
						$matches[ $identity['id'] ] = true;
					}
				}
				if ( ! $collection->has_more ) {
					break;
				}
				if ( empty( $data ) ) {
					return null;
				}
				$last = end( $data );
				$lastIdentity = self::strictTransferObject( $last );
				$cursor = is_array( $lastIdentity ) ? $lastIdentity['id'] : '';
				if ( $cursor === '' || isset( $seenCursors[ $cursor ] ) ) {
					return null;
				}
				$seenCursors[ $cursor ] = true;
				$params['starting_after'] = $cursor;
			} while ( true );

			$ids = array_keys( $matches );
			sort( $ids, SORT_STRING );
			return $ids;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Return the complete set of exact Split Pay FluentCart transfers for one
	 * frozen leg, or null when Stripe cannot certify a complete inventory.
	 *
	 * This deliberately exposes only the reconciliation query needed by the
	 * FluentCart aged-idempotency recovery path. Transfers cannot be filtered by
	 * source_transaction in Stripe's list API, so the scan is bounded by the
	 * source charge creation time, manually paged, and filtered client-side. A
	 * page error, broken cursor, malformed charge transfer, or scan-cap hit fails
	 * closed; callers must never interpret a partial result as "none".
	 *
	 * @return string[]|null Unique exact transfer ids, or null when incomplete.
	 */
	public function findExactFluentCartTransfers(
		string $chargeId,
		string $destination,
		int $amount,
		string $currency,
		int $orderId
	): ?array {
		$chargeId    = trim( $chargeId );
		$destination = trim( $destination );
		$currency    = strtolower( trim( $currency ) );
		if ( ! self::isRealOpaqueId( $chargeId, 'ch' )
			|| ! self::isRealOpaqueId( $destination, 'acct' )
			|| $amount < 1
			|| preg_match( '/^[a-z]{3}$/D', $currency ) !== 1
			|| $orderId < 1 ) {
			return null;
		}

		try {
			$charge = $this->client->charges->retrieve( $chargeId );
			if ( ! ( $charge instanceof Charge )
				|| ! isset( $charge->id, $charge->created )
				|| ! is_string( $charge->id )
				|| ! hash_equals( $chargeId, trim( $charge->id ) )
				|| ! is_int( $charge->created )
				|| $charge->created < 1 ) {
				return null;
			}

			$params = array(
				'created'     => array( 'gte' => max( 0, $charge->created - 60 ) ),
				'destination' => $destination,
				'limit'       => 100,
			);
			$matches     = array();
			$seenCursors = array();
			$seenIds     = array();
			$scanned     = 0;

			do {
				$collection = $this->client->transfers->all( $params );
				if ( ! ( $collection instanceof \Stripe\Collection )
					|| ! isset( $collection->data, $collection->has_more )
					|| ! is_array( $collection->data )
					|| ! is_bool( $collection->has_more ) ) {
					return null;
				}
				$data = $collection->data;

				foreach ( $data as $transfer ) {
					if ( ++$scanned > 1000 ) {
						return null;
					}
					$identity = self::strictTransferObject( $transfer );
					if ( $identity === null || isset( $seenIds[ $identity['id'] ] ) ) {
						return null;
					}
					$seenIds[ $identity['id'] ] = true;
					if ( $identity['source_transaction'] !== $chargeId ) {
						continue;
					}

					// Narrow to a transfer that could be this frozen leg before
					// requiring its order metadata. Unrelated same-charge SPP legs may
					// legitimately be older and lack the newer metadata fields; they do
					// not make this exact destination/amount/currency inventory partial.
					if (
						$identity['amount'] !== $amount
						|| $identity['currency'] !== $currency
						|| ! hash_equals( $destination, $identity['destination'] )
					) {
						continue;
					}

					$splitPay = self::strictMetadataValue( $identity['metadata'], 'split_pay' );
					$integration = self::strictMetadataValue( $identity['metadata'], 'spp_integration' );
					$metadataOrder = self::strictMetadataValue( $identity['metadata'], 'spp_order_id' );
					// An exact-economic transfer without its complete identity could be
					// an older/raw SPP success. Never turn missing legacy metadata into
					// authoritative evidence of absence.
					if ( $splitPay === null || $integration === null || $metadataOrder === null ) {
						return null;
					}
					// This row is economically indistinguishable from the frozen leg and
					// carries the mandatory Split Pay identity fields. Contradictory
					// integration/order identity is not evidence of absence: it is an
					// ambiguity that must stop key rotation before another provider POST.
					if (
						$splitPay !== '1'
						|| $integration !== 'fluentcart'
						|| $metadataOrder !== (string) $orderId
					) {
						return null;
					}
					$matches[ $identity['id'] ] = true;
				}

				if ( ! $collection->has_more ) {
					break;
				}
				if ( empty( $data ) || $scanned >= 1000 ) {
					return null;
				}
				$last = end( $data );
				$lastIdentity = self::strictTransferObject( $last );
				$cursor = is_array( $lastIdentity ) ? $lastIdentity['id'] : '';
				if ( $cursor === '' || isset( $seenCursors[ $cursor ] ) ) {
					return null;
				}
				$seenCursors[ $cursor ] = true;
				$params['starting_after'] = $cursor;
			} while ( true );

			$ids = array_keys( $matches );
			sort( $ids, SORT_STRING );
			return $ids;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Verify that one legacy local-log row identifies the single authoritative
	 * FluentCart transfer for its historical charge. The old log has no currency,
	 * so retrieve the named transfer first, require its amount and currency to
	 * match the frozen request, convert the logged decimal amount in that frozen
	 * currency, then require the complete exact inventory to contain that id and
	 * no other id.
	 */
	public function proveExactFluentCartTransferFromLog(
		string $transferId,
		string $chargeId,
		string $destination,
		float $loggedAmount,
		int $expectedAmount,
		string $expectedCurrency,
		int $orderId
	): ?bool {
		$transferId      = trim( $transferId );
		$chargeId        = trim( $chargeId );
		$destination     = trim( $destination );
		$expectedCurrency = strtolower( trim( $expectedCurrency ) );
		if (
			! self::isRealOpaqueId( $transferId, 'tr' )
			|| ! self::isRealOpaqueId( $chargeId, 'ch' )
			|| ! self::isRealOpaqueId( $destination, 'acct' )
			|| $loggedAmount <= 0
			|| $expectedAmount < 1
			|| preg_match( '/^[a-z]{3}$/D', $expectedCurrency ) !== 1
			|| $orderId < 1
		) {
			return null;
		}

		try {
			$transfer = $this->client->transfers->retrieve( $transferId );
			$identity = self::strictTransferObject( $transfer );
			if ( $identity === null ) {
				return null;
			}
			if (
				! hash_equals( $transferId, $identity['id'] )
				|| ! hash_equals( $chargeId, $identity['source_transaction'] )
				|| ! hash_equals( $destination, $identity['destination'] )
				|| $identity['amount'] !== $expectedAmount
				|| ! hash_equals( $expectedCurrency, $identity['currency'] )
				|| CurrencyHelper::toStripeAmount( $loggedAmount, $expectedCurrency ) !== $expectedAmount
			) {
				return false;
			}

			if (
				self::strictMetadataValue( $identity['metadata'], 'split_pay' ) !== '1'
				|| self::strictMetadataValue( $identity['metadata'], 'spp_integration' ) !== 'fluentcart'
				|| self::strictMetadataValue( $identity['metadata'], 'spp_order_id' ) !== (string) $orderId
			) {
				return false;
			}

			$ids = $this->findExactFluentCartTransfers(
				$chargeId,
				$destination,
				$identity['amount'],
				$identity['currency'],
				$orderId
			);
			return is_array( $ids )
				? count( $ids ) === 1 && hash_equals( $transferId, (string) $ids[0] )
				: null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Newest refund amount (in Stripe minor units) for a charge, or null when
	 * it cannot be determined.
	 *
	 * 3.8.1 (FC-REFUND): Stripe API versions 2022-11-15+ no longer embed the
	 * `refunds` sublist on Charge objects, so a charge.refunded webhook payload
	 * (and a plain charge retrieval on this SDK's pinned version) cannot tell
	 * us the size of the refund that just fired — only the CUMULATIVE
	 * amount_refunded, which double-counts earlier partials. Listing refunds
	 * for the charge is version-proof and returns newest-first. Read-only;
	 * uses the same per-instance StripeClient as every other call here (no
	 * static SDK use), honouring the SDK-collision guard in __construct.
	 */
	public function latestRefundAmountForCharge( string $chargeId ): ?int {
		if ( $chargeId === '' ) {
			return null;
		}

		try {
			$refunds = $this->client->refunds->all(
				array(
					'charge' => $chargeId,
					'limit'  => 1,
				)
			);
			$first = $refunds->data[0] ?? null;
			return ( is_object( $first ) && isset( $first->amount ) ) ? (int) $first->amount : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	public function updateChargeMetadata( string $chargeId, array $metadata, string $stripeAccount = '', string $idempotencyKey = '' ): Charge {
		$opts = [];

		if ( $stripeAccount !== '' ) {
			$opts['stripe_account'] = $stripeAccount;
		}

		// 3.7.5 (sc-DUP-XFER companion): a deterministic idempotency key makes a
		// replayed webhook delivery's metadata write a safe no-op replay instead of
		// a second mutation.
		if ( $idempotencyKey !== '' ) {
			$opts['idempotency_key'] = $idempotencyKey;
		}

		return $this->client->charges->update( $chargeId, [ 'metadata' => $metadata ], $opts );
	}
}
