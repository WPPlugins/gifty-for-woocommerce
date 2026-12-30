<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Provider;

use Gifty\Client\Exceptions\ApiException;
use Gifty\Client\Exceptions\ConnectionException;
use Gifty\Client\Exceptions\InvalidIdentifierException;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Classifies Gifty API and transport failures into uniform handling categories
 * shared by checkout, payment confirmation, and refund flows.
 */
enum ErrorCategory: string {
    // Transport/network failure before a complete HTTP response was received; remote state is unknown.
    case Connection = 'connection';

    // Transient server or rate-limit failure (408, 409, 425, 429, 5xx, or unexpected status); remote state may be unknown.
    case TemporaryApi = 'temporary_api';

    // Authentication or permission rejection (401/403, e.g. invalid API key or refunds disabled); request was not executed.
    case AuthConfig = 'auth_config';

    // Permanent client/business rejection (other 4xx or invalid identifier, e.g. insufficient balance); request was not executed.
    case Refused = 'refused';

    public static function from_exception( \Throwable $e ): self {
        // Check ConnectionException before reading getCode(): its code is a cURL errno, not an HTTP status.
        if ( $e instanceof ConnectionException ) {
            return self::Connection;
        }

        // Rejected locally by the SDK before any HTTP request is sent.
        if ( $e instanceof InvalidIdentifierException ) {
            return self::Refused;
        }

        $status = $e instanceof ApiException ? (int) $e->getCode() : 0;

        return match ( true ) {
            in_array( $status, [ 401, 403 ], true ) => self::AuthConfig,
            in_array( $status, [ 408, 409, 425, 429 ], true ) => self::TemporaryApi,
            $status >= 400 && $status < 500 => self::Refused,
            default => self::TemporaryApi,
        };
    }

    /**
     * Whether Gifty definitely rejected the request before mutating balances.
     * Only then is it safe to fail the operation or retry later with a new idempotency key.
     */
    public function is_certainly_not_executed(): bool {
        return $this === self::Refused || $this === self::AuthConfig;
    }
}
