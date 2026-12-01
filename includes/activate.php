<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\bsd_scsp_activate_plugin' ) ) {
	function bsd_scsp_activate_plugin( $network_wide = false ) {
	global $wpdb;
	
	if ( version_compare( get_bloginfo( 'version' ), '6.1', '<' ) ) {
		wp_die( esc_html__( 'You must update WordPress to use this plugin.', 'bsd-woo-stripe-connect-split-pay' ) );
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	if ( function_exists( 'is_multisite' ) && is_multisite() && $network_wide ) {
			$blog_ids = $wpdb->get_col("SELECT blog_id FROM $wpdb->blogs");
            foreach ($blog_ids as $blog_id) {
                switch_to_blog($blog_id);
                create_plugin_tables();
                restore_current_blog();
            }
		}else{
			create_plugin_tables();
		}
		

		$has_stripe_keys = false;

		$woocommerce_stripe_settings = get_option( 'woocommerce_stripe_settings' );
		if ( $woocommerce_stripe_settings && isset( $woocommerce_stripe_settings['enabled'] ) && $woocommerce_stripe_settings['enabled'] == 'yes' ) {
			$testmode = $woocommerce_stripe_settings['testmode'] ?? '';

			$stripe_test_api_public_key = get_option( 'stripe_test_api_public_key', false );
			$stripe_test_api_secret_key = get_option( 'stripe_test_api_secret_key', false );
			$stripe_api_public_key      = get_option( 'stripe_api_public_key', false );
			$stripe_api_secret_key      = get_option( 'stripe_api_secret_key', false );

			if ( $testmode == 'yes' ) {
				if ( ! empty( $stripe_test_api_public_key ) || ! empty( $stripe_test_api_secret_key ) ) {
					$has_stripe_keys = true;
				}
			} elseif ( ! empty( $stripe_api_public_key ) || ! empty( $stripe_api_secret_key ) ) {
				$has_stripe_keys = true;
			}
		}

		$stripe_test_api_secret_key = get_option( 'stripe_test_api_secret_key', false );
		$stripe_api_secret_key      = get_option( 'stripe_api_secret_key', false );
		if ( ! empty( $stripe_test_api_secret_key ) || ! empty( $stripe_api_secret_key ) ) {
			$has_stripe_keys = true;
		}

		if ( $has_stripe_keys ) {
			add_option( 'spp_setting_redirect', '2' );
		} else {
			add_option( 'spp_setting_redirect', '1' );
		}
	}
}


if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\create_plugin_tables' ) ) {
	function create_plugin_tables() {
		global $wpdb;
		$table_prefix = $wpdb->prefix;
		$table_name   = $table_prefix . SPP_TRANSFER_LOG_TABLE;
		try {

			// $table_name is the constant log table ($wpdb->prefix . SPP_TRANSFER_LOG_TABLE); SHOW takes a constant identifier with no bindable user input.
			if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) != $table_name ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
				// dbDelta( "SET sql_mode = '';" );
				$sql = 'CREATE TABLE ' . $table_name . '(
                        id INT NOT NULL AUTO_INCREMENT
                        , wc_order_id BIGINT UNSIGNED
                        , charge_amount decimal(13,3)
                        , transfer_amount decimal(13,3)
                        , recovered_amount decimal(13,3) NOT NULL DEFAULT 0
                        , transfer_tax_value decimal(13,3)
                        , transfer_entered_value decimal(13,3)
                        , item_total decimal(13,3)
                        , item_transfer_amount decimal(13,3)
                        , item_tax_total decimal(13,3)
                        , tax_transfer_type char(5)
                        , charge_id VARCHAR(50)
                        , charge_date DATETIME
                        , charge_description VARCHAR(200)
                        , transfer_id VARCHAR(50)
                        , product_id BIGINT UNSIGNED NOT NULL DEFAULT 0
                        , ordered_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0
                        , sequential_contributions LONGTEXT NULL
                        , transfer_destination VARCHAR(50)
                        , stripe_mode VARCHAR(5)
                        , transfer_type tinyint(2)
                        , date_created DATETIME NOT NULL DEFAULT "0000-00-00 00:00:00"
                        , date_modified DATETIME NOT NULL DEFAULT "0000-00-00 00:00:00"
                        , PRIMARY KEY (id)
              ) ENGINE=InnoDB ' . $wpdb->get_charset_collate() . ';';

				$is_table_created = dbDelta( $sql );
				update_option( 'bsd_log_table_created', '1.4' );
			}
		} catch ( \Exception $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[BSD Split Pay for Stripe Connect Activation] Error creating database table: ' . $table_name ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		}

		$charset_collate = $wpdb->get_charset_collate();
		$table_name      = $table_prefix . SPP_STRP_ACCNT_TABLE;
		try {
			// $table_name is the constant account table ($wpdb->prefix . SPP_STRP_ACCNT_TABLE); SHOW takes a constant identifier with no bindable user input.
			if ( $wpdb->get_var( "SHOW TABLES LIKE '" . $table_name . "'" ) != $table_name ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant table identifier, no user input.
				$sql = 'CREATE TABLE IF NOT EXISTS ' . $table_name . " (
                        bsd_sat_id bigint(20) NOT NULL AUTO_INCREMENT,
                        bsd_account_id varchar(55) DEFAULT '' NOT NULL,
                        bsd_account_name varchar(55) DEFAULT '' NOT NULL,
                        bsd_account_email varchar(255) DEFAULT '' NOT NULL,
                        bsd_account_mode varchar(10) DEFAULT '' NOT NULL,
                        PRIMARY KEY  (bsd_sat_id)
                    ) $charset_collate;";

				$is_table_created = dbDelta( $sql );
				if ( ! empty( $is_table_created ) ) {
					update_option( 'spp_account_id_table', '1.1' );
				}
			}
		} catch ( \Exception $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( '[BSD Split Pay for Stripe Connect Activation] Error creating database table: ' . $table_name ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		// SC-7438: one current-site reconciler owns this table. The activation
		// loop above remains responsible for switching blogs on multisite.
		\SplitPay\Core\ConnectedIdSchemaReconciler::reconcile();

		// One reconciler owns fresh installs and upgrades. Its true result proves
		// both ledger tables have the required schema, indexes, and InnoDB engine.
		// Versioned proof supersedes the legacy boolean that could be written
		// after only the first table was created.
		require_once __DIR__ . '/admin/plugin-updates/migrations/migration-383.php';
		if ( true === \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\db_migration_383( $table_prefix ) ) {
			update_option( 'bsd_split_pay_383_vendor_debt_ledger', '1.1' );
		} else {
			delete_option( 'bsd_split_pay_383_vendor_debt_ledger' );
		}
	}
}

if ( ! function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\Inc\bsd_scsp_initialize_new_multisite_blog' ) ) {
	/**
	 * Initialize Split Pay tables for a site created after network activation.
	 *
	 * WordPress fires wp_initialize_site after its own site tables exist. A
	 * site-active copy must not initialize other sites, so the callback verifies
	 * that this exact plugin file is network-active before switching blogs.
	 *
	 * @since 3.8.2
	 * @param \WP_Site $new_site Newly initialized site.
	 * @return void
	 */
	function bsd_scsp_initialize_new_multisite_blog( $new_site ) {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ! is_object( $new_site ) ) {
			return;
		}

		$plugin_file    = dirname( __DIR__ ) . '/bsd-split-pay-stripe-connect-woo.php';
		$plugin_basename = plugin_basename( $plugin_file );
		$network_active = get_site_option( 'active_sitewide_plugins', array() );
		if ( ! is_array( $network_active ) || ! isset( $network_active[ $plugin_basename ] ) ) {
			return;
		}

		$blog_id = isset( $new_site->blog_id ) ? (int) $new_site->blog_id : 0;
		if ( $blog_id < 1 ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		switch_to_blog( $blog_id );
		try {
			create_plugin_tables();
		} finally {
			restore_current_blog();
		}
	}
}
