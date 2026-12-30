<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * The answer of Payment to whether an order can continue, before WooCommerce changes the status.
 */
final class PaymentDecision {
    // Reference to the caller's WC_Order instance (captured via filter_valid_statuses) so holds update the same object.
    public ?WC_Order $caller = null;

    private function __construct( public readonly bool $is_blocked, public readonly ?PaymentHold $hold = null ) {
    }

    public static function proceed(): self {
        return new self( false );
    }

    /**
     * Block payment completion, optionally putting the order on hold (null hold when silently ignoring a duplicate webhook).
     */
    public static function block( ?PaymentHold $hold = null ): self {
        return new self( true, $hold );
    }
}
