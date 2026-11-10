<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Agent\Application\WorkstationRevocation;
use Billing\Application\Services\QuotaService;
use User\Domain\Repositories\UserRepositoryInterface;
use Billing\Domain\ValueObjects\Quota;
use Exception;
use Workspace\Application\Commands\DeleteWorkspaceUserCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class DeleteWorkspaceUserCommandHandler
{
    public function __construct(
        private WorkspaceRepositoryInterface $repo,
        private QuotaService $quotas,
        private UserRepositoryInterface $users,
        private WorkstationRevocation $workstations,
    ) {
    }

    /**
     * @throws WorkspaceNotFoundException
     * @throws WorkspaceUserNotFoundException
     * @throws Exception
     */
    public function handle(DeleteWorkspaceUserCommand $cmd): WorkspaceEntity
    {
        $ws = $this->repo->ofId($cmd->workspaceId);
        $ws->removeUser($cmd->userId);
        $this->quotas->release($ws, Quota::MEMBERS, 1);
        $this->workstations->revokeAllOf($ws, $this->users->ofId($cmd->userId));

        return $ws;
    }
}
