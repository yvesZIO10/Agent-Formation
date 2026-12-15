<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

use Ai\Infrastructure\VideoVision\AnthropicVideoDriver;
use Ai\Infrastructure\VideoVision\FfmpegVideoInspector;
use Ai\Infrastructure\VideoVision\OpenAiResponsesVideoDriver;
use Ai\Infrastructure\VideoVision\OpenRouterVideoDriver;
use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Provider-agnostic Video Vision orchestrator.
 * Resolves the active driver + model from `option.video_vision` (defaulting to OpenAI `gpt-6.3-astra`
 * when OpenAI is configured, with seamless backward compatibility for legacy `option.openrouter.video_reading_model`),
 * dispatches start/poll/cleanup calls, and meters exact token/dollar usage in `CreditMeter`.
 */
class VideoVisionEngine
{
    public const DEFAULT_PROVIDER = 'openai';
    public const DEFAULT_OPENAI_MODEL = OpenAiResponsesVideoDriver::DEFAULT_MODEL;
    public const DEFAULT_EXECUTION = 'server';
    public const DEFAULT_PERSISTENT_MODE = 'auto';
    public const DEFAULT_PERSISTENT_DEADLINE = '24h';
    /** Videos >= 180s automatically use background/persistent mode when persistent_mode is `auto`. */
    public const AUTO_PERSISTENT_THRESHOLD_SECONDS = 180.0;

    public const PROVIDERS = ['openai', 'openrouter', 'anthropic', 'none'];
    public const EXECUTIONS = ['server', 'client'];
    public const PERSISTENT_MODES = ['auto', 'always', 'never'];
    public const PERSISTENT_DEADLINES = ['1h', '6h', '12h', '24h'];

    /** @var array<string,VideoVisionDriverInterface> */
    private array $drivers = [];

    public function __construct(
        OpenAiResponsesVideoDriver $openAi,
        OpenRouterVideoDriver $openRouter,
        AnthropicVideoDriver $anthropic,
        private FfmpegVideoInspector $inspector,
        private ?CreditMeter $meter = null,
        #[Inject('option.video_vision.provider')]
        private ?string $configuredProvider = null,
        #[Inject('option.video_vision.model')]
        private ?string $configuredModel = null,
        #[Inject('option.video_vision.execution')]
        private ?string $configuredExecution = null,
        #[Inject('option.video_vision.persistent_mode')]
        private ?string $configuredPersistentMode = null,
        #[Inject('option.video_vision.persistent_deadline')]
        private ?string $configuredPersistentDeadline = null,
        #[Inject('option.openrouter.video_reading_model')]
        private ?string $legacyOpenRouterModel = null,
    ) {
        $this->register($openAi);
        $this->register($openRouter);
        $this->register($anthropic);
    }

    public function register(VideoVisionDriverInterface $driver): void
    {
        $this->drivers[$driver->provider()] = $driver;
    }

    public function inspector(): FfmpegVideoInspector
    {
        return $this->inspector;
    }

    /**
     * Resolved effective configuration (never exposes secrets).
     *
     * @return array{provider:string,model:string,execution:string,persistent_mode:string,persistent_deadline:string,configured:bool}
     */
    public function config(): array
    {
        $provider = trim((string) $this->configuredProvider);
        $model = trim((string) $this->configuredModel);

        // Explicit disable in admin.
        if ($provider === 'none') {
            return [
                'provider' => 'none',
                'model' => '',
                'execution' => self::DEFAULT_EXECUTION,
                'persistent_mode' => self::DEFAULT_PERSISTENT_MODE,
                'persistent_deadline' => self::DEFAULT_PERSISTENT_DEADLINE,
                'configured' => false,
            ];
        }

        // Default resolution when `option.video_vision.provider` has not been customized yet:
        // 1) OpenAI + `gpt-6.3-astra` by default if OpenAI key is set (product default).
        // 2) Legacy `option.openrouter.video_reading_model` if OpenAI is not set.
        // 3) Anthropic Claude if neither OpenAI nor OpenRouter video model is set.
        if ($provider === '' || !isset($this->drivers[$provider])) {
            if ($this->drivers['openai']->isConfigured()) {
                $provider = 'openai';
                $model = $model !== '' ? $model : self::DEFAULT_OPENAI_MODEL;
            } elseif (trim((string) $this->legacyOpenRouterModel) !== '' && $this->drivers['openrouter']->isConfigured()) {
                $provider = 'openrouter';
                $model = trim((string) $this->legacyOpenRouterModel);
            } elseif ($this->drivers['anthropic']->isConfigured()) {
                $provider = 'anthropic';
                $model = $model !== '' ? $model : AnthropicVideoDriver::DEFAULT_MODEL;
            } else {
                $provider = self::DEFAULT_PROVIDER;
                $model = $model !== '' ? $model : self::DEFAULT_OPENAI_MODEL;
            }
        } elseif ($model === '') {
            $model = match ($provider) {
                'openai' => self::DEFAULT_OPENAI_MODEL,
                'openrouter' => trim((string) $this->legacyOpenRouterModel),
                'anthropic' => AnthropicVideoDriver::DEFAULT_MODEL,
                default => '',
            };
        }

        $execution = trim((string) $this->configuredExecution);
        if (!in_array($execution, self::EXECUTIONS, true)) {
            $execution = self::DEFAULT_EXECUTION;
        }

        $persistentMode = trim((string) $this->configuredPersistentMode);
        if (!in_array($persistentMode, self::PERSISTENT_MODES, true)) {
            $persistentMode = self::DEFAULT_PERSISTENT_MODE;
        }

        $deadline = trim((string) $this->configuredPersistentDeadline);
        if (!in_array($deadline, self::PERSISTENT_DEADLINES, true)) {
            $deadline = self::DEFAULT_PERSISTENT_DEADLINE;
        }

        $driver = $this->drivers[$provider] ?? null;
        $configured = $driver !== null && $driver->isConfigured() && $model !== '';

        return [
            'provider' => $provider,
            'model' => $model,
            'execution' => $execution,
            'persistent_mode' => $persistentMode,
            'persistent_deadline' => $deadline,
            'configured' => $configured,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->config()['configured'];
    }

    public function driver(?string $provider = null): VideoVisionDriverInterface
    {
        $key = $provider ?? $this->config()['provider'];
        if (!isset($this->drivers[$key])) {
            throw new RuntimeException("Fournisseur de visionnage vidéo inconnu : {$key}.");
        }

        return $this->drivers[$key];
    }

    /**
     * Decides whether persistent/background mode should be used for a video of `$durationSec`.
     */
    public function shouldUsePersistent(string $provider, ?float $durationSec, ?bool $explicitOverride = null): bool
    {
        $driver = $this->drivers[$provider] ?? null;
        if ($driver === null || !$driver->supportsPersistentMode()) {
            return false;
        }
        if ($explicitOverride !== null) {
            return $explicitOverride;
        }
        $cfg = $this->config();
        if ($cfg['persistent_mode'] === 'always') {
            return true;
        }
        if ($cfg['persistent_mode'] === 'never') {
            return false;
        }

        return $durationSec !== null && $durationSec >= self::AUTO_PERSISTENT_THRESHOLD_SECONDS;
    }

    /**
     * Charges the workspace credit pool for a completed video vision job.
     *
     * @param array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float} $usage
     */
    public function chargeUsage(
        string $provider,
        string $model,
        array $usage,
        WorkspaceEntity $workspace,
        ?UserEntity $by = null,
    ): float {
        if ($this->meter === null) {
            return 0.0;
        }
        if ($usage['cost_usd'] !== null && $usage['cost_usd'] > 0) {
            return $this->meter->charge('text', ['real:video_reading' => $usage['cost_usd']], $model, $workspace, $by);
        }

        $prefix = $provider . '/' . $model . ':';
        $quantities = [
            $prefix . 'input' => (float) ($usage['input_tokens'] ?? 0),
            $prefix . 'cache_read' => (float) ($usage['cached_tokens'] ?? 0),
            $prefix . 'output' => (float) ($usage['output_tokens'] ?? 0),
        ];

        $charged = $this->meter->charge('text', $quantities, $model, $workspace, $by);
        if ($charged <= 0 && $provider === 'openai') {
            // Fallback for custom OpenAI vision models not yet listed in CreditRates::GRID: use GPT-6.3 Astra pricing.
            $fallback = 'openai/' . self::DEFAULT_OPENAI_MODEL . ':';
            $charged = $this->meter->charge('text', [
                $fallback . 'input' => (float) ($usage['input_tokens'] ?? 0),
                $fallback . 'cache_read' => (float) ($usage['cached_tokens'] ?? 0),
                $fallback . 'output' => (float) ($usage['output_tokens'] ?? 0),
            ], $model, $workspace, $by);
        }

        return $charged;
    }
}
