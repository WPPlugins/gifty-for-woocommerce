<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\Client\Resources\GiftCard;
use WC_Cart;
use WC_Coupon;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Renders the gift card form and applied gift card rows on classic cart and checkout screens,
 * deducts applied gift cards from cart totals, and handles apply/remove AJAX endpoints.
 */
class WC_Gifty_Cart {

    private GiftCardApplier $gift_card_applier;
    private Checkout $checkout;
    private GiftCardManager $gift_card_manager;

    // Whether WooCommerce calculated a total for the cart that the gift cards are not subtracted from yet.
    private bool $has_new_total = false;

    public function __construct(
        GiftCardApplier $gift_card_applier,
        Checkout $checkout,
        bool $form_visible_in_cart,
        bool $form_visible_in_checkout,
        bool $apply_gift_card_through_coupon_input
    ) {
        $this->gift_card_applier = $gift_card_applier;
        $this->checkout = $checkout;
        $this->gift_card_manager = new GiftCardManager();

        // Deduct applied gift cards after WooCommerce and other plugins finish calculating cart totals.
        Hooks::add_filter( 'woocommerce_calculated_total', [ $this, 'detect_new_total' ], PHP_INT_MAX, 2 );
        Hooks::add_action( 'woocommerce_after_calculate_totals', [ $this, 'calculate_gift_card_on_totals' ], 999 );

        Hooks::add_action( 'woocommerce_cart_totals_before_order_total', [ $this, 'render_applied_gift_cards' ] );
        Hooks::add_action( 'woocommerce_review_order_before_order_total', [ $this, 'render_applied_gift_cards' ] );

        // The cart block has no place for the gift cards, but its total is lower and it can have express buttons.
        Hooks::add_action( 'woocommerce_blocks_cart_enqueue_data', [ $this, 'save_displayed_balances' ] );

        if ( ! ! apply_filters( 'gifty_wc_gc_form_visible_in_cart', $form_visible_in_cart === true ) ) {
            Hooks::add_action( 'woocommerce_proceed_to_checkout', [ $this, 'render_gift_card_form' ] );
        }

        if ( ! ! apply_filters( 'gifty_wc_gc_form_visible_in_checkout', $form_visible_in_checkout === true ) ) {
            Hooks::add_action( 'woocommerce_review_order_before_payment', [ $this, 'render_gift_card_form' ] );
        }

        if ( ! ! apply_filters( 'gifty_wc_gc_apply_through_coupon_input', $apply_gift_card_through_coupon_input === true ) ) {
            Hooks::add_action( 'wp_ajax_woocommerce_apply_coupon', [ $this, 'apply_gift_card_from_coupon_input' ], 1 );
            Hooks::add_action( 'wp_ajax_nopriv_woocommerce_apply_coupon', [ $this, 'apply_gift_card_from_coupon_input' ], 1 );
            Hooks::add_action( 'wc_ajax_apply_coupon', [ $this, 'apply_gift_card_from_coupon_input' ], 1 );
        }

        // Fail-closed error handler for the plugin's own AJAX form endpoints so checkout.js always receives JSON.
        $send_error = fn() => wp_send_json_error( $checkout->get_unavailable_message() );

        foreach ( [ 'wp_ajax_', 'wp_ajax_nopriv_' ] as $prefix ) {
            Hooks::add_action( $prefix . 'gifty_apply_gift_card', [ $this, 'apply_gift_card' ], 10, 1, $send_error );
            Hooks::add_action( $prefix . 'gifty_remove_gift_card', [ $this, 'remove_gift_card' ], 10, 1, $send_error );
        }

        // Keep gift cards in the session until the cart is emptied (matching WooCommerce's cart lifecycle).
        Hooks::add_action( 'woocommerce_cart_emptied', [ $this, 'destroy_cart_session' ] );
    }

    /**
     * WooCommerce uses this filter each time it calculates a total, right before it gives that total to the cart.
     *
     * Other plugins calculate the cart again within woocommerce_after_calculate_totals, for example for taxes or a discount.
     * That hook then runs more than once for the same total, so the hook alone does not tell that there is a new total.
     */
    public function detect_new_total( $total, $cart = null ) {
        if ( $cart !== null && $cart === WC()->cart ) {
            $this->has_new_total = true;
        }

        return $total;
    }

    /**
     * Subtract the gift cards once from each total that WooCommerce calculates for the cart of the customer.
     */
    public function calculate_gift_card_on_totals( WC_Cart $cart ): void {
        // Other plugins calculate a copy of the cart, for example for the renewals of a subscription
        if ( $cart !== WC()->cart || ! $this->has_new_total ) {
            return;
        }

        $this->has_new_total = false;

        // Without a customer, for example in a background task
        if ( ! WC()->session ) {
            return;
        }

        $applied_gift_cards = $this->gift_card_manager->get_gift_cards_from_session();

        if ( empty( $applied_gift_cards ) ) {
            WC()->session->__unset( GiftCardManager::SESSION_TOTAL_KEY );

            return;
        }

        // Snapshot pre-gift-card total so Checkout can save the full order total first and then commit the reduction.
        $original_total = (float) $cart->get_total( 'edit' );
        WC()->session->set( GiftCardManager::SESSION_TOTAL_KEY, $original_total );

        $gift_card_cents = 0;

        foreach ( $this->gift_card_manager->get_gift_cards_for_order_total() as $gift_card ) {
            $gift_card_cents += $gift_card->get_amount_used_in_cents();
        }

        // Subtract in integer cents to avoid IEEE 754 floating-point drift (e.g. 30.30 - 20.20).
        if ( $gift_card_cents > 0 ) {
            $cart->set_total( max( 0, round( $original_total * 100 ) - $gift_card_cents ) / 100 );
        }
    }

    /**
     * Record the balances behind the total on this page, so that the express checkout can detect a change before the order is placed.
     */
    public function save_displayed_balances(): void {
        if ( $this->gift_card_manager->get_gift_cards_from_session() ) {
            $this->checkout->save_displayed_balances();
        } else {
            // The customer sees the total without gift cards now
            WC()->session?->__unset( Checkout::DISPLAYED_BALANCES_KEY );
        }
    }

    public function render_applied_gift_cards(): void {
        $applied_gift_cards = $this->gift_card_manager->get_gift_cards_from_session();
        $this->save_displayed_balances();

        if ( empty( $applied_gift_cards ) ) {
            return;
        }

        wc_get_template(
            'cart/gift-card-totals.php',
            [
                'total_before_gift_cards' => $this->gift_card_manager->get_total_before_gift_cards(),
                'gift_cards' => $applied_gift_cards,
            ],
            '',
            WC_Gifty()->get_plugin_root_path() . '/templates/'
        );
    }

    public function render_gift_card_form(): void {
        if ( ! $this->gift_card_manager->are_gift_cards_supported() ) {
            return;
        }

        wc_get_template(
            'cart/gift-card-form.php',
            [],
            '',
            WC_Gifty()->get_plugin_root_path() . '/templates/'
        );
    }

    /**
     * Intercept WooCommerce's AJAX coupon endpoint when a 16-character Gifty gift card code is entered,
     * falling through to WooCommerce's standard coupon handler for its own coupons and if the code is not a valid Gifty card.
     */
    public function apply_gift_card_from_coupon_input( )
    {
        check_ajax_referer( 'apply-coupon', 'security' );

        $coupon_code = sanitize_text_field( wp_unslash( $_POST['coupon_code'] ?? '' ) );
        $gift_card_code = GiftCard::cleanCode( $coupon_code );

        if ( strlen( $gift_card_code ) !== 16 || ! WC()->session || ! $this->gift_card_manager->are_gift_cards_supported() ) {
            return;
        }

        // Always give store coupons (including virtual coupons from other plugins) precedence over Gifty lookups.
        $coupon = new WC_Coupon( wc_format_coupon_code( $coupon_code ) );

        if ( $coupon->get_id() > 0 || $coupon->get_virtual() ) {
            return;
        }

        $gift_card = $this->gift_card_applier->find( $gift_card_code );

        if ( $gift_card instanceof WP_Error ) {
            return;
        }

        $error = $this->gift_card_applier->apply( $gift_card, $gift_card_code );

        if ( $error !== null ) {
            wc_add_notice( $error->get_error_message(), 'error' );
            wc_print_notices();
            wp_die();
        }

        $this->checkout->mark_cart_changed();
        $this->update_cart_totals();

        wc_add_notice( __( 'Gift card applied.', 'gifty-woocommerce' ), 'success' );
        wc_print_notices();
        wp_die();
    }

    /**
     * Apply the code from the form of the plugin.
     *
     * This does not check are_gift_cards_supported(): a request to admin-ajax.php does not know on which page the form is, so
     * the form would stop working on a classic checkout in a shop with the checkout block. In a cart that does not support
     * gift cards the session is not used.
     */
    public function apply_gift_card(): void {
        if ( ! check_ajax_referer( 'gifty_apply_gift_card', 'security', false ) ) {
            wp_send_json_error( __( 'Your session has expired. Please refresh the page and try again.', 'gifty-woocommerce' ) );
        }

        if ( ! WC()->session ) {
            wp_send_json_error( __( 'Your cart session has expired. Please refresh the page and try again.', 'gifty-woocommerce' ) );
            exit();
        }

        $gift_card_code = GiftCard::cleanCode( sanitize_text_field( wp_unslash( $_POST['card_code'] ?? '' ) ) );

        $gift_card = $this->gift_card_applier->find( $gift_card_code );

        if ( $gift_card instanceof WP_Error ) {
            wp_send_json_error( $gift_card->get_error_message(), $gift_card->get_error_code() );
        }

        $error = $this->gift_card_applier->apply( $gift_card, $gift_card_code );

        if ( $error !== null ) {
            wp_send_json_error( $error->get_error_message() );
        }

        $this->checkout->mark_cart_changed();
        $this->update_cart_totals();

        wp_send_json_success( __( 'Gift card applied.', 'gifty-woocommerce' ) );
        exit();
    }

    public function remove_gift_card(): void {
        if ( ! check_ajax_referer( 'gifty_remove_gift_card', 'security', false ) ) {
            wp_send_json_error( __( 'Your session has expired. Please refresh the page and try again.', 'gifty-woocommerce' ) );
        }

        if ( ! WC()->session ) {
            wp_send_json_error( __( 'Your cart session has expired. Please refresh the page and try again.', 'gifty-woocommerce' ) );
            exit();
        }

        $gift_card_id = sanitize_text_field( wp_unslash( $_POST['card_id'] ?? '' ) );

        // Guest nonces are shared across unauthenticated visitors; verifying the card ID exists in this session
        // prevents cross-site requests from triggering unintended cart/reservation resets.
        if ( $this->gift_card_manager->session_has_gift_card( $gift_card_id ) ) {
            $this->checkout->mark_cart_changed();
            $this->gift_card_manager->remove_gift_card_from_session( $gift_card_id );

            $this->update_cart_totals();
        }

        wp_send_json_success( __( 'Gift card removed.', 'gifty-woocommerce' ) );
    }

    /**
     * Recalculate immediately so express checkout buttons reading session totals see the updated amount right away.
     */
    private function update_cart_totals(): void {
        WC()->cart?->calculate_totals();
    }

    public function destroy_cart_session(): void {
        $this->gift_card_manager->destroy_session();
    }
}
