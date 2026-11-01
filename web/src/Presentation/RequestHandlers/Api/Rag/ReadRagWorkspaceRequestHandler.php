<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use User\Domain\Entities\UserEntity;

#[Route(path: '', method: RequestMethod::GET)]
final class ReadRagWorkspaceRequestHandler extends RagWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private RagControlPlaneService $controlPlane,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );

        $status = $this->controlPlane->workspaceStatus($workspace, $actor);
        $status['can_manage'] = true;

        return new JsonResponse($status, headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
