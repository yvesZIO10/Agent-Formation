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
     * Only these fields can leave the service. Secret, provider URL, token
     * and object-key columns are absent by construction.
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
            ],
            'scope' => 'owned',
        ],
        'linked_identities' => [
            'table' => 'federated_identity',
            'columns' => [
                'provider', 'subject', 'email_at_link', 'created_at',
                'updated_at',
            ],
            'scope' => 'authored',
        ],
        'workspace_roles' => [
            'table' => 'workspace_membership',
            'columns' => [
                'id', 'workspace_id', 'role', 'origin', 'status',
                'created_at', 'updated_at',
            ],
            'scope' => 'authored',
        ],
        'team_memberships' => [
            'table' => 'team_membership',
            'columns' => ['team_id', 'workspace_id', 'origin', 'created_at'],
            'scope' => 'authored',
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

        $stream->write('{"format":"agent-formation-portability-v1",');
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
                'api_secrets',
                'provider_capability_urls_and_external_tokens',
                'file_object_keys',
                'transient_auth_and_editor_presence',
                'provider_internal_identifiers_and_diagnostics',
            ],
        ]));
        $stream->write('}');

        return [
            'format' => 'agent-formation-portability-v1',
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
            'owned_workspace' => [
                'workspace_id IN (SELECT id FROM workspace WHERE owner_id = ?)',
                [$userId],
                [ParameterType::BINARY],
            ],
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
            'owned_workspace' => 'workspace_id',
            default => throw new RuntimeException('Invalid export scope.'),
        };
        if (!$table->hasColumn($column)) {
            return false;
        }

        return match ($scope) {
            'owned_workspace' => $this->connection->createSchemaManager()
                ->tablesExist(['workspace']),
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
