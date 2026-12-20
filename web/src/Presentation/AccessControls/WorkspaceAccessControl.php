<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Exception;
use Learning\Application\PurchaseAccess;
use LogicException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

class WorkspaceAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private WorkspaceScope $scope,
        private PurchaseAccess $purchases,
    ) {
    }

    /**
     * For the screens of the learner: a member of the company, or a buyer of the market place (lot 6, palier 6,
     * PR 3) who paid this course; with no course (a video, a file, a certificate), any course of this company, the
     * catalogue then opening its contents lesson by lesson. Anyone else gets a 404, as for a company that does not
     * exist.
     */
    public function getLearningWorkspace(UserEntity $user, ?string $workspace, ?string $courseId = null): WorkspaceEntity
    {
        try {
            return $this->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $workspace);
        } catch (NotFoundException $none) {
            $found = $workspace === null ? null : $this->getWorkspace($workspace);
            if ($found === null || !$this->purchases->bought($user, $found, $courseId)) {
                throw $none;
            }
            $this->scope->enter($found, $user);

            return $found;
        }
    }

    /**
     * @throws NoHandlerFoundException
     * @throws NotFoundException
     * @throws Exception
     * @throws LogicException
     * @throws HttpException
     */
    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|WorkspaceEntity|null $workspace
    ): void {
        $this->getGrantedWorkspace($permission, $user, $workspace);
    }

    /**
     * A stranger to the workspace gets 404, a member without the right 403.
     * Once granted, the workspace is the current one: the handler reads and
     * writes its data, and no other's.
     *
     * @param string|WorkspaceEntity|null $workspace Null when the request has
     *     no workspace of the user, for one naming a workspace of someone else.
     */
    public function getGrantedWorkspace(
        Permission $permission,
        UserEntity $user,
        string|WorkspaceEntity|null $workspace
    ): WorkspaceEntity {
        if ($workspace === null) {
            throw new NotFoundException();
        }

        if (is_string($workspace)) {
            $workspace = $this->getWorkspace($workspace);
        }

        $role = $this->roleOf($user, $workspace);

        if ($role === null) {
            throw new NotFoundException();
        }

        $isGranted = match ($permission) {
            Permission::WORKSPACE_READ => true,
            Permission::TEAM_READ, Permission::TRAINING_REQUEST => $role !== WorkspaceMembershipRole::LEARNER,
            Permission::WORKSPACE_MANAGE => $role->canManage(),
            Permission::WORKSPACE_OWNER => $role === WorkspaceMembershipRole::OWNER,
        };

        if (!$isGranted) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $this->scope->enter($workspace, $user);

        return $workspace;
    }

    public function roleOf(UserEntity $user, WorkspaceEntity $workspace): ?WorkspaceMembershipRole
    {
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null) {
            return null;
        }
        // In Learner view (or inside a personal workspace with no company), treat the user
        // strictly as a regular company member (`learner`) — zero creator/admin privileges.
        if ($this->scope->isLearnerView() || $workspace->isPersonal()) {
            return WorkspaceMembershipRole::LEARNER;
        }

        return $role;
    }

    /**
     * The teams whose learning this person follows (lot 6, palier 7, PR 4): null for the whole company (owner,
     * admin, creator); the teams they lead, for a learner marked lead; refused to anyone else. The mark only adds.
     *
     * @return list<TeamEntity>|null
     * @throws HttpException
     */
    public function followedTeams(UserEntity $user, WorkspaceEntity $workspace): ?array
    {
        $role = $this->roleOf($user, $workspace);
        if ($role !== null && $role !== WorkspaceMembershipRole::LEARNER) {
            return null;
        }
        $led = $role === null ? [] : $workspace->teamsLedBy($user->getId());
        if ($led === []) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return $led;
    }

    public function canManageWorkspace(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        return $this->roleOf($user, $workspace)?->canManage() === true;
    }

    /**
     * @throws NoHandlerFoundException
     * @throws NotFoundException
     */
    private function getWorkspace(string $id): WorkspaceEntity
    {
        try {
            $cmd = new ReadWorkspaceCommand($id);

            /** @var WorkspaceEntity */
            $workspace = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        return $workspace;
    }
}
