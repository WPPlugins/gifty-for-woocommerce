<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Ledger;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Immutable snapshot of a `gifty_order_gift_cards` row tracking one gift card's lifecycle on an order.
 */
final class OrderGiftCard {
    // Not yet reserved in Gifty, or a redeem() call failed without a confirmed response.
    const PENDING = 'pending';

    // Balance is reserved (uncaptured redeem) in Gifty.
    const RESERVED = 'reserved';

    // Capture request is in flight or its response was lost; retried with the stored capture idempotency key.
    const CAPTURE_PENDING = 'capture_pending';

    // Reservation has been captured in Gifty.
    const CAPTURED = 'captured';

    // Reservation was released; a later payment attempt may re-reserve this card.
    const RELEASED = 'released';

    // Reserved amount was returned via an explicit merchant refund (terminal; cannot be re-reserved).
    const REFUNDED = 'refunded';

    // Card could not be charged, and the merchant chose to fulfill the order without this amount.
    const SHORTFALL_ACCEPTED = 'shortfall_accepted';

    // States in which this card's portion of the order total is considered settled.
    const COVERED_STATES = [ self::CAPTURED, self::SHORTFALL_ACCEPTED ];

    // States from which a reservation can still be finalized via capture().
    const CAPTURABLE_STATES = [ self::RESERVED, self::CAPTURE_PENDING ];

    private function __construct(
        public readonly int $id,
        public readonly int $order_id,
        public readonly string $gift_card_id,
        public readonly string $masked_code,
        public readonly string $currency,
        public readonly int $amount_cents,
        public readonly int $balance_cents,
        public readonly string $state,
        public readonly ?string $redeem_transaction_id,
        public readonly ?string $capture_transaction_id,
        public readonly ?string $release_transaction_id,
        public readonly ?string $redeem_idempotency_key,
        public readonly ?int $redeem_key_created_at,
        public readonly ?string $capture_idempotency_key,
        public readonly ?int $capture_key_created_at,
        public readonly ?string $last_error_category,
        public readonly ?int $next_attempt_at,
        public readonly int $retry_count,
    ) {
    }

    public static function from_row( array $row ): self {
        return new self(
            (int) $row['id'],
            (int) $row['order_id'],
            $row['gift_card_id'],
            $row['masked_code'],
            $row['currency'],
            (int) $row['amount_cents'],
            (int) $row['balance_cents'],
            $row['state'],
            $row['redeem_transaction_id'],
            $row['capture_transaction_id'],
            $row['release_transaction_id'],
            $row['redeem_idempotency_key'],
            LedgerDatabase::parse_time( $row['redeem_key_created_at'] ),
            $row['capture_idempotency_key'],
            LedgerDatabase::parse_time( $row['capture_key_created_at'] ),
            $row['last_error_category'],
            LedgerDatabase::parse_time( $row['next_attempt_at'] ),
            (int) $row['retry_count'],
        );
    }

    public function is_covered(): bool {
        return in_array( $this->state, self::COVERED_STATES, true );
    }

    public function is_capturable(): bool {
        return in_array( $this->state, self::CAPTURABLE_STATES, true );
    }

    /**
     * Whether a redeem() request was sent (idempotency key persisted) without a confirmed response,
     * meaning a reservation may exist in Gifty and must be reconciled via GiftyApi::find_redeem().
     */
    public function has_unknown_reservation(): bool {
        return $this->state === self::PENDING && $this->redeem_idempotency_key !== null;
    }
}
