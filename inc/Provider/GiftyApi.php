<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Provider;

use Gifty\Client\Exceptions\ApiException;
use Gifty\Client\GiftyClient;
use Gifty\Client\RequestOptions;
use Gifty\Client\Resources\GiftCard;
use Gifty\Client\Resources\Transaction;
use Gifty\Client\Services\AbstractService;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Thin facade around the Gifty PHP SDK for all gift card balance and transaction operations.
 *
 * Balance-mutating requests (redeem, capture, refund) require a caller-persisted idempotency key.
 * For redeem and refund, that key is also embedded in the comment/reason_description so a lost response
 * can still be reconciled later via find_redeem() or get_refunds().
 */
class GiftyApi {
    const ENDPOINT = 'https://api.gifty.nl/v1/';

    // Gifty retains idempotency responses for 24 hours; after that a reused key would re-execute the operation.
    const IDEMPOTENCY_KEY_LIFETIME = DAY_IN_SECONDS;

    // Pagination bounds when scanning a gift card's transaction history (newest to oldest) in find_redeem().
    const LOOKUP_PAGE_SIZE = 100;
    const LOOKUP_MAX_PAGES = 10;

    private string $api_key;
    private ?GiftyClient $client = null;
    private ?HttpClient $http_client = null;

    public function __construct( string $api_key ) {
        $this->api_key = $api_key;
    }

    /**
     * The SDK client, backed by our HttpClient wrapper (which tracks Retry-After and 401 status).
     *
     * Created with the first request to Gifty. This class exists on every page of the shop, before the language of the
     * visitor is known.
     */
    private function get_client(): GiftyClient {
        return $this->client ??= new GiftyClient( $this->api_key, [], $this->get_http_client() );
    }

    /**
     * Knows the API key itself, because get_refunds() uses it without the SDK client.
     */
    private function get_http_client(): HttpClient {
        if ( $this->http_client === null ) {
            $this->http_client = new HttpClient( self::ENDPOINT, 10, 2, $this->get_headers() );
            $this->http_client->setAccessToken( $this->api_key );
        }

        return $this->http_client;
    }

    /**
     * The SDK also calls an API key invalid when Gifty can't be reached, so this sends the request itself
     *
     * @throws ApiException When it is not known whether Gifty accepts the API key
     */
    public function is_key_valid(): bool {
        try {
            $this->get_client()->locations->all();

            return true;
        } catch ( ApiException $e ) {
            return ErrorCategory::from_exception( $e ) === ErrorCategory::AuthConfig ? false : throw $e;
        }
    }

    private function get_headers(): array {
        return [
            // Gifty expects a 2-letter ISO 639-1 language code (e.g. "nl" rather than "nl_NL_formal").
            'Accept-Language' => strtolower( substr( get_locale(), 0, 2 ) ),
            'Accept' => 'application/json',
            'User-Agent' => sprintf(
                'Gifty/Gifty-WooCommerce/%s/WooCommerce/%s/PHP/%s',
                WC_Gifty()->get_plugin_version(),
                WC_VERSION,
                PHP_VERSION
            ),
        ];
    }

    /**
     * @return int|null Seconds from the Retry-After header of the last response, if present.
     */
    public function get_retry_after(): ?int {
        return $this->http_client?->get_retry_after();
    }

    /**
     * @throws ApiException
     */
    public function get_gift_card( string $code ): GiftCard {
        return $this->get_client()->giftCards->get( $code );
    }

    /**
     * Reserve (uncaptured redeem) an amount on a gift card, embedding $key in `comment` for lost-response recovery.
     *
     * @throws ApiException
     */
    public function redeem( string $code, int $amount_cents, string $currency, int $order_id, string $key ): Transaction {
        return $this->get_client()->giftCards->redeem(
            $code,
            [
                'amount' => $amount_cents,
                'currency' => $currency,
                'capture' => false,
                'comment' => sprintf( 'WooCommerce #%d (%s)', $order_id, $key ),
            ],
            new RequestOptions( $key )
        );
    }

    /**
     * A transaction stays available after it is charged or released. When Gifty does not know it, for example because the shop uses
     * the API key of another account now, nothing is certain about the reservation. So that is an error like any other.
     *
     * @throws ApiException
     */
    public function get_transaction( string $transaction_id ): Transaction {
        return $this->get_client()->transactions->get( $transaction_id );
    }

    /**
     * Finalize (capture) an existing reservation.
     *
     * @throws ApiException
     */
    public function capture( string $transaction_id, string $key ): Transaction {
        return $this->get_client()->transactions->capture( $transaction_id, [], new RequestOptions( $key ) );
    }

    /**
     * Release an uncaptured reservation.
     * The Gifty API ignores idempotency keys on DELETE; callers reconcile lost responses via get_transaction().
     *
     * @throws ApiException
     */
    public function release( string $transaction_id ): Transaction {
        return $this->get_client()->transactions->release( $transaction_id );
    }

    /**
     * Refund a captured transaction (full or partial), appending $key to `reason_description` for reconciliation.
     *
     * @throws ApiException
     */
    public function refund( string $transaction_id, int $amount_cents, string $currency, string $reason, string $key ): Transaction {
        // Reserve room at the end of the 1,000-char limit so the correlation key is never truncated.
        $reference = sprintf( '(%s)', $key );
        $reason = trim( mb_substr( trim( $reason ), 0, 1000 - strlen( $reference ) - 1 ) . ' ' . $reference );

        return $this->get_client()->transactions->refund(
            $transaction_id,
            [
                'amount' => $amount_cents,
                'currency' => $currency,
                'reason' => 'CUSTOMER_REQUEST',
                'reason_description' => $reason,
            ],
            new RequestOptions( $key )
        );
    }

    /**
     * Scan a gift card's recent transactions to recover a reservation whose redeem() response was lost.
     *
     * @param string $gift_card_id Gifty gift card ID (gc_...).
     * @param string $key          Idempotency key embedded in the transaction description by redeem().
     * @param int    $since        Unix timestamp when the redeem request was initiated; older pages are skipped.
     *
     * @return Transaction|null Matching transaction, or null if the search reached $since without finding it.
     * @throws ApiException     If the API fails or LOOKUP_MAX_PAGES is exhausted without certainty.
     */
    public function find_redeem( string $gift_card_id, string $key, int $since ): ?Transaction {
        $query = [ 'giftcard' => $gift_card_id, 'limit' => self::LOOKUP_PAGE_SIZE ];

        for ( $page = 0; $page < self::LOOKUP_MAX_PAGES; $page++ ) {
            $transactions = $this->get_client()->transactions->all( $query )->getArrayCopy();

            foreach ( $transactions as $transaction ) {
                if ( $transaction->getType() === 'redeem' && str_contains( (string) $transaction->getDescription(), $key ) ) {
                    return $transaction;
                }
            }

            if ( count( $transactions ) < self::LOOKUP_PAGE_SIZE ) {
                return null;
            }

            $oldest = end( $transactions );
            $created_at = strtotime( (string) $oldest->getCreatedAt() );

            // Allow a 1-hour buffer for clock skew between the store server and Gifty.
            if ( $created_at !== false && $created_at < $since - HOUR_IN_SECONDS ) {
                return null;
            }

            $query['cursor_before'] = $oldest->getId();
        }

        throw new ApiException( 'The gift card has too many transactions to find the reservation' );
    }

    /**
     * Fetch the refunds of a transaction (`?include=refunds`).
     * Uses an inline AbstractService adapter until the Gifty PHP SDK supports query parameters on transactions->get().
     *
     * @return array<array{id: string, reason_description: string}>
     * @throws ApiException
     */
    public function get_refunds( string $transaction_id ): array {
        $service = new class( $this->get_http_client() ) extends AbstractService {
            protected const API_PATH = 'transactions';

            protected function getResourceClassPath(): string {
                return Transaction::class;
            }

            public function get_with_refunds( string $transaction_id ): array {
                return $this->parseApiResponse( $this->sendRequest(
                    'GET',
                    $this->buildApiPath( [ $transaction_id ] ),
                    [ 'query' => [ 'include' => 'refunds' ] ]
                ) );
            }
        };

        $data = $service->get_with_refunds( $transaction_id );

        return array_map( fn( object $refund ): array => [
            'id' => (string) ( $refund->id ?? '' ),
            'reason_description' => (string) ( $refund->reason_description ?? '' ),
        ], (array) ( $data['refunds'] ?? [] ) );
    }
}
