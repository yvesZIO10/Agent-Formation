<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Easy\Http\Message\StatusCode;
use Throwable;

final class AiProviderException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            message: 'The AI provider could not complete this request.',
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            previous: $previous,
            errorCode: 'ai_provider_error',
        );
    }
}
