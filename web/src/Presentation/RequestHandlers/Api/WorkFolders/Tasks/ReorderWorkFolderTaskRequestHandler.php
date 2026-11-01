<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

#[Route(path: '/[uuid:id]/reorder', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/reorder', method: RequestMethod::POST)]
class ReorderWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'sort_order' => 'required|integer',
        ]);

        $task = $this->findTask($request, $this->tasks, Permission::WORK_FOLDER_EDIT);
        $payload = (object) $request->getParsedBody();
        $task->setSortOrder((int) $payload->sort_order);

        $this->tasks->flush();

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
    }
}
