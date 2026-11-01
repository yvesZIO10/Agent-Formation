<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Workspace\Application\Commands\ReadInvitationCommand;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Exceptions\InvitationNotFoundException;

/** What a link stands for, before anyone has an account or a session. */
class ReadInvitationCommandHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
    ) {
    }

    /**
     * @return array{email:string,role:string,workspace:string}
     * @throws InvitationNotFoundException Unknown, used and expired read the same.
     */
    public function handle(ReadInvitationCommand $cmd): array
    {
        return $this->scope->global(function () use ($cmd): array {
            $invitation = $this->em->getRepository(WorkspaceInvitationEntity::class)->findOneBy([
                'tokenHash' => WorkspaceInvitationEntity::hashToken($cmd->token),
            ]);

            if ($invitation === null || $invitation->isExpired()) {
                throw new InvitationNotFoundException(new Id());
            }

            return [
                'email' => $invitation->getEmail()->value,
                'role' => $invitation->getRole()->value,
                'workspace' => $invitation->getWorkspace()->getName()->value,
            ];
        });
    }
}
