<?php

// No strict_types here: WordPress also passes the arguments of a hook without it, and other plugins can use other types.

namespace Gifty\WooCommerce;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Central WordPress/WooCommerce hook registrar with error isolation.
 *
 * Every plugin callback runs through guard() so an unexpected error is logged and fails open for
 * shoppers who are not using gift cards. Hooks that protect gift card balances pass an `$on_error`
 * handler to fail closed only when a gift card is actually involved.
 */
final class Hooks {
    // Hooks registered during an active run_or_remove() call, used to roll back all of them on failure.
    private static ?array $added = null;

    // Deduplicates identical log messages within a single request (e.g. repeated errors in order list loops).
    private static array $logged = [];

    /**
     * Register a guarded WordPress action.
     *
     * @param callable|null $on_error Optional fail-closed handler: `fn( \Throwable $e, mixed ...$args ): mixed`.
     */
    public static function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1, ?callable $on_error = null ): void {
        self::add_filter( $hook, $callback, $priority, $accepted_args, $on_error );
    }

    /**
     * Register a guarded WordPress filter.
     *
     * @param callable|null $on_error Optional fail-closed handler: `fn( \Throwable $e, mixed ...$args ): mixed`.
     */
    public static function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1, ?callable $on_error = null ): void {
        $guard = self::guard( $callback, $on_error );

        if ( self::$added !== null ) {
            self::$added[] = [ $hook, $guard, $priority ];
        }

        add_filter( $hook, $guard, $priority, $accepted_args );
    }

    /**
     * Wrap a callback so unexpected Throwables are logged instead of crashing the host request.
     *
     * Customer-facing CheckoutException and RouteException instances are rethrown for WooCommerce to display.
     * For any other Throwable, returns the original first argument (pass-through filter behavior) unless
     * `$on_error` is provided.
     *
     * @param callable|null $on_error Optional handler: `fn( \Throwable $e, mixed ...$args ): mixed`.
     */
    public static function guard( callable $callback, ?callable $on_error = null ): \Closure {
        return static function ( ...$args ) use ( $callback, $on_error ) {
            try {
                return $callback( ...$args );
            } catch ( CheckoutException | RouteException $e ) {
                // Intentionally propagate customer-facing checkout errors to WooCommerce.
                throw $e;
            } catch ( \Throwable $e ) {
                self::log( $e );

                return $on_error === null ? ( $args[0] ?? null ) : $on_error( $e, ...$args );
            }
        };
    }

    /**
     * Atomically register a group of hooks: if `$callback` throws, every hook registered during the call is removed
     * so the plugin is never left half-initialized (e.g. lowering order totals without charging gift cards).
     *
     * @return bool True if registration succeeded, false if rolled back after an error.
     */
    public static function run_or_remove( callable $callback ): bool {
        self::$added = [];

        try {
            $callback();

            return true;
        } catch ( \Throwable $e ) {
            self::log( $e );

            foreach ( self::$added as [ $hook, $guard, $priority ] ) {
                remove_filter( $hook, $guard, $priority );
            }

            return false;
        } finally {
            self::$added = null;
        }
    }

    private static function log( \Throwable $e ): void {
        $message = sprintf( 'Unexpected error: %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() );

        if ( isset( self::$logged[ $message ] ) ) {
            return;
        }

        self::$logged[ $message ] = true;

        try {
            wc_get_logger()->error( $message, [ 'source' => 'gifty' ] );
        } catch ( \Throwable ) {
            // WooCommerce is not loaded yet, or its log does not work
            error_log( 'Gifty for WooCommerce: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
        }
    }
}
