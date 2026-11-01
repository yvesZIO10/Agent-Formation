<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '', method: RequestMethod::PUT)]
final class ConfigureRagWorkspaceRequestHandler extends RagWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private RagControlPlaneService $controlPlane,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['enabled' => 'required|boolean']);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        /** @var object{enabled:bool} $body */
        $body = $request->getParsedBody();
        $connection = $this->controlPlane->configureWorkspace($workspace, $body->enabled);
        $this->audit?->recordBestEffort(
            'rag.workspace_configuration_changed',
            'success',
            'user',
            (string) $actor->getId(),
            'rag_workspace_connection',
            (string) $connection->getId(),
            (string) $workspace->getId(),
            ['enabled' => $body->enabled],
        );

        return new JsonResponse([
            'enabled' => $connection->isEnabled(),
            'status' => $connection->getStatus()->value,
            'region' => $connection->getRegion(),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
