<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Scim;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Throwable;
use Workspace\Application\ScimService;

/**
 * Lot 14, PR 14.3: SCIM 2.0 (RFC 7643 / RFC 7644) provisioning endpoints (`/scim/v2/Users`, `/scim/v2/Groups`).
 * Authenticated strictly via workspace-scoped SHA-256 hashed Bearer tokens (Enterprise tier).
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/scim/v2/ServiceProviderConfig', method: RequestMethod::GET)]
#[Route(path: '/scim/v2/Users', method: RequestMethod::GET)]
#[Route(path: '/scim/v2/Users', method: RequestMethod::POST)]
#[Route(path: '/scim/v2/Users/[uuid:uid]', method: RequestMethod::GET)]
#[Route(path: '/scim/v2/Users/[uuid:uid]', method: RequestMethod::PUT)]
#[Route(path: '/scim/v2/Users/[uuid:uid]', method: RequestMethod::PATCH)]
#[Route(path: '/scim/v2/Users/[uuid:uid]', method: RequestMethod::DELETE)]
#[Route(path: '/scim/v2/Groups', method: RequestMethod::GET)]
#[Route(path: '/scim/v2/Groups', method: RequestMethod::POST)]
#[Route(path: '/scim/v2/Groups/[uuid:gid]', method: RequestMethod::GET)]
#[Route(path: '/scim/v2/Groups/[uuid:gid]', method: RequestMethod::PUT)]
#[Route(path: '/scim/v2/Groups/[uuid:gid]', method: RequestMethod::PATCH)]
#[Route(path: '/scim/v2/Groups/[uuid:gid]', method: RequestMethod::DELETE)]
class ScimV2RequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private ScimService $scim,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $workspace = $this->scim->authenticateBearer($authHeader !== '' ? $authHeader : null);
        if ($workspace === null) {
            return $this->scimError(StatusCode::UNAUTHORIZED, 'Jeton SCIM invalide, révoqué ou forfait Entreprise requis.');
        }

        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $query = $request->getQueryParams();
        $startIndex = isset($query['startIndex']) && is_numeric($query['startIndex']) ? (int) $query['startIndex'] : 1;
        $count = isset($query['count']) && is_numeric($query['count']) ? (int) $query['count'] : 50;
        $filter = is_string($query['filter'] ?? null) ? $query['filter'] : null;

        $rawBody = (string) $request->getBody();
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : $request->getParsedBody();
        if (!is_array($decoded)) {
            $decoded = json_decode((string) json_encode($request->getParsedBody()), true);
        }
        $payload = is_array($decoded) ? $decoded : [];

        try {
            if (str_ends_with($path, '/scim/v2/ServiceProviderConfig')) {
                return $this->scimJson($this->scim->serviceProviderConfig());
            }

            if (str_contains($path, '/scim/v2/Users')) {
                $uid = $request->getAttribute('uid');
                if ($uid === null) {
                    if ($method === RequestMethod::GET->value) {
                        return $this->scimJson($this->scim->listUsers($workspace, $startIndex, $count, $filter));
                    }

                    return $this->scimJson($this->scim->createUser($workspace, $payload), StatusCode::CREATED);
                }

                $userId = (string) $uid;
                if ($method === RequestMethod::GET->value) {
                    return $this->scimJson($this->scim->getUser($workspace, $userId));
                }
                if ($method === RequestMethod::DELETE->value) {
                    $this->scim->deactivateUser($workspace, $userId);

                    return new Response(
                        status: StatusCode::NO_CONTENT,
                        headers: ['Cache-Control' => 'no-store, private'],
                    );
                }

                return $this->scimJson($this->scim->updateUser($workspace, $userId, $payload));
            }

            // /scim/v2/Groups
            $gid = $request->getAttribute('gid');
            if ($gid === null) {
                if ($method === RequestMethod::GET->value) {
                    return $this->scimJson($this->scim->listGroups($workspace, $startIndex, $count, $filter));
                }

                return $this->scimJson($this->scim->createGroup($workspace, $payload), StatusCode::CREATED);
            }

            $groupId = (string) $gid;
            if ($method === RequestMethod::GET->value) {
                return $this->scimJson($this->scim->getGroup($workspace, $groupId));
            }
            if ($method === RequestMethod::DELETE->value) {
                $this->scim->deleteGroup($workspace, $groupId);

                return new Response(
                    status: StatusCode::NO_CONTENT,
                    headers: ['Cache-Control' => 'no-store, private'],
                );
            }
            if ($method === RequestMethod::PUT->value) {
                return $this->scimJson($this->scim->replaceGroup($workspace, $groupId, $payload));
            }

            return $this->scimJson($this->scim->patchGroup($workspace, $groupId, $payload));
        } catch (InvalidArgumentException $e) {
            return $this->scimError(StatusCode::BAD_REQUEST, ProviderNames::hide($e->getMessage()));
        } catch (RuntimeException $e) {
            return $this->scimError(StatusCode::NOT_FOUND, ProviderNames::hide($e->getMessage()));
        } catch (Throwable) {
            return $this->scimError(StatusCode::INTERNAL_SERVER_ERROR, 'Internal server error.');
        }
    }

    /** @param array<string,mixed> $body */
    private function scimJson(array $body, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        $response = new Response(
            status: $status,
            headers: [
                'Content-Type' => 'application/scim+json; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
        $response->getBody()->write((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $response;
    }

    private function scimError(StatusCode $status, string $detail): ResponseInterface
    {
        return $this->scimJson([
            'schemas' => [ScimService::SCHEMA_ERROR],
            'status' => (string) $status->value,
            'detail' => $detail,
        ], $status);
    }
}
