<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * End-to-end MySQL integration test for Pillar 2 ("Agent dans mon Chrome" — grouped orange DemoBox tabs):
 * - Heartbeat presence & multi-tab sanitization
 * - Atomic command claim (`pending` -> `running`, zero duplicate delivery)
 * - Result submission updating grouped tabs live
 * - Strict RBAC (learner 403, unauthenticated 401, cross-user & cross-company isolation, invalid scheme 422)
 */
final class ChromeAgentBridgeIntegrationTest extends HttpTestCase
{
    private Company $proCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('d', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';

        $this->proCompany = $this->company('chrome-agent-pro');
        $this->otherCompany = $this->company('chrome-agent-other');

        $this->attachPlan($this->proCompany->workspace, 'Pro Chrome', 'pro');
        $this->attachPlan($this->otherCompany->workspace, 'Pro Other', 'pro');
    }

    protected function tearDown(): void
    {
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
    }

    private function attachPlan(WorkspaceEntity $ws, string $title, string $tier): void
    {
        $em = $this->em();
        $managedWs = $em->find(WorkspaceEntity::class, $ws->getId());
        self::assertNotNull($managedWs);

        $plan = new PlanEntity(
            new Title($title . ' ' . uniqid()),
            new Price(10000),
            BillingCycle::MONTHLY,
        );
        $plan->setTier($tier);
        $em->persist($plan);

        $snapshot = $plan->getSnapshot();
        $sub = new SubscriptionEntity($managedWs, $snapshot);
        $sub->grantPeriod(30);
        $em->persist($sub);
        $managedWs->subscribe($sub);
        $em->flush();

        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ?, creator_credits = 500 WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $em->refresh($snapshot);
    }

    private function issueExtensionToken(Company $company, mixed $user, string $label): string
    {
        $resp = $this->request(
            'POST',
            '/api/copilot/tokens',
            $user,
            ['label' => $label],
            ['X-Workspace-Id' => $company->id()],
        );
        self::assertSame(201, $resp->getStatusCode(), (string) $resp->getBody());
        $body = json_decode((string) $resp->getBody(), true);
        $secret = (string) ($body['data']['secret'] ?? '');
        self::assertStringStartsWith('dbx_cop_', $secret);

        return $secret;
    }

    public function testGroupedTabsLifecycleAtomicClaimAndStrictIsolation(): void
    {
        $creatorToken = $this->issueExtensionToken($this->proCompany, $this->proCompany->creator, 'Chrome Créateur');
        $ownerToken = $this->issueExtensionToken($this->proCompany, $this->proCompany->owner, 'Chrome Owner');
        $learnerToken = $this->issueExtensionToken($this->proCompany, $this->proCompany->learner, 'Chrome Apprenant');

        // 1. Extension config advertises chrome_agent_enabled for creator, false for learner
        $cfgCreator = $this->request('GET', '/api/copilot/ext/config', null, [], ['Authorization' => "Bearer {$creatorToken}"]);
        self::assertSame(200, $cfgCreator->getStatusCode());
        $cfgCreatorData = json_decode((string) $cfgCreator->getBody(), true)['data'];
        self::assertTrue($cfgCreatorData['chrome_agent_enabled']);

        $cfgLearner = $this->request('GET', '/api/copilot/ext/config', null, [], ['Authorization' => "Bearer {$learnerToken}"]);
        self::assertSame(200, $cfgLearner->getStatusCode());
        $cfgLearnerData = json_decode((string) $cfgLearner->getBody(), true)['data'];
        self::assertFalse($cfgLearnerData['chrome_agent_enabled']);

        // 2. Unauthenticated -> 401; Learner -> 403 on heartbeat & workspace endpoint
        $unauth = $this->request('POST', '/api/copilot/ext/agent/heartbeat', null, ['tabs' => []]);
        self::assertSame(401, $unauth->getStatusCode());

        $learnerHb = $this->request(
            'POST',
            '/api/copilot/ext/agent/heartbeat',
            null,
            ['tabs' => []],
            ['Authorization' => "Bearer {$learnerToken}"],
        );
        self::assertSame(403, $learnerHb->getStatusCode());

        $learnerWs = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent', $this->proCompany->learner);
        self::assertSame(403, $learnerWs->getStatusCode());

        // 3. Creator extension sends heartbeat with 3 grouped tabs (incl. secret query param)
        $hb1 = $this->request(
            'POST',
            '/api/copilot/ext/agent/heartbeat',
            null,
            [
                'status' => 'online',
                'label' => 'Chrome Bureau',
                'tab_group_title' => 'DemoBox',
                'extension_version' => '1.2.0',
                'tabs' => [
                    ['tab_id' => 10, 'title' => 'Claude', 'url' => 'https://claude.ai/new?token=SECRET123', 'active' => true, 'group_id' => 7],
                    ['tab_id' => 11, 'title' => 'Portia', 'url' => 'https://recette.avatawork.com/app/chat/1', 'active' => false, 'group_id' => 7],
                    ['tab_id' => 12, 'title' => 'DemoBox', 'url' => 'https://demobox.yves-sieni.com/app', 'active' => false, 'group_id' => 7],
                ],
            ],
            ['Authorization' => "Bearer {$creatorToken}"],
        );
        self::assertSame(200, $hb1->getStatusCode(), (string) $hb1->getBody());
        $hb1Data = json_decode((string) $hb1->getBody(), true)['data'];
        self::assertNull($hb1Data['command']);
        self::assertTrue($hb1Data['session']['connected']);
        self::assertSame(3, $hb1Data['session']['tabs_count']);

        // 4. Creator sees connected + 3 tabs; Owner does NOT see Creator's private Chrome session
        $creatorStatus = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent', $this->proCompany->creator);
        self::assertSame(200, $creatorStatus->getStatusCode());
        $creatorStatusData = json_decode((string) $creatorStatus->getBody(), true)['data'];
        self::assertTrue($creatorStatusData['connected']);
        self::assertCount(3, $creatorStatusData['tabs']);
        self::assertSame('https://claude.ai/new', $creatorStatusData['tabs'][0]['url']);

        $ownerStatus = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent', $this->proCompany->owner);
        self::assertSame(200, $ownerStatus->getStatusCode());
        $ownerStatusData = json_decode((string) $ownerStatus->getBody(), true)['data'];
        self::assertFalse($ownerStatusData['connected']);
        self::assertSame([], $ownerStatusData['tabs']);

        // 5. Forbidden scheme rejected with 422
        $badUrl = $this->request(
            'POST',
            '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent/commands',
            $this->proCompany->creator,
            ['action' => 'open_tab', 'payload' => ['url' => 'chrome://settings']],
        );
        self::assertSame(422, $badUrl->getStatusCode());

        // 6. Enqueue valid open_tab command for a 4th grouped tab
        $enq = $this->request(
            'POST',
            '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent/commands',
            $this->proCompany->creator,
            ['action' => 'open_tab', 'payload' => ['url' => 'https://example.com/guide']],
        );
        self::assertSame(201, $enq->getStatusCode(), (string) $enq->getBody());
        $cmdId = (string) json_decode((string) $enq->getBody(), true)['data']['id'];
        self::assertNotSame('', $cmdId);

        // 7. Creator extension claims command atomically; second heartbeat gets null
        $hbClaim = $this->request(
            'POST',
            '/api/copilot/ext/agent/heartbeat',
            null,
            ['status' => 'online', 'tabs' => []],
            ['Authorization' => "Bearer {$creatorToken}"],
        );
        self::assertSame(200, $hbClaim->getStatusCode());
        $claimed = json_decode((string) $hbClaim->getBody(), true)['data']['command'];
        self::assertIsArray($claimed);
        self::assertSame($cmdId, $claimed['id']);
        self::assertSame('open_tab', $claimed['action']);
        self::assertSame('running', $claimed['status']);

        $hbSecond = $this->request(
            'POST',
            '/api/copilot/ext/agent/heartbeat',
            null,
            ['status' => 'online', 'tabs' => []],
            ['Authorization' => "Bearer {$creatorToken}"],
        );
        self::assertSame(200, $hbSecond->getStatusCode());
        self::assertNull(json_decode((string) $hbSecond->getBody(), true)['data']['command']);

        // 8. Cross-user isolation: Owner's extension token CANNOT complete Creator's command (403)
        $hijack = $this->request(
            'POST',
            "/api/copilot/ext/agent/commands/{$cmdId}/result",
            null,
            ['ok' => true, 'result' => ['hijacked' => true]],
            ['Authorization' => "Bearer {$ownerToken}"],
        );
        self::assertSame(403, $hijack->getStatusCode());

        // 9. Creator's extension completes command and refreshes grouped tabs to 4
        $done = $this->request(
            'POST',
            "/api/copilot/ext/agent/commands/{$cmdId}/result",
            null,
            [
                'ok' => true,
                'result' => [
                    'tab_id' => 13,
                    'url' => 'https://example.com/guide',
                    'title' => 'Guide Example',
                    'tabs' => [
                        ['tab_id' => 10, 'title' => 'Claude', 'url' => 'https://claude.ai/new', 'active' => false, 'group_id' => 7],
                        ['tab_id' => 11, 'title' => 'Portia', 'url' => 'https://recette.avatawork.com/app/chat/1', 'active' => false, 'group_id' => 7],
                        ['tab_id' => 12, 'title' => 'DemoBox', 'url' => 'https://demobox.yves-sieni.com/app', 'active' => false, 'group_id' => 7],
                        ['tab_id' => 13, 'title' => 'Guide Example', 'url' => 'https://example.com/guide', 'active' => true, 'group_id' => 7],
                    ],
                ],
            ],
            ['Authorization' => "Bearer {$creatorToken}"],
        );
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame('completed', json_decode((string) $done->getBody(), true)['data']['status']);

        $finalStatus = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent', $this->proCompany->creator);
        $finalData = json_decode((string) $finalStatus->getBody(), true)['data'];
        self::assertCount(4, $finalData['tabs']);
        self::assertSame('completed', $finalData['recent_commands'][0]['status']);

        // 10. Cross-company isolation: Other company owner refused on Pro company
        $crossCo = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/chrome-agent', $this->otherCompany->owner);
        self::assertContains($crossCo->getStatusCode(), [403, 404]);
    }
}
