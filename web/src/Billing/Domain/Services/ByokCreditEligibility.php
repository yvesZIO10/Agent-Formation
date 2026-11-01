<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\ApiKey;

/**
 * Decides whether platform credits should be charged for a billable action.
 *
 * When a workspace uses its own API key (BYOK) for a supported provider, usage
 * is billed by that provider directly and the platform skips credit checks,
 * reservation, and deduction for that model.
 *
 * Used by {@see BillingService} for assert, reserve, release, and consume.
 */
class ByokCreditEligibility
{
    private bool $openAiKeys;
    private bool $anthropicKeys;
    private bool $legacyRead;

    public function __construct(
        private ModelRegistry $registry,
        #[Inject('option.openai.custom_keys_enabled')]
        mixed $openAiKeys = null,
        #[Inject('option.anthropic.custom_keys_enabled')]
        mixed $anthropicKeys = null,
        #[Inject('config.security.byok_legacy_read_enabled')]
        mixed $legacyRead = null,
    ) {
        $this->openAiKeys = (bool) $openAiKeys;
        $this->anthropicKeys = (bool) $anthropicKeys;
        $this->legacyRead = (bool) $legacyRead;
    }

    /**
     * Whether platform credits should be charged for the given model.
     *
     * Returns false when BYOK applies: the provider is OpenAI or Anthropic,
     * custom keys are enabled site-wide, and the workspace has a key set.
     * Returns true when no model is given (e.g. conversation create), when the
     * provider is unknown, or when the workspace uses platform keys.
     */
    public function willDeductCredits(WorkspaceEntity $workspace, ?Model $model): bool
    {
        // Managed missions always use the application's credential. A workspace
        // chat BYOK key must never bypass their explicitly accepted credit cap.
        if ($model?->value === 'avatawork-agent-mission') {
            return true;
        }
        if (!$model?->value) {
            return true;
        }

        $provider = $this->resolveProviderKey($model);

        if (
            $provider === 'openai'
            && $this->openAiKeys
            && $this->isUsable($workspace->getOpenaiApiKey())
        ) {
            return false;
        }

        if (
            $provider === 'anthropic'
            && $this->anthropicKeys
            && $this->isUsable($workspace->getAnthropicApiKey())
        ) {
            return false;
        }

        return true;
    }

    /**
     * Resolves the provider directory key (e.g. openai, anthropic) for a model.
     */
    private function resolveProviderKey(Model $model): ?string
    {
        foreach ($this->registry['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $entry) {
                if (($entry['key'] ?? null) === $model->value) {
                    return $service['key'] ?? null;
                }
            }
        }

        return null;
    }

    private function isUsable(ApiKey $key): bool
    {
        return $key->isEncrypted()
            || ($this->legacyRead && $key->hasLegacyPlaintext());
    }
}
