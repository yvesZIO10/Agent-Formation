<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\OnboardingRules;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use Workspace\Application\Commands\AcceptInvitationCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Exceptions\InvitationNotFoundException;
use Workspace\Domain\Exceptions\MemberCapExceededException;

class AcceptInvitationCommandHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private QuotaService $quotas,
        private ?OnboardingRules $onboardingRules = null,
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
            $joins = !$ws->hasUser($cmd->user);
            $ws->acceptInvitation($invitation, $cmd->user);
            if ($joins && !$this->quotas->consume($ws, Quota::MEMBERS, 1)) {
                throw new MemberCapExceededException();
            }
            $cmd->user->setCurrentWorkspace($ws);
            $this->em->flush();
            $connection->commit();
        } catch (Throwable $th) {
            $connection->rollBack();
            throw $th;
        }

        // Lot 14, PR 14.3 (Brief C3): Apply workspace-wide automatic onboarding rules idempotently.
        if ($joins) {
            $this->onboardingRules?->applyForUser($ws, $cmd->user, null);
        }

        return $ws;
    }
}
