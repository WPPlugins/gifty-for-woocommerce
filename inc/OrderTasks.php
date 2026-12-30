<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\OrderAttempt;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Coordinates order status hooks and Action Scheduler background work for gift card orders:
 * - Releases reservations when an unpaid order is cancelled or its payment window expires.
 * - Retries temporary payment holds (when Gifty was unreachable) and interrupted refunds.
 * - Charges the gift cards of orders that were paid while the plugin was not active.
 *
 * All pending work and due timestamps live in the ledger tables, so scheduled actions and the periodic sweep
 * are interchangeable and safe to re-run.
 */
class OrderTasks {
    const SWEEP_LIMIT = 50;

    // Stop the sweep loop early to stay safely under typical 30-second PHP execution limits.
    const SWEEP_SECONDS = 20;

    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private Reservation $reservation;
    private Payment $payment;
    private RefundProcessor $refund_processor;

    public function __construct(
        OrderLedger $ledger,
        RefundLedger $refund_ledger,
        Reservation $reservation,
        Payment $payment,
        RefundProcessor $refund_processor
    ) {
        $this->ledger = $ledger;
        $this->refund_ledger = $refund_ledger;
        $this->reservation = $reservation;
        $this->payment = $payment;
        $this->refund_processor = $refund_processor;

        Hooks::add_action( 'woocommerce_order_status_changed', [ $this, 'handle_status_change' ], 10, 4 );

        // Trashing an order does not fire woocommerce_order_status_changed, so hook both HPOS and post-storage trash events.
        Hooks::add_action( 'woocommerce_trash_order', [ $this, 'handle_trashed_order' ] );
        Hooks::add_action( 'trashed_post', [ $this, 'handle_trashed_post' ] );

        Hooks::add_action( Scheduler::ORDER_HOOK, [ $this, 'process_order' ] );
        Hooks::add_action( Scheduler::SWEEP_HOOK, [ $this, 'sweep' ] );

        // Schedule the recurring sweep from admin and WP-Cron requests (never on front-end visitor traffic).
        if ( is_admin() || wp_doing_cron() ) {
            Hooks::add_action( 'init', [ Scheduler::class, 'ensure_background_work' ], 20 );
        }
    }

    /**
     * @param int $order_id
     * @param string $from
     * @param string $to
     * @param WC_Order $order
     */
    public function handle_status_change( $order_id, $from, $to, $order ): void {
        $order_id = (int) $order_id;

        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return;
        }

        try {
            // Also release the gift cards of a cancelled order that the migration missed
            $attempt = $to === 'cancelled' ? $this->ledger->recover_commitment( $order_id ) : $this->ledger->get_attempt( $order_id );

            if ( ! $attempt?->is_committed() ) {
                return;
            }

            // The payment that the order waited for does not count any more, only a new message about a payment does
            if ( $to !== 'on-hold' ) {
                $this->payment->end_hold( $order_id );
            }

            match ( true ) {
                $to === 'on-hold' => $this->reservation->stop_term( $order_id ),
                $to === 'cancelled' => $this->release_cancelled_order( $order ),
                $to === 'completed' && $attempt->legacy_paid => $this->report_released_gift_cards( $order_id ),
                OrderReader::is_unpaid_status( $to ) => $this->reservation->restart_term( $order_id ),
                default => null,
            };
        } catch ( \Throwable $e ) {
            $this->log( $order_id, $e );
        }
    }

    /**
     * Filter `trashed_post` (which fires for all WordPress post types) down to classic WooCommerce orders.
     */
    public function handle_trashed_post( $post_id ): void {
        if ( get_post_type( $post_id ) === 'shop_order' ) {
            $this->handle_trashed_order( $post_id );
        }
    }

    /**
     * Cancel any pending hold and start the expiry window when an order is trashed (allowing time to restore it).
     */
    public function handle_trashed_order( $order_id ): void {
        $order_id = (int) $order_id;
        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) || OrderReader::get_saved_status( $order_id ) !== 'trash' ) {
            return;
        }

        try {
            $this->payment->end_hold( $order_id );
            $this->reservation->restart_term( $order_id );
        } catch ( \Throwable $e ) {
            $this->log( $order_id, $e );
        }
    }

    /**
     * Run all due background steps for a single order (hold recovery, expired reservation release, and refund resume)
     * and schedule the next action if more work remains.
     */
    public function process_order( $order_id ): void {
        $order_id = (int) $order_id;
        $now = time();

        try {
            $attempt = $this->ledger->get_attempt( $order_id );

            $this->try( $order_id, function () use ( $attempt, $now ): void {
                if ( $attempt?->hold_state === OrderAttempt::HOLD_TEMPORARY && $attempt->next_attempt_at !== null && $attempt->next_attempt_at <= $now ) {
                    $this->payment->recover( $attempt->order_id );
                }
            } );
            $this->try( $order_id, fn() => $this->process_expired_gift_cards( $order_id, $now ) );
            $this->try( $order_id, fn() => $this->refund_processor->continue_order( $order_id ) );

            $next_attempt = $this->ledger->get_next_attempt_time( $order_id );

            if ( $next_attempt !== null ) {
                Scheduler::plan_order( $order_id, max( $next_attempt, time() + MINUTE_IN_SECONDS ) );
            }
        } catch ( \Throwable $e ) {
            // The sweep tries it again
            $this->log( $order_id, $e );
        }
    }

    /**
     * Safety-net sweep that picks up due orders whose individual scheduled action was lost or never queued.
     */
    public function sweep(): void {
        $started_at = time();

        try {
            $order_ids = array_unique( [
                ...$this->ledger->get_due_order_ids( self::SWEEP_LIMIT ),
                ...$this->refund_ledger->get_due_order_ids( self::SWEEP_LIMIT ),
            ] );
        } catch ( \Throwable $e ) {
            $this->log( 0, $e );

            return;
        }

        foreach ( $order_ids as $order_id ) {
            if ( time() - $started_at >= self::SWEEP_SECONDS ) {
                break;
            }

            $this->process_order( $order_id );
        }
    }

    /**
     * Release uncaptured reservations on cancellation (unless a paid order was cancelled outside the admin),
     * and add an order note for any already-captured cards that require a manual Gifty refund.
     */
    private function release_cancelled_order( WC_Order $order ): void {
        $order_id = $order->get_id();

        if ( ! $this->was_paid( $order ) || OrderReader::is_changed_by_shop() ) {
            // A failure is planned again for every gift card
            $this->try( $order_id, fn() => $this->reservation->release_order( $order_id ) );
        }

        $remaining = $this->refund_ledger->get_remaining_cents( $order_id, true );

        foreach ( $this->ledger->get_gift_cards( $order_id ) as $gift_card ) {
            if ( ( $remaining[ $gift_card->id ] ?? 0 ) === 0 ) {
                continue;
            }

            if ( $gift_card->state === OrderGiftCard::CAPTURED ) {
                OrderNotes::add_for_gift_card(
                    $gift_card,
                    /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                    __( 'Gift card %1$s was charged %2$s (%3$s). This is not refunded automatically—use the Gifty refund button if you want to return the balance to the customer.', 'gifty-woocommerce' ),
                    (string) $gift_card->capture_transaction_id
                );
            } elseif ( $this->was_paid( $order ) && ! OrderReader::is_changed_by_shop() ) {
                OrderNotes::add(
                    $order,
                    __( 'The gift card was not released because this order was previously paid. Refund the gift card on this page if the order will not be fulfilled.', 'gifty-woocommerce' )
                );
            }
        }
    }

    /**
     * Version 2.1.1 charged the gift cards when the order was completed, so they could be released before that
     */
    private function report_released_gift_cards( int $order_id ): void {
        foreach ( $this->ledger->get_gift_cards( $order_id ) as $gift_card ) {
            if ( $gift_card->state === OrderGiftCard::RELEASED ) {
                OrderNotes::add_for_gift_card(
                    $gift_card,
                    /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                    __( 'Gift card %1$s was already released for %2$s (%3$s). Payment not applied.', 'gifty-woocommerce' ),
                    (string) $gift_card->release_transaction_id
                );
            }
        }
    }

    /**
     * @throws \Throwable
     */
    private function process_expired_gift_cards( int $order_id, int $now ): void {
        // The lock is not needed when there is nothing to do
        if ( $this->get_expired_gift_cards( $order_id, $now ) === [] ) {
            return;
        }

        // Wait for a payment that is being processed right now, because that can change the order and its gift cards
        $gift_cards = $this->ledger->lock( $order_id, fn(): array => $this->get_gift_cards_to_release( $order_id, $now ) );

        if ( $gift_cards === [] ) {
            return;
        }

        $this->reservation->run_exclusively( $order_id, function () use ( $order_id, $now, $gift_cards ): void {
            // A payment that started in the meantime gives the gift cards a new time
            if ( count( $this->get_expired_gift_cards( $order_id, $now ) ) === count( $gift_cards ) ) {
                $this->reservation->release_order( $order_id );
            }
        } );
    }

    /**
     * @return OrderGiftCard[]
     * @throws \Throwable
     */
    private function get_expired_gift_cards( int $order_id, int $now ): array {
        return array_filter(
            $this->ledger->get_gift_cards( $order_id ),
            fn( OrderGiftCard $gift_card ): bool => $gift_card->next_attempt_at !== null && $gift_card->next_attempt_at <= $now
        );
    }

    /**
     * The expired gift cards of an order that is not paid. For an order that waits for the shop they stay reserved without a limit,
     * and for a paid order they are charged.
     *
     * @return OrderGiftCard[]
     * @throws \Throwable
     */
    private function get_gift_cards_to_release( int $order_id, int $now ): array {
        $gift_cards = $this->get_expired_gift_cards( $order_id, $now );

        if ( $gift_cards === [] ) {
            return [];
        }

        $order = OrderReader::reload( $order_id );
        $attempt = $this->ledger->get_attempt( $order_id );
        $status = OrderReader::get_saved_status( $order_id );
        $is_unpaid = $status === null || $status === 'trash' || OrderReader::is_unpaid_status( $status );

        // Paid orders may later move to failed (e.g. after a chargeback); never auto-release those reservations.
        $was_paid = $attempt->legacy_paid || ( $order !== null && $this->was_paid( $order ) );

        // Allow retrying a release that was explicitly triggered by a merchant cancelling a paid order.
        $is_release_allowed = $status === 'cancelled' && max( array_column( $gift_cards, 'retry_count' ) ) > 0;

        // Superseded orders are always released because the customer moved on to a different checkout order.
        if ( ( $is_unpaid && ( ! $was_paid || $is_release_allowed ) ) || $attempt->is_superseded() ) {
            return $gift_cards;
        }

        // Pre-2.2.0 legacy orders have no checkout_token and intentionally wait until `completed`.
        $is_charging = OrderReader::is_paid_status( $status ) && $attempt->is_committed() && (string) $attempt->checkout_token !== '';
        $objection = $is_charging ? $this->get_objection_to_charge( $order, $attempt ) : null;
        $chargeable = $is_charging && $objection === null
            ? array_filter( $gift_cards, fn( OrderGiftCard $gift_card ): bool => $gift_card->is_capturable() )
            : [];

        if ( $objection !== null ) {
            OrderNotes::add( $order, $objection );
        }

        if ( $chargeable !== [] ) {
            $this->payment->charge_paid_order( $order_id, $chargeable );
        }

        foreach ( array_diff_key( $gift_cards, $chargeable ) as $gift_card ) {
            $this->ledger->update_gift_card( $gift_card, $gift_card->state, [ 'next_attempt_at' => null ] );
        }

        return [];
    }

    /**
     * Reactivation recovery: why the gift cards of an order that was paid while the plugin was deactivated can't be charged, because
     * the order changed in that time (see Scheduler::resume()).
     *
     * @return string|null Null when they can be charged
     * @throws \Throwable
     */
    private function get_objection_to_charge( WC_Order $order, OrderAttempt $attempt ): ?string {
        $total_cents = max( 0, $attempt->original_order_total_cents - $attempt->expected_gifty_cents );
        $excess_cents = $this->refund_ledger->get_excess_cents( $attempt );

        return match ( true ) {
            round( (float) $order->get_total( 'edit' ) * 100 ) > $total_cents => __( 'This order was paid while the plugin was not active, and its total was calculated without the gift card in that time. The gift card is not charged, because the customer may have paid the complete amount. Did the customer only pay the rest? Then put the order on hold and change it back to charge the gift card.', 'gifty-woocommerce' ),
            $excess_cents > 0 => PaymentHold::get_excess_message( $attempt, $excess_cents ),
            default => null,
        };
    }

    private function was_paid( WC_Order $order ): bool {
        return $order->get_date_paid( 'edit' ) !== null || $this->ledger->get_attempt( $order->get_id() )?->legacy_paid;
    }

    private function try( int $order_id, callable $callback ): void {
        try {
            $callback();
        } catch ( \Throwable $e ) {
            $this->log( $order_id, $e );
        }
    }

    private function log( int $order_id, \Throwable $e ): void {
        wc_get_logger()->error(
            sprintf( 'Order %d: %s in %s:%d', $order_id, $e->getMessage(), $e->getFile(), $e->getLine() ),
            [ 'source' => 'gifty' ]
        );
    }
}
