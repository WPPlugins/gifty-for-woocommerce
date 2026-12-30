<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\OrderAttempt;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\ProviderException;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Value object describing why a paid order must be placed on hold (shortfall vs. temporary provider failure),
 * including the merchant-facing order note and backoff scheduling parameters.
 */
final class PaymentHold {
    /**
     * @param string        $state       Target OrderAttempt::HOLD_* state.
     * @param ErrorCategory $category    Failure category recorded on the attempt row.
     * @param string        $message     Merchant-facing explanation added as an order note.
     * @param int|null      $retry_after Optional Retry-After delay in seconds from Gifty.
     */
    private function __construct(
        public readonly string $state,
        public readonly ErrorCategory $category,
        public readonly string $message,
        public readonly ?int $retry_after = null,
    ) {
    }

    /**
     * Permanent shortfall hold: one or more gift cards cannot cover their share; merchant must decide how to proceed.
     *
     * @param OrderGiftCard[] $gift_cards
     */
    public static function shortfall( array $gift_cards, string $currency, string $reason ): self {
        $cents = array_sum( array_map( fn( OrderGiftCard $gift_card ): int => $gift_card->amount_cents, $gift_cards ) );

        return new self( OrderAttempt::HOLD_SHORTFALL, ErrorCategory::Refused, sprintf(
            /* translators: 1: amount, 2: gift card codes, masked, 3: reason */
            __( 'Payment received, but %1$s from gift card %2$s is missing. Contact the customer before fulfilling this order. Reason: %3$s', 'gifty-woocommerce' ),
            OrderNotes::format_amount( $cents, $currency ),
            OrderNotes::format_codes( $gift_cards ),
            $reason
        ) );
    }

    /**
     * Temporary hold: Gifty could not be reached or returned a transient error; retried automatically via Scheduler.
     */
    public static function temporary( \Throwable $e ): self {
        $error = ProviderException::from( $e );

        return new self( OrderAttempt::HOLD_TEMPORARY, $error->category, sprintf(
            /* translators: %s: error message */
            __( 'Payment received, but the gift card could not be charged right now. We will retry automatically and process the order once it succeeds. Reason: %s', 'gifty-woocommerce' ),
            $error->getMessage()
        ), $error->retry_after );
    }

    /**
     * The gift cards pay more than the order costs. This is only tried again when the shop asks for it.
     */
    public static function excess( OrderAttempt $attempt, int $excess_cents ): self {
        return new self( OrderAttempt::HOLD_TEMPORARY, ErrorCategory::Refused, self::get_excess_message( $attempt, $excess_cents ) );
    }

    public static function get_excess_message( OrderAttempt $attempt, int $excess_cents ): string {
        return sprintf(
            /* translators: 1: amount on the gift cards, 2: amount of the order */
            __( 'The gift cards on this order pay %1$s, but the order is only %2$s after it was changed. Gifty can only charge the full gift card amount. Add the removed items again, recalculate the order and refund those items once the order is processed. Or cancel this order so the customer can place a new one.', 'gifty-woocommerce' ),
            OrderNotes::format_amount( $attempt->original_order_total_cents + $excess_cents, $attempt->currency ),
            OrderNotes::format_amount( $attempt->original_order_total_cents, $attempt->currency )
        );
    }

    /**
     * Fallback hold used when the ledger itself cannot be updated, requiring the merchant to re-trigger manually.
     */
    public static function manual(): self {
        return new self(
            OrderAttempt::HOLD_TEMPORARY,
            ErrorCategory::TemporaryApi,
            __( 'Payment received, but the gift card could not be charged. Update the order status later to retry, and check the WooCommerce logs for details.', 'gifty-woocommerce' )
        );
    }

    public function get_next_attempt( int $retry_count ): ?int {
        return $this->state === OrderAttempt::HOLD_TEMPORARY && $this->category !== ErrorCategory::Refused
            ? Scheduler::get_retry_time( $retry_count, $this->category === ErrorCategory::AuthConfig, $this->retry_after )
            : null;
    }
}
