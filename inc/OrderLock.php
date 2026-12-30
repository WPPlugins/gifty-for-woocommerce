<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Per-order database lock used to serialize concurrent requests, see DatabaseLock.
 *
 * Re-acquiring a lock already held by the current request is a no-op; acquiring a lock for a different order
 * releases earlier locks first.
 */
final class OrderLock {
    const TIMEOUT = 10;

    // Separate lock scope for Gifty API mutations (reserve, release, refund) so payments never block on them.
    const SCOPE_PROVIDER = 'provider';

    // Locks currently held by this PHP process, keyed by full MySQL lock name.
    private static array $locks = [];

    /**
     * Execute a callback while holding the order lock (preserving the lock if it was already held on entry).
     *
     * @throws LockLostException If another request holds the lock past `$timeout`.
     */
    public static function run( int $order_id, callable $callback, string $scope = '', int $timeout = self::TIMEOUT ): mixed {
        $is_locked_before = self::is_locked( $order_id, $scope );

        if ( ! self::acquire( $order_id, $scope, $timeout ) ) {
            throw new LockLostException( __( 'This order is currently being updated. Wait a moment and try again.', 'gifty-woocommerce' ) );
        }

        try {
            return $callback();
        } finally {
            if ( ! $is_locked_before ) {
                self::release( $order_id, $scope );
            }
        }
    }

    /**
     * @return bool False when another request has the lock, and does not release it in time
     */
    public static function acquire( int $order_id, string $scope = '', int $timeout = self::TIMEOUT ): bool {
        if ( self::is_locked( $order_id, $scope ) ) {
            return true;
        }

        foreach ( self::$locks as $lock ) {
            if ( $lock['order_id'] !== $order_id ) {
                self::release( $lock['order_id'], $lock['scope'] );
            }
        }

        $name = self::get_name( $order_id, $scope );

        if ( ! DatabaseLock::acquire( $name, $timeout ) ) {
            return false;
        }

        self::$locks[ $name ] = [ 'order_id' => $order_id, 'scope' => $scope ];

        return true;
    }

    public static function release( int $order_id, string $scope = '' ): void {
        $name = self::get_name( $order_id, $scope );

        if ( isset( self::$locks[ $name ] ) ) {
            unset( self::$locks[ $name ] );
            DatabaseLock::release( $name );
        }
    }

    public static function release_all(): void {
        foreach ( self::$locks as $lock ) {
            self::release( $lock['order_id'], $lock['scope'] );
        }
    }

    /**
     * Whether this request asked for the lock, and did not release it
     */
    public static function is_locked( int $order_id, string $scope = '' ): bool {
        return isset( self::$locks[ self::get_name( $order_id, $scope ) ] );
    }

    /**
     * Whether the database still knows this request as the owner of the lock
     */
    public static function is_held( int $order_id, string $scope = '' ): bool {
        $name = self::get_name( $order_id, $scope );

        if ( isset( self::$locks[ $name ] ) && ! DatabaseLock::is_held( $name ) ) {
            unset( self::$locks[ $name ] );
        }

        return isset( self::$locks[ $name ] );
    }

    public static function get_name( int $order_id, string $scope = '' ): string {
        return DatabaseLock::get_name( 'order_' . $order_id . ( $scope === '' ? '' : '_' . $scope ) );
    }
}
