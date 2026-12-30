<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\OrderLock;
use Gifty\WooCommerce\OrderReader;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Repository for `gifty_order_attempts` and `gifty_order_gift_cards` — the source of truth for
 * gift card commitments, reservations, captures, and payment holds on WooCommerce orders.
 *
 * Because customer redirects, gateway webhooks, Action Scheduler jobs, and admin actions can touch
 * the same order concurrently, state mutations use compare-and-swap predicates via LedgerDatabase::update()
 * and critical sections are serialized through OrderLock.
 */
class OrderLedger extends LedgerDatabase {
    /**
     * Verify that the core order ledger tables exist and are readable (e.g. catches missing tables after a site migration).
     *
     * @throws LedgerException
     */
    public function check(): void {
        foreach ( [ 'order_attempts', 'order_gift_cards' ] as $table ) {
            $this->get_value( 'SELECT id FROM ' . self::get_table( $table ) . ' LIMIT 1' );
        }
    }

    /**
     * Fetch the commitment attempt for an order.
     *
     * While legacy migrations are still running, throws LedgerException for orders that carry gift card meta
     * so callers do not mistakenly treat unmigrated orders as non-gift-card orders.
     *
     * @throws LedgerException
     */
    public function get_attempt( int $order_id ): ?OrderAttempt {
        if ( Migrator::is_ledger_ready() ) {
            return $this->find_attempt( $order_id );
        }

        // Allow the migrator itself to save orders without triggering the pre-migration guard.
        $order = Migrator::is_running() ? null : wc_get_order( $order_id );

        if ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) {
            throw new LedgerException( 'The orders of an older version of the plugin are still being updated' );
        }

        return null;
    }

    /**
     * Find the latest active (non-superseded) attempt associated with a checkout session token.
     *
     * @throws LedgerException
     */
    public function get_attempt_by_token( string $token ): ?OrderAttempt {
        if ( ! Migrator::is_ledger_ready() ) {
            return null;
        }

        $rows = $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'order_attempts' ) .
            ' WHERE checkout_token = %s AND commitment_state <> %s ORDER BY id DESC LIMIT 1',
            $token,
            OrderAttempt::SUPERSEDED
        );

        return $rows === [] ? null : OrderAttempt::from_row( $rows[0] );
    }

    /**
     * @return array<int, OrderGiftCard> With the ID of the row as the key
     * @throws LedgerException
     */
    public function get_gift_cards( int $order_id ): array {
        if ( $this->get_attempt( $order_id ) === null ) {
            return [];
        }

        $rows = $this->get_rows(
            'SELECT * FROM ' . self::get_table( 'order_gift_cards' ) . ' WHERE order_id = %d ORDER BY id',
            $order_id
        );

        $gift_cards = [];

        foreach ( $rows as $row ) {
            $gift_cards[ (int) $row['id'] ] = OrderGiftCard::from_row( $row );
        }

        return $gift_cards;
    }

    /**
     * @throws LedgerException
     */
    public function get_gift_card( int $id ): ?OrderGiftCard {
        $rows = $this->get_rows( 'SELECT * FROM ' . self::get_table( 'order_gift_cards' ) . ' WHERE id = %d', $id );

        return $rows === [] ? null : OrderGiftCard::from_row( $rows[0] );
    }

    /**
     * Persist an uncommitted attempt and its gift card rows before lowering the WooCommerce order total.
     *
     * If checkout fails before commit_attempt(), the order keeps its full total and these rows are ignored
     * (and replaced on the next prepare_attempt() call). Verifies saved count and sum inside the transaction.
     *
     * @param int                         $order_id
     * @param array<string, mixed>        $attempt
     * @param array<array<string, mixed>> $gift_cards
     *
     * @throws \Throwable
     */
    public function prepare_attempt( int $order_id, array $attempt, array $gift_cards ): void {
        $this->transaction( function () use ( $order_id, $attempt, $gift_cards ): void {
            // Safe to replace a previous uncommitted attempt because no reservations are created before commit.
            $deleted = $this->execute(
                'DELETE FROM ' . self::get_table( 'order_attempts' ) . ' WHERE order_id = %d AND committed_at IS NULL',
                $order_id
            );

            if ( $deleted > 0 ) {
                $this->execute( 'DELETE FROM ' . self::get_table( 'order_gift_cards' ) . ' WHERE order_id = %d', $order_id );
            }

            $this->insert( 'order_attempts', [ 'order_id' => $order_id, 'commitment_state' => OrderAttempt::PREPARED ] + $attempt );

            foreach ( $gift_cards as $gift_card ) {
                $this->insert( 'order_gift_cards', [ 'order_id' => $order_id, 'state' => OrderGiftCard::PENDING ] + $gift_card );
            }

            $saved = $this->get_rows(
                'SELECT COUNT(*) AS cards, COALESCE(SUM(amount_cents), 0) AS cents FROM ' . self::get_table( 'order_gift_cards' ) .
                ' WHERE order_id = %d',
                $order_id
            )[0];

            if ( (int) $saved['cards'] !== $attempt['expected_card_count'] || (int) $saved['cents'] !== $attempt['expected_gifty_cents'] ) {
                throw new LedgerException( 'The gift cards of the order are not saved completely' );
            }
        } );
    }

    /**
     * Mark the attempt committed after the reduced order total has been persisted to WooCommerce.
     *
     * @throws LedgerException
     */
    public function commit_attempt( int $order_id ): void {
        $this->update(
            'order_attempts',
            [ 'commitment_state' => OrderAttempt::COMMITTED, 'committed_at' => self::format_time( time() ) ],
            [ 'order_id' => $order_id, 'commitment_state' => OrderAttempt::PREPARED ]
        );

        if ( ! $this->find_attempt( $order_id )?->is_committed() ) {
            throw new LedgerException( 'The gift cards of the order are not confirmed' );
        }
    }

    /**
     * Heal an attempt if a crash occurred after WooCommerce saved the reduced total but before commit_attempt() ran.
     *
     * Reloads the order bypassing caches; if the marker meta is present and the saved total is reduced,
     * marks the attempt committed so incoming payments must still verify gift card coverage.
     *
     * An order of an older version that is not in the tables is imported first. If that fails, the caller gets the exception and
     * the order can't continue: otherwise it would be paid without its gift cards.
     *
     * @return OrderAttempt|null Current database state of the attempt.
     * @throws LedgerException
     */
    public function recover_commitment( int $order_id ): ?OrderAttempt {
        $attempt = $this->get_attempt( $order_id );

        if ( $attempt === null && ( new LegacyImporter() )->import_missed( $order_id ) ) {
            $attempt = $this->find_attempt( $order_id );
        }

        if ( $attempt === null || $attempt->is_committed() ) {
            return $attempt;
        }

        $order = OrderReader::reload( $order_id );
        $is_lowered = $order !== null && $order->get_meta( OrderReader::MARKER_META_KEY, true, 'edit' ) !== '' &&
                      (int) round( (float) $order->get_total( 'edit' ) * 100 ) !== $attempt->original_order_total_cents;

        if ( ! $is_lowered ) {
            return $attempt;
        }

        // Both columns in one UPDATE, so an interruption can't leave a committed_at without its state.
        $this->update(
            'order_attempts',
            [ 'commitment_state' => OrderAttempt::COMMITTED, 'committed_at' => self::format_time( time() ) ],
            [ 'order_id' => $order_id, 'commitment_state' => OrderAttempt::PREPARED ]
        );
        // An attempt that is already SUPERSEDED keeps its state, but its total is lowered as well.
        $this->update( 'order_attempts', [ 'committed_at' => self::format_time( time() ) ], [ 'order_id' => $order_id, 'committed_at' => null ] );

        return $this->find_attempt( $order_id );
    }

    /**
     * Mark an attempt as superseded when the customer checks out with a different order.
     *
     * @throws LedgerException
     */
    public function supersede_attempt( int $order_id ): bool {
        return $this->update(
            'order_attempts',
            [ 'commitment_state' => OrderAttempt::SUPERSEDED ],
            [ 'order_id' => $order_id, 'commitment_state' => [ OrderAttempt::PREPARED, OrderAttempt::COMMITTED ] ]
        ) === 1;
    }

    /**
     * Conditionally update an attempt row when all `$expected` column values still match.
     *
     * @throws LedgerException
     */
    public function update_attempt( int $order_id, array $data, array $expected = [] ): bool {
        return $this->update( 'order_attempts', $data, [ 'order_id' => $order_id ] + $expected ) === 1;
    }

    /**
     * Remember the total of an order before the gift cards, because WooCommerce only stores what is left to pay.
     *
     * @throws LedgerException
     */
    public function save_order_total( int $order_id, float $total ): void {
        $this->update_attempt( $order_id, [ 'original_order_total_cents' => max( 0, (int) round( $total * 100 ) ) ] );
    }

    /**
     * Conditionally update a gift card row when its state still matches `$expected_state`.
     *
     * @param string|string[] $expected_state
     *
     * @return bool False if another request changed the card's state first.
     * @throws LedgerException
     */
    public function update_gift_card( OrderGiftCard $gift_card, string|array $expected_state, array $data ): bool {
        return $this->update( 'order_gift_cards', $data, [ 'id' => $gift_card->id, 'state' => $expected_state ] ) === 1;
    }

    /**
     * Set the time at which the reservations of an order end, or null to keep them without a limit. All gift cards of an order have the
     * same time, also when one of them is being charged: otherwise the order can lose a part of its gift cards.
     *
     * @throws LedgerException
     */
    public function set_term( int $order_id, ?int $ends_at ): void {
        $this->update(
            'order_gift_cards',
            [ 'next_attempt_at' => self::format_time( $ends_at ), 'retry_count' => 0 ],
            [ 'order_id' => $order_id, 'state' => OrderGiftCard::CAPTURABLE_STATES ]
        );
    }

    /**
     * Store the gateway transaction ID for later payment_complete() resumption (caller must hold the order lock).
     *
     * @throws LedgerException
     */
    public function save_gateway_transaction( int $order_id, string $transaction_id ): void {
        if ( $transaction_id !== '' ) {
            $this->update_attempt( $order_id, [ 'gateway_transaction_id' => mb_substr( $transaction_id, 0, 128 ) ] );
        }
    }

    /**
     * Return order IDs that have a scheduled temporary-hold retry, reservation expiry, or capture retry due now.
     *
     * @return int[]
     * @throws LedgerException
     */
    public function get_due_order_ids( int $limit ): array {
        $now = self::format_time( time() );
        $order_ids = [];
        $card_states = [ OrderGiftCard::PENDING, ...OrderGiftCard::CAPTURABLE_STATES ];

        foreach ( [ [ 'order_attempts', 'hold_state', [ OrderAttempt::HOLD_TEMPORARY ] ], [ 'order_gift_cards', 'state', $card_states ] ] as [ $table, $column, $states ] ) {
            // Query per state so MySQL can use the composite (state/hold_state, next_attempt_at, id) index directly.
            foreach ( $states as $state ) {
                $order_ids[] = array_column( $this->get_rows(
                    'SELECT order_id FROM ' . self::get_table( $table ) . " WHERE {$column} = %s AND next_attempt_at <= %s ORDER BY next_attempt_at, id LIMIT %d",
                    $state,
                    $now,
                    $limit
                ), 'order_id' );
            }
        }

        return array_slice( array_values( array_unique( array_map( 'intval', array_merge( ...$order_ids ) ) ) ), 0, $limit );
    }

    /**
     * Reactivation recovery: set `next_attempt_at = now` on all open reservations without a scheduled check
     * so the next sweep reconciles orders changed while the plugin was deactivated (see Scheduler::resume()).
     *
     * @throws LedgerException
     */
    public function plan_reserved_gift_cards(): void {
        $this->update(
            'order_gift_cards',
            [ 'next_attempt_at' => self::format_time( time() ) ],
            [ 'state' => OrderGiftCard::CAPTURABLE_STATES, 'next_attempt_at' => null ]
        );
    }

    /**
     * Return the earliest scheduled retry/expiry timestamp across all ledger tables for an order, or null if none.
     *
     * @throws LedgerException
     */
    public function get_next_attempt_time( int $order_id ): ?int {
        return self::parse_time( $this->get_value(
            'SELECT MIN(next_attempt_at) FROM (
                SELECT next_attempt_at FROM ' . self::get_table( 'order_attempts' ) . ' WHERE order_id = %d
                UNION ALL SELECT next_attempt_at FROM ' . self::get_table( 'order_gift_cards' ) . ' WHERE order_id = %d
                UNION ALL SELECT next_attempt_at FROM ' . self::get_table( 'refund_operations' ) . ' WHERE order_id = %d
            ) AS planned',
            $order_id,
            $order_id,
            $order_id
        ) );
    }

    /**
     * Return order IDs on hold that don't continue automatically: a gift card can't pay for its part, or all attempts failed.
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
            'SELECT order_id FROM ' . self::get_table( 'order_attempts' ) .
            ' WHERE hold_state IN (%s, %s) AND next_attempt_at IS NULL ORDER BY id LIMIT %d',
            ...[ ...OrderAttempt::ON_HOLD_STATES, $limit ]
        ), 'order_id' ) );
    }

    /**
     * Serialize short database/order critical sections for an order via OrderLock.
     * Avoid Gifty HTTP calls inside this lock so payment webhooks are not blocked; use OrderLock::SCOPE_PROVIDER instead.
     *
     * @throws \Throwable
     */
    public function lock( int $order_id, callable $callback ): mixed {
        return OrderLock::run( $order_id, $callback );
    }

    /**
     * @throws LedgerException
     */
    private function find_attempt( int $order_id ): ?OrderAttempt {
        $rows = $this->get_rows( 'SELECT * FROM ' . self::get_table( 'order_attempts' ) . ' WHERE order_id = %d', $order_id );

        return $rows === [] ? null : OrderAttempt::from_row( $rows[0] );
    }
}
