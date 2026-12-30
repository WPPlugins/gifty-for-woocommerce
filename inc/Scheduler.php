<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use ActionScheduler_Store;
use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Migration\Migrator;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Thin wrapper around Action Scheduler for per-order background actions and the fallback ledger sweep.
 *
 * Scheduled actions are wake-up triggers only; the actual work and due timestamps live in the ledger tables,
 * so lost actions are always picked up by the recurring sweep.
 */
final class Scheduler {
    const ORDER_HOOK = 'gifty_wc_process_order';
    const SWEEP_HOOK = 'gifty_wc_ledger_sweep';
    const GROUP = 'gifty-woocommerce';

    const SWEEP_INTERVAL = 15 * MINUTE_IN_SECONDS;

    // Backoff schedule for transient network/API errors (total span ~17 hours across 6 retries).
    const RETRY_DELAYS = [
        MINUTE_IN_SECONDS,
        5 * MINUTE_IN_SECONDS,
        15 * MINUTE_IN_SECONDS,
        HOUR_IN_SECONDS,
        4 * HOUR_IN_SECONDS,
        12 * HOUR_IN_SECONDS,
    ];

    // Slower backoff for auth/configuration errors (401/403), giving the shop time to update settings (~6.5 days).
    const SLOW_RETRY_DELAYS = [
        15 * MINUTE_IN_SECONDS,
        HOUR_IN_SECONDS,
        4 * HOUR_IN_SECONDS,
        12 * HOUR_IN_SECONDS,
        DAY_IN_SECONDS,
        DAY_IN_SECONDS,
        2 * DAY_IN_SECONDS,
        2 * DAY_IN_SECONDS,
    ];

    /**
     * Compute the next retry timestamp using the backoff schedule, honoring any Gifty Retry-After header (capped at 24h).
     *
     * @param int      $retry_count Number of failed attempts so far.
     * @param bool     $is_slow     Use SLOW_RETRY_DELAYS (for 401/403 configuration issues).
     * @param int|null $retry_after Optional Retry-After delay in seconds.
     *
     * @return int|null Unix timestamp for the next retry, or null once retries are exhausted.
     */
    public static function get_retry_time( int $retry_count, bool $is_slow = false, ?int $retry_after = null ): ?int {
        $delay = ( $is_slow ? self::SLOW_RETRY_DELAYS : self::RETRY_DELAYS )[ $retry_count ] ?? null;

        return $delay === null ? null : time() + max( $delay, min( $retry_after ?? 0, DAY_IN_SECONDS ) );
    }

    /**
     * Ensure at most one pending Action Scheduler job exists for an order, scheduled no later than `$timestamp`.
     */
    public static function plan_order( int $order_id, ?int $timestamp ): void {
        if ( $timestamp === null || ! function_exists( 'as_schedule_single_action' ) ) {
            return;
        }

        $planned = as_get_scheduled_actions( [
            'hook' => self::ORDER_HOOK,
            'args' => [ $order_id ],
            'group' => self::GROUP,
            'status' => ActionScheduler_Store::STATUS_PENDING,
            'orderby' => 'date',
            'per_page' => 1,
        ] );

        $planned_at = $planned === [] ? null : reset( $planned )->get_schedule()->get_date()?->getTimestamp();

        if ( $planned_at !== null && $planned_at <= $timestamp ) {
            return;
        }

        if ( $planned_at !== null ) {
            as_unschedule_all_actions( self::ORDER_HOOK, [ $order_id ], self::GROUP );
        }

        as_schedule_single_action( $timestamp, self::ORDER_HOOK, [ $order_id ], self::GROUP );
    }

    /**
     * Register the recurring fallback sweep action if it is not already scheduled.
     */
    public static function ensure_background_work(): void {
        if ( ! function_exists( 'as_has_scheduled_action' ) || ! Migrator::is_ledger_ready() ) {
            return;
        }

        if ( ! as_has_scheduled_action( self::SWEEP_HOOK, [], self::GROUP ) ) {
            as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::SWEEP_INTERVAL, self::SWEEP_HOOK, [], self::GROUP );
        }
    }

    /**
     * Unschedule all pending Gifty actions on plugin deactivation; ledger rows remain intact, see resume().
     */
    public static function pause(): void {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::ORDER_HOOK );
            as_unschedule_all_actions( self::SWEEP_HOOK );
            as_unschedule_all_actions( Migrator::HOOK );
        }
    }

    /**
     * Reactivation recovery: schedule all open gift card reservations for immediate sweep inspection so orders
     * that were paid or cancelled while the plugin was deactivated are captured or released (see Payment::charge_paid_order()).
     *
     * @throws LedgerException
     */
    public static function resume(): void {
        if ( Migrator::is_ledger_ready() ) {
            ( new OrderLedger() )->plan_reserved_gift_cards();
        }
    }
}
