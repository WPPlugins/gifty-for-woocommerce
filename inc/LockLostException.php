<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Thrown when an order lock could not be acquired in time or was lost (e.g. after a MySQL reconnect).
 */
final class LockLostException extends \RuntimeException {
}
