<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Ledger\OrderAttempt;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\OrderNotes;
use Gifty\WooCommerce\OrderReader;
use Gifty\WooCommerce\Payment;
use Gifty\WooCommerce\PaymentHold;
use Gifty\WooCommerce\Provider\HttpClient;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Renders native WordPress admin notices for Gifty payments and refunds that need merchant attention.
 *
 * Three types of notices are displayed (all scoped to WooCommerce screens, Dashboard, and Plugins):
 * 1. One-shot flash result from a button click handled by OrderActions::handle_request().
 * 2. Shop-wide alerts: rejected API key, an update of the orders that is not finished, plus links to orders with stalled payments or unfinished refunds.
 * 3. Order-specific alerts (on the edit-order screen only): shortfall holds, gift cards that pay more than the order costs and
 *    temporary retry holds, with action buttons routed to OrderActions.
 */
class PaymentNotices {
    // Maximum number of order links listed in each shop-wide warning notice.
    const MAX_ORDERS = 5;

    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private Payment $payment;

    public function __construct( OrderLedger $ledger, RefundLedger $refund_ledger, Payment $payment ) {
        $this->ledger = $ledger;
        $this->refund_ledger = $refund_ledger;
        $this->payment = $payment;

        Hooks::add_action( 'admin_notices', [ $this, 'display_notices' ] );
    }

    /**
     * Render all applicable Gifty notices on relevant admin screens.
     * Order-specific notices run only when viewing an individual order that uses Gifty gift cards.
     */
    public function display_notices(): void {
        $screen_id = get_current_screen()?->id;

        if ( ! current_user_can( 'edit_shop_orders' ) ||
             ! in_array( $screen_id, [ 'dashboard', 'plugins', OrderUtil::get_order_admin_screen(), ...wc_get_screen_ids() ], true ) ) {
            return;
        }

        try {
            $this->display_result_of_action();
            $this->display_general_notices();

            if ( $screen_id === OrderUtil::get_order_admin_screen() ) {
                // HPOS uses ?id=, classic post storage uses ?post=.
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup to render notices for the viewed order.
                $order = wc_get_order( absint( $_GET['id'] ?? $_GET['post'] ?? 0 ) );

                if ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) {
                    $this->display_order_notices( $order );
                }
            }
        } catch ( \Throwable $e ) {
            wc_get_logger()->error( 'The notices could not be shown: ' . $e->getMessage(), [ 'source' => 'gifty' ] );
        }
    }

    /**
     * Display and clear the one-shot flash notice stored by OrderActions::handle_request() before redirecting.
     */
    private function display_result_of_action(): void {
        $key = OrderActions::NOTICE_TRANSIENT . get_current_user_id();
        $notice = get_transient( $key );

        if ( is_array( $notice ) && count( $notice ) === 2 ) {
            delete_transient( $key );
            $this->display( $notice[0], [ $notice[1] ] );
        }
    }

    /**
     * Display shop-wide alerts for an invalid API key, for an update of the orders that is not finished and for orders waiting on
     * manual intervention.
     *
     * @throws \Throwable
     */
    private function display_general_notices(): void {
        if ( get_option( HttpClient::REJECTED_KEY_OPTION ) !== false ) {
            $this->display( 'error', [
                __( 'Gifty does not accept the API key for your shop. Customers can\'t use gift cards, and gift card orders will stay on hold until you update the key.', 'gifty-woocommerce' ),
            ], [
                [ admin_url( 'admin.php?page=wc-settings&tab=integration&section=gifty-woocommerce' ), __( 'Change the API key', 'gifty-woocommerce' ) ],
            ] );
        }

        if ( ! Migrator::is_ledger_ready() && Migrator::is_failing() ) {
            $this->display( 'error', [
                __( 'Your orders could not be updated for the new version of the plugin. Customers can\'t use gift cards, and gift card orders can\'t be completed. The plugin tries again every 10 minutes. If this message stays, check the WooCommerce logs or contact Gifty.', 'gifty-woocommerce' ),
            ], [
                [ admin_url( 'admin.php?page=wc-status&tab=logs' ), __( 'View the logs', 'gifty-woocommerce' ) ],
            ] );
        } elseif ( ! Migrator::is_ledger_ready() ) {
            $this->display( 'info', [
                __( 'Your orders are being updated for the new version of the plugin. Customers can\'t use gift cards until this finishes (usually less than a minute).', 'gifty-woocommerce' ),
            ] );
        }

        $payments = $this->get_order_links( $this->ledger->get_order_ids_waiting_for_shop( self::MAX_ORDERS ) );

        if ( $payments !== [] ) {
            $this->display( 'warning', [
                __( 'The gift cards on these orders have not been charged. Open an order for next steps:', 'gifty-woocommerce' ),
            ], $payments );
        }

        $refunds = $this->get_order_links( $this->refund_ledger->get_order_ids_waiting_for_shop( self::MAX_ORDERS ) );

        if ( $refunds !== [] ) {
            $this->display( 'warning', [
                __( 'A gift card refund is still unfinished for these orders. Open an order for next steps:', 'gifty-woocommerce' ),
            ], $refunds );
        }
    }

    /**
     * Display notices specific to the currently viewed order (shortfall hold, too much on the gift cards or temporary hold).
     * Action buttons are only rendered when the current user has per-order management permission.
     *
     * @throws \Throwable
     */
    private function display_order_notices( WC_Order $order ): void {
        $order_id = $order->get_id();
        $attempt = $this->ledger->get_attempt( $order_id );
        $can_manage = OrderReader::is_managed_by_user( $order_id );

        $gift_cards = $attempt?->hold_state === OrderAttempt::HOLD_SHORTFALL ? $this->payment->get_shortfall( $order_id ) : [];

        if ( $gift_cards !== [] ) {
            $amount = OrderNotes::format_amount( Payment::get_total( $gift_cards ), $attempt->currency );

            $this->display( 'error', [
                sprintf(
                    /* translators: 1: amount, 2: gift card codes, masked */
                    __( 'This order is not fully paid: %1$s is missing because gift card %2$s could not be charged. Do not ship the order yet.', 'gifty-woocommerce' ),
                    $amount,
                    OrderNotes::format_codes( $gift_cards )
                ),
                __( 'If the customer paid the missing amount another way, you can continue processing this order. Otherwise, refund the remaining payment and cancel the order.', 'gifty-woocommerce' ),
            ], $can_manage ? [ [
                OrderActions::get_url( OrderActions::ACCEPT_SHORTFALL, $order_id, OrderActions::get_shortfall_context( $gift_cards ) ),
                /* translators: %s: amount */
                sprintf( __( 'Continue without %s', 'gifty-woocommerce' ), $amount ),
                /* translators: %s: amount */
                sprintf( __( 'Do you want to continue processing this order without the missing %s?', 'gifty-woocommerce' ), $amount ),
            ] ] : [] );
        }

        // Also before the order is on hold, so that the shop knows it right after changing the order
        $excess = $attempt === null ? 0 : $this->refund_ledger->get_excess_cents( $attempt );
        $is_waiting = $attempt?->hold_state === OrderAttempt::HOLD_TEMPORARY;

        if ( $excess > 0 || $is_waiting ) {
            $this->display( 'warning', [ match ( true ) {
                $excess > 0 => PaymentHold::get_excess_message( $attempt, $excess ),
                $attempt->next_attempt_at === null => __( 'The gift card for this order has not been charged yet, and we will not retry automatically. Do not ship the order yet.', 'gifty-woocommerce' ),
                default => __( 'The gift card for this order could not be charged yet. We will retry automatically and process the order once it succeeds. Do not ship the order yet.', 'gifty-woocommerce' ),
            } ], $is_waiting && $can_manage ? [
                [ OrderActions::get_url( OrderActions::RETRY_PAYMENT, $order_id ), __( 'Try again', 'gifty-woocommerce' ) ],
            ] : [] );
        }
    }

    /**
     * Only the orders that the employee can open
     *
     * @param int[] $order_ids
     */
    private function get_order_links( array $order_ids ): array {
        $links = [];

        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );

            if ( $order instanceof WC_Order && OrderReader::is_managed_by_user( $order_id ) ) {
                $links[] = [ $order->get_edit_order_url(), '#' . $order->get_order_number() ];
            }
        }

        return $links;
    }

    /**
     * Render a standard WordPress admin notice box with optional action buttons.
     *
     * Note: confirmation prompts (data-gifty-confirm) are wired up by src/admin.js, which is only enqueued on
     * order edit screens — do not pass a confirmation prompt on shop-wide notices.
     *
     * @param string[]                                       $paragraphs Notice body paragraphs (first gets a bold "Gifty:" prefix).
     * @param array<array{0: string, 1: string, 2?: string}> $buttons    Tuples of [ url, label, optional confirm question ].
     */
    private function display( string $type, array $paragraphs, array $buttons = [] ): void {
        echo '<div class="notice notice-' . esc_attr( $type ) . ' gifty-notice">';

        foreach ( $paragraphs as $index => $paragraph ) {
            echo '<p>' . ( $index === 0 ? '<strong>Gifty:</strong> ' : '' ) . esc_html( $paragraph ) . '</p>';
        }

        if ( $buttons !== [] ) {
            echo '<p>';

            foreach ( $buttons as $button ) {
                printf(
                    '<a class="button" href="%s" data-gifty-confirm="%s">%s</a> ',
                    esc_url( $button[0] ),
                    esc_attr( $button[2] ?? '' ),
                    esc_html( $button[1] )
                );
            }

            echo '</p>';
        }

        echo '</div>';
    }
}
