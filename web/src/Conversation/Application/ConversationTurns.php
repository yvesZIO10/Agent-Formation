<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\MediaPlayback;
use Agent\Infrastructure\ClaudeRelay;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentRuntime;
use Ai\Application\AgentLimits;
use Ai\Application\AiModels;
use Ai\Application\LlmGateway;
use Ai\Domain\Entities\AiModelEntity;
use Ai\Domain\Exceptions\AgentStoppedException;
use Billing\Application\Services\CreditEstimator;
use Billing\Application\Services\CreditMeter;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Closure;
use Conversation\Application\Tools\ChromeBrowserTool;
use Conversation\Application\Tools\CloudBrowserTool;
use Conversation\Application\Tools\DelegateTool;
use Conversation\Application\Tools\LookAtFilesTool;
use Conversation\Application\Tools\OpenInSandboxTool;
use Conversation\Application\Tools\ReviewTool;
use Conversation\Application\Tools\UpdateProgressTool;
use Conversation\Application\Tools\UseConnectedToolTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationScheduleEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Domain\ValueObjects\WorkStatus;
use Conversation\Infrastructure\AnswerInterrupted;
use Conversation\Infrastructure\ClaudeStreamReader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Easy\Container\Attributes\Inject;
use Presentation\Resources\Api\ConversationResource;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Domain\OwnWords;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Shared\Infrastructure\Http\Exceptions\RequestInterrupted;
use Shared\Infrastructure\Http\Exceptions\ResponseTooLargeException;
use Shared\Infrastructure\Http\GuardedHttpClient;
use Shared\Infrastructure\Http\StreamedResponse;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The agent in a thread: it answers, runs the tools it calls, reads their results, and so on until it is done or a card
 * waits for the click of the creator.
 *
 * A work (ConversationWorks) is carried step by step, and each step is chosen from what the database holds, nothing
 * else: a process that dies, a server that restarts, a provider that does not answer lose nothing. The next process
 * takes the work up at the same step, and an action marked as started is never started again by itself.
 *
 * Every event is written as it comes (ConversationEvents): the agent does not know whether a tab is listening.
 */
class ConversationTurns
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    /** What Claude reads first in the result of a card the creator confirmed. */
    public const CLICKED = ['confirmed' => 'Le créateur a cliqué : c\'est fait, la carte n\'attend plus rien. Dis ce qui a été fait, au passé.'];

    /** What GPT reads, at the voice, for a call that waits for the click. */
    public const WAITING_FOR_CLICK = ['waiting' => 'La carte est affichée : rien ne part avant le clic du créateur sur son bouton. Un « oui » dit à voix haute ne vaut pas ce clic.'];

    /** The same for the agent, when the thread goes on before the click. */
    private const STILL_WAITING = ['waiting' => 'La carte est affichée et attend encore le clic du créateur : rien n\'a été exécuté. Un « oui » écrit ne vaut pas le clic. Son résultat te sera notifié ici.'];

    /** And when it goes on while the action clicked runs. */
    private const CLICK_RUNNING = ['waiting' => 'Le créateur a cliqué : l\'action est en cours. Son résultat te sera notifié ici.'];

    /** And when the creator writes while its helpers are at work. */
    private const HELPERS_WORK = ['waiting' => 'Tes aides sont encore au travail : leurs rapports te seront notifiés ici. Ne refais pas leur part. Elles lisent aussi ce que le créateur écrit.'];

    /** The cards that talk and commit to nothing: what the creator writes answers them as well as a click. With what a refusal says. */
    private const ASKS = [
        'ask_questions' => 'Le créateur a passé ces questions — avance avec tes meilleurs choix.',
        'propose_plan' => 'Le créateur n\'a pas lancé ce plan. Ne commence pas ce travail : tiens compte de ce qu\'il dit, ou attends sa prochaine demande.',
    ];

    /** A tool whose process died while it ran: it may have acted. */
    private const INTERRUPTED = ['error' => 'Interrompu pendant l\'exécution : le résultat est inconnu. Vérifie l\'état réel avant de recommencer.'];

    private const STOPPED_BEFORE = ['error' => 'Le créateur a arrêté le travail avant que cette action commence : elle n\'a pas été exécutée.'];

    /** A call an earlier work left behind when it ended badly: this one does not start old actions by surprise. */
    private const LEFT_BEHIND = ['error' => 'Le travail précédent s\'est arrêté avant d\'enregistrer cette action. Vérifie l\'état réel, puis refais l\'appel si elle est encore utile.'];

    private const UNREADABLE = ['error' => 'Les paramètres de cet appel étaient illisibles (JSON invalide) : rien n\'a été exécuté. Refais l\'appel, en plus court si besoin.'];

    private const CUT = 'Ta réponse a été coupée : elle dépasse la longueur possible en une fois. Un appel d\'outil coupé n\'a pas été exécuté. Continue où tu en étais, en plus petits morceaux.';

    private const EMPTY = 'Ta dernière réponse était vide. Continue le travail, ou dis au créateur où tu en es.';

    private const GOES_ON = 'Le créateur relance ce travail : reprends où tu en étais, sans refaire ce qui est déjà fait.';

    /** Why the agent goes no further until its creator gives a sign (limit), and what it is told then. */
    private const BUDGET_SPENT = 'Ce travail a atteint sa limite de crédits.';
    private const CREDITS_GONE = 'Il n\'y a plus de crédits pour continuer ce travail.';
    private const GOES_ROUND = 'Ce travail a déjà demandé ' . self::MAX_ROUNDS . ' étapes sans un mot du créateur.';
    private const LAST_ANSWER = ' Tu écris maintenant ta dernière réponse avant qu\'il décide de la suite. N\'appelle plus d\'outil : aucun ne s\'exécutera. Remets ce qui est déjà utilisable, et dis ce qui est fait, ce qui reste et où tu t\'arrêtes. S\'il clique sur « Continuer », tu reprendras d\'ici.';
    private const LAST_REPORT = ' Écris maintenant ton rapport. N\'appelle plus d\'outil : aucun ne s\'exécutera. Donne ce que tu as trouvé ou fait, et dis ce qui manque.';
    private const PAST_LIMIT = ['error' => 'La limite de ce travail est atteinte : cette action n\'a pas été exécutée.'];

    /** What wakes the agent when something it had started is over. What it does then is in its instructions. */
    private const JOB_OVER = 'Ce message de la plateforme vient d\'arriver, et te réveille : le créateur l\'a sous les yeux ou le lira en revenant, il n\'a rien écrit depuis.';

    /** The same, at the hour of a task the creator asked for. */
    private const TASK_DUE = "Il est l'heure d'une tâche que le créateur a fait programmer : fais-la maintenant, comme s'il venait de l'écrire. Il est peut-être absent : va au bout de ce que tu peux faire sans lui, une carte attendra son retour. La tâche :\n";

    /** The letters it reads there of what each conversation it had opened came to. */
    private const LAST_WORDS = 4000;

    /** Times in a row it is woken so without a word nor a click of the creator: each one is paid, and may start another. */
    private const MAX_REPORTS = 6;

    /** Actions the voice may chain without a word of the creator: past it, it goes round in circles on their credit. */
    private const MAX_SPOKEN = 30;
    private const TOO_MANY = self::MAX_SPOKEN . ' actions de suite sans un mot du créateur : arrête-toi, dis-lui où tu en es et demande-lui comment continuer.';

    /** Kept by the provider for an hour, read at a tenth of the price or less. */
    private const KEPT_AN_HOUR = ['type' => 'ephemeral', 'ttl' => '1h'];

    /** What the summary of a long thread also says: its start is not lost. */
    private const STILL_THERE = "\nLes échanges d'origine restent lisibles avec l'outil search_conversations : dis-le à la fin du résumé.";

    /** The most a thread weighs for a model that does not sum it up itself: half its window, as long as the first provider keeps at most, in characters. */
    private const HEAVY = [0.5, 140_000, 3];

    /** Answers since the creator last wrote: past it, the agent goes round in circles. */
    private const MAX_ROUNDS = 200;

    /** What woke it is the creator (tell): they relaunched the work, or it is the hour they chose for a task. */
    private const SIGNS = ['creator', 'schedule', self::ALOUD];

    /** What woke it is what the creator asked at the voice (askAloud), whose words are in the note above. */
    private const ALOUD = 'voice';
    private const HANDED_OVER = 'Le créateur est en appel avec l\'assistant vocal de ce fil, qui te confie la demande ci-dessus : l\'agent dont il parle, c\'est toi. Mène-la jusqu\'au bout avec tes outils : ce que tu écriras s\'affichera ici, et l\'assistant vocal lui en dira l\'essentiel. Elle a été entendue, pas écrite : un mot étrange est sans doute une erreur de transcription.';

    /** Tries of one answer in a row, then the worker tries again a minute later. */
    private const TRIES = 5;
    private const LATER_SECONDS = 60;

    /** Times in a row the agent is told that its answer was cut or empty. */
    private const MAX_NUDGES = 3;

    /** Every wait before another try is multiplied by it. The tests do not wait. */
    public static float $patience = 1.0;

    /**
     * Anthropic beta headers for native context editing, automatic compaction, the other model that answers after a
     * refusal and the one asked for a second opinion (always sent: the history may hold the mark of one).
     */
    private const ANTHROPIC_BETAS = ['context-management-2025-06-27', 'compact-2026-01-12', LlmGateway::BINDING_BETA, 'server-side-fallback-2026-07-01', 'advisor-tool-2026-03-01'];

    /** What the first provider runs itself: search and read the web, and a computer where the agent writes and runs code. */
    private const SERVER_TOOLS = [
        // Enough for a study; the bound is against a loop, a search being paid.
        ['type' => 'web_search_20260318', 'name' => 'web_search', 'max_uses' => 20],
        ['type' => 'web_fetch_20260318', 'name' => 'web_fetch', 'max_uses' => 20],
        ['type' => 'code_execution_20260521', 'name' => 'code_execution'],
        ['type' => 'tool_search_tool_bm25_20251119', 'name' => ConversationToolbox::SEARCH],
    ];

    /** The stronger model the agent may ask, which reads the whole thread (AiModels::adviserOf). It costs far more than the agent: twice a turn, and no more than this written, thinking included. */
    private const ADVISER = ['type' => 'advisor_20260301', 'name' => 'advisor', 'max_uses' => 2, 'max_tokens' => 2048];
    private const ADVICE = "\n# Un second avis\n\n`advisor` fait relire toute la conversation par un modèle plus fort, qui te conseille. Il est plus lent et plus cher que toi : réserve-le aux moments où se tromper ferait refaire beaucoup de travail. Consulte-le une fois les faits réunis, avant de répondre ou de commencer : pour une décision que le créateur dit importante ou difficile à défaire, pour le plan d'un gros travail, et quand deux essais du même problème ont échoué. Une question courante, une retouche ou une recherche n'en a pas besoin. Suis son conseil, sauf si un fait que tu as vérifié le contredit.\n";

    /** What the others are told instead. */
    private const NO_SANDBOX = "# Fichiers\n\nTu ne peux pas fabriquer ici de fichier Excel, Word, PowerPoint ou PDF. Si le créateur en veut un, écris le contenu dans le canevas et dis-lui qu'un message écrit dans ce fil, avec un modèle Haiku, Sonnet ou Opus, en fera le fichier.\n";

    /** What that computer knows to do with an office file. Always this list in this order: it is part of what is cached. */
    private const SKILLS = [
        ['type' => 'anthropic', 'skill_id' => 'docx', 'version' => 'latest'],
        ['type' => 'anthropic', 'skill_id' => 'pdf', 'version' => 'latest'],
        ['type' => 'anthropic', 'skill_id' => 'pptx', 'version' => 'latest'],
        ['type' => 'anthropic', 'skill_id' => 'xlsx', 'version' => 'latest'],
    ];

    /** The tools whose files follow their result, and as what: put in that computer, or shown to the model. */
    private const GIVES_FILES = [OpenInSandboxTool::NAME => 'container_upload', LookAtFilesTool::NAME => 'look', ChromeBrowserTool::NAME => 'look', CloudBrowserTool::NAME => 'look'];

    /** The models that can hand a refused request to another one. The others refuse it, and that is the end of it. */
    private const FALLBACK_MODELS = '/\Aclaude-(fable-5|mythos-5-[12]|opus-5|sonnet-5-[56])/';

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

    private float $lastToolInput = 0.0;

    /** How often a work looks at the stop button while it waits for an answer or a tool. */
    private const STOP_SECONDS = 0.5;

    public function __construct(
        private EntityManagerInterface $em,
        private ClaudeRelay $relay,
        private ConversationToolbox $toolbox,
        private ConversationEvents $events,
        private ConversationWorks $works,
        private VideoCourseProposal $videoCourses,
        private SecurityAuditTrail $audit,
        private AgentJournal $journal,
        private ConversationAttachments $attachments,
        private SubAgents $helpers,
        private MediaPlayback $playback,
        private Schedules $schedules,
        private ShortTitles $titles,
        private AiModels $models,
        private AgentLimits $limits,
        private WorkspaceScope $scope,
        private CreditMeter $meter,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ConversationContext $context,
        private LoggerInterface $logger,
        #[Inject('config.dirs.root')]
        private string $root,
        #[Inject('option.conversation.model')]
        private ?string $model = null,
        #[Inject(MediaStore::class)]
        private ?MediaStore $mediaStore = null,
        #[Inject(LlmGateway::class)]
        private ?LlmGateway $llm = null,
        #[Inject(AgentRuntime::class)]
        private ?AgentRuntime $runtime = null,
        #[Inject(CreditEstimator::class)]
        private ?CreditEstimator $creditEstimator = null,
    ) {
    }

    /**
     * What the creator wrote, and the work of the agent that reads it: both are written, or neither. Already at work,
     * the agent reads it at its next step.
     *
     * @param list<ConversationAttachmentEntity> $files Of this thread, not sent yet: the caller checked.
     * @return array{0:ConversationMessageEntity,1:string} The message, and the work to carry (later()).
     */
    public function ask(
        ConversationEntity $conversation,
        UserEntity $user,
        string $text,
        array $files = [],
        ?string $idempotencyKey = null,
        ?int $afterSeq = null,
    ): array {
        return $this->inThread($conversation, function () use ($conversation, $user, $text, $files, $idempotencyKey, $afterSeq): array {
            $message = $this->say($conversation, $user, $text, $files, $idempotencyKey, $afterSeq);
            $this->helpers->resume($conversation, $user);

            return [$message, $this->works->wake($conversation, $user, 'message', ConversationWorks::HEAD_START)];
        });
    }

    /**
     * Regenerate: what came after the last words of the creator goes, and the agent answers them again. The caller
     * holds the thread (ConversationWorks::lock).
     *
     * @return ?string The work to carry; null when there is nothing to answer again.
     */
    public function regenerate(ConversationEntity $conversation, UserEntity $user): ?string
    {
        return $this->startAgainFrom($conversation, $user);
    }

    /**
     * In-place user message edit: rewrites the prompt text, discards all messages after it
     * so Claude answers freshly from that exact point (Claude.ai / ChatGPT edit & replay).
     *
     * @return string The work to carry.
     */
    public function editAndTruncate(ConversationEntity $conversation, UserEntity $user, ConversationMessageEntity $target, string $newText): string
    {
        $target->rewrite([['type' => 'text', 'text' => $newText]]);

        return (string) $this->startAgainFrom($conversation, $user, $target, ['edited_text' => $newText]);
    }

    /**
     * @param ?ConversationMessageEntity $last Null: the last words of the creator, whatever they have just written elsewhere.
     * @param array<string,mixed> $said
     */
    private function startAgainFrom(ConversationEntity $conversation, UserEntity $user, ?ConversationMessageEntity $last = null, array $said = []): ?string
    {
        $files = [];
        $work = $this->inThread($conversation, function () use ($conversation, $user, $last, $said, &$files): ?string {
            $messages = $this->messages($conversation);
            $last ??= array_find(array_reverse($messages), static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::USER && !$m->isToolResults());
            if ($last === null) {
                return null;
            }
            $files = array_filter($this->filesOf($conversation), static fn(ConversationAttachmentEntity $f): bool => $f->getMessage()?->getPosition() > $last->getPosition());
            $done = [];
            foreach ($messages as $message) {
                if ($message->getPosition() > $last->getPosition()) {
                    foreach ($this->callsOf($message) as $call) {
                        $done[] = $this->did($call);
                        $this->em->remove($call);
                    }
                    $this->em->remove($message);
                }
            }
            $conversation->touch();
            $this->em->flush();
            $done = array_filter($done);
            if ($done !== []) {
                // The answers go, what they did does not: without it the agent would do it all again.
                $this->tell($conversation, ($said === [] ? 'Le créateur demande une nouvelle réponse à son dernier message.' : 'Le créateur a modifié son message.')
                    . " Tes réponses d'après sont effacées du fil, mais ce que tu avais fait existe toujours :\n" . implode("\n", array_slice($done, -30))
                    . "\nPars de l'existant : corrige-le, complète-le ou annule-le s'il ne convient plus, sans le refaire en double.");
            }
            $this->events->append($conversation, 'regenerate', ['after_message_id' => (string) $last->getId()] + $said);

            return $this->works->wake($conversation, $user, 'regenerate', ConversationWorks::HEAD_START);
        });
        $this->attachments->erase($files);

        return $work;
    }

    /** What a call changed, in one line. Null: it only looked, or did nothing. */
    private function did(ConversationToolCallEntity $call): ?string
    {
        $worked = in_array($call->getStatus(), [ToolCallStatus::DONE, ToolCallStatus::RUNNING, ToolCallStatus::DELEGATED], true);
        if (!$worked || isset(self::ASKS[$call->getName()]) || $this->toolbox->isReadOnly($call->getName(), $call->getInput())) {
            return null;
        }
        $line = static fn(array $data, int $most): string => mb_strimwidth(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 0, $most, '…');

        return "- {$call->getName()} {$line($call->getInput(), 300)} : " . ($call->getStatus() === ToolCallStatus::DONE ? $line($call->getResult() ?? [], 400) : 'en cours');
    }

    /**
     * « Reprendre »: after a pause, a failure or a stop, the work goes on from the step where it was. What is done stays
     * done, where « régénérer » would start again from the words of the creator.
     *
     * @return ?string The work to carry; null when there is nothing left to do.
     */
    public function resume(ConversationEntity $conversation, UserEntity $user): ?string
    {
        return $this->inThread($conversation, function () use ($conversation, $user): ?string {
            $rows = $this->timeline($conversation);
            $helped = $this->helpers->resume($conversation, $user);
            if (in_array($this->works->last($conversation)['status'] ?? null, [WorkStatus::STOPPED, WorkStatus::BUDGET], true)) {
                $this->tell($conversation, self::GOES_ON, 'creator');
            } elseif (!$helped && in_array(self::next($rows, $this->callsOf(self::current($rows))), ['over', 'waiting'], true)) {
                return null;
            }
            // The failure it takes up is one no more: its empty answer goes.
            foreach ($rows as $row) {
                if ($row->getStatus() === MessageStatus::FAILED && $row->getContent() === []) {
                    $this->drop($row);
                }
            }

            return $this->works->wake($conversation, $user, 'resume', ConversationWorks::HEAD_START);
        });
    }

    /**
     * The stop and pause buttons, for the agent and for its helpers.
     *
     * @param 'stop'|'pause' $what
     * @return list<string> The works that have to see it, for the caller to carry (later()): a process at one of them
     * already sees it, and keeps it.
     */
    public function halt(ConversationEntity $conversation, string $what): array
    {
        return array_values(array_filter(array_map(
            fn(ConversationEntity $thread): ?string => $this->works->ask($thread, $what),
            [$conversation, ...$this->helpers->atWork($conversation)],
        )));
    }

    /** Called with the thread locked. A second click must not cancel a waiting card. */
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

        return $this->inThread($conversation, function () use ($conversation, $user, $label, $note, $input) {
            $message = $this->say($conversation, $user, $label);
            $this->queueProposedToolCall($conversation, $note, 'build_course', $input, VideoCourseProposal::MODEL);
            $this->events->append($conversation, 'finish', ['status' => 'waiting']);

            return $message;
        });
    }

    /**
     * What the creator wrote, with the files dropped in the composer. A card that waits for a click stays: a « oui »
     * typed is not the click. Questions, though, are answered by what they wrote.
     *
     * @param list<ConversationAttachmentEntity> $files
     */
    private function say(
        ConversationEntity $conversation,
        UserEntity $user,
        string $text,
        array $files = [],
        ?string $idempotencyKey = null,
        ?int $afterSeq = null,
    ): ConversationMessageEntity {
        $this->answeredFreely($conversation, $user);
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

    /** The questions that waited for a click are answered by what the creator says instead. */
    private function answeredFreely(ConversationEntity $conversation, UserEntity $user): void
    {
        foreach ($this->pendingCalls($conversation) as $call) {
            if (isset(self::ASKS[$call->getName()]) && $this->mark($call, $user, ToolCallStatus::CANCELLED, 'Le créateur a écrit dans le fil au lieu d\'utiliser cette carte : son message y répond, ou parle d\'autre chose.')) {
                $this->audit($call, $user);
                $this->events->append($conversation, 'tool-result', $this->callView($call));
                if ($call->getMessage()->isSpoken()) {
                    $this->answerSpoken($call);
                }
            }
        }
    }

    /**
     * The click on a card (confirmation or interactive elicitation answers): decided once, however many times it is
     * clicked. What it runs is marked as started before it starts, so a cut in the middle never runs it again.
     *
     * @param array<string,mixed> $payload Optional structured response for interactive tools like `ask_questions`.
     * @param string $reason Why the creator refuses, when they say it: the agent reads it as what they write, at once.
     * @return ?string The work to carry, when the agent has something to answer now.
     * @throws AlreadyDecided
     * @throws AgentStoppedException The card stays: it is decided once the agent may go on from it.
     */
    public function decide(ConversationToolCallEntity $call, UserEntity $user, bool $confirmed, array $payload = [], string $reason = ''): ?string
    {
        $conversation = $call->getConversation();
        $this->limits->assertRunning($conversation->getWorkspace()->getId());
        $db = $this->em->getConnection();
        // Held while the action runs: found free with the call still running, its process is dead (sweepClicks).
        $lock = 'tool_call:' . bin2hex($call->getId()->getValue()->getBytes());
        if ((int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new AlreadyDecided();
        }
        $before = $this->meter->spent();
        try {
            // Together, and given back together in clicked(): a process that dies in between leaves no credits aside for ever.
            $db->transactional(function () use ($call, $user, $confirmed, $conversation): void {
                $reserved = $confirmed && $this->creditEstimator !== null ? $this->creditEstimator->reserveForToolCall(
                    $conversation->getWorkspace(),
                    $call->getName(),
                    $this->enrichToolEstimateInput($conversation, $call->getName(), $call->getInput()),
                ) : 0.0;
                $refusal = self::ASKS[$call->getName()] ?? 'Le créateur a refusé cette action.';
                if (!$this->mark($call, $user, $confirmed ? ToolCallStatus::RUNNING : ToolCallStatus::CANCELLED, $refusal, $reserved)) {
                    throw new AlreadyDecided();
                }
            });
            $fromVideo = $call->getName() === 'build_course' && $call->getMessage()->getModel() === VideoCourseProposal::MODEL;
            $result = [];
            $failed = false;
            if ($confirmed) {
                $toolInput = $call->getName() === 'ask_questions' ? ($call->getInput() + ['_response' => $payload]) : $call->getInput();
                // An imported video might have been replaced while the confirmation card was open.
                [$result, $failed] = $fromVideo && $this->videoCourses->forJob($conversation, $toolInput['video_job_id']) != $toolInput
                    ? [['error' => 'Ce tutoriel a changé. Relancez l’assemblage depuis sa dernière version.'], true]
                    : $this->toolbox->call($call->getName(), $conversation, $user, $toolInput);
                // Claude does not see the click: said first, it does not speak of the card as still waiting.
                $result = $failed || isset(self::ASKS[$call->getName()]) ? $result : self::CLICKED + $result;
            }

            return $this->inThread($conversation, fn(): ?string => $this->clicked($call, $user, $confirmed, $result, $failed, $fromVideo, $reason, $before));
        } finally {
            $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * What a click gave, and what the agent reads of it, written together.
     *
     * @param array<string,mixed> $result
     */
    private function clicked(ConversationToolCallEntity $call, UserEntity $user, bool $confirmed, array $result, bool $failed, bool $fromVideo, string $reason, float $before): ?string
    {
        $conversation = $call->getConversation();
        $this->creditEstimator?->release($conversation->getWorkspace(), $call->unreserve());
        if ($confirmed) {
            $call->complete($result, $failed);
        }
        $this->audit($call, $user);
        $this->em->flush();
        $this->events->append($conversation, 'tool-result', $this->callView($call));
        $spent = $this->meter->spent() - $before;
        if ($spent > 0.0) {
            $this->chargeMessage($call->getMessage(), $spent);
            $this->works->spent($conversation, $spent);
        }
        // Called at the voice: GPT hears the result from the browser, Claude is not asked.
        if ($call->getMessage()->isSpoken()) {
            $this->answerSpoken($call);

            return null;
        }
        if ($reason !== '') {
            $this->say($conversation, $user, $reason);
        }
        if ($this->resultsOf($call) !== null) {
            // The thread went on before the click: the agent learns what came of it.
            $this->tell($conversation, sprintf(
                'Carte « %s » (%s) : %s',
                $call->getName(),
                $call->getToolUseId(),
                json_encode($call->getResult() ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ));
        } elseif ($fromVideo) {
            // The result card already links to the draft. There is no generative turn to bill.
            $this->toolResults($call->getMessage());

            return null;
        } elseif ($reason === '' && $this->isAwaited($call->getMessage())) {
            return null;
        }

        try {
            return $this->works->wake($conversation, $user, 'decision', ConversationWorks::HEAD_START);
        } catch (AgentStoppedException) {
            // Stopped while the action ran: what it gave is kept, the agent reads it when it goes on.
            return null;
        }
    }

    /** Decides a card if nobody did: two clicks at once cannot both find it waiting. */
    private function mark(ConversationToolCallEntity $call, UserEntity $user, ToolCallStatus $status, string $refusal, float $reserved = 0.0): bool
    {
        $marked = $this->em->getConnection()->executeStatement(
            "UPDATE conversation_tool_call SET status = ?, result = ?, credits_reserved = ?, decided_by_id = ?, decided_at = NOW() WHERE id = ? AND status = 'pending'",
            [
                $status->value,
                $status === ToolCallStatus::CANCELLED ? json_encode(['error' => $refusal], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                $reserved,
                $user->getId()->getValue()->getBytes(),
                $call->getId()->getValue()->getBytes(),
            ],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
        ) === 1;
        $this->em->refresh($call);

        return $marked;
    }

    /** The clicks whose process died while their action ran: the creator and the agent are told, nothing is run again. */
    public function sweepClicks(): void
    {
        $lost = $this->em->getConnection()->fetchFirstColumn(
            "SELECT BIN_TO_UUID(id) FROM conversation_tool_call WHERE status = 'running' AND decided_at < NOW() - INTERVAL 5 SECOND"
                . " AND IS_FREE_LOCK(CONCAT('tool_call:', LOWER(HEX(id)))) = 1 LIMIT 20",
        );
        foreach ($lost as $id) {
            $this->em->clear();
            $call = $this->scope->global(fn(): ?ConversationToolCallEntity => $this->em->find(ConversationToolCallEntity::class, new Id($id)));
            $user = $call?->getDecidedBy();
            if ($call !== null && $user !== null) {
                $this->scope->within($call->getWorkspace(), fn(): ?string => $this->inThread($call->getConversation(), function () use ($call, $user): ?string {
                    $this->em->refresh($call); // Another process may have found it too.

                    return $call->getStatus() === ToolCallStatus::RUNNING
                        ? $this->clicked($call, $user, true, self::INTERRUPTED, true, false, '', $this->meter->spent())
                        : null;
                }), $user);
            }
        }
    }

    /** The helpers whose process died once they were all over: the agent gets their reports. */
    public function sweepHelpers(): void
    {
        foreach ($this->helpers->finished() as $id) {
            $this->em->clear();
            $call = $this->scope->global(fn(): ?ConversationToolCallEntity => $this->em->find(ConversationToolCallEntity::class, new Id($id)));
            if ($call !== null) {
                $this->scope->within($call->getWorkspace(), fn(): ?string => $this->gatherReports($call), $call->getConversation()->getOwner());
            }
        }
    }

    /**
     * The conversations the agent opened from a thread are all over: it is told there what came of them, once, and goes
     * on. Looked at from time to time: whatever ended the last one (its work, a stop, its deletion) needs not tell.
     *
     * ponytail: looks again at each production in progress each time; a mark when it ends if there are ever thousands.
     */
    public function sweepOpened(): void
    {
        $homes = $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT BIN_TO_UUID(c.opened_from_id) FROM conversation c WHERE c.opened_from_id IS NOT NULL AND NOT EXISTS'
                . ' (SELECT 1 FROM conversation o JOIN conversation_work w ON w.conversation_id = o.id AND w.is_open = 1 WHERE o.opened_from_id = c.opened_from_id)',
        );
        foreach ($homes as $id) {
            $this->em->clear();
            $home = $this->scope->global(fn(): ?ConversationEntity => $this->em->find(ConversationEntity::class, new Id($id)));
            if ($home !== null) {
                $this->scope->within($home->getWorkspace(), fn() => $this->inThread($home, fn() => $this->handBack($home)), $home->getOwner());
            }
        }
    }

    /** Called with the thread they were opened from locked. */
    private function handBack(ConversationEntity $home): void
    {
        $opened = $this->em->getRepository(ConversationEntity::class)->findBy(['openedFrom' => $home], ['id.value' => 'ASC']);
        $told = [];
        foreach ($opened as $conversation) {
            $status = $this->works->last($conversation)['status'] ?? null;
            $production = $conversation->getTrainingRequest();
            $outcome = $production === null ? 'aucune' : $this->playback->outcome($production);
            if ($status?->isOpen() || $outcome === null) {
                return;
            }
            $told[] = [
                'conversation_id' => (string) $conversation->getId(),
                'title' => $conversation->getTitle(),
                'production' => $outcome,
            ] + ($status === WorkStatus::DONE ? [] : ['work' => $status === WorkStatus::STOPPED ? 'arrêté par le créateur' : 'arrêté avant la fin']) + [
                'last_words' => mb_strimwidth($this->helpers->lastWords($conversation), 0, self::LAST_WORDS, '…'),
            ];
        }
        if ($told === []) {
            return;
        }
        foreach ($opened as $conversation) {
            $conversation->handedBack();
        }
        $this->em->flush();
        $names = implode(', ', array_map(
            static fn(array $c): string => sprintf('« [%s](/app/chat/%s) »', strtr($c['title'], '[]', '()'), $c['conversation_id']),
            $told,
        ));
        $this->report(
            $home,
            (count($told) === 1 ? 'La conversation ouverte d\'ici a fini : ' : 'Les conversations ouvertes d\'ici ont fini : ') . $names . '.',
            "\nCe que leur production est devenue, et ton dernier message là-bas, qui peut dater d'avant : " . json_encode($told, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * What the creators asked for later, and whose hour has come: a reminder is told, a task wakes the agent.
     *
     * @param Closure(ConversationEntity,string):void $reach Tells a reminder elsewhere than in the thread too.
     */
    public function sweepSchedules(Closure $reach): void
    {
        foreach ($this->schedules->due($this->limits->stoppedBy(null) !== null) as $id) {
            try {
                $this->em->clear();
                $schedule = $this->scope->global(fn(): ?ConversationScheduleEntity => $this->em->find(ConversationScheduleEntity::class, new Id($id)));
                if ($schedule !== null) {
                    $this->scope->within($schedule->getWorkspace(), fn() => $this->onTime($schedule, $reach), $schedule->getUser());
                }
            } catch (Throwable $e) {
                // It stays due: the next look tries again.
                $this->logger->error('A schedule of the agent failed', ['schedule' => $id, 'exception' => $e]);
            }
        }
    }

    /** @param Closure(ConversationEntity,string):void $reach */
    private function onTime(ConversationScheduleEntity $schedule, Closure $reach): void
    {
        [$conversation, $user] = [$schedule->getConversation(), $schedule->getUser()];
        [$text, $when] = [$schedule->getText(), Schedules::inWords($schedule->getRule(), $schedule->getTimezone())];
        $reminder = $schedule->getKind() === ConversationScheduleEntity::REMINDER;
        $role = $this->memberships->roleOf($schedule->getWorkspace(), $user);
        $gone = $role === null || $role === WorkspaceMembershipRole::LEARNER;
        $said = $this->inThread($conversation, function () use ($schedule, $conversation, $user, $gone, $reminder, $text, $when): bool {
            if (!$this->schedules->claim($schedule, $gone) || $gone) {
                return false;
            }
            if ($reminder) {
                $this->note($conversation, "Rappel : {$text}");
            } else {
                $held = $this->works->rouse($conversation, $user, 'schedule') === null && !$this->works->isActive($conversation);
                // The creator knows what they asked, and may read it every week: the agent reads it whole.
                $this->note($conversation, "Tâche programmée ({$when}) : " . mb_strimwidth($text, 0, 160, '…') . ($held ? "\n\nLe travail de ce fil est en pause : elle sera faite quand vous le reprendrez." : ''));
                $this->tell($conversation, self::TASK_DUE . $text, 'schedule');
                $this->works->news($conversation);
            }

            return true;
        });
        if ($said && $reminder) {
            $reach($conversation, $text);
        }
    }

    /** A work, carried once the response is sent. */
    public function later(string $work): \Closure
    {
        return fn() => $this->work($work);
    }

    /**
     * Carries a work from where it is to its end, to a card that waits for a click, or as far as it can. Nothing to do
     * when another process carries it: that one will see what is new.
     *
     * Then the same process goes on with the helpers it asked for, or with the agent it helped: one is enough for all of
     * them, the workers only make it faster.
     */
    public function work(string $id): void
    {
        $thread = null;
        for ($next = $id; $next !== null; $next = $thread === null ? null : $this->follows($thread)) {
            $work = $this->works->take($next);
            if ($work === null) {
                continue;
            }
            $thread = $work['conversation'];
            try {
                $this->em->clear();
                [$conversation, $user] = $this->scope->global(fn(): array => [
                    $this->em->find(ConversationEntity::class, new Id($thread)),
                    $this->em->find(UserEntity::class, new Id($work['user'])),
                ]);
                // Deleted at this very moment, its works go with it.
                if ($conversation instanceof ConversationEntity && $user instanceof UserEntity) {
                    $this->scope->within($conversation->getWorkspace(), fn() => $this->carry($next, $work['attempts'], $work['start'], $conversation, $user), $user);
                }
            } finally {
                GuardedHttpClient::abandonWhen(null);
                $this->works->letGo($thread);
            }
        }
    }

    /** What comes after a thread in the same process: the agent, when this was its last helper, else one of its helpers nobody has. */
    private function follows(string $thread): ?string
    {
        try {
            $this->em->clear();
            $conversation = $this->scope->global(fn(): ?ConversationEntity => $this->em->find(ConversationEntity::class, new Id($thread)));

            return $conversation === null ? null : $this->scope->within($conversation->getWorkspace(), function () use ($conversation): ?string {
                $call = $conversation->getDelegatedBy();

                return ($call === null ? null : $this->gatherReports($call)) ?? $this->helpers->due($conversation->home());
            }, $conversation->getOwner());
        } catch (Throwable $e) {
            // The workers find what is left (due, sweepHelpers).
            $this->logger->warning('A process stops after one work of several', ['conversation' => $thread, 'exception' => $e]);

            return null;
        }
    }

    /**
     * The last helper of a call is over: the call gets their reports, and the agent goes on.
     *
     * @return ?string The work of the agent, to carry. Null: a helper is still at work, or another process did this, or
     * the creator stopped or paused the agent, which will read them when it goes on.
     */
    private function gatherReports(ConversationToolCallEntity $call): ?string
    {
        $conversation = $call->getConversation();

        return $this->inThread($conversation, function () use ($call, $conversation): ?string {
            $this->em->refresh($call);
            $reports = $call->getStatus() === ToolCallStatus::DELEGATED ? $this->helpers->reports($call) : null;
            if ($reports === null) {
                return null;
            }
            $user = $conversation->getOwner();
            $call->complete($reports, !array_any($reports['reports'], static fn(array $r): bool => $r['status'] !== WorkStatus::FAILED->value));
            $this->audit($call, $user);
            $this->em->flush();
            $this->events->append($conversation, 'tool-result', $this->callView($call));
            if ($this->resultsOf($call) !== null) {
                // The creator wrote meanwhile, and the agent answered them without the reports.
                $this->tell($conversation, sprintf(
                    'Tes aides ont fini (%s). Leurs rapports : %s',
                    $call->getToolUseId(),
                    json_encode($reports, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ));
            }

            return $this->works->helped($conversation);
        });
    }

    /** @param int $start The last message there was when the work began: what was left undone before it is not its own. */
    private function carry(string $id, int $attempts, int $start, ConversationEntity $conversation, UserEntity $user): void
    {
        [$thread, $creator] = [$conversation->getId(), $user->getId()];
        $looked = 0.0;
        GuardedHttpClient::abandonWhen(function () use ($id, &$looked): bool {
            if (microtime(true) - $looked < self::STOP_SECONDS) {
                return false;
            }
            $looked = microtime(true);

            return in_array($this->works->asked($id), ['stop', 'next'], true);
        });
        try {
            if ($attempts > ConversationWorks::MAX_ATTEMPTS) {
                throw new RuntimeException('Ce travail s\'est interrompu plusieurs fois au même endroit. Ce qui est fait est gardé : vous pouvez le reprendre, ou me demander autrement.');
            }
            $this->checkRights($conversation, $user);
            // An answer whose process died was only half written: it goes, and is asked for again.
            foreach ($this->messages($conversation) as $message) {
                if ($message->getStatus() === MessageStatus::STREAMING) {
                    $this->drop($message);
                }
            }
            $nudges = 0;
            while ($this->works->heard($id)) {
                $this->em->clear();
                $conversation = $this->em->find(ConversationEntity::class, $thread) ?? throw new RuntimeException('Cette conversation n\'existe plus.');
                $user = $this->em->find(UserEntity::class, $creator) ?? throw new RuntimeException('Ce compte n\'existe plus.');
                if (!$this->step($id, $start, $nudges, $conversation, $user)) {
                    break;
                }
            }
        } catch (RetryableException | EntityManagerClosed $e) {
            // Two writes crossed in the database, or one failed: another process does this step again.
            if (!$this->works->postpone($id, 1)) {
                $this->fail($id, $conversation, $e);
            }
        } catch (Throwable $e) {
            $this->fail($id, $conversation, $e);
        }
    }

    /** The agent acts for someone: they may have left the company, or the company its subscription, since they asked. */
    private function checkRights(ConversationEntity $conversation, UserEntity $user): void
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Vous n\'avez plus accès à l\'agent dans cette entreprise.');
        }
        if ($conversation->getWorkspace()->getEntitledSubscription() === null) {
            throw new RuntimeException('L\'abonnement de l\'entreprise n\'est plus actif.');
        }
    }

    /**
     * One step of a work, chosen from what the thread holds.
     *
     * @param int $nudges Answers cut or empty in a row.
     * @return bool Whether another step may follow.
     */
    private function step(string $id, int $start, int &$nudges, ConversationEntity $conversation, UserEntity $user): bool
    {
        $rows = $this->timeline($conversation);
        $answer = self::current($rows);
        $next = self::next($rows, $this->callsOf($answer));
        $asked = $this->works->asked($id);
        if ($asked === 'stop' || $asked === 'next') {
            if ($next === 'tools') {
                $this->tools($id, PHP_INT_MAX, $conversation, $user, $answer, self::STOPPED_BEFORE);
            }
            if ($asked === 'stop') {
                return !$this->end($id, $conversation, WorkStatus::STOPPED, $asked);
            }
            $this->works->goesOn($id);

            return true;
        }
        // Their reports will wake it, whatever it has left to do until then.
        $helped = in_array($next, ['waiting', 'over'], true) && $this->helpers->openCalls($conversation) !== [];
        if ($asked === 'pause' && ($helped || in_array($next, ['tools', 'results', 'answer'], true))) {
            return !$this->end($id, $conversation, WorkStatus::PAUSED, $asked);
        }
        $limit = in_array($next, ['tools', 'answer', 'over'], true) ? $this->limit($conversation, $user, $rows) : null;
        $concluded = $limit !== null && $this->hasConcluded($conversation, $rows, $limit['name']);
        switch ($next) {
            case 'tools':
                $this->tools($id, $start, $conversation, $user, $answer, $concluded ? self::PAST_LIMIT : null);

                return true;
            case 'results':
                $this->toolResults($answer);

                return true;
            case 'answer':
                if ($this->overhear($conversation)) {
                    return true;
                }
                if ($concluded) {
                    return !$this->conclude($id, $conversation, $rows, WorkStatus::BUDGET, $asked);
                }
                if ($limit !== null && !array_any($this->messages($conversation), static fn(ConversationMessageEntity $m): bool => self::tells($m, $limit['name']))) {
                    if ($limit['why'] === self::CREDITS_GONE && self::roundsOf($rows) === 0) {
                        // Nothing is begun: its creator is told so, as when they write.
                        $this->meter->assertCanPay($conversation->getWorkspace(), $user);
                    }
                    $this->inThread($conversation, fn(): ConversationMessageEntity => $this->message($conversation, MessageRole::SYSTEM, [[
                        'type' => 'text',
                        'limit' => $limit['name'],
                        'text' => $limit['why'] . ($conversation->getDelegatedBy() === null ? self::LAST_ANSWER : self::LAST_REPORT),
                    ]]));

                    return true;
                }

                $before = $this->meter->spent();

                return $this->answer($id, $nudges, $conversation, $this->condense($conversation, $this->situate($conversation, $user, $rows)), $before);
            case 'waiting':
                if (!$helped) {
                    $answer->markStatus(MessageStatus::WAITING);
                }

                return !$this->end($id, $conversation, $helped ? WorkStatus::DELEGATED : WorkStatus::WAITING, $asked);
            default:
                return !$this->conclude($id, $conversation, $rows, match (true) {
                    $helped => WorkStatus::DELEGATED,
                    $concluded => WorkStatus::BUDGET,
                    default => WorkStatus::DONE,
                }, $asked);
        }
    }

    /**
     * What keeps the agent from going further until its creator gives a sign: the budget of the work, the credits of who
     * pays, or too many answers in a row.
     *
     * ponytail: looked at between two steps, the one that crosses the line is let through whole.
     *
     * @param list<ConversationMessageEntity> $rows
     * @return array{name:string,why:string}|null `name` is this very limit: a sign of the creator makes it another one.
     */
    private function limit(ConversationEntity $conversation, UserEntity $user, array $rows): ?array
    {
        $work = $this->works->last($conversation->home());
        if ($work === null) {
            return null;
        }
        $name = "{$work['id']}:{$work['limit']}";
        if ($work['limit'] !== null && $work['credits'] >= $work['limit']) {
            return ['name' => $name, 'why' => self::BUDGET_SPENT];
        }
        if (self::roundsOf($rows) >= self::MAX_ROUNDS) {
            return ['name' => $name, 'why' => self::GOES_ROUND];
        }
        try {
            $this->meter->assertCanPay($conversation->getWorkspace(), $user);
        } catch (InsufficientCreditsException) {
            return ['name' => $name, 'why' => self::CREDITS_GONE];
        }

        return null;
    }

    /** Whether a message tells the agent of this limit. */
    private static function tells(ConversationMessageEntity $message, string $limit): bool
    {
        return ($message->getContent()[0]['limit'] ?? null) === $limit;
    }

    /**
     * Whether the agent, told of this limit, has said what it had to say.
     *
     * @param list<ConversationMessageEntity> $rows
     */
    private function hasConcluded(ConversationEntity $conversation, array $rows, string $limit): bool
    {
        $after = static function (array $messages) use ($limit): int {
            $told = array_find_key($messages, static fn(ConversationMessageEntity $m): bool => self::tells($m, $limit));

            return $told === null ? 0 : count(array_filter(array_slice($messages, $told + 1), self::isAnswer(...)));
        };

        // An answer the provider had paused goes on before it can read the notice (order): one or two more, not without end.
        return $after($rows) > 0 || $after($this->messages($conversation)) > 2;
    }

    /**
     * end(), for a work that has no more to do: its files are gathered, its thread gets a title.
     *
     * @param list<ConversationMessageEntity> $rows
     */
    private function conclude(string $id, ConversationEntity $conversation, array $rows, WorkStatus $status, ?string $asked): bool
    {
        if ($conversation->getDelegatedBy() !== null) {
            // A helper that stops short has given its report: the agent sees what is missing.
            return $this->end($id, $conversation, $status === WorkStatus::BUDGET ? WorkStatus::DONE : $status, $asked);
        }
        $this->gather($conversation, $rows);
        $this->entitle($conversation);

        return $this->end($id, $conversation, $status, $asked);
    }

    /**
     * What the creator wrote to the agent since it called this helper: it may change its part.
     *
     * @return bool Whether there was something new.
     */
    private function overhear(ConversationEntity $helper): bool
    {
        $call = $helper->getDelegatedBy();
        if ($call === null) {
            return false;
        }
        $heard = max($call->getMessage()->getPosition(), ...array_map(static fn(ConversationMessageEntity $m): int => (int) ($m->getContent()[0]['heard'] ?? 0), $this->messages($helper)));
        $news = array_filter($this->messages($call->getConversation()), static fn(ConversationMessageEntity $m): bool => $m->getPosition() > $heard && $m->getRole() === MessageRole::USER && !$m->isToolResults());
        foreach ($news as $message) {
            $words = implode("\n", array_column(array_filter($message->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'text'), 'text'));
            $files = implode(', ', array_map(static fn(ConversationAttachmentEntity $f): string => $f->getName(), array_filter($this->filesOf($call->getConversation()), static fn(ConversationAttachmentEntity $f): bool => $f->getMessage() === $message)));
            $this->inThread($helper, fn(): ConversationMessageEntity => $this->message($helper, MessageRole::SYSTEM, [[
                'type' => 'text',
                'heard' => $message->getPosition(),
                'text' => "Le créateur vient d'écrire à l'agent : « {$words} »" . ($files === '' ? '' : " (fichiers joints : {$files})") . '. Si cela change ta part, tiens-en compte ; sinon, continue.',
            ]]));
        }

        return $news !== [];
    }

    /**
     * Before it answers someone, the agent is told what changed of the moment: the hour, the works, the memory. In the
     * middle of its own work it is not.
     *
     * @param list<ConversationMessageEntity> $rows
     * @return list<ConversationMessageEntity>
     */
    private function situate(ConversationEntity $conversation, UserEntity $user, array $rows): array
    {
        $last = array_last($rows);
        if ($last === null || $last->isToolResults() || $last->isContext() || $last->getRole() === MessageRole::ASSISTANT) {
            return $rows;
        }
        $news = $this->context->news($conversation->home(), $user, $rows);
        if ($news === []) {
            return $rows;
        }
        $this->inThread($conversation, fn(): ConversationMessageEntity => $this->message($conversation, MessageRole::SYSTEM, $news));

        return $this->timeline($conversation);
    }

    /**
     * The second provider does not sum up a thread that grew too long: we do it once, up to the last words of the creator,
     * and keep it in the thread as the first one does with its own.
     *
     * @param list<ConversationMessageEntity> $rows
     * @return list<ConversationMessageEntity>
     */
    private function condense(ConversationEntity $conversation, array $rows): array
    {
        $model = $this->model($conversation);
        $asked = array_find_key(array_reverse($rows, true), static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::USER && !$m->isToolResults());
        // ponytail: a helper is not summed up, its thread begins in another one. Its part is short beside a window of a million.
        if ($this->runtime === null || $model->getProvider() !== 'openrouter' || $asked === null || $conversation->getDelegatedBy() !== null) {
            return $rows;
        }
        [$share, $most, $letters] = self::HEAVY;
        $older = $this->history($conversation, array_slice($rows, 0, $asked), true);
        if (mb_strlen(json_encode($older, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) < min($share * (int) ($model->getFacts()['context'] ?? 0) ?: $most, $most) * $letters) {
            return $rows;
        }
        $summary = $this->runtime->summarize($older, $conversation->getWorkspace(), AgentRuntime::SUMMARY . self::STILL_THERE);
        if ($summary === null) {
            return $rows;
        }
        $this->inThread($conversation, fn(): ConversationMessageEntity => $this->message($conversation, MessageRole::SYSTEM, [['type' => 'summary', 'text' => $summary, 'until' => $rows[$asked]->getPosition()]]));

        return $this->timeline($conversation);
    }

    /**
     * What comes next in a thread, from what it holds and nothing else: the same before and after a cut.
     *
     * @param list<ConversationMessageEntity> $rows As the model reads them (order()).
     * @param list<ConversationToolCallEntity> $calls Of the last answer.
     * @return 'tools'|'results'|'answer'|'waiting'|'over'
     */
    public static function next(array $rows, array $calls): string
    {
        $answer = self::current($rows);
        $results = $new = false;
        foreach ($rows as $row) {
            if ($row === $answer) {
                $results = $new = false;
            } elseif ($row->isToolResults()) {
                $results = true;
            } elseif ($row->getRole() !== MessageRole::ASSISTANT) {
                $new = true;
            }
        }
        if ($answer !== null && self::isUnanswered($answer, $rows)) {
            $known = [];
            foreach ($calls as $call) {
                // Left running by a process that died: tools() says what becomes of it. A click is not ours to judge.
                if ($call->getStatus() !== ToolCallStatus::RUNNING || $call->getDecidedAt() !== null) {
                    $known[$call->getToolUseId()] = true;
                }
            }
            if (array_any(self::usesOf($answer), static fn(array $b): bool => !isset($known[(string) ($b['id'] ?? '')]))) {
                return 'tools';
            }

            // They wrote instead of clicking everything: the agent answers them, the cards stay.
            return !$new && array_any($calls, self::isOpen(...)) ? 'waiting' : 'results';
        }

        return $results || $new || $answer?->getStopReason() === 'pause_turn' ? 'answer' : 'over';
    }

    /**
     * The answer the thread stands on: the one whose calls have no results yet, else the last one. They differ when the
     * voice spoke while a card waited.
     *
     * @param list<ConversationMessageEntity> $rows
     */
    private static function current(array $rows): ?ConversationMessageEntity
    {
        $answers = array_reverse(array_filter($rows, self::isAnswer(...)));

        return array_find($answers, static fn(ConversationMessageEntity $m): bool => self::isUnanswered($m, $rows)) ?? ($answers[0] ?? null);
    }

    /** @param list<ConversationMessageEntity> $rows */
    private static function isUnanswered(ConversationMessageEntity $answer, array $rows): bool
    {
        $uses = array_column(self::usesOf($answer), 'id');
        if ($uses === []) {
            return false;
        }
        foreach ($rows as $row) {
            if ($row->isToolResults() && array_intersect($uses, array_column($row->getContent(), 'tool_use_id')) !== []) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string,mixed>> The calls of an answer to our tools. */
    private static function usesOf(ConversationMessageEntity $answer): array
    {
        return array_values(array_filter($answer->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'tool_use'));
    }

    /** A card nobody clicked yet, or whose action is on its way; or what helpers are at. */
    private static function isOpen(ConversationToolCallEntity $call): bool
    {
        return in_array($call->getStatus(), [ToolCallStatus::PENDING, ToolCallStatus::RUNNING, ToolCallStatus::DELEGATED], true);
    }

    /** What a model answered, whole: not a note of the platform, not an answer that failed or is still being written. */
    private static function isAnswer(ConversationMessageEntity $message): bool
    {
        return $message->getRole() === MessageRole::ASSISTANT
            && $message->getModel() !== null
            && in_array($message->getStatus(), [MessageStatus::COMPLETE, MessageStatus::WAITING, MessageStatus::STOPPED], true);
    }

    /**
     * Answers since the creator last wrote, or relaunched the work, or since the hour they chose for it.
     *
     * @param list<ConversationMessageEntity> $rows
     */
    private static function roundsOf(array $rows): int
    {
        $rounds = 0;
        foreach (array_reverse($rows) as $row) {
            if (($row->getRole() === MessageRole::USER && !$row->isToolResults()) || in_array($row->getContent()[0]['woke'] ?? null, self::SIGNS, true)) {
                break;
            }
            $rounds += self::isAnswer($row) ? 1 : 0;
        }

        return $rounds;
    }

    /** @return list<ConversationMessageEntity> The thread in the order the model reads it. */
    private function timeline(ConversationEntity $conversation, ?int $before = null): array
    {
        $messages = $this->messages($conversation);
        if ($before !== null) {
            $messages = array_values(array_filter($messages, static fn(ConversationMessageEntity $m): bool => $m->getPosition() < $before));
        }
        $call = $conversation->getDelegatedBy();
        if ($call?->getName() === DelegateTool::NAME) {
            // A helper goes on from the answer that called it: it has read all that led to it, as the agent did. A reviewer has not.
            $until = $call->getMessage()->getPosition();
            $messages = [...array_filter($this->messages($call->getConversation()), static fn(ConversationMessageEntity $m): bool => $m->getPosition() <= $until), ...$messages];
        }

        return self::order($messages, $this->model($conversation)->getProvider() !== 'openrouter');
    }

    /**
     * Words can follow an answer only once the tools the provider runs itself have given their results: until then it
     * takes the results of our tools, and nothing else. What was written meanwhile waits for the answer after, and is
     * left out until it comes.
     *
     * @param list<ConversationMessageEntity> $messages In the order of the thread.
     * @return list<ConversationMessageEntity>
     */
    public static function order(array $messages, bool $serverTools = true): array
    {
        $rows = $held = [];
        $waits = false;
        foreach ($messages as $message) {
            if (self::isAnswer($message)) {
                $rows[] = $message;
                $waits = $serverTools && self::waitsForServer($message);
                if (!$waits) {
                    $rows = [...$rows, ...$held];
                    $held = [];
                }
            } elseif ($waits && !$message->isToolResults()) {
                $held[] = $message;
            } else {
                $rows[] = $message;
            }
        }

        return $rows;
    }

    /** The provider paused this answer, or handed our tools over, with one of its own still running. */
    private static function waitsForServer(ConversationMessageEntity $answer): bool
    {
        return in_array($answer->getStopReason(), ['tool_use', 'pause_turn'], true) && self::withoutResult($answer->getContent()) !== [];
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param list<string> $given The ids of results found elsewhere.
     * @return array<int,true> The places of the tools of the provider whose result is not there.
     */
    private static function withoutResult(array $blocks, array $given = []): array
    {
        $given = array_flip([...array_map('strval', array_column($blocks, 'tool_use_id')), ...$given]);
        $places = [];
        foreach ($blocks as $i => $block) {
            if (in_array($block['type'] ?? '', ['server_tool_use', 'mcp_tool_use'], true) && !isset($given[(string) ($block['id'] ?? '')])) {
                $places[$i] = true;
            }
        }

        return $places;
    }

    /**
     * Asks the model for the next answer, as many times as it takes, and keeps what can be kept of it.
     *
     * @param list<ConversationMessageEntity> $rows
     * @param float $before What the process had spent before this step: the summary of a long thread is a part of its cost.
     * @return bool False: the provider does not answer, the worker will ask again.
     */
    private function answer(string $id, int &$nudges, ConversationEntity $conversation, array $rows, float $before): bool
    {
        for ($try = 1;; $try++) {
            $message = $this->inThread($conversation, function () use ($conversation): ConversationMessageEntity {
                $message = $this->message($conversation, MessageRole::ASSISTANT, [], MessageStatus::STREAMING);
                $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId()]);

                return $message;
            });
            $announce = fn(string $focus): int => $this->events->append($conversation, 'progress', ['message_id' => (string) $message->getId(), 'focus' => $focus]);
            if (isset($e)) {
                $announce('La connexion a été coupée, je réessaie…');
                $this->rest($id, $e->after ?? 2 ** ($try - 2));
            }
            try {
                $reader = $this->read($conversation, $message);
            } catch (AnswerInterrupted $e) {
                $this->logger->warning('An answer of the agent was cut', ['work' => $id, 'try' => $try, 'why' => $e->getMessage()]);
                if ($try < self::TRIES && ($e->after ?? 0.0) <= self::LATER_SECONDS) {
                    $this->drop($message);
                    continue;
                }
                $this->works->spent($conversation, $this->meter->spent() - $before);
                $this->chargeHome($conversation, $this->meter->spent() - $before);
                if (!$this->works->postpone($id, (int) ceil(max(self::LATER_SECONDS, $e->after ?? 0.0) * self::$patience))) {
                    throw new RuntimeException('Le service d\'IA ne répond pas pour le moment. Ce qui est fait est gardé : reprenez dans quelques minutes.', previous: $e);
                }
                $announce('Le service d\'IA ne répond pas : je réessaie dans une minute, même si vous fermez la page.');

                return false;
            }
            try {
                $asked = array_find(array_reverse($rows), static fn(ConversationMessageEntity $m): bool => !$m->isContext());
                $this->keep($conversation, $message, $reader, $nudges, $asked?->getRole() === MessageRole::SYSTEM);
                $this->handOver($message);
            } finally {
                $this->paid($id, $message, $before, true);
            }

            return true;
        }
    }

    /** Waits before another try, unless the creator stops the work meanwhile. */
    private function rest(string $id, float $seconds): void
    {
        $end = microtime(true) + $seconds * self::$patience;
        while (microtime(true) < $end && $this->works->asked($id) === null) {
            usleep(250_000);
        }
    }

    /**
     * Writes an answer in the thread: what was cut, empty, refused or disowned is not kept as if it were whole.
     *
     * @param bool $notified The agent was answering the platform, not a person: it may have nothing to add.
     */
    private function keep(ConversationEntity $conversation, ConversationMessageEntity $message, ClaudeStreamReader $reader, int &$nudges, bool $notified): void
    {
        $why = $reader->stopReason();
        if ($why === 'refusal') {
            // Whatever was written before the refusal is not an answer, and its calls are not to be run.
            $this->logger->warning('The model refused to answer', ['category' => $reader->stopDetails()['category'] ?? null]);
            throw new RuntimeException('Le modèle a refusé de répondre à cette demande, pour des raisons de sécurité. Modifiez votre message, ou choisissez un autre modèle.');
        }
        $cut = in_array($why, ['max_tokens', 'model_context_window_exceeded'], true);
        $blocks = self::usable($reader->blocks(), $cut);
        $says = array_any($blocks, static fn(array $b): bool => ($b['type'] ?? '') === 'text' ? trim((string) ($b['text'] ?? '')) !== '' : !in_array($b['type'] ?? '', ['thinking', 'redacted_thinking', 'fallback', 'compaction'], true));
        $empty = !$says && $why !== 'stopped';
        $nudge = $cut ? self::CUT : ($empty && !$notified ? self::EMPTY : null);
        if ($nudge !== null && ++$nudges > self::MAX_NUDGES) {
            throw new RuntimeException($cut
                ? 'Ma réponse dépasse la longueur possible en une fois. Demandez-moi une partie à la fois.'
                : 'Ma réponse est restée vide. Ce qui est fait est gardé : écrivez-moi pour continuer.');
        }
        $this->inThread($conversation, function () use ($conversation, $message, $reader, $blocks, $why, $empty, $nudge): void {
            if ($empty && $nudge !== null) {
                $this->drop($message);
            } else {
                $message->finish($empty ? [] : $blocks, $why === 'stopped' ? MessageStatus::STOPPED : MessageStatus::COMPLETE, $this->model($conversation)->getModelKey(), $reader->inputTokens(), $reader->outputTokens(), $why);
                foreach ($blocks as $block) {
                    if (($block['type'] ?? '') === 'tool_use' && $reader->isUnreadable((string) ($block['id'] ?? ''))) {
                        $call = new ConversationToolCallEntity($message, (string) $block['id'], (string) ($block['name'] ?? ''), [], false);
                        $call->complete(self::UNREADABLE, true);
                        $this->em->persist($call);
                    }
                }
                $this->em->flush();
                if ($empty) {
                    $this->events->append($conversation, 'message-gone', ['message_id' => (string) $message->getId()]);
                }
            }
            if ($nudge !== null) {
                $this->tell($conversation, $nudge);
            }
        });
        if ($nudge === null) {
            $nudges = 0;
        }
    }

    /**
     * What can be kept of an answer and sent back: neither the block that was cut, nor, when another model took over
     * after a refusal, the calls and the reasoning of the first one.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function usable(array $blocks, bool $cut): array
    {
        $waiting = self::withoutResult($blocks);
        $handed = array_find_key(array_reverse($blocks, true), static fn(array $b): bool => ($b['type'] ?? '') === 'fallback') ?? -1;
        $last = array_key_last($blocks);
        $kept = [];
        foreach ($blocks as $i => $block) {
            $type = $block['type'] ?? '';
            if ($i < $handed && (in_array($type, ['tool_use', 'thinking', 'redacted_thinking', 'connector_text'], true) || isset($waiting[$i]))) {
                continue;
            }
            if ($cut && (isset($waiting[$i]) || ($i === $last && in_array($type, ['tool_use', 'thinking', 'redacted_thinking'], true)))) {
                continue;
            }
            $kept[] = $block;
        }

        return $kept;
    }

    /** What a step took, on its answer and on the work, which has moved on: its next cut is a first one. */
    private function paid(string $id, ConversationMessageEntity $message, float $before, bool $answered = false): void
    {
        $credits = $this->meter->spent() - $before;
        if ($credits > 0.0) {
            $this->chargeMessage($message, $credits);
            $this->chargeHome($message->getConversation(), $credits);
        }
        $this->works->advanced($id, $credits, $answered);
    }

    /** What a helper takes is what the answer that called it costs, and the work it is a part of. */
    private function chargeHome(ConversationEntity $conversation, float $credits): void
    {
        $call = $conversation->getDelegatedBy();
        if ($call !== null) {
            $this->chargeMessage($call->getMessage(), $credits);
            $this->works->spent($call->getConversation(), $credits);
        }
    }

    private function chargeMessage(ConversationMessageEntity $message, float $credits): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE conversation_message SET credits = credits + ? WHERE id = ?',
            [$credits, $message->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** An answer that is not one: it leaves the thread, and the page. */
    private function drop(ConversationMessageEntity $message): void
    {
        [$conversation, $id] = [$message->getConversation(), (string) $message->getId()];
        $this->em->remove($message);
        $this->em->flush();
        $this->events->append($conversation, 'message-gone', ['message_id' => $id]);
    }

    /** Ends or suspends a work, and says so. False: something new came at the last moment, it goes on. */
    private function end(string $id, ConversationEntity $conversation, WorkStatus $status, ?string $asked): bool
    {
        $conversation->touch();
        $this->em->flush();
        if (!$this->works->settle($id, $status, $asked)) {
            return false;
        }
        // Stopped by another than its creator: the page says who, and the bell tells them if they are away.
        $by = $status === WorkStatus::STOPPED ? $this->limits->stoppedBy($conversation->getWorkspace()->getId()) : null;
        $this->events->append($conversation, 'finish', ['status' => $status === WorkStatus::DONE ? 'complete' : $status->value] + ($by === null ? [] : ['by' => $by]));
        if ($by !== null) {
            $this->works->news($conversation);
        }

        return true;
    }

    /** Plain SQL: a write that failed has closed the entity manager. */
    private function fail(string $id, ConversationEntity $conversation, Throwable $e): void
    {
        if (!$e instanceof InsufficientCreditsException) {
            $this->logger->error('A work of the agent failed', ['work' => $id, 'exception' => $e]);
        }
        $db = $this->em->getConnection();
        $thread = $conversation->getId()->getValue()->getBytes();
        $db->executeStatement("UPDATE conversation_message SET status = 'failed', finished_at = NOW() WHERE conversation_id = ? AND status = 'streaming'", [$thread], [ParameterType::BINARY]);
        $db->executeStatement(
            "UPDATE conversation_tool_call SET status = 'failed', result = ? WHERE conversation_id = ? AND status = 'running' AND decided_at IS NULL",
            [json_encode(self::INTERRUPTED, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $thread],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->works->fail($id);
        $this->events->append($conversation, 'error', ['message' => $this->readable($e)] + ($e instanceof InsufficientCreditsException ? ['code' => $e->member ? 'member_credits_exhausted' : 'credits_exhausted'] : []));
        $this->events->append($conversation, 'finish', ['status' => 'failed']);
    }

    /** One stream of the model, read to its end or to the stop of the creator. */
    private function read(ConversationEntity $conversation, ConversationMessageEntity $message): ClaudeStreamReader
    {
        $id = (string) $message->getId();
        $this->pending = '';
        $this->lastDelta = microtime(true);
        $this->pendingThinking = '';
        $this->lastThinkingDelta = microtime(true);
        $serverTools = [];
        $reader = new ClaudeStreamReader(function (string $text) use ($conversation, $id): void {
            // Flush any buffered thinking before text begins so UI transitions cleanly.
            $this->thinkingDelta($conversation, $id);
            $this->pending .= $text;
            if (strlen($this->pending) >= self::DELTA_BYTES || microtime(true) - $this->lastDelta >= self::DELTA_SECONDS) {
                $this->delta($conversation, $id);
            }
        }, function (string $toolUseId, string $name, string $partial) use ($conversation, $id): void {
            // Shown in the canvas as it is written; the tool itself runs only once its input is complete.
            if (!in_array($name, self::STREAMED_TOOLS, true) || microtime(true) - $this->lastToolInput < self::TOOL_INPUT_SECONDS) {
                return;
            }
            $this->lastToolInput = microtime(true);
            $this->events->append($conversation, 'tool-input-delta', ['message_id' => $id, 'tool_use_id' => $toolUseId, 'name' => $name, 'partial' => $partial]);
        }, function (string $toolUseId, string $name) use ($conversation, $id, &$serverTools): void {
            if ($toolUseId === '' || $name === '') {
                return;
            }
            $this->thinkingDelta($conversation, $id);
            // Looking for a tool is told while it lasts; it is not a step of the work.
            if ($name !== ConversationToolbox::SEARCH) {
                $serverTools[] = ['tool_use_id' => $toolUseId, 'name' => $name];
                $this->events->append($conversation, 'tool-call', ['tool_use_id' => $toolUseId, 'name' => $name, 'server' => true]);
            }
            $this->events->append($conversation, 'progress', ['message_id' => $id, 'focus' => self::autoFocus($name, [])]);
        }, function (string $thinking) use ($conversation, $id): void {
            $this->pendingThinking .= $thinking;
            if (strlen($this->pendingThinking) >= self::DELTA_BYTES || microtime(true) - $this->lastThinkingDelta >= self::DELTA_SECONDS) {
                $this->thinkingDelta($conversation, $id);
            }
        });

        $model = $this->model($conversation);
        $openRouter = $model->getProvider() === 'openrouter';
        if (!$this->relay->isConfigured($openRouter)) {
            throw new RuntimeException($openRouter ? "OpenRouter n'est pas configuré sur cette plateforme." : "Claude n'est pas configuré sur cette plateforme.");
        }
        $ask = fn(): StreamedResponse => $this->relay->stream(
            // The thread as it was when this answer began: what comes while it is written is for the next one.
            json_encode($this->body($conversation, $message->getPosition()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $openRouter,
            $openRouter ? [] : self::ANTHROPIC_BETAS,
        );
        $response = null;
        try {
            // Its files, then its sandbox, may be lost over there: both are given again.
            for ($lost = 0;; $lost++) {
                $response = $ask();
                if ($response->getStatusCode() === 200) {
                    break;
                }
                $error = self::errorOf($response);
                if ($openRouter || $lost === 2 || !$this->isLostThere($conversation, $response->getStatusCode(), $error['message'])) {
                    throw self::refused($model->getLabel(), $response, $error);
                }
            }
            $reader->read($response->chunks());
        } catch (RequestInterrupted) {
            // What was written stays; a tool call half written does not.
            $reader->stop();
        } catch (ResponseTooLargeException $e) {
            throw $e;
        } catch (OutboundRequestException $e) {
            // The address is the platform's own: a name that is not found is the network cut, not an address refused (seen 24/12/2026).
            throw new AnswerInterrupted($e->getMessage(), previous: $e);
        } finally {
            $response?->cancel();
        }
        if (in_array($reader->stopReason(), ['schema_enforcement_failed', 'server_timeout'], true)) {
            throw new AnswerInterrupted('The answer ended with ' . $reader->stopReason());
        }
        if (!$openRouter && $reader->containerId() !== null) {
            $conversation->rememberContainer($reader->containerId());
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
        $this->events->append($conversation, 'message-meta', [
            'message_id' => $id,
            'model' => $model->getModelKey(),
            'citations' => $meta['citations'],
            'compacted' => $meta['compacted'],
        ]);

        return $reader;
    }

    /** Whether the provider refused a request because it lost what this thread had there: it is then forgotten here too. */
    private function isLostThere(ConversationEntity $conversation, int $status, string $why): bool
    {
        if (!in_array($status, [400, 404], true)) {
            return false;
        }
        if (preg_match('/\bfile_[A-Za-z0-9]/', $why) === 1) {
            $this->attachments->forgetCopies($conversation->home());

            return true;
        }
        if ($conversation->getContainerId() === null || stripos($why, 'container') === false) {
            return false;
        }
        $conversation->clearContainer();
        $this->em->flush();

        return true;
    }

    /** What an answer made in its sandbox comes back here, and under it on the page: for a helper, where it was asked to help. */
    private function handOver(ConversationMessageEntity $answer): void
    {
        $made = ConversationResource::extractMetadata($answer->getContent())['generated_files'];
        if ($made !== []) {
            $this->attachments->keepProduced($answer, $made);
            $this->showFiles([$answer->getConversation()->getDelegatedBy()?->getMessage() ?? $answer]);
        }
    }

    /**
     * A work is over: the files it made are side by side under its last words, each one once, as it was last made. The
     * creator does not look for them from step to step, nor takes a draft for the right one.
     *
     * @param list<ConversationMessageEntity> $rows
     */
    private function gather(ConversationEntity $conversation, array $rows): void
    {
        $asked = array_find_key(array_reverse($rows, true), static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::USER && !$m->isToolResults());
        $turn = array_slice($rows, ($asked ?? -1) + 1);
        $last = array_find(array_reverse($turn), static fn(ConversationMessageEntity $m): bool => self::isAnswer($m) && self::hasBlockType($m->getContent(), 'text'));
        if ($last === null || $conversation->getDelegatedBy() !== null) {
            return;
        }
        $made = $changed = [];
        foreach ($this->filesOf($conversation) as $file) {
            if ($file->getProducedAs() === null || $file->isInternal() || !in_array($file->getMessage(), $turn, true)) {
                continue;
            }
            $draft = $made[$file->getName()] ?? null;
            if ($draft !== null) {
                $draft->producedAs('check:' . $draft->getProducedAs());
            }
            $made[$file->getName()] = $file;
            if ($file->getMessage() !== $last) {
                $changed[(string) $file->getMessage()->getId()] = $file->getMessage();
                $file->attachTo($last);
            }
        }
        if ($changed !== []) {
            $this->em->flush();
            $this->showFiles([...array_values($changed), $last]);
        }
    }

    /** @param list<ConversationMessageEntity> $answers Of one thread: the page is told the files each one has now. */
    private function showFiles(array $answers): void
    {
        foreach ($answers as $answer) {
            $thread = $answer->getConversation();
            $files = $this->filesOf($thread);
            $this->events->append($thread, 'message-meta', [
                'message_id' => (string) $answer->getId(),
                'generated_files' => ConversationResource::generatedFileViews(
                    (string) $thread->getWorkspace()->getId(),
                    (string) $thread->getId(),
                    ConversationResource::extractMetadata($answer->getContent())['generated_files'],
                    array_map(self::fileView(...), array_values(array_filter($files, static fn(ConversationAttachmentEntity $f): bool => $f->getMessage() === $answer))),
                    array_map(static fn(ConversationAttachmentEntity $f): string => (string) $f->getProducedAs(), $files),
                ),
            ]);
        }
    }

    /** @return array{message:string,code:string} */
    private static function errorOf(StreamedResponse $response): array
    {
        $error = json_decode($response->body(), true)['error'] ?? null;

        return [
            'message' => is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '',
            'code' => is_array($error) && is_string($error['details']['error_code'] ?? null) ? $error['details']['error_code'] : '',
        ];
    }

    /**
     * An answer that is not 200. The provider says whether the same request may succeed later; when it does not, a
     * trouble of its own or too many requests may, a wrong request or a spending limit never.
     *
     * @param array{message:string,code:string} $error
     */
    private static function refused(string $model, StreamedResponse $response, array $error): RuntimeException
    {
        $status = $response->getStatusCode();
        $why = $model . ' a répondu ' . $status . ($error['message'] !== '' ? " : {$error['message']}" : '.');
        $said = strtolower($response->getHeaderLine('x-should-retry'));
        $again = in_array($said, ['true', 'false'], true) ? $said === 'true' : $status >= 500 || in_array($status, [408, 409, 429], true);
        if (!$again || $error['code'] === 'enforced_spend_limit_reached') {
            return new RuntimeException($why);
        }
        $after = $response->getHeaderLine('retry-after');

        return new AnswerInterrupted($why, is_numeric($after) ? max(0.0, (float) $after) : null);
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
     * The instructions of the agent, the same for everyone and at every answer: what changes is told in the thread (ConversationContext).
     *
     * @param bool $sandbox As for ConversationToolbox::definitions().
     */
    private function instructions(bool $sandbox, bool $advised = false): string
    {
        $prompts = $this->root . '/resources/prompts/';

        return file_get_contents($prompts . 'createur.md') . "\n" . ($sandbox
            ? str_replace('{outils}', implode(', ', ConversationToolbox::ON_DEMAND) . '.', (string) file_get_contents($prompts . 'createur-bac-a-sable.md'))
            : self::NO_SANDBOX) . ($advised ? self::ADVICE : '');
    }

    /** Those of the voice, whose part is another: it answers, and asks the agent for the rest. It starts without the thread: with all there is to know of the moment. */
    public function systemPromptFor(ConversationEntity $conversation): string
    {
        $moment = [['type' => ConversationContext::BLOCK, 'text' => $this->context->whole($conversation, $conversation->getOwner())]];

        return file_get_contents($this->root . '/resources/prompts/createur-voix.md') . "\n\n" . implode('', array_column(self::marked('contexte_demobox', $moment), 'text'));
    }

    /**
     * @param int $before Only what was in the thread before this position.
     * @return array<string,mixed>
     */
    private function body(ConversationEntity $conversation, int $before): array
    {
        $model = $this->model($conversation);
        $openRouter = $model->getProvider() === 'openrouter';
        $adviser = $openRouter ? null : $this->llm?->adviserOf($model);
        $systemText = $this->instructions(!$openRouter, $adviser !== null);
        $history = $this->history($conversation, $this->timeline($conversation, $before), $openRouter);

        $body = [
            'model' => $model->getModelKey(),
            'max_tokens' => self::maxTokensFor($model),
            'system' => $openRouter
                ? $systemText
                // Covers the tools too, which come first: the same for every thread of every company.
                : [['type' => 'text', 'text' => $systemText, 'cache_control' => self::KEPT_AN_HOUR]],
            'messages' => $openRouter ? $history : self::cached($history),
            'stream' => true,
        ];
        if (!$openRouter) {
            $sandbox = $conversation->getContainerId();
            $body['container'] = ($sandbox === null ? [] : ['id' => $sandbox]) + ['skills' => self::SKILLS];
        }
        // A request the model refuses by mistake is taken over by another one, in the same answer.
        if (!$openRouter && preg_match(self::FALLBACK_MODELS, $model->getModelKey()) === 1) {
            $body['fallbacks'] = 'default';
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
            // The whole thread at the same provider, which reads again what it kept at a fraction of the price.
            $body['session_id'] = (string) $conversation->getId();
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
                        // Before the length from which a model costs more.
                        'trigger' => ['type' => 'input_tokens', 'value' => (int) min(140_000, 0.9 * (CreditMeter::LONG_PROMPT[$model->getModelKey()] ?? INF))],
                        'pause_after_compaction' => false,
                        'instructions' => AgentRuntime::SUMMARY . self::STILL_THERE,
                    ],
                ],
            ];
        }
        $tools = $this->toolbox->definitions(sandbox: !$openRouter);
        if (!$openRouter) {
            $tools = array_map(
                static fn(array $tool): array => in_array((string) ($tool['name'] ?? ''), self::STREAMED_TOOLS, true)
                    ? $tool + ['eager_input_streaming' => true]
                    : $tool,
                $tools,
            );
            $tools = [...$tools, ...self::SERVER_TOOLS, ...($adviser === null ? [] : [self::ADVISER + ['model' => $adviser]])];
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
     * @param list<ConversationMessageEntity> $rows As timeline() gives them.
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    private function history(ConversationEntity $conversation, array $rows, bool $openRouter): array
    {
        $model = $this->model($conversation)->getModelKey();
        $files = $byId = [];
        foreach ($this->filesOf($conversation->home()) as $file) {
            $byId[(string) $file->getId()] = $file;
            // Those the agent made are under its answer: it made them, it does not read them.
            if ($file->getMessage() !== null && $file->getProducedAs() === null) {
                $files[(string) $file->getMessage()->getId()][] = $file;
            }
        }
        $entries = [];
        $summary = $openRouter ? array_find(array_reverse($rows), static fn(ConversationMessageEntity $m): bool => ($m->getContent()[0]['type'] ?? '') === 'summary')?->getContent()[0] : null;
        if ($summary !== null) {
            $rows = array_slice($rows, array_find_key($rows, static fn(ConversationMessageEntity $m): bool => $m->getPosition() === $summary['until']) ?? 0);
            $entries[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => "Résumé du début de cette conversation :\n\n" . self::unmarked((string) $summary['text'])]]];
        }
        $answer = array_find(array_reverse($rows), self::isAnswer(...));
        $given = array_map('strval', array_merge(...array_map(static fn(ConversationMessageEntity $m): array => array_column($m->getContent(), 'tool_use_id'), $rows)));
        foreach ($rows as $message) {
            // The files first, then the words about them.
            $read = [];
            foreach ($files[(string) $message->getId()] ?? [] as $file) {
                $read = [...$read, ...$this->attachments->blocks($file, !$openRouter)];
            }
            // Never in the mouth of the model: it would believe it said it. The voice, which speaks of « l'agent », is another one.
            $aloud = $message->isSpoken() && !self::hasBlockType($message->getContent(), 'tool_use');
            if ($aloud || $message->getRole() === MessageRole::SYSTEM || ($message->getRole() === MessageRole::ASSISTANT && $message->getModel() === null)) {
                $told = $aloud ? [['type' => 'text', 'text' => 'L\'assistant vocal a dit au créateur :'], ...$message->getContent()] : $message->getContent();
                $entries[] = ['role' => 'user', 'content' => [...$read, ...self::marked($message->isContext() ? 'contexte_demobox' : 'notification_demobox', $told)]];
                continue;
            }
            if ($message->getRole() === MessageRole::ASSISTANT && !self::isAnswer($message)) {
                continue;
            }
            $content = $message->getRole() === MessageRole::USER
                ? self::fromOutside($message->getContent(), $message->getConversation()->getDelegatedBy() === null)
                : $message->getContent();
            // A tool of the provider that never gave its result goes back only where the provider takes it up again: at
            // the end, and for the agent itself, not for each of its helpers.
            if (self::isAnswer($message) && !($message === $answer && $message->getConversation() === $conversation && self::waitsForServer($message))) {
                $content = array_values(array_diff_key($content, self::withoutResult($content, $given)));
            }
            // A file named in the thread, or in a result, is given as the provider has it today.
            $today = function (array $block) use ($byId, $openRouter, &$today): array {
                if (($block['type'] ?? '') === 'tool_result' && is_array($block['content'] ?? null)) {
                    return ['content' => array_map($today, $block['content'])] + $block;
                }
                if (!in_array($block['type'] ?? '', self::GIVES_FILES, true)) {
                    return $block;
                }
                $file = $byId[(string) ($block['attachment_id'] ?? '')] ?? null;
                $copy = $openRouter || $file === null ? null : $this->attachments->providerCopy($file);

                return match (true) {
                    // The other providers have no copy of a file: they are given the picture itself.
                    $openRouter && $file !== null && $block['type'] === 'look' => array_last($this->attachments->blocks($file)),
                    $copy === null => ['type' => 'text', 'text' => '(Ce fichier n\'est plus dans le bac à sable.)'],
                    $block['type'] === 'container_upload' => ['type' => 'container_upload', 'file_id' => $copy],
                    default => ['type' => $file?->getKind() === 'pdf' ? 'document' : 'image', 'source' => ['type' => 'file', 'file_id' => $copy]],
                };
            };
            $content = [...$read, ...array_map($today, $content)];
            // A tool called without arguments was {}: stored and read back, it is []. Claude wants an object.
            $content = array_map(
                static fn(array $block): array => in_array($block['type'] ?? '', ['tool_use', 'server_tool_use', 'mcp_tool_use'], true) && ($block['input'] ?? []) === []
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
                // What only the first provider reads (its own tools, compaction, a change of model) stays behind.
                $content = array_values(array_map(
                    static fn(array $block): array => array_diff_key($block, ['citations' => 1]),
                    array_filter($content, static fn(array $block): bool => in_array($block['type'] ?? '', ['text', 'image', 'document', 'tool_use', 'tool_result', 'thinking', 'redacted_thinking'], true)),
                ));
            }
            $entries[] = ['role' => $message->getRole()->value, 'content' => $content, 'paused' => $message->getStopReason() === 'pause_turn'];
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
     * What the platform tells the agent, on the side of the user but marked: nobody asked for it, and it approves
     * nothing. The mark cannot be closed from inside, whatever a title or a result holds.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array{type:string,text:string}>
     */
    public static function marked(string $mark, array $blocks): array
    {
        $text = trim(implode("\n\n", array_column(array_filter($blocks, static fn(array $b): bool => in_array($b['type'] ?? '', ['text', ConversationContext::BLOCK], true)), 'text')));

        return $text === '' ? [] : [['type' => 'text', 'text' => "<{$mark}>\n" . str_replace('<', '&lt;', $text) . "\n</{$mark}>"]];
    }

    /** The words of anyone else, a page, a file, an app or the creator: a mark of the platform written there is only text. */
    public static function unmarked(string $text): string
    {
        return (string) preg_replace('~<(?=\s*\\\\?/?\s*(?:contexte_demobox|notification_demobox|travail_confie|contenu_du_fichier)\b)~i', '&lt;', $text);
    }

    /**
     * The blocks of a message of the creator's side, with what tools brought back, none of which can speak for the platform.
     *
     * @param list<array<string,mixed>> $blocks
     * @param bool $words Its own text too. Not in the thread of a helper, where the platform is the one who speaks.
     * @return list<array<string,mixed>>
     */
    private static function fromOutside(array $blocks, bool $words = true): array
    {
        return array_map(static function (array $block) use ($words): array {
            if ($words && is_string($block['text'] ?? null)) {
                $block['text'] = self::unmarked($block['text']);
            }
            if (($block['type'] ?? '') === 'tool_result') {
                $block['content'] = is_array($block['content'] ?? null) ? self::fromOutside($block['content']) : self::unmarked((string) ($block['content'] ?? ''));
            }

            return $block;
        }, $blocks);
    }

    /**
     * What is read at every answer is kept by the provider: up to the last words said to the agent an hour, the creator
     * takes their time; from there to the end, which the next step of the work reads, five minutes.
     *
     * @param list<array{role:string,content:list<array<string,mixed>>}> $history
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    public static function cached(array $history): array
    {
        if ($history === []) {
            return [];
        }
        $words = array_find_key(array_reverse($history, true), static fn(array $m): bool => $m['role'] === 'user' && self::hasBlockType($m['content'], 'text'));
        $end = array_key_last($history);
        // The longer one comes first, and takes the place of the other when they meet.
        foreach (array_filter([$end => ['type' => 'ephemeral'], $words ?? $end => self::KEPT_AN_HOUR], static fn(int $i): bool => $history[$i]['role'] === 'user', ARRAY_FILTER_USE_KEY) as $i => $kept) {
            $history[$i]['content'][array_key_last($history[$i]['content'])]['cache_control'] = $kept;
        }

        return $history;
    }

    /**
     * The pictures of the latest result that has some (`preview_keys`: a page captured, a media imported, the frames of
     * a recording) are given to the model as pictures, so that it looks at what it made. The older results keep their
     * JSON alone (no token bloat).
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
     * One API message per side, in turn. An answer the provider paused and its continuation go back as they came;
     * elsewhere, the signed reasoning of an answer does not survive being joined to another.
     *
     * @param list<array{role:string,content:list<array<string,mixed>>,paused?:bool}> $entries
     * @return list<array{role:string,content:list<array<string,mixed>>}>
     */
    public static function mergeRoleEntries(array $entries): array
    {
        $history = [];
        $paused = false;
        foreach ($entries as $entry) {
            $role = $entry['role'];
            $content = $entry['content'];
            if ($content === []) {
                continue;
            }
            $last = array_key_last($history);
            if ($last === null || $history[$last]['role'] !== $role) {
                $history[] = ['role' => $role, 'content' => $content];
            } elseif ($role === 'user' || $paused || !self::hasBlockType($history[$last]['content'], 'thinking', 'redacted_thinking', 'tool_use')) {
                $history[$last]['content'] = [...$history[$last]['content'], ...$content];
            } else {
                $history[$last]['content'] = [...self::stripThinkingBlocks($history[$last]['content']), ...self::stripThinkingBlocks($content)];
            }
            $paused = $entry['paused'] ?? false;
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

    /**
     * Runs the calls of an answer that have not run yet, one after the other, until the creator stops or pauses the
     * work. Each is written as running before it starts: a process that dies in the middle leaves the trace of it, and
     * nothing that may have acted starts again by itself.
     *
     * @param array{error:string}|null $instead What the calls left get instead of running, when the creator stopped the work.
     */
    private function tools(string $id, int $start, ConversationEntity $conversation, UserEntity $user, ConversationMessageEntity $answer, ?array $instead = null): void
    {
        $calls = [];
        foreach ($this->callsOf($answer) as $call) {
            $calls[$call->getToolUseId()] = $call;
        }
        foreach (self::usesOf($answer) as $block) {
            $call = $calls[(string) ($block['id'] ?? '')] ?? null;
            if ($call !== null && ($call->getStatus() !== ToolCallStatus::RUNNING || $call->getDecidedAt() !== null)) {
                continue;
            }
            $name = (string) ($block['name'] ?? '');
            $input = $this->toolbox->read($name, is_array($block['input'] ?? null) ? $block['input'] : []);
            // One that only looks starts again, and one for helpers too: it was cut before any of them existed.
            if ($call !== null && ($instead !== null || !(in_array($name, SubAgents::CALLS, true) || $this->toolbox->isReadOnly($name, $input)))) {
                $this->settled($call, $user, self::INTERRUPTED);
                continue;
            }
            if ($call === null && ($instead ??= $answer->getPosition() <= $start ? self::LEFT_BEHIND : null) !== null) {
                $call = new ConversationToolCallEntity($answer, (string) ($block['id'] ?? ''), $name, $input, false);
                $this->em->persist($call);
                $this->settled($call, $user, $instead);
                continue;
            }
            if ($this->works->asked($id) !== null) {
                return;
            }
            $before = $this->meter->spent();
            [$input, $nothing] = $call === null ? $this->toolbox->shown($name, $conversation, $input) : [$input, null];
            $call ??= new ConversationToolCallEntity(
                $answer,
                (string) ($block['id'] ?? ''),
                $name,
                $input,
                $nothing === null && $conversation->getDelegatedBy() === null && $this->toolbox->needsConfirmation($name, $conversation, $input),
            );
            if ($nothing === null) {
                $this->call($conversation, $user, $answer, $call);
            } else {
                $this->em->persist($call);
                $this->settled($call, $user, ['error' => $nothing]);
            }
            $this->paid($id, $answer, $before);
        }
        // The answer took this long, its tools included.
        $answer->ended();
        $this->em->flush();
    }

    /** One call: shown as a card when it needs the click of the creator, run otherwise. */
    private function call(ConversationEntity $conversation, UserEntity $user, ConversationMessageEntity $answer, ConversationToolCallEntity $call): void
    {
        [$name, $input, $messageId] = [$call->getName(), $call->getInput(), (string) $answer->getId()];
        $this->em->persist($call);
        if ($call->isPending()) {
            $issue = $this->toolbox->publicationIssue($name, $conversation, $input);
            if ($issue !== null) {
                $this->settled($call, $user, ['error' => $issue, 'shown' => $issue]);

                return;
            }
            $this->em->flush();
            $this->events->append($conversation, 'confirmation', $this->callView($call));

            return;
        }
        $this->em->flush();
        // A helper acts in the thread it helps, with less than the agent may do.
        $home = $conversation->home();
        $refused = $home === $conversation ? null : $this->toolbox->refusedToHelpers($name, $home, $input, $conversation->getDelegatedBy()?->getName() === ReviewTool::NAME);
        if ($refused !== null) {
            $this->settled($call, $user, ['error' => $refused]);

            return;
        }
        if (in_array($name, SubAgents::CALLS, true)) {
            $this->share($call, $user);

            return;
        }
        if ($name === 'update_progress') {
            [$result, $failed] = $this->toolbox->call($name, $conversation, $user, $input);
            $call->complete($result, $failed);
            $this->em->flush();
            $sanitized = UpdateProgressTool::sanitize($input);
            if ($sanitized !== []) {
                $this->events->append($conversation, 'progress', ['message_id' => $messageId] + $sanitized);
            }

            return;
        }
        $this->events->append($conversation, 'progress', [
            'message_id' => $messageId,
            'focus' => self::autoFocus($name, $input),
        ]);
        $this->events->append($conversation, 'tool-call', ['tool_use_id' => $call->getToolUseId(), 'name' => $name, 'input' => $input]);
        // Each has its own browser.
        [$result, $failed] = $this->toolbox->call($name, $name === CloudBrowserTool::NAME ? $conversation : $home, $user, $input);
        $call->complete($result, $failed);
        $this->audit($call, $user);
        $this->em->flush();
        $this->events->append($conversation, 'tool-result', $this->callView($call));
    }

    /** Gives the parts of a work to helpers. The call stays open until their reports (gatherReports). */
    private function share(ConversationToolCallEntity $call, UserEntity $user): void
    {
        [$conversation, $answer] = [$call->getConversation(), $call->getMessage()];
        if ($this->limit($conversation, $user, []) !== null) {
            // Each would only say that it has nothing left to work with.
            $this->settled($call, $user, self::PAST_LIMIT);

            return;
        }
        $this->events->append($conversation, 'progress', ['message_id' => (string) $answer->getId(), 'focus' => self::autoFocus($call->getName(), $call->getInput())]);
        // The other calls of this answer, as a helper reads them: what is not done yet is not for it.
        $others = array_diff_key(
            array_fill_keys(array_column(self::usesOf($answer), 'id'), ['type' => 'tool_result', 'content' => 'L\'agent s\'en occupe lui-même.', 'is_error' => false]),
            [$call->getToolUseId() => 1],
        );
        foreach ($this->callsOf($answer) as $other) {
            if (isset($others[$other->getToolUseId()])) {
                $others[$other->getToolUseId()] = $this->resultBlock($other);
            }
        }
        $given = array_map(static fn(string $id, array $result): array => ['tool_use_id' => $id] + $result, array_keys($others), $others);
        try {
            $this->inThread($conversation, function () use ($call, $user, $given, $conversation): void {
                $this->helpers->start($call, $user, $given, $this->model($conversation)->getProvider() !== 'openrouter');
                // Written with them: none can be ahead of it on the page.
                $this->events->append($conversation, 'tool-call', $this->callView($call));
            });
        } catch (RuntimeException $e) {
            $this->settled($call, $user, ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string,string> $why A call that ends without having run, or without anyone knowing how it went. */
    private function settled(ConversationToolCallEntity $call, UserEntity $user, array $why): void
    {
        $call->complete($why, true);
        $this->audit($call, $user, $why === self::INTERRUPTED);
        $this->em->flush();
        $this->events->append($call->getConversation(), 'tool-result', $this->callView($call));
    }

    /**
     * What the agent is doing, in a few plain words, for the line shown while it works.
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
            ConversationToolbox::SEARCH => 'Choix du bon outil…',
            'advisor' => 'Demande d\'un second avis à un modèle plus fort…',
            DelegateTool::NAME => 'Des aides travaillent en même temps…',
            ReviewTool::NAME => 'Relecture du résultat par un regard neuf…',
            'web_search' => 'Recherche d\'informations sur le web…',
            'web_fetch' => 'Lecture d\'une page web…',
            'code_execution', 'bash_code_execution' => 'Fichiers et calculs en cours…',
            'text_editor_code_execution' => 'Écriture d\'un fichier…',
            'memory' => match ((string) ($input['command'] ?? '')) {
                'create', 'str_replace', 'insert', 'rename' => 'Enregistrement dans la mémoire de l\'entreprise…',
                'delete' => 'Effacement d\'une note de l\'entreprise…',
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
            'draft_roleplay_from_sop' => 'Préparation de la mise en situation orale depuis la procédure…',
            'draft_webinar' => 'Préparation du conducteur et du tunnel webinaire…',
            'generate_music' => 'Composition de la bande-son originale…',
            'fetch_stock_media' => 'Sélection de photos réelles…',
            'ask_questions' => 'Préparation de quelques questions…',
            'propose_plan' => 'Préparation du plan…',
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
            ChromeBrowserTool::NAME => 'Pilotage de votre Chrome (groupe DemoBox)…',
            CloudBrowserTool::NAME => match ((string) ($input['action'] ?? '')) {
                'open' => 'Ouverture de ' . (parse_url((string) ($input['url'] ?? ''), PHP_URL_HOST) ?: 'la page') . '…',
                'type', 'choose' => 'Saisie sur la page…',
                default => 'Navigation sur le web…',
            },
            'edit_video' => 'Retouche de la vidéo et des effets visuels…',
            'retouch_in_openscreen' => 'Envoi des retouches au poste de montage…',
            'create_training_request' => 'Création de la demande de tutoriel…',
            'get_job_status' => 'Vérification de l\'avancement…',
            'update_scenario' => 'Mise à jour du scénario…',
            'start_rehearsal' => 'Lancement de la répétition…',
            'write_document' => 'Rédaction du document…',
            'read_document' => 'Lecture du document…',
            OpenInSandboxTool::NAME => 'Ouverture du fichier…',
            LookAtFilesTool::NAME => 'Relecture du fichier…',
            'edit_document' => 'Correction du document…',
            'search_conversations' => 'Recherche dans vos conversations…',
            'withdraw_card' => 'Retrait d\'une carte…',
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

    /** The results of every tool of an answer, as the next user message. A card nobody clicked yet says so. */
    private function toolResults(ConversationMessageEntity $answer): void
    {
        $this->inThread($answer->getConversation(), function () use ($answer): void {
            $results = $uploads = [];
            foreach ($this->callsOf($answer) as $call) {
                // A click may have settled it since it was read: from here on, it waits for us (clicked).
                $this->em->refresh($call);
                $result = $this->resultBlock($call);
                $files = array_map(
                    static fn(string $file): array => ['type' => self::GIVES_FILES[$call->getName()] ?? '', 'attachment_id' => $file],
                    $call->getStatus() === ToolCallStatus::DONE ? array_column($call->getResult()['files'] ?? [], 'attachment_id') : [],
                );
                if ($call->getName() === OpenInSandboxTool::NAME) {
                    $uploads = [...$uploads, ...$files];
                } elseif (isset(self::GIVES_FILES[$call->getName()]) && $files !== []) {
                    $result['content'] = [['type' => 'text', 'text' => $result['content']], ...$files];
                }
                $results[] = $result;
            }
            if ($answer->getStatus() === MessageStatus::WAITING) {
                $answer->markStatus(MessageStatus::COMPLETE);
            }
            // A file of the sandbox can only go beside the results, and that ends the turn of the model: a command it
            // asked its sandbox at the same time can no longer run. It asks again, with the file there.
            $never = $uploads === [] ? [] : self::withoutResult($answer->getContent());
            if ($never !== []) {
                foreach (array_intersect_key($answer->getContent(), $never) as $block) {
                    $this->events->append($answer->getConversation(), 'message-gone', ['message_id' => (string) $answer->getId(), 'tool_use_id' => $block['id']]);
                }
                $answer->rewrite(array_values(array_diff_key($answer->getContent(), $never)));
            }
            $this->message($answer->getConversation(), MessageRole::USER, [...$results, ...$uploads]);
        });
    }

    /** @return array<string,mixed> */
    private function resultBlock(ConversationToolCallEntity $call): array
    {
        $res = match ($call->getStatus()) {
            ToolCallStatus::PENDING => self::STILL_WAITING + ['card' => $call->getToolUseId()],
            ToolCallStatus::RUNNING => self::CLICK_RUNNING,
            ToolCallStatus::DELEGATED => self::HELPERS_WORK,
            default => $call->getResult() ?? [],
        };
        // The click first: MySQL gives the keys of a JSON object back in an order of its own.
        $res = isset($res['confirmed']) ? ['confirmed' => $res['confirmed']] + $res : $res;
        // A page of the web is read as it is: in JSON, each of its quotes and lines would be written twice.
        $page = in_array($call->getName(), [ChromeBrowserTool::NAME, CloudBrowserTool::NAME], true) ? array_intersect_key($res, ['page' => 1, 'changed' => 1]) : [];
        $content = $call->getName() === 'memory' && is_string($res['output'] ?? null)
            ? $res['output']
            : implode("\n\n", [json_encode(array_diff_key($res, $page), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ...array_values($page)]);

        return [
            'type' => 'tool_result',
            'tool_use_id' => $call->getToolUseId(),
            'content' => $content,
            'is_error' => in_array($call->getStatus(), [ToolCallStatus::FAILED, ToolCallStatus::CANCELLED], true),
        ];
    }

    /** The message that gave the model the result of this call, if it already read one. */
    private function resultsOf(ConversationToolCallEntity $call): ?ConversationMessageEntity
    {
        return array_find(
            $this->messages($call->getConversation()),
            static fn(ConversationMessageEntity $m): bool => $m->isToolResults() && in_array($call->getToolUseId(), array_column($m->getContent(), 'tool_use_id'), true),
        );
    }

    /** Whether another card of this answer still waits for its click, or for the end of its action; or helpers are at work. */
    private function isAwaited(ConversationMessageEntity $answer): bool
    {
        return $this->em->getConnection()->fetchOne(
            "SELECT 1 FROM conversation_tool_call WHERE message_id = ? AND status IN ('pending', 'running', 'delegated') LIMIT 1",
            [$answer->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ) !== false;
    }

    /**
     * What was said in the voice mode, as a text message of the thread:
     * Claude reads it back when the creator writes again. The tokens of an
     * answer are the ones the browser read in `response.completed` of the brain.
     */
    public function spoken(ConversationEntity $conversation, MessageRole $role, string $text, string $model, int $inputTokens = 0, int $outputTokens = 0): ConversationMessageEntity
    {
        return $this->inThread($conversation, function () use ($conversation, $role, $text, $model, $inputTokens, $outputTokens): ConversationMessageEntity {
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
        });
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
     * The tool runs without holding the thread, so that what is said meanwhile is kept; the two are then written
     * together, even if the agent went to work in the meantime: what is done is done, the voice must read it.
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
        $this->limits->assertRunning($conversation->getWorkspace()->getId());
        $db = $this->em->getConnection();
        $callLock = 'spoken_tool:' . sha1((string) $conversation->getId() . "\0" . $callId);
        $gotCallLock = (int) $db->fetchOne('SELECT GET_LOCK(?, 10)', [$callLock]) === 1;
        try {
            $existing = $this->findSpokenCall($conversation, $callId);
            if ($existing instanceof ConversationToolCallEntity) {
                return $existing;
            }

            [$input, $nothing] = $this->spokenInARow($conversation) < self::MAX_SPOKEN
                ? $this->toolbox->shown($name, $conversation, $input)
                : [$input, self::TOO_MANY];
            $needsConfirmation = $nothing === null && $this->toolbox->needsConfirmation($name, $conversation, $input);

            $result = null;
            $failed = false;
            if (!$needsConfirmation) {
                $this->events->append($conversation, 'tool-call', ['tool_use_id' => $callId, 'name' => $name, 'input' => $input]);
                [$result, $failed] = $nothing === null ? $this->toolbox->call($name, $conversation, $user, $input) : [['error' => $nothing], true];
            }

            return $this->inThread($conversation, function () use ($conversation, $user, $callId, $name, $input, $model, $inputTokens, $outputTokens, $result, $failed): ConversationToolCallEntity {
                $message = $this->message($conversation, MessageRole::ASSISTANT, []);
                $message->finish([['type' => 'tool_use', 'id' => $callId, 'name' => $name, 'input' => $input]], MessageStatus::COMPLETE, $model, $inputTokens, $outputTokens);
                $call = new ConversationToolCallEntity($message, $callId, $name, $input, $result === null);
                $this->em->persist($call);
                if ($result !== null) {
                    $call->complete($result, $failed);
                    $this->audit($call, $user);
                }
                $this->message($conversation, MessageRole::USER, [$result !== null ? $this->resultBlock($call) : [
                    'type' => 'tool_result',
                    'tool_use_id' => $callId,
                    'content' => json_encode(self::WAITING_FOR_CLICK, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_error' => false,
                ]]);
                $conversation->touch();
                $this->em->flush();
                $this->events->append($conversation, 'message', ['message_id' => (string) $message->getId(), 'text' => '']);
                $this->events->append($conversation, $result === null ? 'confirmation' : 'tool-result', $this->callView($call));

                return $call;
            });
        } finally {
            if ($gotCallLock) {
                $db->executeStatement('SELECT RELEASE_LOCK(?)', [$callLock]);
            }
        }
    }

    /** What the voice did since the creator last spoke or wrote. A work asked of the agent (askAloud) costs more than a tool: it counts for three. */
    private function spokenInARow(ConversationEntity $conversation): int
    {
        $calls = 0;
        foreach (array_reverse($this->messages($conversation)) as $message) {
            if ($message->getRole() === MessageRole::USER && !$message->isToolResults()) {
                break;
            }
            $calls += match (true) {
                $message->isToolResults() => 1,
                ($message->getContent()[0]['woke'] ?? null) === self::ALOUD => 3,
                default => 0,
            };
        }

        return $calls;
    }

    /**
     * What the creator asks aloud and the voice leaves to the agent (ConversationToolbox::ASK_AGENT): ask(), in the
     * words of the voice. The thread shows them, so that what was misheard is seen at once. Already at work, the agent
     * reads them at its next step.
     *
     * @return array{0:ConversationMessageEntity,1:string} The note that says it, and the work to carry (later()).
     * @throws ToolRefusal The voice goes round in circles.
     */
    public function askAloud(ConversationEntity $conversation, UserEntity $user, string $request): array
    {
        return $this->inThread($conversation, function () use ($conversation, $user, $request): array {
            if ($this->spokenInARow($conversation) >= self::MAX_SPOKEN) {
                throw new ToolRefusal(self::TOO_MANY);
            }
            $this->answeredFreely($conversation, $user);
            $conversation->nameAfter($request);
            $note = $this->note($conversation, "Je m'en occupe : « {$request} »");
            $this->tell($conversation, self::HANDED_OVER, self::ALOUD);
            $this->helpers->resume($conversation, $user);

            return [$note, $this->works->wake($conversation, $user, 'message', ConversationWorks::HEAD_START)];
        });
    }

    /** The click on a card called at the voice: its real result replaces « waiting for the click ». */
    private function answerSpoken(ConversationToolCallEntity $call): void
    {
        $this->resultsOf($call)?->rewrite([$this->resultBlock($call)]);
        $this->em->flush();
    }

    /**
     * A title of a few words for the first ones of the creator, by the fast model, once: after the first work of the
     * thread, whatever was written during it. Best effort: without an answer, the first words stay until the next work.
     */
    private function entitle(ConversationEntity $conversation): void
    {
        if ($conversation->isNamed() || $this->events->has($conversation, 'title')) {
            return;
        }
        $first = array_find($this->messages($conversation), static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::USER && !$m->isToolResults());
        if ($first === null) {
            return;
        }
        $words = implode(' ', array_column(array_filter($first->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'text'), 'text'));
        $title = $this->titles->of($words);
        if ($title !== null && $conversation->entitle($title)) {
            $this->em->flush();
            $this->events->append($conversation, 'title', ['title' => $conversation->getTitle()]);
        }
    }

    /**
     * A message the platform writes in the thread when the agent finishes,
     * without asking Claude: nothing is billed. Claude reads it with the
     * rest of the thread on the next turn.
     */
    public function note(ConversationEntity $conversation, string $text): ConversationMessageEntity
    {
        return $this->inThread($conversation, function () use ($conversation, $text): ConversationMessageEntity {
            $message = $this->message($conversation, MessageRole::ASSISTANT, [['type' => 'text', 'text' => $text]]);
            $conversation->touch();
            $this->em->flush();
            $this->events->append($conversation, 'note', ['message_id' => (string) $message->getId(), 'text' => $text]);

            return $message;
        });
    }

    /**
     * note(), for what gives the agent something to do: it is woken, checks what came out and reports to the creator,
     * who may be away. The workers carry it.
     *
     * @param string $more What the agent alone reads of it.
     */
    public function report(ConversationEntity $conversation, string $text, string $more = ''): ConversationMessageEntity
    {
        return $this->inThread($conversation, function () use ($conversation, $text, $more): ConversationMessageEntity {
            $note = $this->note($conversation, $text);
            $user = $conversation->getOwner();
            try {
                $this->meter->assertCanPay($conversation->getWorkspace(), $user);
                $woken = $this->reportsOf($conversation) < self::MAX_REPORTS && $this->works->rouse($conversation, $user, 'job') !== null;
            } catch (InsufficientCreditsException) {
                $woken = false;
            }
            // Not woken, the note says enough: its creator is told of it all the same.
            if ($woken || $more !== '') {
                $this->tell($conversation, self::JOB_OVER . $more, $woken ? 'job' : null);
            }
            if (!$woken) {
                $this->works->news($conversation);
            }

            return $note;
        });
    }

    /** Times the platform woke the agent since the creator last wrote or clicked. */
    private function reportsOf(ConversationEntity $conversation): int
    {
        $clicked = max(0, 0, ...array_map(
            static fn(ConversationToolCallEntity $c): int => $c->getDecidedAt()?->getTimestamp() ?? 0,
            $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['conversation' => $conversation]),
        ));
        $reports = 0;
        foreach (array_reverse($this->messages($conversation)) as $message) {
            $woke = $message->getContent()[0]['woke'] ?? null;
            if ($message->getCreatedAt()->getTimestamp() < $clicked || in_array($woke, self::SIGNS, true) || ($message->getRole() === MessageRole::USER && !$message->isToolResults())) {
                break;
            }
            $reports += $woke === 'job' ? 1 : 0;
        }

        return $reports;
    }

    /**
     * What the platform tells the agent, which the creator does not see (history).
     *
     * @param ?string $woke What it woke it for, when it did.
     */
    private function tell(ConversationEntity $conversation, string $text, ?string $woke = null): void
    {
        $this->message($conversation, MessageRole::SYSTEM, [['type' => 'text', 'text' => $text] + ($woke === null ? [] : ['woke' => $woke])]);
        $this->em->flush();
    }

    /**
     * Queues a proposal of the platform itself (the course of a video that was read, proposeVideoCourse), with its card
     * waiting for the click. The creator may also ignore it and write in the thread.
     *
     * @param array<string,mixed> $input
     */
    private function queueProposedToolCall(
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

        return $this->inThread($conversation, function () use ($conversation, $blocks, $model, $toolUseId, $toolName, $input, $text): ConversationToolCallEntity {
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
        });
    }

    /**
     * Writes in the thread one process at a time, whole or not at all: the agent, a message of the creator, a click and
     * a note of the platform can come at the same moment.
     *
     * @template T
     * @param callable():T $write
     * @return T
     */
    private function inThread(ConversationEntity $conversation, callable $write): mixed
    {
        return $this->em->getConnection()->transactional(function (Connection $db) use ($conversation, $write): mixed {
            $db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$conversation->getId()->getValue()->getBytes()], [ParameterType::BINARY]);
            $written = $write();
            $this->em->flush();

            return $written;
        });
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
        return $this->attachments->of($conversation);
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
            'produced_as' => $file->getProducedAs(),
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
    private function callsOf(?ConversationMessageEntity $answer): array
    {
        if ($answer === null) {
            return [];
        }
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
            'status' => $call->getStatus() === ToolCallStatus::DELEGATED ? ToolCallStatus::RUNNING->value : $call->getStatus()->value,
            'result' => $call->getResult(),
            // A card: it waits for a click, or was clicked.
            'confirm' => $call->isPending() || $call->getDecidedAt() !== null,
        ];
        if ($call->getStatus() === ToolCallStatus::DELEGATED) {
            $view['agents'] = $this->helpers->view($call);
        }
        if ($call->getName() === 'call_app_api') {
            $view['api_action'] = AppApiPolicy::describeFromInput($call->getConversation(), $call->getInput());
        }
        if ($call->getName() === 'use_connected_tool') {
            $view['connected_action'] = UseConnectedToolTool::named($call->getInput());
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

    /** @param bool $ran It did something, or may have; or the person refused it. */
    private function audit(ConversationToolCallEntity $call, UserEntity $user, bool $ran = true): void
    {
        if ($ran) {
            $this->journal->write($call, $user);
        }
        $meta = ['tool' => $call->getName(), 'confirmed' => $call->getDecidedAt() !== null];
        if ($call->getName() === 'call_app_api') {
            $desc = AppApiPolicy::describeFromInput($call->getConversation(), $call->getInput());
            $meta['method'] = $desc['method'];
            $meta['path'] = $desc['path'];
            $meta['category'] = $desc['category'];
        } elseif (in_array($call->getName(), [ChromeBrowserTool::NAME, CloudBrowserTool::NAME], true)) {
            $action = $call->getInput()['action'] ?? null;
            $meta['action'] = in_array($action, [...ChromeBrowserTool::ACTIONS, ...CloudBrowserTool::ACTIONS], true) ? $action : null;
            $meta['sites'] = mb_strcut(CloudBrowserTool::sites($call), 0, 250);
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

        return $e instanceof RuntimeException && OwnWords::are($e) ? ProviderNames::hide($e->getMessage()) : 'Une erreur est survenue pendant la réponse.';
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
        // Only a retouch waits for a click: its price is read from the film it corrects.
        if ($toolName === 'make_film') {
            $request = $conversation->getTrainingRequest();
            $film = $request === null ? null : $this->playback->ofRequest($request);
            $input['film'] = $film === null ? null : (string) $film->getId();
        }

        return $input;
    }
}
