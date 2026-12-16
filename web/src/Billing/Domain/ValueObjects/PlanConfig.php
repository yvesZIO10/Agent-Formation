<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Billing\Application\Services\PlanEntitlements;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Structured per-plan entitlement configuration (Avatawork-inspired, tailored to DemoBox):
 * - `modules`      : top-level product modules (control sidebar navigation + API endpoints)
 * - `capabilities` : AI, production & enterprise governance switches inside modules
 * - `quotas`       : per-module numerical caps (`null` = unlimited, `0` = disabled)
 * - `models`       : `null` = all active platform models allowed; otherwise map `model_key => bool`
 */
final class PlanConfig implements JsonSerializable
{
    /**
     * @param array<string,bool> $modules
     * @param array<string,bool> $capabilities
     * @param array<string,?int> $quotas
     * @param array<string,bool>|null $models
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $capabilities,
        public readonly array $quotas,
        public readonly ?array $models = null,
    ) {
    }

    /**
     * Builds a normalized PlanConfig for a tier, optionally merging legacy `feature_flags`
     * and structured `config` overrides.
     *
     * @param array<string,mixed>|null $legacyFeatureFlags
     * @param array<string,mixed>|null $rawConfig
     */
    public static function resolve(
        string $tier,
        ?array $legacyFeatureFlags = null,
        ?array $rawConfig = null,
    ): self {
        $normalizedTier = PlanEntitlements::normalizeTier($tier);
        $modules = PlanEntitlements::defaultModulesForTier($normalizedTier);
        $capabilities = PlanEntitlements::defaultCapabilitiesForTier($normalizedTier);
        $quotas = PlanEntitlements::defaultQuotasForTier($normalizedTier);
        $models = null;

        if ($legacyFeatureFlags !== null) {
            foreach ($legacyFeatureFlags as $key => $enabled) {
                if ($enabled === null) {
                    continue;
                }
                if (array_key_exists($key, $modules)) {
                    $modules[$key] = (bool) $enabled;
                } elseif (array_key_exists($key, $capabilities)) {
                    $capabilities[$key] = (bool) $enabled;
                }
            }
        }

        if ($rawConfig !== null) {
            $rawModules = is_array($rawConfig['modules'] ?? null) ? $rawConfig['modules'] : [];
            foreach ($rawModules as $key => $enabled) {
                if (array_key_exists($key, $modules) && $enabled !== null) {
                    $modules[$key] = (bool) $enabled;
                }
            }

            $rawCapabilities = is_array($rawConfig['capabilities'] ?? null) ? $rawConfig['capabilities'] : [];
            foreach ($rawCapabilities as $key => $enabled) {
                if (array_key_exists($key, $capabilities) && $enabled !== null) {
                    $capabilities[$key] = (bool) $enabled;
                }
            }

            $rawQuotas = is_array($rawConfig['quotas'] ?? null) ? $rawConfig['quotas'] : [];
            foreach ($rawQuotas as $key => $limit) {
                if (!array_key_exists($key, $quotas)) {
                    continue;
                }
                $quotas[$key] = self::normalizeQuotaValue($limit);
            }

            if (array_key_exists('models', $rawConfig)) {
                $models = self::normalizeModels($rawConfig['models']);
            }
        }

        return new self($modules, $capabilities, $quotas, $models);
    }

    /**
     * Validates and sanitizes an incoming admin API `config` payload before persistence.
     *
     * @param array<string,mixed>|null $raw
     * @return array{modules?:array<string,bool>,capabilities?:array<string,bool>,quotas?:array<string,?int>,models?:array<string,bool>|null}|null
     */
    public static function sanitize(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $clean = [];

        if (array_key_exists('modules', $raw) && is_array($raw['modules'])) {
            $modules = [];
            foreach ($raw['modules'] as $key => $val) {
                if (!in_array($key, PlanEntitlements::MODULES, true)) {
                    throw new InvalidArgumentException("Module de forfait inconnu : {$key}.");
                }
                if ($val !== null) {
                    $modules[$key] = (bool) $val;
                }
            }
            if ($modules !== []) {
                $clean['modules'] = $modules;
            }
        }

        if (array_key_exists('capabilities', $raw) && is_array($raw['capabilities'])) {
            $capabilities = [];
            foreach ($raw['capabilities'] as $key => $val) {
                if (!in_array($key, PlanEntitlements::CAPABILITIES, true)) {
                    throw new InvalidArgumentException("Capacité de forfait inconnue : {$key}.");
                }
                if ($val !== null) {
                    $capabilities[$key] = (bool) $val;
                }
            }
            if ($capabilities !== []) {
                $clean['capabilities'] = $capabilities;
            }
        }

        if (array_key_exists('quotas', $raw) && is_array($raw['quotas'])) {
            $quotas = [];
            foreach ($raw['quotas'] as $key => $val) {
                if (!in_array($key, PlanEntitlements::QUOTAS, true)) {
                    throw new InvalidArgumentException("Quota de forfait inconnu : {$key}.");
                }
                $quotas[$key] = self::normalizeQuotaValue($val);
            }
            if ($quotas !== []) {
                $clean['quotas'] = $quotas;
            }
        }

        if (array_key_exists('models', $raw)) {
            $clean['models'] = self::normalizeModels($raw['models']);
        }

        return $clean === [] ? null : $clean;
    }

    public function has(string $feature): bool
    {
        if (array_key_exists($feature, $this->modules)) {
            return $this->modules[$feature];
        }
        if (array_key_exists($feature, $this->capabilities)) {
            return $this->capabilities[$feature];
        }

        return false;
    }

    public function quota(string $quotaKey): ?int
    {
        return $this->quotas[$quotaKey] ?? null;
    }

    public function allowsModel(string $modelKey): bool
    {
        if ($this->models === null) {
            return true;
        }

        return (bool) ($this->models[$modelKey] ?? false);
    }

    /** @return array<string,bool> Flat map of all modules + capabilities for backward-compatible callers. */
    public function allFeatures(): array
    {
        return array_merge($this->modules, $this->capabilities);
    }

    /**
     * @return array{modules:array<string,bool>,capabilities:array<string,bool>,quotas:array<string,?int>,models:array<string,bool>|null}
     */
    public function toArray(): array
    {
        return [
            'modules' => $this->modules,
            'capabilities' => $this->capabilities,
            'quotas' => $this->quotas,
            'models' => $this->models,
        ];
    }

    /**
     * @return array{modules:array<string,bool>,capabilities:array<string,bool>,quotas:array<string,?int>,models:array<string,bool>|null}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function normalizeQuotaValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw new InvalidArgumentException('Un quota de forfait doit être un entier positif ou vide (illimité).');
        }
        $intVal = (int) $value;
        if ($intVal < 0) {
            throw new InvalidArgumentException('Un quota de forfait ne peut pas être négatif.');
        }

        return $intVal;
    }

    /** @return array<string,bool>|null */
    private static function normalizeModels(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            return null;
        }
        $clean = [];
        foreach ($raw as $key => $enabled) {
            if (!is_string($key) || trim($key) === '') {
                continue;
            }
            $clean[trim($key)] = (bool) $enabled;
        }

        return $clean;
    }
}
