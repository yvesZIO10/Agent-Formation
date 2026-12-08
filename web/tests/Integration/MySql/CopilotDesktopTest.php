<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.3: Integration tests for Windows Learner MSIX Desktop Copilot settings,
 * Enterprise plan gating (`FEATURE_COPILOT_DESKTOP`), explicit visual capture opt-in (default OFF),
 * HMAC audit trail, and Bearer-authenticated desktop resolution (`/api/copilot/ext/resolve`).
 */
final class CopilotDesktopTest extends HttpTestCase
{
    private Company $proCompany;
    private Company $entCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('d', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';

        $this->proCompany = $this->company('pro-desk-corp');
        $this->entCompany = $this->company('ent-desk-corp');

        $this->attachPlan($this->proCompany->workspace, 'Pro', 'pro');
        $this->attachPlan($this->entCompany->workspace, 'Enterprise', 'enterprise');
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

    public function testEnterpriseDesktopOptInAndBearerDesktopResolution(): void
    {
        $em = $this->em();
        $entWs = $em->find(WorkspaceEntity::class, $this->entCompany->workspace->getId()->getValue());
        self::assertInstanceOf(WorkspaceEntity::class, $entWs);

        $sig = new CopilotStepSignatureEntity(
            $entWs,
            1,
            'Valider le tableau croisé',
            'Cliquez sur Données puis Actualiser tout.',
            CopilotStepSignatureEntity::CHANNEL_DESKTOP,
            null,
            null,
            'excel.exe',
            'Clôture mensuelle',
        );
        $em->persist($sig);
        $em->flush();

        // 1. Pro plan cannot enable desktop visual opt-in (403 feature_not_included)
        $proPut = $this->request(
            'PUT',
            '/api/workspaces/' . $this->proCompany->id() . '/copilot/desktop-settings',
            $this->proCompany->owner,
            ['desktop_visual_opt_in' => true],
        );
        self::assertSame(403, $proPut->getStatusCode());

        // 2. Pro learner token cannot resolve desktop channel (403 feature_not_included)
        $proTokRes = $this->request(
            'POST',
            '/api/copilot/tokens',
            $this->proCompany->learner,
            ['label' => 'PC Pro'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(201, $proTokRes->getStatusCode());
        $proSecret = (string) (json_decode((string) $proTokRes->getBody(), true)['data']['secret'] ?? '');

        $proDesktopRes = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['channel' => 'desktop', 'process_name' => 'EXCEL.EXE', 'window_title' => 'Clôture mensuelle'],
            ['Authorization' => 'Bearer ' . $proSecret],
        );
        self::assertSame(403, $proDesktopRes->getStatusCode());

        // 3. Enterprise defaults to desktop_visual_opt_in = false
        $entGet = $this->request(
            'GET',
            '/api/workspaces/' . $this->entCompany->id() . '/copilot/desktop-settings',
            $this->entCompany->owner,
            [],
        );
        self::assertSame(200, $entGet->getStatusCode());
        $entSettings = json_decode((string) $entGet->getBody(), true)['data'] ?? [];
        self::assertTrue($entSettings['entitled_desktop'] ?? false);
        self::assertFalse($entSettings['desktop_visual_opt_in'] ?? true);

        // 4. Enterprise learner issues scoped token and resolves desktop process/title WITHOUT visual capture
        $entTokRes = $this->request(
            'POST',
            '/api/copilot/tokens',
            $this->entCompany->learner,
            ['label' => 'Poste Apprenant Windows'],
            ['X-Workspace-Id' => $this->entCompany->id()],
        );
        self::assertSame(201, $entTokRes->getStatusCode());
        $entSecret = (string) (json_decode((string) $entTokRes->getBody(), true)['data']['secret'] ?? '');

        $cfgBefore = $this->request(
            'GET',
            '/api/copilot/ext/config',
            null,
            [],
            ['Authorization' => 'Bearer ' . $entSecret],
        );
        self::assertSame(200, $cfgBefore->getStatusCode());
        $cfgBeforeData = json_decode((string) $cfgBefore->getBody(), true)['data'] ?? [];
        self::assertTrue($cfgBeforeData['desktop_enabled'] ?? false);
        self::assertFalse($cfgBeforeData['desktop_visual_opt_in'] ?? true);

        $deskOk = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['channel' => 'desktop', 'process_name' => 'EXCEL.EXE', 'window_title' => 'Clôture mensuelle - T4.xlsx'],
            ['Authorization' => 'Bearer ' . $entSecret],
        );
        self::assertSame(200, $deskOk->getStatusCode());
        $deskData = json_decode((string) $deskOk->getBody(), true)['data'] ?? [];
        self::assertTrue($deskData['resolved'] ?? false);
        self::assertSame('step_signature', $deskData['source'] ?? null);
        self::assertSame('Valider le tableau croisé', $deskData['steps'][0]['step_label'] ?? null);

        // 5. Visual capture request is STRICTLY REFUSED (403) while enterprise opt-in is OFF
        $visBlocked = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            [
                'channel' => 'desktop',
                'process_name' => 'EXCEL.EXE',
                'window_title' => 'Clôture mensuelle',
                'visual_capture_explicit' => true,
            ],
            ['Authorization' => 'Bearer ' . $entSecret],
        );
        self::assertSame(403, $visBlocked->getStatusCode());
        self::assertSame(
            'visual_capture_not_enabled',
            json_decode((string) $visBlocked->getBody(), true)['code'] ?? null,
        );

        // 5b. Session-authenticated /api/copilot/resolve ALSO refuses visual_capture_explicit when opt-in is OFF
        $sessionVisBlocked = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->entCompany->learner,
            [
                'channel' => 'desktop',
                'process_name' => 'EXCEL.EXE',
                'window_title' => 'Clôture mensuelle',
                'visual_capture_explicit' => true,
            ],
            ['X-Workspace-Id' => $this->entCompany->id()],
        );
        self::assertSame(403, $sessionVisBlocked->getStatusCode());
        self::assertSame(
            'visual_capture_not_enabled',
            json_decode((string) $sessionVisBlocked->getBody(), true)['code'] ?? null,
        );

        // 5c. Web channel NEVER accepts visual_capture_explicit (even when domain is allowlisted)
        $this->request(
            'PUT',
            '/api/workspaces/' . $this->entCompany->id() . '/copilot/domains',
            $this->entCompany->owner,
            ['allowed_domains' => ['erp.ent.fr']],
        );
        $webVisBlocked = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            [
                'channel' => 'web',
                'url' => 'https://erp.ent.fr/invoices',
                'visual_capture_explicit' => true,
            ],
            ['Authorization' => 'Bearer ' . $entSecret],
        );
        self::assertSame(403, $webVisBlocked->getStatusCode());
        self::assertSame(
            'visual_capture_not_enabled',
            json_decode((string) $webVisBlocked->getBody(), true)['code'] ?? null,
        );

        // 6. Enterprise admin enables opt-in -> audit log written & explicit visual capture allowed
        $entPut = $this->request(
            'PUT',
            '/api/workspaces/' . $this->entCompany->id() . '/copilot/desktop-settings',
            $this->entCompany->owner,
            ['desktop_visual_opt_in' => true],
        );
        self::assertSame(200, $entPut->getStatusCode());
        self::assertTrue(json_decode((string) $entPut->getBody(), true)['data']['desktop_visual_opt_in'] ?? false);

        $auditCount = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_log WHERE event_type = 'copilot.desktop.visual_opt_in.updated' AND outcome = 'success'",
        );
        self::assertGreaterThanOrEqual(1, $auditCount);

        $visAllowed = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            [
                'channel' => 'desktop',
                'process_name' => 'EXCEL.EXE',
                'window_title' => 'Clôture mensuelle',
                'visual_capture_explicit' => true,
            ],
            ['Authorization' => 'Bearer ' . $entSecret],
        );
        self::assertSame(200, $visAllowed->getStatusCode());
    }
}
