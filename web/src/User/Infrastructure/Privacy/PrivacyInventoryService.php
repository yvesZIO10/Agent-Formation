<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Application\Privacy\PrivacyErasurePreview;
use User\Domain\Entities\UserEntity;

final class PrivacyInventoryService
{
    private Connection $connection;

    public function __construct(
        EntityManagerInterface $em,
        private PrivacyGovernance $governance,
        private PrivacySubjectHasher $hasher,
    ) {
        $this->connection = $em->getConnection();
    }

    public function preview(UserEntity $user): PrivacyErasurePreview
    {
        $userId = $user->getId()->getValue()->getBytes();
        $assets = $this->assets($user);
        $decision = $this->governance->decision(
            $this->hasher->forBytes($userId)
        );

        return new PrivacyErasurePreview(
            [
                'owned_workspaces' => $this->count(
                    'workspace',
                    'owner_id = ?',
                    [$userId]
                ),
                'shared_workspace_memberships' => $this->count(
                    'workspace_membership',
                    "user_id = ? AND status = 'active'",
                    [$userId]
                ),
                'subscriptions_to_cancel' => $this->count(
                    'subscription',
                    'workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?)',
                    [$userId]
                ),
                'files_to_delete' => count($assets->files),
                'files_retained_as_shared' => $assets->sharedFilesRetained,
                'legal_records_to_anonymize' => $this->count(
                    'order',
                    'workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?)',
                    [$userId]
                ),
            ],
            [
                'backup_catalogue:D-04',
                'application_and_edge_logs:D-04',
                'provider_subprocessors:D-04',
            ],
            $this->governance->executionIsConfigured(),
            $decision->legalHold
        );
    }

    public function assets(UserEntity $user): PrivacyAssetPlan
    {
        $userId = $user->getId()->getValue()->getBytes();
        $candidateIds = $this->candidateFileIds($userId);
        $files = [];
        $shared = 0;

        foreach ($candidateIds as $candidateId) {
            if (!$this->fileIsExclusiveToErasure($candidateId, $userId)) {
                $shared++;
                continue;
            }

            $row = $this->connection->fetchAssociative(
                'SELECT id, storage, object_key FROM file WHERE id = ?',
                [$candidateId],
                [ParameterType::BINARY]
            );
            if ($row === false) {
                continue;
            }

            $uuid = Uuid::fromBytes($this->binary($row['id']))->toString();
            $files[$uuid] = [
                'id' => $uuid,
                'storage' => (string) $row['storage'],
                'object_key' => (string) $row['object_key'],
            ];
        }

        return new PrivacyAssetPlan(
            array_values($files),
            $shared
        );
    }

    /** @return array<string,string> */
    private function candidateFileIds(string $userId): array
    {
        $ids = [];
        $schema = $this->connection->createSchemaManager();

        foreach ($schema->listTableNames() as $tableName) {
            $table = $schema->introspectTable($tableName);
            if (!$table->hasColumn('workspace_id')) {
                continue;
            }

            foreach ($this->fileColumns($table->getForeignKeys()) as $column) {
                $this->collectIds(
                    $ids,
                    'SELECT ' . $this->quote($column)
                    . ' FROM ' . $this->quote($tableName)
                    . ' WHERE ' . $this->quote($column) . ' IS NOT NULL'
                    . ' AND workspace_id IN'
                    . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                    [$userId]
                );
            }
        }

        return $ids;
    }

    public function fileIsExclusiveToErasure(
        string $fileId,
        string $userId
    ): bool {
        $schema = $this->connection->createSchemaManager();
        foreach ($schema->listTableNames() as $tableName) {
            foreach ($schema->listTableForeignKeys($tableName) as $foreignKey) {
                if (strtolower($foreignKey->getForeignTableName()) !== 'file') {
                    continue;
                }

                foreach ($foreignKey->getLocalColumns() as $column) {
                    $total = (int) $this->connection->fetchOne(
                        'SELECT COUNT(*) FROM '
                        . $this->quote($tableName)
                        . ' WHERE ' . $this->quote($column) . ' = ?',
                        [$fileId],
                        [ParameterType::BINARY]
                    );
                    if ($total === 0) {
                        continue;
                    }

                    $targeted = $this->targetedReferenceCount(
                        $tableName,
                        $column,
                        $fileId,
                        $userId
                    );
                    if ($targeted !== $total) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function targetedReferenceCount(
        string $table,
        string $column,
        string $fileId,
        string $userId
    ): int {
        return $this->ownedWorkspaceReferenceCount($table, $column, $fileId, $userId);
    }

    private function ownedWorkspaceReferenceCount(
        string $table,
        string $column,
        string $fileId,
        string $userId,
    ): int {
        $definition = $this->connection->createSchemaManager()
            ->introspectTable($table);
        if (!$definition->hasColumn('workspace_id')) {
            return 0;
        }

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->quote($table)
            . ' WHERE ' . $this->quote($column) . ' = ?'
            . ' AND workspace_id IN'
            . ' (SELECT id FROM workspace WHERE owner_id = ?)',
            [$fileId, $userId],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
    }

    /**
     * @param array<string,string> $ids
     * @param list<string> $params
     */
    private function collectIds(array &$ids, string $sql, array $params): void
    {
        $types = array_fill(0, count($params), ParameterType::BINARY);
        foreach ($this->connection->fetchFirstColumn($sql, $params, $types) as $id) {
            $binary = $this->binary($id);
            if (strlen($binary) !== 16) {
                throw new RuntimeException('Invalid erasure asset identifier.');
            }
            $ids[bin2hex($binary)] = $binary;
        }
    }

    /**
     * @param array<string,ForeignKeyConstraint> $foreignKeys
     * @return list<string>
     */
    private function fileColumns(array $foreignKeys): array
    {
        $columns = [];
        foreach ($foreignKeys as $foreignKey) {
            if (strtolower($foreignKey->getForeignTableName()) === 'file') {
                array_push($columns, ...$foreignKey->getLocalColumns());
            }
        }

        return array_values(array_unique($columns));
    }

    /** @param list<string> $params */
    private function count(string $table, string $where, array $params): int
    {
        $schema = $this->connection->createSchemaManager();
        if (!$schema->tablesExist([$table])) {
            return 0;
        }

        return $this->countBinary($table, $where, $params);
    }

    /**
     * @param list<string> $params
     */
    private function countBinary(
        string $table,
        string $where,
        array $params
    ): int {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->quote($table) . ' WHERE ' . $where,
            $params,
            array_fill(0, count($params), ParameterType::BINARY)
        );
    }

    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()
            ->quoteIdentifier($identifier);
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }
}
