<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use Exception;
use Throwable;

class UsageLimitException extends Exception
{
    public function __construct(
        string $message = 'Usage limit reached for this period.',
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
