<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\UserResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** The people a task of this folder can be given to: members who can see the folder (trou n°8). */
#[Route(path: '/assignees', method: RequestMethod::GET)]
class ListTaskAssigneesRequestHandler extends WorkFolderTasksApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private TaskAssignee $assignees,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);

        $people = [];
        foreach ($this->assignees->candidates($folder) as $user) {
            // The e-mail tells two people of the same name apart, as in the share panel.
            $people[] = (new UserResource($user))->jsonSerialize() + ['email' => $user->getEmail()->value];
        }

        return new JsonResponse(['object' => 'list', 'data' => $people]);
    }
}
