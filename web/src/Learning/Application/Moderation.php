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
 *
 * The super-admin (palier 7, PR 2) reads the same queue for the whole platform and acts in it as « la plateforme »;
 * a course on sale is reported from the shop window, by anyone, signed in or not, and only the super-admin sees it.
 */
class Moderation
{
    public const REASONS = ['offensive', 'spam', 'off_topic', 'wrong', 'other'];
    public const KINDS = ['review', 'question', 'answer'];
    public const LISTING_REASONS = ['offensive', 'misleading', 'rights', 'other'];

    /** A report the company has not handled after these days goes up in the queue of the super-admin. */
    public const LATE_DAYS = 7;

    /** Every message of a course's community, in one shape. */
    private const ITEMS = "(SELECT 'review' AS kind, r.id, r.workspace_id, r.course_id, r.user_id, r.hidden_at, r.created_at, NULL AS title, r.body, r.rating FROM course_review r
        UNION ALL SELECT 'question', q.id, q.workspace_id, q.course_id, q.user_id, q.hidden_at, q.created_at, q.title, q.body, NULL FROM course_question q
        UNION ALL SELECT 'answer', a.id, a.workspace_id, q.course_id, a.user_id, a.hidden_at, a.created_at, q.title, a.body, NULL FROM course_answer a JOIN course_question q ON q.id = a.question_id)";

    public function __construct(
        private Connection $db,
        private Notifications $notifications,
        private Listings $listings,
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
     * Of one company; or, for the super-admin, of the whole platform, each with its company.
     *
     * @return array{reported: list<array<string,mixed>>, hidden: list<array<string,mixed>>}
     */
    public function queue(?WorkspaceEntity $workspace = null): array
    {
        [$where, $params, $types] = $workspace === null
            ? ['', [], []]
            : [' AND i.workspace_id = ?', [$workspace->getId()->getValue()->getBytes()], [ParameterType::BINARY]];
        $reported = $this->db->fetchAllAssociative(
            'SELECT i.*, c.title AS course_title, w.name AS company, u.first_name, u.last_name, MIN(p.created_at) AS first_report
             FROM ' . self::ITEMS . ' i JOIN content_report p ON p.kind = i.kind AND p.item_id = i.id AND p.resolved_at IS NULL
             JOIN course c ON c.id = i.course_id JOIN user u ON u.id = i.user_id JOIN workspace w ON w.id = i.workspace_id
             WHERE i.hidden_at IS NULL' . $where . '
             GROUP BY i.kind, i.id, i.workspace_id, i.course_id, i.user_id, i.hidden_at, i.created_at, i.title, i.body, i.rating, c.title, w.name, u.first_name, u.last_name
             ORDER BY first_report ASC LIMIT 200',
            $params,
            $types,
        );
        $hidden = $this->db->fetchAllAssociative(
            'SELECT i.*, c.title AS course_title, w.name AS company, u.first_name, u.last_name
             FROM ' . self::ITEMS . ' i JOIN course c ON c.id = i.course_id JOIN user u ON u.id = i.user_id JOIN workspace w ON w.id = i.workspace_id
             WHERE i.hidden_at IS NOT NULL' . $where . ' ORDER BY i.hidden_at DESC LIMIT 200',
            $params,
            $types,
        );

        return ['reported' => $this->views($reported), 'hidden' => $this->views($hidden)];
    }

    /**
     * Hidden (a reason is asked), restored, or kept as it is; the reports open on it are closed but by a restore.
     * With no company, by the super-admin, anywhere: the company reads « la plateforme ».
     *
     * @throws InvalidArgumentException
     */
    public function act(?WorkspaceEntity $workspace, UserEntity $by, string $kind, string $id, string $action, mixed $reason): void
    {
        $item = $this->item($kind, $id);
        if ($item === null || ($workspace !== null && $item['workspace_id'] !== $workspace->getId()->getValue()->getBytes())) {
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
        $this->log($item['workspace_id'], $kind, $item['id'], $action, $by, $workspace === null, $reason);
    }

    /**
     * A course on sale reported from the shop window, by anyone: once a signed-in person; the visitors are held
     * by the rate limit of the request. Only the super-admin sees these reports.
     *
     * @param array<string,mixed> $input
     * @throws InvalidArgumentException
     */
    public function reportListing(string $id, ?UserEntity $user, array $input): void
    {
        $row = Uuid::isValid($id)
            ? $this->db->fetchAssociative("SELECT id, workspace_id, course_id FROM listing WHERE id = ? AND status = 'live'", [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY])
            : false;
        if ($row === false) {
            throw new InvalidArgumentException('This course is not on sale.');
        }
        $reason = $input['reason'] ?? null;
        if (!in_array($reason, self::LISTING_REASONS, true)) {
            throw new InvalidArgumentException('Say why you report it.');
        }
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        if (mb_strlen($note) > 1000) {
            throw new InvalidArgumentException('Write 1000 characters at most.');
        }
        try {
            $this->db->insert('content_report', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $row['workspace_id'],
                'course_id' => $row['course_id'],
                'kind' => 'listing',
                'item_id' => $row['id'],
                'user_id' => $user?->getId()->getValue()->getBytes(),
                'reason' => $reason,
                'note' => $note === '' ? null : $note,
                'created_at' => time(),
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'item_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        } catch (UniqueConstraintViolationException) {
            return; // Reported already by this person.
        }
    }

    /**
     * The courses on sale reported and not handled yet, the oldest report first.
     *
     * @return list<array<string,mixed>>
     */
    public function listings(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT 'listing' AS kind, l.id, l.workspace_id, l.course_id, NULL AS user_id, NULL AS hidden_at, l.created_at, NULL AS title, l.pitch AS body, NULL AS rating,
                l.status, c.title AS course_title, w.name AS company, NULL AS first_name, NULL AS last_name, MIN(p.created_at) AS first_report
             FROM content_report p JOIN listing l ON l.id = p.item_id JOIN course c ON c.id = l.course_id JOIN workspace w ON w.id = l.workspace_id
             WHERE p.kind = 'listing' AND p.resolved_at IS NULL
             GROUP BY l.id, l.workspace_id, l.course_id, l.created_at, l.pitch, l.status, c.title, w.name
             ORDER BY first_report ASC LIMIT 200",
        );

        return $this->views($rows);
    }

    /**
     * A reported course withdrawn from the sale (a reason is asked, for the company), or kept on sale; its reports
     * are closed either way.
     *
     * @throws InvalidArgumentException
     */
    public function actListing(string $id, string $action, mixed $reason, UserEntity $by): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative('SELECT id, workspace_id, status FROM listing WHERE id = ?', [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]) : false;
        if ($row === false || !in_array($action, ['withdraw', 'keep'], true)) {
            throw new InvalidArgumentException('This sheet of sale does not exist.');
        }
        if ($action === 'withdraw' && (!is_string($reason) || trim($reason) === '')) {
            throw new InvalidArgumentException('Say why, for the company.');
        }
        if ($action === 'withdraw' && $row['status'] === Listings::LIVE) {
            $this->listings->decide($id, 'withdraw', $reason, $by);
        }
        $this->db->executeStatement(
            "UPDATE content_report SET resolved_at = ? WHERE kind = 'listing' AND item_id = ? AND resolved_at IS NULL",
            [time(), $row['id']],
            [ParameterType::INTEGER, ParameterType::BINARY],
        );
        $this->log($row['workspace_id'], 'listing', $row['id'], $action, $by, true, $reason);
    }

    /**
     * The last gestures of the moderation over the whole platform, the latest first, for the super-admin.
     *
     * @return list<array<string,mixed>>
     */
    public function journal(): array
    {
        // ponytail: 100 last gestures; a page and a filter by company once the journal is read often.
        $rows = $this->db->fetchAllAssociative(
            'SELECT g.kind, g.action, g.by_name, g.by_platform, g.reason, g.created_at, w.name AS company, COALESCE(ci.title, cl.title) AS course_title
             FROM moderation_log g JOIN workspace w ON w.id = g.workspace_id
             LEFT JOIN ' . self::ITEMS . " i ON g.kind <> 'listing' AND i.kind = g.kind AND i.id = g.item_id
             LEFT JOIN course ci ON ci.id = i.course_id
             LEFT JOIN listing l ON g.kind = 'listing' AND l.id = g.item_id
             LEFT JOIN course cl ON cl.id = l.course_id
             ORDER BY g.created_at DESC, g.id DESC LIMIT 100",
        );

        return array_map(static fn(array $g): array => [
            'kind' => $g['kind'],
            'action' => $g['action'],
            'by' => $g['by_name'],
            'platform' => (bool) $g['by_platform'],
            'reason' => $g['reason'],
            'at' => (int) $g['created_at'],
            'company' => $g['company'],
            'course' => $g['course_title'],
        ], $rows);
    }

    /** A gesture of the moderation, kept: who, when, why; by the platform or by the company. */
    private function log(string $workspace, string $kind, string $item, string $action, UserEntity $by, bool $platform, mixed $reason): void
    {
        $reason = is_string($reason) ? mb_substr(trim($reason), 0, 500) : '';
        $this->db->insert('moderation_log', [
            'id' => Uuid::uuid7()->getBytes(),
            'workspace_id' => $workspace,
            'kind' => $kind,
            'item_id' => $item,
            'action' => $action,
            'by_name' => mb_substr(trim($by->getFirstName()->value . ' ' . $by->getLastName()->value), 0, 255),
            'by_platform' => $platform ? 1 : 0,
            'reason' => $reason === '' ? null : $reason,
            'created_at' => time(),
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
            'SELECT p.kind, p.item_id, p.reason, p.note, p.created_at, u.first_name, u.last_name FROM content_report p LEFT JOIN user u ON u.id = p.user_id
             WHERE p.item_id IN (?) AND p.resolved_at IS NULL ORDER BY p.created_at ASC',
            [$ids],
            [ArrayParameterType::BINARY],
        );
        $logs = $this->db->fetchAllAssociative(
            'SELECT kind, item_id, action, by_name, by_platform, reason, created_at FROM moderation_log WHERE item_id IN (?) ORDER BY created_at DESC, id DESC',
            [$ids],
            [ArrayParameterType::BINARY],
        );

        $late = time() - self::LATE_DAYS * 86400;

        return array_map(static function (array $row) use ($reports, $logs, $late): array {
            $mine = static fn(array $r): bool => $r['kind'] === $row['kind'] && $r['item_id'] === $row['id'];

            return [
                'kind' => $row['kind'],
                'id' => Uuid::fromBytes($row['id'])->toString(),
                'course' => ['id' => Uuid::fromBytes($row['course_id'])->toString(), 'title' => $row['course_title']],
                'company' => $row['company'] ?? null,
                'status' => $row['status'] ?? null,
                'late' => isset($row['first_report']) && (int) $row['first_report'] <= $late,
                'author' => $row['user_id'] === null ? null : Reviews::signature((string) $row['first_name'], (string) $row['last_name']),
                'title' => $row['title'],
                'body' => $row['body'],
                'rating' => $row['rating'] === null ? null : (int) $row['rating'],
                'created_at' => (int) $row['created_at'],
                'hidden_at' => $row['hidden_at'] === null ? null : (int) $row['hidden_at'],
                'reports' => array_values(array_map(static fn(array $r): array => [
                    'reason' => $r['reason'],
                    'note' => $r['note'],
                    // A visitor of the shop window has no name.
                    'by' => $r['first_name'] === null ? null : Reviews::signature((string) $r['first_name'], (string) $r['last_name']),
                    'at' => (int) $r['created_at'],
                ], array_filter($reports, $mine))),
                'history' => array_values(array_map(static fn(array $l): array => [
                    'action' => $l['action'],
                    // The name of the super-admin is not shown: the company reads « la plateforme ».
                    'by' => $l['by_platform'] ? null : $l['by_name'],
                    'platform' => (bool) $l['by_platform'],
                    'reason' => $l['reason'],
                    'at' => (int) $l['created_at'],
                ], array_filter($logs, $mine))),
            ];
        }, $rows);
    }
}
