<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use WC_Abstract_Order;
use WC_Order;
use WeakMap;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Keeps committed gift card deductions applied whenever WooCommerce recalculates an order's totals,
 * and renders gift card rows on customer order views, emails, and the admin order totals summary.
 */
class WC_Gifty_Order {
    private OrderLedger $ledger;
    private GiftCardManager $gift_card_manager;

    // The order objects that get a new total, which the gift cards are not subtracted from yet.
    private WeakMap $new_totals;

    public function __construct( OrderLedger $ledger ) {
        $this->ledger = $ledger;
        $this->gift_card_manager = new GiftCardManager();
        $this->new_totals = new WeakMap();

        // Deduct after other plugins changed the total, for example to correct the taxes.
        Hooks::add_action( 'woocommerce_order_before_calculate_totals', [ $this, 'detect_new_total' ], 10, 2, [ $this, 'stop_calculation' ] );
        Hooks::add_action( 'woocommerce_order_after_calculate_totals', [ $this, 'calculate_order_totals' ], 999, 2, [ $this, 'stop_calculation' ] );
        Hooks::add_filter( 'woocommerce_get_order_item_totals', [ $this, 'display_gift_cards_in_order_totals' ], 10, 2 );
        Hooks::add_action( 'woocommerce_admin_order_totals_after_tax', [ $this, 'display_total_in_admin_order_totals' ] );
    }

    public function detect_new_total( $and_taxes, $order ): void {
        if ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) {
            $this->new_totals[ $order ] = true;
        }
    }

    /**
     * Fail-closed error handler for calculate_totals hooks: rethrow only for gift card orders so they are never
     * saved with an unreduced total (which would charge the customer twice), while non-gift-card orders continue.
     *
     * @throws \Throwable
     */
    public function stop_calculation( \Throwable $e, $and_taxes, $order ): void {
        if ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) {
            throw $e;
        }
    }

    /**
     * Re-apply gift card deductions after WooCommerce recalculates order totals from line items.
     *
     * Once for each calculation: another plugin can calculate the order again within the same hook, see WC_Gifty_Cart.
     *
     * @throws LedgerException Propagates DB errors so the order is not saved with an unreduced total, see stop_calculation().
     */
    public function calculate_order_totals( $and_taxes, $order ): void {
        if ( ! $order instanceof WC_Order || $order->get_id() === 0 || ! isset( $this->new_totals[ $order ] ) ) {
            return;
        }

        unset( $this->new_totals[ $order ] );

        $cents = array_sum( array_map(
            fn( SessionGiftCard $gift_card ): int => $gift_card->get_amount_used_in_cents(),
            $this->gift_card_manager->get_gift_cards( $order )
        ) );

        if ( $cents > 0 ) {
            $total = (float) $order->get_total( 'edit' );

            // The gift cards can pay more than the order costs now, see PaymentHold::excess()
            $this->ledger->save_order_total( $order->get_id(), $total );
            $order->set_total( wc_format_decimal( max( 0, round( $total * 100 ) - $cents ) / 100 ) );
        }
    }

    /**
     * Insert gift card deduction rows right before `order_total` on thank-you pages, My Account, and emails.
     *
     * @param array|null        $total_rows
     * @param WC_Abstract_Order $order
     */
    public function display_gift_cards_in_order_totals( $total_rows, $order ) {
        if ( ! is_array( $total_rows ) || ! $order instanceof WC_Abstract_Order ) {
            return $total_rows;
        }

        $gift_cards = $this->gift_card_manager->get_gift_cards_for_display( $order );

        if ( ! $gift_cards ) {
            return $total_rows;
        }

        // The gift cards come before the total
        $total_row = $total_rows['order_total'] ?? null;
        unset( $total_rows['order_total'] );

        foreach ( array_values( $gift_cards ) as $index => $gift_card ) {
            $total_rows[ 'gifty_gift_card_' . $index ] = [
                'label' => __( 'Gift Card', 'gifty-woocommerce' ) . ' (' . $gift_card->get_masked_code() . ')',
                'value' => wp_kses_post( wc_price( $gift_card->get_amount_used() * -1, [ 'currency' => $order->get_currency() ] ) ),
            ];
        }

        if ( $total_row !== null ) {
            $total_rows['order_total'] = $total_row;
        }

        return $total_rows;
    }

    public function display_total_in_admin_order_totals( $order_id ): void {
        $order = wc_get_order( $order_id );
        $gift_cards = $order instanceof WC_Order ? $this->gift_card_manager->get_gift_cards_for_display( $order ) : [];

        if ( ! $gift_cards ) {
            return;
        }

        // Only what was charged is paid. The amount of the other gift cards never left the gift card.
        $charged = array_filter( $gift_cards, fn( SessionGiftCard $gift_card ): bool => $gift_card->get_state() === OrderGiftCard::CAPTURED );
        $sum = fn( array $cards, string $method ): float => array_sum( array_map( fn( SessionGiftCard $card ): float => $card->$method(), $cards ) );
        $gift_cards_total = $sum( $gift_cards, 'get_amount_used' );

        wc_get_template(
            'admin/order/gift-card-payment.php',
            [
                'gift_cards' => $gift_cards,
                'gift_cards_total' => $gift_cards_total,
                'gift_cards_paid_total' => $sum( $charged, 'get_amount_used' ),
                'gift_cards_refund_total' => $sum( $charged, 'get_amount_refunded' ),
                'gift_card_payment_date' => $charged ? $order->get_date_paid()?->date_i18n( get_option( 'date_format' ) ) : null,
                'gift_card_statuses' => array_map( fn( SessionGiftCard $gift_card ): string => $this->get_status( $gift_card ), $gift_cards ),
                'order' => $order,
                // WooCommerce only shows this amount after the payment
                'remaining_total' => $order->get_date_paid() === null ? (float) $order->get_total() : 0.0,
                'order_total' => $this->get_total_before_gift_cards( $order, $gift_cards_total ),
            ],
            '',
            WC_Gifty()->get_plugin_root_path() . '/templates/'
        );
    }

    /**
     * What happened with a gift card that did not pay for the order (yet)
     */
    private function get_status( SessionGiftCard $gift_card ): string {
        return match ( $gift_card->get_state() ) {
            OrderGiftCard::PENDING => __( 'Not reserved', 'gifty-woocommerce' ),
            OrderGiftCard::RESERVED, OrderGiftCard::CAPTURE_PENDING => __( 'Reserved, not charged yet', 'gifty-woocommerce' ),
            OrderGiftCard::RELEASED, OrderGiftCard::REFUNDED => __( 'Released, not charged', 'gifty-woocommerce' ),
            OrderGiftCard::SHORTFALL_ACCEPTED => __( 'Not charged, the order continued without this amount', 'gifty-woocommerce' ),
            default => '',
        };
    }

    /**
     * The gift cards can be higher than the order when the shop changed it, and then the total of WooCommerce is zero
     */
    private function get_total_before_gift_cards( WC_Order $order, float $gift_cards_total ): float {
        $total = (float) $order->get_total();

        try {
            $attempt = $total > 0 ? null : $this->ledger->get_attempt( $order->get_id() );
        } catch ( LedgerException $e ) {
            $attempt = null;
        }

        return $attempt === null ? $total + $gift_cards_total : $attempt->original_order_total_cents / 100;
    }
}
