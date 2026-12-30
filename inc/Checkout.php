<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderAttempt;
use Gifty\WooCommerce\Ledger\OrderGiftCard;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\Provider\ErrorCategory;
use Gifty\WooCommerce\Provider\GiftyApi;
use Gifty\WooCommerce\Provider\ProviderException;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Checks, commits and reserves the gift cards of an order. CheckoutHooks calls this for the classic checkout, for express
 * checkouts and for the order-pay page. A CheckoutException always has a message for the customer.
 *
 * Commitment protocol (prevents an order from ever having a lowered total without ledger records):
 * 1. Persist `order_attempts` (`prepared`) and `order_gift_cards` (`pending`) in the ledger.
 * 2. Lower the WooCommerce order total, set `_gifty_has_gift_cards`, save, and verify via reload.
 * 3. Promote the attempt to `committed`, then reserve each gift card in Gifty before gateway handoff.
 *
 * When a customer retries with an unchanged cart fingerprint, the existing order and reservations are reused.
 * When the cart or gift cards change, the previous attempt is marked `superseded` (still tracked in case a
 * late gateway webhook arrives for it) and its reservations are released.
 */
class Checkout {
    // Session key linking a customer's session to their latest active checkout attempt.
    const TOKEN_KEY = 'gifty_active_checkout_token';

    // Where WooCommerce remembers the order that the customer did not pay yet: the classic checkout and the Store API.
    const ORDER_KEYS = [ 'order_awaiting_payment', 'store_api_draft_order' ];

    // Hash of session gift card balances last rendered on the page (used to guard express checkouts).
    const DISPLAYED_BALANCES_KEY = 'gifty_displayed_balances_hash';

    private OrderLedger $ledger;
    private Reservation $reservation;
    private GiftyApi $api;
    private GiftCardManager $gift_card_manager;
    private RateLimiter $rate_limiter;

    // Set when a cart/coupon/gift-card mutation hook fires in this request so totals recalculation checks for superseding.
    private bool $is_cart_changed = false;

    // Snapshot of raw gift card codes before a cart change (needed to reconcile lost responses even after card removal).
    private array $codes = [];

    public function __construct( OrderLedger $ledger, Reservation $reservation, GiftyApi $api ) {
        $this->ledger = $ledger;
        $this->reservation = $reservation;
        $this->api = $api;
        $this->gift_card_manager = new GiftCardManager();
        $this->rate_limiter = new RateLimiter();
    }

    /**
     * Fast-path guard checked by CheckoutHooks before touching Gifty or the ledger.
     *
     * Reads only WooCommerce session/order state so a Gifty or database outage never affects regular checkouts.
     */
    public function uses_gift_cards(): bool {
        return WC()->session && (
            $this->has_session_data() ||
            $this->gift_card_manager->is_session_discarded() ||
            $this->get_unpaid_orders() !== []
        );
    }

    /**
     * Record that cart contents or applied gift cards are changing, snapshotting raw codes before removal.
     */
    public function mark_cart_changed(): void {
        $this->is_cart_changed = true;
        $this->codes = $this->gift_card_manager->get_codes_from_session() + $this->codes;
    }

    public function forget_session(): void {
        WC()->session?->__unset( self::TOKEN_KEY );
        WC()->session?->__unset( self::DISPLAYED_BALANCES_KEY );
    }

    /**
     * Remember which balances the customer sees. See check_displayed_balances().
     */
    public function save_displayed_balances(): void {
        WC()->session->set( self::DISPLAYED_BALANCES_KEY, $this->get_balances_hash() );
    }

    /**
     * Supersede and release any active prior order whose cart fingerprint no longer matches the updated cart.
     */
    public function release_after_cart_change( bool $is_express ): void {
        if ( ! $this->is_cart_changed || ! WC()->session ) {
            return;
        }

        $this->is_cart_changed = false;

        // The gift card can also be removed in this request
        if ( $this->codes === [] && ! $this->has_session_data() ) {
            return;
        }

        try {
            $attempt = $this->get_active_attempt();

            if ( $attempt !== null && $attempt->cart_fingerprint !== $this->get_fingerprint() ) {
                $this->replace_attempt( $attempt );
            } elseif ( $attempt !== null && $is_express && $this->can_resume( $attempt ) ) {
                // Bridge classic checkout's active order into Store API's draft order session key so it is resumed.
                WC()->session->set( 'store_api_draft_order', $attempt->order_id );
            }
        } catch ( \Throwable $e ) {
            // Best-effort release; the next checkout action or the reservation expiry timer will clean up.
            $this->log( 'The gift cards of an earlier order could not be released', $e );
        }
    }

    /**
     * Compare the cart with the last order of this customer, and the balances with Gifty
     *
     * @return int|null The last order when the customer can continue with it, see resume()
     * @throws CheckoutException The reason why the customer can't order now
     */
    public function prepare( bool $is_express ): ?int {
        $gift_cards = null;

        try {
            $gift_cards = $this->gift_card_manager->get_gift_cards_from_session();

            // The customer still sees the total with the gift card, so don't place an order with a higher total.
            if ( $this->gift_card_manager->is_session_discarded() ) {
                throw new CheckoutException( __( 'Your cart has changed. Please try again.', 'gifty-woocommerce' ) );
            }

            // The same when the gift cards can't be used any more, for example because an update of the plugin started. Only once:
            // after this the customer knows the new total, and can order without them. An express button on another page than
            // the classic checkout already shows the total without gift cards, so there only an update changes it.
            if ( $gift_cards === [] && $this->gift_card_manager->has_gift_cards() &&
                 ( ! $is_express || ! Migrator::is_ledger_ready() ) && WC()->session->get( self::DISPLAYED_BALANCES_KEY ) !== null ) {
                WC()->session->__unset( self::DISPLAYED_BALANCES_KEY );

                throw new CheckoutException( __( 'Your cart has changed. Please try again.', 'gifty-woocommerce' ) );
            }

            $attempt = $this->get_active_attempt();
            $resumed_order_id = $attempt !== null && $this->can_resume( $attempt ) ? $attempt->order_id : null;

            if ( $resumed_order_id !== null ) {
                // WooCommerce does this when the payment starts, but the last attempt can have stopped before that
                WC()->session->set( 'order_awaiting_payment', $resumed_order_id );

                // Otherwise the balance looks lower than it is
                $this->reservation->find_unknown_reservations(
                    $resumed_order_id, fn( string $gift_card_id ): ?string => $this->get_code( $gift_card_id )
                );
            } else {
                $this->replace_attempt( $attempt );
            }

            if ( $gift_cards !== [] ) {
                $this->check_balances( $gift_cards, $resumed_order_id, $is_express );
            }

            return $resumed_order_id;
        } catch ( CheckoutException $e ) {
            throw $e;
        } catch ( \Throwable $e ) {
            $this->log( 'The gift cards could not be checked', $e );

            // Customer removed all gift cards and only cleanup of an older order failed: clear session order pointers
            // so WooCommerce creates a fresh full-total order, and let background expiry release the old reservations.
            if ( $gift_cards === [] ) {
                array_map( fn( WC_Order $order ) => $this->forget_order( $order->get_id() ), $this->get_unpaid_orders() );
                WC()->session->__unset( self::TOKEN_KEY );

                return null;
            }

            throw new CheckoutException( $this->get_unavailable_message() );
        }
    }

    /**
     * Continue with the last order of the customer, when WooCommerce uses that order again.
     *
     * WooCommerce's own order-resume heuristic ignores some changes that invalidate an immutable gift card commitment. When it
     * uses another order than expected, both orders are superseded and the customer has to try again.
     *
     * @param WC_Order $order            The order that WooCommerce uses, without an ID when it is not saved yet
     * @param int|null $resumed_order_id The answer of prepare()
     *
     * @return bool False for a new order, which does not have its gift cards yet
     * @throws CheckoutException
     */
    public function resume( WC_Order $order, ?int $resumed_order_id, bool $is_express ): bool {
        $order_id = $order->get_id();

        try {
            $attempt = OrderReader::uses_gift_cards( $order ) ? $this->ledger->get_attempt( $order_id ) : null;

            if ( $attempt?->is_committed() && $order_id === $resumed_order_id ) {
                // The order has the products of the cart again, also when the shop changed it in the meantime
                $this->ledger->save_order_total( $order_id, $this->gift_card_manager->get_total_before_gift_cards() );

                return true;
            }

            if ( ! $attempt?->is_committed() && ( $resumed_order_id === null || $is_express ) ) {
                // The express checkout can make a new order, although the cart is the same
                if ( $resumed_order_id !== null && $resumed_order_id !== $order_id ) {
                    $this->replace_attempt( $this->ledger->get_attempt( $resumed_order_id ) );
                }

                return false;
            }

            foreach ( array_unique( array_filter( [ $attempt?->order_id, $resumed_order_id ] ) ) as $replaced_order_id ) {
                $this->replace_attempt( $this->ledger->get_attempt( $replaced_order_id ) );
            }
        } catch ( \Throwable $e ) {
            throw $this->get_checkout_exception( $e );
        }

        throw new CheckoutException( __( 'Your cart has changed. Please try again.', 'gifty-woocommerce' ) );
    }

    /**
     * Pay a part of a new order with the gift cards in the cart. The order has to be saved with its full total.
     *
     * @return bool False when there is nothing to pay with gift cards
     * @throws CheckoutException
     */
    public function add_gift_cards( WC_Order $order ): bool {
        try {
            return $this->commit( $order );
        } catch ( \Throwable $e ) {
            throw $this->get_checkout_exception( $e );
        }
    }

    /**
     * Reserve the gift cards of the order that the customer just placed
     *
     * @throws CheckoutException
     */
    public function reserve( int $order_id ): void {
        try {
            $this->reserve_gift_cards( $order_id );
        } catch ( \Throwable $e ) {
            throw $this->get_checkout_exception( $e );
        }
    }

    /**
     * Reserve the gift cards of an earlier order again, before the customer pays it
     *
     * @throws CheckoutException The reason why the customer can't pay this order
     */
    public function reserve_existing_order( int $order_id ): void {
        try {
            $attempt = $this->ledger->recover_commitment( $order_id );

            if ( ! $attempt?->is_committed() ) {
                return;
            }

            if ( $attempt->is_on_hold() ) {
                throw new CheckoutException( __( 'We already received a payment for this order. Please contact us.', 'gifty-woocommerce' ) );
            }

            if ( ! $this->rate_limiter->is_payment_allowed( $attempt->expected_card_count ) ) {
                throw new CheckoutException( $this->get_too_many_attempts_message() );
            }

            $this->reserve_gift_cards( $order_id );
        } catch ( CheckoutException $e ) {
            throw $e;
        } catch ( \Throwable $e ) {
            $this->log( sprintf( 'The gift cards of order %d could not be reserved', $order_id ), $e );

            throw new CheckoutException( $e instanceof ProviderException && $e->category === ErrorCategory::Refused
                ? __( 'Your gift card is no longer reserved for this order. Please place a new order.', 'gifty-woocommerce' )
                : $this->get_unavailable_message() );
        }
    }

    /**
     * @throws LedgerException
     */
    private function can_resume( OrderAttempt $attempt ): bool {
        if ( ! $attempt->is_committed() || $attempt->is_on_hold() || $attempt->cart_fingerprint !== $this->get_fingerprint() ) {
            return false;
        }

        // The shop gave the amount back, that is final for this order
        $states = array_column( $this->ledger->get_gift_cards( $attempt->order_id ), 'state' );

        return ! in_array( OrderGiftCard::REFUNDED, $states, true ) &&
               in_array( OrderReader::get_saved_status( $attempt->order_id ), [ 'pending', 'failed', 'checkout-draft' ], true );
    }

    /**
     * Supersede an earlier unpaid attempt, clear its session references, and release its gift card reservations.
     *
     * @throws ProviderException If an unknown reservation on the old order cannot yet be resolved.
     * @throws \Throwable
     */
    private function replace_attempt( ?OrderAttempt $attempt ): void {
        if ( $attempt === null ) {
            return;
        }

        $order_id = $attempt->order_id;
        $get_code = fn( string $gift_card_id ): ?string => $this->get_code( $gift_card_id );

        // The code of the gift card is still known now, that makes this a lot easier than later
        $this->reservation->find_unknown_reservations( $order_id, $get_code );

        try {
            $is_replaced = $this->ledger->lock( $order_id, function () use ( $order_id ): bool {
                $status = OrderReader::get_saved_status( $order_id );

                // The customer paid for it in the meantime, for example in another tab
                if ( ! OrderReader::is_unpaid_status( $status ) && $status !== 'trash' && $status !== null ) {
                    return false;
                }

                $this->ledger->supersede_attempt( $order_id );

                return true;
            } );
        } catch ( LockLostException ) {
            // A payment is being processed right now
            $is_replaced = false;
        }

        $this->forget_order( $order_id );

        if ( ! $is_replaced ) {
            return;
        }

        try {
            $this->reservation->release_order( $order_id, $get_code );
        } catch ( \Throwable $e ) {
            // This is tried again in the background
            $this->log( sprintf( 'The gift cards of order %d could not be released', $order_id ), $e );
        }
    }

    /**
     * WooCommerce creates a new order after this
     */
    private function forget_order( int $order_id ): void {
        foreach ( self::ORDER_KEYS as $key ) {
            if ( absint( WC()->session->get( $key ) ) === $order_id ) {
                WC()->session->set( $key, null );
            }
        }

        WC()->session->__unset( self::TOKEN_KEY );
    }

    private function has_session_data(): bool {
        return $this->gift_card_manager->has_gift_cards() || (string) WC()->session->get( self::TOKEN_KEY ) !== '';
    }

    /**
     * The orders with gift cards that the customer did not pay yet
     *
     * @return WC_Order[]
     */
    private function get_unpaid_orders(): array {
        $order_ids = array_filter( array_map( fn( string $key ): int => absint( WC()->session->get( $key ) ), self::ORDER_KEYS ) );

        return array_filter(
            array_map( 'wc_get_order', array_unique( $order_ids ) ),
            fn( $order ): bool => $order instanceof WC_Order && OrderReader::uses_gift_cards( $order )
        );
    }

    /**
     * Compare the balances in the session with Gifty. The customer has to see the new total before ordering again.
     *
     * @param SessionGiftCard[] $gift_cards
     *
     * @throws CheckoutException
     * @throws LedgerException
     */
    private function check_balances( array $gift_cards, ?int $resumed_order_id, bool $is_express ): void {
        if ( ! $this->rate_limiter->is_payment_allowed( count( $gift_cards ) ) ) {
            throw new CheckoutException( $this->get_too_many_attempts_message(), 'too_many_attempts' );
        }

        $hash = $this->get_balances_hash();
        $reserved = $resumed_order_id === null ? [] : $this->get_own_reservations( $resumed_order_id );
        $is_changed = false;

        foreach ( $gift_cards as $gift_card ) {
            try {
                $cents = $this->api->get_gift_card( $gift_card->get_code() )->getBalance() + ( $reserved[ $gift_card->get_id() ] ?? 0 );
            } catch ( \Throwable $e ) {
                $this->log( 'The balance of a gift card could not be checked', $e );

                throw new CheckoutException( $this->get_customer_message( $e ) );
            }

            if ( $cents !== $gift_card->get_balance_in_cents() ) {
                $gift_card->set_balance( $cents / 100 );
                $this->gift_card_manager->upsert_gift_card_to_session( $gift_card );
                $is_changed = true;
            }
        }

        if ( ! $is_express && $is_changed ) {
            throw new CheckoutException(
                __( 'The balance of one or more gift cards has changed. Please review your gift cards before placing the order.', 'gifty-woocommerce' ),
                'balance_changed'
            );
        }

        if ( $is_express && ! $this->check_displayed_balances( $hash ) ) {
            throw new CheckoutException(
                __( 'The balance of one or more gift cards has changed. Please refresh the page to see the updated total.', 'gifty-woocommerce' ),
                'balance_changed'
            );
        }
    }

    /**
     * An express button shows the total before the order is placed, and does not always update it after an error. So a second
     * click is not a sign that the customer knows about the new total, only a new page is.
     *
     * @param string $previous_hash The balances before they were checked
     */
    private function check_displayed_balances( string $previous_hash ): bool {
        // Without a page that shows the gift cards the customer saw the total of the session
        $displayed_hash = WC()->session->get( self::DISPLAYED_BALANCES_KEY ) ?? $previous_hash;
        WC()->session->set( self::DISPLAYED_BALANCES_KEY, $displayed_hash );

        return $displayed_hash === $this->get_balances_hash();
    }

    /**
     * What is reserved for the order that this customer continues with. Gifty does not count this as balance, while it does pay
     * for this order. Someone else who uses the same gift card does see the lower balance.
     *
     * @return array<string, int> Cents, with the ID of the gift card as the key
     * @throws LedgerException
     */
    private function get_own_reservations( int $order_id ): array {
        $gift_cards = array_filter(
            $this->ledger->get_gift_cards( $order_id ),
            fn( OrderGiftCard $gift_card ): bool => $gift_card->is_capturable() || $gift_card->state === OrderGiftCard::CAPTURED
        );

        return array_column( $gift_cards, 'amount_cents', 'gift_card_id' );
    }

    /**
     * Execute the write-ahead commitment sequence: prepare ledger rows, persist reduced order total + marker meta,
     * verify the saved total via a cache-bypassing reload, and mark the attempt committed.
     *
     * @return bool False when there is nothing left to pay with gift cards, because another plugin lowered the total to zero
     * @throws \Throwable
     */
    private function commit( WC_Order $order ): bool {
        $order_id = $order->get_id();
        $original_cents = (int) round( (float) $order->get_total( 'edit' ) * 100 );
        $rows = $this->get_rows( $original_cents, $order->get_currency( 'edit' ) );
        $gifty_cents = array_sum( array_column( $rows, 'amount_cents' ) );

        if ( $rows === [] ) {
            return false;
        }

        $token = $this->get_token();
        $fingerprint = $this->get_fingerprint();

        $this->ledger->lock( $order_id, function () use ( $order, $order_id, $token, $fingerprint, $original_cents, $rows, $gifty_cents ): void {
            $this->ledger->prepare_attempt( $order_id, [
                'checkout_token' => $token,
                'cart_fingerprint' => $fingerprint,
                'currency' => $order->get_currency( 'edit' ),
                'original_order_total_cents' => $original_cents,
                'expected_gifty_cents' => $gifty_cents,
                'expected_card_count' => count( $rows ),
            ], $rows );

            // WooCommerce does this when the payment starts, which does not happen when a gift card can't be reserved
            WC()->session->set( 'order_awaiting_payment', $order_id );

            $order->update_meta_data( OrderReader::MARKER_META_KEY, 'yes' );
            $order->set_total( wc_format_decimal( ( $original_cents - $gifty_cents ) / 100 ) );
            $order->save();

            // save() does not tell when something went wrong
            $saved_order = OrderReader::reload( $order_id );

            if ( $saved_order === null || ! OrderReader::uses_gift_cards( $saved_order ) ||
                 (int) round( (float) $saved_order->get_total( 'edit' ) * 100 ) !== $original_cents - $gifty_cents ) {
                throw new LedgerException( 'The total of the order is not saved' );
            }

            $this->ledger->commit_attempt( $order_id );
        } );

        return true;
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function get_rows( int $total_cents, string $currency ): array {
        $rows = [];

        foreach ( $this->gift_card_manager->get_gift_cards_for_order_total() as $gift_card ) {
            // The total of the order can differ a cent from the total of the cart
            $cents = min( $gift_card->get_amount_used_in_cents(), $total_cents );
            $total_cents -= $cents;

            if ( $cents > 0 ) {
                $rows[] = [
                    'gift_card_id' => $gift_card->get_id(),
                    'masked_code' => $gift_card->get_masked_code(),
                    'currency' => $currency,
                    'amount_cents' => $cents,
                    'balance_cents' => $gift_card->get_balance_in_cents(),
                ];
            }
        }

        return $rows;
    }

    /**
     * Reserve the gift cards of an order, just before the payment starts
     *
     * @throws \Throwable
     */
    private function reserve_gift_cards( int $order_id ): void {
        $attempt = $this->ledger->get_attempt( $order_id );
        $status = OrderReader::get_saved_status( $order_id );

        // Another payment can be completed in the meantime
        if ( ! $attempt?->is_committed() || OrderReader::is_paid_status( $status ) || in_array( $status, [ null, 'refunded', 'trash' ], true ) ) {
            throw new LedgerException( 'The order can\'t be paid any more' );
        }

        try {
            $this->reservation->reserve_order( $order_id, fn( string $gift_card_id ): ?string => $this->get_code( $gift_card_id ) );
        } catch ( \Throwable $e ) {
            OrderNotes::add( $order_id, sprintf(
                /* translators: %s: error message */
                __( 'Could not reserve gift cards: %s', 'gifty-woocommerce' ),
                $e->getMessage()
            ) );

            throw $e;
        }

        // An earlier payment of this order was stopped, but now its gift cards are reserved again
        $this->ledger->update_attempt(
            $order_id, [ 'hold_state' => OrderAttempt::HOLD_NONE ], [ 'hold_state' => OrderAttempt::HOLD_CANCELLED ]
        );
    }

    /**
     * The order that this customer was paying for
     *
     * @throws LedgerException
     */
    private function get_active_attempt(): ?OrderAttempt {
        $token = (string) WC()->session->get( self::TOKEN_KEY );
        $attempt = $token === '' ? null : $this->ledger->get_attempt_by_token( $token );

        // An order from before version 2.2.0 has no token
        foreach ( $attempt === null ? $this->get_unpaid_orders() : [] as $order ) {
            $attempt ??= $this->ledger->get_attempt( $order->get_id() );
        }

        return $attempt?->is_superseded() ? null : $attempt;
    }

    /**
     * The token is saved right away. When the request is interrupted after this, the order can still be found.
     */
    private function get_token(): string {
        $token = (string) WC()->session->get( self::TOKEN_KEY );

        if ( $token === '' ) {
            $token = wp_generate_uuid4();
            WC()->session->set( self::TOKEN_KEY, $token );

            if ( is_callable( [ WC()->session, 'save_data' ] ) ) {
                WC()->session->save_data();
            }
        }

        return $token;
    }

    /**
     * Compute a deterministic hash of cart contents, currency, pre-gift-card total, and per-card allocations.
     * Must only be called after cart totals are calculated because WooCommerce's cart hash depends on totals.
     */
    private function get_fingerprint(): string {
        $gift_cards = [];

        foreach ( $this->gift_card_manager->get_gift_cards_for_order_total() as $gift_card ) {
            $gift_cards[ $gift_card->get_id() ] = $gift_card->get_amount_used_in_cents();
        }

        ksort( $gift_cards );

        return hash( 'sha256', (string) wp_json_encode( [
            WC()->cart->get_cart_hash(),
            get_woocommerce_currency(),
            (int) round( $this->gift_card_manager->get_total_before_gift_cards() * 100 ),
            $gift_cards,
        ] ) );
    }

    private function get_balances_hash(): string {
        $balances = array_map(
            fn( SessionGiftCard $gift_card ): int => $gift_card->get_balance_in_cents(),
            $this->gift_card_manager->get_gift_cards_from_session()
        );

        ksort( $balances );

        return hash( 'sha256', (string) wp_json_encode( $balances ) );
    }

    private function get_code( string $gift_card_id ): ?string {
        return $this->gift_card_manager->get_codes_from_session()[ $gift_card_id ] ?? $this->codes[ $gift_card_id ] ?? null;
    }

    /**
     * An exception with a message for the customer
     */
    private function get_checkout_exception( \Throwable $e ): \Exception {
        if ( $e instanceof CheckoutException ) {
            return $e;
        }

        $this->log( 'The gift cards could not be reserved', $e );

        // phpcs:ignore WordPress.Security.EscapeOutput -- WooCommerce escapes the message when it is shown
        return new CheckoutException( $this->get_customer_message( $e ) );
    }

    private function get_customer_message( \Throwable $e ): string {
        return ProviderException::from( $e )->category === ErrorCategory::Refused
            ? 'Gifty: ' . $e->getMessage()
            : $this->get_unavailable_message();
    }

    public function get_unavailable_message(): string {
        return __( 'We couldn\'t check your gift card right now. Please try again shortly.', 'gifty-woocommerce' );
    }

    private function get_too_many_attempts_message(): string {
        return __( 'Too many attempts. Please try again in a few minutes.', 'gifty-woocommerce' );
    }

    private function log( string $message, \Throwable $e ): void {
        wc_get_logger()->warning(
            sprintf( '%s: %s in %s:%d', $message, $e->getMessage(), $e->getFile(), $e->getLine() ), [ 'source' => 'gifty' ]
        );
    }
}
