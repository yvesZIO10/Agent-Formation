<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Psr\Http\Message\StreamInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Domain\Entities\UserEntity;

final class PrivacyDataExporter
{
    /**
     * Only these fields can leave the service. Secret, provider URL, BYOK,
     * token, object-key and embedding columns are absent by construction.
     *
     * @var array<string,array{table:string,columns:list<string>,scope:string}>
     */
    private const CATEGORIES = [
        'profile' => [
            'table' => 'user',
            'columns' => [
                'id', 'email', 'first_name', 'last_name', 'phone_number',
                'language', 'country_code', 'city_name', 'created_at',
                'updated_at', 'preferences',
            ],
            'scope' => 'subject',
        ],
        'owned_workspaces' => [
            'table' => 'workspace',
            'columns' => [
                'id', 'name', 'address', 'created_at', 'updated_at',
                'credit_count',
            ],
            'scope' => 'owned',
        ],
        'workspace_memberships' => [
            'table' => 'workspace_user',
            'columns' => ['workspace_id'],
            'scope' => 'authored',
        ],
        'linked_identities' => [
            'table' => 'federated_identity',
            'columns' => [
                'provider', 'subject', 'email_at_link', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'microsoft_identities' => [
            'table' => 'microsoft_workspace_identity',
            'columns' => [
                'id', 'workspace_id', 'tenant_connection_id', 'object_id',
                'state', 'display_name', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'microsoft_workspace_memberships' => [
            'table' => 'workspace_membership',
            'columns' => [
                'id', 'workspace_id', 'role', 'origin', 'status',
                'tenant_connection_id', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'microsoft_tenant_connections' => [
            'table' => 'microsoft_tenant_connection',
            'columns' => [
                'id', 'workspace_id', 'tenant_id', 'state', 'created_at',
                'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'microsoft_selected_grants' => [
            'table' => 'microsoft_selected_grant',
            'columns' => [
                'id', 'workspace_id', 'tenant_connection_id', 'site_id',
                'mode', 'required_role', 'observed_role', 'state',
                'last_verified_at', 'created_at', 'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_sites' => [
            'table' => 'sharepoint_site_connection',
            'columns' => [
                'id', 'workspace_id', 'tenant_connection_id', 'site_id',
                'web_url', 'hostname', 'state', 'delegated_role',
                'service_role', 'health_reason', 'last_verified_at',
                'created_at', 'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_drives' => [
            'table' => 'sharepoint_drive_selection',
            'columns' => [
                'id', 'workspace_id', 'site_connection_id', 'drive_id',
                'display_name', 'web_url', 'root_item_id', 'root_etag',
                'state', 'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_bindings' => [
            'table' => 'sharepoint_binding',
            'columns' => [
                'id', 'workspace_id', 'work_folder_id', 'site_connection_id',
                'drive_selection_id', 'folder_item_id', 'display_path',
                'etag', 'ctag', 'state', 'last_access_at', 'created_at',
                'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_import_jobs' => [
            'table' => 'sharepoint_import_job',
            'columns' => [
                'id', 'workspace_id', 'binding_id', 'item_id',
                'expected_etag', 'source_name', 'source_mime', 'source_size',
                'source_web_url', 'source_ctag', 'source_modified_at', 'state',
                'error_code', 'attempt_count', 'downloaded_bytes', 'created_at',
                'updated_at', 'completed_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_document_provenance' => [
            'table' => 'sharepoint_document_provenance',
            'columns' => [
                'id', 'workspace_id', 'work_folder_id', 'binding_id',
                'site_connection_id', 'drive_selection_id', 'data_unit_id',
                'previous_version_id', 'item_id', 'web_url', 'source_etag',
                'source_ctag', 'content_hash', 'source_size', 'mime_type',
                'source_modified_at', 'access_mode', 'application_id',
                'pipeline_version', 'source_version', 'state',
                'source_untrusted', 'imported_at', 'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'sharepoint_write_operations' => [
            'table' => 'sharepoint_write_operation',
            'columns' => [
                'id', 'workspace_id', 'binding_id', 'source_unit_id', 'action',
                'state', 'parent_item_id', 'target_name', 'source_hash',
                'source_mime', 'source_size', 'result_item_id', 'result_etag',
                'result_web_url', 'uploaded_bytes', 'chunk_count', 'error_code',
                'created_at', 'updated_at', 'completed_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'microsoft_group_role_bindings' => [
            'table' => 'microsoft_group_role_binding',
            'columns' => [
                'id', 'workspace_id', 'tenant_connection_id',
                'group_object_id', 'role', 'created_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'microsoft_onboarding' => [
            'table' => 'microsoft_enterprise_onboarding',
            'columns' => [
                'id', 'workspace_id', 'expected_tenant_id', 'channel',
                'state', 'created_at', 'updated_at', 'expires_at',
            ],
            'scope' => 'started',
        ],
        'library_items' => [
            'table' => 'library_item',
            'columns' => [
                'id', 'workspace_id', 'visibility', 'title', 'content',
                'model', 'state', 'discr', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        // Un retour est ecrit par la personne : il lui appartient et doit
        // sortir avec ses donnees. Ni invite, ni URL de media, ni identifiant
        // fournisseur -- la table n'en porte pas, et l'export non plus.
        'generation_feedback' => [
            'table' => 'generation_feedback',
            'columns' => [
                'id', 'workspace_id', 'library_item_id', 'sentiment',
                'category', 'comment', 'surface', 'result_type', 'ui_version',
                'model', 'error_code', 'result_state', 'status', 'assignee_id',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'messages' => [
            'table' => 'message',
            'columns' => [
                'id', 'conversation_id', 'role', 'content', 'quote', 'model',
                'created_at',
            ],
            'scope' => 'conversation_owner',
        ],
        'data_units' => [
            'table' => 'data_unit',
            'columns' => [
                'id', 'workspace_id', 'visibility', 'title', 'discr',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'assistants' => [
            'table' => 'assistant',
            'columns' => [
                'id', 'workspace_id', 'visibility', 'name', 'expertise',
                'description', 'instructions', 'model', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'chatbots' => [
            'table' => 'chatbot',
            'columns' => [
                'id', 'workspace_id', 'name', 'status', 'config',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'voices' => [
            'table' => 'voice',
            'columns' => [
                'id', 'workspace_id', 'visibility', 'name', 'gender', 'accent',
                'age', 'tones', 'use_cases', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'generated_voices' => [
            'table' => 'fal_kling_voice',
            'columns' => [
                'id', 'workspace_id', 'source_type', 'source_id', 'label',
                'status', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'presets' => [
            'table' => 'preset',
            'columns' => [
                'id', 'workspace_id', 'type', 'scope', 'title', 'description',
                'template', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'work_folder_items' => [
            'table' => 'work_folder_item',
            'columns' => [
                'id', 'folder_id', 'type', 'title', 'body', 'is_done',
                'due_at', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'work_folders' => [
            'table' => 'work_folder',
            'columns' => [
                'id', 'workspace_id', 'parent_id', 'name', 'type', 'status',
                'summary', 'client_website', 'client_industry',
                'client_primary_need', 'created_at', 'updated_at',
            ],
            'scope' => 'folder_owner',
        ],
        'work_folder_tasks' => [
            'table' => 'work_folder_task',
            'columns' => [
                'id', 'folder_id', 'document_id', 'title', 'description',
                'status', 'priority', 'due_at', 'completed_at', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'work_folder_work' => [
            'table' => 'work_folder_work',
            'columns' => [
                'id', 'folder_id', 'title', 'description', 'state', 'priority',
                'due_at', 'starts_at', 'ends_at', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'work_folder_links' => [
            'table' => 'work_folder_link',
            'columns' => [
                'id', 'folder_id', 'task_id', 'type', 'title', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'client_presentations' => [
            'table' => 'client_presentation',
            'columns' => [
                'id', 'workspace_id', 'folder_id', 'title', 'content', 'status',
                'review_status', 'published_at', 'expires_at', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'editor_revisions' => [
            'table' => 'editor_document_revision',
            'columns' => [
                'id', 'workspace_id', 'document_id', 'title', 'content',
                'editor_value', 'version', 'reason', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'visual_studio_projects' => [
            'table' => 'visual_studio_project',
            'columns' => [
                'id', 'workspace_id', 'title', 'flow', 'schema_version',
                'status', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'learning_goals' => [
            'table' => 'learning_goals',
            'columns' => [
                'id', 'workspace_id', 'title', 'description', 'status',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'coach_sessions' => [
            'table' => 'coach_sessions',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'title', 'coach_type',
                'session_type', 'content', 'status', 'generated_at',
                'started_at', 'completed_at', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'learning_activities' => [
            'table' => 'learning_activities',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'session_id', 'type', 'title',
                'instruction', 'interaction_mode', 'status', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'learning_activity_attempts' => [
            'table' => 'learning_activity_attempts',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'session_id', 'activity_id',
                'answer_text', 'answer_json', 'evaluation_json', 'score',
                'verdict', 'created_at',
            ],
            'scope' => 'authored',
        ],
        'learning_sources' => [
            'table' => 'activity_learning_sources',
            'columns' => [
                'id', 'workspace_id', 'source_type', 'source_id',
                'source_title', 'source_text', 'sensitivity_level',
                'created_at',
            ],
            'scope' => 'authored',
        ],
        'learning_mastery' => [
            'table' => 'learning_mastery_snapshots',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'target_key',
                'target_label', 'mastery_score', 'evidence_json', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'learning_memory_cards' => [
            'table' => 'learning_memory_cards',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'front', 'back', 'status',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'coach_feedback' => [
            'table' => 'coach_session_feedback',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'session_id', 'rating',
                'difficulty', 'relevance', 'comment', 'created_at',
            ],
            'scope' => 'authored',
        ],
        'coach_generation_attempts' => [
            'table' => 'coach_generation_attempts',
            'columns' => [
                'id', 'workspace_id', 'goal_id', 'session_id', 'trigger_name',
                'status', 'reason', 'source_count', 'evidence_count',
                'source_period_start', 'source_period_end', 'created_at',
                'started_at', 'finished_at',
            ],
            'scope' => 'authored',
        ],
        'web_monitors' => [
            'table' => 'web_monitor',
            'columns' => [
                'id', 'workspace_id', 'folder_id', 'url', 'title', 'frequency_minutes',
                'status', 'last_summary', 'last_checked_at', 'next_check_at',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'web_ingestion_jobs' => [
            'table' => 'web_ingestion_job',
            'columns' => [
                'id', 'workspace_id', 'folder_id', 'url', 'selected_urls',
                'page_limit', 'status', 'credits_used', 'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'imports' => [
            'table' => 'import_job',
            'columns' => [
                'id', 'workspace_id', 'status', 'processed_count', 'total_count',
                'skipped_count', 'failed_count', 'created_at', 'updated_at',
                'started_at', 'completed_at',
            ],
            'scope' => 'authored',
        ],
        'affiliate_account' => [
            'table' => 'affiliate',
            'columns' => [
                'id', 'payout_method', 'paypal_email', 'bank_requisites',
                'code', 'click_count', 'referral_count', 'balance_amount',
                'pending_amount', 'withdrawn_amount',
            ],
            'scope' => 'authored',
        ],
        'affiliate_payouts' => [
            'table' => 'payout',
            'columns' => [
                'id', 'affiliate_id', 'status', 'amount', 'created_at',
                'updated_at',
            ],
            'scope' => 'affiliate',
        ],
        'orders' => [
            'table' => 'order',
            'columns' => [
                'id', 'workspace_id', 'currency_code', 'status',
                'tax_lines', 'trial_period_days', 'created_at', 'updated_at',
            ],
            'scope' => 'owned_workspace',
        ],
        'subscriptions' => [
            'table' => 'subscription',
            'columns' => [
                'id', 'workspace_id', 'trial_period_days', 'created_at',
                'updated_at', 'canceled_at', 'cancel_at', 'ended_at',
                'renew_at', 'payment_gateway',
            ],
            'scope' => 'owned_workspace',
        ],
    ];

    private Connection $connection;

    public function __construct(EntityManagerInterface $em)
    {
        $this->connection = $em->getConnection();
    }

    /**
     * @return array{
     *     format:string,
     *     generated_at:string,
     *     categories:list<array{category:string,records:int,sha256:string}>
     * }
     */
    public function writeJson(
        UserEntity $user,
        StreamInterface $stream
    ): array {
        $userId = $user->getId()->getValue()->getBytes();
        $generatedAt = (new DateTimeImmutable())->format(DATE_ATOM);
        $manifest = [];

        $stream->write('{"format":"avatawork-portability-v1",');
        $stream->write('"generated_at":' . $this->json($generatedAt) . ',');
        $stream->write('"data":{');

        $categoryIndex = 0;
        foreach (self::CATEGORIES as $name => $definition) {
            if ($categoryIndex++ > 0) {
                $stream->write(',');
            }
            $stream->write($this->json($name) . ':[');

            $hash = hash_init('sha256');
            $count = 0;
            foreach ($this->rows($definition, $userId) as $row) {
                $encoded = $this->json($this->normalizeRow($row));
                if ($count++ > 0) {
                    $stream->write(',');
                    hash_update($hash, ',');
                }
                $stream->write($encoded);
                hash_update($hash, $encoded);
            }
            $stream->write(']');
            $manifest[] = [
                'category' => $name,
                'records' => $count,
                'sha256' => hash_final($hash),
            ];
        }

        $stream->write('},"manifest":');
        $stream->write($this->json([
            'hash_algorithm' => 'sha256',
            'category_payload' => 'comma-joined canonical record JSON',
            'categories' => $manifest,
            'excluded_by_design' => [
                'other_users_and_tenants',
                'password_and_session_material',
                'api_and_byok_secrets',
                'provider_capability_urls_and_external_tokens',
                'file_object_keys_and_embeddings',
                'transient_auth_and_editor_presence',
                'chatbot_contacts_and_other_data_subjects',
                'provider_internal_identifiers_and_diagnostics',
            ],
        ]));
        $stream->write('}');

        return [
            'format' => 'avatawork-portability-v1',
            'generated_at' => $generatedAt,
            'categories' => $manifest,
        ];
    }

    /**
     * @param array{table:string,columns:list<string>,scope:string} $definition
     * @return iterable<array<string,mixed>>
     */
    private function rows(array $definition, string $userId): iterable
    {
        $schema = $this->connection->createSchemaManager();
        if (!$schema->tablesExist([$definition['table']])) {
            return [];
        }

        $table = $schema->introspectTable($definition['table']);
        $columns = array_values(array_filter(
            $definition['columns'],
            static fn(string $column): bool => $table->hasColumn($column)
        ));
        if ($columns === []) {
            return [];
        }

        if (!$this->scopeIsAvailable($definition['scope'], $table)) {
            return [];
        }

        [$where, $params, $types] = match ($definition['scope']) {
            'subject' => ['id = ?', [$userId], [ParameterType::BINARY]],
            'owned' => ['owner_id = ?', [$userId], [ParameterType::BINARY]],
            'authored' => ['user_id = ?', [$userId], [ParameterType::BINARY]],
            'conversation_owner' => [
                'conversation_id IN (SELECT id FROM library_item'
                . " WHERE user_id = ? AND discr = 'conversation')",
                [$userId],
                [ParameterType::BINARY],
            ],
            'owned_workspace' => [
                'workspace_id IN (SELECT id FROM workspace WHERE owner_id = ?)',
                [$userId],
                [ParameterType::BINARY],
            ],
            'folder_owner' => [
                'owner_user_id = ?',
                [$userId],
                [ParameterType::BINARY],
            ],
            'affiliate' => [
                'affiliate_id IN (SELECT id FROM affiliate WHERE user_id = ?)',
                [$userId],
                [ParameterType::BINARY],
            ],
            'started' => ['started_by_id = ?', [$userId], [ParameterType::BINARY]],
            default => throw new RuntimeException('Invalid export scope.'),
        };

        $orderColumn = $table->hasColumn('id') ? 'id' : $columns[0];
        $sql = $this->selectSql($definition['table'], $columns, $where, $orderColumn);

        // Table and columns come from CATEGORIES and are quoted by the platform; the user id is bound.
        // nosemgrep: php.doctrine.security.audit.doctrine-dbal-dangerous-query.doctrine-dbal-dangerous-query
        return $this->connection->executeQuery($sql, $params, $types)
            ->iterateAssociative();
    }

    /**
     * Assembles the export statement from internal identifiers only: every
     * table and column name is quoted by the database platform, the WHERE
     * fragment is one of the literal scope clauses, values stay bound.
     *
     * @param list<string> $columns
     */
    private function selectSql(string $table, array $columns, string $where, string $orderColumn): string
    {
        return 'SELECT ' . implode(', ', array_map(
            fn(string $column): string => $this->quote($column),
            $columns
        )) . ' FROM ' . $this->quote($table)
            . ' WHERE ' . $where . ' ORDER BY ' . $this->quote($orderColumn);
    }

    private function scopeIsAvailable(string $scope, Table $table): bool
    {
        $column = match ($scope) {
            'subject' => 'id',
            'owned' => 'owner_id',
            'authored' => 'user_id',
            'conversation_owner' => 'conversation_id',
            'owned_workspace' => 'workspace_id',
            'folder_owner' => 'owner_user_id',
            'affiliate' => 'affiliate_id',
            'started' => 'started_by_id',
            default => throw new RuntimeException('Invalid export scope.'),
        };
        if (!$table->hasColumn($column)) {
            return false;
        }

        return match ($scope) {
            'conversation_owner' => $this->connection->createSchemaManager()
                ->tablesExist(['library_item']),
            'owned_workspace' => $this->connection->createSchemaManager()
                ->tablesExist(['workspace']),
            'affiliate' => $this->connection->createSchemaManager()
                ->tablesExist(['affiliate']),
            default => true,
        };
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function normalizeRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_resource($value)) {
                $contents = stream_get_contents($value);
                $value = $contents === false ? '' : $contents;
            }

            if (
                is_string($value)
                && strlen($value) === 16
                && ($column === 'id' || str_ends_with($column, '_id'))
            ) {
                $value = Uuid::fromBytes($value)->toString();
            }

            if (
                is_string($value)
                && in_array($column, ['preferences', 'address', 'status'], true)
                && ($value[0] ?? '') !== ''
            ) {
                try {
                    $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $value = $decoded;
                    }
                } catch (JsonException) {
                    // Scalar status values and legacy text remain strings.
                }
            }
            $row[$column] = $value;
        }

        return $row;
    }

    private function json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()
            ->quoteIdentifier($identifier);
    }
}
