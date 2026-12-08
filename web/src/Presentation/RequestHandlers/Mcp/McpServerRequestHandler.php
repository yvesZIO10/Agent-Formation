<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Mcp;

use Billing\Domain\Exceptions\InsufficientCreditsException;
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
use Shared\Domain\ProviderNames;
use Throwable;
use Workspace\Application\McpServerService;

/**
 * Lot 15, PR 15.1: Streamable HTTP MCP Server endpoint (`/mcp`, JSON-RPC 2.0).
 * Authenticated strictly via workspace-scoped SHA-256 hashed Bearer tokens (`dbx_mcp_...`).
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/mcp', method: RequestMethod::POST)]
#[Route(path: '/mcp', method: RequestMethod::GET)]
#[Route(path: '/mcp', method: RequestMethod::DELETE)]
class McpServerRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private McpServerService $mcp,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $token = $this->mcp->authenticateBearer($authHeader !== '' ? $authHeader : null);
        if ($token === null) {
            $uri = $request->getUri();
            $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'https';
            $authority = $uri->getAuthority();
            $metaUrl = ($authority !== '' ? sprintf('%s://%s', $scheme, $authority) : '') . '/.well-known/oauth-protected-resource';

            return $this->jsonRpcError(
                null,
                -32001,
                'Jeton MCP invalide, révoqué ou forfait Pro/Entreprise requis.',
                StatusCode::UNAUTHORIZED,
            )->withHeader('WWW-Authenticate', sprintf('Bearer resource_metadata="%s"', $metaUrl));
        }

        $method = $request->getMethod();
        if ($method === RequestMethod::DELETE->value) {
            return $this->withMcpHeaders(new Response('php://memory', StatusCode::NO_CONTENT));
        }

        if ($method === RequestMethod::GET->value) {
            return $this->jsonResponse([
                'name' => 'DemoBox',
                'protocolVersion' => McpServerService::PROTOCOL_VERSION,
                'transport' => 'streamable-http',
                'scopes' => $this->mcp->effectiveScopes($token),
            ]);
        }

        $rawBody = (string) $request->getBody();
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : $request->getParsedBody();
        if (!is_array($decoded)) {
            $decoded = json_decode((string) json_encode($request->getParsedBody()), true);
        }
        if (!is_array($decoded) || !isset($decoded['method']) || !is_string($decoded['method'])) {
            return $this->jsonRpcError(null, -32600, 'Requête JSON-RPC 2.0 invalide.', StatusCode::BAD_REQUEST);
        }

        $id = $decoded['id'] ?? null;
        $rpcMethod = $decoded['method'];
        $params = is_array($decoded['params'] ?? null) ? $decoded['params'] : [];

        if ($rpcMethod === 'notifications/initialized' || str_starts_with($rpcMethod, 'notifications/')) {
            return $this->withMcpHeaders(new Response('php://memory', StatusCode::ACCEPTED));
        }

        if ($rpcMethod === 'ping') {
            return $this->jsonRpcResult($id, new \stdClass());
        }

        if ($rpcMethod === 'initialize') {
            return $this->jsonRpcResult($id, [
                'protocolVersion' => McpServerService::PROTOCOL_VERSION,
                'capabilities' => [
                    'tools' => ['listChanged' => false],
                ],
                'serverInfo' => [
                    'name' => 'DemoBox',
                    'version' => '1.0.0',
                ],
            ]);
        }

        if ($rpcMethod === 'tools/list') {
            return $this->jsonRpcResult($id, [
                'tools' => $this->mcp->toolDefinitions($token),
            ]);
        }

        if ($rpcMethod === 'tools/call') {
            $toolName = is_string($params['name'] ?? null) ? trim($params['name']) : '';
            $toolArgs = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            if ($toolName === '') {
                return $this->jsonRpcError($id, -32602, 'Paramètre « name » requis.', StatusCode::BAD_REQUEST);
            }

            try {
                $structured = $this->mcp->callTool($token, $toolName, $toolArgs);

                return $this->jsonRpcResult($id, [
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => (string) json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ],
                    ],
                    'structuredContent' => $structured,
                    'isError' => false,
                ]);
            } catch (InsufficientCreditsException) {
                return $this->jsonRpcError(
                    $id,
                    -32002,
                    'Le crédit de l’entreprise est épuisé.',
                    StatusCode::PAYMENT_REQUIRED,
                    ['code' => 'credits_exhausted'],
                );
            } catch (InvalidArgumentException $e) {
                return $this->jsonRpcError(
                    $id,
                    -32602,
                    ProviderNames::hide($e->getMessage()),
                    StatusCode::OK,
                );
            } catch (Throwable $e) {
                return $this->jsonRpcError(
                    $id,
                    -32603,
                    ProviderNames::hide($e->getMessage()),
                    StatusCode::OK,
                );
            }
        }

        return $this->jsonRpcError(
            $id,
            -32601,
            sprintf('Méthode MCP inconnue : %s.', $rpcMethod),
            StatusCode::OK,
        );
    }

    private function jsonRpcResult(mixed $id, mixed $result): ResponseInterface
    {
        return $this->jsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    /**
     * @param array<string,mixed>|null $data
     */
    private function jsonRpcError(
        mixed $id,
        int $code,
        string $message,
        StatusCode $status = StatusCode::OK,
        ?array $data = null,
    ): ResponseInterface {
        $error = [
            'code' => $code,
            'message' => ProviderNames::hide($message),
        ];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return $this->jsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ], $status);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function jsonResponse(array $payload, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        $response = new Response('php://memory', $status);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $this->withMcpHeaders($response)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function withMcpHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('MCP-Protocol-Version', McpServerService::PROTOCOL_VERSION);
    }
}
