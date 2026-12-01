<?php
/**
 * Opt-in error reports to ionNebula.
 *
 * WordPress.org guideline 7: a plugin may not contact an outside server
 * without the site owner's explicit opt-in. So nothing here sends anything
 * until an administrator clicks "Yes, send error reports" (admin notice) or
 * ticks the box on the Status tab. The default, and every store that never
 * answers, stays off.
 *
 * What is sent (and only after opt-in): a random install id made on this site,
 * the plugin / WordPress / WooCommerce / PHP versions, and short event lines
 * such as "transfer_problem: vendor_fee_plan_invalid x3". Never the site
 * address, customer or vendor details, emails, amounts or Stripe ids; free text
 * is scrubbed before it is stored (see scrub()).
 *
 * Upgrades: no upgrade step is needed. The choice is a stored state ('yes',
 * 'no', or not asked yet) checked on admin pages, so a store that skips
 * versions sees the question once, the first time an admin opens WordPress
 * after updating. An older version simply ignores these options, so a
 * downgrade leaves nothing it can trip over. A copy of this class ships in
 * Gyta Buyback as WCPTI_Error_Reports; keep the two in step.
 *
 * Everything here is best effort: a failure to queue or send is swallowed and
 * never reaches checkout, transfers or the admin screens.
 *
 * @package SplitPay
 * @since   3.9.0
 */

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\ErrorReports' ) ) :

	final class ErrorReports {

		const PLUGIN         = 'split-pay';
		const PREFIX         = 'spp_error_reports_';
		const ENDPOINT       = 'https://events.ionnebula.com/v1/events';
		const CRON_HOOK      = 'spp_error_reports_send';
		const MAX_QUEUE      = 100;
		const MAX_DETAIL     = 200;
		const MAX_AGE        = 2419200; // 28 days: the receiver refuses anything older than 30.
		const HEARTBEAT_GAP  = 72000;   // 20 hours: one heartbeat a day, give or take cron timing.

		const OPT_CONSENT    = 'spp_error_reports_consent';    // 'yes' | 'no' | absent = not asked yet.
		const OPT_INSTALL_ID = 'spp_error_reports_install_id'; // random v4 UUID, made on opt-in, deleted on opt-out.
		const OPT_QUEUE      = 'spp_error_reports_queue';      // pending events, not autoloaded.
		const OPT_HEARTBEAT  = 'spp_error_reports_heartbeat';  // Unix time of the last heartbeat queued.
		const OPT_LOCK       = 'spp_error_reports_lock';       // one sender at a time.

		/** Options this class writes; the uninstall clean-up deletes all of them. */
		const OPTIONS = array(
			self::OPT_CONSENT,
			self::OPT_INSTALL_ID,
			self::OPT_QUEUE,
			self::OPT_HEARTBEAT,
			self::OPT_LOCK,
		);

		/** Transfer results that mean money moved. */
		const TRANSFER_OK = array( 'success', 'debt_fully_applied' );

		/** Normal "try later" results (see WooCommerceIntegration::resultsIndicate*()). */
		const TRANSFER_DEFERRED = array( 'charge_not_succeeded', 'platform_state_busy', 'platform_state_changed', 'settlement_record_pending' );

		/** Results from a retry or a duplicate trigger that found the work done or running. */
		const TRANSFER_IGNORED = array( 'already_succeeded', 'already_processed', 'already_in_progress', 'cancelled' );

		/** Where the settings card lives (the Status tab). */
		const SETTINGS_PAGE = 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=status';

		/** @var bool */
		private static $booted = false;

		/**
		 * Hooks. Safe to call more than once (Free and Pro may both be present).
		 */
		public static function boot(): void {
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;

			add_action( 'admin_notices', array( __CLASS__, 'renderNotice' ) );
			add_action( 'admin_post_' . self::PREFIX . 'choice', array( __CLASS__, 'handleChoice' ) );
			add_action( 'admin_init', array( __CLASS__, 'syncSchedule' ) );
			add_action( self::CRON_HOOK, array( __CLASS__, 'send' ) );
			register_shutdown_function( array( __CLASS__, 'onShutdown' ) );
		}

		// -----------------------------------------------------------------
		// The choice
		// -----------------------------------------------------------------

		public static function isOn(): bool {
			return 'yes' === get_option( self::OPT_CONSENT, '' );
		}

		public static function hasAnswered(): bool {
			return in_array( get_option( self::OPT_CONSENT, '' ), array( 'yes', 'no' ), true );
		}

		/**
		 * Records the store owner's answer. Saying no deletes the install id and
		 * anything queued, so a later yes starts with a fresh id.
		 */
		public static function setChoice( bool $yes ): void {
			if ( $yes ) {
				if ( ! self::installId() ) {
					update_option( self::OPT_INSTALL_ID, self::newInstallId(), false );
				}
				update_option( self::OPT_CONSENT, 'yes', true );
			} else {
				update_option( self::OPT_CONSENT, 'no', true );
				delete_option( self::OPT_INSTALL_ID );
				delete_option( self::OPT_QUEUE );
				delete_option( self::OPT_HEARTBEAT );
			}
			self::syncSchedule();
		}

		public static function installId(): string {
			$id = get_option( self::OPT_INSTALL_ID, '' );
			return is_string( $id ) ? $id : '';
		}

		private static function newInstallId(): string {
			if ( function_exists( 'wp_generate_uuid4' ) ) {
				return strtolower( wp_generate_uuid4() );
			}
			$bytes    = random_bytes( 16 );
			$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
			$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
			return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
		}

		/** Hourly sending runs only while the store has said yes. */
		public static function syncSchedule(): void {
			try {
				$scheduled = wp_next_scheduled( self::CRON_HOOK );
				if ( self::isOn() && ! $scheduled ) {
					wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
				} elseif ( ! self::isOn() && $scheduled ) {
					wp_clear_scheduled_hook( self::CRON_HOOK );
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // best effort.
			}
		}

		/** admin-post handler for the notice buttons and the settings card. */
		public static function handleChoice(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to change this setting.', 'bsd-woo-stripe-connect-split-pay' ), 403 );
			}
			check_admin_referer( self::PREFIX . 'choice' );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer above.
			$choice = isset( $_POST['spp_error_reports'] ) ? sanitize_key( wp_unslash( $_POST['spp_error_reports'] ) ) : 'no';
			self::setChoice( 'yes' === $choice );

			$back = wp_get_referer();
			wp_safe_redirect( $back ? $back : admin_url( self::SETTINGS_PAGE ) );
			exit;
		}

		// -----------------------------------------------------------------
		// Screens
		// -----------------------------------------------------------------

		/** Our own screens plus Dashboard and Plugins, where an admin looks after updating. */
		private static function isRelevantScreen(): bool {
			if ( ! function_exists( 'get_current_screen' ) ) {
				return false;
			}
			$screen = get_current_screen();
			if ( ! $screen || empty( $screen->id ) ) {
				return false;
			}
			$id = (string) $screen->id;
			if ( in_array( $id, array( 'dashboard', 'plugins' ), true ) ) {
				return true;
			}
			return false !== strpos( $id, 'bsd-split-pay' ) || false !== strpos( $id, 'split-pay' );
		}

		/**
		 * The one-time question. Shown to administrators until they answer;
		 * either button answers it for good (it can be changed on the Status tab).
		 */
		public static function renderNotice(): void {
			if ( self::hasAnswered() || ! current_user_can( 'manage_options' ) || ! self::isRelevantScreen() ) {
				return;
			}
			?>
			<div class="notice notice-info spp-error-reports-notice">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::PREFIX . 'choice' ); ?>" />
					<?php wp_nonce_field( self::PREFIX . 'choice' ); ?>
					<p><strong><?php esc_html_e( 'Help us spot Split Pay problems before you do?', 'bsd-woo-stripe-connect-split-pay' ); ?></strong></p>
					<p><?php esc_html_e( 'If you say yes, Split Pay sends ionNebula short error reports and a daily count of transfers that worked and failed, with the plugin, WordPress, WooCommerce and PHP versions. Never your site address, customers, vendors, orders, amounts or Stripe ids. It stays off unless you say yes, and you can change it any time on the Split Pay Status tab.', 'bsd-woo-stripe-connect-split-pay' ); ?></p>
					<?php self::renderWhatIsSent(); ?>
					<p>
						<button type="submit" name="spp_error_reports" value="yes" class="button button-primary"><?php esc_html_e( 'Yes, send error reports', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
						<button type="submit" name="spp_error_reports" value="no" class="button"><?php esc_html_e( 'No thanks', 'bsd-woo-stripe-connect-split-pay' ); ?></button>
					</p>
				</form>
			</div>
			<?php
		}

		/** The card on the Status tab: the same choice as a checkbox, any time. */
		public static function renderSettingsCard(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$on = self::isOn();
			?>
			<div class="spp-card" id="spp-error-reports">
				<h2><?php esc_html_e( 'Error reports to ionNebula', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::PREFIX . 'choice' ); ?>" />
					<input type="hidden" name="spp_error_reports" value="no" />
					<?php wp_nonce_field( self::PREFIX . 'choice' ); ?>
					<label>
						<input type="checkbox" name="spp_error_reports" value="yes" <?php checked( $on ); ?> />
						<?php esc_html_e( 'Send error reports and daily transfer counts to ionNebula', 'bsd-woo-stripe-connect-split-pay' ); ?>
					</label>
					<?php self::renderWhatIsSent(); ?>
					<?php if ( $on && self::installId() ) : ?>
						<p class="spp-muted">
							<?php
							printf(
								/* translators: %s: random id for this site's reports */
								esc_html__( 'Report id for this site: %s. Give it to support if you want us to look at your reports, or to have them deleted.', 'bsd-woo-stripe-connect-split-pay' ),
								'<code>' . esc_html( self::installId() ) . '</code>'
							);
							?>
						</p>
					<?php endif; ?>
					<p><button type="submit" class="button"><?php esc_html_e( 'Save', 'bsd-woo-stripe-connect-split-pay' ); ?></button></p>
				</form>
			</div>
			<?php
		}

		private static function renderWhatIsSent(): void {
			?>
			<details>
				<summary><?php esc_html_e( 'Exactly what is sent', 'bsd-woo-stripe-connect-split-pay' ); ?></summary>
				<ul style="list-style:disc;margin-left:20px">
					<li><?php esc_html_e( 'A random id made on this site when you say yes (not your site address).', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
					<li><?php esc_html_e( 'Split Pay edition and version, and your WordPress, WooCommerce and PHP versions.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
					<li><?php esc_html_e( 'Problems Split Pay hit: what kind, how many times, when, and a short message with emails, web addresses, ids and long numbers removed.', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
					<li><?php esc_html_e( 'Once a day: how many transfers worked and how many had a problem (counts only, no amounts).', 'bsd-woo-stripe-connect-split-pay' ); ?></li>
				</ul>
				<p>
					<?php
					printf(
						/* translators: 1: receiving address, 2: privacy policy link */
						esc_html__( 'Sent at most once an hour to %1$s, kept for 90 days. %2$s', 'bsd-woo-stripe-connect-split-pay' ),
						'<code>events.ionnebula.com</code>',
						'<a href="https://ionnebula.com/privacy/#error-reports" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy policy', 'bsd-woo-stripe-connect-split-pay' ) . '</a>'
					);
					?>
				</p>
			</details>
			<?php
		}

		// -----------------------------------------------------------------
		// Recording
		// -----------------------------------------------------------------

		/**
		 * Queues one event line, merged with identical lines (a count goes up).
		 * Does nothing unless the store opted in. Never throws.
		 *
		 * @param string $type   'error' | 'usage' | 'heartbeat'.
		 * @param string $name   lowercase_name, e.g. transfer_problem.
		 * @param string $code   lowercase code, e.g. a result status.
		 * @param string $detail short free text; scrubbed here.
		 */
		public static function record( string $type, string $name, string $code = '', string $detail = '', int $count = 1 ): void {
			self::recordMany( array( array( $type, $name, $code, $detail, $count ) ) );
		}

		/**
		 * Queues several lines with one read and one write of the queue option.
		 * Counts are best effort: two requests writing at the same instant can
		 * lose one of their counts, never add personal data or break anything.
		 *
		 * @param array<int,array{0:string,1:string,2?:string,3?:string,4?:int}> $lines
		 */
		public static function recordMany( array $lines ): void {
			try {
				if ( empty( $lines ) || ! self::isOn() ) {
					return;
				}
				$queue = self::merge( self::queue(), self::prepare( $lines, time() ) );
				update_option( self::OPT_QUEUE, $queue, false );
			} catch ( \Throwable $e ) {
				unset( $e ); // best effort: reporting must never break the store.
			}
		}

		/**
		 * Cleans raw lines into queue entries keyed by what they say.
		 *
		 * @param array<int,array<int,mixed>> $lines
		 * @return array<string,array<string,mixed>>
		 */
		private static function prepare( array $lines, int $now ): array {
			$entries = array();
			foreach ( $lines as $line ) {
				$type   = (string) ( $line[0] ?? '' );
				$name   = self::cleanKey( (string) ( $line[1] ?? '' ), '/[^a-z0-9_]/' );
				$code   = self::cleanKey( (string) ( $line[2] ?? '' ), '/[^a-z0-9_.-]/' );
				$detail = self::scrub( (string) ( $line[3] ?? '' ) );
				$count  = max( 1, (int) ( $line[4] ?? 1 ) );
				if ( '' === $name || ! in_array( $type, array( 'error', 'usage', 'heartbeat' ), true ) ) {
					continue;
				}
				$key = md5( $type . '|' . $name . '|' . $code . '|' . $detail );
				if ( isset( $entries[ $key ] ) ) {
					$entries[ $key ]['count'] += $count;
					continue;
				}
				$entries[ $key ] = array(
					'type'       => $type,
					'name'       => $name,
					'code'       => $code,
					'detail'     => $detail,
					'count'      => $count,
					'first_seen' => $now,
					'last_seen'  => $now,
				);
			}
			return $entries;
		}

		/**
		 * Adds entries into a queue. A line older than the receiver accepts
		 * starts over, so a store that could not send for weeks begins
		 * reporting again instead of carrying a line nobody will take.
		 *
		 * @param array<string,array<string,mixed>> $queue
		 * @param array<string,array<string,mixed>> $entries
		 * @return array<string,array<string,mixed>>
		 */
		private static function merge( array $queue, array $entries ): array {
			$cutoff = time() - self::MAX_AGE;
			foreach ( $queue as $key => $line ) {
				if ( (int) ( $line['first_seen'] ?? 0 ) < $cutoff ) {
					unset( $queue[ $key ] );
				}
			}
			foreach ( $entries as $key => $entry ) {
				if ( isset( $queue[ $key ] ) ) {
					$queue[ $key ]['count']      = min( 1000000, (int) $queue[ $key ]['count'] + (int) $entry['count'] );
					$queue[ $key ]['first_seen'] = min( (int) $queue[ $key ]['first_seen'], (int) $entry['first_seen'] );
					$queue[ $key ]['last_seen']  = max( (int) $queue[ $key ]['last_seen'], (int) $entry['last_seen'] );
				} else {
					$queue[ $key ] = $entry;
				}
			}
			if ( count( $queue ) > self::MAX_QUEUE ) {
				uasort( $queue, function ( $a, $b ) {
					return $b['last_seen'] <=> $a['last_seen'];
				} );
				$queue = array_slice( $queue, 0, self::MAX_QUEUE, true );
			}
			return $queue;
		}

		/**
		 * Looks at what TransferEngine::processTransfers() returned for one order
		 * and records counts, in one write. Result statuses are a fixed vocabulary
		 * (no personal data); messages are scrubbed.
		 *
		 * @param array<int,mixed> $results
		 */
		public static function observeTransferResults( array $results ): void {
			try {
				if ( ! self::isOn() ) {
					return;
				}
				$lines = array();
				foreach ( $results as $result ) {
					if ( ! is_array( $result ) || empty( $result['status'] ) || ! is_string( $result['status'] ) ) {
						continue;
					}
					$status = $result['status'];
					if ( in_array( $status, self::TRANSFER_OK, true ) ) {
						$lines[] = array( 'usage', 'transfer_ok' );
					} elseif ( in_array( $status, self::TRANSFER_DEFERRED, true ) ) {
						// Normal "try again later" (payment not settled yet, settings
						// being saved): counted, but not as a problem.
						$lines[] = array( 'usage', 'transfer_deferred', $status );
					} elseif ( in_array( $status, self::TRANSFER_IGNORED, true ) ) {
						continue; // a retry or a duplicate trigger found it done or running.
					} else {
						$message = isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : '';
						$lines[] = array( 'error', 'transfer_problem', $status, self::cause( $message ) );
					}
				}
				self::recordMany( $lines );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** A transfer run stopped with an exception (it is re-thrown to the caller). */
		public static function observeTransferException( \Throwable $error ): void {
			try {
				$class = ( new \ReflectionClass( $error ) )->getShortName();
				self::record( 'error', 'transfer_exception', strtolower( $class ), self::cause( $error->getMessage() ) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/**
		 * Our messages put the provider's reason last ("... (Stripe said: X)"),
		 * past the 200 characters a report keeps. Keep the reason when there is one.
		 */
		private static function cause( string $message ): string {
			$at = strrpos( $message, 'Stripe said:' );
			return false === $at ? $message : substr( $message, $at );
		}

		/** A PHP fatal error inside this plugin's own files. */
		public static function onShutdown(): void {
			try {
				if ( ! self::isOn() ) {
					return;
				}
				$error = error_get_last();
				if ( ! is_array( $error ) || ! in_array( $error['type'] ?? 0, array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
					return;
				}
				$root = wp_normalize_path( self::pluginRoot() ) . '/';
				$file = wp_normalize_path( (string) ( $error['file'] ?? '' ) );
				if ( 0 !== strpos( $file, $root ) ) {
					return; // someone else's fatal.
				}
				// The location is built from the plugin-relative path AFTER scrubbing
				// the message, so the site's own folder (often its domain) never goes.
				$where  = substr( $file, strlen( $root ) ) . ':' . (int) ( $error['line'] ?? 0 );
				$detail = self::cut( $where . ' ' . self::scrub( (string) ( $error['message'] ?? '' ) ), self::MAX_DETAIL );
				$now    = time();
				$entry  = array(
					'type'       => 'error',
					'name'       => 'php_fatal',
					'code'       => '',
					'detail'     => $detail,
					'count'      => 1,
					'first_seen' => $now,
					'last_seen'  => $now,
				);
				$queue = self::merge( self::queue(), array( md5( 'error|php_fatal||' . $detail ) => $entry ) );
				update_option( self::OPT_QUEUE, $queue, false );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** This plugin's folder (two levels above includes/Core). */
		private static function pluginRoot(): string {
			return dirname( __DIR__, 2 );
		}

		// -----------------------------------------------------------------
		// Sending
		// -----------------------------------------------------------------

		/**
		 * Hourly cron: send the queue, at most one request.
		 *
		 * The queue is taken (deleted) before the request, so lines recorded
		 * while it is in flight start a fresh queue, and a second cron run at the
		 * same moment finds the lock and stops. If the send fails, the taken
		 * lines are merged back for the next hour.
		 */
		public static function send(): void {
			try {
				if ( ! self::isOn() || ! self::installId() ) {
					delete_option( self::OPT_QUEUE );
					wp_clear_scheduled_hook( self::CRON_HOOK );
					return;
				}
				if ( ! self::lock() ) {
					return;
				}

				try {
					$last = (int) get_option( self::OPT_HEARTBEAT, 0 );
					if ( time() - $last >= self::HEARTBEAT_GAP ) {
						update_option( self::OPT_HEARTBEAT, time(), false );
						self::record( 'heartbeat', 'daily' );
					}

					$taken = self::merge( self::queue(), array() ); // also drops lines too old to send.
					if ( empty( $taken ) ) {
						delete_option( self::OPT_QUEUE );
						return;
					}
					delete_option( self::OPT_QUEUE );

					$response = wp_remote_post(
						apply_filters( self::PREFIX . 'endpoint', self::ENDPOINT ),
						array(
							'timeout'     => 10,
							'redirection' => 0,
							'headers'     => array( 'content-type' => 'application/json' ),
							'body'        => wp_json_encode( self::payload( array_values( $taken ) ) ),
						)
					);
					$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
					$done   = ( $status >= 200 && $status < 300 ) || 400 === $status || 413 === $status;
					if ( ! $done ) {
						// Network error, 429 or 5xx: put the lines back for next hour.
						update_option( self::OPT_QUEUE, self::merge( self::queue(), $taken ), false );
					}
					// 2xx: sent. 400/413: refused as malformed, and it would be refused again.
				} finally {
					delete_option( self::OPT_LOCK );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		/** One sender at a time. add_option() fails if the row exists; a lock older than 10 minutes is stale. */
		private static function lock(): bool {
			if ( add_option( self::OPT_LOCK, time(), '', 'no' ) ) {
				return true;
			}
			$held = (int) get_option( self::OPT_LOCK, 0 );
			if ( $held > 0 && time() - $held < 600 ) {
				return false;
			}
			delete_option( self::OPT_LOCK );
			return (bool) add_option( self::OPT_LOCK, time(), '', 'no' );
		}

		/**
		 * The JSON body. Public so tests and the "exactly what is sent" text can
		 * be checked against it.
		 *
		 * @param array<int,array<string,mixed>> $lines
		 * @return array<string,mixed>
		 */
		public static function payload( array $lines ): array {
			return array(
				'schema'         => 1,
				'install_id'     => self::installId(),
				'plugin'         => self::PLUGIN,
				'edition'        => self::edition(),
				'plugin_version' => defined( 'SPP_PLUGIN_VER' ) ? self::cleanVersion( (string) SPP_PLUGIN_VER ) : 'unknown',
				'wp_version'     => self::cleanVersion( (string) get_bloginfo( 'version' ) ),
				'wc_version'     => defined( 'WC_VERSION' ) ? self::cleanVersion( (string) WC_VERSION ) : '',
				'php_version'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
				'events'         => array_map( function ( $line ) {
					return array(
						'type'       => $line['type'],
						'name'       => $line['name'],
						'code'       => $line['code'],
						'detail'     => $line['detail'],
						'count'      => (int) $line['count'],
						'first_seen' => (int) $line['first_seen'],
						'last_seen'  => (int) $line['last_seen'],
					);
				}, array_slice( $lines, 0, self::MAX_QUEUE ) ),
			);
		}

		// -----------------------------------------------------------------
		// Helpers
		// -----------------------------------------------------------------

		/** @return array<string,array<string,mixed>> */
		private static function queue(): array {
			$queue = get_option( self::OPT_QUEUE, array() );
			return is_array( $queue ) ? $queue : array();
		}

		private static function edition(): string {
			$fs = '\\BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs';
			try {
				if ( function_exists( $fs ) ) {
					$sdk = $fs();
					if ( is_object( $sdk ) && method_exists( $sdk, 'is_premium' ) ) {
						return $sdk->is_premium() ? 'pro' : 'free';
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			return 'unknown';
		}

		private static function cleanKey( string $value, string $notAllowed ): string {
			return substr( (string) preg_replace( $notAllowed, '_', strtolower( $value ) ), 0, 64 );
		}

		private static function cleanVersion( string $version ): string {
			return substr( (string) preg_replace( '/[^0-9A-Za-z.+-]/', '', $version ), 0, 32 );
		}

		/**
		 * Removes anything that could point to a person, a store or money:
		 * emails, web addresses, file paths, domain names, IP addresses,
		 * Stripe-style ids, money amounts, order numbers and long numbers. Same
		 * rules, in the same order, as the receiver's scrub(), which runs again
		 * on arrival (workers/plugin-events/src/validate.ts).
		 */
		public static function scrub( string $text ): string {
			$patterns = array(
				'/[\r\n\t]+/'                                                         => ' ',
				'/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i'                             => '[email]',
				'/\bhttps?:\/\/\S+/i'                                                 => '[url]',
				// Absolute paths only (start of text, or after a space, quote or
				// bracket), so a plugin-relative "includes/Core/X.php" survives.
				'#(?<![^\s(\'"])(?:/[^\s/:\'"()]+){2,}/?#'                            => '[path]',
				'/\b[A-Za-z]:\\\\[^\s:\'"()]+/'                                       => '[path]',
				'/\b(?:[a-z0-9-]+\.)+(?!php\b|js\b|json\b|css\b|txt\b|html?\b)[a-z]{2,}\b/i' => '[domain]',
				'/\b(?:\d{1,3}\.){3}\d{1,3}\b/'                                       => '[ip]',
				'/\b[a-z]{2,8}_[A-Za-z0-9]{6,}\b/'                                    => '[id]',
				'/[$€£¥]\s?\d[\d,.]*|\b\d[\d,]*\.\d{2}\b/u'                           => '[amount]',
				'/#\s?\d+/'                                                           => '#[number]',
				'/\d{4,}/'                                                            => '[number]',
				'/ {2,}/'                                                             => ' ',
			);
			foreach ( $patterns as $pattern => $replacement ) {
				$text = (string) preg_replace( $pattern, $replacement, $text );
			}
			return self::cut( trim( $text ), self::MAX_DETAIL );
		}

		/** Shortens without splitting a multi-byte character (which would break the JSON). */
		private static function cut( string $text, int $length ): string {
			if ( function_exists( 'mb_substr' ) ) {
				return mb_substr( $text, 0, $length, 'UTF-8' );
			}
			return substr( $text, 0, $length );
		}
	}

endif;
