<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\CopilotDomainPolicy;
use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.2: End-to-end integration tests for enterprise Copilot domain allowlist,
 * scoped personal Bearer tokens (`dbx_cop_...`), extension endpoints (`/api/copilot/ext/*`),
 * strict domain blocking (zero gap/KB leakage), cross-workspace isolation, and instant revocation.
 */
final class CopilotExtensionTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $otherProCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('c', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';

        $this->stdCompany = $this->company('std-ext-corp');
        $this->proCompany = $this->company('pro-ext-corp');
        $this->otherProCompany = $this->company('other-pro-ext-corp');

        $this->attachPlan($this->stdCompany->workspace, 'Standard', 'standard');
        $this->attachPlan($this->proCompany->workspace, 'Pro', 'pro');
        $this->attachPlan($this->otherProCompany->workspace, 'Pro', 'pro');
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

    public function testDomainPolicyValidationAndMatching(): void
    {
        self::assertSame('crm.acme.com', CopilotDomainPolicy::normalizeDomainPattern('https://CRM.Acme.com/deals/42?a=1'));
        self::assertSame('*.salesforce.com', CopilotDomainPolicy::normalizeDomainPattern('*.SalesForce.com'));
        self::assertSame(
            ['crm.acme.com', '*.salesforce.com'],
            CopilotDomainPolicy::normalizeDomainList(['crm.acme.com', 'CRM.ACME.COM', '  ', '*.salesforce.com']),
        );

        self::assertTrue(CopilotDomainPolicy::isHostAllowed('crm.acme.com', ['crm.acme.com']));
        self::assertTrue(CopilotDomainPolicy::isHostAllowed('eu1.salesforce.com', ['*.salesforce.com']));
        self::assertFalse(CopilotDomainPolicy::isHostAllowed('salesforce.com', ['*.salesforce.com']));
        self::assertFalse(CopilotDomainPolicy::isHostAllowed('evil-salesforce.com', ['*.salesforce.com']));
        self::assertFalse(CopilotDomainPolicy::isHostAllowed('mail.google.com', ['crm.acme.com', '*.salesforce.com']));
        self::assertFalse(CopilotDomainPolicy::isHostAllowed('crm.acme.com', []));

        foreach (['*', '*.com', 'localhost', '127.0.0.1', 'not a domain'] as $bad) {
            try {
                CopilotDomainPolicy::normalizeDomainPattern($bad);
                self::fail("Expected InvalidArgumentException for {$bad}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAllowlistTokensExtensionEndpointsAndRevocation(): void
    {
        $em = $this->em();
        $proWs = $em->find(WorkspaceEntity::class, $this->proCompany->workspace->getId()->getValue());
        $otherWs = $em->find(WorkspaceEntity::class, $this->otherProCompany->workspace->getId()->getValue());
        self::assertInstanceOf(WorkspaceEntity::class, $proWs);
        self::assertInstanceOf(WorkspaceEntity::class, $otherWs);

        $proSig = new CopilotStepSignatureEntity(
            $proWs,
            1,
            'Créer un devis',
            'Cliquez sur Nouveau devis puis sélectionnez le client.',
            CopilotStepSignatureEntity::CHANNEL_WEB,
            'crm.acme.com',
            '/quotes/:id',
            null,
            null,
            'button[data-test="new-quote"]',
        );
        $otherSig = new CopilotStepSignatureEntity(
            $otherWs,
            1,
            'Autre entreprise',
            'Étape isolée.',
            CopilotStepSignatureEntity::CHANNEL_WEB,
            'crm.acme.com',
            '/quotes/:id',
        );
        $em->persist($proSig);
        $em->persist($otherSig);
        $em->flush();

        // 1. Standard plan cannot save domain allowlist or issue extension tokens (403)
        $stdDomains = $this->request(
            'PUT',
            '/api/workspaces/' . $this->stdCompany->id() . '/copilot/domains',
            $this->stdCompany->owner,
            ['allowed_domains' => ['crm.acme.com']],
        );
        self::assertSame(403, $stdDomains->getStatusCode());

        $stdToken = $this->request(
            'POST',
            '/api/copilot/tokens',
            $this->stdCompany->learner,
            ['label' => 'Mon Chrome'],
            ['X-Workspace-Id' => $this->stdCompany->id()],
        );
        self::assertSame(403, $stdToken->getStatusCode());

        // 2. Pro learner cannot edit domain allowlist (403), Pro owner CAN (200)
        $learnerDomains = $this->request(
            'PUT',
            '/api/workspaces/' . $this->proCompany->id() . '/copilot/domains',
            $this->proCompany->learner,
            ['allowed_domains' => ['crm.acme.com']],
        );
        self::assertSame(403, $learnerDomains->getStatusCode());

        // 3. Pro learner issues a scoped personal extension token
        $issueRes = $this->request(
            'POST',
            '/api/copilot/tokens',
            $this->proCompany->learner,
            ['label' => 'Chrome Bureau'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(201, $issueRes->getStatusCode());
        $issued = json_decode((string) $issueRes->getBody(), true)['data'] ?? [];
        $secret = (string) ($issued['secret'] ?? '');
        $tokenId = (string) ($issued['token']['id'] ?? '');
        self::assertStringStartsWith('dbx_cop_', $secret);
        self::assertNotSame('', $tokenId);

        // 4. Before any domain is configured, /api/copilot/ext/resolve strictly refuses (domain_not_allowed)
        $unconfiguredRes = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['url' => 'https://crm.acme.com/quotes/123'],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $unconfiguredRes->getStatusCode());
        $unconfiguredData = json_decode((string) $unconfiguredRes->getBody(), true)['data'] ?? [];
        self::assertFalse($unconfiguredData['resolved'] ?? true);
        self::assertSame('domain_not_allowed', $unconfiguredData['source'] ?? null);

        // 5. Pro owner configures enterprise domain allowlist
        $saveDomains = $this->request(
            'PUT',
            '/api/workspaces/' . $this->proCompany->id() . '/copilot/domains',
            $this->proCompany->owner,
            ['allowed_domains' => ['https://CRM.Acme.com/anything', '*.erp.acme.com']],
        );
        self::assertSame(200, $saveDomains->getStatusCode());
        $savedDomains = json_decode((string) $saveDomains->getBody(), true)['data']['allowed_domains'] ?? [];
        self::assertSame(['crm.acme.com', '*.erp.acme.com'], $savedDomains);

        // 6. Extension /ext/config returns workspace name and normalized allowlist
        $cfgRes = $this->request(
            'GET',
            '/api/copilot/ext/config',
            null,
            [],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $cfgRes->getStatusCode());
        $cfgData = json_decode((string) $cfgRes->getBody(), true)['data'] ?? [];
        self::assertSame(['crm.acme.com', '*.erp.acme.com'], $cfgData['allowed_domains'] ?? []);
        self::assertTrue($cfgData['plan_enabled'] ?? false);

        // 7. Non-allowlisted domain is blocked WITHOUT recording an unanswered gap
        $blockedRes = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['url' => 'https://mail.google.com/inbox', 'query' => 'Mon mot de passe banque'],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $blockedRes->getStatusCode());
        $blockedData = json_decode((string) $blockedRes->getBody(), true)['data'] ?? [];
        self::assertSame('domain_not_allowed', $blockedData['source'] ?? null);

        $gapCount = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM copilot_unanswered_gap WHERE workspace_id = ?',
            [$proWs->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(0, $gapCount, 'Blocked domains must NEVER record an unanswered gap');

        // 8. Allowlisted domain resolves the workspace step signature with DOM selector
        $okResolve = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['url' => 'https://crm.acme.com/quotes/88412?token=secret'],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $okResolve->getStatusCode());
        $okData = json_decode((string) $okResolve->getBody(), true)['data'] ?? [];
        self::assertTrue($okData['resolved'] ?? false);
        self::assertSame('step_signature', $okData['source'] ?? null);
        self::assertSame('button[data-test="new-quote"]', $okData['steps'][0]['dom_selector'] ?? null);

        // 9. Extension feedback works on own workspace signature, returns 404 on other workspace's signature
        $fbOwn = $this->request(
            'POST',
            '/api/copilot/ext/feedback',
            null,
            ['signature_id' => (string) $proSig->getId()->getValue(), 'stuck' => false],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $fbOwn->getStatusCode());

        $fbCross = $this->request(
            'POST',
            '/api/copilot/ext/feedback',
            null,
            ['signature_id' => (string) $otherSig->getId()->getValue(), 'stuck' => true],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(404, $fbCross->getStatusCode());

        // 9b. Unanswered gap on allowlisted URL with email & long token in path NEVER stores raw PII in url_path
        $piiGapRes = $this->request(
            'POST',
            '/api/copilot/ext/resolve',
            null,
            ['url' => 'https://crm.acme.com/clients/alice@corp.fr/token/abcdefghijklmnopqrstuvwxyz999/profil'],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(200, $piiGapRes->getStatusCode());
        $piiGapData = json_decode((string) $piiGapRes->getBody(), true)['data'] ?? [];
        self::assertSame('unanswered', $piiGapData['source'] ?? null);
        $storedPath = (string) $this->connection()->fetchOne(
            'SELECT url_path FROM copilot_unanswered_gap WHERE workspace_id = ? ORDER BY created_at DESC LIMIT 1',
            [$proWs->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame('/clients/:id/token/:id/profil', $storedPath);
        self::assertStringNotContainsString('alice@corp.fr', $storedPath);

        // 9c. Suspended user (SCIM inactive) is immediately rejected with 401 on /api/copilot/ext/*
        $managedLearner = $this->em()->find(UserEntity::class, $this->proCompany->learner->getId());
        self::assertInstanceOf(UserEntity::class, $managedLearner);
        $managedLearner->setStatus(Status::INACTIVE);
        $this->em()->flush();

        $suspendedRes = $this->request(
            'GET',
            '/api/copilot/ext/config',
            null,
            [],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(401, $suspendedRes->getStatusCode());

        // Reactivate user before testing explicit token revocation
        $managedLearner = $this->em()->find(UserEntity::class, $this->proCompany->learner->getId());
        self::assertInstanceOf(UserEntity::class, $managedLearner);
        $managedLearner->setStatus(Status::ACTIVE);
        $this->em()->flush();

        // 10. Workspace owner revokes the learner's token -> immediate 401 on /ext/*
        $revokeRes = $this->request(
            'DELETE',
            '/api/copilot/tokens/' . $tokenId,
            $this->proCompany->owner,
            [],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $revokeRes->getStatusCode());

        $afterRevoke = $this->request(
            'GET',
            '/api/copilot/ext/config',
            null,
            [],
            ['Authorization' => 'Bearer ' . $secret],
        );
        self::assertSame(401, $afterRevoke->getStatusCode());
    }
}
