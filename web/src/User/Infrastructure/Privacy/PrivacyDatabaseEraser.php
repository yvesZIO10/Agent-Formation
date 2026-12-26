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
        // Ids and dates only, no foreign key: the cron finds a course gone there, takes its points out of the
        // index of the assistant, then deletes the row (lot 7).
        'knowledge_course',
    ];

    /**
     * Tables with a workspace_id column whose rows are deleted with the
     * workspaces of the subject (audit C2-39). The list is explicit: a new table that carries a
     * workspace_id stops the erasure until it is classified here or in
     * RETAINED_WORKSPACE_TABLES, so nothing is purged or kept by accident.
     * Children are ordered before parents at run time.
     */
    private const PURGED_WORKSPACE_TABLES = [
        'workspace_invitation',
        'workspace_membership',
        'workspace_sso_config',
        'scim_token',
        'mcp_token',
        'mcp_oauth_code',
        'onboarding_rule',
        'team',
        'team_membership',
        'workspace_usage',
        'workspace_credit',
        'credit_entry',
        'live_voice',
        'member_credit_cap',
        'file',
        'workstation',
        'workstation_pairing_code',
        'cloud_browser_session',
        'chrome_agent_command',
        'chrome_agent_session',
        'training_request',
        'training_request_scenario',
        'scenario_preview',
        'tutorial_replay',
        'media_asset',
        'video_vision_job',
        'tutorial',
        'enrollment',
        'lesson_progress',
        'lesson_note',
        'assignment_notice',
        'assignment',
        'notification',
        'learning_path_enrollment_item',
        'learning_path_enrollment',
        'learning_path_item',
        'learning_path',
        'quiz_attempt_grant',
        'reminder_rule',
        'reminder_log',
        'xapi_outbox',
        'xapi_config',
        'composio_action_log',
        'composio_connection',
        'webinar_browser_session',
        'webinar_component_poll_vote',
        'webinar_funnel_event',
        'webinar_question',
        'webinar_poll_vote',
        'webinar_live_turn',
        'webinar_registration',
        'webinar_slide',
        'webinar',
        'certificate_template',
        'certificate',
        'course_announcement',
        'purchase_item',
        'payout',
        'payout_account',
        'listing_coupon',
        'listing',
        'content_report',
        'moderation_log',
        'course_review',
        'course_answer',
        'course_question',
        'quiz_attempt',
        'roleplay_attempt',
        'roleplay_scenario',
        'simulation_attempt',
        'mirror_sandbox_session',
        'delta_assignment',
        'course_approval',
        'course_version',
        'quiz_question',
        'quiz',
        'learner_question',
        'copilot_token',
        'copilot_step_signature',
        'copilot_unanswered_gap',
        'kb_chunk',
        'kb_sop_access',
        'kb_sop_comment',
        'kb_sop_message',
        'kb_sop_template',
        'kb_item_version',
        'kb_item',
        'kb_folder',
        'org_role',
        'knowledge_chunk',
        'knowledge_file',
        'lesson_resource',
        'lesson',
        'course_file',
        'course_section',
        'course',
        'software',
        'category',
        'agent_run',
        'agent_forbidden_actions',
        'conversation_document_version',
        'conversation_document',
        'conversation_folder',
        'conversation',
        'conversation_message',
        'conversation_tool_call',
        'conversation_event',
        'conversation_attachment',
        'conversation_work',
        'conversation_schedule',
        'agent_action',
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

                foreach (
                    [
                        'federated_identity',
                        'user_totp_recovery_code',
                        'user_totp',
                        // No workspace_id on these two: the roles someone holds, and who is reading a procedure, by name.
                        'org_role_member',
                        'kb_sop_presence',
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

                if ($this->tableHasColumns('workspace_membership', ['user_id'])) {
                    $counts['workspace_memberships_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM workspace_membership WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY]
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

                if ($this->tableHasColumns('team_membership', ['user_id'])) {
                    $counts['team_memberships_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM team_membership WHERE user_id = ?',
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
                $workspaceFields = [
                    'name' => 'Erased workspace',
                    'address' => null,
                ];
                $connection->update(
                    'workspace',
                    $workspaceFields,
                    ['owner_id' => $userId],
                    ['owner_id' => ParameterType::BINARY]
                );

                $userFields = [
                    'email' => 'erased-' . $receiptToken
                        . '@invalid.agent-formation.local',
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
