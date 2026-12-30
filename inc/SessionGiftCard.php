<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Value object representing a gift card applied in the cart session (carrying the raw code)
 * or a read-only display view of a ledger gift card on an order (carrying only the masked code).
 */
class SessionGiftCard {
    private string $id;
    private string $masked_code;
    private string $code;
    private float $balance;
    private float $amount_used;
    private float $amount_refunded;
    private ?string $transaction_id_redeem;
    private ?string $transaction_id_capture;
    private ?string $transaction_id_release;
    private ?string $state;

    public function __construct(
        string $id,
        string $code,
        float $balance,
        float $amount_used,
        ?string $masked_code = null,
        ?string $transaction_id_redeem = null,
        ?string $transaction_id_capture = null,
        ?string $transaction_id_release = null,
        float $amount_refunded = 0,
        ?string $state = null,
    ) {
        $this->id = $id;
        $this->code = $code;
        $this->balance = $balance;
        $this->amount_used = $amount_used;
        $this->amount_refunded = $amount_refunded;
        $this->masked_code = $masked_code ?? self::mask_code( $code );
        $this->transaction_id_redeem = $transaction_id_redeem;
        $this->transaction_id_capture = $transaction_id_capture;
        $this->transaction_id_release = $transaction_id_release;
        $this->state = $state;
    }

    public static function mask_code( string $code ): string {
        return 'XXXX - XXXX - XXXX - ' . strtoupper( substr( $code, -4 ) );
    }

    public function get_id(): string {
        return $this->id;
    }

    public function get_masked_code(): string {
        return $this->masked_code;
    }

    public function get_code(): string {
        return $this->code;
    }

    public function get_balance(): float {
        return $this->balance;
    }

    public function get_amount_used(): float {
        return $this->amount_used;
    }

    public function get_amount_refunded(): float {
        return $this->amount_refunded;
    }

    public function get_transaction_id_redeem(): ?string {
        return $this->transaction_id_redeem;
    }

    public function get_transaction_id_capture(): ?string {
        return $this->transaction_id_capture;
    }

    public function get_transaction_id_release(): ?string {
        return $this->transaction_id_release;
    }

    /**
     * @return string|null One of the states of OrderGiftCard, or null for a gift card in the cart
     */
    public function get_state(): ?string {
        return $this->state;
    }

    public function set_balance( float $balance ): void {
        $this->balance = $balance;
    }

    public function set_amount_used( float $amount_used ): void {
        $this->amount_used = $amount_used;
    }

    public function set_amount_refunded( float $amount_refunded ): void {
        $this->amount_refunded = $amount_refunded;
    }

    public function set_transaction_id_redeem( string $transaction_id_redeem ): void {
        $this->transaction_id_redeem = $transaction_id_redeem;
    }

    public function set_transaction_id_capture( string $transaction_id_capture ): void {
        $this->transaction_id_capture = $transaction_id_capture;
    }

    public function set_transaction_id_release( string $transaction_id_release ): void {
        $this->transaction_id_release = $transaction_id_release;
    }

    /**
     * Whether the amount is reserved, as far as known here: Gifty has the final answer
     */
    public function is_reserved(): bool {
        return $this->transaction_id_redeem !== null &&
               $this->transaction_id_capture === null &&
               $this->transaction_id_release === null;
    }

    /**
     * Set a new reservation, which replaces a reservation that was released before
     */
    public function set_reservation( string $transaction_id_redeem ): void {
        $this->transaction_id_redeem = $transaction_id_redeem;
        $this->transaction_id_release = null;
        $this->amount_refunded = 0;
    }

    /**
     * Amount used in integer cents (rounded to avoid float precision drift such as 8.20 * 100 = 819.9999...).
     */
    public function get_amount_used_in_cents(): int {
        return (int) round( $this->amount_used * 100 );
    }

    public function get_balance_in_cents(): int {
        return (int) round( $this->balance * 100 );
    }

    public function toArray(): array {
        return [
            'id' => $this->get_id(),
            'code' => $this->get_code(),
            'masked_code' => $this->get_masked_code(),
            'balance' => $this->get_balance(),
            'amount_used' => $this->get_amount_used(),
            'amount_refunded' => $this->get_amount_refunded(),
            'transaction_id_redeem' => $this->transaction_id_redeem,
            'transaction_id_capture' => $this->transaction_id_capture,
            'transaction_id_release' => $this->transaction_id_release
        ];
    }
}
