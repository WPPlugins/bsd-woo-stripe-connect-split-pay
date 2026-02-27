=== Split Pay – Stripe Connect Split Payments & Multi-Vendor Marketplace for WooCommerce ===
Contributors: gauchoplugins, brandonfire, freemius
Donate link: https://splitpayplugin.com
Tags: stripe connect, split payments, multi-vendor marketplace, vendor payout, woocommerce marketplace
Requires at least: 5.2.3
Tested up to: 6.9
Stable tag: 3.6.0
Requires PHP: 7.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0

The #1 Stripe Connect split payments plugin for WooCommerce. Automatically split payments, manage vendor payouts, and build a multi-vendor marketplace.

== Description ==

**Split Pay** is the leading WooCommerce split payments plugin powered by **Stripe Connect**. Automatically split WooCommerce payments between your platform and one or more connected Stripe accounts — perfect for **multi-vendor marketplaces**, **vendor payouts**, **commission management**, and **business partner revenue sharing**.

Whether you're building a multi-vendor marketplace, managing supplier payments, running an affiliate storefront, or sharing revenue with business partners, Split Pay handles the entire payment splitting workflow so you can focus on growing your store.

### How It Works

Split Pay integrates with the [WooCommerce Stripe Payment Gateway](https://wordpress.org/plugins/woocommerce-gateway-stripe/) and uses the **Stripe Connect Transfers API** to automatically route a percentage or fixed amount of every WooCommerce sale to one or more connected Stripe accounts. Transfers appear in the Stripe Dashboard and are fully trackable from your WordPress admin.

### Who Is Split Pay For?

* **Multi-vendor marketplace** owners who need automatic vendor payouts
* **Business partnerships** where revenue is shared between parties
* **Supplier and vendor relationships** with automated commission payments
* **Affiliate or referral storefronts** that split sales with partners
* **Service platforms** that distribute payments to service providers
* **Subscription businesses** that share recurring revenue with vendors

### Required Plugins

* [WooCommerce](https://wordpress.org/plugins/woocommerce/)
* [WooCommerce Stripe Payment Gateway](https://wordpress.org/plugins/woocommerce-gateway-stripe/)

### Other Requirements

* Minimum transfer amount of $1 per Stripe limitations
* Transfers between Stripe accounts in the same country/region (cross-border support coming soon)
* Proper Stripe Webhook configuration with API keys and Webhook Signing Secret

---

## 🆓 Free Features

### ％ PERCENTAGE-BASED SPLIT PAYMENTS
Transfer a percentage of every WooCommerce sale to a single connected Stripe account. Define a global split percentage and every payment is automatically divided — no manual payouts required.

### 💱 CURRENCY AGNOSTIC PAYMENTS
Accept payments in any currency supported by Stripe and WooCommerce. Split payment calculations happen automatically regardless of your store currency — USD, EUR, GBP, AUD, CAD, and 100+ more.

### 🔧 EASY SETUP WITH GUIDED CONFIGURATION
Built-in setup checks validate your Stripe API keys, webhook configuration, and connected account settings. Get up and running with split payments in minutes, not hours.

---

## ⭐ PRO Features

### 🔀 SPLIT PAYMENTS ACROSS MULTIPLE VENDOR ACCOUNTS
Split WooCommerce payments across multiple connected Stripe accounts simultaneously. Onboard unlimited vendors, suppliers, or service providers and configure individual transfer amounts for each connected account.

### 🏢 VENDOR ONBOARDING & SELF-REGISTRATION
Invite vendors directly or let them self-register through a dedicated vendor registration page. Vendors connect their Stripe account to your platform with a single click — no technical configuration needed. Assign any WordPress user role as a vendor role for maximum flexibility.

### 🔍 PRODUCT-LEVEL COMMISSION RATES
Set transfer percentages globally or override them at the product level. For example, split all sales at 10% globally, but set Product A at 20% and Product B at 5%. Fine-grained commission control for every product in your catalog.

### 📊 GLOBAL & PRODUCT-LEVEL FIXED AMOUNT TRANSFERS
Configure fixed transfer amounts globally or per product. Transfer $5 from every sale, or set $10 for Product X and $25 for Product Y. Mix and match with percentage-based splits across your store.

### 🃏 COMBINE PERCENTAGES AND FIXED AMOUNTS
Use percentage-based commissions for some products and fixed-amount payouts for others — all in the same store. Transfer $10 from Product X sales and 25% from Product Y sales simultaneously.

### 🍒 VARIABLE PRODUCT SUPPORT
Full support for WooCommerce variable products. Set unique transfer values, transfer types, and connected accounts for each product variation. Percentages and fixed amounts can be combined across variations.

### 🔁 WOOCOMMERCE SUBSCRIPTIONS SUPPORT
Fully compatible with the official [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) plugin. Every recurring subscription payment automatically triggers the same split payment transfer — so recurring revenue is shared with your connected vendors or partners on every billing cycle.

### 🚢 SHIPPING FEE TRANSFERS
Transfer a percentage or fixed amount of shipping fees to connected vendor accounts. Ideal for marketplaces where vendors handle their own product fulfillment and shipping.

### 💸 TAX TRANSFERS
Transfer 100% of collected taxes to connected vendor accounts, or transfer partial taxes proportionally based on product-level transfer values. Full control over how tax revenue is distributed.

### 💳 ALL STRIPE PAYMENT METHODS SUPPORTED
Works with every payment method available in WooCommerce Stripe Gateway — credit cards, debit cards, Apple Pay, Google Pay, SEPA, iDEAL, Bancontact, and more. Deferred payment methods automatically wait for settlement before transferring.

### ↩️ AUTOMATIC REFUND HANDLING
When a WooCommerce refund is processed, Split Pay automatically reverses the proportional transfer amounts to each connected vendor account. Supports both full and partial refunds with detailed order notes.

### 🔄 RETRY FAILED TRANSFERS
Encountered a failed transfer? Use the "Retry Transfers" order action to reprocess transfers directly from the WooCommerce order edit screen. No need to manually recreate transfers in Stripe.

### 📃 TRANSFER DASHBOARD & CSV EXPORT
The Transfers tab in your WordPress admin displays a complete history of all split payment transactions with filtering, search, and pagination. Export your transfer data to CSV for accounting, reporting, or reconciliation.

### ⏩ HIGH-PERFORMANCE ORDER STORAGE (HPOS) COMPATIBLE
Fully tested and compatible with WooCommerce High-Performance Order Storage. Rest assured that all your split payment transfers work reliably at scale with the latest WooCommerce architecture.

### 🕜 BULK EDITOR FOR PRODUCTS
Manage transfer settings for hundreds or thousands of products with a spreadsheet-style bulk editor. Filter by category, product name, SKU, or attributes — then update transfer values and connected accounts in bulk.

### ✉️ TRANSFER CONFIRMATION EMAILS
Automatically send transfer confirmation emails detailing every split payment amount, links to transfers in the Stripe Dashboard, and any failures that occurred. Keep stakeholders informed on every transaction.

### 🛡️ ROBUST SETUP VALIDATION
API key format validation, incomplete configuration warnings, high transfer percentage alerts (97%+), and connected account country mismatch detection. Catch configuration issues before they affect your payments.

### 🔌 DEVELOPER-FRIENDLY WITH HOOKS & FILTERS
Extensive WordPress filter hooks for customizing transfer behavior — modify transfer metadata, override connected accounts, adjust calculations, and integrate with custom workflows. Full documentation available for developers.

---

### 🌱 [WEBSITE & PRICING](https://splitpayplugin.com/)
### 📕 [DOCUMENTATION](https://docs.splitpayplugin.com/)
### 💬 [SUPPORT](https://wordpress.org/support/plugin/bsd-woo-stripe-connect-split-pay/)

---

### Compatibility

* **WooCommerce Subscriptions** — Recurring split payments for subscription products
* **WooCommerce HPOS** — High-Performance Order Storage fully supported
* **WooCommerce Bundles** — Split payments work with bundled products
* **Advanced Product Fields** — Compatible with custom product field plugins
* **WordPress Multisite** — Supports multisite installations

---

## GAUCHO PLUGINS PORTFOLIO

**[Payment Page](https://wordpress.org/plugins/payment-page/)**: Accept payments in a beautiful payment form in less than 60 seconds.

**[Split Pay Plugin](https://wordpress.org/plugins/bsd-woo-stripe-connect-split-pay/)**: Split WooCommerce payments across multiple connected Stripe accounts.

**[Login for Stripe Customer Portal](https://wordpress.org/plugins/login-stripe-customer-portal/)**: Create an account login area for your Stripe customers.

**[Gyta Buyback](https://wordpress.org/plugins/gyta-buyback/)**: Create a trade-in / buyback business using WooCommerce.

**[Version Info](https://wordpress.org/plugins/version-info/)**: Show WP, PHP, MySQL & Web Server Versions in the WP-Admin Dashboard.

**[China Payments Plugin](https://wordpress.org/plugins/wp-stripe-global-payments/)**: Accept WeChat Pay and Alipay payments from Chinese customers.

**[Blocked in China](https://wordpress.org/plugins/blocked-in-china/)**: Check if your website is available in the Chinese mainland.

== Installation ==

1. Upload `bsd-split-pay-stripe-connect-woo.zip` through the **Plugins > Add New > Upload** menu in WordPress.
2. Click **Activate** to enable the plugin.
3. Navigate to **WooCommerce > Split Payments** to configure your Stripe Connect settings.
4. Add your Stripe Connected Account ID and set your global transfer percentage or fixed amount.
5. Process a test payment to verify your split payment configuration.
6. Check out our [documentation](https://docs.splitpayplugin.com) for detailed setup guides and configuration options.

== Frequently Asked Questions ==

= What is Split Pay and how does it work? =

Split Pay is a WooCommerce plugin that uses the Stripe Connect Transfers API to automatically split payments between your Stripe platform account and one or more connected Stripe accounts. When a customer makes a purchase, the payment is collected by your platform and a configured percentage or fixed amount is automatically transferred to the connected vendor account(s).

= What plugins are required for Split Pay to work? =

Split Pay requires two plugins: [WooCommerce](https://wordpress.org/plugins/woocommerce/) (the eCommerce platform) and [WooCommerce Stripe Payment Gateway](https://wordpress.org/plugins/woocommerce-gateway-stripe/) (for processing Stripe payments). Both are free and available on WordPress.org.

= Can I use Split Pay to build a multi-vendor marketplace on WooCommerce? =

Yes! Split Pay is designed to power multi-vendor marketplaces on WooCommerce. With the Pro version, you can onboard multiple vendors, allow them to self-register and connect their Stripe accounts, set product-level commissions, and automatically split every payment across vendor accounts. It's the fastest way to launch a WooCommerce marketplace with Stripe Connect.

= What payment methods are supported for split payments? =

Split Pay supports every payment method available through the WooCommerce Stripe Payment Gateway, including credit cards, debit cards, Apple Pay, Google Pay, SEPA Direct Debit, iDEAL, Bancontact, and more. Deferred payment methods automatically wait for settlement before the transfer is processed.

= Does Split Pay work with WooCommerce Subscriptions? =

Yes, Split Pay is fully compatible with the official WooCommerce Subscriptions plugin. When a subscription renewal payment is processed, the same split payment transfer is automatically triggered — so recurring revenue is shared with your connected vendors or partners on every billing cycle.

= Can I set different commission rates for different products? =

Absolutely. With Split Pay Pro, you can set transfer percentages or fixed amounts globally and then override them at the product level. You can even set different transfer values for each variation of a variable product. Mix percentage-based and fixed-amount commissions across your entire product catalog.

= How do vendors connect their Stripe account to my WooCommerce store? =

Vendors can self-register through a dedicated vendor registration page or be invited by the store admin. Once registered, vendors see a "Connect with Stripe" button on their dashboard page. Clicking it initiates the Stripe Connect onboarding flow — no technical setup required from the vendor. You can assign any WordPress user role as a vendor role.

= Does Split Pay handle refunds automatically? =

Yes. When you process a full or partial refund in WooCommerce, Split Pay Pro automatically calculates the proportional transfer amount and reverses it from each connected vendor account. Detailed notes about the reversal are added to the WooCommerce order for a complete audit trail.

= What happens if a transfer fails? =

If a transfer fails due to a Stripe error or configuration issue, Split Pay logs the failure and adds a note to the WooCommerce order. With Pro, you can use the "Retry Transfers" order action to reprocess failed transfers directly from the order edit screen — no need to log into the Stripe Dashboard.

= Can I transfer shipping fees and taxes to vendor accounts? =

Yes. Split Pay Pro allows you to transfer a percentage or fixed amount of shipping fees to connected vendor accounts. You can also transfer 100% of collected taxes or distribute taxes proportionally based on each product's transfer value — giving you full control over how fees and taxes are shared with vendors.

= Is Split Pay compatible with WooCommerce High-Performance Order Storage (HPOS)? =

Yes, Split Pay is fully tested and compatible with WooCommerce HPOS (High-Performance Order Storage). Whether you're using the legacy post-based storage or the new HPOS tables, split payments work reliably.

= Can I export my transfer history? =

Yes. The Transfers tab in your WordPress admin dashboard shows a complete log of all split payment transactions. You can filter by Stripe mode (test or live), search for specific transfers, and export the full dataset to CSV for accounting, bookkeeping, or reconciliation.

= What is the minimum transfer amount? =

The minimum transfer amount is $1 (or equivalent in your currency), which is a limitation set by Stripe. Transfer amounts below this threshold cannot be processed.

= Can I split payments to Stripe accounts in different countries? =

Currently, Stripe Connect transfers can only be made between accounts in the same country or region, though payments can be accepted in any Stripe-supported currency. Cross-border transfer support is on our roadmap for a future release.

= Is there a bulk way to manage transfer settings for many products? =

Yes. Split Pay Pro includes a spreadsheet-style bulk editor that lets you filter products by category, name, SKU, or attributes, and then update transfer values and connected accounts for multiple products at once. It's designed for stores with hundreds or thousands of products.

= Does Split Pay work with WooCommerce Bundles or other product types? =

Yes. Split Pay is compatible with WooCommerce Bundles and supports simple, variable, and third-party product types. The plugin integrates at the order level, so it works with most WooCommerce product configurations.

= Where can I find documentation and setup guides? =

Full documentation including setup guides, configuration tutorials, webhook setup instructions, and troubleshooting is available at [docs.splitpayplugin.com](https://docs.splitpayplugin.com/). For plugin support, visit the [WordPress.org support forum](https://wordpress.org/support/plugin/bsd-woo-stripe-connect-split-pay/).

== Screenshots ==

* Multiple Connected Accounts — Split payments across multiple vendor Stripe accounts
* Product-level Transfers — Set unique commission rates per product
* Transfer Shipping Fees — Route shipping revenue to vendor accounts
* View Transfers — Track all split payment transactions in your WordPress admin
* Onboarding Vendors — Vendors connect their Stripe account with one click

== Changelog ==

= 3.6.0 =
* Payment methods — All WooCommerce Stripe methods supported; deferred methods wait for settlement.
* Refund handling (PRO) — Automatic proportional transfer reversals on WooCommerce refunds.
* Retry transfers (PRO) — New order action to retry failed transfers.
* Currency checks — Warnings when connected accounts are in a different country than the platform.
* Vendor roles (PRO) — Use any WordPress role instead of a single custom role.
* Setup checks — API key format validation, incomplete-config notices, and 97%+ transfer percentage warning.

See our full changelog in our [documentation](https://docs.splitpayplugin.com/support/changelog).

== Upgrade Notice ==
