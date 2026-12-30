<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\OrderGiftCard;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Formatting and writing helper for private WooCommerce order notes (always using masked gift card codes).
 */
final class OrderNotes {
    public static function add( WC_Order|int $order, string $note, bool $is_added_by_user = false ): void {
        $order = is_int( $order ) ? wc_get_order( $order ) : $order;

        // Ignore silently if the order has already been permanently deleted while background cleanup ran.
        if ( $order instanceof WC_Order ) {
            $order->add_order_note( self::format( $note ), 0, $is_added_by_user );
        }
    }

    /**
     * @param string $message A message with the masked code (%1$s), the amount (%2$s) and the transaction ID (%3$s)
     */
    public static function add_for_gift_card( OrderGiftCard $gift_card, string $message, string $transaction_id ): void {
        self::add( $gift_card->order_id, sprintf(
            $message,
            $gift_card->masked_code,
            self::format_amount( $gift_card->amount_cents, $gift_card->currency ),
            $transaction_id
        ) );
    }

    public static function format( string $note ): string {
        /* translators: %s: message */
        return sprintf( __( 'Gifty: %s', 'gifty-woocommerce' ), $note );
    }

    public static function format_amount( int $cents, string $currency ): string {
        return html_entity_decode( wp_strip_all_tags( wc_price( $cents / 100, [ 'currency' => $currency ] ) ), ENT_QUOTES, 'UTF-8' );
    }

    /**
     * @param OrderGiftCard[] $gift_cards
     */
    public static function format_codes( array $gift_cards ): string {
        return implode( ', ', array_map( fn( OrderGiftCard $gift_card ): string => $gift_card->masked_code, $gift_cards ) );
    }
}
