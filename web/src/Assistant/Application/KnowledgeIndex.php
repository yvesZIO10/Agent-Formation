<?php

declare(strict_types=1);

namespace Assistant\Application;

use Assistant\Infrastructure\Embeddings;
use Assistant\Infrastructure\Qdrant;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;

/**
 * The index of the assistant of the learners (lot 7, PR 1). MySQL keeps the fragments of the published courses and
 * their vectors; Qdrant indexes them. Each minute, the cron reads again the courses changed since (and every course
 * once a day: a voice-over corrected on a video changes no course), keeps the fragments whose text did not change,
 * computes the meaning of the new ones and pushes them; a course no longer published, or gone, leaves the index.
 */
final class KnowledgeIndex
{
    private const COURSES_PER_RUN = 20;
    private const POINTS_PER_PUSH = 64;
    private const PUSHES_PER_RUN = 10;

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private KnowledgeSources $sources,
        private KnowledgeFiles $files,
        private Embeddings $embeddings,
        private Qdrant $qdrant,
        private ?LoggerInterface $logger = null,
        private ?WorkspaceKnowledge $workspaceKnowledge = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->run();
    }

    /** One pass: forget, read again, compute, push. */
    public function run(?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();
        $this->qdrant->ensure();
        $this->forgetGone();
        // The files of the courses read first: their courses are read again in this same pass (PR 4).
        $this->files->readPending();
        foreach ($this->dueCourses($now) as $bytes) {
            $course = $this->em->find(CourseEntity::class, new Id(Uuid::fromBytes($bytes)->toString()));
            if ($course instanceof CourseEntity) {
                $this->scope->within($course->getWorkspace(), fn() => $this->refresh($course, $now));
            }
        }
        $this->embedMissing();
        $this->push();
        $this->workspaceKnowledge?->embedMissing();
    }

    /**
     * The fragments of one course written again: those unchanged kept with their vector, the new ones waiting for
     * theirs, the others removed from the index and from MySQL.
     */
    public function refresh(CourseEntity $course, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();
        $courseBytes = $course->getId()->getValue()->getBytes();
        $workspaceBytes = $course->getWorkspace()->getId()->getValue()->getBytes();
        $kept = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, hash FROM knowledge_chunk WHERE course_id = ?', [$courseBytes], [ParameterType::BINARY]) as $row) {
            $kept[$row['hash']][] = $row['id'];
        }

        $language = $course->getLanguage();
        foreach ($this->sources->of($course) as $position => $chunk) {
            $lesson = $chunk['lesson']?->getId()->getValue()->getBytes();
            $hash = hash('sha256', implode("\0", [$chunk['kind'], $chunk['label'], $chunk['body'], (string) $chunk['start_ms'], (string) $chunk['end_ms'], bin2hex((string) $lesson), $language]));
            $same = isset($kept[$hash]) ? array_shift($kept[$hash]) : null;
            if ($same !== null) {
                $this->db->update('knowledge_chunk', ['position' => $position], ['id' => $same], ['id' => ParameterType::BINARY]);
                continue;
            }
            $this->db->insert('knowledge_chunk', [
                'id' => Uuid::uuid7()->getBytes(), 'workspace_id' => $workspaceBytes, 'course_id' => $courseBytes, 'lesson_id' => $lesson,
                'kind' => $chunk['kind'], 'position' => $position, 'label' => $chunk['label'], 'body' => $chunk['body'],
                'start_ms' => $chunk['start_ms'], 'end_ms' => $chunk['end_ms'], 'language' => $language, 'hash' => $hash,
                'embedding' => null, 'indexed' => 0, 'created_at' => $now->format('Y-m-d H:i:s'),
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'lesson_id' => ParameterType::BINARY]);
        }

        $gone = array_merge(...array_values($kept));
        if ($gone !== []) {
            $this->qdrant->delete(array_map(static fn(string $id): string => Uuid::fromBytes($id)->toString(), $gone));
            $this->db->executeStatement('DELETE FROM knowledge_chunk WHERE id IN (?)', [$gone], [ArrayParameterType::BINARY]);
        }
        $this->db->executeStatement(
            'INSERT INTO knowledge_course (course_id, workspace_id, indexed_at, checked_at) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE indexed_at = VALUES(indexed_at), checked_at = VALUES(checked_at)',
            [$courseBytes, $workspaceBytes, $course->getUpdatedAt()->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * The fragments closest to a question, among the courses given of one company: by meaning and by words, or by
     * words alone when the meaning cannot be computed. Read back from MySQL, the company and the course checked again.
     *
     * @param list<string> $courses ids of the courses the person may read
     * @param list<float>|false|null $meaning the meaning of the question when already known, false when it cannot be
     * @return list<array{id: string, course: string, lesson: ?string, kind: string, label: string, body: string, start_ms: ?int, end_ms: ?int, score: float}>
     */
    public function search(string $workspace, array $courses, string $question, int $limit = 8, array|false|null $meaning = null): array
    {
        if ($courses === [] || trim($question) === '') {
            return [];
        }
        $meaning = $meaning === null ? $this->meaning($question) : ($meaning ?: null);
        $hits = $this->qdrant->search($workspace, array_values($courses), $meaning, Words::vector($question), $limit);
        if ($hits === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, course_id, lesson_id, kind, label, body, start_ms, end_ms FROM knowledge_chunk WHERE id IN (?) AND workspace_id = ? AND course_id IN (?)',
            [array_map(static fn(array $h): string => Uuid::fromString($h['id'])->getBytes(), $hits), Uuid::fromString($workspace)->getBytes(), array_map(static fn(string $c): string => Uuid::fromString($c)->getBytes(), $courses)],
            [ArrayParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[Uuid::fromBytes($row['id'])->toString()] = $row;
        }
        $found = [];
        foreach ($hits as $hit) {
            $row = $byId[$hit['id']] ?? null;
            if ($row === null) {
                continue;
            }
            $found[] = [
                'id' => $hit['id'],
                'course' => Uuid::fromBytes($row['course_id'])->toString(),
                'lesson' => $row['lesson_id'] === null ? null : Uuid::fromBytes($row['lesson_id'])->toString(),
                'kind' => (string) $row['kind'],
                'label' => (string) $row['label'],
                'body' => (string) $row['body'],
                'start_ms' => $row['start_ms'] === null ? null : (int) $row['start_ms'],
                'end_ms' => $row['end_ms'] === null ? null : (int) $row['end_ms'],
                'score' => $hit['score'],
            ];
        }

        return $found;
    }

    /**
     * The meaning of a question, or null when its model is not configured or fails, or while the fragments are read
     * again by another one: the words alone then.
     *
     * @return list<float>|null
     */
    public function meaning(string $text): ?array
    {
        $model = $this->embeddings->model();
        if (!$this->embeddings->isConfigured($model) || $this->db->fetchOne('SELECT 1 FROM knowledge_chunk WHERE embedding_model <> ? LIMIT 1', [$model]) !== false) {
            return null;
        }
        try {
            return $this->embeddings->embed([$text], true, $model)[0];
        } catch (Throwable $failed) {
            $this->logger?->warning('assistant_question_meaning_failed', ['reason' => $failed->getMessage()]);

            return null;
        }
    }

    /** The index emptied and made again; the next passes push every fragment back, with the vectors MySQL keeps. */
    public function rebuild(): void
    {
        $this->qdrant->recreate();
        $this->db->executeStatement('UPDATE knowledge_chunk SET indexed = 0');
        $this->workspaceKnowledge?->rebuildAll();
    }

    /**
     * Where the index stands, for the super-admin.
     *
     * @return array<string,mixed>
     */
    public function state(): array
    {
        $points = $this->qdrant->count();
        $model = $this->embeddings->model();
        $files = 'FROM kb_chunk c JOIN kb_item i ON i.id = c.item_id WHERE i.active = 1';
        $other = 'c.embedding_model IS NULL OR c.embedding_model <> ?';
        $courses = (int) $this->db->fetchOne("SELECT COUNT(*) FROM course WHERE status IN ('published', 'archived')");
        $waiting = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM course c LEFT JOIN knowledge_course k ON k.course_id = c.id WHERE c.status IN ('published', 'archived') AND (k.course_id IS NULL OR c.updated_at > k.indexed_at)"
        );

        return [
            'reachable' => $points !== null,
            'points' => $points,
            'chunks' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM knowledge_chunk'),
            'waiting' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM knowledge_chunk WHERE indexed = 0'),
            'courses' => $courses,
            'courses_waiting' => $waiting,
            'meaning' => $this->embeddings->isConfigured($model),
            'model' => $model,
            'models' => array_map(
                fn(string $key, array $m): array => ['value' => $key, 'label' => $m['label'], 'configured' => $this->embeddings->isConfigured($key)],
                array_keys(Embeddings::MODELS),
                array_values(Embeddings::MODELS),
            ),
            // The fragments of the courses and of the companies' files: all of them, and those still to read.
            'passages' => (int) $this->db->fetchOne("SELECT (SELECT COUNT(*) FROM knowledge_chunk) + (SELECT COUNT(*) {$files})"),
            'to_read' => (int) $this->db->fetchOne(
                "SELECT (SELECT COUNT(*) FROM knowledge_chunk c WHERE {$other}) + (SELECT COUNT(*) {$files} AND ({$other}))",
                [$model, $model],
            ),
        ];
    }

    /** The courses gone, or back to draft: their points leave the index, their fragments MySQL. */
    private function forgetGone(): void
    {
        $gone = $this->db->fetchFirstColumn(
            "SELECT k.course_id FROM knowledge_course k LEFT JOIN course c ON c.id = k.course_id WHERE c.id IS NULL OR c.status NOT IN ('published', 'archived')"
        );
        foreach ($gone as $bytes) {
            $this->qdrant->forgetCourse(Uuid::fromBytes($bytes)->toString());
            $this->db->executeStatement('DELETE FROM knowledge_chunk WHERE course_id = ?', [$bytes], [ParameterType::BINARY]);
            $this->db->executeStatement('DELETE FROM knowledge_course WHERE course_id = ?', [$bytes], [ParameterType::BINARY]);
        }
    }

    /**
     * The courses to read again: published or archived, never read, changed since, or not checked for a day.
     *
     * @return list<string> their ids, as bytes
     */
    private function dueCourses(DateTimeImmutable $now): array
    {
        return $this->db->fetchFirstColumn(
            "SELECT c.id FROM course c LEFT JOIN knowledge_course k ON k.course_id = c.id WHERE c.status IN ('published', 'archived')"
                . ' AND (k.course_id IS NULL OR c.updated_at > k.indexed_at OR k.checked_at < ?) ORDER BY k.checked_at IS NOT NULL, k.checked_at LIMIT ' . self::COURSES_PER_RUN,
            [$now->modify('-1 day')->format('Y-m-d H:i:s')],
        );
    }

    /**
     * The meaning of the fragments that have none yet, or read by another model than the one chosen since; on a
     * failure, the next pass. The index first: a fragment is of the new model only once its new vector is there.
     */
    private function embedMissing(): void
    {
        $model = $this->embeddings->model();
        if (!$this->embeddings->isConfigured($model)) {
            return;
        }
        for ($i = 0; $i < self::PUSHES_PER_RUN; $i++) {
            $rows = $this->db->fetchAllAssociative(
                'SELECT id, workspace_id, course_id, label, body FROM knowledge_chunk WHERE embedding_model IS NULL OR embedding_model <> ? LIMIT ' . self::POINTS_PER_PUSH,
                [$model],
            );
            if ($rows === []) {
                return;
            }
            try {
                $vectors = $this->embeddings->embed(array_map(static fn(array $r): string => "{$r['label']}\n{$r['body']}", $rows), model: $model);
            } catch (Throwable $failed) {
                $this->logger?->error('assistant_embeddings_failed', ['reason' => $failed->getMessage()]);

                return;
            }
            $this->qdrant->upsert(array_map(self::point(...), $rows, $vectors));
            foreach ($rows as $n => $row) {
                $this->db->update('knowledge_chunk', ['embedding' => Embeddings::pack($vectors[$n]), 'embedding_model' => $model, 'indexed' => 1], ['id' => $row['id']], ['embedding' => ParameterType::LARGE_OBJECT, 'id' => ParameterType::BINARY]);
            }
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param list<float>|null $vector
     * @return array{id: string, workspace: string, course: string, meaning: list<float>|null, words: array{indices: list<int>, values: list<float>}}
     */
    private static function point(array $row, ?array $vector): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'workspace' => Uuid::fromBytes($row['workspace_id'])->toString(),
            'course' => Uuid::fromBytes($row['course_id'])->toString(),
            'meaning' => $vector,
            'words' => Words::vector("{$row['label']}\n{$row['body']}"),
        ];
    }

    /**
     * The fragments not yet in the index pushed to it: with their meaning when they have one, or by their words
     * alone when OpenAI is not configured (pushed again once their meaning is known).
     */
    private function push(): void
    {
        $meaning = $this->embeddings->isConfigured();
        for ($i = 0; $i < self::PUSHES_PER_RUN; $i++) {
            $rows = $this->db->fetchAllAssociative(
                'SELECT id, workspace_id, course_id, label, body, embedding FROM knowledge_chunk WHERE indexed = 0'
                    . ($meaning ? ' AND embedding IS NOT NULL' : '') . ' LIMIT ' . self::POINTS_PER_PUSH
            );
            if ($rows === []) {
                return;
            }
            $points = [];
            foreach ($rows as $row) {
                $point = self::point($row, $row['embedding'] === null ? null : Embeddings::unpack((string) $row['embedding']));
                if ($point['meaning'] !== null || $point['words']['indices'] !== []) {
                    $points[] = $point;
                }
            }
            $this->qdrant->upsert($points);
            $this->db->executeStatement('UPDATE knowledge_chunk SET indexed = 1 WHERE id IN (?)', [array_column($rows, 'id')], [ArrayParameterType::BINARY]);
        }
    }
}
