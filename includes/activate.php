<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc;

if (!function_exists('BSD_Split_Pay_Stripe_Connect_Woo\Inc\bsd_scsp_activate_plugin')) {
	function bsd_scsp_activate_plugin()
	{
		if (version_compare(get_bloginfo('version'), '5.0', '<')) {
			wp_die(__('You must update WordPress to use this plugin.', 'bsd-split-pay-stripe-connect-woo'));
		}

		/* global $wpdb, $bsd_stripe_account_tbl_ver;
		$bsd_stripe_account_tbl_installed_ver = get_option("bsd_stripe_account_tbl_ver");
		if ($bsd_stripe_account_tbl_installed_ver != $bsd_stripe_account_tbl_ver) {
			$charset_collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE IF NOT EXISTS " . $wpdb->prefix . BSD_SCSP_STRP_ACCNT_TABLE . " (
					bsd_sat_id bigint(20) NOT NULL AUTO_INCREMENT,
					bsd_account_id varchar(55) DEFAULT '' NOT NULL,
					bsd_account_name varchar(55) DEFAULT '' NOT NULL,
					PRIMARY KEY  (bsd_sat_id)
				) $charset_collate;";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta($sql);

			add_option('bsd_stripe_account_tbl_ver', $bsd_stripe_account_tbl_ver);
		} */
	}
}
