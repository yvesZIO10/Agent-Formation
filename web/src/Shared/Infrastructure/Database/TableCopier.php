<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BlobType;

/**
 * Copies the rows of one table from a source connection to a target
 * connection, for a given list of columns (US-059). Values are bound with the
 * type of the target column, so binary identifiers stay binary.
 */
final class TableCopier
{
    /** @param list<string> $columns */
    public function copy(Connection $source, Connection $target, string $table, array $columns): int
    {
        if ($columns === []) {
            return 0;
        }

        $types = $this->bindingTypes($target, $table, $columns);
        $insert = $this->insertStatement($target, $table, $columns);
        $copied = 0;

        // Identifiers come from the introspected schemas and are quoted by
        // the platform; no value is ever concatenated into the statements.
        $rows = $source->iterateNumeric($this->selectStatement($source, $table, $columns));
        foreach ($rows as $row) {
            $copied += (int) $target->executeStatement($insert, array_map($this->value(...), $row), $types);
        }

        return $copied;
    }

    /** @param list<string> $columns */
    public function selectStatement(Connection $connection, string $table, array $columns): string
    {
        return 'SELECT ' . $this->quotedList($connection, $columns)
            . ' FROM ' . $connection->quoteIdentifier($table);
    }

    /** @param list<string> $columns */
    public function insertStatement(Connection $connection, string $table, array $columns): string
    {
        return 'INSERT INTO ' . $connection->quoteIdentifier($table)
            . ' (' . $this->quotedList($connection, $columns) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    }

    /**
     * @param list<string> $columns
     * @return list<ParameterType>
     */
    private function bindingTypes(Connection $target, string $table, array $columns): array
    {
        $definitions = [];
        foreach ($target->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
            $definitions[strtolower($column->getName())] = $column->getType();
        }

        $types = [];
        foreach ($columns as $name) {
            $type = $definitions[strtolower($name)] ?? null;
            $types[] = match (true) {
                $type instanceof BlobType => ParameterType::LARGE_OBJECT,
                $type instanceof BinaryType => ParameterType::BINARY,
                default => ParameterType::STRING,
            };
        }

        return $types;
    }

    /** @param list<string> $columns */
    private function quotedList(Connection $connection, array $columns): string
    {
        return implode(', ', array_map($connection->quoteIdentifier(...), $columns));
    }

    private function value(mixed $value): mixed
    {
        if (is_resource($value)) {
            return (string) stream_get_contents($value);
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        return $value;
    }
}
