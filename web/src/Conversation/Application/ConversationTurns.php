<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Infrastructure\ClaudeRelay;
use Billing\Application\Services\CreditEstimator;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentRuntime;
use Ai\Application\AiModels;
use Ai\Application\LlmGateway;
use Ai\Domain\Entities\AiModelEntity;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\Tools\MemoryTool;
use Conversation\Application\Tools\UpdateProgressTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Infrastructure\ClaudeStreamReader;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Learning\Application\ComposioConnector;
use Learning\Application\ComposioToolCurator;
use Presentation\Resources\Api\ConversationResource;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * A turn of Claude in a thread, the loop of Avatawork rebuilt on our socle:
 * stream the answer, run the tools it calls, send their results back, until
 * Claude is done, or until a tool waits for the click of the creator. Then
 * the turn stops, and the click starts the next one.
 *
 * Every event is written as it comes (ConversationEvents): a turn does not
 * know whether a tab is listening.
 */
class ConversationTurns
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    /** What Claude reads first in the result of a card the creator confirmed. */
    public const CLICKED = ['confirmed' => 'Le créateur a cliqué sur Confirmer : c\'est fait, la carte n\'attend plus rien. Dis ce qui a été fait, au passé.'];

    /** What GPT reads, at the voice, for a call that waits for the click. */
    public const WAITING_FOR_CLICK = ['waiting' => 'La carte est affichée : le créateur doit cliquer sur Confirmer. Un « oui » dit à voix haute ne vaut pas confirmation.'];

    /** Rounds of tools in one turn (raised to 40 for autonomous Claude Code-style multi-step work). */
    private const MAX_ROUNDS = 40;

    /** Anthropic beta headers for native context editing, automatic compaction and Files API downloads. */
    private const ANTHROPIC_BETAS = ['context-management-2025-06-27', 'compact-2026-01-12', ClaudeRelay::FILES_BETA, LlmGateway::BINDING_BETA];

    /** A turn older than this died with its process: the thread is free again. */
    private const STALE_SECONDS = 1080;

    /** Text is written by pieces of this size, or this often, whichever comes first. */
    private const DELTA_BYTES = 200;
    private const DELTA_SECONDS = 0.15;
    /** The tools whose input the canvas shows while Claude writes it. */
    private const STREAMED_TOOLS = ['update_scenario', 'write_document'];
    private const TOOL_INPUT_SECONDS = 0.3;

    private string $pending = '';
    private float $lastDelta = 0.0;
    private string $pendingThinking = '';
    private float $lastThinkingDelta = 0.0;
    private float $lastStopCheck = 0.0;

    private float $lastToolInput = 0.0;

    /** How often the turn looks at the stop button while Claude writes. */
    private const STOP_SECONDS = 0.5;

    public function __construct(
        private EntityManagerInterface $em,
        private ClaudeRelay $relay,
        private ConversationToolbox $toolbox,
        private ConversationEvents $events,
        private VideoCourseProposal $videoCourses,
        private SecurityAuditTrail $audit,
        private ConversationAttachments $attachments,
        private ShortTitles $titles,
        private AiModels $models,
        #[Inject('config.dirs.root')]
        private string $root,
        #[Inject('option.conversation.model')]
        private ?string $model = null,
        #[Inject(MediaStore::class)]
        private ?MediaStore $mediaStore = null,
        #[Inject(MemoryTool::class)]
        private ?MemoryTool $memoryTool = null,
        #[Inject(WorkspaceKnowledge::class)]
        private ?WorkspaceKnowledge $workspaceKnowledge = null,
        #[Inject(LlmGateway::class)]
        private ?LlmGateway $llm = null,
        #[Inject(AgentRuntime::class)]
        private ?AgentRuntime $runtime = null,
        #[Inject(CreditEstimator::class)]
        private ?CreditEstimator $creditEstimator = null,
    ) {
    }

    /** One turn at a time in a thread. False: Claude is already answering. */
    public function claim(ConversationEntity $conversation): bool
    {
        return $this->em->getConnection()->executeStatement(
            'UPDATE conversation SET turn_started_at = NOW(), stop_requested_at = NULL'
                . ' WHERE id = ? AND (turn_started_at IS NULL OR turn_started_at < NOW() - INTERVAL ' . self::STALE_SECONDS . ' SECOND)',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ) === 1;
    }

    /**
     * Short retryable lock for quick voice persistence writes (~10ms), so concurrent
     * full-duplex spoken items never fail with spurious HTTP 409 conflicts while
     * still respecting an active Claude text turn.
     */
    public function claimWithRetry(ConversationEntity $conversation, int $attempts = 12, int $sleepMs = 120): bool
    {
        for ($i = 0; $i < $attempts; $i++) {
            if ($this->claim($conversation)) {
                return true;
            }
            if ($i + 1 < $attempts) {
                usleep($sleepMs * 1000);
            }
        }

        return false;
    }

    /** The stop button: the turn sees it within half a second. */
    public function requestStop(ConversationEntity $conversation): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE conversation SET stop_requested_at = NOW() WHERE id = ? AND turn_started_at IS NOT NULL',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * Regenerate: what came after the last words of the creator goes, and
     * Claude answers them again. The turn is claimed by the caller.
     *
     * @return bool Whether there was something to answer again.
     */
    public function forgetLastAnswer(ConversationEntity $conversation): bool
    {
        $messages = $this->messages($conversation);
        $last = null;
        foreach ($messages as $message) {
            if ($message->getRole() === MessageRole::USER && !$message->isToolResults()) {
                $last = $message;
            }
        }
        if ($last === null) {
            return false;
        }
        foreach ($messages as $message) {
            if ($message->getPosition() > $last->getPosition()) {
                $this->em->remove($message);
            }
        }
        $this->em->flush();
        $this->events->append($conversation, 'regenerate', ['after_message_id' => (string) $last->getId()]);

        return true;
    }

    /**
     * In-place user message edit: rewrites the prompt text, discards all messages after it
     * so Claude answers freshly from that exact point (Claude.ai / ChatGPT edit & replay).
     */
    public function editAndTruncate(ConversationEntity $conversation, ConversationMessageEntity $target, string $newText): void
    {
        $target->rewrite([['type' => 'text', 'text' => $newText]]);
        foreach ($this->messages($conversation) as $message) {
            if ($message->getPosition() > $target->getPosition()) {
                $this->em->remove($message);
            }
        }
        $conversation->touch();
        $this->em->flush();
        $this->events->append($conversation, 'regenerate', [
            'after_message_id' => (string) $target->getId(),
            'edited_text' => $newText,
        ]);
    }

    private function stopRequested(ConversationEntity $conversation): bool
    {
        if (microtime(true) - $this->lastStopCheck < self::STOP_SECONDS) {
            return false;
        }
        $this->lastStopCheck = microtime(true);

        return $this->em->getConnection()->fetchOne(
            'SELECT stop_requested_at IS NOT NULL FROM conversation WHERE id = ?',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ) == 1;
    }

    public function release(ConversationEntity $conversation): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE conversation SET turn_started_at = NULL WHERE id = ?',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /** Called with the usual turn lock. A second click must not cancel a waiting card. */
    public function proposeVideoCourse(ConversationEntity $conversation, UserEntity $user, string $jobId): ?ConversationMessageEntity
    {
        if ($this->pendingCalls($conversation) !== []) {
            return null;
        }
        $input = $this->videoCourses->forJob($conversation, $jobId);
        if ($input === null) {
            return null;
        }
        $types = array_column($input['sections'][0]['lessons'], 'type');
        $hasQuiz = in_array('quiz', $types, true);
        $label = $hasQuiz ? 'Assembler la formation avec le quiz' : 'Assembler la formation';
        $parts = ['la vidéo'];
        if (in_array('text', $types, true)) {
            $parts[] = 'la fiche de vigilance';
        }
        if ($hasQuiz) {
            $parts[] = 'le quiz corrigé';
        }
        $last = array_pop($parts);
        $source = ($parts ? implode(', ', $parts) . ' et ' : '') . $last;
        $note = "La formation reprendra {$source} sans modification. Confirmez pour créer un brouillon privé.";

        return $this->em->getConnection()->transactional(function () use ($conversation, $user, $label, $note, $input) {
            $message = $this->say($conversation, $user, $label);
            $this->queueProposedToolCall($conversation, $note, 'build_course', $input, VideoCourseProposal::MODEL);
            $this->finish($conversation, 'waiting');

            return $message;
        });
    }

    /**
     * What the creator wrote, with the files dropped in the composer. A call
     * still waiting is refused first: they wrote instead of clicking.
     *
     * @param list<ConversationAttachmentEntity> $files Of this thread, not sent yet: the caller checked.
     */
    public function say(
        ConversationEntity $conversation,
        UserEntity $user,
        string $text,
        array $files = [],
        ?string $idempotencyKey = null,
        ?int $afterSeq = null,
    ): ConversationMessageEntity {
        $answers = [];
        foreach ($this->pendingCalls($conversation) as $call) {
            $cancelReason = $call->getName() === 'ask_questions'
                ? 'Le créateur a préféré répondre librement dans le fil.'
                : null;
            $call->decide($user, false, $cancelReason);
            $this->audit($call, $user);
            $this->events->append($conversation, 'tool-result', $this->callView($call));
            if ($call->getMessage()->isSpoken()) {
                $this->answerSpoken($call);
                continue;
            }
            $answers[(string) $call->getMessage()->getId()] = $call->getMessage();
        }
        foreach ($answers as $answer) {
            $this->toolResults($answer);
        }
        $label = $text !== '' ? $text : ($files !== [] ? $files[0]->getName() : '');
        if ($label !== '') {
            $conversation->nameAfter($label);
        }
        $conversation->touch();
        $content = $text !== '' ? [['type' => 'text', 'text' => $text]] : [];
        $message = $this->message($conversation, MessageRole::USER, $content);
        foreach ($files as $file) {
            $file->attachTo($message);
        }
        $this->em->flush();
        $payload = [
            'message_id' => (string) $message->getId(),
            'text' => $text,
            'files' => array_map(static fn(ConversationAttachmentEntity $f): array => self::fileView($f), $files),
        ];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $payload['idempotency_key'] = $idempotencyKey;
            if ($afterSeq !== null) {
                $payload['after'] = $afterSeq;
            }
        }
        $this->events->append($conversation, 'user-message', $payload);

        return $message;
    }

    /**
     * The click on a card (confirmation or interactive elicitation answers). The turn is claimed by the caller.
     *
     * @param array<string,mixed> $payload Optional structured response for interactive tools like `ask_questions`.
     * @return bool Whether Claude has something to answer now.
     */
    public function decide(ConversationToolCallEntity $call, UserEntity $user, bool $confirmed, array $payload = []): bool
    {
        $cancelReason = $call->getName() === 'ask_questions'
            ? 'Le créateur a passé ces questions — avance avec tes meilleurs choix.'
            : null;
        $conversation = $call->getConversation();
        $fromVideo = $call->getName() === 'build_course' && $call->getMessage()->getModel() === VideoCourseProposal::MODEL;
        $reserved = 0.0;
        if ($confirmed && $this->creditEstimator !== null) {
            $estimateInput = $this->enrichToolEstimateInput($conversation, $call->getName(), $call->getInput());
            $reserved = $this->creditEstimator->reserveForToolCall(
                $conversation->getWorkspace(),
                $call->getName(),
                $estimateInput,
            );
        }
        if (!$call->decide($user, $confirmed, $cancelReason)) {
            if ($reserved > 0.0 && $this->creditEstimator !== null) {
                $this->creditEstimator->release($conversation->getWorkspace(), $reserved);
            }

            return false;
        }
        if ($confirmed) {
            $isQuestions = $call->getName() === 'ask_questions';
            $toolInput = $isQuestions ? ($call->getInput() + ['_response' => $payload]) : $call->getInput();
            try {
                // An imported video might have been replaced while the confirmation card was open.
                if ($fromVideo && $this->videoCourses->forJob($conversation, $toolInput['video_job_id']) != $toolInput) {
                    $result = ['error' => 'Ce tutoriel a changé. Relancez l’assemblage depuis sa dernière version.'];
                    $failed = true;
                } else {
                    [$result, $failed] = $this->toolbox->call($call->getName(), $conversation, $user, $toolInput);
                }
            } finally {
                if ($reserved > 0.0 && $this->creditEstimator !== null) {
                    $this->creditEstimator->release($conversation->getWorkspace(), $reserved);
                }
            }
            // Claude does not see the click: said first, it does not speak of the card as still waiting.
            $call->complete($failed || $isQuestions ? $result : self::CLICKED + $result, $failed);
        }
        $this->audit($call, $user);
        $this->em->flush();
        $this->events->append($conversation, 'tool-result', $this->callView($call));
        // Called at the voice: GPT hears the result from the browser, Claude is not asked.
        if ($call->getMessage()->isSpoken()) {
            $this->answerSpoken($call);
            $this->em->flush();

            return false;
        }
        if ($this->pendingCalls($conversation) !== []) {
            return false;
        }
        $this->toolResults($call->getMessage());
        $this->em->flush();

        // The result card already links to the draft. There is no generative turn to bill.
        return !$fromVideo;
    }

    /**
     * The turn once the response is sent, from ids: what the request held may
     * be detached by then (the tests clear the entity manager in between).
     */
    public function later(ConversationEntity $conversation, UserEntity $user): \Closure
    {
        $conversationId = $conversation->getId();
        $userId = $user->getId();

        return function () use ($conversationId, $userId): void {
            $conversation = $this->em->find(ConversationEntity::class, $conversationId);
            $user = $this->em->find(UserEntity::class, $userId);
            if ($conversation instanceof ConversationEntity && $user instanceof UserEntity) {
                $this->run($conversation, $user);
            }
        };
    }

    /** Runs the turn to its end. The thread is released whatever happens. */
    public function run(ConversationEntity $conversation, UserEntity $user): void
    {
        $message = null;
        try {
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $message = $this->message($conversation, MessageRole::ASSISTANT, [], MessageStatus::STREAMING);
                $this->em->flush();
                $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId()]);

                $reader = $this->answer($conversation, $message);
                $message->finish($reader->blocks(), $reader->stopReason() === 'stopped' ? MessageStatus::STOPPED : MessageStatus::COMPLETE, $this->model($conversation)->getModelKey(), $reader->inputTokens(), $reader->outputTokens());
                $this->em->flush();

                if ($reader->stopReason() === 'stopped') {
                    $this->finish($conversation, 'stopped');
                    return;
                }
                if ($reader->stopReason() === 'max_tokens') {
                    $hasToolUse = array_filter($reader->blocks(), static fn(array $b): bool => ($b['type'] ?? '') === 'tool_use') !== [];
                    $hasText = array_filter($reader->blocks(), static fn(array $b): bool => ($b['type'] ?? '') === 'text' && trim((string) ($b['text'] ?? '')) !== '') !== [];
                    if ($hasToolUse || !$hasText) {
                        throw new RuntimeException('La composition générée a dépassé la limite de longueur autorisée sur ce tour. Construis une seule scène à la fois ou réessaie.');
                    }
                }
                if ($reader->stopReason() === 'pause_turn') {
                    // Long server-side tool loop (web search / fetch / code execution): continue cleanly.
                    $message = null;
                    continue;
                }
                if ($reader->stopReason() !== 'tool_use') {
                    $this->entitleAfterFirstAnswer($conversation);
                    $this->finish($conversation, 'complete');
                    return;
                }
                $waits = $this->tools($conversation, $user, $message);
                $message->ended();
                if ($waits) {
                    $message->markStatus(MessageStatus::WAITING);
                    $this->em->flush();
                    $this->finish($conversation, 'waiting');
                    return;
                }
                $this->toolResults($message);
                $this->em->flush();
                $message = null;
            }
            throw new RuntimeException('Trop d\'outils appelés dans un seul tour.');
        } catch (Throwable $e) {
            $message?->markStatus(MessageStatus::FAILED);
            $message?->ended();
            $this->em->flush();
            $this->events->append($conversation, 'error', ['message' => $this->readable($e)] + ($e instanceof InsufficientCreditsException ? ['code' => $e->member ? 'member_credits_exhausted' : 'credits_exhausted'] : []));
            $this->finish($conversation, 'failed');
        } finally {
            $this->release($conversation);
        }
    }

    private function answer(ConversationEntity $conversation, ConversationMessageEntity $message): ClaudeStreamReader
    {
        $id = (string) $message->getId();
        $this->pending = '';
        $this->lastDelta = microtime(true);
        $this->pendingThinking = '';
        $this->lastThinkingDelta = microtime(true);
        // The first piece of text looks at the stop button at once.
        $this->lastStopCheck = 0.0;
        $serverTools = [];
        $announcedToolInput = [];
        $reader = new ClaudeStreamReader(function (string $text) use ($conversation, $id): void {
            // Flush any buffered thinking before text begins so UI transitions cleanly.
            $this->thinkingDelta($conversation, $id);
            $this->pending .= $text;
            if (strlen($this->pending) >= self::DELTA_BYTES || microtime(true) - $this->lastDelta >= self::DELTA_SECONDS) {
                $this->delta($conversation, $id);
            }
            if ($this->stopRequested($conversation)) {
                throw new StopRequested();
            }
        }, function (string $toolUseId, string $name, string $partial) use ($conversation, $id, &$announcedToolInput): void {
            if (!isset($announcedToolInput[$toolUseId]) && in_array($name, ['draft_2d_video', 'draft_2d_scene'], true)) {
                $announcedToolInput[$toolUseId] = true;
                $this->thinkingDelta($conversation, $id);
                $this->events->append($conversation, 'progress', [
                    'message_id' => $id,
                    'focus' => $name === 'draft_2d_scene'
                        ? 'Écriture d\'une scène vidéo animée…'
                        : 'Écriture de la composition vidéo animée…',
                ]);
            }
            // Shown in the canvas as it is written; the tool itself runs only once its input is complete.
            if (!in_array($name, self::STREAMED_TOOLS, true) || microtime(true) - $this->lastToolInput < self::TOOL_INPUT_SECONDS) {
                return;
            }
            $this->lastToolInput = microtime(true);
            $this->events->append($conversation, 'tool-input-delta', ['message_id' => $id, 'tool_use_id' => $toolUseId, 'name' => $name, 'partial' => $partial]);
            if ($this->stopRequested($conversation)) {
                throw new StopRequested();
            }
        }, function (string $toolUseId, string $name) use ($conversation, $id, &$serverTools): void {
            if ($toolUseId === '' || $name === '') {
                return;
            }
            $this->thinkingDelta($conversation, $id);
            $serverTools[] = ['tool_use_id' => $toolUseId, 'name' => $name];
            $this->events->append($conversation, 'tool-call', ['tool_use_id' => $toolUseId, 'name' => $name, 'server' => true]);
            $this->events->append($conversation, 'progress', ['message_id' => $id, 'focus' => self::autoFocus($name, [])]);
        }, function (string $thinking) use ($conversation, $id): void {
            $this->pendingThinking .= $thinking;
            if (strlen($this->pendingThinking) >= self::DELTA_BYTES || microtime(true) - $this->lastThinkingDelta >= self::DELTA_SECONDS) {
                $this->thinkingDelta($conversation, $id);
            }
            if ($this->stopRequested($conversation)) {
                throw new StopRequested();
            }
        });

        $model = $this->model($conversation);
        $openRouter = $model->getProvider() === 'openrouter';
        if (!$this->relay->isConfigured($openRouter)) {
            throw new RuntimeException($openRouter ? "OpenRouter n'est pas configuré sur cette plateforme." : "Claude n'est pas configuré sur cette plateforme.");
        }
        $betas = $openRouter ? [] : self::ANTHROPIC_BETAS;
        $hadContainer = !$openRouter && $conversation->getActiveContainerId() !== null;
        $response = $this->relay->stream(json_encode($this->body($conversation), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $openRouter, $betas);
        if ($hadContainer && in_array($response->getStatusCode(), [400, 404], true)) {
            $errBody = (string) $response->body();
            if (stripos($errBody, 'container') !== false) {
                // Container expired or evicted server-side: fall back cleanly to a fresh container.
                $conversation->clearContainer();
                $this->em->flush();
                $response = $this->relay->stream(json_encode($this->body($conversation), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $openRouter, $betas);
            }
        }
        if ($response->getStatusCode() !== 200) {
            $error = json_decode($response->body(), true)['error']['message'] ?? '';
            throw new RuntimeException($model->getLabel() . ' a répondu ' . $response->getStatusCode() . ($error !== '' ? " : {$error}" : '.'));
        }
        try {
            $reader->read($response->chunks());
        } catch (StopRequested) {
            // What was written stays; a tool call half written does not.
            $response->cancel();
            $reader->stop();
        }
        if (!$openRouter && $reader->containerId() !== null) {
            $conversation->rememberContainer($reader->containerId(), $reader->containerExpiresAt());
        }
        $this->thinkingDelta($conversation, $id);
        $this->delta($conversation, $id);

        $meta = ConversationResource::extractMetadata($reader->blocks());
        foreach ($meta['server_tools'] as $st) {
            $this->events->append($conversation, 'tool-result', $st);
        }
        // Fallback if a server tool ran without a matching result block.
        $emittedIds = array_column($meta['server_tools'], 'tool_use_id');
        foreach ($serverTools as $st) {
            if (!in_array($st['tool_use_id'], $emittedIds, true)) {
                $this->events->append($conversation, 'tool-result', [
                    'tool_use_id' => $st['tool_use_id'],
                    'name' => $st['name'],
                    'status' => 'done',
                    'result' => [],
                    'server' => true,
                ]);
            }
        }
        $generatedFiles = ConversationResource::generatedFileViews(
            (string) $conversation->getWorkspace()->getId(),
            (string) $conversation->getId(),
            $meta['generated_files'],
        );
        if ($meta['citations'] !== [] || $meta['compacted'] || $generatedFiles !== [] || $model->getModelKey() !== '') {
            $this->events->append($conversation, 'message-meta', [
                'message_id' => $id,
                'model' => $model->getModelKey(),
                'citations' => $meta['citations'],
                'compacted' => $meta['compacted'],
                'generated_files' => $generatedFiles,
            ]);
        }

        return $reader;
    }

    private function delta(ConversationEntity $conversation, string $messageId): void
    {
        if ($this->pending !== '') {
            $this->events->append($conversation, 'text-delta', ['message_id' => $messageId, 'text' => $this->pending]);
            $this->pending = '';
        }
        $this->lastDelta = microtime(true);
    }

    private function thinkingDelta(ConversationEntity $conversation, string $messageId): void
    {
        if ($this->pendingThinking !== '') {
            $this->events->append($conversation, 'thinking-delta', ['message_id' => $messageId, 'text' => $this->pendingThinking]);
            $this->pendingThinking = '';
        }
        $this->lastThinkingDelta = microtime(true);
    }

    /**
     * Full enriched creator system prompt shared identically between text chat
     * (`ConversationTurns`) and voice mode (`LiveSessions::open`).
     */
    public function systemPromptFor(ConversationEntity $conversation): string
    {
        $memorySummary = $this->memoryTool?->promptSummary($conversation->getWorkspace()) ?? '';
        $knowledgeSummary = $this->workspaceKnowledge?->promptSummary($conversation->getWorkspace()) ?? '';
        $modeNote = self::creationModeNote($conversation->getCreationMode(), $conversation->getExecutionTarget());
        $formatNote = self::videoFormatNote($conversation);
        $stylesNote = self::companyFilmStylesNote($conversation);
        $brandKitNote = \Workspace\Application\BrandKitExtractor::promptSummary($conversation->getWorkspace());
        $folderNote = $this->folderPromptNote($conversation);

        return (string) file_get_contents($this->root . '/resources/prompts/createur.md')
            . self::today()
            . $modeNote
            . $formatNote
            . $stylesNote
            . $brandKitNote
            . $folderNote
            . $memorySummary
            . $knowledgeSummary;
    }

    /** The film styles this company made with the film studio and kept: chosen by `style` in `make_film`, like those of the library. */
    private static function companyFilmStylesNote(ConversationEntity $conversation): string
    {
        $lines = [];
        foreach ($conversation->getWorkspace()->getFilmStyles() as $slug => $style) {
            if (($style['kept'] ?? false) === true && is_string($style['name'] ?? null)) {
                $lines[] = "- `{$slug}` = {$style['name']}";
            }
        }

        return $lines === [] ? '' : "\n\n<styles_de_film_de_l_entreprise>\n" . implode("\n", $lines) . "\n</styles_de_film_de_l_entreprise>";
    }

    /** Injects the user's explicit aspect ratio and target duration chosen in the chat composer. */
    private static function videoFormatNote(ConversationEntity $conversation): string
    {
        $ratio = $conversation->getAspectRatio();
        $duration = $conversation->getTargetDurationS();
        if ($ratio === null && $duration === null) {
            return '';
        }
        $lines = [];
        if ($ratio !== null) {
            $dims = match ($ratio) {
                '1:1' => '1440×1440 (carré LinkedIn / social)',
                '9:16' => '1080×1920 (vertical Reels / Shorts / TikTok)',
                default => '1920×1080 (paysage YouTube / Web / formation)',
            };
            $lines[] = sprintf('- Format choisi par le créateur : %s — %s. Respecte impérativement ce ratio : passe-le en `aspect_ratio` à `make_film` et écris-le dans son brief.', $ratio, $dims);
        }
        if ($duration !== null) {
            $label = $duration >= 60 && $duration % 60 === 0
                ? ($duration / 60) . ' min (' . $duration . ' s)'
                : $duration . ' s';
            $lines[] = sprintf('- Durée cible choisie par le créateur : %s. Écris cette durée dans le brief de `make_film`, et ne redemande pas ce que le créateur a déjà choisi ici.', $label);
        }

        return "\n\n<format_video>\n" . implode("\n", $lines) . "\n</format_video>";
    }

    /** Injects custom folder/project instructions and linked Knowledge Base documents when the thread lives inside a folder. */
    private function folderPromptNote(ConversationEntity $conversation): string
    {
        $folder = $conversation->getFolder();
        if ($folder === null) {
            return '';
        }
        $parts = ["\n\n<dossier_projet nom=\"" . str_replace('"', "'", $folder->getName()) . "\">"];
        if ($folder->getDescription() !== null) {
            $parts[] = 'Description du dossier : ' . $folder->getDescription();
        }
        if ($folder->getInstructions() !== null) {
            $parts[] = "Instructions spécifiques à ce dossier (prioritaires pour cette session) :\n" . $folder->getInstructions();
        }
        $kbIds = $folder->getKbItemIds();
        if ($kbIds !== [] && $this->workspaceKnowledge !== null) {
            $linked = [];
            foreach (array_slice($kbIds, 0, 10) as $kbId) {
                try {
                    $item = $this->workspaceKnowledge->getItem($conversation->getWorkspace(), $kbId);
                    $excerpt = trim((string) ($item['summary'] ?? $item['content'] ?? ''));
                    if (mb_strlen($excerpt) > 600) {
                        $excerpt = mb_substr($excerpt, 0, 600) . '…';
                    }
                    $linked[] = sprintf('- **%s** (id: %s)%s', (string) $item['title'], $kbId, $excerpt !== '' ? " : {$excerpt}" : '');
                } catch (Throwable) {
                    continue;
                }
            }
            if ($linked !== []) {
                $parts[] = "Documents de référence attachés à ce dossier (utilise `search_company_knowledge` ou `use_knowledge_asset` pour consulter le détail complet si besoin) :\n" . implode("\n", $linked);
            }
        }
        $parts[] = '</dossier_projet>';

        return implode("\n\n", $parts);
    }

    /** @return array<string,mixed> */
    private function body(ConversationEntity $conversation): array
    {
        $model = $this->model($conversation);
        $openRouter = $model->getProvider() === 'openrouter';
        $systemText = $this->systemPromptFor($conversation);
        $history = $this->history($conversation, $openRouter);
        if ($openRouter && $this->runtime !== null) {
            [$history] = $this->runtime->compactHistoryIfNeeded($history, $conversation->getWorkspace());
        }

        // Prompt caching on Anthropic direct: caches system prompt + full toolbox + recent conversation prefix (~85% cost & latency cut).
        if (!$openRouter && $history !== []) {
            $lastIdx = array_key_last($history);
            if ($lastIdx !== null && $history[$lastIdx]['role'] === 'user' && $history[$lastIdx]['content'] !== []) {
                $lastBlock = array_key_last($history[$lastIdx]['content']);
                if ($lastBlock !== null) {
                    $history[$lastIdx]['content'][$lastBlock]['cache_control'] = ['type' => 'ephemeral'];
                }
            }
        }

        $body = [
            'model' => $model->getModelKey(),
            'max_tokens' => self::maxTokensFor($model),
            'system' => $openRouter
                ? $systemText
                : [['type' => 'text', 'text' => $systemText, 'cache_control' => ['type' => 'ephemeral']]],
            'messages' => $history,
            'stream' => true,
        ];
        if (!$openRouter && ($containerId = $conversation->getActiveContainerId()) !== null) {
            $body['container'] = $containerId;
        }
        // The same field at Anthropic and on the Messages API of OpenRouter.
        $effort = $this->effort($conversation, $model);
        if ($effort !== null) {
            $body['output_config'] = ['effort' => $effort];
        }
        // Request summarized adaptive thinking on Anthropic direct so thinking streams live
        // into the activity drawer and prevents silent omitted-thinking HTTP idle timeouts.
        if (!$openRouter && (($effort !== null && $effort !== 'none') || $model->thinkingOff('disabled') === null)) {
            $body['thinking'] = LlmGateway::THINKING + ['display' => 'summarized'];
        }
        if ($openRouter) {
            // Only the providers that neither keep nor train on what is sent.
            $body['provider'] = ['data_collection' => 'deny'];
        } else {
            // Native Claude Code context management: clear stale bulky tool results + auto-compact ultra-long threads server-side.
            $body['context_management'] = [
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
                        'instructions' => 'Résume en français en conservant fidèlement : l\'objectif du créateur, la direction artistique validée, les fichiers mémoire /memories consultés ou modifiés, l\'état exact des scènes ou formations en cours, les assets vidéo/image générés et toutes les décisions confirmées.',
                    ],
                ],
            ];
        }
        $tools = $this->toolbox->definitions();
        if (!$openRouter) {
            $tools = array_map(
                static function (array $tool): array {
                    $name = (string) ($tool['name'] ?? '');
                    if ($name === 'memory') {
                        return MemoryTool::anthropicDefinition();
                    }
                    if (in_array($name, [...self::STREAMED_TOOLS, 'draft_2d_video', 'draft_2d_scene'], true)) {
                        return $tool + ['eager_input_streaming' => true];
                    }

                    return $tool;
                },
                $tools,
            );
            // Native Anthropic Claude Code server tools: real-time web search, full web fetch, and sandboxed code execution.
            $tools[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 5];
            $tools[] = ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'max_uses' => 4];
            $tools[] = ['type' => 'code_execution_20260120', 'name' => 'code_execution'];
            $lastTool = array_key_last($tools);
            if ($lastTool !== null) {
                $tools[$lastTool]['cache_control'] = ['type' => 'ephemeral'];
            }
        }
        if ($tools !== []) {
            $body['tools'] = $tools;
        }

        return $body;
    }

    /**
     * The thread as the Messages API wants it: failed or unfinished answers
     * left out, two messages of the same side in a row joined.
     *
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    private function history(ConversationEntity $conversation, bool $openRouter = false): array
    {
        $model = $this->model($conversation)->getModelKey();
        $files = [];
        foreach ($this->filesOf($conversation) as $file) {
            if ($file->getMessage() !== null) {
                $files[(string) $file->getMessage()->getId()][] = $file;
            }
        }
        $entries = [];
        foreach ($this->messages($conversation) as $message) {
            if ($message->getRole() === MessageRole::ASSISTANT && !in_array($message->getStatus(), [MessageStatus::COMPLETE, MessageStatus::WAITING, MessageStatus::STOPPED], true)) {
                continue;
            }
            $role = $message->getRole()->value;
            $content = $message->getContent();
            // The files first, then the words of the creator about them.
            $read = [];
            foreach ($files[(string) $message->getId()] ?? [] as $file) {
                $read = [...$read, ...$this->attachments->blocks($file)];
            }
            $content = [...$read, ...$content];
            // A tool called without arguments was {}: stored and read back, it is []. Claude wants an object.
            $content = array_map(
                static fn(array $block): array => in_array($block['type'] ?? '', ['tool_use', 'server_tool_use'], true) && ($block['input'] ?? []) === []
                    ? ['input' => new \stdClass()] + $block
                    : $block,
                $content,
            );
            // The reasoning of a model is tied to that model: another one does not get it.
            if ($message->getModel() !== null && $message->getModel() !== $model) {
                $content = array_values(array_filter(
                    $content,
                    static fn(array $block): bool => !in_array($block['type'] ?? '', ['thinking', 'redacted_thinking'], true),
                ));
            }
            if ($openRouter) {
                // Strip Anthropic-specific server tool / compaction blocks when switching to OpenRouter mid-thread.
                $content = array_values(array_filter(
                    array_map(static function (array $block): array {
                        if (($block['type'] ?? '') === 'text' && isset($block['citations'])) {
                            unset($block['citations']);
                        }

                        return $block;
                    }, $content),
                    static fn(array $block): bool => !in_array($block['type'] ?? '', [
                        'server_tool_use',
                        'web_search_tool_result',
                        'web_fetch_tool_result',
                        'code_execution_tool_result',
                        'bash_code_execution_tool_result',
                        'text_editor_code_execution_tool_result',
                        'compaction',
                    ], true),
                ));
            }
            if ($content === []) {
                continue;
            }
            $entries[] = [
                'role' => $role,
                'content' => $content,
                'system_note' => $role === 'assistant' && $message->getModel() === null,
            ];
        }
        $history = self::mergeRoleEntries($entries);
        $history = self::answeredRightAfter($history);
        $history = $this->hydratePreviewVision($history);
        // A thread opened at the voice can start with GPT, if the words of the creator were not heard: Claude wants a user first.
        if (($history[0]['role'] ?? 'user') === 'assistant') {
            array_unshift($history, ['role' => 'user', 'content' => [['type' => 'text', 'text' => '(conversation orale)']]]);
        }

        return $history;
    }

    /**
     * Attaches the real rendered PNG scene frames of the latest `draft_2d_video` tool_result
     * as multimodal Vision image blocks so Claude actually inspects its own output before asking
     * the creator to confirm. Older drafts keep only their clean JSON summary (no token bloat).
     *
     * @param list<array{role:string,content:list<array<string,mixed>>}> $history
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    private function hydratePreviewVision(array $history): array
    {
        $latestPos = null;
        foreach ($history as $i => $message) {
            if ($message['role'] !== 'user') {
                continue;
            }
            foreach ($message['content'] as $j => $block) {
                if (($block['type'] ?? '') === 'tool_result' && is_string($block['content'] ?? null) && str_contains($block['content'], '"preview_keys"')) {
                    $latestPos = [$i, $j];
                }
            }
        }
        if ($latestPos === null) {
            return $history;
        }
        foreach ($history as $i => $message) {
            if ($message['role'] !== 'user') {
                continue;
            }
            foreach ($message['content'] as $j => $block) {
                if (($block['type'] ?? '') !== 'tool_result' || !is_string($block['content'] ?? null) || !str_contains($block['content'], '"preview_keys"')) {
                    continue;
                }
                $decoded = json_decode($block['content'], true);
                if (!is_array($decoded) || !is_array($decoded['preview_keys'] ?? null)) {
                    continue;
                }
                if ([$i, $j] !== $latestPos || $this->mediaStore === null) {
                    unset($decoded['preview_keys']);
                    $history[$i]['content'][$j]['content'] = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    continue;
                }
                $history[$i]['content'][$j]['content'] = self::buildVisionParts($this->mediaStore, $decoded);
            }
        }

        return $history;
    }

    /**
     * Converts a tool result payload containing `preview_keys` into multimodal Vision blocks
     * (individual JPEG frames up to 6, or labeled aspect-preserving contact sheets up to 24).
     * Shared identically between Creator Chat (`ConversationTurns`) and `AgentRuntime`.
     *
     * @param array<string,mixed> $decoded
     * @return string|list<array<string,mixed>>
     */
    public static function buildVisionParts(MediaStore $store, array $decoded): string|array
    {
        $keys = is_array($decoded['preview_keys'] ?? null) ? $decoded['preview_keys'] : [];
        unset($decoded['preview_keys']);
        $cleanJson = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($keys === []) {
            return $cleanJson;
        }
        $parts = [['type' => 'text', 'text' => $cleanJson]];
        $frames = [];
        foreach (array_slice($keys, 0, 24) as $frame) {
            if (!is_array($frame) || !is_string($frame['key'] ?? null)) {
                continue;
            }
            $raw = $store->read($frame['key']);
            if ($raw === '') {
                continue;
            }
            $frames[] = ['scene' => (int) ($frame['scene'] ?? (count($frames) + 1)), 'raw' => $raw];
        }
        if (count($frames) <= 6) {
            foreach ($frames as $frame) {
                [$imgBytes, $mime] = self::optimizeVisionFrame($frame['raw']);
                if ($imgBytes === null) {
                    continue;
                }
                $parts[] = ['type' => 'text', 'text' => "Capture réelle rendue — Instant/Scène {$frame['scene']} :"];
                $parts[] = ['type' => 'image', 'source' => [
                    'type' => 'base64',
                    'media_type' => $mime,
                    'data' => base64_encode($imgBytes),
                ]];
            }
        } else {
            $perSheet = count($frames) > 16 ? 12 : 4;
            foreach (array_chunk($frames, $perSheet) as $chunk) {
                [$sheetBytes, $mime] = self::buildContactSheet($chunk);
                if ($sheetBytes === null) {
                    continue;
                }
                $first = $chunk[0]['scene'];
                $last = $chunk[array_key_last($chunk)]['scene'];
                $parts[] = ['type' => 'text', 'text' => "Planche contact réelle (instants #{$first} à #{$last}, gauche→droite, haut→bas) :"];
                $parts[] = ['type' => 'image', 'source' => [
                    'type' => 'base64',
                    'media_type' => $mime,
                    'data' => base64_encode($sheetBytes),
                ]];
            }
        }

        return count($parts) > 1 ? $parts : $cleanJson;
    }

    /** @return array{0:?string,1:string} */
    private static function optimizeVisionFrame(string $pngBytes): array
    {
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $src = @imagecreatefromstring($pngBytes);
            if ($src instanceof \GdImage) {
                $w = imagesx($src);
                $h = imagesy($src);
                $targetW = min(960, max(1, $w));
                $targetH = max(1, (int) round($h * ($targetW / max(1, $w))));
                $dst = imagecreatetruecolor($targetW, $targetH);
                if ($dst instanceof \GdImage) {
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
                    ob_start();
                    imagejpeg($dst, null, 82);
                    $jpeg = (string) ob_get_clean();
                    imagedestroy($dst);
                    imagedestroy($src);
                    if ($jpeg !== '') {
                        return [$jpeg, 'image/jpeg'];
                    }
                } else {
                    imagedestroy($src);
                }
            }
        }
        if (strlen($pngBytes) <= 4 * 1024 * 1024) {
            return [$pngBytes, 'image/png'];
        }

        return [null, 'image/png'];
    }

    /**
     * Arranges rendered frames into an aspect-ratio-preserving labeled JPEG contact sheet
     * (2x2 for up to 4 frames, 4x3 for up to 12 frames -> supports up to 24 beat + transition
     * frames across 2 crisp Vision images without distorting 1:1 or 9:16 compositions).
     *
     * @param list<array{scene:int,raw:string}> $chunk
     * @return array{0:?string,1:string}
     */
    public static function buildContactSheet(array $chunk): array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return self::optimizeVisionFrame($chunk[0]['raw']);
        }
        $count = min(12, count($chunk));
        if ($count === 0) {
            return [null, 'image/jpeg'];
        }
        // Detect natural frame aspect ratio from the first readable frame (never squash 1:1 or 9:16 into 16:9!)
        $srcW = 1920;
        $srcH = 1080;
        foreach (array_slice($chunk, 0, $count) as $item) {
            $probe = @imagecreatefromstring($item['raw']);
            if ($probe instanceof \GdImage) {
                $srcW = max(1, imagesx($probe));
                $srcH = max(1, imagesy($probe));
                break;
            }
        }
        $cols = $count > 4 ? 4 : 2;
        $rows = (int) ceil($count / $cols);
        $maxCellW = $cols === 4 ? 400 : 600;
        $maxCellH = $cols === 4 ? 400 : 600;
        $scale = min($maxCellW / $srcW, $maxCellH / $srcH);
        $cellW = max(120, (int) round($srcW * $scale));
        $cellH = max(120, (int) round($srcH * $scale));
        $pad = 4;

        $sheetW = $cols * $cellW + ($cols + 1) * $pad;
        $sheetH = $rows * $cellH + ($rows + 1) * $pad;
        $sheet = imagecreatetruecolor($sheetW, $sheetH);
        if (!$sheet instanceof \GdImage) {
            return self::optimizeVisionFrame($chunk[0]['raw']);
        }
        $bg = imagecolorallocate($sheet, 18, 20, 24);
        $badgeBg = imagecolorallocatealpha($sheet, 0, 0, 0, 38);
        $white = imagecolorallocate($sheet, 255, 255, 255);
        imagefilledrectangle($sheet, 0, 0, $sheetW, $sheetH, $bg);

        foreach (array_slice($chunk, 0, $count) as $idx => $item) {
            $src = @imagecreatefromstring($item['raw']);
            if (!$src instanceof \GdImage) {
                continue;
            }
            $dx = $pad + ($idx % $cols) * ($cellW + $pad);
            $dy = $pad + intdiv($idx, $cols) * ($cellH + $pad);
            imagecopyresampled($sheet, $src, $dx, $dy, 0, 0, $cellW, $cellH, imagesx($src), imagesy($src));
            $label = '#' . $item['scene'];
            $bw = 16 + strlen($label) * 9;
            imagefilledrectangle($sheet, $dx + 6, $dy + 6, $dx + 6 + $bw, $dy + 28, $badgeBg);
            imagestring($sheet, 4, $dx + 12, $dy + 9, $label, $white);
        }
        ob_start();
        imagejpeg($sheet, null, 85);
        $jpeg = (string) ob_get_clean();

        return $jpeg !== '' ? [$jpeg, 'image/jpeg'] : [null, 'image/jpeg'];
    }

    /**
     * Merges consecutive same-role DB rows into alternating API turns without ever mutating
     * an assistant turn that holds signed `thinking`/`redacted_thinking` or active `tool_use`
     * blocks when a background platform `note()` (e.g. "La vidéo est prête") arrives mid-turn.
     *
     * @param list<array{role:string,content:list<array<string,mixed>>,system_note?:bool}> $entries
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    public static function mergeRoleEntries(array $entries): array
    {
        $history = [];
        $deferredNotes = [];

        foreach ($entries as $entry) {
            $role = $entry['role'];
            $content = $entry['content'];
            $isSystemNote = ($entry['system_note'] ?? false) === true;

            if ($content === []) {
                continue;
            }

            $last = array_key_last($history);
            if ($role === 'assistant' && $last !== null && $history[$last]['role'] === 'assistant') {
                $prevBlocks = $history[$last]['content'];
                $prevProtected = self::hasBlockType($prevBlocks, 'thinking', 'redacted_thinking', 'tool_use');
                if ($isSystemNote && $prevProtected) {
                    // Never append a background status note onto a signed thinking / active tool_use message:
                    // attach it cleanly to the next user message (after tool_result) so Anthropic accepts the turn.
                    $deferredNotes = [...$deferredNotes, ...self::extractNoteBlocks($content)];
                    continue;
                }
                if ($prevProtected) {
                    if (self::hasBlockType($prevBlocks, 'tool_use') && !self::hasBlockType($content, 'tool_use')) {
                        $deferredNotes = [...$deferredNotes, ...self::extractNoteBlocks($content)];
                        continue;
                    }
                    $history[$last]['content'] = [...self::stripThinkingBlocks($prevBlocks), ...self::stripThinkingBlocks($content)];
                    continue;
                }
                $history[$last]['content'] = [...$prevBlocks, ...$content];
                continue;
            }

            if ($role === 'user' && $deferredNotes !== []) {
                $content = [...$content, ...$deferredNotes];
                $deferredNotes = [];
            }

            if ($last !== null && $history[$last]['role'] === $role) {
                $history[$last]['content'] = [...$history[$last]['content'], ...$content];
                continue;
            }

            $history[] = ['role' => $role, 'content' => $content];
        }

        if ($deferredNotes !== []) {
            $last = array_key_last($history);
            if ($last !== null && $history[$last]['role'] === 'user') {
                $history[$last]['content'] = [...$history[$last]['content'], ...$deferredNotes];
            } else {
                $history[] = ['role' => 'user', 'content' => $deferredNotes];
            }
        }

        return $history;
    }

    /** @param list<array<string,mixed>> $blocks */
    private static function hasBlockType(array $blocks, string ...$types): bool
    {
        foreach ($blocks as $block) {
            if (in_array((string) ($block['type'] ?? ''), $types, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private static function stripThinkingBlocks(array $blocks): array
    {
        return array_values(array_filter(
            $blocks,
            static fn(array $block): bool => !in_array((string) ($block['type'] ?? ''), ['thinking', 'redacted_thinking'], true),
        ));
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<array{type:string,text:string}>
     */
    private static function extractNoteBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null) && trim($block['text']) !== '') {
                $out[] = ['type' => 'text', 'text' => '[Notification DemoBox] ' . trim($block['text'])];
            }
        }

        return $out;
    }

    /**
     * Claude wants each tool_use answered first thing in the next message. At
     * the voice, words are written while a card waits for its click, so a
     * result can land after them: it moves back right after its call.
     *
     * @param list<array{role:string,content:list<array<string,mixed>>}> $history
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    public static function answeredRightAfter(array $history): array
    {
        $calledAt = [];
        foreach ($history as $i => $message) {
            foreach ($message['content'] as $block) {
                if ($message['role'] === 'assistant' && ($block['type'] ?? '') === 'tool_use') {
                    $calledAt[(string) ($block['id'] ?? '')] = $i;
                }
            }
        }
        $moved = [];
        foreach ($history as $i => $message) {
            $kept = [];
            foreach ($message['content'] as $block) {
                $at = $calledAt[(string) ($block['tool_use_id'] ?? '')] ?? null;
                if (($block['type'] ?? '') === 'tool_result' && $at !== null && $at + 1 !== $i && isset($history[$at + 1])) {
                    $moved[$at + 1][] = $block;
                    continue;
                }
                $kept[] = $block;
            }
            $history[$i]['content'] = $kept;
        }
        $repaired = [];
        foreach ($history as $i => $message) {
            $content = [...$moved[$i] ?? [], ...$message['content']];
            if ($content === []) {
                continue;
            }
            $last = array_key_last($repaired);
            if ($last !== null && $repaired[$last]['role'] === $message['role']) {
                $repaired[$last]['content'] = [...$repaired[$last]['content'], ...$content];
                continue;
            }
            $repaired[] = ['role' => $message['role'], 'content' => $content];
        }

        // The results first, then the words said meanwhile.
        foreach ($repaired as $i => $message) {
            $results = $others = [];
            foreach ($message['content'] as $block) {
                if (($block['type'] ?? '') === 'tool_result') {
                    $results[] = $block;
                } else {
                    $others[] = $block;
                }
            }
            $repaired[$i]['content'] = [...$results, ...$others];
        }

        return $repaired;
    }

    /** Runs the tools of an answer. True if one waits for a click. */
    private function tools(ConversationEntity $conversation, UserEntity $user, ConversationMessageEntity $message): bool
    {
        $waiting = false;
        $messageId = (string) $message->getId();
        foreach ($message->getContent() as $block) {
            if (($block['type'] ?? '') !== 'tool_use') {
                continue;
            }
            $name = (string) ($block['name'] ?? '');
            $input = is_array($block['input'] ?? null) ? $block['input'] : [];
            $call = new ConversationToolCallEntity(
                $message,
                (string) ($block['id'] ?? ''),
                $name,
                $input,
                $this->toolbox->needsConfirmation($name, $conversation, $input),
            );
            $this->em->persist($call);
            if ($call->isPending() && ($issue = $this->toolbox->publicationIssue($name, $conversation, $input)) !== null) {
                $call->complete(['error' => $issue, 'shown' => $issue], true);
                $this->em->flush();
                $this->events->append($conversation, 'tool-result', $this->callView($call));
                continue;
            }
            if ($call->isPending()) {
                $waiting = true;
                $this->em->flush();
                $this->events->append($conversation, 'confirmation', $this->callView($call));
                continue;
            }
            if ($name === 'update_progress') {
                [$result, $failed] = $this->toolbox->call($name, $conversation, $user, $input);
                $call->complete($result, $failed);
                $this->em->flush();
                $sanitized = UpdateProgressTool::sanitize($input);
                if ($sanitized !== []) {
                    $this->events->append($conversation, 'progress', ['message_id' => $messageId] + $sanitized);
                }
                continue;
            }
            $this->events->append($conversation, 'progress', [
                'message_id' => $messageId,
                'focus' => self::autoFocus($name, $input),
            ]);
            $this->events->append($conversation, 'tool-call', ['tool_use_id' => $call->getToolUseId(), 'name' => $name, 'input' => $input]);
            [$result, $failed] = $this->toolbox->call($name, $conversation, $user, $input);
            $call->complete($result, $failed);
            $this->audit($call, $user);
            $this->em->flush();
            $this->events->append($conversation, 'tool-result', $this->callView($call));
        }

        return $waiting;
    }

    /**
     * Derives a concise, jargon-free French live status phrase for the Antigravity-style focus bar.
     *
     * @param array<string,mixed> $input
     */
    private static function autoFocus(string $toolName, array $input): string
    {
        $clips = count(is_array($input['clips'] ?? null) ? $input['clips'] : [1]);
        $images = count(is_array($input['images'] ?? null) ? $input['images'] : [1]);
        $clipsPlural = $clips > 1 ? 's' : '';
        $imagesPlural = $images > 1 ? 's' : '';

        return match ($toolName) {
            'web_search' => 'Recherche d\'informations sur le web…',
            'web_fetch' => 'Lecture d\'une page web…',
            'code_execution', 'bash_code_execution' => 'Calcul et analyse de données…',
            'text_editor_code_execution' => 'Édition de fichier dans l\'environnement de calcul…',
            'memory' => match ((string) ($input['command'] ?? '')) {
                'create', 'str_replace', 'insert' => 'Enregistrement dans la mémoire de l\'entreprise…',
                default => 'Consultation de la mémoire de l\'entreprise…',
            },
            'search_knowledge_base' => 'Recherche dans la base de connaissances de l\'entreprise…',
            'use_knowledge_asset' => match ((string) ($input['action'] ?? '')) {
                'import_to_video' => 'Importation des assets de l\'entreprise dans la création…',
                'read' => 'Lecture d\'un document de la base de connaissances…',
                default => 'Consultation des assets de l\'entreprise…',
            },
            'generate_scene_videos' => sprintf(
                'Génération de %d plan%s vidéo réaliste%s…',
                max(1, $clips),
                $clipsPlural,
                $clipsPlural,
            ),
            'generate_scene_images' => sprintf(
                'Création de %d visuel%s haute qualité…',
                max(1, $images),
                $imagesPlural,
            ),
            'draft_2d_scene' => isset($input['scene_number'])
                ? 'Réalisation de la scène ' . (int) $input['scene_number'] . '…'
                : 'Réalisation d\'une scène animée…',
            'draft_2d_video' => 'Préparation de l\'animation vidéo…',
            'draft_roleplay_from_sop' => 'Préparation de la mise en situation orale depuis la procédure…',
            'draft_webinar' => 'Préparation du conducteur et du tunnel webinaire…',
            'prepare_voiceover' => 'Enregistrement de la voix off…',
            'generate_music' => 'Composition de la bande-son originale…',
            'fetch_stock_media' => 'Sélection de photos réelles…',
            'ask_questions' => 'Préparation de quelques questions…',
            'search_style_references' => 'Exploration de directions artistiques…',
            'capture_product_visual' => match ((string) ($input['mode'] ?? '')) {
                'web_clip' => 'Capture vidéo en direct du produit…',
                'desktop_guide' => 'Recherche des captures produit disponibles…',
                default => 'Capture haute netteté de l\'écran produit…',
            },
            'import_media_to_project' => 'Importation de médias réels dans le projet vidéo…',
            'inspect_recorded_video' => 'Inspection visuelle de la vidéo enregistrée…',
            'watch_video' => ($input['mode'] ?? '') === 'qa'
                ? 'Contrôle qualité vidéo et audio en cours…'
                : 'Lancement du moteur de visionnage vidéo…',
            'import_video_url' => 'Importation de la vidéo depuis le lien…',
            'chrome_browser' => 'Pilotage de votre Chrome (groupe DemoBox)…',
            'edit_video' => 'Retouche de la vidéo et des effets visuels…',
            'retouch_in_openscreen' => 'Envoi des retouches au poste de montage…',
            'create_training_request' => 'Création de la demande de tutoriel…',
            'get_job_status' => 'Vérification de l\'avancement…',
            'update_scenario' => 'Mise à jour du scénario…',
            'start_rehearsal' => 'Lancement de la répétition…',
            'write_document' => 'Rédaction du document…',
            'read_document' => 'Lecture du document…',
            'edit_presentation' => 'Travail sur les diapositives…',
            'find_tutorials' => 'Recherche dans la bibliothèque de tutoriels…',
            'read_course' => 'Lecture de la formation…',
            'manage_course_lessons' => 'Mise à jour du programme de formation…',
            'write_quiz' => 'Création du quiz…',
            'who_is_late' => 'Vérification du suivi des apprenants…',
            'get_value_report' => 'Calcul du tableau de bord Valeur & conformité…',
            'open_questions', 'list_learner_questions' => 'Lecture des questions des apprenants…',
            'list_app_endpoints' => 'Vérification des actions disponibles dans l\'application…',
            'navigate_app' => 'Ouverture de la page demandée…',
            'call_app_api' => is_string($input['summary'] ?? null) && trim($input['summary']) !== ''
                ? mb_substr(trim($input['summary']), 0, 90)
                : ((strtoupper((string) ($input['method'] ?? 'GET')) === 'GET')
                    ? 'Lecture des données de l\'entreprise…'
                    : 'Mise à jour dans l\'application…'),
            default => 'Traitement en cours…',
        };
    }

    /** The results of every tool of an answer, as the next user message. */
    private function toolResults(ConversationMessageEntity $answer): void
    {
        $content = array_map($this->resultBlock(...), $this->callsOf($answer));
        if ($answer->getStatus() === MessageStatus::WAITING) {
            $answer->markStatus(MessageStatus::COMPLETE);
        }
        $this->message($answer->getConversation(), MessageRole::USER, $content);
    }

    /** @return array<string,mixed> */
    private function resultBlock(ConversationToolCallEntity $call): array
    {
        $res = $call->getResult() ?? [];
        $content = $call->getName() === 'memory' && is_string($res['output'] ?? null)
            ? $res['output']
            : json_encode($res, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return [
            'type' => 'tool_result',
            'tool_use_id' => $call->getToolUseId(),
            'content' => $content,
            'is_error' => $call->getStatus() !== ToolCallStatus::DONE,
        ];
    }

    /**
     * What was said in the voice mode, as a text message of the thread:
     * Claude reads it back when the creator writes again. The tokens of an
     * answer are the ones the browser read in `response.completed` of the brain.
     */
    public function spoken(ConversationEntity $conversation, MessageRole $role, string $text, string $model, int $inputTokens = 0, int $outputTokens = 0): ConversationMessageEntity
    {
        $content = [['type' => 'text', 'text' => $text]];
        $message = $this->message($conversation, $role, $content);
        if ($role === MessageRole::ASSISTANT) {
            $message->finish($content, MessageStatus::COMPLETE, $model, $inputTokens, $outputTokens);
        } else {
            $conversation->nameAfter($text);
        }
        $conversation->touch();
        $this->em->flush();
        $this->events->append($conversation, $role === MessageRole::USER ? 'user-message' : 'message', $role === MessageRole::USER
            ? ['message_id' => (string) $message->getId(), 'text' => $text, 'files' => []]
            : ['message_id' => (string) $message->getId(), 'text' => $text]);

        return $message;
    }

    /**
     * Finds an existing spoken tool call by its call_id inside this thread (idempotency on network retry).
     */
    public function findSpokenCall(ConversationEntity $conversation, string $callId): ?ConversationToolCallEntity
    {
        return $this->em->getRepository(ConversationToolCallEntity::class)->findOneBy([
            'conversation' => $conversation,
            'toolUseId' => $callId,
        ]);
    }

    /**
     * A tool GPT called at the voice, kept as Claude would have called it: a
     * `tool_use`, then its `tool_result` at once, so the history stays valid.
     *
     * Crucially, long executable tools (video/image/audio generation, 2D drafting)
     * run OUTSIDE the conversation DB lock so live speech transcripts continue
     * saving with zero HTTP 409 conflicts, and `[tool_use, tool_result]` are then
     * committed atomically back-to-back so no spoken message can ever wedge between them.
     *
     * @param array<string,mixed> $input
     */
    public function spokenTool(
        ConversationEntity $conversation,
        UserEntity $user,
        string $callId,
        string $name,
        array $input,
        string $model,
        int $inputTokens = 0,
        int $outputTokens = 0,
    ): ConversationToolCallEntity {
        $db = $this->em->getConnection();
        $callLock = 'spoken_tool:' . sha1((string) $conversation->getId() . "\0" . $callId);
        $gotCallLock = (int) $db->fetchOne('SELECT GET_LOCK(?, 10)', [$callLock]) === 1;
        try {
            $existing = $this->findSpokenCall($conversation, $callId);
            if ($existing instanceof ConversationToolCallEntity) {
                return $existing;
            }

            $needsConfirmation = $this->toolbox->needsConfirmation($name, $conversation, $input);

            if ($needsConfirmation) {
                $locked = $this->claimWithRetry($conversation, 25, 150);
                if (!$locked) {
                    throw new RuntimeException('Une autre opération est en cours dans cette conversation.');
                }
                try {
                    $message = $this->message($conversation, MessageRole::ASSISTANT, []);
                    $message->finish([['type' => 'tool_use', 'id' => $callId, 'name' => $name, 'input' => $input]], MessageStatus::COMPLETE, $model, $inputTokens, $outputTokens);
                    $call = new ConversationToolCallEntity($message, $callId, $name, $input, true);
                    $this->em->persist($call);
                    $this->message($conversation, MessageRole::USER, [[
                        'type' => 'tool_result',
                        'tool_use_id' => $callId,
                        'content' => json_encode(self::WAITING_FOR_CLICK, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'is_error' => false,
                    ]]);
                    $conversation->touch();
                    $this->em->flush();
                } finally {
                    $this->release($conversation);
                }
                $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId(), 'text' => '']);
                $this->events->append($conversation, 'confirmation', $this->callView($call));

                return $call;
            }

            // Run the tool WITHOUT holding turn_started_at so live voice transcripts keep flowing smoothly.
            $this->events->append($conversation, 'tool-call', ['tool_use_id' => $callId, 'name' => $name, 'input' => $input]);
            [$result, $failed] = $this->toolbox->call($name, $conversation, $user, $input);

            // Atomically persist [tool_use, tool_result] back-to-back under a brief lock.
            $locked = $this->claimWithRetry($conversation, 25, 150);
            if (!$locked) {
                throw new RuntimeException('Une autre opération est en cours dans cette conversation.');
            }
            try {
                $message = $this->message($conversation, MessageRole::ASSISTANT, []);
                $message->finish([['type' => 'tool_use', 'id' => $callId, 'name' => $name, 'input' => $input]], MessageStatus::COMPLETE, $model, $inputTokens, $outputTokens);
                $call = new ConversationToolCallEntity($message, $callId, $name, $input, false);
                $call->complete($result, $failed);
                $this->em->persist($call);
                $this->audit($call, $user);
                $this->message($conversation, MessageRole::USER, [$this->resultBlock($call)]);
                $conversation->touch();
                $this->em->flush();
            } finally {
                $this->release($conversation);
            }

            $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId(), 'text' => '']);
            $this->events->append($conversation, 'tool-result', $this->callView($call));

            return $call;
        } finally {
            if ($gotCallLock) {
                $db->executeStatement('SELECT RELEASE_LOCK(?)', [$callLock]);
            }
        }
    }

    /** The click on a card called at the voice: its real result replaces « waiting for the click ». */
    private function answerSpoken(ConversationToolCallEntity $call): void
    {
        foreach ($this->messages($call->getConversation()) as $message) {
            if ($message->isToolResults() && in_array($call->getToolUseId(), array_column($message->getContent(), 'tool_use_id'), true)) {
                $message->rewrite([$this->resultBlock($call)]);
            }
        }
    }

    /**
     * After the first turn of a thread, a title of a few words, by the fast model. Best effort.
     * Counted by what the creator said, not by the answers: a first turn that calls a tool
     * answers twice, and kept its first words as title (essai du 11/11).
     */
    private function entitleAfterFirstAnswer(ConversationEntity $conversation): void
    {
        $said = array_values(array_filter(
            $this->messages($conversation),
            static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::USER && !$m->isToolResults(),
        ));
        if (count($said) !== 1) {
            return;
        }
        $first = $said[0];
        $words = implode(' ', array_column(array_filter($first->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'text'), 'text'));
        // Without an answer, the first words stay the title.
        $title = $this->titles->of($words);
        if ($title !== null && $conversation->entitle($title)) {
            $this->em->flush();
            $this->events->append($conversation, 'title', ['title' => $conversation->getTitle()]);
        }
    }

    private function finish(ConversationEntity $conversation, string $status): void
    {
        $conversation->touch();
        $this->em->flush();
        $this->events->append($conversation, 'finish', ['status' => $status]);
    }

    /**
     * A message the platform writes in the thread when the agent finishes,
     * without asking Claude: nothing is billed. Claude reads it with the
     * rest of the thread on the next turn.
     */
    public function note(ConversationEntity $conversation, string $text): ConversationMessageEntity
    {
        $message = $this->message($conversation, MessageRole::ASSISTANT, [['type' => 'text', 'text' => $text]]);
        $conversation->touch();
        $this->em->flush();
        $this->events->append($conversation, 'note', ['message_id' => (string) $message->getId(), 'text' => $text]);

        return $message;
    }

    /**
     * Queues a server-generated autonomous proposal (e.g. PostProductionDirector's
     * `mount_video` card after desktop capture) with a pending Criterion 14 confirmation
     * button. The creator sees the explanation + live annotated preview card and decides
     * with 1 click (or ignores it by typing in the thread).
     *
     * @param array<string,mixed> $input
     */
    public function queueProposedToolCall(
        ConversationEntity $conversation,
        string $text,
        string $toolName,
        array $input,
        string $model,
    ): ConversationToolCallEntity {
        $toolUseId = 'auto_' . bin2hex(random_bytes(10));
        $blocks = [];
        if (trim($text) !== '') {
            $blocks[] = ['type' => 'text', 'text' => trim($text)];
        }
        $blocks[] = [
            'type' => 'tool_use',
            'id' => $toolUseId,
            'name' => $toolName,
            'input' => $input === [] ? new \stdClass() : $input,
        ];

        $message = $this->message($conversation, MessageRole::ASSISTANT, $blocks, MessageStatus::WAITING);
        $message->finish($blocks, MessageStatus::WAITING, $model, 0, 0);

        $call = new ConversationToolCallEntity($message, $toolUseId, $toolName, $input, true);
        $this->em->persist($call);
        $conversation->touch();
        $this->em->flush();

        // A note is rendered as plain status text and cannot host a confirmation card.
        $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId(), 'text' => trim($text)]);
        $this->events->append($conversation, 'confirmation', $this->callView($call));

        return $call;
    }

    /** @param list<array<string,mixed>> $content */
    private function message(
        ConversationEntity $conversation,
        MessageRole $role,
        array $content,
        MessageStatus $status = MessageStatus::COMPLETE,
    ): ConversationMessageEntity {
        $position = (int) $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(MAX(position), 0) FROM conversation_message WHERE conversation_id = ?',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        // Messages persisted in this unit of work and not flushed yet.
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof ConversationMessageEntity && $entity->getConversation() === $conversation) {
                $position = max($position, $entity->getPosition());
            }
        }
        $message = new ConversationMessageEntity($conversation, $position + 1, $role, $content, $status);
        $this->em->persist($message);

        return $message;
    }

    /** @return list<ConversationMessageEntity> */
    public function messages(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationMessageEntity::class)
            ->findBy(['conversation' => $conversation], ['position' => 'ASC']);
    }

    /** @return list<ConversationAttachmentEntity> */
    public function filesOf(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationAttachmentEntity::class)
            ->findBy(['conversation' => $conversation], ['createdAt' => 'ASC']);
    }

    /** @return array<string,mixed> */
    public static function fileView(ConversationAttachmentEntity $file): array
    {
        return [
            'id' => (string) $file->getId(),
            'name' => $file->getName(),
            'kind' => $file->getKind(),
            'media_type' => $file->getMediaType(),
            'size' => $file->getSize(),
            'url' => sprintf(
                '/api/workspaces/%s/conversations/%s/files/%s',
                $file->getWorkspace()->getId(),
                $file->getConversation()->getId(),
                $file->getId(),
            ),
        ];
    }

    /** @return list<ConversationToolCallEntity> */
    public function pendingCalls(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationToolCallEntity::class)
            ->findBy(['conversation' => $conversation, 'status' => ToolCallStatus::PENDING]);
    }

    /** @return list<ConversationToolCallEntity> In the order of the tool_use blocks. */
    private function callsOf(ConversationMessageEntity $answer): array
    {
        $calls = $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['message' => $answer]);
        $order = array_flip(array_column(array_filter($answer->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'tool_use'), 'id'));
        usort($calls, static fn($a, $b): int => ($order[$a->getToolUseId()] ?? 0) <=> ($order[$b->getToolUseId()] ?? 0));

        return $calls;
    }

    /** @return array<string,mixed> */
    public function callView(ConversationToolCallEntity $call): array
    {
        $view = [
            'message_id' => (string) $call->getMessage()->getId(),
            'tool_call_id' => (string) $call->getId(),
            'tool_use_id' => $call->getToolUseId(),
            'name' => $call->getName(),
            'input' => $call->getInput(),
            'status' => $call->getStatus()->value,
            'result' => $call->getResult(),
            // A card: it waits for a click, or was clicked.
            'confirm' => $call->isPending() || $call->getDecidedAt() !== null,
        ];
        if ($call->getName() === 'call_app_api') {
            $view['api_action'] = AppApiPolicy::describeFromInput($call->getConversation(), $call->getInput());
        }
        if ($call->getName() === 'use_connected_tool') {
            // The names a person reads: « Gmail », « Envoyer un e-mail », never the slugs.
            $input = $call->getInput();
            $toolkit = is_string($input['toolkit'] ?? null) ? strtolower(trim($input['toolkit'])) : '';
            $view['connected_action'] = [
                'app' => ComposioConnector::TOOLKITS[$toolkit]['name'] ?? ucfirst(str_replace(['_', '-'], ' ', $toolkit)),
                'label' => ComposioToolCurator::frenchLabel(is_string($input['tool'] ?? null) ? $input['tool'] : '', '', $toolkit),
            ];
        }
        if ($call->isPending() && $this->creditEstimator !== null) {
            $estimateInput = $this->enrichToolEstimateInput($call->getConversation(), $call->getName(), $call->getInput());
            $estimate = $this->creditEstimator->forToolCall(
                $call->getConversation()->getWorkspace(),
                $call->getName(),
                $estimateInput,
            );
            if ($estimate !== null) {
                $view['credit_estimate'] = $estimate;
            }
        }

        return $view;
    }

    private function audit(ConversationToolCallEntity $call, UserEntity $user): void
    {
        $meta = ['tool' => $call->getName(), 'confirmed' => $call->getDecidedAt() !== null];
        if ($call->getName() === 'call_app_api') {
            $desc = AppApiPolicy::describeFromInput($call->getConversation(), $call->getInput());
            $meta['method'] = $desc['method'];
            $meta['path'] = $desc['path'];
            $meta['category'] = $desc['category'];
        }
        $this->audit->recordBestEffort(
            'conversation.tool',
            $call->getStatus() === ToolCallStatus::DONE ? 'success' : ($call->getStatus() === ToolCallStatus::CANCELLED ? 'denied' : 'failure'),
            'user',
            (string) $user->getId(),
            'conversation_tool_call',
            (string) $call->getId(),
            (string) $call->getConversation()->getWorkspace()->getId(),
            $meta,
        );
    }

    /**
     * The model of the thread if the plan still offers it, else the platform primary role
     * via `LlmGateway`, else the first model the plan offers.
     */
    private function model(ConversationEntity $conversation): AiModelEntity
    {
        $workspace = $conversation->getWorkspace();
        if ($this->llm !== null) {
            return $this->llm->resolveModel(
                $workspace,
                LlmGateway::ROLE_PRIMARY,
                trim((string) $conversation->getModel()) !== '' ? (string) $conversation->getModel() : null,
                enforcePlan: true,
            );
        }
        $default = trim((string) $this->model) !== '' ? (string) $this->model : self::DEFAULT_MODEL;
        foreach ([(string) $conversation->getModel(), $default] as $key) {
            if ($key !== '' && ($model = $this->models->forConversation($workspace, $key)) !== null) {
                return $model;
            }
        }
        foreach ($this->models->offeredTo($workspace, 'llm') as $model) {
            if ($model->canConverse()) {
                return $model;
            }
        }

        throw new RuntimeException("Aucun modèle n'est proposé à votre forfait.");
    }

    /** Generous output budget so Opus/Sonnet adaptive thinking + code/HTML compositions never truncate prematurely. */
    public static function maxTokensFor(AiModelEntity $model): int
    {
        if ($model->getProvider() === 'openrouter') {
            return 16000;
        }
        if (preg_match('/claude-(opus|sonnet)-(4|5)/i', $model->getModelKey()) === 1) {
            return 64000;
        }

        return 32000;
    }

    /** The effort chosen, if the model offers it, else its default. */
    private function effort(ConversationEntity $conversation, AiModelEntity $model): ?string
    {
        $efforts = $model->getEfforts();
        if (in_array($conversation->getEffort(), $efforts, true)) {
            return $conversation->getEffort();
        }

        return in_array($model->getDefaultEffort(), $efforts, true) ? $model->getDefaultEffort() : null;
    }

    /** What the creator reads: our own messages, never a trace. */
    private function readable(Throwable $e): string
    {
        if ($e instanceof InsufficientCreditsException) {
            return $e->member ? 'Votre plafond de crédits de ces 30 jours est atteint.' : 'Le crédit de l’entreprise est épuisé.';
        }

        return $e instanceof RuntimeException ? \Shared\Domain\ProviderNames::hide($e->getMessage()) : 'Une erreur est survenue pendant la réponse.';
    }

    /**
     * The day, which Claude does not know (test du palier 4 : « avant le 20/11 » became 2025): a date written
     * without its year is the next one to come.
     */
    public static function today(?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();

        return "\n\n# Aujourd'hui\n\nNous sommes le " . $now->format('d/m/Y') . ' (' . $now->format('Y-m-d') . ').'
            . ' Une date donnée sans année est la prochaine à venir : jamais une date passée.';
    }

    /**
     * Enriches C19 pre-estimation input with thread execution_target (`cloud` vs `workstation`)
     * so `start_recording` estimates include `browser:cloud_capture:minute` when targeting cloud.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function enrichToolEstimateInput(ConversationEntity $conversation, string $toolName, array $input): array
    {
        if ($toolName === 'start_recording' && !isset($input['execution_target'])) {
            $target = $conversation->getTrainingRequest()?->getExecutionTarget()
                ?? $conversation->getExecutionTarget();
            $input['execution_target'] = $target;
        }

        return $input;
    }

    private static function creationModeNote(?string $mode, string $executionTarget = 'workstation'): string
    {
        $cloudHint = $executionTarget === 'cloud'
            ? "\n\n# Cible d'exécution choisie : Navigateur cloud (sans installation)\n\nLe créateur souhaite filmer une application web dans le navigateur cloud isolé. Passe `execution_target=\"cloud\"` dans `create_training_request` (avec `software=\"web\"` et l'URL cible) et dans `start_recording`. Si aucune session web cloud active n'est connectée pour ce domaine, guide le créateur vers Postes › Sessions web cloud pour se connecter en 1 clic sans installer d'application sur son PC."
            : '';

        return match ($mode) {
            'tutorial' => "\n\n# Point de départ choisi : Tuto logiciel (orchestration libre)\n\nLe créateur démarre avec l'objectif d'un tuto logiciel (`create_training_request`, scénario, répétition, enregistrement). Tu restes libre de combiner toutes les capacités utiles de la plateforme : inspecter la vidéo enregistrée (`inspect_recorded_video`) pour y ajouter des effets pédagogiques (flèches, encarts, zooms, flous, ondes de clic, SFX) via `edit_video` → `mount_video`, consulter la base de connaissances/SOP (`search_knowledge_base`), ou intégrer le tuto dans une formation." . $cloudHint,
            'capsule' => "\n\n# Point de départ choisi : Film (orchestration libre)\n\nLe créateur démarre sur un film : une vidéo animée qui ne filme pas un logiciel, faite par l'atelier de films (`make_film`), scénario d'abord, puis fabrication à son clic. Si montrer le vrai produit renforce le film, réunis d'abord de vrais écrans ou clips (`capture_product_visual`), des tutos déjà tournés, des pièces jointes ou les logos et visuels de l'entreprise (`import_media_to_project`, `use_knowledge_asset`), des photos (`fetch_stock_media`) ou des visuels et plans générés (`generate_scene_images`, `generate_scene_videos`) : l'atelier les reçoit tous et les incruste dans le film.",
            'webinar' => "\n\n# Point de départ choisi : Agent Live / Webinaire (orchestration libre)\n\nLe créateur démarre sur un Agent Live ou Webinaire (`draft_webinar` : titre, promesse, conducteur, consignes et page /w/slug, puis `navigate_app(page=\"webinars\", item_id=...)`). Appuie-toi librement sur la base de connaissances/SOP (`search_knowledge_base`), les tutos existants (`find_tutorials`), les retours des sessions précédentes (`synthesize_webinar_insights`) ou une capture produit live (`capture_product_visual`) pour enrichir la démo.",
            'course' => "\n\n# Point de départ choisi : Formation complète E-Learning (orchestration libre)\n\nLe créateur veut bâtir ou compléter une formation E-Learning entière : commence par `find_tutorials` (tutos/vidéos prêts, Agents Live/Onboarding, formations existantes), `search_knowledge_base` (SOP/docs) et si pertinent `learner_questions` / `synthesize_webinar_insights`. Propose un programme structuré mélangeant vidéos prêtes (`tutorial`), fiches écrites (`text`), quiz (`quiz`), Agents Live/Onboarding (`webinar`) et emplacements « à produire » (`planned` avec `brief`), puis crée le brouillon avec `build_course` (ou mets à jour via `manage_course_lessons`). Si le créateur arrive depuis une leçon « à produire » ciblée (`course_id` + `lesson_id`), produis le contenu (tuto filmé, vidéo 2D avec vraies captures produit, ou fiche) puis remplis directement cette leçon avec `manage_course_lessons(action=\"fill_lesson\")`.",
            default => $cloudHint,
        };
    }
}
