<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaAssets;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Shared\Domain\PiiRedactor;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * Lot 14, PR 14.4: Integration tests for opt-in `privacy.auto_pii_blur` (Enterprise tier),
 * strict plan gating, local PII detection & redaction (Luhn cards, IBAN, emails, phones, secrets
 * with zero false positives on invoice/order IDs), propagation to desktop agent & cross-tenant isolation.
 */
final class AutoPiiBlurTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('pii-std-co');
        $this->proCompany = $this->company('pii-pro-co');
        $this->entCompany = $this->company('pii-ent-co');
        $this->otherCompany = $this->company('pii-other-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
    }

    public function testPlanTierGuardsOptInDefaultOffAndCrossTenantIsolation(): void
    {
        // 1. Default is OFF everywhere; Standard & Pro cannot enable auto_pii_blur (HTTP 403 feature_not_included).
        foreach ([$this->stdCompany, $this->proCompany] as $co) {
            $get = $this->api('GET', "/api/workspaces/{$co->id()}/privacy", $co->owner);
            self::assertSame(200, $get['status']);
            self::assertFalse($get['body']['data']['entitled']);
            self::assertFalse($get['body']['data']['auto_pii_blur']);

            $put = $this->api('PUT', "/api/workspaces/{$co->id()}/privacy", $co->owner, ['auto_pii_blur' => true]);
            self::assertSame(403, $put['status']);
            self::assertSame('feature_not_included', $put['body']['code'] ?? null);
        }

        // 2. Learner / Creator cannot access workspace privacy settings (403).
        $learner = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->entCompany->learner);
        self::assertSame(403, $learner['status']);
        $creator = $this->api('PUT', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->entCompany->creator, ['auto_pii_blur' => true]);
        self::assertSame(403, $creator['status']);

        // 3. Enterprise owner can opt-in (`true`) and opt-out (`false`).
        $entGet = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->entCompany->owner);
        self::assertSame(200, $entGet['status']);
        self::assertTrue($entGet['body']['data']['entitled']);
        self::assertFalse($entGet['body']['data']['auto_pii_blur']);

        $entOn = $this->api('PUT', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->entCompany->owner, ['auto_pii_blur' => true]);
        self::assertSame(200, $entOn['status']);
        self::assertTrue($entOn['body']['data']['auto_pii_blur']);

        // 4. Desktop agent receives `auto_pii_blur: true` on GET /api/agent/requests/next.
        $ws = $this->em()->find(WorkspaceEntity::class, $this->entCompany->workspace->getId());
        $owner = $this->em()->find(UserEntity::class, $this->entCompany->owner->getId());
        self::assertNotNull($ws);
        self::assertNotNull($owner);

        $station = new WorkstationEntity($ws, new Name('PC-PII-Test'), $owner);
        $rawAgentToken = (string) $station->getToken();
        $req = new TrainingRequestEntity($ws, $owner, 'Ouvrir ERP et saisir facture');
        $this->em()->persist($station);
        $this->em()->persist($req);
        $this->em()->flush();

        $next = $this->request('GET', '/api/agent/requests/next', null, [], ['Authorization' => 'Bearer ' . $rawAgentToken]);
        self::assertSame(200, $next->getStatusCode());
        $nextBody = json_decode((string) $next->getBody(), true);
        self::assertTrue($nextBody['auto_pii_blur'] ?? false, 'Desktop agent must receive auto_pii_blur=true');

        // 5. Cross-tenant isolation: otherCompany gets 404.
        $cross = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->otherCompany->owner);
        self::assertSame(404, $cross['status']);

        // 6. Disabling returns false.
        $entOff = $this->api('PUT', "/api/workspaces/{$this->entCompany->id()}/privacy", $this->entCompany->owner, ['auto_pii_blur' => false]);
        self::assertSame(200, $entOff['status']);
        self::assertFalse($entOff['body']['data']['auto_pii_blur']);
    }

    public function testPiiRedactorLuhnIbanEmailPhoneTokenAndGuideRedaction(): void
    {
        self::assertTrue(PiiRedactor::isValidLuhn('4532 0151 1283 0366'));
        self::assertFalse(PiiRedactor::isValidLuhn('4532 0151 1283 0367'));
        self::assertFalse(PiiRedactor::isValidLuhn('0000000000000000'));

        self::assertSame('Client ' . PiiRedactor::MASK, PiiRedactor::redactText('Client awa.diallo@corp.ci'));
        self::assertSame('IBAN ' . PiiRedactor::MASK, PiiRedactor::redactText('IBAN FR76 3000 6000 0112 3456 7890 189'));
        self::assertSame('Carte ' . PiiRedactor::MASK, PiiRedactor::redactText('Carte 4532 0151 1283 0366'));
        self::assertSame('Commande 123456789012345', PiiRedactor::redactText('Commande 123456789012345'));
        self::assertSame('Tel ' . PiiRedactor::MASK, PiiRedactor::redactText('Tel +225 07 08 09 10 11'));
        self::assertSame('Facture FAC-2026-0042 validée', PiiRedactor::redactText('Facture FAC-2026-0042 validée'));
        self::assertSame('Secret ' . PiiRedactor::MASK, PiiRedactor::redactText('Secret dbx_scim_0123456789abcdef0123456789abcdef'));

        $guide = PiiRedactor::redactGuide([
            'steps' => [
                ['label' => 'Saisir awa@corp.ci', 'expected_input' => 'awa@corp.ci', 'redacted' => false],
                ['label' => 'Cliquer sur Enregistrer', 'expected_input' => 'Enregistrer', 'redacted' => false],
            ],
        ]);
        self::assertSame('Saisir ' . PiiRedactor::MASK, $guide['steps'][0]['label']);
        self::assertNull($guide['steps'][0]['expected_input']);
        self::assertTrue($guide['steps'][0]['redacted']);
        self::assertSame('Enregistrer', $guide['steps'][1]['expected_input']);

        // Defense-in-depth redaction on desktop agent captured steps in MediaAssets::start()
        $redactedCaptured = MediaAssets::redactCapturedPii([
            '1' => [
                'label' => 'Envoyer à awa@corp.ci',
                'title' => 'IBAN FR76 3000 6000 0112 3456 7890 189',
                'expected_input' => '4532 0151 1283 0366',
            ],
            '2' => [
                'label' => 'Cliquer sur Valider',
                'expected_input' => 'FAC-2026-0042',
            ],
        ]);
        self::assertSame('Envoyer à ' . PiiRedactor::MASK, $redactedCaptured['1']['label']);
        self::assertSame('IBAN ' . PiiRedactor::MASK, $redactedCaptured['1']['title']);
        self::assertArrayNotHasKey('expected_input', $redactedCaptured['1']);
        self::assertTrue($redactedCaptured['1']['redacted']);
        self::assertSame('FAC-2026-0042', $redactedCaptured['2']['expected_input']);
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
            'UPDATE plan_snapshot SET tier = ? WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($snapshot);
    }
}
