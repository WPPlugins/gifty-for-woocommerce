<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

use Gifty\WooCommerce\Ledger\LegacyImporter;
use Gifty\WooCommerce\Ledger\OrderLedgerSchema;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Installs the 2.2.0 ledger tables and imports historical `_gifty_applied_gift_cards` order/refund meta
 * in resumable batches via LegacyImporter.
 */
class Migration_3 implements MigrationInterface {
    public function migrate( int $position ): ?int {
        if ( $position === 0 ) {
            ( new OrderLedgerSchema() )->install();
        }

        return ( new LegacyImporter() )->import_batch( $position );
    }
}
