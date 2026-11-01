<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * Where a workspace's credits went (t29, 06/10): by client folder and by member, over a period.
 *
 * The workspace only records « this workspace, this day, this amount » (stat « usage »), so the detail is read back
 * from what carries a cost, each counted once:
 *  - a conversation's messages, each on its own date (the conversation's total also adds the Agents it launched);
 *  - an Agent's work, at what it billed (its creations already sit inside that cost, so they are left out);
 *  - every other creation (Studios, chat): images, videos, music, voices, transcriptions.
 * What the workspace spent beyond that (inline AI, PromptKit assistant, trainings…) is « unattributed », so that the
 * folders plus that line add up to the workspace's total.
 *
 * A creation in the trash still counts, flagged; moved to another folder or purged, it follows or leaves.
 */
final class CreditConsumption
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Every costed entry of the workspace over the period, attributed to a member and a folder.
     *
     * ponytail: read whole and summed in PHP — thousands of rows a month; move the sums into SQL past that.
     *
     * @return list<array{kind: string, credits: float, user_id: ?string, folder_id: ?string, trashed: bool, id: string, title: string, at: int}>
     */
    public function entries(string $workspaceId, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): array
    {
        $ws = Uuid::fromString($workspaceId)->getBytes();
        [$fromSql, $toSql] = [($from ?? new DateTimeImmutable('@0'))->format('Y-m-d H:i:s'), ($to ?? new DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s')];
        $entries = [];

        // Messages, gathered by conversation: what was said in the period, in the folder the conversation sits in.
        $rows = $this->db->fetchAllAssociative(
            'SELECT c.id, c.title, c.user_id, c.work_folder_id, c.deleted_at, SUM(m.used_credit_count) credits, MAX(m.created_at) at
             FROM message m JOIN library_item c ON c.id = m.conversation_id
             WHERE c.workspace_id = ? AND m.created_at >= ? AND m.created_at < ? AND m.used_credit_count > 0
             GROUP BY c.id, c.title, c.user_id, c.work_folder_id, c.deleted_at',
            [$ws, $fromSql, $toSql], [ParameterType::BINARY]
        );
        $folderOfConversation = [];
        foreach ($rows as $row) {
            $entries[] = self::entry('conversation', $row);
        }

        // Creations outside Agents, on the day they were made.
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, discr, title, user_id, work_folder_id, deleted_at, used_credit_count credits, created_at at
             FROM library_item
             WHERE workspace_id = ? AND discr <> 'conversation' AND used_credit_count > 0 AND created_at >= ? AND created_at < ?
               AND JSON_EXTRACT(meta, '$.agent_mission_id') IS NULL",
            [$ws, $fromSql, $toSql], [ParameterType::BINARY]
        );
        foreach ($rows as $row) {
            $entries[] = self::entry((string) $row['discr'], $row);
        }

        // Agent works (routines included), at what they billed, in the folder they were given or their conversation's.
        $missions = $this->db->fetchAllAssociative(
            "SELECT id, owner_id, payload, created_at FROM agent_work_record
             WHERE kind = 'mission' AND workspace_id = ? AND created_at >= ? AND created_at < ?",
            [$workspaceId, $from?->getTimestamp() ?? 0, $to?->getTimestamp() ?? PHP_INT_MAX]
        );
        foreach ($missions as $mission) {
            $p = json_decode((string) $mission['payload'], true) ?: [];
            $credits = (float) ($p['charged_credits'] ?? 0);
            if ($credits <= 0 || !empty($p['delete_requested'])) {
                continue;
            }
            $folder = null;
            foreach ($p['sources'] ?? [] as $source) {
                if (($source['type'] ?? '') === 'work_folder' && is_string($source['id'] ?? null)) { $folder = $source['id']; break; }
            }
            if ($folder === null && is_string($p['conversation_id'] ?? null)) {
                $folder = $folderOfConversation[$p['conversation_id']] ??= $this->folderOfItem($p['conversation_id']);
            }
            $entries[] = ['kind' => !empty($p['created_by_trigger']) && !in_array($p['created_by_trigger'], ['manual', 'chat'], true) ? 'routine' : 'agent',
                'credits' => $credits, 'user_id' => (string) $mission['owner_id'], 'folder_id' => $folder, 'trashed' => false,
                'id' => (string) $mission['id'], 'title' => mb_substr((string) ($p['prompt'] ?? ''), 0, 120), 'at' => (int) $mission['created_at'],
                'conversation_id' => is_string($p['conversation_id'] ?? null) ? $p['conversation_id'] : null];
        }

        return $entries;
    }

    /**
     * The periods the screens offer: this month (by default), last month, the last three months, everything.
     *
     * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}
     */
    public static function period(string $name, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $month = $now->modify('first day of this month')->setTime(0, 0);

        return match ($name) {
            'last_month' => [$month->modify('-1 month'), $month],
            'quarter' => [$month->modify('-2 months'), null],
            'all' => [null, null],
            default => [$month, null],
        };
    }

    /** Where an entry opens: the creation, the conversation, or an Agent's conversation. */
    public static function url(array $entry): ?string
    {
        return match ($entry['kind']) {
            'conversation' => 'app/chat/' . $entry['id'],
            'image' => 'app/imagine/' . $entry['id'],
            'video' => 'app/video/' . $entry['id'],
            'composition' => 'app/composer/' . $entry['id'],
            'transcription' => 'app/transcriber/' . $entry['id'],
            'agent', 'routine' => isset($entry['conversation_id']) ? 'app/chat/' . $entry['conversation_id'] : null,
            default => null,
        };
    }

    /** What the workspace recorded as spent over the period (stat « usage », by day). */
    public function workspaceTotal(string $workspaceId, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): float
    {
        return (float) $this->db->fetchOne(
            "SELECT COALESCE(SUM(metric), 0) FROM stat WHERE discr = 'usage' AND workspace_id = ? AND date >= ? AND date < ?",
            [Uuid::fromString($workspaceId)->getBytes(), ($from ?? new DateTimeImmutable('@0'))->format('Y-m-d'), ($to ?? new DateTimeImmutable('+1 day'))->format('Y-m-d')],
            [ParameterType::BINARY]
        );
    }

    /** The workspace's folders by id, for the export's folder column. @return array<string,string> */
    public function folderNames(string $workspaceId): array
    {
        $names = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, name FROM work_folder WHERE workspace_id = ?', [Uuid::fromString($workspaceId)->getBytes()], [ParameterType::BINARY]) as $row) {
            $names[Uuid::fromBytes((string) $row['id'])->toString()] = (string) $row['name'];
        }

        return $names;
    }

    /** The folder and all the folders under it. @return list<string> */
    public function folderTree(string $workspaceId, string $folderId): array
    {
        $ids = $this->db->fetchFirstColumn(
            'SELECT descendant_folder_id FROM work_folder_closure WHERE workspace_id = ? AND ancestor_folder_id = ?',
            [Uuid::fromString($workspaceId)->getBytes(), Uuid::fromString($folderId)->getBytes()], [ParameterType::BINARY, ParameterType::BINARY]
        );

        return array_values(array_unique([$folderId, ...array_map(fn ($b) => Uuid::fromBytes((string) $b)->toString(), $ids)]));
    }

    /**
     * Sums by kind, by member and the costliest entries, for a list of entries (a folder's, or the workspace's).
     *
     * @param list<array> $entries
     * @return array{total: float, trashed: float, by_kind: array<string,float>, by_member: array<string,float>, top: list<array>}
     */
    public static function summary(array $entries, int $top = 10): array
    {
        $out = ['total' => 0.0, 'trashed' => 0.0, 'by_kind' => [], 'by_member' => [], 'top' => []];
        foreach ($entries as $e) {
            $out['total'] += $e['credits'];
            if ($e['trashed']) { $out['trashed'] += $e['credits']; }
            $out['by_kind'][$e['kind']] = ($out['by_kind'][$e['kind']] ?? 0) + $e['credits'];
            $member = $e['user_id'] ?? '';
            $out['by_member'][$member] = ($out['by_member'][$member] ?? 0) + $e['credits'];
        }
        arsort($out['by_kind']);
        arsort($out['by_member']);
        usort($entries, fn ($a, $b) => $b['credits'] <=> $a['credits']);
        $out['top'] = array_slice($entries, 0, $top);

        return $out;
    }

    private static function entry(string $kind, array $row): array
    {
        $uuid = fn ($bytes) => $bytes === null ? null : Uuid::fromBytes((string) $bytes)->toString();

        return ['kind' => $kind, 'credits' => (float) $row['credits'], 'user_id' => $uuid($row['user_id']), 'folder_id' => $uuid($row['work_folder_id']),
            'trashed' => $row['deleted_at'] !== null, 'id' => (string) $uuid($row['id']), 'title' => (string) ($row['title'] ?? ''), 'at' => strtotime((string) $row['at']) ?: 0];
    }

    private function folderOfItem(string $itemId): ?string
    {
        try { $bytes = Uuid::fromString($itemId)->getBytes(); } catch (\Throwable) { return null; }
        $folder = $this->db->fetchOne('SELECT work_folder_id FROM library_item WHERE id = ?', [$bytes], [ParameterType::BINARY]);

        return $folder ? Uuid::fromBytes((string) $folder)->toString() : null;
    }
}
