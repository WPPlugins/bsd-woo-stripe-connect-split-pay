=== Split Pay for Stripe Connect on Woocommerce ===
Contributors: brandonfire, gauchoplugins, freemius
Donate link: https://splitpayplugin.com
Tags: split, payments, stripe, connect, woocommerce
Requires at least: 5.2.3
Tested up to: 6.1
Stable tag: 3.2.4
Requires PHP: 7.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0

Split payments made in WooCommerce stores between a Stripe Connected Account and a Stripe Platform Account.

== Description ==

This plugin is used by Stripe Connect Platform accounts to transfer a percentage of WooCommerce sales to Stripe Connected Accounts. This is often referred to as "split-pay". Store owners have the ability to set the percentage of each sale to be transferred to a Stripe Connected Account.

**Required Plugins**

* WooCommerce
* WooCommerce Stripe Payment Gateway

**Free Features**

* Transfer a percentage of each sale to a connected Stripe account.
* Optionally exclude shipping before calculating the transfer amount.
* Optionally exclude taxes before calculating the transfer amount.
* Support for WooCommerce Subscriptions.

**PRO Features**

* Set custom transfer percentages at the product level.
* Transfer tab available in WordPress dashboard displaying a summary of all transactions.

🌱 [WEBSITE & PRICING](https://splitpayplugin.com/)

📕 [DOCUMENTATION](https://docs.splitpayplugin.com/)

== Installation ==

1. Upload "bsd-split-pay-stripe-connect-woo.zip" through the WordPress plugins menu.
2. Click **Activate**.
3. Navigate to **WooCommerce** > **Stripe Connect Split Pay** to configure options.
4. Check out our [documentation](https://docs.splitpayplugin.com) for additional information.

== Screenshots ==

* Plugin settings
* Product-level split percentages
* Amount transferred in Stripe

== Changelog ==

= 3.2.4 =
* Fixed pagination issue with transfers tab.
* Fixed multiple-quantity order miscalculations. 

= 3.2.3 = 
* Implemented Stripe Connect mechanism.
* Using checkout total by default for splitting percentage instead of Subtotal.
* General bug fixes and stability improvements. 

= 3.2.2 = 
* Sanizations and escapes for WordPress.org compliance. 
* Fixed bug preventing the saving of WooCommerce products. 

= 3.2.1 = 
* Updated Freemius SDK to v2.4.5.
* General bug fixes and security improvements. 

= 3.2.0 =
* Added a premium feature allowing administrators to configure different split percentages at the product level.
* Removed Exclude Shipping and Exclude Tax settings (plugin now automatically excludes both).

= 3.1.0 =
* Fixed a bug with the Exclude Shipping and Exclude Tax settings.
* Tested with WooCommerce 5.2.2.
* Tested with WordPress 5.7.1.

= 3.0.1 =
* Tested with WooCommerce 5.2.1.
* Minor tweaks to installation instructions and screenshot.

= 3.0.0 =
* Complete code refactor to streamline plugin.
* Tested with WooCommerce v5.2.
* Moved plugin settings menu.
* Added plugin link to documentation.
* Updated to use WooCommerce currency setting.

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
* Added plugin upgrade functionality to accommodate future database changes
* Created new transfer log database table
* Added instance of core WP table class
* Updated uninstall logic

= 2.3.0 =
* Added exception handling for Stripe Connected Account not found ("No such destination")
* Enhanced so we will only process a webhook if the statement descriptor configured in WooCommerce > Settings > Payments matches the statement descriptor returned in the webhook response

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


