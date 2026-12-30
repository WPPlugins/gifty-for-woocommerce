<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Gifty\WooCommerce\Ledger\GiftCardRefund;
use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Migration\Migrator;
use WC_Abstract_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Manages applied gift cards in the customer's WooCommerce session and builds read-only SessionGiftCard
 * views of committed order gift cards (backed by OrderLedger and RefundLedger) for templates and integrations.
 */
class GiftCardManager {
    const SESSION_KEY = 'gifty_applied_gift_cards';

    // Pre-gift-card cart total saved during totals calculation; cleared when no gift cards are applied.
    const SESSION_TOTAL_KEY = 'gifty_original_cart_total';

    // Legacy order meta key used prior to 2.2.0 (migrated into ledger tables by LegacyImporter).
    const META_KEY = '_gifty_applied_gift_cards';

    // Currency of the currently applied session gift cards (all cards in a session share one currency).
    const SESSION_CURRENCY_KEY = 'gifty_gift_card_currency';

    // Whether unreadable session data was discarded in this request, so the customer has not seen the new total yet.
    private static bool $is_session_discarded = false;

    // Whether the default checkout page has the block of WooCommerce, per site of a network.
    private static array $is_checkout_block_used = [];

    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;

    public function __construct() {
        $this->ledger = new OrderLedger();
        $this->refund_ledger = new RefundLedger( $this->ledger );
    }

    /**
     * Apply a gift card to the cart. Gift cards in another currency were applied before the customer changed the
     * currency of the shop, and can't be combined with this one.
     */
    public function add_gift_card_to_session( SessionGiftCard $gift_card, string $currency ): void {
        if ( $this->get_session_currency() !== $currency ) {
            $this->destroy_session();
        }

        WC()->session->set( self::SESSION_CURRENCY_KEY, $currency );
        $this->upsert_gift_card_to_session( $gift_card );
    }

    public function upsert_gift_card_to_session( SessionGiftCard $gift_card ): void {
        $session_data = WC()->session->get( self::SESSION_KEY, [] );
        $session_data[ $gift_card->get_id() ] = $gift_card->toArray();
        WC()->session->set( self::SESSION_KEY, $session_data );
    }

    public function remove_gift_card_from_session( string $gift_card_id ): void {
        $session_data = WC()->session->get( self::SESSION_KEY, [] );
        unset( $session_data[ $gift_card_id ] );
        WC()->session->set( self::SESSION_KEY, $session_data );
    }

    public function session_has_gift_card( string $gift_card_id ): bool {
        $session_data = WC()->session->get( self::SESSION_KEY, [] );

        return isset( $session_data[ $gift_card_id ] );
    }

    /**
     * Whether the customer applied a gift card, also when it can't be used in the current checkout
     */
    public function has_gift_cards(): bool {
        return ! empty( WC()->session?->get( self::SESSION_KEY ) );
    }

    /**
     * The code of a gift card is only known as long as the customer has the gift card in the cart
     *
     * @return array<string, string> With the ID of the gift card as the key
     */
    public function get_codes_from_session(): array {
        return array_column( WC()->session?->get( self::SESSION_KEY, [] ) ?? [], 'code', 'id' );
    }

    public function destroy_session(): void {
        WC()->session?->__unset( self::SESSION_KEY );
        WC()->session?->__unset( self::SESSION_CURRENCY_KEY );
        WC()->session?->__unset( self::SESSION_TOTAL_KEY );
    }

    /**
     * Build SessionGiftCard views (with refunded amounts) for a committed order from the ledger.
     *
     * @return array<string, SessionGiftCard> Keyed by Gifty gift card ID.
     * @throws LedgerException
     */
    public function get_gift_cards( WC_Abstract_Order $order ): array {
        if ( ! OrderReader::uses_gift_cards( $order ) || ! $this->ledger->get_attempt( $order->get_id() )?->is_committed() ) {
            return [];
        }

        $refunded = [];
        $gift_cards = [];

        foreach ( $this->refund_ledger->get_refunds_of_order( $order->get_id() ) as $refund ) {
            if ( $refund->state === GiftCardRefund::COMPLETED ) {
                $refunded[ $refund->order_gift_card_id ] = ( $refunded[ $refund->order_gift_card_id ] ?? 0 ) + $refund->amount_cents;
            }
        }

        foreach ( $this->ledger->get_gift_cards( $order->get_id() ) as $gift_card ) {
            // Without a reservation the whole amount is on the gift card again
            $is_released = in_array( $gift_card->state, [ OrderGiftCard::RELEASED, OrderGiftCard::REFUNDED ], true );
            $refunded_cents = $is_released ? $gift_card->amount_cents : ( $refunded[ $gift_card->id ] ?? 0 );

            $gift_cards[ $gift_card->gift_card_id ] = new SessionGiftCard(
                $gift_card->gift_card_id,
                // The full code is not stored with an order
                $gift_card->masked_code,
                $gift_card->balance_cents / 100,
                $gift_card->amount_cents / 100,
                $gift_card->masked_code,
                $gift_card->redeem_transaction_id,
                $gift_card->capture_transaction_id,
                $gift_card->release_transaction_id,
                min( $refunded_cents, $gift_card->amount_cents ) / 100,
                $gift_card->state
            );
        }

        return $gift_cards;
    }

    /**
     * Fail-soft wrapper around get_gift_cards() for read-only UI/REST rendering (logs errors and returns []).
     *
     * @return array<string, SessionGiftCard>
     */
    public function get_gift_cards_for_display( WC_Abstract_Order $order ): array {
        try {
            return $this->get_gift_cards( $order );
        } catch ( \Throwable $e ) {
            wc_get_logger()->error(
                sprintf( 'The gift cards of order %d could not be read: %s', $order->get_id(), $e->getMessage() ), [ 'source' => 'gifty' ]
            );

            return [];
        }
    }

    /**
     * @return array<string, SessionGiftCard>
     * @throws LedgerException
     */
    public function get_gift_cards_from_order( int $order_id ): array {
        $order = wc_get_order( $order_id );

        return $order ? $this->get_gift_cards( $order ) : [];
    }

    /**
     * Store gift cards with an order the way versions before 2.2.0 did, for the migrations of those versions. After this the
     * gift cards are moved to the tables: see LegacyImporter.
     *
     * @param int $order_id
     * @param SessionGiftCard[] $gift_cards
     */
    public function save_legacy_gift_cards( int $order_id, array $gift_cards ): void {
        $order = wc_get_order( $order_id );
        $order->update_meta_data( self::META_KEY, array_map(
            // Never store the full code with an order
            fn( SessionGiftCard $gift_card ): array => [ 'code' => $gift_card->get_masked_code() ] + $gift_card->toArray(),
            $gift_cards
        ) );
        $order->save();
    }

    /**
     * Return gift cards applied in the session, or [] if the shop currency changed or the current checkout
     * context does not support gift cards (the checkout block).
     *
     * Data that this version can't read (e.g. after a plugin update or rollback) is discarded, so the customer can enter the
     * code again. The balance is not affected.
     *
     * @return array<SessionGiftCard>
     */
    public function get_gift_cards_from_session(): array {
        $session_data = WC()->session?->get( self::SESSION_KEY, [] ) ?? [];

        if ( $session_data === [] ||
             $this->get_session_currency() !== get_woocommerce_currency() ||
             ! $this->are_gift_cards_supported() ) {
            return [];
        }

        try {
            return array_map( fn( array $data ): SessionGiftCard => new SessionGiftCard( ...$data ), $session_data );
        } catch ( \Error ) {
            $this->destroy_session();
            self::$is_session_discarded = true;
            wc_add_notice( __( 'Your gift card was removed from your cart. Please enter the code again.', 'gifty-woocommerce' ), 'notice' );

            return [];
        }
    }

    public function is_session_discarded(): bool {
        return self::$is_session_discarded;
    }

    private function get_session_currency(): string {
        // Sessions from before version 2.1.2 have no currency, all gift cards were in euros
        return WC()->session->get( self::SESSION_CURRENCY_KEY, 'EUR' );
    }

    /**
     * The gift cards that pay for the current total, with the amount that each of them pays
     *
     * @return array<SessionGiftCard>
     */
    public function get_gift_cards_for_order_total(): array {
        $this->update_amount_used_per_gift_card_for_order_total( $this->get_total_before_gift_cards() );

        return array_filter(
            $this->get_gift_cards_from_session(),
            fn( SessionGiftCard $gift_card ): bool => $gift_card->get_amount_used() > 0
        );
    }

    /**
     * The total of the cart before the gift cards
     */
    public function get_total_before_gift_cards(): float {
        return (float) ( WC()->session->get( self::SESSION_TOTAL_KEY ) ?? WC()->cart->get_total( 'edit' ) );
    }

    /**
     * Check whether gift cards are enabled in the current checkout context.
     *
     * The checkout decides this, because the checkout block can't show gift cards. The cart block can't do that either, but a
     * customer who applied a gift card in the classic checkout has to see and pay the same total everywhere: express buttons
     * use the Store API on the cart, on the checkout and on products.
     */
    public function are_gift_cards_supported(): bool {
        if ( ! Migrator::is_ledger_ready() ) {
            return false;
        }

        $is_supported = ! $this->is_checkout_block_used() || $this->is_classic_checkout();

        return (bool) apply_filters( 'gifty_wc_gift_cards_supported', $is_supported );
    }

    private function is_store_api_request(): bool {
        // Does not exist in the oldest WooCommerce versions that are supported
        if ( method_exists( WC(), 'is_store_api_request' ) ) {
            return WC()->is_store_api_request();
        }

        // Decode first, because sanitize_text_field() removes the encoded slashes of ?rest_route=%2Fwc%2Fstore
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- It is sanitized after that
        $request_uri = sanitize_text_field( rawurldecode( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );

        return str_contains( $request_uri, '/wc/store/' );
    }

    private function is_checkout_block_used(): bool {
        return self::$is_checkout_block_used[ get_current_blog_id() ] ??=
            class_exists( CartCheckoutUtils::class ) && CartCheckoutUtils::is_checkout_block_default();
    }

    /**
     * A shop with the checkout block can have a classic checkout on another page, for example from a funnel builder
     */
    private function is_classic_checkout(): bool {
        // phpcs:disable WordPress.Security.NonceVerification -- This only looks at the kind of request
        $ajax_action = sanitize_text_field( wp_unslash( $_GET['wc-ajax'] ?? '' ) );

        // The cart has a coupon field as well, but only the one of the checkout sends an email address (WooCommerce 9.0)
        if ( in_array( $ajax_action, [ 'update_order_review', 'checkout' ], true ) ||
             ( $ajax_action === 'apply_coupon' && isset( $_POST['billing_email'] ) ) ) {
            return true;
        }
        // phpcs:enable

        if ( $this->is_store_api_request() ) {
            $page_id = url_to_postid( (string) wp_get_raw_referer() );

            return $page_id !== 0 && has_shortcode( (string) get_post_field( 'post_content', $page_id ), 'woocommerce_checkout' );
        }

        return is_checkout() && ! is_page( wc_get_page_id( 'checkout' ) );
    }

    /**
     * Divide the total over the gift cards in the cart, in the order in which the customer added them
     */
    public function update_amount_used_per_gift_card_for_order_total( float $order_total ): void {
        // In cents, because amounts like 20.10 - 20.00 are not exact
        $remaining_cents = max( 0, (int) round( $order_total * 100 ) );

        // WooCommerce rounds the total of an order. Without decimals, a gift card of 4.50 can only pay 4 and the rest stays on it.
        $smallest_cents = 10 ** max( 0, 2 - wc_get_price_decimals() );

        foreach ( $this->get_gift_cards_from_session() as $gift_card ) {
            $cents = min( $gift_card->get_balance_in_cents(), $remaining_cents );
            $cents -= $cents % $smallest_cents;
            $remaining_cents -= $cents;

            $gift_card->set_amount_used( $cents / 100 );
            $this->upsert_gift_card_to_session( $gift_card );
        }
    }
}
