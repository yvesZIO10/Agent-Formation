<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Easy\Http\Message\StatusCode;
use Throwable;

/**
 * The provider was never reached: DNS, TCP or TLS failed before any response.
 *
 * Distinct from AiProviderException, which means the provider answered and
 * refused. That difference is the whole point — a refusal will not resolve by
 * retrying, an unreachable host usually will, and telling the two apart is
 * what stops a local network fault from being investigated as a provider or
 * an application bug.
 *
 * 503 rather than 422: nothing is wrong with the request, an upstream
 * dependency is simply unavailable.
 */
final class AiProviderUnreachableException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            message: 'The AI provider could not be reached. Please try again.',
            statusCode: StatusCode::SERVICE_UNAVAILABLE,
            previous: $previous,
            errorCode: 'ai_provider_unreachable',
        );
    }
}
