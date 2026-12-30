<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Provider;

use Gifty\Client\Exceptions\ApiException;
use Gifty\Client\HttpClient\GiftyHttpClient;
use Gifty\Client\HttpClient\GiftyHttpClientInterface;
use Gifty\Client\HttpClient\SupportsRequestHeaders;
use Psr\Http\Message\ResponseInterface;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Decorator around the SDK's GiftyHttpClient that adds plugin-level response inspection:
 * - Captures `Retry-After` headers for rate-limit backoff scheduling (Scheduler::get_retry_time()).
 * - Tracks 401 API key rejections in REJECTED_KEY_OPTION so PaymentNotices can alert the merchant.
 * - Guards against object-keyed validation error payloads that would crash the SDK's array-indexed error parser.
 * - Allows swapping the underlying transport via the `gifty_wc_http_client` filter in tests.
 */
final class HttpClient implements GiftyHttpClientInterface, SupportsRequestHeaders {
    // Option timestamp set on HTTP 401 and cleared on the next 2xx response; read by PaymentNotices.
    const REJECTED_KEY_OPTION = 'gifty_api_key_rejected_at';

    private GiftyHttpClientInterface $client;
    private ?int $retry_after = null;

    public function __construct( string $endpoint, int $timeout = 10, int $connectionTimeout = 2, array $headers = [] ) {
        $client = new GiftyHttpClient( $endpoint, $timeout, $connectionTimeout, $headers );

        // Allows tests to inject a fake HTTP client implementing both SDK interfaces.
        $replacement = apply_filters( 'gifty_wc_http_client', $client );

        $this->client = $replacement instanceof GiftyHttpClientInterface && $replacement instanceof SupportsRequestHeaders
            ? $replacement
            : $client;
    }

    public static function getClientName(): string {
        return GiftyHttpClient::getClientName();
    }

    public function setAccessToken( string $token ): void {
        $this->client->setAccessToken( $token );
    }

    public function request( string $method, string $path, array $options = [] ): ResponseInterface {
        return $this->requestWithHeaders( $method, $path, $options, [] );
    }

    public function requestWithHeaders( string $method, string $path, array $options, array $headers ): ResponseInterface {
        $this->retry_after = null;
        $response = $this->client->requestWithHeaders( $method, $path, $options, $headers );

        $retry_after = trim( $response->getHeaderLine( 'retry-after' ) );
        $this->retry_after = ctype_digit( $retry_after ) ? (int) $retry_after : null;

        $this->remember_api_key_status( $response->getStatusCode() );
        $this->check_errors( $response );

        return $response;
    }

    /**
     * @return int|null Seconds from the Retry-After header of the last response, if numeric.
     */
    public function get_retry_after(): ?int {
        return $this->retry_after;
    }

    /**
     * Catch error responses where `errors` is a JSON object (e.g. keyed by field name).
     * The SDK's AbstractService::parseApiResponse() indexes `$jsonObject->errors[0]` and would otherwise
     * fail with a PHP TypeError, losing the HTTP status code needed by ErrorCategory.
     *
     * @throws ApiException
     */
    private function check_errors( ResponseInterface $response ): void {
        $status = $response->getStatusCode();

        if ( $status < 400 ) {
            return;
        }

        $body = $response->getBody();
        $answer = json_decode( (string) $body );

        // The library reads the body again, from where the previous reader stopped
        if ( $body->isSeekable() ) {
            $body->rewind();
        }

        if ( ! is_object( $answer ) || ! is_object( $answer->errors ?? null ) ) {
            return;
        }

        $message = $answer->message ?? null;

        throw new ApiException(
            is_string( $message ) && $message !== '' ? $message : sprintf( 'Gifty answered with status %d', $status ), $status
        );
    }

    /**
     * Persist API key rejection state on 401 only (not 403, which can mean valid key with refunds disabled)
     * and clear it automatically once any 2xx response succeeds.
     */
    private function remember_api_key_status( int $status ): void {
        $is_rejected = get_option( self::REJECTED_KEY_OPTION ) !== false;

        if ( $status === 401 && ! $is_rejected ) {
            update_option( self::REJECTED_KEY_OPTION, time() );
        } elseif ( $status >= 200 && $status < 300 && $is_rejected ) {
            delete_option( self::REJECTED_KEY_OPTION );
        }
    }
}
