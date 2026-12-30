<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Admin;

use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Ledger\GiftCardRefund;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Ledger\RefundOperation;
use Gifty\WooCommerce\OrderNotes;
use Gifty\WooCommerce\OrderReader;
use Gifty\WooCommerce\RefundProcessor;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Integrates Gifty gift card refunds into the WooCommerce admin order refund form.
 *
 * How the admin refund flow works end-to-end:
 * 1. display_gift_cards_in_refund_overview() outputs hidden summary rows and the "Refund via Gifty" button
 *    (carrying a server-generated, HMAC-signed operation ID), or the in-progress status block when an open
 *    refund operation already exists.
 * 2. src/admin.js moves those elements into WooCommerce's refund form. When clicked, it reuses WooCommerce's
 *    own confirmation dialog and AJAX handler (`woocommerce_refund_line_items`), moving `refund_amount` into
 *    `gifty_refund_amount` and sending `refund_amount = 0` so WooCommerce validates nonce, capabilities, and
 *    selected line items without rejecting amounts that exceed the gateway portion of the order.
 * 3. refund_to_gift_cards() intercepts WooCommerce's temporary WC_Order_Refund on
 *    `woocommerce_before_order_refund_object_save`, delegates the actual Gifty + WooCommerce refund to RefundProcessor::start(), and terminates
 *    the AJAX request with JSON so the temporary refund is never persisted.
 */
class WC_Gifty_Refunds {
    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private RefundProcessor $processor;

    // Whether the processor is creating the real refund, which must not start another one.
    private bool $is_processing = false;

    public function __construct( OrderLedger $ledger, RefundLedger $refund_ledger, RefundProcessor $processor ) {
        $this->ledger = $ledger;
        $this->refund_ledger = $refund_ledger;
        $this->processor = $processor;

        // Priority 50 keeps Gifty rows below payment-provider totals (which describe the gateway payment above).
        Hooks::add_action( 'woocommerce_admin_order_totals_after_total', [ $this, 'display_gift_cards_in_refund_overview' ], 50 );
        Hooks::add_action( 'woocommerce_before_order_refund_object_save', [ $this, 'refund_to_gift_cards' ], 20, 1, [ $this, 'stop_refund' ] );
    }

    /**
     * Render the Gifty refund totals/button (and any open refund operation status) inside the order totals table.
     */
    public function display_gift_cards_in_refund_overview( $order_id ): void {
        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return;
        }

        $order_id = $order->get_id();

        try {
            $operation = $this->refund_ledger->get_open_operation( $order_id );
            // Include pending refunds when computing remaining balance so in-flight amounts are not shown as available.
            $available_cents = array_sum( $this->refund_ledger->get_remaining_cents( $order_id, true ) );
            $refunded_cents = array_sum( array_map(
                fn( GiftCardRefund $refund ): int => $refund->state === GiftCardRefund::COMPLETED ? $refund->amount_cents : 0,
                $this->refund_ledger->get_refunds_of_order( $order_id )
            ) );
            $gift_cards = $operation === null ? [] : $this->get_status_per_gift_card( $operation );
        } catch ( \Throwable $e ) {
            wc_get_logger()->error(
                sprintf( 'The refunds of order %d could not be shown: %s', $order_id, $e->getMessage() ), [ 'source' => 'gifty' ]
            );

            return;
        }

        $can_manage = OrderReader::is_managed_by_user( $order_id );

        // Show the status with a button to try again (OrderActions) and hide the refund button until the open
        // operation finishes, preventing a second refund from crediting the same amount twice.
        if ( $operation !== null ) {
            wc_get_template(
                'admin/order/gift-card-refund-status.php',
                [
                    'order' => $order,
                    'operation' => $operation,
                    'gift_cards' => $gift_cards,
                    'can_manage' => $can_manage,
                ],
                '',
                WC_Gifty()->get_plugin_root_path() . '/templates/'
            );
        }

        if ( $available_cents + $refunded_cents === 0 ) {
            return;
        }

        $operation_id = wp_generate_uuid4();

        wc_get_template(
            'admin/order/gift-card-refund-totals.php',
            [
                'order' => $order,
                'already_refunded' => $refunded_cents / 100,
                'available_to_refund' => $available_cents / 100,
                'can_refund' => $operation === null && $available_cents > 0 && $can_manage,
                'operation_id' => $operation_id,
                'operation_signature' => self::sign( $operation_id, $order_id ),
            ],
            '',
            WC_Gifty()->get_plugin_root_path() . '/templates/'
        );
    }

    /**
     * Intercept WooCommerce's refund AJAX handler before the temporary WC_Order_Refund is persisted.
     *
     * Delegates to RefundProcessor::start(), which credits Gifty first and then creates the real linked
     * WC_Order_Refund, and sends the AJAX JSON response directly (terminating execution before WC saves).
     */
    public function refund_to_gift_cards( $refund ): void {
        if ( $this->is_processing || ! $this->is_refund_request() ) {
            return;
        }

        $order_id = $refund->get_parent_id();
        $operation_id = $this->get_posted_text( 'gifty_operation_id' );
        $amount = $this->get_posted_text( 'gifty_refund_amount' );
        $this->is_processing = true;

        try {
            // Verify per-order permissions and the server-signed operation ID (also rejects cached pre-2.2.0 JS).
            if ( ! OrderReader::is_managed_by_user( $order_id ) || $amount === '' || ! wp_is_uuid( $operation_id ) ||
                 ! hash_equals( self::sign( $operation_id, $order_id ), $this->get_posted_text( 'gifty_operation_signature' ) ) ) {
                throw new \RuntimeException( __( 'This page is outdated. Refresh the page and try again.', 'gifty-woocommerce' ) );
            }

            $operation = $this->processor->start(
                wc_get_order( $order_id ),
                $operation_id,
                (int) round( (float) wc_format_decimal( $amount, wc_get_price_decimals() ) * 100 ),
                $refund->get_reason(),
                $this->get_line_items( $refund ),
                $this->get_posted_text( 'restock_refunded_items' ) === 'true',
                get_current_user_id()
            );

            $error = $this->get_result_message( $operation );
        } catch ( \Throwable $e ) {
            $error = $e->getMessage();
        } finally {
            $this->is_processing = false;
        }

        // The same answer as the one of WooCommerce
        $error === null
            ? wp_send_json_success( did_action( 'woocommerce_order_fully_refunded' ) ? [ 'status' => 'fully_refunded' ] : [] )
            : wp_send_json_error( [ 'error' => $error ] );
    }

    /**
     * Fail-closed error handler for refund_to_gift_cards(): terminate the AJAX request with JSON error so WooCommerce
     * does not persist the temporary €0 refund when Gifty failed unexpectedly.
     */
    public function stop_refund( \Throwable $e ): void {
        if ( $this->is_refund_request() ) {
            wp_send_json_error( [ 'error' => $e->getMessage() ] );
        }
    }

    /**
     * Whether the employee used the refund button of Gifty
     */
    private function is_refund_request(): bool {
        return doing_action( 'wp_ajax_woocommerce_refund_line_items' ) && $this->get_posted_text( 'gifty_refund' ) === 'true';
    }

    /**
     * Extract WooCommerce's already-validated refund items back into the `line_items` shape expected by wc_create_refund().
     * Refund items store negative quantities/totals, so signs are inverted here.
     */
    private function get_line_items( WC_Order_Refund $refund ): array {
        $line_items = [];

        foreach ( $refund->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $item ) {
            $line_items[ $item->get_meta( '_refunded_item_id' ) ] = [
                'qty' => $item->is_type( 'line_item' ) ? -1 * $item->get_quantity() : 0,
                'refund_total' => wc_format_decimal( -1 * (float) $item->get_total() ),
                'refund_tax' => array_map( fn( $tax ): string => wc_format_decimal( -1 * (float) $tax ), $item->get_taxes()['total'] ),
            ];
        }

        return $line_items;
    }

    /**
     * HMAC-sign an operation ID to bind it to a specific order and logged-in employee.
     */
    private static function sign( string $operation_id, int $order_id ): string {
        return hash_hmac( 'sha256', $operation_id . '|' . $order_id . '|' . get_current_user_id(), wp_salt( 'nonce' ) );
    }

    /**
     * Build per-card display rows (masked code + human-readable state) for templates/admin/order/gift-card-refund-status.php
     * and get_result_message().
     *
     * @return array<array<string, mixed>>
     * @throws \Throwable
     */
    private function get_status_per_gift_card( RefundOperation $operation ): array {
        $gift_cards = [];

        foreach ( $this->refund_ledger->get_refunds_of_operation( $operation->operation_id ) as $refund ) {
            $gift_cards[] = [
                'refund' => $refund,
                'masked_code' => (string) $this->ledger->get_gift_card( $refund->order_gift_card_id )?->masked_code,
                'status' => match ( $refund->state ) {
                    GiftCardRefund::COMPLETED => __( 'refunded', 'gifty-woocommerce' ),
                    GiftCardRefund::FAILED => __( 'refused by Gifty', 'gifty-woocommerce' ),
                    default => $operation->next_attempt_at === null
                        ? __( 'not finished', 'gifty-woocommerce' )
                        : __( 'retrying automatically', 'gifty-woocommerce' ),
                },
            ];
        }

        return $gift_cards;
    }

    /**
     * Summarize an incomplete or partially failed refund operation for the AJAX error alert, or return null on full success.
     * When Gifty is finished and WooCommerce went wrong, that error is the summary.
     *
     * @return string|null Multi-line summary for the merchant, or null when every gift card refund succeeded.
     * @throws \Throwable
     */
    private function get_result_message( RefundOperation $operation ): ?string {
        $gift_cards = $this->get_status_per_gift_card( $operation );
        $states = array_unique( array_map( fn( array $gift_card ): string => $gift_card['refund']->state, $gift_cards ) );

        if ( ! $operation->is_open() && $states === [ GiftCardRefund::COMPLETED ] ) {
            return $this->processor->get_last_error();
        }

        $lines = array_map(
            fn( array $gift_card ): string => sprintf(
                /* translators: 1: gift card code, masked, 2: amount, 3: status */
                __( 'Gift card %1$s, %2$s: %3$s.', 'gifty-woocommerce' ),
                $gift_card['masked_code'],
                OrderNotes::format_amount( $gift_card['refund']->amount_cents, $gift_card['refund']->currency ),
                $gift_card['status']
            ),
            $gift_cards
        );

        $error = $this->processor->get_last_error();

        if ( $error !== null ) {
            $lines[] = $error;
        }

        if ( ! $operation->is_open() && in_array( GiftCardRefund::COMPLETED, $states, true ) ) {
            $lines[] = __( 'Order items and stock have not been updated yet. Select them again when you refund the remaining amount.', 'gifty-woocommerce' );
        } elseif ( $operation->is_open() ) {
            $lines[] = __( 'You can start a new gift card refund once this one is complete.', 'gifty-woocommerce' );
        }

        return implode( "\n", $lines );
    }

    private function get_posted_text( string $key ): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce did this
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }
}
