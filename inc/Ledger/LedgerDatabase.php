<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Base repository for the plugin's InnoDB ledger tables (`{$wpdb->prefix}gifty_*`).
 *
 * Wraps `$wpdb` so query failures always throw LedgerException instead of failing silently,
 * stores all timestamps in UTC, and provides compare-and-swap updates for concurrent order flows.
 * Table and column names are always internal constants; all runtime values are prepared.
 */
abstract class LedgerDatabase {
    public static function get_table( string $name ): string {
        global $wpdb;

        return $wpdb->prefix . 'gifty_' . $name;
    }

    /**
     * Format a Unix timestamp as a UTC DATETIME string for ledger columns.
     */
    public static function format_time( ?int $timestamp ): ?string {
        return $timestamp === null ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
    }

    public static function parse_time( ?string $time ): ?int {
        return $time === null ? null : (int) strtotime( $time . ' UTC' );
    }

    /**
     * @return array<array<string, string|null>>
     * @throws LedgerException
     */
    protected function get_rows( string $query, mixed ...$values ): array {
        global $wpdb;

        $rows = $wpdb->get_results( $this->prepare( $query, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB
        $this->check();

        return $rows ?? [];
    }

    /**
     * @throws LedgerException
     */
    protected function get_value( string $query, mixed ...$values ): ?string {
        global $wpdb;

        $value = $wpdb->get_var( $this->prepare( $query, $values ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB
        $this->check();

        return $value === null ? null : (string) $value;
    }

    /**
     * @return int The number of rows that changed
     * @throws LedgerException
     */
    protected function execute( string $query, mixed ...$values ): int {
        global $wpdb;

        $result = $wpdb->query( $this->prepare( $query, $values ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB
        $this->check( $result === false );

        return (int) $result;
    }

    /**
     * @return int The ID of the new row
     * @throws LedgerException
     */
    protected function insert( string $table, array $data ): int {
        global $wpdb;

        $now = self::format_time( time() );
        $result = $wpdb->insert( self::get_table( $table ), $data + [ 'created_at' => $now, 'updated_at' => $now ] ); // phpcs:ignore WordPress.DB
        $this->check( $result === false );

        return (int) $wpdb->insert_id;
    }

    /**
     * Conditionally update rows matching all `$expected` column predicates (optimistic concurrency).
     *
     * Callers inspect the returned count: `0` means another request modified the row first.
     *
     * @param string               $table    Unprefixed ledger table name.
     * @param array<string, mixed> $data     Columns and values to write (`updated_at` is added automatically).
     * @param array<string, mixed> $expected Predicates (`column => value`, `null` for IS NULL, or array for IN).
     *
     * @return int Number of rows that matched `$expected`.
     * @throws LedgerException
     */
    protected function update( string $table, array $data, array $expected ): int {
        $this->check_lengths( $table, $data );
        $data['updated_at'] = self::format_time( time() );
        $values = [];
        $assignments = [];

        foreach ( $data as $column => $value ) {
            $assignments[] = $column . ' = ' . $this->get_placeholder( $value, $values );
        }

        $expected_values = [];
        $where = ' WHERE ' . implode( ' AND ', $this->get_conditions( $expected, $expected_values ) );

        $changed = $this->execute(
            'UPDATE ' . self::get_table( $table ) . ' SET ' . implode( ', ', $assignments ) . $where,
            ...$values,
            ...$expected_values
        );

        // MySQL ROW_COUNT() returns 0 when all assigned values already equal the stored values (e.g. two identical
        // updates within the same second). If the update moves an expected column to a new value, 0 unambiguously
        // means no row matched; otherwise verify with COUNT(*) whether the row still satisfies $expected.
        foreach ( array_intersect_key( $data, $expected ) as $column => $value ) {
            if ( ! in_array( $value, (array) $expected[ $column ], true ) ) {
                return $changed;
            }
        }

        return $changed > 0
            ? $changed
            : (int) $this->get_value( 'SELECT COUNT(*) FROM ' . self::get_table( $table ) . $where, ...$expected_values );
    }

    /**
     * Execute a callback atomically inside an InnoDB transaction, rolling back on any Throwable.
     *
     * @throws \Throwable
     */
    protected function transaction( callable $callback ): mixed {
        $this->execute( 'START TRANSACTION' );

        try {
            $result = $callback();
            $this->execute( 'COMMIT' );

            return $result;
        } catch ( \Throwable $e ) {
            global $wpdb;

            $wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB

            throw $e;
        }
    }

    /**
     * Refuse values that don't fit in their column, as $wpdb->insert() does.
     *
     * WordPress turns the strict mode of MySQL off, so an UPDATE would cut off a transaction ID without an error.
     *
     * @throws LedgerException
     */
    private function check_lengths( string $table, array $data ): void {
        global $wpdb;

        foreach ( array_filter( $data, 'is_string' ) as $column => $value ) {
            $limit = $wpdb->get_col_length( self::get_table( $table ), $column );

            // Only text columns have a limit: varchar in characters, text in bytes.
            if ( is_array( $limit ) && ( $limit['type'] === 'byte' ? strlen( $value ) : mb_strlen( $value ) ) > $limit['length'] ) {
                throw new LedgerException( "The value for {$column} is too long" ); // phpcs:ignore WordPress.Security.EscapeOutput
            }
        }
    }

    /**
     * @return string[]
     */
    private function get_conditions( array $expected, array &$values ): array {
        $conditions = [];

        foreach ( $expected as $column => $value ) {
            if ( $value === null ) {
                $conditions[] = $column . ' IS NULL';
            } elseif ( is_array( $value ) ) {
                $placeholders = array_map( function ( mixed $item ) use ( &$values ): string {
                    return $this->get_placeholder( $item, $values );
                }, $value );
                $conditions[] = $column . ' IN (' . implode( ', ', $placeholders ) . ')';
            } else {
                $conditions[] = $column . ' = ' . $this->get_placeholder( $value, $values );
            }
        }

        return $conditions;
    }

    private function get_placeholder( mixed $value, array &$values ): string {
        // $wpdb->prepare() converts null to an empty string, so emit literal NULL instead.
        if ( $value === null ) {
            return 'NULL';
        }

        $values[] = is_bool( $value ) ? (int) $value : $value;

        return is_int( $value ) || is_bool( $value ) ? '%d' : '%s';
    }

    private function prepare( string $query, array $values ): string {
        global $wpdb;

        // Clear any leftover error from unrelated queries before running ours.
        $wpdb->last_error = '';

        return $values === [] ? $query : $wpdb->prepare( $query, ...$values ); // phpcs:ignore WordPress.DB
    }

    private function check( bool $has_failed = false ): void {
        global $wpdb;

        if ( $has_failed || $wpdb->last_error !== '' ) {
            throw new LedgerException( 'Gift card database error: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
        }
    }
}
