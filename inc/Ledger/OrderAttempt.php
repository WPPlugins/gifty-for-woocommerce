<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Immutable snapshot of a `gifty_order_attempts` row.
 *
 * Records the gift card commitment for a WooCommerce order (original vs. reduced total),
 * along with payment holds, retries, and manual approval of missing gift card amounts.
 */
final class OrderAttempt {
    // Ledger rows written before the reduced order total is saved; order still holds its full total.
    const PREPARED = 'prepared';

    // Reduced order total has been persisted; payment must verify gift card coverage.
    const COMMITTED = 'committed';

    // Customer started a new checkout order; check is_committed() to see whether this order's total was lowered.
    const SUPERSEDED = 'superseded';

    const HOLD_NONE = 'none';

    // Payment arrived while Gifty was unreachable; background retries will resume the order automatically.
    const HOLD_TEMPORARY = 'temporary';

    // Payment arrived, but one or more gift cards could not be charged; requires merchant intervention.
    const HOLD_SHORTFALL = 'shortfall';

    // Merchant explicitly accepted the shortfall and allowed the order to proceed.
    const HOLD_OVERRIDDEN = 'overridden';

    // Hold was cleared because the order moved to an unpaid/cancelled status.
    const HOLD_CANCELLED = 'cancelled';

    // States in which a payment came in, but the order can't continue yet.
    const ON_HOLD_STATES = [ self::HOLD_TEMPORARY, self::HOLD_SHORTFALL ];

    private function __construct(
        public readonly int $id,
        public readonly int $order_id,
        public readonly string $commitment_state,
        public readonly ?int $committed_at,
        public readonly ?string $checkout_token,
        public readonly ?string $cart_fingerprint,
        public readonly string $currency,
        // The total before the gift cards, kept up to date when the shop changes the order.
        public readonly int $original_order_total_cents,
        public readonly int $expected_gifty_cents,
        public readonly int $expected_card_count,
        public readonly bool $legacy_paid,
        public readonly string $hold_state,
        // The status the shop chose for an order that is on hold, or null when a payment came in.
        public readonly ?string $intended_status,
        public readonly ?string $gateway_transaction_id,
        public readonly ?int $overridden_by,
        public readonly ?int $overridden_shortfall_cents,
        public readonly ?int $next_attempt_at,
        public readonly int $retry_count,
        public readonly ?string $last_error_category,
    ) {
    }

    public static function from_row( array $row ): self {
        return new self(
            (int) $row['id'],
            (int) $row['order_id'],
            $row['commitment_state'],
            LedgerDatabase::parse_time( $row['committed_at'] ),
            $row['checkout_token'],
            $row['cart_fingerprint'],
            $row['currency'],
            (int) $row['original_order_total_cents'],
            (int) $row['expected_gifty_cents'],
            (int) $row['expected_card_count'],
            $row['legacy_paid'] === '1',
            $row['hold_state'],
            $row['intended_status'],
            $row['gateway_transaction_id'],
            $row['overridden_by'] === null ? null : (int) $row['overridden_by'],
            $row['overridden_shortfall_cents'] === null ? null : (int) $row['overridden_shortfall_cents'],
            LedgerDatabase::parse_time( $row['next_attempt_at'] ),
            (int) $row['retry_count'],
            $row['last_error_category'],
        );
    }

    /**
     * Whether the order was saved with a gift-card-reduced total.
     * Uses `committed_at` rather than `commitment_state` so this stays true even after the attempt is superseded.
     */
    public function is_committed(): bool {
        return $this->committed_at !== null;
    }

    public function is_superseded(): bool {
        return $this->commitment_state === self::SUPERSEDED;
    }

    public function is_on_hold(): bool {
        return in_array( $this->hold_state, self::ON_HOLD_STATES, true );
    }
}
