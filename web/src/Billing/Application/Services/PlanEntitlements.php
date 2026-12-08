<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use InvalidArgumentException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 11, PR 11.3 : Server-enforced plan tier entitlements (`standard` / `pro` / `enterprise`)
 * with optional per-plan `feature_flags` overrides stored on `PlanEntity` and `PlanSnapshotEntity`.
 */
final class PlanEntitlements
{
    public const TIER_STANDARD = 'standard';
    public const TIER_PRO = 'pro';
    public const TIER_ENTERPRISE = 'enterprise';
    public const TIERS = [self::TIER_STANDARD, self::TIER_PRO, self::TIER_ENTERPRISE];

    /** Lot 12, PR 12.3 (Brief C13): Monthly discovery quota for Cloud Capture Web on Standard tier. */
    public const CLOUD_CAPTURE_STANDARD_MONTHLY_QUOTA = 5;

    public const FEATURE_CLOUD_CAPTURE = 'cloud_capture';
    public const FEATURE_MIRROR_N1 = 'mirror_n1';
    public const FEATURE_MIRROR_N2 = 'mirror_n2';
    public const FEATURE_RECERTIFICATION_DELTA = 'recertification_delta';
    public const FEATURE_AUDIT_EXPORT = 'audit_export';
    public const FEATURE_APPROVAL_WORKFLOW = 'approval_workflow';
    public const FEATURE_SSO = 'sso';
    public const FEATURE_SCIM = 'scim';
    public const FEATURE_PII_AUTO_BLUR = 'pii_auto_blur';
    public const FEATURE_MCP_SERVER = 'mcp_server';
    public const FEATURE_COPILOT_WEB = 'copilot_web';
    public const FEATURE_COPILOT_DESKTOP = 'copilot_desktop';
    public const FEATURE_AI_ROLEPLAY = 'ai_roleplay';

    /** @var list<string> */
    public const FEATURES = [
        self::FEATURE_CLOUD_CAPTURE,
        self::FEATURE_MIRROR_N1,
        self::FEATURE_MIRROR_N2,
        self::FEATURE_RECERTIFICATION_DELTA,
        self::FEATURE_AUDIT_EXPORT,
        self::FEATURE_APPROVAL_WORKFLOW,
        self::FEATURE_SSO,
        self::FEATURE_SCIM,
        self::FEATURE_PII_AUTO_BLUR,
        self::FEATURE_MCP_SERVER,
        self::FEATURE_COPILOT_WEB,
        self::FEATURE_COPILOT_DESKTOP,
        self::FEATURE_AI_ROLEPLAY,
    ];

    /** Default capability matrix aligned with docs/PLAN-2027.md. */
    private const TIER_DEFAULTS = [
        self::TIER_STANDARD => [
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => false,
            self::FEATURE_RECERTIFICATION_DELTA => false,
            self::FEATURE_AUDIT_EXPORT => false,
            self::FEATURE_APPROVAL_WORKFLOW => false,
            self::FEATURE_SSO => false,
            self::FEATURE_SCIM => false,
            self::FEATURE_PII_AUTO_BLUR => false,
            self::FEATURE_MCP_SERVER => false,
            self::FEATURE_COPILOT_WEB => false,
            self::FEATURE_COPILOT_DESKTOP => false,
            self::FEATURE_AI_ROLEPLAY => false,
        ],
        self::TIER_PRO => [
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => true,
            self::FEATURE_RECERTIFICATION_DELTA => true,
            self::FEATURE_AUDIT_EXPORT => true,
            self::FEATURE_APPROVAL_WORKFLOW => false,
            self::FEATURE_SSO => true,
            self::FEATURE_SCIM => false,
            self::FEATURE_PII_AUTO_BLUR => false,
            self::FEATURE_MCP_SERVER => true,
            self::FEATURE_COPILOT_WEB => true,
            self::FEATURE_COPILOT_DESKTOP => false,
            self::FEATURE_AI_ROLEPLAY => true,
        ],
        self::TIER_ENTERPRISE => [
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => true,
            self::FEATURE_RECERTIFICATION_DELTA => true,
            self::FEATURE_AUDIT_EXPORT => true,
            self::FEATURE_APPROVAL_WORKFLOW => true,
            self::FEATURE_SSO => true,
            self::FEATURE_SCIM => true,
            self::FEATURE_PII_AUTO_BLUR => true,
            self::FEATURE_MCP_SERVER => true,
            self::FEATURE_COPILOT_WEB => true,
            self::FEATURE_COPILOT_DESKTOP => true,
            self::FEATURE_AI_ROLEPLAY => true,
        ],
    ];

    public static function normalizeTier(?string $tier): string
    {
        $clean = strtolower(trim((string) $tier));

        return in_array($clean, self::TIERS, true) ? $clean : self::TIER_STANDARD;
    }

    /**
     * Validates and sanitizes an override map of feature flags.
     *
     * @param array<string,mixed>|null $raw
     * @return array<string,bool>|null
     */
    public static function sanitizeFlags(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $clean = [];
        foreach ($raw as $key => $value) {
            if (!in_array($key, self::FEATURES, true)) {
                throw new InvalidArgumentException("Capacité de forfait inconnue : {$key}.");
            }
            if ($value !== null) {
                $clean[$key] = (bool) $value;
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** @return array<string,bool> */
    public static function resolve(string $tier, ?array $overrides = null): array
    {
        $base = self::TIER_DEFAULTS[self::normalizeTier($tier)];
        if ($overrides === null) {
            return $base;
        }
        foreach ($overrides as $key => $enabled) {
            if (array_key_exists($key, $base)) {
                $base[$key] = (bool) $enabled;
            }
        }

        return $base;
    }

    public static function requiredTierFor(string $feature): string
    {
        foreach (self::TIERS as $tier) {
            if (self::TIER_DEFAULTS[$tier][$feature] ?? false) {
                return $tier;
            }
        }

        return self::TIER_ENTERPRISE;
    }

    public function tierOf(WorkspaceEntity $workspace): string
    {
        $sub = $workspace->getEntitledSubscription();
        if ($sub === null) {
            return self::TIER_STANDARD;
        }

        return self::normalizeTier($sub->getPlan()->getTier());
    }

    /** @return array<string,bool> */
    public function features(WorkspaceEntity $workspace): array
    {
        $sub = $workspace->getEntitledSubscription();
        if ($sub === null) {
            return self::TIER_DEFAULTS[self::TIER_STANDARD];
        }
        $plan = $sub->getPlan();

        return self::resolve($plan->getTier(), $plan->getFeatureFlags());
    }

    public function enabled(WorkspaceEntity $workspace, string $feature): bool
    {
        return $this->features($workspace)[$feature] ?? false;
    }

    /**
     * Lot 12, PR 12.3 (Brief C13): Returns the monthly discovery quota of Cloud Capture Web
     * runs on Standard tier (`5`), or `null` (unlimited within credits) on Pro/Enterprise.
     */
    public function cloudCaptureMonthlyQuota(WorkspaceEntity $workspace): ?int
    {
        if (!$this->enabled($workspace, self::FEATURE_CLOUD_CAPTURE)) {
            return 0;
        }

        return $this->tierOf($workspace) === self::TIER_STANDARD
            ? self::CLOUD_CAPTURE_STANDARD_MONTHLY_QUOTA
            : null;
    }

    /** @throws FeatureNotIncludedException */
    public function assertEnabled(WorkspaceEntity $workspace, string $feature): void
    {
        if (!$this->enabled($workspace, $feature)) {
            throw new FeatureNotIncludedException($feature, self::requiredTierFor($feature));
        }
    }
}
