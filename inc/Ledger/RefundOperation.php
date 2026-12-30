<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Immutable snapshot of a `gifty_refund_operations` row.
 *
 * Persisted write-ahead (including WooCommerce line items, reason, and restock flag) before any Gifty API
 * request is sent, so an interrupted or partially completed refund can be resumed or reconciled safely.
 */
final class RefundOperation {
    // Sending refund/release requests to Gifty for each planned GiftCardRefund row.
    const PENDING_PROVIDER = 'pending_provider';

    // Everything is done in Gifty, and WooCommerce is creating its refund. That is never tried twice.
    const PROVIDER_COMPLETED = 'provider_completed';

    // Both Gifty refund(s) and the linked WooCommerce refund are complete.
    const COMPLETED = 'completed';

    // All Gifty refund attempts were definitively refused; no balance was returned.
    const FAILED = 'failed';

    // Non-terminal states; only one open operation is allowed per order at a time.
    const OPEN_STATES = [ self::PENDING_PROVIDER, self::PROVIDER_COMPLETED ];

    private function __construct(
        public readonly int $id,
        public readonly string $operation_id,
        public readonly int $order_id,
        public readonly int $requested_cents,
        public readonly string $currency,
        public readonly string $payload_hash,
        public readonly array $line_items,
        public readonly string $refund_reason,
        public readonly bool $restock_items,
        public readonly string $state,
        public readonly ?int $next_attempt_at,
        public readonly int $retry_count,
        public readonly ?string $last_error_category,
        public readonly int $created_by,
    ) {
    }

    public static function from_row( array $row ): self {
        $line_items = json_decode( (string) $row['line_items_json'], true );

        return new self(
            (int) $row['id'],
            $row['operation_id'],
            (int) $row['order_id'],
            (int) $row['requested_cents'],
            $row['currency'],
            $row['payload_hash'],
            is_array( $line_items ) ? $line_items : [],
            (string) $row['refund_reason'],
            $row['restock_items'] === '1',
            $row['state'],
            LedgerDatabase::parse_time( $row['next_attempt_at'] ),
            (int) $row['retry_count'],
            $row['last_error_category'],
            (int) $row['created_by'],
        );
    }

    public function is_open(): bool {
        return in_array( $this->state, self::OPEN_STATES, true );
    }
}
