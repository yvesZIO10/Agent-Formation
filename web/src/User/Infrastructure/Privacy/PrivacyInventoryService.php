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
                'agent_work_owned_records' => $this->countText('agent_work_record', 'owner_id = ?', [(string) $user->getId()]),
                'agent_work_dependencies' => $this->countText('agent_work_dependency', 'target_type = ? AND target_id = ?', ['user', (string) $user->getId()]),
                'shared_workspace_memberships' => $this->count(
                    'workspace_user',
                    'user_id = ?',
                    [$userId]
                ),
                'subscriptions_to_cancel' => $this->count(
                    'subscription',
                    'workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?)',
                    [$userId]
                ),
                'private_library_items' => $this->count(
                    'library_item',
                    '(workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?) OR (user_id = ? AND visibility = 0))',
                    [$userId, $userId]
                ),
                'shared_library_items_retained' => $this->count(
                    'library_item',
                    'user_id = ? AND visibility <> 0'
                    . ' AND workspace_id NOT IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?)',
                    [$userId, $userId]
                ),
                'private_data_units' => $this->count(
                    'data_unit',
                    '(workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?) OR (user_id = ?'
                    . ' AND COALESCE(visibility, 0) = 0))',
                    [$userId, $userId]
                ),
                'files_to_delete' => count($assets->files),
                'files_retained_as_shared' => $assets->sharedFilesRetained,
                'embeddings_to_delete' => count($assets->embeddings),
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
        $embeddings = [];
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
            $embeddings[$uuid] = $uuid;
        }

        foreach ($this->embeddingEntityIds($userId) as $embeddingId) {
            $uuid = Uuid::fromBytes($embeddingId)->toString();
            $embeddings[$uuid] = $uuid;
        }

        return new PrivacyAssetPlan(
            array_values($files),
            array_values($embeddings),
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

        if ($schema->tablesExist(['library_item', 'file'])) {
            $table = $schema->introspectTable('library_item');
            foreach ($this->fileColumns($table->getForeignKeys()) as $column) {
                $this->collectIds(
                    $ids,
                    'SELECT ' . $this->quote($column) . ' FROM library_item WHERE '
                    . $this->quote($column) . ' IS NOT NULL AND (workspace_id IN '
                    . '(SELECT id FROM workspace WHERE owner_id = ?)'
                    . ' OR (user_id = ? AND visibility = 0))',
                    [$userId, $userId]
                );
            }
        }

        if ($schema->tablesExist(['data_unit', 'file'])) {
            $this->collectIds(
                $ids,
                'SELECT file_id FROM data_unit WHERE file_id IS NOT NULL'
                . ' AND (workspace_id IN (SELECT id FROM workspace'
                . ' WHERE owner_id = ?) OR (user_id = ?'
                . ' AND COALESCE(visibility, 0) = 0))',
                [$userId, $userId]
            );
        }

        if ($schema->tablesExist(['import_job', 'file'])) {
            $this->collectIds(
                $ids,
                'SELECT file_id FROM import_job WHERE workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$userId]
            );
        }

        if ($schema->tablesExist(['preset_output_template', 'preset'])) {
            $this->collectIds(
                $ids,
                'SELECT pot.file_id FROM preset_output_template pot'
                . ' INNER JOIN preset p ON p.id = pot.preset_id'
                . ' WHERE p.workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$userId]
            );
        }

        if ($schema->tablesExist(['message_file', 'message', 'library_item'])) {
            $this->collectIds(
                $ids,
                'SELECT mf.file_id FROM message_file mf'
                . ' INNER JOIN message m ON m.id = mf.message_id'
                . ' INNER JOIN library_item li ON li.id = m.conversation_id'
                . ' WHERE li.workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)'
                . ' OR (li.user_id = ? AND li.visibility = 0)',
                [$userId, $userId]
            );
        }

        if ($schema->tablesExist(['message', 'library_item'])) {
            $message = $schema->introspectTable('message');
            if ($message->hasColumn('speech_file_id')) {
                $this->collectIds(
                    $ids,
                    'SELECT m.speech_file_id FROM message m'
                    . ' INNER JOIN library_item li'
                    . ' ON li.id = m.conversation_id'
                    . ' WHERE m.speech_file_id IS NOT NULL AND ('
                    . 'li.workspace_id IN (SELECT id FROM workspace'
                    . ' WHERE owner_id = ?)'
                    . ' OR (li.user_id = ? AND li.visibility = 0))',
                    [$userId, $userId]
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
        return match ($table) {
            'library_item' => $this->countBinary(
                'library_item',
                $column . ' = ? AND (workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)'
                . ' OR (user_id = ? AND visibility = 0))',
                [$fileId, $userId, $userId]
            ),
            'data_unit' => $this->countBinary(
                'data_unit',
                $column . ' = ? AND (workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)'
                . ' OR (user_id = ? AND COALESCE(visibility, 0) = 0))',
                [$fileId, $userId, $userId]
            ),
            'import_job' => $this->countBinary(
                'import_job',
                $column . ' = ? AND workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$fileId, $userId]
            ),
            'preset_output_template' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM preset_output_template pot'
                . ' INNER JOIN preset p ON p.id = pot.preset_id'
                . ' WHERE pot.' . $this->quote($column) . ' = ?'
                . ' AND p.workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$fileId, $userId],
                [ParameterType::BINARY, ParameterType::BINARY]
            ),
            'message_file' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM message_file mf'
                . ' INNER JOIN message m ON m.id = mf.message_id'
                . ' INNER JOIN library_item li ON li.id = m.conversation_id'
                . ' WHERE mf.' . $this->quote($column) . ' = ? AND ('
                . 'li.workspace_id IN (SELECT id FROM workspace'
                . ' WHERE owner_id = ?)'
                . ' OR (li.user_id = ? AND li.visibility = 0))',
                [$fileId, $userId, $userId],
                [
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                ]
            ),
            'message' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM message m INNER JOIN library_item li'
                . ' ON li.id = m.conversation_id WHERE m.'
                . $this->quote($column) . ' = ? AND ('
                . 'li.workspace_id IN (SELECT id FROM workspace'
                . ' WHERE owner_id = ?)'
                . ' OR (li.user_id = ? AND li.visibility = 0))',
                [$fileId, $userId, $userId],
                [
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                ]
            ),
            default => $this->ownedWorkspaceReferenceCount(
                $table,
                $column,
                $fileId,
                $userId,
            ),
        };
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

    /** @return array<string,string> */
    private function embeddingEntityIds(string $userId): array
    {
        $ids = [];
        $schema = $this->connection->createSchemaManager();

        if ($schema->tablesExist(['data_unit'])) {
            $this->collectIds(
                $ids,
                'SELECT id FROM data_unit WHERE workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)'
                . ' OR (user_id = ? AND COALESCE(visibility, 0) = 0)',
                [$userId, $userId]
            );
        }

        if ($schema->tablesExist(['work_folder_context_block'])) {
            $this->collectIds(
                $ids,
                'SELECT id FROM work_folder_context_block'
                . ' WHERE workspace_id IN'
                . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                [$userId]
            );
        }

        return $ids;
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

    /**
     * @param list<string> $params
     */
    private function countText(string $table, string $where, array $params): int
    {
        if (!$this->connection->createSchemaManager()->tablesExist([$table])) { return 0; }
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->quote($table) . ' WHERE ' . $where, $params);
    }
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
