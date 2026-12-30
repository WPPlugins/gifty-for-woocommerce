<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Provider;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Normalized exception for Gifty API failures, pairing the localized message with an ErrorCategory
 * and an optional Retry-After delay (seconds) for backoff scheduling.
 */
class ProviderException extends \RuntimeException {
    public readonly ErrorCategory $category;

    // Optional Retry-After delay in seconds from the last HTTP response.
    public readonly ?int $retry_after;

    public function __construct( string $message, ErrorCategory $category, ?\Throwable $previous = null, ?int $retry_after = null ) {
        parent::__construct( $message, (int) $previous?->getCode(), $previous );

        $this->category = $category;
        $this->retry_after = $retry_after;
    }

    /**
     * Wrap any Throwable into a ProviderException (returning it unchanged if already wrapped).
     */
    public static function from( \Throwable $e, ?int $retry_after = null ): self {
        return $e instanceof self ? $e : new self( $e->getMessage(), ErrorCategory::from_exception( $e ), $e, $retry_after );
    }

    /**
     * The error of a request that is sent again because its first answer was lost. A refusal says nothing about the first request
     * then: that one can be executed, and even be the reason for the refusal. So the plugin has to search for it.
     */
    public static function from_repeated_request( \Throwable $e, ?int $retry_after = null ): self {
        $error = self::from( $e, $retry_after );

        return $error->category->is_certainly_not_executed()
            ? new self( $error->getMessage(), ErrorCategory::TemporaryApi, $e, $error->retry_after )
            : $error;
    }
}
