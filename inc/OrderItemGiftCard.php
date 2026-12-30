<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use WC_Order;
use WC_Order_Item;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Virtual, in-memory `WC_Order_Item` representing a Gifty gift card on an order, compatible with
 * integrations built for the WooCommerce Gift Cards plugin.
 *
 * Intentionally has no WooCommerce data store and is never persisted; source of truth is OrderLedger.
 */
class OrderItemGiftCard extends WC_Order_Item {

    protected $extra_data = [
        'giftcard_id' => 0,
        'code' => '',
        'amount' => 0,
    ];

    /**
     * Skips parent::__construct() intentionally so WooCommerce does not attempt to load a data store for `gift_card`.
     */
    public function __construct( SessionGiftCard $gift_card, WC_Order $order ) {
        $this->data = array_merge( $this->data, $this->extra_data, [
            'order_id' => $order->get_id(),
            // Customer-facing label (e.g. shown on Mollie checkout screens).
            'name' => __( 'Gift Card', 'gifty-woocommerce' ) . ' ' . $gift_card->get_masked_code(),
            // Compact masked code without formatting spaces/dashes for API consumers.
            'code' => str_replace( [ ' ', '-' ], '', $gift_card->get_masked_code() ),
            'amount' => $gift_card->get_amount_used(),
        ] );
        $this->default_data = $this->data;
        $this->set_object_read( true );
    }

    public function get_type(): string {
        return 'gift_card';
    }

    /**
     * Masked code without separators (e.g. `XXXXXXXXXXXXABCD`); raw codes are never persisted on orders.
     */
    public function get_code( $context = 'view' ): string {
        return $this->get_prop( 'code', $context );
    }

    public function get_amount( $context = 'view' ): float {
        return (float) $this->get_prop( 'amount', $context );
    }

    /**
     * Always returns 0: WooCommerce Gift Cards expects an integer ID, while Gifty uses string IDs (`gc_...`).
     */
    public function get_giftcard_id( $context = 'view' ): int {
        return (int) $this->get_prop( 'giftcard_id', $context );
    }
}
