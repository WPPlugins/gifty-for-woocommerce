<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\GiftCardRefund;
use Gifty\WooCommerce\Ledger\LedgerDatabase;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Ledger\RefundOperation;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\GiftyApi;
use Gifty\WooCommerce\Provider\ProviderException;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Executes merchant-initiated gift card refunds in Gifty and then creates the linked WooCommerce refund.
 *
 * Write-ahead design: the full operation (requested amount, line items and an idempotency key per gift card) is persisted in
 * RefundLedger before any API call. So when an answer of Gifty is lost, Action Scheduler (OrderTasks) or the merchant can
 * continue without refunding twice. Creating the WooCommerce refund is never repeated: when that fails the order gets a note.
 */
class RefundProcessor {
    // Delay before Action Scheduler picks up an operation that did not finish synchronously.
    const INTERRUPTED_AFTER = 5 * MINUTE_IN_SECONDS;

    private GiftyApi $api;
    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private Reservation $reservation;

    // What went wrong in the last attempt of this request, for the employee who is waiting for the answer.
    private ?string $last_error = null;

    public function __construct( GiftyApi $api, OrderLedger $ledger, RefundLedger $refund_ledger, Reservation $reservation ) {
        $this->api = $api;
        $this->ledger = $ledger;
        $this->refund_ledger = $refund_ledger;
        $this->reservation = $reservation;

        Hooks::add_action( 'woocommerce_create_refund', [ $this, 'link_refund' ], 10, 2 );
    }

    /**
     * Start a new gift card refund operation or idempotently resume an existing one with the same operation ID and payload.
     *
     * @param WC_Order $order
     * @param string   $operation_id Client/server-issued UUID identifying this refund submission.
     * @param int      $cents        Amount to refund to gift cards, in cents.
     * @param string   $reason       Merchant refund reason.
     * @param array    $line_items   Line items in `wc_create_refund()` format.
     * @param bool     $is_restocked Whether to restock refunded items in WooCommerce.
     * @param int      $user_id      WordPress user ID initiating the refund.
     *
     * @throws \Throwable With a merchant-facing message if validation fails or another open operation exists.
     */
    public function start( WC_Order $order, string $operation_id, int $cents, string $reason, array $line_items, bool $is_restocked, int $user_id ): RefundOperation {
        return $this->reservation->run_exclusively( $order->get_id(), function () use ( $order, $operation_id, $cents, $reason, $line_items, $is_restocked, $user_id ): RefundOperation {
            $payload_hash = hash( 'sha256', (string) wp_json_encode( [ $cents, $line_items, $is_restocked, $reason ] ) );
            $existing = $this->refund_ledger->get_operation( $operation_id ) ?? $this->refund_ledger->get_open_operation( $order->get_id() );

            if ( $existing !== null ) {
                if ( $existing->operation_id !== $operation_id || $existing->order_id !== $order->get_id() || $existing->payload_hash !== $payload_hash ) {
                    throw new \RuntimeException( sprintf(
                        /* translators: %s: amount */
                        __( 'Another Gifty refund of %s is already in progress for this order. Refresh the page to see its status.', 'gifty-woocommerce' ),
                        OrderNotes::format_amount( $existing->requested_cents, $existing->currency )
                    ) );
                }

                return $this->run( $operation_id );
            }

            $refunds = $this->divide( $order, $cents );

            $this->refund_ledger->create_operation( [
                'operation_id' => $operation_id,
                'order_id' => $order->get_id(),
                'requested_cents' => $cents,
                'currency' => $order->get_currency( 'edit' ),
                'payload_hash' => $payload_hash,
                'line_items_json' => wp_json_encode( $line_items ),
                'refund_reason' => $reason,
                'restock_items' => (int) $is_restocked,
                'state' => RefundOperation::PENDING_PROVIDER,
                'next_attempt_at' => LedgerDatabase::format_time( time() + self::INTERRUPTED_AFTER ),
                'created_by' => $user_id,
            ], $refunds );
            Scheduler::plan_order( $order->get_id(), time() + self::INTERRUPTED_AFTER );

            return $this->run( $operation_id );
        } );
    }

    /**
     * @return string|null What went wrong in the last attempt of this request
     */
    public function get_last_error(): ?string {
        return $this->last_error;
    }

    /**
     * Continue in the background with a refund that was interrupted
     *
     * @throws \Throwable
     */
    public function continue_order( int $order_id ): void {
        $operation = $this->refund_ledger->get_open_operation( $order_id );

        if ( $operation?->next_attempt_at === null || $operation->next_attempt_at > time() ) {
            return;
        }

        $this->reservation->run_exclusively( $order_id, fn() => $this->run( $operation->operation_id ), 0 );
    }

    /**
     * The shop does not want to wait for the next attempt
     *
     * @throws \Throwable
     */
    public function retry( RefundOperation $operation ): RefundOperation {
        return $this->reservation->run_exclusively( $operation->order_id, function () use ( $operation ): RefundOperation {
            $this->refund_ledger->update_operation( $operation, RefundOperation::OPEN_STATES, [ 'retry_count' => 0 ] );

            return $this->run( $operation->operation_id );
        } );
    }

    /**
     * Link the refund of WooCommerce to its operation before it is saved, so emails show the right amount.
     *
     * @param WC_Order_Refund $refund
     * @param array           $args   The arguments of wc_create_refund()
     */
    public function link_refund( $refund, $args ): void {
        $operation = $args['gifty_operation'] ?? null;

        if ( $refund instanceof WC_Order_Refund && $operation instanceof RefundOperation ) {
            $refund->update_meta_data( RefundLedger::OPERATION_META_KEY, $operation->operation_id );

            // In the background nobody is logged in
            $refund->set_refunded_by( $operation->created_by );
        }
    }

    /**
     * Continue with an operation as far as possible. The caller holds the provider lock.
     *
     * @throws \Throwable
     */
    private function run( string $operation_id ): RefundOperation {
        $operation = $this->refund_ledger->get_operation( $operation_id );
        $this->last_error = null;

        try {
            if ( $operation->state === RefundOperation::PROVIDER_COMPLETED ) {
                // Doing it again could put items back in stock twice, and send the email to the customer twice
                $this->finish( $operation, __( 'The connection was interrupted.', 'gifty-woocommerce' ) );
            } elseif ( $operation->is_open() && $this->refund_gift_cards( $operation ) ) {
                $this->create_wc_refund( $this->refund_ledger->get_operation( $operation_id ) );
            }
        } catch ( \Throwable $e ) {
            $this->log( $operation, $e );
            $this->plan_next_attempt( $operation, $e );
        }

        return $this->refund_ledger->get_operation( $operation_id );
    }

    /**
     * Allocate the requested refund amount across the order's remaining gift card balances (FIFO).
     *
     * A reservation that is not charged yet can only be released as a whole. For a part of it the reservation is charged
     * first, which is only possible when the order is paid (version 2.1.1 charged the gift cards when it was completed).
     *
     * @return array<array<string, mixed>>
     * @throws \Throwable
     */
    private function divide( WC_Order $order, int $cents ): array {
        $gift_cards = $this->ledger->get_gift_cards( $order->get_id() );
        $remaining = $this->refund_ledger->get_remaining_cents( $order->get_id(), true );
        $is_paid = OrderReader::is_paid_status( OrderReader::get_saved_status( $order->get_id() ) ) ||
                   $order->get_date_paid( 'edit' ) !== null;
        $refunds = [];

        if ( $cents <= 0 || $cents > array_sum( $remaining ) ) {
            throw new \RuntimeException( sprintf(
                /* translators: %s: amount */
                __( 'Enter an amount greater than zero and no more than %s.', 'gifty-woocommerce' ),
                OrderNotes::format_amount( array_sum( $remaining ), $order->get_currency() )
            ) );
        }

        foreach ( $remaining as $gift_card_id => $available ) {
            $amount = min( $cents, $available );
            $gift_card = $gift_cards[ $gift_card_id ];

            if ( $amount === 0 ) {
                continue;
            }

            $is_released = $gift_card->is_capturable() && $amount === $gift_card->amount_cents;

            if ( $gift_card->is_capturable() && ! $is_released ) {
                // The rest of the reservation would still be needed to pay for the order
                if ( ! $is_paid ) {
                    throw new \RuntimeException( sprintf(
                        /* translators: 1: gift card code, masked, 2: amount */
                        __( 'This order has not been paid yet, so gift card %1$s can only be released in full (%2$s).', 'gifty-woocommerce' ),
                        $gift_card->masked_code,
                        OrderNotes::format_amount( $gift_card->amount_cents, $gift_card->currency )
                    ) );
                }

                $this->reservation->capture( $gift_card );
                $gift_card = $this->ledger->get_gift_card( $gift_card->id );
            }

            $cents -= $amount;
            $refunds[] = [
                'order_gift_card_id' => $gift_card->id,
                'original_transaction_id' => (string) ( $gift_card->capture_transaction_id ?? $gift_card->redeem_transaction_id ),
                'amount_cents' => $amount,
                'type' => $is_released ? GiftCardRefund::TYPE_RELEASE : GiftCardRefund::TYPE_REFUND,
            ];
        }

        return $refunds;
    }

    /**
     * @return bool Whether everything is done in Gifty, and at least one gift card is refunded
     * @throws \Throwable
     */
    private function refund_gift_cards( RefundOperation $operation ): bool {
        $error = null;

        foreach ( $this->refund_ledger->get_refunds_of_operation( $operation->operation_id ) as $refund ) {
            if ( $refund->state !== GiftCardRefund::PENDING ) {
                continue;
            }

            try {
                $this->refund_gift_card( $operation, $refund );
            } catch ( \Throwable $e ) {
                $error = ProviderException::from( $e );

                if ( $error->category->is_certainly_not_executed() ) {
                    $this->fail_refund( $refund, $error );
                } else {
                    $this->refund_ledger->update_refund( $refund, GiftCardRefund::PENDING, [ 'last_error_category' => $error->category->value ] );
                }
            }
        }

        $states = array_column( $this->refund_ledger->get_refunds_of_operation( $operation->operation_id ), 'state' );

        // As long as the result of one gift card is not known, a new refund could give the same amount back twice
        if ( in_array( GiftCardRefund::PENDING, $states, true ) ) {
            $this->plan_next_attempt( $operation, $error ?? new \RuntimeException( 'The refund is not finished' ) );

            return false;
        }

        $is_refunded = in_array( GiftCardRefund::COMPLETED, $states, true );

        return $this->change_state( $operation, $is_refunded ? RefundOperation::PROVIDER_COMPLETED : RefundOperation::FAILED ) && $is_refunded;
    }

    /**
     * @throws \Throwable
     */
    private function refund_gift_card( RefundOperation $operation, GiftCardRefund $refund ): void {
        if ( $refund->type === GiftCardRefund::TYPE_RELEASE ) {
            $refund = $this->release_gift_card( $refund );
        } elseif ( $this->has_to_be_searched( $refund ) ) {
            $refund = $this->search_refund( $refund );
        }

        if ( $refund->state === GiftCardRefund::COMPLETED ) {
            return;
        }

        // Stored before the request, so the next attempt also knows about this one when the server stops in the meantime
        $this->refund_ledger->update_refund( $refund, GiftCardRefund::PENDING, [ 'last_error_category' => ErrorCategory::Connection->value ] );

        try {
            $transaction = $this->api->refund(
                $refund->original_transaction_id,
                $refund->amount_cents,
                $refund->currency,
                $operation->refund_reason,
                $refund->idempotency_key
            );
        } catch ( \Throwable $e ) {
            throw $refund->last_error_category === null
                ? ProviderException::from( $e, $this->api->get_retry_after() )
                : ProviderException::from_repeated_request( $e, $this->api->get_retry_after() );
        }

        $this->complete_refund( $refund, $transaction->getId() );
    }

    /**
     * Give back a reservation that is not charged yet
     *
     * @return GiftCardRefund The refund, which has to be booked back when the reservation was charged in the meantime
     * @throws \Throwable
     */
    private function release_gift_card( GiftCardRefund $refund ): GiftCardRefund {
        $gift_card = $this->ledger->get_gift_card( $refund->order_gift_card_id );

        $this->reservation->release( $gift_card, null, OrderGiftCard::REFUNDED );
        $gift_card = $this->ledger->get_gift_card( $gift_card->id );

        if ( $gift_card->state === OrderGiftCard::CAPTURED ) {
            return $this->start_new_request( $refund, [
                'type' => GiftCardRefund::TYPE_REFUND,
                'original_transaction_id' => (string) $gift_card->capture_transaction_id,
            ] );
        }

        // Another request can have released it, while the shop wanted to give the balance back for good
        if ( $gift_card->state === OrderGiftCard::RELEASED ) {
            $this->ledger->update_gift_card( $gift_card, OrderGiftCard::RELEASED, [ 'state' => OrderGiftCard::REFUNDED ] );
        } elseif ( $gift_card->state !== OrderGiftCard::REFUNDED ) {
            throw new ProviderException( __( 'The gift card is no longer reserved', 'gifty-woocommerce' ), ErrorCategory::Refused );
        }

        $this->complete_refund( $refund, (string) $gift_card->release_transaction_id );

        return $this->reload( $refund );
    }

    /**
     * The same request again gives the same answer. That does not help after an error of Gifty itself, and not after a day.
     */
    private function has_to_be_searched( GiftCardRefund $refund ): bool {
        return $refund->last_error_category === ErrorCategory::TemporaryApi->value ||
               $refund->key_created_at < time() - GiftyApi::IDEMPOTENCY_KEY_LIFETIME + HOUR_IN_SECONDS;
    }

    /**
     * Reconcile a refund whose response was lost by inspecting Gifty's `?include=refunds` list.
     *
     * Every refund of this plugin has its idempotency key in the description. When the key is not there after SETTLE_TIME,
     * Gifty did not execute the refund and it is sent again with a new key.
     *
     * @return GiftCardRefund Updated refund row (COMPLETED or PENDING with a fresh key).
     * @throws \Throwable
     */
    private function search_refund( GiftCardRefund $refund ): GiftCardRefund {
        try {
            $refunds = $this->api->get_refunds( $refund->original_transaction_id );
        } catch ( \Throwable $e ) {
            // Also when Gifty refuses the search: that does not tell whether the refund was executed
            throw new ProviderException( $e->getMessage(), ErrorCategory::TemporaryApi, $e, $this->api->get_retry_after() );
        }

        foreach ( $refunds as $gifty_refund ) {
            if ( str_contains( $gifty_refund['reason_description'], $refund->idempotency_key ) ) {
                $this->complete_refund( $refund, $gifty_refund['id'] );

                return $this->reload( $refund );
            }
        }

        // The request can still be running in Gifty
        if ( $refund->key_created_at > time() - Reservation::SETTLE_TIME ) {
            throw new ProviderException( 'It is not known yet whether the refund is executed', ErrorCategory::TemporaryApi );
        }

        return $this->start_new_request( $refund );
    }

    /**
     * What happened to earlier requests does not matter for the next one: it is certain that those did not refund anything
     */
    private function start_new_request( GiftCardRefund $refund, array $changes = [] ): GiftCardRefund {
        $this->refund_ledger->update_refund( $refund, GiftCardRefund::PENDING, $changes + [
            'idempotency_key' => wp_generate_uuid4(),
            'key_created_at' => LedgerDatabase::format_time( time() ),
            'last_error_category' => null,
        ] );

        return $this->reload( $refund );
    }

    private function complete_refund( GiftCardRefund $refund, string $transaction_id ): void {
        $this->refund_ledger->update_refund( $refund, GiftCardRefund::PENDING, [
            'state' => GiftCardRefund::COMPLETED,
            'transaction_id' => $transaction_id,
            'last_error_category' => null,
        ] );

        $gift_card = $this->ledger->get_gift_card( $refund->order_gift_card_id );

        // The release of a reservation has a note already
        if ( $refund->type === GiftCardRefund::TYPE_REFUND ) {
            OrderNotes::add( $refund->order_id, sprintf(
                /* translators: 1: amount, 2: gift card code, masked, 3: transaction ID */
                __( 'Refunded %1$s to gift card %2$s (%3$s)', 'gifty-woocommerce' ),
                OrderNotes::format_amount( $refund->amount_cents, $refund->currency ),
                $gift_card?->masked_code,
                $transaction_id
            ) );
        }
    }

    private function fail_refund( GiftCardRefund $refund, \Throwable $e ): void {
        $this->last_error = $e->getMessage();

        $is_changed = $this->refund_ledger->update_refund( $refund, $refund->state, [
            'state' => GiftCardRefund::FAILED,
            'last_error_category' => ProviderException::from( $e )->category->value,
        ] );

        if ( $is_changed ) {
            OrderNotes::add( $refund->order_id, sprintf(
                /* translators: 1: amount, 2: gift card code, masked, 3: error message */
                __( 'Could not refund %1$s to gift card %2$s: %3$s', 'gifty-woocommerce' ),
                OrderNotes::format_amount( $refund->amount_cents, $refund->currency ),
                $this->ledger->get_gift_card( $refund->order_gift_card_id )?->masked_code,
                $e->getMessage()
            ) );
        }
    }

    /**
     * Create the linked WooCommerce refund with `amount = 0`.
     *
     * Storing `amount = 0` keeps WooCommerce's remaining gateway refundable total intact; RefundHooks adds
     * the gift card portion back for display and REST responses. On partial Gifty failures, line items and
     * restocking are omitted so the merchant can still attach them when refunding the remainder.
     *
     * @throws \Throwable
     */
    private function create_wc_refund( RefundOperation $operation ): void {
        $states = array_column( $this->refund_ledger->get_refunds_of_operation( $operation->operation_id ), 'state' );
        $line_items = in_array( GiftCardRefund::FAILED, $states, true ) ? [] : $operation->line_items;
        $error = null;

        try {
            $refund = wc_create_refund( [
                'amount' => 0,
                'reason' => $operation->refund_reason,
                'order_id' => $operation->order_id,
                'line_items' => $line_items,
                'refund_payment' => false,
                'restock_items' => $operation->restock_items && $line_items !== [],
                // For link_refund()
                'gifty_operation' => $operation,
            ] );

            if ( is_wp_error( $refund ) ) {
                $error = $refund->get_error_message();
            } else {
                $this->refund_ledger->link_to_wc_refund( $operation, $refund->get_id() );
            }
        } catch ( \Throwable $e ) {
            $this->log( $operation, $e );
            $error = $e->getMessage();
        }

        $this->finish( $operation, $error );
    }

    /**
     * The gift cards are refunded, so the operation is completed. The shop has to check it when WooCommerce went wrong.
     */
    private function finish( RefundOperation $operation, ?string $error ): void {
        $this->change_state( $operation, RefundOperation::COMPLETED );

        if ( $error !== null ) {
            $this->last_error = sprintf(
                /* translators: %s: error message */
                __( 'The gift card was refunded, but WooCommerce could not finish creating the refund. Check this order\'s refunds and stock, and do not refund the gift card again. Error: %s', 'gifty-woocommerce' ),
                $error
            );
            OrderNotes::add( $operation->order_id, $this->last_error );
        }
    }

    private function change_state( RefundOperation $operation, string $state ): bool {
        $is_open = in_array( $state, RefundOperation::OPEN_STATES, true );

        return $this->refund_ledger->update_operation( $operation, $operation->state, [
            'state' => $state,
            'next_attempt_at' => $is_open ? LedgerDatabase::format_time( time() + self::INTERRUPTED_AFTER ) : null,
            'last_error_category' => null,
            'retry_count' => 0,
        ] );
    }

    private function plan_next_attempt( RefundOperation $operation, \Throwable $e ): void {
        $operation = $this->refund_ledger->get_operation( $operation->operation_id );
        $error = ProviderException::from( $e );
        $this->last_error = $error->getMessage();
        $next_attempt = Scheduler::get_retry_time( $operation->retry_count, false, $error->retry_after );

        $this->refund_ledger->update_operation( $operation, $operation->state, [
            'last_error_category' => $error->category->value,
            'next_attempt_at' => LedgerDatabase::format_time( $next_attempt ),
            'retry_count' => $operation->retry_count + 1,
        ] );

        if ( $next_attempt === null ) {
            OrderNotes::add( $operation->order_id, sprintf(
                /* translators: 1: amount, 2: error message */
                __( 'Could not finish the %1$s gift card refund. Try again on this page—do not refund it manually in Gifty. Error: %2$s', 'gifty-woocommerce' ),
                OrderNotes::format_amount( $operation->requested_cents, $operation->currency ),
                $error->getMessage()
            ) );
        }

        Scheduler::plan_order( $operation->order_id, $next_attempt );
    }

    private function reload( GiftCardRefund $refund ): GiftCardRefund {
        return $this->refund_ledger->get_refunds_of_operation( $refund->operation_id )[ $refund->id ];
    }

    private function log( RefundOperation $operation, \Throwable $e ): void {
        wc_get_logger()->error(
            sprintf( 'Refund %s of order %d: %s in %s:%d', $operation->operation_id, $operation->order_id, $e->getMessage(), $e->getFile(), $e->getLine() ),
            [ 'source' => 'gifty' ]
        );
    }
}
