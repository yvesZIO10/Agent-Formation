<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use Workspace\Application\Commands\AcceptInvitationCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Exceptions\InvitationNotFoundException;

class AcceptInvitationCommandHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
    ) {
    }

    /**
     * @throws InvitationNotFoundException
     * @throws \Workspace\Domain\Exceptions\InvitationEmailMismatchException
     * @throws \Workspace\Domain\Exceptions\MemberCapExceededException
     */
    public function handle(AcceptInvitationCommand $cmd): WorkspaceEntity
    {
        // The invited person is not in the workspace yet: the token is the
        // only key to this row, whatever their current workspace.
        $invitation = $this->scope->global(
            fn() => $this->em->getRepository(WorkspaceInvitationEntity::class)->findOneBy([
                'tokenHash' => WorkspaceInvitationEntity::hashToken($cmd->token),
            ])
        ) ?? throw new InvitationNotFoundException(new Id());

        $ws = $invitation->getWorkspace();
        $this->scope->enter($ws, $cmd->user);

        // The lock orders concurrent acceptances, so that the member cap and
        // the single use hold for all of them. Not wrapInTransaction(): it
        // would close the entity manager on a refusal.
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->lock($ws, LockMode::PESSIMISTIC_WRITE);
            $ws->acceptInvitation($invitation, $cmd->user);
            $cmd->user->setCurrentWorkspace($ws);
            $this->em->flush();
            $connection->commit();
        } catch (Throwable $th) {
            $connection->rollBack();
            throw $th;
        }

        return $ws;
    }
}
