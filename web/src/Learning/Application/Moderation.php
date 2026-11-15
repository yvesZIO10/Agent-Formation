<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The moderation of a course's community (lot 6, palier 5, PR 4), decided on 15/11: a message appears at once;
 * anyone who reads it reports it, with a reason; who builds the courses hides it, restores it or keeps it, from
 * the « À modérer » queue. A hidden message disappears for all but its author, who sees that it is hidden.
 * Nothing is deleted: every gesture is written in moderation_log, with who, when and why.
 * The kinds are open: a step of a tutorial (C6) will come in the same tables.
 */
class Moderation
{
    public const REASONS = ['offensive', 'spam', 'off_topic', 'wrong', 'other'];
    public const KINDS = ['review', 'question', 'answer'];

    /** Every message of a course's community, in one shape. */
    private const ITEMS = "(SELECT 'review' AS kind, r.id, r.workspace_id, r.course_id, r.user_id, r.hidden_at, r.created_at, NULL AS title, r.body, r.rating FROM course_review r
        UNION ALL SELECT 'question', q.id, q.workspace_id, q.course_id, q.user_id, q.hidden_at, q.created_at, q.title, q.body, NULL FROM course_question q
        UNION ALL SELECT 'answer', a.id, a.workspace_id, q.course_id, a.user_id, a.hidden_at, a.created_at, q.title, a.body, NULL FROM course_answer a JOIN course_question q ON q.id = a.question_id)";

    public function __construct(
        private Connection $db,
        private Notifications $notifications,
    ) {
    }

    /**
     * Reported once a person; the training team is told at the first report of a message.
     *
     * @param array<string,mixed> $input
     */
    public function report(CourseEntity $course, UserEntity $user, array $input): void
    {
        $item = $this->item($input['kind'] ?? null, $input['item'] ?? null);
        if ($item === null || $item['course_id'] !== $course->getId()->getValue()->getBytes() || $item['hidden_at'] !== null) {
            throw new InvalidArgumentException('This message does not exist.');
        }
        $reason = $input['reason'] ?? null;
        if (!in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Say why you report it.');
        }
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        if (mb_strlen($note) > 1000) {
            throw new InvalidArgumentException('Write 1000 characters at most.');
        }
        $first = $this->open($item) === 0;
        try {
            $this->db->insert('content_report', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $item['workspace_id'],
                'course_id' => $item['course_id'],
                'kind' => $item['kind'],
                'item_id' => $item['id'],
                'user_id' => $user->getId()->getValue()->getBytes(),
                'reason' => $reason,
                'note' => $note === '' ? null : $note,
                'created_at' => time(),
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'item_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        } catch (UniqueConstraintViolationException) {
            return; // Reported already by this person: once is enough.
        }
        if ($first) {
            $me = $user->getId()->getValue()->getBytes();
            foreach (Questions::team($this->db, $course) as $person) {
                if ($person !== $me) {
                    $this->notifications->notify(Uuid::fromBytes($person)->toString(), (string) $course->getWorkspace()->getId(), 'report', $course->getTitle(), '/app/moderation');
                }
            }
        }
    }

    /**
     * The messages reported and not handled yet, the oldest report first; and those hidden, the latest first.
     *
     * @return array{reported: list<array<string,mixed>>, hidden: list<array<string,mixed>>}
     */
    public function queue(WorkspaceEntity $workspace): array
    {
        $ws = $workspace->getId()->getValue()->getBytes();
        $reported = $this->db->fetchAllAssociative(
            'SELECT i.*, c.title AS course_title, u.first_name, u.last_name, MIN(p.created_at) AS first_report
             FROM ' . self::ITEMS . ' i JOIN content_report p ON p.kind = i.kind AND p.item_id = i.id AND p.resolved_at IS NULL
             JOIN course c ON c.id = i.course_id JOIN user u ON u.id = i.user_id
             WHERE i.workspace_id = ? AND i.hidden_at IS NULL
             GROUP BY i.kind, i.id, i.workspace_id, i.course_id, i.user_id, i.hidden_at, i.created_at, i.title, i.body, i.rating, c.title, u.first_name, u.last_name
             ORDER BY first_report ASC LIMIT 200',
            [$ws],
            [ParameterType::BINARY],
        );
        $hidden = $this->db->fetchAllAssociative(
            'SELECT i.*, c.title AS course_title, u.first_name, u.last_name
             FROM ' . self::ITEMS . ' i JOIN course c ON c.id = i.course_id JOIN user u ON u.id = i.user_id
             WHERE i.workspace_id = ? AND i.hidden_at IS NOT NULL ORDER BY i.hidden_at DESC LIMIT 200',
            [$ws],
            [ParameterType::BINARY],
        );

        return ['reported' => $this->views($reported), 'hidden' => $this->views($hidden)];
    }

    /**
     * Hidden (a reason is asked), restored, or kept as it is; the reports open on it are closed but by a restore.
     *
     * @throws InvalidArgumentException
     */
    public function act(WorkspaceEntity $workspace, UserEntity $by, string $kind, string $id, string $action, mixed $reason): void
    {
        $item = $this->item($kind, $id);
        if ($item === null || $item['workspace_id'] !== $workspace->getId()->getValue()->getBytes()) {
            throw new InvalidArgumentException('This message does not exist.');
        }
        $reason = is_string($reason) ? mb_substr(trim($reason), 0, 500) : '';
        if ($action === 'hide' && $reason === '') {
            throw new InvalidArgumentException('Say why it is hidden.');
        }
        $table = ['review' => 'course_review', 'question' => 'course_question', 'answer' => 'course_answer'][$kind];
        $now = time();
        if ($action !== 'keep') {
            $this->db->update($table, ['hidden_at' => $action === 'hide' ? $now : null], ['id' => $item['id']], ['id' => ParameterType::BINARY]);
        }
        if ($kind === 'answer' && $action === 'hide') {
            // An answer kept, hidden: its question waits for an answer again.
            $this->db->update('course_question', ['accepted_answer_id' => null], ['accepted_answer_id' => $item['id']], ['accepted_answer_id' => ParameterType::BINARY]);
        }
        if ($action !== 'restore') {
            $this->db->executeStatement(
                'UPDATE content_report SET resolved_at = ? WHERE kind = ? AND item_id = ? AND resolved_at IS NULL',
                [$now, $kind, $item['id']],
                [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY],
            );
        }
        $this->db->insert('moderation_log', [
            'id' => Uuid::uuid7()->getBytes(),
            'workspace_id' => $item['workspace_id'],
            'kind' => $kind,
            'item_id' => $item['id'],
            'action' => $action,
            'by_name' => mb_substr(trim($by->getFirstName()->value . ' ' . $by->getLastName()->value), 0, 255),
            'reason' => $reason === '' ? null : $reason,
            'created_at' => $now,
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'item_id' => ParameterType::BINARY]);
    }

    /** @return array<string,mixed>|null */
    private function item(mixed $kind, mixed $id): ?array
    {
        if (!in_array($kind, self::KINDS, true) || !is_string($id) || !Uuid::isValid($id)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT i.* FROM ' . self::ITEMS . ' i WHERE i.kind = ? AND i.id = ?',
            [$kind, Uuid::fromString($id)->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $item */
    private function open(array $item): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM content_report WHERE kind = ? AND item_id = ? AND resolved_at IS NULL',
            [$item['kind'], $item['id']],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function views(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $reports = $this->db->fetchAllAssociative(
            'SELECT p.kind, p.item_id, p.reason, p.note, p.created_at, u.first_name, u.last_name FROM content_report p JOIN user u ON u.id = p.user_id
             WHERE p.item_id IN (?) AND p.resolved_at IS NULL ORDER BY p.created_at ASC',
            [$ids],
            [ArrayParameterType::BINARY],
        );
        $logs = $this->db->fetchAllAssociative(
            'SELECT kind, item_id, action, by_name, reason, created_at FROM moderation_log WHERE item_id IN (?) ORDER BY created_at DESC, id DESC',
            [$ids],
            [ArrayParameterType::BINARY],
        );

        return array_map(static function (array $row) use ($reports, $logs): array {
            $mine = static fn(array $r): bool => $r['kind'] === $row['kind'] && $r['item_id'] === $row['id'];

            return [
                'kind' => $row['kind'],
                'id' => Uuid::fromBytes($row['id'])->toString(),
                'course' => ['id' => Uuid::fromBytes($row['course_id'])->toString(), 'title' => $row['course_title']],
                'author' => Reviews::signature((string) $row['first_name'], (string) $row['last_name']),
                'title' => $row['title'],
                'body' => $row['body'],
                'rating' => $row['rating'] === null ? null : (int) $row['rating'],
                'created_at' => (int) $row['created_at'],
                'hidden_at' => $row['hidden_at'] === null ? null : (int) $row['hidden_at'],
                'reports' => array_values(array_map(static fn(array $r): array => [
                    'reason' => $r['reason'],
                    'note' => $r['note'],
                    'by' => Reviews::signature((string) $r['first_name'], (string) $r['last_name']),
                    'at' => (int) $r['created_at'],
                ], array_filter($reports, $mine))),
                'history' => array_values(array_map(static fn(array $l): array => [
                    'action' => $l['action'],
                    'by' => $l['by_name'],
                    'reason' => $l['reason'],
                    'at' => (int) $l['created_at'],
                ], array_filter($logs, $mine))),
            ];
        }, $rows);
    }
}
