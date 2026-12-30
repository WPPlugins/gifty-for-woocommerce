<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\Client\Resources\Transaction;
use Gifty\WooCommerce\Ledger\LedgerDatabase;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\GiftyApi;
use Gifty\WooCommerce\Provider\ProviderException;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Executes gift card reservation, capture, release, and lost-response reconciliation against GiftyApi,
 * persisting every state transition in OrderLedger.
 *
 * Uses a write-ahead pattern (storing idempotency keys and pending states before calling Gifty) so interrupted
 * requests can safely reconcile remote state without double-charging or double-releasing.
 * Policy decisions (when to reserve, capture, or release) live in Checkout, Payment, and OrderTasks.
 */
class Reservation {
    // Default reservation hold window (65 min: covers typical 1-hour gateway payment windows plus webhook delay).
    const TERM = 65 * MINUTE_IN_SECONDS;

    const RELEASABLE_STATUSES = OrderReader::UNPAID_STATUSES;

    // Grace period before assuming an unconfirmed redeem() request was never processed by Gifty.
    const SETTLE_TIME = 2 * MINUTE_IN_SECONDS;

    private GiftyApi $api;
    private OrderLedger $ledger;

    public function __construct( GiftyApi $api, OrderLedger $ledger ) {
        $this->api = $api;
        $this->ledger = $ledger;
    }

    public static function get_term( int $order_id ): int {
        return max( MINUTE_IN_SECONDS, (int) apply_filters( 'gifty_wc_reservation_term', self::TERM, $order_id ) );
    }

    /**
     * Reserve all gift cards of an order for a new attempt to pay it. Existing reservations are kept.
     *
     * @param int $order_id
     * @param callable $get_code Returns the full code for the ID of a gift card, or null when it is not known
     *
     * @throws \Throwable When it is not possible to reserve the full amount
     */
    public function reserve_order( int $order_id, callable $get_code ): void {
        $this->run_exclusively( $order_id, function () use ( $order_id, $get_code ): void {
            // The customer can change the cart in another tab. That releases the gift cards within the same lock, and they stay released.
            if ( $this->ledger->get_attempt( $order_id )?->is_superseded() ) {
                throw new ProviderException(
                    __( 'This gift card is no longer linked to your order. Please place a new order.', 'gifty-woocommerce' ), ErrorCategory::Refused
                );
            }

            try {
                foreach ( $this->ledger->get_gift_cards( $order_id ) as $gift_card ) {
                    $this->reserve( $gift_card, $get_code( $gift_card->gift_card_id ) );
                }
            } finally {
                // Also when one of the gift cards could not be reserved, because the others are
                $this->restart_term( $order_id );
            }
        } );
    }

    /**
     * Serialize provider mutations (reserve, release, refund) per order using OrderLock::SCOPE_PROVIDER.
     * Kept separate from the main payment lock so incoming gateway webhooks never stall behind slow checkout/release calls.
     *
     * @throws \Throwable
     */
    public function run_exclusively( int $order_id, callable $callback, int $timeout = 15 ): mixed {
        return OrderLock::run( $order_id, $callback, OrderLock::SCOPE_PROVIDER, $timeout );
    }

    /**
     * Find out whether Gifty has reservations for an order of which the answer was lost
     *
     * @param int $order_id
     * @param callable $get_code Returns the full code for the ID of a gift card, or null when it is not known
     *
     * @throws ProviderException When it is still not known
     * @throws \Throwable
     */
    public function find_unknown_reservations( int $order_id, callable $get_code ): void {
        $has_unknown_reservation = fn( OrderGiftCard $gift_card ): bool => $gift_card->has_unknown_reservation();

        // The lock is not needed when there is nothing to do, which is almost always
        if ( array_filter( $this->ledger->get_gift_cards( $order_id ), $has_unknown_reservation ) === [] ) {
            return;
        }

        $this->run_exclusively( $order_id, function () use ( $order_id, $get_code, $has_unknown_reservation ): void {
            foreach ( array_filter( $this->ledger->get_gift_cards( $order_id ), $has_unknown_reservation ) as $gift_card ) {
                $this->find_unknown_reservation( $gift_card, $get_code( $gift_card->gift_card_id ) );
            }
        } );
    }

    /**
     * Release the gift cards of an order that is not paid. Every gift card is tried, also when an earlier one fails.
     *
     * @param int $order_id
     * @param callable|null $get_code Returns the full code for the ID of a gift card, or null when it is not known
     *
     * @throws \Throwable
     */
    public function release_order( int $order_id, ?callable $get_code = null ): void {
        $this->run_exclusively( $order_id, function () use ( $order_id, $get_code ): void {
            $error = null;

            foreach ( $this->ledger->get_gift_cards( $order_id ) as $gift_card ) {
                try {
                    $this->release( $gift_card, $get_code === null ? null : $get_code( $gift_card->gift_card_id ) );
                } catch ( \Throwable $e ) {
                    $error ??= $e;
                    $this->plan_next_attempt( $gift_card->id, $e );
                }
            }

            if ( $error !== null ) {
                throw $error;
            }
        } );
    }

    /**
     * Release the gift cards that an order continues without
     *
     * @param int             $order_id
     * @param OrderGiftCard[] $gift_cards
     *
     * @throws \Throwable When it is not certain that the customer gets the balance back. Trying it again helps then, but not when
     *                    Gifty refuses the release: in that case the shop hears about it, and the order can continue.
     */
    public function give_back( int $order_id, array $gift_cards ): void {
        $this->run_exclusively( $order_id, function () use ( $gift_cards ): void {
            foreach ( $gift_cards as $gift_card ) {
                try {
                    $this->release( $gift_card );
                } catch ( ProviderException $e ) {
                    if ( $e->category !== ErrorCategory::Refused ) {
                        throw $e;
                    }

                    $this->report_failure( $gift_card, $e, false );
                }
            }
        } );
    }

    /**
     * Give the customer the full term again, for example because the last attempt to pay failed or because a payment starts
     */
    public function restart_term( int $order_id ): void {
        $this->ledger->set_term( $order_id, time() + self::get_term( $order_id ) );
        Scheduler::plan_order( $order_id, $this->ledger->get_next_attempt_time( $order_id ) );
    }

    /**
     * Keep the gift cards reserved without a limit. The order waits for the shop or for a bank transfer.
     */
    public function stop_term( int $order_id ): void {
        $this->ledger->set_term( $order_id, null );
    }

    /**
     * Capture a reserved gift card, transitioning through CAPTURE_PENDING write-ahead before calling Gifty.
     *
     * @param OrderGiftCard $gift_card
     * @param callable|null $before_request Guard invoked before each API call (e.g. to verify the order lock is still held).
     *
     * @throws \Throwable If the reservation was released or Gifty could not confirm capture.
     */
    public function capture( OrderGiftCard $gift_card, ?callable $before_request = null ): void {
        $before_request ??= static fn(): bool => true;

        // An earlier attempt was interrupted, so Gifty can have charged the reservation already
        if ( $gift_card->state === OrderGiftCard::CAPTURE_PENDING ) {
            $before_request();
            $gift_card = $this->update_from_transaction( $gift_card );
        }

        if ( $gift_card->state === OrderGiftCard::CAPTURED ) {
            return;
        }

        if ( ! $gift_card->is_capturable() ) {
            throw new ProviderException( __( 'The gift card is no longer reserved', 'gifty-woocommerce' ), ErrorCategory::Refused );
        }

        $key = $this->get_capture_key( $gift_card );

        $this->change( $gift_card, OrderGiftCard::CAPTURABLE_STATES, [
            'state' => OrderGiftCard::CAPTURE_PENDING,
            'capture_idempotency_key' => $key,
            'capture_key_created_at' => LedgerDatabase::format_time(
                $key === $gift_card->capture_idempotency_key ? (int) $gift_card->capture_key_created_at : time()
            ),
        ] );

        $before_request();

        try {
            $transaction = $this->api->capture( (string) $gift_card->redeem_transaction_id, $key );
        } catch ( \Throwable $e ) {
            $error = ProviderException::from( $e, $this->api->get_retry_after() );

            // A refusal can also mean that the reservation was charged before, or that the shop released it at Gifty
            if ( $error->category === ErrorCategory::Refused ) {
                $before_request();

                if ( $this->update_from_transaction( $gift_card )->state === OrderGiftCard::CAPTURED ) {
                    return;
                }
            }

            $this->save_error( $gift_card, $error );

            throw $error;
        }

        $this->save_capture( $gift_card, $transaction->getId() );
    }

    /**
     * Release an uncaptured reservation (reconciling any unknown redeem or in-flight capture first).
     *
     * @param OrderGiftCard $gift_card
     * @param string|null   $code  Full gift card code if available (enables fast idempotent replay on lost redeem).
     * @param string        $state Target ledger state (`RELEASED` for expiry/cancel, `REFUNDED` for merchant refund).
     *
     * @throws \Throwable
     */
    public function release( OrderGiftCard $gift_card, ?string $code = null, string $state = OrderGiftCard::RELEASED ): void {
        if ( $gift_card->has_unknown_reservation() ) {
            $gift_card = $this->find_unknown_reservation( $gift_card, $code );
        }

        if ( $gift_card->state === OrderGiftCard::PENDING ) {
            $this->change( $gift_card, OrderGiftCard::PENDING, [ 'state' => OrderGiftCard::RELEASED, 'next_attempt_at' => null ] );

            return;
        }

        // The payment can have been interrupted after Gifty charged the reservation
        if ( $gift_card->state === OrderGiftCard::CAPTURE_PENDING ) {
            $gift_card = $this->update_from_transaction( $gift_card );
        }

        if ( ! $gift_card->is_capturable() ) {
            return;
        }

        try {
            $transaction_id = $this->api->release( (string) $gift_card->redeem_transaction_id )->getId();
        } catch ( \Throwable $e ) {
            $error = ProviderException::from( $e, $this->api->get_retry_after() );

            // The answer to an earlier attempt can be lost, or the shop released the gift card at Gifty
            if ( $error->category === ErrorCategory::Refused && ! $this->update_from_transaction( $gift_card, $state )->is_capturable() ) {
                return;
            }

            throw $error;
        }

        $this->save_release( $gift_card, $transaction_id, $state );
    }

    /**
     * Sync a gift card's ledger state from Gifty's transaction record (healing drifted capture/release states).
     *
     * @param OrderGiftCard $gift_card
     * @param string        $released_state Target ledger state when the reservation turns out to be released, see release().
     *
     * @throws \Throwable
     */
    private function update_from_transaction( OrderGiftCard $gift_card, string $released_state = OrderGiftCard::RELEASED ): OrderGiftCard {
        try {
            $transaction = $this->api->get_transaction( (string) $gift_card->redeem_transaction_id );
        } catch ( \Throwable $e ) {
            $error = ProviderException::from( $e, $this->api->get_retry_after() );

            // Gifty does not know the reservation, so it can't pay for the order until the shop has looked at it
            if ( $error->category === ErrorCategory::Refused ) {
                $this->save_error( $gift_card, $error );
            }

            throw $error;
        }

        if ( $transaction->getCapturedAt() !== null ) {
            $this->save_capture( $gift_card, $transaction->getId() );
        } elseif ( ! $transaction->isCapturable() ) {
            $this->save_release( $gift_card, $transaction->getId(), $released_state );
        }

        return $this->reload( $gift_card );
    }

    /**
     * Schedule the next retry for a failed release or a failed reactivation-recovery capture (`$is_charging = true`).
     *
     * @return int|null Unix timestamp of the next attempt, or null once retries are exhausted (or refused during capture).
     */
    public function plan_next_attempt( int $gift_card_id, \Throwable $e, bool $is_charging = false ): ?int {
        $gift_card = $this->ledger->get_gift_card( $gift_card_id );
        $error = ProviderException::from( $e );

        if ( $gift_card === null ) {
            return null;
        }

        $next_attempt = $is_charging && $error->category === ErrorCategory::Refused ? null : Scheduler::get_retry_time(
            $gift_card->retry_count, $error->category === ErrorCategory::AuthConfig, $error->retry_after
        );

        $this->ledger->update_gift_card( $gift_card, $gift_card->state, [
            'last_error_category' => $error->category->value,
            'next_attempt_at' => LedgerDatabase::format_time( $next_attempt ),
            'retry_count' => $gift_card->retry_count + 1,
        ] );

        if ( $next_attempt === null ) {
            $this->report_failure( $gift_card, $error, $is_charging );
        }

        Scheduler::plan_order( $gift_card->order_id, $next_attempt );

        return $next_attempt;
    }

    /**
     * The shop has to look at the gift card, because it is not tried again
     */
    private function report_failure( OrderGiftCard $gift_card, ProviderException $error, bool $is_charging ): void {
        wc_get_logger()->warning( sprintf(
            'Order %d: %s of gift card %s (%s) could not be %s: %s',
            $gift_card->order_id,
            OrderNotes::format_amount( $gift_card->amount_cents, $gift_card->currency ),
            $gift_card->gift_card_id,
            $gift_card->masked_code,
            $is_charging ? 'charged' : 'released',
            $error->getMessage()
        ), [ 'source' => 'gifty' ] );

        OrderNotes::add_for_gift_card(
            $gift_card,
            $is_charging
                /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                ? __( 'This order was paid while the plugin was not active, and gift card %1$s could not be charged for %2$s (%3$s). Check the gift card in Gifty.', 'gifty-woocommerce' )
                /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                : __( 'Gift card %1$s could not be released for %2$s (%3$s). Check the gift card in Gifty.', 'gifty-woocommerce' ),
            $gift_card->redeem_transaction_id ?? '-'
        );
    }

    /**
     * @throws \Throwable
     */
    private function reserve( OrderGiftCard $gift_card, ?string $code ): void {
        if ( $gift_card->is_covered() ) {
            return;
        }

        if ( $gift_card->state === OrderGiftCard::REFUNDED ) {
            throw new ProviderException( __( 'The gift card was refunded', 'gifty-woocommerce' ), ErrorCategory::Refused );
        }

        if ( $gift_card->state === OrderGiftCard::RESERVED ) {
            $gift_card = $this->update_from_transaction( $gift_card );
        }

        if ( $gift_card->has_unknown_reservation() ) {
            $gift_card = $this->find_unknown_reservation( $gift_card, $code );
        }

        if ( $gift_card->is_capturable() || $gift_card->is_covered() ) {
            return;
        }

        if ( $code === null ) {
            throw new ProviderException(
                __( 'The reservation was released and the gift card code is no longer stored.', 'gifty-woocommerce' ),
                ErrorCategory::Refused
            );
        }

        $this->redeem( $this->start_reservation( $gift_card ), $code );
    }

    /**
     * Store the key of a new reservation, before the request is sent
     *
     * @throws \Throwable
     */
    private function start_reservation( OrderGiftCard $gift_card ): OrderGiftCard {
        $this->change( $gift_card, $gift_card->state, [
            'state' => OrderGiftCard::PENDING,
            'redeem_transaction_id' => null,
            'capture_transaction_id' => null,
            'release_transaction_id' => null,
            'redeem_idempotency_key' => wp_generate_uuid4(),
            'redeem_key_created_at' => LedgerDatabase::format_time( time() ),
            'capture_idempotency_key' => null,
            'capture_key_created_at' => null,
            'last_error_category' => null,
            'next_attempt_at' => LedgerDatabase::format_time( time() + Reservation::get_term( $gift_card->order_id ) ),
            'retry_count' => 0,
        ] );

        return $this->reload( $gift_card );
    }

    /**
     * Send the request for a reservation with the key that is stored. When the answer gets lost it is sent once more. Not after
     * an error of Gifty itself: it repeats that answer for the same key, or asks to send fewer requests.
     *
     * @throws ProviderException
     * @throws \Throwable
     */
    private function redeem( OrderGiftCard $gift_card, string $code, bool $can_repeat = true ): OrderGiftCard {
        try {
            $transaction = $this->api->redeem(
                $code, $gift_card->amount_cents, $gift_card->currency, $gift_card->order_id, (string) $gift_card->redeem_idempotency_key
            );
        } catch ( \Throwable $e ) {
            $error = $can_repeat
                ? ProviderException::from( $e, $this->api->get_retry_after() )
                : ProviderException::from_repeated_request( $e, $this->api->get_retry_after() );

            if ( $error->category->is_certainly_not_executed() ) {
                $this->change( $gift_card, OrderGiftCard::PENDING, [
                    'state' => OrderGiftCard::RELEASED,
                    'redeem_idempotency_key' => null,
                    'redeem_key_created_at' => null,
                    'last_error_category' => $error->category->value,
                    'next_attempt_at' => null,
                ] );

                throw $error;
            }

            $this->change( $gift_card, OrderGiftCard::PENDING, [
                'last_error_category' => $error->category->value,
                'next_attempt_at' => LedgerDatabase::format_time( time() + self::SETTLE_TIME ),
            ] );
            Scheduler::plan_order( $gift_card->order_id, time() + self::SETTLE_TIME );

            if ( ! $can_repeat || $error->category !== ErrorCategory::Connection ) {
                throw $error;
            }

            return $this->redeem( $gift_card, $code, false );
        }

        return $this->save_reservation( $gift_card, $transaction );
    }

    /**
     * Reconcile a PENDING card whose redeem() response was lost: replay with the stored idempotency key when safe,
     * otherwise scan the card's transaction history via GiftyApi::find_redeem() and wait out SETTLE_TIME before releasing.
     *
     * @return OrderGiftCard Updated snapshot (RESERVED, CAPTURED, or RELEASED).
     * @throws ProviderException If remote state is still indeterminate.
     * @throws \Throwable
     */
    private function find_unknown_reservation( OrderGiftCard $gift_card, ?string $code ): OrderGiftCard {
        $key = (string) $gift_card->redeem_idempotency_key;
        $key_created_at = (int) $gift_card->redeem_key_created_at;
        $is_settled = $key_created_at < time() - self::SETTLE_TIME;

        // Replay the same idempotency key after a lost response, except after TemporaryApi (Gifty caches error responses for 24h).
        if ( $code !== null &&
             $gift_card->last_error_category !== ErrorCategory::TemporaryApi->value &&
             $key_created_at > time() - GiftyApi::IDEMPOTENCY_KEY_LIFETIME + HOUR_IN_SECONDS ) {
            try {
                return $this->redeem( $gift_card, $code, false );
            } catch ( ProviderException ) {
                // Gifty can be working on it right now
                $gift_card = $this->reload( $gift_card );
                $is_settled = false;
            }
        }

        try {
            $transaction = $this->api->find_redeem( $gift_card->gift_card_id, $key, $key_created_at );
        } catch ( \Throwable $e ) {
            throw ProviderException::from( $e, $this->api->get_retry_after() );
        }

        if ( $transaction !== null ) {
            $gift_card = $this->save_reservation( $gift_card, $transaction );

            return $transaction->isCapturable() ? $gift_card : $this->update_from_transaction( $gift_card );
        }

        if ( ! $is_settled ) {
            throw new ProviderException(
                __( 'Could not yet confirm whether the gift card is reserved.', 'gifty-woocommerce' ), ErrorCategory::TemporaryApi
            );
        }

        $this->change( $gift_card, OrderGiftCard::PENDING, [
            'state' => OrderGiftCard::RELEASED,
            'redeem_idempotency_key' => null,
            'redeem_key_created_at' => null,
            'next_attempt_at' => null,
        ] );

        return $this->reload( $gift_card );
    }

    /**
     * Reuse the stored capture key after a connection failure within the 24h window; rotate after server errors or expiry
     * (Gifty already enforces single capture per reservation, so a fresh key cannot double-charge).
     */
    private function get_capture_key( OrderGiftCard $gift_card ): string {
        $is_usable = $gift_card->capture_idempotency_key !== null &&
                     in_array( $gift_card->last_error_category, [ null, ErrorCategory::Connection->value ], true ) &&
                     $gift_card->capture_key_created_at > time() - GiftyApi::IDEMPOTENCY_KEY_LIFETIME + HOUR_IN_SECONDS;

        return $is_usable ? $gift_card->capture_idempotency_key : wp_generate_uuid4();
    }

    private function save_reservation( OrderGiftCard $gift_card, Transaction $transaction ): OrderGiftCard {
        $this->change( $gift_card, OrderGiftCard::PENDING, [
            'state' => OrderGiftCard::RESERVED,
            'redeem_transaction_id' => $transaction->getId(),
            'last_error_category' => null,
            'next_attempt_at' => LedgerDatabase::format_time( time() + self::get_term( $gift_card->order_id ) ),
            'retry_count' => 0,
        ] );

        OrderNotes::add_for_gift_card(
            $gift_card,
            /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
            __( 'Gift card %1$s reserved for %2$s (%3$s)', 'gifty-woocommerce' ),
            $transaction->getId()
        );

        return $this->reload( $gift_card );
    }

    private function save_capture( OrderGiftCard $gift_card, string $transaction_id ): void {
        // Another request can have found out the same
        $is_changed = $this->ledger->update_gift_card( $gift_card, OrderGiftCard::CAPTURABLE_STATES, [
            'state' => OrderGiftCard::CAPTURED,
            'capture_transaction_id' => $transaction_id,
            'last_error_category' => null,
            'next_attempt_at' => null,
            'retry_count' => 0,
        ] );

        if ( $is_changed ) {
            OrderNotes::add_for_gift_card(
                $gift_card,
                /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                __( 'Gift card %1$s captured for %2$s (%3$s)', 'gifty-woocommerce' ),
                $transaction_id
            );
        }
    }

    private function save_release( OrderGiftCard $gift_card, string $transaction_id, string $state ): void {
        $is_changed = $this->ledger->update_gift_card( $gift_card, OrderGiftCard::CAPTURABLE_STATES, [
            'state' => $state,
            'release_transaction_id' => $transaction_id,
            'last_error_category' => null,
            'next_attempt_at' => null,
            'retry_count' => 0,
        ] );

        if ( $is_changed ) {
            OrderNotes::add_for_gift_card(
                $gift_card,
                /* translators: 1: gift card code, masked, 2: amount, 3: transaction ID */
                __( 'Gift card %1$s released for %2$s (%3$s)', 'gifty-woocommerce' ),
                $transaction_id
            );
        }
    }

    /**
     * @throws ProviderException When another request changed the gift card at the same time
     */
    private function change( OrderGiftCard $gift_card, string|array $expected_state, array $data ): void {
        if ( ! $this->ledger->update_gift_card( $gift_card, $expected_state, $data ) ) {
            throw new ProviderException( 'The gift card is being processed by another request', ErrorCategory::TemporaryApi );
        }
    }

    /**
     * Remember why a reservation could not be charged. A refusal makes it a missing gift card, see Payment::get_missing_gift_cards().
     */
    private function save_error( OrderGiftCard $gift_card, ProviderException $error ): void {
        $this->ledger->update_gift_card( $gift_card, OrderGiftCard::CAPTURABLE_STATES, [ 'last_error_category' => $error->category->value ] );
    }

    private function reload( OrderGiftCard $gift_card ): OrderGiftCard {
        return $this->ledger->get_gift_card( $gift_card->id ) ??
               throw new ProviderException( 'The gift card does not belong to the order any more', ErrorCategory::Refused );
    }
}
