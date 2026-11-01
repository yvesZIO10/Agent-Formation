<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use DomainException;

final class ContactEmailUnavailableException extends DomainException
{
    public function __construct()
    {
        parent::__construct('A verified contact email is required for this operation.');
    }
}
