<?php

declare(strict_types=1);

namespace Workspace\Application;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\McpOAuthClientEntity;
use Workspace\Domain\Entities\McpOAuthCodeEntity;
use Workspace\Domain\Entities\McpTokenEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 15, PR 15.2: OAuth 2.1 + PKCE (`S256` mandatory) authorization server for the external
 * DemoBox MCP Server (`/mcp`). Implements RFC 7591 client registration, strict redirect_uri
 * allowlisting, single-use short-TTL authorization codes, and SHA-256 bearer access tokens.
 */
final class McpOAuthService
{
    public const CLIENT_ID_PREFIX = 'dbx_client_';

    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private PlanEntitlements $entitlements,
        private McpServerService $mcp,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * Strict OAuth 2.1 redirect URI validation (anti open-redirect):
     * - Allows `https://` public hosts, OR loopback `http://127.0.0.1` / `http://localhost` / `http://[::1]`.
     * - Rejects fragments (`#`), embedded credentials, and non-HTTP(S) schemes.
     */
    public static function validateRedirectUri(string $uri): string
    {
        $clean = trim($uri);
        if ($clean === '' || strlen($clean) > 512 || str_contains($clean, '#')) {
            throw new InvalidArgumentException('URI de redirection OAuth invalide.');
        }
        $parts = parse_url($clean);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('URI de redirection OAuth invalide.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('URI de redirection OAuth non autorisée.');
        }
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if ($scheme === 'https') {
            return $clean;
        }
        if ($scheme === 'http' && $isLoopback) {
            return $clean;
        }

        throw new InvalidArgumentException(
            'Seules les URI de redirection HTTPS ou locales (localhost / 127.0.0.1) sont autorisées.',
        );
    }

    /**
     * RFC 7591 Dynamic Client Registration for public PKCE MCP clients.
     *
     * @param array<mixed> $rawRedirectUris
     * @return array<string,mixed>
     */
    public function registerClient(string $clientName, array $rawRedirectUris): array
    {
        $cleanName = trim($clientName);
        if ($cleanName === '' || mb_strlen($cleanName) > 120) {
            throw new InvalidArgumentException('Le nom du client OAuth est requis (120 caractères max).');
        }
        $validatedUris = [];
        foreach (array_slice($rawRedirectUris, 0, 10) as $rawUri) {
            if (!is_string($rawUri)) {
                throw new InvalidArgumentException('Chaque redirect_uri doit être une chaîne.');
            }
            $validated = self::validateRedirectUri($rawUri);
            if (!in_array($validated, $validatedUris, true)) {
                $validatedUris[] = $validated;
            }
        }
        if ($validatedUris === []) {
            throw new InvalidArgumentException('Au moins une redirect_uri valide est requise.');
        }

        $clientId = self::CLIENT_ID_PREFIX . bin2hex(random_bytes(16));
        $client = new McpOAuthClientEntity($clientId, $cleanName, $validatedUris);
        $this->em->persist($client);
        $this->em->flush();

        return [
            'client_id' => $client->getClientId(),
            'client_name' => $client->getClientName(),
            'redirect_uris' => $client->getRedirectUris(),
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
        ];
    }

    /**
     * Validates an OAuth 2.1 authorization request before showing the consent screen or issuing a code.
     *
     * @param array<string,mixed> $params
     * @return array{client:McpOAuthClientEntity,redirect_uri:string,code_challenge:string,scopes:list<string>,state:string}
     */
    public function validateAuthorizationRequest(array $params): array
    {
        $responseType = trim((string) ($params['response_type'] ?? 'code'));
        if ($responseType !== 'code') {
            throw new InvalidArgumentException('Seul response_type=code est supporté (OAuth 2.1).');
        }

        $clientId = trim((string) ($params['client_id'] ?? ''));
        if ($clientId === '') {
            throw new InvalidArgumentException('Le paramètre client_id est requis.');
        }
        $client = $this->scope->global(fn(): ?McpOAuthClientEntity => $this->em
            ->getRepository(McpOAuthClientEntity::class)
            ->findOneBy(['clientId' => $clientId]));
        if (!$client instanceof McpOAuthClientEntity) {
            throw new InvalidArgumentException('Client OAuth inconnu.');
        }

        $redirectUri = self::validateRedirectUri((string) ($params['redirect_uri'] ?? ''));
        if (!$client->allowsRedirectUri($redirectUri)) {
            throw new InvalidArgumentException('L’URI de redirection ne correspond pas à celles enregistrées pour ce client.');
        }

        $challengeMethod = strtoupper(trim((string) ($params['code_challenge_method'] ?? '')));
        if ($challengeMethod !== 'S256') {
            throw new InvalidArgumentException('PKCE avec code_challenge_method=S256 est obligatoire (OAuth 2.1).');
        }

        $challenge = trim((string) ($params['code_challenge'] ?? ''));
        if (preg_match('/\A[A-Za-z0-9_-]{43,128}\z/', $challenge) !== 1) {
            throw new InvalidArgumentException('Le paramètre code_challenge PKCE est manquant ou invalide.');
        }

        $rawScope = is_string($params['scope'] ?? null) ? trim($params['scope']) : 'read';
        $parts = $rawScope === '' ? ['read'] : (preg_split('/\s+/', $rawScope) ?: ['read']);
        $scopes = McpTokenEntity::normalizeScopes($parts);

        $state = is_string($params['state'] ?? null) ? mb_substr(trim($params['state']), 0, 256) : '';

        return [
            'client' => $client,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'scopes' => $scopes,
            'state' => $state,
        ];
    }

    /**
     * Issues a single-use, 5-minute TTL authorization code after explicit Admin/Owner consent.
     *
     * @param array{client:McpOAuthClientEntity,redirect_uri:string,code_challenge:string,scopes:list<string>,state:string} $validated
     */
    public function issueAuthorizationCode(
        WorkspaceEntity $workspace,
        UserEntity $actor,
        array $validated,
    ): string {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MCP_SERVER);

        $scopes = $validated['scopes'];
        if (in_array(McpTokenEntity::SCOPE_DRAFT, $scopes, true) && !$this->mcp->canDraft($workspace)) {
            throw new FeatureNotIncludedException(
                PlanEntitlements::FEATURE_MCP_SERVER,
                $this->entitlements->tierOf($workspace),
                'La portée « brouillons » du serveur MCP nécessite un forfait Entreprise.',
            );
        }

        $rawCode = 'dbx_code_' . bin2hex(random_bytes(24));
        $codeHash = hash('sha256', $rawCode);

        $entity = new McpOAuthCodeEntity(
            $workspace,
            $actor,
            $validated['client']->getClientId(),
            $validated['client']->getClientName(),
            $codeHash,
            $validated['redirect_uri'],
            $validated['code_challenge'],
            $scopes,
        );
        $this->em->persist($entity);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'mcp.oauth.authorized',
            'success',
            'user',
            (string) $actor->getId()->getValue(),
            'mcp_oauth_client',
            $validated['client']->getClientId(),
            (string) $workspace->getId()->getValue(),
            ['scopes' => implode(',', $scopes)],
        );

        return $rawCode;
    }

    /**
     * Exchanges a single-use authorization code + PKCE `code_verifier` (`S256`) for a workspace-scoped
     * SHA-256 hashed MCP Bearer token.
     *
     * @return array{access_token:string,token_type:string,expires_in:int,scope:string}
     */
    public function exchangeCodeForToken(
        string $clientId,
        string $code,
        string $redirectUri,
        string $codeVerifier,
    ): array {
        $cleanCode = trim($code);
        $cleanVerifier = trim($codeVerifier);
        if ($cleanCode === '' || preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $cleanVerifier) !== 1) {
            throw new InvalidArgumentException('Code ou code_verifier PKCE invalide.');
        }

        $codeHash = hash('sha256', $cleanCode);
        $codeEntity = $this->scope->global(fn(): ?McpOAuthCodeEntity => $this->em
            ->getRepository(McpOAuthCodeEntity::class)
            ->findOneBy(['codeHash' => $codeHash]));

        if (!$codeEntity instanceof McpOAuthCodeEntity) {
            throw new InvalidArgumentException('Code d’autorisation invalide.');
        }
        if (!hash_equals($codeEntity->getCodeHash(), $codeHash)) {
            throw new InvalidArgumentException('Code d’autorisation invalide.');
        }
        if ($codeEntity->isUsed() || $codeEntity->isExpired()) {
            throw new InvalidArgumentException('Code d’autorisation expiré ou déjà utilisé.');
        }
        if ($codeEntity->getClientId() !== trim($clientId) || $codeEntity->getRedirectUri() !== trim($redirectUri)) {
            throw new InvalidArgumentException('Le client_id ou redirect_uri ne correspond pas au code.');
        }

        // Verify PKCE S256 in constant time
        $computedChallenge = rtrim(strtr(base64_encode(hash('sha256', $cleanVerifier, true)), '+/', '-_'), '=');
        if (!hash_equals($codeEntity->getCodeChallenge(), $computedChallenge)) {
            throw new InvalidArgumentException('Vérification PKCE S256 échouée.');
        }

        $workspace = $codeEntity->getWorkspace();
        $this->scope->enterAsWorkstation($workspace);

        // Atomic single-use consumption in DB to prevent concurrent replay races
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $consumed = $this->em->getConnection()->executeStatement(
            'UPDATE mcp_oauth_code SET used_at = ? WHERE id = ? AND used_at IS NULL',
            [$now, $codeEntity->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        if ($consumed !== 1) {
            throw new InvalidArgumentException('Code d’autorisation expiré ou déjà utilisé.');
        }
        $codeEntity->markUsed();

        $issued = $this->mcp->issueOAuthToken(
            $workspace,
            $codeEntity->getUser(),
            $codeEntity->getClientName(),
            $codeEntity->getScopes(),
        );

        $this->audit->recordBestEffort(
            'mcp.oauth.token_issued',
            'success',
            'mcp_oauth_client',
            $codeEntity->getClientId(),
            'mcp_token',
            $issued['token_id'],
            (string) $workspace->getId()->getValue(),
            ['scopes' => str_replace(' ', ',', $issued['scope'])],
        );

        return [
            'access_token' => $issued['access_token'],
            'token_type' => $issued['token_type'],
            'expires_in' => $issued['expires_in'],
            'scope' => $issued['scope'],
        ];
    }

    public static function buildRedirectUrl(string $baseUri, array $queryParams): string
    {
        $sep = str_contains($baseUri, '?') ? '&' : '?';

        return $baseUri . $sep . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
    }
}
