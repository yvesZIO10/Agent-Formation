<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use DomainException;

/**
 * Nothing covers the action: it is refused before it starts, as in Avatawork. `member`: the company has credit, but
 * this member reached the cap the owner set for them (crédit unifié, PR 4b).
 */
final class InsufficientCreditsException extends DomainException
{
    public function __construct(public readonly float $needed = 0.0, public readonly float $available = 0.0, public readonly bool $member = false)
    {
        parent::__construct($member ? 'Your credit cap for these 30 days is reached.' : 'The credit of the company is used up.');
    }
}
