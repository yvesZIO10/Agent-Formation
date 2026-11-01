<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class PrivacyDatabaseEraser
{
    private const RETAINED_WORKSPACE_TABLES = [
        'workspace',
        'subscription',
        'order',
        'stat',
    ];

    /**
     * Tables with a workspace_id column whose rows are deleted with the
     * workspaces of the subject (audit C2-39, Levi's list completed with the
     * V5.1 tables on 15/10). The list is explicit: a new table that carries a
     * workspace_id stops the erasure until it is classified here or in
     * RETAINED_WORKSPACE_TABLES, so nothing is purged or kept by accident.
     * Children are ordered before parents at run time.
     */
    private const PURGED_WORKSPACE_TABLES = [
        'activity_learning_sources',
        'agent_work_dependency',
        'agent_work_record',
        'assistant',
        'canvas_documents',
        'chatbot',
        'chatbot_conversation',
        'client_presentation',
        'coach_generation_attempts',
        'coach_session_feedback',
        'coach_sessions',
        'comfy_desktop_auth_request',
        'comfy_desktop_device',
        'comfy_document',
        'comfy_execution',
        'composio_connection',
        'composio_execution',
        'contact',
        'conversation_generation_run',
        'credit_reservation',
        'data_unit',
        'editor_document_revision',
        'editor_document_session',
        'fal_kling_voice',
        'generation_feedback',
        'import_job',
        'learning_activities',
        'learning_activity_attempts',
        'learning_goals',
        'learning_mastery_snapshots',
        'learning_memory_cards',
        'library_item',
        'mcp_connection',
        'mcp_connector',
        'microsoft_capability_control',
        'microsoft_delegated_credential',
        'microsoft_enterprise_onboarding',
        'microsoft_group_role_binding',
        'microsoft_selected_grant',
        'microsoft_tenant_connection',
        'microsoft_token_secret',
        'microsoft_workspace_identity',
        'notification',
        'preset',
        'rag_assistant_binding',
        'rag_remote_document',
        'rag_remote_operation',
        'rag_usage_metric',
        'rag_workspace_connection',
        'resource_access_grant',
        'sharepoint_binding',
        'sharepoint_document_provenance',
        'sharepoint_document_user_access',
        'sharepoint_drive_selection',
        'sharepoint_import_job',
        'sharepoint_site_connection',
        'sharepoint_source_scope',
        'sharepoint_write_confirmation',
        'sharepoint_write_operation',
        'visual_studio_migration',
        'visual_studio_project',
        'voice',
        'watch',
        'web_ingestion_job',
        'web_monitor',
        'work_folder',
        'work_folder_closure',
        'work_folder_context_block',
        'workspace_invitation',
        'workspace_membership',
        'workspace_user',
    ];

    private Connection $connection;

    public function __construct(
        EntityManagerInterface $em,
        private PrivacyErasureAssetStore $assets,
    ) {
        $this->connection = $em->getConnection();
    }

    /** @return array<string,int> */
    public function deletePrivateData(
        string $requestId,
        string $userId
    ): array {
        if ($this->assets->pendingCount($requestId) !== 0) {
            throw new RuntimeException(
                'Database erasure cannot precede storage erasure.'
            );
        }

        $fileIds = $this->assets->completedFileTargetIds($requestId);

        return $this->connection->transactional(
            function (Connection $connection) use (
                $userId,
                $fileIds,
            ): array {
                $counts = [];
                $email = $connection->fetchOne(
                    'SELECT email FROM user WHERE id = ?',
                    [$userId],
                    [ParameterType::BINARY]
                );

                foreach ($this->workspacePurgeOrder() as $table) {
                    $count = $connection->executeStatement(
                        'DELETE FROM ' . $this->quote($table)
                        . ' WHERE workspace_id IN'
                        . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                        [$userId],
                        [ParameterType::BINARY]
                    );
                    $counts['workspace_records_deleted'] =
                        ($counts['workspace_records_deleted'] ?? 0) + $count;
                }

                if (
                    $this->tableHasColumns(
                        'library_item',
                        ['user_id', 'visibility']
                    )
                ) {
                    $counts['private_library_items_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM library_item WHERE user_id = ?'
                            . ' AND visibility = 0',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                if (
                    $this->tableHasColumns(
                        'data_unit',
                        ['user_id', 'visibility']
                    )
                ) {
                    $counts['private_data_units_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM data_unit WHERE user_id = ?'
                            . ' AND COALESCE(visibility, 0) = 0',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                foreach (
                    [
                        'editor_document_session',
                        'conversation_generation_run',
                        'federated_identity',
                    ] as $table
                ) {
                    if (!$this->tableHasColumns($table, ['user_id'])) {
                        continue;
                    }
                    $counts['subject_records_deleted'] =
                        ($counts['subject_records_deleted'] ?? 0)
                        + $connection->executeStatement(
                            'DELETE FROM ' . $this->quote($table)
                            . ' WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                $this->deleteMicrosoftUserData(
                    $connection,
                    $userId,
                    $counts,
                );

                // Composio holds the credential, not Avatawork: the remote
                // revocation already happened in the external step, so only
                // the local mapping is left to drop. The subject row is
                // anonymized rather than deleted, so no cascade removes it.
                if ($this->tableHasColumns('composio_connection', ['user_id'])) {
                    $counts['composio_connections_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM composio_connection WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY],
                        );
                }

                if (
                    $this->tableHasColumns(
                        'microsoft_enterprise_onboarding',
                        ['started_by_id'],
                    )
                ) {
                    $counts['microsoft_onboarding_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM microsoft_enterprise_onboarding'
                            . ' WHERE started_by_id = ?',
                            [$userId],
                            [ParameterType::BINARY],
                        );
                }

                if (
                    is_string($email)
                    && $email !== ''
                    && $this->tableHasColumns(
                        'workspace_invitation',
                        ['email']
                    )
                ) {
                    $counts['invitations_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM workspace_invitation WHERE email = ?',
                            [$email]
                        );
                }

                if ($this->tableHasColumns('workspace_user', ['user_id'])) {
                    $counts['memberships_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM workspace_user WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                $filesDeleted = 0;
                foreach ($fileIds as $fileId) {
                    if (!Uuid::isValid($fileId)) {
                        throw new RuntimeException(
                            'Invalid database file erasure target.'
                        );
                    }
                    $filesDeleted += $connection->executeStatement(
                        'DELETE FROM file WHERE id = ?',
                        [Uuid::fromString($fileId)->getBytes()],
                        [ParameterType::BINARY]
                    );
                }
                $counts['file_records_deleted'] = $filesDeleted;

                return array_filter(
                    $counts,
                    static fn(int $count): bool => $count > 0
                );
            }
        );
    }

    /** @return array<string,int> */
    public function anonymizeSubject(
        string $requestId,
        string $userId
    ): array {
        $receiptToken = str_replace('-', '', $requestId);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        return $this->connection->transactional(
            function (Connection $connection) use (
                $receiptToken,
                $userId,
                $now,
            ): array {
                $sharedRecords = $this->countSharedAuthorship($userId);
                $connection->executeStatement(
                    'UPDATE user SET referred_by = NULL WHERE referred_by = ?',
                    [$userId],
                    [ParameterType::BINARY]
                );

                if ($this->tableHasColumns('affiliate', ['user_id'])) {
                    $fields = [
                        'payout_method' => null,
                        'paypal_email' => null,
                        'bank_requisites' => null,
                        'code' => 'erased-' . substr($receiptToken, 0, 24),
                    ];
                    $connection->update(
                        'affiliate',
                        $fields,
                        ['user_id' => $userId],
                        ['user_id' => ParameterType::BINARY]
                    );
                }

                $workspaceFields = [
                    'name' => 'Erased workspace',
                    'address' => null,
                ];
                $workspace = $connection->createSchemaManager()
                    ->introspectTable('workspace');
                foreach ($workspace->getColumns() as $column) {
                    $name = $column->getName();
                    if (preg_match('/\A[a-z0-9]+_api_key(?:_|$)/', $name) === 1) {
                        $workspaceFields[$name] = null;
                    }
                }
                $connection->update(
                    'workspace',
                    $workspaceFields,
                    ['owner_id' => $userId],
                    ['owner_id' => ParameterType::BINARY]
                );

                $userFields = [
                    'email' => 'erased-' . $receiptToken
                        . '@invalid.avatawork.local',
                    'password_hash' => null,
                    'first_name' => 'Erased',
                    'last_name' => 'User',
                    'phone_number' => null,
                    'api_key_hash' => null,
                    'api_key_mask' => null,
                    'ip' => null,
                    'country_code' => null,
                    'city_name' => null,
                    'recovery_token' => null,
                    'recovery_token_expires_at' => null,
                    'is_email_verified' => false,
                    'email_verification_token' => null,
                    'preferences' => '{}',
                    'workspace_cap' => 0,
                    'referred_by' => null,
                    'status' => 0,
                    'session_version' => 1,
                    'erased_at' => $now,
                    'updated_at' => $now,
                ];
                $this->updateUser($connection, $userFields, $userId);

                return [
                    'subjects_anonymized' => 1,
                    'shared_records_retained' => $sharedRecords,
                ];
            }
        );
    }

    /**
     * Tables of the live schema that carry a workspace_id column without
     * being classified as purged or retained (C2-39). The erasure refuses to
     * run while this list is not empty.
     *
     * @return list<string>
     */
    public function unclassifiedWorkspaceTables(): array
    {
        $schema = $this->connection->createSchemaManager();
        $unclassified = [];
        foreach ($schema->listTableNames() as $tableName) {
            if ($this->isClassified($tableName)) {
                continue;
            }
            if ($schema->introspectTable($tableName)->hasColumn('workspace_id')) {
                $unclassified[] = $tableName;
            }
        }

        return $unclassified;
    }

    private function isClassified(string $tableName): bool
    {
        return in_array($tableName, self::PURGED_WORKSPACE_TABLES, true)
            || in_array($tableName, self::RETAINED_WORKSPACE_TABLES, true)
            || str_starts_with($tableName, 'privacy_');
    }

    /** @return list<string> */
    private function workspacePurgeOrder(): array
    {
        $unclassified = $this->unclassifiedWorkspaceTables();
        if ($unclassified !== []) {
            throw new RuntimeException(
                'Erasure refused: tables with a workspace_id column are neither purged nor retained: '
                . implode(', ', $unclassified)
            );
        }

        $schema = $this->connection->createSchemaManager();
        $existing = array_fill_keys($schema->listTableNames(), true);
        $tables = [];
        foreach (self::PURGED_WORKSPACE_TABLES as $tableName) {
            if (isset($existing[$tableName])) {
                $tables[$tableName] = $schema->introspectTable($tableName);
            }
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string $name) use (
            &$visit,
            &$ordered,
            &$visiting,
            &$visited,
            $tables,
        ): void {
            if (isset($visited[$name]) || isset($visiting[$name])) {
                return;
            }
            $visiting[$name] = true;
            /** @var Table $table */
            $table = $tables[$name];
            foreach ($table->getForeignKeys() as $foreignKey) {
                $parent = $foreignKey->getForeignTableName();
                if (isset($tables[$parent])) {
                    $visit($parent);
                }
            }
            unset($visiting[$name]);
            $visited[$name] = true;
            array_unshift($ordered, $name);
        };

        foreach (array_keys($tables) as $tableName) {
            $visit($tableName);
        }

        return array_values(array_unique($ordered));
    }

    private function countSharedAuthorship(string $userId): int
    {
        $count = 0;
        $schema = $this->connection->createSchemaManager();
        foreach ($schema->listTableNames() as $tableName) {
            if (str_starts_with($tableName, 'privacy_')) {
                continue;
            }
            $table = $schema->introspectTable($tableName);
            if (!$table->hasColumn('user_id')) {
                continue;
            }

            $where = 'user_id = ?';
            $params = [$userId];
            $types = [ParameterType::BINARY];
            if ($table->hasColumn('workspace_id')) {
                $where .= ' AND workspace_id NOT IN'
                    . ' (SELECT id FROM workspace WHERE owner_id = ?)';
                $params[] = $userId;
                $types[] = ParameterType::BINARY;
            }

            $count += (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM ' . $this->quote($tableName)
                . ' WHERE ' . $where,
                $params,
                $types
            );
        }

        return $count;
    }

    /** @param array<string,int> $counts */
    private function deleteMicrosoftUserData(
        Connection $connection,
        string $userId,
        array &$counts,
    ): void {
        if (
            $this->tableHasColumns(
                'sharepoint_document_user_access',
                ['user_id'],
            )
        ) {
            $counts['sharepoint_access_decisions_deleted'] =
                $connection->executeStatement(
                    'DELETE FROM sharepoint_document_user_access'
                    . ' WHERE user_id = ?',
                    [$userId],
                    [ParameterType::BINARY],
                );
        }

        if (
            $this->tableHasColumns(
                'workspace_membership',
                ['user_id'],
            )
        ) {
            $counts['workspace_memberships_deleted'] =
                $connection->executeStatement(
                    'DELETE FROM workspace_membership WHERE user_id = ?',
                    [$userId],
                    [ParameterType::BINARY],
                );
        }

        if (
            !$this->tableHasColumns(
                'microsoft_workspace_identity',
                ['id', 'user_id'],
            )
        ) {
            return;
        }

        $identityIds = 'SELECT id FROM microsoft_workspace_identity'
            . ' WHERE user_id = ?';
        if (
            $this->tableHasColumns(
                'microsoft_token_secret',
                ['credential_id'],
            )
            && $this->tableHasColumns(
                'microsoft_delegated_credential',
                ['id', 'identity_id'],
            )
        ) {
            $counts['microsoft_token_secrets_deleted'] =
                $connection->executeStatement(
                    'DELETE FROM microsoft_token_secret'
                    . ' WHERE credential_id IN'
                    . ' (SELECT id FROM microsoft_delegated_credential'
                    . ' WHERE identity_id IN (' . $identityIds . '))',
                    [$userId],
                    [ParameterType::BINARY],
                );
        }

        if (
            $this->tableHasColumns(
                'microsoft_delegated_credential',
                ['identity_id'],
            )
        ) {
            $counts['microsoft_credentials_deleted'] =
                $connection->executeStatement(
                    'DELETE FROM microsoft_delegated_credential'
                    . ' WHERE identity_id IN (' . $identityIds . ')',
                    [$userId],
                    [ParameterType::BINARY],
                );
        }

        if (
            $this->tableHasColumns(
                'microsoft_identity_migration_issue',
                ['identity_id'],
            )
        ) {
            $counts['microsoft_migration_issues_deleted'] =
                $connection->executeStatement(
                    'DELETE FROM microsoft_identity_migration_issue'
                    . ' WHERE identity_id IN (' . $identityIds . ')',
                    [$userId],
                    [ParameterType::BINARY],
                );
        }

        $counts['microsoft_identities_deleted'] =
            $connection->executeStatement(
                'DELETE FROM microsoft_workspace_identity WHERE user_id = ?',
                [$userId],
                [ParameterType::BINARY],
            );
    }

    /**
     * @param array<string,mixed> $fields
     */
    private function updateUser(
        Connection $connection,
        array $fields,
        string $userId
    ): void {
        $assignments = [];
        $values = [];
        $types = [];
        foreach ($fields as $column => $value) {
            if ($column === 'session_version') {
                $assignments[] = 'session_version = session_version + 1';
                continue;
            }
            $assignments[] = $this->quote($column) . ' = ?';
            $values[] = $value;
            $types[] = match (true) {
                is_bool($value) => ParameterType::BOOLEAN,
                is_int($value) => ParameterType::INTEGER,
                default => ParameterType::STRING,
            };
        }
        $values[] = $userId;
        $types[] = ParameterType::BINARY;

        $updated = $connection->executeStatement(
            'UPDATE user SET ' . implode(', ', $assignments) . ' WHERE id = ?',
            $values,
            $types
        );
        if ($updated !== 1) {
            throw new RuntimeException('Erasure subject could not be anonymized.');
        }
    }

    /** @param list<string> $columns */
    private function tableHasColumns(string $table, array $columns): bool
    {
        $schema = $this->connection->createSchemaManager();
        if (!$schema->tablesExist([$table])) {
            return false;
        }
        $definition = $schema->introspectTable($table);
        foreach ($columns as $column) {
            if (!$definition->hasColumn($column)) {
                return false;
            }
        }
        return true;
    }

    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()
            ->quoteIdentifier($identifier);
    }
}
