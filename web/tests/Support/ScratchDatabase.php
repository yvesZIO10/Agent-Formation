<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * An empty MySQL database for the tests that build their own tables: SQL is
 * tested on the engine that runs it in production, never on a substitute.
 */
final class ScratchDatabase
{
    public static function connection(): Connection
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => env('DB_HOST'),
            'port' => (int) env('DB_PORT', 3306),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'dbname' => env('DB_NAME') . '_scratch',
            'charset' => 'utf8mb4',
        ]);

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            $connection->executeStatement('DROP TABLE `' . $table . '`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        return $connection;
    }

    /** The audit tables of the migrated schema, empty, with their append-only triggers. */
    public static function withAuditTables(): Connection
    {
        $connection = self::connection();
        $source = '`' . env('DB_NAME') . '`.';
        $connection->executeStatement('CREATE TABLE security_audit_head LIKE ' . $source . 'security_audit_head');
        $connection->executeStatement('CREATE TABLE security_audit_log LIKE ' . $source . 'security_audit_log');
        foreach (['UPDATE', 'DELETE'] as $event) {
            $connection->executeStatement(
                'CREATE TRIGGER security_audit_log_no_' . strtolower($event)
                . ' BEFORE ' . $event . ' ON security_audit_log FOR EACH ROW'
                . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'security audit log is append-only'"
            );
        }
        $connection->executeStatement(
            "INSERT INTO security_audit_head (id, last_hash, updated_at)"
            . " VALUES (1, REPEAT('0', 64), '1970-01-01T00:00:00.000000Z')"
        );

        return $connection;
    }
}
