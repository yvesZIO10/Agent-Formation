<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Application\McpOAuthService;
use Workspace\Application\McpServerService;
use Workspace\Domain\Entities\McpTokenEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 15, PR 15.2: Session-authenticated OAuth 2.1 consent endpoints (`/api/oauth/mcp/consent`)
 * used by the workspace-scoped consent UI (`/app/oauth/mcp/authorize`).
 */
#[Route(path: '/oauth/mcp/consent', method: RequestMethod::GET)]
#[Route(path: '/oauth/mcp/consent', method: RequestMethod::POST)]
class McpOAuthConsentRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private McpOAuthService $oauth,
        private McpServerService $mcp,
        private WorkspaceAccessControl $ac,
        private PlanEntitlements $entitlements,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();

        if ($method === RequestMethod::GET->value) {
            try {
                $validated = $this->oauth->validateAuthorizationRequest($request->getQueryParams());
            } catch (InvalidArgumentException $e) {
                throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::BAD_REQUEST);
            }

            $workspaces = $this->manageableWorkspaces($user);

            return (new JsonResponse([
                'data' => [
                    'client_id' => $validated['client']->getClientId(),
                    'client_name' => $validated['client']->getClientName(),
                    'redirect_uri' => $validated['redirect_uri'],
                    'scopes' => $validated['scopes'],
                    'state' => $validated['state'],
                    'workspaces' => $workspaces,
                ],
            ]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];

        try {
            $validated = $this->oauth->validateAuthorizationRequest($payload);
        } catch (InvalidArgumentException $e) {
            throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::BAD_REQUEST);
        }

        $decision = strtolower(trim((string) ($payload['decision'] ?? 'deny')));
        if ($decision !== 'approve') {
            $params = ['error' => 'access_denied'];
            if ($validated['state'] !== '') {
                $params['state'] = $validated['state'];
            }

            return (new JsonResponse([
                'data' => [
                    'redirect_to' => McpOAuthService::buildRedirectUrl($validated['redirect_uri'], $params),
                ],
            ]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        $workspaceId = is_string($payload['workspace_id'] ?? null) ? trim($payload['workspace_id']) : '';
        if ($workspaceId === '') {
            throw new HttpException('Veuillez sélectionner une entreprise.', StatusCode::UNPROCESSABLE_ENTITY);
        }
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $workspaceId);

        try {
            $code = $this->oauth->issueAuthorizationCode($workspace, $user, $validated);
        } catch (FeatureNotIncludedException $e) {
            return (new JsonResponse(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            ))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        $params = ['code' => $code];
        if ($validated['state'] !== '') {
            $params['state'] = $validated['state'];
        }

        return (new JsonResponse([
            'data' => [
                'redirect_to' => McpOAuthService::buildRedirectUrl($validated['redirect_uri'], $params),
            ],
        ]))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Returns workspaces where the current user holds `Permission::WORKSPACE_MANAGE` (Admin/Owner).
     *
     * @return list<array{id:string,name:string,tier:string,entitled:bool,can_draft:bool}>
     */
    private function manageableWorkspaces(UserEntity $user): array
    {
        $seen = [];
        $list = [];
        $candidates = [];
        foreach ($user->getOwnedWorkspaces() as $ws) {
            $candidates[] = $ws;
        }
        foreach ($user->getWorkspaces() as $ws) {
            $candidates[] = $ws;
        }
        foreach ($candidates as $ws) {
            if (!$ws instanceof WorkspaceEntity) {
                continue;
            }
            $id = (string) $ws->getId()->getValue();
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (!$this->ac->canManageWorkspace($user, $ws)) {
                continue;
            }
            $list[] = [
                'id' => $id,
                'name' => (string) $ws->getName()->value,
                'tier' => $this->entitlements->tierOf($ws),
                'entitled' => $this->mcp->isEntitled($ws),
                'can_draft' => $this->mcp->canDraft($ws),
            ];
        }

        return $list;
    }
}
