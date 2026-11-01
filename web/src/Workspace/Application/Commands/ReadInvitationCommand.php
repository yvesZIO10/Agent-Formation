<?php

declare(strict_types=1);

namespace Workspace\Application\Commands;

use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Application\CommandHandlers\ReadInvitationCommandHandler;

#[Handler(ReadInvitationCommandHandler::class)]
class ReadInvitationCommand
{
    public function __construct(public string $token)
    {
    }
}
