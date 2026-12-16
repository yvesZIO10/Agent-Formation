<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\WorkspaceKnowledge;
use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Lists the company's Knowledge Base overview (storage stats, folders, items, creators, tags). */
#[Route(path: '/[uuid:id]/knowledge', method: RequestMethod::GET)]
class KnowledgeBaseRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
        private OrganizationRoles $orgRoles,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_KNOWLEDGE_BASE);
        $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';
        $isCreator = in_array($wsRole, ['owner', 'admin', 'creator'], true);
        $query = $request->getQueryParams();

        return new JsonResponse([
            'data' => $this->knowledge->overview(
                $workspace,
                [
                    'q' => is_string($query['q'] ?? null) ? $query['q'] : null,
                    'kind' => is_string($query['kind'] ?? null) ? $query['kind'] : null,
                    'folder_id' => is_string($query['folder_id'] ?? null) ? $query['folder_id'] : null,
                    'created_by' => is_string($query['created_by'] ?? null) ? $query['created_by'] : null,
                    'status' => is_string($query['status'] ?? null) ? $query['status'] : null,
                    'tag' => is_string($query['tag'] ?? null) ? $query['tag'] : null,
                    'sort' => is_string($query['sort'] ?? null) ? $query['sort'] : null,
                ],
                $isCreator ? null : $user,
                $this->orgRoles,
            ),
        ]);
    }
}
