<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

use Gifty\WooCommerce\GiftCardManager;
use Gifty\WooCommerce\Ledger\LedgerDatabase;
use Gifty\WooCommerce\OrderReader;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Versions 2.0.0 up to and including 2.0.5 stored the gift cards of an order with the order item that has the same ID as the
 * order. This moves them to the order itself. The data of refunds stays there, LegacyImporter reads it.
 */
class Migration_2 extends LedgerDatabase implements MigrationInterface {
    private const BATCH_SIZE = 75;

    /**
     * @param int $position The ID of the last metadata
     */
    public function migrate( int $position ): ?int {
        global $wpdb;

        // Orders without gift cards can have an empty list. Skip those, because loading all orders takes too much memory.
        $order_ids = array_column( $this->get_rows(
            "SELECT meta_id, order_item_id AS order_id FROM {$wpdb->prefix}woocommerce_order_itemmeta
            WHERE meta_key = %s AND meta_value <> 'a:0:{}' AND meta_id > %d ORDER BY meta_id LIMIT %d",
            GiftCardManager::META_KEY,
            $position,
            self::BATCH_SIZE
        ), 'order_id', 'meta_id' );

        Migrator::migrate_orders( array_map( 'intval', $order_ids ), function ( int $order_id ): void {
            $order = wc_get_order( $order_id );

            if ( $order instanceof WC_Order ) {
                $this->migrate_order( $order );
            }
        } );

        return array_key_last( $order_ids );
    }

    /**
     * @throws \Throwable
     */
    private function migrate_order( WC_Order $order ): void {
        $gift_cards = wc_get_order_item_meta( $order->get_id(), GiftCardManager::META_KEY );

        foreach ( is_array( $gift_cards ) ? $gift_cards : [ null ] as $gift_card ) {
            if ( ! is_string( $gift_card['id'] ?? null ) ) {
                throw new \UnexpectedValueException( 'The gift cards can\'t be read' );
            }
        }

        $order->update_meta_data( GiftCardManager::META_KEY, $gift_cards );
        $order->save();

        // WooCommerce does not report an error of the database
        if ( OrderReader::reload( $order->get_id() )?->get_meta( GiftCardManager::META_KEY, true, 'edit' ) !== $gift_cards ) {
            throw new \RuntimeException( 'The gift cards could not be saved' );
        }

        wc_delete_order_item_meta( $order->get_id(), GiftCardManager::META_KEY );
    }
}
