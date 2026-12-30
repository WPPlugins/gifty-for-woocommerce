<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

use Gifty\WooCommerce\GiftCardManager;
use Gifty\WooCommerce\Ledger\LedgerDatabase;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\GiftyApi;
use Gifty\WooCommerce\SessionGiftCard;
use WC_Order;
use WC_Order_Item_Coupon;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Version 1 stored gift cards as WooCommerce coupons, and charged them when the order was paid.
 *
 * - A gift card that is still reserved becomes a gift card payment, so that this version charges or releases it.
 * - For all other orders nothing is left to do. Their amounts stay as they are, only the full gift card code is masked.
 */
class Migration_1 extends LedgerDatabase implements MigrationInterface {
    private const TRANSACTION_META_KEY = 'gifty_reserve_transaction';

    // Version 1 charged or released the gift cards of these orders, so there is no need to ask Gifty about them.
    private const FINISHED_STATUSES = [ 'completed', 'refunded', 'cancelled', 'failed', 'trash' ];

    private const BATCH_SIZE = 25;

    private GiftyApi $api;

    public function __construct( GiftyApi $api ) {
        $this->api = $api;
    }

    /**
     * @param int $position The ID of the last order
     */
    public function migrate( int $position ): ?int {
        global $wpdb;

        // Only read our own orders: a shop can have a lot of other orders, and loading them all takes too much memory.
        $order_ids = array_map( 'intval', array_column( $this->get_rows(
            "SELECT DISTINCT items.order_id FROM {$wpdb->prefix}woocommerce_order_itemmeta AS meta
            INNER JOIN {$wpdb->prefix}woocommerce_order_items AS items ON items.order_item_id = meta.order_item_id
            WHERE meta.meta_key = %s AND items.order_id > %d ORDER BY items.order_id LIMIT %d",
            self::TRANSACTION_META_KEY,
            $position,
            self::BATCH_SIZE
        ), 'order_id' ) );

        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );

            if ( $order instanceof WC_Order ) {
                $this->migrate_order( $order );
            }
        }

        return $order_ids === [] ? null : end( $order_ids );
    }

    /**
     * @throws \Throwable When Gifty can't be reached
     */
    private function migrate_order( WC_Order $order ): void {
        // A masked code is longer
        $coupons = array_filter(
            $order->get_coupons(),
            fn( WC_Order_Item_Coupon $coupon ): bool => strlen( $coupon->get_code() ) === 16 && $coupon->get_meta( self::TRANSACTION_META_KEY ) !== ''
        );

        $gift_cards = $order->has_status( self::FINISHED_STATUSES )
            ? []
            : array_filter( array_map( fn( WC_Order_Item_Coupon $coupon ): ?SessionGiftCard => $this->get_reserved_gift_card( $coupon ), $coupons ) );

        try {
            if ( $gift_cards !== [] ) {
                $this->replace_coupons( $order, array_intersect_key( $coupons, $gift_cards ), $gift_cards );
            }

            foreach ( array_diff_key( $coupons, $gift_cards ) as $coupon ) {
                $this->mask_code( $coupon );
            }
        } catch ( \Throwable $e ) {
            Migrator::report_skipped_order( $order->get_id(), $e );
        }
    }

    /**
     * @return SessionGiftCard|null Null when the gift card is charged or released already
     * @throws \Throwable When Gifty can't be reached. The migration tries it again later, otherwise the gift card is never charged.
     */
    private function get_reserved_gift_card( WC_Order_Item_Coupon $coupon ): ?SessionGiftCard {
        try {
            $transaction = $this->api->get_transaction( (string) $coupon->get_meta( self::TRANSACTION_META_KEY ) );

            if ( $transaction->getStatus() !== 'pending' ) {
                return null;
            }

            $gift_card = $this->api->get_gift_card( $coupon->get_code() );
        } catch ( \Throwable $e ) {
            // For example when the gift card does not exist any more. Trying it again does not help.
            if ( ErrorCategory::from_exception( $e ) !== ErrorCategory::Refused ) {
                throw $e;
            }

            Migrator::report_skipped_order( $coupon->get_order_id(), $e );

            return null;
        }

        $amount = abs( $transaction->getAmount() ) / 100;

        return new SessionGiftCard( $gift_card->getId(), strtoupper( $coupon->get_code() ), $amount, $amount, null, $transaction->getId() );
    }

    /**
     * @param WC_Order_Item_Coupon[] $coupons Only those of gift cards, the other coupons of the order stay
     * @param SessionGiftCard[]      $gift_cards
     */
    private function replace_coupons( WC_Order $order, array $coupons, array $gift_cards ): void {
        $total = $order->get_total( 'edit' );

        ( new GiftCardManager() )->save_legacy_gift_cards( $order->get_id(), $gift_cards );

        $order = wc_get_order( $order->get_id() );

        foreach ( $coupons as $coupon ) {
            $order->remove_coupon( $coupon->get_code() );
        }

        // WooCommerce calculated the order again without the discount. The customer still has to pay the same amount.
        $order->set_total( $total );
        $order->save();
    }

    /**
     * @throws \Throwable
     */
    private function mask_code( WC_Order_Item_Coupon $coupon ): void {
        // WooCommerce keeps the code here as well. Without this data it uses the discount of the order.
        wc_delete_order_item_meta( $coupon->get_id(), 'coupon_data' );
        wc_delete_order_item_meta( $coupon->get_id(), 'coupon_info' );

        // $coupon->save() does not save a changed code. The code comes last, because it tells that the order is not migrated yet.
        wc_update_order_item( $coupon->get_id(), [ 'order_item_name' => SessionGiftCard::mask_code( $coupon->get_code() ) ] );
    }
}
