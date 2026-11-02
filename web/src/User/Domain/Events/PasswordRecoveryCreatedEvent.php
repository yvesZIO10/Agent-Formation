<?php

declare(strict_types=1);

namespace User\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use User\Infrastructure\Listeners\SendPasswordRecoveryEmail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\RecoveryToken;

#[Listener(SendPasswordRecoveryEmail::class)]
class PasswordRecoveryCreatedEvent extends AbstractUserEvent
{
    public function __construct(
        UserEntity $user,
        public readonly RecoveryToken $token,
    ) {
        parent::__construct($user);
    }
}
