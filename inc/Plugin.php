<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Admin\OrderActions;
use Gifty\WooCommerce\Admin\OrderSearch;
use Gifty\WooCommerce\Admin\PaymentNotices;
use Gifty\WooCommerce\Admin\WC_Gifty_Analytics;
use Gifty\WooCommerce\Admin\WC_Gifty_Refunds;
use Gifty\WooCommerce\Compatibility\CompatibilityRegister;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Ledger\RefundLedger;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\Provider\GiftyApi;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Composition root that wires up the plugin's modules and registers their WordPress/WooCommerce hooks.
 *
 * Kept separate from WC_Integration_Gifty so the settings screen remains reachable even if startup fails,
 * and split into shop vs. wp-admin hook groups so front-end visitors do not load admin-only modules.
 */
final class Plugin {
    private WC_Integration_Gifty $settings;
    private OrderLedger $ledger;
    private RefundLedger $refund_ledger;
    private Payment $payment;
    private RefundProcessor $refund_processor;

    public function __construct( WC_Integration_Gifty $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register shop hooks and (when in wp-admin / admin-ajax / admin-post) admin hooks atomically.
     *
     * @return bool False if either hook group failed and was rolled back.
     */
    public function start(): bool {
        // Load admin modules only when is_admin() is true (which includes admin-ajax.php and admin-post.php).
        return Hooks::run_or_remove( [ $this, 'add_shop_hooks' ] ) &&
               ( ! is_admin() || Hooks::run_or_remove( [ $this, 'add_admin_hooks' ] ) );
    }

    public function add_shop_hooks(): void {
        $api = new GiftyApi( (string) $this->settings->get_option( 'gifty_api_key' ) );
        $is_accepting_gift_cards = $this->is_enabled( 'gifty_accept_gift_cards' );

        // Block new gift card applications while keeping existing orders' capture, refund, and background hooks active.
        if ( ! $is_accepting_gift_cards ) {
            Hooks::add_filter( 'gifty_wc_gift_cards_supported', '__return_false', PHP_INT_MAX );
        }

        new Migrator( $api );

        // Core order gift card lifecycle: checkout -> reservation -> payment capture -> refunds & background tasks.
        $this->ledger = new OrderLedger();
        $this->refund_ledger = new RefundLedger( $this->ledger );
        $reservation = new Reservation( $api, $this->ledger );
        $checkout = new Checkout( $this->ledger, $reservation, $api );
        new CheckoutHooks( $checkout );
        $this->payment = new Payment( $this->ledger, $this->refund_ledger, $reservation );
        new PaymentHooks( $this->payment );
        $this->refund_processor = new RefundProcessor( $api, $this->ledger, $this->refund_ledger, $reservation );
        new OrderTasks( $this->ledger, $this->refund_ledger, $reservation, $this->payment, $this->refund_processor );
        new RefundHooks( $this->refund_ledger );

        $gift_card_applier = new GiftCardApplier( $api, $this->ledger, $is_accepting_gift_cards );

        if ( $is_accepting_gift_cards && $this->is_enabled( 'gifty_wc_compatibility_fixes' ) ) {
            new CompatibilityRegister( $gift_card_applier );
        }

        // Front-end cart/order rendering and third-party order items/REST exposure.
        $has_api_key = (bool) $this->settings->get_option( 'gifty_api_key' );
        new WC_Gifty_Cart(
            $gift_card_applier,
            $checkout,
            $has_api_key && $this->is_enabled( 'gifty_gc_field_in_cart' ),
            $has_api_key && $this->is_enabled( 'gifty_gc_field_in_checkout' ),
            $has_api_key && $this->is_enabled( 'gifty_gc_apply_through_coupon_field' ),
        );
        new WC_Gifty_Order( $this->ledger );
        new OrderItems();

        // Registered with shop hooks because WooCommerce updates Analytics stats in background jobs outside wp-admin.
        new WC_Gifty_Analytics( $this->is_enabled( 'gifty_wc_analytics_integration' ), $this->refund_ledger );
    }

    public function add_admin_hooks(): void {
        new WC_Gifty_Refunds( $this->ledger, $this->refund_ledger, $this->refund_processor );
        new OrderActions( $this->refund_ledger, $this->payment, $this->refund_processor );
        new PaymentNotices( $this->ledger, $this->refund_ledger, $this->payment );
        new OrderSearch( $this->refund_ledger );
    }

    private function is_enabled( string $option ): bool {
        return $this->settings->get_option( $option ) === 'yes';
    }
}
