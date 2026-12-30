<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\LedgerDatabase;
use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderAttempt;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\ProviderException;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Decides whether an order can continue: only when every gift card is charged, or when the shop accepted the missing amount.
 *
 * Everything that wants to continue with an order ends up here: a payment, a status change (both by PaymentHooks), the
 * background tasks of OrderTasks and the buttons of OrderActions.
 *
 * Concurrent webhooks for the same order are serialized by holding OrderLock from the decision until the new status is
 * persisted, see confirm_saved_status() (with `shutdown` as a fallback unlock).
 */
class Payment {
    // Order statuses eligible to transition into a paid state via payment_complete().
    const PAYABLE_STATUSES = [ ...OrderReader::UNPAID_STATUSES, 'on-hold' ];

    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private Reservation $reservation;

    // Orders currently holding OrderLock until saved, keyed by order ID (bool: true = paid transition, false = on-hold).
    private array $locked_orders = [];

    public function __construct( OrderLedger $ledger, RefundLedger $refund_ledger, Reservation $reservation ) {
        $this->ledger = $ledger;
        $this->refund_ledger = $refund_ledger;
        $this->reservation = $reservation;
    }

    /**
     * Whether an order can continue after a payment. Charges the gift cards.
     *
     * @param string $new_status The status that WooCommerce gives the order
     * @param string $transaction_id The transaction of the payment provider
     *
     * @return PaymentDecision|null Null when the gift cards don't matter
     */
    public function decide_payment( int $order_id, string $new_status, string $transaction_id ): ?PaymentDecision {
        return $this->decide( $order_id, $new_status, null, fn(): ?PaymentDecision => $this->check_payment( $order_id, $transaction_id ) );
    }

    /**
     * Whether an order can get a paid status in another way than with a payment. Charges the gift cards.
     *
     * @return PaymentDecision|null Null when the gift cards don't matter
     */
    public function decide_status_change( int $order_id, string $new_status ): ?PaymentDecision {
        // The decision about this order is made already, and this is how it continues
        if ( $this->is_charged( $order_id ) ) {
            return null;
        }

        return $this->decide( $order_id, $new_status, $new_status, fn(): ?PaymentDecision => $this->check_status_change( $order_id, $new_status ) );
    }

    /**
     * Clear transient hold metadata and release the order lock once the expected status is committed in the database.
     */
    public function confirm_saved_status( int $order_id ): void {
        if ( ! isset( $this->locked_orders[ $order_id ] ) ) {
            return;
        }

        try {
            $status = OrderReader::get_saved_status( $order_id );

            // Another plugin can save the order in between
            if ( $this->locked_orders[ $order_id ] ? ! OrderReader::is_paid_status( $status ) : $status !== 'on-hold' ) {
                return;
            }

            // Here already, because the hooks for the new status come after this: they must not see an order that is on hold
            if ( $this->locked_orders[ $order_id ] && OrderLock::is_held( $order_id ) ) {
                $this->finish_hold( $order_id );
            }

            $this->unlock( $order_id );
        } catch ( \Throwable $e ) {
            $this->log_error( $order_id, $e );
        }
    }

    public function unlock( int $order_id ): void {
        unset( $this->locked_orders[ $order_id ] );
        OrderLock::release( $order_id );
    }

    public function is_on_hold( int $order_id ): bool {
        try {
            return $this->ledger->get_attempt( $order_id )?->is_on_hold() ?? false;
        } catch ( \Throwable $e ) {
            $this->log_error( $order_id, $e );

            return false;
        }
    }

    /**
     * Let an order continue that is on hold because Gifty could not be reached
     *
     * @throws \Throwable
     */
    public function recover( int $order_id ): void {
        if ( $this->ledger->get_attempt( $order_id )?->hold_state !== OrderAttempt::HOLD_TEMPORARY ) {
            return;
        }

        $this->ledger->lock( $order_id, function () use ( $order_id ): void {
            $attempt = $this->ledger->get_attempt( $order_id );

            if ( $attempt?->hold_state !== OrderAttempt::HOLD_TEMPORARY ) {
                return;
            }

            // The shop decided something else in the meantime
            if ( OrderReader::get_saved_status( $order_id ) !== 'on-hold' ) {
                $this->end_hold( $order_id );

                return;
            }

            // Stored before the attempt, so that it also counts when something goes wrong that nobody expected
            $this->ledger->update_attempt( $order_id, [
                'next_attempt_at' => LedgerDatabase::format_time( Scheduler::get_retry_time( $attempt->retry_count + 1 ) ),
                'retry_count' => $attempt->retry_count + 1,
            ] );
            $this->resume( $attempt );
        } );
    }

    /**
     * Reactivation recovery: capture open reservations on an order already in a paid status (caller holds the order lock).
     * Leaves the WooCommerce order status untouched because fulfillment may already be underway. Every gift card is tried, also
     * when an earlier one fails.
     *
     * @param int             $order_id
     * @param OrderGiftCard[] $gift_cards
     *
     * @throws LockLostException
     * @throws LedgerException
     */
    public function charge_paid_order( int $order_id, array $gift_cards ): void {
        $this->end_hold( $order_id );

        foreach ( $gift_cards as $gift_card ) {
            try {
                $this->reservation->capture( $gift_card, fn() => $this->check_lock( $order_id ) );
            } catch ( LockLostException $e ) {
                throw $e;
            } catch ( \Throwable $e ) {
                $this->reservation->plan_next_attempt( $gift_card->id, $e, true );
            }
        }
    }

    /**
     * Try an order again right away that is on hold because Gifty could not be reached
     *
     * @throws \Throwable
     */
    public function retry( int $order_id ): void {
        $this->ledger->update_attempt( $order_id, [ 'retry_count' => 0 ], [ 'hold_state' => OrderAttempt::HOLD_TEMPORARY ] );
        $this->recover( $order_id );
    }

    /**
     * The order left the status on hold, so it must never continue automatically
     *
     * @throws LedgerException
     */
    public function end_hold( int $order_id ): void {
        $this->ledger->update_attempt( $order_id, [
            'hold_state' => OrderAttempt::HOLD_CANCELLED,
            'intended_status' => null,
            'next_attempt_at' => null,
        ], [ 'hold_state' => OrderAttempt::ON_HOLD_STATES ] );
    }

    /**
     * The payment is completed
     *
     * @throws LedgerException
     */
    private function finish_hold( int $order_id ): void {
        $is_overridden = $this->ledger->get_attempt( $order_id )?->overridden_by !== null;

        $this->ledger->update_attempt( $order_id, [
            'hold_state' => $is_overridden ? OrderAttempt::HOLD_OVERRIDDEN : OrderAttempt::HOLD_NONE,
            'intended_status' => null,
            'next_attempt_at' => null,
            'retry_count' => 0,
            'last_error_category' => null,
        ] );
    }

    /**
     * The gift cards that don't pay for their part of an order that is on hold
     *
     * @return array<int, OrderGiftCard>
     * @throws LedgerException
     */
    public function get_shortfall( int $order_id ): array {
        $attempt = $this->ledger->get_attempt( $order_id );

        return $attempt?->hold_state === OrderAttempt::HOLD_SHORTFALL
            ? $this->get_missing_gift_cards( $attempt, $this->ledger->get_gift_cards( $order_id ) )
            : [];
    }

    /**
     * The shop delivers the order without the missing amount, for example because the customer paid it in another way
     *
     * @param int $order_id
     * @param int $user_id
     * @param callable $is_expected Whether the shop knows about exactly these missing gift cards
     *
     * @throws \Throwable
     */
    public function accept_shortfall( int $order_id, int $user_id, callable $is_expected ): void {
        $changed_error = __( 'The order has changed in the meantime. Check the missing amount and try again.', 'gifty-woocommerce' );
        $missing = $this->get_shortfall( $order_id );

        if ( ! $is_expected( $missing ) ) {
            throw new \RuntimeException( $changed_error );
        }

        // The order does not need these gift cards any more, so the customer gets the balance that is still reserved
        $this->reservation->give_back( $order_id, $missing );

        $this->ledger->lock( $order_id, function () use ( $order_id, $user_id, $is_expected, $changed_error ): void {
            // Nothing is missing any more when it turned out that Gifty charged the gift cards after all
            $missing = $this->get_shortfall( $order_id );

            if ( $this->ledger->get_attempt( $order_id )?->hold_state !== OrderAttempt::HOLD_SHORTFALL ||
                 OrderReader::get_saved_status( $order_id ) !== 'on-hold' ||
                 ( $missing !== [] && ! $is_expected( $missing ) ) ) {
                throw new \RuntimeException( $changed_error );
            }

            if ( $missing !== [] ) {
                $this->save_accepted_shortfall( $order_id, $user_id, $missing );
            }

            $this->resume( $this->ledger->get_attempt( $order_id ) );
        } );
    }

    /**
     * @param int             $order_id
     * @param int             $user_id
     * @param OrderGiftCard[] $gift_cards The missing gift cards
     *
     * @throws LedgerException
     */
    private function save_accepted_shortfall( int $order_id, int $user_id, array $gift_cards ): void {
        foreach ( $gift_cards as $gift_card ) {
            $this->ledger->update_gift_card( $gift_card, $gift_card->state, [
                'state' => OrderGiftCard::SHORTFALL_ACCEPTED,
                'next_attempt_at' => null,
            ] );
        }

        $accepted = array_filter(
            $this->ledger->get_gift_cards( $order_id ),
            fn( OrderGiftCard $gift_card ): bool => $gift_card->state === OrderGiftCard::SHORTFALL_ACCEPTED
        );

        $this->ledger->update_attempt( $order_id, [
            'hold_state' => OrderAttempt::HOLD_OVERRIDDEN,
            'overridden_by' => $user_id,
            'overridden_at' => LedgerDatabase::format_time( time() ),
            'overridden_shortfall_cents' => self::get_total( $accepted ),
            'overridden_card_ids' => wp_json_encode( array_column( $accepted, 'gift_card_id' ) ),
        ] );

        OrderNotes::add( $order_id, sprintf(
            /* translators: 1: name of the employee, 2: amount, 3: gift card codes, masked */
            __( '%1$s continued this order without the missing gift card amount of %2$s (%3$s).', 'gifty-woocommerce' ),
            get_userdata( $user_id )->display_name ?? $user_id,
            OrderNotes::format_amount( self::get_total( $gift_cards ), reset( $gift_cards )->currency ),
            OrderNotes::format_codes( $gift_cards )
        ), true );
    }

    /**
     * @param OrderGiftCard[] $gift_cards
     */
    public static function get_total( array $gift_cards ): int {
        return array_sum( array_map( fn( OrderGiftCard $gift_card ): int => $gift_card->amount_cents, $gift_cards ) );
    }

    /**
     * @param string|null $intended_status The status for an order that continues later, or null to complete the payment then
     * @param callable $check Makes the decision, within the lock of the order
     */
    private function decide( int $order_id, string $new_status, ?string $intended_status, callable $check ): ?PaymentDecision {
        // The orders are not in the tables yet. Versions before 2.2.0 charged the gift cards when an order was completed, so that
        // is the only status that has to wait.
        if ( ! Migrator::is_ledger_ready() && $new_status !== 'completed' ) {
            return null;
        }

        try {
            $decision = $check();
        } catch ( \Throwable $e ) {
            $decision = $this->decide_after_error( $order_id, $e, $intended_status );
        }

        $this->keep_lock_until_saved( $order_id, $decision );

        return $decision;
    }

    /**
     * @return PaymentDecision|null Null when the gift cards don't matter
     * @throws \Throwable
     */
    private function check_payment( int $order_id, string $transaction_id ): ?PaymentDecision {
        // This request charged the gift cards already, and lets the order continue now
        if ( $this->is_charged( $order_id ) ) {
            return PaymentDecision::proceed();
        }

        // Another request is working on the payment, and finishes it
        if ( ! $this->lock( $order_id ) ) {
            return PaymentDecision::block();
        }

        $attempt = $this->ledger->recover_commitment( $order_id );
        $status = OrderReader::get_saved_status( $order_id );

        if ( ! $attempt?->is_committed() ) {
            return null;
        }

        // A second message about the payment, or a request with outdated data
        if ( in_array( $status, [ ...wc_get_is_paid_statuses(), 'refunded' ], true ) ) {
            return PaymentDecision::block();
        }

        // A status of the shop itself counts as paid, so normally its gift cards are charged already
        $is_uncharged = OrderReader::is_paid_status( $status ) && $this->has_capturable_gift_card( $order_id );

        if ( ! $is_uncharged && ! in_array( $status, self::PAYABLE_STATUSES, true ) ) {
            return null;
        }

        $this->ledger->save_gateway_transaction( $order_id, $transaction_id );

        if ( $attempt->is_on_hold() ) {
            return PaymentDecision::block( $this->continue_hold( $attempt, $status ) );
        }

        return $this->charge( $attempt );
    }

    /**
     * @return PaymentDecision|null Null when the gift cards don't matter
     * @throws \Throwable
     */
    private function check_status_change( int $order_id, string $intended_status ): ?PaymentDecision {
        if ( ! $this->lock( $order_id ) ) {
            return PaymentDecision::block();
        }

        $attempt = $this->ledger->recover_commitment( $order_id );
        $is_paid = OrderReader::is_paid_status( OrderReader::get_saved_status( $order_id ) );

        // Nothing to charge: the order has its full total, or it was paid before and all gift cards are charged
        if ( ! $attempt?->is_committed() || ( $is_paid && ! $this->has_capturable_gift_card( $order_id ) ) ) {
            return null;
        }

        if ( $attempt->is_on_hold() ) {
            return PaymentDecision::block();
        }

        return $this->charge( $attempt, $intended_status );
    }

    /**
     * Something unexpected went wrong, for example the database did not answer. The order must not continue then.
     */
    private function decide_after_error( int $order_id, \Throwable $e, ?string $intended_status ): PaymentDecision {
        $this->log_error( $order_id, $e );

        if ( $e instanceof LockLostException ) {
            return PaymentDecision::block();
        }

        $hold = PaymentHold::temporary( new ProviderException(
            __( 'An unexpected error occurred. Check the WooCommerce logs for details.', 'gifty-woocommerce' ), ErrorCategory::TemporaryApi, $e
        ) );

        try {
            $this->save_hold( $order_id, $hold, $intended_status, 0 );
        } catch ( LockLostException ) {
            return PaymentDecision::block();
        } catch ( \Throwable $e ) {
            $this->log_error( $order_id, $e );
            $hold = PaymentHold::manual();
        }

        return PaymentDecision::block( $hold );
    }

    /**
     * A payment comes in for an order that is on hold already
     *
     * @return PaymentHold|null Null when there is nothing to do
     * @throws LedgerException
     */
    private function continue_hold( OrderAttempt $attempt, string $status ): ?PaymentHold {
        // Completing the payment does more than changing the status, so that has to happen when the order continues
        $this->ledger->update_attempt( $attempt->order_id, [ 'intended_status' => null ] );

        // The request that stored the hold was interrupted before it changed the status
        if ( $status === 'on-hold' ) {
            return null;
        }

        return $attempt->hold_state === OrderAttempt::HOLD_SHORTFALL
            ? $this->get_shortfall_hold( $attempt, $this->get_shortfall( $attempt->order_id ) )
            : PaymentHold::temporary( new ProviderException( (string) $attempt->last_error_category, ErrorCategory::TemporaryApi ) );
    }

    /**
     * Charge all gift cards. If that is not possible, store why the order can't continue.
     *
     * @throws \Throwable
     */
    private function charge( OrderAttempt $attempt, ?string $intended_status = null ): PaymentDecision {
        $hold = $this->charge_gift_cards( $attempt );

        if ( $hold !== null ) {
            $this->save_hold( $attempt->order_id, $hold, $intended_status, 0 );
        }

        $this->check_lock( $attempt->order_id );

        return $hold === null ? PaymentDecision::proceed() : PaymentDecision::block( $hold );
    }

    /**
     * @return PaymentHold|null Null when every gift card pays for its part
     * @throws LockLostException
     * @throws \Throwable
     */
    private function charge_gift_cards( OrderAttempt $attempt ): ?PaymentHold {
        $gift_cards = $this->ledger->get_gift_cards( $attempt->order_id );

        if ( count( $gift_cards ) !== $attempt->expected_card_count || self::get_total( $gift_cards ) !== $attempt->expected_gifty_cents ) {
            throw new LedgerException( 'The stored gift cards are not complete' );
        }

        // An order that was paid before is delivered, or will be. Only what is still reserved has to be charged.
        $is_paid = OrderReader::is_paid_status( OrderReader::get_saved_status( $attempt->order_id ) );
        $missing = $is_paid ? [] : $this->get_missing_gift_cards( $attempt, $gift_cards );

        // Don't charge the other gift cards as long as the shop has not decided what happens with the order
        if ( $missing !== [] ) {
            return $this->get_shortfall_hold( $attempt, $missing );
        }

        $excess = $this->refund_ledger->get_excess_cents( $attempt );

        if ( $excess > 0 ) {
            return PaymentHold::excess( $attempt, $excess );
        }

        // When this is interrupted, the payment provider gets the time to report the payment again
        $this->reservation->restart_term( $attempt->order_id );

        foreach ( $gift_cards as $gift_card ) {
            if ( ! $gift_card->is_capturable() ) {
                continue;
            }

            try {
                $this->reservation->capture( $gift_card, fn() => $this->check_lock( $attempt->order_id ) );
            } catch ( LockLostException $e ) {
                throw $e;
            } catch ( \Throwable $e ) {
                return ProviderException::from( $e )->category === ErrorCategory::Refused
                    ? PaymentHold::shortfall( [ $gift_card ], $attempt->currency, $e->getMessage() )
                    : PaymentHold::temporary( $e );
            }
        }

        return null;
    }

    /**
     * Continue with an order that is on hold. Call this within the lock of the order.
     *
     * @throws \Throwable
     */
    private function resume( OrderAttempt $attempt ): void {
        $order_id = $attempt->order_id;

        try {
            $hold = $this->charge_gift_cards( $attempt );
        } catch ( LockLostException $e ) {
            throw $e;
        } catch ( \Throwable $e ) {
            $this->log_error( $order_id, $e );
            $hold = PaymentHold::temporary( $e );
        }

        $this->check_lock( $order_id );

        // The shop can change the order while the gift cards are charged
        if ( OrderReader::get_saved_status( $order_id ) !== 'on-hold' ) {
            $this->end_hold( $order_id );

            return;
        }

        if ( $hold !== null ) {
            $retry_count = $attempt->hold_state === OrderAttempt::HOLD_TEMPORARY ? $attempt->retry_count + 1 : 0;
            $next_attempt = $this->save_hold( $order_id, $hold, $attempt->intended_status, $retry_count );

            // Not for every attempt
            if ( $hold->state !== $attempt->hold_state || $next_attempt === null ) {
                OrderNotes::add( $order_id, $hold->message );
            }

            return;
        }

        $this->locked_orders[ $order_id ] = true;

        try {
            $order = OrderReader::reload( $order_id );
            $is_completed = $attempt->intended_status !== null
                ? $order?->update_status( $attempt->intended_status )
                : $order?->payment_complete( (string) $attempt->gateway_transaction_id );

            // Another plugin can give the order a status that does not count as paid. The payment is completed then as well.
            if ( $is_completed && $order->has_status( (string) OrderReader::get_saved_status( $order_id ) ) ) {
                $this->finish_hold( $order_id );
            }
        } finally {
            // Only when the order is not saved, see confirm_saved_status()
            unset( $this->locked_orders[ $order_id ] );
        }
    }

    /**
     * @return int|null The time of the next attempt
     * @throws LockLostException
     * @throws \Throwable
     */
    private function save_hold( int $order_id, PaymentHold $hold, ?string $intended_status, int $retry_count ): ?int {
        $this->check_lock( $order_id );

        $next_attempt = $hold->get_next_attempt( $retry_count );

        $is_saved = $this->ledger->update_attempt( $order_id, [
            'hold_state' => $hold->state,
            'intended_status' => $intended_status,
            'next_attempt_at' => LedgerDatabase::format_time( $next_attempt ),
            'retry_count' => $retry_count,
            'last_error_category' => $hold->category->value,
        ] );

        if ( ! $is_saved ) {
            throw new LedgerException( 'The gift cards of the order are not in the tables' );
        }

        Scheduler::plan_order( $order_id, $next_attempt );

        return $next_attempt;
    }

    /**
     * The gift cards that certainly don't pay for their part of the order
     *
     * @param OrderAttempt $attempt
     * @param array<int, OrderGiftCard> $gift_cards
     *
     * @return array<int, OrderGiftCard>
     */
    private function get_missing_gift_cards( OrderAttempt $attempt, array $gift_cards ): array {
        return array_filter( $gift_cards, fn( OrderGiftCard $gift_card ): bool => ! $gift_card->is_covered() && (
            // The customer took the gift cards back to use them for another order
            $attempt->is_superseded() ||
            ! $gift_card->is_capturable() ||
            $gift_card->last_error_category === ErrorCategory::Refused->value
        ) );
    }

    /**
     * @param array<int, OrderGiftCard> $gift_cards
     */
    private function get_shortfall_hold( OrderAttempt $attempt, array $gift_cards ): PaymentHold {
        $is_refunded = in_array( OrderGiftCard::REFUNDED, array_column( $gift_cards, 'state' ), true );

        return PaymentHold::shortfall( $gift_cards, $attempt->currency, match ( true ) {
            $attempt->is_superseded() => __( 'The customer changed the cart or the gift cards after this order was placed', 'gifty-woocommerce' ),
            $is_refunded => __( 'The gift card was refunded', 'gifty-woocommerce' ),
            default => __( 'The gift card is no longer reserved', 'gifty-woocommerce' ),
        } );
    }

    /**
     * @throws LedgerException
     */
    private function has_capturable_gift_card( int $order_id ): bool {
        foreach ( $this->ledger->get_gift_cards( $order_id ) as $gift_card ) {
            if ( $gift_card->is_capturable() ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return bool False when another request is working on the order
     */
    private function lock( int $order_id ): bool {
        $is_locked = OrderLock::acquire( $order_id );
        $this->log( $order_id, $is_locked ? 'locked for a payment' : 'another request is working on the payment' );

        return $is_locked;
    }

    /**
     * @throws LockLostException
     */
    private function check_lock( int $order_id ): void {
        if ( ! OrderLock::is_held( $order_id ) ) {
            throw new LockLostException( 'The connection with the database was lost, so another request can be working on the payment' );
        }
    }

    /**
     * Other requests have to wait until they can see the result of the decision
     */
    private function keep_lock_until_saved( int $order_id, ?PaymentDecision $decision ): void {
        if ( $decision !== null ) {
            $this->log( $order_id, match ( true ) {
                ! $decision->is_blocked => 'all gift cards are charged',
                $decision->hold !== null => 'on hold, ' . $decision->hold->state . ' (' . $decision->hold->category->value . ')',
                default => 'the payment is not processed',
            } );
        }

        if ( $decision === null || ( $decision->is_blocked && $decision->hold === null ) ) {
            $this->unlock( $order_id );
        } else {
            $this->locked_orders[ $order_id ] = ! $decision->is_blocked;
        }
    }

    /**
     * Whether this request already captured all gift cards for the order and still holds its lock.
     */
    public function is_charged( int $order_id ): bool {
        return ( $this->locked_orders[ $order_id ] ?? false ) && OrderLock::is_locked( $order_id );
    }

    private function log( int $order_id, string $message ): void {
        wc_get_logger()->info( sprintf( 'Payment of order %d: %s', $order_id, $message ), [ 'source' => 'gifty' ] );
    }

    private function log_error( int $order_id, \Throwable $e ): void {
        wc_get_logger()->error(
            sprintf( 'Payment of order %d: %s in %s:%d', $order_id, $e->getMessage(), $e->getFile(), $e->getLine() ),
            [ 'source' => 'gifty' ]
        );
    }
}
