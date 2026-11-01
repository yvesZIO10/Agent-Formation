<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Easy\Http\Message\StatusCode;
use Exception;
use Throwable;

class HttpException extends Exception
{
    /**
     * @param null|string $message
     * @param StatusCode $statusCode
     * @param null|string $param
     * @param null|Throwable $previous
     * @param array<string,mixed> $details
     * @return void
     */
    public function __construct(
        ?string $message = null,
        public readonly StatusCode $statusCode = StatusCode::UNPROCESSABLE_ENTITY,
        public readonly ?string $param = null,
        ?Throwable $previous = null,
        public readonly ?string $errorCode = null,
        public readonly array $details = [],
    ) {
        $message ??= match ($statusCode) {
            StatusCode::NOT_FOUND => 'Resource not found.',
            default => 'Request could not be processed.',
        };

        parent::__construct($message, $statusCode->value, $previous);
    }
}
