<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Database;

use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * Copies the data of an Avatawork SQLite database into a freshly migrated
 * MySQL database (US-059). The MySQL schema, built by the migrations, is the
 * reference: rows are copied table by table, for the columns both databases
 * share, inside one transaction. Nothing is written when a difference would
 * lose data.
 */
final class SqliteToMySqlMigrator
{
    public const COPY = 'copy';
    public const EMPTY = 'empty';
    public const BLOCKED = 'blocked';

    /** Filled by the MySQL migrations themselves. */
    private const IGNORED_TABLES = ['migration'];

    /** Seeded by the migrations on both sides: the source content replaces the seed. */
    private const SEEDED_TABLES = ['security_audit_head'];

    public function __construct(
        private Connection $source,
        private Connection $target,
        private TableCopier $copier,
    ) {
    }

    /**
     * @return list<array{table: string, rows: int, columns: list<string>, status: string, reason: string}>
     */
    public function plan(): array
    {
        $targetTables = $this->target->createSchemaManager()->listTableNames();
        $plan = [];

        foreach ($this->source->createSchemaManager()->listTableNames() as $table) {
            if (in_array($table, self::IGNORED_TABLES, true)) {
                continue;
            }

            $plan[] = $this->planTable($table, in_array($table, $targetTables, true));
        }

        return $plan;
    }

    /**
     * @return list<array{table: string, source: int, target: int}>
     */
    public function migrate(): array
    {
        $plan = $this->plan();
        $this->assertNothingIsBlocked($plan);

        $this->target->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $report = $this->target->transactional(fn (): array => $this->copy($plan));
        } finally {
            $this->target->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        return $report;
    }

    /**
     * Rows of the target that reference a missing parent row, per foreign key.
     *
     * @return array<string, int>
     */
    public function orphans(): array
    {
        $orphans = [];

        foreach ($this->target->createSchemaManager()->introspectSchema()->getTables() as $table) {
            foreach ($table->getForeignKeys() as $foreignKey) {
                $count = $this->countOrphans(
                    $table->getName(),
                    $foreignKey->getForeignTableName(),
                    $foreignKey->getUnquotedLocalColumns(),
                    $foreignKey->getUnquotedForeignColumns(),
                );
                if ($count > 0) {
                    $orphans[$table->getName() . '.' . implode('+', $foreignKey->getUnquotedLocalColumns())] = $count;
                }
            }
        }

        return $orphans;
    }

    /**
     * @param list<array{table: string, rows: int, columns: list<string>, status: string, reason: string}> $plan
     * @return list<array{table: string, source: int, target: int}>
     */
    private function copy(array $plan): array
    {
        $report = [];

        foreach ($plan as $entry) {
            if ($entry['status'] !== self::COPY) {
                continue;
            }

            if (in_array($entry['table'], self::SEEDED_TABLES, true)) {
                // Introspected identifier, quoted by the platform.
                $this->target->executeStatement('DELETE FROM ' . $this->target->quoteIdentifier($entry['table']));
            }

            $copied = $this->copier->copy($this->source, $this->target, $entry['table'], $entry['columns']);
            $report[] = ['table' => $entry['table'], 'source' => $entry['rows'], 'target' => $copied];
        }

        foreach ($report as $line) {
            if ($line['source'] !== $line['target']) {
                throw new RuntimeException(sprintf(
                    'Table %s: %d row(s) read, %d written. Nothing was kept.',
                    $line['table'],
                    $line['source'],
                    $line['target'],
                ));
            }
        }

        return $report;
    }

    /**
     * @return array{table: string, rows: int, columns: list<string>, status: string, reason: string}
     */
    private function planTable(string $table, bool $inTarget): array
    {
        $rows = $this->count($this->source, $table);
        $entry = ['table' => $table, 'rows' => $rows, 'columns' => [], 'status' => self::EMPTY, 'reason' => ''];
        if ($rows === 0) {
            return $entry;
        }

        if (!$inTarget) {
            return $this->blocked($entry, 'the table does not exist in MySQL');
        }

        $sourceColumns = $this->columnNames($this->source, $table);
        $targetColumns = $this->columnNames($this->target, $table);
        $entry['columns'] = array_values(array_intersect($sourceColumns, $targetColumns));

        $lost = $this->columnsHoldingValues($table, array_diff($sourceColumns, $targetColumns));
        if ($lost !== []) {
            return $this->blocked($entry, 'columns missing in MySQL hold values: ' . implode(', ', $lost));
        }

        $seeded = in_array($table, self::SEEDED_TABLES, true);
        if (!$seeded && $this->count($this->target, $table) > 0) {
            return $this->blocked($entry, 'the MySQL table is not empty');
        }

        $entry['status'] = self::COPY;

        return $entry;
    }

    /**
     * @param array{table: string, rows: int, columns: list<string>, status: string, reason: string} $entry
     * @return array{table: string, rows: int, columns: list<string>, status: string, reason: string}
     */
    private function blocked(array $entry, string $reason): array
    {
        $entry['status'] = self::BLOCKED;
        $entry['reason'] = $reason;

        return $entry;
    }

    /**
     * @param list<array{table: string, rows: int, columns: list<string>, status: string, reason: string}> $plan
     */
    private function assertNothingIsBlocked(array $plan): void
    {
        $reasons = [];
        foreach ($plan as $entry) {
            if ($entry['status'] === self::BLOCKED) {
                $reasons[] = $entry['table'] . ' (' . $entry['reason'] . ')';
            }
        }

        if ($reasons !== []) {
            throw new RuntimeException('Migration refused: ' . implode('; ', $reasons) . '.');
        }
    }

    /**
     * @param iterable<string> $columns
     * @return list<string>
     */
    private function columnsHoldingValues(string $table, iterable $columns): array
    {
        $holding = [];
        foreach ($columns as $column) {
            // Introspected identifiers, quoted by the platform.
            $values = (int) $this->source->fetchOne(
                'SELECT COUNT(*) FROM ' . $this->source->quoteIdentifier($table)
                . ' WHERE ' . $this->source->quoteIdentifier($column) . ' IS NOT NULL',
            );
            if ($values > 0) {
                $holding[] = $column;
            }
        }

        return $holding;
    }

    /** @return list<string> */
    private function columnNames(Connection $connection, string $table): array
    {
        $names = [];
        foreach ($connection->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
            $names[] = $column->getName();
        }

        return $names;
    }

    private function count(Connection $connection, string $table): int
    {
        // Introspected identifier, quoted by the platform.
        return (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $connection->quoteIdentifier($table));
    }

    /**
     * @param list<string> $localColumns
     * @param list<string> $parentColumns
     */
    private function countOrphans(string $table, string $parent, array $localColumns, array $parentColumns): int
    {
        $quote = $this->target->quoteIdentifier(...);
        $joins = [];
        $filled = [];
        foreach ($localColumns as $index => $column) {
            $joins[] = 'c.' . $quote($column) . ' = p.' . $quote($parentColumns[$index]);
            $filled[] = 'c.' . $quote($column) . ' IS NOT NULL';
        }

        // Introspected identifiers, quoted by the platform.
        return (int) $this->target->fetchOne(
            'SELECT COUNT(*) FROM ' . $quote($table) . ' c LEFT JOIN ' . $quote($parent) . ' p ON '
            . implode(' AND ', $joins) . ' WHERE ' . implode(' AND ', $filled)
            . ' AND p.' . $quote($parentColumns[0]) . ' IS NULL',
        );
    }
}
