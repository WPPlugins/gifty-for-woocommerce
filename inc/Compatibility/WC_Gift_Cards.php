<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Compatibility;

use Gifty\Client\Resources\GiftCard;
use Gifty\WooCommerce\GiftCardApplier;
use Gifty\WooCommerce\Hooks;
use WP_Error;

/**
 * Compatibility class for WooCommerce Gift Cards
 * If the WooCommerce Gift Cards plugin is used, we'll hook in to their gift card form
 * on the front end. This prevents double gift card forms.
 */
class WC_Gift_Cards implements _CompatibilityInterface {

    private GiftCardApplier $gift_card_applier;
    private array $notices = [];

    public function __construct( GiftCardApplier $gift_card_applier ) {
        $this->gift_card_applier = $gift_card_applier;
    }

    public function register_fix(): void {
        // Hook into the existing form
        Hooks::add_action( 'wc_ajax_apply_gift_card_to_session', [ $this, 'validate_gifty_gc' ], 1 );

        // Hide Gifty forms
        add_filter( 'gifty_wc_gc_form_visible_in_cart', '__return_false' );
        add_filter( 'gifty_wc_gc_form_visible_in_checkout', '__return_false' );
    }

    public function fix_should_be_activated(): bool {
        return class_exists( 'WC_Gift_Cards' );
    }

    public function validate_gifty_gc(): void {
        // Prepare data and check nonce
        check_ajax_referer( 'redeem-card', 'security' );
        $args = wc_clean( $_POST );
        $gift_card_code = GiftCard::cleanCode( $args['wc_gc_cart_code'] );

        // Check if the code is known to Gifty
        $gift_card = $this->gift_card_applier->find( $gift_card_code );

        if ( $gift_card instanceof WP_Error ) {
            return;
        }

        // Apply the gift card
        $error = $this->gift_card_applier->apply( $gift_card, $gift_card_code );

        if ( $error !== null ) {
            $this->notices[] = [
                'text' => $error->get_error_message(),
                'type' => 'error'
            ];
        }

        $html = '';
        $is_checkout = isset( $args['wc_gc_is_checkout'] ) && 'yes' === $args['wc_gc_is_checkout'];

        if ( ! $is_checkout ) {
            wc_maybe_define_constant( 'WOOCOMMERCE_CART', true );

            ob_start();
            WC()->cart->calculate_totals();
            woocommerce_cart_totals();
            $html = ob_get_clean();
        }

        // Grap notices.
        ob_start();
        $this->display_notices();
        $notices_html = ob_get_clean();

        $response = [
            'result' => 'success',
            'applied' => empty( $this->notices ) ? 'yes' : 'no',
            'html' => $html,
            'notices_html' => $notices_html
        ];

        wp_send_json( $response );
    }

    private function display_notices() {
        if ( ! empty( $this->notices ) ) {
            foreach ( $this->notices as $notice ) {
                if ( empty( $notice['type'] ) ) {
                    $notice['type'] = 'message';
                }
                echo '<div class="woocommerce-' . esc_attr( $notice['type'] ) . '">' . wp_kses_post( $notice['text'] ) . '</div>';
            }
        }
    }
}
