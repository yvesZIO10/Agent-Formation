<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\WorkspaceKnowledgeAvailabilityService;
use User\Domain\Entities\UserEntity;

/** Safe, content-free availability used by the ordinary Chat UI. */
#[Route(path: '/capability', method: RequestMethod::GET)]
final class ReadWorkspaceKnowledgeCapabilityRequestHandler extends KnowledgeCapabilityApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $access,
        private WorkspaceKnowledgeAvailabilityService $availability,
        private \Rag\Application\Security\ApprovedKnowledgeModelPolicy $models,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );

        $status = $this->availability->status($actor, $workspace);
        $model = $request->getQueryParams()['model'] ?? null;
        if ($status['status'] === 'ready' && $model !== null
            && (!is_string($model) || !$this->models->allows(new \Ai\Domain\ValueObjects\Model($model)))) {
            $status['status'] = 'action_required';
            $status['reason'] = 'KNOWLEDGE_MODEL_NOT_APPROVED';
            $status['action'] = null;
        }
        return new JsonResponse($status, headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
