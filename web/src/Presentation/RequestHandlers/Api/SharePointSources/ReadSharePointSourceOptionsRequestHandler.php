<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Lightweight, presentation-safe options for the ordinary Sources picker. */
#[Route(path: '/options', method: RequestMethod::GET)]
final class ReadSharePointSourceOptionsRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private SharePointBindingRepositoryInterface $bindings,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );

        $connection = null;
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $candidate) {
            if ($candidate->isActive()) {
                $connection = $candidate;
                break;
            }
        }
        if ($connection === null) {
            return new JsonResponse([
                'status' => 'not_connected',
                'connection' => null,
                'sites' => [],
            ], headers: ['Cache-Control' => 'no-store']);
        }

        $identity = $this->identities->findForWorkspaceConnectionAndUser(
            $workspace->getId(),
            $connection,
            $operator,
        );
        $clientId = $connection->getDelegatedClientId();
        $credential = $identity === null || !$identity->isActive() || $clientId === null
            ? null
            : $this->credentials->findForWorkspaceIdentityAndApplication(
                $workspace->getId(),
                $connection,
                $identity,
                $clientId,
            );
        $items = [];
        foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
            $drive = $this->drives->findForWorkspaceSite($workspace->getId(), $site);
            $siteBindings = [];
            foreach ($this->bindings->listForWorkspaceSite($workspace->getId(), $site->getId()) as $binding) {
                $siteBindings[] = [
                    'id' => (string) $binding->getId(),
                    'work_folder_id' => (string) $binding->getWorkFolder()->getId(),
                    'drive_id' => (string) $binding->getDrive()->getId(),
                    'root_item_id' => $binding->getFolderItemId(),
                    'display_path' => $binding->getDisplayPath(),
                ];
            }
            $items[] = [
                'id' => (string) $site->getId(),
                'hostname' => $site->getHostname(),
                'web_url' => $site->getWebUrl(),
                'state' => $site->getState()->value,
                'drive' => $drive === null ? null : [
                    'id' => (string) $drive->getId(),
                    'name' => $drive->getDisplayName(),
                    'state' => $drive->getState()->value,
                    'root_item_id' => $drive->getRootItemId(),
                ],
                'bindings' => $siteBindings,
            ];
        }

        return new JsonResponse([
            'status' => $credential?->isUsable() ? 'connected' : 'action_required',
            'connection' => ['id' => (string) $connection->getId()],
            'sites' => $items,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
