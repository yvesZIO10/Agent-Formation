<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentRuntime;
use Ai\Application\Agent\CapabilityProfile;
use Ai\Application\Agent\CapabilityRegistry;
use Ai\Application\LlmGateway;
use ArrayObject;
use Assistant\Infrastructure\Embeddings;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use Learning\Application\Catalogue;
use Learning\Application\Certificates;
use Learning\Application\LessonLocked;
use Learning\Application\PurchaseAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The assistant of the learners (Chantier 5: unified on `AgentRuntime` + `LlmGateway`).
 * Strictly restricted server-side to the courses the learner/buyer may read and the
 * published SOPs allowed by `OrganizationRoles::resolveSopAccess()` (zero internal SOPs
 * for external marketplace buyers). Supports 5 read-only learner-safe tools across both
 * text SSE and Live Voice mode, 12-turn memory with compaction, cost metering, and
 * automatic gap capture for `UnansweredQuestions`.
 */
final class LearnerAssistant
{
    public const QUESTION_MAX = 1000;
    public const MODELS = ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'];
    public const DEFAULTS = ['model' => 'claude-haiku-5-5', 'model_complex' => 'claude-sonnet-5-5', 'daily_limit' => 30];
    /** USD per million tokens, input then output (the API reference, prompts under 100 000 tokens). */
    private const PRICES = ['claude-haiku-5-5' => [0.10, 0.50], 'claude-sonnet-5-5' => [2.0, 10.0], 'claude-opus-5-5' => [4.0, 20.0]];
    private const EXTRACTS = 8;
    private const UNKNOWN = 'INCONNU';

    public function __construct(
        private Connection $db,
        private Catalogue $catalogue,
        private KnowledgeIndex $index,
        private ClaudeRelay $relay,
        #[Inject('config.dirs.root')]
        private string $root,
        private LlmGateway $llm,
        private AgentRuntime $runtime,
        private CapabilityRegistry $registry,
        private OrganizationRoles $orgRoles,
        private WorkspaceMembershipRepositoryInterface $memberships,
        #[Inject(WorkspaceKnowledge::class)]
        private ?WorkspaceKnowledge $workspaceKnowledge = null,
        #[Inject(WorkspaceScope::class)]
        private ?WorkspaceScope $scope = null,
    ) {
    }

    /**
     * Effective role of the user inside this workspace, honoring Learner view (`X-DemoBox-View: learner`)
     * and personal workspaces (identical to `WorkspaceAccessControl::roleOf()`).
     */
    private function effectiveRole(WorkspaceEntity $workspace, UserEntity $user): ?WorkspaceMembershipRole
    {
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null) {
            return null;
        }
        if ($this->scope?->isLearnerView() || $workspace->isPersonal()) {
            return WorkspaceMembershipRole::LEARNER;
        }

        return $role;
    }

    /**
     * The settings of the super-admin, read at each question (an option injected stays as it was in a process).
     *
     * @return array{model: string, effort: ?string, model_complex: string, effort_complex: ?string, daily_limit: int}
     */
    public function settings(): array
    {
        $set = Certificates::platform($this->db, 'assistant');
        // Checked against the enabled models when saved; the gateway falls back if one is gone since.
        $model = trim((string) ($set['model'] ?? '')) ?: self::DEFAULTS['model'];
        $complex = trim((string) ($set['model_complex'] ?? '')) ?: self::DEFAULTS['model_complex'];
        $limit = is_numeric($set['daily_limit'] ?? null) ? max(1, (int) $set['daily_limit']) : self::DEFAULTS['daily_limit'];

        $effort = static fn(string $key): ?string => trim((string) ($set[$key] ?? '')) ?: null;

        return [
            'model' => $model,
            'effort' => $effort('effort'),
            'model_complex' => $complex,
            'effort_complex' => $effort('effort_complex'),
            'daily_limit' => $limit,
        ];
    }

    public function isConfigured(?WorkspaceEntity $workspace = null): bool
    {
        return $this->llm->isConfiguredFor($workspace, LlmGateway::ROLE_FAST)
            || $this->relay->isConfigured();
    }

    /**
     * Published, active SOP IDs accessible to this user via `OrganizationRoles::resolveSopAccess()`.
     * External marketplace buyers (non-members of the workspace) strictly receive an empty list.
     *
     * @return list<string>
     */
    public function readableSopIds(WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($this->workspaceKnowledge === null) {
            return [];
        }
        $wsRole = $this->effectiveRole($workspace, $user)?->value;

        return $this->workspaceKnowledge->accessibleLearnerSopIds($workspace, $user, $wsRole, $this->orgRoles);
    }

    /** How many questions this person asked today. */
    public function askedToday(UserEntity $user): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM learner_question WHERE user_id = ? AND created_at >= ?',
            [$user->getId()->getValue()->getBytes(), (new DateTimeImmutable('today'))->format('Y-m-d H:i:s')],
            [ParameterType::BINARY],
        );
    }

    /**
     * The ids of the courses this person may read in this company: the published ones, and the archived ones begun.
     *
     * @return list<string>
     */
    public function readable(UserEntity $user): array
    {
        return array_values(array_map(
            static fn(array $c): string => (string) $c['id'],
            array_filter($this->catalogue->all($user), static fn(array $c): bool => empty($c['locked'])),
        ));
    }

    /**
     * Checks whether a specific lesson inside a readable course is unlocked for this learner
     * (enforces ordered learning paths and progressive lesson locks).
     */
    public function isLessonAccessible(WorkspaceEntity $workspace, UserEntity $user, string $courseId, string $lessonId): bool
    {
        $course = $this->catalogue->find($courseId, $workspace, $user);
        if ($course === null) {
            return false;
        }
        try {
            return $this->catalogue->lesson($course, $lessonId, $user) !== null;
        } catch (LessonLocked) {
            return false;
        }
    }

    /**
     * Map of lowercase lesson UUIDs that are still locked for this user across the given courses.
     *
     * @param list<string> $courses
     * @return array<string,true>
     */
    public function lockedLessonIds(WorkspaceEntity $workspace, UserEntity $user, array $courses): array
    {
        $locked = [];
        foreach ($courses as $cid) {
            $course = $this->catalogue->find($cid, $workspace, $user);
            if ($course === null) {
                continue;
            }
            foreach ($this->catalogue->locked($course, $user) as $lid => $_) {
                $locked[strtolower((string) $lid)] = true;
            }
        }

        return $locked;
    }

    /**
     * What this person may read of this company (lot 7, PR 5): a member, its catalogue; a buyer of the market place,
     * the courses they paid and that were not refunded, published or archived since.
     *
     * @return list<string>
     */
    public function readableIn(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $ids = [$workspace->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes()];
        $member = (bool) $this->db->fetchOne(
            "SELECT 1 FROM workspace w WHERE w.id = ? AND (w.owner_id = ? OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = w.id AND m.user_id = ? AND m.status = 'active'))",
            [...$ids, $ids[1]],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($member) {
            return $this->readable($user);
        }

        return array_values(array_map(static fn(string $b): string => Uuid::fromBytes($b)->toString(), $this->db->fetchFirstColumn(
            "SELECT DISTINCT i.course_id FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid' JOIN course c ON c.id = i.course_id"
                . " WHERE i.workspace_id = ? AND p.user_id = ? AND c.status IN ('published', 'archived') AND " . PurchaseAccess::NOT_REFUNDED,
            $ids,
            [ParameterType::BINARY, ParameterType::BINARY],
        )));
    }

    /**
     * The questions of this person in this company, the latest last.
     *
     * @return list<array<string,mixed>>
     */
    public function history(WorkspaceEntity $workspace, UserEntity $user, int $limit = 50): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, course_id, question, answer, sources, status, model, created_at FROM learner_question WHERE workspace_id = ? AND user_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit,
            [$workspace->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return array_reverse(array_map(self::view(...), $rows));
    }

    /**
     * One question answered. The text comes to $onText as Claude writes it, once the assistant knows it is not
     * « I do not know ».
     *
     * @param list<string> $courses the courses the person may read
     * @param Closure(string): void $onText
     * @return array<string,mixed> the question as kept
     */
    public function ask(WorkspaceEntity $workspace, UserEntity $user, array $courses, string $question, ?string $course, ?string $lesson, ?string $follows, Closure $onText): array
    {
        $history = $follows === null ? [] : $this->previousChain($workspace, $user, $follows, 12);
        $lastPrev = $history !== [] ? $history[array_key_last($history)] : null;
        $search = $lastPrev === null ? $question : "{$lastPrev['question']}\n$question";

        $allowedSops = $this->readableSopIds($workspace, $user);
        $lockedLessons = $this->lockedLessonIds($workspace, $user, $courses);
        $meaning = $courses === [] ? null : $this->index->meaning($search);
        $hits = $this->findExtracts((string) $workspace->getId(), $courses, $search, $course, $lesson, $meaning ?? false, $lockedLessons);
        $hits = $this->appendLearnerSopHits($workspace, $hits, $search, $allowedSops);

        $answer = null;
        $status = 'unanswered';
        $model = null;
        $tokens = [0, 0];
        $cited = [];
        $error = null;

        $wsRole = $this->effectiveRole($workspace, $user);
        $hitCollector = new ArrayObject($hits);
        $recordedGaps = new ArrayObject();
        $complex = count(array_unique(array_filter(array_column(array_slice($hits, 0, 5), 'course')))) >= 3
            || mb_strlen($question) > 220;
        $profile = CapabilityProfile::learnerSafe($complex);

        $readingContext = $course !== null ? $this->readingContext($workspace, $course, $lesson) : null;
        $context = new AgentContext(
            workspace: $workspace,
            user: $user,
            role: $wsRole,
            surface: AgentContext::SURFACE_LEARNER,
            subjectId: $course ?? (string) $workspace->getId(),
            metadata: [
                'readable_courses' => $courses,
                'readable_sops' => $allowedSops,
                'locked_lessons' => $lockedLessons,
                'hit_collector' => $hitCollector,
                'recorded_gaps' => $recordedGaps,
                'open_course' => $course,
                'open_lesson' => $lesson,
            ],
        );

        if ($courses !== [] || $allowedSops !== [] || self::asksAboutProgressOrOnboarding($question)) {
            try {
                [$text, $tokens, $model] = $this->runAgentTurn(
                    $context,
                    $profile,
                    $complex,
                    $question,
                    $history,
                    $hits,
                    $readingContext,
                    $onText,
                );
                $allHits = $hitCollector->getArrayCopy();
                $trimmed = ltrim($text);
                $gapFlagged = $recordedGaps->count() > 0 && ($trimmed === '' || preg_match('/\bINCONNU\b/u', $trimmed) === 1);
                if ($trimmed !== '' && !str_starts_with($trimmed, self::UNKNOWN) && !$gapFlagged) {
                    [$answer, $cited] = self::cite($text, $allHits);
                    $status = 'answered';
                }
            } catch (Throwable $failed) {
                $status = 'failed';
                $error = $failed;
            }
        }

        if ($status === 'unanswered' && $meaning === null) {
            try {
                $meaning = $this->index->meaning($question);
            } catch (Throwable) {
                $meaning = null;
            }
        }

        $id = Uuid::uuid7();
        $price = self::PRICES[$model ?? ''] ?? [0.50, 2.00];
        $this->db->insert('learner_question', [
            'id' => $id->getBytes(),
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => $user->getId()->getValue()->getBytes(),
            'course_id' => $course === null ? null : Uuid::fromString($course)->getBytes(),
            'lesson_id' => $lesson === null ? null : Uuid::fromString($lesson)->getBytes(),
            'follows_id' => $lastPrev === null ? null : Uuid::fromString($lastPrev['id'])->getBytes(),
            'question' => $question,
            'answer' => $answer,
            'sources' => json_encode($cited, JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'model' => $model,
            'input_tokens' => $tokens[0],
            'output_tokens' => $tokens[1],
            'cost_micro_usd' => (int) round($tokens[0] * $price[0] + $tokens[1] * $price[1]),
            'embedding' => $status === 'unanswered' && $meaning !== null ? Embeddings::pack($meaning) : null,
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'lesson_id' => ParameterType::BINARY, 'follows_id' => ParameterType::BINARY, 'embedding' => ParameterType::LARGE_OBJECT]);

        if ($error !== null) {
            throw new RuntimeException('The assistant could not answer.', previous: $error);
        }

        return ['id' => $id->toString(), 'question' => $question, 'answer' => $answer, 'status' => $status, 'sources' => $cited, 'course' => $course, 'model' => $model, 'created_at' => time()];
    }

    /**
     * Context bundle used to initialize a learner live-voice session: recent history,
     * human-readable open course/lesson context, and ordered direct chunks of that lesson.
     *
     * @param list<string> $courses
     * @return array{history: list<array<string,mixed>>, reading: ?string, extracts: list<array<string,mixed>>}
     */
    public function voiceContext(WorkspaceEntity $workspace, UserEntity $user, array $courses, ?string $course, ?string $lesson): array
    {
        $history = $this->history($workspace, $user, 10);
        if ($course !== null) {
            $history = array_values(array_filter($history, static fn(array $row): bool => $row['course'] === $course));
        }
        $reading = $course !== null ? $this->readingContext($workspace, $course, $lesson) : null;
        $lockedLessons = $course !== null && in_array($course, $courses, true)
            ? $this->lockedLessonIds($workspace, $user, [$course])
            : [];
        $extracts = $course !== null && in_array($course, $courses, true)
            ? $this->directChunks((string) $workspace->getId(), $course, $lesson, 6, $lockedLessons)
            : [];

        return [
            'history' => $history,
            'reading' => $reading,
            'extracts' => $extracts,
        ];
    }

    /**
     * RAG lookup executed by GPT-Live's `search_courses` tool during a live voice call:
     * strictly restricted to courses and ACL-verified SOPs this learner may read.
     *
     * @param list<string> $courses
     * @return array{extracts: list<array<string,mixed>>, sources: list<array<string,mixed>>}
     */
    public function searchForVoice(
        WorkspaceEntity $workspace,
        array $courses,
        string $query,
        ?string $course,
        ?string $lesson,
        ?UserEntity $user = null,
    ): array {
        $clean = trim($query);
        if ($clean === '') {
            return ['extracts' => [], 'sources' => []];
        }
        $allowedSops = $user !== null ? $this->readableSopIds($workspace, $user) : [];
        $lockedLessons = $user !== null ? $this->lockedLessonIds($workspace, $user, $courses) : [];
        $meaning = $courses === [] ? null : $this->index->meaning($clean);
        $hits = $courses === [] ? [] : $this->findExtracts((string) $workspace->getId(), $courses, $clean, $course, $lesson, $meaning ?? false, $lockedLessons);
        $hits = $this->appendLearnerSopHits($workspace, $hits, $clean, $allowedSops);
        $extracts = [];
        $sources = [];
        foreach (array_slice($hits, 0, 5) as $hit) {
            $extracts[] = [
                'label' => $hit['label'],
                'body' => $hit['body'],
                'start_ms' => $hit['start_ms'],
                'course_id' => $hit['course'],
                'lesson_id' => $hit['lesson'],
                'sop_id' => $hit['sop_id'] ?? null,
            ];
            $sources[] = [
                'course' => $hit['course'],
                'lesson' => $hit['lesson'],
                'sop_id' => $hit['sop_id'] ?? null,
                'label' => $hit['label'],
                'kind' => $hit['kind'],
                'start_ms' => $hit['start_ms'],
            ];
        }

        return ['extracts' => $extracts, 'sources' => $sources];
    }

    /**
     * Executes any learner-safe tool from Live Voice mode through the unified `CapabilityRegistry`
     * (`CapabilityProfile::learnerSafe()`), enforcing identical server-side course/SOP ACLs and
     * immediately recording unanswered voice gaps into `learner_question` for `UnansweredQuestions`.
     *
     * @param list<string> $courses
     * @param array<string,mixed> $input
     * @return array{result: array<string,mixed>, sources: list<array<string,mixed>>, failed: bool}
     */
    public function executeVoiceTool(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $courses,
        string $toolName,
        array $input,
        ?string $course = null,
        ?string $lesson = null,
    ): array {
        if ($toolName === 'search_courses') {
            $found = $this->searchForVoice($workspace, $courses, (string) ($input['query'] ?? ''), $course, $lesson, $user);

            return [
                'result' => $found['extracts'] === []
                    ? ['found' => false, 'message' => 'Aucun extrait pertinent trouvé dans les formations et SOP accessibles.']
                    : ['found' => true, 'extracts' => $found['extracts']],
                'sources' => $found['sources'],
                'failed' => false,
            ];
        }

        $profile = CapabilityProfile::learnerSafe();
        if (!$profile->allows($toolName)) {
            throw new RuntimeException("Outil vocal apprenant non autorisé : {$toolName}");
        }

        $allowedSops = $this->readableSopIds($workspace, $user);
        $lockedLessons = $this->lockedLessonIds($workspace, $user, $courses);
        $wsRole = $this->effectiveRole($workspace, $user);
        /** @var ArrayObject<int, array<string,mixed>> $hitCollector */
        $hitCollector = new ArrayObject();
        /** @var ArrayObject<int, array<string,mixed>> $recordedGaps */
        $recordedGaps = new ArrayObject();

        $context = new AgentContext(
            workspace: $workspace,
            user: $user,
            role: $wsRole,
            surface: AgentContext::SURFACE_LEARNER,
            subjectId: $course ?? (string) $workspace->getId(),
            metadata: [
                'readable_courses' => $courses,
                'readable_sops' => $allowedSops,
                'locked_lessons' => $lockedLessons,
                'hit_collector' => $hitCollector,
                'recorded_gaps' => $recordedGaps,
                'open_course' => $course,
                'open_lesson' => $lesson,
            ],
        );

        [$result, $failed] = $this->registry->call($toolName, $context, $profile, $input);

        // If the voice assistant explicitly flagged a missing topic, store it for UnansweredQuestions immediately.
        if (!$failed && $recordedGaps->count() > 0) {
            foreach ($recordedGaps as $gap) {
                $gapQ = trim((string) ($gap['question'] ?? $gap['topic'] ?? ''));
                if ($gapQ !== '') {
                    $this->recordVoiceGap($workspace, $user, $gapQ, $course, $lesson);
                }
            }
        }

        $sources = [];
        foreach ($hitCollector as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $sources[] = [
                'course' => $hit['course'] ?? null,
                'lesson' => $hit['lesson'] ?? null,
                'sop_id' => $hit['sop_id'] ?? null,
                'label' => (string) ($hit['label'] ?? ''),
                'kind' => (string) ($hit['kind'] ?? 'step'),
                'start_ms' => $hit['start_ms'] ?? null,
            ];
        }

        return ['result' => $result, 'sources' => $sources, 'failed' => $failed];
    }

    /**
     * Merges published, ACL-verified SOP chunks from `WorkspaceKnowledge` into learner search hits.
     *
     * @param list<array<string,mixed>> $hits
     * @param list<string> $allowedSopIds
     * @return list<array<string,mixed>>
     */
    private function appendLearnerSopHits(WorkspaceEntity $workspace, array $hits, string $query, array $allowedSopIds): array
    {
        if ($this->workspaceKnowledge === null || trim($query) === '' || $allowedSopIds === []) {
            return array_slice($hits, 0, self::EXTRACTS);
        }
        $sopHits = [];
        try {
            $res = $this->workspaceKnowledge->searchLearnerSops($workspace, $query, 4, $allowedSopIds);
            foreach ($res['chunks'] ?? [] as $chunk) {
                $sopHits[] = [
                    'id' => 'sop:' . ($chunk['item_id'] ?? '') . ':' . ($chunk['heading'] ?? ''),
                    'course' => null,
                    'lesson' => null,
                    'sop_id' => (string) ($chunk['item_id'] ?? ''),
                    'label' => (string) ($chunk['label'] ?? 'Procédure'),
                    'body' => (string) ($chunk['excerpt'] ?? ''),
                    'kind' => 'sop',
                    'start_ms' => null,
                ];
            }
        } catch (Throwable) {
            // Never fail course Q&A if SOP vector lookup is unavailable.
        }

        if ($sopHits === []) {
            return array_slice($hits, 0, self::EXTRACTS);
        }

        // Reserve slots for matching SOP chunks so course hits never crowd them out before slicing.
        $courseBudget = max(0, self::EXTRACTS - count($sopHits));

        return array_merge($sopHits, array_slice($hits, 0, $courseBudget));
    }

    /**
     * Persists a completed spoken Q&A exchange from Live Voice mode into `learner_question`
     * preserving BOTH course citations AND ACL-verified SOP citations, metering cost, and
     * capturing unanswered voice turns with embeddings for `UnansweredQuestions`.
     *
     * @param list<array<string,mixed>> $sources
     * @return array<string,mixed>
     */
    public function recordVoiceTurn(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $question,
        string $answer,
        array $sources,
        ?string $course,
        ?string $lesson,
        string $model,
        int $inTokens = 0,
        int $outTokens = 0,
    ): array {
        $q = mb_substr(trim($question), 0, self::QUESTION_MAX);
        $a = trim($answer);
        $id = Uuid::uuid7();

        $cleanSources = [];
        foreach ($sources as $s) {
            if (!is_array($s) || empty($s['label'])) {
                continue;
            }
            $isSop = ($s['kind'] ?? '') === 'sop' && !empty($s['sop_id']) && is_string($s['sop_id']);
            $hasCourse = !empty($s['course']) && is_string($s['course']);
            if (!$isSop && !$hasCourse) {
                continue;
            }
            $cleanSources[] = [
                'course' => $hasCourse ? (string) $s['course'] : null,
                'lesson' => isset($s['lesson']) && is_string($s['lesson']) ? $s['lesson'] : null,
                'sop_id' => $isSop ? (string) $s['sop_id'] : null,
                'label' => (string) $s['label'],
                'kind' => $isSop ? 'sop' : (string) ($s['kind'] ?? 'step'),
                'start_ms' => isset($s['start_ms']) && is_numeric($s['start_ms']) ? (int) $s['start_ms'] : null,
            ];
        }

        $looksUnanswered = $cleanSources === []
            && (str_starts_with(ltrim($a), self::UNKNOWN)
                || preg_match('/\b(pas trouv[ée]|ne (?:figure|trouve) pas|aucun(?:e)? (?:formation|tuto|proc[ée]dure|source)|je n[\'’]ai pas cette information)\b/iu', $a) === 1);
        $status = $looksUnanswered ? 'unanswered' : 'answered';
        $meaning = null;
        if ($status === 'unanswered' && $q !== '') {
            try {
                $meaning = $this->index->meaning($q);
            } catch (Throwable) {
                $meaning = null;
            }
        }

        $safeIn = max(0, $inTokens);
        $safeOut = max(0, $outTokens);
        $price = self::PRICES[$model] ?? [2.0, 8.0];
        $costMicro = (int) round($safeIn * $price[0] + $safeOut * $price[1]);

        $this->db->insert('learner_question', [
            'id' => $id->getBytes(),
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => $user->getId()->getValue()->getBytes(),
            'course_id' => $course === null ? null : Uuid::fromString($course)->getBytes(),
            'lesson_id' => $lesson === null ? null : Uuid::fromString($lesson)->getBytes(),
            'follows_id' => null,
            'question' => $q !== '' ? $q : 'Question vocale',
            'answer' => $status === 'unanswered' ? null : $a,
            'sources' => json_encode($cleanSources, JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'model' => $model,
            'input_tokens' => $safeIn,
            'output_tokens' => $safeOut,
            'cost_micro_usd' => $costMicro,
            'embedding' => $status === 'unanswered' && $meaning !== null ? Embeddings::pack($meaning) : null,
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
            'course_id' => ParameterType::BINARY,
            'lesson_id' => ParameterType::BINARY,
            'follows_id' => ParameterType::BINARY,
            'embedding' => ParameterType::LARGE_OBJECT,
        ]);

        return [
            'id' => $id->toString(),
            'question' => $q !== '' ? $q : 'Question vocale',
            'answer' => $status === 'unanswered' ? null : $a,
            'status' => $status,
            'sources' => $cleanSources,
            'course' => $course,
            'model' => $model,
            'created_at' => time(),
        ];
    }

    private function recordVoiceGap(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $question,
        ?string $course,
        ?string $lesson,
    ): void {
        $q = mb_substr(trim($question), 0, self::QUESTION_MAX);
        if ($q === '') {
            return;
        }
        $meaning = null;
        try {
            $meaning = $this->index->meaning($q);
        } catch (Throwable) {
            $meaning = null;
        }
        $this->db->insert('learner_question', [
            'id' => Uuid::uuid7()->getBytes(),
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => $user->getId()->getValue()->getBytes(),
            'course_id' => $course === null ? null : Uuid::fromString($course)->getBytes(),
            'lesson_id' => $lesson === null ? null : Uuid::fromString($lesson)->getBytes(),
            'follows_id' => null,
            'question' => $q,
            'answer' => null,
            'sources' => '[]',
            'status' => 'unanswered',
            'model' => 'gpt-live-1.1',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_micro_usd' => 0,
            'embedding' => $meaning !== null ? Embeddings::pack($meaning) : null,
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
            'course_id' => ParameterType::BINARY,
            'lesson_id' => ParameterType::BINARY,
            'follows_id' => ParameterType::BINARY,
            'embedding' => ParameterType::LARGE_OBJECT,
        ]);
    }

    /**
     * @param list<string> $courses
     * @param list<float>|false $meaning
     * @param array<string,true> $lockedLessons
     * @return list<array<string,mixed>>
     */
    private function findExtracts(string $workspaceId, array $courses, string $search, ?string $course, ?string $lesson, array|false $meaning, array $lockedLessons = []): array
    {
        if ($courses === []) {
            return [];
        }
        $filterUnlocked = static function (array $items) use ($lockedLessons): array {
            if ($lockedLessons === []) {
                return $items;
            }

            return array_values(array_filter($items, static function (array $item) use ($lockedLessons): bool {
                $lid = isset($item['lesson']) && is_string($item['lesson']) ? strtolower($item['lesson']) : null;

                return $lid === null || !isset($lockedLessons[$lid]);
            }));
        };
        $fetchLimit = $lockedLessons === [] ? self::EXTRACTS : min(24, self::EXTRACTS + count($lockedLessons));

        if ($course === null) {
            return array_slice($filterUnlocked($this->index->search($workspaceId, $courses, $search, $fetchLimit, $meaning)), 0, self::EXTRACTS);
        }

        $merged = [];
        $seen = [];
        $push = static function (array $items) use (&$merged, &$seen, $lockedLessons): void {
            foreach ($items as $item) {
                $id = (string) ($item['id'] ?? '');
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $lid = isset($item['lesson']) && is_string($item['lesson']) ? strtolower($item['lesson']) : null;
                if ($lid !== null && isset($lockedLessons[$lid])) {
                    continue;
                }
                $seen[$id] = true;
                $merged[] = $item;
                if (count($merged) >= self::EXTRACTS) {
                    return;
                }
            }
        };

        $deictic = preg_match('/\b(r[eé]sum[eé]|synth[eè]se|[eé]tapes?\s+cl[eé]s?|points?\s+(cl[eé]s?|essentiels?)|retenir|cette\s+(vid[eé]o|le[çc]on|formation)|ce\s+cours|par\s+quoi\s+commencer|explique)\b/iu', $search) === 1;
        $courseHits = $filterUnlocked($this->index->search($workspaceId, [$course], $search, $fetchLimit, $meaning));

        if ($lesson !== null) {
            $lessonHits = array_values(array_filter($courseHits, static fn(array $h): bool => ($h['lesson'] ?? null) === $lesson));
            if ($deictic || count($lessonHits) < 4) {
                $directLesson = $this->directChunks($workspaceId, $course, $lesson, 6, $lockedLessons);
                $push($deictic ? $directLesson : $lessonHits);
                $push($deictic ? $lessonHits : $directLesson);
            } else {
                $push($lessonHits);
            }
        } elseif ($deictic || count($courseHits) < 3) {
            $directCourse = $this->directChunks($workspaceId, $course, null, 6, $lockedLessons);
            $push($deictic ? $directCourse : $courseHits);
            $push($deictic ? $courseHits : $directCourse);
        }

        $push($courseHits);

        if (count($merged) < self::EXTRACTS && count($courses) > 1 && !$deictic) {
            $others = array_values(array_filter($courses, static fn(string $c): bool => $c !== $course));
            if ($others !== []) {
                $push($filterUnlocked($this->index->search($workspaceId, $others, $search, $fetchLimit, $meaning)));
            }
        }

        return array_slice($merged, 0, self::EXTRACTS);
    }

    /**
     * Ordered indexed fragments for the currently open lesson or course (used for summary & step recap questions).
     *
     * @param array<string,true> $lockedLessons
     * @return list<array<string,mixed>>
     */
    private function directChunks(string $workspaceId, string $courseId, ?string $lessonId, int $limit, array $lockedLessons = []): array
    {
        if ($lessonId !== null && isset($lockedLessons[strtolower($lessonId)])) {
            return [];
        }
        $sql = 'SELECT id, course_id, lesson_id, kind, label, body, start_ms, end_ms FROM knowledge_chunk WHERE workspace_id = ? AND course_id = ?';
        $params = [Uuid::fromString($workspaceId)->getBytes(), Uuid::fromString($courseId)->getBytes()];
        $types = [ParameterType::BINARY, ParameterType::BINARY];
        if ($lessonId !== null) {
            $sql .= ' AND lesson_id = ?';
            $params[] = Uuid::fromString($lessonId)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        $queryLimit = $lockedLessons === [] ? max(1, $limit) : max(1, $limit) + count($lockedLessons) * 4;
        $sql .= ' ORDER BY position ASC LIMIT ' . min(60, $queryLimit);
        $rows = $this->db->fetchAllAssociative($sql, $params, $types);

        $mapped = array_map(static fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'course' => Uuid::fromBytes($row['course_id'])->toString(),
            'lesson' => $row['lesson_id'] === null ? null : Uuid::fromBytes($row['lesson_id'])->toString(),
            'kind' => (string) $row['kind'],
            'label' => (string) $row['label'],
            'body' => (string) $row['body'],
            'start_ms' => $row['start_ms'] === null ? null : (int) $row['start_ms'],
            'end_ms' => $row['end_ms'] === null ? null : (int) $row['end_ms'],
            'score' => 1.0,
        ], $rows);

        if ($lockedLessons !== []) {
            $mapped = array_values(array_filter($mapped, static function (array $item) use ($lockedLessons): bool {
                $lid = is_string($item['lesson']) ? strtolower($item['lesson']) : null;

                return $lid === null || !isset($lockedLessons[$lid]);
            }));
        }

        return array_slice($mapped, 0, max(1, $limit));
    }

    /** Human-readable course/lesson context sentence for Claude when the learner asks beside a course. */
    private function readingContext(WorkspaceEntity $workspace, string $courseId, ?string $lessonId): string
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $courseTitle = $this->db->fetchOne(
            'SELECT title FROM course WHERE id = ? AND workspace_id = ?',
            [Uuid::fromString($courseId)->getBytes(), $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!is_string($courseTitle) || trim($courseTitle) === '') {
            return "(La personne lit une formation de l'entreprise en posant sa question.)";
        }
        if ($lessonId !== null) {
            $lessonTitle = $this->db->fetchOne(
                'SELECT title FROM lesson WHERE id = ? AND workspace_id = ?',
                [Uuid::fromString($lessonId)->getBytes(), $wsBytes],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if (is_string($lessonTitle) && trim($lessonTitle) !== '') {
                return "(La personne suit actuellement la formation « {$courseTitle} », leçon « {$lessonTitle} ».)";
            }
        }

        return "(La personne consulte actuellement la formation « {$courseTitle} ».)";
    }

    private static function asksAboutProgressOrOnboarding(string $question): bool
    {
        return preg_match('/\b(progression|avancement|o[uù]\s+en\s+suis|termin[ée]e?s?|compl[eé]t[ée]e?s?|score|quiz|certificat|attestation|onboarding|agent\s+live|d[ée]mo\s+guid[ée]e?|instructeur)\b/iu', $question) === 1;
    }

    /**
     * Executes one agentic turn via unified `AgentRuntime` (`CapabilityProfile::learnerSafe`),
     * streaming tokens live while holding back the first bytes until they cannot be `INCONNU`.
     *
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $hits
     * @param Closure(string): void $onText
     * @return array{0: string, 1: array{0: int, 1: int}, 2: string}
     */
    private function runAgentTurn(
        AgentContext $context,
        CapabilityProfile $profile,
        bool $complex,
        string $question,
        array $history,
        array $hits,
        ?string $readingContext,
        Closure $onText,
    ): array {
        $extracts = [];
        foreach ($hits as $n => $hit) {
            $metaTag = !empty($hit['sop_id'])
                ? " (sop_id: {$hit['sop_id']})"
                : (!empty($hit['lesson']) ? " (lesson_id: {$hit['lesson']})" : '');
            $extracts[] = '[' . ($n + 1) . "] {$hit['label']}{$metaTag}\n{$hit['body']}";
        }

        $messages = [];
        foreach ($history as $turn) {
            if ($turn['answer'] !== null) {
                $messages[] = ['role' => 'user', 'content' => $turn['question']];
                $messages[] = ['role' => 'assistant', 'content' => $turn['answer']];
            }
        }

        $reading = $readingContext !== null ? "\n\n{$readingContext}" : '';
        $extractsBlock = $extracts !== []
            ? "<extraits>\n" . implode("\n\n", $extracts) . "\n</extraits>"
            : "<extraits>\nAucun extrait pré-chargé pour cette requête. Utilise tes outils sécurisés (`learner_search_knowledge`, `learner_check_progress`, `learner_find_onboarding_agent`) si pertinent, sinon appelle `learner_record_gap` et réponds INCONNU.\n</extraits>";
        $messages[] = ['role' => 'user', 'content' => "<question>\n{$question}\n</question>{$reading}\n\n{$extractsBlock}"];

        $held = '';
        $open = false;
        $hadToolCall = false;

        $set = $this->settings();
        $effort = $set[$complex ? 'effort_complex' : 'effort'];
        $run = $this->runtime->run($context, $profile, $messages, [
            'model' => $set[$complex ? 'model_complex' : 'model'],
            'effort' => $effort,
            'system' => (string) file_get_contents($this->root . '/resources/prompts/assistant.md'),
            // A level chosen in the back office lets the model think, with room for it; without one, it answers at once.
            'max_tokens' => $effort === null ? 1500 : 16000,
            'thinking' => $effort !== null ? ['type' => 'adaptive'] : ($complex ? ['type' => 'between_tools'] : ['type' => 'disabled']),
            'on_tool_start' => static function () use (&$held, &$hadToolCall): void {
                $hadToolCall = true;
                $held = '';
            },
            'on_text' => static function (string $delta) use (&$held, &$open, &$hadToolCall, $hits, $onText): void {
                // Only live-stream directly when pre-loaded extracts exist and no tool round narration is expected;
                // otherwise buffer until the final round completes cleanly so tool preambles or INCONNU never leak.
                if ($hits === [] || $hadToolCall) {
                    return;
                }
                if ($open) {
                    $onText($delta);

                    return;
                }
                $held .= $delta;
                $start = ltrim($held);
                if (strlen($start) >= strlen(self::UNKNOWN) || !str_starts_with(self::UNKNOWN, $start)) {
                    if (!str_starts_with($start, self::UNKNOWN)) {
                        $open = true;
                        $onText($held);
                    }
                }
            },
        ]);

        $finalText = trim($run['final_text'] !== '' ? $run['final_text'] : $run['text']);
        if (!$open && $finalText !== '' && !str_starts_with(ltrim($finalText), self::UNKNOWN)) {
            $onText($finalText);
        }

        return [$finalText, [$run['input_tokens'], $run['output_tokens']], $run['model']];
    }

    /**
     * The extracts the answer cites, in the order it cites them, renumbered from 1; the numbers in the text follow.
     *
     * @param list<array<string,mixed>> $hits
     * @return array{0: string, 1: list<array<string,mixed>>}
     */
    private static function cite(string $text, array $hits): array
    {
        $order = [];
        preg_match_all('/\[(\d+)\]/', $text, $found);
        foreach ($found[1] as $number) {
            $n = (int) $number;
            if (isset($hits[$n - 1]) && !isset($order[$n])) {
                $order[$n] = count($order) + 1;
            }
        }
        $answer = (string) preg_replace_callback('/\[(\d+)\]/', static fn(array $m): string => isset($order[(int) $m[1]]) ? '[' . $order[(int) $m[1]] . ']' : '', $text);
        $sources = [];
        foreach (array_keys($order) as $n) {
            $hit = $hits[$n - 1];
            $sources[] = [
                'course' => $hit['course'],
                'lesson' => $hit['lesson'],
                'sop_id' => $hit['sop_id'] ?? null,
                'label' => $hit['label'],
                'kind' => $hit['kind'],
                'start_ms' => $hit['start_ms'],
            ];
        }

        return [trim($answer), $sources];
    }

    /**
     * Walks up `follows_id` up to 12 prior answered turns of this user in this workspace (oldest first).
     *
     * @return list<array<string,mixed>>
     */
    private function previousChain(WorkspaceEntity $workspace, UserEntity $user, string $id, int $maxTurns = 12): array
    {
        $chain = [];
        $seen = [];
        $cursor = $id;
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $userBytes = $user->getId()->getValue()->getBytes();

        for ($i = 0; $i < $maxTurns && $cursor !== null; $i++) {
            if (isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
            $row = $this->db->fetchAssociative(
                'SELECT id, course_id, follows_id, question, answer, sources, status, model, created_at FROM learner_question WHERE id = ? AND workspace_id = ? AND user_id = ?',
                [Uuid::fromString($cursor)->getBytes(), $wsBytes, $userBytes],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($row === false) {
                break;
            }
            $chain[] = self::view($row);
            $cursor = $row['follows_id'] === null ? null : Uuid::fromBytes($row['follows_id'])->toString();
        }

        return array_reverse($chain);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function view(array $row): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'question' => (string) $row['question'],
            'answer' => $row['answer'] === null ? null : (string) $row['answer'],
            'status' => (string) $row['status'],
            'sources' => json_decode((string) $row['sources'], true) ?: [],
            'course' => $row['course_id'] === null ? null : Uuid::fromBytes($row['course_id'])->toString(),
            'model' => isset($row['model']) && is_string($row['model']) ? $row['model'] : null,
            'created_at' => strtotime((string) $row['created_at']),
        ];
    }
}
