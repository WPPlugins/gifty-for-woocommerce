<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Immutable snapshot of a `gifty_gift_card_refunds` row tracking one gift card's share of a RefundOperation.
 */
final class GiftCardRefund {
    const PENDING = 'pending';
    const COMPLETED = 'completed';

    // Confirmed not executed by Gifty (safe to ignore when calculating remaining refundable balance).
    const FAILED = 'failed';

    // Refund of a captured transaction via POST /transactions/{id}/refund.
    const TYPE_REFUND = 'refund';

    // Full release of an uncaptured reservation via DELETE /transactions/{id}.
    const TYPE_RELEASE = 'release';

    // Historical refund imported from pre-2.2.0 order meta by LegacyImporter.
    const TYPE_LEGACY = 'legacy_211';

    private function __construct(
        public readonly int $id,
        public readonly string $operation_id,
        public readonly int $order_id,
        public readonly int $order_gift_card_id,
        public readonly string $original_transaction_id,
        public readonly ?int $wc_refund_id,
        public readonly string $currency,
        public readonly int $amount_cents,
        public readonly string $type,
        public readonly string $state,
        public readonly ?string $transaction_id,
        public readonly string $idempotency_key,
        public readonly ?int $key_created_at,
        public readonly ?string $last_error_category,
    ) {
    }

    public static function from_row( array $row ): self {
        return new self(
            (int) $row['id'],
            $row['operation_id'],
            (int) $row['order_id'],
            (int) $row['order_gift_card_id'],
            $row['original_transaction_id'],
            $row['wc_refund_id'] === null ? null : (int) $row['wc_refund_id'],
            $row['currency'],
            (int) $row['amount_cents'],
            $row['type'],
            $row['state'],
            $row['transaction_id'],
            $row['idempotency_key'],
            LedgerDatabase::parse_time( $row['key_created_at'] ),
            $row['last_error_category'],
        );
    }
}
