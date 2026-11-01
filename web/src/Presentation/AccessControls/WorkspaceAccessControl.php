<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Exception;
use LogicException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

class WorkspaceAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ?WorkspaceMembershipRepositoryInterface $memberships = null,
    ) {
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
        string|WorkspaceEntity $workspace
    ): void {
        $this->getGrantedWorkspace($permission, $user, $workspace);
    }

    public function getGrantedWorkspace(
        Permission $permission,
        UserEntity $user,
        string|WorkspaceEntity $workspace
    ): WorkspaceEntity {
        if (is_string($workspace)) {
            $workspace = $this->getWorkspace($workspace);
        }

        $membership = $this->memberships?->findForWorkspaceAndUser(
            $workspace->getId(),
            $user->getId(),
        );
        $isOwner = $workspace->getOwner()->getId()->equals($user->getId());
        $isMember = $isOwner || ($membership === null
            ? $workspace->hasUser($user)
            : $membership->isActive());

        if (!$isMember) {
            throw new NotFoundException();
        }

        $isGranted = match ($permission) {
            Permission::WORKSPACE_READ => true,
            Permission::WORKSPACE_MANAGE => $this->canManage($user, $workspace),
            Permission::WORKSPACE_OWNER => $isOwner,
            default => false
        };

        if (!$isGranted) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return $workspace;
    }

    private function canManage(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if (
            $workspace->getOwner()->getId()->getValue()->toString()
            === $user->getId()->getValue()->toString()
        ) {
            return true;
        }

        $membership = $this->memberships?->findForWorkspaceAndUser(
            $workspace->getId(),
            $user->getId(),
        );

        return $membership !== null
            && $membership->isActive()
            && $membership->getRole()->canManage();
    }

    public function canManageWorkspace(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        return $this->canManage($user, $workspace);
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
