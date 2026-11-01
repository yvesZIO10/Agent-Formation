<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse(
            new WorkFolderTaskResource(
                $this->findTask($request, $this->tasks, Permission::WORK_FOLDER_READ),
                $user
            )
        );
    }
}
