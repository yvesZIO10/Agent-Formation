<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\ComposioConnector;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Workspace external tools integration via Composio v3.1 & MCP (Lot 10, PR 2).
 * Every creator connects what they need (the founder, 05/12): the connection is the company's, used by all and
 * marked with who made it. A creator disconnects only what they connected; the owner and the admins, anything.
 */
#[Route(path: '/[uuid:id]/integrations/composio', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/integrations/composio/catalog', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/integrations/composio/connect', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/integrations/composio/sync', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/integrations/composio/tools', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/integrations/composio/[:toolkit]', method: RequestMethod::DELETE)]
class ComposioIntegrationRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private ComposioConnector $composio,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_COMPOSIO_INTEGRATIONS);

        try {
            if ($method === RequestMethod::GET->value && str_ends_with($path, '/catalog')) {
                $query = $request->getQueryParams();
                $search = is_string($query['search'] ?? null) ? $query['search'] : '';
                $category = is_string($query['category'] ?? null) && trim($query['category']) !== '' ? trim($query['category']) : null;
                $cursor = is_string($query['cursor'] ?? null) && trim($query['cursor']) !== '' ? trim($query['cursor']) : null;
                $limit = is_numeric($query['limit'] ?? null) ? (int) $query['limit'] : 24;

                return new JsonResponse(
                    ['data' => $this->composio->searchCatalog($workspace, $search, $category, $cursor, $limit)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/connect')) {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $toolkit = is_array($body) && is_string($body['toolkit'] ?? null) ? $body['toolkit'] : '';
                $meta = is_array($body) ? [
                    'name' => is_string($body['name'] ?? null) ? $body['name'] : null,
                    'category' => is_string($body['category'] ?? null) ? $body['category'] : null,
                    'description' => is_string($body['description'] ?? null) ? $body['description'] : null,
                    'logo' => is_string($body['logo'] ?? null) ? $body['logo'] : null,
                ] : null;
                $res = $this->composio->initiateConnection($workspace, $user, $toolkit, $meta);

                return new JsonResponse(['data' => $res], headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/sync')) {
                return new JsonResponse(['data' => $this->composio->syncConnections($workspace)], headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/tools')) {
                $query = $request->getQueryParams();
                $tk = is_string($query['toolkit'] ?? null) && trim($query['toolkit']) !== '' ? [trim($query['toolkit'])] : [];
                $search = is_string($query['search'] ?? null) ? trim($query['search']) : '';

                return new JsonResponse(['data' => $this->composio->discoverTools($workspace, $tk, $search)], headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::DELETE->value) {
                $toolkit = (string) $request->getAttribute('toolkit');
                if (
                    !$this->ac->roleOf($user, $workspace)?->canManage()
                    && $this->composio->connectedBy($workspace, $toolkit) !== (string) $user->getId()
                ) {
                    throw new HttpException(
                        message: 'Seul celui qui a branché cet outil, le propriétaire ou un administrateur peut le débrancher.',
                        statusCode: StatusCode::FORBIDDEN,
                        errorCode: 'not_your_connection',
                    );
                }
                $this->composio->disconnect($workspace, $user, $toolkit);

                return new JsonResponse(['data' => $this->composio->overview($workspace)], headers: ['Cache-Control' => 'no-store']);
            }
        } catch (InvalidArgumentException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_composio_request');
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::BAD_GATEWAY, errorCode: 'composio_unavailable');
        }

        return new JsonResponse(['data' => $this->composio->overview($workspace)], headers: ['Cache-Control' => 'no-store']);
    }
}
