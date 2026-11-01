<?php

declare(strict_types=1);

namespace File\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Throwable;

final class PrivateStorageMigrationService
{
    /**
     * @param null|callable(string):void $report
     * @return array{migrated:int,failed:int,warnings:int,remaining:bool,last_id:?string}
     */
    public function migrateUploads(
        Connection $connection,
        int $batchSize = 100,
        bool $dryRun = false,
        ?string $afterId = null,
        ?callable $report = null,
    ): array {
        $batchSize = max(1, min(1000, $batchSize));
        $parameters = ['private' => PrivateStorageInterface::LOOKUP_KEY];
        $types = ['private' => ParameterType::STRING];
        $cursorClause = '';

        if ($afterId !== null) {
            $cursorClause = ' AND f.id > :after_id';
            $parameters['after_id'] = $afterId;
            $types['after_id'] = ParameterType::BINARY;
        }

        $queryLimit = $batchSize + 1;
        $sql = <<<SQL
            SELECT f.id, f.storage, f.object_key, f.size
            FROM file f
            WHERE f.storage <> :private
              {$cursorClause}
              AND (
                EXISTS (SELECT 1 FROM data_unit du WHERE du.file_id = f.id)
                OR EXISTS (SELECT 1 FROM message_file mf WHERE mf.file_id = f.id)
                OR EXISTS (SELECT 1 FROM message m WHERE m.speech_file_id = f.id)
                OR EXISTS (SELECT 1 FROM import_job ij WHERE ij.file_id = f.id)
                OR EXISTS (SELECT 1 FROM library_item li WHERE li.input_file_id = f.id)
              )
            ORDER BY f.id ASC
            LIMIT {$queryLimit}
            SQL;

        // Fixed SQL: the cursor clause is a constant string, the limit a clamped integer, every value bound.
        // nosemgrep: php.doctrine.security.audit.doctrine-dbal-dangerous-query.doctrine-dbal-dangerous-query
        $rows = $connection->executeQuery(
            $sql,
            $parameters,
            $types,
        )->fetchAllAssociative();
        $remaining = count($rows) > $batchSize;
        $rows = array_slice($rows, 0, $batchSize);
        $lastId = $rows === [] ? null : (string) end($rows)['id'];

        $migrated = 0;
        $failed = 0;
        $warnings = 0;

        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $idHex = bin2hex($id);

            try {
                $warning = $this->migrateUploadRow(
                    $connection,
                    $row,
                    $dryRun,
                    $report,
                );
                $migrated++;
                $warnings += $warning ? 1 : 0;
            } catch (Throwable $error) {
                $failed++;
                $this->report(
                    $report,
                    sprintf('FAILED upload %s: %s', $idHex, $error->getMessage())
                );
            }
        }

        return [
            'migrated' => $migrated,
            'failed' => $failed,
            'warnings' => $warnings,
            'remaining' => $remaining,
            'last_id' => $lastId,
        ];
    }

    /**
     * @param null|callable(string):void $report
     * @return array{migrated:int,failed:int,warnings:int,remaining:bool,last_path:?string}
     */
    public function migrateEmbeddings(
        int $batchSize = 100,
        bool $dryRun = false,
        ?string $afterPath = null,
        ?callable $report = null,
    ): array {
        $batchSize = max(1, min(1000, $batchSize));
        $paths = [];

        try {
            foreach ($this->cdn->listContents('embeddings', false) as $entry) {
                if ($entry->isFile()) {
                    $paths[] = $entry->path();
                }
            }
        } catch (Throwable) {
            return [
                'migrated' => 0,
                'failed' => 0,
                'warnings' => 0,
                'remaining' => false,
                'last_path' => null,
            ];
        }

        sort($paths, SORT_STRING);
        if ($afterPath !== null) {
            $paths = array_values(array_filter(
                $paths,
                static fn(string $path): bool => strcmp($path, $afterPath) > 0,
            ));
        }

        $remaining = count($paths) > $batchSize;
        $paths = array_slice($paths, 0, $batchSize);
        $lastPath = $paths === [] ? null : (string) end($paths);
        $migrated = 0;
        $failed = 0;
        $warnings = 0;

        foreach ($paths as $path) {
            try {
                $contents = $this->cdn->read($path);
                $destination = basename($path);
                $this->copyVerified(
                    $this->embeddings,
                    $destination,
                    $contents,
                    $dryRun,
                );

                if (!$dryRun) {
                    try {
                        $this->cdn->delete($path);
                    } catch (Throwable $error) {
                        $warnings++;
                        $this->report(
                            $report,
                            sprintf(
                                'WARNING embedding %s copied but public cleanup failed: %s',
                                $path,
                                $error->getMessage(),
                            )
                        );
                    }
                }

                $migrated++;
                $this->report(
                    $report,
                    sprintf('%s embedding %s', $dryRun ? 'CHECKED' : 'MIGRATED', $path)
                );
            } catch (Throwable $error) {
                $failed++;
                $this->report(
                    $report,
                    sprintf('FAILED embedding %s: %s', $path, $error->getMessage())
                );
            }
        }

        return [
            'migrated' => $migrated,
            'failed' => $failed,
            'warnings' => $warnings,
            'remaining' => $remaining,
            'last_path' => $lastPath,
        ];
    }

    public function __construct(
        private CdnInterface $cdn,
        private PrivateStorageInterface $uploads,
        private PrivateEmbeddingStorageInterface $embeddings,
    ) {
    }

    /**
     * @param array<string,mixed> $row
     * @param null|callable(string):void $report
     */
    private function migrateUploadRow(
        Connection $connection,
        array $row,
        bool $dryRun,
        ?callable $report,
    ): bool {
        $id = (string) $row['id'];
        $idHex = bin2hex($id);
        $source = ltrim((string) $row['object_key'], '/');
        $contents = $this->cdn->read($source);
        $expectedSize = (int) $row['size'];

        if (strlen($contents) !== $expectedSize) {
            throw new \RuntimeException(sprintf(
                'size mismatch (database %d, source %d)',
                $expectedSize,
                strlen($contents),
            ));
        }

        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $destination = 'migrated/' . $idHex
            . ($extension !== '' ? '.' . $extension : '.bin');
        $created = !$this->uploads->fileExists($destination);
        $this->copyVerified(
            $this->uploads,
            $destination,
            $contents,
            $dryRun,
        );

        if ($dryRun) {
            $this->report($report, sprintf('CHECKED upload %s', $idHex));
            return false;
        }

        try {
            $connection->beginTransaction();
            $updated = $connection->executeStatement(
                'UPDATE file SET storage = :storage, object_key = :object_key, '
                    . 'url = NULL WHERE id = :id AND storage <> :storage',
                [
                    'storage' => PrivateStorageInterface::LOOKUP_KEY,
                    'object_key' => $destination,
                    'id' => $id,
                ],
                [
                    'storage' => ParameterType::STRING,
                    'object_key' => ParameterType::STRING,
                    'id' => ParameterType::BINARY,
                ],
            );

            if ($updated !== 1) {
                throw new \RuntimeException('file state changed during migration');
            }

            $connection->commit();
        } catch (Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($created && $this->uploads->fileExists($destination)) {
                $this->uploads->delete($destination);
            }
            throw $error;
        }

        $warning = false;
        try {
            $this->cdn->delete($source);
        } catch (Throwable $error) {
            $warning = true;
            $this->report(
                $report,
                sprintf(
                    'WARNING upload %s migrated but public cleanup failed: %s',
                    $idHex,
                    $error->getMessage(),
                )
            );
        }

        $this->report($report, sprintf('MIGRATED upload %s', $idHex));
        return $warning;
    }

    private function copyVerified(
        \League\Flysystem\FilesystemOperator $destinationStorage,
        string $destination,
        string $contents,
        bool $dryRun,
    ): void {
        $sourceHash = hash('sha256', $contents);
        if ($dryRun) {
            return;
        }

        if (!$destinationStorage->fileExists($destination)) {
            $destinationStorage->write($destination, $contents);
        }

        $copied = $destinationStorage->read($destination);
        if (
            strlen($copied) !== strlen($contents)
            || !hash_equals($sourceHash, hash('sha256', $copied))
        ) {
            throw new \RuntimeException('private copy checksum verification failed');
        }
    }

    /** @param null|callable(string):void $report */
    private function report(?callable $report, string $message): void
    {
        if ($report !== null) {
            $report($message);
        }
    }
}
