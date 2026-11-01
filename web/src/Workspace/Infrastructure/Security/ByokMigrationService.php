<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;
use Workspace\Domain\ValueObjects\ApiKey;
use Workspace\Domain\ValueObjects\ByokProvider;

final class ByokMigrationService
{
    /** @var array<string,ByokProvider> */
    private const PROVIDERS = [
        'openai' => ByokProvider::OpenAI,
        'anthropic' => ByokProvider::Anthropic,
    ];

    public function __construct(private ByokSecretCipher $cipher)
    {
    }

    public function run(
        Connection $connection,
        ByokMigrationMode $mode,
        int $batchSize,
        int $maxBatches,
    ): ByokMigrationReport {
        $batchSize = max(1, min(500, $batchSize));
        $maxBatches = max(1, min(100, $maxBatches));
        $this->cipher->assertReady();
        $currentVersion = $this->cipher->currentVersion();
        $report = new ByokMigrationReport();
        $cursor = null;

        while ($report->batches < $maxBatches) {
            $mutating = in_array(
                $mode,
                [ByokMigrationMode::Migrate, ByokMigrationMode::Rekey],
                true,
            );

            if ($mutating) {
                $connection->beginTransaction();
            }

            try {
                $rows = $this->fetchBatch(
                    $connection,
                    $mode,
                    $currentVersion,
                    $batchSize,
                    $cursor,
                    $mutating,
                );
                if ($rows === []) {
                    if ($mutating) {
                        $connection->commit();
                    }
                    break;
                }

                $report->batches++;
                foreach ($rows as $row) {
                    $report->records++;
                    $workspaceId = $this->workspaceId($row['id'] ?? null);

                    foreach (self::PROVIDERS as $prefix => $provider) {
                        try {
                            $this->processProvider(
                                $connection,
                                $mode,
                                $report,
                                $row,
                                $workspaceId,
                                $prefix,
                                $provider,
                                $currentVersion,
                            );
                        } catch (Throwable) {
                            // Do not emit record identifiers, provider details,
                            // ciphertext or exception messages from this tool.
                            $report->failed++;
                        }
                    }

                    $cursor = $this->binaryId($row['id'] ?? null);
                    unset($row);
                }

                if ($mutating) {
                    $connection->commit();
                }

                if (count($rows) < $batchSize) {
                    break;
                }
            } catch (Throwable $exception) {
                if ($mutating && $connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                throw $exception;
            }
        }

        $report->remaining = $this->hasRemaining(
            $connection,
            $mode,
            $currentVersion,
            $cursor,
        );

        return $report;
    }

    /** @return list<array<string,mixed>> */
    private function fetchBatch(
        Connection $connection,
        ByokMigrationMode $mode,
        int $currentVersion,
        int $batchSize,
        mixed $cursor,
        bool $lock,
    ): array {
        [$condition, $parameters] = $this->condition($mode, $currentVersion);
        if ($cursor !== null) {
            $condition = '(' . $condition . ') AND id > ?';
            $parameters[] = $cursor;
        }

        $sql = 'SELECT ' . implode(', ', $this->selectedColumns())
            . ' FROM workspace WHERE ' . $condition
            . ' ORDER BY id ASC LIMIT ' . $batchSize;
        if (
            $lock
            && $connection->getDatabasePlatform() instanceof MySQLPlatform
        ) {
            $sql .= ' FOR UPDATE';
        }

        return $connection->fetchAllAssociative($sql, $parameters);
    }

    private function hasRemaining(
        Connection $connection,
        ByokMigrationMode $mode,
        int $currentVersion,
        mixed $cursor,
    ): bool {
        [$condition, $parameters] = $this->condition($mode, $currentVersion);
        if ($cursor !== null) {
            $condition = '(' . $condition . ') AND id > ?';
            $parameters[] = $cursor;
        }

        return (bool) $connection->fetchOne(
            'SELECT 1 FROM workspace WHERE ' . $condition . ' LIMIT 1',
            $parameters,
        );
    }

    /** @return array{string,list<mixed>} */
    private function condition(
        ByokMigrationMode $mode,
        int $currentVersion,
    ): array {
        $legacy = [];
        $configured = [];
        $oldVersions = [];
        $parameters = [];

        foreach (array_keys(self::PROVIDERS) as $prefix) {
            $legacy[] = "({$prefix}_api_key IS NOT NULL"
                . " AND {$prefix}_api_key <> '')";
            $configured[] = "({$prefix}_api_key IS NOT NULL"
                . " OR {$prefix}_api_key_ciphertext IS NOT NULL)";
            $oldVersions[] = "({$prefix}_api_key_ciphertext IS NOT NULL"
                . " AND ({$prefix}_api_key_version IS NULL"
                . " OR {$prefix}_api_key_version <> ?))";
            $parameters[] = $currentVersion;
        }

        return match ($mode) {
            ByokMigrationMode::DryRun,
            ByokMigrationMode::Migrate => [implode(' OR ', $legacy), []],
            ByokMigrationMode::Verify => [implode(' OR ', $configured), []],
            ByokMigrationMode::Rekey => [
                implode(' OR ', $oldVersions),
                $parameters,
            ],
        };
    }

    /** @return list<string> */
    private function selectedColumns(): array
    {
        $columns = ['id'];
        foreach (array_keys(self::PROVIDERS) as $prefix) {
            $columns[] = $prefix . '_api_key';
            $columns[] = $prefix . '_api_key_ciphertext';
            $columns[] = $prefix . '_api_key_nonce';
            $columns[] = $prefix . '_api_key_wrapped_dek';
            $columns[] = $prefix . '_api_key_wrapped_dek_nonce';
            $columns[] = $prefix . '_api_key_version';
            $columns[] = $prefix . '_api_key_fingerprint';
        }

        return $columns;
    }

    /** @param array<string,mixed> $row */
    private function processProvider(
        Connection $connection,
        ByokMigrationMode $mode,
        ByokMigrationReport $report,
        array $row,
        string $workspaceId,
        string $prefix,
        ByokProvider $provider,
        int $currentVersion,
    ): void {
        $legacy = $row[$prefix . '_api_key'] ?? null;
        $legacy = is_string($legacy) && trim($legacy) !== '' ? $legacy : null;
        $hasCiphertext = is_string(
            $row[$prefix . '_api_key_ciphertext'] ?? null
        ) && $row[$prefix . '_api_key_ciphertext'] !== '';

        if ($mode === ByokMigrationMode::Verify) {
            if ($legacy !== null) {
                $report->plaintextRemaining++;
            }
            if ($hasCiphertext) {
                $plaintext = $this->cipher->decrypt(
                    $workspaceId,
                    $provider,
                    $this->envelopeFromRow($row, $prefix),
                );
                if (is_string($plaintext)) {
                    sodium_memzero($plaintext);
                }
                $report->verified++;
            }
            return;
        }

        if (
            $mode === ByokMigrationMode::Rekey
            && $hasCiphertext
            && (int) ($row[$prefix . '_api_key_version'] ?? 0)
                !== $currentVersion
        ) {
            $report->candidates++;
            $plaintext = $this->cipher->decrypt(
                $workspaceId,
                $provider,
                $this->envelopeFromRow($row, $prefix),
            );
            if (!is_string($plaintext)) {
                throw new RuntimeException('The BYOK envelope is invalid.');
            }

            try {
                $envelope = $this->cipher->encrypt(
                    $workspaceId,
                    $provider,
                    $plaintext,
                );
            } finally {
                sodium_memzero($plaintext);
            }
            $this->updateEnvelope(
                $connection,
                $row['id'],
                $prefix,
                $envelope,
            );
            $report->rekeyed++;
            return;
        }

        if ($legacy === null || $mode === ByokMigrationMode::Rekey) {
            return;
        }

        $report->candidates++;
        if ($hasCiphertext) {
            $decrypted = $this->cipher->decrypt(
                $workspaceId,
                $provider,
                $this->envelopeFromRow($row, $prefix),
            );
            if (!is_string($decrypted) || !hash_equals($legacy, $decrypted)) {
                if (is_string($decrypted)) {
                    sodium_memzero($decrypted);
                }
                throw new RuntimeException('The BYOK migration state is invalid.');
            }
            sodium_memzero($decrypted);

            if ($mode === ByokMigrationMode::Migrate) {
                $connection->executeStatement(
                    "UPDATE workspace SET {$prefix}_api_key = NULL WHERE id = ?",
                    [$row['id']],
                );
                $report->migrated++;
            }
            return;
        }

        $envelope = $this->cipher->encrypt(
            $workspaceId,
            $provider,
            $legacy,
        );
        if ($mode === ByokMigrationMode::Migrate) {
            $this->updateEnvelope(
                $connection,
                $row['id'],
                $prefix,
                $envelope,
            );
            $report->migrated++;
        }
    }

    /** @param array<string,mixed> $row */
    private function envelopeFromRow(array $row, string $prefix): ApiKey
    {
        $version = $row[$prefix . '_api_key_version'] ?? null;
        if (!is_numeric($version)) {
            throw new RuntimeException('The BYOK envelope is incomplete.');
        }

        $values = [];
        foreach (
            [
                'ciphertext',
                'nonce',
                'wrapped_dek',
                'wrapped_dek_nonce',
                'fingerprint',
            ] as $suffix
        ) {
            $value = $row[$prefix . '_api_key_' . $suffix] ?? null;
            if (!is_string($value) || $value === '') {
                throw new RuntimeException('The BYOK envelope is incomplete.');
            }
            $values[$suffix] = $value;
        }

        return ApiKey::encrypted(
            $values['ciphertext'],
            $values['nonce'],
            $values['wrapped_dek'],
            $values['wrapped_dek_nonce'],
            (int) $version,
            $values['fingerprint'],
        );
    }

    private function updateEnvelope(
        Connection $connection,
        mixed $id,
        string $prefix,
        ApiKey $envelope,
    ): void {
        $connection->executeStatement(
            'UPDATE workspace SET '
            . "{$prefix}_api_key = NULL, "
            . "{$prefix}_api_key_ciphertext = ?, "
            . "{$prefix}_api_key_nonce = ?, "
            . "{$prefix}_api_key_wrapped_dek = ?, "
            . "{$prefix}_api_key_wrapped_dek_nonce = ?, "
            . "{$prefix}_api_key_version = ?, "
            . "{$prefix}_api_key_fingerprint = ? WHERE id = ?",
            [
                $envelope->getCiphertext(),
                $envelope->getNonce(),
                $envelope->getWrappedDek(),
                $envelope->getWrappedDekNonce(),
                $envelope->getVersion(),
                $envelope->getFingerprint(),
                $id,
            ],
        );
    }

    private function workspaceId(mixed $id): string
    {
        $id = $this->binaryId($id);
        if (Uuid::isValid($id)) {
            return Uuid::fromString($id)->toString();
        }
        if (strlen($id) === 16) {
            return Uuid::fromBytes($id)->toString();
        }

        throw new RuntimeException('A workspace identifier is invalid.');
    }

    private function binaryId(mixed $id): string
    {
        if (is_resource($id)) {
            $id = stream_get_contents($id);
        }
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('A workspace identifier is invalid.');
        }

        return $id;
    }
}
