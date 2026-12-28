<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Agent\Infrastructure\MediaStore;
use Ai\Application\LlmGateway;
use Closure;
use Conversation\Application\ConversationTurns;
use Conversation\Application\StopRequested;
use Conversation\Infrastructure\ClaudeStreamReader;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;

/**
 * Reusable, surface-agnostic multi-turn agentic runtime powering SOP Studio,
 * Learner Assistant, Post-Production Director, Live Prep, and shared primitives
 * for Creator Chat (`ConversationTurns`).
 *
 * Provides:
 * - Unified `LlmGateway` routing (Anthropic direct + OpenRouter) by `CapabilityProfile`
 * - Streaming SSE callbacks (text, thinking, tool calls/results, confirmations, progress)
 * - Provider-agnostic context compaction (native Anthropic compaction + server-side fallback for OpenRouter)
 * - Strict Criterion 14 confirmation pauses & `SecurityAuditTrail` logging
 */
class AgentRuntime
{
    /** Estimated raw character threshold for server-side fallback compaction on non-Anthropic providers (~100k tokens). */
    public const FALLBACK_COMPACT_CHARS = 350_000;
    private const FALLBACK_KEEP_RECENT = 6;

    /**
     * How the start of a long conversation is summed up. It replaces the whole instruction of the provider that does it
     * itself: the tags and the line about tools are its own, without them its summary may come back empty.
     */
    public const SUMMARY = <<<'TEXT'
        Tu vas résumer le début de cette conversation. Ce résumé remplacera les échanges qu'il couvre : il doit permettre de continuer le travail sans rien redemander à la personne ni refaire ce qui est fait. Écris-le en français, entre <summary> et </summary>. N'appelle aucun outil pendant que tu l'écris : réponds seulement par du texte.

        Garde avec exactitude :
        - ce que la personne a demandé, avec ses mots à elle, et ce qui reste à faire ;
        - ses décisions, ses refus et leurs raisons, ses corrections, ses préférences ;
        - tous les noms, montants, dates, durées, chiffres, adresses et liens ;
        - ce qui est fait et confirmé par un outil, avec les identifiants utiles (demande, document et sa version, vidéo, formation, carte), et ce qui a échoué, avec la raison ;
        - ce qui est en cours ou attend un clic, et la prochaine étape.

        Laisse de côté les essais abandonnés et ce qu'un outil peut relire. N'invente rien et signale ce qui est incertain.
        TEXT;

    public function __construct(
        private LlmGateway $llm,
        private CapabilityRegistry $registry,
        private SecurityAuditTrail $audit,
        private ?MediaStore $mediaStore = null,
    ) {
    }

    /**
     * Runs a multi-round agentic turn with streaming, tool execution, confirmation gating,
     * and optional graceful stop.
     *
     * @param list<array{role:string,content:mixed}> $history Initial Messages API history (ending with user message).
     * @param array{
     *   system: string,
     *   model?: ?string,
     *   max_tokens?: int,
     *   effort?: ?string,
     *   thinking?: ?array<string,mixed>,
     *   should_stop?: ?Closure(): bool,
     *   on_text?: ?Closure(string): void,
     *   on_thinking?: ?Closure(string): void,
     *   on_tool_start?: ?Closure(string, string, array<string,mixed>): void,
     *   on_tool_result?: ?Closure(string, string, array<string,mixed>, bool): void,
     *   on_confirmation?: ?Closure(string, string, array<string,mixed>): void,
     *   transform_system?: ?Closure(): string
     * } $options
     * @return array{
     *   status: 'complete'|'waiting'|'stopped',
     *   text: string,
     *   final_text: string,
     *   model: string,
     *   provider: string,
     *   input_tokens: int,
     *   output_tokens: int,
     *   rounds: int,
     *   tool_runs: list<array{id:string,name:string,input:array<string,mixed>,result:array<string,mixed>,failed:bool}>,
     *   pending_confirmations: list<array{id:string,name:string,input:array<string,mixed>}>,
     *   compacted: bool,
     *   cut_short?: bool
     * } `cut_short`: the answer reached its longest length, a call half written was not run
     */
    public function run(
        AgentContext $context,
        CapabilityProfile $profile,
        array $history,
        array $options,
    ): array {
        $model = $this->llm->resolveModel(
            $context->workspace,
            $profile->modelRole,
            isset($options['model']) ? (string) $options['model'] : null,
        );
        $elsewhere = $model->getProvider() !== 'anthropic';

        $compacted = false;
        if ($elsewhere) {
            [$history, $compacted] = $this->compactHistoryIfNeeded($history, $context->workspace);
        }

        $totalIn = 0;
        $totalOut = 0;
        $toolRuns = [];
        $finalTextParts = [];
        $lastRoundText = '';
        $rounds = 0;

        $shouldStop = $options['should_stop'] ?? null;
        $onText = $options['on_text'] ?? null;
        $onThinking = $options['on_thinking'] ?? null;
        $onToolStart = $options['on_tool_start'] ?? null;
        $onToolResult = $options['on_tool_result'] ?? null;
        $onConfirmation = $options['on_confirmation'] ?? null;
        $transformSystem = $options['transform_system'] ?? null;

        for ($round = 0; $round < $profile->maxRounds; $round++) {
            $rounds++;
            $system = $transformSystem instanceof Closure ? (string) $transformSystem() : $options['system'];
            $tools = $this->toolsForRequest($profile, $elsewhere);

            $reader = new ClaudeStreamReader(
                onText: static function (string $delta) use ($onText, $shouldStop, $context): void {
                    if ($onText instanceof Closure) {
                        $onText($delta);
                    }
                    $context->emit('text-delta', ['text' => $delta]);
                    if ($shouldStop instanceof Closure && $shouldStop()) {
                        throw new StopRequested();
                    }
                },
                onThinking: static function (string $delta) use ($onThinking, $shouldStop, $context): void {
                    if ($onThinking instanceof Closure) {
                        $onThinking($delta);
                    }
                    $context->emit('thinking-delta', ['text' => $delta]);
                    if ($shouldStop instanceof Closure && $shouldStop()) {
                        throw new StopRequested();
                    }
                },
            );

            $reqOptions = [
                'workspace' => $context->workspace,
                'role' => $profile->modelRole,
                'model' => $model->getModelKey(),
                'system' => $system,
                'tools' => $tools,
                'cache_system' => true,
            ];
            if (isset($options['max_tokens'])) {
                $reqOptions['max_tokens'] = (int) $options['max_tokens'];
            }
            if (!$elsewhere && isset($options['thinking'])) {
                $reqOptions['thinking'] = $options['thinking'];
            }
            // A level the model does not take would have the whole request refused.
            if (in_array($options['effort'] ?? null, $model->getEfforts(), true)) {
                $reqOptions['output_config'] = ['effort' => $options['effort']];
            }
            if (!$elsewhere) {
                $reqOptions['betas'] = ['context-management-2025-06-27', 'compact-2026-01-12'];
                $reqOptions['context_management'] = [
                    'edits' => [
                        [
                            'type' => 'clear_tool_uses_20250919',
                            'trigger' => ['type' => 'input_tokens', 'value' => 65000],
                            'keep' => ['type' => 'tool_uses', 'value' => 6],
                            'clear_at_least' => ['type' => 'input_tokens', 'value' => 12000],
                            'exclude_tools' => ['memory'],
                        ],
                        [
                            'type' => 'compact_20260112',
                            'trigger' => ['type' => 'input_tokens', 'value' => 140000],
                            'pause_after_compaction' => false,
                            'instructions' => self::SUMMARY,
                        ],
                    ],
                ];
            }

            $streamRes = $this->llm->stream($history, $reader, $reqOptions);
            $totalIn += $reader->inputTokens();
            $totalOut += $reader->outputTokens();

            $blocks = $reader->blocks();
            $roundTextParts = [];
            foreach ($blocks as $block) {
                if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $roundTextParts[] = $block['text'];
                }
            }
            $roundText = trim(implode('', $roundTextParts));
            $lastRoundText = $roundText;
            if ($roundText !== '') {
                $finalTextParts[] = $roundText;
            }

            if ($reader->stopReason() === 'stopped') {
                return [
                    'status' => 'stopped',
                    'text' => trim(implode("\n\n", $finalTextParts)),
                    'final_text' => $lastRoundText,
                    'model' => $streamRes['model']->getModelKey(),
                    'provider' => $streamRes['model']->getProvider(),
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'rounds' => $rounds,
                    'tool_runs' => $toolRuns,
                    'pending_confirmations' => [],
                    'compacted' => $compacted,
                ];
            }

            if ($reader->stopReason() === 'pause_turn') {
                $normalizedBlocks = array_map(static function (array $b): array {
                    if (($b['type'] ?? '') === 'tool_use' && (!isset($b['input']) || $b['input'] === [])) {
                        $b['input'] = (object) [];
                    }

                    return $b;
                }, $blocks);
                $history[] = ['role' => 'assistant', 'content' => $normalizedBlocks];
                continue;
            }

            if ($reader->stopReason() !== 'tool_use') {
                return [
                    'status' => 'complete',
                    'text' => trim(implode("\n\n", $finalTextParts)),
                    'final_text' => $lastRoundText,
                    'model' => $streamRes['model']->getModelKey(),
                    'provider' => $streamRes['model']->getProvider(),
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'rounds' => $rounds,
                    'tool_runs' => $toolRuns,
                    'pending_confirmations' => [],
                    'compacted' => $compacted,
                    'cut_short' => $reader->stopReason() === 'max_tokens',
                ];
            }

            $normalizedBlocks = array_map(static function (array $b): array {
                if (($b['type'] ?? '') === 'tool_use' && (!isset($b['input']) || $b['input'] === [])) {
                    $b['input'] = (object) [];
                }

                return $b;
            }, $blocks);
            $history[] = ['role' => 'assistant', 'content' => $normalizedBlocks];

            $pendingConfirmations = [];
            $toolResults = [];

            foreach ($blocks as $block) {
                if (($block['type'] ?? '') !== 'tool_use') {
                    continue;
                }
                $toolUseId = (string) ($block['id'] ?? '');
                $toolName = (string) ($block['name'] ?? '');
                $toolInput = is_array($block['input'] ?? null) ? $block['input'] : [];

                if ($this->registry->needsConfirmation($toolName, $context, $profile, $toolInput)) {
                    $pendingConfirmations[] = [
                        'id' => $toolUseId,
                        'name' => $toolName,
                        'input' => $toolInput,
                    ];
                    if ($onConfirmation instanceof Closure) {
                        $onConfirmation($toolUseId, $toolName, $toolInput);
                    }
                    $context->emit('confirmation', [
                        'tool_use_id' => $toolUseId,
                        'name' => $toolName,
                        'input' => $toolInput,
                    ]);
                    continue;
                }

                if ($onToolStart instanceof Closure) {
                    $onToolStart($toolUseId, $toolName, $toolInput);
                }
                $context->emit('tool-call', [
                    'tool_use_id' => $toolUseId,
                    'name' => $toolName,
                    'input' => $toolInput,
                ]);

                [$result, $failed] = $this->registry->call($toolName, $context, $profile, $toolInput);

                $toolRuns[] = [
                    'id' => $toolUseId,
                    'name' => $toolName,
                    'input' => $toolInput,
                    'result' => $result,
                    'failed' => $failed,
                ];
                $this->auditToolCall($context, $profile, $toolName, $failed);

                if ($onToolResult instanceof Closure) {
                    $onToolResult($toolUseId, $toolName, $result, $failed);
                }
                $context->emit('tool-result', [
                    'tool_use_id' => $toolUseId,
                    'name' => $toolName,
                    'status' => $failed ? 'failed' : 'done',
                    'result' => $result,
                ]);

                if ($toolName === 'memory' && is_string($result['output'] ?? null)) {
                    $content = $result['output'];
                } elseif (!$failed && is_array($result['preview_keys'] ?? null) && $this->mediaStore !== null) {
                    $content = ConversationTurns::buildVisionParts($this->mediaStore, $result);
                } else {
                    if (isset($result['preview_keys'])) {
                        unset($result['preview_keys']);
                    }
                    $content = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }

                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content' => $content,
                    'is_error' => $failed,
                ];
            }

            if ($pendingConfirmations !== []) {
                return [
                    'status' => 'waiting',
                    'text' => trim(implode("\n\n", $finalTextParts)),
                    'final_text' => $lastRoundText,
                    'model' => $streamRes['model']->getModelKey(),
                    'provider' => $streamRes['model']->getProvider(),
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'rounds' => $rounds,
                    'tool_runs' => $toolRuns,
                    'pending_confirmations' => $pendingConfirmations,
                    'compacted' => $compacted,
                ];
            }

            if ($toolResults !== []) {
                $history[] = ['role' => 'user', 'content' => $toolResults];
            }
        }

        return [
            'status' => 'complete',
            'text' => trim(implode("\n\n", $finalTextParts)),
            'final_text' => $lastRoundText,
            'model' => $model->getModelKey(),
            'provider' => $model->getProvider(),
            'input_tokens' => $totalIn,
            'output_tokens' => $totalOut,
            'rounds' => $rounds,
            'tool_runs' => $toolRuns,
            'pending_confirmations' => [],
            'compacted' => $compacted,
        ];
    }

    /**
     * Provider-agnostic fallback compaction for OpenRouter / non-Anthropic runs.
     * Summarizes older turns via `LlmGateway::ROLE_FAST` when the raw serialized
     * history exceeds `FALLBACK_COMPACT_CHARS`, while keeping the most recent turns verbatim.
     *
     * @param list<array{role:string,content:mixed}> $history
     * @return array{0: list<array{role:string,content:mixed}>, 1: bool}
     */
    public function compactHistoryIfNeeded(
        array $history,
        ?\Workspace\Domain\Entities\WorkspaceEntity $workspace = null,
        int $thresholdChars = self::FALLBACK_COMPACT_CHARS,
    ): array {
        if (count($history) <= self::FALLBACK_KEEP_RECENT + 2) {
            return [$history, false];
        }
        $encoded = json_encode($history, JSON_UNESCAPED_UNICODE) ?: '';
        if (strlen($encoded) < $thresholdChars) {
            return [$history, false];
        }

        // Split on a clean user message boundary that does not break a tool_use / tool_result pair.
        $splitAt = max(2, count($history) - self::FALLBACK_KEEP_RECENT);
        while ($splitAt > 1 && !$this->isSafeBoundary($history[$splitAt])) {
            $splitAt--;
        }
        if ($splitAt <= 1) {
            return [$history, false];
        }

        $older = array_slice($history, 0, $splitAt);
        $recent = array_slice($history, $splitAt);

        $summaryText = $this->summarize($older, $workspace);
        if ($summaryText === null) {
            return [$history, false];
        }

        $compacted = [
            [
                'role' => 'user',
                'content' => [['type' => 'text', 'text' => "[Résumé automatique des échanges précédents]\n\n" . $summaryText]],
            ],
            [
                'role' => 'assistant',
                'content' => [['type' => 'text', 'text' => 'Compris, je poursuis en tenant compte de ce contexte.']],
            ],
            ...$recent,
        ];

        return [ConversationTurns::answeredRightAfter($compacted), true];
    }

    /**
     * The start of a conversation, summed up by the fast model. Null when it cannot: everything is sent then, a wrong
     * summary would be worse.
     *
     * @param list<array{role:string,content:mixed}> $messages
     */
    public function summarize(array $messages, ?\Workspace\Domain\Entities\WorkspaceEntity $workspace, string $instructions = self::SUMMARY): ?string
    {
        $lines = [];
        foreach ($messages as $message) {
            $text = self::flattenMessageForSummary($message['content']);
            if ($text !== '') {
                $lines[] = ($message['role'] === 'assistant' ? 'Assistant' : 'Personne') . ' : ' . $text;
            }
        }
        if ($lines === []) {
            return null;
        }
        try {
            $answer = $this->llm->complete(
                [['role' => 'user', 'content' => "<conversation>\n" . implode("\n\n", $lines) . "\n</conversation>\n\n" . $instructions]],
                ['workspace' => $workspace, 'role' => LlmGateway::ROLE_FAST, 'max_tokens' => 8000, 'thinking' => ['type' => 'disabled']],
            )['text'];
        } catch (Throwable) {
            return null;
        }
        $summary = trim(preg_match('~<summary>(.*?)(?:</summary>|\z)~s', $answer, $m) === 1 ? $m[1] : $answer);

        return $summary === '' ? null : $summary;
    }

    /** @return list<array<string,mixed>> */
    private function toolsForRequest(CapabilityProfile $profile, bool $elsewhere): array
    {
        $tools = $this->registry->definitionsFor($profile);
        if (!$elsewhere) {
            $last = array_key_last($tools);
            if ($last !== null) {
                $tools[$last]['cache_control'] = ['type' => 'ephemeral'];
            }
        }

        return $tools;
    }

    /** @param array{role:string,content:mixed} $msg */
    private function isSafeBoundary(array $msg): bool
    {
        if ($msg['role'] !== 'user') {
            return false;
        }
        $content = $msg['content'] ?? [];
        if (is_string($content)) {
            return true;
        }
        if (!is_array($content)) {
            return false;
        }
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'tool_result') {
                return false;
            }
        }

        return true;
    }

    private static function flattenMessageForSummary(mixed $content): string
    {
        if (is_string($content)) {
            return trim($content);
        }
        if (!is_array($content)) {
            return '';
        }
        $parts = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = trim($block['text']);
            } elseif ($type === 'tool_use') {
                $parts[] = '[Outil ' . (string) ($block['name'] ?? '') . ' ' . mb_strimwidth(json_encode($block['input'] ?? [], JSON_UNESCAPED_UNICODE) ?: '', 0, 600, '…') . ']';
            } elseif ($type === 'tool_result') {
                $raw = is_string($block['content'] ?? null) ? $block['content'] : '';
                $parts[] = '[Résultat : ' . mb_strimwidth($raw, 0, 800, '…') . ']';
            }
        }

        return trim(implode(' ', array_filter($parts)));
    }

    private function auditToolCall(AgentContext $context, CapabilityProfile $profile, string $toolName, bool $failed): void
    {
        $this->audit->recordBestEffort(
            'agent.tool',
            $failed ? 'failure' : 'success',
            $context->user !== null ? 'user' : 'system',
            $context->user !== null ? (string) $context->user->getId() : 'system',
            $context->surface,
            (string) ($context->subjectId ?? $context->workspace->getId()),
            (string) $context->workspace->getId(),
            ['tool' => $toolName, 'profile' => $profile->name],
        );
    }
}
