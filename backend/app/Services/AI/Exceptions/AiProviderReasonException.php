<?php

namespace App\Services\AI\Exceptions;

use Throwable;

/**
 * A permanent provider failure that also carries the provider's structured reason
 * (block / finish reason, or error reason), so callers never have to parse the message.
 */
class AiProviderReasonException extends AiNonRetryableException
{
    public function __construct(
        public readonly string $providerReason,
        string $message = '',
        ?int $httpStatus = null,
        string $errorCode = 'AI_PROVIDER_ERROR',
        ?int $retryAfterSeconds = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $errorCode, $retryAfterSeconds, $previous);
    }
}
