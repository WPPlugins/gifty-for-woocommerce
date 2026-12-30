<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

use Gifty\WooCommerce\DatabaseLock;
use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\OrderNotes;
use Gifty\WooCommerce\Provider\GiftyApi;
use Gifty\WooCommerce\Scheduler;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Runs sequential, resumable data migrations in the background via Action Scheduler.
 *
 * Tracks the last completed migration in VERSION_OPTION (autoloaded) and the in-progress batch cursor in
 * POSITION_OPTION. Callers can check is_ledger_ready() to verify that the ledger tables are installed and populated.
 */
final class Migrator {
    const HOOK = 'gifty_wc_execute_plugin_migration';

    // Autoloaded option storing the highest completed migration number.
    const VERSION_OPTION = 'gifty_db_version';

    // Non-autoloaded cursor for the currently running migration (deleted when it finishes).
    const POSITION_OPTION = 'gifty_migration_position';

    // Exists as long as the last attempt failed, for the notice in wp-admin.
    const FAILED_OPTION = 'gifty_migration_failed';

    const MIGRATIONS = [
        1 => Migration_1::class,
        2 => Migration_2::class,
        3 => Migration_3::class,
        4 => Migration_4::class,
    ];

    // Minimum schema version required for ledger-backed features (Migration_3 installs and populates the tables).
    const LEDGER_VERSION = 3;

    const RETRY_DELAY = 10 * MINUTE_IN_SECONDS;

    // Soft per-run budget (seconds) leaving headroom under Action Scheduler's 30-second default timeout.
    const TIME_LIMIT = 15;

    private static bool $is_running = false;

    private GiftyApi $api;

    public function __construct( GiftyApi $api ) {
        $this->api = $api;

        // Priority 20 ensures Action Scheduler is initialized before checking for pending migrations.
        Hooks::add_action( 'init', [ $this, 'schedule' ], 20 );

        // Accept 0 arguments so any queued actions from pre-2.2.0 releases remain compatible.
        Hooks::add_action( self::HOOK, [ $this, 'run' ], 10, 0 );
    }

    /**
     * Whether the ledger tables exist and all historical orders have been imported.
     */
    public static function is_ledger_ready(): bool {
        return self::get_version() >= self::LEDGER_VERSION;
    }

    /**
     * Whether a migration batch is currently executing in this PHP request.
     */
    public static function is_running(): bool {
        return self::$is_running;
    }

    public static function is_failing(): bool {
        return get_option( self::FAILED_OPTION ) !== false;
    }

    /**
     * Migrate the orders of one batch. One order that can't be migrated must not stop the migration, because no gift card can be used
     * until that is finished. It is tried once more after the others, because the database can have failed for a moment.
     *
     * @param int[]    $order_ids
     * @param callable $migrate   Called with the ID of an order. It can be called again after an exception.
     */
    public static function migrate_orders( array $order_ids, callable $migrate ): void {
        $failed_order_ids = [];

        foreach ( $order_ids as $order_id ) {
            try {
                $migrate( $order_id );
            } catch ( \Throwable ) {
                $failed_order_ids[] = $order_id;
            }
        }

        foreach ( $failed_order_ids as $order_id ) {
            try {
                $migrate( $order_id );
            } catch ( \Throwable $e ) {
                self::report_skipped_order( $order_id, $e );
            }
        }
    }

    /**
     * Tell the shop about an order that has to be checked by hand
     */
    public static function report_skipped_order( int $order_id, \Throwable $e ): void {
        wc_get_logger()->error(
            sprintf( 'The gift cards of order %d could not be migrated: %s', $order_id, $e->getMessage() ), [ 'source' => 'gifty' ]
        );
        OrderNotes::add( $order_id, __( 'The gift cards on this order could not be migrated to the new plugin version. Please check this order in Gifty before you complete it.', 'gifty-woocommerce' ) );
    }

    /**
     * Enqueue the background migration runner when pending migrations remain.
     * Uses the autoloaded version option so this adds zero DB queries once up-to-date.
     */
    public function schedule(): void {
        if ( self::has_next() ) {
            // Unique async action at priority 0 so migrations run ahead of queued order tasks.
            as_enqueue_async_action( self::HOOK, [], Scheduler::GROUP, true, 0 );
        }
    }

    /**
     * Execute migration batches within TIME_LIMIT, chaining another async action if more work remains.
     * Failures are logged and retried after RETRY_DELAY from the last persisted cursor.
     */
    public function run(): void {
        $lock = DatabaseLock::get_name( 'migration' );

        // Another process is migrating the orders already, and plans the next part itself
        if ( ! DatabaseLock::acquire( $lock, 0 ) ) {
            return;
        }

        $end = time() + self::TIME_LIMIT;

        try {
            while ( self::has_next() && time() < $end ) {
                $this->run_next_part();
            }

            delete_option( self::FAILED_OPTION );
        } catch ( \Throwable $e ) {
            wc_get_logger()->critical(
                sprintf( 'Migration %d failed: %s', self::get_version() + 1, $e->getMessage() ), [ 'source' => 'gifty' ]
            );
            update_option( self::FAILED_OPTION, 1, false );
        } finally {
            // Before the next part is planned, because that can start right away
            DatabaseLock::release( $lock );
        }

        if ( self::is_failing() ) {
            as_schedule_single_action( time() + self::RETRY_DELAY, self::HOOK, [], Scheduler::GROUP );
        } elseif ( self::has_next() ) {
            as_enqueue_async_action( self::HOOK, [], Scheduler::GROUP, false, 0 );
        }
    }

    private function run_next_part(): void {
        $version = self::get_version() + 1;
        $migration = new ( self::MIGRATIONS[ $version ] )( $this->api );
        self::$is_running = true;

        try {
            $position = $migration->migrate( (int) get_option( self::POSITION_OPTION, 0 ) );
        } finally {
            self::$is_running = false;
        }

        if ( $position === null ) {
            // Clear the cursor before advancing the version so the next migration always starts at 0.
            delete_option( self::POSITION_OPTION );
            update_option( self::VERSION_OPTION, $version, true );
        } else {
            update_option( self::POSITION_OPTION, $position, false );
        }
    }

    private static function has_next(): bool {
        return isset( self::MIGRATIONS[ self::get_version() + 1 ] );
    }

    private static function get_version(): int {
        return (int) get_option( self::VERSION_OPTION, 0 );
    }
}
