<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

use Shared\Domain\Exceptions\InvalidValueException;

final class UploadValidationException extends InvalidValueException
{
    /**
     * Every message of this exception is written for the person who chose
     * the file ("This file type is not allowed."), never an internal detail,
     * so a request handler may show it. Handlers must not surface caught
     * exception text in general; this accessor is the deliberate exception.
     */
    public function userMessage(): string
    {
        return $this->getMessage();
    }
}
