<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\LegacyImporter;
use Gifty\WooCommerce\Ledger\RefundLedger;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Bridges WooCommerce's refund status and display filters with the Gifty refund ledger.
 *
 * Because the WooCommerce order total excludes the gift card portion, WooCommerce would otherwise mark an order
 * fully refunded as soon as the gateway portion is refunded, hide the refund button on 100%-gift-card orders,
 * and display €0.00 on gift card refund rows.
 */
class RefundHooks {
    private RefundLedger $refund_ledger;

    public function __construct( RefundLedger $refund_ledger ) {
        $this->refund_ledger = $refund_ledger;

        Hooks::add_filter( 'woocommerce_order_is_partially_refunded', [ $this, 'filter_is_partially_refunded' ], 10, 2 );
        Hooks::add_filter( 'woocommerce_order_fully_refunded_status', [ $this, 'filter_fully_refunded_status' ], 10, 2 );
        Hooks::add_filter( 'woocommerce_admin_order_should_render_refunds', [ $this, 'filter_should_render_refunds' ], 10, 2 );

        // Display-only filters: WooCommerce calculates remaining gateway refundable totals directly from DB meta.
        Hooks::add_filter( 'woocommerce_order_refund_get_amount', [ $this, 'add_gift_card_amount' ], 10, 2 );
        Hooks::add_filter( 'woocommerce_rest_prepare_shop_order_refund_object', [ $this, 'add_gift_card_amount_to_rest_response' ], 10, 3 );
    }

    /**
     * Treat the order as only partially refunded while any gift card balance remains unrefunded,
     * controlling which customer refund email WooCommerce sends.
     *
     * @param bool $is_partially_refunded
     * @param int  $order_id
     */
    public function filter_is_partially_refunded( $is_partially_refunded, $order_id ) {
        return $is_partially_refunded || $this->has_remaining_amount( (int) $order_id );
    }

    /**
     * Prevent WooCommerce from transitioning the order to `refunded` while gift card balance remains unrefunded.
     *
     * @param string $status
     * @param int    $order_id
     *
     * @return string Empty string keeps the current order status.
     */
    public function filter_fully_refunded_status( $status, $order_id ) {
        return $this->has_remaining_amount( (int) $order_id ) ? '' : $status;
    }

    /**
     * Keep the admin Refund button visible on orders fully paid with gift cards (whose WooCommerce total is €0).
     *
     * @param bool $is_rendered
     * @param int  $order_id
     */
    public function filter_should_render_refunds( $is_rendered, $order_id ) {
        return $is_rendered || $this->has_remaining_amount( (int) $order_id );
    }

    /**
     * @param string $amount
     * @param WC_Order_Refund $refund
     */
    public function add_gift_card_amount( $amount, $refund ) {
        if ( ! $refund instanceof WC_Order_Refund || ! $this->has_gift_card_amount( $refund ) ) {
            return $amount;
        }

        try {
            $cents = $this->refund_ledger->get_amount_of_wc_refund( $refund );
        } catch ( \Throwable $e ) {
            $this->log( $refund->get_parent_id(), $e );

            return $amount;
        }

        return $cents === 0 ? $amount : wc_format_decimal( (float) $amount + $cents / 100 );
    }

    /**
     * Include the linked gift card refund amount in REST API responses, which otherwise read the raw DB amount.
     */
    public function add_gift_card_amount_to_rest_response( $response, $refund, $request ) {
        if ( $response instanceof \WP_REST_Response && $refund instanceof WC_Order_Refund && $this->has_gift_card_amount( $refund ) ) {
            $data = $response->get_data();

            if ( is_array( $data ) && isset( $data['amount'] ) ) {
                $data['amount'] = wc_format_decimal( $refund->get_amount(), $request['dp'] ?? wc_get_price_decimals() );
                $response->set_data( $data );
            }
        }

        return $response;
    }

    private function has_gift_card_amount( WC_Order_Refund $refund ): bool {
        // Matches both 2.2.0+ refund operations and pre-2.2.0 refunds normalized by LegacyImporter.
        return $refund->get_meta( RefundLedger::OPERATION_META_KEY, true, 'edit' ) !== '' ||
               $refund->get_meta( LegacyImporter::REFUND_BACKUP_META_KEY, true, 'edit' ) !== '';
    }

    private function has_remaining_amount( int $order_id ): bool {
        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return false;
        }

        try {
            return array_sum( $this->refund_ledger->get_remaining_cents( $order_id, false ) ) > 0;
        } catch ( \Throwable $e ) {
            $this->log( $order_id, $e );

            // Fail closed: preventing a premature `refunded` transition avoids irreversible full-refund emails.
            return true;
        }
    }

    private function log( int $order_id, \Throwable $e ): void {
        wc_get_logger()->error(
            sprintf( 'The gift card refunds of order %d could not be read: %s', $order_id, $e->getMessage() ), [ 'source' => 'gifty' ]
        );
    }
}
