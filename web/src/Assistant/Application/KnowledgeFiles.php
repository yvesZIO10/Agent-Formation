<?php

declare(strict_types=1);

namespace Assistant\Application;

use Assistant\Infrastructure\FileTexts;
use Agent\Infrastructure\MediaStore;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\LessonEntity;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Throwable;

/**
 * The files of the published courses read for the assistant (lot 7, PR 4): a PDF or a Word file (a lesson's own
 * document, or attached to any lesson), a video or a sound sent (transcribed). Each file once: its text is kept, a
 * course read again never pays twice; the courses that hold it are read again once it is.
 */
final class KnowledgeFiles
{
    private const FILES_PER_RUN = 3;
    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private MediaStore $store,
        private FileTexts $texts,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** The files of the published courses not read yet, a few by pass; the sounds only when OpenAI is configured. */
    public function readPending(): void
    {
        $sounds = $this->texts->canTranscribe() ? '' : " AND f.kind NOT IN ('video', 'audio')";
        $rows = $this->db->fetchAllAssociative(
            "SELECT f.id FROM course_file f WHERE f.status = 'ready'$sounds AND NOT EXISTS (SELECT 1 FROM knowledge_file k WHERE k.file_id = f.id)"
                . " AND EXISTS (SELECT 1 FROM lesson l JOIN course_section s ON s.id = l.course_section_id JOIN course c ON c.id = s.course_id"
                . " WHERE c.status IN ('published', 'archived') AND (l.course_file_id = f.id OR EXISTS (SELECT 1 FROM lesson_resource r WHERE r.lesson_id = l.id AND r.course_file_id = f.id)))"
                . ' ORDER BY f.created_at LIMIT ' . self::FILES_PER_RUN,
        );
        foreach ($rows as $row) {
            $file = $this->em->find(CourseFileEntity::class, new Id(Uuid::fromBytes($row['id'])->toString()));
            if ($file instanceof CourseFileEntity) {
                $this->read($file);
            }
        }
    }

    /**
     * What the assistant reads of a lesson's files: its own, and those attached to it, already read.
     *
     * @return list<array{name: string, kind: string, content: list<array<string,mixed>>}>
     */
    public function ofLesson(LessonEntity $lesson): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT f.name, k.kind, k.content FROM knowledge_file k JOIN course_file f ON f.id = k.file_id WHERE k.status = 'ready' AND ("
                . 'f.id = (SELECT course_file_id FROM lesson WHERE id = ?) OR f.id IN (SELECT course_file_id FROM lesson_resource WHERE lesson_id = ?)) ORDER BY f.created_at, f.id',
            [$lesson->getId()->getValue()->getBytes(), $lesson->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return array_map(static fn(array $r): array => ['name' => (string) $r['name'], 'kind' => (string) $r['kind'], 'content' => json_decode((string) $r['content'], true) ?: []], $rows);
    }

    private function read(CourseFileEntity $file): void
    {
        $name = mb_strtolower($file->getName());
        $kind = match (true) {
            in_array($file->getKind(), [CourseFileEntity::VIDEO, CourseFileEntity::AUDIO], true) => 'transcript',
            $file->getMime() === 'application/pdf' || str_ends_with($name, '.pdf') => 'pdf',
            $file->getMime() === self::WORD || str_ends_with($name, '.docx') => 'docx',
            default => null,
        };
        $status = 'ready';
        $content = [];
        $language = null;
        $reason = null;
        $cost = 0;
        if ($kind === null) {
            [$status, $reason] = ['skipped', 'Not a PDF, a Word file, a video nor a sound.'];
        } else {
            $path = tempnam(sys_get_temp_dir(), 'file');
            try {
                $this->download($file, $path);
                if ($kind === 'transcript') {
                    $said = $this->texts->transcribe($path);
                    [$content, $language] = [$said['segments'], $said['language']];
                    $cost = (int) round($said['seconds'] * FileTexts::MICRO_USD_PER_SECOND);
                } else {
                    $content = $kind === 'pdf' ? $this->texts->pdf($path) : $this->texts->docx($path);
                }
            } catch (Throwable $failed) {
                [$status, $reason] = ['failed', mb_substr($failed->getMessage(), 0, 250)];
                $this->logger?->warning('assistant_file_unread', ['file' => (string) $file->getId(), 'reason' => $failed->getMessage()]);
            } finally {
                @unlink($path);
            }
        }

        $bytes = $file->getId()->getValue()->getBytes();
        $this->db->insert('knowledge_file', [
            'file_id' => $bytes, 'workspace_id' => $file->getWorkspace()->getId()->getValue()->getBytes(), 'kind' => $kind ?? 'other',
            'status' => $status, 'content' => json_encode($content, JSON_UNESCAPED_UNICODE), 'language' => $language, 'reason' => $reason,
            'cost_micro_usd' => $cost, 'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['file_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        // The courses that hold it are read again at the next pass, its text with them.
        $this->db->executeStatement(
            "UPDATE knowledge_course SET indexed_at = '2000-01-01 00:00:00' WHERE course_id IN (SELECT s.course_id FROM lesson l JOIN course_section s ON s.id = l.course_section_id"
                . ' WHERE l.course_file_id = ? OR l.id IN (SELECT lesson_id FROM lesson_resource WHERE course_file_id = ?))',
            [$bytes, $bytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** The file from the bucket to a temporary file, never whole in memory. */
    private function download(CourseFileEntity $file, string $path): void
    {
        $object = $this->store->stream($file->key());
        if ($object === null) {
            throw new \RuntimeException('The file is no longer in the storage.');
        }
        $out = fopen($path, 'wb');
        $body = $object['body'];
        while (!$body->eof()) {
            fwrite($out, $body->read(1 << 20));
        }
        fclose($out);
    }
}
