<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

use Gifty\WooCommerce\Migration\Migrator;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Repository for `gifty_refund_operations` and `gifty_gift_card_refunds`.
 *
 * Tracks merchant-initiated gift card refunds from write-ahead creation through provider execution
 * and WooCommerce refund linkage, and calculates remaining refundable gift card balances per order.
 */
class RefundLedger extends LedgerDatabase {
    // Meta key stored on a WC_Order_Refund linking it back to its RefundOperation::$operation_id.
    const OPERATION_META_KEY = '_gifty_refund_operation_id';

    // WooCommerce can calculate an order a few cents lower than the cart it was made from.
    const ROUNDING_CENTS = 2;

    private OrderLedger $order_ledger;

    public function __construct( ?OrderLedger $order_ledger = null ) {
        $this->order_ledger = $order_ledger ?? new OrderLedger();
    }

    /**
     * Atomically persist a refund operation and its per-card refund rows (with fresh idempotency keys)
     * before sending any request to Gifty.
     *
     * @throws \Throwable
     */
    public function create_operation( array $operation, array $refunds ): void {
        $this->transaction( function () use ( $operation, $refunds ): void {
            $this->insert( 'refund_operations', $operation );

            foreach ( $refunds as $refund ) {
                $this->insert( 'gift_card_refunds', $refund + [
                    'operation_id' => $operation['operation_id'],
                    'order_id' => $operation['order_id'],
                    'currency' => $operation['currency'],
                    'state' => GiftCardRefund::PENDING,
                    'idempotency_key' => wp_generate_uuid4(),
                    'key_created_at' => self::format_time( time() ),
                ] );
            }
        } );
    }

    /**
     * @throws LedgerException
     */
    public function get_operation( string $operation_id ): ?RefundOperation {
        $rows = $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'refund_operations' ) . ' WHERE operation_id = %s',
            $operation_id
        );

        return $rows === [] ? null : RefundOperation::from_row( $rows[0] );
    }

    /**
     * Return the currently open (non-terminal) refund operation for an order, if any.
     * At most one open operation is allowed per order at a time.
     *
     * @throws LedgerException
     */
    public function get_open_operation( int $order_id ): ?RefundOperation {
        if ( ! Migrator::is_ledger_ready() ) {
            return null;
        }

        $rows = $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'refund_operations' ) . ' WHERE order_id = %d AND state IN (' .
            implode( ', ', array_fill( 0, count( RefundOperation::OPEN_STATES ), '%s' ) ) . ') ORDER BY id LIMIT 1',
            $order_id,
            ...RefundOperation::OPEN_STATES
        );

        return $rows === [] ? null : RefundOperation::from_row( $rows[0] );
    }

    /**
     * @return array<int, GiftCardRefund> With the ID of the row as the key
     * @throws LedgerException
     */
    public function get_refunds_of_operation( string $operation_id ): array {
        return $this->to_refunds( $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'gift_card_refunds' ) . ' WHERE operation_id = %s ORDER BY id',
            $operation_id
        ) );
    }

    /**
     * @return array<int, GiftCardRefund>
     * @throws LedgerException
     */
    public function get_refunds_of_order( int $order_id ): array {
        if ( $this->order_ledger->get_attempt( $order_id ) === null ) {
            return [];
        }

        return $this->to_refunds( $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'gift_card_refunds' ) . ' WHERE order_id = %d ORDER BY id',
            $order_id
        ) );
    }

    /**
     * Find all order IDs referencing a Gifty gift card ID (`gc_...`) or transaction ID (`tr_...`)
     * across order gift cards and refund records. Used by Admin\OrderSearch.
     *
     * @param string $id Gift card ID or transaction ID.
     *
     * @return int[]
     * @throws LedgerException
     */
    public function find_order_ids( string $id ): array {
        if ( ! Migrator::is_ledger_ready() ) {
            return [];
        }

        // A condition per column, because `%s IN (column, ...)` can't use the indexes.
        return array_map( 'intval', array_column( $this->get_rows(
            'SELECT order_id FROM ' . self::get_table( 'order_gift_cards' ) . '
                WHERE gift_card_id = %s OR redeem_transaction_id = %s OR capture_transaction_id = %s OR release_transaction_id = %s
            UNION SELECT order_id FROM ' . self::get_table( 'gift_card_refunds' ) . ' WHERE transaction_id = %s',
            ...array_fill( 0, 5, $id )
        ), 'order_id' ) );
    }

    /**
     * Return the completed gift card refund amount (in cents) linked to a WooCommerce refund.
     *
     * WooCommerce's own refund total excludes the gift card portion so the remaining gateway balance stays refundable.
     * Matches via `_gifty_refund_operation_id` meta for 2.2.0+ refunds and falls back to `wc_refund_id` for legacy imports.
     *
     * @throws LedgerException
     */
    public function get_amount_of_wc_refund( WC_Order_Refund $refund ): int {
        $operation_id = (string) $refund->get_meta( self::OPERATION_META_KEY );
        $cents = 0;

        foreach ( $this->get_refunds_of_order( $refund->get_parent_id() ) as $gift_card_refund ) {
            $is_linked = $operation_id !== ''
                ? $gift_card_refund->operation_id === $operation_id
                : $gift_card_refund->wc_refund_id === $refund->get_id() && $refund->get_id() > 0;

            if ( $is_linked && $gift_card_refund->state === GiftCardRefund::COMPLETED ) {
                $cents += $gift_card_refund->amount_cents;
            }
        }

        return $cents;
    }

    /**
     * Calculate the remaining refundable amount (in cents) for each captured or capturable gift card on an order.
     *
     * @param int  $order_id
     * @param bool $include_pending When true, deducts pending refunds as well to prevent over-refunding.
     *
     * @return array<int, int> Remaining cents keyed by `order_gift_cards.id`.
     * @throws LedgerException
     */
    public function get_remaining_cents( int $order_id, bool $include_pending ): array {
        $remaining = [];

        foreach ( $this->order_ledger->get_gift_cards( $order_id ) as $gift_card ) {
            if ( in_array( $gift_card->state, [ OrderGiftCard::CAPTURED, ...OrderGiftCard::CAPTURABLE_STATES ], true ) ) {
                $remaining[ $gift_card->id ] = $gift_card->amount_cents;
            }
        }

        foreach ( $remaining === [] ? [] : $this->get_refunds_of_order( $order_id ) as $refund ) {
            $is_refunded = $refund->state === GiftCardRefund::COMPLETED ||
                           ( $include_pending && $refund->state !== GiftCardRefund::FAILED );

            if ( $is_refunded && isset( $remaining[ $refund->order_gift_card_id ] ) ) {
                $remaining[ $refund->order_gift_card_id ] = max( 0, $remaining[ $refund->order_gift_card_id ] - $refund->amount_cents );
            }
        }

        return $remaining;
    }

    /**
     * What the gift cards would pay more than the order costs, because the shop made the order cheaper before it was paid.
     *
     * Gifty can only charge a whole reservation, so this can't be solved by charging less.
     *
     * @throws LedgerException
     */
    public function get_excess_cents( OrderAttempt $attempt ): int {
        $states = array_column( $this->order_ledger->get_gift_cards( $attempt->order_id ), 'state' );

        if ( array_intersect( OrderGiftCard::CAPTURABLE_STATES, $states ) === [] ) {
            return 0;
        }

        $excess = array_sum( $this->get_remaining_cents( $attempt->order_id, false ) ) - $attempt->original_order_total_cents;

        return $excess > self::ROUNDING_CENTS ? $excess : 0;
    }

    /**
     * Conditionally update a refund operation when its state still matches `$expected_state`.
     *
     * @param string|string[] $expected_state
     *
     * @throws LedgerException
     */
    public function update_operation( RefundOperation $operation, string|array $expected_state, array $data ): bool {
        return $this->update( 'refund_operations', $data, [ 'id' => $operation->id, 'state' => $expected_state ] ) === 1;
    }

    /**
     * Conditionally update a per-card refund row when its state still matches `$expected_state`.
     *
     * @param string|string[] $expected_state
     *
     * @throws LedgerException
     */
    public function update_refund( GiftCardRefund $refund, string|array $expected_state, array $data ): bool {
        return $this->update( 'gift_card_refunds', $data, [ 'id' => $refund->id, 'state' => $expected_state ] ) === 1;
    }

    /**
     * Associate all per-card refund rows of an operation with a WooCommerce refund ID.
     *
     * @throws LedgerException
     */
    public function link_to_wc_refund( RefundOperation $operation, int $wc_refund_id ): void {
        $this->update( 'gift_card_refunds', [ 'wc_refund_id' => $wc_refund_id ], [ 'operation_id' => $operation->operation_id ] );
    }

    /**
     * Return order IDs that have an open refund operation with a scheduled retry due now.
     *
     * @return int[]
     * @throws LedgerException
     */
    public function get_due_order_ids( int $limit ): array {
        $order_ids = [];

        foreach ( RefundOperation::OPEN_STATES as $state ) {
            $order_ids[] = array_column( $this->get_rows(
                'SELECT order_id FROM ' . self::get_table( 'refund_operations' ) .
                ' WHERE state = %s AND next_attempt_at <= %s ORDER BY next_attempt_at, id LIMIT %d',
                $state,
                self::format_time( time() ),
                $limit
            ), 'order_id' );
        }

        return array_slice( array_values( array_unique( array_map( 'intval', array_merge( ...$order_ids ) ) ) ), 0, $limit );
    }

    /**
     * Return order IDs with an open refund operation awaiting manual merchant action (`next_attempt_at IS NULL`).
     * Used by PaymentNotices for shop-wide admin alerts.
     *
     * @return int[]
     * @throws LedgerException
     */
    public function get_order_ids_waiting_for_shop( int $limit ): array {
        if ( ! Migrator::is_ledger_ready() ) {
            return [];
        }

        return array_map( 'intval', array_column( $this->get_rows(
            'SELECT order_id FROM ' . self::get_table( 'refund_operations' ) . ' WHERE next_attempt_at IS NULL AND state IN (' .
            implode( ', ', array_fill( 0, count( RefundOperation::OPEN_STATES ), '%s' ) ) . ') ORDER BY id LIMIT %d',
            ...[ ...RefundOperation::OPEN_STATES, $limit ]
        ), 'order_id' ) );
    }

    /**
     * @return array<int, GiftCardRefund>
     */
    private function to_refunds( array $rows ): array {
        $refunds = [];

        foreach ( $rows as $row ) {
            $refunds[ (int) $row['id'] ] = GiftCardRefund::from_row( $row );
        }

        return $refunds;
    }
}
