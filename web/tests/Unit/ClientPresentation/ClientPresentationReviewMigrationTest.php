<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version43900;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ClientPresentationReviewMigrationTest extends TestCase
{
    public function testSqliteUpgradeHashesTokensAndRedactsLegacyAudit(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version43900.php';

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE client_presentation_recipient ('
            . 'id BLOB NOT NULL PRIMARY KEY, token VARCHAR(96) NOT NULL)'
        );
        $connection->executeStatement(
            'CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN '
            . 'ON client_presentation_recipient (token)'
        );
        $connection->executeStatement(
            'CREATE TABLE client_presentation ('
            . 'id BLOB NOT NULL PRIMARY KEY, metadata CLOB DEFAULT NULL)'
        );

        $recipientToken = 'legacy-raw-recipient-token';
        $connection->insert('client_presentation_recipient', [
            'id' => random_bytes(16),
            'token' => $recipientToken,
        ]);
        $connection->insert('client_presentation', [
            'id' => random_bytes(16),
            'metadata' => json_encode([
                'review' => [
                    'status' => 'approved',
                    'actor_name' => 'Client A',
                    'actor_email' => 'client@example.test',
                    'recipient_token' => 'legacy-secret',
                    'message' => 'Sensitive message',
                    'changed_at' => '2026-07-14T10:00:00+00:00',
                    'history' => [],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $migration = new Version43900($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes()
            );
        }

        $columns = $connection->createSchemaManager()->listTableColumns(
            'client_presentation_recipient'
        );
        self::assertArrayHasKey('review_approved_token_digest', $columns);
        self::assertArrayHasKey('review_changes_token_digest', $columns);
        self::assertArrayHasKey('review_token_expires_at', $columns);
        self::assertArrayHasKey('review_token_consumed_at', $columns);
        self::assertArrayHasKey('review_version', $columns);
        self::assertSame(
            hash('sha256', $recipientToken),
            $connection->fetchOne('SELECT token FROM client_presentation_recipient')
        );

        $metadata = json_decode(
            (string) $connection->fetchOne('SELECT metadata FROM client_presentation'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $review = $metadata['review'];
        self::assertSame('legacy_recipient', $review['actor_type']);
        self::assertSame('legacy-redacted', $review['actor_ref']);
        self::assertTrue($review['has_message']);
        self::assertArrayNotHasKey('actor_name', $review);
        self::assertArrayNotHasKey('actor_email', $review);
        self::assertArrayNotHasKey('recipient_token', $review);
        self::assertArrayNotHasKey('message', $review);
    }
}
