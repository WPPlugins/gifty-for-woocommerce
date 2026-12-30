<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * MySQL advisory lock (`GET_LOCK` / `RELEASE_LOCK`), which only one request can have at a time.
 *
 * MySQL releases it when the connection ends, so an interrupted request never leaves a lock behind.
 */
final class DatabaseLock {
    // Whether the database has these locks, or null when that did not matter yet in this request.
    private static ?bool $is_supported = null;

    /**
     * Build a MySQL-server-unique lock name (<= 64 chars), scoped by database name, table prefix and blog ID.
     */
    public static function get_name( string $name ): string {
        global $wpdb;

        return sprintf( 'gifty_%s_%d_%s', substr( md5( DB_NAME . $wpdb->base_prefix ), 0, 8 ), get_current_blog_id(), $name );
    }

    /**
     * @param string $name    From get_name()
     * @param int    $timeout The seconds to wait for another request
     *
     * @return bool False when another request has the lock, or when the database did not answer
     */
    public static function acquire( string $name, int $timeout ): bool {
        $result = self::get_value( 'SELECT GET_LOCK( %s, %d )', $name, $timeout );

        return $result === '1' || ( $result === null && ! self::is_supported() );
    }

    public static function release( string $name ): void {
        self::get_value( 'SELECT RELEASE_LOCK( %s )', $name );
    }

    /**
     * Verify with MySQL that this connection still owns the lock (detects silent reconnects during slow API calls).
     */
    public static function is_held( string $name ): bool {
        return self::get_value( 'SELECT IS_USED_LOCK( %s ) = CONNECTION_ID()', $name ) === '1' || ! self::is_supported();
    }

    /**
     * Some database clusters refuse these locks, and the plugin works without them there. MySQL gives the same answer (NULL) when
     * something goes wrong with one lock, for example a deadlock. A lock that nobody else uses tells the difference.
     */
    private static function is_supported(): bool {
        if ( self::$is_supported === null ) {
            $name = self::get_name( 'test' );
            self::$is_supported = self::get_value( 'SELECT GET_LOCK( %s, 0 )', $name ) !== null;
            self::release( $name );
        }

        return self::$is_supported;
    }

    private static function get_value( string $query, mixed ...$values ): ?string {
        global $wpdb;

        return $wpdb->get_var( $wpdb->prepare( $query, ...$values ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB
    }
}
