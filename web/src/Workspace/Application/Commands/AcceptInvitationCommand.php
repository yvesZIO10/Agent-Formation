<?php

declare(strict_types=1);

namespace Workspace\Application\Commands;

use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Application\CommandHandlers\AcceptInvitationCommandHandler;

#[Handler(AcceptInvitationCommandHandler::class)]
class AcceptInvitationCommand
{
    public function __construct(
        public UserEntity $user,
        public string $token,
    ) {
    }
}
