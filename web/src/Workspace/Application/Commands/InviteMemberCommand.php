<?php

declare(strict_types=1);

namespace Workspace\Application\Commands;

use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Application\CommandHandlers\InviteMemberCommandHandler;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

#[Handler(InviteMemberCommandHandler::class)]
class InviteMemberCommand
{
    public Id $workspaceId;
    public Email $email;

    /** The name of who invites, said in the e-mail. */
    public ?string $invitedBy = null;

    public function __construct(
        string $workspaceId,
        string $email,
        public WorkspaceMembershipRole $role = WorkspaceMembershipRole::LEARNER,
    ) {
        $this->workspaceId = new Id($workspaceId);
        $this->email = new Email($email);
    }
}
