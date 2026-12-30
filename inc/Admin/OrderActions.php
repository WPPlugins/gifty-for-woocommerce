<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Admin;

use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Ledger\RefundOperation;
use Gifty\WooCommerce\OrderReader;
use Gifty\WooCommerce\Payment;
use Gifty\WooCommerce\RefundProcessor;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Handles admin action buttons for Gifty payments and refunds that require a merchant decision.
 *
 * Flow:
 * 1. PaymentNotices and templates/admin/order/gift-card-refund-status.php render action URLs via get_url().
 * 2. WordPress dispatches clicks through admin-post.php to handle_request().
 * 3. Each URL's nonce embeds a snapshot of what was on screen (the missing gift cards and amount, or the refund).
 *    If the order or refund state changed in the meantime, nonce verification fails so an employee can never
 *    accidentally confirm a stale screen.
 * 4. After executing, the result message is stored in a short-lived per-user transient and displayed by
 *    PaymentNotices::display_result_of_action() after redirecting back to the order screen.
 */
class OrderActions {
    const ACTION = 'gifty_order_action';
    // Transient key prefix (suffixed with user ID) used to pass a one-shot flash notice across the redirect.
    const NOTICE_TRANSIENT = 'gifty_order_notice_';

    // The gift cards of an order on hold are charged again right away.
    const RETRY_PAYMENT = 'retry_payment';
    // The order continues without the amount of a gift card that could not be charged.
    const ACCEPT_SHORTFALL = 'accept_shortfall';
    // A refund that is not finished is tried again right away.
    const RETRY_REFUND = 'retry_refund';

    private RefundLedger $refund_ledger;
    private Payment $payment;
    private RefundProcessor $refund_processor;

    public function __construct( RefundLedger $refund_ledger, Payment $payment, RefundProcessor $refund_processor ) {
        $this->refund_ledger = $refund_ledger;
        $this->payment = $payment;
        $this->refund_processor = $refund_processor;

        Hooks::add_action( 'admin_post_' . self::ACTION, [ $this, 'handle_request' ] );
    }

    /**
     * Build a signed admin-post.php URL for an order action button.
     *
     * @param string $command One of the command constants on this class.
     * @param int    $order_id WooCommerce order ID.
     * @param string $context  Snapshot of the state shown to the merchant (from get_shortfall_context(), or the ID of the refund operation).
     */
    public static function get_url( string $command, int $order_id, string $context = '' ): string {
        return wp_nonce_url(
            add_query_arg(
                [ 'action' => self::ACTION, 'command' => $command, 'order_id' => $order_id ],
                admin_url( 'admin-post.php' )
            ),
            self::get_nonce_action( $command, $order_id, $context )
        );
    }

    /**
     * Build a deterministic context string for a payment shortfall (total missing cents + sorted gift card IDs)
     * so the ACCEPT_SHORTFALL nonce is invalidated if the shortfall amount or affected cards change.
     *
     * @param OrderGiftCard[] $gift_cards
     */
    public static function get_shortfall_context( array $gift_cards ): string {
        $ids = array_column( $gift_cards, 'gift_card_id' );
        sort( $ids );

        return Payment::get_total( $gift_cards ) . '|' . implode( ',', $ids );
    }

    /**
     * Entry point for admin-post.php?action=gifty_order_action.
     * Verifies order-level permissions, runs the requested command, stores a flash notice, and redirects back to the order.
     */
    public function handle_request(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce action includes these parameters; verified in execute() via is_expected().
        $order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
        $command = isset( $_GET['command'] ) ? sanitize_key( $_GET['command'] ) : '';
        // phpcs:enable

        if ( ! OrderReader::is_managed_by_user( $order_id ) ) {
            wp_die( esc_html__( 'You are not allowed to change this order.', 'gifty-woocommerce' ), '', [ 'response' => 403 ] );
        }

        try {
            $notice = [ 'success', $this->execute( $command, $order_id ) ];
        } catch ( \Throwable $e ) {
            $notice = [ 'error', $e->getMessage() ];
        }

        // Consumed once on the redirected page load by PaymentNotices::display_result_of_action().
        set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $notice, MINUTE_IN_SECONDS );

        // wc_get_order() returns false when the order is deleted in the meantime
        $order = wc_get_order( $order_id );
        wp_safe_redirect( $order instanceof WC_Order ? $order->get_edit_order_url() : admin_url() );

        // Tests call handle_request() directly and assert on the transient afterwards.
        if ( ! defined( 'GIFTY_WC_TESTS' ) ) {
            exit;
        }
    }

    /**
     * Validate the context-bound nonce and delegate the command to Payment or RefundProcessor.
     *
     * @return string Human-readable result message shown in the flash notice.
     * @throws \Throwable
     */
    private function execute( string $command, int $order_id ): string {
        switch ( $command ) {
            case self::RETRY_PAYMENT:
                $this->check( $command, $order_id );
                $this->payment->retry( $order_id );

                return $this->get_payment_message(
                    $order_id,
                    __( 'Gift cards charged. The order is now being processed.', 'gifty-woocommerce' ),
                    __( 'Gift cards checked again, but the order is still on hold. See the order notes for details.', 'gifty-woocommerce' )
                );

            case self::ACCEPT_SHORTFALL:
                // Verify the nonce inside accept_shortfall() so the live shortfall is checked under the order lock,
                // avoiding a race where another card expires between reading the shortfall and accepting it.
                $this->payment->accept_shortfall(
                    $order_id,
                    get_current_user_id(),
                    fn( array $gift_cards ): bool => $this->is_expected( $command, $order_id, self::get_shortfall_context( $gift_cards ) )
                );

                return $this->get_payment_message(
                    $order_id,
                    __( 'Missing amount accepted. The order is now being processed.', 'gifty-woocommerce' ),
                    __( 'Missing amount accepted, but the order is still on hold. See the order notes for details.', 'gifty-woocommerce' )
                );

            case self::RETRY_REFUND:
                $operation = $this->refund_ledger->get_open_operation( $order_id );
                $this->check( $command, $order_id, (string) $operation?->operation_id );

                if ( $operation !== null ) {
                    return $this->get_refund_message( $this->refund_processor->retry( $operation ) );
                }
        }

        throw new \RuntimeException( $this->get_changed_message() );
    }

    /**
     * @throws \RuntimeException When the order does not wait for this payment any more, for example because it was cancelled
     */
    private function get_payment_message( int $order_id, string $message, string $on_hold_message ): string {
        $status = OrderReader::get_saved_status( $order_id );

        return match ( true ) {
            $status === 'on-hold' => $on_hold_message,
            OrderReader::is_paid_status( $status ) => $message,
            default => throw new \RuntimeException( $this->get_changed_message() ),
        };
    }

    /**
     * @throws \RuntimeException When the refund is not finished, or when the employee has to check something
     */
    private function get_refund_message( RefundOperation $operation ): string {
        $error = $this->refund_processor->get_last_error();

        if ( $operation->state === RefundOperation::COMPLETED && $error === null ) {
            return __( 'The refund is complete.', 'gifty-woocommerce' );
        }

        throw new \RuntimeException( match ( $operation->state ) {
            RefundOperation::COMPLETED => $error,
            RefundOperation::FAILED => __( 'Gifty refused the refund. See the order notes for details.', 'gifty-woocommerce' ),
            default => __( 'The refund is not complete yet. See the status below.', 'gifty-woocommerce' ),
        } );
    }

    /**
     * @throws \RuntimeException
     */
    private function check( string $command, int $order_id, string $context = '' ): void {
        if ( ! $this->is_expected( $command, $order_id, $context ) ) {
            throw new \RuntimeException( $this->get_changed_message() );
        }
    }

    private function is_expected( string $command, int $order_id, string $context ): bool {
        $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

        return wp_verify_nonce( $nonce, self::get_nonce_action( $command, $order_id, $context ) ) !== false;
    }

    private static function get_nonce_action( string $command, int $order_id, string $context ): string {
        return implode( '|', [ self::ACTION, $command, $order_id, $context ] );
    }

    private function get_changed_message(): string {
        return __( 'The order has changed in the meantime. Check the order and try again.', 'gifty-woocommerce' );
    }
}
