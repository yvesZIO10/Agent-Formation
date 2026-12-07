<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\AiModels;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditEstimator;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Application\Services\WorkspaceProfitability;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 11, PR 11.3: Plan tiers & feature flags, real workspace profitability in
 * Admin > Models > Costs and credits, scheduled supplier rate alerts, and C19
 * pre-execution credit estimation.
 */
final class ProfitabilityAndEntitlementsTest extends PaystackTestCase
{
    private UserEntity $admin;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('founder-pr113@platform.test');
        $this->admin->setRole(Role::ADMIN);
        $this->em()->flush();

        $this->company = $this->company('entitlements-co');
    }

    public function testAdminCreatesAndUpdatesPlanTierAndFeatureFlags(): void
    {
        $create = $this->request('POST', '/admin/api/plans', $this->admin, [
            'title' => 'Forfait Pro 2027',
            'price' => 29000,
            'billing_cycle' => 'monthly',
            'tier' => 'pro',
            'feature_flags' => ['sso' => true],
            'creator_credits' => 5000,
            'learner_credits' => 500,
            'status' => 1,
        ]);

        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $created = $this->json($create);
        self::assertSame('pro', $created['tier']);
        self::assertSame(['sso' => true], $created['feature_flags']);

        $planId = (string) $created['id'];
        $update = $this->request('PATCH', '/admin/api/plans/' . $planId, $this->admin, [
            'tier' => 'enterprise',
            'feature_flags' => ['scim' => false],
        ]);

        self::assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        $updated = $this->json($update);
        self::assertSame('enterprise', $updated['tier']);
        self::assertSame(['scim' => false], $updated['feature_flags']);
    }

    public function testAdminRejectsInvalidPlanTier(): void
    {
        $res = $this->request('POST', '/admin/api/plans', $this->admin, [
            'title' => 'Invalid Tier Plan',
            'price' => 10000,
            'billing_cycle' => 'monthly',
            'tier' => 'ultra',
            'status' => 1,
        ]);

        self::assertSame(400, $res->getStatusCode());
    }

    public function testPlanEntitlementsResolveFromActiveWorkspaceSubscription(): void
    {
        $snapshotId = $this->company->subscription->getPlan()->getId()->getValue()->getBytes();
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ?, feature_flags = ? WHERE id = ?',
            ['pro', json_encode(['pii_auto_blur' => true]), $snapshotId],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->clear();

        $ws = $this->em()->find(
            WorkspaceEntity::class,
            $this->company->workspace->getId()->getValue(),
        );
        self::assertNotNull($ws);

        $entitlements = $this->service(PlanEntitlements::class);
        self::assertTrue($entitlements->enabled($ws, PlanEntitlements::FEATURE_CLOUD_CAPTURE));
        self::assertTrue($entitlements->enabled($ws, PlanEntitlements::FEATURE_PII_AUTO_BLUR));
        self::assertFalse($entitlements->enabled($ws, PlanEntitlements::FEATURE_SCIM));

        $this->expectException(FeatureNotIncludedException::class);
        $entitlements->assertEnabled($ws, PlanEntitlements::FEATURE_SCIM);
    }

    public function testCreditRatesEndpointIncludesProfitabilityAndRateAlerts(): void
    {
        $credits = $this->service(Credits::class);
        $ws = $this->em()->find(
            WorkspaceEntity::class,
            $this->company->workspace->getId()->getValue(),
        );
        self::assertNotNull($ws);
        $credits->grant($ws, 2000, 'purchase');
        $credits->consume($ws, $this->company->creator, 'chat', 120);

        $res = $this->request('GET', '/admin/api/credit-rates', $this->admin);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $body = $this->json($res);

        self::assertArrayHasKey('profitability', $body);
        self::assertArrayHasKey('rate_alerts', $body);
        self::assertIsArray($body['profitability']);
        self::assertNotEmpty($body['profitability']);

        $found = null;
        foreach ($body['profitability'] as $row) {
            if ($row['workspace_id'] === (string) $this->company->workspace->getId()) {
                $found = $row;
                break;
            }
        }
        self::assertNotNull($found, 'Active workspace should appear in 30-day profitability table');
        self::assertGreaterThanOrEqual(120.0, $found['credits_spent']);
        self::assertContains($found['health'], ['healthy', 'thin', 'loss']);

        // Rate alerts check: within 45 days of 2027-01-01 (today is 2026-12-07), Gemini TTS hike alert is active.
        $profitability = $this->service(WorkspaceProfitability::class);
        $alerts = $profitability->rateAlerts(new DateTimeImmutable('2026-12-07'));
        self::assertNotEmpty($alerts);
        self::assertSame('2027-01-01', $alerts[0]['effective_date']);
    }

    public function testCreditEstimatorComputesPreExecutionEstimate(): void
    {
        $credits = $this->service(Credits::class);
        $ws = $this->em()->find(
            WorkspaceEntity::class,
            $this->company->workspace->getId()->getValue(),
        );
        self::assertNotNull($ws);
        $credits->grant($ws, 10000, 'purchase');

        $rates = new CreditRates(
            $this->em(),
            $this->service(AiModels::class),
            $this->service(OpenRouterCatalog::class),
            1000,
            20,
            600,
        );
        $estimator = new CreditEstimator($rates, $credits);

        self::assertNull($estimator->forToolCall($ws, 'publish_course', []));

        $estimate = $estimator->forToolCall($ws, 'make_film', ['duration_sec' => 60]);
        self::assertIsArray($estimate);
        self::assertGreaterThan(0.0, $estimate['estimated_credits']);
        self::assertGreaterThanOrEqual(10000.0, $estimate['available_credits']);
        self::assertIsFloat($estimate['share_pct']);
        self::assertTrue($estimate['sufficient']);
    }
}
