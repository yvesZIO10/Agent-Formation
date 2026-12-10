<?php

declare(strict_types=1);

namespace Presentation\Content;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Persistence layer for incoming public `/contact` messages (`contact_message`),
 * managed by super-admins in `/admin/contacts`.
 */
final class ContactRepository
{
    public const STATUSES = ['new', 'in_progress', 'replied', 'archived'];
    public const TOPICS = ['demo', 'quote', 'pilot', 'other'];

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }

    /**
     * Stores an incoming public contact submission and returns its UUID.
     *
     * @param array<string,string> $data
     */
    public function create(array $data): ?string
    {
        $id = Uuid::uuid7()->toString();
        $now = $this->now();
        $topic = in_array($data['topic'] ?? 'other', self::TOPICS, true) ? (string) $data['topic'] : 'other';

        try {
            $this->db()->insert('contact_message', [
                'id' => $id,
                'topic' => $topic,
                'name' => mb_substr(trim((string) ($data['name'] ?? '')), 0, 120),
                'company' => mb_substr(trim((string) ($data['company'] ?? '')), 0, 160),
                'email' => mb_substr(trim((string) ($data['email'] ?? '')), 0, 190),
                'phone' => mb_substr(trim((string) ($data['phone'] ?? '')), 0, 40),
                'team_size' => mb_substr(trim((string) ($data['team'] ?? '')), 0, 40),
                'software' => mb_substr(trim((string) ($data['software'] ?? '')), 0, 160),
                'message' => mb_substr(trim((string) ($data['message'] ?? '')), 0, 5000),
                'status' => 'new',
                'admin_notes' => '',
                'email_delivered' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $id;
        } catch (Throwable) {
            return null;
        }
    }

    public function markDelivered(string $id): void
    {
        try {
            $this->db()->update('contact_message', ['email_delivered' => 1, 'updated_at' => $this->now()], ['id' => $id]);
        } catch (Throwable) {
            // Best-effort delivery flag.
        }
    }

    /**
     * @return array{items:list<array<string,mixed>>,counts:array<string,int>}
     */
    public function list(?string $status = null, ?string $topic = null, ?string $query = null): array
    {
        $where = [];
        $params = [];
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        if ($topic !== null && in_array($topic, self::TOPICS, true)) {
            $where[] = 'topic = :topic';
            $params['topic'] = $topic;
        }
        $cleanQ = trim((string) $query);
        if ($cleanQ !== '') {
            $where[] = '(name LIKE :q OR company LIKE :q OR email LIKE :q OR software LIKE :q OR message LIKE :q)';
            $params['q'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQ) . '%';
        }
        $sqlWhere = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $rows = $this->db()->fetchAllAssociative(
            "SELECT * FROM contact_message {$sqlWhere} ORDER BY created_at DESC LIMIT 200",
            $params,
        );

        return [
            'items' => array_map([$this, 'formatRow'], $rows),
            'counts' => $this->counts(),
        ];
    }

    /** @return array<string,int> */
    public function counts(): array
    {
        $counts = ['all' => 0, 'new' => 0, 'in_progress' => 0, 'replied' => 0, 'archived' => 0];
        try {
            $rows = $this->db()->fetchAllAssociative('SELECT status, COUNT(*) AS c FROM contact_message GROUP BY status');
            foreach ($rows as $r) {
                $st = (string) $r['status'];
                $c = (int) $r['c'];
                $counts['all'] += $c;
                if (isset($counts[$st])) {
                    $counts[$st] = $c;
                }
            }
        } catch (Throwable) {
            // Table not yet migrated.
        }

        return $counts;
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT * FROM contact_message WHERE id = :id LIMIT 1', ['id' => $id]);

        return is_array($row) ? $this->formatRow($row) : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    public function update(string $id, array $data): ?array
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return null;
        }
        $fields = ['updated_at' => $this->now()];
        if (array_key_exists('status', $data) && in_array((string) $data['status'], self::STATUSES, true)) {
            $fields['status'] = (string) $data['status'];
        }
        if (array_key_exists('admin_notes', $data)) {
            $fields['admin_notes'] = mb_substr((string) $data['admin_notes'], 0, 10000);
        }
        $this->db()->update('contact_message', $fields, ['id' => $id]);

        return $this->findById($id);
    }

    /** @return array<string,mixed>|null */
    public function recordReply(string $id, string $subject, string $body): ?array
    {
        $now = $this->now();
        $this->db()->update('contact_message', [
            'status' => 'replied',
            'replied_at' => $now,
            'last_reply_subject' => mb_substr($subject, 0, 240),
            'last_reply_body' => mb_substr($body, 0, 20000),
            'updated_at' => $now,
        ], ['id' => $id]);

        return $this->findById($id);
    }

    public function delete(string $id): bool
    {
        return $this->db()->delete('contact_message', ['id' => $id]) > 0;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function formatRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'topic' => (string) $row['topic'],
            'name' => (string) $row['name'],
            'company' => (string) $row['company'],
            'email' => (string) $row['email'],
            'phone' => (string) $row['phone'],
            'team_size' => (string) $row['team_size'],
            'software' => (string) $row['software'],
            'message' => (string) $row['message'],
            'status' => (string) $row['status'],
            'admin_notes' => (string) $row['admin_notes'],
            'replied_at' => $row['replied_at'] !== null ? (string) $row['replied_at'] : null,
            'last_reply_subject' => $row['last_reply_subject'] !== null ? (string) $row['last_reply_subject'] : null,
            'last_reply_body' => $row['last_reply_body'] !== null ? (string) $row['last_reply_body'] : null,
            'email_delivered' => (bool) $row['email_delivered'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
