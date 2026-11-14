<?php

declare(strict_types=1);

namespace Learning\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use Learning\Domain\Entities\AssignmentEntity;
use Learning\Infrastructure\Listeners\SendAssignmentEmail;
use User\Domain\Entities\UserEntity;

/** A person reached by an assignment, for the first time. */
#[Listener(SendAssignmentEmail::class)]
final class AssignmentReceivedEvent
{
    public function __construct(
        public readonly AssignmentEntity $assignment,
        public readonly UserEntity $user,
    ) {
    }
}
