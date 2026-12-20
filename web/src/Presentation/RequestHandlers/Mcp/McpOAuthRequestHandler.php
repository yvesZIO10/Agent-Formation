<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Mcp;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\Response;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Throwable;
use Workspace\Application\McpOAuthService;

/**
 * Lot 15, PR 15.2: Public OAuth 2.1 + PKCE discovery and protocol endpoints for DemoBox MCP Server:
 * - `GET /.well-known/oauth-protected-resource` (RFC 9728)
 * - `GET /.well-known/oauth-authorization-server` (RFC 8414)
 * - `POST /oauth/mcp/register` (RFC 7591 Dynamic Client Registration)
 * - `POST /oauth/mcp/token` (OAuth 2.1 Authorization Code + PKCE S256 token endpoint)
 */
#[Middleware(ClientIpMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/.well-known/oauth-protected-resource', method: RequestMethod::GET)]
#[Route(path: '/.well-known/oauth-authorization-server', method: RequestMethod::GET)]
#[Route(path: '/oauth/mcp/register', method: RequestMethod::POST)]
#[Route(path: '/oauth/mcp/token', method: RequestMethod::POST)]
class McpOAuthRequestHandler implements RequestHandlerInterface
{
    /**
     * Anyone may register a client and each one is a row: capped per network
     * address, high enough for a team adding the connector behind one NAT.
     */
    public const REGISTRATIONS_PER_HOUR_IP = 15;
    private const TOKENS_PER_5MIN_IP = 60;

    public function __construct(
        private McpOAuthService $oauth,
        private CanonicalPublicUrl $urls,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $origin = rtrim($this->urls->forPath('/'), '/');
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';

        if ($path === '/.well-known/oauth-protected-resource') {
            return $this->json([
                'resource' => $origin . '/mcp',
                'authorization_servers' => [$origin],
                'scopes_supported' => ['read', 'draft'],
                'bearer_methods_supported' => ['header'],
            ]);
        }

        if ($path === '/.well-known/oauth-authorization-server') {
            return $this->json([
                'issuer' => $origin,
                'authorization_endpoint' => $origin . '/app/oauth/mcp/authorize',
                'token_endpoint' => $origin . '/oauth/mcp/token',
                'registration_endpoint' => $origin . '/oauth/mcp/register',
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'scopes_supported' => ['read', 'draft'],
            ]);
        }

        $payload = $this->readPayload($request);

        if ($path === '/oauth/mcp/register') {
            $decision = $this->limiter->consume('mcp-oauth-register', $clientIp, self::REGISTRATIONS_PER_HOUR_IP, 3600);
            if (!$decision->allowed) {
                return $this->json([
                    'error' => 'too_many_requests',
                    'error_description' => 'Trop d’enregistrements clients OAuth depuis cette adresse.',
                ], StatusCode::TOO_MANY_REQUESTS)->withHeader('Retry-After', (string) max(1, $decision->retryAfter));
            }
            try {
                $name = is_string($payload['client_name'] ?? null) ? $payload['client_name'] : '';
                $uris = is_array($payload['redirect_uris'] ?? null) ? $payload['redirect_uris'] : [];
                $registered = $this->oauth->registerClient($name, $uris);

                return $this->json($registered, StatusCode::CREATED);
            } catch (InvalidArgumentException $e) {
                return $this->json([
                    'error' => 'invalid_client_metadata',
                    'error_description' => ProviderNames::hide($e->getMessage()),
                ], StatusCode::BAD_REQUEST);
            } catch (Throwable) {
                return $this->json([
                    'error' => 'server_error',
                    'error_description' => 'Une erreur interne est survenue.',
                ], StatusCode::INTERNAL_SERVER_ERROR);
            }
        }

        if ($path === '/oauth/mcp/token') {
            $decision = $this->limiter->consume('mcp-oauth-token', $clientIp, self::TOKENS_PER_5MIN_IP, 300);
            if (!$decision->allowed) {
                return $this->json([
                    'error' => 'too_many_requests',
                    'error_description' => 'Trop de requêtes d’échange de jeton.',
                ], StatusCode::TOO_MANY_REQUESTS)->withHeader('Retry-After', (string) max(1, $decision->retryAfter));
            }
            $grantType = trim((string) ($payload['grant_type'] ?? ''));
            if ($grantType !== 'authorization_code') {
                return $this->json([
                    'error' => 'unsupported_grant_type',
                    'error_description' => 'Seul grant_type=authorization_code est supporté.',
                ], StatusCode::BAD_REQUEST);
            }

            try {
                $token = $this->oauth->exchangeCodeForToken(
                    (string) ($payload['client_id'] ?? ''),
                    (string) ($payload['code'] ?? ''),
                    (string) ($payload['redirect_uri'] ?? ''),
                    (string) ($payload['code_verifier'] ?? ''),
                );

                return $this->json($token);
            } catch (FeatureNotIncludedException $e) {
                return $this->json([
                    'error' => 'access_denied',
                    'error_description' => ProviderNames::hide($e->getMessage()),
                ], StatusCode::FORBIDDEN);
            } catch (InvalidArgumentException $e) {
                return $this->json([
                    'error' => 'invalid_grant',
                    'error_description' => ProviderNames::hide($e->getMessage()),
                ], StatusCode::BAD_REQUEST);
            } catch (Throwable) {
                return $this->json([
                    'error' => 'server_error',
                    'error_description' => 'Une erreur interne est survenue.',
                ], StatusCode::INTERNAL_SERVER_ERROR);
            }
        }

        return $this->json(['error' => 'not_found'], StatusCode::NOT_FOUND);
    }

    /**
     * @return array<string,mixed>
     */
    private function readPayload(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }
        $raw = (string) $request->getBody();
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                return $json;
            }
            $form = [];
            parse_str($raw, $form);
            if ($form !== []) {
                return $form;
            }
        }
        $obj = json_decode((string) json_encode($parsed), true);

        return is_array($obj) ? $obj : [];
    }

    private function originOf(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'https';
        $authority = $uri->getAuthority();

        return $authority !== '' ? sprintf('%s://%s', $scheme, $authority) : 'https://localhost';
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(array $payload, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        $response = new Response('php://memory', $status);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
