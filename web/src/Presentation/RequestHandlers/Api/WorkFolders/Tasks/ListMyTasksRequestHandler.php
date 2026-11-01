<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « My tasks » (trou n°8): the open tasks I must do in this workspace, every folder I can still see,
 * the earliest due date first and those without one last.
 */
#[Route(path: '/mine', method: RequestMethod::GET)]
class ListMyTasksRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    // ponytail: one page of 200 open tasks, no paging; add the cursor when someone owns more.
    private const LIMIT = 200;

    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private TaskAssignee $assignees,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $mine = [];
        $tasks = $this->tasks->filterByWorkspace($workspace)->filterByAssignee($user->getId())->open()
            ->setMaxResults(new MaxResults(self::LIMIT));
        foreach ($tasks as $task) {
            $folder = $task->getFolder();
            if (!$folder->isTrashed() && $this->assignees->canBeAssigned($user, $folder)) {
                $mine[] = $task;
            }
        }

        $order = static fn (WorkFolderTaskEntity $task): array
            => [$task->getDueAt() === null, $task->getDueAt()?->getTimestamp(), $task->getSortOrder()];
        usort($mine, static fn (WorkFolderTaskEntity $left, WorkFolderTaskEntity $right): int
            => $order($left) <=> $order($right));

        $res = new ListResource();
        foreach ($mine as $task) {
            $res->pushData(new WorkFolderTaskResource($task, $user));
        }

        return new JsonResponse($res);
    }
}
