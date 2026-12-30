<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Installs and verifies the four InnoDB ledger tables used for gift card order and refund tracking.
 */
final class OrderLedgerSchema extends LedgerDatabase {
    const TABLES = [ 'order_attempts', 'order_gift_cards', 'refund_operations', 'gift_card_refunds' ];

    /**
     * @throws LedgerException
     */
    public function install(): void {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( $this->get_schema() );
        $this->verify();
    }

    /**
     * Explicitly verify columns, indexes, and InnoDB engine after install because dbDelta() fails silently.
     *
     * @throws LedgerException
     */
    public function verify(): void {
        foreach ( $this->get_definitions() as $name => $definition ) {
            $table = self::get_table( $name );
            $columns = array_column( $this->get_rows( "SHOW COLUMNS FROM {$table}" ), 'Field' );
            $keys = array_unique( array_column( $this->get_rows( "SHOW INDEX FROM {$table}" ), 'Key_name' ) );
            $status = $this->get_rows( 'SHOW TABLE STATUS WHERE Name = %s', $table )[0] ?? [];

            // A column starts with its name in lower case, a key with KEY, UNIQUE KEY or PRIMARY KEY.
            preg_match_all( '/^\s*([a-z_]+) /m', $definition, $expected_columns );
            preg_match_all( '/^\s*(?:UNIQUE )?KEY ([a-z_]+)/m', $definition, $expected_keys );

            $missing = [
                ...array_diff( $expected_columns[1], $columns ),
                ...array_diff( [ 'PRIMARY', ...$expected_keys[1] ], $keys ),
            ];

            if ( $missing !== [] ) {
                throw new LedgerException( sprintf( 'Table %s has no %s', $table, implode( ', ', $missing ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
            }

            // InnoDB is required for atomic multi-table transactions (prepare_attempt, create_operation, LegacyImporter).
            if ( strtolower( (string) ( $status['Engine'] ?? '' ) ) !== 'innodb' ) {
                throw new LedgerException( sprintf( 'Table %s does not use InnoDB', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput
            }
        }
    }

    private function get_schema(): string {
        global $wpdb;

        $schema = '';

        foreach ( $this->get_definitions() as $name => $definition ) {
            $schema .= 'CREATE TABLE ' . self::get_table( $name ) . " (\n" . $definition . "\n) ENGINE=InnoDB " .
                       $wpdb->get_charset_collate() . ";\n";
        }

        return $schema;
    }

    /**
     * Return table DDL bodies formatted for dbDelta() (one column per line, two spaces after PRIMARY KEY).
     *
     * @return array<string, string>
     */
    private function get_definitions(): array {
        return [
            // One row per order: immutable gift card commitment totals plus payment hold/recovery state.
            'order_attempts' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
commitment_state varchar(20) NOT NULL DEFAULT 'prepared',
committed_at datetime NULL,
checkout_token varchar(64) NULL,
cart_fingerprint varchar(64) NULL,
currency char(3) NOT NULL,
original_order_total_cents bigint(20) unsigned NOT NULL,
expected_gifty_cents bigint(20) unsigned NOT NULL,
expected_card_count smallint(5) unsigned NOT NULL,
legacy_paid tinyint(1) unsigned NOT NULL DEFAULT 0,
hold_state varchar(20) NOT NULL DEFAULT 'none',
intended_status varchar(32) NULL,
gateway_transaction_id varchar(128) NULL,
overridden_by bigint(20) unsigned NULL,
overridden_at datetime NULL,
overridden_shortfall_cents bigint(20) unsigned NULL,
overridden_card_ids text NULL,
next_attempt_at datetime NULL,
retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
last_error_category varchar(32) NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY order_id (order_id),
KEY checkout_token (checkout_token,commitment_state),
KEY hold_recovery (hold_state,next_attempt_at,id)",

            // One row per gift card on an order: reservation/capture/release transaction IDs, idempotency keys, and retry state.
            'order_gift_cards' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
gift_card_id varchar(64) NOT NULL,
masked_code varchar(32) NOT NULL,
currency char(3) NOT NULL,
amount_cents bigint(20) unsigned NOT NULL,
balance_cents bigint(20) unsigned NOT NULL DEFAULT 0,
state varchar(30) NOT NULL,
redeem_transaction_id varchar(64) NULL,
capture_transaction_id varchar(64) NULL,
release_transaction_id varchar(64) NULL,
redeem_idempotency_key varchar(128) NULL,
redeem_key_created_at datetime NULL,
capture_idempotency_key varchar(128) NULL,
capture_key_created_at datetime NULL,
last_error_category varchar(32) NULL,
next_attempt_at datetime NULL,
retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY order_card (order_id,gift_card_id),
UNIQUE KEY redeem_transaction_id (redeem_transaction_id),
KEY gift_card_id (gift_card_id),
KEY capture_transaction_id (capture_transaction_id),
KEY release_transaction_id (release_transaction_id),
KEY state_recovery (state,next_attempt_at,id)",

            // Write-ahead log of merchant-initiated gift card refund operations (including WooCommerce refund payload).
            'refund_operations' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
operation_id varchar(64) NOT NULL,
order_id bigint(20) unsigned NOT NULL,
requested_cents bigint(20) unsigned NOT NULL,
currency char(3) NOT NULL,
payload_hash varchar(64) NOT NULL,
line_items_json longtext NULL,
refund_reason text NULL,
restock_items tinyint(1) unsigned NOT NULL DEFAULT 0,
state varchar(30) NOT NULL,
next_attempt_at datetime NULL,
retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
last_error_category varchar(32) NULL,
created_by bigint(20) unsigned NOT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY operation_id (operation_id),
KEY order_id (order_id),
KEY state_recovery (state,next_attempt_at,id)",

            // Per-card refund or release executions belonging to a refund_operations row (and linked to a WC refund).
            'gift_card_refunds' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
operation_id varchar(64) NOT NULL,
order_id bigint(20) unsigned NOT NULL,
order_gift_card_id bigint(20) unsigned NOT NULL,
original_transaction_id varchar(64) NOT NULL,
wc_refund_id bigint(20) unsigned NULL,
currency char(3) NOT NULL,
amount_cents bigint(20) unsigned NOT NULL,
type varchar(20) NOT NULL,
state varchar(30) NOT NULL,
transaction_id varchar(64) NULL,
idempotency_key varchar(128) NOT NULL,
import_key varchar(128) NULL,
last_error_category varchar(32) NULL,
key_created_at datetime NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY operation_card (operation_id,order_gift_card_id),
UNIQUE KEY idempotency_key (idempotency_key),
UNIQUE KEY import_key (import_key),
KEY order_id (order_id),
KEY order_gift_card_id (order_gift_card_id),
KEY wc_refund_id (wc_refund_id),
KEY transaction_id (transaction_id)",
        ];
    }
}
