<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Gifty\WooCommerce\Ledger\LedgerException;
use WC_Abstract_Order;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Cache-bypassing order queries, order status classification, and admin capability helpers.
 */
final class OrderReader {
    // Marker meta persisted alongside the reduced order total so non-gift-card orders skip ledger queries
    // and gift-card orders are never misclassified during a database outage.
    const MARKER_META_KEY = '_gifty_has_gift_cards';

    // Unpaid statuses whose reservations may be released once the hold window expires.
    const UNPAID_STATUSES = [ 'pending', 'failed', 'cancelled', 'checkout-draft' ];

    // Statuses that never indicate payment; all other statuses (including custom shop statuses) are treated as paid.
    const NOT_PAID_STATUSES = [ ...self::UNPAID_STATUSES, 'on-hold', 'refunded', 'trash', 'draft', 'auto-draft', 'new' ];

    /**
     * Reload an order directly from the database, clearing WordPress post cache and WooCommerce HPOS caches first.
     */
    public static function reload( int $order_id ): ?WC_Order {
        clean_post_cache( $order_id );

        if ( class_exists( OrderCache::class ) ) {
            wc_get_container()->get( OrderCache::class )->remove( $order_id );
        }

        // Clear HPOS row cache on WooCommerce versions that cache table rows directly in the data store.
        if ( class_exists( OrdersTableDataStore::class ) && method_exists( OrdersTableDataStore::class, 'clear_cached_data' ) ) {
            wc_get_container()->get( OrdersTableDataStore::class )->clear_cached_data( [ $order_id ] );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order ) {
            return null;
        }

        $order->read_meta_data( true );

        return $order;
    }

    /**
     * Read the current order status directly from the database (HPOS or posts table), bypassing all caches.
     *
     * @return string|null Null when the order does not exist
     * @throws LedgerException When the database does not answer
     */
    public static function get_saved_status( int $order_id ): ?string {
        global $wpdb;

        $query = OrderUtil::custom_orders_table_usage_is_enabled()
            ? 'SELECT status FROM ' . OrderUtil::get_table_for_orders() . ' WHERE id = %d'
            : "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d";
        $wpdb->last_error = '';
        $status = $wpdb->get_var( $wpdb->prepare( $query, $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB

        if ( $wpdb->last_error !== '' ) {
            throw new LedgerException( 'The status of the order could not be read: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
        }

        return $status === null ? null : preg_replace( '/^wc-/', '', $status );
    }

    public static function uses_gift_cards( WC_Abstract_Order $order ): bool {
        return $order instanceof WC_Order &&
               ( $order->get_meta( self::MARKER_META_KEY, true, 'edit' ) !== '' ||
                 ! empty( $order->get_meta( GiftCardManager::META_KEY, true, 'edit' ) ) );
    }

    public static function is_paid_status( ?string $status ): bool {
        return $status !== null && ! in_array( $status, self::NOT_PAID_STATUSES, true );
    }

    public static function is_unpaid_status( ?string $status ): bool {
        return in_array( $status, self::UNPAID_STATUSES, true );
    }

    /**
     * Whether the current request is an interactive admin status change by a shop user
     * (excluding webhooks, REST API calls, front-end requests, and Action Scheduler background jobs).
     */
    public static function is_changed_by_shop(): bool {
        // Order-list quick-action buttons use admin-ajax; reject all other AJAX actions.
        $is_admin_screen = is_admin() && ( ! wp_doing_ajax() || doing_action( 'wp_ajax_woocommerce_mark_order_status' ) );

        return $is_admin_screen &&
               current_user_can( 'edit_shop_orders' ) &&
               did_action( 'action_scheduler_before_execute' ) === 0;
    }

    /**
     * Check both the general `edit_shop_orders` capability and per-order access.
     * Requiring `edit_shop_orders` guards against pre-10.7 HPOS installs where `edit_shop_order` fell back to post caps.
     */
    public static function is_managed_by_user( int $order_id ): bool {
        return current_user_can( 'edit_shop_orders' ) &&
               ( current_user_can( 'edit_others_shop_orders' ) || current_user_can( 'edit_shop_order', $order_id ) );
    }
}
