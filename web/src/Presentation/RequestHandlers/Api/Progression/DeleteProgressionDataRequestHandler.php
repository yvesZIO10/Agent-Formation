<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\ProgressionDataDeletionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/data', method: RequestMethod::DELETE)]
class DeleteProgressionDataRequestHandler extends ProgressionApi implements RequestHandlerInterface
{
    public function __construct(
        private ProgressionDataDeletionService $deletion
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_DELETE, $request, $workspace);

        return new JsonResponse([
            'deleted' => true,
        ] + $this->deletion->deleteWorkspaceUserData($workspace, $user));
    }
}
