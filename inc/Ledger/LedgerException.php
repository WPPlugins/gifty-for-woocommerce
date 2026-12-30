<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Thrown when a ledger database query fails, distinguishing DB errors from orders that have no gift cards.
 */
class LedgerException extends \RuntimeException {
}
