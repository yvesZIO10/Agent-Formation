<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use User\Infrastructure\Privacy\PrivacyDataExporter;

/**
 * US-029: the privacy export statement is assembled from internal
 * identifiers only, quoted by the platform, with every value bound.
 */
final class PrivacyDataExporterSqlTest extends TestCase
{
    private const IDENTIFIER = '/\A[a-z][a-z0-9_]*\z/';

    private Connection $connection;
    private PrivacyDataExporter $exporter;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $this->exporter = new PrivacyDataExporter($manager);
    }

    public function testEveryExportedTableAndColumnIsAnInternalPlainIdentifier(): void
    {
        $categories = (new ReflectionClass(PrivacyDataExporter::class))->getConstant('CATEGORIES');

        self::assertIsArray($categories);
        self::assertNotEmpty($categories);
        foreach ($categories as $name => $definition) {
            self::assertMatchesRegularExpression(self::IDENTIFIER, $definition['table'], (string) $name);
            self::assertNotEmpty($definition['columns'], (string) $name);
            foreach ($definition['columns'] as $column) {
                self::assertMatchesRegularExpression(self::IDENTIFIER, $column, (string) $name);
            }
            self::assertMatchesRegularExpression(self::IDENTIFIER, $definition['scope'], (string) $name);
        }
    }

    public function testStatementQuotesEveryIdentifierThroughThePlatform(): void
    {
        $method = new ReflectionMethod(PrivacyDataExporter::class, 'selectSql');
        $method->setAccessible(true);

        $sql = $method->invoke(
            $this->exporter,
            'user',
            ['id', 'email', 'weird"name'],
            'id = ?',
            'id',
        );

        self::assertSame(
            'SELECT "id", "email", "weird""name" FROM "user" WHERE id = ? ORDER BY "id"',
            $sql,
            'a hostile identifier is neutralised by quoting, never interpolated raw',
        );
    }

    public function testSpecialValuesAreDataNeverSql(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE "user" (id BLOB PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT)',
        );
        $userId = random_bytes(16);
        $hostile = "x'; DROP TABLE \"user\"; --";
        $this->connection->insert('user', [
            'id' => $userId,
            'email' => 'subject@example.test',
            'first_name' => $hostile,
            'last_name' => 'O\'Neil "quoted" \\ 🙂',
        ], ['id' => ParameterType::BINARY]);
        $this->connection->insert('user', [
            'id' => random_bytes(16),
            'email' => 'other@example.test',
            'first_name' => 'Other',
            'last_name' => 'Person',
        ], ['id' => ParameterType::BINARY]);

        $method = new ReflectionMethod(PrivacyDataExporter::class, 'rows');
        $method->setAccessible(true);
        $rows = iterator_to_array($method->invoke(
            $this->exporter,
            ['table' => 'user', 'columns' => ['id', 'email', 'first_name', 'last_name'], 'scope' => 'subject'],
            $userId,
        ), false);

        self::assertCount(1, $rows, 'only the subject row is exported');
        self::assertSame('subject@example.test', $rows[0]['email']);
        self::assertSame($hostile, $rows[0]['first_name']);
        self::assertSame('O\'Neil "quoted" \\ 🙂', $rows[0]['last_name']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "user"'), 'table intact');
    }

    public function testUnknownScopeIsRefusedInsteadOfImprovisingAWhereClause(): void
    {
        $this->connection->executeStatement('CREATE TABLE "user" (id BLOB PRIMARY KEY, email TEXT)');
        $method = new ReflectionMethod(PrivacyDataExporter::class, 'rows');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid export scope.');

        $method->invoke(
            $this->exporter,
            ['table' => 'user', 'columns' => ['id', 'email'], 'scope' => 'everything'],
            random_bytes(16),
        );
    }
}
