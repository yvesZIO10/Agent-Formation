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
use Rag\Application\Services\WorkspaceKnowledgeRetrievalService;
use User\Domain\Entities\UserEntity;

#[Route(path: '/search', method: RequestMethod::POST)]
final class SearchRagWorkspaceRequestHandler extends RagWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private WorkspaceKnowledgeRetrievalService $retrieval,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['query' => 'required|string|min:1|max:4000']);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        /** @var object{query:string} $body */
        $body = $request->getParsedBody();

        return new JsonResponse(
            $this->retrieval->search($actor, $workspace, $body->query)->jsonSerialize(),
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
