<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\ValueObjects\PlanConfig;
use InvalidArgumentException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Server-enforced plan entitlements (Avatawork-inspired structured PlanConfig + tier presets).
 *
 * Combines:
 * - Product modules (`modules.*`) controlling sidebar visibility & API access
 * - AI / production / enterprise capabilities (`capabilities.*`)
 * - Configurable per-module quotas (`quotas.*`, null = unlimited, 0 = disabled)
 * - Per-plan AI model whitelist (`models`, null = all active platform models)
 *
 * Fully backward-compatible with legacy `tier` and `feature_flags` columns.
 */
final class PlanEntitlements
{
    public const TIER_STANDARD = 'standard';
    public const TIER_PRO = 'pro';
    public const TIER_ENTERPRISE = 'enterprise';
    public const TIERS = [self::TIER_STANDARD, self::TIER_PRO, self::TIER_ENTERPRISE];

    /** Default monthly discovery quota for Cloud Capture Web on Standard tier (overridable in plan quotas). */
    public const CLOUD_CAPTURE_STANDARD_MONTHLY_QUOTA = 5;

    // --- Product modules (control navigation + page/API access) ---
    public const FEATURE_COURSES = 'courses';
    public const FEATURE_PATHS = 'paths';
    public const FEATURE_KNOWLEDGE_BASE = 'knowledge_base';
    public const FEATURE_BRAND_KIT = 'brand_kit';
    public const FEATURE_LIVE_AGENTS = 'live_agents';
    public const FEATURE_LEARNER_ASSISTANT = 'learner_assistant';
    public const FEATURE_MARKETPLACE_SALES = 'marketplace_sales';
    public const FEATURE_WORKSTATIONS = 'workstations';
    public const FEATURE_CLOUD_CAPTURE = 'cloud_capture';
    public const FEATURE_CHROME_CAPTURE = 'chrome_capture';
    public const FEATURE_COPILOT_WEB = 'copilot_web';
    public const FEATURE_COPILOT_DESKTOP = 'copilot_desktop';

    // --- AI, production & enterprise capabilities ---
    public const FEATURE_VIDEO_VISION = 'video_vision';
    public const FEATURE_FILM_STUDIO = 'film_studio';
    public const FEATURE_MEDIA_GENERATION = 'media_generation';
    public const FEATURE_VOICE_MODE = 'voice_mode';
    public const FEATURE_MIRROR_N1 = 'mirror_n1';
    public const FEATURE_MIRROR_N2 = 'mirror_n2';
    public const FEATURE_AI_ROLEPLAY = 'ai_roleplay';
    public const FEATURE_RECERTIFICATION_DELTA = 'recertification_delta';
    public const FEATURE_APPROVAL_WORKFLOW = 'approval_workflow';
    public const FEATURE_AUDIT_EXPORT = 'audit_export';
    public const FEATURE_PII_AUTO_BLUR = 'pii_auto_blur';
    public const FEATURE_SSO = 'sso';
    public const FEATURE_SCIM = 'scim';
    public const FEATURE_MCP_SERVER = 'mcp_server';
    public const FEATURE_COMPOSIO_INTEGRATIONS = 'composio_integrations';

    // --- Configurable per-plan numerical quotas (`null` = unlimited, `0` = disabled) ---
    public const QUOTA_CLOUD_CAPTURES_PER_MONTH = 'cloud_captures_per_month';
    public const QUOTA_LIVE_AGENTS_CAP = 'live_agents_cap';
    public const QUOTA_KNOWLEDGE_DOCS_CAP = 'knowledge_docs_cap';
    public const QUOTA_WORKSTATIONS_CAP = 'workstations_cap';
    public const QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER = 'roleplay_attempts_per_learner';

    /** @var list<string> */
    public const MODULES = [
        self::FEATURE_COURSES,
        self::FEATURE_PATHS,
        self::FEATURE_KNOWLEDGE_BASE,
        self::FEATURE_BRAND_KIT,
        self::FEATURE_LIVE_AGENTS,
        self::FEATURE_LEARNER_ASSISTANT,
        self::FEATURE_MARKETPLACE_SALES,
        self::FEATURE_WORKSTATIONS,
        self::FEATURE_CLOUD_CAPTURE,
        self::FEATURE_CHROME_CAPTURE,
        self::FEATURE_COPILOT_WEB,
        self::FEATURE_COPILOT_DESKTOP,
    ];

    /** @var list<string> */
    public const CAPABILITIES = [
        self::FEATURE_VIDEO_VISION,
        self::FEATURE_FILM_STUDIO,
        self::FEATURE_MEDIA_GENERATION,
        self::FEATURE_VOICE_MODE,
        self::FEATURE_MIRROR_N1,
        self::FEATURE_MIRROR_N2,
        self::FEATURE_AI_ROLEPLAY,
        self::FEATURE_RECERTIFICATION_DELTA,
        self::FEATURE_APPROVAL_WORKFLOW,
        self::FEATURE_AUDIT_EXPORT,
        self::FEATURE_PII_AUTO_BLUR,
        self::FEATURE_SSO,
        self::FEATURE_SCIM,
        self::FEATURE_MCP_SERVER,
        self::FEATURE_COMPOSIO_INTEGRATIONS,
    ];

    /** @var list<string> */
    public const QUOTAS = [
        self::QUOTA_CLOUD_CAPTURES_PER_MONTH,
        self::QUOTA_LIVE_AGENTS_CAP,
        self::QUOTA_KNOWLEDGE_DOCS_CAP,
        self::QUOTA_WORKSTATIONS_CAP,
        self::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER,
    ];

    /** @var list<string> Every boolean feature key (modules + capabilities). */
    public const FEATURES = [
        self::FEATURE_COURSES,
        self::FEATURE_PATHS,
        self::FEATURE_KNOWLEDGE_BASE,
        self::FEATURE_BRAND_KIT,
        self::FEATURE_LIVE_AGENTS,
        self::FEATURE_LEARNER_ASSISTANT,
        self::FEATURE_MARKETPLACE_SALES,
        self::FEATURE_WORKSTATIONS,
        self::FEATURE_CLOUD_CAPTURE,
        self::FEATURE_CHROME_CAPTURE,
        self::FEATURE_COPILOT_WEB,
        self::FEATURE_COPILOT_DESKTOP,
        self::FEATURE_VIDEO_VISION,
        self::FEATURE_FILM_STUDIO,
        self::FEATURE_MEDIA_GENERATION,
        self::FEATURE_VOICE_MODE,
        self::FEATURE_MIRROR_N1,
        self::FEATURE_MIRROR_N2,
        self::FEATURE_AI_ROLEPLAY,
        self::FEATURE_RECERTIFICATION_DELTA,
        self::FEATURE_APPROVAL_WORKFLOW,
        self::FEATURE_AUDIT_EXPORT,
        self::FEATURE_PII_AUTO_BLUR,
        self::FEATURE_SSO,
        self::FEATURE_SCIM,
        self::FEATURE_MCP_SERVER,
        self::FEATURE_COMPOSIO_INTEGRATIONS,
    ];

    /**
     * Default module presets per tier.
     * Existing Standard plans retain open core modules by default for zero-regression rollout;
     * super-admins can toggle any module on/off per plan in `/admin/plans/:id`.
     */
    private const MODULE_DEFAULTS = [
        self::TIER_STANDARD => [
            self::FEATURE_COURSES => true,
            self::FEATURE_PATHS => true,
            self::FEATURE_KNOWLEDGE_BASE => true,
            self::FEATURE_BRAND_KIT => true,
            self::FEATURE_LIVE_AGENTS => true,
            self::FEATURE_LEARNER_ASSISTANT => true,
            self::FEATURE_MARKETPLACE_SALES => true,
            self::FEATURE_WORKSTATIONS => true,
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_CHROME_CAPTURE => true,
            self::FEATURE_COPILOT_WEB => false,
            self::FEATURE_COPILOT_DESKTOP => false,
        ],
        self::TIER_PRO => [
            self::FEATURE_COURSES => true,
            self::FEATURE_PATHS => true,
            self::FEATURE_KNOWLEDGE_BASE => true,
            self::FEATURE_BRAND_KIT => true,
            self::FEATURE_LIVE_AGENTS => true,
            self::FEATURE_LEARNER_ASSISTANT => true,
            self::FEATURE_MARKETPLACE_SALES => true,
            self::FEATURE_WORKSTATIONS => true,
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_CHROME_CAPTURE => true,
            self::FEATURE_COPILOT_WEB => true,
            self::FEATURE_COPILOT_DESKTOP => false,
        ],
        self::TIER_ENTERPRISE => [
            self::FEATURE_COURSES => true,
            self::FEATURE_PATHS => true,
            self::FEATURE_KNOWLEDGE_BASE => true,
            self::FEATURE_BRAND_KIT => true,
            self::FEATURE_LIVE_AGENTS => true,
            self::FEATURE_LEARNER_ASSISTANT => true,
            self::FEATURE_MARKETPLACE_SALES => true,
            self::FEATURE_WORKSTATIONS => true,
            self::FEATURE_CLOUD_CAPTURE => true,
            self::FEATURE_CHROME_CAPTURE => true,
            self::FEATURE_COPILOT_WEB => true,
            self::FEATURE_COPILOT_DESKTOP => true,
        ],
    ];

    /** Default capability presets per tier. */
    private const CAPABILITY_DEFAULTS = [
        self::TIER_STANDARD => [
            self::FEATURE_VIDEO_VISION => true,
            self::FEATURE_FILM_STUDIO => true,
            self::FEATURE_MEDIA_GENERATION => true,
            self::FEATURE_VOICE_MODE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => false,
            self::FEATURE_AI_ROLEPLAY => false,
            self::FEATURE_RECERTIFICATION_DELTA => false,
            self::FEATURE_APPROVAL_WORKFLOW => false,
            self::FEATURE_AUDIT_EXPORT => false,
            self::FEATURE_PII_AUTO_BLUR => false,
            self::FEATURE_SSO => false,
            self::FEATURE_SCIM => false,
            self::FEATURE_MCP_SERVER => false,
            self::FEATURE_COMPOSIO_INTEGRATIONS => true,
        ],
        self::TIER_PRO => [
            self::FEATURE_VIDEO_VISION => true,
            self::FEATURE_FILM_STUDIO => true,
            self::FEATURE_MEDIA_GENERATION => true,
            self::FEATURE_VOICE_MODE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => true,
            self::FEATURE_AI_ROLEPLAY => true,
            self::FEATURE_RECERTIFICATION_DELTA => true,
            self::FEATURE_APPROVAL_WORKFLOW => false,
            self::FEATURE_AUDIT_EXPORT => true,
            self::FEATURE_PII_AUTO_BLUR => false,
            self::FEATURE_SSO => true,
            self::FEATURE_SCIM => false,
            self::FEATURE_MCP_SERVER => true,
            self::FEATURE_COMPOSIO_INTEGRATIONS => true,
        ],
        self::TIER_ENTERPRISE => [
            self::FEATURE_VIDEO_VISION => true,
            self::FEATURE_FILM_STUDIO => true,
            self::FEATURE_MEDIA_GENERATION => true,
            self::FEATURE_VOICE_MODE => true,
            self::FEATURE_MIRROR_N1 => true,
            self::FEATURE_MIRROR_N2 => true,
            self::FEATURE_AI_ROLEPLAY => true,
            self::FEATURE_RECERTIFICATION_DELTA => true,
            self::FEATURE_APPROVAL_WORKFLOW => true,
            self::FEATURE_AUDIT_EXPORT => true,
            self::FEATURE_PII_AUTO_BLUR => true,
            self::FEATURE_SSO => true,
            self::FEATURE_SCIM => true,
            self::FEATURE_MCP_SERVER => true,
            self::FEATURE_COMPOSIO_INTEGRATIONS => true,
        ],
    ];

    /** Default numerical quotas per tier (`null` = unlimited). */
    private const QUOTA_DEFAULTS = [
        self::TIER_STANDARD => [
            self::QUOTA_CLOUD_CAPTURES_PER_MONTH => self::CLOUD_CAPTURE_STANDARD_MONTHLY_QUOTA,
            self::QUOTA_LIVE_AGENTS_CAP => null,
            self::QUOTA_KNOWLEDGE_DOCS_CAP => null,
            self::QUOTA_WORKSTATIONS_CAP => null,
            self::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER => 3,
        ],
        self::TIER_PRO => [
            self::QUOTA_CLOUD_CAPTURES_PER_MONTH => null,
            self::QUOTA_LIVE_AGENTS_CAP => null,
            self::QUOTA_KNOWLEDGE_DOCS_CAP => null,
            self::QUOTA_WORKSTATIONS_CAP => null,
            self::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER => 3,
        ],
        self::TIER_ENTERPRISE => [
            self::QUOTA_CLOUD_CAPTURES_PER_MONTH => null,
            self::QUOTA_LIVE_AGENTS_CAP => null,
            self::QUOTA_KNOWLEDGE_DOCS_CAP => null,
            self::QUOTA_WORKSTATIONS_CAP => null,
            self::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER => 3,
        ],
    ];

    public static function normalizeTier(?string $tier): string
    {
        $clean = strtolower(trim((string) $tier));

        return in_array($clean, self::TIERS, true) ? $clean : self::TIER_STANDARD;
    }

    /** @return array<string,bool> */
    public static function defaultModulesForTier(string $tier): array
    {
        return self::MODULE_DEFAULTS[self::normalizeTier($tier)];
    }

    /** @return array<string,bool> */
    public static function defaultCapabilitiesForTier(string $tier): array
    {
        return self::CAPABILITY_DEFAULTS[self::normalizeTier($tier)];
    }

    /** @return array<string,?int> */
    public static function defaultQuotasForTier(string $tier): array
    {
        return self::QUOTA_DEFAULTS[self::normalizeTier($tier)];
    }

    /**
     * Validates and sanitizes an override map of boolean feature flags (modules or capabilities).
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

    /**
     * Resolves the full structured `PlanConfig` from tier + legacy flags + structured config.
     *
     * @param array<string,mixed>|null $legacyFeatureFlags
     * @param array<string,mixed>|null $rawConfig
     */
    public static function resolveConfig(
        string $tier,
        ?array $legacyFeatureFlags = null,
        ?array $rawConfig = null,
    ): PlanConfig {
        return PlanConfig::resolve($tier, $legacyFeatureFlags, $rawConfig);
    }

    /**
     * Flat boolean map of all modules & capabilities (backward-compatible with existing callers).
     *
     * @param array<string,mixed>|null $overrides
     * @param array<string,mixed>|null $rawConfig
     * @return array<string,bool>
     */
    public static function resolve(string $tier, ?array $overrides = null, ?array $rawConfig = null): array
    {
        return PlanConfig::resolve($tier, $overrides, $rawConfig)->allFeatures();
    }

    public static function requiredTierFor(string $feature): string
    {
        foreach (self::TIERS as $tier) {
            $mods = self::MODULE_DEFAULTS[$tier];
            $caps = self::CAPABILITY_DEFAULTS[$tier];
            if (($mods[$feature] ?? $caps[$feature] ?? false) === true) {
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

    public function configOf(WorkspaceEntity $workspace): PlanConfig
    {
        $sub = $workspace->getEntitledSubscription();
        if ($sub === null) {
            return PlanConfig::resolve(self::TIER_STANDARD);
        }

        return $sub->getPlan()->getResolvedConfig();
    }

    /** @return array<string,bool> */
    public function features(WorkspaceEntity $workspace): array
    {
        return $this->configOf($workspace)->allFeatures();
    }

    public function enabled(WorkspaceEntity $workspace, string $feature): bool
    {
        return $this->configOf($workspace)->has($feature);
    }

    public function quota(WorkspaceEntity $workspace, string $quotaKey): ?int
    {
        return $this->configOf($workspace)->quota($quotaKey);
    }

    public function isModelAllowed(WorkspaceEntity $workspace, string $modelKey): bool
    {
        return $this->configOf($workspace)->allowsModel($modelKey);
    }

    /**
     * Returns the monthly quota of Cloud Capture Web runs configured on the plan
     * (`null` = unlimited within credits, `0` = disabled).
     */
    public function cloudCaptureMonthlyQuota(WorkspaceEntity $workspace): ?int
    {
        if (!$this->enabled($workspace, self::FEATURE_CLOUD_CAPTURE)) {
            return 0;
        }

        return $this->quota($workspace, self::QUOTA_CLOUD_CAPTURES_PER_MONTH);
    }

    /** @throws FeatureNotIncludedException */
    public function assertEnabled(WorkspaceEntity $workspace, string $feature): void
    {
        if (!$this->enabled($workspace, $feature)) {
            throw new FeatureNotIncludedException($feature, self::requiredTierFor($feature));
        }
    }

    /**
     * Enforces a numerical plan quota (`null` = unlimited, `0` = blocked, `N` = max N existing items).
     *
     * @throws FeatureNotIncludedException
     */
    public function assertWithinQuota(
        WorkspaceEntity $workspace,
        string $quotaKey,
        int $currentCount,
        string $humanLabel,
    ): void {
        $limit = $this->quota($workspace, $quotaKey);
        if ($limit === null) {
            return;
        }
        if ($limit === 0 || $currentCount >= $limit) {
            throw new FeatureNotIncludedException(
                $quotaKey,
                self::TIER_PRO,
                $limit === 0
                    ? sprintf('Votre forfait n’inclut pas %s. Passez au forfait supérieur pour l’activer.', $humanLabel)
                    : sprintf('Plafond du forfait atteint : %d/%d %s. Passez au forfait supérieur pour augmenter cette limite.', $currentCount, $limit, $humanLabel),
            );
        }
    }
}
