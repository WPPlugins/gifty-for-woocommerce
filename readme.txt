=== Gifty for WooCommerce ===
Contributors: jeroengifty
Tags: gifty, cadeaubon, cadeaukaart, woocommerce, gift card
Text Domain: gifty-woocommerce
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 2.2.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept your own gift cards—issued and managed with Gifty—as a payment method in WooCommerce.

== Description ==

[Gifty for WooCommerce](https://gifty.nl) connects your WooCommerce store to Gifty so customers can pay with your own gift cards in the cart and checkout.

Gift cards are applied as payments rather than discounts, so product totals and VAT remain accurate. If a gift card does not cover the full order, customers simply pay the remainder with any regular payment method.

== External services ==

This plugin connects to the Gifty API (`https://api.gifty.nl`) to validate, reserve, charge, release, and refund gift cards. Accepting gift cards requires this connection.

When a gift card is used, the plugin sends the card code, amount, currency, order number, store language, and plugin/WooCommerce/PHP versions to Gifty. Refund requests also include the refund reason you enter. Customer details such as name and address are never sent.

Service provider: Gifty B.V. — [Terms and conditions](https://gifty.nl/en/terms-and-conditions) | [Privacy policy](https://gifty.nl/en/privacy-policy).

== Frequently Asked Questions ==

= How do customers apply a gift card? =

Through the gift card form on the classic cart and checkout pages (or optionally via WooCommerce's coupon field). Both options can be toggled in the plugin settings.

= Can I sell gift cards with this plugin? =

No, this plugin is for accepting your gift cards at checkout. To sell your own gift cards online with Gifty, install the [Gifty Order Module plugin](https://nl.wordpress.org/plugins/gifty/).

= My store is behind Cloudflare or a proxy. Do I need to change anything? =

Code lookups are rate-limited per visitor IP address. Behind a proxy or CDN, all visitors may share the proxy's IP unless your host forwards the real client IP. On Cloudflare, you can add this to `wp-config.php` (only if your site is not directly reachable outside Cloudflare):

`if ( isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) { $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP']; }`

= An order with a gift card is on hold. What should I do? =

Hold off on shipping and open the order to see the exact notice. If Gifty was temporarily unreachable, the plugin retries automatically and processes the order once it succeeds. If a gift card amount is missing (for example after a late payment), you can either continue processing without that amount or refund the remaining payment and cancel the order.

= How can I find the order for a Gifty transaction? =

Search WooCommerce orders by Gifty transaction ID (`tr_...`) or gift card ID (`gc_...`). For security reasons, full gift card codes are not stored and cannot be searched.

= How do I temporarily stop accepting gift cards? =

Disable **Accept gift cards** under **WooCommerce → Settings → Integrations → Gifty** instead of deactivating the plugin. Customers can no longer apply gift cards to new orders, while existing gift card orders continue to be charged and remain refundable. If the plugin was deactivated temporarily, open reservations are reconciled automatically when you reactivate it.

= What happens to my data if I uninstall the plugin? =

The plugin's `gifty_*` database tables stay intact so your order and refund administration is preserved.

= Need help? =

Get in touch via our [contact page](https://gifty.nl/contact).

== Changelog ==

= 2.2.0 =
* Partial and multi-step gift card refunds (including on completed orders), while keeping the remaining gateway payment refundable
* Gift cards are now charged as soon as payment completes (instead of on `completed`), with automatic retry/on-hold handling and automatic reservation release for unpaid orders
* Dedicated database tables for gift cards and refunds, with automatic background migration of existing orders (no changes to order status, stock, or customer emails)
* Search WooCommerce orders by Gifty transaction (`tr_`) or gift card (`gc_`) ID
* Express checkout (Store API) support, `gift_cards` field in the WooCommerce REST API and webhooks, and native gift card display on Mollie payment pages
* Improved payment security and reliability: stricter payment verification, chargeback protection, rate limiting, isolated hook error handling (so unexpected errors never block regular checkouts), a setting to pause new gift card payments without affecting existing orders, and masking of legacy v1 codes in orders and order notes
* Fixes for WooCommerce Analytics revenue reporting, currency validation, and classic order storage refunds
* Gift cards are now deducted exactly once, and never from subscription renewals, when another plugin recalculates the cart or order (e.g. WooCommerce Tax, Discount Rules, or WooCommerce Subscriptions)
* Updated Gifty SDK and raised minimum PHP requirement to 8.1 (with PHP 8.6 support)

= 2.1.1 =
* Updated dependencies including the Gifty PHP SDK

= 2.1.0 =
* Added a PHP API for third-party plugins and themes to read applied gift cards on an order

= 2.0.6 =
* Fixed storage of gift card metadata on orders instead of order items

= 2.0.5 =
* Removed external jQuery BlockUI dependency

= 2.0.4 =
* Moved migrations to Action Scheduler background processing
* Added option to accept gift cards in the coupon field
* Hide front-end gift card fields when no API key is configured

= 2.0.3 =
* Fixed namespace/path capitalization on case-sensitive Linux servers

= 2.0.2 =
* Updated third-party dependencies

= 2.0.1 =
* Updated documentation and versioning

= 2.0.0 =
* Apply gift cards as payments instead of coupon discounts
* Added dedicated cart/checkout gift card form, WooCommerce Refunds, Analytics, HPOS, and WooCommerce Gift Cards compatibility
* Raised minimum PHP requirement to 8.0 and updated the Gifty PHP SDK

= 1.1.0 =
* Added code formatting, fixed bulk order updates, and improved empty-balance error handling

= 1.0.6 =
* Updated the Gifty PHP SDK

= 1.0.5 =
* Updated the Gifty PHP SDK

= 1.0.4 =
* Updated the Gifty PHP SDK

= 1.0.3 =
* Improved automated release build process

= 1.0.2 =
* Added missing translations for error messages

= 1.0.1 =
* Lowered minimum PHP version from 7.3 to 7.2

= 1.0.0 =
* Initial release
