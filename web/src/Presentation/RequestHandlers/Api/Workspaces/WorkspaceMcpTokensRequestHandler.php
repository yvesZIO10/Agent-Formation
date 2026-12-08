<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Application\McpServerService;

/**
 * Lot 15, PR 15.1: Admin/Owner API to manage workspace-scoped MCP server tokens
 * (`/api/workspaces/{id}/mcp-tokens`).
 */
#[Route(path: '/[uuid:id]/mcp-tokens', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/mcp-tokens', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/mcp-tokens/[uuid:tid]', method: RequestMethod::DELETE)]
class WorkspaceMcpTokensRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private McpServerService $mcp,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
        $method = $request->getMethod();
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];

        try {
            if ($method === RequestMethod::GET->value) {
                $uri = $request->getUri();
                $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'https';
                $authority = $uri->getAuthority();
                $endpointUrl = $authority !== '' ? sprintf('%s://%s/mcp', $scheme, $authority) : '/mcp';

                return (new JsonResponse([
                    'data' => [
                        'entitled' => $this->mcp->isEntitled($workspace),
                        'can_draft' => $this->mcp->canDraft($workspace),
                        'endpoint_url' => $endpointUrl,
                        'protocol_version' => McpServerService::PROTOCOL_VERSION,
                        'tokens' => $this->mcp->listTokens($workspace),
                    ],
                ]))
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('X-Content-Type-Options', 'nosniff');
            }

            if ($method === RequestMethod::POST->value) {
                $label = is_string($payload['label'] ?? null) ? $payload['label'] : '';
                $scopes = is_array($payload['scopes'] ?? null) ? $payload['scopes'] : ['read'];
                $created = $this->mcp->createToken($workspace, $user, $label, $scopes);

                return (new JsonResponse(['data' => $created], StatusCode::CREATED))
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('X-Content-Type-Options', 'nosniff');
            }

            if ($method === RequestMethod::DELETE->value) {
                $tid = (string) $request->getAttribute('tid');
                if (!$this->mcp->revokeToken($workspace, $user, $tid)) {
                    throw new HttpException('Jeton MCP introuvable.', StatusCode::NOT_FOUND);
                }

                return (new Response('php://memory', StatusCode::NO_CONTENT))
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('X-Content-Type-Options', 'nosniff');
            }
        } catch (FeatureNotIncludedException $e) {
            return new JsonResponse(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::UNPROCESSABLE_ENTITY);
        }

        throw new HttpException('Méthode non autorisée.', StatusCode::METHOD_NOT_ALLOWED);
    }
}
