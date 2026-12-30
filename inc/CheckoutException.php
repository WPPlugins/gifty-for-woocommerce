<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Exception carrying a customer-facing message that aborts checkout without re-wrapping.
 */
class CheckoutException extends \Exception {
    public function __construct( string $message, public readonly string $error_code = 'error' ) {
        parent::__construct( $message );
    }
}
