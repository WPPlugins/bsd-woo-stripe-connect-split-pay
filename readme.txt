=== Split Pay for Stripe Connect on Woocommerce ===
Contributors: brandonfire, gauchoplugins, freemius
Donate link: https://gauchoplugins.com
Tags: split, payments, stripe, connect, woocommerce
Requires at least: 5.2.3
Tested up to: 6.0
Stable tag: 3.2
Requires PHP: 7.0
License: GPLv3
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
* Set custom transfer percentages at the product level.

== Installation ==

1. Upload "bsd-split-pay-stripe-connect-woo.zip" through the WordPress plugins menu.
2. Click **Activate**.
3. Navigate to **WooCommerce** > **Stripe Connect Split Pay** to configure options.
4. Check out our [documentation](https://www.battlestardigital.com/docs/bsd-split-pay-stripe-connect-woo/) for additional information.

== Screenshots ==

* Plugin settings
* Product-level split percentages
* Amount transferred in Stripe

== Changelog ==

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

