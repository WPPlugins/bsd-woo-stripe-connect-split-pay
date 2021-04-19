=== BSD Split Pay for Stripe Connect on Woo ===
Contributors: paulmiller3000, freemius
Donate link: https://battlestardigital.com
Tags: stripe connect, stripe connected accounts, transfers, woocommerce
Requires at least: 5.2.3
Tested up to: 5.7.1
Stable tag: 3.0.0
Requires PHP: 7.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0

Split payments made in WooCommerce stores between a Stripe Connected Account and a Stripe Platform Account.

== Description ==

This plugin is used by platform accounts to transfer a percentage of WooCommerce sales to Stripe Connected Accounts. This is often referred to as "split-pay". Store owners have the ability to set the percentage of each sale to be transferred to a Stripe Connected Account.

**What You Need**

* WooCommerce
* WooCommerce Stripe Payment Gateway

**Free Features**

* Transfer a percentage of each sale to a connected Stripe account.
* Optionally exclude shipping before calculating the transfer amount.
* Optionally exclude taxes before calculating the transfer amount.
* Support for WooCommerce Subscriptions.

**Pro Features**

* WordPress dashboard showing a summary of all transactions.

== Installation ==

1. Upload 'bsd-split-pay-stripe-connect-woo.zip' through the WordPress plugins menu.
2. Click **Activate**.
3. Navigate to **WooCommerce** > **Settings** > **Stripe Connect Split Pay** to configure options.
4. Check out our [documentation](https://www.battlestardigital.com/docs/bsd-split-pay-stripe-connect-woo/) for additional information.

== Screenshots ==
* [assets/screenshot-1.png Configuration]

== Changelog ==
= 2.6 =
* Complete code refactor to streamline plugin
* Tested with WooCommerce v5.2
* Moved plugin settings menu
* Added plugin link to documentation
* Updated to use WooCommerce currency setting

= 2.5.4 =
* Tested with WordPress 5.7
* Tested with WooCommerce 5.1

= 2.5.3 = 
* Tested with WordPress 5.5
* Tested with WooCommerce 4.3.2

= 2.5.2 =
* Updating licensing platform to Freemius

= 2.5.1 =
* Fix for plugin update banner

= 2.5.0 =
* Rewrote Stripe routine to handle multiple sites
* Some code refactoring for efficiency

= 2.4.3 =
* Added check to verify Stripe source ID matches existing WC ID
* Fixed update banner image

= 2.4.2 =
* Updated Transfer section total record count to include test/live mode filter

= 2.4.1 =
* Fixed WordPress support tag

= 2.4.0 =
* Implemented new Transfers section, including Stripe reference IDs
* Filter the Transfers section based on Stripe test mode vs live mode
* Removed old dashboard

= 2.3.1 =
* Pre-release for 2.4
* Added plugin upgrade functionality to accomodate future database changes
* Created new transfer log database table
* Added instance of core WP table class
* Updated uninstall logic

= 2.3.0 =
* Added exception handling for Stripe Connected Account not found ("No such destination")
* Enhanced so we will only process a webhook if the statemnt descriptor configured in WooCommerce > Settings > Payments matches the statement descriptor returned in the webhook response

= 2.2.1 =
* Fixed bug in webhook check

= 2.2 =
* Added plugin update checks for licensed instances

= 2.1 =
* Added licensing

= 2.0 =
* Moved from a stand-alone WordPress dashboard item to a tab inside WooCommerce Settings
* Merged features into standard WordPress plugin structure
* Sets WooCommerce Stripe Gateway as a plugin dependency
* Removed separate settings for Stripe keys and test/live mode; now gets those settings from the WooCommerce Stripe Gateway plugin
* Eliminated custom styles
* Added an option to exclude sales tax from transfer calculations

= 1.0 =
* Initial version of the plugin.

== Backlog ==

* Notify admin of exceptions
* Remove wp_options from v1 that are no longer in use
* Fix bug where settings notice doesn't immediately disappear after a statement descriptor is added
* Filter the Dashboard based on Stripe test mode vs live mode
* Enable verbose logging (?)
* Process and store Stripe transfer response
* Revise post meta logging to log request to Stripe for transfer and actual response
* Update readme with webhook instructions (transfer.created)