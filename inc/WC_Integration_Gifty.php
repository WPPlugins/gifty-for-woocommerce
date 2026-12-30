<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Provider\GiftyApi;
use WC_Admin_Settings;
use WC_Integration;

if ( !defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * WooCommerce settings integration and bootstrap wrapper for Plugin.
 * Kept separate from Plugin::start() so merchants can still open settings if module initialization fails.
 */
final class WC_Integration_Gifty extends WC_Integration
{
    private Plugin $plugin;

    public function __construct()
    {
        $this->id = 'gifty-woocommerce';
        $this->method_title = __( 'Gifty', 'gifty-woocommerce' );
        $this->method_description = __( 'Accept Gifty gift cards in your WooCommerce shop.', 'gifty-woocommerce' );

        $this->init_form_fields();
        $this->init_settings();

        Hooks::add_action(
            'woocommerce_update_options_integration_' . $this->id, [ $this, 'process_admin_options' ], 10, 1,
            fn( \Throwable $e ) => WC_Admin_Settings::add_error( $e->getMessage() )
        );

        $this->plugin = new Plugin( $this );

        if ( ! $this->plugin->start() ) {
            Hooks::add_action( 'admin_notices', [ $this, 'display_start_error' ] );
        }
    }

    public function display_start_error(): void
    {
        if ( current_user_can( 'manage_woocommerce' ) ) {
            echo '<div class="error"><p><strong>' . esc_html__(
                'Gifty for WooCommerce could not start, so gift cards may not work. Check the WooCommerce logs for details.',
                'gifty-woocommerce'
            ) . '</strong></p></div>';
        }
    }

    /**
     * Register form fields for the WooCommerce settings page
     */
    public function init_form_fields()
    {
        $this->form_fields = [
            'gifty_api_key' => [
                'title' => __( 'API Key', 'gifty-woocommerce' ),
                'type' => 'password',
                'description' => __(
                    'Enter your API key. You can manage API keys in your Gifty dashboard under Developer settings.',
                    'gifty-woocommerce'
                ),
                'default' => ''
            ],
            'gifty_accept_gift_cards' => [
                'title' => __( 'Accept gift cards', 'gifty-woocommerce' ),
                'label' => __( 'Customers can pay with a gift card', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Turn this off to stop accepting gift cards. Gift cards on existing orders are still charged and can be refunded, which does not happen when you deactivate the plugin.',
                    'gifty-woocommerce'
                ),
                'default' => 'yes'
            ],
            'gifty_gc_field_in_cart' => [
                'title' => __( 'Gift card field in cart', 'gifty-woocommerce' ),
                'label' => __( 'Show gift card field on the cart page', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Display the gift card input field on the cart page.',
                    'gifty-woocommerce'
                ),
                'default' => 'yes'
            ],
            'gifty_gc_field_in_checkout' => [
                'title' => __( 'Gift card field in checkout', 'gifty-woocommerce' ),
                'label' => __( 'Show gift card field on the checkout page', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Display the gift card input field on the checkout page.',
                    'gifty-woocommerce'
                ),
                'default' => 'yes'
            ],
            'gifty_gc_apply_through_coupon_field' => [
                'title' => __( 'Gift card through the coupon field', 'gifty-woocommerce' ),
                'label' => __( 'Allow customers to apply a gift card through the coupon field', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Also accept Gifty gift card codes in WooCommerce\'s coupon field.',
                    'gifty-woocommerce'
                ),
                'default' => 'no'
            ],
            'gifty_wc_analytics_integration' => [
                'title' => __( 'WooCommerce Analytics', 'gifty-woocommerce' ),
                'label' => __( 'Enable calculation corrections', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Apply corrections on WooCommerce Analytics data for correct tax and revenue reporting.',
                    'gifty-woocommerce'
                ),
                'default' => 'yes'
            ],
            'gifty_wc_compatibility_fixes' => [
                'title' => __( 'Compatibility fixes', 'gifty-woocommerce' ),
                'label' => __( 'Enable compatibility fixes with other plugins', 'gifty-woocommerce' ),
                'type' => 'checkbox',
                'description' => __(
                    'Enable fixes and improvements to work better with other WordPress plugins.',
                    'gifty-woocommerce'
                ),
                'default' => 'yes'
            ],
        ];
    }

    /**
     * Validate the API key against Gifty on settings save (a valid 2xx response also clears any 401 admin notice).
     *
     * @param string $key
     * @param string $value
     *
     * @return string
     */
    public function validate_gifty_api_key_field( string $key, string $value ): string
    {
        $value = trim( $value );

        try {
            if ( ! ( new GiftyApi( $value ) )->is_key_valid() ) {
                WC_Admin_Settings::add_error( __( 'The API key is invalid.', 'gifty-woocommerce' ) );
            }
        } catch ( \Throwable ) {
            WC_Admin_Settings::add_error( __( 'The API key is saved, but we could not check it because Gifty is not available right now. Save the settings again later to check the key.', 'gifty-woocommerce' ) );
        }

        return $value;
    }
}
