<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Domain\Entities\WorkstationEntity;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\CourseEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * Lot 15, PR 15.1: Integration tests for the external DemoBox MCP Server (`/mcp`):
 * - Plan tier gating (Standard 403, Pro read-only, Enterprise read + draft)
 * - SHA-256 hashed tokens (`dbx_mcp_...`), one-time secret display, immediate revocation
 * - Streamable HTTP JSON-RPC 2.0 (`initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`)
 * - CapabilityProfile::mcpExternal() Criteria 14 (verified read + draft_training_request only)
 * - CreditMeter (`mcp:call`) debit & credits_exhausted refusal
 * - HMAC SecurityAuditTrail (`mcp.tool.called`), `ProviderNames::hide()`, and cross-tenant isolation.
 */
final class McpServerTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;
    private Company $otherEntCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('mcp-std-co');
        $this->proCompany = $this->company('mcp-pro-co');
        $this->entCompany = $this->company('mcp-ent-co');
        $this->otherEntCompany = $this->company('mcp-other-ent-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
        $this->subscribePlan($this->otherEntCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);

        $_ENV['AUDIT_LOG_HMAC_KEYS'] = (string) json_encode(['1' => base64_encode(str_repeat('k', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';
    }

    protected function tearDown(): void
    {
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
    }

    public function testPlanTierGuardsTokenLifecycleAndStreamableHttpProtocol(): void
    {
        // 1. Standard tier is refused (403 feature_not_included)
        $stdGet = $this->api('GET', "/api/workspaces/{$this->stdCompany->id()}/mcp-tokens", $this->stdCompany->owner);
        self::assertSame(200, $stdGet['status']);
        self::assertFalse($stdGet['body']['data']['entitled']);

        $stdCreate = $this->api('POST', "/api/workspaces/{$this->stdCompany->id()}/mcp-tokens", $this->stdCompany->owner, [
            'label' => 'Standard Attempt',
            'scopes' => ['read'],
        ]);
        self::assertSame(403, $stdCreate['status']);
        self::assertSame('feature_not_included', $stdCreate['body']['code'] ?? null);

        // 2. Learner / Creator cannot manage MCP tokens (403)
        $learner = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/mcp-tokens", $this->entCompany->learner);
        self::assertSame(403, $learner['status']);
        $creator = $this->api('POST', "/api/workspaces/{$this->entCompany->id()}/mcp-tokens", $this->entCompany->creator, ['label' => 'No']);
        self::assertSame(403, $creator['status']);

        // 3. Pro tier: read-only OK, draft scope refused (403 feature_not_included)
        $proDraft = $this->api('POST', "/api/workspaces/{$this->proCompany->id()}/mcp-tokens", $this->proCompany->owner, [
            'label' => 'Pro Draft Attempt',
            'scopes' => ['read', 'draft'],
        ]);
        self::assertSame(403, $proDraft['status']);
        self::assertSame('feature_not_included', $proDraft['body']['code'] ?? null);

        $proRead = $this->request('POST', "/api/workspaces/{$this->proCompany->id()}/mcp-tokens", $this->proCompany->owner, [
            'label' => 'Pro Reader',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $proRead->getStatusCode());
        self::assertSame('no-store, private', $proRead->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $proRead->getHeaderLine('X-Content-Type-Options'));
        $proReadBody = json_decode((string) $proRead->getBody(), true);
        $proSecret = (string) ($proReadBody['data']['token'] ?? '');
        self::assertStringStartsWith('dbx_mcp_', $proSecret);

        // Raw secret is never stored in DB (only SHA-256 hash)
        $storedHash = $this->connection()->fetchOne(
            'SELECT token_hash FROM mcp_token WHERE workspace_id = ?',
            [$this->proCompany->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(hash('sha256', $proSecret), $storedHash);

        // 4. Unauthenticated /mcp returns 401 with security headers
        $unauth = $this->request('POST', '/mcp', null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        self::assertSame(401, $unauth->getStatusCode());
        self::assertSame('no-store, private', $unauth->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $unauth->getHeaderLine('X-Content-Type-Options'));

        // 5. Streamable HTTP JSON-RPC 2.0 protocol with Pro token
        $init = $this->mcpCall($proSecret, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        self::assertSame(200, $init['status']);
        self::assertSame('DemoBox', $init['body']['result']['serverInfo']['name'] ?? null);

        $notif = $this->request(
            'POST',
            '/mcp',
            null,
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['Authorization' => 'Bearer ' . $proSecret],
        );
        self::assertSame(202, $notif->getStatusCode());

        $ping = $this->mcpCall($proSecret, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
        self::assertSame(200, $ping['status']);
        self::assertArrayHasKey('result', $ping['body']);

        // Pro token sees only the 5 read tools (NOT draft_training_request)
        $proTools = $this->mcpCall($proSecret, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
        $proNames = array_column($proTools['body']['result']['tools'] ?? [], 'name');
        self::assertContains('search_knowledge', $proNames);
        self::assertContains('list_courses', $proNames);
        self::assertContains('read_course', $proNames);
        self::assertContains('find_tutorials', $proNames);
        self::assertContains('get_value_report', $proNames);
        self::assertNotContains('draft_training_request', $proNames);
        self::assertNotContains('publish_course', $proNames);
        self::assertNotContains('start_recording', $proNames);

        // 6. Revocation immediately invalidates the token
        $proTid = (string) $proReadBody['data']['id'];
        $revoke = $this->api('DELETE', "/api/workspaces/{$this->proCompany->id()}/mcp-tokens/{$proTid}", $this->proCompany->owner);
        self::assertSame(204, $revoke['status']);

        $afterRevoke = $this->mcpCall($proSecret, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping']);
        self::assertSame(401, $afterRevoke['status']);
    }

    public function testEnterpriseDraftCriteria14CrossTenantIsolationCreditsAndAudit(): void
    {
        // Seed a course in entCompany (with a provider name in title to verify ProviderNames::hide)
        // and another course in otherEntCompany to verify strict multi-tenant isolation.
        $entWs = $this->em()->find(WorkspaceEntity::class, $this->entCompany->workspace->getId());
        $entOwner = $this->em()->find(UserEntity::class, $this->entCompany->owner->getId());
        $otherWs = $this->em()->find(WorkspaceEntity::class, $this->otherEntCompany->workspace->getId());
        $otherOwner = $this->em()->find(UserEntity::class, $this->otherEntCompany->owner->getId());
        self::assertNotNull($entWs);
        self::assertNotNull($entOwner);
        self::assertNotNull($otherWs);
        self::assertNotNull($otherOwner);

        $entCourse = new CourseEntity($entWs, $entOwner, 'Procédure Facturation OpenAI Test', 'fr');
        $otherCourse = new CourseEntity($otherWs, $otherOwner, 'Secret Autre Entreprise', 'fr');
        $this->em()->persist($entCourse);
        $this->em()->persist($otherCourse);
        $this->em()->flush();

        // Create Enterprise token with read + draft scopes
        $entCreate = $this->api('POST', "/api/workspaces/{$this->entCompany->id()}/mcp-tokens", $this->entCompany->owner, [
            'label' => 'Enterprise Copilot',
            'scopes' => ['read', 'draft'],
        ]);
        self::assertSame(201, $entCreate['status']);
        $entSecret = (string) $entCreate['body']['data']['token'];

        // tools/list includes draft_training_request
        $tools = $this->mcpCall($entSecret, ['jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/list']);
        $names = array_column($tools['body']['result']['tools'] ?? [], 'name');
        self::assertContains('draft_training_request', $names);

        // list_courses sees ONLY entCompany's course and hides provider names
        $listRes = $this->mcpCall($entSecret, [
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => ['name' => 'list_courses', 'arguments' => []],
        ]);
        self::assertSame(200, $listRes['status']);
        $courses = $listRes['body']['result']['structuredContent']['courses'] ?? [];
        self::assertCount(1, $courses);
        self::assertStringNotContainsString('OpenAI', (string) ($courses[0]['title'] ?? ''));

        // Cross-tenant read_course on otherCompany's course UUID is refused
        $crossRead = $this->mcpCall($entSecret, [
            'jsonrpc' => '2.0',
            'id' => 12,
            'method' => 'tools/call',
            'params' => ['name' => 'read_course', 'arguments' => ['course_id' => (string) $otherCourse->getId()->getValue()]],
        ]);
        self::assertArrayHasKey('error', $crossRead['body']);

        // Disallowed tool (Criteria 14) is refused
        $denied = $this->mcpCall($entSecret, [
            'jsonrpc' => '2.0',
            'id' => 13,
            'method' => 'tools/call',
            'params' => ['name' => 'publish_course', 'arguments' => []],
        ]);
        self::assertSame(-32602, $denied['body']['error']['code'] ?? null);

        // draft_training_request creates a DRAFT (Criteria 14) awaiting human validation — NEVER picked up by desktop agents
        $draft = $this->mcpCall($entSecret, [
            'jsonrpc' => '2.0',
            'id' => 14,
            'method' => 'tools/call',
            'params' => [
                'name' => 'draft_training_request',
                'arguments' => [
                    'prompt' => 'Créer un devis client dans le CRM',
                    'software' => 'web',
                    'url' => 'https://crm.example.com/quotes',
                ],
            ],
        ]);
        self::assertSame(200, $draft['status']);
        $draftData = $draft['body']['result']['structuredContent'] ?? [];
        self::assertSame('draft', $draftData['status'] ?? null);
        self::assertTrue($draftData['requires_human_validation'] ?? false);
        self::assertNotEmpty($draftData['training_request_id'] ?? null);

        // Verify persisted DB status is 'draft' and desktop agent polling NEVER picks it up
        $persistedStatus = $this->connection()->fetchOne(
            'SELECT status FROM training_request WHERE workspace_id = ? ORDER BY created_at DESC LIMIT 1',
            [$this->entCompany->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame('draft', $persistedStatus);

        $station = new WorkstationEntity(
            $this->em()->find(WorkspaceEntity::class, $this->entCompany->workspace->getId()),
            new Name('PC-MCP-Draft-Check'),
            $this->em()->find(UserEntity::class, $this->entCompany->owner->getId()),
        );
        $agentToken = (string) $station->getToken();
        $this->em()->persist($station);
        $this->em()->flush();

        $nextForAgent = $this->request('GET', '/api/agent/requests/next', null, [], ['Authorization' => 'Bearer ' . $agentToken]);
        self::assertSame(204, $nextForAgent->getStatusCode(), 'MCP draft training request must NEVER be picked up by agents without human validation');

        // Verify security_audit_log recorded mcp.tool.called
        $auditCount = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_log WHERE event_type = 'mcp.tool.called' AND outcome = 'success'",
        );
        self::assertGreaterThanOrEqual(2, $auditCount);

        // Verify mcp:call rate line is registered in CreditRates
        $rates = $this->service(CreditRates::class);
        $mcpLine = null;
        foreach ($rates->lines() as $line) {
            if (($line['key'] ?? null) === 'mcp:call') {
                $mcpLine = $line;
                break;
            }
        }
        self::assertNotNull($mcpLine, 'mcp:call line must be present in CreditRates::GRID');

        // Exhaust credits via Credits::consume -> tools/call returns 402 credits_exhausted
        $credits = $this->service(Credits::class);
        $wsRef = $this->em()->find(WorkspaceEntity::class, $this->entCompany->workspace->getId());
        $ownerRef = $this->em()->find(UserEntity::class, $this->entCompany->owner->getId());
        self::assertNotNull($wsRef);
        self::assertNotNull($ownerRef);
        $avail = (float) $credits->balance($wsRef)['available'];
        if ($avail > 0) {
            $credits->consume($wsRef, $ownerRef, 'test', $avail, 'exhaust-mcp-test');
            $this->em()->flush();
        }
        $this->em()->clear();

        $exhausted = $this->mcpCall($entSecret, [
            'jsonrpc' => '2.0',
            'id' => 15,
            'method' => 'tools/call',
            'params' => ['name' => 'get_value_report', 'arguments' => ['period' => '30d']],
        ]);
        self::assertSame(402, $exhausted['status']);
        self::assertSame('credits_exhausted', $exhausted['body']['error']['data']['code'] ?? null);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function api(string $method, string $path, UserEntity $user, array $body = []): array
    {
        $response = $this->request($method, $path, $user, $body);
        $decoded = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * @param array<string,mixed> $rpcPayload
     * @return array{status:int,body:array<string,mixed>}
     */
    private function mcpCall(string $secret, array $rpcPayload): array
    {
        $response = $this->request('POST', '/mcp', null, $rpcPayload, ['Authorization' => 'Bearer ' . $secret]);
        $decoded = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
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
