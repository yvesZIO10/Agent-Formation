<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PlanEntitlementsTest extends TestCase
{
    public function testResolveDefaultsForEachTier(): void
    {
        $standard = PlanEntitlements::resolve(PlanEntitlements::TIER_STANDARD);
        self::assertTrue($standard[PlanEntitlements::FEATURE_CLOUD_CAPTURE]);
        self::assertTrue($standard[PlanEntitlements::FEATURE_MIRROR_N1]);
        self::assertFalse($standard[PlanEntitlements::FEATURE_MIRROR_N2]);
        self::assertFalse($standard[PlanEntitlements::FEATURE_AUDIT_EXPORT]);
        self::assertFalse($standard[PlanEntitlements::FEATURE_APPROVAL_WORKFLOW]);
        self::assertFalse($standard[PlanEntitlements::FEATURE_SSO]);
        self::assertFalse($standard[PlanEntitlements::FEATURE_SCIM]);

        $pro = PlanEntitlements::resolve(PlanEntitlements::TIER_PRO);
        self::assertTrue($pro[PlanEntitlements::FEATURE_MIRROR_N2]);
        self::assertTrue($pro[PlanEntitlements::FEATURE_RECERTIFICATION_DELTA]);
        self::assertTrue($pro[PlanEntitlements::FEATURE_AUDIT_EXPORT]);
        self::assertFalse($pro[PlanEntitlements::FEATURE_APPROVAL_WORKFLOW]);
        self::assertTrue($pro[PlanEntitlements::FEATURE_SSO]);
        self::assertTrue($pro[PlanEntitlements::FEATURE_COPILOT_WEB]);
        self::assertFalse($pro[PlanEntitlements::FEATURE_SCIM]);
        self::assertFalse($pro[PlanEntitlements::FEATURE_PII_AUTO_BLUR]);
        self::assertFalse($pro[PlanEntitlements::FEATURE_COPILOT_DESKTOP]);

        $enterprise = PlanEntitlements::resolve(PlanEntitlements::TIER_ENTERPRISE);
        foreach (PlanEntitlements::FEATURES as $feature) {
            self::assertTrue($enterprise[$feature], "Enterprise tier must enable {$feature}");
        }
    }

    public function testNormalizeTierFallsBackToStandard(): void
    {
        self::assertSame(PlanEntitlements::TIER_STANDARD, PlanEntitlements::normalizeTier(null));
        self::assertSame(PlanEntitlements::TIER_STANDARD, PlanEntitlements::normalizeTier('unknown'));
        self::assertSame(PlanEntitlements::TIER_PRO, PlanEntitlements::normalizeTier('PRO'));
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, PlanEntitlements::normalizeTier(' enterprise '));
    }

    public function testResolveAppliesExplicitOverridesAndIgnoresUnknownKeys(): void
    {
        $resolved = PlanEntitlements::resolve(PlanEntitlements::TIER_STANDARD, [
            PlanEntitlements::FEATURE_SSO => true,
            'non_existent_flag' => true,
        ]);

        self::assertTrue($resolved[PlanEntitlements::FEATURE_SSO]);
        self::assertFalse($resolved[PlanEntitlements::FEATURE_SCIM]);
        self::assertArrayNotHasKey('non_existent_flag', $resolved);

        $downgraded = PlanEntitlements::resolve(PlanEntitlements::TIER_ENTERPRISE, [
            PlanEntitlements::FEATURE_SCIM => false,
        ]);
        self::assertFalse($downgraded[PlanEntitlements::FEATURE_SCIM]);
        self::assertTrue($downgraded[PlanEntitlements::FEATURE_SSO]);
    }

    public function testSanitizeFlagsRejectsUnknownFeature(): void
    {
        self::assertSame(
            [PlanEntitlements::FEATURE_SSO => true],
            PlanEntitlements::sanitizeFlags([PlanEntitlements::FEATURE_SSO => 1]),
        );

        $this->expectException(InvalidArgumentException::class);
        PlanEntitlements::sanitizeFlags(['non_existent_flag' => true]);
    }

    public function testRequiredTierForFeature(): void
    {
        self::assertSame(PlanEntitlements::TIER_STANDARD, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_CLOUD_CAPTURE));
        self::assertSame(PlanEntitlements::TIER_PRO, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_SSO));
        self::assertSame(PlanEntitlements::TIER_PRO, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_AUDIT_EXPORT));
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_APPROVAL_WORKFLOW));
        self::assertSame(PlanEntitlements::TIER_PRO, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_COPILOT_WEB));
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_SCIM));
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_PII_AUTO_BLUR));
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, PlanEntitlements::requiredTierFor('unknown_feature'));
    }

    public function testFeatureNotIncludedExceptionCarriesMetadata(): void
    {
        $e = new FeatureNotIncludedException(PlanEntitlements::FEATURE_SCIM, PlanEntitlements::TIER_ENTERPRISE);
        self::assertSame(PlanEntitlements::FEATURE_SCIM, $e->feature);
        self::assertSame(PlanEntitlements::TIER_ENTERPRISE, $e->requiredTier);
        self::assertStringContainsString('scim', $e->getMessage());
        self::assertStringContainsStringIgnoringCase('enterprise', $e->getMessage());
    }

    public function testPlanConfigResolvesModulesCapabilitiesQuotasAndModels(): void
    {
        $cfg = PlanConfig::resolve(
            PlanEntitlements::TIER_STANDARD,
            [PlanEntitlements::FEATURE_SSO => true],
            [
                'modules' => [
                    PlanEntitlements::FEATURE_LIVE_AGENTS => false,
                    PlanEntitlements::FEATURE_BRAND_KIT => false,
                ],
                'capabilities' => [
                    PlanEntitlements::FEATURE_VIDEO_VISION => false,
                    PlanEntitlements::FEATURE_AI_ROLEPLAY => true,
                ],
                'quotas' => [
                    PlanEntitlements::QUOTA_CLOUD_CAPTURES_PER_MONTH => 15,
                    PlanEntitlements::QUOTA_LIVE_AGENTS_CAP => 0,
                    PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP => 250,
                ],
                'models' => [
                    'claude-sonnet-5-5' => true,
                    'claude-opus-5-5' => false,
                ],
            ],
        );

        self::assertFalse($cfg->has(PlanEntitlements::FEATURE_LIVE_AGENTS));
        self::assertFalse($cfg->has(PlanEntitlements::FEATURE_BRAND_KIT));
        self::assertTrue($cfg->has(PlanEntitlements::FEATURE_COURSES));
        self::assertFalse($cfg->has(PlanEntitlements::FEATURE_VIDEO_VISION));
        self::assertTrue($cfg->has(PlanEntitlements::FEATURE_AI_ROLEPLAY));
        self::assertTrue($cfg->has(PlanEntitlements::FEATURE_SSO));

        self::assertSame(15, $cfg->quota(PlanEntitlements::QUOTA_CLOUD_CAPTURES_PER_MONTH));
        self::assertSame(0, $cfg->quota(PlanEntitlements::QUOTA_LIVE_AGENTS_CAP));
        self::assertSame(250, $cfg->quota(PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP));
        self::assertNull($cfg->quota(PlanEntitlements::QUOTA_WORKSTATIONS_CAP));

        self::assertTrue($cfg->allowsModel('claude-sonnet-5-5'));
        self::assertFalse($cfg->allowsModel('claude-opus-5-5'));
        self::assertFalse($cfg->allowsModel('other/model'));

        $defaultCfg = PlanConfig::resolve(PlanEntitlements::TIER_PRO);
        self::assertNull($defaultCfg->models);
        self::assertTrue($defaultCfg->allowsModel('any/model'));
        self::assertNull($defaultCfg->quota(PlanEntitlements::QUOTA_CLOUD_CAPTURES_PER_MONTH));
    }

    public function testPlanConfigSanitizeRejectsInvalidKeysAndNegativeQuotas(): void
    {
        $sanitized = PlanConfig::sanitize([
            'modules' => [PlanEntitlements::FEATURE_LIVE_AGENTS => 0],
            'capabilities' => [PlanEntitlements::FEATURE_VIDEO_VISION => 1],
            'quotas' => [PlanEntitlements::QUOTA_LIVE_AGENTS_CAP => '3', PlanEntitlements::QUOTA_WORKSTATIONS_CAP => ''],
            'models' => null,
        ]);

        self::assertSame([
            'modules' => [PlanEntitlements::FEATURE_LIVE_AGENTS => false],
            'capabilities' => [PlanEntitlements::FEATURE_VIDEO_VISION => true],
            'quotas' => [PlanEntitlements::QUOTA_LIVE_AGENTS_CAP => 3, PlanEntitlements::QUOTA_WORKSTATIONS_CAP => null],
            'models' => null,
        ], $sanitized);

        try {
            PlanConfig::sanitize(['modules' => ['not_a_module' => true]]);
            self::fail('Expected InvalidArgumentException for unknown module.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            PlanConfig::sanitize(['quotas' => [PlanEntitlements::QUOTA_LIVE_AGENTS_CAP => -1]]);
            self::fail('Expected InvalidArgumentException for negative quota.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testPlanEntityAndSnapshotPropagateStructuredConfig(): void
    {
        $plan = new PlanEntity(new Title('Starter Custom'), new Price(15000), BillingCycle::MONTHLY);
        $plan->setConfig([
            'modules' => [PlanEntitlements::FEATURE_LIVE_AGENTS => false],
            'quotas' => [PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP => 50],
            'models' => ['claude-haiku-5-5' => true],
        ]);

        self::assertFalse($plan->getResolvedConfig()->has(PlanEntitlements::FEATURE_LIVE_AGENTS));
        self::assertSame(50, $plan->getResolvedConfig()->quota(PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP));
        self::assertTrue($plan->getResolvedConfig()->allowsModel('claude-haiku-5-5'));
        self::assertFalse($plan->getResolvedConfig()->allowsModel('claude-opus-5-5'));

        $snapshot = new PlanSnapshotEntity($plan);
        self::assertFalse($snapshot->getResolvedConfig()->has(PlanEntitlements::FEATURE_LIVE_AGENTS));
        self::assertSame(50, $snapshot->getResolvedConfig()->quota(PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP));

        $plan->setConfig([
            'modules' => [PlanEntitlements::FEATURE_LIVE_AGENTS => true],
            'quotas' => [PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP => null],
            'models' => null,
        ]);
        $snapshot->resync();

        self::assertTrue($snapshot->getResolvedConfig()->has(PlanEntitlements::FEATURE_LIVE_AGENTS));
        self::assertNull($snapshot->getResolvedConfig()->quota(PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP));
        self::assertTrue($snapshot->getResolvedConfig()->allowsModel('claude-opus-5-5'));
    }
}
