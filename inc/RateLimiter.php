<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Per-visitor and shop-wide rate limiter for gift card code lookups and checkout payment attempts,
 * backed by WooCommerce's `wc_rate_limits` table so a single visitor cannot exhaust the shop's Gifty API quota.
 */
class RateLimiter {
    const PER_VISITOR_PER_MINUTE = 10;

    // Cap total gift cards checked per minute because each card triggers multiple Gifty API requests.
    const PAYMENT_CARDS_PER_VISITOR_PER_MINUTE = 30;

    // Global lookup caps across all visitors to protect against distributed code-guessing bursts.
    const PER_SHOP_PER_MINUTE = 60;
    const PER_SHOP_PER_HOUR = 1200;

    public function is_lookup_allowed(): bool {
        return $this->is_visitor_allowed( 'lookup', self::PER_VISITOR_PER_MINUTE ) &&
               $this->count( 'shop_minute', self::PER_SHOP_PER_MINUTE, MINUTE_IN_SECONDS ) &&
               $this->count( 'shop_hour', self::PER_SHOP_PER_HOUR, HOUR_IN_SECONDS );
    }

    /**
     * @param int $gift_cards The number of gift cards in the payment
     */
    public function is_payment_allowed( int $gift_cards ): bool {
        return $this->is_visitor_allowed( 'payment', self::PER_VISITOR_PER_MINUTE ) &&
               $this->is_visitor_allowed( 'payment_cards', self::PAYMENT_CARDS_PER_VISITOR_PER_MINUTE, $gift_cards );
    }

    private function is_visitor_allowed( string $action, int $limit, int $amount = 1 ): bool {
        // Use REMOTE_ADDR only (ignore spoofable proxy headers like X-Forwarded-For, matching WooCommerce core).
        $ip_address = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );

        if ( $ip_address === '' ) {
            return true;
        }

        // Anonymize IPv6 to its /64 subnet so rotating interface IDs cannot bypass per-visitor limits.
        if ( str_contains( $ip_address, ':' ) ) {
            $ip_address = wp_privacy_anonymize_ip( $ip_address );
        }

        $visitor = substr( wp_hash( $ip_address ), 0, 20 );

        return $this->count( $action . '_' . $visitor, $limit, MINUTE_IN_SECONDS, $amount );
    }

    /**
     * Atomically decrement a fixed-window counter in WooCommerce's `wc_rate_limits` table (auto-pruned by WC).
     *
     * WC_Rate_Limiter can only block for a number of seconds, and the rate limits of the Store API have one limit for
     * everything. Zero means that the limit is exceeded, so the counter never gets negative.
     *
     * @return bool True if the request is within `$limit` (also fails open if the counter cannot be read).
     */
    private function count( string $name, int $limit, int $seconds, int $amount = 1 ): bool {
        global $wpdb;

        $key = 'gifty_' . $name;
        $now = time();
        $remaining_at_start = max( 0, $limit + 1 - $amount );

        // Single upsert ensures concurrent requests are counted atomically; column order evaluates expiry before updating it.
        // phpcs:disable WordPress.DB -- A cached value would not count the other requests
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}wc_rate_limits (rate_limit_key, rate_limit_expiry, rate_limit_remaining)
                VALUES (%s, %d, %d)
                ON DUPLICATE KEY UPDATE
                    rate_limit_remaining = IF(rate_limit_expiry <= %d, %d, IF(rate_limit_remaining > %d, rate_limit_remaining - %d, 0)),
                    rate_limit_expiry = IF(rate_limit_expiry <= %d, %d, rate_limit_expiry)",
                $key,
                $now + $seconds,
                $remaining_at_start,
                $now,
                $remaining_at_start,
                $amount,
                $amount,
                $now,
                $now + $seconds
            )
        );

        $remaining = $wpdb->get_var(
            $wpdb->prepare( "SELECT rate_limit_remaining FROM {$wpdb->prefix}wc_rate_limits WHERE rate_limit_key = %s", $key )
        );

        // phpcs:enable

        return $remaining === null || (int) $remaining > 0;
    }
}
