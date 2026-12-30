<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Admin;

use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Ledger\RefundLedger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Enables searching the WooCommerce admin order list by Gifty gift card ID (gc_...) or transaction ID (tr_...).
 *
 * Supports both High-Performance Order Storage (HPOS) and classic post-based order storage by querying the
 * Gifty ledger tables (via RefundLedger::find_order_ids()) instead of order meta.
 * Full gift card codes are intentionally never searchable: they are not stored on orders because the code
 * itself acts as bearer value.
 */
final class OrderSearch {
    // Search filter dropdown key registered in HPOS next to WooCommerce's built-in filters.
    const FILTER = 'gifty_id';

    private RefundLedger $refund_ledger;

    public function __construct( RefundLedger $refund_ledger ) {
        $this->refund_ledger = $refund_ledger;

        // HPOS order list table hooks (dropdown filter + query override).
        Hooks::add_filter( 'woocommerce_hpos_admin_search_filters', [ $this, 'add_filter_option' ] );
        Hooks::add_filter( 'woocommerce_shop_order_list_table_prepare_items_query_args', [ $this, 'search_order_tables' ] );

        // Classic post-based order storage hook (appends matching order IDs to wc_order_search()).
        Hooks::add_filter( 'woocommerce_shop_order_search_results', [ $this, 'add_search_results' ], 10, 2 );
    }

    /**
     * Insert the Gifty search filter just before WooCommerce's trailing "All" option.
     *
     * @param array<string, string> $options
     */
    public function add_filter_option( $options ) {
        if ( ! is_array( $options ) ) {
            return $options;
        }

        // Preserve "All" as the final entry in the dropdown.
        $all = array_slice( $options, -1, 1, true );

        return array_diff_key( $options, $all ) + [
            // Gift card IDs (gc_...) work here too, but a shorter label keeps the filter dropdown compact.
            self::FILTER => __( 'Gifty transaction ID', 'gifty-woocommerce' ),
        ] + $all;
    }

    /**
     * Intercept HPOS order list queries when searching by "All" or our custom Gifty filter.
     *
     * HPOS does not offer a portable way across WC 8.2–11.4 to OR custom ledger tables into its own SQL search,
     * so when a Gifty ID matches (or when our filter is explicitly selected) we replace the text search with an
     * explicit list of matching order IDs (using [0] to force an empty result set when nothing matched).
     *
     * @param array $query_args Arguments passed to wc_get_orders().
     */
    public function search_order_tables( $query_args ) {
        if ( ! is_array( $query_args ) || ! isset( $query_args['s'] ) ) {
            return $query_args;
        }

        $filter = $query_args['search_filter'] ?? 'all';

        if ( ! in_array( $filter, [ 'all', self::FILTER ], true ) ) {
            return $query_args;
        }

        $order_ids = $this->find_order_ids( (string) $query_args['s'] );

        // Under "All", let WooCommerce continue its normal search when nothing matched (e.g. a Mollie tr_... or Stripe ID).
        if ( $order_ids === [] && $filter === 'all' ) {
            return $query_args;
        }

        // Another plugin can limit the list to certain orders
        if ( ! empty( $query_args['id'] ) ) {
            $order_ids = array_values( array_intersect( $order_ids, wp_parse_id_list( $query_args['id'] ) ) );
        }

        unset( $query_args['s'], $query_args['search_filter'] );
        $query_args['id'] = $order_ids === [] ? [ 0 ] : $order_ids;

        return $query_args;
    }

    /**
     * Merge matching Gifty ledger order IDs into classic post-based order search results.
     *
     * @param int[]  $order_ids
     * @param string $term
     */
    public function add_search_results( $order_ids, $term ) {
        return is_array( $order_ids )
            ? array_values( array_unique( [ ...$order_ids, ...$this->find_order_ids( (string) $term ) ] ) )
            : $order_ids;
    }

    /**
     * Look up matching order IDs across gift card and refund ledger tables.
     *
     * @return int[]
     */
    private function find_order_ids( string $term ): array {
        $term = trim( $term );

        // Only query the ledger for prefixed Gifty-shaped IDs (e.g. gc_..., tr_...) to skip ordinary text searches.
        if ( ! preg_match( '/^[a-z]+_[a-z0-9]+$/i', $term ) ) {
            return [];
        }

        try {
            return $this->refund_ledger->find_order_ids( $term );
        } catch ( \Throwable $e ) {
            wc_get_logger()->error( 'The orders of a gift card could not be searched: ' . $e->getMessage(), [ 'source' => 'gifty' ] );

            return [];
        }
    }
}
