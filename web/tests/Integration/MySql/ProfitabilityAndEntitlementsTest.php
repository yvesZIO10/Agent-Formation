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

        // Admin snapshot resource must expose tier, feature_flags and resolved_features.
        $snapRes = $this->request(
            'GET',
            '/admin/api/plan-snapshots/' . $this->company->subscription->getPlan()->getId(),
            $this->admin,
        );
        self::assertSame(200, $snapRes->getStatusCode(), (string) $snapRes->getBody());
        $snapBody = $this->json($snapRes);
        self::assertSame('pro', $snapBody['tier']);
        self::assertSame(['pii_auto_blur' => true], $snapBody['feature_flags']);
        self::assertTrue($snapBody['resolved_features']['pii_auto_blur']);
        self::assertFalse($snapBody['resolved_features']['scim']);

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

        // When per_usd is not configured, estimator must return null (no bogus 0-credit badge).
        $unconfiguredRates = new CreditRates(
            $this->em(),
            $this->service(AiModels::class),
            $this->service(OpenRouterCatalog::class),
            null,
            20,
            600,
        );
        self::assertNull((new CreditEstimator($unconfiguredRates, $credits))->forToolCall($ws, 'make_film', ['duration_sec' => 60]));

        $estimate = $estimator->forToolCall($ws, 'make_film', ['duration_sec' => 60]);
        self::assertIsArray($estimate);
        self::assertGreaterThan(0.0, $estimate['estimated_credits']);
        self::assertGreaterThanOrEqual(10000.0, $estimate['available_credits']);
        self::assertIsFloat($estimate['share_pct']);
        self::assertTrue($estimate['sufficient']);

        // A retouch is priced from the film it corrects, not from a fixed amount.
        $film = '01a26682-4f33-7000-8000-000000000001';
        $credits->consume($ws, null, 'film', 100.0, $film);
        self::assertSame(170.0, $estimator->forToolCall($ws, 'make_film', ['retouch' => true, 'film' => $film])['estimated_credits']);
        self::assertSame(370.0, $estimator->ofFilm($ws, $film)['making']['estimated_credits']);
        // The films really made: 220 credits for a scenario of 151.76 (15 s), 1.9 times the scenario for 155 s.
        self::assertEqualsWithDelta(220, 1.5176 * $estimator->ofFilm($ws, $film, 'standard', 15)['making']['estimated_credits'], 33);
        self::assertEqualsWithDelta(190, $estimator->ofFilm($ws, $film, 'standard', 155)['making']['estimated_credits'], 29);
        self::assertSame(176.0, $estimator->ofFilm($ws, $film, 'standard')['making']['estimated_credits']);
        self::assertNull($estimator->ofFilm($ws, 'inconnu')['making']);
        self::assertLessThan($estimate['estimated_credits'] / 3, $estimator->forToolCall($ws, 'make_film', ['duration_sec' => 60, 'quality' => 'standard'])['estimated_credits']);

        // Reserve & release round-trip.
        $reserved = $estimator->reserveForToolCall($ws, 'make_film', ['duration_sec' => 60]);
        self::assertSame($estimate['estimated_credits'], $reserved);
        self::assertSame($reserved, $credits->balance($ws)['allocated']);
        $estimator->release($ws, $reserved);
        self::assertSame(0.0, $credits->balance($ws)['allocated']);
    }

    public function testProfitabilityDeductsCouponsAppliesPaystackFeesOnlyOnPaystackAndMarksIdle(): void
    {
        $idleCompany = $this->company('idle-co');
        $couponCompany = $this->company('coupon-paystack-co');
        $manualCompany = $this->company('manual-gateway-co');

        // Configure credit rates so cost/margin are computed.
        self::assertSame(204, $this->request('PATCH', '/admin/api/credit-rates', $this->admin, [
            'settings' => ['per_usd' => 1000, 'default_margin' => 20, 'fcfa_per_usd' => 600],
        ])->getStatusCode());

        // Insert a 50% percentage coupon (stored in hundredths: 5000 = 50.00%).
        $couponId = \Ramsey\Uuid\Uuid::uuid4()->getBytes();
        $this->connection()->executeStatement(
            "INSERT INTO coupon (id, status, title, code, cycle_count, discount_type, amount, billing_cycle, redemption_count, created_at)"
            . " VALUES (?, 1, 'Half Off', 'HALF50', 1, 'percentage', 5000, 'monthly', 1, NOW())",
            [$couponId],
            [ParameterType::BINARY],
        );

        // 1. Coupon company: completed Paystack order of 20 000 FCFA with 50% coupon => 10 000 FCFA gross,
        //    Paystack fee = 10 000 * 1.5% + 100 = 250 FCFA => 9 750 FCFA net revenue.
        $couponOrderId = \Ramsey\Uuid\Uuid::uuid4()->getBytes();
        $couponSnapId = $couponCompany->subscription->getPlan()->getId()->getValue()->getBytes();
        $this->connection()->executeStatement(
            "INSERT INTO `order` (id, currency_code, trial_period_days, payment_gateway, external_id, status, created_at, workspace_id, plan_snapshot_id, coupon_id, kind, creator_seats, learner_seats, subtotal, minutes, credits)"
            . " VALUES (?, 'XOF', 0, 'paystack', 'ps-ref-1', 'completed', NOW(), ?, ?, ?, 'subscribe', 1, 0, 20000, 0, 0)",
            [$couponOrderId, $couponCompany->workspace->getId()->getValue()->getBytes(), $couponSnapId, $couponId],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );

        // 2. Manual company: completed order of 10 000 FCFA with manual gateway => 0 Paystack fee => 10 000 FCFA net.
        $manualOrderId = \Ramsey\Uuid\Uuid::uuid4()->getBytes();
        $manualSnapId = $manualCompany->subscription->getPlan()->getId()->getValue()->getBytes();
        $this->connection()->executeStatement(
            "INSERT INTO `order` (id, currency_code, trial_period_days, payment_gateway, external_id, status, created_at, workspace_id, plan_snapshot_id, coupon_id, kind, creator_seats, learner_seats, subtotal, minutes, credits)"
            . " VALUES (?, 'XOF', 0, 'manual', 'man-ref-1', 'completed', NOW(), ?, ?, NULL, 'subscribe', 1, 0, 10000, 0, 0)",
            [$manualOrderId, $manualCompany->workspace->getId()->getValue()->getBytes(), $manualSnapId],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );

        $rows = array_column($this->service(WorkspaceProfitability::class)->summary(30), null, 'workspace_id');

        $idleRow = $rows[(string) $idleCompany->workspace->getId()];
        self::assertSame('idle', $idleRow['health']);
        self::assertSame(0.0, $idleRow['net_revenue_fcfa']);

        $couponRow = $rows[(string) $couponCompany->workspace->getId()];
        self::assertEqualsWithDelta(10000.0, $couponRow['gross_revenue_fcfa'], 0.01);
        self::assertEqualsWithDelta(250.0, $couponRow['paystack_fees_fcfa'], 0.01);
        self::assertEqualsWithDelta(9750.0, $couponRow['net_revenue_fcfa'], 0.01);
        self::assertSame('healthy', $couponRow['health']);

        $manualRow = $rows[(string) $manualCompany->workspace->getId()];
        self::assertEqualsWithDelta(10000.0, $manualRow['gross_revenue_fcfa'], 0.01);
        self::assertEqualsWithDelta(0.0, $manualRow['paystack_fees_fcfa'], 0.01);
        self::assertEqualsWithDelta(10000.0, $manualRow['net_revenue_fcfa'], 0.01);
        self::assertSame('healthy', $manualRow['health']);
    }
}
