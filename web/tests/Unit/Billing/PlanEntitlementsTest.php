<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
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
}
