<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use Exception;
use Throwable;

class AccountDeletionBlockedException extends Exception
{
    public function __construct(
        string $message = 'Account deletion is not allowed.',
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
