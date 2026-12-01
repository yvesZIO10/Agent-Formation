<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Notifications;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Ramsey\Uuid\Uuid;

/**
 * The bell (e21): one line per thing that asks for a look — a mention, a
 * client's comment, a Routine that finished or stopped, a watch's alert —,
 * read or not, per person and workspace. Written in the recipient's language
 * by whoever sends it; the e-mails those features send stay as they are.
 */
final class Notifications
{
    private const KEEP = 200;

    public function __construct(private Connection $db)
    {
    }

    public static function addTo(Schema $schema): void
    {
        if ($schema->hasTable('notification')) {
            return;
        }

        $t = $schema->createTable('notification');
        foreach (['id', 'workspace_id', 'user_id'] as $uuid) {
            $t->addColumn($uuid, 'binary', ['length' => 16, 'fixed' => true]);
        }
        $t->addColumn('kind', 'string', ['length' => 32]);
        $t->addColumn('title', 'string', ['length' => 255]);
        $t->addColumn('body', 'string', ['length' => 500, 'notnull' => false]);
        $t->addColumn('href', 'string', ['length' => 512]);
        $t->addColumn('created_at', 'bigint');
        $t->addColumn('read_at', 'bigint', ['notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['user_id', 'workspace_id', 'created_at'], 'idx_notification_recipient');
        $t->addForeignKeyConstraint('workspace', ['workspace_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_notification_workspace');
        $t->addForeignKeyConstraint('user', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_notification_user');
    }

    /** A line in the person's bell. Never throws: telling must not stop the work that tells. */
    public function notify(string $userId, string $workspaceId, string $kind, string $title, string $href, ?string $body = null): void
    {
        try {
            $this->db->insert('notification', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => Uuid::fromString($workspaceId)->getBytes(),
                'user_id' => Uuid::fromString($userId)->getBytes(),
                'kind' => mb_substr($kind, 0, 32),
                'title' => mb_substr($title, 0, 255),
                'body' => $body === null || trim($body) === '' ? null : mb_substr(trim($body), 0, 500),
                'href' => mb_substr($href, 0, 512),
                'created_at' => time(),
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        } catch (\Throwable $error) {
            error_log('notification: ' . $error->getMessage());
        }
    }

    /** @return list<array{id:string,kind:string,title:string,body:?string,href:string,created_at:int,read:bool}> the latest first */
    public function latest(string $userId, string $workspaceId, int $limit = 30): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, kind, title, body, href, created_at, read_at FROM notification WHERE user_id = ? AND workspace_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit)),
            [Uuid::fromString($userId)->getBytes(), Uuid::fromString($workspaceId)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY]
        );

        return array_map(fn (array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'kind' => $row['kind'],
            'title' => $row['title'],
            'body' => $row['body'],
            'href' => $row['href'],
            'created_at' => (int) $row['created_at'],
            'read' => $row['read_at'] !== null,
        ], $rows);
    }

    public function unread(string $userId, string $workspaceId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM notification WHERE user_id = ? AND workspace_id = ? AND read_at IS NULL',
            [Uuid::fromString($userId)->getBytes(), Uuid::fromString($workspaceId)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
    }

    /** Marks the person's lines read: those named, or all of them; and lets only the latest ones stay. */
    public function markRead(string $userId, string $workspaceId, ?array $ids = null): void
    {
        $user = Uuid::fromString($userId)->getBytes();
        $workspace = Uuid::fromString($workspaceId)->getBytes();
        $sql = 'UPDATE notification SET read_at = ? WHERE user_id = ? AND workspace_id = ? AND read_at IS NULL';
        $params = [time(), $user, $workspace];
        $types = [ParameterType::INTEGER, ParameterType::BINARY, ParameterType::BINARY];

        if ($ids !== null) {
            $bytes = array_values(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && Uuid::isValid($id) ? Uuid::fromString($id)->getBytes() : null,
                $ids
            )));
            if ($bytes === []) {
                return;
            }
            $sql .= ' AND id IN (' . implode(', ', array_fill(0, count($bytes), '?')) . ')';
            array_push($params, ...$bytes);
            array_push($types, ...array_fill(0, count($bytes), ParameterType::BINARY));
        }

        $this->db->executeStatement($sql, $params, $types);

        // ponytail: trimmed when read, not by a cron; enough for a bell.
        $cutoff = $this->db->fetchOne(
            'SELECT created_at FROM notification WHERE user_id = ? AND workspace_id = ? ORDER BY created_at DESC LIMIT 1 OFFSET ' . self::KEEP,
            [$user, $workspace],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
        if ($cutoff !== false) {
            $this->db->executeStatement(
                'DELETE FROM notification WHERE user_id = ? AND workspace_id = ? AND read_at IS NOT NULL AND created_at <= ?',
                [$user, $workspace, (int) $cutoff],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER]
            );
        }
    }

    /** Deletes one notification (if $id is provided) or clears every notification of this member in this workspace. */
    public function delete(string $userId, string $workspaceId, ?string $id = null): void
    {
        $user = Uuid::fromString($userId)->getBytes();
        $workspace = Uuid::fromString($workspaceId)->getBytes();

        if ($id !== null) {
            if (!Uuid::isValid($id)) {
                return;
            }
            $this->db->executeStatement(
                'DELETE FROM notification WHERE id = ? AND user_id = ? AND workspace_id = ?',
                [Uuid::fromString($id)->getBytes(), $user, $workspace],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]
            );

            return;
        }

        $this->db->executeStatement(
            'DELETE FROM notification WHERE user_id = ? AND workspace_id = ?',
            [$user, $workspace],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
    }
}
