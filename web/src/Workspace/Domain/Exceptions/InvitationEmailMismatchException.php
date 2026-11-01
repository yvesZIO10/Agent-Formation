<?php

declare(strict_types=1);

namespace Workspace\Domain\Exceptions;

use Exception;

/** The invitation exists but this account cannot take it yet. */
class InvitationEmailMismatchException extends Exception
{
    public function __construct(
        public readonly string $invitedEmail,
        public readonly bool $unverified,
    ) {
        parent::__construct($unverified
            ? 'The invited email address is not verified yet.'
            : 'The invitation was sent to another email address.');
    }
}
