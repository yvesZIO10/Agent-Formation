<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFolderTasksRequestHandler extends WorkFolderTasksApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        if ($folder->getType() !== WorkFolderType::PROJECT) {
            throw new ValidationException('Tasks are only available inside project folders.', 'folder_id');
        }

        $queryParams = $request->getQueryParams();
        $params = (object) $queryParams;
        $tasks = $this->tasks->filterByFolder($folder);

        if (property_exists($params, 'status') && $params->status) {
            $tasks = $tasks->filterByStatus(WorkFolderTaskStatus::from($params->status));
        } elseif (property_exists($params, 'open') && (string) $params->open === '1') {
            $tasks = $tasks->open();
        }

        $pagination = CollectionCursorPagination::fromParams($queryParams);
        $tasks = $tasks->setMaxResults(new MaxResults($pagination->fetchLimit()));
        $page = $pagination->page($tasks->manualOrder());

        $res = new ListResource(meta: $page['meta']);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        foreach ($page['items'] as $task) {
            $res->pushData(new WorkFolderTaskResource($task, $user));
        }

        return new JsonResponse($res);
    }
}
