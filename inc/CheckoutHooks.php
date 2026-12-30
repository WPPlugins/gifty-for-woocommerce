<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WC_Order;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Connects the classic checkout, the Store API (express buttons) and the order-pay page to Checkout.
 *
 * WooCommerce handles one checkout in several hooks. What has to be remembered between those hooks is in the properties of
 * this class.
 */
class CheckoutHooks {
    private Checkout $checkout;
    private GiftCardManager $gift_card_manager;

    // True while handling a Store API POST /checkout request (e.g. Apple Pay / Google Pay express buttons).
    private bool $is_express_checkout = false;

    // The answer of Checkout::prepare(), for the hooks after it.
    private bool $is_prepared = false;
    private ?int $resumed_order_id = null;

    // Reference to the WC_Order being created so add_to_new_order() lowers the total on the exact object WooCommerce continues with.
    private ?WC_Order $order = null;

    public function __construct( Checkout $checkout ) {
        $this->checkout = $checkout;
        $this->gift_card_manager = new GiftCardManager();

        // Classic checkout: validate after shipping/totals are finalized, save order at full total first, then commit and reserve.
        Hooks::add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_checkout' ], 1000, 2 );
        Hooks::add_action( 'woocommerce_checkout_create_order', [ $this, 'check_new_order' ], PHP_INT_MIN, 1, [ $this, 'stop_checkout' ] );
        Hooks::add_action( 'woocommerce_checkout_update_order_meta', [ $this, 'add_to_new_order' ], PHP_INT_MIN, 1, [ $this, 'stop_checkout' ] );

        // Store API / express checkout hooks.
        Hooks::add_filter( 'rest_request_before_callbacks', [ $this, 'start_store_api_request' ], 10, 3, [ $this, 'recognize_express_request' ] );
        Hooks::add_filter( 'rest_request_after_callbacks', [ $this, 'end_store_api_request' ], 10, 3 );
        Hooks::add_action( 'woocommerce_store_api_checkout_update_order_meta', [ $this, 'add_to_express_order' ], 1, 1, [ $this, 'stop_express_checkout' ] );
        Hooks::add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'reserve_express_order' ], 1, 1, [ $this, 'stop_express_checkout' ] );

        // Order-pay page (/checkout/order-pay/{id}/) for retrying an existing unpaid order.
        Hooks::add_action( 'woocommerce_before_pay_action', [ $this, 'reserve_on_payment_page' ], 1, 1, [ $this, 'stop_payment_page' ] );

        // Defer fingerprint comparison until totals finish recalculating; unrelated calculate_totals() calls never release anything.
        foreach ( [
            'woocommerce_add_to_cart',
            'woocommerce_cart_item_removed',
            'woocommerce_cart_item_restored',
            'woocommerce_after_cart_item_quantity_update',
            'woocommerce_applied_coupon',
            'woocommerce_removed_coupon',
        ] as $hook ) {
            Hooks::add_action( $hook, [ $checkout, 'mark_cart_changed' ], 1, 0 );
        }

        Hooks::add_action( 'woocommerce_after_calculate_totals', [ $this, 'release_after_calculation' ], 1000 );
        Hooks::add_action( 'woocommerce_cart_item_removed', [ $this, 'release_after_empty_cart' ], 100, 0 );
        Hooks::add_action( 'woocommerce_cart_emptied', [ $checkout, 'forget_session' ], 10, 0 );
    }

    /**
     * Other plugins calculate a copy of the cart, and the total of the cart itself is not complete at that moment.
     */
    public function release_after_calculation( $cart ): void {
        if ( $cart === WC()->cart ) {
            $this->checkout->release_after_cart_change( $this->is_express_checkout );
        }
    }

    /**
     * Trigger release when the last item is removed (WooCommerce skips calculate_totals on an empty cart).
     */
    public function release_after_empty_cart(): void {
        if ( WC()->cart?->is_empty() ) {
            $this->checkout->release_after_cart_change( $this->is_express_checkout );
        }
    }

    /**
     * Classic checkout validation: reconcile prior attempt and verify live gift card balances before order creation.
     *
     * @param array    $data
     * @param WP_Error $errors
     */
    public function validate_checkout( $data, $errors ): void {
        // Skip balance calls when checkout already has validation errors and no order will be created.
        if ( ! $errors instanceof WP_Error || $errors->has_errors() || wc_notice_count( 'error' ) > 0 || ! $this->checkout->uses_gift_cards() ) {
            return;
        }

        try {
            $this->prepare( false );
        } catch ( CheckoutException $e ) {
            WC()->session->set( 'refresh_totals', true );
            $errors->add( $e->error_code, $e->getMessage() );
        }
    }

    /**
     * Guard order reuse and temporarily restore the full pre-gift-card total before WooCommerce's initial save.
     *
     * @throws CheckoutException Aborts checkout if validation fails or a resumed order does not match the prepared attempt.
     */
    public function check_new_order( $order ): void {
        $this->order = null;

        if ( ! $order instanceof WC_Order || ! $this->checkout->uses_gift_cards() ) {
            $this->is_prepared = false;
            $this->resumed_order_id = null;

            return;
        }

        // Fallback for third-party checkout flows that create orders without running validate_checkout().
        if ( ! $this->is_prepared ) {
            $this->prepare( false );
        }

        $this->is_prepared = false;

        if ( $this->checkout->resume( $order, $this->resumed_order_id, false ) ) {
            return;
        }

        $order->delete_meta_data( OrderReader::MARKER_META_KEY );

        if ( $this->gift_card_manager->get_gift_cards_for_order_total() !== [] ) {
            $order->set_total( $this->gift_card_manager->get_total_before_gift_cards() );
            $this->order = $order;
        }
    }

    /**
     * Commit the ledger attempt, lower the saved order total, and reserve gift cards after WooCommerce's initial save.
     *
     * @throws CheckoutException Aborts checkout if commitment or reservation fails.
     */
    public function add_to_new_order( $order_id ): void {
        $order_id = (int) $order_id;
        $new_order = $this->order?->get_id() === $order_id ? $this->order : null;
        $is_resumed = $this->resumed_order_id === $order_id;

        $this->order = null;
        $this->resumed_order_id = null;

        if ( $new_order !== null ? $this->checkout->add_gift_cards( $new_order ) : $is_resumed ) {
            $this->checkout->reserve( $order_id );
        }
    }

    /**
     * Detect Store API checkout requests (including batched sub-requests) via the REST route rather than global URL.
     */
    public function start_store_api_request( $response, $handler, $request ) {
        if ( $request instanceof \WP_REST_Request && $this->is_express_request( $request ) ) {
            $this->is_express_checkout = true;
            $this->checkout->mark_cart_changed();
        }

        return $response;
    }

    public function end_store_api_request( $response, $handler, $request ) {
        if ( $request instanceof \WP_REST_Request && $this->is_express_request( $request ) ) {
            $this->is_express_checkout = false;
            $this->resumed_order_id = null;
            $this->order = null;
        }

        return $response;
    }

    /**
     * Validate balances and commit gift cards onto a Store API / express checkout order.
     *
     * @throws RouteException Aborts Store API checkout with a customer-facing error.
     */
    public function add_to_express_order( $order ): void {
        if ( ! $this->is_express_checkout || ! $order instanceof WC_Order || ! $this->checkout->uses_gift_cards() ) {
            return;
        }

        try {
            $this->prepare( true );
            $this->is_prepared = false;

            if ( ! $this->checkout->resume( $order, $this->resumed_order_id, true ) ) {
                $this->checkout->add_gift_cards( $order );
            }
        } catch ( CheckoutException $e ) {
            throw $this->get_route_exception( $e );
        }
    }

    /**
     * The last moment before the payment starts, for a new order and for an existing order
     *
     * @throws RouteException Stops the payment
     */
    public function reserve_express_order( $order ): void {
        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return;
        }

        try {
            if ( $this->is_express_checkout ) {
                $this->checkout->reserve( $order->get_id() );
            } else {
                $this->checkout->reserve_existing_order( $order->get_id() );
            }
        } catch ( CheckoutException $e ) {
            throw $this->get_route_exception( $e );
        }
    }

    /**
     * The gift cards can be released since the last attempt to pay this order. An error notice stops the payment.
     */
    public function reserve_on_payment_page( $order ): void {
        if ( ! $order instanceof WC_Order || ! OrderReader::uses_gift_cards( $order ) ) {
            return;
        }

        try {
            $this->checkout->reserve_existing_order( $order->get_id() );
        } catch ( CheckoutException $e ) {
            wc_add_notice( $e->getMessage(), 'error' );
        }
    }

    /**
     * Fail-closed error handler for classic checkout hooks: abort only if the customer applied a gift card,
     * preventing an order from being saved at the wrong total or without reserving its gift cards.
     *
     * @throws CheckoutException
     */
    public function stop_checkout(): void {
        if ( $this->gift_card_manager->has_gift_cards() ) {
            throw new CheckoutException( $this->checkout->get_unavailable_message() );
        }
    }

    /**
     * Fail-closed error handler for Store API / express checkout hooks: abort with RouteException only when
     * the cart or existing order involves gift cards.
     *
     * @throws RouteException
     */
    public function stop_express_checkout( \Throwable $e, $order ): void {
        if ( ( $this->is_express_checkout && $this->gift_card_manager->has_gift_cards() ) ||
             ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) ) {
            throw $this->get_route_exception( new CheckoutException( $this->checkout->get_unavailable_message() ) );
        }
    }

    /**
     * Fail-closed error handler for the order-pay page: block payment with an error notice only for gift card orders.
     */
    public function stop_payment_page( \Throwable $e, $order ): void {
        if ( $order instanceof WC_Order && OrderReader::uses_gift_cards( $order ) ) {
            wc_add_notice( $this->checkout->get_unavailable_message(), 'error' );
        }
    }

    /**
     * Error fallback for start_store_api_request(): still flag express checkout requests so downstream
     * Store API hooks (and stop_express_checkout()) know to guard gift card carts.
     */
    public function recognize_express_request( \Throwable $e, $response, $handler, $request ) {
        $this->is_express_checkout = $request instanceof \WP_REST_Request && $this->is_express_request( $request );

        return $response;
    }

    /**
     * @throws CheckoutException
     */
    private function prepare( bool $is_express ): void {
        $this->is_prepared = false;
        $this->resumed_order_id = null;
        $this->resumed_order_id = $this->checkout->prepare( $is_express );
        $this->is_prepared = true;
    }

    private function is_express_request( \WP_REST_Request $request ): bool {
        return $request->get_method() === 'POST' && preg_match( '#^/wc/store(/v1)?/checkout/?$#', $request->get_route() ) === 1;
    }

    private function get_route_exception( CheckoutException $e ): RouteException {
        // phpcs:ignore WordPress.Security.EscapeOutput -- The Store API returns the message as JSON
        return new RouteException( 'gifty_gift_card_' . $e->error_code, $e->getMessage(), 400 );
    }
}
