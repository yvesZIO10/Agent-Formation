<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Application\SharePoint\SharePointSourceStatusService;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

#[Route(path: '', method: RequestMethod::GET)]
final class ListSharePointSourcesRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointSourceScopeRepositoryInterface $sources,
        private SharePointSourceStatusService $status,
    ) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, (string) $request->getAttribute('workspace_id'));
        $items = [];
        foreach ($this->sources->listForWorkspace($workspace->getId()) as $source) {
            $status = $this->status->snapshot($source);
            $items[] = [
                'id' => (string) $source->getId(),
                'name' => $source->getDisplayName(),
                'library' => $source->getBinding()->getDrive()->getDisplayName(),
                'location' => $source->getBinding()->getDisplayPath(),
                'state' => $status['state'],
                'reason' => $status['reason'],
                'action' => $status['action'],
                'progress' => $status['progress'],
                'failure_counts' => $status['failure_counts'],
                'is_syncing' => $status['is_syncing'],
                'last_progress_at' => $status['last_progress_at'],
                'last_synced_at' => $source->getLastSyncedAt()?->format(DATE_ATOM),
            ];
        }
        return new JsonResponse(['workspace_name' => $workspace->getName()->value, 'sources' => $items], headers: ['Cache-Control' => 'no-store']);
    }
}
