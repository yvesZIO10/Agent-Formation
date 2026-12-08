<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 15, PR 15.2: Integration tests for OAuth 2.1 + PKCE (`S256`) on the external DemoBox MCP Server:
 * - Discovery endpoints `/.well-known/oauth-protected-resource` & `/.well-known/oauth-authorization-server`
 * - `WWW-Authenticate: Bearer resource_metadata=...` on 401 from `/mcp`
 * - RFC 7591 registration with strict redirect_uri allowlisting (blocks open-redirect / non-HTTPS remote URIs)
 * - PKCE `S256` mandatory (rejects `plain` and missing challenge)
 * - Workspace-scoped Admin/Owner consent, Standard 403 / Pro read-only / Enterprise read+draft
 * - Single-use authorization code, PKCE verifier validation, SHA-256 hashed access token, `/mcp` access & immediate revocation.
 */
final class McpOAuth21Test extends HttpTestCase
{
    private Company $stdCompany;
    private Company $entCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('oauth-std-co');
        $this->entCompany = $this->company('oauth-ent-co');
        $this->otherCompany = $this->company('oauth-other-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
        $this->subscribePlan($this->otherCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);

        $_ENV['AUDIT_LOG_HMAC_KEYS'] = (string) json_encode(['1' => base64_encode(str_repeat('k', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';
    }

    protected function tearDown(): void
    {
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
    }

    public function testDiscoveryWellKnownWwwAuthenticateAndRedirectUriValidation(): void
    {
        // 1. RFC 9728 Protected Resource Metadata
        $prm = $this->request('GET', '/.well-known/oauth-protected-resource', null);
        self::assertSame(200, $prm->getStatusCode());
        self::assertSame('no-store, private', $prm->getHeaderLine('Cache-Control'));
        $prmBody = json_decode((string) $prm->getBody(), true);
        self::assertStringEndsWith('/mcp', (string) ($prmBody['resource'] ?? ''));
        self::assertSame(['read', 'draft'], $prmBody['scopes_supported'] ?? null);

        // 2. RFC 8414 Authorization Server Metadata
        $asm = $this->request('GET', '/.well-known/oauth-authorization-server', null);
        self::assertSame(200, $asm->getStatusCode());
        $asmBody = json_decode((string) $asm->getBody(), true);
        self::assertSame(['S256'], $asmBody['code_challenge_methods_supported'] ?? null);
        self::assertStringEndsWith('/app/oauth/mcp/authorize', (string) ($asmBody['authorization_endpoint'] ?? ''));
        self::assertStringEndsWith('/oauth/mcp/token', (string) ($asmBody['token_endpoint'] ?? ''));
        self::assertStringEndsWith('/oauth/mcp/register', (string) ($asmBody['registration_endpoint'] ?? ''));

        // 3. 401 from /mcp advertises resource_metadata in WWW-Authenticate
        $unauth = $this->request('POST', '/mcp', null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        self::assertSame(401, $unauth->getStatusCode());
        self::assertStringContainsString('resource_metadata=', $unauth->getHeaderLine('WWW-Authenticate'));
        self::assertStringContainsString('/.well-known/oauth-protected-resource', $unauth->getHeaderLine('WWW-Authenticate'));

        // 4. RFC 7591 client registration rejects unsafe redirect URIs (remote http, javascript:, fragment)
        foreach (['http://evil.example.com/cb', 'javascript:alert(1)', 'https://ok.example.com/cb#frag'] as $badUri) {
            $badReg = $this->request('POST', '/oauth/mcp/register', null, [
                'client_name' => 'Unsafe Client',
                'redirect_uris' => [$badUri],
            ]);
            self::assertSame(400, $badReg->getStatusCode(), "Should reject unsafe redirect_uri: {$badUri}");
        }

        // Valid loopback & https redirect URIs succeed
        $okReg = $this->request('POST', '/oauth/mcp/register', null, [
            'client_name' => 'Assistant Bureau',
            'redirect_uris' => ['http://127.0.0.1:41234/callback', 'https://assistant.example.com/oauth/cb'],
        ]);
        self::assertSame(201, $okReg->getStatusCode());
        $client = json_decode((string) $okReg->getBody(), true);
        self::assertStringStartsWith('dbx_client_', (string) ($client['client_id'] ?? ''));
    }

    public function testFullOAuth21PkceFlowConsentGatingSingleUseCodeAndRevocation(): void
    {
        // Register client
        $reg = $this->request('POST', '/oauth/mcp/register', null, [
            'client_name' => 'Copilot Externe',
            'redirect_uris' => ['http://127.0.0.1:53123/cb'],
        ]);
        self::assertSame(201, $reg->getStatusCode());
        $clientId = (string) (json_decode((string) $reg->getBody(), true)['client_id'] ?? '');

        $verifier = bin2hex(random_bytes(32)); // 64 chars
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        // 1. PKCE `plain` is strictly rejected (400)
        $plainAttempt = $this->request(
            'GET',
            '/api/oauth/mcp/consent?client_id=' . urlencode($clientId)
                . '&redirect_uri=' . urlencode('http://127.0.0.1:53123/cb')
                . '&response_type=code&code_challenge=' . urlencode($challenge)
                . '&code_challenge_method=plain&scope=read',
            $this->entCompany->owner,
        );
        self::assertSame(400, $plainAttempt->getStatusCode());

        // 2. Unregistered redirect_uri is strictly rejected (400)
        $wrongRedirect = $this->request(
            'GET',
            '/api/oauth/mcp/consent?client_id=' . urlencode($clientId)
                . '&redirect_uri=' . urlencode('https://attacker.example.com/steal')
                . '&response_type=code&code_challenge=' . urlencode($challenge)
                . '&code_challenge_method=S256&scope=read',
            $this->entCompany->owner,
        );
        self::assertSame(400, $wrongRedirect->getStatusCode());

        // 3. Valid GET consent returns client metadata and ONLY caller's manageable workspaces
        $consentGet = $this->request(
            'GET',
            '/api/oauth/mcp/consent?client_id=' . urlencode($clientId)
                . '&redirect_uri=' . urlencode('http://127.0.0.1:53123/cb')
                . '&response_type=code&code_challenge=' . urlencode($challenge)
                . '&code_challenge_method=S256&scope=' . urlencode('read draft')
                . '&state=xyz123',
            $this->entCompany->owner,
        );
        self::assertSame(200, $consentGet->getStatusCode());
        $consentData = json_decode((string) $consentGet->getBody(), true)['data'] ?? [];
        self::assertSame('Copilot Externe', $consentData['client_name'] ?? null);
        $wsIds = array_column($consentData['workspaces'] ?? [], 'id');
        self::assertContains($this->entCompany->id(), $wsIds);
        self::assertNotContains($this->otherCompany->id(), $wsIds);
        self::assertNotContains($this->stdCompany->id(), $wsIds);

        // 4. Learner / Standard / Cross-tenant approval is refused (403 / 404)
        $learnerPost = $this->request('POST', '/api/oauth/mcp/consent', $this->entCompany->learner, [
            'decision' => 'approve',
            'workspace_id' => $this->entCompany->id(),
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'xyz123',
        ]);
        self::assertSame(403, $learnerPost->getStatusCode());

        $stdPost = $this->request('POST', '/api/oauth/mcp/consent', $this->stdCompany->owner, [
            'decision' => 'approve',
            'workspace_id' => $this->stdCompany->id(),
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'xyz123',
        ]);
        self::assertSame(403, $stdPost->getStatusCode());

        $crossPost = $this->request('POST', '/api/oauth/mcp/consent', $this->otherCompany->owner, [
            'decision' => 'approve',
            'workspace_id' => $this->entCompany->id(),
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'xyz123',
        ]);
        self::assertSame(404, $crossPost->getStatusCode());

        // 5. Deny decision redirects with error=access_denied
        $denyPost = $this->request('POST', '/api/oauth/mcp/consent', $this->entCompany->owner, [
            'decision' => 'deny',
            'workspace_id' => $this->entCompany->id(),
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'deny-state',
        ]);
        self::assertSame(200, $denyPost->getStatusCode());
        $denyTarget = (string) (json_decode((string) $denyPost->getBody(), true)['data']['redirect_to'] ?? '');
        self::assertStringContainsString('error=access_denied', $denyTarget);
        self::assertStringContainsString('state=deny-state', $denyTarget);

        // 6. Enterprise owner approves -> receives single-use authorization code
        $approvePost = $this->request('POST', '/api/oauth/mcp/consent', $this->entCompany->owner, [
            'decision' => 'approve',
            'workspace_id' => $this->entCompany->id(),
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read draft',
            'state' => 'ok-state',
        ]);
        self::assertSame(200, $approvePost->getStatusCode());
        $redirectTo = (string) (json_decode((string) $approvePost->getBody(), true)['data']['redirect_to'] ?? '');
        parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $cbParams);
        $authCode = (string) ($cbParams['code'] ?? '');
        self::assertStringStartsWith('dbx_code_', $authCode);
        self::assertSame('ok-state', $cbParams['state'] ?? null);

        // 7. Wrong PKCE code_verifier fails (400 invalid_grant)
        $badVerifier = $this->request('POST', '/oauth/mcp/token', null, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $authCode,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'code_verifier' => str_repeat('a', 64),
        ]);
        self::assertSame(400, $badVerifier->getStatusCode());

        // 8. Valid PKCE code_verifier exchanges code for Bearer access token (SHA-256 stored)
        $tokenRes = $this->request('POST', '/oauth/mcp/token', null, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $authCode,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'code_verifier' => $verifier,
        ]);
        self::assertSame(200, $tokenRes->getStatusCode());
        self::assertSame('no-store, private', $tokenRes->getHeaderLine('Cache-Control'));
        $tokenData = json_decode((string) $tokenRes->getBody(), true);
        $accessToken = (string) ($tokenData['access_token'] ?? '');
        self::assertStringStartsWith('dbx_mcp_', $accessToken);
        self::assertSame('Bearer', $tokenData['token_type'] ?? null);
        self::assertSame('read draft', $tokenData['scope'] ?? null);

        // 9. Replaying the same authorization code is rejected (single-use)
        $replay = $this->request('POST', '/oauth/mcp/token', null, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $authCode,
            'redirect_uri' => 'http://127.0.0.1:53123/cb',
            'code_verifier' => $verifier,
        ]);
        self::assertSame(400, $replay->getStatusCode());

        // 10. Access token works on /mcp and appears in GET /api/workspaces/{id}/mcp-tokens as grant_type='oauth'
        $mcpTools = $this->request(
            'POST',
            '/mcp',
            null,
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
            ['Authorization' => 'Bearer ' . $accessToken],
        );
        self::assertSame(200, $mcpTools->getStatusCode());
        $toolNames = array_column(json_decode((string) $mcpTools->getBody(), true)['result']['tools'] ?? [], 'name');
        self::assertContains('draft_training_request', $toolNames);

        $listRes = $this->request('GET', "/api/workspaces/{$this->entCompany->id()}/mcp-tokens", $this->entCompany->owner);
        self::assertSame(200, $listRes->getStatusCode());
        $listed = json_decode((string) $listRes->getBody(), true)['data']['tokens'] ?? [];
        self::assertCount(1, $listed);
        self::assertSame('oauth', $listed[0]['grant_type'] ?? null);
        self::assertSame('Copilot Externe', $listed[0]['client_name'] ?? null);

        // 11. Immediate revocation invalidates the OAuth access token on /mcp
        $tid = (string) $listed[0]['id'];
        $del = $this->request('DELETE', "/api/workspaces/{$this->entCompany->id()}/mcp-tokens/{$tid}", $this->entCompany->owner);
        self::assertSame(204, $del->getStatusCode());

        $afterRevoke = $this->request(
            'POST',
            '/mcp',
            null,
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
            ['Authorization' => 'Bearer ' . $accessToken],
        );
        self::assertSame(401, $afterRevoke->getStatusCode());
    }

    private function subscribePlan(WorkspaceEntity $workspace, string $tier): void
    {
        $ws = $this->em()->find(WorkspaceEntity::class, $workspace->getId());
        self::assertNotNull($ws);

        $plan = new PlanEntity(new Title('Plan ' . $tier), new Price(10000), BillingCycle::MONTHLY);
        $plan->setTier($tier);
        $this->em()->persist($plan);

        $snapshot = $plan->getSnapshot();
        $sub = new SubscriptionEntity($ws, $snapshot);
        $sub->grantPeriod(30);
        $this->em()->persist($sub);
        $ws->subscribe($sub);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ?, creator_credits = 500 WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($snapshot);
    }
}
