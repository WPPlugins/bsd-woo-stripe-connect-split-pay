<?php

namespace SplitPay\Core;

use SplitPay\Contracts\OrderAdapterInterface;
use SplitPay\Contracts\GatewayAdapterInterface;
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
class TransferEngine {
    private StripeService $stripe;

    private TransferLogger $logger;

    private ConnectedAccounts $accounts;

    /**
     * Per-order audit context populated at the top of processTransfers() and
     * consumed by recordResult() so every log row carries the full schema
     * (stripe_mode, charge_*, date_* etc.). 3.7.3 (sc-7168).
     *
     * @var string
     */
    private string $stripeMode = 'live';

    private float $chargeAmount = 0.0;

    private string $chargeCurrency = '';

    private string $chargeDate = '';

    private string $chargeDescription = '';

    /**
     * P1 (3.8.0) pre-flight ceiling guard. The charge/source amount in Stripe
     * minor units (the maximum the sum of all sub-transfers may reach), and a
     * running total of minor units already committed this batch. executeTransfer()
     * truncates any sub-transfer that would push the running total past the charge,
     * so the engine never fires a transfer Stripe would reject for exceeding the
     * source amount (which otherwise strands partial payouts mid-batch). The
     * running total counts already-succeeded (idempotent-skip) sub-transfers too so
     * a partial retry computes the correct remaining headroom. Deterministic
     * (truncate, never scale) so a retry reproduces identical per-transfer cents and
     * the destination|cents dedup ledger stays valid.
     */
    private int $chargeAmountMinor = 0;

    private int $transferredMinor = 0;

    /**
     * sc-7410 (cross-currency): the currency the platform SETTLED this charge in,
     * and the settlement-per-order-minor-unit ratio, both taken from the charge's
     * own balance transaction. Empty string = same-currency store, which is the
     * overwhelming majority and stays on the untouched code path.
     *
     * Stripe rejects a `source_transaction` transfer denominated in anything other
     * than the balance transaction's currency, so on a EUR store settling USD the
     * plugin's order-currency transfers ALL failed and no vendor was ever paid.
     * The ratio is Stripe's own conversion for this exact charge
     * (balance_transaction.amount / charge.amount), so scaling reproduces their
     * rate exactly — no FX lookup, no second source of truth, no drift.
     */
    private string $settlementCurrency = '';

    private float $settlementRatio = 1.0;

    /**
     * Multiset of sub-transfers that ALREADY succeeded for the current order,
     * keyed by "destination|amountInCents" => count. Built per-run from the transfer
     * log so executeTransfer() never re-pays a destination already paid — making
     * manual + automatic Retry idempotent. 3.7.5 (sc-RETRY-IDEMPOTENCY).
     *
     * @var array<string,int>
     */
    private array $succeededTransfers = [];

    /**
     * M5 (T-RETRY / 3.8.1) — retry double-pay hardening. State for a GENUINE retry
     * (the "Retry Split Pay Transfers" order action, which clears the done-flag and
     * bumps the idempotency salt so every sub-transfer gets a FRESH Stripe key). All
     * of these are inert on a first run / benign webhook re-delivery, where
     * $isRetryBatch stays false and first-run behaviour is byte-identical.
     *
     * - $isRetryBatch        : true only once a retry is detected AND the already-
     *                          transferred total was successfully seeded from Stripe.
     * - $remainingPaidByDest : destination => count of already-succeeded ledger rows
     *                          for that destination NOT yet re-matched by this retry.
     *                          Built from the source-scoped transfer log and decremented
     *                          in lock-step with the destination|cents dedup below. A
     *                          non-dedup sub-transfer to a destination whose count is
     *                          still > 0 means the retry recomputed a DIFFERENT amount
     *                          for an already-paid transfer — a divergence (double-pay).
     *                          Uses only destination + amount, so it works on legacy
     *                          (pre-3.8.0) log rows that carry no product_id / rich
     *                          transfer_type.
     * - $stripeTransferredByDest : destination => minor-units already transferred
     *                          against this charge (from Stripe), for the abort note.
     * - $retryAbort          : set the moment a divergence is detected; short-circuits
     *                          every remaining executeTransfer() so NO further Stripe
     *                          call is made.
     * - $retryDivergences    : the divergent (destination, planned, already) rows, named
     *                          in the consolidated merchant-visible order note.
     *
     * @var bool
     */
    private bool $isRetryBatch = false;

    /** @var array<string,int> */
    private array $remainingPaidByDest = [];

    /** @var array<string,int> */
    private array $reservedRetryMatches = [];

    /** @var array<string,int> */
    private array $stripeTransferredByDest = [];

    /**
     * 3.8.8: destination => minor units Stripe shows sent from this charge in
     * transfers WITHOUT the split_pay marker (pre-3.8.0, manual, or another
     * plugin). Seeded only on a genuine retry; see executeTransfer().
     *
     * @var array<string,int>
     */
    private array $unmarkedTransferredByDest = [];

    /** @var bool */
    private bool $retryAbort = false;

    /** @var array<int,array<string,mixed>> */
    private array $retryDivergences = [];

    /**
     * T-SKIPLOG (3.8.1) — planned-but-skipped transfer legs for the CURRENT batch.
     *
     * Each entry is one human-readable reason string for a leg the engine genuinely
     * PLANNED (a configured split with a positive amount and a real recipient) but
     * then had to SKIP without firing — e.g. the amount fell below Stripe's minimum
     * transfer amount, or no connected account resolved for a product add-on. Legs
     * that were never really applicable (shipping_total == 0 → zero-amount, a 0%
     * split, a deduplicated winner row) are deliberately NOT recorded here, so the
     * consolidated note and the honest per-order badge never surface a phantom skip.
     *
     * Reset at the top of every processTransfersLocked() run and consumed ONCE after
     * the passes: one consolidated order note (never one-per-leg) + one summary log
     * line + a plan-summary order-meta pair the badge reads. Empty on a fully-fired
     * batch, which is why such a batch stays byte-identical to before this feature.
     *
     * @var array<int,string>
     */
    private array $skippedLegs = [];

    /**
     * T-LOG (3.8.1) — dedicated WooCommerce logger source. Routing self::log()
     * through wc_get_logger() under this source writes a Split-Pay-specific log the
     * merchant can open under WooCommerce → Status → Logs, so a store can diagnose
     * skipped/failed transfers even when WooCommerce-Stripe's own logging is off
     * (the exact gap that left Thomas's store with nothing to read).
     */
    private const LOG_SOURCE = 'split-pay';

    /**
     * Categorized per-transfer breakdown for the Transfer Confirmation email
     * (WC_Transfer_Order_Email). The email templates wc-templates/emails/
     * email-order-{details,items}.php read these buckets off
     * $email->transfer_data. Reset at the top of each processTransfersLocked()
     * run, appended at every recordResult() call site, and dispatched once after
     * a successful WooCommerce batch by maybeSendTransferConfirmationEmail().
     *
     * Null when no batch is in flight (accumulation is a no-op). 3.8.0 fix for the
     * regression where this email stopped sending once handlePaymentComplete moved
     * transfers onto TransferEngine — the legacy sender at
     * class-bsd-...::transfer_to_account() early-returns on is_transfer_process_done
     * and the 3.8.0 webhook-hijack retirement orphaned it entirely.
     *
     * The `global_shippint_transfer` key keeps the legacy misspelling because the
     * shipped email templates index that exact string.
     *
     * @var array<string,array<int,array<string,mixed>>>|null
     */
    private ?array $emailTransferData = null;

    /**
     * Signed, order-scoped write-ahead ledger for WooCommerce provider writes.
     * Records contain only provider/request identifiers and normalized money fields;
     * never API keys or customer data. Completed rows remain as durable proof when a
     * provider success outlives the PHP request that was meant to log it.
     */
    private const MONEY_OPERATION_JOURNAL_META = '_spp_money_operation_journal';

    private const WOO_TRANSFER_MANIFEST_META = '_spp_transfer_attempt_manifest_v1';

    private const VENDOR_FEE_ALLOCATION_OWNER_META = '_spp_vendor_fee_allocation_owner_v1';

    private const VENDOR_FEE_ALLOCATION_META = '_spp_vendor_fee_allocation_v1';

    private const REFUND_REVERSAL_MANIFEST_META = '_spp_refund_reversal_manifest_v1';

    private const REFUND_REVERSAL_CANCELLATION_META = '_spp_refund_reversal_cancellation_v1';

    private const WOO_REFUND_COMPLETION_META_PREFIX = '_spp_refund_reversal_handled_';

    private const MONEY_SIGNING_KEY_OPTION = 'spp_money_operation_signing_key_v1';

    private const MONEY_SIGNING_KEY_VERSION = 'v1';

    private const IDEMPOTENCY_REPLAY_HORIZON = 82800;

    // 23 hours.
    private static bool $signatureMigrationActive = false;

    private ?OrderAdapterInterface $activeOrderAdapter = null;

    private string $activeIntegrationSource = '';

    /** @var array<string,array{leg_id:string,input_hash:string,position:int}> */
    private array $activeWooTransferManifestLegs = array();

    private int $activeWooTransferManifestAttempt = 0;

    /** @var array<string,mixed>|null */
    private ?array $activeVendorFeeAllocation = null;

    /** @var array<string,mixed>|null */
    private ?array $activeVendorFeeAllocationOwner = null;

    /** @var array<string,array<string,int|string>> */
    private array $activeVendorFeeAllocationLegs = array();

    /** @var array<string,int> Runtime order-currency floors frozen during whole-plan preflight. */
    private array $activeVendorFeeRuntimeMinimums = array();

    /** @var array<string,int|string>|null */
    private ?array $vendorFeeBalanceEvidence = null;

    private bool $vendorFeeEvidenceRequired = false;

    /** 3.8.8: platform account already read during this run (reset per run), or null. */
    private ?\Stripe\Account $runPlatformAccount = null;

    private bool $vendorFeeSnapshotMayBeCreated = false;

    private bool $vendorFeeFinalProviderZeroProofRequired = false;

    /** @var array<string,mixed>|null Authenticated legacy scope for this ownerless order. */
    private ?array $activeVendorFeeLegacyMigrationScope = null;

    public function __construct( StripeService $stripe, TransferLogger $logger, ConnectedAccounts $accounts ) {
        $this->stripe = $stripe;
        $this->logger = $logger;
        $this->accounts = $accounts;
    }

    /**
     * 3.8.0 — pick the ONE winning split row per resolved destination for the
     * global passes, so a vendor saved in multiple rows (e.g. their live id in one
     * row and their test id in another, post dual-mode) is paid exactly once. Among
     * rows resolving to the same destination we prefer the row whose saved id is
     * ALREADY native to the charge mode (reason 'native' — the row that paid
     * pre-3.8.0, at its own %); failing that, the lowest bsd_connected_id (stable,
     * deterministic). Returns the set of winning rows' bsd_connected_id values.
     *
     * This only decides WHICH duplicate row pays — the winner still goes through
     * executeTransfer and lets Stripe decide the destination's validity (the
     * de-hijack default). For the overwhelmingly common config (every row a distinct
     * vendor) every row is its own winner, so behaviour is identical to pre-3.8.0.
     *
     * @param array<int,array<string,mixed>> $globalAccounts
     * @param string                         $mode 'test'|'live'
     * @param bool $includeUnresolved Keep one row per exact stored id when routing
     *                                is currently unpaired. Sequential plans use
     *                                this so retry math remains immutable while the
     *                                provider boundary still fails closed.
     * @return array<string,bool> Set keyed by winning bsd_connected_id.
     */
    private function selectGlobalWinners( array $globalAccounts, string $mode, bool $includeUnresolved = false ) : array {
        $best = array();
        // destination acct_id => array{ cid:string, native:bool }
        foreach ( $globalAccounts as $acct ) {
            $storedId = (string) ($acct['bsd_connected_account_id'] ?? '');
            $cid = (string) ($acct['bsd_connected_id'] ?? '');
            if ( $storedId === '' || $cid === '' ) {
                continue;
            }
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $mode );
            $dest = (string) $resolved['id'];
            if ( $dest === '' ) {
                if ( !$includeUnresolved ) {
                    continue;
                }
                // Exact stored id is the only identity proof available. Keep one stable
                // mathematical row for it, but never equate two unresolved ids.
                $dest = 'unresolved:' . $storedId;
            }
            $isNative = ($resolved['reason'] ?? '') === 'native';
            if ( !isset( $best[$dest] ) ) {
                $best[$dest] = array(
                    'cid'    => $cid,
                    'native' => $isNative,
                );
                continue;
            }
            $cur = $best[$dest];
            // Prefer a native row over a non-native one; among equals, the lowest id.
            if ( $isNative && !$cur['native'] || $isNative === $cur['native'] && (int) $cid < (int) $cur['cid'] ) {
                $best[$dest] = array(
                    'cid'    => $cid,
                    'native' => $isNative,
                );
            }
        }
        $winners = array();
        foreach ( $best as $b ) {
            $winners[$b['cid']] = true;
        }
        return $winners;
    }

    /**
     * Stable, JSON-safe marker for an invalid sequential percentage. Raw values
     * can be INF/NAN, invalid UTF-8, arrays, or objects after a forged/filter
     * mutation; none may poison plan encoding or be coerced to payable zero.
     */
    private static function invalidSequentialPercentageMarker( $value ) : string {
        if ( is_float( $value ) ) {
            if ( is_nan( $value ) ) {
                return 'invalid-percentage:float:nan';
            }
            if ( is_infinite( $value ) ) {
                return ( $value > 0 ? 'invalid-percentage:float:positive-infinity' : 'invalid-percentage:float:negative-infinity' );
            }
        }
        $material = gettype( $value ) . ':';
        if ( is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ) || $value === null ) {
            $material .= (string) $value;
        } else {
            $material .= 'non-scalar';
        }
        return 'invalid-percentage:sha256:' . hash( 'sha256', $material );
    }

    /** JSON-safe marker for a discriminator that is not percentage or amount. */
    private static function invalidSequentialTypeMarker( $value ) : string {
        $material = gettype( $value ) . ':';
        if ( is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ) || $value === null ) {
            $material .= ( is_float( $value ) && !is_finite( $value ) ? ( is_nan( $value ) ? 'nan' : (( $value > 0 ? 'positive-infinity' : 'negative-infinity' )) ) : (string) $value );
        } else {
            $material .= 'non-scalar';
        }
        return 'invalid-type:sha256:' . hash( 'sha256', $material );
    }

    /**
     * Build the immutable ordered global-subtotal plan for sequential mode.
     * All principal/tax arithmetic is in Stripe minor units.
     *
     * @since 3.8.4
     */
    private function buildSequentialGlobalPlan(
        array $globalAccounts,
        array $calculatedPlan,
        string $currency,
        string $transferTaxes,
        string $taxType,
        int $orderId,
        string $integrationSource = 'woocommerce'
    ) : array {
        $isWoo = $integrationSource === 'woocommerce';
        $linePrincipal = array();
        $lineGlobalTaxMajor = array();
        $eligiblePrincipal = CurrencyHelper::toStripeAmount( (float) ($calculatedPlan['eligible_merchandise_total'] ?? 0), $currency );
        if ( $isWoo ) {
            foreach ( (array) ($calculatedPlan['eligible_merchandise_lines'] ?? array()) as $line ) {
                $lineId = (int) ($line['order_item_id'] ?? 0);
                $minor = max( 0, CurrencyHelper::toStripeAmount( (float) ($line['amount'] ?? 0), $currency ) );
                if ( $lineId <= 0 || isset( $linePrincipal[$lineId] ) ) {
                    throw new \RuntimeException('Sequential line contribution input is missing or ambiguous.');
                }
                $linePrincipal[$lineId] = $minor;
                $lineGlobalTaxMajor[$lineId] = max( 0.0, (float) ($line['global_tax'] ?? 0) );
            }
            if ( empty( $linePrincipal ) && $eligiblePrincipal > 0 ) {
                throw new \RuntimeException('Sequential line contribution input is unavailable.');
            }
            // Summing already-rounded line minors makes the signed line ledger the
            // exact principal authority; it cannot drift by a cent from independently
            // rounding the aggregate order subtotal.
            $eligiblePrincipal = array_sum( $linePrincipal );
        }
        // Sequential mode removes only FIXED product transfers from the residual.
        // Product percentages retain the 3.8.3 behavior and do not consume this
        // opt-in global pool.
        $productFixedPrincipal = 0;
        foreach ( (array) ($calculatedPlan['product_transfers'] ?? array()) as $row ) {
            if ( (string) ($row['product_type'] ?? '') === 'fee' ) {
                continue;
            }
            if ( (string) ($row['transfer_type'] ?? 'percentage') !== 'amount' ) {
                continue;
            }
            $principal = max( 0, CurrencyHelper::toStripeAmount( (float) ($row['transfer_amount'] ?? 0), $currency ) );
            $productFixedPrincipal += $principal;
            if ( $isWoo && $principal > 0 ) {
                $lineId = (int) ($row['order_item_id'] ?? 0);
                if ( $lineId <= 0 || !isset( $linePrincipal[$lineId] ) || $principal > $linePrincipal[$lineId] ) {
                    throw new \RuntimeException('A fixed product transfer cannot be associated with its exact ordered line.');
                }
                $linePrincipal[$lineId] -= $principal;
            }
        }
        $principalRemaining = ( $isWoo ? array_sum( $linePrincipal ) : max( 0, $eligiblePrincipal - $productFixedPrincipal ) );
        $initialPrincipal = $principalRemaining;
        $initialLinePrincipal = $linePrincipal;
        // Tax is deliberately NOT sequenced. Compute each row with the exact
        // 3.8.3 gross-mode pool and formulas, then persist that result in the signed
        // plan. Product tax and the broader eligible-merchandise tax never alter the
        // legacy global tax pool.
        $legacyGlobalAmount = (float) ($calculatedPlan['total_global_transfer_amount'] ?? 0);
        $legacyGlobalTax = ( $transferTaxes === '1' ? (float) ($calculatedPlan['global_tax_total'] ?? 0) : 0.0 );
        $legacyScale = self::computePercentageScalingFactorWithValidation(
            $globalAccounts,
            'bsd_spscwt_type',
            'bsd_spscwt_percentage_amount',
            true
        );
        $legacyTransferred = $this->precomputeGlobalTotal( $globalAccounts, $legacyGlobalAmount, true );
        $initialTax = CurrencyHelper::toStripeAmount( $legacyGlobalTax, $currency );
        $lineTaxWeights = array();
        $trackedLineTax = 0.0;
        if ( $transferTaxes === '1' ) {
            foreach ( $lineGlobalTaxMajor as $lineId => $lineTaxMajor ) {
                $trackedLineTax += $lineTaxMajor;
                $weight = (int) round( $lineTaxMajor * 1000000 );
                if ( $weight > 0 ) {
                    $lineTaxWeights[$lineId] = $weight;
                }
            }
        }
        // Taxes that do not belong to a Woo merchandise line (for example a fee
        // tax included by the legacy global pool) remain reversible on a full or
        // amount-only refund, but must not be attributed to a product-line refund.
        $unattributedTaxWeight = ( $transferTaxes === '1' ? (int) round( max( 0.0, $legacyGlobalTax - $trackedLineTax ) * 1000000 ) : 0 );
        // Unpaired rows must remain in the signed mathematical plan. Example: a
        // fixed $10 row followed by 50% remains $10 + $45 before and after pairing;
        // excluding the first row would pay the later vendor $50 and make a safe
        // recovery of the intended $10 impossible without changing prior money.
        $winners = $this->selectGlobalWinners( $globalAccounts, $this->stripeMode, true );
        $rows = array();
        foreach ( $globalAccounts as $account ) {
            $ruleId = (string) ($account['bsd_connected_id'] ?? '');
            $storedId = trim( (string) ($account['bsd_connected_account_id'] ?? '') );
            if ( $ruleId === '' || $storedId === '' || empty( $winners[$ruleId] ) ) {
                continue;
            }
            $rawType = $account['bsd_spscwt_type'] ?? 'percentage';
            $type = ( is_string( $rawType ) ? trim( $rawType ) : '' );
            $rawValue = $account['bsd_spscwt_percentage_amount'] ?? 0;
            if ( !in_array( $type, array('percentage', 'amount'), true ) ) {
                $rows[] = array(
                    'rule_id'                       => $ruleId,
                    'stored_id'                     => $storedId,
                    'type'                          => 'invalid',
                    'entered_value'                 => self::invalidSequentialTypeMarker( $rawType ),
                    'principal_minor'               => 0,
                    'gross_minor'                   => 0,
                    'tax_minor'                     => 0,
                    'skip_reason'                   => 'invalid_type',
                    'available_minor'               => $principalRemaining,
                    'principal_contributions_minor' => array(),
                    'tax_contributions_minor'       => array(),
                    'unattributed_tax_minor'        => 0,
                );
                continue;
            }
            if ( $type === 'percentage' ) {
                $percentage = CurrencyHelper::normalizePercentage( $rawValue );
                if ( $percentage === null ) {
                    $rows[] = array(
                        'rule_id'                       => $ruleId,
                        'stored_id'                     => $storedId,
                        'type'                          => 'percentage',
                        'entered_value'                 => self::invalidSequentialPercentageMarker( $rawValue ),
                        'principal_minor'               => 0,
                        'gross_minor'                   => 0,
                        'tax_minor'                     => 0,
                        'skip_reason'                   => 'invalid_percentage',
                        'available_minor'               => $principalRemaining,
                        'principal_contributions_minor' => array(),
                        'tax_contributions_minor'       => array(),
                        'unattributed_tax_minor'        => 0,
                    );
                    continue;
                }
                $value = $percentage;
            } else {
                $value = (float) $rawValue;
            }
            if ( $value <= 0 || $principalRemaining <= 0 ) {
                continue;
            }
            $before = $principalRemaining;
            $minorPerMajor = max( 1, CurrencyHelper::toStripeAmount( 1.0, $currency ) );
            if ( $type === 'percentage' ) {
                // One bounded effective principal is authoritative for both the rounded
                // principal and the legacy one-rounding gross calculation below. Never
                // let an uncapped raw percentage re-enter the tax/gross path.
                $rawPrincipalMinor = min( (float) $principalRemaining, max( 0.0, $principalRemaining * ($value / 100) ) );
                $principal = max( 0, (int) round( $rawPrincipalMinor ) );
            } else {
                $rawPrincipalMinor = $value * $minorPerMajor;
                $principal = max( 0, CurrencyHelper::toStripeAmount( $value, $currency ) );
                if ( $principal > $principalRemaining ) {
                    $rows[] = array(
                        'rule_id'                       => $ruleId,
                        'stored_id'                     => $storedId,
                        'type'                          => 'amount',
                        'entered_value'                 => $value,
                        'principal_minor'               => $principal,
                        'gross_minor'                   => $principal,
                        'tax_minor'                     => 0,
                        'skip_reason'                   => 'overdraw',
                        'available_minor'               => $principalRemaining,
                        'principal_contributions_minor' => array(),
                        'tax_contributions_minor'       => array(),
                        'unattributed_tax_minor'        => 0,
                    );
                    continue;
                }
            }
            if ( $principal <= 0 ) {
                continue;
            }
            if ( $type === 'percentage' ) {
                $legacyFactor = $value / 100 * $legacyScale;
                $legacyRowPrincipal = self::computeGlobalPercentageShareWithValidation(
                    $legacyGlobalAmount,
                    $value,
                    $legacyScale,
                    true
                );
                $legacyRowTax = $this->computeGlobalTax(
                    $transferTaxes,
                    $taxType,
                    $legacyGlobalTax,
                    $legacyFactor,
                    $legacyRowPrincipal,
                    $legacyTransferred,
                    count( $globalAccounts )
                );
            } else {
                $legacyRowTax = $this->computeGlobalTaxFixed(
                    $transferTaxes,
                    $taxType,
                    $legacyGlobalTax,
                    $value,
                    $legacyGlobalAmount,
                    $legacyTransferred,
                    count( $globalAccounts )
                );
            }
            // Preserve the legacy one-rounding boundary. Principal and tax used to be
            // added as major-unit values and converted to Stripe minor units once;
            // rounding each independently can change the transfer by a cent.
            $grossMinor = ( $transferTaxes === '1' ? max( $principal, (int) round( $rawPrincipalMinor + $legacyRowTax * $minorPerMajor ) ) : $principal );
            $rowTax = $grossMinor - $principal;
            $principalContributions = ( $isWoo ? self::consumeSequentialLinePrincipal( $linePrincipal, $principal ) : array() );
            $taxWeights = $lineTaxWeights;
            if ( $unattributedTaxWeight > 0 ) {
                $taxWeights[0] = $unattributedTaxWeight;
            }
            $taxAllocation = ( $isWoo && $rowTax > 0 ? self::allocateMinorByWeights( $taxWeights, $rowTax, false ) : array() );
            $unattributedRowTax = (int) ($taxAllocation[0] ?? 0);
            unset($taxAllocation[0]);
            $rows[] = array(
                'rule_id'                       => $ruleId,
                'stored_id'                     => $storedId,
                'type'                          => ( $type === 'percentage' ? 'percentage' : 'amount' ),
                'entered_value'                 => $value,
                'principal_minor'               => $principal,
                'gross_minor'                   => $grossMinor,
                'tax_minor'                     => $rowTax,
                'skip_reason'                   => '',
                'available_minor'               => $before,
                'principal_contributions_minor' => $principalContributions,
                'tax_contributions_minor'       => $taxAllocation,
                'unattributed_tax_minor'        => $unattributedRowTax,
            );
            // Planned money is consumed even if the later provider call fails, is
            // below Stripe's minimum, or is reduced by debt recovery.
            $principalRemaining -= $principal;
        }
        return array(
            'version'                         => 2,
            'order_id'                        => $orderId,
            'integration_source'              => ( $isWoo ? 'woocommerce' : $integrationSource ),
            'currency'                        => strtolower( $currency ),
            'transfer_taxes'                  => ( $transferTaxes === '1' ? '1' : '0' ),
            'tax_type'                        => ( $taxType === 'all' ? 'all' : 'partial' ),
            'initial_principal_minor'         => $initialPrincipal,
            'initial_tax_minor'               => $initialTax,
            'legacy_global_principal_minor'   => CurrencyHelper::toStripeAmount( $legacyGlobalAmount, $currency ),
            'initial_line_principal_minor'    => $initialLinePrincipal,
            'initial_line_tax_weights'        => $lineTaxWeights,
            'initial_unattributed_tax_weight' => $unattributedTaxWeight,
            'remaining_principal_minor'       => $principalRemaining,
            'rows'                            => $rows,
        );
    }

    /**
     * Allocate an exact minor-unit target proportionally across positive weights,
     * using largest remainder and stable input order for ties.
     *
     * @return array<int,int>
     */
    private static function allocateMinorByWeights( array $weights, int $target, bool $bounded = true ) : array {
        $weights = array_filter( $weights, static function ( $weight ) : bool {
            return is_int( $weight ) && $weight > 0;
        } );
        $total = array_sum( $weights );
        if ( $target < 0 || $bounded && $target > $total || $target > 0 && $total <= 0 ) {
            throw new \RuntimeException('Sequential line contribution target exceeds its source pool.');
        }
        if ( $target === 0 ) {
            return array();
        }
        $allocated = 0;
        $result = array();
        $remainders = array();
        $position = 0;
        foreach ( $weights as $lineId => $weight ) {
            $numerator = $target * $weight;
            $share = intdiv( $numerator, $total );
            $result[$lineId] = $share;
            $allocated += $share;
            $remainders[] = array(
                'line_id'   => $lineId,
                'remainder' => $numerator % $total,
                'position'  => $position++,
            );
        }
        usort( $remainders, static function ( array $a, array $b ) : int {
            return ( $a['remainder'] === $b['remainder'] ? $a['position'] <=> $b['position'] : $b['remainder'] <=> $a['remainder'] );
        } );
        $left = $target - $allocated;
        for ($i = 0; $i < $left; $i++) {
            $result[$remainders[$i]['line_id']]++;
        }
        return array_filter( $result, static function ( int $share ) : bool {
            return $share > 0;
        } );
    }

    /** @return array<int,int> */
    private static function consumeSequentialLinePrincipal( array &$remainingByLine, int $principal ) : array {
        $contributions = self::allocateMinorByWeights( $remainingByLine, $principal );
        foreach ( $contributions as $lineId => $amount ) {
            $remainingByLine[$lineId] -= $amount;
        }
        return $contributions;
    }

    /**
     * Return the durable plugin-owned HMAC key used by sequential money records.
     *
     * WordPress authentication salts can legitimately rotate and are commonly
     * replaced during a site migration. Historical refund evidence must survive
     * both events, so it is signed with a random non-autoloaded option instead.
     * Verification never creates or replaces a missing/invalid key: it fails closed.
     *
     * @since 3.8.4
     */
    private static function sequentialSigningSecret( bool $create = false ) : string {
        $optionName = 'spp_sequential_signing_key';
        $existing = ( function_exists( 'get_option' ) ? get_option( $optionName, '' ) : '' );
        if ( is_string( $existing ) && preg_match( '/^[a-f0-9]{64}$/', $existing ) === 1 ) {
            return $existing;
        }
        if ( !$create || $existing !== '' || !function_exists( 'add_option' ) ) {
            return '';
        }
        try {
            $candidate = bin2hex( random_bytes( 32 ) );
        } catch ( \Throwable $error ) {
            return '';
        }
        // A concurrent request may win add_option(); always trust only the persisted
        // readback and never overwrite an unexpected value.
        add_option(
            $optionName,
            $candidate,
            '',
            'no'
        );
        $stored = get_option( $optionName, '' );
        return ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/', $stored ) === 1 ? $stored : '' );
    }

    /** @since 3.8.4 */
    private function sequentialGlobalPlanIntegrity( array $plan, bool $createSecret = false ) : string {
        unset($plan['integrity']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $plan ) : json_encode( $plan ) );
        $secret = self::sequentialSigningSecret( $createSecret );
        if ( !is_string( $encoded ) || $encoded === '' || $secret === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', 'spp-sequential-global-plan-v2|' . $encoded, $secret );
    }

    /** @since 3.8.4 */
    private function signSequentialGlobalPlan( array $plan ) : array {
        $integrity = $this->sequentialGlobalPlanIntegrity( $plan, true );
        if ( preg_match( '/^[a-f0-9]{64}$/', $integrity ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not create its durable sequential refund signing key.');
        }
        $plan['integrity'] = $integrity;
        return $plan;
    }

    /**
     * New sequential plans are a licensed PRO opt-in. A previously snapshotted
     * sequential order is still replayed exactly even if the license later lapses;
     * this gate is consulted only while choosing a new order's mode.
     *
     * @since 3.8.4
     */
    private function sequentialGlobalSplitsOptedIn( $capturedOption = null ) : bool {
        if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
            return false;
        }
        return false;
    }

    /** @since 3.8.4 */
    private function validateSequentialGlobalPlan( $plan, string $currency, int $orderId ) : bool {
        if ( !is_array( $plan ) || (int) ($plan['version'] ?? 0) !== 2 || !is_int( $plan['order_id'] ?? null ) || (int) $plan['order_id'] !== $orderId || (string) ($plan['integration_source'] ?? '') !== 'woocommerce' || strtolower( (string) ($plan['currency'] ?? '') ) !== strtolower( $currency ) || !in_array( (string) ($plan['transfer_taxes'] ?? ''), array('0', '1'), true ) || !in_array( (string) ($plan['tax_type'] ?? ''), array('partial', 'all'), true ) || !isset( $plan['rows'] ) || !is_array( $plan['rows'] ) || !is_int( $plan['initial_principal_minor'] ?? null ) || !is_int( $plan['initial_tax_minor'] ?? null ) || !is_int( $plan['legacy_global_principal_minor'] ?? null ) || !isset( $plan['initial_line_principal_minor'] ) || !is_array( $plan['initial_line_principal_minor'] ) || !isset( $plan['initial_line_tax_weights'] ) || !is_array( $plan['initial_line_tax_weights'] ) || !is_int( $plan['initial_unattributed_tax_weight'] ?? null ) || !is_int( $plan['remaining_principal_minor'] ?? null ) || (int) $plan['initial_principal_minor'] < 0 || (int) $plan['initial_tax_minor'] < 0 || (int) $plan['legacy_global_principal_minor'] < 0 || (int) $plan['initial_unattributed_tax_weight'] < 0 || (int) $plan['remaining_principal_minor'] < 0 || (int) $plan['remaining_principal_minor'] > (int) $plan['initial_principal_minor'] || !is_string( $plan['integrity'] ?? null ) || preg_match( '/^[a-f0-9]{64}$/', (string) $plan['integrity'] ) !== 1 || $this->sequentialGlobalPlanIntegrity( $plan ) === '' || !hash_equals( $this->sequentialGlobalPlanIntegrity( $plan ), (string) $plan['integrity'] ) ) {
            return false;
        }
        $principalRemaining = (int) $plan['initial_principal_minor'];
        $isWoo = (string) $plan['integration_source'] === 'woocommerce';
        $lineRemaining = array();
        foreach ( $plan['initial_line_principal_minor'] as $lineId => $amount ) {
            if ( !is_int( $lineId ) || $lineId <= 0 || !is_int( $amount ) || $amount < 0 ) {
                return false;
            }
            $lineRemaining[$lineId] = $amount;
        }
        if ( $isWoo ) {
            if ( array_sum( $lineRemaining ) !== $principalRemaining ) {
                return false;
            }
        } elseif ( !empty( $lineRemaining ) ) {
            return false;
        }
        $lineTaxWeights = array();
        foreach ( $plan['initial_line_tax_weights'] as $lineId => $weight ) {
            if ( !is_int( $lineId ) || $lineId <= 0 || !isset( $lineRemaining[$lineId] ) || !is_int( $weight ) || $weight <= 0 ) {
                return false;
            }
            $lineTaxWeights[$lineId] = $weight;
        }
        $unattributedTaxWeight = (int) $plan['initial_unattributed_tax_weight'];
        if ( (string) $plan['transfer_taxes'] === '0' && ((int) $plan['initial_tax_minor'] !== 0 || !empty( $lineTaxWeights ) || $unattributedTaxWeight !== 0) ) {
            return false;
        }
        $seenRuleIds = array();
        foreach ( $plan['rows'] as $row ) {
            if ( !is_array( $row ) ) {
                return false;
            }
            $ruleId = trim( (string) ($row['rule_id'] ?? '') );
            $type = (string) ($row['type'] ?? '');
            $skip = (string) ($row['skip_reason'] ?? '');
            $value = $row['entered_value'] ?? null;
            if ( $ruleId === '' || isset( $seenRuleIds[$ruleId] ) || trim( (string) ($row['stored_id'] ?? '') ) === '' || !in_array( $type, array('percentage', 'amount', 'invalid'), true ) || !in_array( $skip, array(
                '',
                'overdraw',
                'invalid_percentage',
                'invalid_type'
            ), true ) || !is_int( $row['principal_minor'] ?? null ) || !is_int( $row['gross_minor'] ?? null ) || !is_int( $row['tax_minor'] ?? null ) || !isset( $row['principal_contributions_minor'] ) || !is_array( $row['principal_contributions_minor'] ) || !isset( $row['tax_contributions_minor'] ) || !is_array( $row['tax_contributions_minor'] ) || !is_int( $row['unattributed_tax_minor'] ?? null ) || !is_int( $row['available_minor'] ?? null ) || (int) $row['principal_minor'] < 0 || (int) $row['gross_minor'] < 0 || (int) $row['tax_minor'] < 0 || (int) $row['unattributed_tax_minor'] < 0 || (int) $row['gross_minor'] !== (int) $row['principal_minor'] + (int) $row['tax_minor'] || (int) $row['available_minor'] !== $principalRemaining ) {
                return false;
            }
            $seenRuleIds[$ruleId] = true;
            if ( $skip === 'invalid_percentage' ) {
                if ( $type !== 'percentage' || !is_string( $value ) || preg_match( '/^invalid-percentage:(?:float:(?:nan|positive-infinity|negative-infinity)|sha256:[a-f0-9]{64})$/D', $value ) !== 1 || CurrencyHelper::normalizePercentage( $value ) !== null || (int) $row['principal_minor'] !== 0 || (int) $row['gross_minor'] !== 0 || (int) $row['tax_minor'] !== 0 || (int) $row['unattributed_tax_minor'] !== 0 || !empty( $row['principal_contributions_minor'] ) || !empty( $row['tax_contributions_minor'] ) ) {
                    return false;
                }
                continue;
            }
            if ( $skip === 'invalid_type' ) {
                if ( $type !== 'invalid' || !is_string( $value ) || preg_match( '/^invalid-type:sha256:[a-f0-9]{64}$/D', $value ) !== 1 || (int) $row['principal_minor'] !== 0 || (int) $row['gross_minor'] !== 0 || (int) $row['tax_minor'] !== 0 || (int) $row['unattributed_tax_minor'] !== 0 || !empty( $row['principal_contributions_minor'] ) || !empty( $row['tax_contributions_minor'] ) ) {
                    return false;
                }
                continue;
            }
            if ( !in_array( $type, array('percentage', 'amount'), true ) || !is_numeric( $value ) || !is_finite( (float) $value ) || (float) $value <= 0 ) {
                return false;
            }
            $percentage = ( $type === 'percentage' ? CurrencyHelper::normalizePercentage( $value ) : null );
            if ( $type === 'percentage' && $percentage === null ) {
                return false;
            }
            $expectedPrincipal = ( $type === 'percentage' ? max( 0, (int) round( min( (float) $principalRemaining, max( 0.0, $principalRemaining * ($percentage / 100) ) ) ) ) : max( 0, CurrencyHelper::toStripeAmount( (float) $value, $currency ) ) );
            if ( (int) $row['principal_minor'] !== $expectedPrincipal ) {
                return false;
            }
            if ( $skip === 'overdraw' ) {
                if ( $type !== 'amount' || $expectedPrincipal <= $principalRemaining || (int) $row['gross_minor'] !== $expectedPrincipal || (int) $row['tax_minor'] !== 0 || (int) $row['unattributed_tax_minor'] !== 0 || !empty( $row['principal_contributions_minor'] ) || !empty( $row['tax_contributions_minor'] ) ) {
                    return false;
                }
                continue;
            }
            if ( $expectedPrincipal <= 0 || $expectedPrincipal > $principalRemaining ) {
                return false;
            }
            if ( (string) $plan['transfer_taxes'] === '0' && ((int) $row['tax_minor'] !== 0 || (int) $row['unattributed_tax_minor'] !== 0 || !empty( $row['tax_contributions_minor'] )) ) {
                return false;
            }
            if ( $isWoo ) {
                $contributionTotal = 0;
                foreach ( $row['principal_contributions_minor'] as $lineId => $amount ) {
                    if ( !is_int( $lineId ) || $lineId <= 0 || !is_int( $amount ) || $amount <= 0 || !isset( $lineRemaining[$lineId] ) || $amount > $lineRemaining[$lineId] ) {
                        return false;
                    }
                    $contributionTotal += $amount;
                    $lineRemaining[$lineId] -= $amount;
                }
                if ( $contributionTotal !== $expectedPrincipal ) {
                    return false;
                }
                $actualTaxContributions = array();
                foreach ( $row['tax_contributions_minor'] as $lineId => $amount ) {
                    if ( !is_int( $lineId ) || $lineId <= 0 || !isset( $lineTaxWeights[$lineId] ) || !is_int( $amount ) || $amount <= 0 ) {
                        return false;
                    }
                    $actualTaxContributions[$lineId] = $amount;
                }
                $taxWeights = $lineTaxWeights;
                if ( $unattributedTaxWeight > 0 ) {
                    $taxWeights[0] = $unattributedTaxWeight;
                }
                if ( (int) $row['tax_minor'] > 0 && empty( $taxWeights ) ) {
                    return false;
                }
                $expectedTaxAllocation = ( (int) $row['tax_minor'] > 0 ? self::allocateMinorByWeights( $taxWeights, (int) $row['tax_minor'], false ) : array() );
                $expectedUnattributed = (int) ($expectedTaxAllocation[0] ?? 0);
                unset($expectedTaxAllocation[0]);
                ksort( $actualTaxContributions, SORT_NUMERIC );
                ksort( $expectedTaxAllocation, SORT_NUMERIC );
                if ( $actualTaxContributions !== $expectedTaxAllocation || (int) $row['unattributed_tax_minor'] !== $expectedUnattributed ) {
                    return false;
                }
            } elseif ( !empty( $row['principal_contributions_minor'] ) || !empty( $row['tax_contributions_minor'] ) || (int) $row['unattributed_tax_minor'] !== 0 ) {
                return false;
            }
            $principalRemaining -= $expectedPrincipal;
        }
        if ( $principalRemaining !== (int) $plan['remaining_principal_minor'] ) {
            return false;
        }
        if ( $isWoo && array_sum( $lineRemaining ) !== $principalRemaining ) {
            return false;
        }
        return true;
    }

    /** @since 3.8.4 */
    private static function sequentialContributionIntegrity( array $association, bool $createSecret = false ) : string {
        unset($association['integrity']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $association ) : json_encode( $association ) );
        $secret = self::sequentialSigningSecret( $createSecret );
        if ( !is_string( $encoded ) || $encoded === '' || $secret === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', 'spp-sequential-contribution-v1|' . $encoded, $secret );
    }

    /**
     * Bind one successful provider transfer to the exact ordered-line principal
     * and tax components that funded it. Cross-currency settlement and any debt
     * withholding are proportionally reflected before the association is signed.
     *
     * @return string Signed JSON stored atomically with the transfer-log row.
     */
    private function buildSequentialContributionAssociation(
        array $signedPlan,
        array $planRow,
        array $result,
        int $orderId,
        string $orderCurrency
    ) : string {
        $transferId = (string) ($result['transfer_id'] ?? '');
        $principalWeights = (array) ($planRow['principal_contributions_minor'] ?? array());
        $taxWeights = (array) ($planRow['tax_contributions_minor'] ?? array());
        $unattributedTax = (int) ($planRow['unattributed_tax_minor'] ?? 0);
        $componentWeights = array();
        foreach ( $principalWeights as $lineId => $amount ) {
            if ( is_int( $lineId ) && $lineId > 0 && is_int( $amount ) && $amount > 0 ) {
                $componentWeights['p:' . $lineId] = $amount;
            }
        }
        foreach ( $taxWeights as $lineId => $amount ) {
            if ( is_int( $lineId ) && $lineId > 0 && is_int( $amount ) && $amount > 0 ) {
                $componentWeights['t:' . $lineId] = $amount;
            }
        }
        if ( $unattributedTax > 0 ) {
            $componentWeights['u'] = $unattributedTax;
        }
        if ( strpos( $transferId, 'tr_' ) !== 0 || empty( $componentWeights ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not bind the sequential transfer to its ordered-line contribution map.');
        }
        $settlementCurrency = ( $this->settlementCurrency !== '' ? strtolower( $this->settlementCurrency ) : strtolower( $orderCurrency ) );
        $sentMinor = CurrencyHelper::toStripeAmount( (float) ($result['sent_major'] ?? 0), $settlementCurrency );
        if ( $sentMinor <= 0 ) {
            throw new DeferredMoneyOperationException('Split Pay could not derive a positive reversible amount from the successful sequential transfer.');
        }
        $componentAllocation = self::allocateMinorByWeights( $componentWeights, $sentMinor, false );
        $principalContributions = array();
        $taxContributions = array();
        $unattributedMinor = 0;
        foreach ( $componentAllocation as $component => $amount ) {
            if ( $component === 'u' ) {
                $unattributedMinor = $amount;
                continue;
            }
            if ( preg_match( '/^([pt]):([1-9][0-9]*)$/', (string) $component, $match ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay generated an invalid sequential transfer component.');
            }
            $lineId = (int) $match[2];
            if ( $match[1] === 'p' ) {
                $principalContributions[$lineId] = $amount;
            } else {
                $taxContributions[$lineId] = $amount;
            }
        }
        $association = array(
            'version'                       => 1,
            'order_id'                      => $orderId,
            'transfer_id'                   => $transferId,
            'currency'                      => $settlementCurrency,
            'rule_id'                       => (string) ($planRow['rule_id'] ?? ''),
            'plan_integrity'                => (string) ($signedPlan['integrity'] ?? ''),
            'reversible_minor'              => $sentMinor,
            'principal_contributions_minor' => $principalContributions,
            'tax_contributions_minor'       => $taxContributions,
            'unattributed_minor'            => $unattributedMinor,
        );
        $association['integrity'] = self::sequentialContributionIntegrity( $association, true );
        if ( preg_match( '/^[a-f0-9]{64}$/', (string) $association['integrity'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not sign the sequential transfer contribution map.');
        }
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $association ) : json_encode( $association ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode the sequential transfer contribution map.');
        }
        return $encoded;
    }

    /**
     * Decode and verify a transfer-bound line-contribution association.
     *
     * @return array<string,mixed>|null
     */
    private static function verifiedSequentialContributionAssociation( array $transfer, int $orderId, string $currency ) : ?array {
        $raw = $transfer['sequential_contributions'] ?? '';
        if ( !is_string( $raw ) || trim( $raw ) === '' ) {
            return null;
        }
        $association = json_decode( $raw, true );
        $transferId = (string) ($transfer['transfer_id'] ?? '');
        if ( !is_array( $association ) || (int) ($association['version'] ?? 0) !== 1 || !is_int( $association['order_id'] ?? null ) || (int) $association['order_id'] !== $orderId || (string) ($association['transfer_id'] ?? '') !== $transferId || strpos( $transferId, 'tr_' ) !== 0 || strtolower( (string) ($association['currency'] ?? '') ) !== strtolower( $currency ) || trim( (string) ($association['rule_id'] ?? '') ) === '' || preg_match( '/^[a-f0-9]{64}$/', (string) ($association['plan_integrity'] ?? '') ) !== 1 || !is_int( $association['reversible_minor'] ?? null ) || (int) $association['reversible_minor'] <= 0 || !isset( $association['principal_contributions_minor'] ) || !is_array( $association['principal_contributions_minor'] ) || !isset( $association['tax_contributions_minor'] ) || !is_array( $association['tax_contributions_minor'] ) || !is_int( $association['unattributed_minor'] ?? null ) || (int) $association['unattributed_minor'] < 0 || !is_string( $association['integrity'] ?? null ) || preg_match( '/^[a-f0-9]{64}$/', (string) $association['integrity'] ) !== 1 || self::sequentialContributionIntegrity( $association ) === '' || !hash_equals( self::sequentialContributionIntegrity( $association ), (string) $association['integrity'] ) ) {
            return null;
        }
        $total = (int) $association['unattributed_minor'];
        foreach ( array('principal_contributions_minor', 'tax_contributions_minor') as $mapName ) {
            foreach ( $association[$mapName] as $lineId => $amount ) {
                if ( !is_int( $lineId ) || $lineId <= 0 || !is_int( $amount ) || $amount <= 0 ) {
                    return null;
                }
                $total += $amount;
            }
        }
        $loggedMinor = CurrencyHelper::toStripeAmount( (float) ($transfer['transfer_amount'] ?? 0), $currency );
        if ( $total !== (int) $association['reversible_minor'] || $total !== $loggedMinor ) {
            return null;
        }
        return $association;
    }

    /** Exact half-up proportional allocation for non-negative minor units. */
    private static function proportionalMinor( int $amount, int $numerator, int $denominator ) : int {
        if ( $amount <= 0 || $numerator <= 0 || $denominator <= 0 ) {
            return 0;
        }
        $numerator = min( $numerator, $denominator );
        return intdiv( $amount * $numerator + intdiv( $denominator, 2 ), $denominator );
    }

    /**
     * Cumulative economic target for one signed sequential transfer at one exact
     * refund-history prefix.
     *
     * @return int|null
     */
    public static function sequentialRefundTargetMinor( array $association, array $state ) : ?int {
        if ( !is_int( $association['reversible_minor'] ?? null ) || (int) $association['reversible_minor'] <= 0 || !isset( $association['principal_contributions_minor'], $association['tax_contributions_minor'] ) || !is_array( $association['principal_contributions_minor'] ) || !is_array( $association['tax_contributions_minor'] ) || !is_int( $state['order_gross_minor'] ?? null ) || !is_int( $state['explicit_refund_minor'] ?? null ) || !is_int( $state['amount_only_refund_minor'] ?? null ) || !isset( $state['lines'] ) || !is_array( $state['lines'] ) ) {
            return null;
        }
        $orderGross = (int) $state['order_gross_minor'];
        $explicitRefund = (int) $state['explicit_refund_minor'];
        $amountOnlyRefund = (int) $state['amount_only_refund_minor'];
        if ( $orderGross < 1 || $explicitRefund < 0 || $amountOnlyRefund < 0 || $explicitRefund + $amountOnlyRefund > $orderGross ) {
            return null;
        }
        $explicitTarget = 0;
        $componentMaps = array(array(
            'association' => 'principal_contributions_minor',
            'original'    => 'original_principal_minor',
            'refunded'    => 'refunded_principal_minor',
        ), array(
            'association' => 'tax_contributions_minor',
            'original'    => 'original_tax_minor',
            'refunded'    => 'refunded_tax_minor',
        ));
        foreach ( $componentMaps as $component ) {
            foreach ( $association[$component['association']] as $lineId => $contribution ) {
                if ( !is_int( $lineId ) || $lineId <= 0 || !is_int( $contribution ) || $contribution <= 0 ) {
                    return null;
                }
                $line = $state['lines'][$lineId] ?? null;
                if ( null === $line ) {
                    continue;
                }
                $original = $line[$component['original']] ?? null;
                $refunded = $line[$component['refunded']] ?? null;
                if ( !is_int( $original ) || !is_int( $refunded ) || $original < 0 || $refunded < 0 || $refunded > $original || $refunded > 0 && $original === 0 ) {
                    return null;
                }
                $explicitTarget += self::proportionalMinor( $contribution, $refunded, $original );
            }
        }
        $reversible = (int) $association['reversible_minor'];
        $explicitTarget = min( $reversible, $explicitTarget );
        $remainingOrder = $orderGross - $explicitRefund;
        $remainingTransfer = $reversible - $explicitTarget;
        $genericTarget = self::proportionalMinor( $remainingTransfer, $amountOnlyRefund, $remainingOrder );
        return min( $reversible, $explicitTarget + $genericTarget );
    }

    /** @since 3.8.4 */
    private static function sequentialRefundPlanIntegrity( array $plan, bool $createSecret = false ) : string {
        unset($plan['integrity']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $plan ) : json_encode( $plan ) );
        $secret = self::sequentialSigningSecret( $createSecret );
        if ( !is_string( $encoded ) || $encoded === '' || $secret === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', 'spp-sequential-refund-plan-v1|' . $encoded, $secret );
    }

    /** @return string */
    private static function sequentialRefundStateHash( array $state ) {
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $state ) : json_encode( $state ) );
        return ( is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $encoded ) : '' );
    }

    /**
     * Build or validate the immutable signed per-refund delta plan used by both Woo
     * refund execution paths. A non-empty stored plan is never replaced.
     *
     * @return array<string,mixed>|null
     */
    public static function prepareSequentialRefundPlan(
        array $transfers,
        array $refundState,
        int $orderId,
        int $refundId,
        string $currency,
        string $storedPlanJson = ''
    ) : ?array {
        $currency = strtolower( $currency );
        $stateHash = self::sequentialRefundStateHash( $refundState );
        if ( $orderId <= 0 || $refundId <= 0 || (int) ($refundState['refund_id'] ?? 0) !== $refundId || preg_match( '/^[a-z]{3}$/', $currency ) !== 1 || preg_match( '/^[a-f0-9]{64}$/', $stateHash ) !== 1 || !isset( $refundState['before'], $refundState['through'], $refundState['history_cutoff'] ) ) {
            return null;
        }
        $associations = array();
        foreach ( $transfers as $transfer ) {
            $type = (int) ($transfer['transfer_type'] ?? 0);
            $raw = $transfer['sequential_contributions'] ?? '';
            if ( in_array( $type, array(1, 2), true ) ) {
                $association = self::verifiedSequentialContributionAssociation( $transfer, $orderId, $currency );
                if ( null === $association ) {
                    return null;
                }
                $transferId = (string) $association['transfer_id'];
                if ( isset( $associations[$transferId] ) ) {
                    return null;
                }
                $associations[$transferId] = $association;
            } elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
                return null;
            }
        }
        ksort( $associations );
        if ( trim( $storedPlanJson ) !== '' ) {
            $plan = json_decode( $storedPlanJson, true );
            if ( !is_array( $plan ) || (int) ($plan['version'] ?? 0) !== 1 || !is_int( $plan['order_id'] ?? null ) || (int) $plan['order_id'] !== $orderId || !is_int( $plan['refund_id'] ?? null ) || (int) $plan['refund_id'] !== $refundId || (string) ($plan['currency'] ?? '') !== $currency || (string) ($plan['state_hash'] ?? '') !== $stateHash || (array) ($plan['history_cutoff'] ?? array()) !== (array) $refundState['history_cutoff'] || !isset( $plan['rows'] ) || !is_array( $plan['rows'] ) || preg_match( '/^[a-f0-9]{64}$/', (string) ($plan['integrity'] ?? '') ) !== 1 || self::sequentialRefundPlanIntegrity( $plan ) === '' || !hash_equals( self::sequentialRefundPlanIntegrity( $plan ), (string) $plan['integrity'] ) ) {
                return null;
            }
            $seen = array();
            foreach ( $plan['rows'] as $row ) {
                $transferId = (string) ($row['transfer_id'] ?? '');
                if ( !isset( $associations[$transferId] ) || isset( $seen[$transferId] ) || (string) ($row['association_integrity'] ?? '') !== (string) $associations[$transferId]['integrity'] || !is_int( $row['target_before_minor'] ?? null ) || !is_int( $row['target_through_minor'] ?? null ) || !is_int( $row['owed_delta_minor'] ?? null ) || (int) $row['target_before_minor'] < 0 || (int) $row['target_through_minor'] < (int) $row['target_before_minor'] || (int) $row['target_through_minor'] > (int) $associations[$transferId]['reversible_minor'] || (int) $row['owed_delta_minor'] !== (int) $row['target_through_minor'] - (int) $row['target_before_minor'] ) {
                    return null;
                }
                $seen[$transferId] = true;
            }
            return ( count( $seen ) === count( $associations ) ? $plan : null );
        }
        $rows = array();
        foreach ( $associations as $transferId => $association ) {
            $beforeTarget = self::sequentialRefundTargetMinor( $association, (array) $refundState['before'] );
            $throughTarget = self::sequentialRefundTargetMinor( $association, (array) $refundState['through'] );
            if ( null === $beforeTarget || null === $throughTarget || $throughTarget < $beforeTarget ) {
                return null;
            }
            $rows[] = array(
                'transfer_id'           => $transferId,
                'association_integrity' => (string) $association['integrity'],
                'target_before_minor'   => $beforeTarget,
                'target_through_minor'  => $throughTarget,
                'owed_delta_minor'      => $throughTarget - $beforeTarget,
            );
        }
        $plan = array(
            'version'        => 1,
            'order_id'       => $orderId,
            'refund_id'      => $refundId,
            'currency'       => $currency,
            'history_cutoff' => $refundState['history_cutoff'],
            'state_hash'     => $stateHash,
            'rows'           => $rows,
        );
        $plan['integrity'] = self::sequentialRefundPlanIntegrity( $plan, true );
        return ( preg_match( '/^[a-f0-9]{64}$/', (string) $plan['integrity'] ) === 1 ? $plan : null );
    }

    /**
     * Preflight every sequential global row before a line-item refund mutates the
     * provider. Missing/corrupt associations stop the entire refund batch, so an
     * earlier row can never reverse before a later invalid row is discovered.
     */
    public static function sequentialLineRefundRowsAreSafe(
        array $transfers,
        array $lineRefundMap,
        int $orderId,
        string $currency
    ) : bool {
        if ( ($lineRefundMap['line_map_complete'] ?? null) !== true || !isset( $lineRefundMap['lines'] ) || !is_array( $lineRefundMap['lines'] ) ) {
            return false;
        }
        $mapsToValidate = array('lines');
        if ( ($lineRefundMap['sequential_cumulative'] ?? null) === true ) {
            foreach ( array('line_principal', 'line_tax') as $mapName ) {
                if ( !isset( $lineRefundMap[$mapName] ) || !is_array( $lineRefundMap[$mapName] ) ) {
                    return false;
                }
                $mapsToValidate[] = $mapName;
            }
            $state = $lineRefundMap['sequential_refund_state'] ?? null;
            if ( !is_array( $state ) || (int) ($state['version'] ?? 0) !== 1 || !isset( $state['before'], $state['through'], $state['history_cutoff'] ) ) {
                return false;
            }
        }
        foreach ( $mapsToValidate as $mapName ) {
            foreach ( $lineRefundMap[$mapName] as $lineId => $fraction ) {
                if ( !is_int( $lineId ) || $lineId <= 0 || !is_numeric( $fraction ) || (float) $fraction < 0 || (float) $fraction > 1 ) {
                    return false;
                }
            }
        }
        foreach ( $transfers as $transfer ) {
            $type = (int) ($transfer['transfer_type'] ?? 0);
            $raw = $transfer['sequential_contributions'] ?? '';
            if ( in_array( $type, array(1, 2), true ) ) {
                if ( null === self::verifiedSequentialContributionAssociation( $transfer, $orderId, $currency ) ) {
                    return false;
                }
            } elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
                return false;
            }
        }
        return true;
    }

    /**
     * An already_succeeded result writes no duplicate log row. Require the
     * original row's exact signed association to be readable before a sequential
     * batch can treat that provider-deduped leg as complete.
     */
    private function existingSequentialAssociationProvesLeg(
        int $orderId,
        string $integrationSource,
        string $destination,
        string $ruleId,
        int $executedPlanMinor,
        string $orderCurrency
    ) : bool {
        $settlementCurrency = ( $this->settlementCurrency !== '' ? $this->settlementCurrency : $orderCurrency );
        if ( $executedPlanMinor < 1 ) {
            return false;
        }
        foreach ( $this->logger->getTransfersByOrderId( $orderId, $integrationSource ) as $transfer ) {
            if ( (string) ($transfer['transfer_destination'] ?? '') !== $destination || !in_array( (int) ($transfer['transfer_type'] ?? 0), array(1, 2), true ) ) {
                continue;
            }
            $loggedGross = CurrencyHelper::toStripeAmount( (float) ($transfer['transfer_amount'] ?? 0) + (float) ($transfer['recovered_amount'] ?? 0), $settlementCurrency );
            if ( $loggedGross !== $executedPlanMinor ) {
                continue;
            }
            $association = self::verifiedSequentialContributionAssociation( $transfer, $orderId, $settlementCurrency );
            if ( is_array( $association ) && (string) $association['rule_id'] === $ruleId ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Acquire a per-order MySQL named lock around a unit of work and release it
     * on every exit path. Returns the work() result if the lock is acquired, or
     * a synthetic 'already_in_progress' result row if another connection holds
     * the lock right now.
     *
     * sc-CONCURRENCY (2026-05-24, payments-grade hardening): without this,
     * two simultaneous webhook deliveries for the same order both pass
     * isTransferProcessed()=false at the same instant and both fire transfers
     * — vendor gets paid 2× and the platform eats the loss.
     *
     * GET_LOCK semantics:
     *   - Connection-scoped — a single PHP-FPM worker can re-enter (we don't,
     *     but the property is reassuring).
     *   - Returns 1 on acquire, 0 on timeout (we use timeout=0 = "try once").
     *   - RELEASE_LOCK in finally guarantees release on any exception path.
     *   - Survives across PHP-FPM workers because each gets a distinct MySQL
     *     connection — so concurrent webhook deliveries genuinely serialize
     *     even if they hit different PHP processes.
     *
     * @param int $orderId
     * @param callable():array $work
     * @return array
     */
    private static function withOrderLock( int $orderId, callable $work ) : array {
        global $wpdb;
        if ( !isset( $wpdb ) || !is_object( $wpdb ) || !method_exists( $wpdb, 'prepare' ) || !method_exists( $wpdb, 'get_var' ) || !method_exists( $wpdb, 'query' ) ) {
            // Unit-test environment without wpdb: skip locking, run work directly.
            return $work();
        }
        $lockName = 'spp_xfer_' . $orderId;
        $platform_lock_owned = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_owned';
        $multiple_named_locks = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_database_supports_multiple_named_locks';
        $platform_is_money_lock = function_exists( $platform_lock_owned ) && function_exists( $multiple_named_locks ) && $platform_lock_owned() && !$multiple_named_locks();
        $order_lock_acquired = false;
        if ( $platform_is_money_lock ) {
            // MySQL <5.7.5 and MariaDB <10.0.2 retain only one named lock per
            // connection. The already-owned per-site platform lock is stronger
            // than this per-order mutex, so keep it instead of replacing it.
            $got = 1;
        } else {
            $got = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lockName ) );
            $order_lock_acquired = 1 === $got;
        }
        if ( 1 !== $got ) {
            self::log( sprintf( 'Order %d: another worker holds the transfer lock — skipping this invocation.', $orderId ) );
            // audit P2-4 — concurrent-race spec asserts exactly-one of
            // the parallel webhooks fired transfers; this branch is the
            // loser side, observable via the counter.
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'transfer_lock_contended' );
            }
            return [[
                'status'   => 'already_in_progress',
                'order_id' => $orderId,
            ]];
        }
        // audit P2-4 — winner side of the race lock.
        $money_lock_enter = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_money_lock_enter';
        if ( function_exists( $money_lock_enter ) ) {
            $money_lock_enter( $lockName );
        }
        try {
            // The request-local context is already active before callbacks run.
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'transfer_lock_acquired' );
            }
            return $work();
        } finally {
            try {
                if ( $order_lock_acquired ) {
                    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
                }
            } finally {
                $money_lock_leave = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_money_lock_leave';
                if ( function_exists( $money_lock_leave ) ) {
                    $money_lock_leave( $lockName );
                }
                if ( function_exists( 'do_action' ) ) {
                    do_action( 'pts_increment_counter', 'transfer_lock_released' );
                }
            }
        }
    }

    /**
     * READ (without advancing) the per-order Stripe idempotency-attempt salt.
     *
     * Returns the current attempt counter, defaulting to 1 (so the first batch
     * uses `a1`) when no `_spp_idem_attempt` meta exists yet. It does NOT write —
     * advancing the salt is the exclusive job of a genuine retry (see
     * bumpAttemptSalt()).
     *
     * 3.7.5 (sc-DUP-XFER): this read-only behaviour is the crux of the duplicate-
     * transfer fix. The salt MUST stay identical across a double-fire of the same
     * operation so both deliveries send the same Stripe idempotency key and Stripe
     * dedupes the replay. Pre-3.7.5 the engine BUMPED this counter on every
     * processTransfers() call, so two fires got two different keys and Stripe
     * created two real transfers (order 2288 double-pay).
     *
     * @param bool $fresh Bypass a potentially stale adapter object when advancing
     *                    a genuine retry.
     * @return int Current attempt number (>=1).
     */
    private function readAttemptSalt( OrderAdapterInterface $orderAdapter, bool $fresh = false ) : int {
        $current = (int) (( $fresh && method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( '_spp_idem_attempt' ) : $orderAdapter->getOrderMeta( '_spp_idem_attempt' ) ));
        return ( $current >= 1 ? $current : 1 );
    }

    /**
     * ADVANCE the per-order Stripe idempotency-attempt salt — called ONLY when a
     * genuine retry is initiated (manual "Retry Split Pay Transfers" order action
     * or the automatic all-fail Action-Scheduler retry), where the done-flag is
     * also cleared. Persisted in order meta `_spp_idem_attempt` so the retry's
     * sub-transfer idempotency keys differ from the prior attempt's.
     *
     * Why a retry needs a FRESH key (and a double-fire must NOT advance):
     * Stripe's v1 Transfers API caches the response for an idempotency key — a
     * repeated key replays the saved response, INCLUDING a saved error. So a
     * retry of a sub-transfer that previously FAILED must use a new key to
     * actually re-execute; while two deliveries of the SAME (not-yet-retried)
     * operation must reuse the key so Stripe returns the original transfer (or
     * idempotency_key_in_use) instead of duplicating. Production evidence for the
     * retry side: a production store on 2026-05 — three transfers failed
     * on first attempt (destination-capability errors), the order moved
     * Processing → Completed, SPP retried; with a fresh salt the retry re-executes
     * cleanly instead of replaying the cached failure.
     *
     * Public so the WooCommerce/FluentCart retry entry points can advance the salt
     * at the exact moment they clear the done-flag.
     *
     * @param int|null $reservedAttempt Resume this exact retry generation instead
     *                                  of allocating another one. Used only by a
     *                                  secret-free deferred replay after the target
     *                                  generation may already have been persisted.
     * @param int|null $targetAttempt   Receives the exact generation selected before
     *                                  any write, including when persistence/readback
     *                                  then fails.
     * @return string e.g. "a2", "a3". Always non-empty.
     * @throws DeferredMoneyOperationException When the next salt cannot be
     *         durably persisted and read back before provider work begins.
     */
    public function bumpAttemptSalt( OrderAdapterInterface $orderAdapter ) : string {
        $current = $this->readAttemptSalt( $orderAdapter );
        $next = $current + 1;
        try {
            $orderAdapter->setOrderMeta( '_spp_idem_attempt', (string) $next );
        } catch ( \Throwable $e ) {
            // Preserve the exact 3.8.3 public compatibility behavior. Built-in
            // durable retries use bumpAttemptSaltForReservation() below and fail
            // closed before provider work when persistence cannot be proved.
            self::log( sprintf( 'bumpAttemptSalt: could not persist _spp_idem_attempt for order %d: %s', $orderAdapter->getOrderId(), $e->getMessage() ) );
        }
        return 'a' . $next;
    }

    /**
     * Advance or resume an explicitly reserved retry generation.
     *
     * This additive entry point keeps bumpAttemptSalt() at its exact 3.8.3
     * signature for existing child overrides and named-argument callers.
     *
     * @since 3.8.4
     */
    public function bumpAttemptSaltForReservation( OrderAdapterInterface $orderAdapter, ?int $reservedAttempt = null, ?int &$targetAttempt = null ) : string {
        $read = static function () use($orderAdapter) {
            return ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( '_spp_idem_attempt' ) : $orderAdapter->getOrderMeta( '_spp_idem_attempt' ) );
        };
        $write = static function ( string $value ) use($orderAdapter) : void {
            $orderAdapter->setOrderMeta( '_spp_idem_attempt', $value );
        };
        return self::advanceAttemptSalt(
            $orderAdapter->getOrderId(),
            $read,
            $write,
            $reservedAttempt,
            $targetAttempt
        );
    }

    /**
     * Canonical fail-closed retry-salt persistence primitive.
     *
     * Both the modern adapters and the retained unhooked legacy controller
     * delegate here. A deferred replay may name its previously reserved target;
     * current=target means the earlier write succeeded and is reused, while
     * current=target-1 safely completes the interrupted write. Any other state
     * fails closed before provider work.
     *
     * @param int      $orderId        Internal order id, used only for logging.
     * @param callable $readFresh      Fresh durable-meta reader.
     * @param callable $writeDurable   Durable-meta writer.
     * @param int|null $reservedAttempt Exact retry generation to resume.
     * @param int|null $targetAttempt  Receives the chosen target before writing.
     * @return string e.g. "a2", "a3".
     * @throws DeferredMoneyOperationException On every read, write, or verification
     *         failure and on an impossible generation transition.
     */
    public static function advanceAttemptSalt(
        int $orderId,
        callable $readFresh,
        callable $writeDurable,
        ?int $reservedAttempt = null,
        ?int &$targetAttempt = null
    ) : string {
        if ( $orderId <= 0 ) {
            throw new DeferredMoneyOperationException('Split Pay could not identify the order for a safe Stripe retry key. No transfer was attempted.');
        }
        try {
            $storedCurrent = $readFresh();
        } catch ( \Throwable $e ) {
            self::log( sprintf( 'bumpAttemptSalt: could not freshly read _spp_idem_attempt for order %d: %s', $orderId, $e->getMessage() ) );
            throw new DeferredMoneyOperationException('Split Pay could not safely read the current Stripe retry key. No transfer was attempted.', 0, $e);
        }
        $current = (int) $storedCurrent;
        $current = ( $current >= 1 ? $current : 1 );
        $next = ( null === $reservedAttempt ? $current + 1 : $reservedAttempt );
        $targetAttempt = $next;
        if ( $next < 2 || $current !== $next && $current !== $next - 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an unexpected Stripe retry-key generation. No transfer was attempted.');
        }
        // The earlier delivery persisted the target but failed while saving or
        // verifying the surrounding retry state. Reuse it; never allocate target+1.
        if ( $current === $next ) {
            return 'a' . $next;
        }
        try {
            $writeDurable( (string) $next );
        } catch ( \Throwable $e ) {
            self::log( sprintf( 'bumpAttemptSalt: could not persist _spp_idem_attempt for order %d: %s', $orderId, $e->getMessage() ) );
            throw new DeferredMoneyOperationException('Split Pay could not safely save a fresh Stripe retry key. No transfer was attempted.', 0, $e);
        }
        try {
            $storedAttempt = $readFresh();
        } catch ( \Throwable $e ) {
            self::log( sprintf( 'bumpAttemptSalt: could not read back _spp_idem_attempt for order %d: %s', $orderId, $e->getMessage() ) );
            throw new DeferredMoneyOperationException('Split Pay could not verify the fresh Stripe retry key. No transfer was attempted.', 0, $e);
        }
        $storedAttemptString = trim( (string) $storedAttempt );
        if ( preg_match( '/^[1-9][0-9]*$/', $storedAttemptString ) !== 1 || (int) $storedAttemptString !== $next ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify the fresh Stripe retry key. No transfer was attempted.');
        }
        return 'a' . $next;
    }

    public function processTransfers(
        OrderAdapterInterface $orderAdapter,
        GatewayAdapterInterface $gateway,
        string $integrationSource = 'woocommerce',
        ?string $chargeIdOverride = null
    ) : array {
        // Opt-in error reports (3.9.0): count what happened, after the fact. The
        // observer is a no-op unless the store said yes, never throws, and never
        // changes the results or the exception the caller receives.
        try {
            $results = $this->processTransfersUnobserved(
                $orderAdapter,
                $gateway,
                $integrationSource,
                $chargeIdOverride
            );
        } catch ( \Throwable $error ) {
            if ( class_exists( ErrorReports::class ) ) {
                ErrorReports::observeTransferException( $error );
            }
            throw $error;
        }
        if ( class_exists( ErrorReports::class ) ) {
            ErrorReports::observeTransferResults( $results );
        }
        return $results;
    }

    private function processTransfersUnobserved(
        OrderAdapterInterface $orderAdapter,
        GatewayAdapterInterface $gateway,
        string $integrationSource,
        ?string $chargeIdOverride
    ) : array {
        $orderId = $orderAdapter->getOrderId();
        // Extensibility (3.7.5): early veto for the order→transfer entry point.
        // Evaluated before the per-order lock is acquired and before any side
        // effect (charge lookup, transfer creation, log writes). Default is
        // true, so with no callback attached every order is processed exactly
        // as today; a callback returning false makes the engine a no-op for
        // that order (returns an empty result set, like an order with nothing
        // to transfer). Lets integrators skip split processing for specific
        // orders (e.g. by gateway, customer, or custom meta) without forking.
        if ( function_exists( 'apply_filters' ) && !apply_filters( 'spp_should_process_order', true, $orderId ) ) {
            return [];
        }
        $platform_lock_acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
        $platform_lock_release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
        global $wpdb;
        if ( !function_exists( $platform_lock_acquire ) || !function_exists( $platform_lock_release ) || !is_object( $wpdb ) || !isset( $wpdb->prefix ) || !method_exists( $wpdb, 'prepare' ) || !method_exists( $wpdb, 'get_var' ) || !method_exists( $wpdb, 'query' ) ) {
            return self::withOrderLock( $orderId, function () use(
                $orderAdapter,
                $gateway,
                $integrationSource,
                $chargeIdOverride,
                $orderId
            ) {
                return $this->processTransfersLocked(
                    $orderAdapter,
                    $gateway,
                    $integrationSource,
                    $chargeIdOverride,
                    $orderId
                );
            } );
        }
        if ( !$platform_lock_acquire( 10 ) ) {
            self::log( sprintf( 'Order %d: platform settings are being updated — no transfer was attempted; this order remains retryable.', $orderId ) );
            $orderAdapter->addOrderNote( 'Split Pay: platform settings are being updated, so no transfer was attempted. This order remains retryable.' );
            return [[
                'status'    => 'platform_state_busy',
                'order_id'  => $orderId,
                'retryable' => true,
            ]];
        }
        try {
            // The StripeService is constructed by the integration before this
            // method is called. Re-read the gateway key after winning the lock
            // and reject a stale service rather than mixing one key generation
            // with another generation's connected-account catalog.
            $currentSecretKey = '';
            if ( method_exists( $gateway, 'getTransferSecretKey' ) ) {
                $currentSecretKey = (string) $gateway->getTransferSecretKey();
            }
            if ( '' === $currentSecretKey && method_exists( $gateway, 'getSecretKey' ) ) {
                $currentSecretKey = (string) $gateway->getSecretKey();
            }
            $engineSecretKey = $this->stripe->getSecretKey();
            if ( '' === $currentSecretKey || '' === $engineSecretKey || !hash_equals( $currentSecretKey, $engineSecretKey ) ) {
                self::log( sprintf( 'Order %d: the platform key changed while this transfer was starting — no transfer was attempted; this order remains retryable.', $orderId ) );
                $orderAdapter->addOrderNote( 'Split Pay: the platform key changed while this transfer was starting, so no transfer was attempted. This order remains retryable.' );
                return [[
                    'status'    => 'platform_state_changed',
                    'order_id'  => $orderId,
                    'retryable' => true,
                ]];
            }
            return self::withOrderLock( $orderId, function () use(
                $orderAdapter,
                $gateway,
                $integrationSource,
                $chargeIdOverride,
                $orderId
            ) {
                return $this->processTransfersLocked(
                    $orderAdapter,
                    $gateway,
                    $integrationSource,
                    $chargeIdOverride,
                    $orderId
                );
            } );
        } finally {
            $platform_lock_release();
        }
    }

    /** 3.8.8 — the charge's balance transaction id when Stripe has attached one, else ''. */
    private static function chargeBalanceTransactionId( $charge ) : string {
        return ( isset( $charge->balance_transaction ) && is_string( $charge->balance_transaction ) ? trim( (string) $charge->balance_transaction ) : '' );
    }

    /**
     * 3.8.8 — does this run need the charge's balance transaction before it may send
     * anything? Yes for a vendor-fee order (the exact processing fee lives on it), and
     * when the platform's default currency differs from the charge currency (the
     * sc-7410 settlement check). A same-currency platform without vendor fees does not
     * need it. When the platform account or its currency cannot be read, behaviour
     * stays exactly as before 3.8.8 (no deferral).
     *
     * The platform account read here is kept for the rest of the run, so the later
     * platform-identity read reuses it instead of asking Stripe twice.
     */
    private function settlementRecordRequired( string $chargeCurrency ) : bool {
        if ( $this->vendorFeeEvidenceRequired ) {
            return true;
        }
        try {
            $this->runPlatformAccount = $this->stripe->retrieveAccount( 'self' );
        } catch ( \Throwable $e ) {
            $this->runPlatformAccount = null;
            self::log( '3.8.8: could not read the platform account to check its settlement currency: ' . $e->getMessage() );
            return false;
        }
        $platformCurrency = strtolower( trim( (string) ($this->runPlatformAccount->default_currency ?? '') ) );
        return $platformCurrency !== '' && $platformCurrency !== strtolower( $chargeCurrency );
    }

    private function processTransfersLocked(
        OrderAdapterInterface $orderAdapter,
        GatewayAdapterInterface $gateway,
        string $integrationSource,
        ?string $chargeIdOverride,
        int $orderId
    ) : array {
        $results = [];
        $this->activeOrderAdapter = $orderAdapter;
        $this->activeIntegrationSource = $integrationSource;
        $this->activeWooTransferManifestLegs = array();
        $this->activeWooTransferManifestAttempt = 0;
        $this->activeVendorFeeAllocation = null;
        $this->activeVendorFeeAllocationOwner = null;
        $this->activeVendorFeeAllocationLegs = array();
        $this->activeVendorFeeRuntimeMinimums = array();
        $this->vendorFeeBalanceEvidence = null;
        $this->vendorFeeEvidenceRequired = false;
        $this->runPlatformAccount = null;
        $this->vendorFeeSnapshotMayBeCreated = false;
        $this->vendorFeeFinalProviderZeroProofRequired = false;
        $this->activeVendorFeeLegacyMigrationScope = null;
        // 3.8.0 (Transfer Confirmation email regression fix): start a fresh
        // categorized breakdown for this batch. Each recordResult() call below
        // appends its row to the matching bucket; maybeSendTransferConfirmationEmail()
        // dispatches the whole structure once the batch succeeds. Buckets mirror the
        // keys the email templates read (legacy `global_shippint_transfer` spelling
        // preserved on purpose).
        $this->emailTransferData = [
            'global_transfer'           => [],
            'global_shippint_transfer'  => [],
            'product_transfer'          => [],
            'product_shipping_transfer' => [],
            'product_extras_transfer'   => [],
        ];
        // 3.7.5 (sc-DUP-XFER): the order-processed guard is now checked INSIDE the
        // per-order lock (this method runs under withOrderLock), and it is read
        // FRESH from the database — bypassing the persistent object cache (Redis on
        // Cloudways) that served a stale `is_transfer_process_done=0` to the second
        // of two near-simultaneous webhook deliveries. The pre-3.7.5 code read this
        // guard OUTSIDE the lock at WooCommerceIntegration.php:305 from a cached
        // wc_get_order() object, so both fires passed it and both ran transfers.
        // Production: a live store fired 5 transfers for 3
        // vendors. The fresh read is provided by the adapter's optional
        // isTransferProcessedFresh() (WCOrderAdapter / FCOrderAdapter); doubles
        // without it fall back to the cached read.
        if ( method_exists( $orderAdapter, 'isTransferProcessedFresh' ) ) {
            if ( $orderAdapter->isTransferProcessedFresh() ) {
                return [[
                    'status'   => 'already_processed',
                    'order_id' => $orderId,
                ]];
            }
        } elseif ( $orderAdapter->isTransferProcessed() ) {
            return [[
                'status'   => 'already_processed',
                'order_id' => $orderId,
            ]];
        }
        // 3.7.5 (sc-DUP-XFER / supersedes sc-YA8): READ — do NOT bump — the
        // per-order Stripe-idempotency attempt salt at the start of a batch.
        //
        // THE FIX FOR THE DOUBLE-PAY: the salt MUST stay STABLE across a
        // double-fire of the SAME operation so the two deliveries send the SAME
        // idempotency key and Stripe's v1 Transfers API dedupes the replay
        // (returns the original transfer, or raises idempotency_key_in_use while
        // the first is in flight — preserved as ambiguous for exact replay/recovery).
        // Pre-3.7.5 this bumped `_spp_idem_attempt` on EVERY processTransfers()
        // call, so two fires for one order produced DIFFERENT keys (…_a1 vs …_a2)
        // and Stripe created two real transfers — order 2288's double-pay.
        //
        // The salt still advances on a GENUINE retry, but that bump now happens
        // where a retry is actually initiated — WooCommerceIntegration::retryTransfers()
        // / retryTransfersById() (and the FluentCart equivalent), right where the
        // done-flag is cleared — NOT here. A retry of a previously-FAILED
        // sub-transfer therefore gets a FRESH key (Stripe v1 replays a cached
        // FAILURE for a reused key, so a failed transfer needs a new key to
        // re-execute), while a benign double-fire reuses the key and cannot
        // double-pay. The ledger dedup below still skips destinations already paid.
        $attemptSalt = 'a' . $this->readAttemptSalt( $orderAdapter );
        $chargeId = ( $chargeIdOverride !== null && $chargeIdOverride !== '' ? $chargeIdOverride : $gateway->resolveChargeId( null ) );
        $chargeId = trim( (string) $chargeId );
        $orderCurrency = strtolower( trim( (string) $orderAdapter->getCurrency() ) );
        if ( preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $chargeId ) !== 1 ) {
            $orderAdapter->addOrderNote( 'Split Pay: Could not resolve charge ID for this order.' );
            return [[
                'status'  => 'error',
                'message' => 'Could not resolve charge ID.',
            ]];
        }
        if ( preg_match( '/^[a-z]{3}$/D', $orderCurrency ) !== 1 ) {
            $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because this order does not have a valid saved currency.' );
            return [[
                'status'  => 'charge_unverified',
                'message' => 'Order currency could not be verified.',
            ]];
        }
        // Fee allocation is WooCommerce-only and order-immutable. Core adopts a
        // genuinely post-cutover fresh order by first persisting a signed owner
        // record. Without that owner, a default-off site never interprets arbitrary
        // similarly named meta as core fee state. Pre-cutover orders remain legacy.
        $preloadedTransferRows = null;
        $legacyWooManifestImport = null;
        if ( $integrationSource === 'woocommerce' ) {
            try {
                $this->activeVendorFeeAllocationOwner = self::readVendorFeeAllocationOwner( $orderAdapter );
            } catch ( \Throwable $error ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order\'s Stripe-fee ownership record is invalid.' );
                return array(array(
                    'status'   => 'vendor_fee_owner_invalid',
                    'order_id' => $orderId,
                ));
            }
            if ( $this->activeVendorFeeAllocationOwner !== null && !hash_equals( (string) $this->activeVendorFeeAllocationOwner['source_transaction'], $chargeId ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because this order\'s Stripe-fee owner is bound to another charge.' );
                return array(array(
                    'status'   => 'vendor_fee_owner_mismatch',
                    'order_id' => $orderId,
                ));
            }
            if ( $this->activeVendorFeeAllocationOwner !== null ) {
                try {
                    $this->activeVendorFeeAllocation = self::readVendorFeeAllocationSnapshot( $orderAdapter );
                } catch ( \Throwable $error ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order\'s saved Stripe-fee allocation could not be verified.' );
                    return array(array(
                        'status'   => 'vendor_fee_plan_invalid',
                        'order_id' => $orderId,
                    ));
                }
                if ( $this->activeVendorFeeAllocation !== null ) {
                    if ( !hash_equals( (string) $this->activeVendorFeeAllocationOwner['source_transaction'], (string) $this->activeVendorFeeAllocation['source_transaction'] ) ) {
                        return array(array(
                            'status'   => 'vendor_fee_owner_mismatch',
                            'order_id' => $orderId,
                        ));
                    }
                    $this->vendorFeeEvidenceRequired = true;
                } else {
                    try {
                        $manifestRaw = self::vendorFeeOrderMeta( $orderAdapter, self::WOO_TRANSFER_MANIFEST_META );
                        $journalRaw = self::vendorFeeOrderMeta( $orderAdapter, self::MONEY_OPERATION_JOURNAL_META );
                        $retryRaw = self::vendorFeeOrderMeta( $orderAdapter, '_spp_idem_attempt' );
                        $preloadedTransferRows = $this->logger->getTransfersByOrderIdStrict( $orderId, $integrationSource );
                    } catch ( \Throwable $error ) {
                        return array(array(
                            'status'   => 'vendor_fee_freshness_unverified',
                            'order_id' => $orderId,
                        ));
                    }
                    $this->vendorFeeSnapshotMayBeCreated = self::emptyOrderMetaValue( $manifestRaw ) && self::emptyOrderMetaValue( $journalRaw ) && self::emptyOrderMetaValue( $retryRaw ) && empty( $preloadedTransferRows );
                    if ( !$this->vendorFeeSnapshotMayBeCreated ) {
                        return array(array(
                            'status'   => 'vendor_fee_owner_incomplete',
                            'order_id' => $orderId,
                        ));
                    }
                    $this->vendorFeeEvidenceRequired = true;
                    $this->vendorFeeFinalProviderZeroProofRequired = true;
                }
            } else {
                $claimContext = VendorFeeAllocation::claimContextForOrder( $orderAdapter );
                if ( ($claimContext['blocked'] ?? false) === true ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because this order could not be authenticated against the durable Stripe-fee eligibility policy.' );
                    return array(array(
                        'status'   => 'vendor_fee_eligibility_unverified',
                        'order_id' => $orderId,
                    ));
                }
                if ( $claimContext['claim'] !== true ) {
                    $claimContext = null;
                }
            }
            if ( isset( $claimContext ) && is_array( $claimContext ) ) {
                $this->activeVendorFeeLegacyMigrationScope = ( is_array( $claimContext['legacy_scope'] ?? null ) ? $claimContext['legacy_scope'] : null );
                try {
                    $snapshotRaw = self::vendorFeeOrderMeta( $orderAdapter, self::VENDOR_FEE_ALLOCATION_META );
                    $manifestRaw = self::vendorFeeOrderMeta( $orderAdapter, self::WOO_TRANSFER_MANIFEST_META );
                    $journalRaw = self::vendorFeeOrderMeta( $orderAdapter, self::MONEY_OPERATION_JOURNAL_META );
                    $retryRaw = self::vendorFeeOrderMeta( $orderAdapter, '_spp_idem_attempt' );
                    $preloadedTransferRows = $this->logger->getTransfersByOrderIdStrict( $orderId, $integrationSource );
                } catch ( \Throwable $error ) {
                    return array(array(
                        'status'   => 'vendor_fee_freshness_unverified',
                        'order_id' => $orderId,
                    ));
                }
                $this->vendorFeeSnapshotMayBeCreated = self::emptyOrderMetaValue( $snapshotRaw ) && self::emptyOrderMetaValue( $manifestRaw ) && self::emptyOrderMetaValue( $journalRaw ) && self::emptyOrderMetaValue( $retryRaw ) && empty( $preloadedTransferRows );
                if ( $this->vendorFeeSnapshotMayBeCreated ) {
                    $this->vendorFeeEvidenceRequired = true;
                    $this->vendorFeeFinalProviderZeroProofRequired = true;
                }
            }
        }
        // 3.7.3 (sc-7168): capture charge audit fields + Stripe mode for the
        // Transfers tab. Stored on $this so recordResult() can stamp every
        // log row with the full schema (legacy parity with
        // class-bsd-...::transfer_controller).
        // PT-fix-3.7.5 (security #7): pass the actual key the engine uses
        // for the Stripe API call so the log row's stripe_mode reflects
        // the REAL key, not whatever WC's gateway-settings option happens
        // to say. Prefer the transfer-specific key (the SPP per-gateway
        // override) over the gateway's general key — that's what actually
        // drives the StripeService instance for transfer creation.
        $gatewaySecretKey = '';
        if ( method_exists( $gateway, 'getTransferSecretKey' ) ) {
            $gatewaySecretKey = (string) $gateway->getTransferSecretKey();
        }
        if ( $gatewaySecretKey === '' && method_exists( $gateway, 'getSecretKey' ) ) {
            $gatewaySecretKey = (string) $gateway->getSecretKey();
        }
        $this->stripeMode = TransferLogger::resolveStripeMode( $gatewaySecretKey );
        $money_lock_set_mode = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_money_lock_set_mode';
        if ( function_exists( $money_lock_set_mode ) ) {
            $money_lock_set_mode( $this->stripeMode );
        }
        $this->chargeAmount = 0.0;
        $this->chargeCurrency = '';
        $this->chargeDate = '';
        $this->chargeDescription = '';
        // sc-7410: reset alongside the other per-charge fields so a reused engine
        // instance can never carry one order's settlement currency into the next.
        $this->settlementCurrency = '';
        $this->settlementRatio = 1.0;
        try {
            $charge = $this->stripe->retrieveCharge( $chargeId );
            // 3.8.5: refunds made before this order's first transfer are excluded from
            // it (WCOrderAdapter), so the charge may carry exactly that refunded amount.
            $preTransferRefundedMinor = array();
            if ( !$this->vendorFeeEvidenceRequired && method_exists( $orderAdapter, 'preTransferRefundAllowances' ) ) {
                foreach ( $orderAdapter->preTransferRefundAllowances() as $allowance ) {
                    $preTransferRefundedMinor[] = CurrencyHelper::toStripeAmount( (float) $allowance, $orderCurrency );
                }
            }
            $chargeProof = StripeService::strictTransferSourceCharge(
                $charge,
                $chargeId,
                $orderCurrency,
                $preTransferRefundedMinor
            );
            if ( null === $chargeProof ) {
                $chargeStatus = ( isset( $charge->status ) && is_string( $charge->status ) ? trim( $charge->status ) : '' );
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because Stripe could not prove this exact charge is captured, successful, in the order currency, and not refunded beyond the refunds already deducted from this order\'s transfers.' );
                return [[
                    'status'        => ( $chargeStatus !== 'succeeded' ? 'charge_not_succeeded' : 'charge_unverified' ),
                    'charge_status' => $chargeStatus,
                ]];
            }
            // Stripe amounts are in the smallest currency unit; convert to major
            // units to match how the legacy log writes them (see
            // class-bsd-...:2752-2767). Currency-aware: a hardcoded /100 mis-scaled
            // zero-decimal (JPY: ¥1000 has amount=1000, /100 wrongly logged 10.0) and
            // three-decimal (KWD) currencies in the charge_amount audit column.
            // fromStripeAmount() divides by the currency's real decimals (x1/x100/x1000).
            $this->chargeCurrency = $chargeProof['currency'];
            $this->chargeAmount = CurrencyHelper::fromStripeAmount( $chargeProof['amount'], $this->chargeCurrency );
            $this->chargeDate = gmdate( 'Y-m-d H:i:s', $chargeProof['created'] );
            // sc-7413: truncated to the transfer-log column width (charge_description
            // is VARCHAR(200), see includes/activate.php). WC Stripe builds this as
            // "{blogname} - Order {n}", so a long shop name pushes it past 200 and
            // wpdb::process_fields() ABORTS the whole log insert before issuing any
            // SQL — silently. Result: the transfer succeeds at Stripe but the
            // Transfers tab shows nothing, and the insert-failure diagnostic routes
            // through WC_Stripe_Logger which no-ops unless Stripe debug logging is on.
            // Truncating here fixes it at the single assignment rather than widening
            // the column, which would need a migration on every existing install.
            // This value is descriptive only — no code branches on it.
            $this->chargeDescription = mb_substr( (string) ($charge->description ?? ''), 0, 200 );
            // P1 ceiling guard: the charge amount is already in Stripe minor units —
            // the authoritative source-amount ceiling (incl. tax + shipping) for the
            // SUM of every sub-transfer this batch fires.
            $this->chargeAmountMinor = $chargeProof['amount'];
            // 3.8.8: Stripe can attach the balance transaction a few seconds AFTER the
            // charge succeeds (measured 2026-11-13 on a new Stripe account: empty right
            // after the charge, present about 5 s later). Both readers below need it:
            // without it the sc-7410 settlement-currency check is skipped (a
            // cross-currency store's transfers are refused again) and a vendor-fee store
            // stops every transfer as "fee could not be verified". When this run needs
            // it and it is not there yet, send nothing and hand the order to the bounded
            // automatic recovery (first retry after 15 s), which re-runs this method
            // with every existing idempotency guard. No waiting inside the request.
            if ( self::chargeBalanceTransactionId( $charge ) === '' && $this->settlementRecordRequired( $chargeProof['currency'] ) ) {
                self::log( '3.8.8: charge ' . $chargeId . ' has no balance transaction yet; transfers deferred for automatic retry.' );
                $orderAdapter->addOrderNote( 'Split Pay: Stripe has not finished recording this payment yet, so no transfer was sent. Split Pay will retry automatically in a moment.' );
                return [[
                    'status'    => 'settlement_record_pending',
                    'order_id'  => $orderId,
                    'retryable' => true,
                ]];
            }
            // sc-7410: on a store whose currency differs from the currency its Stripe
            // platform settles in, EVERY transfer was refused by Stripe — "The currency
            // of source_transaction's balance transaction (usd) must be the same as the
            // transfer currency (eur)" — so the customer was charged and the vendor was
            // paid nothing (proven: ch_3Tw6euABqnxcBWBV0BW4CXzC EUR, ch_3TwAtjABqnxcBWBV0RKzlfpx
            // JPY, both zero transfers; customer ticket Walid Touahri 2024-12-01).
            // Only the balance transaction knows the settlement currency, so read it and
            // record the ratio; every amount is scaled at the single point of departure
            // in executeTransfer().
            $sppBtId = self::chargeBalanceTransactionId( $charge );
            if ( $sppBtId !== '' && $this->chargeAmountMinor > 0 ) {
                try {
                    $sppBt = $this->stripe->retrieveBalanceTransaction( $sppBtId );
                    if ( $this->vendorFeeEvidenceRequired ) {
                        $this->vendorFeeBalanceEvidence = VendorFeeAllocation::balanceTransactionEvidence( $sppBt, $sppBtId, $chargeId );
                    }
                    $sppBtCur = strtolower( (string) ($sppBt->currency ?? '') );
                    $sppBtAmount = (int) ($sppBt->amount ?? 0);
                    if ( $sppBtCur !== '' && $sppBtCur !== $this->chargeCurrency && $sppBtAmount > 0 ) {
                        $this->settlementCurrency = $sppBtCur;
                        $this->settlementRatio = $sppBtAmount / $this->chargeAmountMinor;
                        // The ceiling bounds the SUM of the transfers, so it has to be
                        // expressed in the same units as those transfers. balance_transaction
                        // .amount is precisely that: this charge's gross in the settlement
                        // currency, which is also the basis sumTransfersForCharge() returns
                        // on a retry — the two stay directly comparable.
                        $this->chargeAmountMinor = $sppBtAmount;
                        $this->chargeAmount = CurrencyHelper::fromStripeAmount( $sppBtAmount, $sppBtCur );
                        // Persisted because processRefund() runs later, from a different
                        // entry point (manual refund, charge.refunded webhook, dispute) with
                        // no charge in hand, and must size reversals in the currency the
                        // transfers were actually made in.
                        $orderAdapter->setOrderMeta( '_spp_settlement_currency', $sppBtCur );
                    }
                } catch ( \Exception $e ) {
                    // Fail SAFE, not closed: with no readable balance transaction we keep
                    // today's exact behaviour rather than guess at a currency. A
                    // same-currency store — the overwhelming majority — is unaffected
                    // either way, and a cross-currency store is no worse off than before.
                    self::log( 'sc-7410: could not read balance transaction ' . $sppBtId . ': ' . $e->getMessage() );
                }
            }
            // 3.8.5: only what was not refunded before the transfer can be paid out.
            if ( ($chargeProof['refunded'] ?? 0) > 0 ) {
                $this->chargeAmountMinor = max( 0, $this->chargeAmountMinor - (int) round( $chargeProof['refunded'] * $this->settlementRatio ) );
            }
        } catch ( \Stripe\Exception\InvalidRequestException $e ) {
            // 3.8.0 (Universal Stripe Gateway — cross-account backstop): the charge
            // could not be retrieved in the PLATFORM account. The dominant cause is
            // a charge that lives in a DIFFERENT account than the platform key — a
            // WooPayments order (charge in a WooPayments-managed account) or any
            // gateway using its own / another Stripe account. Separate charges and
            // transfers requires source_transaction to be a charge ON THE PLATFORM,
            // so there is nothing to split here. Stop BEFORE firing any transfer —
            // the prior code swallowed this and proceeded to fire N doomed transfers.
            // Zero extra Stripe calls (the one retrieve above is all we make). This
            // is the durable backstop that keeps WooPayments + cross-account orders
            // money-safe even if the integration's up-front detection is bypassed.
            $spp_code = ( method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '' );
            $spp_status = ( method_exists( $e, 'getHttpStatus' ) ? (int) $e->getHttpStatus() : 0 );
            if ( $spp_code === 'resource_missing' || $spp_status === 404 ) {
                if ( '' === (string) $orderAdapter->getOrderMeta( '_spp_incompatible_gateway_noted' ) ) {
                    $orderAdapter->setOrderMeta( '_spp_incompatible_gateway_noted', 'charge_not_in_platform_account' );
                    $orderAdapter->addOrderNote( 'Split Pay: the charge for this order is not in your platform Stripe account, so no transfer was created. If it was paid via WooPayments or a gateway using a different Stripe account, that is expected — separate charges and transfers require the charge to live in your platform account.' );
                    do_action( 'spp_incompatible_gateway_detected', $orderId, 'charge_not_in_platform_account' );
                }
                return [[
                    'status' => 'charge_not_in_platform_account',
                    'charge' => $chargeId,
                ]];
            }
            self::log( 'Could not verify charge status: ' . $e->getMessage() );
            $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because this charge could not be verified with Stripe. No transfer was sent.' );
            return [[
                'status' => 'charge_unverified',
                'charge' => $chargeId,
            ]];
        } catch ( \Throwable $e ) {
            self::log( 'Could not verify charge status: ' . $e->getMessage() );
            $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because this charge could not be verified with Stripe. No transfer was sent.' );
            return [[
                'status' => 'charge_unverified',
                'charge' => $chargeId,
            ]];
        }
        if ( $this->vendorFeeEvidenceRequired ) {
            $effectiveCurrency = ( $this->settlementCurrency !== '' ? $this->settlementCurrency : $this->chargeCurrency );
            if ( $this->vendorFeeBalanceEvidence === null || (string) $this->vendorFeeBalanceEvidence['currency'] !== $effectiveCurrency || (int) $this->vendorFeeBalanceEvidence['amount_minor'] !== $this->chargeAmountMinor ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because Stripe\'s exact processing fee for this charge could not be verified.' );
                return array(array(
                    'status'   => 'vendor_fee_evidence_unverified',
                    'order_id' => $orderId,
                ));
            }
        }
        // 3.7.5 (sc-RETRY-IDEMPOTENCY): a manual or automatic Retry re-runs this whole
        // method, and bumpAttemptSalt() above gives every sub-transfer a NEW Stripe
        // idempotency key — so without a guard a re-run would mint fresh transfers for
        // destinations that already succeeded (double-pay). Build a multiset of the
        // already-succeeded sub-transfers (destination + amount-in-cents) from the log;
        // executeTransfer() consults it and skips any sub-transfer already paid, so a
        // retry only re-attempts the ones that have NOT yet succeeded. Count-keyed, so
        // two legitimately-equal (destination, amount) sub-transfers are handled too.
        // Built only once the charge is confirmed succeeded (after the empty-charge and
        // charge-not-succeeded early returns): an order that bails out early skips this
        // log read entirely, which is also why those guard paths never touch the log.
        // 3.7.5 (currency-safe idempotency): the multiset key MUST use the same
        // smallest-currency-unit basis executeTransfer() looks up with (its $amount
        // is already in Stripe minor units). A hardcoded * 100 only matched two-decimal
        // currencies; for zero-decimal (JPY) / three-decimal (KWD) the key diverged from
        // the lookup so the dedupe missed and a retry RE-PAID the vendor. toStripeAmount()
        // converts per the currency's actual decimals (x1 / x100 / x1000).
        // sc-7410: on a cross-currency store the log rows hold SETTLEMENT-currency
        // majors (that is what was sent), so the multiset must use the settlement
        // currency's decimals or the key it builds will not match the minor-unit
        // amount executeTransfer() looks up with — and a missed dedup RE-PAYS the
        // vendor on retry. Same-currency stores keep the order currency byte-for-byte.
        $spp_idem_currency = ( $this->settlementCurrency !== '' ? $this->settlementCurrency : (( strtolower( $orderAdapter->getCurrency() ) ?: 'usd' )) );
        $this->succeededTransfers = [];
        // M5 (T-RETRY): reset per-batch retry state. $remainingPaidByDest is (re)built
        // from the log rows below; the rest are seeded only when a genuine retry is
        // detected.
        $this->remainingPaidByDest = [];
        $this->reservedRetryMatches = [];
        $this->stripeTransferredByDest = [];
        $this->unmarkedTransferredByDest = [];
        $this->isRetryBatch = false;
        $this->retryAbort = false;
        $this->retryDivergences = [];
        $localSucceededRows = [];
        // T-SKIPLOG (3.8.1): reset the per-batch planned-but-skipped leg accumulator.
        $this->skippedLegs = [];
        // P1 ceiling guard: reset the per-batch running total of committed minor units.
        $this->transferredMinor = 0;
        // Source-scoped: WooCommerce and FluentCart write independent order-id
        // sequences into the same wc_order_id column, so an unscoped read could
        // fold a colliding other-platform row into this dedup multiset and SKIP a
        // legitimate sub-transfer on retry (vendor underpaid). Scope to the batch's
        // own integration AND exact Stripe charge — the only rows a delivery/retry may
        // dedup against. Order IDs can be reused after a restore; a stale row for a
        // different charge must never suppress payment on the new charge.
        $transferRows = ( is_array( $preloadedTransferRows ) ? $preloadedTransferRows : $this->logger->getTransfersByOrderId( $orderId, $integrationSource ) );
        foreach ( $transferRows as $spp_row ) {
            if ( (string) ($spp_row['charge_id'] ?? '') !== $chargeId || empty( $spp_row['transfer_id'] ) ) {
                continue;
            }
            // 3.8.0 (debt ledger): the dedup key must match the GROSS amount
            // executeTransfer() recomputes for this sub-transfer on a retry. When debt
            // was withheld, transfer_amount holds the NET that was sent and
            // recovered_amount holds the withheld remainder — so the original gross is
            // their sum. Reconstruct it here, else a debt-reduced transfer that already
            // succeeded would fail to dedup on a salt-bumped retry and be re-paid.
            $spp_dest = (string) ($spp_row['transfer_destination'] ?? '');
            $spp_net = CurrencyHelper::toStripeAmount( (float) ($spp_row['transfer_amount'] ?? 0), $spp_idem_currency );
            $spp_gross = (float) ($spp_row['transfer_amount'] ?? 0) + (float) ($spp_row['recovered_amount'] ?? 0);
            $spp_cents = CurrencyHelper::toStripeAmount( $spp_gross, $spp_idem_currency );
            if ( $spp_dest !== '' && $spp_cents > 0 ) {
                $spp_key = $spp_dest . '|' . $spp_cents;
                $this->succeededTransfers[$spp_key] = ($this->succeededTransfers[$spp_key] ?? 0) + 1;
                $localSucceededRows[] = array(
                    'transfer_id' => trim( (string) $spp_row['transfer_id'] ),
                    'destination' => $spp_dest,
                    'net'         => $spp_net,
                    'gross'       => $spp_cents,
                );
            }
            // M5 (T-RETRY): per-destination tally of already-succeeded rows, decremented
            // alongside the dedup multiset above as the retry re-matches each one. Any
            // row left unmatched when a NEW (non-dedup) transfer to the same destination
            // is about to fire means the retry recomputed a different amount for an
            // already-paid transfer → double-pay (see executeTransfer's guard). Keyed by
            // destination only, so it works on legacy log rows with no product_id / rich
            // transfer_type. Only real transfers reach here (empty-transfer_id rows
            // continue above). Inert on a first run — the log is empty.
            if ( $spp_dest !== '' ) {
                $this->remainingPaidByDest[$spp_dest] = ($this->remainingPaidByDest[$spp_dest] ?? 0) + 1;
            }
        }
        // M5 (T-RETRY): on a GENUINE retry ONLY, seed the ceiling accumulator with the
        // total ALREADY transferred against this charge, read from STRIPE (authoritative
        // — the transfer log can under-count: one row for six real transfers on order
        // 991473, which would seed phantom headroom and re-authorise a double-pay).
        // Detection: `_spp_idem_attempt` order meta is written ONLY by the retry entry
        // point (WooCommerceIntegration::retryTransfers → bumpAttemptSalt), so its
        // presence means the done-flag was cleared and the salt bumped — the exact
        // window in which fresh idempotency keys make a double-pay possible. A first run
        // / benign re-delivery never writes it, so this whole block is skipped and
        // behaviour is byte-identical. Fails CLOSED: if Stripe can't be reached the retry
        // is aborted (rather than proceeding on an unverified ceiling).
        $spp_idem_attempt_raw = (string) $orderAdapter->getOrderMeta( '_spp_idem_attempt' );
        if ( $spp_idem_attempt_raw !== '' && (int) $spp_idem_attempt_raw >= 1 && $chargeId !== '' ) {
            $spp_seed = $this->sumStripeTransfersForCharge( $chargeId );
            if ( $spp_seed === null ) {
                $orderAdapter->addOrderNote( 'Split Pay: this retry was stopped before sending anything because the amount already ' . 'transferred for this order\'s charge could not be verified with Stripe just now. This is a ' . 'safety stop to avoid paying a vendor twice — please run the "Retry Split Pay Transfers" ' . 'order action again in a moment. If it keeps failing, make sure your Stripe secret key is ' . 'not restricted — it must be allowed to read Charges and Transfers ' . '(<a href="https://dashboard.stripe.com/apikeys" target="_blank" rel="noopener noreferrer">manage your API keys in Stripe</a>).' );
                return [[
                    'status'   => 'retry_ceiling_unverified',
                    'order_id' => $orderId,
                ]];
            }
            // Seed BEFORE the passes: SUM(all transfers ever created against this charge)
            // must be <= charge.amount, checked before the first Stripe call of the retry.
            $this->transferredMinor = (int) $spp_seed['total'];
            $this->stripeTransferredByDest = $spp_seed['byDest'];
            // 3.8.8: 3.8.0-3.8.3 transfers count as paid only once the legacy
            // import below has matched them to local rows (backlog item 12).
            $legacyTransfersProven = false;
            $strictSuccessCounts = self::retryOperationSuccessCounts(
                $spp_seed['sppOperations'],
                $integrationSource,
                $orderId,
                $spp_idem_currency
            );
            if ( $integrationSource === 'woocommerce' && $this->legacyWooTransferStateIsTrulyAbsent( $orderAdapter, (int) $spp_idem_attempt_raw ) ) {
                $legacySuccessCounts = self::legacyWooRetrySuccessCounts(
                    $spp_seed['legacySplitPayTransfers'],
                    $spp_seed['sppOperations'],
                    $localSucceededRows,
                    $orderId,
                    $spp_idem_currency
                );
                if ( null === $legacySuccessCounts ) {
                    $orderAdapter->addOrderNote( 'Split Pay: this retry was stopped before sending anything because the saved legacy transfer records could not be matched exactly to Stripe. This safety stop avoids paying a vendor twice. Please contact Split Pay support.' );
                    return [[
                        'status'   => 'retry_transfer_ledger_unverified',
                        'order_id' => $orderId,
                    ]];
                }
                $strictSuccessCounts = $legacySuccessCounts;
                $legacyTransfersProven = true;
            }
            $this->unmarkedTransferredByDest = self::unmarkedTransferredByDest( $spp_seed, $legacyTransfersProven );
            if ( !$this->seedRetrySuccessProof( $strictSuccessCounts, $localSucceededRows ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: this retry was stopped before sending anything because the saved transfer records could not be matched to Stripe. This safety stop avoids paying a vendor twice. Please contact Split Pay support.' );
                return [[
                    'status'   => 'retry_transfer_ledger_unverified',
                    'order_id' => $orderId,
                ]];
            }
            if ( $integrationSource === 'woocommerce' ) {
                $this->releasePendingWooJournalRetrySeed( $orderAdapter );
            }
            $this->isRetryBatch = true;
        }
        $platformAccountId = '';
        try {
            $platformAccount = $this->runPlatformAccount ?? $this->stripe->retrieveAccount( 'self' );
            $validatedPlatformAccountId = StripeService::transferDestinationAccountId( $platformAccount );
            if ( $validatedPlatformAccountId === null || $validatedPlatformAccountId === '' ) {
                throw new \UnexpectedValueException('Stripe returned an invalid platform account identity.');
            }
            $platformAccountId = $validatedPlatformAccountId;
        } catch ( \Exception $e ) {
            self::log( 'Could not retrieve platform account ID: ' . $e->getMessage() );
        }
        try {
            $productConfigGeneration = '';
            $sequentialGlobalOption = null;
            if ( $integrationSource === 'woocommerce' ) {
                $refreshGeneration = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_cache_refresh';
                $readGeneration = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read';
                $isStableGeneration = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
                if ( !function_exists( $refreshGeneration ) || !function_exists( $readGeneration ) || !function_exists( $isStableGeneration ) ) {
                    throw new \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsSnapshotException('Split Pay could not start a complete product/configuration snapshot.');
                }
                $refreshGeneration();
                $productConfigGeneration = $readGeneration();
                if ( !$isStableGeneration( $productConfigGeneration ) ) {
                    throw new \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsSnapshotException('Split Pay product/configuration settings are changing.');
                }
                $sequentialGlobalOption = get_option( 'spp_sequential_global_splits', '0' );
            }
            $sendingMeta = get_option( 'sending_meta', '0' );
            $transferTaxes = get_option( 'transfer_taxes', '0' );
            $taxType = get_option( 'tax_transfer_type', 'partial' );
            $couponAdjust = get_option( 'coupon_adjust_transfers', '0' );
            $settings = [
                'transfer_taxes'          => $transferTaxes,
                'tax_transfer_type'       => $taxType,
                'coupon_adjust_transfers' => $couponAdjust,
                'stripe_mode'             => $this->stripeMode,
            ];
            $calculator = new TransferCalculator($orderAdapter, $settings);
            $globalAccounts = $this->accounts->getGlobalAccounts();
            $plan = $calculator->calculate( $globalAccounts );
            if ( $integrationSource === 'woocommerce' ) {
                $refreshGeneration();
                $currentGeneration = $readGeneration();
                if ( !$isStableGeneration( $currentGeneration ) || !hash_equals( $productConfigGeneration, $currentGeneration ) ) {
                    throw new \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsSnapshotException('Split Pay product/configuration settings changed while the order was being prepared.');
                }
            }
        } catch ( \SplitPay\Integrations\WooCommerce\Adapters\ProductSettingsSnapshotException $error ) {
            self::log( sprintf( 'Order %d: product recipient settings changed during calculation — no transfer was attempted; this order remains retryable.', $orderId ) );
            $orderAdapter->addOrderNote( 'Split Pay: product recipient settings changed while this order was being prepared, so no transfer was attempted. Retry Split Pay Transfers after the product update finishes.' );
            return [[
                'status'    => 'product_settings_snapshot_changed',
                'order_id'  => $orderId,
                'retryable' => true,
            ]];
        }
        $globalTransfersVetoed = false;
        // 3.8.0: let an integration veto the store-wide GLOBAL transfer for this order — e.g. a
        // marketplace (Dokan Stripe Express) whose own gateway already splits the charge, where a
        // flat store-wide % would double-pay / exceed the source amount and fail. Product and
        // supplier passes are untouched: emptying the global-accounts list makes BOTH global loops
        // (product + shipping, and precomputeGlobalShippingTotal) iterate nothing. The filter
        // defaults true, so non-hooked stores are byte-identical to before.
        if ( !apply_filters(
            'spp_process_global_transfers',
            true,
            $orderId,
            $integrationSource
        ) ) {
            $globalTransfersVetoed = true;
            if ( !empty( $globalAccounts ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: store-wide global transfer skipped on this marketplace order — the marketplace pays vendors from the same charge. Use marketplace-specific per-product recipient routing for any additional splits.' );
            }
            $globalAccounts = array();
        }
        $currency = $orderCurrency;
        $sequentialPlanCreationAuthorized = false;
        $calculationMode = (string) $orderAdapter->getOrderMeta( '_spp_global_calculation_mode' );
        $storedPlanJson = (string) $orderAdapter->getOrderMeta( '_spp_sequential_global_plan_v1' );
        $storedSequentialPlan = null;
        if ( $storedPlanJson !== '' ) {
            $decoded = json_decode( $storedPlanJson, true );
            if ( !$this->validateSequentialGlobalPlan( $decoded, $currency, $orderId ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order\'s saved sequential split plan is invalid.' );
                return array(array(
                    'status'   => 'sequential_plan_invalid',
                    'order_id' => $orderId,
                ));
            }
            if ( (string) ($decoded['integration_source'] ?? '') !== $integrationSource ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order\'s saved sequential split plan belongs to a different checkout integration.' );
                return array(array(
                    'status'   => 'sequential_plan_integration_mismatch',
                    'order_id' => $orderId,
                ));
            }
            if ( $calculationMode !== 'sequential' ) {
                $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order\'s saved sequential split plan no longer matches its saved calculation setting.' );
                return array(array(
                    'status'   => 'sequential_plan_mode_mismatch',
                    'order_id' => $orderId,
                ));
            }
            $storedSequentialPlan = $decoded;
        }
        if ( !in_array( $calculationMode, array('gross', 'sequential'), true ) ) {
            $calculationMode = 'gross';
            // Gross/default behavior remains implicit and gains no new persistence
            // failure gate. Only a new order that can actually use sequential global
            // rules snapshots the opt-in mode. Genuine retries with no snapshot are
            // therefore legacy gross even if the option was enabled later.
            if ( $integrationSource === 'woocommerce' && $spp_idem_attempt_raw === '' && !$globalTransfersVetoed && !empty( $globalAccounts ) && $this->sequentialGlobalSplitsOptedIn( $sequentialGlobalOption ) ) {
                $calculationMode = 'sequential';
                try {
                    $orderAdapter->setOrderMeta( '_spp_global_calculation_mode', $calculationMode );
                } catch ( \Throwable $e ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the order calculation mode could not be saved safely.' );
                    return array(array(
                        'status'   => 'calculation_mode_persistence_failed',
                        'order_id' => $orderId,
                    ));
                }
                if ( (string) $orderAdapter->getOrderMeta( '_spp_global_calculation_mode' ) !== $calculationMode ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the order calculation mode could not be verified safely.' );
                    return array(array(
                        'status'   => 'calculation_mode_persistence_failed',
                        'order_id' => $orderId,
                    ));
                }
                $sequentialPlanCreationAuthorized = true;
            }
        }
        $sequentialEnabled = $calculationMode === 'sequential';
        $sequentialPlan = null;
        $globalSubtotalAccounts = $globalAccounts;
        if ( $sequentialEnabled ) {
            if ( $integrationSource === 'woocommerce' && (!method_exists( $this->logger, 'supportsSequentialContributions' ) || !$this->logger->supportsSequentialContributions()) ) {
                $orderAdapter->addOrderNote( 'Split Pay: sequential transfers were stopped before sending because the refund-safety database update is not complete. Reload WordPress admin, then retry this order.' );
                return array(array(
                    'status'   => 'sequential_contribution_schema_missing',
                    'order_id' => $orderId,
                ));
            }
            if ( $storedSequentialPlan !== null ) {
                // 3.8.5: the saved plan's amounts come from the order as it was when the
                // plan was saved. A refund deducted since then (one made before this
                // order's first successful transfer) would be overpaid from the old plan,
                // so stop, as 3.8.4 did for any refunded charge.
                if ( $this->preTransferRefundIdsSignature( $orderAdapter ) !== (string) $orderAdapter->getOrderMeta( '_spp_sequential_plan_refund_ids' ) ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order was refunded after its sequential split plan was saved. Pay its recipients by hand in Stripe.' );
                    return array(array(
                        'status'   => 'sequential_plan_refund_changed',
                        'order_id' => $orderId,
                    ));
                }
                $sequentialPlan = $storedSequentialPlan;
            } else {
                if ( !$sequentialPlanCreationAuthorized && !$this->sequentialGlobalSplitsOptedIn( $sequentialGlobalOption ) ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because this order requests sequential splits but has no saved plan, and sequential splits are not currently licensed and enabled.' );
                    return array(array(
                        'status'   => 'sequential_plan_missing',
                        'order_id' => $orderId,
                    ));
                }
                try {
                    $sequentialPlan = $this->signSequentialGlobalPlan( $this->buildSequentialGlobalPlan(
                        $globalAccounts,
                        $plan,
                        $currency,
                        $transferTaxes,
                        $taxType,
                        $orderId,
                        $integrationSource
                    ) );
                } catch ( \Throwable $error ) {
                    $orderAdapter->addOrderNote( 'Split Pay: sequential transfers were stopped before sending because their exact ordered-line refund map could not be built safely.' );
                    return array(array(
                        'status'   => 'sequential_contribution_plan_failed',
                        'order_id' => $orderId,
                    ));
                }
                $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $sequentialPlan ) : json_encode( $sequentialPlan ) );
                try {
                    $orderAdapter->setOrderMeta( '_spp_sequential_global_plan_v1', (string) $encoded );
                } catch ( \Throwable $e ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the sequential split plan could not be saved safely.' );
                    return array(array(
                        'status'   => 'sequential_plan_persistence_failed',
                        'order_id' => $orderId,
                    ));
                }
                if ( $encoded === false || (string) $orderAdapter->getOrderMeta( '_spp_sequential_global_plan_v1' ) !== (string) $encoded ) {
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the sequential split plan could not be verified safely.' );
                    return array(array(
                        'status'   => 'sequential_plan_persistence_failed',
                        'order_id' => $orderId,
                    ));
                }
                // Record which pre-transfer refunds this plan already reflects (only
                // when there are any, so ordinary orders gain no new meta).
                $planRefundSignature = $this->preTransferRefundIdsSignature( $orderAdapter );
                if ( $planRefundSignature !== '' ) {
                    try {
                        $orderAdapter->setOrderMeta( '_spp_sequential_plan_refund_ids', $planRefundSignature );
                    } catch ( \Throwable $e ) {
                        $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the sequential split plan could not be saved safely.' );
                        return array(array(
                            'status'   => 'sequential_plan_persistence_failed',
                            'order_id' => $orderId,
                        ));
                    }
                    if ( (string) $orderAdapter->getOrderMeta( '_spp_sequential_plan_refund_ids' ) !== $planRefundSignature ) {
                        $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the sequential split plan could not be verified safely.' );
                        return array(array(
                            'status'   => 'sequential_plan_persistence_failed',
                            'order_id' => $orderId,
                        ));
                    }
                }
            }
            $globalSubtotalAccounts = array();
            if ( !$globalTransfersVetoed ) {
                foreach ( (array) $sequentialPlan['rows'] as $row ) {
                    if ( empty( $row['skip_reason'] ) && $this->amountInSettlementCurrency( (int) ($row['principal_minor'] ?? 0), $currency ) < 1 ) {
                        $orderAdapter->addOrderNote( 'Split Pay: sequential transfers were stopped before sending because one ordered-line principal becomes zero in Stripe\'s settlement currency.' );
                        return array(array(
                            'status'   => 'sequential_contribution_currency_unrepresentable',
                            'order_id' => $orderId,
                        ));
                    }
                    $globalSubtotalAccounts[] = array(
                        'bsd_connected_id'                       => (string) ($row['rule_id'] ?? ''),
                        'bsd_connected_account_id'               => (string) ($row['stored_id'] ?? ''),
                        'bsd_spscwt_type'                        => (string) ($row['type'] ?? 'amount'),
                        'bsd_spscwt_percentage_amount'           => ( (string) ($row['type'] ?? '') === 'percentage' ? CurrencyHelper::normalizePercentage( $row['entered_value'] ?? null ) ?? 0.0 : (( (string) ($row['type'] ?? '') === 'amount' ? (float) ($row['entered_value'] ?? 0) : 0.0 )) ),
                        '_spp_seq_entered_value'                 => $row['entered_value'] ?? null,
                        '_spp_seq_principal_minor'               => (int) ($row['principal_minor'] ?? 0),
                        '_spp_seq_gross_minor'                   => (int) ($row['gross_minor'] ?? 0),
                        '_spp_seq_tax_minor'                     => (int) ($row['tax_minor'] ?? 0),
                        '_spp_seq_skip_reason'                   => (string) ($row['skip_reason'] ?? ''),
                        '_spp_seq_available_minor'               => (int) ($row['available_minor'] ?? 0),
                        '_spp_seq_principal_contributions_minor' => (array) ($row['principal_contributions_minor'] ?? array()),
                        '_spp_seq_tax_contributions_minor'       => (array) ($row['tax_contributions_minor'] ?? array()),
                        '_spp_seq_unattributed_tax_minor'        => (int) ($row['unattributed_tax_minor'] ?? 0),
                        '_spp_seq_rule_id'                       => (string) ($row['rule_id'] ?? ''),
                    );
                }
            }
        }
        $globalTransferTaxes = ( $sequentialEnabled ? (string) ($sequentialPlan['transfer_taxes'] ?? '0') : $transferTaxes );
        // Strict parsing belongs only to an explicitly adopted new transfer plan.
        // Gross/default orders keep the coercion and discriminator behavior shipped
        // to existing merchants, so an upgrade cannot change their economics.
        $strictConfiguredEconomics = $sequentialEnabled || $this->vendorFeeEvidenceRequired;
        $customerInfo = $orderAdapter->getCustomerInfo();
        $cusName = trim( ($customerInfo['first_name'] ?? '') . ' ' . ($customerInfo['last_name'] ?? '') );
        $cusEmail = $customerInfo['email'] ?? '';
        $description = $cusName . ' - Order #' . $orderId;
        $baseMeta = [];
        if ( $sendingMeta === '1' ) {
            $baseMeta = [
                'Site Name'      => ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '' ),
                'Site Url'       => ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'url' ) : '' ),
                'Order Id'       => $orderId,
                'Customer Name'  => $cusName,
                'Customer Email' => $cusEmail,
            ];
        }
        $productExtraTransfers = array();
        if ( method_exists( $orderAdapter, 'getProductExtraTransfers' ) ) {
            $productExtraTransfers = $orderAdapter->getProductExtraTransfers();
            if ( !is_array( $productExtraTransfers ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not read the complete product-extra transfer plan.');
            }
        }
        if ( $integrationSource === 'woocommerce' ) {
            $manifestEntries = $this->buildWooTransferManifestEntries(
                $orderId,
                $currency,
                $plan,
                $globalSubtotalAccounts,
                $globalAccounts,
                $productExtraTransfers,
                $transferTaxes,
                $taxType,
                $globalTransferTaxes
            );
            if ( $this->vendorFeeEvidenceRequired ) {
                try {
                    $preparedFeePlan = null;
                    if ( $this->vendorFeeSnapshotMayBeCreated && $this->activeVendorFeeAllocationOwner === null ) {
                        $preparedFeePlan = $this->prepareVendorFeeAllocationLegPlan( $orderAdapter, $manifestEntries );
                        if ( $this->activeVendorFeeLegacyMigrationScope !== null && !VendorFeeAllocation::legacyMigrationScopeMatchesManifest(
                            $this->activeVendorFeeLegacyMigrationScope,
                            $orderAdapter,
                            strtolower( trim( $gateway->getId() ) ),
                            $this->stripeMode,
                            $integrationSource,
                            $manifestEntries,
                            $preparedFeePlan,
                            (array) $this->vendorFeeBalanceEvidence
                        ) ) {
                            $orderAdapter->addOrderNote( 'Split Pay: the authenticated legacy fee-migration scope did not match this order\'s complete transfer plan.' );
                            return array(array(
                                'status'   => 'vendor_fee_legacy_scope_mismatch',
                                'order_id' => $orderId,
                            ));
                        }
                        if ( empty( $preparedFeePlan['legs'] ) ) {
                            // An empty or entirely below-floor plan has no fee-bearing
                            // transfer to own. Preserve the existing no-transfer path and
                            // never leave an owner-without-snapshot state that blocks Retry.
                            $this->vendorFeeEvidenceRequired = false;
                            $this->vendorFeeSnapshotMayBeCreated = false;
                            $this->vendorFeeFinalProviderZeroProofRequired = false;
                        }
                    }
                    // Claim only after Stripe proved the exact charge and fee and after
                    // the complete Woo plan proved at least one fee-eligible leg. A
                    // stale gateway charge id or empty plan can therefore never leave
                    // durable ownership on an untouched order.
                    if ( $this->vendorFeeEvidenceRequired && $this->vendorFeeSnapshotMayBeCreated && $this->activeVendorFeeAllocationOwner === null ) {
                        $providerTransfers = $this->sumStripeTransfersForCharge( $chargeId );
                        if ( $providerTransfers === null || (int) $providerTransfers['total'] !== 0 ) {
                            $orderAdapter->addOrderNote( 'Split Pay: Stripe-fee allocation was not enabled for this order because existing provider transfer history could not be ruled out.' );
                            return array(array(
                                'status'   => 'vendor_fee_provider_history_unverified',
                                'order_id' => $orderId,
                            ));
                        }
                        try {
                            $this->activeVendorFeeAllocationOwner = self::persistVendorFeeAllocationOwner( $orderAdapter, $chargeId );
                        } catch ( \Throwable $error ) {
                            $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped because order-scoped Stripe-fee ownership could not be saved and verified.' );
                            return array(array(
                                'status'   => 'vendor_fee_owner_unverified',
                                'order_id' => $orderId,
                            ));
                        }
                    }
                    if ( $this->vendorFeeEvidenceRequired && $this->vendorFeeFinalProviderZeroProofRequired ) {
                        $providerTransfers = $this->sumStripeTransfersForCharge( $chargeId );
                        if ( $providerTransfers === null || (int) $providerTransfers['total'] !== 0 ) {
                            throw new DeferredMoneyOperationException('Split Pay found existing or unreadable provider transfer history before completing fee ownership.');
                        }
                        $this->vendorFeeFinalProviderZeroProofRequired = false;
                    }
                    if ( $this->vendorFeeEvidenceRequired ) {
                        $this->activeVendorFeeAllocation = $this->prepareVendorFeeAllocationSnapshot(
                            $orderAdapter,
                            $chargeId,
                            $manifestEntries,
                            $this->vendorFeeBalanceEvidence,
                            $this->activeVendorFeeAllocation,
                            $this->vendorFeeSnapshotMayBeCreated,
                            $preparedFeePlan
                        );
                        $this->indexActiveVendorFeeAllocation();
                    }
                } catch ( \Throwable $error ) {
                    self::log( 'Vendor Stripe-fee allocation stopped before provider work: ' . $error->getMessage() );
                    $orderAdapter->addOrderNote( 'Split Pay: transfers were stopped before sending because the exact Stripe-fee allocation could not be saved and verified safely.' );
                    return array(array(
                        'status'   => 'vendor_fee_plan_unverified',
                        'order_id' => $orderId,
                    ));
                }
            }
            if ( !empty( $manifestEntries ) ) {
                $manifestAttempt = (int) substr( $attemptSalt, 1 );
                if ( $this->mayImportLegacyWooTransferManifest( $orderAdapter, $manifestAttempt ) ) {
                    // Pre-3.8.4 retries have no manifest to authenticate. Do not create
                    // their signed baseline until the complete legacy success ledger has
                    // matched the recalculated plan below.
                    $legacyWooManifestImport = array(
                        'attempt'            => $manifestAttempt,
                        'source_transaction' => $chargeId,
                        'legs'               => $manifestEntries,
                    );
                } else {
                    $this->prepareWooTransferAttemptManifest(
                        $orderAdapter,
                        $manifestAttempt,
                        $chargeId,
                        $manifestEntries
                    );
                }
            }
        }
        if ( $this->isRetryBatch ) {
            // Match every already-paid leg in the complete remaining retry plan before
            // the first new leg is evaluated. Otherwise pass order can falsely label an
            // unchanged same-vendor plan as divergent and abort it.
            $retryGlobalRemaining = ( $sequentialEnabled ? CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['initial_principal_minor'] ?? 0), $currency ) : (float) $plan['total_global_transfer_amount'] );
            $retryGlobalOriginal = $retryGlobalRemaining;
            $retryGlobalTax = ( $sequentialEnabled ? CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['initial_tax_minor'] ?? 0), $currency ) : (float) $plan['global_tax_total'] );
            $retryGlobalScale = ( $sequentialEnabled ? 1.0 : self::computePercentageScalingFactorWithValidation(
                $globalSubtotalAccounts,
                'bsd_spscwt_type',
                'bsd_spscwt_percentage_amount',
                $strictConfiguredEconomics
            ) );
            $retryGlobalTotal = ( $sequentialEnabled ? $retryGlobalOriginal - CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['remaining_principal_minor'] ?? 0), $currency ) : $this->precomputeGlobalTotal( $globalSubtotalAccounts, $retryGlobalOriginal, $strictConfiguredEconomics ) );
            $retryWinners = $this->selectGlobalWinners( $globalSubtotalAccounts, $this->stripeMode, $sequentialEnabled );
            $retryGlobalManifestPosition = 0;
            foreach ( $globalSubtotalAccounts as $candidate ) {
                $retryStructuralLegKey = self::wooGlobalStructuralKey( 'subtotal', (array) $candidate, $retryGlobalManifestPosition++ );
                if ( $retryGlobalRemaining <= 0 ) {
                    break;
                }
                if ( $sequentialEnabled && !empty( $candidate['_spp_seq_skip_reason'] ) ) {
                    continue;
                }
                $storedId = (string) ($candidate['bsd_connected_account_id'] ?? '');
                $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
                $accountId = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
                $cid = (string) ($candidate['bsd_connected_id'] ?? '');
                if ( $cid !== '' && $accountId !== '' && empty( $retryWinners[$cid] ) ) {
                    continue;
                }
                $type = $candidate['bsd_spscwt_type'] ?? 'percentage';
                $value = (float) ($candidate['bsd_spscwt_percentage_amount'] ?? 0);
                if ( !$sequentialEnabled && $strictConfiguredEconomics && !in_array( $type, array('percentage', 'amount'), true ) ) {
                    continue;
                }
                if ( $sequentialEnabled ) {
                    $amountBase = CurrencyHelper::fromStripeAmount( (int) $candidate['_spp_seq_principal_minor'], $currency );
                    $amountTax = CurrencyHelper::fromStripeAmount( (int) $candidate['_spp_seq_tax_minor'], $currency );
                } elseif ( $type === 'percentage' ) {
                    if ( $strictConfiguredEconomics ) {
                        $percentage = CurrencyHelper::normalizePercentage( $candidate['bsd_spscwt_percentage_amount'] ?? null );
                        if ( $percentage === null || $percentage <= 0 ) {
                            continue;
                        }
                        $value = $percentage;
                    }
                    $factor = $value / 100 * $retryGlobalScale;
                    $amountBase = self::computeGlobalPercentageShareWithValidation(
                        $retryGlobalOriginal,
                        $value,
                        $retryGlobalScale,
                        $strictConfiguredEconomics
                    );
                    $amountTax = $this->computeGlobalTax(
                        $transferTaxes,
                        $taxType,
                        $retryGlobalTax,
                        $factor,
                        $amountBase,
                        $retryGlobalTotal,
                        count( $globalSubtotalAccounts )
                    );
                } else {
                    $amountBase = $value;
                    if ( $amountBase > $retryGlobalRemaining ) {
                        continue;
                    }
                    $amountTax = $this->computeGlobalTaxFixed(
                        $transferTaxes,
                        $taxType,
                        $retryGlobalTax,
                        $amountBase,
                        $retryGlobalOriginal,
                        $retryGlobalTotal,
                        count( $globalSubtotalAccounts )
                    );
                }
                if ( $amountBase <= 0 ) {
                    continue;
                }
                $amount = ( $sequentialEnabled ? (int) ($candidate['_spp_seq_gross_minor'] ?? 0) : $this->toStripeTransferAmount(
                    $amountBase,
                    $amountTax,
                    $globalTransferTaxes,
                    $currency
                ) );
                if ( $this->activeVendorFeeAllocation !== null || $amount >= $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                    $this->reserveRetryMatch(
                        $accountId,
                        $amount,
                        $currency,
                        $orderId,
                        $retryStructuralLegKey
                    );
                }
                $retryGlobalRemaining -= $amountBase;
            }
            $retryProductManifestSlots = array();
            foreach ( $plan['product_transfers'] as $candidate ) {
                $retryProductRecipientSlot = self::wooProductRecipientSlot( (array) $candidate, $retryProductManifestSlots );
                $retryStructuralLegKey = self::wooProductStructuralKey( 'subtotal', (array) $candidate, $retryProductRecipientSlot );
                $storedId = (string) ($candidate['connected_acc_id'] ?? '');
                $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
                $accountId = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
                $amount = $this->toStripeTransferAmount(
                    $candidate['transfer_amount'],
                    $candidate['account_wise_tax'],
                    $transferTaxes,
                    $currency
                );
                if ( $this->activeVendorFeeAllocation !== null || $amount >= $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                    $this->reserveRetryMatch(
                        $accountId,
                        $amount,
                        $currency,
                        $orderId,
                        $retryStructuralLegKey
                    );
                }
            }
            $retryProductShippingManifestSlots = array();
            foreach ( $plan['product_shipping_transfers'] as $candidate ) {
                $retryProductShippingRecipientSlot = self::wooProductRecipientSlot( (array) $candidate, $retryProductShippingManifestSlots );
                $retryStructuralLegKey = self::wooProductStructuralKey( 'shipping', (array) $candidate, $retryProductShippingRecipientSlot );
                $storedId = (string) ($candidate['connected_acc_id'] ?? '');
                $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
                $accountId = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
                $amount = CurrencyHelper::toStripeAmount( (float) $candidate['transfer_amount'], $currency );
                if ( $this->activeVendorFeeAllocation !== null || $amount >= $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                    $this->reserveRetryMatch(
                        $accountId,
                        $amount,
                        $currency,
                        $orderId,
                        $retryStructuralLegKey
                    );
                }
            }
            $retryShipRemaining = (float) $plan['global_shipping_amount'];
            $retryShipOriginal = $retryShipRemaining;
            $retryShipTax = $this->sumShippingTax( $plan['all_taxes_array'] );
            $retryShipScale = self::computePercentageScalingFactorWithValidation(
                $globalAccounts,
                'bsd_global_shipping_type',
                'bsd_global_shipping_percentage_amount',
                $strictConfiguredEconomics
            );
            $retryShipTotal = $this->precomputeGlobalShippingTotal( $globalAccounts, $retryShipOriginal, $strictConfiguredEconomics );
            $retryWinners = $this->selectGlobalWinners( $globalAccounts, $this->stripeMode );
            $retryGlobalShippingManifestPosition = 0;
            foreach ( $globalAccounts as $candidate ) {
                $retryStructuralLegKey = self::wooGlobalStructuralKey( 'shipping', (array) $candidate, $retryGlobalShippingManifestPosition++ );
                if ( $retryShipRemaining <= 0 ) {
                    break;
                }
                $storedId = (string) ($candidate['bsd_connected_account_id'] ?? '');
                $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
                $accountId = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
                $cid = (string) ($candidate['bsd_connected_id'] ?? '');
                if ( $cid !== '' && $accountId !== '' && empty( $retryWinners[$cid] ) ) {
                    continue;
                }
                $type = $candidate['bsd_global_shipping_type'] ?? '';
                $value = (float) ($candidate['bsd_global_shipping_percentage_amount'] ?? 0);
                if ( $strictConfiguredEconomics && (!in_array( $type, array('percentage', 'amount'), true ) || $value <= 0) ) {
                    continue;
                }
                if ( !$strictConfiguredEconomics && ($type === '' || $value <= 0) ) {
                    continue;
                }
                if ( $type === 'percentage' ) {
                    if ( $strictConfiguredEconomics ) {
                        $percentage = CurrencyHelper::normalizePercentage( $candidate['bsd_global_shipping_percentage_amount'] ?? null );
                        if ( $percentage === null || $percentage <= 0 ) {
                            continue;
                        }
                        $value = $percentage;
                    }
                    $factor = $value / 100 * $retryShipScale;
                    $amountBase = self::computeGlobalPercentageShareWithValidation(
                        $retryShipOriginal,
                        $value,
                        $retryShipScale,
                        $strictConfiguredEconomics
                    );
                    $amountTax = $this->computeShippingTax(
                        $transferTaxes,
                        $taxType,
                        $retryShipTax,
                        $factor,
                        $amountBase,
                        $retryShipTotal,
                        count( $globalAccounts )
                    );
                } else {
                    $amountBase = $value;
                    $amountTax = $this->computeShippingTaxFixed(
                        $transferTaxes,
                        $taxType,
                        $retryShipTax,
                        $amountBase,
                        $retryShipTotal,
                        count( $globalAccounts )
                    );
                }
                if ( $amountBase <= 0 || $amountBase > $retryShipRemaining ) {
                    continue;
                }
                $amount = $this->toStripeTransferAmount(
                    $amountBase,
                    $amountTax,
                    $transferTaxes,
                    $currency
                );
                if ( $this->activeVendorFeeAllocation !== null || $amount >= $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                    $this->reserveRetryMatch(
                        $accountId,
                        $amount,
                        $currency,
                        $orderId,
                        $retryStructuralLegKey
                    );
                }
                $retryShipRemaining -= $amountBase;
            }
            if ( !empty( $productExtraTransfers ) ) {
                foreach ( $productExtraTransfers as $candidate ) {
                    $retryStructuralLegKey = self::wooProductExtraStructuralKey( (array) $candidate );
                    $storedId = (string) ($candidate['connected_acc_id'] ?? '');
                    $price = (float) ($candidate['price'] ?? 0);
                    $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
                    $accountId = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
                    $amount = CurrencyHelper::toStripeAmount( $price, $currency );
                    if ( $storedId !== '' && $accountId !== '' && $price > 0 && ($this->activeVendorFeeAllocation !== null || $amount >= $this->minimumStripeTransferAmount( $accountId, $orderId )) ) {
                        $this->reserveRetryMatch(
                            $accountId,
                            $amount,
                            $currency,
                            $orderId,
                            $retryStructuralLegKey
                        );
                    }
                }
            }
        }
        // Every succeeded ledger row must have an exact destination+amount match in
        // the complete recalculated plan before any fresh-key transfer can be sent.
        // This also catches a paid leg whose destination was removed or replaced:
        // the per-destination executeTransfer() guard cannot see that case when all
        // new legs point elsewhere.
        if ( $this->isRetryBatch ) {
            $unmatchedRows = 0;
            $unmatchedDestinations = 0;
            foreach ( $this->remainingPaidByDest as $remaining ) {
                if ( $remaining > 0 ) {
                    $unmatchedRows += $remaining;
                    ++$unmatchedDestinations;
                }
            }
            if ( $unmatchedRows > 0 ) {
                $this->retryAbort = true;
                $orderAdapter->addOrderNote( 'Split Pay: this retry was stopped before sending anything because a transfer that already succeeded no longer matches the current split plan. Review the changed split settings before retrying.' );
                self::log( sprintf(
                    'Order %d: retry ABORTED before provider writes — %d prior successful ledger row(s) across %d destination(s) are absent from the complete recalculated plan.',
                    $orderId,
                    $unmatchedRows,
                    $unmatchedDestinations
                ) );
                return [[
                    'status'              => 'retry_aborted',
                    'reason'              => 'previous_success_missing_from_plan',
                    'order_id'            => $orderId,
                    'unmatched_paid_rows' => $unmatchedRows,
                ]];
            }
        }
        if ( is_array( $legacyWooManifestImport ) ) {
            // The provider/local retry proof and the exact complete-plan match have
            // both passed. Re-read every eligibility input, then freeze this one
            // legacy baseline before the first provider write.
            $this->prepareWooTransferAttemptManifest(
                $orderAdapter,
                (int) $legacyWooManifestImport['attempt'],
                (string) $legacyWooManifestImport['source_transaction'],
                (array) $legacyWooManifestImport['legs'],
                true
            );
        }
        $index = 0;
        $globalAmount = ( $sequentialEnabled ? CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['initial_principal_minor'] ?? 0), $currency ) : $plan['total_global_transfer_amount'] );
        $originalGlobalAmount = $globalAmount;
        // 3.7.0 fix: snapshot the pool so percentages
        // compute against the original total (legacy
        // semantics in class-bsd-...:1556-1557), not
        // against the post-decrement value.
        $poolRemaining = $globalAmount;
        // running tracker only for early-exit /
        // fixed-amount overdraw protection.
        $globalTax = ( $sequentialEnabled ? CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['initial_tax_minor'] ?? 0), $currency ) : $plan['global_tax_total'] );
        $allTaxesArray = $plan['all_taxes_array'];
        // Detect over-configured global percentages (sum > 100). When that happens we
        // proportionally scale each percentage so transfers sum to 100% of the eligible
        // pool. Below 100% we don't scale up — leftover stays on the platform.
        $percentageScalingFactor = ( $sequentialEnabled ? 1.0 : self::computePercentageScalingFactorWithValidation(
            $globalSubtotalAccounts,
            'bsd_spscwt_type',
            'bsd_spscwt_percentage_amount',
            $strictConfiguredEconomics
        ) );
        if ( $percentageScalingFactor < 1.0 ) {
            $rawSum = self::sumAccountPercentagesWithValidation(
                $globalAccounts,
                'bsd_spscwt_type',
                'bsd_spscwt_percentage_amount',
                $strictConfiguredEconomics
            );
            self::log( sprintf(
                'Order %d: multi-account global percentages sum to %s%% (>100). Scaling each percentage by factor %s so transfers sum to 100%% of the eligible global amount. Configure individual account percentages to sum to <=100%% to avoid this scaling.',
                $orderId,
                number_format( $rawSum, 2 ),
                number_format( $percentageScalingFactor, 4 )
            ) );
        }
        $storeTotalTransferred = ( $sequentialEnabled ? $originalGlobalAmount - CurrencyHelper::fromStripeAmount( (int) ($sequentialPlan['remaining_principal_minor'] ?? 0), $currency ) : $this->precomputeGlobalTotal( $globalSubtotalAccounts, $originalGlobalAmount, $strictConfiguredEconomics ) );
        // 3.8.0: native-preference dedup — one transfer per resolved destination even when
        // a vendor is saved in multiple rows / both modes (the native-mode row wins, at its
        // own %). Computed once here and reused by the shipping pass below. Replaces the
        // earlier first-come guard so the row that paid pre-3.8.0 keeps paying.
        $globalWinners = $this->selectGlobalWinners( $globalSubtotalAccounts, $this->stripeMode, $sequentialEnabled );
        $globalSubtotalManifestPosition = 0;
        foreach ( $globalSubtotalAccounts as $acct ) {
            $structuralLegKey = self::wooGlobalStructuralKey( 'subtotal', (array) $acct, $globalSubtotalManifestPosition++ );
            if ( $poolRemaining <= 0 ) {
                break;
            }
            // 3.8.0: resolve the saved id to THIS charge's mode for the same vendor, so a
            // single saved split pays correctly in both test and live. Back-compat:
            // resolveAccountIdForVendor returns the stored id as-is when it can't map.
            $storedId = (string) ($acct['bsd_connected_account_id'] ?? '');
            $resolvedAcc = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $accountId = $resolvedAcc['id'];
            $cid = (string) ($acct['bsd_connected_id'] ?? '');
            if ( $cid !== '' && $accountId !== '' && empty( $globalWinners[$cid] ) ) {
                self::log( sprintf(
                    'Order %d: global split row (%s → %s) deduplicated — another row is the winner for this destination.',
                    $orderId,
                    $storedId,
                    $accountId
                ) );
                ++$index;
                continue;
            }
            $acctType = $acct['bsd_spscwt_type'] ?? 'percentage';
            $acctValue = (float) ($acct['bsd_spscwt_percentage_amount'] ?? 0);
            $accountTax = 0.0;
            if ( !$sequentialEnabled && $strictConfiguredEconomics && !in_array( $acctType, array('percentage', 'amount'), true ) ) {
                $this->recordSkippedLeg( $orderId, 'Store-wide transfer was skipped because its saved calculation type is invalid; no transfer was sent for that rule.' );
                ++$index;
                continue;
            }
            if ( !$sequentialEnabled && $strictConfiguredEconomics && $acctType === 'percentage' ) {
                $percentage = CurrencyHelper::normalizePercentage( $acct['bsd_spscwt_percentage_amount'] ?? null );
                if ( $percentage === null ) {
                    $this->recordSkippedLeg( $orderId, 'Store-wide percentage transfer was skipped because its saved percentage is invalid; no transfer was sent for that rule.' );
                    ++$index;
                    continue;
                }
                $acctValue = $percentage;
            }
            if ( $sequentialEnabled && !empty( $acct['_spp_seq_skip_reason'] ) ) {
                if ( (string) $acct['_spp_seq_skip_reason'] === 'invalid_percentage' ) {
                    $this->recordSkippedLeg( $orderId, 'Store-wide percentage transfer was skipped because its saved percentage is invalid; no transfer was sent for that rule.' );
                } elseif ( (string) $acct['_spp_seq_skip_reason'] === 'invalid_type' ) {
                    $this->recordSkippedLeg( $orderId, 'Store-wide transfer was skipped because its saved calculation type is invalid; no transfer was sent for that rule.' );
                } else {
                    $this->recordSkippedLeg( $orderId, sprintf(
                        'Store-wide fixed transfer of %s to %s was skipped — only %s remained after earlier product and global splits.',
                        $this->formatCents( (int) $acct['_spp_seq_principal_minor'], $currency ),
                        $accountId,
                        $this->formatCents( (int) $acct['_spp_seq_available_minor'], $currency )
                    ) );
                }
                ++$index;
                continue;
            } elseif ( $sequentialEnabled ) {
                $xferAmt = CurrencyHelper::fromStripeAmount( (int) $acct['_spp_seq_principal_minor'], $currency );
                $accountTax = CurrencyHelper::fromStripeAmount( (int) $acct['_spp_seq_tax_minor'], $currency );
            } elseif ( $acctType === 'percentage' ) {
                $factor = $acctValue / 100 * $percentageScalingFactor;
                $xferAmt = self::computeGlobalPercentageShareWithValidation(
                    $originalGlobalAmount,
                    $acctValue,
                    $percentageScalingFactor,
                    $strictConfiguredEconomics
                );
                $accountTax = $this->computeGlobalTax(
                    $transferTaxes,
                    $taxType,
                    $globalTax,
                    $factor,
                    $xferAmt,
                    $storeTotalTransferred,
                    count( $globalSubtotalAccounts )
                );
            } else {
                $xferAmt = $acctValue;
                if ( $xferAmt > $poolRemaining ) {
                    // sc-7417: this used to `break` — silently, and out of the WHOLE loop.
                    // Two harms. (1) One vendor's oversized fixed rule cancelled every
                    // LATER vendor's rule as well, so a $50 rule ahead of a $5 rule on a
                    // $20 order paid nobody. (2) With nothing planned and nothing
                    // recorded, the batch ended empty and the merchant was told "no
                    // non-zero global rule applies" — which is false; their rule applied
                    // and was dropped for want of room. That is what a fixed-amount rule
                    // looks like from the merchant's side of Sunny Joseph's report:
                    // "I ran a LIVE transaction and NOTHING happened."
                    // Recording it as a skipped leg (3.8.1 T-SKIPLOG machinery, already
                    // shipped and proven) both surfaces it and suppresses the wrong note,
                    // because the empty-plan branch only fires when no legs were skipped.
                    // `continue` so every OTHER configured vendor is still paid; the
                    // running pool and the Stripe-authoritative ceiling both still bound
                    // the total, so this can never transfer more than the charge holds.
                    $this->recordSkippedLeg( $orderId, sprintf(
                        'Store-wide fixed transfer of %s to %s was skipped — only %s of this order is still eligible for store-wide splits. Lower the fixed amount, or use a percentage rule.',
                        // Via the existing minor-unit formatter so zero- and three-decimal
                        // currencies read correctly, instead of adding a second formatter.
                        $this->formatCents( CurrencyHelper::toStripeAmount( $xferAmt, $currency ), $currency ),
                        $accountId,
                        $this->formatCents( CurrencyHelper::toStripeAmount( max( 0.0, $poolRemaining ), $currency ), $currency )
                    ) );
                    ++$index;
                    continue;
                }
                $accountTax = $this->computeGlobalTaxFixed(
                    $transferTaxes,
                    $taxType,
                    $globalTax,
                    $xferAmt,
                    $originalGlobalAmount,
                    $storeTotalTransferred,
                    count( $globalSubtotalAccounts )
                );
            }
            if ( $xferAmt <= 0 ) {
                ++$index;
                continue;
            }
            $stripeAmount = ( $sequentialEnabled ? (int) ($acct['_spp_seq_gross_minor'] ?? 0) : $this->toStripeTransferAmount(
                $xferAmt,
                $accountTax,
                $globalTransferTaxes,
                $currency
            ) );
            if ( $stripeAmount < $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                // T-SKIPLOG (3.8.1): a genuinely-planned store-wide split (valid recipient,
                // positive amount) resolved below Stripe's minimum transfer amount, so it
                // silently never reaches the vendor. Record it for the consolidated note +
                // honest badge — this is money the merchant needs to see was dropped.
                $this->recordSkippedLeg( $orderId, sprintf( 'Store-wide global transfer to %s was skipped — the amount (%s) is below Stripe\'s minimum transfer amount.', $accountId, $this->formatCents( $stripeAmount, $currency ) ) );
                ++$index;
                continue;
            }
            $metadata = $baseMeta;
            if ( $globalTransferTaxes === '1' ) {
                $metadata['account_wise_tax'] = $accountTax;
            }
            $metadata = apply_filters(
                'spp_global_account_wise_meta_data',
                $metadata,
                $orderId,
                $accountId
            );
            $result = $this->executeTransfer(
                $stripeAmount,
                $currency,
                $chargeId,
                $accountId,
                $description,
                $metadata,
                // 3.8.0: idempotency key keyed on the STORED id (stable across the upgrade,
                // even though the destination is now mode-resolved).
                'spp_' . $orderId . '_' . $storedId . '_g' . (( $acctType === 'percentage' ? 'p' : 'a' )) . '_' . $index . '_' . $attemptSalt,
                $structuralLegKey,
                []
            );
            if ( $sequentialEnabled && $integrationSource === 'woocommerce' && ($result['status'] ?? '') === 'already_succeeded' && !$this->existingSequentialAssociationProvesLeg(
                $orderId,
                $integrationSource,
                $accountId,
                (string) ($acct['_spp_seq_rule_id'] ?? ''),
                (int) ($result['amount'] ?? 0) + (int) ($result['recovered'] ?? 0),
                $currency
            ) ) {
                throw new DeferredMoneyOperationException('Split Pay is waiting for the successful sequential transfer\'s signed line-contribution record before completing this order.');
            }
            $label = ( $acctType === 'percentage' ? 'Global Transfer (' . $acctValue . '%)' : 'Global Transfer ($' . $acctValue . ' fixed)' );
            $globalExtraColumns = [
                'transfer_type'          => ( $acctType === 'percentage' ? 1 : 2 ),
                'transfer_entered_value' => $acctValue,
                'transfer_tax_value'     => $accountTax,
                'item_total'             => $originalGlobalAmount,
                'item_transfer_amount'   => $xferAmt,
            ];
            if ( $sequentialEnabled && $integrationSource === 'woocommerce' && ($result['status'] ?? '') === 'success' ) {
                $globalExtraColumns['sequential_contributions'] = $this->buildSequentialContributionAssociation(
                    $sequentialPlan,
                    array(
                        'rule_id'                       => (string) ($acct['_spp_seq_rule_id'] ?? ''),
                        'principal_minor'               => (int) ($acct['_spp_seq_principal_minor'] ?? 0),
                        'principal_contributions_minor' => (array) ($acct['_spp_seq_principal_contributions_minor'] ?? array()),
                        'tax_contributions_minor'       => (array) ($acct['_spp_seq_tax_contributions_minor'] ?? array()),
                        'unattributed_tax_minor'        => (int) ($acct['_spp_seq_unattributed_tax_minor'] ?? 0),
                    ),
                    $result,
                    $orderId,
                    $currency
                );
            }
            $this->recordResult(
                $result,
                $orderAdapter,
                $orderId,
                $accountId,
                $chargeId,
                $xferAmt,
                $label,
                $platformAccountId,
                $integrationSource,
                $results,
                $globalExtraColumns
            );
            $this->accumulateEmailRow( 'global_transfer', $result, [
                'account_id'                   => $accountId,
                'transfer_type'                => $acctType,
                'transfer_percentage_or_fixed' => $acctValue,
                'transfer_value'               => $xferAmt,
                'account_wise_tax'             => ( $globalTransferTaxes === '1' ? $accountTax : '' ),
                'item_tax_total'               => ( $globalTransferTaxes === '1' ? $globalTax : '' ),
            ] );
            // poolRemaining is a running tracker for the SUM of intended transfers (used to
            // detect overdraw and stop further fixed-amount transfers). Percentage transfers
            // always compute against $originalGlobalAmount above, so the math doesn't depend
            // on this decrement.
            $poolRemaining -= $xferAmt;
            ++$index;
        }
        $productManifestSlots = array();
        foreach ( $plan['product_transfers'] as $pt ) {
            $productRecipientSlot = self::wooProductRecipientSlot( (array) $pt, $productManifestSlots );
            $structuralLegKey = self::wooProductStructuralKey( 'subtotal', (array) $pt, $productRecipientSlot );
            $xferAmt = $pt['transfer_amount'];
            $accountTax = $pt['account_wise_tax'];
            // 3.8.0: resolve the product-level destination to THIS charge's mode for the
            // same vendor (as-is when it can't map → Stripe decides), so a product split
            // configured with one mode's id pays correctly in both test and live. No
            // destination-dedup for products — multiple products to the same vendor is
            // legitimate. Idempotency keys on $storedId (== the original connected_acc_id,
            // so the key is unchanged across the upgrade).
            $storedId = (string) ($pt['connected_acc_id'] ?? '');
            $accountId = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode )['id'];
            if ( $xferAmt <= 0 ) {
                ++$index;
                continue;
            }
            $stripeAmount = $this->toStripeTransferAmount(
                $xferAmt,
                $accountTax,
                $transferTaxes,
                $currency
            );
            if ( $stripeAmount < $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                // T-SKIPLOG (3.8.1): a planned per-product split (valid recipient, positive
                // amount) fell below Stripe's minimum and was silently dropped. Surface it.
                $this->recordSkippedLeg( $orderId, sprintf(
                    'Transfer for Product #%s to %s was skipped — the amount (%s) is below Stripe\'s minimum transfer amount.',
                    (string) ($pt['product_id'] ?? 0),
                    $accountId,
                    $this->formatCents( $stripeAmount, $currency )
                ) );
                ++$index;
                continue;
            }
            $metadata = [];
            if ( $sendingMeta === '1' ) {
                $metadata = array_merge( $baseMeta, [
                    'product_id'                    => $pt['product_id'],
                    'transfer_type'                 => $pt['transfer_type'],
                    'transfer_percentage_or_amount' => $pt['transfer_percentage_or_amount'],
                    'account_wise_tax'              => $accountTax,
                ] );
            }
            $metadata = apply_filters(
                'spp_product_wise_meta_data',
                $metadata,
                $orderId,
                $accountId
            );
            $result = $this->executeTransfer(
                $stripeAmount,
                $currency,
                $chargeId,
                $accountId,
                $description,
                $metadata,
                'spp_' . $orderId . '_' . $storedId . '_pp_' . $index . '_' . $attemptSalt,
                $structuralLegKey,
                [
                    'order_item_id'      => (int) ($pt['order_item_id'] ?? 0),
                    'product_id'         => (int) ($pt['product_id'] ?? 0),
                    'ordered_product_id' => (int) ($pt['ordered_product_id'] ?? 0),
                    'leg'                => 'subtotal',
                ]
            );
            $suffix = ( $pt['transfer_type'] === 'percentage' ? $pt['transfer_percentage_or_amount'] . '%' : '$' . $pt['transfer_percentage_or_amount'] . ' fixed' );
            $label = 'Product #' . $pt['product_id'] . ' Transfer (' . $suffix . ')';
            $this->recordResult(
                $result,
                $orderAdapter,
                $orderId,
                $accountId,
                $chargeId,
                $xferAmt,
                $label,
                $platformAccountId,
                $integrationSource,
                $results,
                [
                    'transfer_type'          => ( ($pt['product_type'] ?? '') === 'variation' || ($pt['product_type'] ?? '') === 'subscription_variation' ? ( $pt['transfer_type'] === 'percentage' ? 10 : 11 ) : (( $pt['transfer_type'] === 'percentage' ? 8 : 9 )) ),
                    'transfer_entered_value' => (float) $pt['transfer_percentage_or_amount'],
                    'transfer_tax_value'     => (float) $accountTax,
                    'item_total'             => (float) ($pt['item_total'] ?? 0),
                    'item_transfer_amount'   => (float) $xferAmt,
                    'item_tax_total'         => (float) ($pt['item_tax_total'] ?? 0),
                    'product_id'             => (int) ($pt['product_id'] ?? 0),
                    'ordered_product_id'     => (int) ($pt['ordered_product_id'] ?? 0),
                ]
            );
            $this->accumulateEmailRow( 'product_transfer', $result, [
                'product_id'                   => $pt['product_id'],
                'account_id'                   => $accountId,
                'transfer_type'                => $pt['transfer_type'],
                'transfer_percentage_or_fixed' => $pt['transfer_percentage_or_amount'],
                'transfer_value'               => $xferAmt,
                'account_wise_tax'             => ( $transferTaxes === '1' ? $accountTax : '' ),
                'item_tax_total'               => (float) ($pt['item_tax_total'] ?? 0),
            ] );
            ++$index;
        }
        $globalShipAmount = $plan['global_shipping_amount'];
        $originalGlobalShipAmount = $globalShipAmount;
        // 3.7.0 fix: snapshot, mirrors the
        // global-transfer fix above.
        $shipPoolRemaining = $globalShipAmount;
        $totalShippingTax = $this->sumShippingTax( $allTaxesArray );
        // Same proportional-scaling defense for shipping percentages summing >100%.
        $shipPercentageScalingFactor = self::computePercentageScalingFactorWithValidation(
            $globalAccounts,
            'bsd_global_shipping_type',
            'bsd_global_shipping_percentage_amount',
            $strictConfiguredEconomics
        );
        if ( $shipPercentageScalingFactor < 1.0 ) {
            $rawShipSum = self::sumAccountPercentagesWithValidation(
                $globalAccounts,
                'bsd_global_shipping_type',
                'bsd_global_shipping_percentage_amount',
                $strictConfiguredEconomics
            );
            self::log( sprintf(
                'Order %d: multi-account global shipping percentages sum to %s%% (>100). Scaling each percentage by factor %s.',
                $orderId,
                number_format( $rawShipSum, 2 ),
                number_format( $shipPercentageScalingFactor, 4 )
            ) );
        }
        $storeTotalShipTransferred = $this->precomputeGlobalShippingTotal( $globalAccounts, $originalGlobalShipAmount, $strictConfiguredEconomics );
        // 3.8.0: same native-preference winners as the product-amount pass (dedup is WITHIN
        // each pass — the winning row pays once here AND once there, so a vendor can still
        // receive both a product split and a shipping split, just never a duplicate of either).
        $globalWinners = $this->selectGlobalWinners( $globalAccounts, $this->stripeMode );
        $globalShippingManifestPosition = 0;
        foreach ( $globalAccounts as $acct ) {
            $structuralLegKey = self::wooGlobalStructuralKey( 'shipping', (array) $acct, $globalShippingManifestPosition++ );
            if ( $shipPoolRemaining <= 0 ) {
                break;
            }
            // 3.8.0: resolve the saved id to this charge's mode for the same vendor.
            $storedId = (string) ($acct['bsd_connected_account_id'] ?? '');
            $resolvedAcc = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $accountId = $resolvedAcc['id'];
            $cid = (string) ($acct['bsd_connected_id'] ?? '');
            if ( $cid !== '' && $accountId !== '' && empty( $globalWinners[$cid] ) ) {
                self::log( sprintf(
                    'Order %d: global shipping row (%s → %s) deduplicated — another row is the winner for this destination.',
                    $orderId,
                    $storedId,
                    $accountId
                ) );
                ++$index;
                continue;
            }
            $shipType = $acct['bsd_global_shipping_type'] ?? '';
            $shipValue = (float) ($acct['bsd_global_shipping_percentage_amount'] ?? 0);
            if ( $strictConfiguredEconomics && $shipType !== '' && !in_array( $shipType, array('percentage', 'amount'), true ) ) {
                $this->recordSkippedLeg( $orderId, 'Store-wide shipping transfer was skipped because its saved calculation type is invalid; no transfer was sent for that rule.' );
                ++$index;
                continue;
            }
            if ( empty( $shipType ) || empty( $shipValue ) ) {
                ++$index;
                continue;
            }
            $accountTax = 0.0;
            $xferAmt = 0.0;
            if ( $shipType === 'percentage' ) {
                if ( $strictConfiguredEconomics ) {
                    $percentage = CurrencyHelper::normalizePercentage( $acct['bsd_global_shipping_percentage_amount'] ?? null );
                    if ( $percentage === null ) {
                        $this->recordSkippedLeg( $orderId, 'Store-wide shipping percentage was skipped because its saved percentage is invalid; no transfer was sent for that rule.' );
                        ++$index;
                        continue;
                    }
                    $shipValue = $percentage;
                }
                $factor = $shipValue / 100 * $shipPercentageScalingFactor;
                $xferAmt = self::computeGlobalPercentageShareWithValidation(
                    $originalGlobalShipAmount,
                    $shipValue,
                    $shipPercentageScalingFactor,
                    $strictConfiguredEconomics
                );
                $accountTax = $this->computeShippingTax(
                    $transferTaxes,
                    $taxType,
                    $totalShippingTax,
                    $factor,
                    $xferAmt,
                    $storeTotalShipTransferred,
                    count( $globalAccounts )
                );
                if ( $xferAmt > $shipPoolRemaining ) {
                    $this->recordSkippedShippingOverdraw(
                        $orderId,
                        $accountId,
                        $xferAmt,
                        $shipPoolRemaining,
                        $currency
                    );
                    ++$index;
                    continue;
                }
            } else {
                $xferAmt = $shipValue;
                $accountTax = $this->computeShippingTaxFixed(
                    $transferTaxes,
                    $taxType,
                    $totalShippingTax,
                    $xferAmt,
                    $storeTotalShipTransferred,
                    count( $globalAccounts )
                );
                if ( $xferAmt > $shipPoolRemaining ) {
                    $this->recordSkippedShippingOverdraw(
                        $orderId,
                        $accountId,
                        $xferAmt,
                        $shipPoolRemaining,
                        $currency
                    );
                    ++$index;
                    continue;
                }
            }
            if ( $xferAmt <= 0 ) {
                ++$index;
                continue;
            }
            $stripeAmount = $this->toStripeTransferAmount(
                $xferAmt,
                $accountTax,
                $transferTaxes,
                $currency
            );
            if ( $stripeAmount < $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                // T-SKIPLOG (3.8.1): a planned store-wide SHIPPING split fell below Stripe's
                // minimum. Only reachable with $xferAmt > 0 (the $xferAmt <= 0 guard above
                // already skipped, unrecorded, when there is no shipping) — so this is a
                // genuine shipping leg that was dropped, never a shipping_total == 0 phantom.
                $this->recordSkippedLeg( $orderId, sprintf( 'Store-wide shipping transfer to %s was skipped — the amount (%s) is below Stripe\'s minimum transfer amount.', $accountId, $this->formatCents( $stripeAmount, $currency ) ) );
                ++$index;
                continue;
            }
            $metadata = $baseMeta;
            if ( $transferTaxes === '1' ) {
                $metadata['account_wise_tax'] = $accountTax;
            }
            $filterHook = ( $shipType === 'percentage' ? 'spp_shipping_transfer_meta_data' : 'spp_global_shipping_transfer_meta_data' );
            $metadata = apply_filters(
                $filterHook,
                $metadata,
                $orderId,
                $accountId
            );
            $idempSuffix = ( $shipType === 'percentage' ? 'gsp' : 'gsa' );
            $result = $this->executeTransfer(
                $stripeAmount,
                $currency,
                $chargeId,
                $accountId,
                $description,
                $metadata,
                // 3.8.0: key on the STORED id (stable across upgrade).
                'spp_' . $orderId . '_' . $storedId . '_' . $idempSuffix . '_' . $index . '_' . $attemptSalt,
                $structuralLegKey,
                []
            );
            $suffix = ( $shipType === 'percentage' ? $shipValue . '%' : '$' . $shipValue . ' fixed' );
            $label = 'Global Shipping Transfer (' . $suffix . ')';
            $this->recordResult(
                $result,
                $orderAdapter,
                $orderId,
                $accountId,
                $chargeId,
                $xferAmt,
                $label,
                $platformAccountId,
                $integrationSource,
                $results,
                [
                    'transfer_type'          => ( $shipType === 'percentage' ? 3 : 4 ),
                    'transfer_entered_value' => $shipValue,
                    'transfer_tax_value'     => $accountTax,
                    'item_total'             => $originalGlobalShipAmount,
                    'item_transfer_amount'   => $xferAmt,
                    'product_id'             => 0,
                    'ordered_product_id'     => 0,
                ]
            );
            $this->accumulateEmailRow( 'global_shippint_transfer', $result, [
                'account_id'                   => $accountId,
                'transfer_type'                => $shipType,
                'transfer_percentage_or_fixed' => $shipValue,
                'transfer_value'               => $xferAmt,
            ] );
            // shipPoolRemaining is for early-exit / fixed-amount overdraw protection only;
            // percentage transfers always compute against $originalGlobalShipAmount above.
            $shipPoolRemaining -= $xferAmt;
            ++$index;
        }
        $productShippingManifestSlots = array();
        foreach ( $plan['product_shipping_transfers'] as $pst ) {
            $productShippingRecipientSlot = self::wooProductRecipientSlot( (array) $pst, $productShippingManifestSlots );
            $structuralLegKey = self::wooProductStructuralKey( 'shipping', (array) $pst, $productShippingRecipientSlot );
            $xferAmt = $pst['transfer_amount'];
            // 3.8.0: resolve the product-shipping destination to the charge mode (as-is when
            // it can't map). Idempotency keys on $storedId (== the original connected_acc_id).
            $storedId = (string) ($pst['connected_acc_id'] ?? '');
            $accountId = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode )['id'];
            if ( $xferAmt <= 0 ) {
                ++$index;
                continue;
            }
            $stripeAmount = CurrencyHelper::toStripeAmount( $xferAmt, $currency );
            if ( $stripeAmount < $this->minimumStripeTransferAmount( $accountId, $orderId ) ) {
                // T-SKIPLOG (3.8.1): a planned per-product SHIPPING split fell below Stripe's
                // minimum. The calculator only emits a product_shipping_transfers row when the
                // item's shipping_cost > 0 AND a shipping split is configured, and the
                // $xferAmt <= 0 guard above already skipped (unrecorded) any zero row — so an
                // order with shipping_total == 0 reaches here for NO leg. This is Thomas's
                // exact silent-drop: a real per-product shipping leg that never fired.
                $this->recordSkippedLeg( $orderId, sprintf(
                    'Shipping transfer for Product #%s to %s was skipped — the amount (%s) is below Stripe\'s minimum transfer amount.',
                    (string) ($pst['product_id'] ?? 0),
                    $accountId,
                    $this->formatCents( $stripeAmount, $currency )
                ) );
                ++$index;
                continue;
            }
            $metadata = [];
            if ( $sendingMeta === '1' ) {
                $metadata = array_merge( $baseMeta, [
                    'product_id'                    => $pst['product_id'],
                    'transfer_type'                 => $pst['transfer_type'],
                    'transfer_percentage_or_amount' => $pst['transfer_percentage_or_amount'],
                ] );
            }
            $metadata = apply_filters(
                'spp_product_wise_shipping_transfer_meta_data',
                $metadata,
                $orderId,
                $accountId
            );
            $result = $this->executeTransfer(
                $stripeAmount,
                $currency,
                $chargeId,
                $accountId,
                $description,
                $metadata,
                'spp_' . $orderId . '_' . $storedId . '_psp_' . $index . '_' . $attemptSalt,
                $structuralLegKey,
                [
                    'order_item_id'      => (int) ($pst['email_order_item_id'] ?? $pst['order_item_id'] ?? 0),
                    'product_id'         => (int) ($pst['product_id'] ?? 0),
                    'ordered_product_id' => (int) ($pst['ordered_product_id'] ?? 0),
                ]
            );
            $suffix = ( $pst['transfer_type'] === 'percentage' ? $pst['transfer_percentage_or_amount'] . '%' : '$' . $pst['transfer_percentage_or_amount'] . ' fixed' );
            $label = 'Product #' . $pst['product_id'] . ' Shipping Transfer (' . $suffix . ')';
            $this->recordResult(
                $result,
                $orderAdapter,
                $orderId,
                $accountId,
                $chargeId,
                $xferAmt,
                $label,
                $platformAccountId,
                $integrationSource,
                $results,
                [
                    'transfer_type'          => ( $pst['transfer_type'] === 'percentage' ? 6 : 7 ),
                    'transfer_entered_value' => (float) $pst['transfer_percentage_or_amount'],
                    'item_total'             => (float) ($pst['shipping_total'] ?? $xferAmt),
                    'item_transfer_amount'   => (float) $xferAmt,
                    'product_id'             => (int) ($pst['product_id'] ?? 0),
                    'ordered_product_id'     => (int) ($pst['ordered_product_id'] ?? 0),
                ]
            );
            $this->accumulateEmailRow( 'product_shipping_transfer', $result, [
                'product_id'                   => $pst['product_id'],
                'account_id'                   => $accountId,
                'transfer_type'                => $pst['transfer_type'],
                'transfer_percentage_or_fixed' => $pst['transfer_percentage_or_amount'],
                'transfer_value'               => $xferAmt,
            ] );
            ++$index;
        }
        // 3.8.0 (F1 — PEWC port): port of the legacy product-extras transfer pass
        // (class-bsd-split-pay-stripe-connect-woo.php:2649-2714). For each PEWC add-on
        // field that has a per-group recipient (`spp_connected_accounts`), transfer the
        // raw add-on price to that account. PEWC folds the add-on price into the product
        // line subtotal, so WCOrderAdapter::getItems() has ALREADY netted the SAME field
        // prices out of the product/global split base — the add-on money is allocated
        // EXACTLY ONCE and the transfer sum cannot exceed the charge. WCOrderAdapter-only
        // (method_exists → FluentCart and other adapters are unaffected); the adapter
        // returns [] unless PEWC is active, so this block is a no-op for every non-PEWC
        // store. Routed through executeTransfer/recordResult exactly like the product
        // pass, so it inherits the per-order lock, retry-idempotency ledger dedup, and —
        // because the row is logged — automatic refund reversal in processRefund(). The
        // destination is resolved to THIS charge's mode (resolveAccountIdForVendor), the
        // same 3.8.0 normalization the other passes use (saved meta is never rewritten);
        // a genuine cross-mode id falls through as-is and is caught by the Stripe 404
        // backstop. Placed AFTER the product-shipping pass so it never shifts the index
        // (and thus the idempotency keys) of the existing passes for upgraded orders.
        if ( method_exists( $orderAdapter, 'getProductExtraTransfers' ) ) {
            if ( !is_array( $productExtraTransfers ) ) {
                $productExtraTransfers = $orderAdapter->getProductExtraTransfers();
            }
            foreach ( $productExtraTransfers as $pe ) {
                $structuralLegKey = self::wooProductExtraStructuralKey( (array) $pe );
                $peStoredId = (string) ($pe['connected_acc_id'] ?? '');
                $pePrice = (float) ($pe['price'] ?? 0);
                if ( $peStoredId === '' || $pePrice <= 0 ) {
                    ++$index;
                    continue;
                }
                $peAccountId = $this->accounts->resolveAccountIdForVendor( $peStoredId, $this->stripeMode )['id'];
                if ( $peAccountId === '' ) {
                    // T-SKIPLOG (3.8.1): a product add-on carried a positive price and a
                    // configured recipient, but no connected Stripe account resolved for it
                    // in this charge's mode — the add-on money is silently dropped. This is
                    // the engine's one genuine "no connected account resolves" skip site
                    // (the other passes let Stripe reject an unresolvable id as a failure).
                    $this->recordSkippedLeg( $orderId, sprintf( 'Product extra transfer%s was skipped — no connected Stripe account resolved for its recipient in %s mode.', ( (string) ($pe['group_title'] ?? '') !== '' ? ' (' . (string) $pe['group_title'] . ')' : '' ), $this->stripeMode ) );
                    ++$index;
                    continue;
                }
                // Currency-aware minor units (zero-decimal x1 / three-decimal x1000 /
                // default x100). Price is transferred AS-IS — no tax, qty multiply,
                // coupon, or cap — to reproduce legacy class-bsd-...:2676 exactly.
                $peStripeAmount = CurrencyHelper::toStripeAmount( $pePrice, $currency );
                if ( $peStripeAmount < $this->minimumStripeTransferAmount( $peAccountId, $orderId ) ) {
                    // T-SKIPLOG (3.8.1): planned add-on payout fell below Stripe's minimum.
                    $this->recordSkippedLeg( $orderId, sprintf(
                        'Product extra transfer%s to %s was skipped — the amount (%s) is below Stripe\'s minimum transfer amount.',
                        ( (string) ($pe['group_title'] ?? '') !== '' ? ' (' . (string) $pe['group_title'] . ')' : '' ),
                        $peAccountId,
                        $this->formatCents( $peStripeAmount, $currency )
                    ) );
                    ++$index;
                    continue;
                }
                $peGroupTitle = (string) ($pe['group_title'] ?? '');
                $peMetadata = [];
                if ( $sendingMeta === '1' ) {
                    $peMetadata = array_merge( $baseMeta, [
                        'product_id'   => $pe['product_id'] ?? 0,
                        'variation_id' => $pe['variation_id'] ?? 0,
                        'group_title'  => $peGroupTitle,
                        'add_on'       => $pe['label'] ?? '',
                    ] );
                }
                $peDescription = ( trim( $peGroupTitle ) !== '' ? $peGroupTitle . ' Transfer for Order #' . $orderId : $description );
                $result = $this->executeTransfer(
                    $peStripeAmount,
                    $currency,
                    $chargeId,
                    $peAccountId,
                    $peDescription,
                    $peMetadata,
                    'spp_' . $orderId . '_' . $peStoredId . '_pe_' . $index . '_' . $attemptSalt,
                    $structuralLegKey,
                    [
                        'order_item_id'      => (int) ($pe['order_item_id'] ?? 0),
                        'product_id'         => (int) ($pe['product_id'] ?? 0),
                        'ordered_product_id' => (int) ($pe['variation_id'] ?? 0),
                    ]
                );
                $peLabel = 'Product Extra' . (( $peGroupTitle !== '' ? ' (' . $peGroupTitle . ')' : '' )) . ' Transfer';
                $this->recordResult(
                    $result,
                    $orderAdapter,
                    $orderId,
                    $peAccountId,
                    $chargeId,
                    $pePrice,
                    $peLabel,
                    $platformAccountId,
                    $integrationSource,
                    $results,
                    [
                        'transfer_type'          => 12,
                        'transfer_entered_value' => $pePrice,
                        'transfer_tax_value'     => 0,
                        'item_total'             => $pePrice,
                        'item_transfer_amount'   => $pePrice,
                        'item_tax_total'         => 0,
                    ]
                );
                $this->accumulateEmailRow( 'product_extras_transfer', $result, [
                    'product_id'              => $pe['product_id'] ?? 0,
                    'variation_id'            => $pe['variation_id'] ?? 0,
                    'account_id'              => $peAccountId,
                    'transfer_type'           => '12',
                    'entered_transfer_value'  => $pePrice,
                    'group_title'             => $peGroupTitle,
                    'label'                   => $pe['label'] ?? '',
                    'product_extras_transfer' => (object) [
                        'id' => $result['transfer_id'] ?? '',
                    ],
                ] );
                ++$index;
            }
        }
        // 3.7.5 (Vanessa Provs / profplaza.nl — sc-7219): markTransferProcessed()
        // USED to fire here unconditionally. Vanessa's order 24884 hit this
        // failure mode: every executeTransfer() returned status='failed'
        // (Stripe rejected the destinations), no transfer_log rows landed,
        // but the order was marked done and silently never retried. The
        // next webhook delivery saw is_transfer_process_done=1 at line 45
        // and short-circuited.
        //
        // Legacy parity: class-bsd-split-pay-stripe-connect-woo.php:2475
        // has always gated on `! $any_transfer_failed`. The new-path engine
        // was missing this guard.
        //
        // Fix: only mark done when AT LEAST ONE transfer actually succeeded.
        // A mix of success+failure still marks done (failed sub-transfers
        // stay visible in the Transfers tab + an order note, retry-action
        // re-processes them). A pure all-fail run leaves the flag unset so
        // the next webhook delivery retries.
        // M5 (T-RETRY): a recomputed amount diverged from what was already transferred
        // to a vendor (an already-paid ledger row was left unmatched), so executeTransfer
        // aborted the retry before that sub-transfer's Stripe call. Emit ONE consolidated,
        // merchant-visible note and DO NOT mark the order processed — leave it for a
        // corrected retry. We return here BEFORE the all-fail branch on purpose: that
        // branch fires spp_order_transfers_all_failed (schedules an automatic retry),
        // and re-running an unchanged, divergent config would only re-abort in a loop.
        if ( $this->retryAbort ) {
            // 3.8.8: a stop caused only by unmarked transfers (old order, manual or
            // another plugin) gets its own note; the amount did not "change".
            $spp_unmarked_only = !empty( $this->retryDivergences );
            foreach ( $this->retryDivergences as $spp_div ) {
                if ( ($spp_div['resolution'] ?? '') !== 'unmarked' ) {
                    $spp_unmarked_only = false;
                    break;
                }
            }
            if ( $spp_unmarked_only ) {
                $spp_div_lines = [];
                foreach ( $this->retryDivergences as $spp_div ) {
                    $spp_div_lines[] = sprintf(
                        '%s (Stripe already shows %s sent to this account from this charge; this retry would have sent %s more)',
                        $spp_div['destination'],
                        $this->formatCents( (int) $spp_div['alreadyMinor'] ),
                        $this->formatCents( (int) $spp_div['planned'] )
                    );
                }
                $orderAdapter->addOrderNote( 'Split Pay: this retry was STOPPED to avoid paying a vendor twice. Nothing was sent to the ' . 'affected vendor, or to any vendor after it in this order. Stripe already shows money sent from ' . 'this order\'s payment to that vendor in a transfer Split Pay can\'t match to its own records ' . '(made by a Split Pay version before 3.8.0, by hand in Stripe, or by another plugin). Affected: ' . implode( '; ', $spp_div_lines ) . '. ' . 'Check the transfers for this payment in your Stripe Dashboard and send any amount still owed ' . 'from there. Retrying this order will stop again.' );
                if ( function_exists( 'do_action' ) ) {
                    do_action( 'pts_increment_counter', 'retry_aborted_unmarked_transfer' );
                }
                return $results;
            }
            $spp_div_lines = [];
            foreach ( $this->retryDivergences as $spp_div ) {
                if ( ($spp_div['resolution'] ?? '') === 'unmarked' ) {
                    $spp_div_lines[] = sprintf(
                        '%s (Stripe already shows %s sent from this charge without a Split Pay record; this retry recomputed %s)',
                        $spp_div['destination'],
                        $this->formatCents( (int) $spp_div['alreadyMinor'] ),
                        $this->formatCents( (int) $spp_div['planned'] )
                    );
                } elseif ( ($spp_div['resolution'] ?? '') === 'debt' ) {
                    $spp_div_lines[] = sprintf(
                        '%s (prior payout %s was fully applied to debt; this retry recomputed %s)',
                        $spp_div['destination'],
                        $this->formatCents( (int) $spp_div['alreadyMinor'] ),
                        $this->formatCents( (int) $spp_div['planned'] )
                    );
                } else {
                    $spp_div_lines[] = sprintf(
                        '%s (already transferred %s against this charge; this retry recomputed %s)',
                        $spp_div['destination'],
                        $this->formatCents( (int) $spp_div['alreadyMinor'] ),
                        $this->formatCents( (int) $spp_div['planned'] )
                    );
                }
            }
            $orderAdapter->addOrderNote( 'Split Pay: this retry was STOPPED before sending any new transfer to prevent a double-payment. ' . 'The payout amount for one or more vendors changed after that leg was already resolved, so ' . 'retrying would have created a SECOND vendor payment. Affected: ' . implode( '; ', $spp_div_lines ) . '. ' . 'Reconcile these transfers in your Stripe dashboard, or restore the original product split/percentage, then retry.' );
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'retry_aborted_divergence' );
            }
            return $results;
        }
        // T-SKIPLOG (3.8.1): make silently-skipped transfer legs visible. Every skip
        // site in the passes above recorded a concrete reason into $skippedLegs the
        // moment a genuinely-planned leg (valid recipient, positive amount) could not
        // fire — so Thomas's store can no longer look "done" while shipping legs are
        // quietly dropped. Consume that list ONCE here:
        //   • $firedLegs  = legs whose money is accounted for (a real transfer, an
        //     idempotent already-succeeded replay, or a debt-fully-applied withholding).
        //   • $skippedLegs = the planned legs that did NOT fire (this batch).
        //   • planned      = fired + skipped, so the badge can show an honest "M of N".
        // Emitted as ONE consolidated order note (never one-per-leg) + one summary log
        // line + a plan-summary order-meta pair the per-order badge reads. Phantom
        // shipping legs (shipping_total == 0 → zero-amount, never recorded above) can
        // never appear here. When nothing was skipped, no note and no new meta are
        // written, so a fully-fired batch stays byte-identical to before this feature.
        $spp_skipped_count = count( $this->skippedLegs );
        $spp_fired_count = 0;
        foreach ( $results as $spp_r ) {
            $spp_st = $spp_r['status'] ?? '';
            if ( $spp_st === 'success' || $spp_st === 'already_succeeded' || $spp_st === 'debt_fully_applied' ) {
                ++$spp_fired_count;
            }
        }
        if ( $spp_skipped_count > 0 ) {
            $spp_planned_count = $spp_fired_count + $spp_skipped_count;
            $spp_note = sprintf( 'Split Pay: %d planned transfer leg(s) were NOT sent for this order (the rest of the order processed normally). Review them so no vendor is underpaid:', $spp_skipped_count );
            foreach ( $this->skippedLegs as $spp_leg ) {
                $spp_note .= "\n• " . $spp_leg;
            }
            $spp_note .= "\nFull detail is in the Split Pay log (WooCommerce → Status → Logs, source \"split-pay\").";
            $orderAdapter->addOrderNote( $spp_note );
            self::log( sprintf(
                'Order %d: %d of %d planned transfer leg(s) fired; %d skipped (see the order note for the grouped reasons).',
                $orderId,
                $spp_fired_count,
                $spp_planned_count,
                $spp_skipped_count
            ) );
            // Plan-summary meta → honest per-order badge in
            // WooCommerceIntegration::renderDelayedTransferNotice(): amber "M of N sent"
            // instead of a green all-clear whenever fired < planned.
            $orderAdapter->setOrderMeta( '_spp_transfers_planned', (string) $spp_planned_count );
            $orderAdapter->setOrderMeta( '_spp_transfers_skipped', (string) $spp_skipped_count );
        } elseif ( (string) $orderAdapter->getOrderMeta( '_spp_transfers_skipped' ) !== '' ) {
            // A prior batch recorded skips but this (retry) batch fired every planned leg
            // — clear the plan-summary so the badge returns to green. Only touches orders
            // that actually carry the meta, so a never-skipped order stays untouched.
            $orderAdapter->setOrderMeta( '_spp_transfers_skipped', '0' );
            $orderAdapter->setOrderMeta( '_spp_transfers_planned', (string) $spp_fired_count );
        }
        $hasAnySuccess = false;
        $hasRetryableFailure = false;
        // status 'failed' = transient/unknown → worth retrying
        $hasPermanentFailure = false;
        // status 'failed_permanent' = can never succeed on retry (3.8.0)
        foreach ( $results as $r ) {
            $st = $r['status'] ?? '';
            // 'already_succeeded' (idempotent-retry skip) counts as a success: the money
            // for that destination moved on a prior run, so the order is not all-fail.
            // 'debt_fully_applied' (3.8.0 debt ledger) likewise: the vendor's whole share
            // was withheld to clear their debt, so this destination IS resolved — the
            // order must be marked done so it is not retried into a re-deduction.
            if ( $st === 'success' || $st === 'already_succeeded' || $st === 'debt_fully_applied' ) {
                $hasAnySuccess = true;
            } elseif ( $st === 'failed_permanent' ) {
                $hasPermanentFailure = true;
            } elseif ( $st === 'failed' ) {
                $hasRetryableFailure = true;
            }
        }
        if ( ($hasRetryableFailure || $hasPermanentFailure) && ($hasAnySuccess || $hasPermanentFailure && !$hasRetryableFailure) ) {
            $orderAdapter->setOrderMeta( 'spp_has_failed_transfers', '1' );
        }
        if ( $hasAnySuccess ) {
            $orderAdapter->markTransferProcessed();
            // audit P2-5 — order-completion observability. Suite spec
            // asserts this fires exactly once per order, regardless of
            // concurrent webhook deliveries.
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'order_marked_done_all_succeeded' );
            }
            // 3.8.0: send the Transfer Confirmation email now that the batch has
            // succeeded. WooCommerce-only — the email builds a WC_Order, and other
            // integration sources (FluentCart, etc.) have their own notifications.
            if ( $integrationSource === 'woocommerce' ) {
                $this->maybeSendTransferConfirmationEmail( $orderAdapter, $orderId );
            }
        } elseif ( $hasPermanentFailure && !$hasRetryableFailure ) {
            // 3.8.0 (cross-currency / over-source): no transfer succeeded AND nothing
            // is retryable — every attempt was PERMANENTLY rejected. Leaving the
            // done-flag unset (the all-fail path below) would retry this on EVERY
            // future webhook delivery forever, with the vendor still paid $0. Mark it
            // done to stop the loop. Cause-specific guidance stays in each transfer's
            // note so source-headroom failures are never mislabeled as currency errors.
            $orderAdapter->markTransferProcessed();
            self::log( sprintf( 'Order %d: every transfer was PERMANENTLY rejected — marking done to stop the infinite webhook retry. See per-transfer notes for the specific configuration issue.', $orderId ) );
            $orderAdapter->addOrderNote( 'Split Pay: this order\'s payout could not be completed and will NOT be retried automatically — every transfer was permanently rejected. See the per-transfer notes above for the specific cause. Fix the configuration, then use the "Retry Split Pay Transfers" order action to re-attempt.' );
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'order_marked_done_permanent_failure' );
                do_action( 'spp_order_transfers_permanent_failure', $orderId );
            }
        } else {
            // 3.8.2: an EMPTY plan used to fall through to the all-fail wording
            // below — "every transfer attempt failed" with ZERO per-transfer notes —
            // sending merchants (and support) hunting for a Stripe failure that never
            // happened, while spp_order_transfers_all_failed kept scheduling pointless
            // auto-retries forever (found live: rallymoto.co.uk orders 121331/121328,
            // an unconfigured product + a 0% global rule). Results AND skippedLegs both
            // empty means nothing was planned at all: no product-level split, no
            // non-zero global rule, no tax/fee leg. Say exactly that, mark the order
            // done to stop the webhook/auto-retry loop, and point at the fix — the
            // manual "Retry Split Pay Transfers" action clears the done flag first, so
            // configuring a split later and retrying still pays the vendor.
            if ( empty( $results ) ) {
                if ( 0 === $spp_skipped_count ) {
                    if ( $globalTransfersVetoed ) {
                        self::log( sprintf( 'Order %d: the marketplace global-transfer veto was active and no product transfer remained. Nothing was attempted or sent.', $orderId ) );
                    } else {
                        self::log( sprintf( 'Order %d: no transfers planned — no product-level split and no non-zero global rule apply to this order. Nothing was sent.', $orderId ) );
                        $orderAdapter->addOrderNote( 'Split Pay: no transfer is configured for this order\'s products and no non-zero global rule applies — nothing was sent (this is not a failure). Configure the product\'s Connected Account and Transfer Value (or a global rule), then use the "Retry Split Pay Transfers" order action to pay the vendor for this order.' );
                        if ( function_exists( 'do_action' ) ) {
                            do_action( 'pts_increment_counter', 'order_no_transfers_configured' );
                        }
                    }
                } else {
                    // 3.8.2 (found while verifying sc-7417): every planned leg was SKIPPED
                    // before reaching Stripe, so nothing was attempted — yet this fell
                    // through to the all-fail path below, which tells the merchant "every
                    // transfer attempt for this order failed" (no attempt was made), leaves
                    // the done-flag unset, and fires spp_order_transfers_all_failed to
                    // schedule auto-retries that can never succeed because nothing about
                    // the configuration changes between them. That is the exact
                    // perpetual-retry harm the empty-plan branch was added for
                    // (rallymoto.co.uk 121331/121328), in a second shape.
                    //
                    // This is NOT hypothetical and NOT new to sc-7417: it is reachable on
                    // SHIPPED 3.8.1 whenever the only planned leg is skipped for being below
                    // Stripe's minimum transfer amount (recordSkippedLeg in the global and
                    // shipping passes). Those stores are in a retry loop today.
                    //
                    // The merchant has already been told exactly which legs were skipped and
                    // why, by the consolidated skipped-legs note above — so say nothing
                    // further here, and treat it like the empty plan it is: mark done, do
                    // not schedule a retry. The manual "Retry Split Pay Transfers" action
                    // clears the done-flag, so fixing the config and retrying still pays.
                    self::log( sprintf( 'Order %d: no transfer was attempted — all %d planned leg(s) were skipped before Stripe. Marking done (nothing to retry); see the skipped-legs note.', $orderId, $spp_skipped_count ) );
                    if ( function_exists( 'do_action' ) ) {
                        do_action( 'pts_increment_counter', 'order_no_transfers_all_skipped' );
                    }
                }
                $orderAdapter->markTransferProcessed();
                return $results;
            }
            self::log( sprintf( 'Order %d: every transfer attempt failed — NOT marking transfer-processed so the next webhook delivery can retry.', $orderId ) );
            $orderAdapter->addOrderNote( 'Split Pay: every transfer attempt for this order failed. The done flag is intentionally NOT set so the next webhook delivery (or manual Retry action) can re-attempt. See the per-transfer notes above for error details.' );
            // audit P2-5 — retry-gate observability. The 3.7.5 fix
            // (sc-7219) was "don't prematurely consume retry budget on
            // total failure" — the suite regression spec asserts this
            // counter increments rather than order_marked_done.
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'order_kept_for_retry_partial_failure' );
                // 3.7.5 (CRON-006 / ACTSCH-002): signal that EVERY transfer failed so an
                // automatic retry can be scheduled. Fired ONLY here (all-fail) — never on a
                // mixed success+fail run — because the idempotency salt bumps per run, so a
                // re-run would create FRESH transfers for any already-succeeded destination
                // (double-pay). All-fail means nothing succeeded, so a retry is money-safe.
                do_action( 'spp_order_transfers_all_failed', $orderId );
            }
        }
        return $results;
    }

    public function processRefund(
        OrderAdapterInterface $orderAdapter,
        float $refundTotal,
        float $orderTotal,
        string $integrationSource = 'woocommerce',
        ?int $refundId = null,
        ?array $lineRefundMap = null
    ) : void {
        $this->processRefundForOperation(
            $orderAdapter,
            $refundTotal,
            $orderTotal,
            $integrationSource,
            $refundId,
            $lineRefundMap,
            null
        );
    }

    /**
     * Run a refund with a stable integration-owned operation identity.
     *
     * @internal
     */
    public function processRefundForOperation(
        OrderAdapterInterface $orderAdapter,
        float $refundTotal,
        float $orderTotal,
        string $integrationSource = 'woocommerce',
        ?int $refundId = null,
        ?array $lineRefundMap = null,
        ?string $refundOperationId = null
    ) : void {
        $this->processRefundForOperationWithLegacyCompletion(
            $orderAdapter,
            $refundTotal,
            $orderTotal,
            $integrationSource,
            $refundId,
            $lineRefundMap,
            $refundOperationId,
            false
        );
    }

    /**
     * Run a refund while reconciling an authenticated legacy completion marker.
     *
     * Kept separate from the two public 3.8.3 entry points so their exact method
     * signatures remain child-class compatible for existing extensions.
     *
     * @internal
     */
    public function processRefundForOperationWithLegacyCompletion(
        OrderAdapterInterface $orderAdapter,
        float $refundTotal,
        float $orderTotal,
        string $integrationSource,
        ?int $refundId,
        ?array $lineRefundMap,
        ?string $refundOperationId,
        bool $legacyCompletionMarkerPresent
    ) : void {
        $orderId = $orderAdapter->getOrderId();
        if ( $refundTotal <= 0 || $orderTotal <= 0 ) {
            return;
        }
        $work = function () use(
            $orderAdapter,
            $refundTotal,
            $orderTotal,
            $integrationSource,
            $refundId,
            $lineRefundMap,
            $refundOperationId,
            $legacyCompletionMarkerPresent
        ) : array {
            $this->processRefundLocked(
                $orderAdapter,
                $refundTotal,
                $orderTotal,
                $integrationSource,
                $refundId,
                $lineRefundMap,
                $refundOperationId,
                $legacyCompletionMarkerPresent
            );
            return array();
        };
        $platform_lock_acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
        $platform_lock_release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
        global $wpdb;
        if ( !function_exists( $platform_lock_acquire ) || !function_exists( $platform_lock_release ) || !is_object( $wpdb ) || !isset( $wpdb->prefix ) || !method_exists( $wpdb, 'prepare' ) || !method_exists( $wpdb, 'get_var' ) || !method_exists( $wpdb, 'query' ) ) {
            $lockResult = self::withOrderLock( $orderId, $work );
            if ( !empty( $lockResult ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: another money operation is using this order, so no transfer reversal was attempted. This reversal remains retryable.' );
                throw new DeferredMoneyOperationException('Split Pay reversal remains retryable because another money operation is using this order.');
            }
            return;
        }
        if ( !$platform_lock_acquire( 10 ) ) {
            $orderAdapter->addOrderNote( 'Split Pay: platform settings are being updated, so no transfer reversal was attempted. This reversal remains retryable.' );
            throw new DeferredMoneyOperationException('Split Pay reversal remains retryable because platform settings are being updated.');
        }
        try {
            $currentSecretKey = $this->currentRefundSecretKey( $orderAdapter, $integrationSource );
            $engineSecretKey = $this->stripe->getSecretKey();
            if ( null !== $currentSecretKey && ('' === $currentSecretKey || '' === $engineSecretKey || !hash_equals( $currentSecretKey, $engineSecretKey )) ) {
                $orderAdapter->addOrderNote( 'Split Pay: the platform key changed while this reversal was starting, so no transfer reversal was attempted. This reversal remains retryable.' );
                throw new DeferredMoneyOperationException('Split Pay reversal remains retryable because the platform key changed while it was starting.');
            }
            $lockResult = self::withOrderLock( $orderId, $work );
            if ( !empty( $lockResult ) ) {
                $orderAdapter->addOrderNote( 'Split Pay: another money operation is using this order, so no transfer reversal was attempted. This reversal remains retryable.' );
                throw new DeferredMoneyOperationException('Split Pay reversal remains retryable because another money operation is using this order.');
            }
        } finally {
            $platform_lock_release();
        }
    }

    /** Freshly read exactly one historical money-completion marker value. */
    private static function readLegacyMoneyCompletionMarker( OrderAdapterInterface $orderAdapter, string $metaKey ) {
        try {
            if ( method_exists( $orderAdapter, 'getOrderMetaValuesFresh' ) ) {
                $values = $orderAdapter->getOrderMetaValuesFresh( $metaKey );
                if ( !is_array( $values ) ) {
                    throw new \RuntimeException('The integration returned malformed money-completion metadata.');
                }
                if ( count( $values ) > 1 ) {
                    throw new DeferredMoneyOperationException('Split Pay found duplicate money-completion markers.');
                }
                return ( empty( $values ) ? '' : reset( $values ) );
            }
            return ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( $metaKey ) : $orderAdapter->getOrderMeta( $metaKey ) );
        } catch ( DeferredMoneyOperationException $error ) {
            throw $error;
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not read the durable money-completion marker.', 0, $error);
        }
    }

    /** HMAC one order/operation/marker-bound grandfathered completion tombstone. */
    private static function legacyMoneyCompletionSignature( array $record, int $orderId, bool $createKey ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        try {
            $key = ( $createKey ? self::durableMoneySigningKey() : self::existingDurableMoneySigningKey() );
        } catch ( \Throwable $error ) {
            return '';
        }
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-legacy-money-completion|' . $orderId . '|' . $encoded, $key );
    }

    /** Fail closed unless a legacy-completed tombstone has the exact signed schema. */
    private static function validatedLegacyMoneyCompletion(
        $record,
        int $orderId,
        string $integration,
        string $operationId,
        string $metaKey
    ) : array {
        $keys = array(
            'v',
            'state',
            'order_id',
            'integration',
            'operation_id',
            'marker_key',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || $record['v'] !== 1 || !is_string( $record['state'] ) || $record['state'] !== 'legacy_completed' || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || $record['integration'] !== $integration || !is_string( $record['operation_id'] ) || $record['operation_id'] !== $operationId || !is_string( $record['marker_key'] ) || $record['marker_key'] !== $metaKey || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid legacy money-completion tombstone.');
        }
        $expected = self::legacyMoneyCompletionSignature( $record, $orderId, false );
        if ( $expected === '' || !hash_equals( $expected, $record['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found a modified legacy money-completion tombstone.');
        }
        return $record;
    }

    /**
     * Grandfather only stock 3.8.3's exact `1` completion marker.
     *
     * The one-time migration is entirely local and returns before gateway/provider
     * resolution. Exact journal-v2 markers continue through their existing signed
     * journal verification; every other non-empty value is rejected.
     *
     * @param array<int,string> $metaKeys Operation-scoped money markers only.
     * @return string absent, journal-v2, or legacy_completed
     */
    public static function resolveLegacyMoneyCompletion(
        OrderAdapterInterface $orderAdapter,
        string $integration,
        string $operationId,
        array $metaKeys
    ) : string {
        $orderId = $orderAdapter->getOrderId();
        $integration = trim( $integration );
        $operationId = trim( $operationId );
        $metaKeys = array_values( array_unique( $metaKeys ) );
        if ( $orderId < 1 || preg_match( '/^[a-z][a-z0-9_-]{0,31}$/D', $integration ) !== 1 || $operationId === '' || strlen( $operationId ) > 255 || empty( $metaKeys ) || count( $metaKeys ) > 8 ) {
            throw new DeferredMoneyOperationException('Split Pay refused an invalid legacy money-completion identity.');
        }
        $storedByKey = array();
        $hasLegacy = false;
        $hasJournal = false;
        foreach ( $metaKeys as $metaKey ) {
            if ( !is_string( $metaKey ) || preg_match( '/^_?spp_[A-Za-z0-9_]{1,180}$/D', $metaKey ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay refused an invalid legacy money-completion marker key.');
            }
            $stored = self::readLegacyMoneyCompletionMarker( $orderAdapter, $metaKey );
            $storedByKey[$metaKey] = $stored;
            if ( $stored === '' || $stored === null ) {
                continue;
            }
            if ( $stored === 'journal-v2' ) {
                $hasJournal = true;
                continue;
            }
            if ( $stored === '1' ) {
                $hasLegacy = true;
                continue;
            }
            if ( !is_string( $stored ) ) {
                throw new DeferredMoneyOperationException('Split Pay found a malformed money-completion marker.');
            }
            $record = json_decode( $stored, true );
            if ( json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay found a malformed money-completion marker.');
            }
            self::validatedLegacyMoneyCompletion(
                $record,
                $orderId,
                $integration,
                $operationId,
                $metaKey
            );
            $hasLegacy = true;
        }
        if ( !$hasLegacy ) {
            return ( $hasJournal ? 'journal-v2' : 'absent' );
        }
        foreach ( $storedByKey as $metaKey => $stored ) {
            if ( $stored !== '1' ) {
                continue;
            }
            $record = array(
                'v'            => 1,
                'state'        => 'legacy_completed',
                'order_id'     => $orderId,
                'integration'  => $integration,
                'operation_id' => $operationId,
                'marker_key'   => $metaKey,
                'signature'    => '',
            );
            $record['signature'] = self::legacyMoneyCompletionSignature( $record, $orderId, true );
            $record = self::validatedLegacyMoneyCompletion(
                $record,
                $orderId,
                $integration,
                $operationId,
                $metaKey
            );
            $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
            if ( !is_string( $encoded ) || $encoded === '' ) {
                throw new DeferredMoneyOperationException('Split Pay could not encode the legacy money-completion tombstone.');
            }
            try {
                $orderAdapter->setOrderMeta( $metaKey, $encoded );
            } catch ( \Throwable $error ) {
                throw new DeferredMoneyOperationException('Split Pay could not save the legacy money-completion tombstone.', 0, $error);
            }
            $readback = self::readLegacyMoneyCompletionMarker( $orderAdapter, $metaKey );
            if ( !is_string( $readback ) || !hash_equals( $encoded, $readback ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not verify the legacy money-completion tombstone.');
            }
            self::validatedLegacyMoneyCompletion(
                json_decode( $readback, true ),
                $orderId,
                $integration,
                $operationId,
                $metaKey
            );
        }
        return 'legacy_completed';
    }

    /** Resolve stock 3.8.3's WooCommerce whole-refund marker. */
    public static function resolveLegacyWooRefundCompletion( OrderAdapterInterface $orderAdapter, int $refundId ) : string {
        if ( $refundId < 1 ) {
            throw new DeferredMoneyOperationException('Split Pay refused an invalid WooCommerce refund-completion identity.');
        }
        return self::resolveLegacyMoneyCompletion(
            $orderAdapter,
            'woocommerce',
            'woo_refund:' . $refundId,
            array(self::WOO_REFUND_COMPLETION_META_PREFIX . $refundId)
        );
    }

    /** Stable whole-refund identity; unsafe identifier-free deliveries are refused. */
    private static function refundBatchIdentityHash(
        string $integration,
        int $orderId,
        ?int $refundId,
        ?string $refundOperationId
    ) : string {
        if ( null !== $refundId && $refundId > 0 ) {
            $identity = 'refund|' . $refundId;
        } elseif ( null !== $refundOperationId && trim( $refundOperationId ) !== '' ) {
            $identity = 'operation|' . hash( 'sha256', trim( $refundOperationId ) );
        } else {
            throw new DeferredMoneyOperationException('Split Pay requires a stable refund or event identity before preparing reversals.');
        }
        return hash( 'sha256', strtolower( trim( $integration ) ) . '|' . $orderId . '|' . $identity );
    }

    /**
     * Persist a provider-restored-funds instruction under the same order mutex as
     * reversal execution. Returning proves only that future POSTs are blocked; a
     * previously prepared ambiguous row still requires journal reconciliation.
     */
    public static function requestRefundCancellation(
        OrderAdapterInterface $orderAdapter,
        string $integration,
        ?int $refundId = null,
        ?string $refundOperationId = null
    ) : void {
        $orderId = $orderAdapter->getOrderId();
        $integration = strtolower( trim( $integration ) );
        if ( $orderId < 1 || !in_array( $integration, array('woocommerce', 'fluentcart'), true ) ) {
            throw new DeferredMoneyOperationException('Split Pay refused an invalid refund-cancellation identity.');
        }
        $identity = self::refundBatchIdentityHash(
            $integration,
            $orderId,
            $refundId,
            $refundOperationId
        );
        $work = static function () use(
            $orderAdapter,
            $orderId,
            $integration,
            $identity
        ) : array {
            self::persistRefundReversalCancellation( $orderAdapter, array(
                'v'                    => 1,
                'created_at'           => time(),
                'order_id'             => $orderId,
                'integration'          => $integration,
                'refund_identity_hash' => $identity,
                'reason'               => 'provider_restored_funds',
                'signature'            => '',
            ) );
            return array();
        };
        $lockResult = self::withOrderLock( $orderId, $work );
        if ( !empty( $lockResult ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not lock the order to preserve its refund cancellation.');
        }
    }

    /**
     * Return none, pending, or resolved for one authenticated cancellation.
     * Pending means local/provider/debt state still needs the engine; ordinary
     * delivery markers must not be treated as money completion in that state.
     */
    public static function refundCancellationStatus(
        OrderAdapterInterface $orderAdapter,
        string $integration,
        ?int $refundId = null,
        ?string $refundOperationId = null
    ) : string {
        $orderId = $orderAdapter->getOrderId();
        $integration = strtolower( trim( $integration ) );
        if ( $orderId < 1 || !in_array( $integration, array('woocommerce', 'fluentcart'), true ) ) {
            throw new DeferredMoneyOperationException('Split Pay refused an invalid refund-cancellation status request.');
        }
        $identity = self::refundBatchIdentityHash(
            $integration,
            $orderId,
            $refundId,
            $refundOperationId
        );
        $requests = self::readRefundReversalCancellationMap( $orderAdapter );
        if ( !isset( $requests[$identity] ) ) {
            return 'none';
        }
        foreach ( self::readMoneyOperationJournal( $orderAdapter ) as $record ) {
            if ( (string) $record['kind'] !== 'reversal' || !hash_equals( $identity, (string) $record['refund_identity_hash'] ) ) {
                continue;
            }
            if ( !in_array( (string) $record['state'], array('completed', 'definitive_failed', 'cancelled'), true ) ) {
                return 'pending';
            }
        }
        return 'resolved';
    }

    /** Bind every line-refund input, including the explicit no-line-map case. */
    private static function refundLineMapHash( ?array $lineRefundMap ) : string {
        $value = ( null === $lineRefundMap ? array(
            'kind' => 'none',
        ) : array(
            'kind'  => 'line-map',
            'value' => $lineRefundMap,
        ) );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $value ) ) : json_encode( self::canonicalMoneyRequestValue( $value ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not bind the exact refund-line inputs.');
        }
        return hash( 'sha256', 'v1|spp-refund-line-map|' . $encoded );
    }

    /** Exact legacy debt key used only to recognize already-committed old outcomes. */
    private static function legacyRefundDebtKey(
        int $orderId,
        string $transferId,
        ?int $refundId,
        ?string $refundOperationId
    ) : string {
        $operation = self::refundOperationDiscriminator( $refundOperationId );
        $discriminator = ( null !== $refundId && $refundId > 0 ? 'r' . $refundId : (( $operation !== '' ? $operation : 'd' )) );
        return 'debt_rec_' . $orderId . '_' . $discriminator . '_' . $transferId;
    }

    /**
     * Build and persist the immutable whole-refund plan, or prove that the live
     * logs and economics still match the already-signed plan exactly.
     *
     * @param array<int,array<string,mixed>> $transfers Canonical id-ascending logs.
     */
    private function prepareRefundReversalManifest(
        OrderAdapterInterface $orderAdapter,
        array $transfers,
        float $refundTotal,
        float $orderTotal,
        string $integration,
        ?int $refundId,
        ?string $refundOperationId,
        ?array $lineRefundMap,
        string $orderCurrency,
        string $settlementCurrency,
        array $sequentialPlanRows
    ) : array {
        $orderId = $orderAdapter->getOrderId();
        $identity = self::refundBatchIdentityHash(
            $integration,
            $orderId,
            $refundId,
            $refundOperationId
        );
        $lineMapHash = self::refundLineMapHash( $lineRefundMap );
        $refundMinor = CurrencyHelper::toStripeAmount( $refundTotal, $orderCurrency );
        $orderMinor = CurrencyHelper::toStripeAmount( $orderTotal, $orderCurrency );
        if ( $refundMinor < 1 || $orderMinor < 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not normalize the refund totals into exact currency units.');
        }
        $isFullRefund = $refundTotal >= $orderTotal;
        $refundRatio = $refundTotal / $orderTotal;
        $staticRows = array();
        foreach ( $transfers as $position => $row ) {
            $logId = ( isset( $row['id'] ) && is_numeric( $row['id'] ) ? (int) $row['id'] : 0 );
            $transferId = trim( (string) ($row['transfer_id'] ?? '') );
            $sourceCharge = trim( (string) ($row['charge_id'] ?? '') );
            $destination = trim( (string) ($row['transfer_destination'] ?? '') );
            if ( $logId < 1 || !self::isRealTransferId( $transferId ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $sourceCharge ) !== 1 || preg_match( '/^acct_[A-Za-z0-9]+$/D', $destination ) !== 1 || !isset( $row['transfer_amount'] ) || !is_numeric( $row['transfer_amount'] ) || isset( $row['recovered_amount'] ) && !is_numeric( $row['recovered_amount'] ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an incomplete transfer-log identity while preparing this refund.');
            }
            $loggedAmount = CurrencyHelper::toStripeAmount( (float) $row['transfer_amount'], $settlementCurrency );
            $recoveredAmount = CurrencyHelper::toStripeAmount( (float) ($row['recovered_amount'] ?? 0), $settlementCurrency );
            if ( $loggedAmount < 1 || $recoveredAmount < 0 ) {
                throw new DeferredMoneyOperationException('Split Pay found invalid transfer-log economics while preparing this refund.');
            }
            $sequentialRaw = ( isset( $row['sequential_contributions'] ) && is_string( $row['sequential_contributions'] ) ? trim( $row['sequential_contributions'] ) : '' );
            $calculated = 0;
            if ( isset( $sequentialPlanRows[$transferId] ) ) {
                $calculated = max( 0, (int) $sequentialPlanRows[$transferId]['owed_delta_minor'] );
            } elseif ( $isFullRefund ) {
                $calculated = $loggedAmount;
            } elseif ( null !== $lineRefundMap ) {
                $calculated = self::lineRefundReversalCents(
                    $row,
                    $lineRefundMap,
                    $refundRatio,
                    $settlementCurrency
                );
            } else {
                $calculated = CurrencyHelper::toStripeAmount( (float) $row['transfer_amount'] * $refundRatio, $settlementCurrency );
            }
            $baseKey = self::reversalIdempotencyKey(
                $orderId,
                $transferId,
                max( 0, $calculated ),
                $refundId,
                $refundOperationId
            );
            $staticRows[] = array(
                'position'               => (int) $position,
                'log_id'                 => $logId,
                'transfer_id'            => $transferId,
                'source_charge'          => $sourceCharge,
                'destination'            => $destination,
                'logged_amount_minor'    => $loggedAmount,
                'recovered_amount_minor' => $recoveredAmount,
                'transfer_type'          => ( is_numeric( $row['transfer_type'] ?? null ) ? (int) $row['transfer_type'] : 0 ),
                'product_id'             => ( is_numeric( $row['product_id'] ?? null ) ? max( 0, (int) $row['product_id'] ) : 0 ),
                'ordered_product_id'     => ( is_numeric( $row['ordered_product_id'] ?? null ) ? max( 0, (int) $row['ordered_product_id'] ) : 0 ),
                'sequential_hash'        => ( $sequentialRaw === '' ? '' : hash( 'sha256', $sequentialRaw ) ),
                'calculated_amount'      => max( 0, $calculated ),
                'base_idempotency_key'   => $baseKey,
                'leg_id'                 => self::reversalLegId(
                    $integration,
                    $orderId,
                    $transferId,
                    $identity
                ),
            );
        }
        $map = self::readRefundReversalManifestMap( $orderAdapter );
        if ( isset( $map[$identity] ) ) {
            $stored = $map[$identity];
            $outer = array(
                'integration'         => $integration,
                'refund_id'           => ( null !== $refundId && $refundId > 0 ? $refundId : 0 ),
                'refund_total_minor'  => $refundMinor,
                'order_total_minor'   => $orderMinor,
                'order_currency'      => $orderCurrency,
                'settlement_currency' => $settlementCurrency,
                'stripe_mode'         => $this->stripeMode,
                'line_map_hash'       => $lineMapHash,
                'batch_no_op_reason'  => ( empty( $transfers ) ? 'no-transfer-logs' : '' ),
            );
            foreach ( $outer as $field => $value ) {
                if ( !array_key_exists( $field, $stored ) || (string) $stored[$field] !== (string) $value ) {
                    throw new DeferredMoneyOperationException('Split Pay refused changed refund identity or economics for an immutable reversal manifest.');
                }
            }
            if ( count( $stored['rows'] ) !== count( $staticRows ) ) {
                throw new DeferredMoneyOperationException('Split Pay refused added or removed transfer logs for an immutable refund manifest.');
            }
            $staticFields = array(
                'position',
                'log_id',
                'transfer_id',
                'source_charge',
                'destination',
                'logged_amount_minor',
                'recovered_amount_minor',
                'transfer_type',
                'product_id',
                'ordered_product_id',
                'sequential_hash',
                'calculated_amount',
                'base_idempotency_key',
                'leg_id'
            );
            foreach ( $staticRows as $position => $current ) {
                $storedRow = $stored['rows'][$position] ?? null;
                if ( !is_array( $storedRow ) ) {
                    throw new DeferredMoneyOperationException('Split Pay found reordered transfer logs for an immutable refund manifest.');
                }
                foreach ( $staticFields as $field ) {
                    if ( !array_key_exists( $field, $storedRow ) || (string) $storedRow[$field] !== (string) $current[$field] ) {
                        throw new DeferredMoneyOperationException('Split Pay refused transfer-log or refund-economic drift for an immutable reversal manifest.');
                    }
                }
            }
            return $stored;
        }
        $manifestRows = array();
        foreach ( $staticRows as $row ) {
            $parentAmount = 0;
            $parentReversed = 0;
            $action = 'noop';
            $amount = 0;
            $reason = 'zero-refund-allocation';
            if ( $row['calculated_amount'] > 0 ) {
                $legacyDebt = null;
                $legacyDebtKey = self::legacyRefundDebtKey(
                    $orderId,
                    $row['transfer_id'],
                    $refundId,
                    $refundOperationId
                );
                try {
                    $legacyDebt = VendorDebtLedger::confirmedShortfallEvent(
                        $legacyDebtKey,
                        $row['destination'],
                        $this->stripeMode,
                        $settlementCurrency,
                        $row['calculated_amount'],
                        $orderId,
                        $row['transfer_id'],
                        ( null !== $refundId && $refundId > 0 ? $refundId : null )
                    );
                } catch ( \Throwable $error ) {
                    throw new DeferredMoneyOperationException('Split Pay could not validate an existing debt outcome before preparing this refund.', 0, $error);
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
                }
                if ( null !== $legacyDebt ) {
                    $reason = 'debt-already-recorded';
                } else {
                    try {
                        $state = $this->stripe->transferReversalState( $row['transfer_id'] );
                    } catch ( \Throwable $error ) {
                        throw new DeferredMoneyOperationException('Split Pay could not preflight every parent transfer before saving the refund manifest.', 0, $error);
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
                    }
                    $parentMismatch = !isset( 
                        $state['id'],
                        $state['amount'],
                        $state['amount_reversed'],
                        $state['remaining'],
                        $state['currency'],
                        $state['destination'],
                        $state['source_transaction']
                     ) || !hash_equals( $row['transfer_id'], (string) $state['id'] ) || (int) $state['amount'] !== $row['logged_amount_minor'] || !hash_equals( $settlementCurrency, (string) $state['currency'] ) || !hash_equals( $row['destination'], (string) $state['destination'] ) || !hash_equals( $row['source_charge'], (string) $state['source_transaction'] );
                    if ( $parentMismatch ) {
                        throw new DeferredMoneyOperationException('Split Pay found a parent Transfer that conflicts with its canonical transfer log.');
                    }
                    $parentAmount = (int) $state['amount'];
                    $parentReversed = (int) $state['amount_reversed'];
                    $amount = min( $row['calculated_amount'], (int) $state['remaining'] );
                    if ( isset( $sequentialPlanRows[$row['transfer_id']] ) ) {
                        $amount = min( $amount, max( 0, (int) $sequentialPlanRows[$row['transfer_id']]['target_through_minor'] - $parentReversed ) );
                    }
                    if ( $amount > 0 ) {
                        $action = 'reverse';
                        $reason = '';
                    } else {
                        $reason = 'provider-already-satisfied';
                    }
                }
            }
            $manifestRows[] = array_merge( $row, array(
                'parent_amount_minor'          => $parentAmount,
                'parent_reversed_before_minor' => $parentReversed,
                'action'                       => $action,
                'amount'                       => $amount,
                'amount_mode'                  => ( $action === 'reverse' ? 'explicit' : 'none' ),
                'no_op_reason'                 => $reason,
            ) );
        }
        $record = array(
            'v'                    => 1,
            'created_at'           => time(),
            'order_id'             => $orderId,
            'integration'          => $integration,
            'refund_identity_hash' => $identity,
            'refund_id'            => ( null !== $refundId && $refundId > 0 ? $refundId : 0 ),
            'refund_total_minor'   => $refundMinor,
            'order_total_minor'    => $orderMinor,
            'order_currency'       => $orderCurrency,
            'settlement_currency'  => $settlementCurrency,
            'stripe_mode'          => $this->stripeMode,
            'line_map_hash'        => $lineMapHash,
            'batch_no_op_reason'   => ( empty( $transfers ) ? 'no-transfer-logs' : '' ),
            'rows'                 => $manifestRows,
            'manifest_hash'        => '',
            'signature'            => '',
        );
        return self::persistRefundReversalManifest( $orderAdapter, $record );
    }

    /** Prepare and read back every actionable row before the caller may POST. */
    private function prepareRefundReversalJournals( OrderAdapterInterface $orderAdapter, array $manifest ) : array {
        $prepared = array();
        foreach ( $manifest['rows'] as $row ) {
            if ( (string) $row['action'] !== 'reverse' ) {
                continue;
            }
            $journal = self::readMoneyOperationJournal( $orderAdapter );
            $attempt = self::reversalJournalAttempt( $journal, (string) $row['leg_id'] );
            $operationId = self::reversalOperationId(
                (string) $manifest['integration'],
                (int) $manifest['order_id'],
                (string) $row['transfer_id'],
                (string) $row['destination'],
                (string) $manifest['settlement_currency'],
                (int) $row['amount'],
                'explicit',
                (string) $manifest['refund_identity_hash'],
                $attempt
            );
            $idempotencyKey = ( $attempt === 1 ? (string) $row['base_idempotency_key'] : (string) $row['base_idempotency_key'] . '_jr' . $attempt );
            if ( function_exists( 'apply_filters' ) ) {
                $idempotencyKey = trim( (string) apply_filters(
                    'spp_reversal_idempotency_key',
                    $idempotencyKey,
                    (int) $manifest['order_id'],
                    (string) $row['transfer_id'],
                    (string) $manifest['integration'],
                    $attempt
                ) );
            }
            if ( $idempotencyKey === '' ) {
                throw new DeferredMoneyOperationException('Split Pay could not preserve a provider idempotency key for this refund.');
            }
            $prototype = array(
                'order_id'             => (int) $manifest['order_id'],
                'integration'          => (string) $manifest['integration'],
                'operation_id'         => $operationId,
                'source_transaction'   => (string) $row['transfer_id'],
                'refund_identity_hash' => (string) $manifest['refund_identity_hash'],
            );
            $metadata = self::reversalRequestMetadata( $prototype );
            $requestHash = self::moneyRequestHash( array(
                'transfer' => (string) $row['transfer_id'],
                'amount'   => array(
                    'mode'  => 'explicit',
                    'value' => (int) $row['amount'],
                ),
                'metadata' => $metadata,
            ), $idempotencyKey );
            if ( $requestHash === '' ) {
                throw new DeferredMoneyOperationException('Split Pay could not bind the exact transfer-reversal request.');
            }
            $existing = false;
            $record = self::prepareReversalJournal(
                $orderAdapter,
                (string) $manifest['integration'],
                $operationId,
                (string) $row['leg_id'],
                (string) $row['transfer_id'],
                (string) $row['source_charge'],
                (string) $row['destination'],
                (string) $manifest['settlement_currency'],
                (string) $manifest['stripe_mode'],
                (int) $row['calculated_amount'],
                (int) $row['amount'],
                (string) $manifest['refund_identity_hash'],
                (int) $manifest['refund_id'],
                (string) $manifest['manifest_hash'],
                (int) $row['position'],
                (int) $row['parent_amount_minor'],
                (int) $row['parent_reversed_before_minor'],
                $idempotencyKey,
                $requestHash,
                $attempt,
                $existing
            );
            $prepared[$operationId] = array(
                'record'   => $record,
                'existing' => $existing,
            );
        }
        $fresh = self::readMoneyOperationJournal( $orderAdapter );
        foreach ( $prepared as $operationId => $item ) {
            if ( !isset( $fresh[$operationId] ) || !hash_equals( (string) $item['record']['signature'], (string) $fresh[$operationId]['signature'] ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not verify every reversal journal row before provider work.');
            }
            $prepared[$operationId]['record'] = $fresh[$operationId];
        }
        return $prepared;
    }

    /** Whole-refund manifest + all-row write-ahead execution path. */
    private function processRefundLocked(
        OrderAdapterInterface $orderAdapter,
        float $refundTotal,
        float $orderTotal,
        string $integrationSource,
        ?int $refundId,
        ?array $lineRefundMap,
        ?string $refundOperationId,
        bool $legacyCompletionMarkerPresent
    ) : void {
        $orderId = $orderAdapter->getOrderId();
        $integrationSource = strtolower( trim( $integrationSource ) );
        if ( $orderId < 1 || !in_array( $integrationSource, array('woocommerce', 'fluentcart'), true ) ) {
            throw new DeferredMoneyOperationException('Split Pay refused an invalid refund integration identity.');
        }
        $cancellationStatus = self::refundCancellationStatus(
            $orderAdapter,
            $integrationSource,
            $refundId,
            $refundOperationId
        );
        if ( $cancellationStatus === 'resolved' ) {
            return;
        }
        // 3.8.5: re-read under the lock. A refund deducted from the order's first
        // transfer (possibly by a release that ran while this refund waited) has
        // nothing left to reverse.
        if ( $integrationSource === 'woocommerce' && null !== $refundId && method_exists( $orderAdapter, 'getOrderMetaFresh' ) ) {
            $deducted = $orderAdapter->getOrderMetaFresh( '_spp_pretransfer_refund_ids' );
            if ( is_array( $deducted ) && in_array( (int) $refundId, array_map( 'intval', $deducted ), true ) ) {
                return;
            }
        }
        $cancellationRequested = $cancellationStatus === 'pending';
        $this->stripeMode = TransferLogger::resolveStripeMode( $this->stripe->getSecretKey() );
        $moneyLockSetMode = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_money_lock_set_mode';
        if ( function_exists( $moneyLockSetMode ) ) {
            $moneyLockSetMode( $this->stripeMode );
        }
        $orderCurrency = strtolower( trim( $orderAdapter->getCurrency() ) );
        if ( preg_match( '/^[a-z]{3}$/D', $orderCurrency ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay cannot reverse transfers without the exact order currency.');
        }
        $settlementCurrency = strtolower( trim( (string) $orderAdapter->getOrderMeta( '_spp_settlement_currency' ) ) );
        if ( $settlementCurrency === '' ) {
            $settlementCurrency = $orderCurrency;
        }
        if ( preg_match( '/^[a-z]{3}$/D', $settlementCurrency ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay cannot reverse transfers without the exact settlement currency.');
        }
        $transfers = $this->logger->getTransfersByOrderIdStrict( $orderId, $integrationSource );
        // 3.8.5 (R1): a failed-charge reversal reverses only the transfers that failed
        // charge funded. A declined attempt followed by a successful retry on the same
        // PaymentIntent must not claw back the transfers the successful charge paid.
        if ( $integrationSource === 'woocommerce' && is_string( $refundOperationId ) && preg_match( '/^woo_failure:([a-f0-9]{64})$/D', $refundOperationId, $failureMatch ) === 1 ) {
            $failedChargeHash = $failureMatch[1];
            $transfers = array_values( array_filter( $transfers, static function ( $row ) use($failedChargeHash) : bool {
                $rowCharge = ( is_array( $row ) ? trim( (string) ($row['charge_id'] ?? '') ) : '' );
                if ( preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $rowCharge ) !== 1 ) {
                    return true;
                    // Malformed/unknown source identity: keep it for the existing refusal path.
                }
                return hash( 'sha256', $rowCharge ) === $failedChargeHash;
            } ) );
        }
        if ( empty( $transfers ) ) {
            $processed = ( method_exists( $orderAdapter, 'isTransferProcessedFresh' ) ? (bool) $orderAdapter->isTransferProcessedFresh() : $orderAdapter->isTransferProcessed() );
            if ( !$processed ) {
                throw new DeferredMoneyOperationException('Split Pay found no canonical transfer logs and cannot prove that this order ever completed transfer processing.');
            }
        }
        $isFullRefund = $refundTotal >= $orderTotal;
        $isSequential = $integrationSource === 'woocommerce' && (string) $orderAdapter->getOrderMeta( '_spp_global_calculation_mode' ) === 'sequential';
        if ( !$isFullRefund && null !== $lineRefundMap && $isSequential && !self::sequentialLineRefundRowsAreSafe(
            $transfers,
            $lineRefundMap,
            $orderId,
            $settlementCurrency
        ) ) {
            throw new DeferredMoneyOperationException('Split Pay cannot safely reverse this sequential line refund without every signed transfer association.');
        }
        $sequentialPlanRows = array();
        if ( $isSequential && is_array( $lineRefundMap ) && isset( $lineRefundMap['sequential_refund_state'] ) && is_array( $lineRefundMap['sequential_refund_state'] ) ) {
            if ( null === $refundId || $refundId < 1 ) {
                throw new DeferredMoneyOperationException('Split Pay requires the WooCommerce refund id for an immutable sequential refund plan.');
            }
            $planKey = '_spp_seq_refund_plan_' . $refundId;
            $storedPlan = (string) (( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( $planKey ) : $orderAdapter->getOrderMeta( $planKey ) ));
            $plan = self::prepareSequentialRefundPlan(
                $transfers,
                $lineRefundMap['sequential_refund_state'],
                $orderId,
                $refundId,
                $settlementCurrency,
                $storedPlan
            );
            if ( null !== $plan && $storedPlan === '' ) {
                $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $plan ) : json_encode( $plan ) );
                if ( !is_string( $encoded ) || $encoded === '' ) {
                    $plan = null;
                } else {
                    try {
                        $orderAdapter->setOrderMeta( $planKey, $encoded );
                        $freshPlan = (string) (( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( $planKey ) : $orderAdapter->getOrderMeta( $planKey ) ));
                    } catch ( \Throwable $error ) {
                        throw new DeferredMoneyOperationException('Split Pay could not save its immutable sequential refund plan.', 0, $error);
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
                    }
                    $plan = ( hash_equals( $encoded, $freshPlan ) ? self::prepareSequentialRefundPlan(
                        $transfers,
                        $lineRefundMap['sequential_refund_state'],
                        $orderId,
                        $refundId,
                        $settlementCurrency,
                        $freshPlan
                    ) : null );
                }
            }
            if ( null === $plan ) {
                throw new DeferredMoneyOperationException('Split Pay could not prepare and read back the immutable sequential refund plan.');
            }
            foreach ( $plan['rows'] as $row ) {
                $sequentialPlanRows[(string) $row['transfer_id']] = $row;
            }
        }
        $manifest = $this->prepareRefundReversalManifest(
            $orderAdapter,
            $transfers,
            $refundTotal,
            $orderTotal,
            $integrationSource,
            $refundId,
            $refundOperationId,
            $lineRefundMap,
            $orderCurrency,
            $settlementCurrency,
            $sequentialPlanRows
        );
        $prepared = $this->prepareRefundReversalJournals( $orderAdapter, $manifest );
        $reversedCount = 0;
        $failedCount = 0;
        $incompleteCount = 0;
        $cancelledCount = 0;
        $reversedTransferIds = array();
        foreach ( $prepared as $item ) {
            try {
                if ( $cancellationRequested ) {
                    $outcome = $this->executeCancelledReversalJournal( $orderAdapter, $item['record'] );
                } elseif ( $legacyCompletionMarkerPresent ) {
                    $outcome = $this->reconcileLegacyMarkedReversalJournal( $orderAdapter, $item['record'] );
                } else {
                    $outcome = $this->executePreparedReversalJournal( $orderAdapter, $item['record'], !empty( $item['existing'] ) );
                }
                if ( (string) $outcome['status'] === 'provider' ) {
                    ++$reversedCount;
                    $reversedTransferIds[] = (string) $item['record']['source_transaction'];
                } elseif ( (string) $outcome['status'] === 'debt' ) {
                    ++$failedCount;
                } elseif ( (string) $outcome['status'] === 'cancelled' ) {
                    ++$cancelledCount;
                }
            } catch ( \Throwable $error ) {
                ++$failedCount;
                ++$incompleteCount;
                self::runBestEffortSideEffect( 'refund reversal incomplete order note', static function () use($orderAdapter, $item) : void {
                    $orderAdapter->addOrderNote( sprintf( 'Split Pay: transfer %s reversal remains incomplete and retryable.', (string) $item['record']['source_transaction'] ) );
                }, 'preserving the durable incomplete reversal state' );
            }
        }
        if ( $incompleteCount > 0 ) {
            throw new DeferredMoneyOperationException('Split Pay reversal remains incomplete because one or more signed journal rows are unresolved.');
        }
        if ( empty( $transfers ) ) {
            self::runBestEffortSideEffect( 'refund no-transfers order note', static function () use($orderAdapter) : void {
                $orderAdapter->addOrderNote( 'Split Pay: no completed transfers were logged for this processed order, so no reversal was required.' );
            }, 'preserving the signed completed no-op refund outcome' );
        }
        $refundRatio = $refundTotal / $orderTotal;
        if ( $reversedCount > 0 || $failedCount > 0 ) {
            self::runBestEffortSideEffect( 'refund summary order note', static function () use(
                $orderAdapter,
                $reversedCount,
                $failedCount,
                $refundRatio
            ) : void {
                $orderAdapter->addOrderNote( sprintf(
                    'Split Pay Refund Summary: %d transfer(s) reversed, %d failed. Refund ratio: %s%%',
                    $reversedCount,
                    $failedCount,
                    round( $refundRatio * 100, 2 )
                ) );
            }, 'preserving the completed provider and debt outcomes' );
        }
        if ( function_exists( 'do_action' ) ) {
            self::runBestEffortSideEffect( 'spp_refund_processed action', static function () use(
                $orderId,
                $refundTotal,
                $orderTotal,
                $refundRatio,
                $isFullRefund,
                $reversedCount,
                $failedCount,
                $cancelledCount,
                $reversedTransferIds,
                $integrationSource
            ) : void {
                do_action( 'spp_refund_processed', array(
                    'order_id'              => $orderId,
                    'refund_total'          => $refundTotal,
                    'order_total'           => $orderTotal,
                    'refund_ratio'          => $refundRatio,
                    'is_full_refund'        => $isFullRefund,
                    'reversed_count'        => $reversedCount,
                    'failed_count'          => $failedCount,
                    'cancelled_count'       => $cancelledCount,
                    'reversed_transfer_ids' => $reversedTransferIds,
                    'integration_source'    => $integrationSource,
                ) );
            }, 'preserving the fully terminal signed refund outcome' );
        }
    }

    /** Resolve the current platform key so a refund cannot cross a key rotation. */
    private function currentRefundSecretKey( OrderAdapterInterface $orderAdapter, string $integrationSource ) : ?string {
        if ( !function_exists( 'get_option' ) ) {
            return null;
        }
        $mode = TransferLogger::resolveStripeMode( $this->stripe->getSecretKey() );
        $is_test = 'test' === $mode;
        if ( 'fluentcart' === $integrationSource ) {
            $key = (string) get_option( ( $is_test ? 'spp_fc_stripe_test_secret_key' : 'spp_fc_stripe_live_secret_key' ), '' );
            if ( '' !== trim( $key ) ) {
                return trim( $key );
            }
            if ( class_exists( '\\SplitPay\\Core\\PlatformDetector' ) ) {
                return trim( (string) PlatformDetector::platformKey( $mode ) );
            }
            return '';
        }
        if ( 'woocommerce' !== $integrationSource || !method_exists( $orderAdapter, 'getRawOrder' ) ) {
            return null;
        }
        $rawOrder = $orderAdapter->getRawOrder();
        if ( !is_object( $rawOrder ) || !method_exists( $rawOrder, 'get_payment_method' ) || 'stripe' !== (string) $rawOrder->get_payment_method() ) {
            return null;
        }
        $key = (string) get_option( ( $is_test ? 'spp_wc_stripe_test_secret_key' : 'spp_wc_stripe_live_secret_key' ), '' );
        if ( '' === trim( $key ) ) {
            $key = (string) get_option( ( $is_test ? 'stripe_test_api_secret_key' : 'stripe_api_secret_key' ), '' );
        }
        if ( '' === trim( $key ) ) {
            $settings = get_option( 'woocommerce_stripe_settings', array() );
            $native = ( is_array( $settings ) ? $settings[( $is_test ? 'test_secret_key' : 'secret_key' )] ?? '' : '' );
            $key = ( is_scalar( $native ) ? (string) $native : '' );
        }
        return trim( $key );
    }

    /**
     * Compute a per-account percentage transfer against the ORIGINAL pool total.
     * Pure function; safe to unit-test.
     *
     * Mirrors legacy class-bsd-...::transfer_controller line 1556-1557 semantics:
     * each percentage applies independently to the order's eligible global subtotal.
     *
     * @param float $originalGlobalAmount  Eligible global subtotal at order start.
     * @param float $accountPercentage     Percentage configured on the account (0-100).
     * @param float $scalingFactor         1.0 normally; <1 when sum>100% (see
     *                                     computePercentageScalingFactor).
     * @return float Transfer amount in major units (e.g. dollars).
     */
    public static function computeGlobalPercentageShare( float $originalGlobalAmount, float $accountPercentage, float $scalingFactor = 1.0 ) : float {
        return self::computeGlobalPercentageShareWithValidation(
            $originalGlobalAmount,
            $accountPercentage,
            $scalingFactor,
            false
        );
    }

    /**
     * Compute a global percentage share with optional strict normalization.
     *
     * @since 3.8.4
     */
    public static function computeGlobalPercentageShareWithValidation(
        float $originalGlobalAmount,
        float $accountPercentage,
        float $scalingFactor = 1.0,
        bool $strict = false
    ) : float {
        if ( !$strict ) {
            if ( $originalGlobalAmount <= 0 || $accountPercentage <= 0 ) {
                return 0.0;
            }
            return $originalGlobalAmount * ($accountPercentage / 100) * $scalingFactor;
        }
        $percentage = ( $strict ? CurrencyHelper::normalizePercentage( $accountPercentage ) : $accountPercentage );
        if ( !is_finite( $originalGlobalAmount ) || !is_finite( $scalingFactor ) || $originalGlobalAmount <= 0 || $scalingFactor < 0 || $percentage === null || $percentage <= 0 ) {
            return 0.0;
        }
        return $originalGlobalAmount * ($percentage / 100) * $scalingFactor;
    }

    /**
     * Returns 1.0 when the sum of percentage-typed accounts is <=100; otherwise
     * returns 100/sum so callers can multiply each percentage factor and have
     * transfers sum to exactly 100% of the eligible pool.
     *
     * @param array  $accounts        Rows from wp_bsd_strp_connected_id.
     * @param string $typeKey         Field name with the "percentage"/"amount" discriminator.
     * @param string $percentageKey   Field name with the percentage value.
     */
    public static function computePercentageScalingFactor( array $accounts, string $typeKey = 'bsd_spscwt_type', string $percentageKey = 'bsd_spscwt_percentage_amount' ) : float {
        return self::computePercentageScalingFactorWithValidation(
            $accounts,
            $typeKey,
            $percentageKey,
            false
        );
    }

    /**
     * Compute percentage scaling with optional strict normalization.
     *
     * @since 3.8.4
     */
    public static function computePercentageScalingFactorWithValidation(
        array $accounts,
        string $typeKey = 'bsd_spscwt_type',
        string $percentageKey = 'bsd_spscwt_percentage_amount',
        bool $strict = false
    ) : float {
        $sum = self::sumAccountPercentagesWithValidation(
            $accounts,
            $typeKey,
            $percentageKey,
            $strict
        );
        if ( $sum > 100.0 && $sum > 0 ) {
            return 100.0 / $sum;
        }
        return 1.0;
    }

    /**
     * Sum the percentage values of percentage-typed accounts. Helper for the
     * scaling factor + warning-log paths.
     */
    public static function sumAccountPercentages( array $accounts, string $typeKey = 'bsd_spscwt_type', string $percentageKey = 'bsd_spscwt_percentage_amount' ) : float {
        return self::sumAccountPercentagesWithValidation(
            $accounts,
            $typeKey,
            $percentageKey,
            false
        );
    }

    /**
     * Sum percentage rows with optional strict normalization.
     *
     * @since 3.8.4
     */
    public static function sumAccountPercentagesWithValidation(
        array $accounts,
        string $typeKey = 'bsd_spscwt_type',
        string $percentageKey = 'bsd_spscwt_percentage_amount',
        bool $strict = false
    ) : float {
        $sum = 0.0;
        foreach ( $accounts as $acct ) {
            if ( ($acct[$typeKey] ?? 'percentage') === 'percentage' ) {
                if ( $strict ) {
                    $percentage = CurrencyHelper::normalizePercentage( $acct[$percentageKey] ?? null );
                    if ( $percentage !== null ) {
                        $sum += $percentage;
                    }
                } else {
                    $sum += (float) ($acct[$percentageKey] ?? 0);
                }
            }
        }
        return $sum;
    }

    /**
     * Minimum transferable amount in Stripe's smallest currency unit (cents).
     * Stripe rejects transfers below 1 unit; the `spp_minimum_transfer_amount`
     * filter lets integrators raise the floor (e.g. skip sub-threshold vendor
     * transfers). Always returns at least 1.
     *
     * @param string $accountId Destination connected account.
     * @param int    $orderId   WC order id.
     * @return int
     */
    /**
     * 3.8.2 (sibling of sc-7417, found by the same sweep): a configured store-wide
     * SHIPPING split that exceeds what is left of the shipping pool was dropped in
     * total silence — no note, no log, no skipped-leg record. The merchant saw
     * shipping money simply stay on the platform with no explanation, and when it
     * was the only planned leg the order reported "no non-zero global rule applies",
     * which is false.
     *
     * The pool shrinks legitimately (per-product shipping transfers are subtracted
     * from it in TransferCalculator), so a fixed store-wide shipping rule that was
     * affordable yesterday can silently stop firing after a product gains its own
     * shipping split. That is a real, reachable configuration, not an edge case.
     *
     * Recording only. No money changes: the leg is skipped exactly as before.
     */
    private function recordSkippedShippingOverdraw(
        int $orderId,
        string $accountId,
        float $xferAmt,
        float $poolRemaining,
        string $currency
    ) : void {
        $this->recordSkippedLeg( $orderId, sprintf(
            'Store-wide shipping transfer of %s to %s was skipped — only %s of this order\'s shipping is still eligible for store-wide splits (per-product shipping splits are taken out of that pool first).',
            $this->formatCents( CurrencyHelper::toStripeAmount( $xferAmt, $currency ), $currency ),
            $accountId,
            $this->formatCents( CurrencyHelper::toStripeAmount( max( 0.0, $poolRemaining ), $currency ), $currency )
        ) );
    }

    private function minimumStripeTransferAmount( string $accountId, int $orderId ) : int {
        $key = $orderId . '|' . $accountId;
        if ( array_key_exists( $key, $this->activeVendorFeeRuntimeMinimums ) ) {
            return $this->activeVendorFeeRuntimeMinimums[$key];
        }
        if ( !function_exists( 'apply_filters' ) ) {
            return 1;
        }
        return max( 1, (int) apply_filters(
            'spp_minimum_transfer_amount',
            1,
            $accountId,
            $orderId
        ) );
    }

    /** Freeze one raw order-currency floor during the complete fee-plan preflight. */
    private function captureVendorFeeRuntimeMinimumAmount( string $accountId, int $orderId ) : int {
        $key = $orderId . '|' . $accountId;
        if ( array_key_exists( $key, $this->activeVendorFeeRuntimeMinimums ) ) {
            return $this->activeVendorFeeRuntimeMinimums[$key];
        }
        $minimum = ( function_exists( 'apply_filters' ) ? max( 1, (int) apply_filters(
            'spp_minimum_transfer_amount',
            1,
            $accountId,
            $orderId
        ) ) : 1 );
        $this->activeVendorFeeRuntimeMinimums[$key] = $minimum;
        return $minimum;
    }

    /**
     * M5 (T-RETRY): sum every Stripe transfer already created against this charge
     * (source_transaction == $chargeId), returning
     * `[ 'total' => <minor units>, 'byDest' => [ destination => <minor units> ],
     *    'byDestAmounts' => [ destination => [ amount => count ] ] ]`,
     * or NULL when Stripe could not be reached.
     *
     * This is the AUTHORITATIVE already-transferred total that seeds the retry ceiling.
     * The transfer log is deliberately NOT used here: it can under-count (order 991473
     * carries six real Stripe transfers behind a single log row), and seeding a ceiling
     * from an under-count grants phantom headroom that re-authorises a double-pay. A
     * NULL return therefore makes the caller fail CLOSED (abort the retry) rather than
     * proceed on an unverified ceiling.
     *
     * Delegates to StripeService::sumTransfersForCharge(), which uses the SAME
     * per-instance StripeClient the engine's createTransfer()/retrieveCharge() calls
     * use — no static SDK call, no new client, honouring the SDK-collision guard (and
     * mockable, so the ceiling-seed path is exercised in the unit suite). Auto-pages.
     *
     * @return array{total:int,byDest:array<string,int>,byDestAmounts:array<string,array<int,int>>,sppOperations:array<int,array<string,mixed>>,legacySplitPayTransfers:array<int,array<string,mixed>>}|null
     */
    private function sumStripeTransfersForCharge( string $chargeId ) : ?array {
        if ( $chargeId === '' ) {
            return null;
        }
        $seed = $this->stripe->sumTransfersForCharge( $chargeId );
        $seed = $this->validateStripeTransferSeed( $seed );
        if ( $seed === null ) {
            self::log( sprintf( 'M5 retry-ceiling seed: could not completely identify Stripe transfers for charge %s.', $chargeId ) );
        }
        return $seed;
    }

    /**
     * Validate that the all-transfer ceiling multiset reconciles exactly and that
     * the separate strict Split Pay operation inventory is internally complete.
     *
     * @param mixed $seed Provider scan result.
     * @return array{total:int,byDest:array<string,int>,byDestAmounts:array<string,array<int,int>>,sppOperations:array<int,array<string,mixed>>,legacySplitPayTransfers:array<int,array<string,mixed>>}|null
     */
    private function validateStripeTransferSeed( $seed ) : ?array {
        if ( !is_array( $seed ) || !isset( $seed['total'], $seed['byDest'] ) || !is_numeric( $seed['total'] ) || (int) $seed['total'] < 0 || !is_array( $seed['byDest'] ) ) {
            return null;
        }
        $total = (int) $seed['total'];
        $reportedByDest = array();
        foreach ( $seed['byDest'] as $destination => $amount ) {
            $destination = trim( (string) $destination );
            if ( $destination === '' || !is_numeric( $amount ) || (int) $amount < 1 ) {
                return null;
            }
            $reportedByDest[$destination] = (int) $amount;
        }
        if ( !is_array( $seed['byDestAmounts'] ?? null ) || !is_array( $seed['sppOperations'] ?? null ) ) {
            return null;
        }
        $normalizedCounts = array();
        $computedByDest = array();
        $computedTotal = 0;
        foreach ( $seed['byDestAmounts'] as $destination => $amountCounts ) {
            $destination = trim( (string) $destination );
            if ( $destination === '' || !is_array( $amountCounts ) || $amountCounts === array() ) {
                return null;
            }
            foreach ( $amountCounts as $amount => $count ) {
                if ( !is_numeric( $amount ) || !is_numeric( $count ) || (int) $amount < 1 || (int) $count < 1 ) {
                    return null;
                }
                $amount = (int) $amount;
                $count = (int) $count;
                $normalizedCounts[$destination][$amount] = ($normalizedCounts[$destination][$amount] ?? 0) + $count;
                $computedByDest[$destination] = ($computedByDest[$destination] ?? 0) + $amount * $count;
                $computedTotal += $amount * $count;
            }
            ksort( $normalizedCounts[$destination], SORT_NUMERIC );
        }
        ksort( $normalizedCounts );
        ksort( $computedByDest );
        ksort( $reportedByDest );
        if ( $computedTotal !== $total || $computedByDest !== $reportedByDest ) {
            return null;
        }
        $normalizedOperations = array();
        $seenTransferIds = array();
        $seenOperationIds = array();
        $operationCounts = array();
        foreach ( array_values( $seed['sppOperations'] ) as $operation ) {
            $expectedKeys = array(
                'id',
                'destination',
                'amount',
                'currency',
                'integration',
                'order_id',
                'operation_id'
            );
            if ( !is_array( $operation ) || !self::moneyJournalHasExactKeys( $operation, $expectedKeys ) || !is_string( $operation['id'] ) || preg_match( '/^tr_[A-Za-z0-9]+$/D', $operation['id'] ) !== 1 || isset( $seenTransferIds[$operation['id']] ) || !is_string( $operation['destination'] ) || preg_match( '/^acct_[A-Za-z0-9]+$/D', $operation['destination'] ) !== 1 || !is_int( $operation['amount'] ) || $operation['amount'] < 1 || !is_string( $operation['currency'] ) || preg_match( '/^[a-z]{3}$/D', $operation['currency'] ) !== 1 || !is_string( $operation['integration'] ) || !in_array( $operation['integration'], array('woocommerce', 'fluentcart'), true ) || !is_int( $operation['order_id'] ) || $operation['order_id'] < 1 || !is_string( $operation['operation_id'] ) || $operation['integration'] === 'woocommerce' && preg_match( '/^spp_[a-f0-9]{48}$/D', $operation['operation_id'] ) !== 1 || $operation['integration'] === 'fluentcart' && $operation['operation_id'] !== '' ) {
                return null;
            }
            $operationIdentity = $operation['integration'] . '|' . $operation['order_id'] . '|' . (( $operation['operation_id'] !== '' ? $operation['operation_id'] : $operation['id'] ));
            if ( isset( $seenOperationIds[$operationIdentity] ) ) {
                return null;
            }
            $economicKey = $operation['destination'] . '|' . $operation['amount'];
            $operationCounts[$economicKey] = ($operationCounts[$economicKey] ?? 0) + 1;
            if ( $operationCounts[$economicKey] > ($normalizedCounts[$operation['destination']][$operation['amount']] ?? 0) ) {
                return null;
            }
            $seenTransferIds[$operation['id']] = true;
            $seenOperationIds[$operationIdentity] = true;
            $normalizedOperations[] = $operation;
        }
        usort( $normalizedOperations, static function ( array $a, array $b ) : int {
            return strcmp( $a['id'], $b['id'] );
        } );
        $legacyTransfers = $seed['legacySplitPayTransfers'] ?? array();
        if ( !is_array( $legacyTransfers ) ) {
            return null;
        }
        $normalizedLegacyTransfers = array();
        foreach ( array_values( $legacyTransfers ) as $legacyTransfer ) {
            $expectedKeys = array(
                'id',
                'destination',
                'amount',
                'currency'
            );
            if ( !is_array( $legacyTransfer ) || !self::moneyJournalHasExactKeys( $legacyTransfer, $expectedKeys ) || !is_string( $legacyTransfer['id'] ) || preg_match( '/^tr_[A-Za-z0-9]+$/D', $legacyTransfer['id'] ) !== 1 || isset( $seenTransferIds[$legacyTransfer['id']] ) || !is_string( $legacyTransfer['destination'] ) || preg_match( '/^acct_[A-Za-z0-9]+$/D', $legacyTransfer['destination'] ) !== 1 || !is_int( $legacyTransfer['amount'] ) || $legacyTransfer['amount'] < 1 || !is_string( $legacyTransfer['currency'] ) || preg_match( '/^[a-z]{3}$/D', $legacyTransfer['currency'] ) !== 1 ) {
                return null;
            }
            $economicKey = $legacyTransfer['destination'] . '|' . $legacyTransfer['amount'];
            $operationCounts[$economicKey] = ($operationCounts[$economicKey] ?? 0) + 1;
            if ( $operationCounts[$economicKey] > ($normalizedCounts[$legacyTransfer['destination']][$legacyTransfer['amount']] ?? 0) ) {
                return null;
            }
            $seenTransferIds[$legacyTransfer['id']] = true;
            $normalizedLegacyTransfers[] = $legacyTransfer;
        }
        usort( $normalizedLegacyTransfers, static function ( array $a, array $b ) : int {
            return strcmp( $a['id'], $b['id'] );
        } );
        $seed['total'] = $total;
        $seed['byDest'] = $reportedByDest;
        $seed['byDestAmounts'] = $normalizedCounts;
        $seed['sppOperations'] = $normalizedOperations;
        $seed['legacySplitPayTransfers'] = $normalizedLegacyTransfers;
        return $seed;
    }

    /**
     * Per destination, what Stripe shows sent from the charge in transfers that
     * nothing proves belong to a paid Split Pay leg (3.8.8).
     *
     * The validated seed already counts every transfer against the charge in
     * byDest, and separately lists the Split Pay-marked ones (sppOperations for
     * 3.8.4+, legacySplitPayTransfers for 3.8.0-3.8.3). 3.8.4+ operations carry
     * their full identity, so they are proven. A 3.8.0-3.8.3 transfer carries only
     * split_pay=1: it is proven only when the legacy import matched it to a local
     * row ($legacyProven). Otherwise (for example a 3.8.4+ retry already ran on
     * the order and the local log is gone, backlog item 12) it is left in, like a
     * transfer made before 3.8.0, by hand, or by another plugin.
     * validateStripeTransferSeed() guarantees the marked lists never exceed
     * byDest, so no result is negative.
     *
     * @param array{byDest:array<string,int>,sppOperations:array,legacySplitPayTransfers?:array} $seed
     * @param bool $legacyProven The legacy import matched every 3.8.0-3.8.3 transfer.
     * @return array<string,int> Only destinations with a positive unproven amount.
     */
    private static function unmarkedTransferredByDest( array $seed, bool $legacyProven = false ) : array {
        $unmarked = array();
        foreach ( (array) ($seed['byDest'] ?? array()) as $destination => $amount ) {
            $unmarked[(string) $destination] = (int) $amount;
        }
        $marked = (array) ($seed['sppOperations'] ?? array());
        if ( $legacyProven ) {
            $marked = array_merge( $marked, (array) ($seed['legacySplitPayTransfers'] ?? array()) );
        }
        foreach ( $marked as $transfer ) {
            $destination = (string) ($transfer['destination'] ?? '');
            if ( isset( $unmarked[$destination] ) ) {
                $unmarked[$destination] -= (int) ($transfer['amount'] ?? 0);
            }
        }
        return array_filter( $unmarked, static function ( int $amount ) : bool {
            return $amount > 0;
        } );
    }

    /** Strict provider success multiset for this exact order/integration only. */
    private static function retryOperationSuccessCounts(
        array $operations,
        string $integration,
        int $orderId,
        string $currency
    ) : array {
        $counts = array();
        foreach ( $operations as $operation ) {
            if ( (string) $operation['integration'] !== $integration || (int) $operation['order_id'] !== $orderId || (string) $operation['currency'] !== $currency ) {
                continue;
            }
            $destination = (string) $operation['destination'];
            $amount = (int) $operation['amount'];
            $counts[$destination][$amount] = ($counts[$destination][$amount] ?? 0) + 1;
        }
        ksort( $counts, SORT_STRING );
        foreach ( $counts as &$amountCounts ) {
            ksort( $amountCounts, SORT_NUMERIC );
        }
        unset($amountCounts);
        return $counts;
    }

    /**
     * Authenticate the stock 3.8.0-3.8.3 Woo success inventory exactly once.
     *
     * A historical provider row has `split_pay=1`, but no integration/order/
     * operation identity. It becomes success proof only when its immutable transfer
     * id, destination, net amount, and currency match one unique historical local
     * success row. Every classified legacy provider row and every local row must be
     * consumed one-to-one. Strongly identified unrelated same-charge transfers stay
     * outside this inventory and continue to consume only the charge ceiling.
     *
     * @param array<int,array<string,mixed>> $legacyTransfers
     * @param array<int,array<string,mixed>> $operations
     * @param array<int,array{transfer_id:string,destination:string,net:int,gross:int}> $localRows
     * @return array<string,array<int,int>>|null
     */
    private static function legacyWooRetrySuccessCounts(
        array $legacyTransfers,
        array $operations,
        array $localRows,
        int $orderId,
        string $currency
    ) : ?array {
        // An exact 3.8.4 Woo operation for this order is incompatible with truly
        // absent 3.8.4 manifest/journal state. Other fully identified operations may
        // legitimately share the same charge and remain ceiling-only here.
        foreach ( $operations as $operation ) {
            if ( (string) $operation['integration'] === 'woocommerce' && (int) $operation['order_id'] === $orderId ) {
                return null;
            }
        }
        $providerById = array();
        foreach ( $legacyTransfers as $transfer ) {
            $id = (string) $transfer['id'];
            if ( isset( $providerById[$id] ) || (string) $transfer['currency'] !== $currency ) {
                return null;
            }
            $providerById[$id] = $transfer;
        }
        $counts = array();
        $seenLocalIds = array();
        foreach ( $localRows as $local ) {
            $transferId = trim( (string) ($local['transfer_id'] ?? '') );
            $destination = (string) ($local['destination'] ?? '');
            $net = (int) ($local['net'] ?? 0);
            $gross = (int) ($local['gross'] ?? 0);
            if ( preg_match( '/^tr_[A-Za-z0-9]+$/D', $transferId ) !== 1 || isset( $seenLocalIds[$transferId] ) || !isset( $providerById[$transferId] ) || $destination === '' || $net < 1 || $gross < $net ) {
                return null;
            }
            $provider = $providerById[$transferId];
            if ( !hash_equals( (string) $provider['destination'], $destination ) || (int) $provider['amount'] !== $net ) {
                return null;
            }
            $seenLocalIds[$transferId] = true;
            $counts[$destination][$net] = ($counts[$destination][$net] ?? 0) + 1;
        }
        if ( count( $seenLocalIds ) !== count( $providerById ) ) {
            return null;
        }
        ksort( $counts, SORT_STRING );
        foreach ( $counts as &$amountCounts ) {
            ksort( $amountCounts, SORT_NUMERIC );
        }
        unset($amountCounts);
        return $counts;
    }

    /**
     * Merge authoritative provider successes with richer local rows without
     * counting one real transfer twice. Matching local NET rows consume one
     * provider occurrence and replace it with the reconstructed GROSS amount
     * (net + debt recovered), which is the amount the retry plan recalculates.
     * Unlogged provider transfers remain authoritative. A current-charge local row
     * with no matching provider occurrence is an inconsistent ledger and fails the
     * retry closed before any new provider write.
     *
     * @param array<string,array<int,int>> $providerCounts
     * @param array<int,array{transfer_id:string,destination:string,net:int,gross:int}> $localRows
     */
    private function seedRetrySuccessProof( array $providerCounts, array $localRows ) : bool {
        $merged = $providerCounts;
        $unclaimedProvider = $providerCounts;
        foreach ( $localRows as $local ) {
            $destination = (string) $local['destination'];
            $net = (int) $local['net'];
            $gross = (int) $local['gross'];
            if ( $destination === '' || $net < 1 || $gross < $net ) {
                return false;
            }
            if ( ($unclaimedProvider[$destination][$net] ?? 0) < 1 ) {
                return false;
            }
            --$unclaimedProvider[$destination][$net];
            --$merged[$destination][$net];
            if ( $merged[$destination][$net] < 1 ) {
                unset($merged[$destination][$net]);
            }
            $merged[$destination][$gross] = ($merged[$destination][$gross] ?? 0) + 1;
        }
        $this->succeededTransfers = array();
        $this->remainingPaidByDest = array();
        foreach ( $merged as $destination => $amountCounts ) {
            foreach ( $amountCounts as $amount => $count ) {
                if ( $count < 1 ) {
                    continue;
                }
                $key = $destination . '|' . (int) $amount;
                $this->succeededTransfers[$key] = ($this->succeededTransfers[$key] ?? 0) + (int) $count;
                $this->remainingPaidByDest[$destination] = ($this->remainingPaidByDest[$destination] ?? 0) + (int) $count;
            }
        }
        return true;
    }

    /**
     * Find a prior attempt of this exact leg that was fully satisfied by debt
     * withholding and therefore has no Stripe transfer/log row to seed retry dedup.
     *
     * Recovery operation ids are already bound to the raw leg idempotency key,
     * charge, and destination. Rebuilding earlier attempt keys lets a salt-bumped
     * retry consult the append-only debt audit without inventing a fake tr_ id.
     *
     * @return array<string,mixed>|null
     */
    private function priorFullyAppliedDebtRecovery(
        string $idempotencyKey,
        string $legId,
        string $sourceTransaction,
        string $destination,
        string $currency,
        int $orderId,
        int $grossAmount
    ) : ?array {
        if ( preg_match( '/^(.*)_a([1-9][0-9]*)$/D', $idempotencyKey, $match ) !== 1 ) {
            return null;
        }
        $currentAttempt = (int) $match[2];
        if ( $currentAttempt < 2 ) {
            return null;
        }
        // 3.8.4 journaled recoveries are authoritative. A full-debt leg has no
        // provider transfer or local transfer-log row, so a salt-bumped retry must
        // match the completed signed leg rather than rely on legacy ledger key math.
        if ( $this->activeIntegrationSource === 'woocommerce' && $this->activeOrderAdapter ) {
            $matches = array();
            foreach ( self::readMoneyOperationJournal( $this->activeOrderAdapter ) as $record ) {
                if ( (string) $record['kind'] === 'transfer' && (string) $record['leg_id'] === $legId && (int) $record['attempt'] < $currentAttempt && (string) $record['state'] === 'completed' && (string) $record['terminal_outcome'] === 'debt' && (string) $record['source_transaction'] === $sourceTransaction && (string) $record['destination'] === $destination && (string) $record['currency'] === strtolower( $currency ) && (int) $record['gross_amount'] === $grossAmount && (int) $record['recovered_amount'] === $grossAmount ) {
                    $matches[] = $record;
                }
            }
            if ( count( $matches ) > 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found conflicting completed debt recoveries for this transfer leg.');
            }
            if ( count( $matches ) === 1 ) {
                return array(
                    'account_id'          => $destination,
                    'stripe_mode'         => $this->stripeMode,
                    'currency'            => strtolower( $currency ),
                    'amount_minor'        => $grossAmount,
                    'related_order_id'    => $orderId,
                    'related_transfer_id' => '',
                );
            }
        }
        for ($attempt = $currentAttempt - 1; $attempt >= 1; --$attempt) {
            $priorKey = $match[1] . '_a' . $attempt;
            $eventKey = 'rcv_debt_' . hash( 'sha256', $priorKey . '|' . $sourceTransaction . '|' . $destination );
            $event = VendorDebtLedger::confirmedRecoveryEvent( $eventKey );
            if ( null === $event || (string) $event['related_transfer_id'] !== '' ) {
                continue;
            }
            if ( (string) $event['account_id'] !== $destination || (string) $event['stripe_mode'] !== $this->stripeMode || strtolower( (string) $event['currency'] ) !== strtolower( $currency ) || (int) $event['related_order_id'] !== $orderId ) {
                throw new DeferredMoneyOperationException('Split Pay found a prior debt-recovery proof that does not match this retry.');
            }
            return $event;
        }
        return null;
    }

    /**
     * Run a best-effort side effect after a transfer is known to have succeeded.
     *
     * Extension callbacks, metadata decoration, and cache repair must never rewrite
     * a completed provider mutation as a failed transfer. A caller seeing "failed"
     * can legitimately advance the attempt salt, so allowing one of these
     * nonessential steps to escape could pay the same destination twice.
     */
    private static function runPostTransferSideEffect( string $label, callable $callback ) : void {
        self::runBestEffortSideEffect( $label, $callback, 'the provider accepted the transfer; preserving the successful money outcome' );
    }

    /**
     * Run a nonessential side effect without allowing extension or adapter code to
     * replace the engine's already-determined money outcome.
     */
    private static function runBestEffortSideEffect( string $label, callable $callback, string $preservedOutcome ) : void {
        try {
            $callback();
        } catch ( \Throwable $error ) {
            try {
                self::log( sprintf(
                    'Nonessential side effect "%s" failed; %s. Error type: %s.',
                    $label,
                    $preservedOutcome,
                    get_class( $error )
                ) );
            } catch ( \Throwable $loggingError ) {
                // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                // Logging is itself best-effort and must not change the money outcome.
            }
        }
    }

    /** Read or create the normal, site-scoped key used for durable money proofs. */
    private static function durableMoneySigningKey() : string {
        if ( !function_exists( 'get_option' ) || !function_exists( 'add_option' ) ) {
            return '';
        }
        $missing = new \stdClass();
        $stored = get_option( self::MONEY_SIGNING_KEY_OPTION, $missing );
        if ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/D', $stored ) === 1 ) {
            return $stored;
        }
        // Never overwrite or silently rotate a malformed key: pending records may
        // still depend on it and an explicit failure is safer than losing proof.
        if ( $stored !== $missing ) {
            return '';
        }
        try {
            $candidate = bin2hex( random_bytes( 32 ) );
        } catch ( \Throwable $error ) {
            return '';
        }
        $added = add_option(
            self::MONEY_SIGNING_KEY_OPTION,
            $candidate,
            '',
            'no'
        );
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::MONEY_SIGNING_KEY_OPTION, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
        $readback = get_option( self::MONEY_SIGNING_KEY_OPTION, $missing );
        if ( !is_string( $readback ) || preg_match( '/^[a-f0-9]{64}$/D', $readback ) !== 1 ) {
            return '';
        }
        // A successful add must read back the exact bytes generated by this request.
        // When add_option() loses a race, accepting the valid winner is intentional.
        if ( $added && !hash_equals( $candidate, $readback ) ) {
            return '';
        }
        return $readback;
    }

    /** Read the durable money-proof key without ever creating or rotating it. */
    private static function existingDurableMoneySigningKey() : string {
        if ( !function_exists( 'get_option' ) ) {
            return '';
        }
        $missing = new \stdClass();
        $stored = get_option( self::MONEY_SIGNING_KEY_OPTION, $missing );
        return ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/D', $stored ) === 1 ? $stored : '' );
    }

    /** Return a canonical signature for one order-scoped money journal row. */
    private static function moneyJournalSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        ksort( $record, SORT_STRING );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $record ) : json_encode( $record ) );
        $key = self::durableMoneySigningKey();
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-money-operation-journal|' . $orderId . '|' . $encoded, $key );
    }

    /** Same-release compatibility proof used only for one-time migration. */
    private static function legacyMoneyJournalSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        ksort( $record, SORT_STRING );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $record ) : json_encode( $record ) );
        if ( !is_string( $encoded ) || $encoded === '' || !function_exists( 'wp_salt' ) ) {
            return '';
        }
        return hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) . '|spp-money-operation-journal|' . $orderId );
    }

    /** Return a canonical signature for one immutable Woo transfer-attempt plan. */
    private static function wooTransferManifestSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        $key = self::durableMoneySigningKey();
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-woo-transfer-manifest|' . $orderId . '|' . $encoded, $key );
    }

    /** Canonical immutable identity for one whole refund-level reversal plan. */
    private static function refundReversalManifestHash( array $record ) : string {
        unset($record['manifest_hash'], $record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            return '';
        }
        return hash( 'sha256', 'v1|spp-refund-reversal-manifest|' . $encoded );
    }

    /** Authenticated proof for one immutable whole-refund reversal plan. */
    private static function refundReversalManifestSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        $key = self::durableMoneySigningKey();
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-refund-reversal-manifest|' . $orderId . '|' . $encoded, $key );
    }

    /** Authenticated, immutable instruction that a refund/dispute must make no new reversal POSTs. */
    private static function refundReversalCancellationSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        $key = self::durableMoneySigningKey();
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-refund-reversal-cancellation|' . $orderId . '|' . $encoded, $key );
    }

    /** Fail closed unless one cancellation request has the exact durable schema. */
    private static function validatedRefundReversalCancellationRecord( $record, int $orderId, string $refundIdentityHash ) : array {
        $keys = array(
            'v',
            'created_at',
            'order_id',
            'integration',
            'refund_identity_hash',
            'reason',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || $record['v'] !== 1 || !is_int( $record['created_at'] ) || $record['created_at'] < 1 || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || !in_array( $record['integration'], array('woocommerce', 'fluentcart'), true ) || !is_string( $record['refund_identity_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['refund_identity_hash'] ) !== 1 || !hash_equals( $refundIdentityHash, $record['refund_identity_hash'] ) || !is_string( $record['reason'] ) || $record['reason'] !== 'provider_restored_funds' || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid durable refund-cancellation request.');
        }
        $expected = self::refundReversalCancellationSignature( $record, $orderId );
        if ( $expected === '' || !hash_equals( $expected, $record['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found a modified durable refund-cancellation request.');
        }
        return $record;
    }

    /** Freshly read and authenticate every order-scoped refund cancellation. */
    private static function readRefundReversalCancellationMap( OrderAdapterInterface $orderAdapter ) : array {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( self::REFUND_REVERSAL_CANCELLATION_META ) : $orderAdapter->getOrderMeta( self::REFUND_REVERSAL_CANCELLATION_META ) );
        if ( $raw === '' || $raw === null || $raw === array() ) {
            return array();
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode its durable refund-cancellation requests.');
            }
            $raw = $decoded;
        }
        if ( !is_array( $raw ) || count( $raw ) > 100 ) {
            throw new DeferredMoneyOperationException('Split Pay could not safely read its durable refund-cancellation requests.');
        }
        $orderId = $orderAdapter->getOrderId();
        $requests = array();
        foreach ( $raw as $identity => $record ) {
            if ( !is_string( $identity ) || preg_match( '/^[a-f0-9]{64}$/D', $identity ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid refund-cancellation identity.');
            }
            $requests[$identity] = self::validatedRefundReversalCancellationRecord( $record, $orderId, $identity );
        }
        ksort( $requests, SORT_STRING );
        return $requests;
    }

    /** Save and freshly prove one immutable cancellation before any stop marker may be written. */
    private static function persistRefundReversalCancellation( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $orderId = $orderAdapter->getOrderId();
        $identity = (string) ($record['refund_identity_hash'] ?? '');
        self::preflightDurableMapBound(
            $orderAdapter,
            self::REFUND_REVERSAL_CANCELLATION_META,
            $identity,
            100,
            'Split Pay reached its safe durable refund-cancellation limit.'
        );
        $map = self::readRefundReversalCancellationMap( $orderAdapter );
        if ( isset( $map[$identity] ) ) {
            return $map[$identity];
        }
        $record['signature'] = self::refundReversalCancellationSignature( $record, $orderId );
        $record = self::validatedRefundReversalCancellationRecord( $record, $orderId, $identity );
        $map[$identity] = $record;
        ksort( $map, SORT_STRING );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $map ) ) : json_encode( self::canonicalMoneyRequestValue( $map ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode its durable refund-cancellation request.');
        }
        try {
            $orderAdapter->setOrderMeta( self::REFUND_REVERSAL_CANCELLATION_META, $encoded );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not save its durable refund-cancellation request.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
        }
        $fresh = self::readRefundReversalCancellationMap( $orderAdapter );
        if ( !isset( $fresh[$identity] ) || !hash_equals( $record['signature'], (string) $fresh[$identity]['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify its durable refund-cancellation request.');
        }
        return $fresh[$identity];
    }

    /** Validate one signed whole-refund plan including every canonical log row. */
    private static function validatedRefundReversalManifestRecord( $record, int $orderId, string $refundIdentityHash ) : array {
        $keys = array(
            'v',
            'created_at',
            'order_id',
            'integration',
            'refund_identity_hash',
            'refund_id',
            'refund_total_minor',
            'order_total_minor',
            'order_currency',
            'settlement_currency',
            'stripe_mode',
            'line_map_hash',
            'batch_no_op_reason',
            'rows',
            'manifest_hash',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || 1 !== $record['v'] || !is_int( $record['created_at'] ) || $record['created_at'] < 1 || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || !in_array( $record['integration'], array('woocommerce', 'fluentcart'), true ) || !is_string( $record['refund_identity_hash'] ) || !hash_equals( $refundIdentityHash, $record['refund_identity_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['refund_identity_hash'] ) !== 1 || !is_int( $record['refund_id'] ) || $record['refund_id'] < 0 || !is_int( $record['refund_total_minor'] ) || $record['refund_total_minor'] < 1 || !is_int( $record['order_total_minor'] ) || $record['order_total_minor'] < 1 || !is_string( $record['order_currency'] ) || preg_match( '/^[a-z]{3}$/D', $record['order_currency'] ) !== 1 || !is_string( $record['settlement_currency'] ) || preg_match( '/^[a-z]{3}$/D', $record['settlement_currency'] ) !== 1 || !is_string( $record['stripe_mode'] ) || !in_array( $record['stripe_mode'], array('test', 'live'), true ) || !is_string( $record['line_map_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['line_map_hash'] ) !== 1 || !is_string( $record['batch_no_op_reason'] ) || !is_array( $record['rows'] ) || count( $record['rows'] ) > 250 || !is_string( $record['manifest_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['manifest_hash'] ) !== 1 || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid immutable refund-reversal manifest.');
        }
        if ( empty( $record['rows'] ) ) {
            if ( $record['batch_no_op_reason'] !== 'no-transfer-logs' ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid empty refund-reversal manifest.');
            }
        } elseif ( $record['batch_no_op_reason'] !== '' ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid refund-reversal batch outcome.');
        }
        $rowKeys = array(
            'position',
            'log_id',
            'transfer_id',
            'source_charge',
            'destination',
            'logged_amount_minor',
            'recovered_amount_minor',
            'parent_amount_minor',
            'parent_reversed_before_minor',
            'transfer_type',
            'product_id',
            'ordered_product_id',
            'sequential_hash',
            'action',
            'calculated_amount',
            'amount',
            'amount_mode',
            'no_op_reason',
            'base_idempotency_key',
            'leg_id'
        );
        $seenLogs = array();
        $seenTransfers = array();
        $lastLog = 0;
        foreach ( $record['rows'] as $position => $row ) {
            if ( !is_array( $row ) || !self::moneyJournalHasExactKeys( $row, $rowKeys ) || !is_int( $row['position'] ) || $row['position'] !== $position || !is_int( $row['log_id'] ) || $row['log_id'] < 1 || $row['log_id'] <= $lastLog || isset( $seenLogs[$row['log_id']] ) || !is_string( $row['transfer_id'] ) || !self::isRealTransferId( $row['transfer_id'] ) || isset( $seenTransfers[$row['transfer_id']] ) || !is_string( $row['source_charge'] ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $row['source_charge'] ) !== 1 || !is_string( $row['destination'] ) || preg_match( '/^acct_[A-Za-z0-9]+$/D', $row['destination'] ) !== 1 || !is_int( $row['logged_amount_minor'] ) || $row['logged_amount_minor'] < 1 || !is_int( $row['recovered_amount_minor'] ) || $row['recovered_amount_minor'] < 0 || !is_int( $row['parent_amount_minor'] ) || $row['parent_amount_minor'] < 0 || !is_int( $row['parent_reversed_before_minor'] ) || $row['parent_reversed_before_minor'] < 0 || $row['parent_reversed_before_minor'] > $row['parent_amount_minor'] || !is_int( $row['transfer_type'] ) || !is_int( $row['product_id'] ) || $row['product_id'] < 0 || !is_int( $row['ordered_product_id'] ) || $row['ordered_product_id'] < 0 || !is_string( $row['sequential_hash'] ) || $row['sequential_hash'] !== '' && preg_match( '/^[a-f0-9]{64}$/D', $row['sequential_hash'] ) !== 1 || !is_string( $row['action'] ) || !in_array( $row['action'], array('reverse', 'noop'), true ) || !is_int( $row['calculated_amount'] ) || $row['calculated_amount'] < 0 || !is_int( $row['amount'] ) || $row['amount'] < 0 || !is_string( $row['amount_mode'] ) || !is_string( $row['no_op_reason'] ) || !is_string( $row['base_idempotency_key'] ) || trim( $row['base_idempotency_key'] ) === '' || !is_string( $row['leg_id'] ) || preg_match( '/^spp_revleg_[a-f0-9]{48}$/D', $row['leg_id'] ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid row in its immutable refund-reversal manifest.');
            }
            if ( $row['action'] === 'reverse' ) {
                if ( $row['amount'] < 1 || $row['calculated_amount'] < $row['amount'] || $row['amount_mode'] !== 'explicit' || $row['no_op_reason'] !== '' || $row['parent_amount_minor'] !== $row['logged_amount_minor'] || $row['parent_amount_minor'] - $row['parent_reversed_before_minor'] < $row['amount'] ) {
                    throw new DeferredMoneyOperationException('Split Pay found invalid reversal economics in its immutable refund manifest.');
                }
            } elseif ( $row['amount'] !== 0 || $row['amount_mode'] !== 'none' || $row['no_op_reason'] === '' ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid no-op row in its immutable refund manifest.');
            }
            $seenLogs[$row['log_id']] = true;
            $seenTransfers[$row['transfer_id']] = true;
            $lastLog = $row['log_id'];
        }
        $expectedHash = self::refundReversalManifestHash( $record );
        $expectedSignature = self::refundReversalManifestSignature( $record, $orderId );
        if ( $expectedHash === '' || !hash_equals( $expectedHash, $record['manifest_hash'] ) || $expectedSignature === '' || !hash_equals( $expectedSignature, $record['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found a modified immutable refund-reversal manifest.');
        }
        return $record;
    }

    /** Freshly read and authenticate every refund manifest stored on an order. */
    private static function readRefundReversalManifestMap( OrderAdapterInterface $orderAdapter ) : array {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( self::REFUND_REVERSAL_MANIFEST_META ) : $orderAdapter->getOrderMeta( self::REFUND_REVERSAL_MANIFEST_META ) );
        if ( $raw === '' || $raw === null || $raw === array() ) {
            return array();
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode its immutable refund-reversal manifests.');
            }
            $raw = $decoded;
        }
        if ( !is_array( $raw ) || count( $raw ) > 100 ) {
            throw new DeferredMoneyOperationException('Split Pay could not safely read its immutable refund-reversal manifests.');
        }
        $orderId = $orderAdapter->getOrderId();
        $manifests = array();
        foreach ( $raw as $identity => $record ) {
            if ( !is_string( $identity ) || preg_match( '/^[a-f0-9]{64}$/D', $identity ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid refund-reversal manifest identity.');
            }
            $manifests[$identity] = self::validatedRefundReversalManifestRecord( $record, $orderId, $identity );
        }
        ksort( $manifests, SORT_STRING );
        return $manifests;
    }

    /** Persist and read back one whole signed refund manifest before any POST. */
    private static function persistRefundReversalManifest( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $orderId = $orderAdapter->getOrderId();
        $identity = (string) ($record['refund_identity_hash'] ?? '');
        self::preflightDurableMapBound(
            $orderAdapter,
            self::REFUND_REVERSAL_MANIFEST_META,
            $identity,
            100,
            'Split Pay reached its safe immutable refund-manifest limit.'
        );
        $record['manifest_hash'] = self::refundReversalManifestHash( $record );
        $record['signature'] = self::refundReversalManifestSignature( $record, $orderId );
        $record = self::validatedRefundReversalManifestRecord( $record, $orderId, $identity );
        $map = self::readRefundReversalManifestMap( $orderAdapter );
        if ( isset( $map[$identity] ) ) {
            if ( !hash_equals( $map[$identity]['manifest_hash'], $record['manifest_hash'] ) ) {
                throw new DeferredMoneyOperationException('Split Pay refused changed refund membership or economics for an existing immutable manifest.');
            }
            return $map[$identity];
        }
        $map[$identity] = $record;
        ksort( $map, SORT_STRING );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $map ) ) : json_encode( self::canonicalMoneyRequestValue( $map ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode its immutable refund-reversal manifest.');
        }
        try {
            $orderAdapter->setOrderMeta( self::REFUND_REVERSAL_MANIFEST_META, $encoded );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not save its immutable refund-reversal manifest before provider work.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
        }
        $fresh = self::readRefundReversalManifestMap( $orderAdapter );
        if ( !isset( $fresh[$identity] ) || !hash_equals( $record['manifest_hash'], $fresh[$identity]['manifest_hash'] ) || !hash_equals( $record['signature'], $fresh[$identity]['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify its immutable refund-reversal manifest before provider work.');
        }
        return $fresh[$identity];
    }

    /** Same-release compatibility proof used only for one-time migration. */
    private static function legacyWooTransferManifestSignature( array $record, int $orderId ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        if ( !is_string( $encoded ) || $encoded === '' || !function_exists( 'wp_salt' ) ) {
            return '';
        }
        return hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) . '|spp-woo-transfer-manifest|' . $orderId );
    }

    /** Refuse a new over-limit map key before signing, migration, or any write. */
    private static function preflightDurableMapBound(
        OrderAdapterInterface $orderAdapter,
        string $metaKey,
        string $mapKey,
        int $limit,
        string $message
    ) : void {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( $metaKey ) : $orderAdapter->getOrderMeta( $metaKey ) );
        if ( is_string( $raw ) && $raw !== '' ) {
            $decoded = json_decode( $raw, true );
            if ( is_array( $decoded ) && json_last_error() === JSON_ERROR_NONE ) {
                $raw = $decoded;
            }
        }
        if ( is_array( $raw ) && count( $raw ) >= $limit && !array_key_exists( $mapKey, $raw ) ) {
            throw new DeferredMoneyOperationException($message);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private helper receives only fixed plain-text literals from its four internal callers.
        }
    }

    /** Fail closed unless one transfer-attempt manifest has the exact signed schema. */
    private static function validatedWooTransferManifestRecord(
        $record,
        int $orderId,
        string $mapKey,
        bool &$usedLegacySignature = false
    ) : array {
        $keys = array(
            'v',
            'created_at',
            'order_id',
            'integration',
            'attempt',
            'source_transaction',
            'manifest_hash',
            'legs',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || $record['v'] !== 1 || !is_int( $record['created_at'] ) || $record['created_at'] < 1 || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || $record['integration'] !== 'woocommerce' || !is_int( $record['attempt'] ) || $record['attempt'] < 1 || $mapKey !== 'a' . $record['attempt'] || !is_string( $record['source_transaction'] ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $record['source_transaction'] ) !== 1 || !is_string( $record['manifest_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['manifest_hash'] ) !== 1 || !is_array( $record['legs'] ) || empty( $record['legs'] ) || count( $record['legs'] ) > 250 || array_keys( $record['legs'] ) !== range( 0, count( $record['legs'] ) - 1 ) || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid durable transfer-attempt plan.');
        }
        $seenLegs = array();
        foreach ( $record['legs'] as $position => $leg ) {
            if ( !is_array( $leg ) || !self::moneyJournalHasExactKeys( $leg, array('position', 'leg_id', 'input_hash') ) || !is_int( $leg['position'] ) || $leg['position'] !== $position || !is_string( $leg['leg_id'] ) || preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $leg['leg_id'] ) !== 1 || isset( $seenLegs[$leg['leg_id']] ) || !is_string( $leg['input_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $leg['input_hash'] ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid durable transfer-attempt leg.');
            }
            $seenLegs[$leg['leg_id']] = true;
        }
        $manifestHash = hash( 'sha256', (string) json_encode( self::canonicalMoneyRequestValue( array(
            'source_transaction' => $record['source_transaction'],
            'legs'               => $record['legs'],
        ) ) ) );
        if ( !hash_equals( $manifestHash, $record['manifest_hash'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found a changed durable transfer-attempt plan.');
        }
        $signature = self::wooTransferManifestSignature( $record, $orderId );
        if ( $signature === '' || !hash_equals( $signature, $record['signature'] ) ) {
            $legacy = self::legacyWooTransferManifestSignature( $record, $orderId );
            if ( $legacy === '' || !hash_equals( $legacy, $record['signature'] ) ) {
                throw new DeferredMoneyOperationException('Split Pay found a modified durable transfer-attempt plan.');
            }
            $usedLegacySignature = true;
        }
        return $record;
    }

    /** Freshly read and authenticate every stored Woo transfer-attempt manifest. */
    private static function readWooTransferManifests( OrderAdapterInterface $orderAdapter ) : array {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( self::WOO_TRANSFER_MANIFEST_META ) : $orderAdapter->getOrderMeta( self::WOO_TRANSFER_MANIFEST_META ) );
        if ( $raw === '' || $raw === null || $raw === array() ) {
            return array();
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode its durable transfer-attempt plans.');
            }
            $raw = $decoded;
        }
        if ( !is_array( $raw ) || count( $raw ) > 50 ) {
            throw new DeferredMoneyOperationException('Split Pay could not safely read its durable transfer-attempt plans.');
        }
        $records = array();
        $legacySignatures = false;
        foreach ( $raw as $mapKey => $record ) {
            if ( !is_string( $mapKey ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid transfer-attempt plan identity.');
            }
            $usedLegacy = false;
            $validated = self::validatedWooTransferManifestRecord(
                $record,
                $orderAdapter->getOrderId(),
                $mapKey,
                $usedLegacy
            );
            $legacySignatures = $legacySignatures || $usedLegacy;
            $records[$validated['attempt']] = $validated;
        }
        ksort( $records, SORT_NUMERIC );
        if ( $legacySignatures ) {
            if ( self::$signatureMigrationActive ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable transfer-attempt signatures.');
            }
            $wire = array();
            $migratedRecords = array();
            foreach ( $records as $attempt => $stored ) {
                $stored['signature'] = self::wooTransferManifestSignature( $stored, $orderAdapter->getOrderId() );
                if ( $stored['signature'] === '' ) {
                    throw new DeferredMoneyOperationException('Split Pay could not migrate its durable transfer-attempt signatures.');
                }
                $wire['a' . $attempt] = $stored;
                $migratedRecords[$attempt] = $stored;
            }
            $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $wire ) ) : json_encode( self::canonicalMoneyRequestValue( $wire ) ) );
            if ( !is_string( $encoded ) || $encoded === '' ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable transfer-attempt signatures.');
            }
            self::$signatureMigrationActive = true;
            try {
                $orderAdapter->setOrderMeta( self::WOO_TRANSFER_MANIFEST_META, $encoded );
                $fresh = self::readWooTransferManifests( $orderAdapter );
            } catch ( \Throwable $error ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable transfer-attempt signatures.', 0, $error);
            } finally {
                self::$signatureMigrationActive = false;
            }
            if ( $fresh !== $migratedRecords ) {
                throw new DeferredMoneyOperationException('Split Pay could not verify its migrated transfer-attempt signatures.');
            }
            return $fresh;
        }
        return $records;
    }

    /** Persist one manifest and prove its exact durable readback. */
    private static function persistWooTransferManifestRecord( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $orderId = $orderAdapter->getOrderId();
        $mapKey = 'a' . (int) ($record['attempt'] ?? 0);
        self::preflightDurableMapBound(
            $orderAdapter,
            self::WOO_TRANSFER_MANIFEST_META,
            $mapKey,
            50,
            'Split Pay reached its safe durable transfer-attempt plan limit.'
        );
        $record['signature'] = self::wooTransferManifestSignature( $record, $orderId );
        $record = self::validatedWooTransferManifestRecord( $record, $orderId, $mapKey );
        $records = self::readWooTransferManifests( $orderAdapter );
        if ( !isset( $records[(int) $record['attempt']] ) && count( $records ) >= 50 ) {
            throw new DeferredMoneyOperationException('Split Pay reached its safe durable transfer-attempt plan limit.');
        }
        $records[(int) $record['attempt']] = $record;
        ksort( $records, SORT_NUMERIC );
        $wire = array();
        foreach ( $records as $attempt => $stored ) {
            $wire['a' . $attempt] = $stored;
        }
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $wire ) ) : json_encode( self::canonicalMoneyRequestValue( $wire ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode its durable transfer-attempt plan.');
        }
        try {
            $orderAdapter->setOrderMeta( self::WOO_TRANSFER_MANIFEST_META, $encoded );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not save its complete transfer plan before provider work.', 0, $error);
        }
        $fresh = self::readWooTransferManifests( $orderAdapter );
        if ( !isset( $fresh[$record['attempt']] ) || !hash_equals( $record['signature'], (string) $fresh[$record['attempt']]['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify its complete transfer plan before provider work.');
        }
        return $fresh[$record['attempt']];
    }

    /** Whether an order-meta read proves that no value has ever been stored. */
    private static function emptyOrderMetaValue( $value ) : bool {
        return $value === '' || $value === null || $value === array();
    }

    /** Read order meta from either a core adapter or a WooCommerce order object. */
    private static function vendorFeeOrderMeta( $order, string $key ) {
        if ( is_object( $order ) && method_exists( $order, 'getOrderMetaFresh' ) ) {
            return $order->getOrderMetaFresh( $key );
        }
        if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
            return $order->get_meta( $key, true );
        }
        throw new DeferredMoneyOperationException('Split Pay could not read order-scoped Stripe-fee ownership.');
    }

    /** Extract a positive order id from either supported order shape. */
    private static function vendorFeeOrderId( $order ) : int {
        if ( is_object( $order ) && method_exists( $order, 'getOrderId' ) ) {
            return (int) $order->getOrderId();
        }
        if ( is_object( $order ) && method_exists( $order, 'get_id' ) ) {
            return (int) $order->get_id();
        }
        return 0;
    }

    /**
     * Order-aware handoff contract for the temporary compatibility bridge.
     *
     * A nonempty owner always makes the bridge stand down, including malformed
     * state which core will quarantine. An absent owner preserves legacy behavior
     * unless the option is enabled, the order is provably post-cutover, and every
     * local freshness proof is readable and empty. Read uncertainty conservatively
     * stands the bridge down while the engine itself fails closed.
     *
     * @param mixed               $order  Core adapter or WooCommerce order.
     * @param TransferLogger|null $logger Injectable strict inventory for tests.
     */
    public static function coreOwnsVendorFeeAllocationForOrder( $order, ?TransferLogger $logger = null ) : bool {
        $orderId = self::vendorFeeOrderId( $order );
        if ( $orderId < 1 ) {
            return false;
        }
        try {
            if ( !method_exists( $order, 'getOrderMetaFresh' ) && is_object( $order ) && method_exists( $order, 'read_meta_data' ) ) {
                $order->read_meta_data( true );
            }
            $ownerRaw = self::vendorFeeOrderMeta( $order, self::VENDOR_FEE_ALLOCATION_OWNER_META );
            if ( !self::emptyOrderMetaValue( $ownerRaw ) ) {
                return true;
            }
            $claimContext = VendorFeeAllocation::claimContextForOrder( $order );
            if ( ($claimContext['blocked'] ?? false) === true ) {
                return true;
            }
            if ( $claimContext['claim'] !== true ) {
                return false;
            }
            foreach ( array(
                self::VENDOR_FEE_ALLOCATION_META,
                self::WOO_TRANSFER_MANIFEST_META,
                self::MONEY_OPERATION_JOURNAL_META,
                '_spp_idem_attempt'
            ) as $stateKey ) {
                if ( !self::emptyOrderMetaValue( self::vendorFeeOrderMeta( $order, $stateKey ) ) ) {
                    return false;
                }
            }
            $strictLogger = $logger ?? new TransferLogger();
            $history = $strictLogger->getTransfersByOrderIdStrict( $orderId, 'woocommerce' );
            return empty( $history );
        } catch ( \Throwable $error ) {
            return true;
        }
    }

    /** Authenticated proof that core owns one order/charge fee-allocation decision. */
    private static function vendorFeeAllocationOwnerSignature( array $record, int $orderId, bool $allowKeyCreation ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        $key = ( $allowKeyCreation ? self::durableMoneySigningKey() : self::existingDurableMoneySigningKey() );
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-vendor-fee-allocation-owner-v1|' . $orderId . '|' . $encoded, $key );
    }

    /** Validate owner state read-only; this path must never create a signing key. */
    private static function validatedVendorFeeAllocationOwner( $record, int $orderId ) : array {
        $keys = array(
            'v',
            'created_at',
            'order_id',
            'integration',
            'source_transaction',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || $record['v'] !== 1 || !is_int( $record['created_at'] ) || $record['created_at'] < 1 || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || $record['integration'] !== 'woocommerce' || !is_string( $record['source_transaction'] ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $record['source_transaction'] ) !== 1 || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found invalid order-scoped Stripe-fee ownership.');
        }
        $signature = self::vendorFeeAllocationOwnerSignature( $record, $orderId, false );
        if ( $signature === '' || !hash_equals( $signature, $record['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found modified order-scoped Stripe-fee ownership.');
        }
        return $record;
    }

    /** Read and validate a nonempty owner record without creating a signing key. */
    private static function readVendorFeeAllocationOwner( OrderAdapterInterface $orderAdapter ) : ?array {
        $raw = self::vendorFeeOrderMeta( $orderAdapter, self::VENDOR_FEE_ALLOCATION_OWNER_META );
        if ( self::emptyOrderMetaValue( $raw ) ) {
            return null;
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode order-scoped Stripe-fee ownership.');
            }
            $raw = $decoded;
        }
        return self::validatedVendorFeeAllocationOwner( $raw, $orderAdapter->getOrderId() );
    }

    /** Claim ownership durably before any fee snapshot, manifest, or provider write. */
    private static function persistVendorFeeAllocationOwner( OrderAdapterInterface $orderAdapter, string $chargeId ) : array {
        $record = array(
            'v'                  => 1,
            'created_at'         => time(),
            'order_id'           => $orderAdapter->getOrderId(),
            'integration'        => 'woocommerce',
            'source_transaction' => $chargeId,
            'signature'          => '',
        );
        $record['signature'] = self::vendorFeeAllocationOwnerSignature( $record, $orderAdapter->getOrderId(), true );
        if ( $record['signature'] === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not sign order-scoped Stripe-fee ownership.');
        }
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode order-scoped Stripe-fee ownership.');
        }
        $orderAdapter->setOrderMeta( self::VENDOR_FEE_ALLOCATION_OWNER_META, $encoded );
        $fresh = self::readVendorFeeAllocationOwner( $orderAdapter );
        if ( $fresh === null || !hash_equals( $record['signature'], (string) $fresh['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify order-scoped Stripe-fee ownership.');
        }
        return $fresh;
    }

    /** Authenticated proof for one immutable order-level Stripe-fee allocation. */
    private static function vendorFeeAllocationSignature( array $record, int $orderId, bool $allowKeyCreation = false ) : string {
        unset($record['signature']);
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        $key = ( $allowKeyCreation ? self::durableMoneySigningKey() : self::existingDurableMoneySigningKey() );
        if ( !is_string( $encoded ) || $encoded === '' || $key === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', self::MONEY_SIGNING_KEY_VERSION . '|spp-vendor-fee-allocation-v1|' . $orderId . '|' . $encoded, $key );
    }

    /** Exact manifest identity shared by the normal manifest and fee snapshot. */
    private static function wooManifestHashForEntries( string $sourceTransaction, array $legs ) : string {
        if ( preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $sourceTransaction ) !== 1 || empty( $legs ) || count( $legs ) > 250 ) {
            throw new DeferredMoneyOperationException('Split Pay could not bind the Stripe fee to the complete transfer plan.');
        }
        $normalized = array();
        $seen = array();
        foreach ( array_values( $legs ) as $position => $leg ) {
            if ( !is_array( $leg ) || !isset( $leg['leg_id'], $leg['input_hash'] ) || !is_string( $leg['leg_id'] ) || preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $leg['leg_id'] ) !== 1 || isset( $seen[$leg['leg_id']] ) || !is_string( $leg['input_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $leg['input_hash'] ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid transfer leg while binding its Stripe fee.');
            }
            $seen[$leg['leg_id']] = true;
            $normalized[] = array(
                'position'   => $position,
                'leg_id'     => $leg['leg_id'],
                'input_hash' => $leg['input_hash'],
            );
        }
        return hash( 'sha256', (string) json_encode( self::canonicalMoneyRequestValue( array(
            'source_transaction' => $sourceTransaction,
            'legs'               => $normalized,
        ) ) ) );
    }

    /** Fail closed unless one fee snapshot is complete, conserved, and authentic. */
    private static function validatedVendorFeeAllocationSnapshot( $record, int $orderId ) : array {
        $keys = array(
            'v',
            'created_at',
            'order_id',
            'integration',
            'source_transaction',
            'balance_transaction_id',
            'currency',
            'balance_amount_minor',
            'balance_fee_minor',
            'balance_net_minor',
            'balance_created',
            'manifest_hash',
            'legs',
            'signature'
        );
        if ( !is_array( $record ) || !self::moneyJournalHasExactKeys( $record, $keys ) || !is_int( $record['v'] ) || $record['v'] !== 1 || !is_int( $record['created_at'] ) || $record['created_at'] < 1 || !is_int( $record['order_id'] ) || $record['order_id'] !== $orderId || !is_string( $record['integration'] ) || $record['integration'] !== 'woocommerce' || !is_string( $record['source_transaction'] ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $record['source_transaction'] ) !== 1 || !is_string( $record['balance_transaction_id'] ) || preg_match( '/^txn_[A-Za-z0-9]+$/D', $record['balance_transaction_id'] ) !== 1 || !is_string( $record['currency'] ) || preg_match( '/^[a-z]{3}$/D', $record['currency'] ) !== 1 || !is_int( $record['balance_amount_minor'] ) || $record['balance_amount_minor'] < 1 || !is_int( $record['balance_fee_minor'] ) || $record['balance_fee_minor'] < 0 || $record['balance_fee_minor'] > $record['balance_amount_minor'] || !is_int( $record['balance_net_minor'] ) || $record['balance_net_minor'] !== $record['balance_amount_minor'] - $record['balance_fee_minor'] || !is_int( $record['balance_created'] ) || $record['balance_created'] < 1 || !is_string( $record['manifest_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['manifest_hash'] ) !== 1 || !is_array( $record['legs'] ) || empty( $record['legs'] ) || count( $record['legs'] ) > 250 || array_keys( $record['legs'] ) !== range( 0, count( $record['legs'] ) - 1 ) || !is_string( $record['signature'] ) || preg_match( '/^[a-f0-9]{64}$/D', $record['signature'] ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid saved Stripe-fee allocation.');
        }
        $seenLegs = array();
        $seenPositions = array();
        $totalGross = 0;
        $totalFee = 0;
        $lastPosition = -1;
        foreach ( $record['legs'] as $leg ) {
            if ( !is_array( $leg ) || !self::moneyJournalHasExactKeys( $leg, array(
                'position',
                'leg_id',
                'destination',
                'gross_minor',
                'minimum_minor',
                'fee_minor',
                'net_minor'
            ) ) || !is_int( $leg['position'] ) || $leg['position'] < 0 || $leg['position'] <= $lastPosition || !is_string( $leg['leg_id'] ) || preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $leg['leg_id'] ) !== 1 || isset( $seenLegs[$leg['leg_id']] ) || isset( $seenPositions[$leg['position']] ) || !is_string( $leg['destination'] ) || preg_match( '/^acct_[A-Za-z0-9]+$/D', $leg['destination'] ) !== 1 || !is_int( $leg['gross_minor'] ) || $leg['gross_minor'] < 1 || !is_int( $leg['minimum_minor'] ) || $leg['minimum_minor'] < 1 || !is_int( $leg['fee_minor'] ) || $leg['fee_minor'] < 0 || !is_int( $leg['net_minor'] ) || $leg['net_minor'] < $leg['minimum_minor'] || $leg['net_minor'] !== $leg['gross_minor'] - $leg['fee_minor'] || $totalGross > PHP_INT_MAX - $leg['gross_minor'] || $totalFee > PHP_INT_MAX - $leg['fee_minor'] ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid saved Stripe-fee allocation leg.');
            }
            $seenLegs[$leg['leg_id']] = true;
            $seenPositions[$leg['position']] = true;
            $lastPosition = $leg['position'];
            $totalGross += $leg['gross_minor'];
            $totalFee += $leg['fee_minor'];
        }
        if ( $totalGross > $record['balance_amount_minor'] || $totalFee !== $record['balance_fee_minor'] ) {
            throw new DeferredMoneyOperationException('Split Pay found a non-conserving saved Stripe-fee allocation.');
        }
        $signature = self::vendorFeeAllocationSignature( $record, $orderId );
        if ( $signature === '' || !hash_equals( $signature, $record['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay found a modified saved Stripe-fee allocation.');
        }
        return $record;
    }

    /** Freshly read and authenticate the order's immutable Stripe-fee allocation. */
    private static function readVendorFeeAllocationSnapshot( OrderAdapterInterface $orderAdapter ) : ?array {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( self::VENDOR_FEE_ALLOCATION_META ) : $orderAdapter->getOrderMeta( self::VENDOR_FEE_ALLOCATION_META ) );
        if ( self::emptyOrderMetaValue( $raw ) ) {
            return null;
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode its saved Stripe-fee allocation.');
            }
            $raw = $decoded;
        }
        return self::validatedVendorFeeAllocationSnapshot( $raw, $orderAdapter->getOrderId() );
    }

    /** Persist the fee snapshot before any transfer manifest or provider mutation. */
    private static function persistVendorFeeAllocationSnapshot( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $record['signature'] = self::vendorFeeAllocationSignature( $record, $orderAdapter->getOrderId(), true );
        $record = self::validatedVendorFeeAllocationSnapshot( $record, $orderAdapter->getOrderId() );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $record ) ) : json_encode( self::canonicalMoneyRequestValue( $record ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode its Stripe-fee allocation.');
        }
        try {
            $orderAdapter->setOrderMeta( self::VENDOR_FEE_ALLOCATION_META, $encoded );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not save its Stripe-fee allocation.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
        }
        $fresh = self::readVendorFeeAllocationSnapshot( $orderAdapter );
        if ( $fresh === null || !hash_equals( $record['signature'], (string) $fresh['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify its saved Stripe-fee allocation.');
        }
        return $fresh;
    }

    /**
     * Build the exact minimum-aware fee legs before ownership is persisted.
     *
     * @return array{legs:array<int,array<string,int|string>>,total_gross:int}
     */
    private function prepareVendorFeeAllocationLegPlan( OrderAdapterInterface $orderAdapter, array $manifestEntries ) : array {
        $this->activeVendorFeeRuntimeMinimums = array();
        $legs = array();
        $totalGross = 0;
        foreach ( array_values( $manifestEntries ) as $entry ) {
            $active = (int) ($entry['_vendor_fee_active'] ?? 0) === 1;
            $gross = $entry['_vendor_fee_gross_minor'] ?? 0;
            $runtimeGross = $entry['_vendor_fee_runtime_gross_minor'] ?? 0;
            $destination = $entry['_vendor_fee_destination'] ?? '';
            if ( !$active || !is_int( $gross ) || $gross < 1 || !is_int( $runtimeGross ) || $runtimeGross < 1 || !is_string( $destination ) || trim( $destination ) === '' ) {
                continue;
            }
            $runtimeMinimum = $this->captureVendorFeeRuntimeMinimumAmount( trim( $destination ), $orderAdapter->getOrderId() );
            // The normal transfer passes apply the floor to the order-currency gross
            // before executeTransfer(). Exclude the same below-floor legs here so none
            // of the charge fee is assigned to a transfer that will never be attempted.
            if ( $runtimeGross < $runtimeMinimum ) {
                continue;
            }
            $minimum = max( 1, $this->amountInSettlementCurrency( $runtimeMinimum, strtolower( trim( (string) $orderAdapter->getCurrency() ) ) ) );
            if ( $totalGross > PHP_INT_MAX - $gross ) {
                throw new DeferredMoneyOperationException('Split Pay found a transfer plan too large to allocate safely.');
            }
            $totalGross += $gross;
            $legs[] = array(
                'position'      => (int) $entry['position'],
                'leg_id'        => (string) $entry['leg_id'],
                'destination'   => trim( $destination ),
                'gross_minor'   => $gross,
                'minimum_minor' => $minimum,
            );
        }
        return array(
            'legs'        => $legs,
            'total_gross' => $totalGross,
        );
    }

    /**
     * Create or verify the exact immutable fee plan before any transfer POST.
     *
     * @param array<string,int|string>|null $evidence
     * @param array<string,mixed>|null      $existing
     * @param array{legs:array<int,array<string,int|string>>,total_gross:int}|null $preparedPlan
     * @return array<string,mixed>|null
     */
    private function prepareVendorFeeAllocationSnapshot(
        OrderAdapterInterface $orderAdapter,
        string $chargeId,
        array $manifestEntries,
        ?array $evidence,
        ?array $existing,
        bool $mayCreate,
        ?array $preparedPlan = null
    ) : ?array {
        if ( $evidence === null ) {
            throw new DeferredMoneyOperationException('Split Pay could not prove the charge\'s exact Stripe fee.');
        }
        $manifestHash = self::wooManifestHashForEntries( $chargeId, $manifestEntries );
        $preparedPlan = $preparedPlan ?? $this->prepareVendorFeeAllocationLegPlan( $orderAdapter, $manifestEntries );
        $legs = $preparedPlan['legs'];
        $totalGross = $preparedPlan['total_gross'];
        if ( empty( $legs ) ) {
            if ( $existing !== null ) {
                throw new DeferredMoneyOperationException('Split Pay could not match the saved Stripe-fee allocation to the current transfer plan.');
            }
            return null;
        }
        if ( $totalGross > (int) $evidence['amount_minor'] ) {
            throw new DeferredMoneyOperationException('Split Pay refused a transfer plan larger than the charge balance transaction.');
        }
        $allocations = VendorFeeAllocation::allocate( (int) $evidence['fee_minor'], $legs );
        if ( $existing !== null ) {
            $evidenceMatches = (string) $existing['source_transaction'] === $chargeId && (string) $existing['balance_transaction_id'] === (string) $evidence['balance_transaction_id'] && (string) $existing['currency'] === (string) $evidence['currency'] && (int) $existing['balance_amount_minor'] === (int) $evidence['amount_minor'] && (int) $existing['balance_fee_minor'] === (int) $evidence['fee_minor'] && (int) $existing['balance_net_minor'] === (int) $evidence['net_minor'] && (int) $existing['balance_created'] === (int) $evidence['created'] && (string) $existing['manifest_hash'] === $manifestHash && self::canonicalMoneyRequestValue( $existing['legs'] ) === self::canonicalMoneyRequestValue( $allocations );
            if ( !$evidenceMatches ) {
                throw new DeferredMoneyOperationException('Split Pay refused changed charge evidence or transfer economics for a saved Stripe-fee allocation.');
            }
            return $existing;
        }
        if ( !$mayCreate ) {
            return null;
        }
        $record = array(
            'v'                      => 1,
            'created_at'             => time(),
            'order_id'               => $orderAdapter->getOrderId(),
            'integration'            => 'woocommerce',
            'source_transaction'     => $chargeId,
            'balance_transaction_id' => (string) $evidence['balance_transaction_id'],
            'currency'               => (string) $evidence['currency'],
            'balance_amount_minor'   => (int) $evidence['amount_minor'],
            'balance_fee_minor'      => (int) $evidence['fee_minor'],
            'balance_net_minor'      => (int) $evidence['net_minor'],
            'balance_created'        => (int) $evidence['created'],
            'manifest_hash'          => $manifestHash,
            'legs'                   => $allocations,
            'signature'              => '',
        );
        return self::persistVendorFeeAllocationSnapshot( $orderAdapter, $record );
    }

    /** Build the request-local immutable lookup used at the provider boundary. */
    private function indexActiveVendorFeeAllocation() : void {
        $this->activeVendorFeeAllocationLegs = array();
        if ( $this->activeVendorFeeAllocation === null ) {
            return;
        }
        foreach ( $this->activeVendorFeeAllocation['legs'] as $leg ) {
            $this->activeVendorFeeAllocationLegs[(string) $leg['leg_id']] = $leg;
        }
    }

    /** Immutable leg identity derived only from its structural origin in the order plan. */
    private static function wooStructuralLegId( int $orderId, string $structuralKey ) : string {
        $structuralKey = trim( $structuralKey );
        if ( $orderId < 1 || $structuralKey === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not identify one structural transfer leg.');
        }
        return 'spp_leg_' . substr( hash( 'sha256', 'woocommerce|' . $orderId . '|' . $structuralKey ), 0, 48 );
    }

    /** Hash one leg's non-customer plan inputs without storing destination/economics. */
    private static function wooTransferManifestInputHash( array $input ) : string {
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $input ) ) : json_encode( self::canonicalMoneyRequestValue( $input ) ) );
        if ( !is_string( $encoded ) || $encoded === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not bind one transfer leg to its complete plan.');
        }
        return hash( 'sha256', $encoded );
    }

    /** Build one exact manifest entry from a structural key and its plan inputs. */
    private static function wooTransferManifestEntry(
        int $orderId,
        int $position,
        string $structuralKey,
        array $input,
        ?int $runtimeGrossMinor = null
    ) : array {
        $entry = array(
            'position'   => $position,
            'leg_id'     => self::wooStructuralLegId( $orderId, $structuralKey ),
            'input_hash' => self::wooTransferManifestInputHash( $input ),
        );
        // Request-local only: prepareWooTransferAttemptManifest() deliberately
        // normalizes these away before persistence. The signed fee snapshot stores
        // the exact economic values only when the merchant opted in.
        $entry['_vendor_fee_active'] = ( (int) ($input['active'] ?? 0) === 1 ? 1 : 0 );
        $entry['_vendor_fee_gross_minor'] = ( is_int( $input['provider_amount'] ?? null ) ? $input['provider_amount'] : 0 );
        // Runtime applies spp_minimum_transfer_amount before settlement-currency
        // conversion. Keep that original minor-unit amount request-local so the fee
        // planner excludes exactly the legs the existing runtime would skip, without
        // changing the persisted manifest input hash for default-off installations.
        $entry['_vendor_fee_runtime_gross_minor'] = ( is_int( $runtimeGrossMinor ) ? $runtimeGrossMinor : $entry['_vendor_fee_gross_minor'] );
        $entry['_vendor_fee_destination'] = ( is_string( $input['resolved_destination'] ?? null ) ? trim( $input['resolved_destination'] ) : '' );
        $entry['_vendor_fee_scope_kind'] = ( is_string( $input['kind'] ?? null ) ? (string) $input['kind'] : '' );
        $entry['_vendor_fee_scope_type'] = ( is_string( $input['type'] ?? null ) ? (string) $input['type'] : '' );
        $entry['_vendor_fee_scope_entered_value'] = ( is_string( $input['entered_value'] ?? null ) ? (string) $input['entered_value'] : '' );
        $entry['_vendor_fee_scope_product_id'] = 0;
        $entry['_vendor_fee_scope_ordered_product_id'] = 0;
        return $entry;
    }

    /**
     * Whether this exact reserved Woo retry may import its missing pre-3.8.4 plan.
     *
     * Absence is proved from fresh raw meta as well as authenticated decoded maps:
     * an encoded empty map, malformed value, or any existing record is not legacy
     * absence and can never be overwritten by this compatibility path.
     */
    private function legacyWooTransferStateIsTrulyAbsent( OrderAdapterInterface $orderAdapter, int $attempt ) : bool {
        if ( $this->activeIntegrationSource !== 'woocommerce' || $attempt < 2 || !method_exists( $orderAdapter, 'getOrderMetaFresh' ) || !method_exists( $orderAdapter, 'getOrderMetaValuesFresh' ) ) {
            return false;
        }
        $attemptValues = $orderAdapter->getOrderMetaValuesFresh( '_spp_idem_attempt' );
        $manifestValues = $orderAdapter->getOrderMetaValuesFresh( self::WOO_TRANSFER_MANIFEST_META );
        $journalValues = $orderAdapter->getOrderMetaValuesFresh( self::MONEY_OPERATION_JOURNAL_META );
        if ( !is_array( $attemptValues ) || count( $attemptValues ) !== 1 || !is_array( $manifestValues ) || !is_array( $journalValues ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify unique legacy retry state.');
        }
        $storedAttempt = $orderAdapter->getOrderMetaFresh( '_spp_idem_attempt' );
        if ( !is_string( $storedAttempt ) && !is_int( $storedAttempt ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify the reserved legacy retry generation.');
        }
        $storedAttempt = trim( (string) $storedAttempt );
        if ( preg_match( '/^[1-9][0-9]*$/D', $storedAttempt ) !== 1 || (int) $storedAttempt !== $attempt ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify the reserved legacy retry generation.');
        }
        $manifestRaw = $orderAdapter->getOrderMetaFresh( self::WOO_TRANSFER_MANIFEST_META );
        $journalRaw = $orderAdapter->getOrderMetaFresh( self::MONEY_OPERATION_JOURNAL_META );
        $manifests = self::readWooTransferManifests( $orderAdapter );
        $journal = self::readMoneyOperationJournal( $orderAdapter );
        if ( !empty( $manifestValues ) || !empty( $journalValues ) || !empty( $manifests ) || !empty( $journal ) ) {
            return false;
        }
        return self::emptyOrderMetaValue( $manifestRaw ) && self::emptyOrderMetaValue( $journalRaw );
    }

    /** Require retry reconciliation before the authenticated legacy import is used. */
    private function mayImportLegacyWooTransferManifest( OrderAdapterInterface $orderAdapter, int $attempt ) : bool {
        return $this->isRetryBatch && $this->legacyWooTransferStateIsTrulyAbsent( $orderAdapter, $attempt );
    }

    /**
     * Freeze the complete structural plan before the first transfer POST.
     *
     * Across attempts, membership and order never change automatically. A leg whose
     * prior provider/debt outcome completed must also retain its exact input hash;
     * only a definitively-failed or never-started leg may change economics/recipient.
     * A legacy baseline first imported after a1 has no per-leg a1 journal, so its
     * complete hash remains immutable on every later generation.
     */
    private function prepareWooTransferAttemptManifest(
        OrderAdapterInterface $orderAdapter,
        int $attempt,
        string $sourceTransaction,
        array $legs,
        bool $allowLegacyBaselineImport = false
    ) : array {
        if ( $attempt < 1 || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', $sourceTransaction ) !== 1 || empty( $legs ) || count( $legs ) > 250 ) {
            throw new DeferredMoneyOperationException('Split Pay could not preserve the complete transfer plan.');
        }
        $normalized = array();
        $seen = array();
        foreach ( array_values( $legs ) as $position => $leg ) {
            if ( !is_array( $leg ) || !isset( $leg['leg_id'], $leg['input_hash'] ) || !is_string( $leg['leg_id'] ) || preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $leg['leg_id'] ) !== 1 || isset( $seen[$leg['leg_id']] ) || !is_string( $leg['input_hash'] ) || preg_match( '/^[a-f0-9]{64}$/D', $leg['input_hash'] ) !== 1 ) {
                throw new DeferredMoneyOperationException('Split Pay found duplicate or invalid structural transfer legs.');
            }
            $seen[$leg['leg_id']] = true;
            $normalized[] = array(
                'position'   => $position,
                'leg_id'     => $leg['leg_id'],
                'input_hash' => $leg['input_hash'],
            );
        }
        $manifestHash = hash( 'sha256', (string) json_encode( self::canonicalMoneyRequestValue( array(
            'source_transaction' => $sourceTransaction,
            'legs'               => $normalized,
        ) ) ) );
        $records = self::readWooTransferManifests( $orderAdapter );
        if ( isset( $records[$attempt] ) ) {
            $existing = $records[$attempt];
            if ( !hash_equals( $sourceTransaction, (string) $existing['source_transaction'] ) || !hash_equals( $manifestHash, (string) $existing['manifest_hash'] ) ) {
                throw new DeferredMoneyOperationException('Split Pay refused a changed transfer plan for the current provider generation.');
            }
            $record = $existing;
        } else {
            if ( !empty( $records ) ) {
                $maxAttempt = (int) max( array_keys( $records ) );
                if ( $attempt !== $maxAttempt + 1 ) {
                    throw new DeferredMoneyOperationException('Split Pay found an unexpected transfer-plan generation.');
                }
                $baselineAttempt = (int) min( array_keys( $records ) );
                $baseline = $records[$baselineAttempt];
                if ( !hash_equals( $sourceTransaction, (string) $baseline['source_transaction'] ) ) {
                    throw new DeferredMoneyOperationException('Split Pay refused to move this order\'s transfer plan to a different source charge.');
                }
                if ( $baselineAttempt > 1 && !hash_equals( (string) $baseline['manifest_hash'], $manifestHash ) ) {
                    throw new DeferredMoneyOperationException('Split Pay refused to change the imported legacy retry plan.');
                }
                $baselineIds = array_map( static function ( array $leg ) : string {
                    return (string) $leg['leg_id'];
                }, $baseline['legs'] );
                $currentIds = array_map( static function ( array $leg ) : string {
                    return (string) $leg['leg_id'];
                }, $normalized );
                if ( $baselineIds !== $currentIds ) {
                    throw new DeferredMoneyOperationException('Split Pay refused added, removed, or reordered transfer legs after the first durable plan.');
                }
                $journal = self::readMoneyOperationJournal( $orderAdapter );
                $completedByLeg = array();
                foreach ( $journal as $journalRecord ) {
                    if ( (string) $journalRecord['kind'] !== 'transfer' || (int) $journalRecord['attempt'] >= $attempt ) {
                        continue;
                    }
                    $legId = (string) $journalRecord['leg_id'];
                    $priorState = (string) $journalRecord['state'];
                    if ( in_array( $priorState, array(
                        'intent',
                        'prepared',
                        'debt_reserved',
                        'provider_succeeded'
                    ), true ) ) {
                        throw new DeferredMoneyOperationException('Split Pay must finish the pending transfer generation before starting another.');
                    }
                    if ( $priorState === 'completed' && (!isset( $completedByLeg[$legId] ) || (int) $completedByLeg[$legId]['attempt'] < (int) $journalRecord['attempt']) ) {
                        $completedByLeg[$legId] = $journalRecord;
                    }
                }
                foreach ( $normalized as $leg ) {
                    $legId = (string) $leg['leg_id'];
                    if ( !isset( $completedByLeg[$legId] ) ) {
                        continue;
                    }
                    $prior = $completedByLeg[$legId];
                    $priorAttempt = (int) $prior['attempt'];
                    if ( !isset( $records[$priorAttempt]['legs'] ) ) {
                        throw new DeferredMoneyOperationException('Split Pay could not verify the frozen inputs for a completed transfer leg.');
                    }
                    $priorHash = '';
                    foreach ( $records[$priorAttempt]['legs'] as $priorLeg ) {
                        if ( hash_equals( $legId, (string) $priorLeg['leg_id'] ) ) {
                            $priorHash = (string) $priorLeg['input_hash'];
                            break;
                        }
                    }
                    if ( $priorHash === '' || !hash_equals( $priorHash, (string) $leg['input_hash'] ) ) {
                        throw new DeferredMoneyOperationException('Split Pay refused changed recipient or economics for a completed transfer leg.');
                    }
                }
            } elseif ( $attempt !== 1 ) {
                if ( !$allowLegacyBaselineImport || !$this->mayImportLegacyWooTransferManifest( $orderAdapter, $attempt ) ) {
                    throw new DeferredMoneyOperationException('Split Pay could not begin this transfer plan at a later generation.');
                }
            }
            $record = array(
                'v'                  => 1,
                'created_at'         => time(),
                'order_id'           => $orderAdapter->getOrderId(),
                'integration'        => 'woocommerce',
                'attempt'            => $attempt,
                'source_transaction' => $sourceTransaction,
                'manifest_hash'      => $manifestHash,
                'legs'               => $normalized,
                'signature'          => '',
            );
            $record = self::persistWooTransferManifestRecord( $orderAdapter, $record );
        }
        $this->activeWooTransferManifestLegs = array();
        foreach ( $record['legs'] as $leg ) {
            $this->activeWooTransferManifestLegs[(string) $leg['leg_id']] = $leg;
        }
        $this->activeWooTransferManifestAttempt = $attempt;
        return $record;
    }

    private static function wooGlobalStructuralKey( string $channel, array $row, int $position ) : string {
        $rowId = trim( (string) ($row['bsd_connected_id'] ?? '') );
        return 'global-' . $channel . '|' . (( $rowId !== '' ? 'row:' . $rowId : 'legacy-slot:' . $position ));
    }

    private static function wooProductRecipientSlot( array $row, array &$slots ) : int {
        $orderItemId = (int) ($row['order_item_id'] ?? 0);
        $itemKey = ( $orderItemId > 0 ? 'order-item:' . $orderItemId : 'legacy-item:' . (int) ($row['ordered_product_id'] ?? 0) . ':' . (int) ($row['product_id'] ?? 0) );
        $slot = (int) ($slots[$itemKey] ?? 0);
        $slots[$itemKey] = $slot + 1;
        return $slot;
    }

    private static function wooProductStructuralKey( string $channel, array $row, int $recipientSlot ) : string {
        $orderItemId = (int) ($row['order_item_id'] ?? 0);
        $itemKey = ( $orderItemId > 0 ? 'order-item:' . $orderItemId : 'legacy-item:' . (int) ($row['ordered_product_id'] ?? 0) . ':' . (int) ($row['product_id'] ?? 0) );
        return 'product-' . $channel . '|' . $itemKey . '|recipient-slot:' . $recipientSlot;
    }

    private static function wooProductExtraStructuralKey( array $row ) : string {
        return 'product-extra' . '|order-item:' . (int) ($row['order_item_id'] ?? 0) . '|group:' . (int) ($row['group_id'] ?? 0) . '|field-slot:' . (int) ($row['field_slot'] ?? 0);
    }

    /**
     * Build the complete ordered structural set before any Woo transfer POST.
     * Only hashes are persisted; raw account ids and plan economics remain in their
     * existing settings/order records.
     */
    private function buildWooTransferManifestEntries(
        int $orderId,
        string $currency,
        array $plan,
        array $globalSubtotalAccounts,
        array $globalShippingAccounts,
        array $productExtraTransfers,
        string $transferTaxes,
        string $taxType,
        string $globalTransferTaxes
    ) : array {
        $entries = array();
        $position = 0;
        $settlement = array(
            'currency'            => $currency,
            'settlement_currency' => $this->settlementCurrency,
            'settlement_ratio'    => sprintf( '%.17g', $this->settlementRatio ),
        );
        $globalSubtotalOriginal = (float) ($plan['total_global_transfer_amount'] ?? 0);
        $globalSubtotalRemaining = $globalSubtotalOriginal;
        $globalSubtotalTax = (float) ($plan['global_tax_total'] ?? 0);
        $globalSubtotalSequential = false;
        foreach ( $globalSubtotalAccounts as $candidate ) {
            if ( is_array( $candidate ) && array_key_exists( '_spp_seq_gross_minor', $candidate ) && array_key_exists( '_spp_seq_skip_reason', $candidate ) ) {
                $globalSubtotalSequential = true;
                break;
            }
        }
        $strictManifestEconomics = $globalSubtotalSequential || $this->vendorFeeEvidenceRequired;
        $globalSubtotalScale = ( $globalSubtotalSequential ? 1.0 : self::computePercentageScalingFactorWithValidation(
            $globalSubtotalAccounts,
            'bsd_spscwt_type',
            'bsd_spscwt_percentage_amount',
            $strictManifestEconomics
        ) );
        $globalSubtotalTotal = ( $globalSubtotalSequential ? 0.0 : $this->precomputeGlobalTotal( $globalSubtotalAccounts, $globalSubtotalOriginal, $strictManifestEconomics ) );
        $globalSubtotalWinners = $this->selectGlobalWinners( $globalSubtotalAccounts, $this->stripeMode, $globalSubtotalSequential );
        foreach ( array_values( $globalSubtotalAccounts ) as $rowPosition => $row ) {
            if ( !is_array( $row ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not normalize a global transfer-plan row.');
            }
            $storedId = (string) ($row['bsd_connected_account_id'] ?? '');
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $destination = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
            $type = (string) ($row['bsd_spscwt_type'] ?? 'percentage');
            $value = (float) ($row['bsd_spscwt_percentage_amount'] ?? 0);
            $typeAllowed = !$strictManifestEconomics || in_array( $type, array('percentage', 'amount'), true );
            $normalizedPercentage = ( $strictManifestEconomics && $type === 'percentage' ? CurrencyHelper::normalizePercentage( $row['bsd_spscwt_percentage_amount'] ?? null ) : null );
            $active = ( $globalSubtotalSequential ? (string) ($row['_spp_seq_skip_reason'] ?? '') === '' && $typeAllowed : $globalSubtotalRemaining > 0 && $typeAllowed );
            if ( !$globalSubtotalSequential && $strictManifestEconomics && $type === 'percentage' ) {
                if ( $normalizedPercentage === null ) {
                    $active = false;
                } else {
                    $value = $normalizedPercentage;
                }
            }
            $principal = 0.0;
            $tax = 0.0;
            $grossMinor = 0;
            $principalMinor = 0;
            $taxMinor = 0;
            $rowId = (string) ($row['bsd_connected_id'] ?? '');
            if ( $active && $rowId !== '' && $destination !== '' && empty( $globalSubtotalWinners[$rowId] ) ) {
                $active = false;
            }
            if ( $active && $globalSubtotalSequential ) {
                $principalMinor = (int) ($row['_spp_seq_principal_minor'] ?? 0);
                $taxMinor = (int) ($row['_spp_seq_tax_minor'] ?? 0);
                $grossMinor = (int) ($row['_spp_seq_gross_minor'] ?? 0);
                $principal = CurrencyHelper::fromStripeAmount( $principalMinor, $currency );
                $tax = CurrencyHelper::fromStripeAmount( $taxMinor, $currency );
            } elseif ( $active && $type === 'percentage' ) {
                $factor = $value / 100 * $globalSubtotalScale;
                $principal = self::computeGlobalPercentageShareWithValidation(
                    $globalSubtotalOriginal,
                    $value,
                    $globalSubtotalScale,
                    $strictManifestEconomics
                );
                $tax = $this->computeGlobalTax(
                    $transferTaxes,
                    $taxType,
                    $globalSubtotalTax,
                    $factor,
                    $principal,
                    $globalSubtotalTotal,
                    count( $globalSubtotalAccounts )
                );
            } elseif ( $active ) {
                $principal = $value;
                if ( $principal > $globalSubtotalRemaining ) {
                    $active = false;
                } else {
                    $tax = $this->computeGlobalTaxFixed(
                        $transferTaxes,
                        $taxType,
                        $globalSubtotalTax,
                        $principal,
                        $globalSubtotalOriginal,
                        $globalSubtotalTotal,
                        count( $globalSubtotalAccounts )
                    );
                }
            }
            if ( $active && $principal > 0 && !$globalSubtotalSequential ) {
                $grossMinor = $this->toStripeTransferAmount(
                    $principal,
                    $tax,
                    $globalTransferTaxes,
                    $currency
                );
            }
            if ( $active && ($principal <= 0 || $grossMinor < 1) ) {
                $active = false;
            }
            if ( $active && !$globalSubtotalSequential ) {
                $globalSubtotalRemaining -= $principal;
            }
            $enteredManifestValue = ( $globalSubtotalSequential ? $row['_spp_seq_entered_value'] ?? null : sprintf( '%.17g', $value ) );
            $manifestInput = array_merge( $settlement, array(
                'kind'                 => 'global-subtotal',
                'active'               => ( $active ? 1 : 0 ),
                'type'                 => $type,
                'entered_value'        => $enteredManifestValue,
                'principal'            => sprintf( '%.17g', $principal ),
                'tax'                  => sprintf( '%.17g', $tax ),
                'provider_amount'      => ( $active ? $this->amountInSettlementCurrency( $grossMinor, $currency ) : 0 ),
                'resolved_destination' => $destination,
            ) );
            if ( $globalSubtotalSequential ) {
                $manifestInput['sequential'] = 1;
                $manifestInput['sequential_skip'] = (string) ($row['_spp_seq_skip_reason'] ?? '');
                $manifestInput['principal_minor'] = $principalMinor;
                $manifestInput['tax_minor'] = $taxMinor;
                $manifestInput['gross_minor'] = $grossMinor;
            }
            $entries[] = self::wooTransferManifestEntry(
                $orderId,
                $position++,
                self::wooGlobalStructuralKey( 'subtotal', $row, $rowPosition ),
                $manifestInput,
                ( $active ? $grossMinor : 0 )
            );
        }
        $productSubtotalSlots = array();
        foreach ( array_values( (array) ($plan['product_transfers'] ?? array()) ) as $row ) {
            if ( !is_array( $row ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not normalize a product transfer-plan row.');
            }
            $storedId = (string) ($row['connected_acc_id'] ?? '');
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $recipientSlot = self::wooProductRecipientSlot( $row, $productSubtotalSlots );
            $grossMinor = $this->toStripeTransferAmount(
                (float) ($row['transfer_amount'] ?? 0),
                (float) ($row['account_wise_tax'] ?? 0),
                $transferTaxes,
                $currency
            );
            $entry = self::wooTransferManifestEntry(
                $orderId,
                $position++,
                self::wooProductStructuralKey( 'subtotal', $row, $recipientSlot ),
                array_merge( $settlement, array(
                    'kind'                 => 'product-subtotal',
                    'active'               => ( (float) ($row['transfer_amount'] ?? 0) > 0 && $grossMinor > 0 ? 1 : 0 ),
                    'type'                 => (string) ($row['transfer_type'] ?? ''),
                    'entered_value'        => sprintf( '%.17g', (float) ($row['transfer_percentage_or_amount'] ?? 0) ),
                    'provider_amount'      => $this->amountInSettlementCurrency( $grossMinor, $currency ),
                    'resolved_destination' => ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' ),
                ) ),
                $grossMinor
            );
            $entry['_vendor_fee_scope_product_id'] = (int) ($row['product_id'] ?? 0);
            $entry['_vendor_fee_scope_ordered_product_id'] = (int) ($row['ordered_product_id'] ?? 0);
            $entries[] = $entry;
        }
        $globalShippingOriginal = (float) ($plan['global_shipping_amount'] ?? 0);
        $globalShippingRemaining = $globalShippingOriginal;
        $globalShippingTax = $this->sumShippingTax( (array) ($plan['all_taxes_array'] ?? array()) );
        $globalShippingScale = self::computePercentageScalingFactorWithValidation(
            $globalShippingAccounts,
            'bsd_global_shipping_type',
            'bsd_global_shipping_percentage_amount',
            $strictManifestEconomics
        );
        $globalShippingTotal = $this->precomputeGlobalShippingTotal( $globalShippingAccounts, $globalShippingOriginal, $strictManifestEconomics );
        $globalShippingWinners = $this->selectGlobalWinners( $globalShippingAccounts, $this->stripeMode );
        foreach ( array_values( $globalShippingAccounts ) as $rowPosition => $row ) {
            if ( !is_array( $row ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not normalize a global shipping-plan row.');
            }
            $storedId = (string) ($row['bsd_connected_account_id'] ?? '');
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $destination = ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' );
            $type = (string) ($row['bsd_global_shipping_type'] ?? '');
            $value = (float) ($row['bsd_global_shipping_percentage_amount'] ?? 0);
            $normalizedPercentage = ( $strictManifestEconomics && $type === 'percentage' ? CurrencyHelper::normalizePercentage( $row['bsd_global_shipping_percentage_amount'] ?? null ) : null );
            $active = $globalShippingRemaining > 0 && (( $strictManifestEconomics ? in_array( $type, array('percentage', 'amount'), true ) : !empty( $type ) )) && $value > 0;
            if ( $strictManifestEconomics && $type === 'percentage' ) {
                if ( $normalizedPercentage === null ) {
                    $active = false;
                } else {
                    $value = $normalizedPercentage;
                    $active = $globalShippingRemaining > 0 && $value > 0;
                }
            }
            $rowId = (string) ($row['bsd_connected_id'] ?? '');
            if ( $active && $rowId !== '' && $destination !== '' && empty( $globalShippingWinners[$rowId] ) ) {
                $active = false;
            }
            $shipping = 0.0;
            $tax = 0.0;
            if ( $active && $type === 'percentage' ) {
                $factor = $value / 100 * $globalShippingScale;
                $shipping = self::computeGlobalPercentageShareWithValidation(
                    $globalShippingOriginal,
                    $value,
                    $globalShippingScale,
                    $strictManifestEconomics
                );
                $tax = $this->computeShippingTax(
                    $transferTaxes,
                    $taxType,
                    $globalShippingTax,
                    $factor,
                    $shipping,
                    $globalShippingTotal,
                    count( $globalShippingAccounts )
                );
            } elseif ( $active ) {
                $shipping = $value;
                $tax = $this->computeShippingTaxFixed(
                    $transferTaxes,
                    $taxType,
                    $globalShippingTax,
                    $shipping,
                    $globalShippingTotal,
                    count( $globalShippingAccounts )
                );
            }
            if ( $active && ($shipping <= 0 || $shipping > $globalShippingRemaining) ) {
                $active = false;
            }
            $grossMinor = ( $active ? $this->toStripeTransferAmount(
                $shipping,
                $tax,
                $transferTaxes,
                $currency
            ) : 0 );
            if ( $active && $grossMinor < 1 ) {
                $active = false;
            }
            if ( $active ) {
                $globalShippingRemaining -= $shipping;
            }
            $entries[] = self::wooTransferManifestEntry(
                $orderId,
                $position++,
                self::wooGlobalStructuralKey( 'shipping', $row, $rowPosition ),
                array_merge( $settlement, array(
                    'kind'                 => 'global-shipping',
                    'active'               => ( $active ? 1 : 0 ),
                    'type'                 => $type,
                    'entered_value'        => sprintf( '%.17g', $value ),
                    'shipping'             => sprintf( '%.17g', $shipping ),
                    'tax'                  => sprintf( '%.17g', $tax ),
                    'provider_amount'      => ( $active ? $this->amountInSettlementCurrency( $grossMinor, $currency ) : 0 ),
                    'resolved_destination' => $destination,
                ) ),
                ( $active ? $grossMinor : 0 )
            );
        }
        $productShippingSlots = array();
        foreach ( array_values( (array) ($plan['product_shipping_transfers'] ?? array()) ) as $row ) {
            if ( !is_array( $row ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not normalize a product shipping-plan row.');
            }
            $storedId = (string) ($row['connected_acc_id'] ?? '');
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $recipientSlot = self::wooProductRecipientSlot( $row, $productShippingSlots );
            $grossMinor = CurrencyHelper::toStripeAmount( (float) ($row['transfer_amount'] ?? 0), $currency );
            $entries[] = self::wooTransferManifestEntry(
                $orderId,
                $position++,
                self::wooProductStructuralKey( 'shipping', $row, $recipientSlot ),
                array_merge( $settlement, array(
                    'kind'                 => 'product-shipping',
                    'active'               => ( (float) ($row['transfer_amount'] ?? 0) > 0 && $grossMinor > 0 ? 1 : 0 ),
                    'type'                 => (string) ($row['transfer_type'] ?? ''),
                    'entered_value'        => sprintf( '%.17g', (float) ($row['transfer_percentage_or_amount'] ?? 0) ),
                    'provider_amount'      => $this->amountInSettlementCurrency( $grossMinor, $currency ),
                    'resolved_destination' => ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' ),
                ) ),
                $grossMinor
            );
        }
        foreach ( array_values( $productExtraTransfers ) as $row ) {
            if ( !is_array( $row ) ) {
                throw new DeferredMoneyOperationException('Split Pay could not normalize a product-extra transfer-plan row.');
            }
            $storedId = (string) ($row['connected_acc_id'] ?? '');
            $resolved = $this->accounts->resolveAccountIdForVendor( $storedId, $this->stripeMode );
            $grossMinor = CurrencyHelper::toStripeAmount( (float) ($row['price'] ?? 0), $currency );
            $entries[] = self::wooTransferManifestEntry(
                $orderId,
                $position++,
                self::wooProductExtraStructuralKey( $row ),
                array_merge( $settlement, array(
                    'kind'                 => 'product-extra',
                    'active'               => ( $storedId !== '' && (float) ($row['price'] ?? 0) > 0 && $grossMinor > 0 ? 1 : 0 ),
                    'provider_amount'      => $this->amountInSettlementCurrency( $grossMinor, $currency ),
                    'resolved_destination' => ( is_array( $resolved ) ? (string) ($resolved['id'] ?? '') : '' ),
                ) ),
                $grossMinor
            );
        }
        return $entries;
    }

    /** Stripe transfer ids always contain an opaque non-empty alphanumeric suffix. */
    private static function isRealTransferId( string $id ) : bool {
        return preg_match( '/^tr_[A-Za-z0-9]+$/D', $id ) === 1;
    }

    /** Stripe transfer-reversal ids always contain an opaque non-empty alphanumeric suffix. */
    private static function isRealTransferReversalId( string $id ) : bool {
        return preg_match( '/^trr_[A-Za-z0-9]+$/D', $id ) === 1;
    }

    /** Require the exact authenticated schema for a journal kind. */
    private static function moneyJournalHasExactKeys( array $record, array $expectedKeys ) : bool {
        $actualKeys = array_keys( $record );
        sort( $actualKeys, SORT_STRING );
        sort( $expectedKeys, SORT_STRING );
        return $actualKeys === $expectedKeys;
    }

    /** Fail closed unless one journal row is internally complete and authentic. */
    private static function validatedMoneyJournalRecord(
        $record,
        int $orderId,
        string $operationId,
        bool &$usedLegacySignature = false
    ) : array {
        if ( !is_array( $record ) ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
        }
        $kind = ( isset( $record['kind'] ) && is_string( $record['kind'] ) ? $record['kind'] : '' );
        $transferKeys = array(
            'v',
            'state',
            'created_at',
            'provider_id',
            'terminal_outcome',
            'ambiguity_cause',
            'before_hook_done',
            'after_hook_done',
            'success_hook_done',
            'log_done',
            'order_note_done',
            'kind',
            'order_id',
            'integration',
            'operation_id',
            'leg_id',
            'source_transaction',
            'destination',
            'currency',
            'gross_amount',
            'amount',
            'intent_hash',
            'idempotency_key',
            'request_hash',
            'attempt',
            'reservation_key',
            'recovered_amount',
            'signature'
        );
        $reversalKeys = array(
            'v',
            'state',
            'created_at',
            'provider_id',
            'terminal_outcome',
            'manual_review',
            'ambiguity_cause',
            'after_hook_done',
            'success_hook_done',
            'log_done',
            'order_note_done',
            'kind',
            'order_id',
            'integration',
            'operation_id',
            'leg_id',
            'source_transaction',
            'source_charge',
            'destination',
            'currency',
            'stripe_mode',
            'gross_amount',
            'amount',
            'amount_mode',
            'refund_identity_hash',
            'refund_id',
            'manifest_hash',
            'manifest_position',
            'parent_amount',
            'parent_reversed_before',
            'idempotency_key',
            'request_hash',
            'attempt',
            'debt_event_key',
            'reservation_key',
            'recovered_amount',
            'signature'
        );
        $expectedKeys = ( $kind === 'transfer' ? $transferKeys : (( $kind === 'reversal' ? $reversalKeys : array() )) );
        if ( empty( $expectedKeys ) || !self::moneyJournalHasExactKeys( $record, $expectedKeys ) ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
        }
        $stringFields = array(
            'state',
            'provider_id',
            'terminal_outcome',
            'kind',
            'integration',
            'operation_id',
            'leg_id',
            'source_transaction',
            'destination',
            'currency',
            'idempotency_key',
            'request_hash',
            'reservation_key',
            'signature'
        );
        if ( $kind === 'transfer' ) {
            $stringFields[] = 'ambiguity_cause';
            $stringFields[] = 'intent_hash';
        } else {
            $stringFields[] = 'amount_mode';
            $stringFields[] = 'refund_identity_hash';
            $stringFields[] = 'ambiguity_cause';
            $stringFields[] = 'source_charge';
            $stringFields[] = 'stripe_mode';
            $stringFields[] = 'manifest_hash';
            $stringFields[] = 'debt_event_key';
        }
        foreach ( $stringFields as $field ) {
            if ( !is_string( $record[$field] ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
            }
        }
        $integerFields = array(
            'v',
            'created_at',
            'order_id',
            'gross_amount',
            'amount',
            'attempt',
            'recovered_amount'
        );
        $flagFields = array(
            'after_hook_done',
            'success_hook_done',
            'log_done',
            'order_note_done'
        );
        if ( $kind === 'transfer' ) {
            $flagFields[] = 'before_hook_done';
        } else {
            $flagFields[] = 'manual_review';
            $integerFields[] = 'refund_id';
            $integerFields[] = 'manifest_position';
            $integerFields[] = 'parent_amount';
            $integerFields[] = 'parent_reversed_before';
        }
        foreach ( $integerFields as $field ) {
            if ( !is_int( $record[$field] ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
            }
        }
        foreach ( $flagFields as $field ) {
            if ( !is_int( $record[$field] ) || !in_array( $record[$field], array(0, 1), true ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
            }
        }
        $signature = trim( $record['signature'] );
        $state = $record['state'];
        $providerId = trim( $record['provider_id'] );
        $grossAmount = $record['gross_amount'];
        $amount = $record['amount'];
        $recoveredAmount = $record['recovered_amount'];
        $reservationKey = trim( $record['reservation_key'] );
        $commonInvalid = $record['v'] !== (( $kind === 'reversal' ? 2 : 1 )) || $record['order_id'] !== $orderId || $record['operation_id'] !== $operationId || trim( $record['destination'] ) === '' || preg_match( '/^[a-z]{3}$/D', $record['currency'] ) !== 1 || trim( $record['idempotency_key'] ) === '' || $grossAmount < 1 || $amount < 0 || $recoveredAmount < 0 || $recoveredAmount > $grossAmount || $record['attempt'] < 1 || $record['created_at'] < 1 || $signature === '';
        $kindInvalid = true;
        if ( $kind === 'transfer' ) {
            $expectedReservation = 'rsv_debt_' . hash( 'sha256', $operationId );
            $reservationValid = $reservationKey === '' || hash_equals( $expectedReservation, $reservationKey );
            $requestHashValid = $record['request_hash'] === '' || preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1;
            $sideEffectsClear = $record['after_hook_done'] === 0 && $record['success_hook_done'] === 0 && $record['log_done'] === 0 && $record['order_note_done'] === 0;
            $stateValid = false;
            if ( $state === 'intent' ) {
                $stateValid = $providerId === '' && $record['terminal_outcome'] === '' && $record['ambiguity_cause'] === '' && $amount === $grossAmount && $recoveredAmount === 0 && $record['request_hash'] === '' && $record['before_hook_done'] === 0 && $sideEffectsClear;
            } elseif ( $state === 'prepared' ) {
                $stateValid = $providerId === '' && $record['terminal_outcome'] === '' && in_array( $record['ambiguity_cause'], array(
                    '',
                    'idempotency_in_use',
                    'idempotency_error',
                    'transport'
                ), true ) && $amount >= 1 && $recoveredAmount >= 0 && $recoveredAmount < $grossAmount && $amount === $grossAmount - $recoveredAmount && preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1 && $sideEffectsClear;
            } elseif ( $state === 'debt_reserved' ) {
                $stateValid = $providerId === '' && $record['terminal_outcome'] === '' && $record['ambiguity_cause'] === '' && $amount === 0 && $recoveredAmount === $grossAmount && $reservationKey !== '' && preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1 && $record['before_hook_done'] === 0 && $record['after_hook_done'] === 0 && $record['log_done'] === 0 && $record['order_note_done'] === 0;
            } elseif ( $state === 'provider_succeeded' ) {
                $stateValid = self::isRealTransferId( $providerId ) && $record['terminal_outcome'] === 'provider' && $record['ambiguity_cause'] === '' && $amount >= 1 && $recoveredAmount >= 0 && $amount === $grossAmount - $recoveredAmount && preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1;
            } elseif ( $state === 'completed' ) {
                $providerCompletion = self::isRealTransferId( $providerId ) && $record['terminal_outcome'] === 'provider' && $record['ambiguity_cause'] === '' && $amount >= 1 && $amount === $grossAmount - $recoveredAmount && $record['log_done'] === 1 && $record['order_note_done'] === 1;
                $debtCompletion = $providerId === '' && $record['terminal_outcome'] === 'debt' && $record['ambiguity_cause'] === '' && $amount === 0 && $recoveredAmount === $grossAmount && $reservationKey !== '' && $record['log_done'] === 1;
                $stateValid = ($providerCompletion || $debtCompletion) && preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1;
            } elseif ( $state === 'definitive_failed' ) {
                $outcomeMatchesRecovery = in_array( $record['terminal_outcome'], array('provider_rejected', 'no_transfer'), true ) && $recoveredAmount === 0 || $record['terminal_outcome'] === 'cancelled' && $recoveredAmount > 0 && $reservationKey !== '';
                $stateValid = $providerId === '' && in_array( $record['terminal_outcome'], array('provider_rejected', 'cancelled', 'no_transfer'), true ) && $outcomeMatchesRecovery && $record['ambiguity_cause'] === '' && $amount === $grossAmount - $recoveredAmount && preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) === 1 && $record['after_hook_done'] === 0 && $record['success_hook_done'] === 0 && $record['log_done'] === 0 && $record['order_note_done'] === 0;
            }
            $kindInvalid = $record['integration'] !== 'woocommerce' || preg_match( '/^spp_[a-f0-9]{48}$/D', $operationId ) !== 1 || preg_match( '/^spp_leg_[a-f0-9]{48}$/D', $record['leg_id'] ) !== 1 || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', trim( $record['source_transaction'] ) ) !== 1 || preg_match( '/^acct_[A-Za-z0-9]+$/D', trim( $record['destination'] ) ) !== 1 || preg_match( '/^[a-f0-9]{64}$/D', $record['intent_hash'] ) !== 1 || !$requestHashValid || !$reservationValid || $recoveredAmount > 0 && $reservationKey === '' || !$stateValid;
        } elseif ( $kind === 'reversal' ) {
            $integration = $record['integration'];
            $outcome = $record['terminal_outcome'];
            $initialStates = array(
                'prepared',
                'debt_pending',
                'debt_recorded',
                'definitive_failed',
                'manual_review'
            );
            $initialFlagsInvalid = in_array( $state, $initialStates, true ) && ($record['after_hook_done'] !== 0 || $record['success_hook_done'] !== 0 || $record['log_done'] !== 0 || $record['order_note_done'] !== 0);
            $stateValid = false;
            if ( $state === 'prepared' ) {
                $stateValid = $providerId === '' && $outcome === '' && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '';
            } elseif ( $state === 'provider_succeeded' ) {
                $stateValid = self::isRealTransferReversalId( $providerId ) && $outcome === 'provider' && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '';
            } elseif ( $state === 'debt_pending' ) {
                $stateValid = $providerId === '' && $outcome === '' && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '';
            } elseif ( $state === 'debt_recorded' ) {
                $stateValid = $providerId === '' && $outcome === 'debt' && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '';
            } elseif ( $state === 'completed' ) {
                $providerCompletion = $outcome === 'provider' && self::isRealTransferReversalId( $providerId );
                $debtCompletion = $outcome === 'debt' && $providerId === '';
                $stateValid = ($providerCompletion || $debtCompletion) && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '' && $record['log_done'] === 1;
            } elseif ( $state === 'definitive_failed' ) {
                $stateValid = $providerId === '' && in_array( $outcome, array('provider_rejected', 'no_reversal'), true ) && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '';
            } elseif ( $state === 'cancelled' ) {
                $stateValid = $providerId === '' && $outcome === 'cancelled' && $record['manual_review'] === 0 && $record['ambiguity_cause'] === '' && $record['after_hook_done'] === 0 && $record['success_hook_done'] === 0 && $record['log_done'] === 1;
            } elseif ( $state === 'manual_review' ) {
                $stateValid = $providerId === '' && $outcome === '' && $record['manual_review'] === 1 && in_array( $record['ambiguity_cause'], array(
                    'inventory_incomplete',
                    'multiple_matches',
                    'provider_mismatch',
                    'idempotency_error',
                    'parent_drift',
                    'legacy_marker_unproven'
                ), true );
            }
            $kindInvalid = !in_array( $integration, array('woocommerce', 'fluentcart'), true ) || preg_match( '/^spp_rev_[a-f0-9]{48}$/D', $operationId ) !== 1 || preg_match( '/^spp_revleg_[a-f0-9]{48}$/D', $record['leg_id'] ) !== 1 || !in_array( $state, array(
                'prepared',
                'provider_succeeded',
                'debt_pending',
                'debt_recorded',
                'completed',
                'definitive_failed',
                'cancelled',
                'manual_review'
            ), true ) || !self::isRealTransferId( trim( $record['source_transaction'] ) ) || preg_match( '/^(?:ch|py)_[A-Za-z0-9]+$/D', trim( $record['source_charge'] ) ) !== 1 || preg_match( '/^acct_[A-Za-z0-9]+$/D', trim( $record['destination'] ) ) !== 1 || $record['amount_mode'] !== 'explicit' || !in_array( $record['stripe_mode'], array('test', 'live'), true ) || preg_match( '/^[a-f0-9]{64}$/D', $record['refund_identity_hash'] ) !== 1 || $record['refund_id'] < 0 || preg_match( '/^[a-f0-9]{64}$/D', $record['manifest_hash'] ) !== 1 || $record['manifest_position'] < 0 || $record['parent_amount'] < 1 || $record['parent_reversed_before'] < 0 || $record['parent_reversed_before'] > $record['parent_amount'] || preg_match( '/^debt_rec_[A-Za-z0-9_:-]+$/D', $record['debt_event_key'] ) !== 1 || preg_match( '/^[a-f0-9]{64}$/D', $record['request_hash'] ) !== 1 || $grossAmount < 1 || $amount < 1 || $amount > $grossAmount || $amount > $record['parent_amount'] - $record['parent_reversed_before'] || $recoveredAmount !== 0 || $reservationKey !== '' || !$stateValid || $initialFlagsInvalid || in_array( $state, array('debt_pending', 'debt_recorded'), true ) && $providerId !== '';
        }
        if ( $commonInvalid || $kindInvalid ) {
            throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation record.');
        }
        $expected = self::moneyJournalSignature( $record, $orderId );
        if ( $expected === '' || !hash_equals( $expected, $signature ) ) {
            if ( $kind === 'reversal' ) {
                throw new DeferredMoneyOperationException('Split Pay found a modified durable provider-operation record.');
            }
            $legacy = self::legacyMoneyJournalSignature( $record, $orderId );
            if ( $legacy === '' || !hash_equals( $legacy, $signature ) ) {
                throw new DeferredMoneyOperationException('Split Pay found a modified durable provider-operation record.');
            }
            $usedLegacySignature = true;
        }
        return $record;
    }

    /** Freshly read and authenticate the complete journal map for one order. */
    private static function readMoneyOperationJournal( OrderAdapterInterface $orderAdapter ) : array {
        $raw = ( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( self::MONEY_OPERATION_JOURNAL_META ) : $orderAdapter->getOrderMeta( self::MONEY_OPERATION_JOURNAL_META ) );
        if ( $raw === '' || $raw === null || $raw === array() ) {
            return array();
        }
        if ( is_string( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( !is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
                throw new DeferredMoneyOperationException('Split Pay could not decode its durable provider-operation records.');
            }
            $raw = $decoded;
        }
        if ( !is_array( $raw ) || count( $raw ) > 250 ) {
            throw new DeferredMoneyOperationException('Split Pay could not safely read its durable provider-operation records.');
        }
        $orderId = $orderAdapter->getOrderId();
        $journal = array();
        $legAttempts = array();
        $idempotencyKeys = array();
        $providerIds = array();
        $legacySignatures = false;
        foreach ( $raw as $operationId => $record ) {
            if ( !is_string( $operationId ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an invalid durable provider-operation identity.');
            }
            $usedLegacy = false;
            $validated = self::validatedMoneyJournalRecord(
                $record,
                $orderId,
                $operationId,
                $usedLegacy
            );
            $legacySignatures = $legacySignatures || $usedLegacy;
            $legAttempt = (string) $validated['leg_id'] . '|' . (int) $validated['attempt'];
            $idempotencyKey = (string) $validated['idempotency_key'];
            $providerId = (string) $validated['provider_id'];
            if ( isset( $legAttempts[$legAttempt] ) || isset( $idempotencyKeys[$idempotencyKey] ) || $providerId !== '' && isset( $providerIds[$providerId] ) ) {
                throw new DeferredMoneyOperationException('Split Pay found duplicate identities in its durable provider-operation records.');
            }
            $legAttempts[$legAttempt] = true;
            $idempotencyKeys[$idempotencyKey] = true;
            if ( $providerId !== '' ) {
                $providerIds[$providerId] = true;
            }
            $journal[$operationId] = $validated;
        }
        if ( $legacySignatures ) {
            if ( self::$signatureMigrationActive ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable provider-operation signatures.');
            }
            ksort( $journal, SORT_STRING );
            foreach ( $journal as $operationId => $stored ) {
                $stored['signature'] = self::moneyJournalSignature( $stored, $orderId );
                if ( $stored['signature'] === '' ) {
                    throw new DeferredMoneyOperationException('Split Pay could not migrate its durable provider-operation signatures.');
                }
                $journal[$operationId] = $stored;
            }
            $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $journal ) ) : json_encode( self::canonicalMoneyRequestValue( $journal ) ) );
            if ( !is_string( $encoded ) || $encoded === '' ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable provider-operation signatures.');
            }
            self::$signatureMigrationActive = true;
            try {
                $orderAdapter->setOrderMeta( self::MONEY_OPERATION_JOURNAL_META, $encoded );
                $fresh = self::readMoneyOperationJournal( $orderAdapter );
            } catch ( \Throwable $error ) {
                throw new DeferredMoneyOperationException('Split Pay could not migrate its durable provider-operation signatures.', 0, $error);
            } finally {
                self::$signatureMigrationActive = false;
            }
            if ( $fresh !== $journal ) {
                throw new DeferredMoneyOperationException('Split Pay could not verify its migrated provider-operation signatures.');
            }
            return $fresh;
        }
        return $journal;
    }

    /** Persist one signed journal row and prove the exact write with a fresh read. */
    private static function persistMoneyJournalRecord( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $orderId = $orderAdapter->getOrderId();
        $operationId = (string) ($record['operation_id'] ?? '');
        self::preflightDurableMapBound(
            $orderAdapter,
            self::MONEY_OPERATION_JOURNAL_META,
            $operationId,
            250,
            'Split Pay reached its safe durable provider-operation record limit.'
        );
        $record['signature'] = self::moneyJournalSignature( $record, $orderId );
        if ( $record['signature'] === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not sign its durable provider-operation record.');
        }
        $record = self::validatedMoneyJournalRecord( $record, $orderId, $operationId );
        $journal = self::readMoneyOperationJournal( $orderAdapter );
        if ( !isset( $journal[$operationId] ) && count( $journal ) >= 250 ) {
            throw new DeferredMoneyOperationException('Split Pay reached its safe durable provider-operation record limit.');
        }
        $journal[$operationId] = $record;
        ksort( $journal, SORT_STRING );
        $encodedJournal = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( self::canonicalMoneyRequestValue( $journal ) ) : json_encode( self::canonicalMoneyRequestValue( $journal ) ) );
        if ( !is_string( $encodedJournal ) || $encodedJournal === '' ) {
            throw new DeferredMoneyOperationException('Split Pay could not encode its durable provider-operation records.');
        }
        try {
            $orderAdapter->setOrderMeta( self::MONEY_OPERATION_JOURNAL_META, $encodedJournal );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not save its durable provider-operation record before provider work.', 0, $error);
        }
        $fresh = self::readMoneyOperationJournal( $orderAdapter );
        if ( !isset( $fresh[$operationId] ) || !hash_equals( $record['signature'], (string) $fresh[$operationId]['signature'] ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not verify its durable provider-operation record before provider work.');
        }
        return $fresh[$operationId];
    }

    /** The deterministic provider-visible identity for one exact Woo transfer leg. */
    private static function wooTransferOperationId(
        string $legId,
        int $attempt,
        string $sourceTransaction,
        string $destination,
        string $currency,
        int $grossAmount,
        string $idempotencyKey
    ) : string {
        return 'spp_' . substr( hash( 'sha256', implode( '|', array(
            'woocommerce',
            $legId,
            (string) $attempt,
            $sourceTransaction,
            $destination,
            $currency,
            (string) $grossAmount,
            $idempotencyKey
        ) ) ), 0, 48 );
    }

    /** Derive a provider/economics-free structural key for legacy private callers. */
    private static function fallbackWooStructuralKey( string $baseIdempotencyKey ) : string {
        if ( preg_match( '/_(gp|ga|pp|gsp|gsa|psp|pe)_([0-9]+)_a[1-9][0-9]*$/D', $baseIdempotencyKey, $match ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not derive a structural transfer-leg identity.');
        }
        return 'legacy-' . $match[1] . '|slot:' . (int) $match[2];
    }

    /** Require this exact structural leg to belong to the signed active attempt. */
    private function requireWooTransferManifestLeg(
        OrderAdapterInterface $orderAdapter,
        int $attempt,
        string $sourceTransaction,
        string $structuralKey,
        string $destination,
        string $currency,
        int $grossAmount
    ) : string {
        $legId = self::wooStructuralLegId( $orderAdapter->getOrderId(), $structuralKey );
        if ( empty( $this->activeWooTransferManifestLegs ) || $this->activeWooTransferManifestAttempt !== $attempt ) {
            // executeTransfer() is private and production always pre-binds the complete
            // plan. This one-leg fallback keeps isolated integrations/tests safe too: it
            // still persists and verifies a manifest before their first provider POST.
            $entry = self::wooTransferManifestEntry(
                $orderAdapter->getOrderId(),
                0,
                $structuralKey,
                array(
                    'destination'  => $destination,
                    'currency'     => $currency,
                    'gross_amount' => $grossAmount,
                )
            );
            $this->prepareWooTransferAttemptManifest(
                $orderAdapter,
                $attempt,
                $sourceTransaction,
                array($entry)
            );
        }
        if ( $this->activeWooTransferManifestAttempt !== $attempt || !isset( $this->activeWooTransferManifestLegs[$legId] ) ) {
            throw new DeferredMoneyOperationException('Split Pay refused a transfer leg outside the signed attempt plan.');
        }
        return $legId;
    }

    /** Recursively normalize request params without persisting their raw values. */
    private static function canonicalMoneyRequestValue( $value ) {
        if ( !is_array( $value ) ) {
            return $value;
        }
        $isList = empty( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 );
        if ( !$isList ) {
            ksort( $value, SORT_STRING );
        }
        foreach ( $value as $key => $item ) {
            $value[$key] = self::canonicalMoneyRequestValue( $item );
        }
        return $value;
    }

    /** SHA-256 binding for every final provider parameter plus idempotency key. */
    private static function moneyRequestHash( array $params, string $idempotencyKey ) : string {
        $params = self::canonicalMoneyRequestValue( $params );
        $encoded = ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $params ) : json_encode( $params ) );
        return ( is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $idempotencyKey . '|' . $encoded ) : '' );
    }

    private static function attemptFromTransferKey( string $idempotencyKey ) : int {
        return ( preg_match( '/_a([1-9][0-9]*)(?:_|$)/D', $idempotencyKey, $match ) === 1 ? (int) $match[1] : 0 );
    }

    /**
     * Return the exact pending Woo attempt that a manual retry must resume, or 0.
     * Multiple generations or a mismatch with durable order state fail closed.
     */
    public function pendingWooTransferJournalAttempt( OrderAdapterInterface $orderAdapter ) : int {
        $attempts = array();
        foreach ( self::readMoneyOperationJournal( $orderAdapter ) as $record ) {
            if ( (string) $record['kind'] === 'transfer' && in_array( (string) $record['state'], array(
                'intent',
                'prepared',
                'debt_reserved',
                'provider_succeeded'
            ), true ) ) {
                $attempts[(int) $record['attempt']] = true;
            }
        }
        if ( empty( $attempts ) ) {
            return 0;
        }
        if ( count( $attempts ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found conflicting pending Stripe retry generations.');
        }
        $attempt = (int) array_key_first( $attempts );
        $current = (int) (( method_exists( $orderAdapter, 'getOrderMetaFresh' ) ? $orderAdapter->getOrderMetaFresh( '_spp_idem_attempt' ) : $orderAdapter->getOrderMeta( '_spp_idem_attempt' ) ));
        $current = ( $current >= 1 ? $current : 1 );
        if ( $current !== $attempt ) {
            throw new DeferredMoneyOperationException('Split Pay found a pending provider operation for a different retry generation.');
        }
        return $attempt;
    }

    /**
     * Persist the exact transfer intent before reserving vendor debt.
     *
     * The order mutex normally serializes legs, but durable state must survive a PHP
     * fatal and later settings/reordering drift. Therefore any unresolved transfer for
     * this order/source/attempt blocks creation of a different row.
     */
    private function prepareWooTransferIntent(
        OrderAdapterInterface $orderAdapter,
        string $operationId,
        string $legId,
        string $sourceTransaction,
        string $destination,
        string $currency,
        int $grossAmount,
        string $idempotencyKey,
        string $intentHash,
        int $attempt,
        string $reservationKey,
        ?bool &$existingRecord = null
    ) : array {
        $journal = self::readMoneyOperationJournal( $orderAdapter );
        $existingRecord = isset( $journal[$operationId] );
        if ( $attempt < 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not preserve this transfer\'s exact retry generation.');
        }
        $protected = array(
            'kind'               => 'transfer',
            'order_id'           => $orderAdapter->getOrderId(),
            'integration'        => 'woocommerce',
            'operation_id'       => $operationId,
            'leg_id'             => $legId,
            'source_transaction' => $sourceTransaction,
            'destination'        => $destination,
            'currency'           => $currency,
            'gross_amount'       => $grossAmount,
            'intent_hash'        => $intentHash,
            'idempotency_key'    => $idempotencyKey,
            'attempt'            => $attempt,
            'reservation_key'    => $reservationKey,
        );
        foreach ( $journal as $otherOperationId => $other ) {
            if ( $otherOperationId === $operationId ) {
                continue;
            }
            if ( (string) $other['kind'] === 'transfer' && (string) $other['source_transaction'] === $sourceTransaction && (string) $other['state'] === 'prepared' && (string) $other['ambiguity_cause'] === 'idempotency_error' ) {
                throw new DeferredMoneyOperationException('Split Pay found a provider idempotency conflict for this payment that requires manual review; no fresh key may be created.');
            }
            if ( (string) $other['kind'] === 'transfer' && (string) $other['source_transaction'] === $sourceTransaction && (int) $other['attempt'] === $attempt && in_array( (string) $other['state'], array(
                'intent',
                'prepared',
                'debt_reserved',
                'provider_succeeded'
            ), true ) ) {
                throw new DeferredMoneyOperationException('Split Pay found an unresolved transfer for this payment and retry generation; its exact outcome must be completed first.');
            }
            if ( (string) $other['leg_id'] === $legId && (int) $other['attempt'] === $attempt || hash_equals( (string) $other['idempotency_key'], $idempotencyKey ) ) {
                throw new DeferredMoneyOperationException('Split Pay refused a changed request for an existing provider-operation identity.');
            }
        }
        if ( $existingRecord ) {
            $existing = $journal[$operationId];
            foreach ( $protected as $key => $value ) {
                if ( !array_key_exists( $key, $existing ) || (string) $existing[$key] !== (string) $value ) {
                    throw new DeferredMoneyOperationException('Split Pay refused a changed request for a pending provider operation.');
                }
            }
            return $existing;
        }
        return self::persistMoneyJournalRecord( $orderAdapter, array_merge( array(
            'v'                 => 1,
            'state'             => 'intent',
            'created_at'        => time(),
            'provider_id'       => '',
            'terminal_outcome'  => '',
            'ambiguity_cause'   => '',
            'before_hook_done'  => 0,
            'after_hook_done'   => 0,
            'success_hook_done' => 0,
            'log_done'          => 0,
            'order_note_done'   => 0,
            'amount'            => $grossAmount,
            'request_hash'      => '',
            'recovered_amount'  => 0,
        ), $protected ) );
    }

    /** Bind the final net provider request after an idempotent debt reservation. */
    private static function promoteWooTransferIntent(
        OrderAdapterInterface $orderAdapter,
        array $record,
        int $recoveredMinor,
        string $requestHash
    ) : array {
        if ( (string) $record['state'] !== 'intent' || $recoveredMinor < 0 || $recoveredMinor > (int) $record['gross_amount'] || preg_match( '/^[a-f0-9]{64}$/D', $requestHash ) !== 1 ) {
            throw new DeferredMoneyOperationException('Split Pay could not bind its final debt-adjusted transfer request.');
        }
        $record['recovered_amount'] = $recoveredMinor;
        $record['amount'] = (int) $record['gross_amount'] - $recoveredMinor;
        $record['request_hash'] = $requestHash;
        $record['state'] = ( $record['amount'] < 1 ? 'debt_reserved' : 'prepared' );
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Authenticated reason why a prepared provider request remains unresolved. */
    private static function markWooTransferAmbiguous( OrderAdapterInterface $orderAdapter, array &$record, string $cause ) : void {
        if ( (string) $record['state'] !== 'prepared' || !in_array( $cause, array('idempotency_in_use', 'idempotency_error', 'transport'), true ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not preserve the ambiguous provider outcome.');
        }
        if ( (string) $record['ambiguity_cause'] === 'idempotency_error' ) {
            return;
        }
        if ( (string) $record['ambiguity_cause'] !== $cause ) {
            $record['ambiguity_cause'] = $cause;
            $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
        }
    }

    /** Terminalize one exact no-money provider attempt after any debt cancel is durable. */
    private static function failWooTransferJournal( OrderAdapterInterface $orderAdapter, array &$record, string $outcome ) : void {
        if ( !in_array( $outcome, array('provider_rejected', 'cancelled', 'no_transfer'), true ) ) {
            throw new DeferredMoneyOperationException('Split Pay could not preserve the definitive provider failure.');
        }
        $record['state'] = 'definitive_failed';
        $record['terminal_outcome'] = $outcome;
        $record['ambiguity_cause'] = '';
        $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Validate and durably bind a real provider transfer id to a journal row. */
    private function proveWooJournalTransfer( OrderAdapterInterface $orderAdapter, array $record, $transfer ) : array {
        $identity = StripeService::strictTransferObject( $transfer );
        $providerId = ( is_array( $identity ) ? $identity['id'] : '' );
        $providerAmount = ( is_array( $identity ) ? $identity['amount'] : 0 );
        $providerCurrency = ( is_array( $identity ) ? $identity['currency'] : '' );
        $providerDest = ( is_array( $identity ) ? $identity['destination'] : null );
        $providerSource = ( is_array( $identity ) ? $identity['source_transaction'] : null );
        $metadata = ( is_array( $identity ) ? $identity['metadata'] : null );
        if ( $identity === null || !self::isRealTransferId( $providerId ) || $providerAmount !== (int) $record['amount'] || $providerDest === null || $providerDest === '' || !hash_equals( (string) $record['destination'], $providerDest ) || $providerCurrency === '' || !hash_equals( (string) $record['currency'], $providerCurrency ) || $providerSource === null || $providerSource === '' || !hash_equals( (string) $record['source_transaction'], $providerSource ) || StripeService::strictMetadataValue( $metadata, 'split_pay' ) !== '1' || StripeService::strictMetadataValue( $metadata, 'spp_integration' ) !== 'woocommerce' || StripeService::strictMetadataValue( $metadata, 'spp_order_id' ) !== (string) $record['order_id'] || StripeService::strictMetadataValue( $metadata, 'spp_operation_id' ) !== (string) $record['operation_id'] ) {
            throw new DeferredMoneyOperationException('Split Pay could not validate the provider transfer returned for its durable operation.');
        }
        $record['provider_id'] = $providerId;
        $record['terminal_outcome'] = 'provider';
        $record['ambiguity_cause'] = '';
        $record['state'] = 'provider_succeeded';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    private static function transferFromMoneyJournal( array $record ) : \Stripe\Transfer {
        return \Stripe\Transfer::constructFrom( array(
            'id'                 => (string) $record['provider_id'],
            'amount'             => (int) $record['amount'],
            'currency'           => (string) $record['currency'],
            'destination'        => (string) $record['destination'],
            'source_transaction' => (string) $record['source_transaction'],
        ) );
    }

    /** Stable customer-free identity for one refund/dispute delivery. */
    private static function reversalRefundIdentityHash(
        string $integration,
        int $orderId,
        string $baseIdempotencyKey,
        ?int $refundId,
        ?string $refundOperationId
    ) : string {
        if ( null !== $refundId && $refundId > 0 ) {
            $identity = 'refund|' . $refundId;
        } elseif ( null !== $refundOperationId && trim( $refundOperationId ) !== '' ) {
            $identity = 'operation|' . hash( 'sha256', trim( $refundOperationId ) );
        } else {
            $identity = 'legacy-key|' . hash( 'sha256', $baseIdempotencyKey );
        }
        return hash( 'sha256', $integration . '|' . $orderId . '|' . $identity );
    }

    /** Stable reversal leg across destination, amount, currency, and provider-key drift. */
    private static function reversalLegId(
        string $integration,
        int $orderId,
        string $transferId,
        string $refundIdentityHash
    ) : string {
        return 'spp_revleg_' . substr( hash( 'sha256', implode( '|', array(
            $integration,
            (string) $orderId,
            $transferId,
            $refundIdentityHash
        ) ) ), 0, 48 );
    }

    /** Exact provider-visible identity for one reversal attempt. */
    private static function reversalOperationId(
        string $integration,
        int $orderId,
        string $transferId,
        string $destination,
        string $currency,
        int $amount,
        string $amountMode,
        string $refundIdentityHash,
        int $attempt
    ) : string {
        return 'spp_rev_' . substr( hash( 'sha256', implode( '|', array(
            $integration,
            (string) $orderId,
            $transferId,
            $destination,
            $currency,
            (string) $amount,
            $amountMode,
            $refundIdentityHash,
            (string) $attempt
        ) ) ), 0, 48 );
    }

    /** Determine which durable reversal generation must be resumed or created. */
    private static function reversalJournalAttempt( array $journal, string $legId ) : int {
        $active = array();
        $maxAttempt = 0;
        foreach ( $journal as $record ) {
            if ( (string) $record['kind'] !== 'reversal' || (string) $record['leg_id'] !== $legId ) {
                continue;
            }
            $attempt = (int) $record['attempt'];
            $maxAttempt = max( $maxAttempt, $attempt );
            if ( (string) $record['state'] !== 'definitive_failed' ) {
                $active[] = $record;
            }
        }
        if ( count( $active ) > 1 ) {
            throw new DeferredMoneyOperationException('Split Pay found conflicting durable reversal generations.');
        }
        return ( count( $active ) === 1 ? (int) $active[0]['attempt'] : $maxAttempt + 1 );
    }

    /** Build or validate the exact write-ahead record before a reversal POST. */
    private static function prepareReversalJournal(
        OrderAdapterInterface $orderAdapter,
        string $integration,
        string $operationId,
        string $legId,
        string $transferId,
        string $sourceCharge,
        string $destination,
        string $currency,
        string $stripeMode,
        int $grossAmount,
        int $amount,
        string $refundIdentityHash,
        int $refundId,
        string $manifestHash,
        int $manifestPosition,
        int $parentAmount,
        int $parentReversedBefore,
        string $idempotencyKey,
        string $requestHash,
        int $attempt,
        ?bool &$existingRecord = null
    ) : array {
        $journal = self::readMoneyOperationJournal( $orderAdapter );
        $existingRecord = isset( $journal[$operationId] );
        $protected = array(
            'kind'                   => 'reversal',
            'order_id'               => $orderAdapter->getOrderId(),
            'integration'            => $integration,
            'operation_id'           => $operationId,
            'leg_id'                 => $legId,
            'source_transaction'     => $transferId,
            'source_charge'          => $sourceCharge,
            'destination'            => $destination,
            'currency'               => $currency,
            'stripe_mode'            => $stripeMode,
            'gross_amount'           => $grossAmount,
            'amount'                 => $amount,
            'amount_mode'            => 'explicit',
            'refund_identity_hash'   => $refundIdentityHash,
            'refund_id'              => $refundId,
            'manifest_hash'          => $manifestHash,
            'manifest_position'      => $manifestPosition,
            'parent_amount'          => $parentAmount,
            'parent_reversed_before' => $parentReversedBefore,
            'idempotency_key'        => $idempotencyKey,
            'request_hash'           => $requestHash,
            'attempt'                => $attempt,
            'debt_event_key'         => 'debt_rec_' . $orderAdapter->getOrderId() . '_h' . substr( $refundIdentityHash, 0, 32 ) . '_' . $transferId,
            'reservation_key'        => '',
            'recovered_amount'       => 0,
        );
        foreach ( $journal as $otherOperationId => $other ) {
            if ( $otherOperationId === $operationId ) {
                continue;
            }
            if ( (string) $other['leg_id'] === $legId && (int) $other['attempt'] === $attempt || hash_equals( (string) $other['idempotency_key'], $idempotencyKey ) ) {
                throw new DeferredMoneyOperationException('Split Pay refused a changed reversal request for an existing provider-operation identity.');
            }
        }
        if ( $existingRecord ) {
            $existing = $journal[$operationId];
            foreach ( $protected as $key => $value ) {
                if ( !array_key_exists( $key, $existing ) || (string) $existing[$key] !== (string) $value ) {
                    throw new DeferredMoneyOperationException('Split Pay refused a changed request for a pending transfer reversal.');
                }
            }
            return $existing;
        }
        return self::persistMoneyJournalRecord( $orderAdapter, array_merge( array(
            'v'                 => 2,
            'state'             => 'prepared',
            'created_at'        => time(),
            'provider_id'       => '',
            'terminal_outcome'  => '',
            'manual_review'     => 0,
            'ambiguity_cause'   => '',
            'after_hook_done'   => 0,
            'success_hook_done' => 0,
            'log_done'          => 0,
            'order_note_done'   => 0,
        ), $protected ) );
    }

    /** Persist a terminal manual-review state before surfacing provider ambiguity. */
    private static function markReversalManualReview( OrderAdapterInterface $orderAdapter, array $record, string $cause ) : array {
        if ( (string) $record['state'] === 'manual_review' ) {
            return $record;
        }
        $record['state'] = 'manual_review';
        $record['manual_review'] = 1;
        $record['ambiguity_cause'] = $cause;
        $record['provider_id'] = '';
        $record['terminal_outcome'] = '';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Persist a definitive provider absence/rejection before rotating generations. */
    private static function markReversalDefinitiveFailure( OrderAdapterInterface $orderAdapter, array $record, string $outcome ) : array {
        $record['state'] = 'definitive_failed';
        $record['provider_id'] = '';
        $record['terminal_outcome'] = $outcome;
        $record['manual_review'] = 0;
        $record['ambiguity_cause'] = '';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Terminalize a proven no-provider/debt reversal after a signed cancellation. */
    private function markReversalCancelled( OrderAdapterInterface $orderAdapter, array $record ) : array {
        if ( (string) $record['state'] === 'cancelled' ) {
            return $record;
        }
        $record['state'] = 'cancelled';
        $record['provider_id'] = '';
        $record['terminal_outcome'] = 'cancelled';
        $record['manual_review'] = 0;
        $record['ambiguity_cause'] = '';
        $record['after_hook_done'] = 0;
        $record['success_hook_done'] = 0;
        $record['log_done'] = 1;
        $record['order_note_done'] = 0;
        $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
        if ( self::claimMoneyJournalSideEffect( $orderAdapter, $record, 'order_note_done' ) ) {
            $this->addReversalOutcomeNote( $orderAdapter, $record );
        }
        return $record;
    }

    /** Validate and durably bind one real reversal plus its real parent Transfer. */
    private function proveReversalJournal( OrderAdapterInterface $orderAdapter, array $record, $reversal ) : array {
        $identity = StripeService::strictTransferReversalObject( $reversal );
        try {
            $parent = $this->stripe->retrieveTransferForProof( (string) $record['source_transaction'] );
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not retrieve the parent transfer needed to prove this reversal.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
        }
        $parentIdentity = StripeService::strictTransferObject( $parent );
        $providerMismatch = null === $identity || null === $parentIdentity || !hash_equals( (string) $record['source_transaction'], $identity['transfer'] ) || $identity['amount'] !== (int) $record['amount'] || !hash_equals( (string) $record['currency'], $identity['currency'] ) || $identity['created'] < (int) $record['created_at'] - 300 || $identity['created'] > time() + 300 || !hash_equals( (string) $record['source_transaction'], $parentIdentity['id'] ) || $parentIdentity['amount'] !== (int) $record['parent_amount'] || !hash_equals( (string) $record['currency'], $parentIdentity['currency'] ) || !hash_equals( (string) $record['destination'], $parentIdentity['destination'] ) || !hash_equals( (string) $record['source_charge'], $parentIdentity['source_transaction'] ) || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'split_pay' ) !== '1' || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'spp_integration' ) !== (string) $record['integration'] || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'spp_order_id' ) !== (string) $record['order_id'] || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'spp_operation_id' ) !== (string) $record['operation_id'] || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'spp_reversal_amount_mode' ) !== 'explicit' || StripeService::strictMetadataValue( $identity['metadata'] ?? null, 'spp_refund_identity' ) !== (string) $record['refund_identity_hash'];
        if ( $providerMismatch ) {
            self::markReversalManualReview( $orderAdapter, $record, 'provider_mismatch' );
            throw new DeferredMoneyOperationException('Split Pay could not validate the provider reversal returned for its durable operation.');
        }
        $record['provider_id'] = $identity['id'];
        $record['terminal_outcome'] = 'provider';
        $record['state'] = 'provider_succeeded';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Complete or repair the durable debt write for a debt_pending reversal. */
    private function recordReversalDebtFromJournal( OrderAdapterInterface $orderAdapter, array $record ) : array {
        if ( (string) $record['state'] === 'debt_recorded' ) {
            return $record;
        }
        if ( (string) $record['state'] !== 'debt_pending' ) {
            throw new DeferredMoneyOperationException('Split Pay refused to write debt without a durable debt-pending reversal record.');
        }
        $refundId = ( (int) $record['refund_id'] > 0 ? (int) $record['refund_id'] : null );
        try {
            $event = VendorDebtLedger::confirmedShortfallEvent(
                (string) $record['debt_event_key'],
                (string) $record['destination'],
                (string) $record['stripe_mode'],
                (string) $record['currency'],
                (int) $record['amount'],
                (int) $record['order_id'],
                (string) $record['source_transaction'],
                $refundId
            );
            if ( null === $event ) {
                if ( !VendorDebtLedger::isEnabled() ) {
                    throw new DeferredMoneyOperationException('Split Pay cannot record this proven reversal shortfall because debt recovery is disabled.');
                }
                VendorDebtLedger::recordShortfall(
                    (string) $record['destination'],
                    (string) $record['stripe_mode'],
                    (string) $record['currency'],
                    (int) $record['amount'],
                    (string) $record['debt_event_key'],
                    (int) $record['order_id'],
                    (string) $record['source_transaction'],
                    $refundId
                );
                $event = VendorDebtLedger::confirmedShortfallEvent(
                    (string) $record['debt_event_key'],
                    (string) $record['destination'],
                    (string) $record['stripe_mode'],
                    (string) $record['currency'],
                    (int) $record['amount'],
                    (int) $record['order_id'],
                    (string) $record['source_transaction'],
                    $refundId
                );
            }
        } catch ( DeferredMoneyOperationException $error ) {
            throw $error;
        } catch ( \Throwable $error ) {
            throw new DeferredMoneyOperationException('Split Pay could not prove its exact vendor-debt event after the reversal shortfall.', 0, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
        }
        if ( null === $event ) {
            throw new DeferredMoneyOperationException('Split Pay could not save and read back its exact vendor-debt event.');
        }
        $record['terminal_outcome'] = 'debt';
        $record['state'] = 'debt_recorded';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Finish local provider/debt bookkeeping exactly once for one reversal row. */
    private function completeReversalJournal( OrderAdapterInterface $orderAdapter, array $record ) : array {
        if ( (string) $record['state'] === 'completed' ) {
            if ( empty( $record['order_note_done'] ) ) {
                if ( self::claimMoneyJournalSideEffect( $orderAdapter, $record, 'order_note_done' ) ) {
                    $this->addReversalOutcomeNote( $orderAdapter, $record );
                }
            }
            return $record;
        }
        if ( (string) $record['state'] === 'debt_recorded' ) {
            // debt_recorded is the exact post-ledger proof state. Promote it to the
            // terminal state in one durable write before any best-effort note flag;
            // an intermediate debt_recorded row intentionally permits no side effects.
            $record['log_done'] = 1;
            $record['state'] = 'completed';
            $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
            if ( empty( $record['order_note_done'] ) && self::claimMoneyJournalSideEffect( $orderAdapter, $record, 'order_note_done' ) ) {
                $this->addReversalOutcomeNote( $orderAdapter, $record );
            }
            return $record;
        }
        if ( (string) $record['state'] !== 'provider_succeeded' ) {
            throw new DeferredMoneyOperationException('Split Pay cannot complete an unproven transfer reversal.');
        }
        if ( self::claimMoneyJournalSideEffect( $orderAdapter, $record, 'order_note_done' ) ) {
            $this->addReversalOutcomeNote( $orderAdapter, $record );
        }
        if ( empty( $record['log_done'] ) ) {
            $record['log_done'] = 1;
            $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
        }
        $record['state'] = 'completed';
        return self::persistMoneyJournalRecord( $orderAdapter, $record );
    }

    /** Best-effort human observation after a durable reversal terminal outcome. */
    private function addReversalOutcomeNote( OrderAdapterInterface $orderAdapter, array $record ) : void {
        if ( (string) $record['terminal_outcome'] === 'provider' ) {
            $message = sprintf( 'Split Pay: Transfer %s to %s reversed successfully.', (string) $record['source_transaction'], (string) $record['destination'] );
        } elseif ( (string) $record['terminal_outcome'] === 'debt' ) {
            $message = sprintf( 'Split Pay: recorded %s as outstanding debt for %s because the vendor balance was too low; it will be deducted from future transfers.', $this->formatCents( (int) $record['amount'], (string) $record['currency'] ), (string) $record['destination'] );
        } else {
            $message = sprintf( 'Split Pay: transfer %s was not reversed because Stripe restored the disputed funds before this reversal could be proven complete.', (string) $record['source_transaction'] );
        }
        self::runBestEffortSideEffect( 'refund reversal terminal order note', static function () use($orderAdapter, $message) : void {
            $orderAdapter->addOrderNote( $message );
        }, 'preserving the durable provider/debt reversal outcome' );
    }

    /**
     * The old public single-leg entry point is intentionally disabled. Refunds must
     * first authenticate the complete transfer-log membership and prepare every
     * actionable journal row before any provider POST.
     *
     * @return array{status:string,reversal_id:string,recorded:int,operation_id:string}
     */
    public function executeJournaledReversal(
        OrderAdapterInterface $orderAdapter,
        string $integration,
        string $transferId,
        string $destination,
        string $currency,
        int $amount,
        ?int $providerAmount,
        string $baseIdempotencyKey,
        ?int $refundId = null,
        ?string $refundOperationId = null
    ) : array {
        throw new DeferredMoneyOperationException('Split Pay disabled the unsafe single-leg reversal entry point; use the whole-refund engine path.');
    }

    /** Provider metadata bound into both the request hash and provider proof. */
    private static function reversalRequestMetadata( array $record ) : array {
        $metadata = array();
        if ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters(
                'spp_reversal_metadata',
                $metadata,
                (int) $record['order_id'],
                (string) $record['source_transaction'],
                (string) $record['integration']
            );
            if ( !is_array( $filtered ) ) {
                throw new DeferredMoneyOperationException('Split Pay received invalid provider metadata for this reversal.');
            }
            $metadata = $filtered;
        }
        $metadata['split_pay'] = '1';
        $metadata['spp_integration'] = (string) $record['integration'];
        $metadata['spp_order_id'] = (string) $record['order_id'];
        $metadata['spp_operation_id'] = (string) $record['operation_id'];
        $metadata['spp_reversal_amount_mode'] = 'explicit';
        $metadata['spp_refund_identity'] = (string) $record['refund_identity_hash'];
        return $metadata;
    }

    /** Inventory and prove exactly one reversal, or persist the exact ambiguity. */
    private function reconcilePreparedReversal( OrderAdapterInterface $orderAdapter, array $record, bool $zeroIsDefinitive ) : ?array {
        $matches = $this->stripe->findExactTransferReversals(
            (string) $record['source_transaction'],
            (int) $record['amount'],
            (string) $record['currency'],
            (int) $record['order_id'],
            (string) $record['integration'],
            (string) $record['operation_id'],
            'explicit',
            (string) $record['refund_identity_hash']
        );
        if ( null === $matches ) {
            self::markReversalManualReview( $orderAdapter, $record, 'inventory_incomplete' );
            throw new DeferredMoneyOperationException('Split Pay could not prove a complete provider reversal inventory; manual review is required.');
        }
        if ( count( $matches ) > 1 ) {
            self::markReversalManualReview( $orderAdapter, $record, 'multiple_matches' );
            throw new DeferredMoneyOperationException('Split Pay found multiple exact provider reversals; manual review is required.');
        }
        if ( count( $matches ) === 1 ) {
            $reversal = $this->stripe->retrieveTransferReversalForProof( (string) $record['source_transaction'], (string) $matches[0] );
            return $this->proveReversalJournal( $orderAdapter, $record, $reversal );
        }
        if ( $zeroIsDefinitive ) {
            self::markReversalDefinitiveFailure( $orderAdapter, $record, 'no_reversal' );
        }
        return null;
    }

    /**
     * Resolve one row after a signed provider-restored-funds instruction. This
     * method performs proof reads and local durable writes only; it never creates
     * a provider reversal or invents completion for an ambiguous young attempt.
     */
    private function executeCancelledReversalJournal( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $state = (string) $record['state'];
        if ( $state === 'completed' || $state === 'provider_succeeded' || $state === 'debt_recorded' ) {
            $record = $this->completeReversalJournal( $orderAdapter, $record );
        } elseif ( $state === 'cancelled' ) {
            if ( empty( $record['order_note_done'] ) && self::claimMoneyJournalSideEffect( $orderAdapter, $record, 'order_note_done' ) ) {
                $this->addReversalOutcomeNote( $orderAdapter, $record );
            }
        } elseif ( $state === 'debt_pending' ) {
            $refundId = ( (int) $record['refund_id'] > 0 ? (int) $record['refund_id'] : null );
            try {
                $event = VendorDebtLedger::confirmedShortfallEvent(
                    (string) $record['debt_event_key'],
                    (string) $record['destination'],
                    (string) $record['stripe_mode'],
                    (string) $record['currency'],
                    (int) $record['amount'],
                    (int) $record['order_id'],
                    (string) $record['source_transaction'],
                    $refundId
                );
            } catch ( \Throwable $error ) {
                throw new DeferredMoneyOperationException('Split Pay could not prove whether the cancelled reversal already recorded debt.', 0, $error);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
            }
            if ( null === $event ) {
                $record = $this->markReversalCancelled( $orderAdapter, $record );
            } else {
                $record['terminal_outcome'] = 'debt';
                $record['state'] = 'debt_recorded';
                $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
                $record = $this->completeReversalJournal( $orderAdapter, $record );
            }
        } elseif ( $state === 'definitive_failed' ) {
            $record = $this->markReversalCancelled( $orderAdapter, $record );
        } elseif ( $state === 'manual_review' ) {
            throw new DeferredMoneyOperationException('Split Pay cannot complete this refund cancellation until its ambiguous reversal receives manual review.');
        } elseif ( $state === 'prepared' ) {
            $recovered = $this->reconcilePreparedReversal( $orderAdapter, $record, false );
            if ( is_array( $recovered ) ) {
                $record = $this->completeReversalJournal( $orderAdapter, $recovered );
            } elseif ( max( 0, time() - (int) $record['created_at'] ) >= self::IDEMPOTENCY_REPLAY_HORIZON ) {
                $record = $this->markReversalCancelled( $orderAdapter, $record );
            } else {
                throw new DeferredMoneyOperationException('Split Pay is waiting for the provider idempotency horizon before proving that the cancelled reversal created no money movement.');
            }
        } else {
            throw new DeferredMoneyOperationException('Split Pay found an unsupported durable state while cancelling this reversal.');
        }
        return array(
            'status'       => (string) $record['terminal_outcome'],
            'reversal_id'  => (string) $record['provider_id'],
            'recorded'     => ( (string) $record['terminal_outcome'] === 'debt' ? (int) $record['amount'] : 0 ),
            'operation_id' => (string) $record['operation_id'],
        );
    }

    /**
     * Reconcile a legacy plain completion marker without allowing it to authorize
     * either silent completion or a new provider POST. Signed terminal state may
     * repair locally; a prepared row must have one exact provider proof. Every
     * other unproven legacy state becomes durable manual review.
     */
    private function reconcileLegacyMarkedReversalJournal( OrderAdapterInterface $orderAdapter, array $record ) : array {
        $state = (string) $record['state'];
        if ( in_array( $state, array(
            'completed',
            'provider_succeeded',
            'debt_pending',
            'debt_recorded',
            'cancelled'
        ), true ) ) {
            return $this->executePreparedReversalJournal( $orderAdapter, $record, true );
        }
        if ( $state === 'manual_review' ) {
            throw new DeferredMoneyOperationException('Split Pay cannot trust the legacy refund marker until this reversal receives manual review.');
        }
        if ( $state === 'definitive_failed' ) {
            self::markReversalManualReview( $orderAdapter, $record, 'legacy_marker_unproven' );
            throw new DeferredMoneyOperationException('Split Pay found a legacy refund marker without a completed reversal proof; manual review is required.');
        }
        if ( $state !== 'prepared' ) {
            throw new DeferredMoneyOperationException('Split Pay found an unsupported signed state behind a legacy refund marker.');
        }
        $recovered = $this->reconcilePreparedReversal( $orderAdapter, $record, false );
        if ( !is_array( $recovered ) ) {
            self::markReversalManualReview( $orderAdapter, $record, 'legacy_marker_unproven' );
            throw new DeferredMoneyOperationException('Split Pay could not prove the reversal claimed by a legacy refund marker; no provider write was attempted.');
        }
        $recovered = $this->completeReversalJournal( $orderAdapter, $recovered );
        return array(
            'status'       => (string) $recovered['terminal_outcome'],
            'reversal_id'  => (string) $recovered['provider_id'],
            'recorded'     => ( (string) $recovered['terminal_outcome'] === 'debt' ? (int) $recovered['amount'] : 0 ),
            'operation_id' => (string) $recovered['operation_id'],
        );
    }

    /** Execute one already-prepared batch row. Never prepares sibling rows. */
    private function executePreparedReversalJournal( OrderAdapterInterface $orderAdapter, array $record, bool $existingRecord ) : array {
        $state = (string) $record['state'];
        if ( $state === 'completed' ) {
            $record = $this->completeReversalJournal( $orderAdapter, $record );
        } elseif ( $state === 'provider_succeeded' ) {
            $record = $this->completeReversalJournal( $orderAdapter, $record );
        } elseif ( $state === 'debt_pending' ) {
            $record = $this->recordReversalDebtFromJournal( $orderAdapter, $record );
            $record = $this->completeReversalJournal( $orderAdapter, $record );
        } elseif ( $state === 'debt_recorded' ) {
            $record = $this->completeReversalJournal( $orderAdapter, $record );
        } elseif ( $state === 'cancelled' ) {
            return array(
                'status'       => 'cancelled',
                'reversal_id'  => '',
                'recorded'     => 0,
                'operation_id' => (string) $record['operation_id'],
            );
        } elseif ( $state === 'manual_review' ) {
            throw new DeferredMoneyOperationException('Split Pay requires manual review before this reversal can continue.');
        } elseif ( $state === 'definitive_failed' ) {
            throw new DeferredMoneyOperationException('Split Pay must prepare the next durable reversal generation on a retry.');
        } elseif ( $state === 'prepared' ) {
            try {
                $parent = $this->stripe->transferReversalState( (string) $record['source_transaction'] );
            } catch ( \Throwable $error ) {
                throw new DeferredMoneyOperationException('Split Pay could not prove the parent transfer before reversal work.', 0, $error);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
            }
            $parentMismatch = !isset( 
                $parent['id'],
                $parent['amount'],
                $parent['amount_reversed'],
                $parent['currency'],
                $parent['destination'],
                $parent['source_transaction']
             ) || !hash_equals( (string) $record['source_transaction'], (string) $parent['id'] ) || (int) $record['parent_amount'] !== (int) $parent['amount'] || !hash_equals( (string) $record['currency'], (string) $parent['currency'] ) || !hash_equals( (string) $record['destination'], (string) $parent['destination'] ) || !hash_equals( (string) $record['source_charge'], (string) $parent['source_transaction'] );
            if ( $parentMismatch ) {
                self::markReversalManualReview( $orderAdapter, $record, 'provider_mismatch' );
                throw new DeferredMoneyOperationException('Split Pay found a parent Transfer that conflicts with the immutable refund manifest.');
            }
            $currentReversed = (int) $parent['amount_reversed'];
            $baseline = (int) $record['parent_reversed_before'];
            if ( $currentReversed !== $baseline ) {
                $recovered = $this->reconcilePreparedReversal( $orderAdapter, $record, false );
                if ( is_array( $recovered ) ) {
                    $record = $this->completeReversalJournal( $orderAdapter, $recovered );
                } else {
                    self::markReversalManualReview( $orderAdapter, $record, 'parent_drift' );
                    throw new DeferredMoneyOperationException('Split Pay found changed parent-transfer reversal totals without its exact provider reversal.');
                }
            } elseif ( $existingRecord && max( 0, time() - (int) $record['created_at'] ) >= self::IDEMPOTENCY_REPLAY_HORIZON ) {
                $recovered = $this->reconcilePreparedReversal( $orderAdapter, $record, true );
                if ( is_array( $recovered ) ) {
                    $record = $this->completeReversalJournal( $orderAdapter, $recovered );
                } else {
                    throw new DeferredMoneyOperationException('Stripe proved that the aged attempt created no reversal; a fresh generation is now required.');
                }
            } else {
                $metadata = self::reversalRequestMetadata( $record );
                $currentRequestHash = self::moneyRequestHash( array(
                    'transfer' => (string) $record['source_transaction'],
                    'amount'   => array(
                        'mode'  => 'explicit',
                        'value' => (int) $record['amount'],
                    ),
                    'metadata' => $metadata,
                ), (string) $record['idempotency_key'] );
                if ( $currentRequestHash === '' || !hash_equals( (string) $record['request_hash'], $currentRequestHash ) ) {
                    throw new DeferredMoneyOperationException('Split Pay refused reversal request drift after journal preparation.');
                }
                $providerStarted = false;
                try {
                    $providerStarted = true;
                    $reversal = $this->stripe->createTransferReversalForOperation(
                        (string) $record['source_transaction'],
                        (int) $record['amount'],
                        (string) $record['idempotency_key'],
                        $metadata
                    );
                    if ( !empty( $reversal->{StripeService::IDEMPOTENT_REPLAY_FLAG} ) ) {
                        throw new DeferredMoneyOperationException('Split Pay is waiting for an in-flight provider reversal to resolve.');
                    }
                    $record = $this->proveReversalJournal( $orderAdapter, $record, $reversal );
                    $record = $this->completeReversalJournal( $orderAdapter, $record );
                } catch ( DeferredMoneyOperationException $error ) {
                    throw $error;
                } catch ( \Throwable $error ) {
                    if ( $providerStarted && self::isIdempotencyConflictError( $error ) ) {
                        if ( !self::isIdempotencyKeyInUseError( $error ) ) {
                            self::markReversalManualReview( $orderAdapter, $record, 'idempotency_error' );
                        }
                        throw new DeferredMoneyOperationException('Split Pay could not prove the provider outcome for this reversal idempotency key.', 0, $error);
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
                    }
                    if ( $providerStarted && self::isAmbiguousProviderError( $error ) ) {
                        throw new DeferredMoneyOperationException('Split Pay could not confirm whether the provider accepted this reversal; same-key recovery remains required.', 0, $error);
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, not rendered output.
                    }
                    if ( StripeService::isBalanceInsufficient( $error ) && VendorDebtLedger::isEnabled() ) {
                        $record['state'] = 'debt_pending';
                        $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
                        $record = $this->recordReversalDebtFromJournal( $orderAdapter, $record );
                        $record = $this->completeReversalJournal( $orderAdapter, $record );
                    } else {
                        self::markReversalDefinitiveFailure( $orderAdapter, $record, 'provider_rejected' );
                        throw $error;
                    }
                }
            }
        } else {
            throw new DeferredMoneyOperationException('Split Pay found an unsupported durable reversal state.');
        }
        return array(
            'status'       => (string) $record['terminal_outcome'],
            'reversal_id'  => (string) $record['provider_id'],
            'recorded'     => ( (string) $record['terminal_outcome'] === 'debt' ? (int) $record['amount'] : 0 ),
            'operation_id' => (string) $record['operation_id'],
        );
    }

    /** Persist an at-most-once side-effect flag before invoking an extension hook. */
    private static function claimMoneyJournalSideEffect( OrderAdapterInterface $orderAdapter, array &$record, string $field ) : bool {
        if ( !empty( $record[$field] ) ) {
            return false;
        }
        $record[$field] = 1;
        $record = self::persistMoneyJournalRecord( $orderAdapter, $record );
        return true;
    }

    /**
     * Prove whether the exact provider transfer already has its durable local row.
     * A row that reuses the provider id with conflicting order/charge/economics is
     * corruption, not absence, and stops recovery before another write.
     */
    private function exactWooJournalTransferLogExists( array $record ) : bool {
        $found = false;
        foreach ( $this->logger->getTransfersByOrderId( (int) $record['order_id'], 'woocommerce' ) as $row ) {
            if ( trim( (string) ($row['transfer_id'] ?? '') ) !== (string) $record['provider_id'] ) {
                continue;
            }
            $netMinor = CurrencyHelper::toStripeAmount( (float) ($row['transfer_amount'] ?? 0), (string) $record['currency'] );
            $recoveredMinor = CurrencyHelper::toStripeAmount( (float) ($row['recovered_amount'] ?? 0), (string) $record['currency'] );
            if ( (int) ($row['wc_order_id'] ?? 0) !== (int) $record['order_id'] || trim( (string) ($row['charge_id'] ?? '') ) !== (string) $record['source_transaction'] || trim( (string) ($row['transfer_destination'] ?? '') ) !== (string) $record['destination'] || $netMinor !== (int) $record['amount'] || $recoveredMinor !== (int) $record['recovered_amount'] || isset( $row['integration_source'] ) && (string) $row['integration_source'] !== 'woocommerce' ) {
                throw new DeferredMoneyOperationException('Split Pay found a conflicting local record for a proven provider transfer.');
            }
            $found = true;
        }
        return $found;
    }

    /**
     * Let pending Woo journals, rather than the generic provider amount multiset,
     * own their exact retry leg. The provider total remains in transferredMinor;
     * only the skip/divergence occurrence is released so journal recovery can log
     * the real id without double-counting retry headroom.
     */
    private function releasePendingWooJournalRetrySeed( OrderAdapterInterface $orderAdapter ) : void {
        foreach ( self::readMoneyOperationJournal( $orderAdapter ) as $record ) {
            if ( (string) $record['kind'] !== 'transfer' || !in_array( (string) $record['state'], array('prepared', 'provider_succeeded'), true ) ) {
                continue;
            }
            $hasLocalLog = (string) $record['state'] === 'provider_succeeded' && $this->exactWooJournalTransferLogExists( $record );
            $seedAmount = ( $hasLocalLog ? (int) $record['gross_amount'] : (int) $record['amount'] );
            $key = (string) $record['destination'] . '|' . $seedAmount;
            if ( ($this->succeededTransfers[$key] ?? 0) > 0 ) {
                --$this->succeededTransfers[$key];
                if ( ($this->remainingPaidByDest[(string) $record['destination']] ?? 0) > 0 ) {
                    --$this->remainingPaidByDest[(string) $record['destination']];
                }
                continue;
            }
            if ( (string) $record['state'] === 'provider_succeeded' ) {
                throw new DeferredMoneyOperationException('Split Pay could not match a proven pending transfer to the complete retry seed.');
            }
        }
    }

    private function amountInSettlementCurrency( int $amount, string $currency ) : int {
        if ( $this->settlementCurrency !== '' && $this->settlementCurrency !== $currency ) {
            return (int) round( $amount * $this->settlementRatio );
        }
        return $amount;
    }

    /** Reserve one proven paid retry leg, using the signed post-fee net when present. */
    private function reserveRetryMatch(
        string $destination,
        int $amount,
        string $currency,
        int $orderId = 0,
        string $structuralLegKey = ''
    ) : void {
        if ( !$this->isRetryBatch || $destination === '' || $amount <= 0 ) {
            return;
        }
        $amount = $this->amountInSettlementCurrency( $amount, $currency );
        if ( $this->activeVendorFeeAllocation !== null ) {
            if ( $orderId < 1 || trim( $structuralLegKey ) === '' ) {
                return;
            }
            $legId = self::wooStructuralLegId( $orderId, $structuralLegKey );
            $feeLeg = $this->activeVendorFeeAllocationLegs[$legId] ?? null;
            if ( !is_array( $feeLeg ) || !hash_equals( (string) ($feeLeg['destination'] ?? ''), $destination ) || (int) ($feeLeg['gross_minor'] ?? 0) !== $amount || (int) ($feeLeg['net_minor'] ?? 0) < 1 ) {
                return;
            }
            $amount = (int) $feeLeg['net_minor'];
        }
        $key = $destination . '|' . $amount;
        if ( ($this->reservedRetryMatches[$key] ?? 0) >= ($this->succeededTransfers[$key] ?? 0) ) {
            return;
        }
        $this->reservedRetryMatches[$key] = ($this->reservedRetryMatches[$key] ?? 0) + 1;
        if ( ($this->remainingPaidByDest[$destination] ?? 0) > 0 ) {
            --$this->remainingPaidByDest[$destination];
        }
    }

    /**
     * Finish the ordinary-delivery crash windows where the exact provider proof and
     * exact local log exist, but journal bookkeeping is incomplete. This must run
     * before the generic destination|amount skip so that skip cannot strand a
     * provider_succeeded row or consume the equal-amount proof belonging to a later
     * leg. An already-completed exact row is returned as a side-effect-free no-op.
     */
    private function recoverLoggedWooJournalBeforeGenericDedup(
        int $orderId,
        int $grossAmount,
        string $currency,
        string $sourceTransaction,
        string $destination,
        string $baseIdempotencyKey,
        string $structuralLegKey
    ) : ?array {
        if ( $this->isRetryBatch || $this->activeIntegrationSource !== 'woocommerce' || !$this->activeOrderAdapter ) {
            return null;
        }
        $attempt = self::attemptFromTransferKey( $baseIdempotencyKey );
        if ( $attempt < 1 ) {
            return null;
        }
        if ( trim( $structuralLegKey ) === '' ) {
            $structuralLegKey = self::fallbackWooStructuralKey( $baseIdempotencyKey );
        }
        $legId = self::wooStructuralLegId( $orderId, $structuralLegKey );
        foreach ( self::readMoneyOperationJournal( $this->activeOrderAdapter ) as $operationId => $record ) {
            $state = (string) $record['state'];
            if ( (string) $record['kind'] !== 'transfer' || !in_array( $state, array('provider_succeeded', 'completed'), true ) || (int) $record['order_id'] !== $orderId || (int) $record['attempt'] !== $attempt || !hash_equals( $legId, (string) $record['leg_id'] ) || !hash_equals( $sourceTransaction, (string) $record['source_transaction'] ) || !hash_equals( $destination, (string) $record['destination'] ) || !hash_equals( $currency, (string) $record['currency'] ) || (int) $record['gross_amount'] !== $grossAmount ) {
                continue;
            }
            $expectedOperationId = self::wooTransferOperationId(
                $legId,
                $attempt,
                $sourceTransaction,
                $destination,
                $currency,
                $grossAmount,
                (string) $record['idempotency_key']
            );
            if ( !hash_equals( $expectedOperationId, (string) $operationId ) ) {
                throw new DeferredMoneyOperationException('Split Pay found a provider journal with a conflicting deterministic operation identity.');
            }
            if ( !$this->exactWooJournalTransferLogExists( $record ) ) {
                return null;
            }
            $netAmount = (int) $record['amount'];
            $seedKey = $destination . '|' . (int) $record['gross_amount'];
            if ( ($this->succeededTransfers[$seedKey] ?? 0) > 0 ) {
                --$this->succeededTransfers[$seedKey];
                if ( ($this->remainingPaidByDest[$destination] ?? 0) > 0 ) {
                    --$this->remainingPaidByDest[$destination];
                }
            }
            $this->transferredMinor += $netAmount;
            $recovered = (int) $record['recovered_amount'];
            if ( $state === 'completed' ) {
                return array(
                    'status'               => 'already_succeeded',
                    'transfer_id'          => (string) $record['provider_id'],
                    'journal_operation_id' => (string) $operationId,
                    'journal_replay_noop'  => true,
                    'amount'               => $netAmount,
                    'recovered'            => $recovered,
                    'recovered_major'      => CurrencyHelper::fromStripeAmount( $recovered, $currency ),
                    'sent_major'           => CurrencyHelper::fromStripeAmount( $netAmount, $currency ),
                    'replayed'             => true,
                );
            }
            return array(
                'status'               => 'success',
                'transfer_id'          => (string) $record['provider_id'],
                'journal_operation_id' => (string) $operationId,
                'amount'               => $netAmount,
                'recovered'            => $recovered,
                'recovered_major'      => CurrencyHelper::fromStripeAmount( $recovered, $currency ),
                'sent_major'           => CurrencyHelper::fromStripeAmount( $netAmount, $currency ),
                'replayed'             => true,
            );
        }
        return null;
    }

    private function executeTransfer(
        int $amount,
        string $currency,
        string $sourceTransaction,
        string $destination,
        string $description,
        array $metadata,
        string $idempotencyKey,
        string $structuralLegKey = '',
        ?array $itemContext = null
    ) : array {
        // Local email context only: [] means order-level, ids identify a product
        // line, null retains compatibility for legacy callers. Never sent to Stripe.
        // Derive the WC order id from the idempotency key (always formatted
        // `spp_<orderId>_<accountId>_…`) so the transfer-lifecycle hooks below
        // can pass it as context without changing the method signature.
        $spp_order_id = ( preg_match( '/^spp_(\\d+)_/', $idempotencyKey, $spp_m ) ? (int) $spp_m[1] : 0 );
        // A cross-mode account may be used only when ConnectedAccounts proved an
        // exact native membership or an explicit site-scoped Test/Live pair. Empty
        // is its fail-closed contract for an unpaired/ambiguous destination. Stop at
        // the single provider boundary so no current or future leg can leak a Stripe
        // call by forgetting its own guard; recordResult turns this into the normal
        // merchant-visible failed leg/order note.
        if ( trim( $destination ) === '' ) {
            return array(
                'status'  => 'failed',
                'message' => 'No safe connected account is paired for this order\'s Stripe mode. Connect this vendor in the matching mode, then retry the Split Pay transfers.',
                'amount'  => $amount,
            );
        }
        // sc-7410: the single point of departure for a cross-currency store. Stripe
        // will only accept a source_transaction transfer denominated in the charge's
        // settlement currency, so convert here — once — rather than at the five call
        // sites that compose transfers (global, per-product, per-product shipping,
        // global shipping, PEWC). Doing it FIRST, before the dedup lookup, the ceiling
        // guard, the debt ledger and the log write, keeps every one of those in the
        // same units as the money that actually moves. Same-currency stores never
        // enter this branch and are byte-identical to today.
        if ( $this->settlementCurrency !== '' && $this->settlementCurrency !== $currency ) {
            $amount = $this->amountInSettlementCurrency( $amount, $currency );
            $currency = $this->settlementCurrency;
        }
        // Apply the immutable fee-adjusted net before deduplication, ceiling, debt,
        // provider journaling, logging, email, and refund accounting. Those existing
        // mechanisms therefore continue to operate on the exact amount that moves.
        if ( $this->activeVendorFeeAllocation !== null && $this->activeIntegrationSource === 'woocommerce' ) {
            $preFeeAmount = $amount;
            $legId = ( trim( $structuralLegKey ) === '' || $spp_order_id < 1 ? '' : self::wooStructuralLegId( $spp_order_id, $structuralLegKey ) );
            $feeLeg = ( $legId !== '' && isset( $this->activeVendorFeeAllocationLegs[$legId] ) ? $this->activeVendorFeeAllocationLegs[$legId] : null );
            if ( !is_array( $feeLeg ) || !hash_equals( (string) $this->activeVendorFeeAllocation['source_transaction'], $sourceTransaction ) || !hash_equals( (string) $this->activeVendorFeeAllocation['currency'], $currency ) || !hash_equals( (string) $feeLeg['destination'], $destination ) || (int) $feeLeg['gross_minor'] !== $preFeeAmount || !isset( $feeLeg['minimum_minor'] ) || (int) $feeLeg['net_minor'] < (int) $feeLeg['minimum_minor'] ) {
                return array(
                    'status'  => 'failed',
                    'message' => 'The saved Stripe-fee allocation no longer matches this transfer leg. No transfer was created.',
                    'amount'  => $preFeeAmount,
                );
            }
            $amount = (int) $feeLeg['net_minor'];
        }
        // sc-7412: Stripe refuses a request outright when ANY metadata value exceeds
        // 500 characters, so with "send order info to Stripe" on, a long shop name,
        // customer name or email killed the ENTIRE payout — card charged, every vendor
        // on the order paid nothing. Asel / Tetrafact lost ~8 orders x ~$250 this way
        // (2026-03-05, two sites). Truncate rather than drop the key: this metadata is
        // diagnostic, and a shortened site name still helps while a refused transfer
        // helps nobody. Applied here, at the last point before the Stripe call, so
        // values injected by the metadata filters are covered too — not just the ones
        // the engine itself assembles.
        foreach ( $metadata as $spp_meta_key => $spp_meta_value ) {
            if ( is_string( $spp_meta_value ) && mb_strlen( $spp_meta_value ) > 500 ) {
                $metadata[$spp_meta_key] = mb_substr( $spp_meta_value, 0, 500 );
            }
        }
        // M5 (T-RETRY): a divergence has already aborted this retry — every remaining
        // sub-transfer is a no-op so we never reach Stripe again (keeps the abort's
        // "zero Stripe calls" guarantee for the rest of the batch).
        if ( $this->retryAbort ) {
            return [
                'status' => 'retry_aborted',
                'amount' => $amount,
            ];
        }
        $loggedJournalRecovery = $this->recoverLoggedWooJournalBeforeGenericDedup(
            $spp_order_id,
            $amount,
            $currency,
            $sourceTransaction,
            $destination,
            $idempotencyKey,
            $structuralLegKey
        );
        if ( null !== $loggedJournalRecovery ) {
            return $loggedJournalRecovery;
        }
        // 3.7.5 (sc-RETRY-IDEMPOTENCY): if this exact sub-transfer (destination + amount
        // in cents) already succeeded for this order on a prior run, do NOT re-create it.
        // The retry salt bumps per run, so re-calling Stripe would mint a brand-new
        // transfer and pay the vendor twice. Consume one match from the per-run multiset
        // (so two equal-amount sub-transfers to the same destination still net correctly).
        $spp_idem_match = $destination . '|' . $amount;
        if ( !empty( $this->succeededTransfers[$spp_idem_match] ) ) {
            --$this->succeededTransfers[$spp_idem_match];
            // M5 (T-RETRY): this already-paid row has now been re-matched by the retry,
            // so drop it from the per-destination unmatched tally the divergence guard
            // consults below.
            if ( !empty( $this->reservedRetryMatches[$spp_idem_match] ) ) {
                --$this->reservedRetryMatches[$spp_idem_match];
            } elseif ( ($this->remainingPaidByDest[$destination] ?? 0) > 0 ) {
                --$this->remainingPaidByDest[$destination];
            }
            // P1 ceiling guard: this sub-transfer moved money on a prior run, so it
            // consumes the charge headroom for the rest of THIS (retry) batch.
            // M5 (T-RETRY): on a Stripe-seeded retry the whole already-transferred total
            // is ALREADY in $transferredMinor (seeded before the passes), so adding it
            // again here would double-count the ceiling and wrongly clamp legitimate
            // re-fired transfers. Only add on a first run / benign re-delivery, where
            // nothing was seeded — keeping that path byte-identical.
            if ( !$this->isRetryBatch ) {
                $this->transferredMinor += $amount;
            }
            self::log( sprintf(
                'Skipping transfer to %s (%d) for order %d: already succeeded — not re-attempted on retry (idempotency-safe).',
                $destination,
                $amount,
                $spp_order_id
            ) );
            return [
                'status'     => 'already_succeeded',
                'amount'     => $amount,
                'sent_major' => CurrencyHelper::fromStripeAmount( $amount, $currency ),
            ];
        }
        // M5 (T-RETRY): a NON-dedup sub-transfer on a GENUINE retry, targeting a
        // destination that STILL has already-succeeded rows this retry has not
        // re-matched. That means the retry recomputed a DIFFERENT amount for a transfer
        // that was already paid to this vendor (e.g. a product configured at 98.25% on
        // the original run now reads 100% in the product meta): the amount that WAS paid
        // is no longer in the plan (its ledger row stays unmatched), and this fresh,
        // salt-bumped idempotency key would make Stripe create a SECOND transfer on top
        // of the first — a double-pay Stripe's source ceiling won't stop while the
        // charge still has headroom. Abort the ENTIRE retry here, BEFORE this
        // sub-transfer's Stripe call, with a merchant-visible order note.
        //
        // A genuinely ADDITIONAL transfer to a vendor whose prior transfers were ALL
        // re-matched first (count back to 0) is NOT flagged — e.g. a per-product
        // shipping transfer enabled by the 3.8.x upgrade for a vendor whose product
        // transfer already deduped. Comparing by destination + amount (not product_id /
        // transfer_type) keeps this correct on legacy pre-3.8.0 log rows too.
        if ( $this->isRetryBatch && ($this->remainingPaidByDest[$destination] ?? 0) > 0 ) {
            $this->retryAbort = true;
            $this->retryDivergences[] = [
                'destination'  => $destination,
                'planned'      => $amount,
                'alreadyMinor' => (int) ($this->stripeTransferredByDest[$destination] ?? 0),
            ];
            self::log( sprintf(
                'Order %d: retry ABORTED — recomputed amount %d (minor) to %s does not match any amount already transferred to it (its ledger rows are still unmatched); no Stripe call made.',
                $spp_order_id,
                $amount,
                $destination
            ) );
            return [
                'status' => 'retry_aborted',
                'amount' => $amount,
            ];
        }
        // 3.8.8 (old-order retry guard): Stripe already shows money sent from THIS
        // charge to THIS destination in a transfer Split Pay can't identify as one
        // of its own legs: no split_pay marker. That is what a transfer made before
        // 3.8.0 looks like (the marker was added in 3.8.0), and also one made by hand
        // in the Stripe Dashboard or by another plugin. The ceiling check alone only
        // stops the order total from being exceeded, so with the old order's local
        // log gone, a retry could pay this vendor a second time while the charge
        // still had headroom. Fail closed: stop the whole retry before any Stripe
        // call and tell the merchant to settle it in Stripe.
        if ( $this->isRetryBatch && ($this->unmarkedTransferredByDest[$destination] ?? 0) > 0 ) {
            $this->retryAbort = true;
            $this->retryDivergences[] = [
                'destination'  => $destination,
                'planned'      => $amount,
                'alreadyMinor' => (int) $this->unmarkedTransferredByDest[$destination],
                'resolution'   => 'unmarked',
            ];
            self::log( sprintf(
                'Order %d: retry ABORTED — Stripe shows %d (minor) already sent from this charge to %s in transfers without a Split Pay marker (pre-3.8.0, manual or another plugin); no Stripe call made.',
                $spp_order_id,
                (int) $this->unmarkedTransferredByDest[$destination],
                $destination
            ) );
            return [
                'status' => 'retry_aborted',
                'amount' => $amount,
            ];
        }
        // 3.7.5 (sc-ACCT-DEAUTH): refuse to transfer to accounts Stripe
        // has revoked. Without this, every retry would hit Stripe with a
        // no-op-then-fail roundtrip and accumulate failed-status rows.
        // We gate on `defined('SPP_PLUGIN_INCLUDES')` (set by the plugin
        // entry file) rather than `function_exists('get_option')` because
        // Brain\Monkey will register a fake get_option globally to satisfy
        // OTHER tests, polluting that check and triggering "function not
        // mocked" errors in TransferEngine-only unit tests. Plugin-loaded
        // check is the right semantics anyway — we only want the deauth
        // path when SPP itself is bootstrapped, not in isolated unit tests.
        // Behavior coverage of the deauth gate lives in
        // tests/Unit/AccountLifecycleHandlerTest.
        if ( defined( 'SPP_PLUGIN_INCLUDES' ) && class_exists( '\\SplitPay\\Integrations\\WooCommerce\\AccountLifecycleHandler' ) && \SplitPay\Integrations\WooCommerce\AccountLifecycleHandler::isDeauthorized( $destination ) ) {
            self::log( sprintf( 'Skipping transfer to %s: account is in spp_deauthorized_accounts (Stripe sent account.application.deauthorized for it).', $destination ) );
            // audit P2-3 — observability counter for the suite's
            // account-deauth spec. Suite's pts-state-helper mu-plugin
            // listens and asserts exactly-one increment per skipped
            // transfer.
            if ( function_exists( 'do_action' ) ) {
                do_action( 'pts_increment_counter', 'transfer_skipped_deauth' );
            }
            return [
                'status'  => 'failed',
                'message' => 'destination account deauthorized by Stripe',
                'amount'  => $amount,
            ];
        }
        // 3.8.0 (mode source-of-truth): we no longer pre-emptively skip a transfer
        // based on the cached bsd_account_mode tag. That tag was stamped from
        // whichever key was active at SYNC time — not the account's real Stripe
        // mode — so a stale 'test' tag on a genuinely-live account produced false
        // "live/test mismatch" skips and a sticky scary banner WHILE the live
        // transfer actually succeeded (verified in production: the
        // same acct_ was "pre-emptively skipped" and then paid live seconds later).
        // Stripe is the only authority on a destination's mode, so we attempt the
        // transfer and let Stripe decide: a genuine cross-mode destination is caught
        // in the catch below (humanizeTransferError → spp_transfer_mode_mismatch,
        // accurate + actionable), the charge-side resource_missing/404 backstop
        // already prevents doomed source charges, and a SUCCESS self-heals the
        // cached mode (below) so the false tag can never recur.
        // Preserve the 3.8.3 upgrade path unless this exact mode has completed a
        // verified platform replacement. Legacy sites retain the public preflight
        // filter and block only a definitive inactive capability; the strict marker
        // requires exact identity plus an active capability and cannot be bypassed.
        $strictCapability = $this->accounts->strictRecipientCatalogRequired( $this->stripeMode );
        $checkCapability = $strictCapability || defined( 'SPP_PLUGIN_INCLUDES' ) && (!function_exists( 'apply_filters' ) || apply_filters(
            'spp_check_transfers_capability',
            true,
            $destination,
            $spp_order_id
        ));
        $capState = ( $checkCapability ? self::resolveTransfersCapability( $this->stripe, $destination ) : 'unchecked' );
        if ( $checkCapability && (( $strictCapability ? $capState !== 'active' : $capState === 'inactive' )) ) {
            $capMsg = sprintf( 'Vendor account %s could not be verified as ready to receive Stripe transfers. Ask this vendor to finish Stripe onboarding, then retry the Split Pay transfers.', $destination );
            self::log( sprintf(
                'Skipping transfer to %s for order %d: exact destination identity and active transfers capability were not proven (%s). No transfer created.',
                $destination,
                $spp_order_id,
                $capState
            ) );
            if ( function_exists( 'do_action' ) ) {
                do_action( 'spp_transfer_failed', [
                    'order_id'    => $spp_order_id,
                    'destination' => $destination,
                    'amount'      => $amount,
                    'error'       => $capMsg,
                ] );
            }
            return [
                'status'  => 'failed',
                'message' => $capMsg,
                'amount'  => $amount,
            ];
        }
        // P1 (3.8.0) ceiling guard: never let the cumulative committed sub-transfers
        // exceed the charge/source amount. On a correct (post-P0) order the planned
        // transfers already sum to <= the charge, so this NEVER fires — it is the
        // deterministic backstop that stops the pre-P0 over-transfer (and any future
        // misconfig) from firing a sub-transfer Stripe rejects for exceeding the
        // source amount, which otherwise strands the earlier payouts mid-batch.
        // TRUNCATE, never scale: scaling would change per-transfer cents and break
        // the destination|cents retry-dedup ledger (double-pay on retry). Applied to
        // the GROSS amount before debt reservation so the atomic reserveRecovery()
        // below operates on the already-bounded amount. 1-minor tolerance absorbs
        // float/rounding noise; the cumulative total counts already-succeeded skips
        // (above) so a partial retry sees the correct remaining headroom.
        if ( $this->chargeAmountMinor > 0 && $this->transferredMinor + $amount > $this->chargeAmountMinor + 1 ) {
            $ceilRemaining = max( 0, $this->chargeAmountMinor - $this->transferredMinor );
            self::log( sprintf(
                'Order %d: transfer to %s (%d minor) would push cumulative transfers (%d) past the charge (%d); clamping to %d.',
                $spp_order_id,
                $destination,
                $amount,
                $this->transferredMinor,
                $this->chargeAmountMinor,
                $ceilRemaining
            ) );
            if ( $ceilRemaining < 1 ) {
                if ( function_exists( 'do_action' ) ) {
                    do_action( 'spp_transfer_failed', [
                        'order_id'    => $spp_order_id,
                        'destination' => $destination,
                        'amount'      => $amount,
                        'error'       => 'ceiling_guard: charge amount already fully allocated to transfers',
                    ] );
                }
                return [
                    'status'  => 'failed',
                    'message' => 'ceiling_guard: charge amount already fully allocated to transfers',
                    'amount'  => $amount,
                ];
            }
            $amount = $ceilRemaining;
        }
        // 3.8.0 (debt ledger — auto refund reclaim): if this vendor owes the platform
        // from an earlier refund whose reversal failed for balance_insufficient, claw
        // it back here by reducing this transfer. reserveRecovery() atomically takes
        // min(owed, amount) from the vendor's (account, mode, currency) bucket BEFORE
        // the Stripe call, so two concurrent orders can't both claim the same debt.
        // $grossAmount preserves the original for the retry-dedup key + the recovered
        // columns; $amount becomes the NET we actually send.
        $grossAmount = $amount;
        $baseIdempotencyKey = $idempotencyKey;
        $isWooJournal = $this->activeIntegrationSource === 'woocommerce' && $this->activeOrderAdapter;
        $attempt = 0;
        $legId = '';
        if ( $isWooJournal ) {
            $attempt = self::attemptFromTransferKey( $baseIdempotencyKey );
            if ( $attempt < 1 ) {
                throw new DeferredMoneyOperationException('Split Pay could not preserve this transfer\'s exact retry generation.');
            }
            if ( trim( $structuralLegKey ) === '' ) {
                $structuralLegKey = self::fallbackWooStructuralKey( $baseIdempotencyKey );
            }
            $legId = $this->requireWooTransferManifestLeg(
                $this->activeOrderAdapter,
                $attempt,
                $sourceTransaction,
                $structuralLegKey,
                $destination,
                $currency,
                $grossAmount
            );
        }
        $priorDebtRecovery = $this->priorFullyAppliedDebtRecovery(
            $idempotencyKey,
            $legId,
            $sourceTransaction,
            $destination,
            $currency,
            $spp_order_id,
            $grossAmount
        );
        if ( null !== $priorDebtRecovery ) {
            $priorRecovered = (int) $priorDebtRecovery['amount_minor'];
            if ( $priorRecovered !== $grossAmount ) {
                $this->retryAbort = true;
                $this->retryDivergences[] = array(
                    'destination'  => $destination,
                    'planned'      => $grossAmount,
                    'alreadyMinor' => $priorRecovered,
                    'resolution'   => 'debt',
                );
                return array(
                    'status' => 'retry_aborted',
                    'amount' => $grossAmount,
                );
            }
            self::log( sprintf(
                'Skipping transfer to %s (%d) for order %d: a prior attempt fully applied this payout to confirmed vendor debt.',
                $destination,
                $grossAmount,
                $spp_order_id
            ) );
            return array(
                'status'          => 'debt_fully_applied',
                'amount'          => 0,
                'recovered'       => $priorRecovered,
                'recovered_major' => CurrencyHelper::fromStripeAmount( $priorRecovered, $currency ),
                'sent_major'      => 0.0,
                'replayed'        => true,
            );
        }
        $recoveredMinor = 0;
        $recoveryResolved = false;
        $providerRequestStarted = false;
        $journalRecord = null;
        $recordWasExisting = false;
        $operationId = '';
        $transfer = null;
        $providerProofPreexistedBatch = false;
        $recoveryContext = array(
            'account_id'  => $destination,
            'stripe_mode' => $this->stripeMode,
            'currency'    => $currency,
            'order_id'    => $spp_order_id,
        );
        $reservationKey = '';
        $recoveryOperationKey = 'debt_' . hash( 'sha256', $baseIdempotencyKey . '|' . $sourceTransaction . '|' . $destination );
        try {
            // Preserve the 3.8.3 public-filter failure contract: extension
            // Throwables are classified by this transfer's normal catch path before
            // any journal, debt reservation, or provider request can exist.
            if ( $sourceTransaction !== '' ) {
                $idempotencyKey .= '_' . $sourceTransaction;
            }
            if ( function_exists( 'apply_filters' ) ) {
                $idempotencyKey = (string) apply_filters(
                    'spp_idempotency_key',
                    $idempotencyKey,
                    $spp_order_id,
                    $destination
                );
            }
            if ( $isWooJournal ) {
                $operationId = self::wooTransferOperationId(
                    $legId,
                    $attempt,
                    $sourceTransaction,
                    $destination,
                    $currency,
                    $grossAmount,
                    $idempotencyKey
                );
                $reservationKey = ( VendorDebtLedger::isEnabled() ? 'rsv_debt_' . hash( 'sha256', $operationId ) : '' );
                // Mandatory provider reconciliation identity is reasserted after every
                // public metadata filter. The journal stores only hashes, never metadata.
                $metadata['split_pay'] = '1';
                $metadata['spp_integration'] = 'woocommerce';
                $metadata['spp_order_id'] = (string) $spp_order_id;
                $metadata['spp_operation_id'] = $operationId;
                $intentHash = self::moneyRequestHash( array(
                    'gross_amount'       => $grossAmount,
                    'currency'           => $currency,
                    'source_transaction' => $sourceTransaction,
                    'destination'        => $destination,
                    'description'        => $description,
                    'metadata'           => $metadata,
                    'reservation_key'    => $reservationKey,
                ), $idempotencyKey );
                if ( $intentHash === '' ) {
                    throw new DeferredMoneyOperationException('Split Pay could not bind the transfer intent before reserving debt.');
                }
                $journalRecord = $this->prepareWooTransferIntent(
                    $this->activeOrderAdapter,
                    $operationId,
                    $legId,
                    $sourceTransaction,
                    $destination,
                    $currency,
                    $grossAmount,
                    $idempotencyKey,
                    $intentHash,
                    $attempt,
                    $reservationKey,
                    $recordWasExisting
                );
                if ( (string) $journalRecord['state'] === 'definitive_failed' ) {
                    return array(
                        'status'  => 'failed',
                        'message' => 'The prior provider attempt was definitively rejected; use the normal retry action to start a fresh attempt.',
                        'amount'  => $grossAmount,
                    );
                }
                if ( (string) $journalRecord['state'] === 'intent' ) {
                    if ( $reservationKey !== '' && VendorDebtLedger::reservationWasCancelled( $reservationKey ) ) {
                        throw new DeferredMoneyOperationException('Split Pay found a cancelled debt reservation before its exact amount was bound; manual review is required.');
                    }
                    $recoveredMinor = ( $reservationKey === '' ? 0 : VendorDebtLedger::reserveRecoveryForOperation(
                        $destination,
                        $this->stripeMode,
                        $currency,
                        $grossAmount,
                        $reservationKey,
                        $recoveryContext
                    ) );
                    $amount = $grossAmount - $recoveredMinor;
                    $requestHash = self::moneyRequestHash( array(
                        'amount'             => $amount,
                        'currency'           => $currency,
                        'source_transaction' => $sourceTransaction,
                        'destination'        => $destination,
                        'description'        => $description,
                        'metadata'           => $metadata,
                    ), $idempotencyKey );
                    $journalRecord = self::promoteWooTransferIntent(
                        $this->activeOrderAdapter,
                        $journalRecord,
                        $recoveredMinor,
                        $requestHash
                    );
                } else {
                    $recoveredMinor = (int) $journalRecord['recovered_amount'];
                    $amount = (int) $journalRecord['amount'];
                    if ( $recoveredMinor > 0 && VendorDebtLedger::reservationWasCancelled( (string) $journalRecord['reservation_key'] ) ) {
                        self::failWooTransferJournal( $this->activeOrderAdapter, $journalRecord, 'cancelled' );
                        return array(
                            'status'  => 'failed',
                            'message' => 'The prior provider attempt was definitively rejected; use the normal retry action to start a fresh attempt.',
                            'amount'  => $grossAmount,
                        );
                    }
                    $currentRequestHash = self::moneyRequestHash( array(
                        'amount'             => $amount,
                        'currency'           => $currency,
                        'source_transaction' => $sourceTransaction,
                        'destination'        => $destination,
                        'description'        => $description,
                        'metadata'           => $metadata,
                    ), $idempotencyKey );
                    if ( $currentRequestHash === '' || !hash_equals( (string) $journalRecord['request_hash'], $currentRequestHash ) ) {
                        throw new DeferredMoneyOperationException('Split Pay refused a changed request for a pending provider operation.');
                    }
                }
                if ( $recoveredMinor > 0 ) {
                    self::log( sprintf(
                        'Order %d: withholding %d (minor) from the %d transfer to %s to recover outstanding debt; sending %d.',
                        $spp_order_id,
                        $recoveredMinor,
                        $grossAmount,
                        $destination,
                        $amount
                    ) );
                }
                // A full-debt payout has no provider request, but every crash point is
                // journaled. Confirmation and hook claims are individually idempotent.
                if ( in_array( (string) $journalRecord['state'], array('debt_reserved', 'completed'), true ) && (string) $journalRecord['terminal_outcome'] !== 'provider' ) {
                    if ( (string) $journalRecord['state'] === 'debt_reserved' ) {
                        $recoveryResolved = VendorDebtLedger::confirmRecoveryChecked( 'rcv_' . substr( $reservationKey, 4 ), $recoveredMinor, $recoveryContext );
                        if ( !$recoveryResolved ) {
                            throw new DeferredMoneyOperationException('Split Pay withheld vendor debt but could not durably confirm the recovery.');
                        }
                        $runSuccessHook = function_exists( 'do_action' ) && self::claimMoneyJournalSideEffect( $this->activeOrderAdapter, $journalRecord, 'success_hook_done' );
                        if ( $runSuccessHook ) {
                            self::runPostTransferSideEffect( 'spp_transfer_succeeded hook', static function () use($spp_order_id, $destination, $itemContext) : void {
                                do_action( 'spp_transfer_succeeded', array(
                                    'order_id'     => $spp_order_id,
                                    'destination'  => $destination,
                                    'amount'       => 0,
                                    'transfer_id'  => '',
                                    'item_context' => $itemContext,
                                ) );
                            } );
                        }
                        $journalRecord['state'] = 'completed';
                        $journalRecord['terminal_outcome'] = 'debt';
                        $journalRecord['log_done'] = 1;
                        $journalRecord = self::persistMoneyJournalRecord( $this->activeOrderAdapter, $journalRecord );
                    }
                    return array(
                        'status'               => 'debt_fully_applied',
                        'journal_operation_id' => $operationId,
                        'amount'               => 0,
                        'recovered'            => $recoveredMinor,
                        'recovered_major'      => CurrencyHelper::fromStripeAmount( $recoveredMinor, $currency ),
                        'sent_major'           => 0.0,
                        'replayed'             => $recordWasExisting,
                    );
                }
                if ( in_array( (string) $journalRecord['state'], array('provider_succeeded', 'completed'), true ) ) {
                    $providerRequestStarted = true;
                    $providerProofPreexistedBatch = true;
                    $transfer = self::transferFromMoneyJournal( $journalRecord );
                } elseif ( $recordWasExisting ) {
                    $providerRequestStarted = true;
                    if ( (string) $journalRecord['ambiguity_cause'] === 'idempotency_error' ) {
                        throw new DeferredMoneyOperationException('Split Pay found a provider idempotency conflict that requires manual review; this key can never be rotated automatically.');
                    }
                    $age = max( 0, time() - (int) $journalRecord['created_at'] );
                    if ( $age >= self::IDEMPOTENCY_REPLAY_HORIZON || $this->isRetryBatch ) {
                        $matches = $this->stripe->findExactWooTransfersBounded(
                            $sourceTransaction,
                            $destination,
                            $amount,
                            $currency,
                            $spp_order_id,
                            $operationId,
                            (int) $journalRecord['created_at'],
                            self::IDEMPOTENCY_REPLAY_HORIZON
                        );
                        if ( null === $matches || count( $matches ) > 1 ) {
                            throw new DeferredMoneyOperationException('Split Pay could not prove one exact provider transfer for the aged operation; manual review is required.');
                        }
                        if ( count( $matches ) === 1 ) {
                            $transfer = $this->stripe->retrieveTransferForProof( (string) $matches[0] );
                            $journalRecord = $this->proveWooJournalTransfer( $this->activeOrderAdapter, $journalRecord, $transfer );
                            // Keep the strictly validated provider object for this request so
                            // optional destination-payment metadata retains its 3.8.3 behavior.
                            // Durable replays still reconstruct only the signed journal proof.
                            $providerProofPreexistedBatch = true;
                        } elseif ( $age >= self::IDEMPOTENCY_REPLAY_HORIZON ) {
                            if ( $recoveredMinor > 0 ) {
                                $recoveryResolved = VendorDebtLedger::cancelReservationChecked(
                                    $destination,
                                    $this->stripeMode,
                                    $currency,
                                    $recoveredMinor,
                                    'cnl_' . substr( $reservationKey, 4 ),
                                    $recoveryContext
                                );
                                if ( !$recoveryResolved ) {
                                    throw new DeferredMoneyOperationException('Split Pay proved no transfer but could not restore its debt reservation.');
                                }
                            }
                            self::failWooTransferJournal( $this->activeOrderAdapter, $journalRecord, ( $recoveredMinor > 0 ? 'cancelled' : 'no_transfer' ) );
                            return array(
                                'status'  => 'failed',
                                'message' => 'Stripe proved that the aged attempt created no transfer; a fresh retry may now be started.',
                                'amount'  => $grossAmount,
                            );
                        }
                    }
                }
                if ( null === $transfer ) {
                    $runBeforeHook = function_exists( 'do_action' ) && self::claimMoneyJournalSideEffect( $this->activeOrderAdapter, $journalRecord, 'before_hook_done' );
                    if ( $runBeforeHook ) {
                        do_action( 'spp_before_create_transfer', array(
                            'order_id'    => $spp_order_id,
                            'destination' => $destination,
                            'amount'      => $amount,
                            'currency'    => $currency,
                        ) );
                    }
                    $providerRequestStarted = true;
                    $transfer = $this->stripe->createTransfer(
                        $amount,
                        $currency,
                        $sourceTransaction,
                        $destination,
                        $description,
                        $metadata,
                        $idempotencyKey
                    );
                    if ( !empty( $transfer->{StripeService::IDEMPOTENT_REPLAY_FLAG} ) ) {
                        self::markWooTransferAmbiguous( $this->activeOrderAdapter, $journalRecord, 'idempotency_in_use' );
                        throw new DeferredMoneyOperationException('Split Pay is waiting for an in-flight provider transfer to resolve.');
                    }
                    $journalRecord = $this->proveWooJournalTransfer( $this->activeOrderAdapter, $journalRecord, $transfer );
                    // Keep the strictly validated provider response for current-request
                    // side effects such as destination-payment metadata. The journal
                    // remains the sole durable proof used by later requests.
                }
            } else {
                if ( VendorDebtLedger::isEnabled() ) {
                    $reservationKey = 'rsv_' . $recoveryOperationKey;
                    if ( VendorDebtLedger::reservationWasCancelled( $reservationKey ) ) {
                        return array(
                            'status'  => 'failed',
                            'message' => 'Previous Split Pay transfer attempt failed before money moved; use the normal retry action to start a new idempotent attempt.',
                            'amount'  => $grossAmount,
                        );
                    }
                    $recoveredMinor = VendorDebtLedger::reserveRecoveryForOperation(
                        $destination,
                        $this->stripeMode,
                        $currency,
                        $grossAmount,
                        $reservationKey,
                        $recoveryContext
                    );
                    $amount = $grossAmount - $recoveredMinor;
                }
                if ( $recoveredMinor > 0 && $amount < 1 ) {
                    $recoveryResolved = VendorDebtLedger::confirmRecoveryChecked( 'rcv_' . $recoveryOperationKey, $recoveredMinor, $recoveryContext );
                    if ( !$recoveryResolved ) {
                        throw new DeferredMoneyOperationException('Split Pay withheld vendor debt but could not durably confirm the recovery.');
                    }
                    return array(
                        'status'          => 'debt_fully_applied',
                        'amount'          => 0,
                        'recovered'       => $recoveredMinor,
                        'recovered_major' => CurrencyHelper::fromStripeAmount( $recoveredMinor, $currency ),
                        'sent_major'      => 0.0,
                    );
                }
                if ( function_exists( 'do_action' ) ) {
                    do_action( 'spp_before_create_transfer', array(
                        'order_id'    => $spp_order_id,
                        'destination' => $destination,
                        'amount'      => $amount,
                        'currency'    => $currency,
                    ) );
                }
                $providerRequestStarted = true;
                $transfer = $this->stripe->createTransfer(
                    $amount,
                    $currency,
                    $sourceTransaction,
                    $destination,
                    $description,
                    $metadata,
                    $idempotencyKey
                );
                if ( !empty( $transfer->{StripeService::IDEMPOTENT_REPLAY_FLAG} ) ) {
                    throw new DeferredMoneyOperationException('Split Pay is waiting for an in-flight provider transfer to resolve.');
                }
                $providerId = trim( (string) ($transfer->id ?? '') );
                if ( !self::isRealTransferId( $providerId ) ) {
                    throw new DeferredMoneyOperationException('Split Pay did not receive a real provider transfer id.');
                }
            }
            // Only a real, exact provider object reaches this counter. An in-use
            // sentinel remains ambiguous and never consumes charge headroom.
            if ( !($this->isRetryBatch && $providerProofPreexistedBatch) ) {
                $this->transferredMinor += $amount;
            }
            // 3.8.0 (debt ledger): the transfer was really created (money moved) — make
            // any debt recovery permanent NOW, before any post-transfer step that could
            // throw, so the catch below can never wrongly restore already-paid debt.
            if ( $recoveredMinor > 0 ) {
                $recoveryContext['transfer_id'] = (string) ($transfer->id ?? '');
                $recoveryResolved = VendorDebtLedger::confirmRecoveryChecked( ( $isWooJournal ? 'rcv_' . substr( $reservationKey, 4 ) : 'rcv_' . $recoveryOperationKey ), $recoveredMinor, $recoveryContext );
                if ( !$recoveryResolved ) {
                    throw new DeferredMoneyOperationException('Split Pay transfer succeeded but debt recovery confirmation remains incomplete.');
                }
            }
            // Extensibility (3.7.5): fires per destination immediately AFTER the
            // Stripe transfer object is created (before destination-charge sync). Woo
            // journal rows claim the hook before invoking it, so a request crash after
            // the extension runs cannot invoke it again on durable recovery.
            $runAfterHook = function_exists( 'do_action' );
            if ( $runAfterHook && is_array( $journalRecord ) && $this->activeOrderAdapter ) {
                $runAfterHook = self::claimMoneyJournalSideEffect( $this->activeOrderAdapter, $journalRecord, 'after_hook_done' );
            }
            if ( $runAfterHook ) {
                self::runPostTransferSideEffect( 'spp_after_create_transfer hook', static function () use(
                    $spp_order_id,
                    $destination,
                    $amount,
                    $transfer
                ) : void {
                    do_action( 'spp_after_create_transfer', [
                        'order_id'    => $spp_order_id,
                        'destination' => $destination,
                        'amount'      => $amount,
                        'transfer_id' => $transfer->id ?? '',
                    ] );
                } );
            }
            if ( !empty( $metadata ) ) {
                $destPayment = $transfer->destination_payment ?? '';
                if ( $destPayment ) {
                    self::runPostTransferSideEffect( 'destination charge metadata update', function () use(
                        $transfer,
                        $destPayment,
                        $metadata,
                        $destination
                    ) : void {
                        // 3.7.5 (sc-DUP-XFER companion): deterministic idempotency key on
                        // the destination-charge metadata update so a replayed webhook
                        // delivery can't double-apply it. Derived from the transfer id so
                        // it is stable for this exact (transfer, charge) pair.
                        $metaIdemKey = 'spp_chmeta_' . ($transfer->id ?? '') . '_' . substr( md5( $destPayment ), 0, 12 );
                        $this->stripe->updateChargeMetadata(
                            $destPayment,
                            $metadata,
                            $destination,
                            $metaIdemKey
                        );
                    } );
                }
            }
            // Extensibility (3.7.5): fires on a successful transfer only. Claim the
            // journal flag first for at-most-once replay semantics.
            $runSuccessHook = function_exists( 'do_action' );
            if ( $runSuccessHook && is_array( $journalRecord ) && $this->activeOrderAdapter ) {
                $runSuccessHook = self::claimMoneyJournalSideEffect( $this->activeOrderAdapter, $journalRecord, 'success_hook_done' );
            }
            if ( $runSuccessHook ) {
                self::runPostTransferSideEffect( 'spp_transfer_succeeded hook', static function () use(
                    $spp_order_id,
                    $destination,
                    $amount,
                    $transfer,
                    $itemContext
                ) : void {
                    do_action( 'spp_transfer_succeeded', [
                        'order_id'     => $spp_order_id,
                        'destination'  => $destination,
                        'amount'       => $amount,
                        'transfer_id'  => $transfer->id ?? '',
                        'item_context' => $itemContext,
                    ] );
                } );
            }
            // 3.8.0 self-heal: this transfer just succeeded in $this->stripeMode, so
            // the destination definitively exists in that mode — correct any stale
            // cached bsd_account_mode so the false live/test "mismatch" cannot recur.
            // This nonessential cache repair must serialize with key-change cleanup.
            // On legacy servers where a second named lock would release the active
            // order mutex, lock acquisition fails closed and the self-heal is skipped.
            $state_lock_acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
            $state_lock_release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
            self::runPostTransferSideEffect( 'connected-account mode cache repair', function () use($state_lock_acquire, $state_lock_release, $destination) : void {
                if ( defined( 'SPP_PLUGIN_INCLUDES' ) && $this->stripeMode !== '' && $this->accounts && function_exists( $state_lock_acquire ) && function_exists( $state_lock_release ) && $state_lock_acquire( 0 ) ) {
                    try {
                        $this->accounts->setAccountMode( $destination, $this->stripeMode );
                    } finally {
                        $state_lock_release();
                    }
                }
            } );
            return [
                'status'               => 'success',
                'transfer_id'          => $transfer->id,
                'journal_operation_id' => $operationId,
                'amount'               => $amount,
                'recovered'            => $recoveredMinor,
                'recovered_major'      => CurrencyHelper::fromStripeAmount( $recoveredMinor, $currency ),
                'sent_major'           => CurrencyHelper::fromStripeAmount( $amount, $currency ),
            ];
        } catch ( DeferredMoneyOperationException $e ) {
            // A Woo intent/prepared row owns the reservation. Never speculatively
            // cancel it on request drift, failed journal readback, or an ambiguous
            // provider response. Exact reconciliation or a definitive catch below is
            // the only path that may restore it.
            if ( !$isWooJournal && $recoveredMinor > 0 && !$recoveryResolved && !$providerRequestStarted ) {
                $recoveryResolved = VendorDebtLedger::cancelReservationChecked(
                    $destination,
                    $this->stripeMode,
                    $currency,
                    $recoveredMinor,
                    'cnl_' . $recoveryOperationKey,
                    $recoveryContext
                );
                if ( !$recoveryResolved ) {
                    throw new DeferredMoneyOperationException('Split Pay transfer stopped before money moved, but its debt reservation could not be restored.', 0, $e);
                }
            }
            throw $e;
        } catch ( \Throwable $e ) {
            // A provider idempotency conflict proves neither success nor failure. It
            // may mean the exact request is still in flight, or that this key already
            // names an earlier object with parameters Stripe says differ. Preserve the
            // PREPARED journal/reservation and require exact reconciliation; never fire
            // success hooks, confirm debt, consume headroom, log, or rotate the key.
            if ( $providerRequestStarted && self::isIdempotencyConflictError( $e ) ) {
                if ( $isWooJournal && is_array( $journalRecord ) ) {
                    self::markWooTransferAmbiguous( $this->activeOrderAdapter, $journalRecord, ( self::isIdempotencyKeyInUseError( $e ) ? 'idempotency_in_use' : 'idempotency_error' ) );
                }
                throw new DeferredMoneyOperationException('Split Pay could not prove the provider outcome for this idempotency key; exact recovery or manual review is required.', 0, $e);
            }
            // A timeout/5xx after createTransfer started has an unknown money outcome
            // regardless of whether this payout recovered vendor debt. It must replay
            // the same provider identity; returning "failed" would let the retry path
            // advance the attempt salt and potentially create a duplicate transfer.
            if ( $providerRequestStarted && self::isAmbiguousProviderError( $e ) ) {
                if ( $isWooJournal && is_array( $journalRecord ) ) {
                    self::markWooTransferAmbiguous( $this->activeOrderAdapter, $journalRecord, 'transport' );
                }
                throw new DeferredMoneyOperationException('Split Pay could not confirm whether the provider accepted the transfer; idempotent recovery remains required.', 0, $e);
            }
            // 3.8.0 (debt ledger): a definitive transfer failure — no money moved — so
            // put any debt we reserved back for the next genuinely new attempt.
            if ( $recoveredMinor > 0 && !$recoveryResolved ) {
                $recoveryResolved = VendorDebtLedger::cancelReservationChecked(
                    $destination,
                    $this->stripeMode,
                    $currency,
                    $recoveredMinor,
                    ( $isWooJournal ? 'cnl_' . substr( $reservationKey, 4 ) : 'cnl_' . $recoveryOperationKey ),
                    $recoveryContext
                );
                if ( !$recoveryResolved ) {
                    throw new DeferredMoneyOperationException('Split Pay transfer failed before money moved, but its debt reservation could not be restored.', 0, $e);
                }
            }
            if ( is_array( $journalRecord ) && $this->activeOrderAdapter ) {
                self::failWooTransferJournal( $this->activeOrderAdapter, $journalRecord, ( $recoveredMinor > 0 ? 'cancelled' : 'provider_rejected' ) );
            }
            self::log( 'Transfer failed: ' . $e->getMessage() );
            // 3.7.5 (sc-MODE-GUARD): translate Stripe's cryptic live/test "No such
            // destination" rejection into a clear, actionable order note. The vendor's
            // Connect account exists in one Stripe mode but the transfer used the other
            // mode's key — a configuration issue the merchant fixes by re-onboarding the
            // vendor in the matching mode. (Production: a live store —
            // test-mode vendor accounts hit with a live-mode key surfaced only the raw
            // Stripe wording, which read as a plugin bug.)
            $rawError = $e->getMessage();
            $isModeMismatch = self::isTransferModeMismatchError( $rawError );
            $friendlyMessage = self::humanizeTransferError( $rawError, $destination );
            // Extensibility (3.7.5): fires on a failed transfer attempt only.
            if ( function_exists( 'do_action' ) ) {
                self::runBestEffortSideEffect( 'spp_transfer_failed hook', static function () use(
                    $spp_order_id,
                    $destination,
                    $amount,
                    $rawError
                ) : void {
                    do_action( 'spp_transfer_failed', [
                        'order_id'    => $spp_order_id,
                        'destination' => $destination,
                        'amount'      => $amount,
                        'error'       => $rawError,
                    ] );
                }, 'preserving the classified transfer failure and its retry signal' );
                // Specific signal when the failure is a live/test account mismatch, so a
                // persistent admin notice / integrator can react to a fixable config error.
                if ( $isModeMismatch ) {
                    self::runBestEffortSideEffect( 'spp_transfer_mode_mismatch hook', static function () use(
                        $spp_order_id,
                        $destination,
                        $amount,
                        $rawError
                    ) : void {
                        do_action( 'spp_transfer_mode_mismatch', [
                            'order_id'    => $spp_order_id,
                            'destination' => $destination,
                            'amount'      => $amount,
                            'error'       => $rawError,
                        ] );
                    }, 'preserving the classified transfer failure and its retry signal' );
                }
            }
            // 3.8.0 (cross-currency / over-source): some Stripe rejections can NEVER
            // succeed on retry — the canonical case is a separate-charges-and-transfers
            // call whose amount can't be drawn from the source charge ("...must not
            // exceed the source amount of $X"), or an explicit source/transfer currency
            // mismatch. Marking these 'failed_permanent' lets processTransfers() stop
            // the infinite per-webhook retry and surface a clear, actionable note instead
            // of looping forever with the vendor unpaid. Transient errors stay 'failed'
            // (still retried).
            $permanent = self::isPermanentTransferError( $e->getMessage() );
            return [
                'status'  => ( $permanent ? 'failed_permanent' : 'failed' ),
                'message' => $friendlyMessage,
                'amount'  => $amount,
            ];
        }
    }

    /**
     * Classify a Stripe transfer rejection as PERMANENT (retrying can never
     * succeed) vs transient. The dominant permanent case (3.8.0) is a
     * source_transaction transfer whose amount can't be drawn from the source
     * charge — Stripe reports "...must not exceed the source amount of $X" when
     * prior payouts consumed its headroom, and uses separate explicit wording for
     * source/transfer currency mismatches. Neither can succeed unchanged. Left as a
     * transient 'failed', such an order retries on every webhook delivery forever
     * (vendor still paid $0). Everything else stays retryable.
     *
     * @since 3.8.0
     */
    private static function isPermanentTransferError( string $raw ) : bool {
        return stripos( $raw, 'must not exceed the source amount' ) !== false || self::isExplicitCurrencyMismatchError( $raw );
    }

    /**
     * A transport failure after sending an idempotent provider request has an
     * unknown money outcome. Never restore a debt reservation for that class:
     * replaying the same operation identity is the only safe way to learn it.
     */
    private static function isAmbiguousProviderError( \Throwable $error ) : bool {
        if ( is_a( $error, '\\Stripe\\Exception\\ApiConnectionException' ) ) {
            return true;
        }
        $stripeCode = '';
        if ( method_exists( $error, 'getStripeCode' ) ) {
            try {
                $stripeCode = strtolower( trim( (string) $error->getStripeCode() ) );
            } catch ( \Throwable $codeError ) {
                $stripeCode = '';
            }
        }
        if ( $stripeCode === '' && method_exists( $error, 'getError' ) ) {
            try {
                $stripeError = $error->getError();
                $stripeCode = ( is_object( $stripeError ) && isset( $stripeError->code ) ? strtolower( trim( (string) $stripeError->code ) ) : '' );
            } catch ( \Throwable $codeError ) {
                $stripeCode = '';
            }
        }
        if ( in_array( $stripeCode, array(
            'api_connection_error',
            'idempotency_key_in_use',
            'lock_timeout',
            'rate_limit'
        ), true ) ) {
            return true;
        }
        $httpStatus = 0;
        if ( method_exists( $error, 'getHttpStatus' ) ) {
            try {
                $httpStatus = (int) $error->getHttpStatus();
            } catch ( \Throwable $statusError ) {
                $httpStatus = 0;
            }
        }
        if ( in_array( $httpStatus, array(
            408,
            409,
            425,
            429
        ), true ) || $httpStatus >= 500 && $httpStatus <= 599 ) {
            return true;
        }
        if ( $httpStatus >= 400 && $httpStatus <= 499 ) {
            return false;
        }
        $message = strtolower( $error->getMessage() );
        foreach ( array(
            'connection reset',
            'connection timed out',
            'network error',
            'timeout after request',
            'response was lost',
            'internal server error',
            'service unavailable',
            'temporarily unavailable',
            'rate limit',
            'try again'
        ) as $needle ) {
            if ( strpos( $message, $needle ) !== false ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Turn Stripe's cryptic live/test "No such destination" rejection into a clear,
     * actionable message for the order note. When a vendor's Connect account exists in
     * one Stripe mode but the transfer used the other mode's key, Stripe returns e.g.
     * "No such destination: 'acct_…'; a similar object exists in test mode, but a live
     * mode key was used to make this request." That reads as a plugin bug; in reality the
     * merchant must re-onboard the vendor in the matching mode. Non-mismatch errors pass
     * through unchanged.
     *
     * @since 3.7.5
     */
    /**
     * Resolve a destination connected account's `transfers` capability state.
     * Returns 'active', 'inactive', or 'unknown'. A caller that can move money must
     * require 'active'; unknown is uncertainty, never authorization.
     *
     * @param string $destination Connected account id (acct_…).
     * @return string 'active'|'inactive'|'unknown'
     */
    /**
     * Resolve a destination account's `transfers` capability: 'active' |
     * 'inactive' | 'unknown'. 3.8.0: promoted to public static (taking the
     * StripeService explicitly instead of $this->stripe) so the Connection/Status
     * preflight reuses the SAME check the engine gates on — the two can't drift.
     * The engine requires a definitive 'active'.
     *
     * @param StripeService $stripe      Service bound to the platform key.
     * @param string        $destination Connected-account id (acct_…).
     */
    public static function resolveTransfersCapability( StripeService $stripe, string $destination ) : string {
        if ( $destination === '' ) {
            return 'unknown';
        }
        $destination = trim( $destination );
        if ( preg_match( '/^acct_[A-Za-z0-9]+$/D', $destination ) !== 1 ) {
            return 'unknown';
        }
        try {
            $account = $stripe->retrieveAccount( $destination );
        } catch ( \Throwable $e ) {
            self::log( 'Could not retrieve destination account to check transfers capability for ' . $destination . ': ' . $e->getMessage() );
            return 'unknown';
        }
        $resolvedId = StripeService::transferDestinationAccountId( $account );
        if ( null === $resolvedId || !hash_equals( $destination, $resolvedId ) ) {
            return 'unknown';
        }
        $caps = $account->capabilities ?? null;
        if ( $caps === null ) {
            return 'unknown';
        }
        // Capabilities may be a StripeObject or an array depending on SDK/shape.
        // PHPStan narrows $caps to StripeObject from the bundled SDK stub, so it
        // flags the is_array() branch as dead and the ['transfers'] offset as
        // always-present — but at runtime an older/different stripe-php (the
        // sc-SDK-COLLISION scenario) can hand back a plain array, so both arms are
        // genuinely reachable. Keep the dual-shape access defensively.
        // @phpstan-ignore-next-line -- defensive: $caps shape (StripeObject|array) is SDK-version-dependent at runtime.
        $transfers = ( is_array( $caps ) ? $caps['transfers'] ?? null : $caps->transfers ?? null );
        if ( $transfers === null || $transfers === '' ) {
            // Capability not present at all → cannot prove it's inactive; don't block.
            return 'unknown';
        }
        return ( $transfers === 'active' ? 'active' : 'inactive' );
    }

    /**
     * Deterministic idempotency key for a transfer reversal, shaped
     * `spp_rev_{order}_{transferId}_{cents}` for legacy callers, or an
     * event/refund-scoped equivalent when a numeric refund id or stable operation
     * id is supplied. Replays of one operation collapse while two distinct
     * equal-amount refunds remain distinct. 3.7.5 (sc-DUP-REFUND).
     *
     * @param int    $orderId    WC/FluentCart order id.
     * @param string $transferId Stripe transfer id (tr_…) being reversed.
     * @param int    $cents      Reversal amount in the currency's minor units.
     */
    private static function reversalIdempotencyKey(
        int $orderId,
        string $transferId,
        int $cents,
        ?int $refundId = null,
        ?string $refundOperationId = null
    ) : string {
        // 3.8.0 (BUG-2): when a WC refund id is known the key is per-refund,
        // per-transfer so two DISTINCT same-amount refunds produce DIFFERENT keys
        // (the 2nd is no longer dropped by Stripe as a replay). A re-fired SAME
        // refund (manual + charge.refunded) keeps the same id → still exactly one
        // reversal. Null preserves the legacy (order, transfer, cents) shape
        // byte-for-byte for callers without either identifier. A stable string
        // discriminator provides the same exactly-once property to integrations
        // that do not have a numeric WooCommerce refund post id.
        if ( $refundId !== null && $refundId > 0 ) {
            return 'spp_rev_' . $orderId . '_r' . $refundId . '_' . $transferId;
        }
        $operationDiscriminator = self::refundOperationDiscriminator( $refundOperationId );
        if ( '' !== $operationDiscriminator ) {
            return 'spp_rev_' . $orderId . '_' . $operationDiscriminator . '_' . $transferId;
        }
        return 'spp_rev_' . $orderId . '_' . $transferId . '_' . $cents;
    }

    /**
     * Public delegate so WooCommerceIntegration::handleRefund (which runs its own
     * reversal loop, not processRefund) composes the IDENTICAL idempotency key,
     * keeping the two WC refund paths byte-for-byte consistent. 3.8.0 (BUG-2).
     */
    public static function reversalKeyPublic(
        int $orderId,
        string $transferId,
        int $cents,
        ?int $refundId = null
    ) : string {
        return self::reversalIdempotencyKey(
            $orderId,
            $transferId,
            $cents,
            $refundId
        );
    }

    /**
     * Hash an integration-owned event/refund identity before it enters a Stripe
     * or debt-ledger idempotency key. The raw provider identifier is never
     * persisted in those keys.
     */
    private static function refundOperationDiscriminator( ?string $refundOperationId ) : string {
        $refundOperationId = ( null === $refundOperationId ? '' : trim( $refundOperationId ) );
        if ( '' === $refundOperationId ) {
            return '';
        }
        return 'o' . substr( hash( 'sha256', $refundOperationId ), 0, 32 );
    }

    /**
     * Shared "record the unreversed amount as debt" handler for a
     * refund reversal that failed with balance_insufficient. Called from BOTH reversal
     * loops (TransferEngine::processRefund and WooCommerceIntegration::handleRefund) so
     * the behaviour is identical regardless of which refund path ran.
     *
     * The full unreversed amount is committed atomically to the local ledger under a
     * deterministic dedup key and deducted from future transfers. We deliberately do
     * not issue a second, partial Stripe reversal here: a provider success followed
     * by a database failure cannot be made atomic across Stripe and MySQL, and a replay
     * could otherwise over-claw the vendor. The original full reversal remains the
     * only provider mutation in this path.
     *
     * @param int $owedCents Amount we intended to reverse for this transfer (minor units).
     * @return int The remainder recorded as debt (minor units); 0 if nothing recorded.
     */
    public static function recordReversalShortfall(
        StripeService $stripe,
        string $destination,
        string $stripeMode,
        string $currency,
        int $owedCents,
        int $orderId,
        string $transferId,
        ?int $refundId,
        ?string $refundOperationId = null
    ) : int {
        $outcome = self::recordReversalShortfallOutcome(
            $stripe,
            $destination,
            $stripeMode,
            $currency,
            $owedCents,
            $orderId,
            $transferId,
            $refundId,
            $refundOperationId
        );
        return (int) $outcome['recorded'];
    }

    /**
     * Success-aware shortfall handling for money callers.
     *
     * @return array{handled:bool,recorded:int} handled is true only when the
     *         available reversal covered the full amount or the remaining debt
     *         was committed/read back under its deterministic dedup key.
     */
    public static function recordReversalShortfallOutcome(
        StripeService $stripe,
        string $destination,
        string $stripeMode,
        string $currency,
        int $owedCents,
        int $orderId,
        string $transferId,
        ?int $refundId,
        ?string $refundOperationId = null
    ) : array {
        if ( !VendorDebtLedger::isEnabled() || $owedCents < 1 || $destination === '' ) {
            return array(
                'handled'  => false,
                'recorded' => 0,
            );
        }
        try {
            $operationDiscriminator = self::refundOperationDiscriminator( $refundOperationId );
            $refundDiscriminator = ( $refundId !== null && $refundId > 0 ? 'r' . $refundId : (( '' !== $operationDiscriminator ? $operationDiscriminator : 'd' )) );
            $dedup = 'debt_rec_' . $orderId . '_' . $refundDiscriminator . '_' . $transferId;
            $ok = VendorDebtLedger::recordShortfall(
                $destination,
                $stripeMode,
                $currency,
                $owedCents,
                $dedup,
                $orderId,
                $transferId,
                $refundId
            );
            if ( $ok ) {
                return array(
                    'handled'  => true,
                    'recorded' => $owedCents,
                );
            }
            return array(
                'handled'  => VendorDebtLedger::hasRecordedEvent( $dedup ),
                'recorded' => 0,
            );
        } catch ( \Throwable $e ) {
            return array(
                'handled'  => false,
                'recorded' => 0,
            );
        }
    }

    /** @return array{created:int,id:int}|null */
    private static function sequentialRefundHistoryKey( $refund ) : ?array {
        if ( !is_object( $refund ) || !method_exists( $refund, 'get_id' ) ) {
            return null;
        }
        $id = (int) $refund->get_id();
        if ( $id <= 0 ) {
            return null;
        }
        $created = 0;
        if ( method_exists( $refund, 'get_date_created' ) ) {
            $date = $refund->get_date_created();
            if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) ) {
                $created = max( 0, (int) $date->getTimestamp() );
            }
        }
        return array(
            'created' => $created,
            'id'      => $id,
        );
    }

    /** Compare stable Woo refund history keys. */
    private static function compareSequentialRefundKeys( array $a, array $b ) : int {
        return ( (int) $a['created'] === (int) $b['created'] ? (int) $a['id'] <=> (int) $b['id'] : (int) $a['created'] <=> (int) $b['created'] );
    }

    /**
     * Convert one Woo refund into exact order-currency minor-unit components.
     *
     * @return array<string,mixed>|null
     */
    private static function sequentialRefundHistoryEntry(
        $refund,
        $order,
        string $currency,
        ?array $preTransfer = null
    ) : ?array {
        if ( !is_object( $refund ) || !method_exists( $refund, 'get_items' ) || !method_exists( $refund, 'get_total' ) || !method_exists( $order, 'get_item' ) ) {
            return null;
        }
        $key = self::sequentialRefundHistoryKey( $refund );
        $grossMinor = CurrencyHelper::toStripeAmount( abs( (float) $refund->get_total() ), $currency );
        $explicitMinor = 0;
        $lines = array();
        if ( null === $key || $grossMinor < 0 ) {
            return null;
        }
        foreach ( $refund->get_items( 'line_item' ) as $refundItem ) {
            $lineId = ( method_exists( $refundItem, 'get_meta' ) ? (int) $refundItem->get_meta( '_refunded_item_id' ) : 0 );
            $original = ( $lineId > 0 ? $order->get_item( $lineId ) : null );
            if ( !$original || !method_exists( $original, 'get_total' ) ) {
                return null;
            }
            $preLine = ( null !== $preTransfer ? $preTransfer['lines'][$lineId] ?? array(
                'principal' => 0.0,
                'tax'       => 0.0,
            ) : array(
                'principal' => 0.0,
                'tax'       => 0.0,
            ) );
            $keep = ( null !== $preTransfer ? (float) $preTransfer['gross_keep'] : 1.0 );
            $originalPrincipal = CurrencyHelper::toStripeAmount( max( 0.0, abs( (float) $original->get_total() ) - (float) $preLine['principal'] ) * $keep, $currency );
            $originalTax = ( method_exists( $original, 'get_total_tax' ) ? CurrencyHelper::toStripeAmount( max( 0.0, abs( (float) $original->get_total_tax() ) - (float) $preLine['tax'] ) * $keep, $currency ) : 0 );
            $refundedPrincipal = CurrencyHelper::toStripeAmount( abs( (float) $refundItem->get_total() ), $currency );
            $refundedTax = ( method_exists( $refundItem, 'get_total_tax' ) ? CurrencyHelper::toStripeAmount( abs( (float) $refundItem->get_total_tax() ), $currency ) : 0 );
            if ( null !== $preTransfer ) {
                // Bases were reduced for refunds deducted before the transfer; a later
                // refund of the rest of the line is the whole remaining base.
                $refundedPrincipal = min( $refundedPrincipal, $originalPrincipal );
                $refundedTax = min( $refundedTax, $originalTax );
            }
            if ( $refundedPrincipal > $originalPrincipal + 1 || $refundedTax > $originalTax + 1 ) {
                return null;
            }
            $refundedPrincipal = min( $refundedPrincipal, $originalPrincipal );
            $refundedTax = min( $refundedTax, $originalTax );
            if ( isset( $lines[$lineId] ) && ((int) $lines[$lineId]['original_principal_minor'] !== $originalPrincipal || (int) $lines[$lineId]['original_tax_minor'] !== $originalTax) ) {
                return null;
            }
            if ( !isset( $lines[$lineId] ) ) {
                $lines[$lineId] = array(
                    'original_principal_minor' => $originalPrincipal,
                    'original_tax_minor'       => $originalTax,
                    'refunded_principal_minor' => 0,
                    'refunded_tax_minor'       => 0,
                );
            }
            $lines[$lineId]['refunded_principal_minor'] += $refundedPrincipal;
            $lines[$lineId]['refunded_tax_minor'] += $refundedTax;
            if ( null !== $preTransfer ) {
                $lines[$lineId]['refunded_principal_minor'] = min( $lines[$lineId]['refunded_principal_minor'], $originalPrincipal );
                $lines[$lineId]['refunded_tax_minor'] = min( $lines[$lineId]['refunded_tax_minor'], $originalTax );
            }
            if ( $lines[$lineId]['refunded_principal_minor'] > $originalPrincipal + 1 || $lines[$lineId]['refunded_tax_minor'] > $originalTax + 1 ) {
                return null;
            }
            $lines[$lineId]['refunded_principal_minor'] = min( $lines[$lineId]['refunded_principal_minor'], $originalPrincipal );
            $lines[$lineId]['refunded_tax_minor'] = min( $lines[$lineId]['refunded_tax_minor'], $originalTax );
            $explicitMinor += $refundedPrincipal + $refundedTax;
        }
        $shippingMinor = ( method_exists( $refund, 'get_shipping_total' ) ? CurrencyHelper::toStripeAmount( abs( (float) $refund->get_shipping_total() ), $currency ) : 0 );
        $shippingTaxMinor = ( method_exists( $refund, 'get_shipping_tax' ) ? CurrencyHelper::toStripeAmount( abs( (float) $refund->get_shipping_tax() ), $currency ) : 0 );
        $explicitMinor += $shippingMinor + $shippingTaxMinor;
        foreach ( $refund->get_items( 'fee' ) as $feeItem ) {
            if ( !is_object( $feeItem ) || !method_exists( $feeItem, 'get_total' ) ) {
                return null;
            }
            $explicitMinor += CurrencyHelper::toStripeAmount( abs( (float) $feeItem->get_total() ), $currency );
            if ( method_exists( $feeItem, 'get_total_tax' ) ) {
                $explicitMinor += CurrencyHelper::toStripeAmount( abs( (float) $feeItem->get_total_tax() ), $currency );
            }
        }
        if ( $explicitMinor > $grossMinor + 1 ) {
            return null;
        }
        $explicitMinor = min( $explicitMinor, $grossMinor );
        $amountOnlyMinor = max( 0, $grossMinor - $explicitMinor );
        return array(
            'key'               => $key,
            'gross_minor'       => $grossMinor,
            'explicit_minor'    => $explicitMinor,
            'amount_only_minor' => $amountOnlyMinor,
            'lines'             => $lines,
        );
    }

    /** @return array<string,mixed>|null */
    private static function applySequentialRefundHistoryEntry( array $state, array $entry, bool $clampToOriginal = false ) : ?array {
        $state['explicit_refund_minor'] += (int) $entry['explicit_minor'];
        $state['amount_only_refund_minor'] += (int) $entry['amount_only_minor'];
        if ( $state['explicit_refund_minor'] + $state['amount_only_refund_minor'] > (int) $state['order_gross_minor'] + 1 ) {
            return null;
        }
        if ( $state['explicit_refund_minor'] + $state['amount_only_refund_minor'] > (int) $state['order_gross_minor'] ) {
            $overflow = $state['explicit_refund_minor'] + $state['amount_only_refund_minor'] - (int) $state['order_gross_minor'];
            $state['amount_only_refund_minor'] = max( 0, $state['amount_only_refund_minor'] - $overflow );
        }
        foreach ( (array) $entry['lines'] as $lineId => $line ) {
            if ( !isset( $state['lines'][$lineId] ) ) {
                $state['lines'][$lineId] = array(
                    'original_principal_minor' => (int) $line['original_principal_minor'],
                    'original_tax_minor'       => (int) $line['original_tax_minor'],
                    'refunded_principal_minor' => 0,
                    'refunded_tax_minor'       => 0,
                );
            }
            $current =& $state['lines'][$lineId];
            if ( (int) $current['original_principal_minor'] !== (int) $line['original_principal_minor'] || (int) $current['original_tax_minor'] !== (int) $line['original_tax_minor'] ) {
                return null;
            }
            $current['refunded_principal_minor'] += (int) $line['refunded_principal_minor'];
            $current['refunded_tax_minor'] += (int) $line['refunded_tax_minor'];
            if ( $clampToOriginal ) {
                // 3.8.5: bases were reduced for refunds deducted before the transfer.
                $current['refunded_principal_minor'] = min( $current['refunded_principal_minor'], $current['original_principal_minor'] );
                $current['refunded_tax_minor'] = min( $current['refunded_tax_minor'], $current['original_tax_minor'] );
            }
            if ( $current['refunded_principal_minor'] > $current['original_principal_minor'] + 1 || $current['refunded_tax_minor'] > $current['original_tax_minor'] + 1 ) {
                return null;
            }
            $current['refunded_principal_minor'] = min( $current['refunded_principal_minor'], $current['original_principal_minor'] );
            $current['refunded_tax_minor'] = min( $current['refunded_tax_minor'], $current['original_tax_minor'] );
            unset($current);
        }
        ksort( $state['lines'], SORT_NUMERIC );
        return $state;
    }

    /**
     * Immutable integer refund history snapshots immediately before and through the
     * current Woo refund, ordered by creation time and refund ID.
     *
     * @return array<string,mixed>|null
     */
    public static function buildSequentialRefundState( $refund, $order ) : ?array {
        if ( !is_object( $order ) || !method_exists( $order, 'get_total' ) || !method_exists( $order, 'get_currency' ) || !method_exists( $order, 'get_refunds' ) ) {
            return null;
        }
        $currency = strtolower( trim( (string) $order->get_currency() ) );
        $currentKey = self::sequentialRefundHistoryKey( $refund );
        $preTransfer = self::preTransferRefundBasisFor( $refund, $order );
        $orderGross = CurrencyHelper::toStripeAmount( max( 0.0, abs( (float) $order->get_total() ) - (( null !== $preTransfer ? $preTransfer['total'] : 0.0 )) ), $currency );
        if ( preg_match( '/^[a-z]{3}$/', $currency ) !== 1 || null === $currentKey || $orderGross < 1 ) {
            return null;
        }
        $refunds = array();
        $refunds[(int) $currentKey['id']] = $refund;
        foreach ( (array) $order->get_refunds() as $candidate ) {
            $key = self::sequentialRefundHistoryKey( $candidate );
            if ( null !== $key && (null === $preTransfer || !in_array( (int) $key['id'], $preTransfer['ids'], true )) ) {
                $refunds[(int) $key['id']] = $candidate;
            }
        }
        $entries = array();
        foreach ( $refunds as $candidate ) {
            $key = self::sequentialRefundHistoryKey( $candidate );
            if ( null === $key || self::compareSequentialRefundKeys( $key, $currentKey ) > 0 ) {
                continue;
            }
            $entry = self::sequentialRefundHistoryEntry(
                $candidate,
                $order,
                $currency,
                $preTransfer
            );
            if ( null === $entry ) {
                return null;
            }
            $entries[] = $entry;
        }
        usort( $entries, static function ( array $a, array $b ) : int {
            return self::compareSequentialRefundKeys( $a['key'], $b['key'] );
        } );
        $empty = array(
            'order_gross_minor'        => $orderGross,
            'explicit_refund_minor'    => 0,
            'amount_only_refund_minor' => 0,
            'lines'                    => array(),
        );
        $before = $empty;
        $through = $empty;
        $foundCurrent = false;
        foreach ( $entries as $entry ) {
            $comparison = self::compareSequentialRefundKeys( $entry['key'], $currentKey );
            if ( $comparison < 0 ) {
                $before = self::applySequentialRefundHistoryEntry( $before, $entry, null !== $preTransfer );
                $through = self::applySequentialRefundHistoryEntry( $through, $entry, null !== $preTransfer );
            } elseif ( $comparison === 0 ) {
                $through = self::applySequentialRefundHistoryEntry( $through, $entry, null !== $preTransfer );
                $foundCurrent = true;
            }
            if ( null === $before || null === $through ) {
                return null;
            }
        }
        if ( !$foundCurrent ) {
            return null;
        }
        return array(
            'version'        => 1,
            'refund_id'      => (int) $currentKey['id'],
            'order_currency' => $currency,
            'history_cutoff' => $currentKey,
            'before'         => $before,
            'through'        => $through,
        );
    }

    /**
     * Sorted, comma-joined ids of the refunds deducted from this order's
     * transfers because they were made before its first successful transfer
     * (WCOrderAdapter::PRETRANSFER_REFUNDS_META); '' when there are none.
     */
    private function preTransferRefundIdsSignature( $orderAdapter ) : string {
        $raw = $orderAdapter->getOrderMeta( '_spp_pretransfer_refund_ids' );
        if ( !is_array( $raw ) ) {
            return '';
        }
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $raw ) ) ) );
        sort( $ids );
        return implode( ',', $ids );
    }

    /**
     * 3.8.5: totals of the WooCommerce refunds made before this order's first
     * transfer (WCOrderAdapter::PRETRANSFER_REFUNDS_META), or null when there are
     * none or when $refund is itself one of them.
     *
     * @return array<string,mixed>|null
     */
    private static function preTransferRefundBasisFor( $refund, $order ) : ?array {
        $adapter = '\\SplitPay\\Integrations\\WooCommerce\\Adapters\\WCOrderAdapter';
        if ( !class_exists( $adapter ) ) {
            return null;
        }
        $ids = $adapter::storedPreTransferRefundIds( $order );
        if ( $ids === array() ) {
            return null;
        }
        $refundId = ( is_object( $refund ) && method_exists( $refund, 'get_id' ) ? (int) $refund->get_id() : 0 );
        if ( in_array( $refundId, $ids, true ) ) {
            return null;
        }
        return $adapter::refundBasis( $order, $ids );
    }

    /**
     * Build the current Woo refund's legacy product/shipping fractions plus exact
     * principal/tax fractions for sequential global transfers. When requested, it
     * also folds every refund currently attached to the order into cumulative exact
     * fractions. The cumulative snapshot lets callers round once to an authoritative
     * target and subtract Stripe's amount_reversed, avoiding repeated-partial-refund
     * over-claw. Returns null for a pure amount-only refund unless cumulative
     * sequential data was requested. 3.8.0 (BUG-1), 3.8.4 (SC-7471).
     *
     * @param object $refund WC_Order_Refund.
     * @param object $order  WC_Order.
     * @return array<string,mixed>|null
     */
    public static function buildLineRefundMap( $refund, $order ) : ?array {
        $map = self::buildLineRefundMapWithSequentialCumulative( $refund, $order, false );
        if ( !is_array( $map ) ) {
            return null;
        }
        // Preserve the exact two-key 3.8.3 public return contract. The richer exact
        // line evidence is exposed only through the additive 3.8.4 method below.
        return array(
            'products' => $map['products'],
            'shipping' => $map['shipping'],
        );
    }

    /**
     * Build a refund map with optional cumulative sequential-refund evidence.
     *
     * Kept separate so buildLineRefundMap() retains its exact 3.8.3 public
     * signature for child overrides and named-argument callers.
     *
     * @since 3.8.4
     */
    public static function buildLineRefundMapWithSequentialCumulative( $refund, $order, bool $includeSequentialCumulative = false ) : ?array {
        if ( !is_object( $refund ) || !is_object( $order ) || !method_exists( $refund, 'get_items' ) || !method_exists( $order, 'get_item' ) ) {
            return null;
        }
        $products = array();
        $lines = array();
        $linePrincipal = array();
        $lineTax = array();
        $sawLineItems = false;
        $lineMapComplete = true;
        $preTransfer = self::preTransferRefundBasisFor( $refund, $order );
        $clampFraction = static function ( float $fraction ) : float {
            return min( 1.0, max( 0.0, $fraction ) );
        };
        foreach ( $refund->get_items( 'line_item' ) as $refundItem ) {
            $sawLineItems = true;
            $origItemId = ( method_exists( $refundItem, 'get_meta' ) ? (int) $refundItem->get_meta( '_refunded_item_id' ) : 0 );
            if ( $origItemId <= 0 ) {
                $lineMapComplete = false;
                continue;
            }
            $origItem = $order->get_item( $origItemId );
            if ( !$origItem || !method_exists( $origItem, 'get_total' ) ) {
                $lineMapComplete = false;
                continue;
            }
            $origPrincipal = abs( (float) $origItem->get_total() );
            $origTax = ( method_exists( $origItem, 'get_total_tax' ) ? abs( (float) $origItem->get_total_tax() ) : 0.0 );
            if ( null !== $preTransfer ) {
                // 3.8.5: measure against what remained when the transfer was made.
                $preLine = $preTransfer['lines'][$origItemId] ?? array(
                    'principal' => 0.0,
                    'tax'       => 0.0,
                );
                $origPrincipal = max( 0.0, $origPrincipal - (float) $preLine['principal'] ) * $preTransfer['gross_keep'];
                $origTax = max( 0.0, $origTax - (float) $preLine['tax'] ) * $preTransfer['gross_keep'];
            }
            $origBase = $origPrincipal + $origTax;
            if ( $origBase <= 0 ) {
                $lineMapComplete = false;
                continue;
            }
            $refPrincipal = abs( (float) $refundItem->get_total() );
            $refTax = ( method_exists( $refundItem, 'get_total_tax' ) ? abs( (float) $refundItem->get_total_tax() ) : 0.0 );
            $refLine = $refPrincipal + $refTax;
            $fraction = $clampFraction( $refLine / $origBase );
            // Exact Woo order-item identity for sequential global contribution
            // refunds. This remains independent when two lines contain the same
            // product/variation.
            $lines[$origItemId] = min( 1.0, ($lines[$origItemId] ?? 0.0) + $fraction );
            if ( $origPrincipal > 0 ) {
                $linePrincipal[$origItemId] = min( 1.0, ($linePrincipal[$origItemId] ?? 0.0) + $clampFraction( $refPrincipal / $origPrincipal ) );
            } elseif ( $refPrincipal > 0 ) {
                $lineMapComplete = false;
            }
            if ( $origTax > 0 ) {
                $lineTax[$origItemId] = min( 1.0, ($lineTax[$origItemId] ?? 0.0) + $clampFraction( $refTax / $origTax ) );
            } elseif ( $refTax > 0 ) {
                $lineMapComplete = false;
            }
            // Resolve the SAME product id older product-level log rows recorded.
            $variationId = ( method_exists( $origItem, 'get_variation_id' ) ? (int) $origItem->get_variation_id() : 0 );
            $productKey = ( $variationId > 0 ? $variationId : (( method_exists( $origItem, 'get_product_id' ) ? (int) $origItem->get_product_id() : 0 )) );
            if ( $productKey > 0 ) {
                $products[$productKey] = min( 1.0, ($products[$productKey] ?? 0.0) + $fraction );
            }
        }
        $shippingFraction = null;
        $orderShipping = ( method_exists( $order, 'get_shipping_total' ) ? abs( (float) $order->get_shipping_total() ) : 0.0 );
        if ( null !== $preTransfer ) {
            $orderShipping = max( 0.0, $orderShipping - $preTransfer['shipping'] ) * $preTransfer['gross_keep'];
        }
        if ( $orderShipping > 0 && method_exists( $refund, 'get_shipping_total' ) ) {
            $refShipping = abs( (float) $refund->get_shipping_total() );
            if ( $refShipping > 0 ) {
                $shippingFraction = min( 1.0, $refShipping / $orderShipping );
            }
        }
        // Pure amount-only refund (no per-line and no shipping entry) → no map →
        // caller keeps the gross-ratio path.
        if ( !$sawLineItems && $shippingFraction === null ) {
            if ( !$includeSequentialCumulative ) {
                return null;
            }
        }
        $sequentialState = ( $includeSequentialCumulative ? self::buildSequentialRefundState( $refund, $order ) : null );
        if ( $includeSequentialCumulative && !is_array( $sequentialState ) ) {
            $lineMapComplete = false;
        }
        return array(
            'products'                => $products,
            'lines'                   => $lines,
            'line_principal'          => $linePrincipal,
            'line_tax'                => $lineTax,
            'sequential_refund_state' => $sequentialState,
            'sequential_cumulative'   => $includeSequentialCumulative,
            'amount_only_current'     => !$sawLineItems && $shippingFraction === null,
            'line_map_complete'       => $lineMapComplete,
            'shipping'                => $shippingFraction,
        );
    }

    /**
     * Reversal amount (minor units) for one transfer-log row under a line-item
     * refund map. Routing is by the row's KIND first, then its product:
     *   • shipping row (transfer_type 3/4 = global, 6/7 = per-product shipping) →
     *     the refund's SHIPPING fraction ($map['shipping']); 0.0 when the refund
     *     carried line items but left shipping untouched ($map['shipping'] === null).
     *   • non-shipping row → ORDERED id first: ordered_product_id>0 AND in the map
     *     → that product's fraction (T-REFUND2 — the map is keyed by the id the
     *     customer ordered, which differs from the RESOLVED product_id for WPML
     *     translations, parent-inherited variable splits, and WCML variations).
     *   • else fall back to product_id (unchanged BUG-1 logic): product_id>0 in the
     *     map → that product's fraction; product_id>0 NOT in the map → 0 (untouched
     *     vendor); non-shipping product_id=0 (global-subtotal / pre-3.8.1 legacy /
     *     column-absent rows) → gross ratio.
     * 3.8.1 (T-REFUND): the KIND check MUST precede the product_id check because
     * 3.8.1 now stamps product_id on per-product shipping rows — without the KIND
     * gate a shipping row would consume its product's fraction (0.0 on a shipping-
     * only refund) and under-reverse. Amount-only refunds ($map === null) never
     * reach here: both callers take the gross-ratio path directly, so grossRatio is
     * a fallback for legacy rows only, never for shipping rows. All fractions are
     * clamped to [0,1] in buildLineRefundMap(), so a reversal can never exceed the
     * transfer amount independently of Stripe's cap. 3.8.0 (BUG-1) / 3.8.1 (T-REFUND).
     *
     * @param array  $tr         Transfer-log row (reads 'transfer_amount', 'transfer_type', 'ordered_product_id', 'product_id').
     * @param array  $map        Output of buildLineRefundMap() (never null on this path).
     * @param float  $grossRatio refund_total / order_total fallback.
     * @param string $currency   Order currency (lower-case ISO).
     */
    public static function lineRefundReversalCents(
        array $tr,
        array $map,
        float $grossRatio,
        string $currency
    ) : int {
        $transferAmount = (float) ($tr['transfer_amount'] ?? 0);
        if ( $transferAmount <= 0 ) {
            return 0;
        }
        $transferType = (int) ($tr['transfer_type'] ?? 0);
        // SC-7471: sequential global rows retain separate signed principal and tax
        // components. Woo can refund those components independently, so apply their
        // respective current-refund fractions. Production Woo paths use the immutable
        // signed prefix-delta plan instead; this pure helper remains the exact current-
        // event calculation for tests and compatible callers. Unattributed tax
        // participates only in amount-only/full refunds, never a merchandise-line refund.
        if ( in_array( $transferType, array(1, 2), true ) && is_string( $tr['sequential_contributions'] ?? null ) && trim( (string) $tr['sequential_contributions'] ) !== '' ) {
            $association = self::verifiedSequentialContributionAssociation( $tr, (int) ($tr['wc_order_id'] ?? 0), $currency );
            if ( null === $association ) {
                throw new DeferredMoneyOperationException('Split Pay cannot safely associate this sequential transfer with the refunded order lines.');
            }
            $principalMap = (array) ($map['line_principal'] ?? $map['lines'] ?? array());
            $taxMap = (array) ($map['line_tax'] ?? $map['lines'] ?? array());
            $target = 0.0;
            foreach ( $association['principal_contributions_minor'] as $lineId => $contribution ) {
                $fraction = min( 1.0, max( 0.0, (float) ($principalMap[$lineId] ?? 0.0) ) );
                $target += (int) $contribution * $fraction;
            }
            foreach ( $association['tax_contributions_minor'] as $lineId => $contribution ) {
                $fraction = min( 1.0, max( 0.0, (float) ($taxMap[$lineId] ?? 0.0) ) );
                $target += (int) $contribution * $fraction;
            }
            return min( (int) $association['reversible_minor'], max( 0, (int) round( $target ) ) );
        }
        // Sequential amount-only maps are non-null solely to carry the cumulative
        // target above. Every non-sequential row keeps the legacy gross-ratio behavior.
        if ( !empty( $map['amount_only_current'] ) ) {
            return CurrencyHelper::toStripeAmount( $transferAmount * $grossRatio, $currency );
        }
        // 3.8.1 (T-REFUND): route shipping rows by the refund's SHIPPING fraction, NOT
        // the product map. transfer_type carries the row's KIND: 6/7 = per-product
        // shipping, 3/4 = global shipping. This gate MUST run before the product_id
        // branch below — per-product shipping rows now carry a product_id, and keying
        // them off the product map would reverse 0.0 on a shipping-only refund (under-
        // reverse) or the goods fraction on a goods-only refund (over-reverse the wrong
        // pool). $map['shipping'] is null when the refund touched line items but not
        // shipping → reverse 0.0. Amount-only refunds never reach this method (callers
        // use the gross-ratio path directly when the map is null), so shipping rows do
        // not fall back to grossRatio here. Legacy shipping rows written before 3.8.1
        // carry product_id=0 but the SAME transfer_type, so they are corrected too.
        if ( in_array( $transferType, array(
            3,
            4,
            6,
            7
        ), true ) ) {
            $shippingFraction = ( isset( $map['shipping'] ) && $map['shipping'] !== null ? (float) $map['shipping'] : 0.0 );
            return CurrencyHelper::toStripeAmount( $transferAmount * $shippingFraction, $currency );
        }
        // 3.8.1 (T-REFUND2): match on the ORDERED id FIRST. buildLineRefundMap() keys
        // its per-product fraction map by the id the customer ordered (the refund's
        // get_variation_id()/get_product_id()). The log row's product_id is the
        // RESOLVED id the split config was read from, which differs from the ordered id
        // for WPML translations, parent-inherited variable splits, and WCML variations —
        // so keying on product_id alone would miss the map and reverse 0.0 (money not
        // clawed back). Re-keying the map by the resolved id cannot fix it either: two
        // variation lines inheriting the SAME parent split log the SAME resolved
        // product_id, so a summed re-key would over-reverse. When the ordered id is
        // present AND in this refund's map, use its fraction.
        $orderedId = (int) ($tr['ordered_product_id'] ?? 0);
        if ( $orderedId > 0 && isset( $map['products'][$orderedId] ) ) {
            return CurrencyHelper::toStripeAmount( $transferAmount * (float) $map['products'][$orderedId], $currency );
        }
        // Fallback (UNCHANGED BUG-1 behavior): rows with no usable ordered id — legacy
        // rows written before T-REFUND2, column-absent installs (ordered_product_id
        // reads 0 via `?? 0`), or an ordered id not in this refund's map. Match on the
        // RESOLVED product_id exactly as before: in-map → its fraction; >0 not-in-map →
        // 0 (untouched vendor); ==0 → gross ratio below. Byte-identical to pre-3.8.1 for
        // every row that carries no ordered id.
        $productId = (int) ($tr['product_id'] ?? 0);
        if ( $productId > 0 ) {
            $fraction = ( isset( $map['products'][$productId] ) ? (float) $map['products'][$productId] : 0.0 );
            return CurrencyHelper::toStripeAmount( $transferAmount * $fraction, $currency );
        }
        // Non-shipping, product_id = 0: global-subtotal and pre-3.8.1 legacy rows that
        // carry no product_id and no shipping KIND keep the gross-ratio reversal. Clamped
        // upstream, so this can neither over-reverse nor claw from the wrong vendor.
        return CurrencyHelper::toStripeAmount( $transferAmount * $grossRatio, $currency );
    }

    /**
     * True when a caught exception is Stripe's `idempotency_key_in_use` (HTTP 409)
     * — a concurrent request is still creating the same object under this key.
     * Accepts a generic Throwable (the engine catches \Exception) and probes the
     * structured Stripe error code, then the message, without hard-depending on a
     * specific Stripe exception subclass.
     *
     * @since 3.7.5
     */
    private static function isIdempotencyKeyInUseError( \Throwable $e ) : bool {
        if ( method_exists( $e, 'getStripeCode' ) ) {
            $code = (string) $e->getStripeCode();
            if ( $code === 'idempotency_key_in_use' ) {
                return true;
            }
        }
        if ( method_exists( $e, 'getError' ) ) {
            $err = $e->getError();
            if ( $err && isset( $err->code ) && (string) $err->code === 'idempotency_key_in_use' ) {
                return true;
            }
        }
        $msg = $e->getMessage();
        return stripos( $msg, 'idempotent' ) !== false && stripos( $msg, 'in-progress' ) !== false;
    }

    /**
     * True for every Stripe idempotency conflict whose provider outcome cannot be
     * classified as a definitive failure. Besides the in-flight 409, Stripe uses
     * `idempotency_error`/IdempotencyException when a key may already name an object
     * created from different parameters. Rotating the key at that point could create
     * a second transfer, so the durable operation must stay pending for reconciliation.
     */
    private static function isIdempotencyConflictError( \Throwable $e ) : bool {
        if ( self::isIdempotencyKeyInUseError( $e ) ) {
            return true;
        }
        $code = ( method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '' );
        if ( $code === 'idempotency_error' ) {
            return true;
        }
        if ( method_exists( $e, 'getError' ) ) {
            $error = $e->getError();
            if ( is_object( $error ) && (string) ($error->code ?? '') === 'idempotency_error' ) {
                return true;
            }
        }
        $className = strtolower( get_class( $e ) );
        if ( strpos( $className, 'idempotencyexception' ) !== false ) {
            return true;
        }
        $message = strtolower( $e->getMessage() );
        return strpos( $message, 'idempotency key' ) !== false && (strpos( $message, 'same parameters' ) !== false || strpos( $message, 'different parameters' ) !== false || strpos( $message, 'already used' ) !== false);
    }

    /** True only for Stripe's explicit source/transfer currency mismatch wording. */
    private static function isExplicitCurrencyMismatchError( string $raw ) : bool {
        if ( stripos( $raw, 'currency' ) === false && stripos( $raw, 'currencies' ) === false ) {
            return false;
        }
        $mentionsSource = stripos( $raw, 'source_transaction' ) !== false || stripos( $raw, 'source transaction' ) !== false || stripos( $raw, 'balance transaction' ) !== false;
        if ( !$mentionsSource || stripos( $raw, 'transfer' ) === false ) {
            return false;
        }
        return (bool) preg_match( '/currenc(?:y|ies).*(?:must (?:be the same|match)|do(?:es)? not match|cannot be|mismatch)/i', $raw );
    }

    /** True only for Stripe's explicit live/test connected-account mismatch wording. */
    private static function isTransferModeMismatchError( string $raw ) : bool {
        $accountIsTest = stripos( $raw, 'exists in test mode' ) !== false;
        $accountIsLive = stripos( $raw, 'exists in live mode' ) !== false;
        $usedTestKey = stripos( $raw, 'a test mode key was used' ) !== false;
        $usedLiveKey = stripos( $raw, 'a live mode key was used' ) !== false;
        return $accountIsTest && $usedLiveKey || $accountIsLive && $usedTestKey;
    }

    private static function humanizeTransferError( string $raw, string $accountId ) : string {
        // 3.8.0: a transfer whose amount can't be drawn from the source charge —
        // "...must not exceed the source amount of $X". TWO distinct causes produce
        // this same Stripe error and they need different guidance, so disambiguate.
        $isSourceLimit = stripos( $raw, 'must not exceed the source amount' ) !== false;
        $isCurrencyMismatch = self::isExplicitCurrencyMismatchError( $raw );
        if ( $isSourceLimit && !$isCurrencyMismatch ) {
            // Unless Stripe explicitly names a currency mismatch, this is exhausted
            // charge headroom. Stripe uses singular, plural and counted descriptions
            // for prior transfers, and sometimes omits that detail entirely.
            return sprintf( 'Split Pay could not pay out this order automatically and will NOT retry it: the original ' . 'charge doesn\'t have enough remaining to cover the transfer to vendor %s. Another payout may ' . 'already have drawn from it (often the marketplace\'s own seller transfer, such as Dokan Stripe ' . 'Express), or this Split Pay amount itself is larger than the charge\'s remaining balance. ' . 'Lower this transfer amount, or raise your platform/admin commission so the whole split fits ' . 'inside the sale, then use the "Retry Split Pay Transfers" order action. (Stripe said: %s)', $accountId, $raw );
        }
        if ( $isCurrencyMismatch ) {
            // Stripe explicitly identified the source/transfer currency mismatch.
            return sprintf( 'Split Pay could not pay out this order automatically and will NOT retry it: Stripe rejected the ' . 'transfer to vendor %s because the payout cannot be drawn from the original charge. The usual ' . 'cause is the order currency differing from your Stripe platform account\'s settlement currency ' . '(for example, a JPY order on a USD platform). Process split-pay orders in your platform\'s ' . 'settlement currency, or pay this vendor manually. (Stripe said: %s)', $accountId, $raw );
        }
        if ( !self::isTransferModeMismatchError( $raw ) ) {
            return $raw;
        }
        $acctMode = ( stripos( $raw, 'exists in test mode' ) !== false ? 'TEST' : (( stripos( $raw, 'exists in live mode' ) !== false ? 'LIVE' : 'a different' )) );
        $keyMode = ( stripos( $raw, 'a live mode key was used' ) !== false ? 'LIVE' : (( stripos( $raw, 'a test mode key was used' ) !== false ? 'TEST' : 'the opposite' )) );
        return sprintf(
            'Stripe live/test mode mismatch — vendor account %s is a %s-mode Connect account, but ' . 'this payment was processed with a %s-mode key, so Stripe refused the transfer. This is a ' . 'configuration issue, not a failed payout: re-onboard this vendor using the %s Stripe Connect ' . 'link (Split Pay → Vendor Onboarding) so the account matches your store\'s mode, then run the ' . '"Retry Split Pay Transfers" order action. (Stripe said: %s)',
            $accountId,
            $acctMode,
            $keyMode,
            $keyMode,
            $raw
        );
    }

    private function recordResult(
        array $result,
        OrderAdapterInterface $orderAdapter,
        int $orderId,
        string $accountId,
        string $chargeId,
        float $amount,
        string $label,
        string $platformAccountId,
        string $integrationSource,
        array &$results,
        array $extraColumns = []
    ) : void {
        // M5 (T-RETRY): a divergence aborted the retry before this sub-transfer's
        // Stripe call — no transfer was created and no money moved. Record the status
        // for the caller's bookkeeping, but write no log row and no per-row note
        // (processTransfersLocked emits ONE consolidated abort note for the batch).
        if ( ($result['status'] ?? '') === 'retry_aborted' ) {
            $results[] = array_merge( $result, [
                'account_id' => $accountId,
                'label'      => $label,
            ] );
            return;
        }
        // 3.7.5 (sc-RETRY-IDEMPOTENCY): a sub-transfer skipped because it already
        // succeeded on a prior run — do NOT write a duplicate log row and do NOT treat
        // it as a failure. It still counts toward the done-flag (see processTransfers).
        if ( ($result['status'] ?? '') === 'already_succeeded' ) {
            if ( !empty( $result['journal_replay_noop'] ) ) {
                $results[] = array_merge( $result, [
                    'account_id' => $accountId,
                    'label'      => $label,
                ] );
                return;
            }
            $note = sprintf( 'Split Pay: %s to %s skipped on retry — already transferred successfully (no duplicate sent).', $label, $accountId );
            self::runBestEffortSideEffect( 'successful transfer order note', static function () use($orderAdapter, $note) : void {
                $orderAdapter->addOrderNote( $note );
            }, 'the provider-deduplicated transfer remains successful; preserving completion' );
            $results[] = array_merge( $result, [
                'account_id' => $accountId,
                'label'      => $label,
            ] );
            return;
        }
        // 3.8.0 (debt ledger): the vendor's entire payout for this order was withheld to
        // recover prior debt — no transfer was created (no log row), but this is NOT a
        // failure: the share is fully resolved and counts toward the done-flag like
        // already_succeeded (see processTransfers).
        if ( ($result['status'] ?? '') === 'debt_fully_applied' ) {
            $writeDebtNote = true;
            $journalOperationId = trim( (string) ($result['journal_operation_id'] ?? '') );
            if ( $journalOperationId !== '' ) {
                $journal = self::readMoneyOperationJournal( $orderAdapter );
                if ( !isset( $journal[$journalOperationId] ) || (string) $journal[$journalOperationId]['state'] !== 'completed' || (string) $journal[$journalOperationId]['terminal_outcome'] !== 'debt' ) {
                    throw new DeferredMoneyOperationException('Split Pay could not verify the durable full-debt transfer outcome.');
                }
                $debtJournalRecord = $journal[$journalOperationId];
                $writeDebtNote = self::claimMoneyJournalSideEffect( $orderAdapter, $debtJournalRecord, 'order_note_done' );
            }
            if ( $writeDebtNote ) {
                self::runBestEffortSideEffect( 'resolved debt-withholding order note', function () use(
                    $orderAdapter,
                    $result,
                    $label,
                    $accountId
                ) : void {
                    $note = sprintf(
                        'Split Pay: %s to %s — entire payout (%s) withheld to recover outstanding debt; nothing sent for this order.',
                        $label,
                        $accountId,
                        $this->formatCents( (int) ($result['recovered'] ?? 0) )
                    );
                    $orderAdapter->addOrderNote( $note );
                }, 'the payout was already durably resolved through debt recovery; preserving completion' );
            }
            $results[] = array_merge( $result, [
                'account_id' => $accountId,
                'label'      => $label,
            ] );
            return;
        }
        if ( $result['status'] === 'success' ) {
            $now = ( function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' ) );
            $journalRecord = null;
            $journalOperationId = trim( (string) ($result['journal_operation_id'] ?? '') );
            if ( $journalOperationId !== '' ) {
                $journal = self::readMoneyOperationJournal( $orderAdapter );
                if ( !isset( $journal[$journalOperationId] ) ) {
                    throw new DeferredMoneyOperationException('Split Pay could not find the durable operation for a proven transfer.');
                }
                $journalRecord = $journal[$journalOperationId];
                if ( !in_array( (string) $journalRecord['state'], array('provider_succeeded', 'completed'), true ) || !hash_equals( (string) $journalRecord['provider_id'], trim( (string) ($result['transfer_id'] ?? '') ) ) ) {
                    throw new DeferredMoneyOperationException('Split Pay found a durable operation that does not match the proven transfer.');
                }
            }
            // 3.8.0: transfer_amount must record the amount Stripe ACTUALLY received
            // (sent_major), not the planned amount — they differ when (a) debt recovery
            // withheld part of the payout, or (b) the P1 ceiling guard truncated the
            // transfer to fit the charge. The transfer log is the source of truth for
            // the retry-dedup multiset (destination|cents) and the refund-reversal
            // basis, so logging the unreduced plan amount would desync both: a clamped
            // or debt-reduced transfer would fail to dedup on a salt-bumped retry (and
            // re-pay) and would over-claw on a later refund. Falls back to $amount only
            // when sent_major is absent; with nothing reduced, sent_major === $amount,
            // so the common path stays byte-identical.
            $loggedAmount = ( isset( $result['sent_major'] ) ? (float) $result['sent_major'] : $amount );
            $recoveredMajor = ( !empty( $result['recovered'] ) ? (float) ($result['recovered_major'] ?? 0) : 0.0 );
            if ( isset( $extraColumns['transfer_tax_value'] ) && '' !== $this->settlementCurrency && '' !== $this->chargeCurrency ) {
                $tax_minor = CurrencyHelper::toStripeAmount( (float) $extraColumns['transfer_tax_value'], $this->chargeCurrency );
                $extraColumns['transfer_tax_value'] = CurrencyHelper::fromStripeAmount( $this->amountInSettlementCurrency( $tax_minor, $this->chargeCurrency ), $this->settlementCurrency );
            }
            // 3.7.3 (sc-7168): the Transfers admin tab filters
            // WHERE stripe_mode = %s and ORDER BY date_created DESC. Prior
            // releases omitted stripe_mode, date_created, and several audit
            // columns here — rows landed with NULL/zero values and were
            // invisible to merchants. We now populate the full row at the
            // boundary; per-call extra columns (transfer_type,
            // transfer_entered_value, item totals, etc.) merge on top.
            $payload = array_merge( [
                'wc_order_id'          => $orderId,
                'transfer_id'          => $result['transfer_id'],
                'transfer_destination' => $accountId,
                'charge_id'            => $chargeId,
                'transfer_amount'      => $loggedAmount,
                'recovered_amount'     => $recoveredMajor,
                'integration_source'   => $integrationSource,
                'source_order_id'      => $orderId,
                'stripe_mode'          => $this->stripeMode,
                'charge_amount'        => $this->chargeAmount,
                'charge_date'          => $this->chargeDate,
                'charge_description'   => $this->chargeDescription,
                'date_created'         => $now,
                'date_modified'        => $now,
            ], $extraColumns );
            $logAlreadyExists = is_array( $journalRecord ) && $this->exactWooJournalTransferLogExists( $journalRecord );
            if ( !$logAlreadyExists ) {
                try {
                    $logResult = $this->logger->logTransfer( $payload );
                } catch ( \Throwable $error ) {
                    throw new DeferredMoneyOperationException('Split Pay transfer succeeded, but its local transfer record remains incomplete; idempotent recovery is required.', 0, $error);
                }
                // TransferLogger's success contract is a positive insert ID. Any falsy
                // value means the durable row was not proven, so completion must wait.
                if ( !$logResult ) {
                    throw new DeferredMoneyOperationException('Split Pay transfer succeeded, but its local transfer record remains incomplete; idempotent recovery is required.');
                }
            }
            if ( is_array( $journalRecord ) && empty( $journalRecord['log_done'] ) ) {
                $journalRecord['log_done'] = 1;
                $journalRecord = self::persistMoneyJournalRecord( $orderAdapter, $journalRecord );
            }
            $writeOrderNote = true;
            if ( is_array( $journalRecord ) ) {
                $writeOrderNote = self::claimMoneyJournalSideEffect( $orderAdapter, $journalRecord, 'order_note_done' );
            }
            if ( $writeOrderNote ) {
                self::runPostTransferSideEffect( 'successful transfer order note', function () use(
                    $orderAdapter,
                    $result,
                    $label,
                    $accountId,
                    $recoveredMajor,
                    $platformAccountId
                ) : void {
                    $note = sprintf(
                        'Split Pay: %s - %s to %s (Transfer ID: %s)',
                        $label,
                        $this->formatCents( $result['amount'] ),
                        $accountId,
                        $result['transfer_id']
                    );
                    if ( $recoveredMajor > 0 ) {
                        $note .= sprintf( ' | %s withheld to recover prior debt', $this->formatCents( (int) ($result['recovered'] ?? 0) ) );
                    }
                    if ( $platformAccountId ) {
                        $note .= ' | Platform: ' . $platformAccountId;
                    }
                    $orderAdapter->addOrderNote( $note );
                } );
            }
            if ( is_array( $journalRecord ) ) {
                $journalRecord['state'] = 'completed';
                $journalRecord = self::persistMoneyJournalRecord( $orderAdapter, $journalRecord );
            }
        } else {
            $note = sprintf(
                'Split Pay: %s to %s FAILED: %s',
                $label,
                $accountId,
                $result['message'] ?? 'Unknown error'
            );
            $orderAdapter->addOrderNote( $note );
        }
        $results[] = array_merge( $result, [
            'account_id' => $accountId,
            'label'      => $label,
        ] );
    }

    /**
     * Append one row to the Transfer Confirmation email breakdown.
     *
     * Called from each recordResult() call site with the category bucket and the
     * template-shaped fields that are in scope there (account id, transfer type,
     * entered %/amount, transferred value, optional per-account tax, product id
     * for product-level rows). The transfer object + status are filled in here
     * from the executeTransfer() result so the templates can render the Stripe
     * dashboard link and flag failed sub-transfers in red — matching the legacy
     * $email_log_* structure built by class-bsd-...::transfer_to_account().
     *
     * A no-op when no batch is in flight (e.g. processRefund), so it is safe to
     * call unconditionally from the transfer loops.
     *
     * @param string               $category One of the emailTransferData buckets.
     * @param array<string,mixed>  $result   executeTransfer() return value.
     * @param array<string,mixed>  $row      Template-shaped fields for this row.
     */
    private function accumulateEmailRow( string $category, array $result, array $row ) : void {
        if ( $this->emailTransferData === null || !isset( $this->emailTransferData[$category] ) ) {
            return;
        }
        // A fee-enabled Woo leg must show the amount that actually moved, not its
        // pre-fee plan. Keep the configured percentage/fixed value untouched; product
        // extras historically expose that value as entered_transfer_value, so give
        // their templates a separate actual transfer_value instead of overwriting it.
        $sentMajor = $result['sent_major'] ?? null;
        $status = (string) ($result['status'] ?? '');
        $hasExecutedAmount = $status === 'success' || $status === 'already_succeeded';
        if ( $this->activeVendorFeeAllocation !== null && $hasExecutedAmount && (is_int( $sentMajor ) || is_float( $sentMajor )) && is_finite( (float) $sentMajor ) && (float) $sentMajor >= 0 ) {
            if ( array_key_exists( 'transfer_value', $row ) ) {
                if ( (string) ($row['transfer_type'] ?? '') !== 'percentage' && array_key_exists( 'transfer_percentage_or_fixed', $row ) ) {
                    $row['entered_transfer_value'] = (float) $row['transfer_percentage_or_fixed'];
                }
                $row['transfer_value'] = (float) $sentMajor;
            } elseif ( array_key_exists( 'entered_transfer_value', $row ) ) {
                $row['transfer_value'] = (float) $sentMajor;
            }
        }
        // The templates read $transfer_detail['transfer']->id to build the Stripe
        // dashboard URL; the engine only returns the id string, so wrap it in a
        // lightweight object. Failed transfers carry no id → the template falls
        // back to '#'.
        $row['transfer'] = (object) [
            'id' => $result['transfer_id'] ?? '',
        ];
        // The templates special-case only the literal 'failed' status (renders
        // "Failed" in red). 3.8.8: decide it from the SAME success list the batch
        // outcome uses (processTransfers: success, already_succeeded,
        // debt_fully_applied). Before, only the literal 'failed' was flagged, so a
        // permanently refused leg ('failed_permanent', e.g. cross-currency) or an
        // aborted one showed its planned amount as if it had been paid.
        $row['status'] = ( self::isPaidTransferStatus( (string) ($result['status'] ?? '') ) ? 'success' : 'failed' );
        $this->emailTransferData[$category][] = $row;
    }

    /**
     * Whether a sub-transfer result means the recipient's share is settled.
     *
     * Mirrors the success test in processTransfers(): a new transfer, one already
     * made on a prior run, or a share fully withheld to clear vendor debt.
     *
     * @since 3.8.8
     */
    private static function isPaidTransferStatus( string $status ) : bool {
        return in_array( $status, array('success', 'already_succeeded', 'debt_fully_applied'), true );
    }

    /**
     * Dispatch the Transfer Confirmation email after a successful batch.
     *
     * Fires `woocommerce_order_transfer_success`, which WC_Transfer_Order_Email
     * listens on (includes/admin/class-wc-transfer-order-email.php). This replaces
     * the legacy direct call at class-bsd-...::transfer_to_account():2762 that the
     * 3.7.0 TransferEngine move (and the 3.8.0 webhook-hijack retirement) left
     * unreachable.
     *
     * Guards, in order:
     *  - WooCommerce-only (the email builds a WC_Order); other integration sources
     *    are filtered out by the caller.
     *  - Honors the merchant's "Transfer Confirmation email" toggle (the
     *    `transfer_email` option on the main settings tab) — same gate the legacy
     *    path used.
     *  - Exactly-once per order via the `_spp_transfer_email_sent` meta, so a
     *    manual/auto retry (which clears is_transfer_process_done) does not re-send.
     *  - WC()->mailer() is touched first so the email class — and therefore its
     *    action listener — is registered before we fire (mirrors VendorAutomation).
     *
     * Wrapped end-to-end so a failure here can NEVER disrupt transfer processing:
     * the money has already moved by the time this runs.
     */
    private function maybeSendTransferConfirmationEmail( OrderAdapterInterface $orderAdapter, int $orderId ) : void {
        try {
            if ( !function_exists( 'get_option' ) || (string) get_option( 'transfer_email', '' ) !== '1' ) {
                return;
            }
            if ( '' !== (string) $orderAdapter->getOrderMeta( '_spp_transfer_email_sent' ) ) {
                return;
            }
            // Dispatch the email DIRECTLY via the mailer — deterministic, exactly as
            // the pre-3.7.0 legacy path did (WC()->mailer()->emails['WC_Transfer_Order_Email']
            // ->trigger()). Relying only on the woocommerce_order_transfer_success ACTION
            // is fragile: WC_Transfer_Order_Email hooks its trigger onto that action in
            // its constructor, but if WC's mailer singleton was already initialized
            // earlier in the request (before SPP registered the email class), the action
            // fires with no listener and nothing sends. get_emails() forces
            // WC_Emails::init() so the email object exists; we then trigger it directly.
            // Verified end-to-end against a real Stripe TEST transfer (order #53).
            $mailer = ( function_exists( 'WC' ) && is_object( WC() ) && method_exists( WC(), 'mailer' ) ? WC()->mailer() : null );
            $emails = ( is_object( $mailer ) && method_exists( $mailer, 'get_emails' ) ? $mailer->get_emails() : [] );
            $email = ( is_array( $emails ) && isset( $emails['WC_Transfer_Order_Email'] ) ? $emails['WC_Transfer_Order_Email'] : null );
            if ( is_object( $email ) && method_exists( $email, 'trigger' ) ) {
                $email->trigger( $orderId, $this->emailTransferData );
            } elseif ( function_exists( 'do_action' ) ) {
                // Email class not registered (replaced/removed) — still expose the event
                // so a custom listener can handle it. Avoids double-send: when the default
                // email IS registered we dispatch it directly above and skip the action.
                do_action( 'woocommerce_order_transfer_success', $orderId, $this->emailTransferData );
            }
            $orderAdapter->setOrderMeta( '_spp_transfer_email_sent', '1' );
        } catch ( \Throwable $e ) {
            self::log( 'Transfer Confirmation email dispatch failed for order ' . $orderId . ': ' . $e->getMessage() );
        }
    }

    private function toStripeTransferAmount(
        float $amount,
        float $tax,
        string $transferTaxes,
        string $currency
    ) : int {
        $total = ( $transferTaxes === '1' ? $amount + $tax : $amount );
        return CurrencyHelper::toStripeAmount( $total, $currency );
    }

    private function precomputeGlobalTotal( array $globalAccounts, float $globalAmount, bool $strict = false ) : float {
        $total = 0.0;
        foreach ( $globalAccounts as $acct ) {
            $type = $acct['bsd_spscwt_type'] ?? 'percentage';
            $value = (float) ($acct['bsd_spscwt_percentage_amount'] ?? 0);
            if ( $strict && $type === 'percentage' ) {
                $value = CurrencyHelper::normalizePercentage( $acct['bsd_spscwt_percentage_amount'] ?? null );
                if ( $value !== null ) {
                    $total += $globalAmount * ($value / 100);
                }
            } elseif ( $type === 'percentage' ) {
                $total += $globalAmount * ($value / 100);
            } elseif ( !$strict || $type === 'amount' ) {
                $total += $value;
            }
        }
        return $total;
    }

    private function precomputeGlobalShippingTotal( array $globalAccounts, float $shippingAmount, bool $strict = false ) : float {
        $total = 0.0;
        foreach ( $globalAccounts as $acct ) {
            $type = $acct['bsd_global_shipping_type'] ?? '';
            $value = (float) ($acct['bsd_global_shipping_percentage_amount'] ?? 0);
            if ( $strict && $type === 'percentage' ) {
                $value = CurrencyHelper::normalizePercentage( $acct['bsd_global_shipping_percentage_amount'] ?? null );
                if ( $value !== null ) {
                    $total += $shippingAmount * ($value / 100);
                }
            } elseif ( $type === 'percentage' ) {
                $total += $shippingAmount * ($value / 100);
            } elseif ( !$strict || $type === 'amount' ) {
                $total += $value;
            }
        }
        return $total;
    }

    private function computeGlobalTax(
        string $transferTaxes,
        string $taxType,
        float $globalTax,
        float $factor,
        float $xferAmt,
        float $storeTotalTransferred,
        int $accountCount
    ) : float {
        if ( $transferTaxes !== '1' || $globalTax <= 0 ) {
            return 0.0;
        }
        if ( $taxType === 'partial' ) {
            return $globalTax * $factor;
        }
        if ( $taxType === 'all' ) {
            if ( $accountCount === 1 ) {
                return $globalTax;
            }
            if ( $storeTotalTransferred > 0 ) {
                $pct = $xferAmt / $storeTotalTransferred * 100;
                return $globalTax / 100 * $pct;
            }
        }
        return 0.0;
    }

    private function computeGlobalTaxFixed(
        string $transferTaxes,
        string $taxType,
        float $globalTax,
        float $fixedAmt,
        float $globalAmount,
        float $storeTotalTransferred,
        int $accountCount
    ) : float {
        if ( $transferTaxes !== '1' || $globalTax <= 0 ) {
            return 0.0;
        }
        if ( $taxType === 'partial' && $globalAmount > 0 ) {
            return $fixedAmt / $globalAmount * $globalTax;
        }
        if ( $taxType === 'all' ) {
            if ( $storeTotalTransferred > 0 ) {
                $pct = $fixedAmt / $storeTotalTransferred * 100;
                return $globalTax / 100 * $pct;
            }
        }
        return 0.0;
    }

    private function computeShippingTax(
        string $transferTaxes,
        string $taxType,
        float $totalShippingTax,
        float $factor,
        float $xferAmt,
        float $storeTotalTransferred,
        int $accountCount
    ) : float {
        if ( $transferTaxes !== '1' || $totalShippingTax <= 0 ) {
            return 0.0;
        }
        if ( $taxType === 'partial' ) {
            return $totalShippingTax * $factor;
        }
        if ( $taxType === 'all' ) {
            if ( $accountCount === 1 ) {
                return $totalShippingTax;
            }
            if ( $storeTotalTransferred > 0 ) {
                $pct = $xferAmt / $storeTotalTransferred * 100;
                return $totalShippingTax / 100 * $pct;
            }
        }
        return 0.0;
    }

    private function computeShippingTaxFixed(
        string $transferTaxes,
        string $taxType,
        float $totalShippingTax,
        float $fixedAmt,
        float $storeTotalTransferred,
        int $accountCount
    ) : float {
        if ( $transferTaxes !== '1' || $totalShippingTax <= 0 ) {
            return 0.0;
        }
        if ( $taxType === 'partial' && $storeTotalTransferred > 0 ) {
            return $fixedAmt / $storeTotalTransferred * $totalShippingTax;
        }
        if ( $taxType === 'all' && $storeTotalTransferred > 0 ) {
            $pct = $fixedAmt / $storeTotalTransferred * 100;
            return $totalShippingTax / 100 * $pct;
        }
        return 0.0;
    }

    private function sumShippingTax( array $allTaxesArray ) : float {
        $total = 0.0;
        foreach ( $allTaxesArray as $tax ) {
            $total += (float) ($tax['tax_ship_total'] ?? 0);
        }
        return $total;
    }

    /**
     * Format an amount (in Stripe's smallest currency unit, e.g. cents) for use
     * in human-readable order notes. Uses the WooCommerce currency formatter
     * when available so non-USD currencies render with the correct symbol; falls
     * back to a plain numeric string otherwise.
     */
    private function formatCents( int $cents, string $currency = '' ) : string {
        // $cents is a Stripe minor-unit integer (e.g. JPY 5000 = ¥5000, KWD 5000 =
        // 5.000 KWD). A hardcoded /100 mis-displayed zero- and three-decimal
        // currencies in the order note; CurrencyHelper applies the real decimals.
        // (Display only — the actual transfer amount is already correct.)
        $currency = trim( $currency );
        if ( '' === $currency ) {
            $currency = ( '' !== $this->settlementCurrency ? $this->settlementCurrency : (( '' !== $this->chargeCurrency ? $this->chargeCurrency : (( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD' )) )) );
        }
        $currency = strtoupper( trim( $currency ) );
        $amount = CurrencyHelper::fromStripeAmount( $cents, $currency );
        $unit = CurrencyHelper::toStripeAmount( 1.0, $currency );
        $decimals = ( 1 === $unit ? 0 : (( 1000 === $unit ? 3 : 2 )) );
        if ( function_exists( 'wc_price' ) && function_exists( 'get_woocommerce_currency' ) ) {
            return wp_strip_all_tags( wc_price( $amount, [
                'currency' => $currency,
                'decimals' => $decimals,
            ] ) );
        }
        return number_format( $amount, $decimals );
    }

    /**
     * T-SKIPLOG (3.8.1): record ONE planned-but-skipped transfer leg for this batch.
     *
     * Appends a human-readable reason to $skippedLegs (consumed once after the passes
     * for the single consolidated order note + honest badge) AND writes the reason to
     * the Split-Pay log channel immediately — so a merchant with WooCommerce logging on
     * sees exactly which legs were dropped, the visibility Thomas's store lacked. Only
     * genuinely-planned legs (a configured split with a positive amount that could not
     * fire) are passed here; zero-amount / phantom shipping legs are never recorded.
     *
     * @since 3.8.1
     */
    private function recordSkippedLeg( int $orderId, string $reason ) : void {
        $this->skippedLegs[] = $reason;
        self::log( sprintf( 'Order %d: planned transfer leg skipped — %s', $orderId, $reason ) );
    }

    private static function log( string $message ) : void {
        $prefixed = 'SplitPay TransferEngine: ' . $message;
        self::safe_wcs_log( $prefixed );
    }

    /**
     * See WooCommerceIntegration::safe_wcs_log() for full rationale.
     *
     * T-LOG (3.8.1): prefer a DEDICATED WooCommerce logger source ('split-pay') so
     * every self::log() line — including the T-SKIPLOG skipped-leg reasons — lands in
     * a Split-Pay-specific log the merchant can open under WooCommerce → Status → Logs,
     * independent of whether WooCommerce-Stripe's own logging is enabled (the gap that
     * left Thomas with nothing to read). Falls back to the existing WC_Stripe_Logger
     * path, then error_log(), so nothing regresses when the WC logging APIs are absent
     * (e.g. unit tests, or a store without WooCommerce loaded).
     *
     * @since 3.7.3
     */
    private static function safe_wcs_log( string $message ) : void {
        if ( function_exists( 'wc_get_logger' ) ) {
            $wc_logger = wc_get_logger();
            if ( is_object( $wc_logger ) ) {
                if ( method_exists( $wc_logger, 'info' ) ) {
                    $wc_logger->info( $message, array(
                        'source' => self::LOG_SOURCE,
                    ) );
                    return;
                }
                if ( method_exists( $wc_logger, 'debug' ) ) {
                    $wc_logger->debug( $message, array(
                        'source' => self::LOG_SOURCE,
                    ) );
                    return;
                }
            }
        }
        if ( class_exists( '\\WC_Stripe_Logger' ) ) {
            if ( method_exists( '\\WC_Stripe_Logger', 'log' ) ) {
                \WC_Stripe_Logger::log( $message );
                return;
            }
            if ( method_exists( '\\WC_Stripe_Logger', 'debug' ) ) {
                \WC_Stripe_Logger::debug( $message );
                return;
            }
        }
        error_log( $message );
    }

}
