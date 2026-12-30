# Gifty for WooCommerce
[![CI](https://github.com/giftyhq/plugin-woocommerce/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/giftyhq/plugin-woocommerce/actions/workflows/ci.yml)

Accept your own gift cards—issued and managed with [Gifty](https://gifty.nl)—as a payment method in WooCommerce. Customers enter their gift card code on the classic cart or checkout page; if the balance does not cover the full order, they pay the remainder with any regular payment method.

## Setup
1. Install and activate the plugin in WordPress.
2. Configure your Gifty API key under **WooCommerce → Settings → Integrations → Gifty**.

Requires PHP 8.1+, WordPress 6.2+, and WooCommerce 8.2+.

## Developer Integration

### PHP API
Retrieve gift card payments and refunds for reporting or accounting:

```php
if ( class_exists( \Gifty\WooCommerce\Shared\V1\Api::class ) ) {
    $api = new \Gifty\WooCommerce\Shared\V1\Api();

    $gift_cards     = $api->get_gift_cards_applied_to_order( $order_id );
    $total_paid     = $api->get_total_applied_gift_card_amount( $order_id );
    $total_refunded = $api->get_total_refunded_gift_card_amount( $order_id );
}
```

### WooCommerce REST API & Webhooks
Orders expose a read-only `gift_cards` array (compatible with the WooCommerce Gift Cards format):

```json
{
  "total": "6.76",
  "gift_cards": [
    { "id": 0, "code": "XXXXXXXXXXXXABCD", "amount": 3.87 }
  ]
}
```

- Gift cards are payments, not discounts: order line items and VAT stay unchanged, and `total` is the remaining payable amount (`line items = total + gift_cards`).
- `id` is always `0` and `code` is masked.

### Order Items
`$order->get_items( 'gift_card' )` returns in-memory gift card items exposing `get_code()`, `get_amount()`, and `get_name()`. These items are not persisted and are omitted when the WooCommerce Gift Cards plugin is active.

## Development
Integration tests run against real WordPress and WooCommerce installations with a mocked Gifty API:

```bash
composer install && npm ci
bash bin/install-wp-tests.sh <db-name> <db-user> <db-pass>
composer run-script test
GIFTY_TESTS_ORDER_STORAGE=posts composer run-script test
npm run test:unit
```

- Use a dedicated test database — the suite wipes it on every run.
- Set `WC_VERSION=8.2.0` before `install-wp-tests.sh` to test against a specific WooCommerce version.
- Register all WordPress/WooCommerce hooks through `Gifty\WooCommerce\Hooks` so unexpected errors stay isolated from regular checkouts (covered by `tests/test-isolation.php`).

## Support & License
- Support: [gifty.nl/contact](https://gifty.nl/contact)
- License: [GPLv2 or later](https://www.gnu.org/licenses/gpl-2.0.html)
