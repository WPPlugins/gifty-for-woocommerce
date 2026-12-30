<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Contract for incremental, resumable plugin data migrations.
 *
 * Register new migrations in Migrator::MIGRATIONS in sequential version order.
 */
interface MigrationInterface {
    /**
     * Process a single batch starting from $position.
     *
     * Implementations must be idempotent: if a batch fails or times out mid-way,
     * Migrator retries the same $position on a later run.
     *
     * @param int $position Cursor from the previous batch, or 0 for the first batch.
     *
     * @return int|null Cursor for the next batch, or null when the migration is complete.
     * @throws \Throwable On read/write errors; Migrator logs the failure and schedules a retry.
     */
    public function migrate( int $position ): ?int;
}
