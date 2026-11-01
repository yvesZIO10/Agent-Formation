<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Router\Attributes\Path;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path('/work-folder-tasks')]
abstract class WorkFolderTaskObjectsApi extends Api
{
    use AuthorizesWorkFolderAccess;

    protected function findTask(
        ServerRequestInterface $request,
        WorkFolderTaskRepositoryInterface $tasks,
        Permission $permission = Permission::WORK_FOLDER_READ
    ): WorkFolderTaskEntity {
        $task = $this->locateTask($request, $tasks);
        // Checked on the task's own folder (29/10): any member of the space
        // used to change or delete a task in a folder they cannot see.
        $this->denyUnlessWorkFolderGranted($permission, $request, $task->getFolder());

        return $task;
    }

    /** The person given the task only needs to see its folder to move it on. */
    protected function findTaskToUpdate(
        ServerRequestInterface $request,
        WorkFolderTaskRepositoryInterface $tasks,
    ): WorkFolderTaskEntity {
        $task = $this->locateTask($request, $tasks);
        $user = $request->getAttribute(UserEntity::class);
        $isAssignee = $user instanceof UserEntity
            && $task->getAssignee()?->getId()->equals($user->getId()) === true;
        $this->denyUnlessWorkFolderGranted(
            $isAssignee ? Permission::WORK_FOLDER_READ : Permission::WORK_FOLDER_EDIT,
            $request,
            $task->getFolder(),
        );

        return $task;
    }

    private function locateTask(
        ServerRequestInterface $request,
        WorkFolderTaskRepositoryInterface $tasks,
    ): WorkFolderTaskEntity {
        try {
            $task = $tasks->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderTaskNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$task->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        return $task;
    }
}
