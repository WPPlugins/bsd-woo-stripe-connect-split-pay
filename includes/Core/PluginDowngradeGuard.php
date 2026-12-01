<?php

namespace SplitPay\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Prevent an active 3.8.4+ install from being replaced by an older package.
 */
final class PluginDowngradeGuard {
	private const MINIMUM_SAFE_VERSION = '3.8.4';
	private const MAIN_FILE = 'bsd-split-pay-stripe-connect-woo.php';
	private const PLUGIN_NAMES = array(
		'Split Pay for Stripe Connect',
		'Split Pay for Stripe Connect (PRO)',
	);
	private const BLOCK_ERROR_CODES = array(
		'spp_unsafe_downgrade_blocked',
		'spp_update_candidate_unverifiable',
	);
	private static $entrypoints = array();
	private static $hooksRegistered = false;
	private static $activationState = null;
	private static $blockedTempRestores = array();
	private static $tempRestoreNeutralizerRegistered = false;

	/** Register this loaded package and the three shared lifecycle hooks. */
	public static function register( string $mainPath ): void {
		if ( self::MAIN_FILE !== basename( $mainPath ) ) {
			return;
		}

		$plugin = plugin_basename( $mainPath );
		if ( self::MAIN_FILE !== basename( $plugin ) || '.' === dirname( $plugin ) ) {
			return;
		}

		self::$entrypoints[ $plugin ] = $mainPath;
		if ( self::$hooksRegistered ) {
			return;
		}
		self::$hooksRegistered = true;

		add_filter( 'upgrader_pre_install', array( self::class, 'captureAndValidateAdvertisedVersion' ), 5, 2 );
		add_filter( 'upgrader_source_selection', array( self::class, 'validateCandidate' ), PHP_INT_MAX, 4 );
		add_filter( 'upgrader_install_package_result', array( self::class, 'restoreActivationState' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Capture exact activation state before Plugin_Upgrader may deactivate it.
	 *
	 * @param bool|\WP_Error $response  Pre-install response.
	 * @param array          $hookExtra Upgrade context.
	 * @return bool|\WP_Error
	 */
	public static function captureAndValidateAdvertisedVersion( $response, $hookExtra ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$plugin = self::hookPlugin( $hookExtra );
		if ( '' === $plugin ) {
			return $response;
		}

		$siteSnapshot = get_option( 'active_plugins', array() );
		$networkSnapshot = is_multisite()
			? get_site_option( 'active_sitewide_plugins', array() )
			: array();
		$siteActive = is_array( $siteSnapshot ) && in_array( $plugin, $siteSnapshot, true );
		$networkActive = is_array( $networkSnapshot ) && array_key_exists( $plugin, $networkSnapshot );
		$identity = ( $siteActive || $networkActive ) ? self::installedIdentity( $plugin ) : null;

		if ( null === $identity ) {
			return $response;
		}

		self::$activationState = array(
			'plugin'           => $plugin,
			'entrypoint'       => $identity['entrypoint'],
			'plugin_name'      => $identity['name'],
			'site_snapshot'    => $siteSnapshot,
			'network_snapshot' => $networkSnapshot,
			'site_active'      => $siteActive,
			'network_active'   => $networkActive,
			'source_blocked'   => false,
			'advertised_block' => null,
		);

		$version = self::advertisedVersion( $plugin );
		if ( self::isValidVersion( $version )
			&& version_compare( $version, self::MINIMUM_SAFE_VERSION, '<' ) ) {
			$error = self::downgradeError( $version );
			if ( is_wp_error( self::removeStaleTempBackup( $hookExtra ) ) ) {
				self::$activationState['advertised_block'] = $error;
				return $response;
			}
			return $error;
		}

		return $response;
	}

	/**
	 * Validate the unpacked candidate before WordPress clears the destination.
	 *
	 * @param string|\WP_Error $source       Candidate source selected by WordPress.
	 * @param string           $remoteSource Unused original unpack directory.
	 * @param \WP_Upgrader     $upgrader     Current upgrader instance.
	 * @param array            $hookExtra    Upgrade context.
	 * @return string|\WP_Error
	 */
	public static function validateCandidate( $source, $remoteSource, $upgrader, $hookExtra ) {
		unset( $remoteSource );

		if ( ! self::matchesCapturedOperation( $hookExtra ) ) {
			return $source;
		}
		if ( is_wp_error( $source ) ) {
			return self::markSourceBlocked( $source, $hookExtra, $upgrader );
		}
		if ( is_wp_error( self::$activationState['advertised_block'] ) ) {
			return self::markSourceBlocked( self::$activationState['advertised_block'], $hookExtra, $upgrader );
		}

		global $wp_filesystem;

		if ( ! is_string( $source )
			|| ! is_object( $wp_filesystem )
			|| ! method_exists( $wp_filesystem, 'is_file' )
			|| ! method_exists( $wp_filesystem, 'get_contents' ) ) {
			return self::markSourceBlocked( self::invalidCandidateError(), $hookExtra, $upgrader );
		}

		$mainFile = trailingslashit( $source ) . self::MAIN_FILE;
		if ( ! $wp_filesystem->is_file( $mainFile ) ) {
			return self::markSourceBlocked( self::invalidCandidateError(), $hookExtra, $upgrader );
		}

		$contents = $wp_filesystem->get_contents( $mainFile );
		if ( ! is_string( $contents ) || '' === $contents ) {
			return self::markSourceBlocked( self::invalidCandidateError(), $hookExtra, $upgrader );
		}

		$headers = substr( str_replace( "\r", "\n", $contents ), 0, 8192 );
		$name    = self::readHeader( $headers, 'Plugin Name' );
		$version = self::readHeader( $headers, 'Version' );

		$installedName = isset( self::$activationState['plugin_name'] )
			&& is_string( self::$activationState['plugin_name'] )
			? self::$activationState['plugin_name']
			: '';
		if ( $installedName === '' || ! hash_equals( $installedName, $name ) || ! self::isValidVersion( $version ) ) {
			return self::markSourceBlocked( self::invalidCandidateError(), $hookExtra, $upgrader );
		}

		return version_compare( $version, self::MINIMUM_SAFE_VERSION, '<' )
			? self::markSourceBlocked( self::downgradeError( $version ), $hookExtra, $upgrader )
			: $source;
	}

	/**
	 * Restore only this plugin and only for an error blocked before replacement.
	 *
	 * @param array|\WP_Error $result    Install-package result.
	 * @param array           $hookExtra Upgrade context.
	 * @return array|\WP_Error
	 */
	public static function restoreActivationState( $result, $hookExtra ) {
		if ( ! self::matchesCapturedOperation( $hookExtra ) ) {
			return $result;
		}

		$state = self::$activationState;
		self::$activationState = null;

		$isGuardError = is_wp_error( $result )
			&& in_array( $result->get_error_code(), self::BLOCK_ERROR_CODES, true );
		if ( ! is_wp_error( $result ) || ( ! $isGuardError && empty( $state['source_blocked'] ) ) ) {
			return $result;
		}
		if ( ! self::canRestoreEntrypoint( $state )
			|| ! self::restoreSiteActivation( $state )
			|| ! self::restoreNetworkActivation( $state ) ) {
			return new \WP_Error(
				'spp_downgrade_activation_restore_failed',
				__( 'Split Pay blocked the update package, but WordPress could not restore the plugin activation state exactly. No plugin files were replaced.', 'bsd-woo-stripe-connect-split-pay' ),
				array( 'blocked_error' => $result->get_error_code() )
			);
		}

		return $result;
	}

	/** Return a normalized exact plugin basename from the update context. */
	private static function hookPlugin( $hookExtra ): string {
		if ( ! is_array( $hookExtra ) || ! isset( $hookExtra['plugin'] ) || ! is_string( $hookExtra['plugin'] ) ) {
			return '';
		}

		$plugin = str_replace( '\\', '/', $hookExtra['plugin'] );
		if ( $plugin !== $hookExtra['plugin']
			|| self::MAIN_FILE !== basename( $plugin )
			|| '.' === dirname( $plugin )
			|| 1 === preg_match( '#(?:^|/)\.\.?(?:/|$)#', $plugin )
			|| plugin_basename( $plugin ) !== $plugin
			|| ! isset( self::$entrypoints[ $plugin ] ) ) {
			return '';
		}

		return $plugin;
	}

	private static function matchesCapturedOperation( $hookExtra ): bool {
		return is_array( self::$activationState )
			&& ! empty( self::$activationState['plugin'] )
			&& self::$activationState['plugin'] === self::hookPlugin( $hookExtra );
	}

	/** Read and verify the exact entrypoint that this loaded package registered. */
	private static function installedIdentity( string $plugin ): ?array {
		if ( ! isset( self::$entrypoints[ $plugin ] ) ) {
			return null;
		}

		$entrypoint = self::$entrypoints[ $plugin ];
		if ( ! is_string( $entrypoint ) || ! is_file( $entrypoint ) ) {
			return null;
		}

		$contents = file_get_contents( $entrypoint );
		if ( ! is_string( $contents ) || '' === $contents ) {
			return null;
		}

		$headers = substr( str_replace( "\r", "\n", $contents ), 0, 8192 );
		$name = self::readHeader( $headers, 'Plugin Name' );
		$version = self::readHeader( $headers, 'Version' );

		if ( ! in_array( $name, self::PLUGIN_NAMES, true )
			|| ! self::isValidVersion( $version )
			|| version_compare( $version, self::MINIMUM_SAFE_VERSION, '<' ) ) {
			return null;
		}

		return array(
			'entrypoint' => $entrypoint,
			'name'       => $name,
			'version'    => $version,
		);
	}

	private static function advertisedVersion( string $plugin ): string {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates )
			|| ! isset( $updates->response )
			|| ! is_array( $updates->response )
			|| ! isset( $updates->response[ $plugin ] ) ) {
			return '';
		}

		$update = $updates->response[ $plugin ];
		if ( is_object( $update ) && isset( $update->new_version ) ) {
			return (string) $update->new_version;
		}
		if ( is_array( $update ) && isset( $update['new_version'] ) ) {
			return (string) $update['new_version'];
		}

		return '';
	}

	private static function isValidVersion( string $version ): bool {
		return 1 === preg_match( '/^[0-9]+(?:\.[0-9]+)*(?:[-+._][0-9A-Za-z][0-9A-Za-z.+_-]*)?$/D', $version );
	}

	/** Read a WordPress-style file header from the already-loaded first 8 KB. */
	private static function readHeader( string $contents, string $header ): string {
		$pattern = '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi';
		if ( 1 !== preg_match( $pattern, $contents, $match ) || empty( $match[1] ) ) {
			return '';
		}

		return trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) );
	}

	/** Mark an exact source-selection failure and neutralize only its stale backup. */
	private static function markSourceBlocked( \WP_Error $error, $hookExtra, $upgrader ): \WP_Error {
		self::$activationState['source_blocked'] = true;
		self::scheduleTempRestoreNeutralizer( $hookExtra, $upgrader );
		$cleanupError = self::removeStaleTempBackup( $hookExtra );
		if ( is_wp_error( $cleanupError ) && method_exists( $error, 'add' ) ) {
			$error->add(
				$cleanupError->get_error_code(),
				$cleanupError->get_error_message(),
				$cleanupError->get_error_data()
			);
		}

		return $error;
	}

	/**
	 * Remove only this blocked target from core's private shutdown restore queue.
	 *
	 * Core adds the queue entry after upgrader_install_package_result runs, so the
	 * exact entry is removed at shutdown priority 9, before core restores at 10.
	 */
	private static function scheduleTempRestoreNeutralizer( $hookExtra, $upgrader ): void {
		$backup = self::exactTempBackup( $hookExtra );
		if ( null === $backup || ! is_object( $upgrader ) ) {
			return;
		}

		self::$blockedTempRestores[] = array(
			'upgrader' => $upgrader,
			'backup'   => $backup,
		);
		if ( ! self::$tempRestoreNeutralizerRegistered ) {
			self::$tempRestoreNeutralizerRegistered = true;
			add_action( 'shutdown', array( self::class, 'neutralizeBlockedTempRestores' ), 9, 0 );
		}
	}

	/** Neutralize exact blocked restores without suppressing unrelated bulk restores. */
	public static function neutralizeBlockedTempRestores(): void {
		foreach ( self::$blockedTempRestores as $blocked ) {
			try {
				$reflection = new \ReflectionClass( $blocked['upgrader'] );
				while ( $reflection && ! $reflection->hasProperty( 'temp_restores' ) ) {
					$reflection = $reflection->getParentClass();
				}
				if ( ! $reflection ) {
					continue;
				}

				$property = $reflection->getProperty( 'temp_restores' );
				if ( PHP_VERSION_ID < 80100 ) {
					$property->setAccessible( true );
				}
				$restores = $property->getValue( $blocked['upgrader'] );
				if ( ! is_array( $restores ) ) {
					continue;
				}
				foreach ( $restores as $key => $restore ) {
					if ( $restore === $blocked['backup'] ) {
						unset( $restores[ $key ] );
					}
				}
				$property->setValue( $blocked['upgrader'], $restores );
			} catch ( \Throwable $error ) {
				unset( $error );
			}
		}

		self::$blockedTempRestores = array();
	}

	/** Return core's exact temp-backup descriptor only for this target. */
	private static function exactTempBackup( $hookExtra ): ?array {
		if ( ! is_array( $hookExtra ) || empty( $hookExtra['temp_backup'] ) ) {
			return null;
		}

		$backup = $hookExtra['temp_backup'];
		$plugin = self::$activationState['plugin'];
		if ( ! is_array( $backup )
			|| ( $backup['dir'] ?? '' ) !== 'plugins'
			|| ( $backup['slug'] ?? '' ) !== dirname( $plugin )
			|| ! defined( 'WP_PLUGIN_DIR' )
			|| untrailingslashit( (string) ( $backup['src'] ?? '' ) ) !== untrailingslashit( WP_PLUGIN_DIR ) ) {
			return null;
		}

		return $backup;
	}

	/** Delete only the exact pre-existing backup core would otherwise restore on shutdown. */
	private static function removeStaleTempBackup( $hookExtra ) {
		if ( ! is_array( $hookExtra ) || empty( $hookExtra['temp_backup'] ) ) {
			return true;
		}

		$backup = self::exactTempBackup( $hookExtra );
		if ( null === $backup ) {
			return self::staleBackupError();
		}

		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem )
			|| ! method_exists( $wp_filesystem, 'wp_content_dir' )
			|| ! method_exists( $wp_filesystem, 'is_dir' )
			|| ! method_exists( $wp_filesystem, 'delete' ) ) {
			return self::staleBackupError();
		}

		$contentDirectory = $wp_filesystem->wp_content_dir();
		if ( ! is_string( $contentDirectory ) || '' === $contentDirectory ) {
			return self::staleBackupError();
		}

		$backupDirectory = trailingslashit( $contentDirectory )
			. 'upgrade-temp-backup/plugins/' . $backup['slug'];
		if ( ! $wp_filesystem->is_dir( $backupDirectory ) ) {
			return true;
		}
		if ( ! $wp_filesystem->delete( $backupDirectory, true )
			|| $wp_filesystem->is_dir( $backupDirectory ) ) {
			return self::staleBackupError();
		}

		return true;
	}

	private static function canRestoreEntrypoint( $state ): bool {
		if ( ! is_array( $state )
			|| empty( $state['plugin'] )
			|| empty( $state['entrypoint'] ) ) {
			return false;
		}

		$identity = self::installedIdentity( $state['plugin'] );

		return is_array( $identity ) && $identity['entrypoint'] === $state['entrypoint'];
	}

	private static function restoreSiteActivation( array $state ): bool {
		$snapshot = $state['site_snapshot'] ?? null;
		if ( ! is_array( $snapshot ) ) {
			return false;
		}

		$current = get_option( 'active_plugins', array() );
		if ( $current === $snapshot ) {
			return true;
		}
		if ( empty( $state['site_active'] ) || ! is_array( $current ) ) {
			return false;
		}

		$key = array_search( $state['plugin'], $snapshot, true );
		if ( false === $key ) {
			return false;
		}
		$deactivated = $snapshot;
		unset( $deactivated[ $key ] );
		if ( $current !== $deactivated || ! function_exists( 'activate_plugin' ) ) {
			return false;
		}

		activate_plugin( $state['plugin'], '', false, true );
		$current = get_option( 'active_plugins', array() );
		$expected = array_values( $deactivated );
		$expected[] = $state['plugin'];
		sort( $expected );
		if ( $current !== $expected ) {
			return false;
		}

		if ( $current !== $snapshot ) {
			update_option( 'active_plugins', $snapshot );
		}

		return get_option( 'active_plugins', array() ) === $snapshot;
	}

	private static function restoreNetworkActivation( array $state ): bool {
		$snapshot = $state['network_snapshot'] ?? null;
		if ( ! is_array( $snapshot ) ) {
			return false;
		}

		$current = get_site_option( 'active_sitewide_plugins', array() );
		if ( $current === $snapshot ) {
			return true;
		}
		if ( empty( $state['network_active'] )
			|| ! is_array( $current )
			|| ! array_key_exists( $state['plugin'], $snapshot ) ) {
			return false;
		}

		$deactivated = $snapshot;
		unset( $deactivated[ $state['plugin'] ] );
		if ( $current !== $deactivated || ! function_exists( 'activate_plugin' ) ) {
			return false;
		}

		$hadNetworkwide = array_key_exists( 'networkwide', $_GET );
		$oldNetworkwide = $hadNetworkwide ? $_GET['networkwide'] : null;
		activate_plugin( $state['plugin'], '', true, true );
		if ( $hadNetworkwide ) {
			$_GET['networkwide'] = $oldNetworkwide;
		} else {
			unset( $_GET['networkwide'] );
		}

		$current = get_site_option( 'active_sitewide_plugins', array() );
		if ( ! is_array( $current ) || ! array_key_exists( $state['plugin'], $current ) ) {
			return false;
		}
		$expected = $deactivated;
		$expected[ $state['plugin'] ] = $current[ $state['plugin'] ];
		if ( $current !== $expected ) {
			return false;
		}

		update_site_option( 'active_sitewide_plugins', $snapshot );

		return get_site_option( 'active_sitewide_plugins', array() ) === $snapshot;
	}

	private static function downgradeError( string $version ): \WP_Error {
		return new \WP_Error(
			'spp_unsafe_downgrade_blocked',
			sprintf(
				/* translators: 1: Candidate plugin version, 2: Minimum safe version. */
				__( 'Split Pay blocked version %1$s because this site must not be downgraded below %2$s.', 'bsd-woo-stripe-connect-split-pay' ),
				$version,
				self::MINIMUM_SAFE_VERSION
			)
		);
	}

	private static function invalidCandidateError(): \WP_Error {
		return new \WP_Error(
			'spp_update_candidate_unverifiable',
			__( 'Split Pay could not verify the unpacked update package, so the installed plugin was left unchanged.', 'bsd-woo-stripe-connect-split-pay' )
		);
	}

	private static function staleBackupError(): \WP_Error {
		return new \WP_Error(
			'spp_stale_update_backup_cleanup_failed',
			__( 'Split Pay blocked the update package, but WordPress could not remove its stale temporary backup safely.', 'bsd-woo-stripe-connect-split-pay' )
		);
	}
}
