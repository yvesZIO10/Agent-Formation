<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\UuidFactory;
use RuntimeException;

final class PrivacyAssetRevalidator
{
    private UuidFactory $uuids;

    public function __construct(
        private Connection $connection,
        private PrivacyInventoryService $inventory,
    ) {
        $this->uuids = new UuidFactory();
    }

    public function fileRemainsExclusive(
        string $targetId,
        string $userId,
    ): bool {
        return $this->inventory->fileIsExclusiveToErasure(
            $this->assetId($targetId),
            $this->userId($userId),
        );
    }

    public function embeddingRemainsExclusive(
        string $targetId,
        string $userId,
    ): bool {
        $target = $this->assetId($targetId);
        $user = $this->userId($userId);
        $schema = $this->connection->createSchemaManager();

        if (
            $schema->tablesExist(['file'])
            && $this->count('file', 'id = ?', [$target]) > 0
        ) {
            return $this->inventory->fileIsExclusiveToErasure($target, $user);
        }

        if (
            $schema->tablesExist(['data_unit'])
            && $this->count('data_unit', 'id = ?', [$target]) > 0
        ) {
            return $this->count(
                'data_unit',
                'id = ? AND (workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)'
                . ' OR (user_id = ? AND COALESCE(visibility, 0) = 0))',
                [$target, $user, $user],
            ) > 0;
        }

        if (
            $schema->tablesExist(['work_folder_context_block'])
            && $this->count(
                'work_folder_context_block',
                'id = ?',
                [$target],
            ) > 0
        ) {
            return $this->count(
                'work_folder_context_block',
                'id = ? AND workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$target, $user],
            ) > 0;
        }

        // Orphaned vectors have no live relational owner and can be removed.
        return true;
    }

    /** @param list<string> $params */
    private function count(string $table, string $where, array $params): int
    {
        $quoted = $this->connection->getDatabasePlatform()
            ->quoteIdentifier($table);
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $quoted . ' WHERE ' . $where,
            $params,
            array_fill(0, count($params), ParameterType::BINARY),
        );
    }

    private function assetId(string $value): string
    {
        try {
            return $this->uuids->fromString($value)->getBytes();
        } catch (\Throwable $error) {
            throw new RuntimeException(
                'Invalid erasure asset identifier.',
                previous: $error,
            );
        }
    }

    private function userId(string $value): string
    {
        if (strlen($value) !== 16) {
            throw new RuntimeException('Invalid erasure subject identifier.');
        }
        return $value;
    }
}
