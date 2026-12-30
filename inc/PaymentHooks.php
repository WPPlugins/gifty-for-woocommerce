<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Asks Payment for a decision at every transition into a paid WooCommerce order status, and applies it to the order.
 *
 * Covers both payment entry points:
 * 1. `WC_Order::payment_complete()` (gateway webhooks/redirects): decides in `woocommerce_pre_payment_complete`
 *    and vetoes via `woocommerce_valid_order_statuses_for_payment_complete` if capture fails or is blocked.
 * 2. Direct status changes (e.g. admin order screen or custom gateway `update_status()`): decides in
 *    `woocommerce_before_order_object_save` and replaces the new status with `on-hold` on failure.
 */
class PaymentHooks {
    private Payment $payment;

    // The decision of a payment_complete() call that is not finished yet, because WooCommerce has separate hooks for it. By order ID.
    private array $decisions = [];

    // The guarded callback. WordPress only adds it once to a hook, also when more payments are blocked in one request.
    private \Closure $finish_blocked_payment;

    public function __construct( Payment $payment ) {
        $this->payment = $payment;
        $this->finish_blocked_payment = Hooks::guard( [ $this, 'finish_blocked_payment' ] );

        // Run after other plugins (e.g. DraftOrders at priority 999) so our block decision has final say.
        Hooks::add_action( 'woocommerce_pre_payment_complete', [ $this, 'decide_payment_complete' ], PHP_INT_MAX, 2 );
        Hooks::add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', [ $this, 'filter_valid_statuses' ], PHP_INT_MAX, 2 );
        Hooks::add_action( 'woocommerce_payment_complete', [ $this, 'forget_decision' ], PHP_INT_MIN );

        // Guard direct status transitions (outside payment_complete) and release the order lock once persisted.
        Hooks::add_action( 'woocommerce_before_order_object_save', [ $this, 'guard_paid_status' ], PHP_INT_MAX, 1, [ $this, 'hold_unchecked_order' ] );
        Hooks::add_action( 'woocommerce_after_order_object_save', [ $this, 'confirm_saved_order' ], PHP_INT_MIN );
        Hooks::add_action( 'shutdown', [ OrderLock::class, 'release_all' ] );

        // Prevent WooCommerce from reducing stock when an order is diverted to `on-hold` due to a Gifty hold.
        Hooks::add_filter( 'woocommerce_payment_complete_reduce_order_stock', [ $this, 'keep_stock_of_held_order' ], 10, 2 );
    }

    /**
     * Charge the gift cards before WooCommerce completes a payment
     *
     * @param int $order_id
     * @param string $transaction_id The transaction of the payment provider
     */
    public function decide_payment_complete( $order_id, $transaction_id = '' ): void {
        $order_id = (int) $order_id;
        unset( $this->decisions[ $order_id ] );

        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return;
        }

        $new_status = $order->needs_processing() ? 'processing' : 'completed';
        $decision = $this->payment->decide_payment( $order_id, $new_status, (string) $transaction_id );

        if ( $decision !== null ) {
            $this->decisions[ $order_id ] = $decision;
        }
    }

    /**
     * Veto payment_complete() when decide_payment_complete() blocked the order, and capture the caller's WC_Order instance.
     *
     * @param string[]      $statuses
     * @param WC_Order|null $order
     *
     * @return string[]
     */
    public function filter_valid_statuses( $statuses, $order = null ) {
        $decision = $order instanceof WC_Order ? $this->decisions[ $order->get_id() ] ?? null : null;

        if ( $decision === null ) {
            return $statuses;
        }

        $decision->caller = $order;

        // The hook for a payment that is not completed has the status in its name, and shops can have their own statuses.
        add_action( 'woocommerce_payment_complete_order_status_' . $order->get_status(), $this->finish_blocked_payment );

        return $decision->is_blocked ? [] : $statuses;
    }

    public function forget_decision( $order_id ): void {
        unset( $this->decisions[ (int) $order_id ] );
    }

    /**
     * WooCommerce did not complete the payment
     */
    public function finish_blocked_payment( $order_id ): void {
        $order_id = (int) $order_id;
        $decision = $this->decisions[ $order_id ] ?? null;
        unset( $this->decisions[ $order_id ] );

        if ( $decision === null ) {
            return;
        }

        $order = $decision->caller ?? wc_get_order( $order_id );

        if ( $decision->hold !== null && $order instanceof WC_Order ) {
            $this->put_on_hold( $order, $decision->hold );
        }

        // Without a hold another plugin stopped the payment, after the gift cards were charged
        $this->payment->unlock( $order_id );
    }

    /**
     * Guard direct status transitions into a paid status (outside payment_complete).
     *
     * WooCommerce has no hook to refuse a status change, and WC_Order::save() still runs the hooks of the new status after an
     * exception. But a second set_status() overwrites the first one, also for those hooks: nothing sees the order as paid.
     */
    public function guard_paid_status( $order ): void {
        if ( ! $this->is_changed_to_paid( $order ) ) {
            return;
        }

        $decision = $this->payment->decide_status_change( $order->get_id(), $order->get_status( 'edit' ) );

        if ( ! $decision?->is_blocked ) {
            return;
        }

        $saved_data = $order->get_data();
        $saved_status = OrderReader::get_saved_status( $order->get_id() ) ?? $saved_data['status'];

        // Without a hold another request is working on the payment, or the order is on hold already
        if ( $decision->hold === null || $saved_status === 'on-hold' ) {
            $order->set_status( $saved_status, false );
        } else {
            $order->set_status( 'on-hold', OrderNotes::format( $decision->hold->message ) );
        }

        // WooCommerce sets these dates together with a paid status
        $order->set_date_paid( $saved_data['date_paid'] );
        $order->set_date_completed( $saved_data['date_completed'] );

        if ( $decision->hold !== null && $saved_status === 'on-hold' ) {
            OrderNotes::add( $order, $decision->hold->message );
        }
    }

    /**
     * Fail-closed error handler for guard_paid_status(): if an unexpected error occurs on a gift card order
     * transitioning to a paid status, divert it to `on-hold` and restore its previously saved paid/completed dates.
     */
    public function hold_unchecked_order( \Throwable $e, $order ): void {
        if ( ! $this->is_changed_to_paid( $order ) || $this->payment->is_charged( $order->get_id() ) ) {
            return;
        }

        $saved_data = $order->get_data();
        $order->set_status( 'on-hold', OrderNotes::format( PaymentHold::manual()->message ) );
        $order->set_date_paid( $saved_data['date_paid'] );
        $order->set_date_completed( $saved_data['date_completed'] );
    }

    /**
     * Whether an order with gift cards is about to be saved with a new status that counts as paid
     */
    private function is_changed_to_paid( $order ): bool {
        return $order instanceof WC_Order && $order->get_id() !== 0 &&
               isset( $order->get_changes()['status'] ) &&
               OrderReader::is_paid_status( $order->get_status( 'edit' ) ) &&
               OrderReader::uses_gift_cards( $order );
    }

    public function confirm_saved_order( $order ): void {
        if ( $order instanceof WC_Order ) {
            $this->payment->confirm_saved_status( $order->get_id() );
        }
    }

    /**
     * @param bool $is_reduced
     * @param int $order_id
     */
    public function keep_stock_of_held_order( $is_reduced, $order_id ) {
        $order = $is_reduced ? wc_get_order( $order_id ) : null;

        return $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) && $this->payment->is_on_hold( $order->get_id() )
            ? false
            : $is_reduced;
    }

    /**
     * Put the order object of the payment provider on hold
     */
    private function put_on_hold( WC_Order $order, PaymentHold $hold ): void {
        try {
            $this->synchronize_status( $order );

            if ( $order->has_status( 'on-hold' ) ) {
                OrderNotes::add( $order, $hold->message );
            } else {
                $order->set_status( 'on-hold', OrderNotes::format( $hold->message ) );
            }

            $order->save();
        } catch ( \Throwable $e ) {
            wc_get_logger()->error(
                sprintf( 'Order %d could not be put on hold: %s in %s:%d', $order->get_id(), $e->getMessage(), $e->getFile(), $e->getLine() ),
                [ 'source' => 'gifty' ]
            );
        }
    }

    /**
     * Another request can have changed the status since the order object was read
     */
    private function synchronize_status( WC_Order $order ): void {
        $status = OrderReader::get_saved_status( $order->get_id() );

        if ( $status === null || $order->has_status( $status ) ) {
            return;
        }

        // Without this WooCommerce sees it as a new change of the status
        $order->set_object_read( false );
        $order->set_status( $status );
        $order->set_object_read( true );
    }
}
