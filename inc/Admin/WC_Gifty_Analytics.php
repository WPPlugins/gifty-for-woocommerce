<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Admin;

use Gifty\WooCommerce\GiftCardManager;
use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\OrderReader;
use Gifty\WooCommerce\SessionGiftCard;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Includes Gifty gift card payments and refunds in WooCommerce Analytics order statistics.
 *
 * Because WooCommerce lowers $order->get_total() by the gift card amount (and stores Gifty refunds with a 0
 * WooCommerce total so gateway refund allowances stay intact), Analytics would otherwise under-report revenue
 * and misclassify full vs. partial refunds.
 *
 * How the two hooks cooperate during Orders\Stats\DataStore::update():
 * 1. filter_gift_card_totals() runs on `woocommerce_analytics_update_order_stats_data` to add the gift card
 *    amount to `total_sales` and `net_total`.
 * 2. For refunds, WooCommerce immediately afterwards inspects $parent->get_total() and $refund->get_total()
 *    (e.g. for WC 11's new full-refund splitting across tax, shipping, and item counts) without exposing a filter.
 *    We therefore temporarily hook `woocommerce_order_get_total` and `woocommerce_order_refund_get_total` scoped
 *    strictly to that single parent order, and remove them at priority 0 on `woocommerce_analytics_update_order_stats`.
 */
class WC_Gifty_Analytics {
    private const TOTAL_HOOKS = [ 'woocommerce_order_get_total', 'woocommerce_order_refund_get_total' ];

    private GiftCardManager $gift_card_manager;
    private RefundLedger $refund_ledger;

    // Parent order ID currently scoped for temporary total adjustments during a refund stats sync.
    private ?int $order_id = null;

    // Stored Closure reference from Hooks::guard() so remove_filter() can detach the exact same callback.
    private \Closure $add_gift_cards_to_total;

    public function __construct( bool $corrections_enabled, RefundLedger $refund_ledger ) {
        $this->gift_card_manager = new GiftCardManager();
        $this->refund_ledger = $refund_ledger;
        $this->add_gift_cards_to_total = Hooks::guard( [ $this, 'add_gift_cards_to_total' ] );

        if ( $corrections_enabled === true ) {
            // Filter adjusts computed stats data; action at priority 0 unhooks temporary total filters right after persistence.
            Hooks::add_filter( 'woocommerce_analytics_update_order_stats_data', [ $this, 'filter_gift_card_totals' ], 10, 2 );
            Hooks::add_action( 'woocommerce_analytics_update_order_stats', [ $this, 'stop_correcting_totals' ], 0 );
        }
    }

    /**
     * Add the gift card payment (positive for orders) or refund (negative for refunds) to Analytics totals.
     * WooCommerce recalculates from scratch on every sync, so this runs without per-request deduplication.
     *
     * @param array             $totals
     * @param WC_Abstract_Order $order
     */
    public function filter_gift_card_totals( $totals, $order ) {
        if ( ! is_array( $totals ) || ! $order instanceof WC_Abstract_Order ) {
            return $totals;
        }

        // Still active when the previous order in this request failed halfway
        $this->stop_correcting_totals();

        $parent_order = $order instanceof WC_Order_Refund ? wc_get_order( $order->get_parent_id() ) : $order;

        if ( ! $parent_order instanceof WC_Order || ! OrderReader::uses_gift_cards( $parent_order ) ) {
            return $totals;
        }

        $amount = $this->get_gift_card_amount( $order );

        if ( $amount !== 0.0 ) {
            $totals['total_sales'] = (float) ( $totals['total_sales'] ?? 0 ) + $amount;
            $totals['net_total'] = (float) ( $totals['net_total'] ?? 0 ) + $amount;
        }

        // Temporarily expose full totals (including gift cards) while DataStore checks whether this refund
        // completes a full refund of the parent order (e.g. should_split_full_refund_using_parent_order()).
        if ( $order instanceof WC_Order_Refund ) {
            $this->correct_totals_of_order( $parent_order->get_id() );
        }

        return $totals;
    }

    /**
     * Temporarily attach total filters for one parent order and its refunds until the stats row is saved.
     * Scoped tightly because $order->get_total() is also used as the gateway payable amount outside Analytics.
     */
    private function correct_totals_of_order( int $order_id ): void {
        $this->order_id = $order_id;

        foreach ( self::TOTAL_HOOKS as $hook ) {
            add_filter( $hook, $this->add_gift_cards_to_total, 10, 2 );
        }
    }

    /**
     * Remove the temporary total filters as soon as Analytics finishes saving the stats row.
     */
    public function stop_correcting_totals(): void {
        foreach ( self::TOTAL_HOOKS as $hook ) {
            remove_filter( $hook, $this->add_gift_cards_to_total );
        }

        $this->order_id = null;
    }

    /**
     * Return the combined (gateway + gift card) total for the currently synced order or any of its refunds.
     *
     * @param string            $total
     * @param WC_Abstract_Order $order
     */
    public function add_gift_cards_to_total( $total, $order ) {
        if ( ! $order instanceof WC_Abstract_Order ||
             ! in_array( $this->order_id, [ $order->get_id(), $order->get_parent_id() ], true ) ) {
            return $total;
        }

        $amount = $this->get_gift_card_amount( $order );

        return $amount === 0.0 ? $total : wc_format_decimal( (float) $total + $amount );
    }

    /**
     * Look up the Gifty portion of an order (positive) or a WooCommerce refund (negative, matching WC refund totals).
     *
     * @return float Positive for orders, negative for refunds, 0.0 when no gift cards apply.
     */
    private function get_gift_card_amount( WC_Abstract_Order $order ): float {
        if ( ! $order instanceof WC_Order_Refund ) {
            return (float) array_sum( array_map(
                fn( SessionGiftCard $gift_card ): float => $gift_card->get_amount_used(),
                $this->gift_card_manager->get_gift_cards_for_display( $order )
            ) );
        }

        $parent_order = wc_get_order( $order->get_parent_id() );

        if ( ! $parent_order instanceof WC_Order || ! OrderReader::uses_gift_cards( $parent_order ) ) {
            return 0.0;
        }

        try {
            return $this->refund_ledger->get_amount_of_wc_refund( $order ) / -100;
        } catch ( \Throwable $e ) {
            wc_get_logger()->error(
                sprintf( 'The gift cards of refund %d could not be read: %s', $order->get_id(), $e->getMessage() ), [ 'source' => 'gifty' ]
            );

            return 0.0;
        }
    }
}
