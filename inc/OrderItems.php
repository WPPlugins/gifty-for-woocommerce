<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use WC_Abstract_Order;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Exposes Gifty gift cards on WooCommerce orders in the format expected by third-party integrations:
 * - Virtual `gift_card` order items via `woocommerce_order_get_items` (e.g. for Mollie payment pages).
 * - The `gift_cards` REST API / webhook field on `shop_order` (e.g. for accounting integrations).
 *
 * Gift cards are treated as payment instruments, never discounts or fees, so order VAT stays unchanged.
 */
class OrderItems {
    const ITEM_TYPE = 'gift_card';
    const REST_FIELD = 'gift_cards';

    private GiftCardManager $gift_card_manager;

    public function __construct() {
        $this->gift_card_manager = new GiftCardManager();

        Hooks::add_filter( 'woocommerce_order_get_items', [ $this, 'add_order_items' ], 10, 3 );

        // Register late so we can wrap an existing `gift_cards` REST field if present.
        Hooks::add_action( 'rest_api_init', [ $this, 'register_rest_field' ], PHP_INT_MAX );
    }

    /**
     * Append virtual `gift_card` items when explicitly requested by item type.
     * Skipped when WooCommerce Gift Cards is active to avoid interfering with its own total calculations.
     *
     * @param array             $items
     * @param WC_Abstract_Order $order
     * @param string[]          $types
     *
     * @return array
     */
    public function add_order_items( $items, $order, $types ) {
        if ( ! in_array( self::ITEM_TYPE, (array) $types, true ) ||
             ! $order instanceof WC_Order ||
             class_exists( 'WC_Gift_Cards' ) ) {
            return $items;
        }

        // Use WooCommerce's `new:` key convention for unsaved in-memory items.
        foreach ( $this->get_order_items( $order ) as $index => $item ) {
            $items[ 'new:gift_cards' . $index ] = $item;
        }

        return $items;
    }

    /**
     * Register (or wrap) the `gift_cards` REST field on `shop_order`, preserving any existing plugin's callbacks and schema.
     */
    public function register_rest_field(): void {
        global $wp_rest_additional_fields;

        $existing = $wp_rest_additional_fields['shop_order'][ self::REST_FIELD ] ?? [];
        $get_existing = $existing['get_callback'] ?? null;
        $update_existing = $existing['update_callback'] ?? null;

        // Guard only Gifty's wrapper logic so errors thrown by another plugin's existing callback still reach the REST caller.
        $add = Hooks::guard( $this->add_to_rest_field( ... ) );
        $remove = Hooks::guard( $this->remove_from_rest_field( ... ) );

        register_rest_field( 'shop_order', self::REST_FIELD, array_merge( $existing, [
            'get_callback' => static function ( $data, ...$args ) use ( $get_existing, $add ) {
                $gift_cards = $get_existing ? $get_existing( $data, ...$args ) : ( $data[ self::REST_FIELD ] ?? null );

                return $add( $gift_cards ?? [], (int) ( $data['id'] ?? 0 ) );
            },
            'update_callback' => $update_existing ? static function ( $gift_cards, $order, ...$args ) use ( $update_existing, $remove ) {
                return $update_existing( $remove( $gift_cards, $order ), $order, ...$args );
            } : null,
            'schema' => $existing['schema'] ?? $this->get_rest_schema(),
        ] ) );
    }

    /**
     * @param mixed $gift_cards The gift cards of another plugin, which are left alone when they are not a list
     */
    private function add_to_rest_field( mixed $gift_cards, int $order_id ): mixed {
        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || ! is_array( $gift_cards ) || $gift_cards !== array_values( $gift_cards ) ) {
            return $gift_cards;
        }

        foreach ( $this->get_order_items( $order ) as $item ) {
            $gift_cards[] = [
                'id' => $item->get_giftcard_id(),
                'code' => $item->get_code(),
                'amount' => $item->get_amount(),
            ];
        }

        return $gift_cards;
    }

    /**
     * Strip Gifty entries before delegating a REST write to another plugin's `update_callback`
     * (API clients often echo back the full read payload when updating an order).
     */
    private function remove_from_rest_field( mixed $gift_cards, mixed $order ): mixed {
        if ( ! $order instanceof WC_Order || ! is_array( $gift_cards ) ) {
            return $gift_cards;
        }

        $codes = array_map( fn( OrderItemGiftCard $item ): string => $item->get_code(), $this->get_order_items( $order ) );

        return array_values( array_filter(
            $gift_cards,
            // The gift cards of the other plugin always have an ID, and can have the same last characters
            fn( $gift_card ): bool => ! ( is_array( $gift_card ) && ( $gift_card['id'] ?? null ) === 0 &&
                                          in_array( $gift_card['code'] ?? null, $codes, true ) )
        ) );
    }

    /**
     * @return OrderItemGiftCard[]
     */
    private function get_order_items( WC_Order $order ): array {
        $gift_cards = array_filter(
            $this->gift_card_manager->get_gift_cards_for_display( $order ),
            fn( SessionGiftCard $gift_card ): bool => $gift_card->get_amount_used() > 0
        );

        return array_values( array_map(
            fn( SessionGiftCard $gift_card ): OrderItemGiftCard => new OrderItemGiftCard( $gift_card, $order ),
            $gift_cards
        ) );
    }

    private function get_rest_schema(): array {
        return [
            'description' => 'List of gift cards used in this order.',
            'type' => 'array',
            'context' => [ 'view', 'edit' ],
            'readonly' => true,
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'description' => 'Gift card ID, always 0 for gift cards from Gifty.',
                        'type' => 'integer',
                        'context' => [ 'view', 'edit' ],
                        'readonly' => true,
                    ],
                    'code' => [
                        'description' => 'Masked gift card code.',
                        'type' => 'string',
                        'context' => [ 'view', 'edit' ],
                        'readonly' => true,
                    ],
                    'amount' => [
                        'description' => 'Amount used.',
                        'type' => 'number',
                        'context' => [ 'view', 'edit' ],
                        'readonly' => true,
                    ],
                ],
            ],
        ];
    }
}
