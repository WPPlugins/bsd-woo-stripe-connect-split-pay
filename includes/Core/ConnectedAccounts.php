<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ConnectedAccounts {

	/**
	 * Per-request, per-blog/prefix memo of whether the bsd_account_mode column
	 * exists yet (migration-377). A class static keeps the probe shared across
	 * instances while preventing switch_to_blog() from reusing another subsite's
	 * schema verdict. It remains flushable if a migration adds the column within
	 * the same request and for the single-process regression suite.
	 *
	 * @since 3.8.0
	 * @var array<string,bool>
	 */
	private static $modeColumnExists = array();

	/**
	 * Request-local, site-scoped strong Test/Live pair candidates.
	 *
	 * @since 3.8.4
	 * @var array<string,array<string,array<string,bool>>>|null
	 */
	private $explicitModePairs = null;

	/**
	 * Blog/prefix fingerprint for the request-local pair cache above.
	 *
	 * A ConnectedAccounts instance can survive switch_to_blog() in long-running
	 * requests. Never reuse one subsite's financial-identity pairs on another.
	 *
	 * @since 3.8.4
	 * @var string
	 */
	private $explicitModePairsScope = '';

	/** @var int Request-local generation for all explicit pair caches. */
	private static $explicitModePairsGeneration = 0;

	/** @var int Generation represented by this instance's pair cache. */
	private $explicitModePairsGenerationSeen = -1;

	/**
	 * Forget the cached bsd_account_mode column-existence verdict, forcing the
	 * next getAccountMode()/setAccountMode() to re-probe. Call after a runtime
	 * migration adds the column within the same request.
	 *
	 * @since 3.8.0
	 */
	public static function flushModeColumnCache(): void {
		self::$modeColumnExists = array();
	}

	/** Invalidate every ConnectedAccounts pair cache in the current request. */
	public static function flushExplicitModePairCache(): void {
		++self::$explicitModePairsGeneration;
	}

	/**
	 * Read one site-scoped identity option after evicting any pre-lock snapshot.
	 *
	 * @since 3.8.4
	 * @param string $optionName Whitelisted identity option name.
	 * @param mixed  $default    Value when the option does not exist.
	 * @return mixed
	 */
	public static function freshIdentityOption( string $optionName, $default = array() ) {
		$snapshot = self::freshIdentityOptionSnapshot( $optionName );
		return ! empty( $snapshot[1] ) ? $snapshot[0] : $default;
	}

	/** Exact fresh value/existence pair for a whitelisted identity option. */
	public static function freshIdentityOptionSnapshot( string $optionName ): array {
		if ( ! in_array( $optionName, array( 'spp_connect_user_mode_accounts', 'spp_connect_link_minted', 'spp_connect_identity_generation', 'spp_strict_recipient_catalog_modes' ), true ) ) {
			return array( null, false );
		}
		$freshSnapshot = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_fresh_option_snapshot';
		if ( function_exists( $freshSnapshot ) ) {
			$snapshot = $freshSnapshot( $optionName );
			return is_array( $snapshot ) && count( $snapshot ) >= 2
				? array( $snapshot[0], ! empty( $snapshot[1] ) )
				: array( null, false );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $optionName, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		if ( ! function_exists( 'get_option' ) ) {
			return array( null, false );
		}
		$missing = new \stdClass();
		$value   = get_option( $optionName, $missing );
		return $value === $missing ? array( null, false ) : array( $value, true );
	}

	/** Durable site token changed before every connected-identity mutation. */
	public static function identityMutationGeneration(): string {
		$value = self::freshIdentityOption( 'spp_connect_identity_generation', '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Advance the site identity generation before a locked identity write.
	 *
	 * A random token, rather than a reusable integer, makes an empty -> mapped ->
	 * disconnected ABA distinguishable to an onboarding request that was waiting
	 * on Stripe. Failure is fail-closed: callers must not mutate identity state.
	 */
	public static function beginIdentityMutation(): bool {
		$generationRead    = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_read';
		$generationStable  = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_is_stable';
		$generationRefresh = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_product_settings_generation_cache_refresh';
		if ( ! function_exists( 'update_option' )
			|| ! function_exists( $generationRead )
			|| ! function_exists( $generationStable )
			|| ! function_exists( $generationRefresh ) ) {
			return false;
		}

		// Product-recipient writes and identity-pair writes use different advisory
		// locks so legacy databases never have to retain two named locks. Bridge the
		// two critical sections with the product generation: an identity mutation may
		// start only while that generation is stable, and must still see the exact
		// same stable token after publishing its own pre-write generation. An append
		// reserves `writing:` and checks the identity generation on both sides, so
		// either participant wins cleanly and the other fails before changing routing.
		try {
			$generationRefresh();
			$productGeneration = (string) $generationRead();
		} catch ( \Throwable $exception ) {
			return false;
		}
		if ( ! $generationStable( $productGeneration ) ) {
			return false;
		}
		try {
			$generation = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $exception ) {
			return false;
		}
		update_option( 'spp_connect_identity_generation', $generation, false );
		$stored = self::identityMutationGeneration();
		try {
			$generationRefresh();
			$currentProductGeneration = (string) $generationRead();
		} catch ( \Throwable $exception ) {
			return false;
		}
		return $stored !== ''
			&& hash_equals( $generation, $stored )
			&& $generationStable( $currentProductGeneration )
			&& hash_equals( $productGeneration, $currentProductGeneration );
	}

	public function getGlobalAccounts(): array {
		global $wpdb;
		$table = $wpdb->prefix . SPP_CONNECTED_ID_TABLE;

		return $wpdb->get_results(
			"SELECT * FROM {$table} ORDER BY bsd_connected_id ASC",
			ARRAY_A
		) ?: [];
	}

	/**
	 * @since 3.7.5 Optional $mode filter ('test'|'live'). When set, returns
	 *        accounts connected in that Stripe mode plus legacy / undetected
	 *        rows (bsd_account_mode '' or 'unknown'), so a mode switch never
	 *        silently hides accounts before the reconciler tags them. Null
	 *        keeps the original "return all" behaviour.
	 *
	 * @param string|null $mode
	 * @return array
	 */
	public function getStoredAccounts( ?string $mode = null ): array {
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;

		if ( ( $mode === 'test' || $mode === 'live' ) && $this->accountModeColumnExists() ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE bsd_account_mode = %s OR bsd_account_mode IN ('', 'unknown')",
					$mode
				),
				ARRAY_A
			) ?: [];
		}

		return $wpdb->get_results(
			"SELECT * FROM {$table}",
			ARRAY_A
		) ?: [];
	}

	/**
	 * Whether bsd_account_mode exists yet (migration-377). Cached per-request.
	 *
	 * @since 3.7.5
	 */
	private function accountModeColumnExists(): bool {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '0';
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$scope  = $blogId . '|' . $prefix;
		if ( array_key_exists( $scope, self::$modeColumnExists ) ) {
			return self::$modeColumnExists[ $scope ];
		}
		$table  = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		self::$modeColumnExists[ $scope ] = (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM information_schema.COLUMNS
			 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s',
			$table,
			'bsd_account_mode'
		) );
		return self::$modeColumnExists[ $scope ];
	}

	public function getAccountById( string $accountId ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE bsd_account_id = %s", $accountId ),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Deterministic account row for ID-only labels/readers. Live metadata wins,
	 * then Test, while pre-mode schemas fall back to the oldest legacy row.
	 *
	 * @since 3.8.4
	 */
	public function getPreferredAccountById( string $accountId, string $preferredMode = 'live' ): ?array {
		$accountId = trim( $accountId );
		if ( $accountId === '' ) {
			return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		if ( ! $this->accountModeColumnExists() ) {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE bsd_account_id = %s ORDER BY bsd_sat_id ASC LIMIT 1", $accountId ),
				ARRAY_A
			);
			return $row ?: null;
		}
		$preferredMode = $preferredMode === 'test' ? 'test' : 'live';
		$otherMode     = $preferredMode === 'test' ? 'live' : 'test';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE bsd_account_id = %s ORDER BY CASE bsd_account_mode WHEN %s THEN 0 WHEN %s THEN 1 ELSE 2 END, bsd_sat_id ASC LIMIT 1",
				$accountId,
				$preferredMode,
				$otherMode
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Email is display metadata, not a connected-account identity.
	 *
	 * Two unrelated Stripe accounts can legitimately use the same owner email.
	 * Reusing either one from email alone can attach a vendor to somebody else's
	 * account, so onboarding must mint a new account unless it has a strong
	 * vendor/ref-specific mapping.
	 *
	 * @deprecated 3.8.4 Kept only for source compatibility; always returns ''.
	 */
	public function getAccountIdByEmailAndMode( string $email, string $mode ): string {
		return '';
	}

	/**
	 * Return the cached membership for one Stripe account in one mode.
	 *
	 * Stripe can expose the same acct_ id in both Test and Live mode.  The
	 * cache therefore treats (account id, mode) as the identity even though
	 * the legacy table intentionally has no composite unique index.
	 *
	 * @since 3.8.4
	 */
	public function getAccountByIdAndMode( string $accountId, string $mode ): ?array {
		$accountId = trim( $accountId );
		$mode      = strtolower( trim( $mode ) );
		if ( $accountId === '' || ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return null;
		}
		if ( ! $this->accountModeColumnExists() ) {
			return $this->getAccountById( $accountId );
		}

		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE bsd_account_id = %s AND bsd_account_mode = %s ORDER BY bsd_sat_id ASC LIMIT 1",
				$accountId,
				$mode
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Delete one exact account-mode cache membership.
	 *
	 * A pre-migration table cannot express that identity safely, so it is left
	 * unchanged rather than deleting every row for the account id.
	 *
	 * @since 3.8.4
	 */
	public function deleteAccountMembership( string $accountId, string $mode ): bool {
		$accountId = trim( $accountId );
		$mode      = strtolower( trim( $mode ) );
		if (
			$accountId === ''
			|| ! in_array( $mode, array( 'test', 'live' ), true )
			|| ! $this->accountModeColumnExists()
		) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		return false !== $wpdb->delete(
			$table,
			array(
				'bsd_account_id'   => $accountId,
				'bsd_account_mode' => $mode,
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * Prune one mode to an authoritative provider id set.
	 *
	 * Only exact rows for the requested mode are eligible; the same account id's
	 * opposite-mode membership and legacy/unknown rows are never touched.
	 *
	 * @since 3.8.4
	 * @param string[] $keepAccountIds
	 */
	public function pruneModeToAccountIds( string $mode, array $keepAccountIds ): bool {
		$mode = strtolower( trim( $mode ) );
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) || ! $this->accountModeColumnExists() ) {
			return false;
		}

		$keep = array();
		foreach ( $keepAccountIds as $accountId ) {
			$accountId = is_scalar( $accountId ) ? trim( (string) $accountId ) : '';
			if ( $accountId !== '' ) {
				$keep[ $accountId ] = true;
			}
		}

		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		if ( empty( $keep ) ) {
			return false !== $wpdb->delete(
				$table,
				array( 'bsd_account_mode' => $mode ),
				array( '%s' )
			);
		}

		$ids          = array_keys( $keep );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$result       = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE bsd_account_mode = %s AND bsd_account_id NOT IN ({$placeholders})",
				array_merge( array( $mode ), $ids )
			)
		);
		return false !== $result;
	}

	/**
	 * Remove legacy rows whose Stripe mode is still unverified.
	 *
	 * This is intentionally separate from pruneModeToAccountIds(): callers may
	 * invoke it only after BOTH Test and Live provider catalogs were enumerated
	 * completely and every returned account was persisted successfully. At that
	 * point each real account has an exact mode row and any remaining blank /
	 * unknown row is stale cache evidence, not a selectable membership.
	 *
	 * @since 3.8.4
	 */
	public function pruneUnverifiedMemberships(): bool {
		if ( ! $this->accountModeColumnExists() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$result = $wpdb->query(
			"DELETE FROM {$table} WHERE bsd_account_mode IN ('', 'unknown')"
		);
		return false !== $result;
	}

	/**
	 * Insert or refresh one exact account-mode cache membership.
	 *
	 * A legacy unknown row may be promoted.  An existing row for the opposite
	 * mode is never overwritten.
	 *
	 * @since 3.8.4
	 */
	public function upsertAccountMembership( string $accountId, string $mode, ?string $name = null, ?string $email = null ): bool {
		$accountId = trim( $accountId );
		$mode      = strtolower( trim( $mode ) );
		$name      = $name === null ? null : trim( $name );
		$email     = $email === null ? null : trim( $email );
		if ( $accountId === '' || ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;

		// Pre-migration installs retain the historical one-row-per-id behaviour.
		if ( ! $this->accountModeColumnExists() ) {
			$row  = $this->getAccountById( $accountId );
			$data = array();
			if ( $name !== null ) {
				$data['bsd_account_name'] = $name;
			}
			if ( $email !== null ) {
				$data['bsd_account_email'] = $email;
			}
			if ( $row ) {
				return empty( $data ) || false !== $wpdb->update( $table, $data, array( 'bsd_sat_id' => (int) $row['bsd_sat_id'] ) );
			}
			$data['bsd_account_id'] = $accountId;
			return false !== $wpdb->insert( $table, $data );
		}

		$exactRows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE bsd_account_id = %s AND bsd_account_mode = %s ORDER BY bsd_sat_id ASC",
				$accountId,
				$mode
			),
			ARRAY_A
		) ?: array();

		if ( ! empty( $exactRows ) ) {
			$keepId = (int) $exactRows[0]['bsd_sat_id'];
			$data   = array();
			if ( $name !== null ) {
				$data['bsd_account_name'] = $name;
			}
			if ( $email !== null ) {
				$data['bsd_account_email'] = $email;
			}
			$ok = empty( $data ) || false !== $wpdb->update( $table, $data, array( 'bsd_sat_id' => $keepId ) );
			// An authoritative provider refresh can safely collapse historical
			// exact duplicates after refreshing the retained row's metadata.
			if ( $ok && count( $exactRows ) > 1 && ( $name !== null || $email !== null ) ) {
				$ok = false !== $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE bsd_account_id = %s AND bsd_account_mode = %s AND bsd_sat_id <> %d",
						$accountId,
						$mode,
						$keepId
					)
				) && $ok;
			}
			return $ok;
		}

		$legacy = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE bsd_account_id = %s AND bsd_account_mode IN ('', 'unknown') ORDER BY bsd_sat_id ASC LIMIT 1",
				$accountId
			),
			ARRAY_A
		);
		if ( $legacy ) {
			$data = array( 'bsd_account_mode' => $mode );
			if ( $name !== null ) {
				$data['bsd_account_name'] = $name;
			}
			if ( $email !== null ) {
				$data['bsd_account_email'] = $email;
			}
			return false !== $wpdb->update( $table, $data, array( 'bsd_sat_id' => (int) $legacy['bsd_sat_id'] ) );
		}

		$source = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE bsd_account_id = %s ORDER BY CASE bsd_account_mode WHEN 'live' THEN 0 WHEN 'test' THEN 1 WHEN '' THEN 2 ELSE 3 END, bsd_sat_id ASC LIMIT 1",
				$accountId
			),
			ARRAY_A
		);
		if ( $name === null ) {
			$name = (string) ( $source['bsd_account_name'] ?? '' );
		}
		if ( $email === null ) {
			$email = (string) ( $source['bsd_account_email'] ?? '' );
		}

		$inserted = false !== $wpdb->insert(
			$table,
			array(
				'bsd_account_id'    => $accountId,
				'bsd_account_name'  => $name,
				'bsd_account_email' => $email,
				'bsd_account_mode'  => $mode,
			)
		);
		return $inserted && null !== $this->getAccountByIdAndMode( $accountId, $mode );
	}

	/**
	 * Resolve the customer-facing Stripe account name consistently.
	 *
	 * @since 3.8.4
	 * @param mixed $account Stripe account object or array.
	 */
	public static function resolveAccountDisplayName( $account ): string {
		$id = trim( (string) self::accountValue( $account, array( 'id' ) ) );
		$paths = array(
			array( 'settings', 'dashboard', 'display_name' ),
			array( 'business_profile', 'name' ),
			array( 'company', 'name' ),
		);
		$name = '';
		foreach ( $paths as $path ) {
			$value = self::accountValue( $account, $path );
			if ( is_scalar( $value ) && trim( (string) $value ) !== '' ) {
				$name = trim( (string) $value );
				break;
			}
		}
		if ( $name === '' ) {
			$first = self::accountValue( $account, array( 'individual', 'first_name' ) );
			$last  = self::accountValue( $account, array( 'individual', 'last_name' ) );
			$first = is_scalar( $first ) ? trim( (string) $first ) : '';
			$last  = is_scalar( $last ) ? trim( (string) $last ) : '';
			$name  = trim( $first . ' ' . $last );
		}
		if ( $name === '' ) {
			$email = self::accountValue( $account, array( 'email' ) );
			$name  = is_scalar( $email ) ? trim( (string) $email ) : '';
		}
		if ( $name === '' ) {
			$name = $id;
		}

		$resolved = $name;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'spp_connected_account_display_name', $resolved, $account );
			if ( is_scalar( $filtered ) && trim( (string) $filtered ) !== '' ) {
				$resolved = trim( (string) $filtered );
			}
		}
		return $resolved;
	}

	/**
	 * Rejected Stripe onboarding attempts are not connected accounts.
	 *
	 * @since 3.8.4
	 * @param mixed $account Stripe account object or array.
	 */
	public static function isRejectedAccount( $account ): bool {
		$reason = self::accountValue( $account, array( 'requirements', 'disabled_reason' ) );
		return is_scalar( $reason ) && 0 === strpos( strtolower( trim( (string) $reason ) ), 'rejected.' );
	}

	/** @param mixed $value */
	private static function accountValue( $value, array $path ) {
		foreach ( $path as $key ) {
			if ( is_array( $value ) && array_key_exists( $key, $value ) ) {
				$value = $value[ $key ];
			} elseif ( is_object( $value ) && isset( $value->{$key} ) ) {
				$value = $value->{$key};
			} else {
				return '';
			}
		}
		return $value;
	}

	/**
	 * The Stripe mode a connected account was onboarded in, per the
	 * bsd_account_mode cache column (3.7.5). Returns '' when unknown — the
	 * column doesn't exist yet, the account isn't cached, or its mode hasn't
	 * been detected ('' / 'unknown') — so callers treat "unknown" as
	 * "don't block" and preserve pre-3.7.5 behaviour.
	 *
	 * @since 3.7.5
	 * @param string $accountId
	 * @return string 'test'|'live'|''
	 */
	public function getAccountMode( string $accountId ): string {
		$accountId = trim( $accountId );
		if ( $accountId === '' || ! $this->accountModeColumnExists() ) {
			return '';
		}
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$modes = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT bsd_account_mode FROM {$table} WHERE bsd_account_id = %s AND bsd_account_mode IN ('test', 'live')",
			$accountId
		) ) ?: array();
		$modes = array_values( array_unique( array_intersect( $modes, array( 'test', 'live' ) ) ) );
		return count( $modes ) === 1 ? (string) $modes[0] : '';
	}

	/**
	 * Persist a connected account's Stripe mode (3.8.0 self-heal). Called after a
	 * transfer SUCCEEDS in a mode — Stripe's proof the account exists in that mode —
	 * so a stale tag stamped from the sync-time key is corrected. No-op when the
	 * column is missing or $mode isn't test/live.
	 *
	 * @since 3.8.0
	 */
	public function setAccountMode( string $accountId, string $mode ): void {
		$accountId = trim( $accountId );
		if ( $accountId === '' || ! in_array( $mode, array( 'test', 'live' ), true ) || ! $this->accountModeColumnExists() ) {
			return;
		}
		$row = $this->getAccountByIdAndMode( $accountId, $mode );
		if ( $row ) {
			return;
		}
		$this->upsertAccountMembership(
			$accountId,
			$mode,
			null,
			null
		);
	}

	/**
	 * Count connected accounts per Stripe mode (3.8.0 dual-mode UI).
	 *
	 * @since 3.8.0
	 * @return array{live:int,test:int,unknown:int}
	 */
	public function countByMode(): array {
		$out   = array( 'live' => 0, 'test' => 0, 'unknown' => 0 );
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		if ( ! $this->accountModeColumnExists() ) {
			$out['unknown'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			return $out;
		}
		$rows = $wpdb->get_results( "SELECT bsd_account_mode AS m, COUNT(*) AS c FROM {$table} GROUP BY bsd_account_mode", ARRAY_A ) ?: array();
		foreach ( $rows as $r ) {
			$m = in_array( $r['m'], array( 'test', 'live' ), true ) ? $r['m'] : 'unknown';
			$out[ $m ] += (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Group connected accounts by proven vendor identity, collecting each vendor's
	 * per-mode acct_ id. Rows sharing an exact account id are collapsed. Distinct
	 * Test/Live ids are grouped only through an explicit site-local pair; email and
	 * display name remain labels, never identity evidence. Each entry: { key, name,
	 * email, live, test, unknown } where a blank mode slot means it is absent.
	 *
	 * @since 3.8.0
	 * @return array<int,array<string,string>>
	 */
	public function vendorsByMode( ?array $rows = null ): array {
		$byId = array();
		$rows = $rows ?? $this->getStoredAccounts();
		usort( $rows, static function ( array $a, array $b ): int {
			return (int) ( $a['bsd_sat_id'] ?? 0 ) <=> (int) ( $b['bsd_sat_id'] ?? 0 );
		} );
		// $rows lets a caller feed pre-filtered account rows — the Global settings
		// dropdown threads the public spp_get_stored_accounts filter through here
		// (the 3.8.0 dropdown rebuild had orphaned that contract). Null keeps the
		// internal fetch for every other caller.
		foreach ( $rows as $r ) {
			$id = (string) ( $r['bsd_account_id'] ?? '' );
			if ( $id === '' ) {
				continue;
			}
			$name  = (string) ( $r['bsd_account_name'] ?? '' );
			$name  = trim( $name ) === trim( $id ) ? '' : $name;
			$email = (string) ( $r['bsd_account_email'] ?? '' );
			$mode  = (string) ( $r['bsd_account_mode'] ?? '' );
			$mode  = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : 'unknown';
			if ( ! isset( $byId[ $id ] ) ) {
				$byId[ $id ] = array(
					'id' => $id, 'name' => '', 'email' => '', 'live' => '', 'test' => '', 'unknown' => '',
					'live_name' => '', 'live_email' => '', 'test_name' => '', 'test_email' => '',
				);
			}
			if ( $byId[ $id ][ $mode ] === '' ) {
				$byId[ $id ][ $mode ] = $id;
			}
			if ( $mode === 'live' ) {
				if ( $name !== '' && $byId[ $id ]['live_name'] === '' ) {
					$byId[ $id ]['live_name'] = $name;
				}
				if ( $email !== '' && $byId[ $id ]['live_email'] === '' ) {
					$byId[ $id ]['live_email'] = $email;
				}
			} elseif ( $mode === 'test' ) {
				if ( $name !== '' && $byId[ $id ]['test_name'] === '' ) {
					$byId[ $id ]['test_name'] = $name;
				}
				if ( $email !== '' && $byId[ $id ]['test_email'] === '' ) {
					$byId[ $id ]['test_email'] = $email;
				}
			}
			if ( $name !== '' && $byId[ $id ]['name'] === '' ) {
				$byId[ $id ]['name'] = $name;
			}
			if ( $email !== '' && $byId[ $id ]['email'] === '' ) {
				$byId[ $id ]['email'] = $email;
			}
		}

		// An email or display name is not account ownership proof. Cross-mode
		// entities merge only when a site-scoped onboarding record explicitly pairs
		// their exact Test and Live ids. The same acct_ id in both modes was already
		// collapsed above and remains inherently safe.
		$pairs       = $this->explicitModePairMaps();
		$pairedGroup = array();
		foreach ( $pairs['test_to_live'] as $testId => $liveIds ) {
			if ( count( $liveIds ) !== 1 ) {
				continue;
			}
			$liveId = (string) array_key_first( $liveIds );
			if (
				count( $pairs['live_to_test'][ $liveId ] ?? array() ) !== 1
				|| ! isset( $byId[ $testId ], $byId[ $liveId ] )
				|| $byId[ $testId ]['test'] !== $testId
				|| $byId[ $liveId ]['live'] !== $liveId
				|| $byId[ $testId ]['live'] !== ''
				|| $byId[ $liveId ]['test'] !== ''
			) {
				continue;
			}
			$key                    = 'pair:' . $testId . '|' . $liveId;
			$pairedGroup[ $testId ] = $key;
			$pairedGroup[ $liveId ] = $key;
		}

		$by = array();
		foreach ( $byId as $entity ) {
			$name  = $entity['live_name'] !== '' ? $entity['live_name'] : ( $entity['test_name'] !== '' ? $entity['test_name'] : $entity['name'] );
			$email = $entity['live_email'] !== '' ? $entity['live_email'] : ( $entity['test_email'] !== '' ? $entity['test_email'] : $entity['email'] );
			$key   = $pairedGroup[ $entity['id'] ] ?? ( 'account:' . $entity['id'] );
			if ( ! isset( $by[ $key ] ) ) {
				$by[ $key ] = array( 'key' => $key, 'name' => $name, 'email' => $email, 'live' => '', 'test' => '', 'unknown' => '' );
			}
			foreach ( array( 'live', 'test', 'unknown' ) as $mode ) {
				if ( $by[ $key ][ $mode ] === '' && $entity[ $mode ] !== '' ) {
					$by[ $key ][ $mode ] = $entity[ $mode ];
				}
			}
			// A live provider label is authoritative regardless of row order.
			if ( $entity['live'] !== '' ) {
				if ( $name !== '' ) {
					$by[ $key ]['name'] = $name;
				}
				if ( $email !== '' ) {
					$by[ $key ]['email'] = $email;
				}
			}
		}
		return array_values( $by );
	}

	/**
	 * Return the safe account id represented by one grouped vendor in a mode.
	 *
	 * Unknown/legacy rows preserve their historical as-is routing. A vendor that
	 * has only a known opposite-mode id returns an empty string and must be paired
	 * explicitly before it can be introduced as a new setting in this mode.
	 *
	 * @since 3.8.4
	 */
	public static function accountIdForVendorMode( array $vendor, string $mode ): string {
		$mode = strtolower( trim( $mode ) );
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return '';
		}
		$exact = trim( (string) ( $vendor[ $mode ] ?? '' ) );
		if ( $exact !== '' ) {
			return $exact;
		}
		return trim( (string) ( $vendor['unknown'] ?? '' ) );
	}

	/**
	 * Whether a settings save is trying to introduce an account that cannot be
	 * routed safely in the selected mode.
	 *
	 * Existing rows are preserved verbatim for backward compatibility. Unknown or
	 * legacy catalog rows also keep their historical as-is behavior. Only a new
	 * known opposite-mode account or an ambiguously paired account is rejected.
	 *
	 * @since 3.8.4
	 */
	public function isNewUnpairedModeSelection( string $accountId, string $existingId, string $mode ): bool {
		$accountId = trim( $accountId );
		$existingId = trim( $existingId );
		if ( $accountId === '' || ( $existingId !== '' && hash_equals( $existingId, $accountId ) ) ) {
			return false;
		}
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return false;
		}
		$strictCatalog = $this->strictRecipientCatalogRequired( $mode );
		if ( ! $strictCatalog && ! $this->manualPairMarkerClaimsAccount( $accountId ) ) {
			return false;
		}

		// Only an explicit 3.8.4 strict-platform or manual-pair marker opts this
		// selection into fail-closed validation. Unmarked/default saves retain the
		// exact 3.8.3 resolver contract, including legacy email/name remapping.
		$resolved = $this->resolveAccountIdForVendorStrict(
			$accountId,
			$mode,
			$strictCatalog
		);
		return trim( (string) ( $resolved['id'] ?? '' ) ) === ''
			&& in_array( (string) ( $resolved['reason'] ?? '' ), array( 'unpaired_mode', 'ambiguous_pair' ), true );
	}

	/**
	 * Explicitly confirm one exact Test/Live account pair for this site.
	 *
	 * Both exact mode memberships must already exist in this site's catalog. Any
	 * competing strong claim is rejected instead of silently changing identity.
	 * The existing signed-link registry is reused, keeping the relation site-local.
	 *
	 * @since 3.8.4
	 * @return array{success:bool,reason:string}
	 */
	public function confirmModePair( string $testId, string $liveId ): array {
		return $this->withExplicitModePairLock( function () use ( $testId, $liveId ): array {
			return $this->confirmModePairUnlocked( $testId, $liveId );
		} );
	}

	/** Perform confirmModePair() while the site financial-identity lock is held. */
	private function confirmModePairUnlocked( string $testId, string $liveId ): array {
		$testId = trim( $testId );
		$liveId = trim( $liveId );
		if (
			$testId === ''
			|| $liveId === ''
			|| ! $this->accountModeColumnExists()
			|| null === $this->getAccountByIdAndMode( $testId, 'test' )
			|| null === $this->getAccountByIdAndMode( $liveId, 'live' )
		) {
			return array( 'success' => false, 'reason' => 'invalid_membership' );
		}
		if ( $testId === $liveId ) {
			return array( 'success' => true, 'reason' => 'native' );
		}
		if (
			null !== $this->getAccountByIdAndMode( $testId, 'live' )
			|| null !== $this->getAccountByIdAndMode( $liveId, 'test' )
		) {
			// A distinct pair would hide one endpoint's native opposite-mode
			// membership and make the two resolution directions disagree.
			return array( 'success' => false, 'reason' => 'conflict' );
		}

		$pairs = $this->explicitModePairMaps();
		foreach ( array_keys( $pairs['test_to_live'][ $testId ] ?? array() ) as $claimedLiveId ) {
			if ( (string) $claimedLiveId !== $liveId ) {
				return array( 'success' => false, 'reason' => 'conflict' );
			}
		}
		foreach ( array_keys( $pairs['live_to_test'][ $liveId ] ?? array() ) as $claimedTestId ) {
			if ( (string) $claimedTestId !== $testId ) {
				return array( 'success' => false, 'reason' => 'conflict' );
			}
		}

		$registry = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		$registry = is_array( $registry ) ? $registry : array();
		$key          = $testId . '|live';
		$markerKey    = $this->manualPairMarkerKey( $testId, $liveId );
		$pairExists   = isset( $registry[ $key ] ) && trim( (string) $registry[ $key ] ) === $liveId;
		$markerExists = $markerKey !== ''
			&& isset( $registry[ $markerKey ] )
			&& trim( (string) $registry[ $markerKey ] ) === $testId . '|' . $liveId;
		if ( $pairExists && $markerExists ) {
			return array( 'success' => true, 'reason' => 'already_paired' );
		}
		if ( ! function_exists( 'update_option' ) ) {
			return array( 'success' => false, 'reason' => 'persistence_unavailable' );
		}
		$registry[ $key ] = $liveId;
		if ( $markerKey !== '' ) {
			$registry[ $markerKey ] = $testId . '|' . $liveId;
		}
		if ( ! self::beginIdentityMutation() ) {
			return array( 'success' => false, 'reason' => 'persistence_failed' );
		}
		update_option( 'spp_connect_link_minted', $registry, false );
		$stored = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( ! is_array( $stored )
			|| trim( (string) ( $stored[ $key ] ?? '' ) ) !== $liveId
			|| ( $markerKey !== '' && trim( (string) ( $stored[ $markerKey ] ?? '' ) ) !== $testId . '|' . $liveId )
		) {
			return array( 'success' => false, 'reason' => 'persistence_failed' );
		}
		self::flushExplicitModePairCache();
		$this->explicitModePairs      = null;
		$this->explicitModePairsScope = '';
		return array( 'success' => true, 'reason' => 'paired' );
	}

	/**
	 * Remove this site's exact registry confirmation for a Test/Live pair.
	 * Logged-in vendor mappings remain authoritative and are intentionally not
	 * deleted by an administrator removing a signed/manual confirmation.
	 *
	 * @since 3.8.4
	 * @return array{success:bool,reason:string}
	 */
	public function removeModePair( string $testId, string $liveId ): array {
		return $this->withExplicitModePairLock( function () use ( $testId, $liveId ): array {
			return $this->removeModePairUnlocked( $testId, $liveId );
		} );
	}

	/** Perform removeModePair() while the site financial-identity lock is held. */
	private function removeModePairUnlocked( string $testId, string $liveId ): array {
		$testId = trim( $testId );
		$liveId = trim( $liveId );
		if ( $testId === '' || $liveId === '' ) {
			return array( 'success' => false, 'reason' => 'invalid_pair' );
		}
		$registry = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		$registry = is_array( $registry ) ? $registry : array();
		$removed  = false;
		foreach ( $registry as $registryKey => $targetId ) {
			$key       = is_scalar( $registryKey ) ? (string) $registryKey : '';
			$targetId  = is_scalar( $targetId ) ? trim( (string) $targetId ) : '';
			$separator = strrpos( $key, '|' );
			if ( $separator === false ) {
				continue;
			}
			$ref        = trim( substr( $key, 0, $separator ) );
			$targetMode = substr( $key, $separator + 1 );
			$isExact    = ( $targetMode === 'live' && $ref === $testId && $targetId === $liveId )
				|| ( $targetMode === 'test' && $ref === $liveId && $targetId === $testId );
			if ( $isExact ) {
				unset( $registry[ $registryKey ] );
				$removed = true;
			}
		}
		$markerKey = $this->manualPairMarkerKey( $testId, $liveId );
		if ( $markerKey !== ''
			&& isset( $registry[ $markerKey ] )
			&& trim( (string) $registry[ $markerKey ] ) === $testId . '|' . $liveId
		) {
			unset( $registry[ $markerKey ] );
			$removed = true;
		}
		if ( ! $removed ) {
			return array( 'success' => false, 'reason' => 'not_found' );
		}
		if ( ! function_exists( 'update_option' ) ) {
			return array( 'success' => false, 'reason' => 'persistence_unavailable' );
		}
		if ( ! self::beginIdentityMutation() ) {
			return array( 'success' => false, 'reason' => 'persistence_failed' );
		}
		update_option( 'spp_connect_link_minted', $registry, false );
		$stored = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( ! is_array( $stored ) || $stored !== $registry ) {
			return array( 'success' => false, 'reason' => 'persistence_failed' );
		}
		self::flushExplicitModePairCache();
		$this->explicitModePairs      = null;
		$this->explicitModePairsScope = '';
		return array( 'success' => true, 'reason' => 'unpaired' );
	}

	/**
	 * Serialize one short site-local pair-state mutation.
	 *
	 * The admin settings layer owns the request-reentrant advisory lock. Offline
	 * and legacy bootstraps that do not load those helpers retain the previous
	 * local behavior; a production lock contention fails closed before any write.
	 *
	 * @since 3.8.4
	 * @param callable():array{success:bool,reason:string} $callback
	 * @return array{success:bool,reason:string}
	 */
	private function withExplicitModePairLock( callable $callback ): array {
		$acquire = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_acquire';
		$release = '\\BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\spp_platform_state_lock_release';
		if ( ! function_exists( $acquire ) || ! function_exists( $release ) ) {
			self::flushExplicitModePairCache();
			$this->explicitModePairs      = null;
			$this->explicitModePairsScope = '';
			return $callback();
		}
		if ( ! $acquire() ) {
			return array( 'success' => false, 'reason' => 'lock_unavailable' );
		}
		try {
			// Another request may have changed either identity option while this
			// request waited. Discard every request-local pair graph before checking
			// conflicts or performing the locked read/modify/write.
			self::flushExplicitModePairCache();
			$this->explicitModePairs      = null;
			$this->explicitModePairsScope = '';
			return $callback();
		} finally {
			$release();
		}
	}

	/**
	 * Exact Test/Live pairs represented in this site's signed/manual registry.
	 * Stale entries remain visible so an administrator can remove them safely.
	 *
	 * @since 3.8.4
	 * @return array<int,array{test:string,live:string}>
	 */
	public function registeredModePairs(): array {
		$registry = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( ! is_array( $registry ) ) {
			return array();
		}
		$out = array();
		foreach ( $registry as $registryKey => $targetId ) {
			$key       = is_scalar( $registryKey ) ? (string) $registryKey : '';
			$targetId  = is_scalar( $targetId ) ? trim( (string) $targetId ) : '';
			$separator = strrpos( $key, '|' );
			if ( $separator === false || $targetId === '' ) {
				continue;
			}
			$ref        = trim( substr( $key, 0, $separator ) );
			$targetMode = substr( $key, $separator + 1 );
			$testId     = $targetMode === 'test' ? $targetId : ( $targetMode === 'live' ? $ref : '' );
			$liveId     = $targetMode === 'test' ? $ref : ( $targetMode === 'live' ? $targetId : '' );
			if ( $testId === '' || $liveId === '' ) {
				continue;
			}
			$out[ $testId . '|' . $liveId ] = array( 'test' => $testId, 'live' => $liveId );
		}
		return array_values( $out );
	}

	/**
	 * Strong site-local account pairs minted by Split Pay onboarding.
	 *
	 * The per-site option is authoritative on multisite. Legacy unscoped user
	 * meta is imported as read-only evidence only on single-site, where a user
	 * cannot accidentally point at another subsite's Stripe platform.
	 *
	 * @since 3.8.4
	 * @return array{test_to_live:array<string,array<string,bool>>,live_to_test:array<string,array<string,bool>>}
	 */
	private function explicitModePairMaps(): array {
		global $wpdb;
		$blogId = function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '0';
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$scope  = $blogId . '|' . $prefix;
		if (
			is_array( $this->explicitModePairs )
			&& $this->explicitModePairsScope === $scope
			&& $this->explicitModePairsGenerationSeen === self::$explicitModePairsGeneration
		) {
			return $this->explicitModePairs;
		}

		$maps = array( 'test_to_live' => array(), 'live_to_test' => array() );
		$add  = static function ( string $testId, string $liveId ) use ( &$maps ): void {
			$testId = trim( $testId );
			$liveId = trim( $liveId );
			if ( $testId === '' || $liveId === '' ) {
				return;
			}
			$maps['test_to_live'][ $testId ][ $liveId ] = true;
			$maps['live_to_test'][ $liveId ][ $testId ] = true;
		};

		$sitePairs = self::freshIdentityOption( 'spp_connect_user_mode_accounts', array() );
		if ( is_array( $sitePairs ) ) {
			foreach ( $sitePairs as $userPair ) {
				if ( is_array( $userPair ) ) {
					$add( (string) ( $userPair['test'] ?? '' ), (string) ( $userPair['live'] ?? '' ) );
				}
			}
		}

		$registry = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( is_array( $registry ) ) {
			foreach ( $registry as $registryKey => $targetId ) {
				$registryKey = is_scalar( $registryKey ) ? (string) $registryKey : '';
				$targetId    = is_scalar( $targetId ) ? trim( (string) $targetId ) : '';
				$separator   = strrpos( $registryKey, '|' );
				if ( $separator === false || $targetId === '' ) {
					continue;
				}
				$ref        = trim( substr( $registryKey, 0, $separator ) );
				$targetMode = substr( $registryKey, $separator + 1 );
				if ( $targetMode === 'test' ) {
					$add( $targetId, $ref );
				} elseif ( $targetMode === 'live' ) {
					$add( $ref, $targetId );
				}
			}
		}

		$isMultisite = function_exists( 'is_multisite' ) && is_multisite();
		if ( ! $isMultisite ) {
			if ( is_object( $wpdb ) && ! empty( $wpdb->usermeta ) ) {
				$rows = $wpdb->get_results(
					"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ('spp_connect_acct_test', 'spp_connect_acct_live') AND meta_value <> ''",
					ARRAY_A
				) ?: array();
				$byUser = array();
				foreach ( $rows as $row ) {
					$key = (string) ( $row['meta_key'] ?? '' );
					$id  = trim( (string) ( $row['meta_value'] ?? '' ) );
					if ( $id === '' || ! in_array( $key, array( 'spp_connect_acct_test', 'spp_connect_acct_live' ), true ) ) {
						continue;
					}
					$mode = $key === 'spp_connect_acct_test' ? 'test' : 'live';
					$byUser[ (string) ( $row['user_id'] ?? '' ) ][ $mode ][ $id ] = true;
				}
				foreach ( $byUser as $userPair ) {
					if ( count( $userPair['test'] ?? array() ) === 1 && count( $userPair['live'] ?? array() ) === 1 ) {
						$add(
							(string) array_key_first( $userPair['test'] ),
							(string) array_key_first( $userPair['live'] )
						);
					}
				}
			}
		}

		$this->explicitModePairs               = $maps;
		$this->explicitModePairsScope          = $scope;
		$this->explicitModePairsGenerationSeen = self::$explicitModePairsGeneration;
		return $maps;
	}

	/**
	 * Resolve a stored connected-account id to the id to actually transfer to for a
	 * given charge mode (3.8.0). A Global Transfer Settings row stores ONE mode-specific
	 * `acct_…`; this maps it only through a site-scoped onboarding record that explicitly
	 * pairs the vendor's Test and Live account ids.
	 *
	 * Existing installs retain the exact 3.8.3 email → name → stored-as-is
	 * behavior unless the site manually confirms a versioned exact pair or marks
	 * this mode as a completed strict platform replacement. Those explicit new
	 * states use the fail-closed pair resolver introduced in 3.8.4. WCFM's own
	 * opt-in remains isolated to its resolver and cannot affect unrelated routes.
	 *
	 * @since 3.8.0
	 * @return array{id:string,business:string,reason:string}
	 */
	public function resolveAccountIdForVendor( string $storedId, string $mode ): array {
		$storedId = trim( $storedId );
		$asis     = array( 'id' => $storedId, 'business' => '', 'reason' => 'asis' );
		if ( $storedId === '' || ! in_array( $mode, array( 'test', 'live' ), true ) ) {
			return $asis;
		}

		$strictCatalog = $this->strictRecipientCatalogRequired( $mode );
		$strictOptIn   = $strictCatalog
			|| $this->manualPairMarkerClaimsAccount( $storedId );
		if ( ! $strictOptIn ) {
			return $this->resolveAccountIdForVendorLegacy( $storedId, $mode );
		}

		return $this->resolveAccountIdForVendorStrict( $storedId, $mode, $strictCatalog );
	}

	/** Exact 3.8.3 resolver retained as the default upgrade path. */
	private function resolveAccountIdForVendorLegacy( string $storedId, string $mode ): array {
		$asis = array( 'id' => $storedId, 'business' => '', 'reason' => 'asis' );
		if ( ! $this->accountModeColumnExists() ) {
			return $asis;
		}
		global $wpdb;
		$table = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT bsd_account_email, bsd_account_name, bsd_account_mode FROM {$table} WHERE bsd_account_id = %s",
				$storedId
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return $asis;
		}
		$email = (string) ( $row['bsd_account_email'] ?? '' );
		$name  = (string) ( $row['bsd_account_name'] ?? '' );
		$biz   = $email !== '' ? $email : $name;
		if ( (string) ( $row['bsd_account_mode'] ?? '' ) === $mode ) {
			return array( 'id' => $storedId, 'business' => $biz, 'reason' => 'native' );
		}
		$matchId = '';
		if ( $email !== '' ) {
			$matchId = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT bsd_account_id FROM {$table} WHERE bsd_account_email = %s AND bsd_account_mode = %s LIMIT 1",
					$email,
					$mode
				)
			);
		}
		if ( $matchId === '' && $name !== '' ) {
			$matchId = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT bsd_account_id FROM {$table} WHERE bsd_account_name = %s AND bsd_account_mode = %s LIMIT 1",
					$name,
					$mode
				)
			);
		}
		if ( $matchId !== '' ) {
			return array( 'id' => $matchId, 'business' => $biz, 'reason' => 'resolved' );
		}
		return array( 'id' => $storedId, 'business' => $biz, 'reason' => 'asis_no_mode_match' );
	}

	/** Fail-closed resolver for an explicit 3.8.4 identity/pair opt-in. */
	private function resolveAccountIdForVendorStrict( string $storedId, string $mode, bool $strictCatalog ): array {
		$asis = array( 'id' => $storedId, 'business' => '', 'reason' => 'asis' );
		if ( ! $this->accountModeColumnExists() ) {
			return $strictCatalog
				? array( 'id' => '', 'business' => '', 'reason' => 'strict_catalog_unavailable' )
				: array( 'id' => '', 'business' => '', 'reason' => 'unpaired_mode' );
		}
		global $wpdb;
		$table      = $wpdb->prefix . SPP_STRP_ACCNT_TABLE;
		$sourceRows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE bsd_account_id = %s ORDER BY bsd_sat_id ASC", $storedId ),
			ARRAY_A
		) ?: array();
		$business        = '';
		$hasLegacyOnly   = true;
		$hasNativeTarget = false;
		foreach ( $sourceRows as $row ) {
			$rowMode = strtolower( trim( (string) ( $row['bsd_account_mode'] ?? '' ) ) );
			$email   = trim( (string) ( $row['bsd_account_email'] ?? '' ) );
			$name    = trim( (string) ( $row['bsd_account_name'] ?? '' ) );
			if ( $business === '' ) {
				$business = $email !== '' ? $email : $name;
			}
			if ( $rowMode === $mode ) {
				$hasNativeTarget = true;
			}
			if ( $rowMode === 'test' || $rowMode === 'live' ) {
				$hasLegacyOnly = false;
			}
		}

		// A compatibility return must not hide a malformed explicit relation.
		// Restrict the check to pairs containing this exact id so an unrelated
		// stale registry entry cannot block legacy or pre-sync accounts.
		$pairs = $this->explicitModePairMaps();
		if ( $this->hasNativeMembershipConflictForExplicitPair( $storedId, $pairs ) ) {
			return array( 'id' => '', 'business' => $business, 'reason' => 'ambiguous_pair' );
		}
		if ( empty( $sourceRows ) ) {
			return $strictCatalog
				? array( 'id' => '', 'business' => '', 'reason' => 'strict_catalog_miss' )
				: $asis; // pre-platform-switch compatibility for unknown / pre-sync ids
		}
		if ( $hasLegacyOnly ) {
			if ( $strictCatalog ) {
				return array( 'id' => '', 'business' => $business, 'reason' => 'strict_catalog_miss' );
			}
			return array( 'id' => $storedId, 'business' => $business, 'reason' => 'asis_legacy' );
		}
		if ( $hasNativeTarget ) {
			return array( 'id' => $storedId, 'business' => $business, 'reason' => 'native' );
		}

		$sourceMode = $mode === 'test' ? 'live' : 'test';
		$candidates = $mode === 'test'
			? ( $pairs['live_to_test'][ $storedId ] ?? array() )
			: ( $pairs['test_to_live'][ $storedId ] ?? array() );
		if ( count( $candidates ) !== 1 ) {
			return array(
				'id'       => '',
				'business' => $business,
				'reason'   => count( $candidates ) > 1 ? 'ambiguous_pair' : 'unpaired_mode',
			);
		}

		$targetId = (string) array_key_first( $candidates );
		$reverse  = $mode === 'test'
			? ( $pairs['test_to_live'][ $targetId ] ?? array() )
			: ( $pairs['live_to_test'][ $targetId ] ?? array() );
		if (
			count( $reverse ) !== 1
			|| ! isset( $reverse[ $storedId ] )
			|| null === $this->getAccountByIdAndMode( $storedId, $sourceMode )
			|| null === $this->getAccountByIdAndMode( $targetId, $mode )
		) {
			return array( 'id' => '', 'business' => $business, 'reason' => 'ambiguous_pair' );
		}

		return array( 'id' => $targetId, 'business' => $business, 'reason' => 'resolved' );
	}

	/** Deterministic marker ignored by 3.8.3 and by the legacy pair-key parser. */
	private function manualPairMarkerKey( string $testId, string $liveId ): string {
		if ( ! self::isCanonicalStripeAccountId( $testId ) || ! self::isCanonicalStripeAccountId( $liveId ) ) {
			return '';
		}
		return 'manual_pair_v1:' . hash( 'sha256', $testId . '|' . $liveId );
	}

	/** Whether one exact, versioned manual marker opts this account into strict pairing. */
	private function manualPairMarkerClaimsAccount( string $accountId ): bool {
		if ( ! self::isCanonicalStripeAccountId( $accountId ) ) {
			return false;
		}
		$registry = self::freshIdentityOption( 'spp_connect_link_minted', array() );
		if ( ! is_array( $registry ) ) {
			return false;
		}
		foreach ( $registry as $markerKey => $pairValue ) {
			$markerKey = is_scalar( $markerKey ) ? (string) $markerKey : '';
			$pairValue = is_scalar( $pairValue ) ? trim( (string) $pairValue ) : '';
			if ( strpos( $markerKey, 'manual_pair_v1:' ) !== 0 || substr_count( $pairValue, '|' ) !== 1 ) {
				continue;
			}
			list( $testId, $liveId ) = explode( '|', $pairValue, 2 );
			$expectedKey = $this->manualPairMarkerKey( $testId, $liveId );
			if ( $expectedKey === ''
				|| ! hash_equals( $expectedKey, $markerKey )
				|| trim( (string) ( $registry[ $testId . '|live' ] ?? '' ) ) !== $liveId
			) {
				continue;
			}
			if ( hash_equals( $testId, $accountId ) || hash_equals( $liveId, $accountId ) ) {
				return true;
			}
		}
		return false;
	}

	private static function isCanonicalStripeAccountId( string $accountId ): bool {
		return preg_match( '/^acct_[A-Za-z0-9]+$/', $accountId ) === 1;
	}

	/** Whether a proven cross-platform key replacement disabled legacy pass-through. */
	public function strictRecipientCatalogRequired( string $mode ): bool {
		$snapshot = self::freshIdentityOptionSnapshot( 'spp_strict_recipient_catalog_modes' );
		if ( empty( $snapshot[1] ) ) {
			return false;
		}
		$value = $snapshot[0];
		if ( ! is_array( $value ) ) {
			return true;
		}
		if ( ! array_key_exists( $mode, $value ) ) {
			return false;
		}
		// The marker is written only after exact platform validation. If storage is
		// later malformed, retain the safer strict behavior instead of restoring the
		// legacy unknown-ID pass-through.
		return true;
	}

	/** Whether this exact recipient/mode explicitly adopted 3.8.4 remapping. */
	public function recipientResolutionExplicitlyOptedIn( string $accountId, string $mode ): bool {
		$accountId = trim( $accountId );
		return $this->strictRecipientCatalogRequired( $mode )
			|| ( $accountId !== '' && $this->manualPairMarkerClaimsAccount( $accountId ) );
	}

	/**
	 * Whether an explicit distinct pair collides with a native opposite-mode row.
	 *
	 * A_test -> B_live is invalid when A is also natively Live or B is also
	 * natively Test. Either shape makes one direction substitute an account while
	 * the reverse direction appears native. Every endpoint of that malformed claim
	 * therefore fails closed until the relation is removed or corrected.
	 *
	 * @since 3.8.4
	 * @param array{test_to_live:array<string,array<string,bool>>,live_to_test:array<string,array<string,bool>>} $pairs
	 */
	private function hasNativeMembershipConflictForExplicitPair( string $accountId, array $pairs ): bool {
		foreach ( $pairs['test_to_live'] ?? array() as $testId => $liveIds ) {
			$testId = (string) $testId;
			foreach ( array_keys( is_array( $liveIds ) ? $liveIds : array() ) as $liveId ) {
				$liveId = (string) $liveId;
				if ( $testId === $liveId || ( $accountId !== $testId && $accountId !== $liveId ) ) {
					continue;
				}
				if (
					null !== $this->getAccountByIdAndMode( $testId, 'live' )
					|| null !== $this->getAccountByIdAndMode( $liveId, 'test' )
				) {
					return true;
				}
			}
		}
		return false;
	}

	public function getProductCountByIntegration( string $postType = 'product' ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT p.ID )
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				WHERE p.post_type = %s
				AND pm.meta_key = '_bsd_spscwt_product_connected_account'
				AND pm.meta_value != ''",
				$postType
			)
		);
	}
}
