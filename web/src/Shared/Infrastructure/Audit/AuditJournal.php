<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Audit;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

/**
 * The signed ledger read back on screen (lot 6, palier 7, PR 6): a page of entries, the latest first, filtered by
 * company, by kind of event and by day, the people, workstations and companies named again from their pseudonyms;
 * and, for a company, the openings of its space by the support of the platform.
 */
final class AuditJournal
{
    public const PAGE = 50;
    public const SUPPORT_OPENED = 'support.workspace.opened';

    public function __construct(private Connection $db, private SecurityAuditTrail $audit)
    {
    }

    /**
     * @param array{workspace?: ?string, family?: ?string, event_type?: ?string, outcome?: ?string, actor?: ?string, from?: ?string, to?: ?string, before?: ?int, limit?: ?int} $filters
     * @return array{data: list<array<string,mixed>>, next: ?int}
     */
    public function page(array $filters): array
    {
        $where = [];
        $params = [];
        $types = [];
        if (($filters['workspace'] ?? null) !== null) {
            $where[] = 'workspace_ref IN (:companies)';
            $params['companies'] = array_values($this->audit->pseudonyms('workspace', 'workspace', $filters['workspace']));
            $types['companies'] = ArrayParameterType::STRING;
        }
        if (($filters['family'] ?? null) !== null) {
            if (preg_match('/\A[a-z]{1,32}\z/D', $filters['family']) !== 1) {
                throw new InvalidArgumentException('family');
            }
            $where[] = 'event_type LIKE :family';
            $params['family'] = $filters['family'] . '.%';
        }
        if (($filters['event_type'] ?? null) !== null) {
            if (preg_match('/\A[a-z0-9._-]{1,80}\z/D', $filters['event_type']) !== 1) {
                throw new InvalidArgumentException('event_type');
            }
            $where[] = 'event_type LIKE :eventType';
            $params['eventType'] = $filters['event_type'] . '%';
        }
        if (($filters['outcome'] ?? null) !== null) {
            if (preg_match('/\A[a-z_]{1,32}\z/D', $filters['outcome']) !== 1) {
                throw new InvalidArgumentException('outcome');
            }
            $where[] = 'outcome = :outcome';
            $params['outcome'] = $filters['outcome'];
        }
        if (($filters['actor'] ?? null) !== null) {
            $actor = trim((string) $filters['actor']);
            if (\Ramsey\Uuid\Uuid::isValid($actor)) {
                $where[] = 'actor_ref IN (:actors)';
                $params['actors'] = array_values($this->audit->pseudonyms('actor', 'user', strtolower($actor)));
                $types['actors'] = ArrayParameterType::STRING;
            } elseif (preg_match('/\A[a-z_]{1,32}\z/D', $actor) === 1) {
                $where[] = 'actor_type = :actorType';
                $params['actorType'] = $actor;
            } else {
                throw new InvalidArgumentException('actor');
            }
        }
        // The moment is written « 2026-11-18T09:30:00.000000Z », in UTC: a day compares as text.
        if (($filters['from'] ?? null) !== null) {
            $where[] = 'occurred_at >= :from';
            $params['from'] = self::day($filters['from'])->format('Y-m-d');
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 'occurred_at < :to';
            $params['to'] = self::day($filters['to'])->modify('+1 day')->format('Y-m-d');
        }
        if (($filters['before'] ?? null) !== null) {
            $where[] = 'sequence_id < :before';
            $params['before'] = $filters['before'];
        }

        $limit = max(1, min(1000, (int) ($filters['limit'] ?? self::PAGE)));
        $rows = $this->db->fetchAllAssociative(
            'SELECT sequence_id, occurred_at, event_type, outcome, actor_type, actor_ref, subject_type, subject_ref, workspace_ref, metadata'
                . ' FROM security_audit_log' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
                . ' ORDER BY sequence_id DESC LIMIT ' . ($limit + 1),
            $params,
            $types,
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = (int) $rows[array_key_last($rows)]['sequence_id'];
        }
        $names = $this->names($rows);

        return [
            'data' => array_map(static fn(array $row): array => [
                'id' => (int) $row['sequence_id'],
                'at' => (string) $row['occurred_at'],
                'type' => (string) $row['event_type'],
                'outcome' => (string) $row['outcome'],
                'actor' => ['type' => (string) $row['actor_type'], 'name' => $names['actor'][(string) $row['actor_ref']] ?? null],
                'subject' => ['type' => (string) $row['subject_type'], 'name' => $names['subject'][(string) $row['subject_ref']] ?? null],
                'company' => $names['company'][(string) $row['workspace_ref']] ?? null,
                'metadata' => json_decode((string) $row['metadata'], true) ?: [],
            ], $rows),
            'next' => $next,
        ];
    }

    /**
     * The kinds of event the ledger holds, « auth » for « auth.login »: read from the index, not from the rows.
     *
     * @return list<string>
     */
    public function families(): array
    {
        $families = [];
        foreach ($this->db->fetchFirstColumn('SELECT DISTINCT event_type FROM security_audit_log') as $type) {
            $families[strtok((string) $type, '.')] = true;
        }
        ksort($families);

        return array_keys($families);
    }

    /**
     * When the support of the platform opened the space of this company, and why: what the company reads.
     *
     * @return list<array{at: string, reason: ?string}>
     */
    public function supportVisits(string $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT occurred_at, metadata FROM security_audit_log WHERE event_type = :type AND workspace_ref IN (:companies)'
                . ' ORDER BY sequence_id DESC LIMIT ' . self::PAGE,
            ['type' => self::SUPPORT_OPENED, 'companies' => array_values($this->audit->pseudonyms('workspace', 'workspace', $workspace))],
            ['companies' => ArrayParameterType::STRING],
        );

        return array_map(static fn(array $row): array => [
            'at' => (string) $row['occurred_at'],
            'reason' => json_decode((string) $row['metadata'], true)['reason'] ?? null,
        ], $rows);
    }

    private static function day(string $text): DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($day === false || $day->format('Y-m-d') !== $text) {
            throw new InvalidArgumentException('day');
        }

        return $day;
    }

    /**
     * The pseudonyms of a page named again: each candidate's pseudonym computed under every key, then looked up.
     *
     * ponytail: every person, workstation or company of the platform is hashed for a page that holds one; an
     * index of the pseudonyms, written with each entry, if the platform reaches hundreds of thousands of accounts.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{actor: array<string,string>, subject: array<string,string>, company: array<string,array{id: string, name: string}>}
     */
    private function names(array $rows): array
    {
        $actors = array_unique(array_column(array_filter($rows, static fn(array $r): bool => $r['actor_ref'] !== null), 'actor_type'));
        $subjects = array_unique(array_column(array_filter($rows, static fn(array $r): bool => $r['subject_ref'] !== null), 'subject_type'));
        $people = null;
        $companies = null;
        $names = ['actor' => [], 'subject' => [], 'company' => []];

        foreach ($actors as $type) {
            $candidates = match ($type) {
                'user', 'admin' => $people ??= $this->people(),
                'workstation' => $this->labels('SELECT id, name FROM workstation'),
                default => [],
            };
            $names['actor'] += $this->pseudonymsOf('actor', $type, $candidates);
        }
        foreach ($subjects as $type) {
            $candidates = match ($type) {
                'account', 'user' => $people ??= $this->people(),
                'workspace' => $companies ??= $this->labels('SELECT id, name FROM workspace'),
                'workstation' => $this->labels('SELECT id, name FROM workstation'),
                default => [],
            };
            $names['subject'] += $this->pseudonymsOf('subject', $type, $candidates);
        }
        if (array_filter(array_column($rows, 'workspace_ref')) !== []) {
            $companies ??= $this->labels('SELECT id, name FROM workspace');
            foreach ($companies as $id => $name) {
                foreach ($this->audit->pseudonyms('workspace', 'workspace', $id) as $ref) {
                    $names['company'][$ref] = ['id' => $id, 'name' => $name];
                }
            }
        }

        return $names;
    }

    /**
     * @param array<string,string> $candidates id => label
     * @return array<string,string> pseudonym => label
     */
    private function pseudonymsOf(string $domain, string $type, array $candidates): array
    {
        $map = [];
        foreach ($candidates as $id => $label) {
            foreach ($this->audit->pseudonyms($domain, $type, $id) as $ref) {
                $map[$ref] = $label;
            }
        }

        return $map;
    }

    /** @return array<string,string> */
    private function people(): array
    {
        return $this->labels("SELECT id, TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))) AS name FROM user");
    }

    /** @return array<string,string> id => label */
    private function labels(string $sql): array
    {
        $labels = [];
        foreach ($this->db->fetchAllAssociative($sql) as $row) {
            $labels[Uuid::fromBytes((string) $row['id'])->toString()] = (string) $row['name'];
        }

        return $labels;
    }
}
