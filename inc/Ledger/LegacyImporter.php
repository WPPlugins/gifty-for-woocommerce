<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Gifty\WooCommerce\GiftCardManager;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\OrderLock;
use Gifty\WooCommerce\Reservation;
use Gifty\WooCommerce\Scheduler;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Migrates pre-2.2.0 orders from legacy `_gifty_applied_gift_cards` order meta into the ledger tables: in batches by
 * Migration_3, and one by one for an order that the migration missed (see OrderLedger::recover_commitment()).
 *
 * Legacy order meta is left untouched, and order statuses, stock levels, and customer emails are never modified.
 */
class LegacyImporter extends LedgerDatabase {
    // Backup of the pre-2.2.0 WC refund amount before stripping the gift card portion during normalization.
    const REFUND_BACKUP_META_KEY = '_gifty_legacy_refund_amount';

    const BATCH_SIZE = 100;

    /**
     * Import the next batch of legacy gift card orders using cursor pagination on meta ID.
     *
     * @param int $after_meta_id Cursor returned by the previous batch (0 to start).
     *
     * @return int|null Last processed meta ID, or null when no matching orders remain.
     * @throws LedgerException
     */
    public function import_batch( int $after_meta_id ): ?int {
        $order_ids = $this->get_order_ids( $after_meta_id, self::BATCH_SIZE );

        Migrator::migrate_orders( $order_ids, fn( int $order_id ) => $this->import( $order_id ) );

        return array_key_last( $order_ids );
    }

    /**
     * Import an order that the migration missed, because its import failed or because version 2.1.1 was active again for a while.
     *
     * @return bool Whether the order is in the tables
     * @throws \Throwable
     */
    public function import_missed( int $order_id ): bool {
        // Another request can import the same order, for example a payment while the shop cancels the order
        return OrderLock::run( $order_id, fn(): bool => $this->import( $order_id ) );
    }

    /**
     * Orders without gift cards can have an empty list.
     *
     * @return array<int, int> Map of meta row ID => WooCommerce order ID.
     */
    private function get_order_ids( int $after_meta_id, int $limit ): array {
        global $wpdb;

        $query = $this->uses_order_tables()
            ? 'SELECT meta.id AS meta_id, meta.order_id FROM ' . OrderUtil::get_table_for_order_meta() . ' AS meta
                INNER JOIN ' . OrderUtil::get_table_for_orders() . " AS orders ON orders.id = meta.order_id AND orders.type = 'shop_order'
                WHERE meta.meta_key = %s AND meta.meta_value <> 'a:0:{}' AND meta.id > %d ORDER BY meta.id LIMIT %d"
            : "SELECT meta.meta_id, meta.post_id AS order_id FROM {$wpdb->postmeta} AS meta
                INNER JOIN {$wpdb->posts} AS orders ON orders.ID = meta.post_id AND orders.post_type = 'shop_order'
                WHERE meta.meta_key = %s AND meta.meta_value <> 'a:0:{}' AND meta.meta_id > %d ORDER BY meta.meta_id LIMIT %d";

        return array_map(
            'intval',
            array_column( $this->get_rows( $query, GiftCardManager::META_KEY, $after_meta_id, $limit ), 'order_id', 'meta_id' )
        );
    }

    /**
     * @return bool Whether the order is in the tables. Not when it has no gift cards of its own.
     * @throws \Throwable
     */
    private function import( int $order_id ): bool {
        // Another request can have imported it, or a batch that was interrupted.
        if ( $this->get_value( 'SELECT id FROM ' . self::get_table( 'order_attempts' ) . ' WHERE order_id = %d', $order_id ) !== null ) {
            return true;
        }

        $order = wc_get_order( $order_id );
        $gift_cards = $this->read_gift_cards( $order_id );

        if ( ! $order instanceof WC_Order || $gift_cards === [] || $this->is_copy( $order_id, $gift_cards ) ) {
            return false;
        }

        // Normalize WC refunds before committing the attempt row, which marks the order as imported.
        $refunds = $this->normalize_refunds( $order );
        $expected_cents = array_sum( array_column( $gift_cards, 'amount_cents' ) );
        $created_at = $order->get_date_created( 'edit' )?->getTimestamp() ?? time();
        $was_paid = $this->was_paid( $order );

        $this->transaction( function () use ( $order, $gift_cards, $refunds, $expected_cents, $created_at, $was_paid ): void {
            $this->insert( 'order_attempts', [
                'order_id' => $order->get_id(),
                'commitment_state' => OrderAttempt::COMMITTED,
                'committed_at' => self::format_time( $created_at ),
                'currency' => $order->get_currency( 'edit' ),
                'original_order_total_cents' => (int) round( (float) $order->get_total( 'edit' ) * 100 ) + $expected_cents,
                'expected_gifty_cents' => $expected_cents,
                'expected_card_count' => count( $gift_cards ),
                'legacy_paid' => (int) $was_paid,
                'created_at' => self::format_time( $created_at ),
            ] );

            $refunded_card_ids = array_unique( array_merge( ...array_map( 'array_keys', array_values( $refunds ) ?: [ [] ] ) ) );
            $row_ids = [];

            foreach ( $gift_cards as $gift_card ) {
                $row_ids[ $gift_card['gift_card_id'] ] = $this->insert_gift_card(
                    $order, $gift_card, $was_paid, in_array( $gift_card['gift_card_id'], $refunded_card_ids, true ), $created_at
                );
            }

            foreach ( $refunds as $refund_id => $amounts ) {
                foreach ( $amounts as $gift_card_id => $cents ) {
                    $gift_card = $gift_cards[ $gift_card_id ];

                    $this->insert( 'gift_card_refunds', [
                        'operation_id' => 'legacy-' . $refund_id,
                        'order_id' => $order->get_id(),
                        'order_gift_card_id' => $row_ids[ $gift_card_id ],
                        'original_transaction_id' => (string) $gift_card['redeem_transaction_id'],
                        'wc_refund_id' => $refund_id,
                        'currency' => $order->get_currency( 'edit' ),
                        'amount_cents' => $cents,
                        'type' => GiftCardRefund::TYPE_LEGACY,
                        'state' => GiftCardRefund::COMPLETED,
                        'transaction_id' => $gift_card['release_transaction_id'],
                        'idempotency_key' => wp_generate_uuid4(),
                        'import_key' => $refund_id . ':' . $gift_card_id,
                    ] );
                }
            }
        } );

        // Schedule expiry cleanup for unpaid legacy orders that still hold open reservations.
        Scheduler::plan_order( $order_id, ( new OrderLedger() )->get_next_attempt_time( $order_id ) );

        return true;
    }

    /**
     * Plugins like WooCommerce Subscriptions copy the data of an order to its renewals. The customer pays the full price of a renewal,
     * and the transactions stay those of the first order.
     *
     * @param array<string, array<string, mixed>> $gift_cards
     */
    private function is_copy( int $order_id, array $gift_cards ): bool {
        foreach ( array_filter( array_column( $gift_cards, 'redeem_transaction_id' ) ) as $transaction_id ) {
            $other_order_id = $this->get_value(
                'SELECT order_id FROM ' . self::get_table( 'order_gift_cards' ) . ' WHERE redeem_transaction_id = %s AND order_id <> %d',
                $transaction_id,
                $order_id
            );

            if ( $other_order_id !== null ) {
                return true;
            }
        }

        return false;
    }

    private function insert_gift_card( WC_Order $order, array $gift_card, bool $was_paid, bool $is_refunded, int $created_at ): int {
        $state = match ( true ) {
            $gift_card['capture_transaction_id'] !== null => OrderGiftCard::CAPTURED,
            $gift_card['release_transaction_id'] !== null => $is_refunded ? OrderGiftCard::REFUNDED : OrderGiftCard::RELEASED,
            $gift_card['redeem_transaction_id'] !== null => OrderGiftCard::RESERVED,
            default => OrderGiftCard::RELEASED,
        };

        // Only schedule auto-release for unpaid releasable statuses; on-hold orders wait on manual payment (e.g. bank transfer).
        $is_waiting_for_release = $state === OrderGiftCard::RESERVED && ! $was_paid &&
                                  $order->has_status( Reservation::RELEASABLE_STATUSES );

        return $this->insert( 'order_gift_cards', [
            'order_id' => $order->get_id(),
            'gift_card_id' => $gift_card['gift_card_id'],
            'masked_code' => $gift_card['masked_code'],
            'currency' => $order->get_currency( 'edit' ),
            'amount_cents' => $gift_card['amount_cents'],
            'balance_cents' => $gift_card['balance_cents'],
            'state' => $state,
            'redeem_transaction_id' => $gift_card['redeem_transaction_id'],
            'capture_transaction_id' => $gift_card['capture_transaction_id'],
            'release_transaction_id' => $gift_card['release_transaction_id'],
            'next_attempt_at' => $is_waiting_for_release ? self::format_time( time() + Reservation::TERM ) : null,
            'created_at' => self::format_time( $created_at ),
        ] );
    }

    /**
     * Normalize pre-2.2.0 WooCommerce refunds and allocate their gift card amounts across the order's cards.
     *
     * Versions <= 2.1.1 added the gift card amount to the refund's `_refund_amount` without updating `_order_total`,
     * which caused classic post storage to treat the gateway portion as already refunded.
     *
     * @return array<int, array<string, int>> Map of WC refund ID => [ gift_card_id => refunded_cents ].
     */
    private function normalize_refunds( WC_Order $order ): array {
        $gift_cards = $this->read_gift_cards( $order->get_id() );
        $left = array_map( fn( array $gift_card ): int => $gift_card['amount_cents'], $gift_cards );
        $amounts = [];

        // Process oldest to newest to allocate refunded cents consistently across cards.
        foreach ( array_reverse( $order->get_refunds() ) as $refund ) {
            if ( $this->read_gift_cards( $refund->get_id() ) === [] ) {
                continue;
            }

            $gifty_cents = $this->normalize_refund( $refund );

            // Legacy refunds copied all order gift cards without storing per-card refunded amounts.
            foreach ( $left as $gift_card_id => $cents ) {
                $refunded = min( $cents, $gifty_cents );

                if ( $refunded > 0 && $gift_cards[ $gift_card_id ]['release_transaction_id'] !== null ) {
                    $amounts[ $refund->get_id() ][ $gift_card_id ] = $refunded;
                    $left[ $gift_card_id ] -= $refunded;
                    $gifty_cents -= $refunded;
                }
            }
        }

        return $amounts;
    }

    /**
     * @return int The cents that went to gift cards
     */
    private function normalize_refund( WC_Order_Refund $refund ): int {
        $backup = $refund->get_meta( self::REFUND_BACKUP_META_KEY, true, 'edit' );
        $other_amount = abs( (float) $refund->get_total( 'edit' ) );

        // The saved amount. WooCommerce before 10.8 keeps the refund objects of an order in its cache, so this one can still have the
        // changes of an attempt that failed before they were saved.
        $is_normalized = $backup !== '' && (float) $refund->get_data()['amount'] === $other_amount;

        if ( $backup === '' ) {
            $backup = $refund->get_amount( 'edit' );
            $refund->update_meta_data( self::REFUND_BACKUP_META_KEY, (string) $backup );
        }

        if ( ! $is_normalized ) {
            $refund->set_amount( wc_format_decimal( $other_amount ) );

            // First the backup and then the amount. The other way around, an interruption loses what the gift cards got back.
            $refund->save_meta_data();

            // In its order tables, WooCommerce before 8.7 only saves the amount of a new refund and not a changed one.
            $refund->get_data_store()->update_order_meta( $refund );
            $refund->save();
        }

        return max( 0, (int) round( ( (float) $backup - $other_amount ) * 100 ) );
    }

    private function was_paid( WC_Order $order ): bool {
        return $order->get_date_paid( 'edit' ) !== null ||
               ! $order->has_status( [ ...Reservation::RELEASABLE_STATUSES, 'on-hold', 'draft', 'auto-draft' ] );
    }

    /**
     * Read and safely unserialize legacy `_gifty_applied_gift_cards` meta (disallowing object instantiation).
     *
     * @return array<string, array<string, mixed>> Legacy gift card records keyed by gift card ID.
     * @throws LedgerException
     */
    private function read_gift_cards( int $order_id ): array {
        global $wpdb;

        $value = $this->get_value(
            $this->uses_order_tables()
                ? 'SELECT meta_value FROM ' . OrderUtil::get_table_for_order_meta() . ' WHERE order_id = %d AND meta_key = %s ORDER BY id LIMIT 1'
                : "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1",
            $order_id,
            GiftCardManager::META_KEY
        );

        // Fallback for v2.0.0–2.0.5, which wrote meta to woocommerce_order_itemmeta (Migration_2 only moved orders, not refunds).
        $value ??= $this->get_value(
            "SELECT meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d AND meta_key = %s LIMIT 1",
            $order_id,
            GiftCardManager::META_KEY
        );

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors -- Objects are not allowed
        $data = $value === null || ! is_serialized( $value ) ? [] : @unserialize( $value, [ 'allowed_classes' => false ] );
        $gift_cards = [];

        foreach ( is_array( $data ) ? $data : [] as $item ) {
            $cents = is_array( $item ) ? (int) round( (float) ( $item['amount_used'] ?? 0 ) * 100 ) : 0;

            if ( $cents <= 0 || ! is_string( $item['id'] ?? null ) || $item['id'] === '' ) {
                continue;
            }

            $gift_cards[ $item['id'] ] = [
                'gift_card_id' => $item['id'],
                'masked_code' => (string) ( $item['masked_code'] ?? $item['code'] ?? '' ),
                'amount_cents' => $cents,
                'balance_cents' => max( 0, (int) round( (float) ( $item['balance'] ?? 0 ) * 100 ) ),
                'redeem_transaction_id' => ( $item['transaction_id_redeem'] ?? '' ) ?: null,
                'capture_transaction_id' => ( $item['transaction_id_capture'] ?? '' ) ?: null,
                'release_transaction_id' => ( $item['transaction_id_release'] ?? '' ) ?: null,
            ];
        }

        return $gift_cards;
    }

    private function uses_order_tables(): bool {
        return OrderUtil::custom_orders_table_usage_is_enabled();
    }
}
