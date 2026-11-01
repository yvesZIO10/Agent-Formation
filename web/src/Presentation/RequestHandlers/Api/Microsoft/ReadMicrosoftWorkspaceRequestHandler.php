<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Domain\Repositories\MicrosoftCapabilityControlRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

#[Route(path: '', method: RequestMethod::GET)]
final class ReadMicrosoftWorkspaceRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftGroupRoleBindingRepositoryInterface $bindings,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private SharePointBindingRepositoryInterface $sharePointBindings,
        private MicrosoftCapabilityControlRepositoryInterface $capabilityControls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $items = [];
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $connection) {
            $groupBindings = [];
            foreach (
                $this->bindings->forWorkspaceConnection(
                    $workspace->getId(),
                    $connection,
                ) as $binding
            ) {
                if (!$binding instanceof MicrosoftGroupRoleBindingEntity) {
                    continue;
                }
                $groupBindings[] = [
                    'id' => (string) $binding->getId(),
                    'group_ref' => substr(hash('sha256', $binding->getGroupObjectId()->value), 0, 12),
                    'role' => $binding->getRole()->value,
                ];
            }
            $tenant = $connection->getTenantId()->value;
            $identity = $this->identities->findForWorkspaceConnectionAndUser(
                $workspace->getId(),
                $connection,
                $operator,
            );
            $delegatedCredential = $identity === null || !$identity->isActive() || $connection->getDelegatedClientId() === null
                ? null
                : $this->credentials->findForWorkspaceIdentityAndApplication(
                    $workspace->getId(),
                    $connection,
                    $identity,
                    $connection->getDelegatedClientId(),
                );
            $capabilities = [];
            foreach (GraphCapability::cases() as $capability) {
                $controls = $this->capabilityControls->applicable(
                    $workspace->getId(),
                    $connection->getTenantId(),
                    $connection->getId(),
                    $capability,
                );
                $capabilities[$capability->value] = !in_array(
                    false,
                    array_map(static fn ($control): bool => $control->isEnabled(), $controls),
                    true,
                );
            }
            $selectedGrants = [];
            $declaredGrants = [];
            foreach (
                $this->grants->listForWorkspaceConnection(
                    $workspace->getId(),
                    $connection->getId(),
                ) as $grant
            ) {
                $selectedGrants[] = [
                    'id' => (string) $grant->getId(),
                    'site_ref' => substr(hash('sha256', $grant->getSiteId()), 0, 12),
                    'mode' => $grant->getMode()->value,
                    'required_role' => $grant->getRequiredRole()->value,
                    'observed_role' => $grant->getObservedRole()?->value,
                    'state' => $grant->getState()->value,
                ];
                $declaredGrants[$grant->getSiteId()][$grant->getMode()->value . ':' . $grant->getRequiredRole()->value]
                    = $grant->getState()->value;
            }
            $sites = [];
            foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
                $drive = $this->drives->findForWorkspaceSite($workspace->getId(), $site);
                $siteBindings = [];
                foreach (
                    $this->sharePointBindings->listForWorkspaceSite(
                        $workspace->getId(),
                        $site->getId(),
                    ) as $binding
                ) {
                    $siteBindings[] = [
                        'id' => (string) $binding->getId(),
                        'work_folder_id' => (string) $binding->getWorkFolder()->getId(),
                        'drive_id' => (string) $binding->getDrive()->getId(),
                        'root_item_id' => $binding->getFolderItemId(),
                        'display_path' => $binding->getDisplayPath(),
                        'include_subfolders' => $binding->includesSubfolders(),
                        'state' => $binding->getState()->value,
                    ];
                }
                $sites[] = [
                    'id' => (string) $site->getId(),
                    'hostname' => $site->getHostname(),
                    'web_url' => $site->getWebUrl(),
                    'state' => $site->getState()->value,
                    'delegated_role' => $site->getDelegatedRole()?->value,
                    'service_role' => $site->getServiceRole()?->value,
                    'drive' => $drive === null ? null : [
                        'id' => (string) $drive->getId(),
                        'name' => $drive->getDisplayName(),
                        'state' => $drive->getState()->value,
                        'root_item_id' => $drive->getRootItemId(),
                    ],
                    'bindings' => $siteBindings,
                ];
            }
            $hasDeclaredPair = false;
            $hasVerifiedPair = false;
            foreach ($declaredGrants as $roles) {
                $delegatedState = $roles['delegated:write'] ?? $roles['delegated:read'] ?? null;
                $hasPair = $delegatedState !== null && isset($roles['service:read']);
                $hasDeclaredPair = $hasDeclaredPair || $hasPair;
                $hasVerifiedPair = $hasVerifiedPair || ($hasPair && $delegatedState === 'verified' && $roles['service:read'] === 'verified');
            }
            $identityReady = $identity?->isActive() ?? false;
            $consentActive = $delegatedCredential?->isUsable() ?? false;
            $readiness = [
                ['key' => 'local', 'label' => __('Local connection'), 'state' => 'complete'],
                ['key' => 'entra_assignment', 'label' => __('Entra assigned'), 'state' => $groupBindings === [] ? 'blocked' : ($identityReady ? 'verified' : 'pending')],
                ['key' => 'identity', 'label' => __('Identity created'), 'state' => $identityReady ? 'complete' : 'pending'],
                ['key' => 'consent', 'label' => __('Consent active'), 'state' => $consentActive ? 'complete' : 'pending'],
                ['key' => 'grants_declared', 'label' => __('Grants declared'), 'state' => $hasDeclaredPair ? 'complete' : 'pending'],
                ['key' => 'grants_verified', 'label' => __('Grants verified'), 'state' => $hasVerifiedPair ? 'complete' : 'pending'],
                ['key' => 'site', 'label' => __('Site connected'), 'state' => $sites === [] ? 'pending' : 'complete'],
            ];
            $items[] = [
                'id' => (string) $connection->getId(),
                'state' => $connection->getState()->value,
                'tenant_ref' => substr(hash('sha256', $tenant), 0, 12),
                'tenant_hint' => '...' . substr($tenant, -8),
                'group_bindings' => $groupBindings,
                'selected_grants' => $selectedGrants,
                'sites' => $sites,
                'delegated_configured' => $connection->getDelegatedClientId() !== null,
                'delegated_identity_ready' => $identityReady,
                'delegated_consent_active' => $consentActive,
                'readiness' => $readiness,
                'service_configured' => $connection->getServiceClientId() !== null,
                'capabilities' => $capabilities,
                'delegated_connect_url' => '/api/workspaces/'
                    . rawurlencode((string) $workspace->getId())
                    . '/microsoft/connections/'
                    . rawurlencode((string) $connection->getId())
                    . '/delegated/start',
            ];
        }

        return new JsonResponse(['connections' => $items], headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
