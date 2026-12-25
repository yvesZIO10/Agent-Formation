<?php

declare(strict_types=1);

namespace Ai\Application;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Domain\Entities\AiModelEntity;
use Conversation\Infrastructure\ClaudeStreamReader;
use Easy\Container\Attributes\Inject;
use RuntimeException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Unified LLM transport & model-role gateway across all DemoBox AI surfaces
 * (Creator Chat, SOP Studio, Learner Assistant, Post-Production, Live Prep, Fast Tasks).
 *
 * Resolves logical model roles (`primary`, `fast`, `complex`) against `AiModels`
 * (Anthropic direct + OpenRouter Messages API) and exposes blocking, streaming,
 * and structured JSON completion through one consistent contract.
 */
class LlmGateway
{
    public const ROLE_PRIMARY = 'primary';
    public const ROLE_FAST = 'fast';
    public const ROLE_COMPLEX = 'complex';

    public const DEFAULT_PRIMARY = 'claude-sonnet-5-5';
    public const DEFAULT_FAST = 'claude-haiku-5-5';
    public const DEFAULT_COMPLEX = 'claude-sonnet-5-5';

    /** The newest models refuse a thread whose past changed since they thought; this has the API drop that thinking instead. */
    public const BINDING_BETA = 'thinking-binding-controls-2026-08-01';
    public const THINKING = ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']];

    /** Room for a thinking that cannot be turned off, on top of the answer the caller sized. */
    private const THINKING_ROOM = 4096;

    public function __construct(
        private ClaudeRelay $relay,
        private AiModels $models,
        #[Inject('option.ai.model_primary')]
        private ?string $primaryModel = null,
        #[Inject('option.ai.model_fast')]
        private ?string $fastModel = null,
        #[Inject('option.ai.model_complex')]
        private ?string $complexModel = null,
        #[Inject('option.conversation.model')]
        private ?string $legacyConversationModel = null,
        #[Inject('option.ai.model_advisor')]
        private ?string $advisorModel = null,
    ) {
    }

    /** The key of the stronger model this one asks for a second opinion, as the back office says. Null: nobody. */
    public function adviserOf(AiModelEntity $model): ?string
    {
        return $this->models->adviserOf($model, trim((string) $this->advisorModel))?->getModelKey();
    }

    /**
     * Resolves the best available model for a logical role (`primary`, `fast`, `complex`).
     * When `$enforcePlan` is true (e.g. Creator Chat), strictly gates models by the workspace's
     * active subscription plan via `AiModels::offeredTo()`. When false (internal platform roles:
     * SOP Studio, Learner Assistant, fast titles, compaction, deck scripts), uses enabled platform
     * models while still preferring workspace-entitled ones if present.
     */
    public function resolveModel(
        ?WorkspaceEntity $workspace = null,
        string $role = self::ROLE_PRIMARY,
        ?string $overrideKey = null,
        bool $enforcePlan = false,
    ): AiModelEntity {
        $candidates = array_values(array_unique(array_filter([
            trim((string) $overrideKey),
            $this->configuredKeyFor($role),
            $this->defaultKeyFor($role),
            self::DEFAULT_PRIMARY,
            self::DEFAULT_FAST,
        ], static fn(string $k): bool => $k !== '')));

        $pool = [];
        if ($workspace !== null) {
            try {
                $pool = array_values(array_filter(
                    $this->models->offeredTo($workspace, 'llm'),
                    static fn(AiModelEntity $m): bool => $m->canConverse(),
                ));
            } catch (\Throwable $e) {
                if ($enforcePlan) {
                    throw $e;
                }
            }
        }
        if ($pool === [] && !$enforcePlan) {
            $pool = array_values(array_filter(
                $this->models->all(),
                static fn(AiModelEntity $m): bool => $m->isEnabled() && $m->canConverse(),
            ));
        }

        // The conversation keeps the key of the picker (`demobox-deep`), not the one of the model.
        $chosen = AiModels::byPublicKey($pool)[trim((string) $overrideKey)] ?? null;
        if ($chosen !== null) {
            array_unshift($candidates, $chosen->getModelKey());
        }

        // 1. Prefer exact key match whose provider is actually configured.
        foreach ($candidates as $key) {
            foreach ($pool as $model) {
                if ($model->getModelKey() === $key && $this->relay->isConfigured($model->getProvider() === 'openrouter')) {
                    return $model;
                }
            }
        }

        // 2. Fallback to any entitled model whose provider is configured.
        foreach ($pool as $model) {
            if ($this->relay->isConfigured($model->getProvider() === 'openrouter')) {
                return $model;
            }
        }

        // 3. Return preferred candidate even if unconfigured so caller gets a clean provider error.
        foreach ($candidates as $key) {
            foreach ($pool as $model) {
                if ($model->getModelKey() === $key) {
                    return $model;
                }
            }
        }

        if ($pool !== []) {
            return $pool[0];
        }

        throw new RuntimeException("Aucun modèle IA n'est disponible pour cet espace.");
    }

    public function isConfiguredFor(?WorkspaceEntity $workspace = null, string $role = self::ROLE_PRIMARY, ?string $overrideKey = null): bool
    {
        try {
            $model = $this->resolveModel($workspace, $role, $overrideKey);

            return $this->relay->isConfigured($model->getProvider() === 'openrouter');
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Blocking Messages API call routed automatically to Anthropic direct or OpenRouter.
     *
     * @param list<array<string,mixed>> $messages
     * @param array{
     *   workspace?: ?WorkspaceEntity,
     *   role?: string,
     *   model?: ?string,
     *   system?: string|list<array<string,mixed>>,
     *   tools?: list<array<string,mixed>>,
     *   max_tokens?: int,
     *   thinking?: ?array<string,mixed>,
     *   output_config?: ?array<string,mixed>,
     *   betas?: list<string>,
     *   cache_system?: bool
     * } $options
     * @return array{
     *   blocks: list<array<string,mixed>>,
     *   text: string,
     *   stop_reason: string,
     *   input_tokens: int,
     *   output_tokens: int,
     *   model: string,
     *   provider: string
     * }
     */
    public function complete(array $messages, array $options = []): array
    {
        $model = $this->resolveModel(
            $options['workspace'] ?? null,
            (string) ($options['role'] ?? self::ROLE_PRIMARY),
            isset($options['model']) ? (string) $options['model'] : null,
        );
        $openRouter = $model->getProvider() === 'openrouter';
        if (!$this->relay->isConfigured($openRouter)) {
            throw new RuntimeException($openRouter
                ? "OpenRouter n'est pas configuré sur cette plateforme."
                : "Claude n'est pas configuré sur cette plateforme.");
        }

        $body = $this->buildPayload($model, $messages, $options, false);
        $betas = $openRouter ? [] : [...(array) ($options['betas'] ?? []), ...(isset($body['thinking']['block_binding']) ? [self::BINDING_BETA] : [])];
        $response = $this->relay->send(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $betas, $openRouter);
        if ($response->getStatusCode() !== 200) {
            $decodedErr = json_decode((string) $response->getBody(), true);
            $errMsg = is_array($decodedErr) ? (string) ($decodedErr['error']['message'] ?? '') : '';
            throw new RuntimeException(
                $model->getLabel() . ' a répondu ' . $response->getStatusCode() . ($errMsg !== '' ? " : {$errMsg}" : '.')
            );
        }

        $payload = json_decode((string) $response->getBody(), true);
        $blocks = is_array($payload['content'] ?? null) ? $payload['content'] : [];
        $textParts = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $textParts[] = $block['text'];
            }
        }

        return [
            'blocks' => $blocks,
            'text' => trim(implode('', $textParts)),
            'stop_reason' => (string) ($payload['stop_reason'] ?? 'end_turn'),
            'input_tokens' => (int) ($payload['usage']['input_tokens'] ?? 0),
            'output_tokens' => (int) ($payload['usage']['output_tokens'] ?? 0),
            'model' => $model->getModelKey(),
            'provider' => $model->getProvider(),
        ];
    }

    /**
     * Streaming Messages API call through `ClaudeStreamReader` (Anthropic direct or OpenRouter).
     *
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $options
     * @return array{
     *   reader: ClaudeStreamReader,
     *   model: AiModelEntity,
     *   open_router: bool
     * }
     */
    public function stream(array $messages, ClaudeStreamReader $reader, array $options = []): array
    {
        $model = $this->resolveModel(
            $options['workspace'] ?? null,
            (string) ($options['role'] ?? self::ROLE_PRIMARY),
            isset($options['model']) ? (string) $options['model'] : null,
        );
        $openRouter = $model->getProvider() === 'openrouter';
        if (!$this->relay->isConfigured($openRouter)) {
            throw new RuntimeException($openRouter
                ? "OpenRouter n'est pas configuré sur cette plateforme."
                : "Claude n'est pas configuré sur cette plateforme.");
        }

        $body = $this->buildPayload($model, $messages, $options, true);
        $betas = $openRouter ? [] : [...(array) ($options['betas'] ?? []), ...(isset($body['thinking']['block_binding']) ? [self::BINDING_BETA] : [])];
        $response = $this->relay->stream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $openRouter, $betas);
        if ($response->getStatusCode() !== 200) {
            $decodedErr = json_decode($response->body(), true);
            $errMsg = is_array($decodedErr) ? (string) ($decodedErr['error']['message'] ?? '') : '';
            throw new RuntimeException(
                $model->getLabel() . ' a répondu ' . $response->getStatusCode() . ($errMsg !== '' ? " : {$errMsg}" : '.')
            );
        }

        try {
            $reader->read($response->chunks());
        } catch (\Conversation\Application\StopRequested) {
            $response->cancel();
            $reader->stop();
        }

        return [
            'reader' => $reader,
            'model' => $model,
            'open_router' => $openRouter,
        ];
    }

    /**
     * Structured JSON completion using Anthropic native `output_config.format.json_schema`
     * on direct Anthropic calls, and fenced-JSON extraction on OpenRouter.
     *
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $jsonSchema
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function completeJson(array $messages, array $jsonSchema, array $options = []): array
    {
        $model = $this->resolveModel(
            $options['workspace'] ?? null,
            (string) ($options['role'] ?? self::ROLE_FAST),
            isset($options['model']) ? (string) $options['model'] : null,
        );
        $openRouter = $model->getProvider() === 'openrouter';

        if (!$openRouter) {
            $options['output_config'] = array_merge(
                (array) ($options['output_config'] ?? []),
                ['format' => ['type' => 'json_schema', 'schema' => $jsonSchema]],
            );
        } else {
            $schemaNote = "\n\nRéponds STRICTEMENT par un objet JSON valide (sans texte autour ni balises markdown) conforme à ce schéma :\n"
                . json_encode($jsonSchema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $sys = $options['system'] ?? '';
            $options['system'] = is_string($sys) ? $sys . $schemaNote : $sys;
        }

        $options['model'] = $model->getModelKey();
        $result = $this->complete($messages, $options);
        $raw = trim($result['text']);
        if (preg_match('/```(?:json)?\s*(\{.*\}|\[.*\])\s*```/s', $raw, $m) === 1) {
            $raw = $m[1];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('La réponse JSON structurée du modèle est invalide.');
        }

        return $decoded;
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function buildPayload(AiModelEntity $model, array $messages, array $options, bool $stream): array
    {
        $openRouter = $model->getProvider() === 'openrouter';
        $maxTokens = (int) ($options['max_tokens'] ?? self::defaultMaxTokens($model));

        $body = [
            'model' => $model->getModelKey(),
            'max_tokens' => $maxTokens,
            'messages' => $messages,
        ];
        if ($stream) {
            $body['stream'] = true;
        }

        if (isset($options['system'])) {
            $sys = $options['system'];
            if (is_string($sys) && trim($sys) !== '') {
                $cacheSystem = !$openRouter && (bool) ($options['cache_system'] ?? false);
                $body['system'] = $cacheSystem
                    ? [['type' => 'text', 'text' => $sys, 'cache_control' => ['type' => 'ephemeral']]]
                    : $sys;
            } elseif (is_array($sys) && $sys !== []) {
                $body['system'] = $openRouter
                    ? implode("\n\n", array_filter(array_map(static fn($b): string => is_array($b) ? (string) ($b['text'] ?? '') : '', $sys)))
                    : $sys;
            }
        }

        if (!empty($options['tools']) && is_array($options['tools'])) {
            $body['tools'] = $options['tools'];
        }

        if (isset($options['output_config']) && is_array($options['output_config'])) {
            $body['output_config'] = $options['output_config'];
        }

        if (!$openRouter) {
            $thinking = is_array($options['thinking'] ?? null) ? $options['thinking'] : null;
            if (in_array($thinking['type'] ?? null, ['disabled', 'between_tools'], true)) {
                $off = $model->thinkingOff((string) $thinking['type']);
                $thinking = $off === null ? self::THINKING : ['type' => $off];
                if ($off === null) {
                    $body['output_config'] = ($body['output_config'] ?? []) + ['effort' => 'low'];
                    $body['max_tokens'] += self::THINKING_ROOM;
                }
            } elseif ($model->thinkingOff('disabled') === null) {
                $thinking = ($thinking ?? []) + self::THINKING;
            }
            if ($thinking !== null) {
                $body['thinking'] = $thinking;
            }
        }

        if (!$openRouter && isset($options['context_management']) && is_array($options['context_management'])) {
            $body['context_management'] = $options['context_management'];
        }

        if ($openRouter) {
            // Zero data retention / no training on workspace data.
            $body['provider'] = ['data_collection' => 'deny'];
        }

        return $body;
    }

    public static function defaultMaxTokens(AiModelEntity $model): int
    {
        if ($model->getProvider() === 'openrouter') {
            return 16000;
        }
        if (preg_match('/claude-(opus|sonnet)-(4|5)/i', $model->getModelKey()) === 1) {
            return 64000;
        }

        return 32000;
    }

    private function configuredKeyFor(string $role): string
    {
        return match ($role) {
            self::ROLE_FAST => trim((string) $this->fastModel),
            self::ROLE_COMPLEX => trim((string) $this->complexModel),
            default => trim((string) $this->primaryModel) !== ''
                ? trim((string) $this->primaryModel)
                : trim((string) $this->legacyConversationModel),
        };
    }

    private function defaultKeyFor(string $role): string
    {
        return match ($role) {
            self::ROLE_FAST => self::DEFAULT_FAST,
            self::ROLE_COMPLEX => self::DEFAULT_COMPLEX,
            default => self::DEFAULT_PRIMARY,
        };
    }
}
