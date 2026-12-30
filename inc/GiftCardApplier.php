<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

use Gifty\Client\Exceptions\ApiException;
use Gifty\Client\Exceptions\InvalidIdentifierException;
use Gifty\Client\Resources\GiftCard;
use Gifty\WooCommerce\Ledger\LedgerException;
use Gifty\WooCommerce\Ledger\OrderLedger;
use Gifty\WooCommerce\Migration\Migrator;
use Gifty\WooCommerce\Provider\GiftyApi;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Looks up customer-entered gift card codes against GiftyApi (with rate limiting and negative caching)
 * and validates/applies them to the WooCommerce session.
 */
class GiftCardApplier {
    // Reject obviously short inputs locally without consuming Gifty API calls or rate-limit quota.
    const MIN_CODE_LENGTH = 8;

    private GiftyApi $api;
    private OrderLedger $ledger;
    private bool $is_accepting_gift_cards;
    private GiftCardManager $gift_card_manager;
    private RateLimiter $rate_limiter;

    /**
     * @param bool $is_accepting_gift_cards Whether the store's `gifty_accept_gift_cards` setting is enabled.
     */
    public function __construct( GiftyApi $api, OrderLedger $ledger, bool $is_accepting_gift_cards ) {
        $this->api = $api;
        $this->ledger = $ledger;
        $this->is_accepting_gift_cards = $is_accepting_gift_cards;
        $this->gift_card_manager = new GiftCardManager();
        $this->rate_limiter = new RateLimiter();
    }

    /**
     * Retrieve a gift card from the Gifty API. Codes that don't exist are remembered to prevent unnecessary API calls.
     *
     * @param string $code
     *
     * @return WP_Error|GiftCard
     */
    public function find( string $code ): WP_Error|GiftCard {
        if ( strlen( $code ) < self::MIN_CODE_LENGTH ) {
            return new WP_Error( 400, __( 'Please enter a valid gift card code.', 'gifty-woocommerce' ) );
        }

        if ( ! $this->is_accepting_gift_cards || ! Migrator::is_ledger_ready() ) {
            return $this->get_unavailable_error();
        }

        $cache_key = 'gifty_unknown_gift_card_' . md5( $code );
        $not_found = new WP_Error( 404, __( 'This gift card does not exist.', 'gifty-woocommerce' ) );

        if ( get_transient( $cache_key ) !== false ) {
            return $not_found;
        }

        if ( ! $this->rate_limiter->is_lookup_allowed() ) {
            return new WP_Error( 429, __( 'Too many attempts. Please try again in a few minutes.', 'gifty-woocommerce' ) );
        }

        try {
            return $this->api->get_gift_card( $code );
        } catch ( ApiException $e ) {
            // InvalidIdentifierException rejects malformed codes (e.g. '..') locally; treat the same as 404.
            if ( $e->getCode() !== 404 && ! $e instanceof InvalidIdentifierException ) {
                wc_get_logger()->error( 'Gift card lookup failed: ' . $e->getMessage(), [ 'source' => 'gifty' ] );

                return $this->get_unavailable_error();
            }

            set_transient( $cache_key, 'yes', 15 * MINUTE_IN_SECONDS );

            return $not_found;
        }
    }

    /**
     * Apply a gift card to the cart
     *
     * @param GiftCard $gift_card
     * @param string $code
     *
     * @return WP_Error|null The reason why the gift card can't be used, or null when it is applied
     */
    public function apply( GiftCard $gift_card, string $code ): ?WP_Error {
        if ( $gift_card->getCurrency() !== get_woocommerce_currency() ) {
            return new WP_Error(
                'gifty_currency',
                sprintf(
                    /* translators: %s: currency code */
                    __( 'This gift card can only be used for payments in %s.', 'gifty-woocommerce' ),
                    $gift_card->getCurrency()
                )
            );
        }

        if ( $this->gift_card_manager->session_has_gift_card( $gift_card->getId() ) ) {
            return new WP_Error( 'gifty_applied', __( 'This gift card has already been applied.', 'gifty-woocommerce' ) );
        }

        if ( ! $gift_card->isRedeemable() ) {
            return new WP_Error( 'gifty_balance', __( 'This gift card has no available balance.', 'gifty-woocommerce' ) );
        }

        // Fail fast if ledger tables are missing or unreadable (e.g. after a site migration) rather than failing at checkout.
        try {
            $this->ledger->check();
        } catch ( LedgerException $e ) {
            wc_get_logger()->error( 'A gift card could not be applied: ' . $e->getMessage(), [ 'source' => 'gifty' ] );

            return $this->get_unavailable_error();
        }

        $this->gift_card_manager->add_gift_card_to_session(
            new SessionGiftCard( $gift_card->getId(), $code, $gift_card->getBalance() / 100, 0 ),
            $gift_card->getCurrency()
        );

        return null;
    }

    private function get_unavailable_error(): WP_Error {
        return new WP_Error( 503, __( 'We couldn\'t check your gift card right now. Please try again shortly.', 'gifty-woocommerce' ) );
    }
}
