<?php
/**
 * Per-product Split Pay recovery tool — always available.
 *
 * Renders a "Recover Split Pay settings from transfer log" button at the top
 * of the product Split Pay tab, plus surfaces any prior recovery history
 * (the `_bsd_spscwt_recovered_in_374` marker + `_bsd_spscwt_pre_374_state`
 * snapshot left by the 3.7.4 migration or any later manual recovery).
 *
 * Re-uses the same transfer-log scan logic as migration-374.php but scoped
 * to a single product, available perpetually so the merchant can always
 * rebuild the vendor + percentage / amount from historical Stripe
 * transfers regardless of what (mis)configuration produced data loss
 * later. The per-product flow is intentionally idempotent and additive:
 * it never overwrites a non-empty existing configuration unless the user
 * explicitly checks the "Force overwrite" option.
 *
 * Trigger paths:
 *   - admin-ajax handler `spp_recover_product_from_log`
 *   - REST not used (avoids permission-policy complexity)
 *
 * @since 3.7.4
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * 3.8.0 (defect #21 — co-install double-bind): bind the recovery hooks EXACTLY
 * ONCE even when both the FREE wp.org slug and the PRO Freemius slug are active
 * at the same time. Each copy ships this file and would otherwise run these
 * add_action() calls a second time, binding the panel renderer + AJAX handler
 * twice (duplicate recovery UI; the AJAX callback registered twice). The guard
 * is an idempotent registration keyed on a define()'d constant rather than on
 * plugin load order, so the SECOND copy to include this file is a deterministic
 * no-op regardless of which slug WordPress loaded first. The normal single-
 * install path is unaffected (the constant simply isn't defined yet on the
 * first and only include).
 */
if ( ! defined( 'SPP_PER_PRODUCT_RECOVERY_BOUND' ) ) {
	define( 'SPP_PER_PRODUCT_RECOVERY_BOUND', true );

	add_action( 'woocommerce_product_data_panels', __NAMESPACE__ . '\\spp_render_recovery_panel', 5 );
	add_action( 'wp_ajax_spp_recover_product_from_log', __NAMESPACE__ . '\\spp_ajax_recover_product_from_log' );
}

/**
 * Default `show_if_<type>` classes for the Split Pay product tab: every product
 * type WooCommerce knows (wc_get_product_types(), where WooCommerce Bookings,
 * event, course and theme product types register), except grouped and external
 * products, which are never paid through this store's checkout.
 *
 * Since 3.7.3 the split covers every order line of any product type at the
 * price paid (WCOrderAdapter); before this, the per-product tab showed only on
 * simple and variable products, so bookings and events could only use the
 * global split. Simple and variable are always included.
 *
 * Variable-like types other than WooCommerce's own `variable` (for example
 * WooCommerce Subscriptions' `variable-subscription`) are left out as before:
 * their payouts follow each variation's own settings, and the product-level
 * table would be ignored.
 *
 * Used by both tab registrations (legacy main class and
 * WooCommerceIntegration::addProductDataTab()), the recovery panel below and
 * the unsupported-type notice (BSD_SCA), so all of them agree.
 *
 * @return string[]
 */
function spp_product_tab_default_classes(): array {
	$classes = array( 'show_if_simple', 'show_if_variable' );
	$types   = function_exists( 'wc_get_product_types' ) ? wc_get_product_types() : array();
	if ( ! is_array( $types ) ) {
		return $classes;
	}
	foreach ( array_keys( $types ) as $type ) {
		// WooCommerce's own show/hide script matches the raw type slug, so use
		// it as is; skip a slug that can't be one CSS class.
		$type = (string) $type;
		if ( $type === '' || preg_match( '/[\s"\'<>]/', $type ) ) {
			continue;
		}
		if ( in_array( $type, array( 'grouped', 'external' ), true ) ) {
			continue;
		}
		if ( $type !== 'variable' && false !== strpos( $type, 'variable' ) ) {
			continue;
		}
		$classes[] = 'show_if_' . $type;
	}
	return array_values( array_unique( $classes ) );
}

/**
 * Whether the Split Pay product tab shows for this product type (the default
 * classes plus the spp_product_data_tab_classes filter).
 *
 * @param string $type Product type slug.
 * @return bool
 */
function spp_product_tab_shows_for_type( string $type ): bool {
	$defaults = spp_product_tab_default_classes();
	/** This filter is documented in includes/Integrations/WooCommerce/WooCommerceIntegration.php */
	$classes = apply_filters( 'spp_product_data_tab_classes', $defaults, null );
	if ( ! is_array( $classes ) ) {
		$classes = $defaults;
	}
	return in_array( 'show_if_' . $type, $classes, true );
}

/**
 * Resolve the WooCommerce `show_if_<type>` classes that gate the Split Pay
 * product tab/panel for the CURRENT product, mirroring exactly the class set
 * the host tab is registered with.
 *
 * The SPP tab is registered with
 * `apply_filters( 'spp_product_data_tab_classes', spp_product_tab_default_classes(), ... )`
 * (see bsd_product_data_tab() / WooCommerceIntegration::addProductDataTab()),
 * so a marketplace like Dokan can still add classes. Anything WITHOUT a
 * matching `show_if_<type>` class (grouped/external by default) has no visible
 * host panel.
 *
 * @return array{classes: string[], visible: bool}
 *               classes — the show_if_* class list to mirror onto the recovery
 *                         wrapper so WooCommerce's own JS toggles it in lockstep
 *                         with the tab when the product-type dropdown changes.
 *               visible — whether the host panel is visible for the product's
 *                         CURRENT (saved) type — used to skip rendering entirely
 *                         so the control is never orphaned into a hidden panel.
 */
function spp_recovery_host_visibility( int $product_id ): array {
	/** This filter is documented in includes/Integrations/WooCommerce/WooCommerceIntegration.php */
	$defaults = spp_product_tab_default_classes();
	$classes  = apply_filters( 'spp_product_data_tab_classes', $defaults, null );
	if ( ! is_array( $classes ) ) {
		$classes = $defaults;
	}
	// Keep only the visibility-gating classes (defensive against filters that
	// add unrelated styling classes), preserving the host tab's exact gating.
	$show_if = array_values( array_filter(
		$classes,
		static function ( $c ) {
			return is_string( $c ) && strpos( $c, 'show_if_' ) === 0;
		}
	) );
	if ( empty( $show_if ) ) {
		$show_if = array( 'show_if_simple' );
	}

	// Resolve the product's current type. `show_if_<type>` matches the product
	// type slug (simple, variable, grouped, external/affiliate, ...).
	$type = 'simple';
	if ( function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $product_id );
		if ( $product && method_exists( $product, 'get_type' ) ) {
			$resolved = (string) $product->get_type();
			if ( $resolved !== '' ) {
				$type = $resolved;
			}
		}
	}

	$visible = in_array( 'show_if_' . $type, $show_if, true );

	return array(
		'classes' => $show_if,
		'visible' => $visible,
	);
}

/**
 * Render the recovery UI at the very top of the Split Pay product data panel.
 * Output order: status row (already-recovered marker if present), recover
 * button, optional "force overwrite" checkbox.
 *
 * Runs at priority 5 (before renderProductDataFields at default 10) so the
 * recovery UI always appears above the rows themselves.
 *
 * 3.8.0 (defect #17 — cross-context render): the recovery control is gated by
 * the SAME product-type visibility as the host SPP tab. On a product type where
 * the SPP tab is NOT shown (e.g. a variable product on a store that has not
 * opted the tab into variables, or a grouped/external product) the panel is not
 * rendered at all, so the button can never be orphaned inside a hidden panel.
 * Where the tab IS visible, the recovery wrapper is tagged with the same
 * `show_if_<type>` classes so WooCommerce's own product-type JS shows/hides it
 * in lockstep with the tab.
 *
 * @return void
 */
function spp_render_recovery_panel(): void {
	global $post;

	if ( ! $post || ! isset( $post->ID ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return;
	}

	$host = spp_recovery_host_visibility( (int) $post->ID );
	if ( ! $host['visible'] ) {
		// Host SPP tab/panel is hidden for this product type — do not orphan the
		// recovery control inside a panel the merchant cannot reach.
		return;
	}
	$host_classes = implode( ' ', $host['classes'] );

	$marker  = get_post_meta( $post->ID, '_bsd_spscwt_recovered_in_374', true );
	$snap    = get_post_meta( $post->ID, '_bsd_spscwt_pre_374_state', true );
	$current = get_post_meta( $post->ID, '_bsd_spscwt_product_connected_account', true );

	$has_existing_meta = is_array( $current ) && array_filter( $current, function ( $v ) { return ! empty( $v ); } );

	$nonce = wp_create_nonce( 'spp_recover_product_' . $post->ID );

	?>
	<div id="spp_recovery_panel" class="spp-recovery-wrap <?php echo esc_attr( $host_classes ); ?>" style="display:none;">
		<div class="options_group" style="padding:12px 12px 8px;">
			<p style="margin:0 0 6px;">
				<strong><?php esc_html_e( 'Recover Split Pay settings from transfer log', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
				&nbsp;<a href="https://docs.splitpayplugin.com/support/recovering-lost-product-settings/" target="_blank" rel="noopener noreferrer" style="font-weight:normal;"><?php esc_html_e( 'Learn more →', 'bsd-woo-stripe-connect-split-pay' ); ?></a>
			</p>
			<p class="description" style="margin:0 0 8px;">
				<?php esc_html_e( 'Rebuilds this product\'s vendor + percentage/amount from the most recent Stripe transfer that moved money for it. Safe to re-run anytime.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</p>

			<?php if ( is_array( $marker ) && ! empty( $marker ) ) : ?>
				<div style="background:#f6f7f7;border-left:3px solid #2271b1;padding:8px 10px;margin:8px 0;">
					<p style="margin:0 0 4px;"><strong><?php esc_html_e( 'Last recovery on this product', 'bsd-woo-stripe-connect-split-pay' ); ?></strong></p>
					<p style="margin:0;">
						<?php
						printf(
							/* translators: 1: ISO date, 2: vendor acct id, 3: entered value, 4: type (percentage/amount) */
							esc_html__( 'Recovered on %1$s — vendor %2$s, value %3$s (%4$s). Sourced from Stripe transfer dated %5$s.', 'bsd-woo-stripe-connect-split-pay' ),
							esc_html( (string) ( $marker['recovered_at'] ?? '?' ) ),
							'<code>' . esc_html( (string) ( $marker['vendor_acct'] ?? '?' ) ) . '</code>',
							esc_html( (string) ( $marker['entered_value'] ?? '?' ) ),
							esc_html( (string) ( $marker['transfer_type_str'] ?? '?' ) ),
							esc_html( (string) ( $marker['source_charge_date'] ?? '?' ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $has_existing_meta ) : ?>
				<p style="margin:8px 0;">
					<label style="display:inline-block;">
						<input type="checkbox" id="spp_recover_force_overwrite" />
						<?php esc_html_e( 'Force overwrite the current vendor (otherwise skipped if anything is already set).', 'bsd-woo-stripe-connect-split-pay' ); ?>
					</label>
				</p>
			<?php endif; ?>

			<p style="margin:10px 0 0;">
				<button type="button"
					id="spp_recover_button"
					class="button button-secondary"
					data-product-id="<?php echo esc_attr( (int) $post->ID ); ?>"
					data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<?php esc_html_e( 'Run recovery from transfer log', 'bsd-woo-stripe-connect-split-pay' ); ?>
				</button>
				<span id="spp_recover_result" style="margin-left:10px;"></span>
			</p>
		</div>
	</div>
	<script>
	(function ($) {
		'use strict';
		// Inject the recovery panel as the FIRST child of the SPP product data panel.
		// The wrapper carries the host tab's show_if_<type> classes so WooCommerce's
		// own product-type JS toggles it together with the tab; we only reveal it
		// when those classes say the current product type is one the SPP tab shows
		// for, so it is never visible while the host panel is hidden.
		$(function () {
			var $spp = $('#stripe_connect_split_pay_product_data');
			var $rec = $('#spp_recovery_panel');
			if ( $spp.length && $rec.length ) {
				$rec.detach().prependTo( $spp );
				// Mirror the host panel's current visibility: only show the recovery
				// control when its host SPP panel is itself visible. WooCommerce's
				// show_if_<type> handling toggles both on product-type change.
				if ( $spp.is(':visible') ) {
					$rec.show();
				} else {
					$rec.hide();
				}
				// Track subsequent product-type changes so the control follows the
				// tab if the merchant switches type without reloading.
				$('#product-type').on('change', function () {
					// Defer so WooCommerce's own show/hide_if handlers run first.
					setTimeout(function () {
						if ( $('#stripe_connect_split_pay_product_data').is(':visible') ) {
							$rec.show();
						} else {
							$rec.hide();
						}
					}, 0);
				});
			}

			$('#spp_recover_button').on('click', function () {
				var $btn = $(this);
				var $res = $('#spp_recover_result');
				$res.text('<?php echo esc_js( __( 'Recovering…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>').css('color', '');
				$btn.prop('disabled', true);

				$.post(ajaxurl, {
					action: 'spp_recover_product_from_log',
					product_id: $btn.data('productId'),
					_ajax_nonce: $btn.data('nonce'),
					force: $('#spp_recover_force_overwrite').is(':checked') ? '1' : '0'
				}).done(function (resp) {
					if (resp && resp.success) {
						var d = resp.data || {};
						if (d.recovered) {
							$res.css('color', '#1e7e34').text(d.message || '<?php echo esc_js( __( 'Recovered. Reload this page to see the restored values.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');
						} else {
							$res.css('color', '#646970').text(d.message || '<?php echo esc_js( __( 'Nothing to recover.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');
						}
					} else {
						var msg = (resp && resp.data && resp.data.message) ? resp.data.message : '<?php echo esc_js( __( 'Recovery failed.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>';
						$res.css('color', '#b32d2e').text(msg);
					}
				}).fail(function () {
					$res.css('color', '#b32d2e').text('<?php echo esc_js( __( 'Recovery request failed (network or server error).', 'bsd-woo-stripe-connect-split-pay' ) ); ?>');
				}).always(function () {
					$btn.prop('disabled', false);
				});
			});
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * AJAX handler: recover one product's Split Pay settings from the transfer log.
 *
 * Mirrors migration-374's fail-closed rule: one WooCommerce line and one
 * positive explicit product-transfer row (type 8-11).
 *
 * @return void
 */
function spp_ajax_recover_product_from_log(): void {
	$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
	$force      = ! empty( $_POST['force'] );
	check_ajax_referer( 'spp_recover_product_' . $product_id );

	if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
		wp_send_json_error( [ 'message' => __( 'Permission denied.', 'bsd-woo-stripe-connect-split-pay' ) ], 403 );
	}

	if ( ! function_exists( 'wc_get_order' ) ) {
		wp_send_json_error( [ 'message' => __( 'WooCommerce must be active to run recovery.', 'bsd-woo-stripe-connect-split-pay' ) ] );
	}

	global $wpdb;
	$log_table = $wpdb->prefix . 'bsd_scsp_transfer_log';

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table ) ) !== $log_table ) {
		wp_send_json_error( [ 'message' => __( 'Transfer log table not found.', 'bsd-woo-stripe-connect-split-pay' ) ] );
	}

	$existing = get_post_meta( $product_id, '_bsd_spscwt_product_connected_account', true );
	$has_existing = is_array( $existing ) && array_filter( $existing, function ( $v ) { return ! empty( $v ); } );

	if ( $has_existing && ! $force ) {
		wp_send_json_success( [
			'recovered' => false,
			'message'   => __( 'This product already has a vendor configured — skipping (check Force overwrite to override).', 'bsd-woo-stripe-connect-split-pay' ),
		] );
	}

	$candidate = spp_find_recovery_candidate_for_product( $product_id );

	if ( ! $candidate ) {
		wp_send_json_success( [
			'recovered' => false,
			'message'   => __( 'No historical Stripe transfer found for this product in the log. Nothing to recover from.', 'bsd-woo-stripe-connect-split-pay' ),
		] );
	}

	$tt     = (int) $candidate['transfer_type'];
	$is_pct = in_array( $tt, [ 8, 10 ], true );
	$pt     = $is_pct ? 'percentage' : 'amount';
	$value  = (string) $candidate['transfer_entered_value'];
	if ( ! function_exists( __NAMESPACE__ . '\\spp_product_settings_recover_recipient' ) ) {
		wp_send_json_error( [ 'message' => __( 'Recovery is unavailable because Split Pay could not safely lock the product settings.', 'bsd-woo-stripe-connect-split-pay' ) ] );
	}
	$recovery = spp_product_settings_recover_recipient(
		$product_id,
		$candidate['transfer_destination'],
		$pt,
		$value,
		! $force
	);
	if ( 'conflict' === ( $recovery['status'] ?? '' ) ) {
		wp_send_json_success( [
			'recovered' => false,
			'message'   => __( 'This product already has a vendor configured — skipping (check Force overwrite to override).', 'bsd-woo-stripe-connect-split-pay' ),
		] );
	}
	if ( 'written' !== ( $recovery['status'] ?? '' ) || ! is_array( $recovery['before'] ?? null ) ) {
		wp_send_json_error( [ 'message' => __( 'Nothing was changed because Split Pay could not verify the recovered settings. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) ] );
	}
	$before = $recovery['before']['values'];

	// Forensic snapshot of the pre-recovery state. Always written so a manual
	// recovery can also be reverted later.
	update_post_meta( $product_id, '_bsd_spscwt_pre_374_state', [
		'snapshot_at' => current_time( 'mysql', true ),
		'connected'   => $before['accounts'],
		'type'        => $before['transfer_types'],
		'pct'         => $before['transfer_percentages'],
		'amt'         => $before['transfer_amounts'],
		'ship_type'   => $before['shipping_types'],
		'ship_pct'    => $before['shipping_percentages'],
		'ship_amt'    => $before['shipping_amount_modern'],
		'source'      => 'manual_per_product_button',
		'force'       => $force,
	] );

	update_post_meta( $product_id, '_bsd_spscwt_recovered_in_374', [
		'recovered_at'       => current_time( 'mysql', true ),
		'source_order_id'    => (int) $candidate['source_order_id'],
		'source_charge_date' => $candidate['charge_date'],
		'vendor_acct'        => $candidate['transfer_destination'],
		'entered_value'      => $value,
		'transfer_type_int'  => $tt,
		'transfer_type_str'  => $pt,
		'source'             => 'manual_per_product_button',
		'force'              => $force,
	] );

	wp_send_json_success( [
		'recovered' => true,
		'message'   => sprintf(
			/* translators: 1: vendor acct id, 2: value, 3: type label */
			__( 'Recovered. Vendor %1$s with %2$s (%3$s) restored from your transfer log. Reload to see it on the form.', 'bsd-woo-stripe-connect-split-pay' ),
			$candidate['transfer_destination'],
			$value,
			$pt
		),
	] );
}

/**
 * Find the most recent recovery candidate for a single product.
 *
 * Scans the transfer log for a single-line order with exactly one positive,
 * explicit product transfer. Types 8/9 map to the ordered product; types
 * 10/11 map to the ordered variation.
 *
 * Returns null when no usable historical mapping exists.
 *
 * @param int $product_id Product or variation ID.
 * @return array<string, mixed>|null
 */
function spp_find_recovery_candidate_for_product( int $product_id ): ?array {
	global $wpdb;
	$log_table = $wpdb->prefix . 'bsd_scsp_transfer_log';

	// Pull candidate orders by walking transfer_log rows newest-first. The
	// 5000-row cap mirrors the migration; in practice a single product won't
	// touch anywhere near this.
	// $log_table is a constant table name ($wpdb->prefix . 'bsd_scsp_transfer_log'); this fixed SELECT has no bindable user input.
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
	$order_ids = $wpdb->get_col(
		"SELECT DISTINCT wc_order_id
		 FROM {$log_table}
		 WHERE wc_order_id IS NOT NULL
		   AND wc_order_id > 0
		   AND transfer_destination IS NOT NULL
		   AND transfer_destination != ''
		 ORDER BY id DESC
		 LIMIT 5000"
	);

	if ( empty( $order_ids ) ) {
		return null;
	}

	$best = null;

	// Source scope: FluentCart logs its own order ids into the same wc_order_id
	// column, so a colliding FC row could otherwise be read as this WC order's
	// transfer. Column-exists guarded (integration_source arrives via
	// migration-373) so the deploy->migrate window degrades to the historical
	// unscoped read instead of a SQL error.
	$spp_has_source_col = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM information_schema.COLUMNS
		 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = 'integration_source'",
		$log_table
	) );
	$spp_source_where   = $spp_has_source_col ? " AND integration_source = 'woocommerce'" : '';

	foreach ( $order_ids as $oid ) {
		$oid = (int) $oid;

		$order = wc_get_order( $oid );
		if ( ! $order ) {
			continue;
		}

		$items = [];
		$pids  = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) { continue; }
			$items[] = $item;
			if ( method_exists( $item, 'get_variation_id' ) ) {
				$vid = (int) $item->get_variation_id();
				if ( $vid > 0 ) { $pids[] = $vid; }
			}
			if ( method_exists( $item, 'get_product_id' ) ) {
				$pid = (int) $item->get_product_id();
				if ( $pid > 0 ) { $pids[] = $pid; }
			}
		}
		$pids = array_unique( $pids );

		if ( count( $items ) !== 1 || ! in_array( $product_id, $pids, true ) ) {
			continue;
		}

		// $log_table is a constant table name ($wpdb->prefix . 'bsd_scsp_transfer_log'); $oid is bound via the %d placeholder in prepare(); $spp_source_where is one of two fixed literals chosen by the column-exists guard above.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier; user value bound via %d placeholder.
		$transfers = $wpdb->get_results( $wpdb->prepare(
			"SELECT wc_order_id, transfer_destination, transfer_entered_value,
			        transfer_type, charge_date, transfer_amount
			 FROM {$log_table}
			 WHERE wc_order_id = %d{$spp_source_where}
			   AND transfer_destination IS NOT NULL
			   AND transfer_destination != ''
			   AND transfer_type IN (8, 9, 10, 11)
			 ORDER BY id ASC",
			$oid
		) );

		$transfers = array_values( array_filter(
			(array) $transfers,
			__NAMESPACE__ . '\\spp_is_recoverable_product_transfer'
		) );

		if ( count( $transfers ) !== 1 ) {
			continue;
		}

		// The rich type selects parent vs variation; no other line or transfer
		// may share this recovery source.
		$type   = (int) $transfers[0]->transfer_type;
		$item   = $items[0];
		$target = in_array( $type, [ 10, 11 ], true )
			? ( method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0 )
			: (int) $item->get_product_id();
		if ( $target <= 0 || $target !== $product_id ) {
			continue;
		}

		$candidate = (array) $transfers[0];
		$candidate['source_order_id'] = $oid;

		if ( $best === null || strtotime( (string) $candidate['charge_date'] ) > strtotime( (string) $best['charge_date'] ) ) {
			$best = $candidate;
		}
	}

	return $best;
}

/**
 * Whether a transfer-log row is safe evidence for product routing recovery.
 *
 * @param object|array $transfer Transfer log row.
 * @return bool
 */
function spp_is_recoverable_product_transfer( $transfer ): bool {
	$t           = is_object( $transfer ) ? (array) $transfer : (array) $transfer;
	$type        = (int) ( $t['transfer_type'] ?? 0 );
	$value       = $t['transfer_entered_value'] ?? null;
	$destination = trim( (string) ( $t['transfer_destination'] ?? '' ) );

	return in_array( $type, [ 8, 9, 10, 11 ], true )
		&& is_numeric( $value )
		&& (float) $value > 0
		&& strpos( $destination, 'acct_' ) === 0;
}
