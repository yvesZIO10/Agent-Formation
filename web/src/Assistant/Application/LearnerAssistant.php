<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Infrastructure\ClaudeRelay;
use Closure;
use Conversation\Infrastructure\ClaudeStreamReader;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use Learning\Application\Catalogue;
use Learning\Application\Certificates;
use Learning\Application\PurchaseAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The assistant of the learners (lot 7, PR 2). A question is searched among the fragments of the courses the person
 * may read, never elsewhere; Claude answers from the extracts found only, cites them by their number, or says it
 * does not know. Each question is kept, with its answer, the sources cited, the model and what it cost.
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
        #[Inject(WorkspaceKnowledge::class)]
        private ?WorkspaceKnowledge $workspaceKnowledge = null,
    ) {
    }

    /**
     * The settings of the super-admin, read at each question (an option injected stays as it was in a process).
     *
     * @return array{model: string, model_complex: string, daily_limit: int}
     */
    public function settings(): array
    {
        $set = Certificates::platform($this->db, 'assistant');
        $model = in_array($set['model'] ?? null, self::MODELS, true) ? $set['model'] : self::DEFAULTS['model'];
        $complex = in_array($set['model_complex'] ?? null, self::MODELS, true) ? $set['model_complex'] : self::DEFAULTS['model_complex'];
        $limit = is_numeric($set['daily_limit'] ?? null) ? max(1, (int) $set['daily_limit']) : self::DEFAULTS['daily_limit'];

        return ['model' => $model, 'model_complex' => $complex, 'daily_limit' => $limit];
    }

    public function isConfigured(): bool
    {
        return $this->relay->isConfigured();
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
        return array_values(array_map(static fn(array $c): string => (string) $c['id'], $this->catalogue->all($user)));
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
            'SELECT 1 FROM workspace w WHERE w.id = ? AND (w.owner_id = ? OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = w.id AND m.user_id = ?))',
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
        $history = $follows === null ? [] : $this->previousChain($workspace, $user, $follows);
        $lastPrev = $history !== [] ? $history[array_key_last($history)] : null;
        $search = $lastPrev === null ? $question : "{$lastPrev['question']}\n$question";
        // Its meaning, once: to search, and to group it with those alike if it stays unanswered (PR 3).
        $meaning = $courses === [] ? null : $this->index->meaning($search);
        $hits = $this->findExtracts((string) $workspace->getId(), $courses, $search, $course, $lesson, $meaning ?? false);
        $hits = $this->appendLearnerSopHits($workspace, $hits, $search);

        $answer = null;
        $status = 'unanswered';
        $model = null;
        $tokens = [0, 0];
        $cited = [];
        $error = null;
        if ($hits !== []) {
            $settings = $this->settings();
            // A question whose extracts come from three courses or more mixes them: the stronger model.
            $model = count(array_unique(array_column(array_slice($hits, 0, 5), 'course'))) >= 3 ? $settings['model_complex'] : $settings['model'];
            $readingContext = $course !== null ? $this->readingContext($workspace, $course, $lesson) : null;
            try {
                [$text, $tokens] = $this->claude($model, $question, $history, $hits, $readingContext, $onText);
                if (!str_starts_with(ltrim($text), self::UNKNOWN)) {
                    [$answer, $cited] = self::cite($text, $hits);
                    $status = 'answered';
                }
            } catch (Throwable $failed) {
                $status = 'failed';
                $error = $failed;
            }
        }

        $id = Uuid::uuid7();
        $price = self::PRICES[$model ?? ''] ?? [0.0, 0.0];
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
            'embedding' => $status === 'unanswered' && $meaning !== null ? \Assistant\Infrastructure\Embeddings::pack($meaning) : null,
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
        $extracts = $course !== null && in_array($course, $courses, true)
            ? $this->directChunks((string) $workspace->getId(), $course, $lesson, 6)
            : [];

        return [
            'history' => $history,
            'reading' => $reading,
            'extracts' => $extracts,
        ];
    }

    /**
     * RAG lookup executed by GPT-Live's `search_courses` tool during a live voice call:
     * strictly restricted to courses this learner may read.
     *
     * @param list<string> $courses
     * @return array{extracts: list<array<string,mixed>>, sources: list<array<string,mixed>>}
     */
    public function searchForVoice(WorkspaceEntity $workspace, array $courses, string $query, ?string $course, ?string $lesson): array
    {
        $clean = trim($query);
        if ($clean === '') {
            return ['extracts' => [], 'sources' => []];
        }
        $meaning = $courses === [] ? null : $this->index->meaning($clean);
        $hits = $courses === [] ? [] : $this->findExtracts((string) $workspace->getId(), $courses, $clean, $course, $lesson, $meaning ?? false);
        $hits = $this->appendLearnerSopHits($workspace, $hits, $clean);
        $extracts = [];
        $sources = [];
        foreach (array_slice($hits, 0, 5) as $hit) {
            $extracts[] = [
                'label' => $hit['label'],
                'body' => $hit['body'],
                'start_ms' => $hit['start_ms'],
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
     * Merges published, learner-visible SOP chunks from `WorkspaceKnowledge` into learner search hits.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function appendLearnerSopHits(WorkspaceEntity $workspace, array $hits, string $query): array
    {
        if ($this->workspaceKnowledge === null || trim($query) === '') {
            return $hits;
        }
        $sopHits = [];
        try {
            $res = $this->workspaceKnowledge->searchLearnerSops($workspace, $query, 4);
            foreach ($res['chunks'] ?? [] as $chunk) {
                $sopHits[] = [
                    'course' => null,
                    'lesson' => null,
                    'sop_id' => (string) ($chunk['item_id'] ?? ''),
                    'label' => (string) ($chunk['label'] ?? 'Process SOP'),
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
     * so it appears in the learner's assistant thread & history alongside written exchanges.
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
        $cleanSources = array_values(array_map(static fn(array $s): array => [
            'course' => (string) ($s['course'] ?? ''),
            'lesson' => isset($s['lesson']) && is_string($s['lesson']) ? $s['lesson'] : null,
            'label' => (string) ($s['label'] ?? ''),
            'kind' => (string) ($s['kind'] ?? 'step'),
            'start_ms' => isset($s['start_ms']) && is_numeric($s['start_ms']) ? (int) $s['start_ms'] : null,
        ], array_filter($sources, static fn(mixed $s): bool => is_array($s) && !empty($s['course']) && !empty($s['label']))));

        $this->db->insert('learner_question', [
            'id' => $id->getBytes(),
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => $user->getId()->getValue()->getBytes(),
            'course_id' => $course === null ? null : Uuid::fromString($course)->getBytes(),
            'lesson_id' => $lesson === null ? null : Uuid::fromString($lesson)->getBytes(),
            'follows_id' => null,
            'question' => $q !== '' ? $q : 'Question vocale',
            'answer' => $a,
            'sources' => json_encode($cleanSources, JSON_UNESCAPED_UNICODE),
            'status' => 'answered',
            'model' => $model,
            'input_tokens' => max(0, $inTokens),
            'output_tokens' => max(0, $outTokens),
            'cost_micro_usd' => 0,
            'embedding' => null,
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
            'answer' => $a,
            'status' => 'answered',
            'sources' => $cleanSources,
            'course' => $course,
            'model' => $model,
            'created_at' => time(),
        ];
    }

    /**
     * Retrieves the most relevant fragments: when the learner is reading a specific course/lesson,
     * prioritizes that course and ensures direct lesson/course fragments are available for summary
     * or "this video / this lesson" prompts.
     *
     * @param list<string> $courses
     * @param list<float>|false $meaning
     * @return list<array<string,mixed>>
     */
    private function findExtracts(string $workspaceId, array $courses, string $search, ?string $course, ?string $lesson, array|false $meaning): array
    {
        if ($courses === []) {
            return [];
        }
        if ($course === null) {
            return $this->index->search($workspaceId, $courses, $search, self::EXTRACTS, $meaning);
        }

        $merged = [];
        $seen = [];
        $push = static function (array $items) use (&$merged, &$seen): void {
            foreach ($items as $item) {
                $id = (string) ($item['id'] ?? '');
                if ($id === '' || isset($seen[$id])) {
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
        $courseHits = $this->index->search($workspaceId, [$course], $search, self::EXTRACTS, $meaning);

        if ($lesson !== null) {
            $lessonHits = array_values(array_filter($courseHits, static fn(array $h): bool => ($h['lesson'] ?? null) === $lesson));
            if ($deictic || count($lessonHits) < 4) {
                $directLesson = $this->directChunks($workspaceId, $course, $lesson, 6);
                $push($deictic ? $directLesson : $lessonHits);
                $push($deictic ? $lessonHits : $directLesson);
            } else {
                $push($lessonHits);
            }
        } elseif ($deictic || count($courseHits) < 3) {
            $directCourse = $this->directChunks($workspaceId, $course, null, 6);
            $push($deictic ? $directCourse : $courseHits);
            $push($deictic ? $courseHits : $directCourse);
        }

        $push($courseHits);

        if (count($merged) < self::EXTRACTS && count($courses) > 1 && !$deictic) {
            $others = array_values(array_filter($courses, static fn(string $c): bool => $c !== $course));
            if ($others !== []) {
                $push($this->index->search($workspaceId, $others, $search, self::EXTRACTS - count($merged), $meaning));
            }
        }

        return array_slice($merged, 0, self::EXTRACTS);
    }

    /**
     * Ordered indexed fragments for the currently open lesson or course (used for summary & step recap questions).
     *
     * @return list<array<string,mixed>>
     */
    private function directChunks(string $workspaceId, string $courseId, ?string $lessonId, int $limit): array
    {
        $sql = 'SELECT id, course_id, lesson_id, kind, label, body, start_ms, end_ms FROM knowledge_chunk WHERE workspace_id = ? AND course_id = ?';
        $params = [Uuid::fromString($workspaceId)->getBytes(), Uuid::fromString($courseId)->getBytes()];
        $types = [ParameterType::BINARY, ParameterType::BINARY];
        if ($lessonId !== null) {
            $sql .= ' AND lesson_id = ?';
            $params[] = Uuid::fromString($lessonId)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        $sql .= ' ORDER BY position ASC LIMIT ' . max(1, $limit);
        $rows = $this->db->fetchAllAssociative($sql, $params, $types);

        return array_map(static fn(array $row): array => [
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
    }

    /** Human-readable course/lesson context sentence for Claude when the learner asks beside a course. */
    private function readingContext(WorkspaceEntity $workspace, string $courseId, ?string $lessonId): ?string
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

    /**
     * The answer of Claude, streamed: the first words held back until they cannot be « INCONNU ».
     *
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $hits
     * @param Closure(string): void $onText
     * @return array{0: string, 1: array{0: int, 1: int}}
     */
    private function claude(string $model, string $question, array $history, array $hits, ?string $readingContext, Closure $onText): array
    {
        $extracts = [];
        foreach ($hits as $n => $hit) {
            $extracts[] = '[' . ($n + 1) . "] {$hit['label']}\n{$hit['body']}";
        }
        $messages = [];
        foreach ($history as $turn) {
            if ($turn['answer'] !== null) {
                $messages[] = ['role' => 'user', 'content' => $turn['question']];
                $messages[] = ['role' => 'assistant', 'content' => $turn['answer']];
            }
        }
        $reading = $readingContext !== null ? "\n\n{$readingContext}" : '';
        $messages[] = ['role' => 'user', 'content' => "<question>\n$question\n</question>$reading\n\n<extraits>\n" . implode("\n\n", $extracts) . "\n</extraits>"];
        $body = [
            'model' => $model,
            'max_tokens' => 1500,
            'system' => (string) file_get_contents($this->root . '/resources/prompts/assistant.md'),
            'messages' => $messages,
            'stream' => true,
        ] + match ($model) {
            // Short answers from given extracts: no thinking where the model allows it off.
            'claude-haiku-5-5' => ['thinking' => ['type' => 'disabled']],
            'claude-sonnet-5-5' => ['thinking' => ['type' => 'between_tools']],
            default => ['output_config' => ['effort' => 'low']],
        };

        $held = '';
        $open = false;
        $reader = new ClaudeStreamReader(static function (string $text) use (&$held, &$open, $onText): void {
            if ($open) {
                $onText($text);

                return;
            }
            $held .= $text;
            $start = ltrim($held);
            if (strlen($start) >= strlen(self::UNKNOWN) || !str_starts_with(self::UNKNOWN, $start)) {
                if (!str_starts_with($start, self::UNKNOWN)) {
                    $open = true;
                    $onText($held);
                }
            }
        });
        $response = $this->relay->stream((string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException("Claude answered {$response->getStatusCode()}.");
        }
        $reader->read($response->chunks());
        if ($reader->stopReason() === 'refusal') {
            throw new RuntimeException('Claude refused to answer.');
        }
        $text = implode('', array_map(static fn(array $b): string => ($b['type'] ?? '') === 'text' ? (string) ($b['text'] ?? '') : '', $reader->blocks()));
        if (!$open && !str_starts_with(ltrim($text), self::UNKNOWN)) {
            $onText($text);
        }

        return [trim($text), [$reader->inputTokens(), $reader->outputTokens()]];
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
     * Walks up `follows_id` up to 4 prior answered turns of this user in this workspace (oldest first).
     *
     * @return list<array<string,mixed>>
     */
    private function previousChain(WorkspaceEntity $workspace, UserEntity $user, string $id, int $maxTurns = 4): array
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
