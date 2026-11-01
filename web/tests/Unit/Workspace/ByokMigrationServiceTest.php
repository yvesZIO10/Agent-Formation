<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\MigrateByokSecretsCommand;
use Ramsey\Uuid\Uuid;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokMigrationMode;
use Workspace\Infrastructure\Security\ByokMigrationService;
use Workspace\Infrastructure\Security\ByokSecretCipher;

final class ByokMigrationServiceTest extends TestCase
{
    private Connection $connection;
    private InMemoryKeyEncryptionKeyProvider $keys;
    private ByokSecretCipher $cipher;
    private ByokMigrationService $migration;
    private string $workspaceBytes;
    private string $workspaceId;

    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped('ext-sodium is required for KEY-401 tests.');
        }

        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->connection->executeStatement(<<<'SQL'
CREATE TABLE workspace (
    id BLOB NOT NULL PRIMARY KEY,
    openai_api_key VARCHAR(255) DEFAULT NULL,
    openai_api_key_ciphertext CLOB DEFAULT NULL,
    openai_api_key_nonce VARCHAR(255) DEFAULT NULL,
    openai_api_key_wrapped_dek CLOB DEFAULT NULL,
    openai_api_key_wrapped_dek_nonce VARCHAR(255) DEFAULT NULL,
    openai_api_key_version INTEGER DEFAULT NULL,
    openai_api_key_fingerprint VARCHAR(64) DEFAULT NULL,
    anthropic_api_key VARCHAR(255) DEFAULT NULL,
    anthropic_api_key_ciphertext CLOB DEFAULT NULL,
    anthropic_api_key_nonce VARCHAR(255) DEFAULT NULL,
    anthropic_api_key_wrapped_dek CLOB DEFAULT NULL,
    anthropic_api_key_wrapped_dek_nonce VARCHAR(255) DEFAULT NULL,
    anthropic_api_key_version INTEGER DEFAULT NULL,
    anthropic_api_key_fingerprint VARCHAR(64) DEFAULT NULL
)
SQL);

        $uuid = Uuid::uuid7();
        $this->workspaceBytes = $uuid->getBytes();
        $this->workspaceId = $uuid->toString();
        $this->connection->insert('workspace', [
            'id' => $this->workspaceBytes,
            'openai_api_key' => 'legacy-openai-test-value',
            'anthropic_api_key' => 'legacy-anthropic-test-value',
        ]);

        $this->keys = InMemoryKeyEncryptionKeyProvider::oneVersion();
        $this->cipher = new ByokSecretCipher($this->keys);
        $this->migration = new ByokMigrationService($this->cipher);
    }

    public function testDryRunMigrateVerifyAndIdempotence(): void
    {
        $dryRun = $this->migration->run(
            $this->connection,
            ByokMigrationMode::DryRun,
            10,
            1,
        );
        self::assertSame(2, $dryRun->candidates);
        self::assertSame(0, $dryRun->migrated);
        self::assertSame(
            'legacy-openai-test-value',
            $this->value('openai_api_key'),
        );

        $migrated = $this->migration->run(
            $this->connection,
            ByokMigrationMode::Migrate,
            10,
            1,
        );
        self::assertSame(2, $migrated->migrated);
        self::assertSame(0, $migrated->failed);
        self::assertNull($this->value('openai_api_key'));
        self::assertNull($this->value('anthropic_api_key'));
        self::assertStringNotContainsString(
            'legacy-openai-test-value',
            (string) $this->value('openai_api_key_ciphertext'),
        );

        $secondRun = $this->migration->run(
            $this->connection,
            ByokMigrationMode::Migrate,
            10,
            1,
        );
        self::assertSame(0, $secondRun->candidates);
        self::assertSame(0, $secondRun->migrated);

        $verified = $this->migration->run(
            $this->connection,
            ByokMigrationMode::Verify,
            10,
            1,
        );
        self::assertSame(2, $verified->verified);
        self::assertSame(0, $verified->plaintextRemaining);
        self::assertTrue($verified->isSuccessful(ByokMigrationMode::Verify));
    }

    public function testRekeyRotatesEnvelopeAndKeepsSecretReadable(): void
    {
        $this->migration->run(
            $this->connection,
            ByokMigrationMode::Migrate,
            10,
            1,
        );
        $this->keys->addVersion(2, random_bytes(32));
        $this->keys->useVersion(2);

        $report = $this->migration->run(
            $this->connection,
            ByokMigrationMode::Rekey,
            10,
            1,
        );

        self::assertSame(2, $report->rekeyed);
        self::assertSame(2, (int) $this->value('openai_api_key_version'));
        self::assertSame(
            'legacy-openai-test-value',
            $this->cipher->decrypt(
                $this->workspaceId,
                ByokProvider::OpenAI,
                $this->envelope('openai'),
            ),
        );
    }

    public function testVerifyDetectsTamperAndPlaintextResidue(): void
    {
        $this->migration->run(
            $this->connection,
            ByokMigrationMode::Migrate,
            10,
            1,
        );
        $this->connection->update('workspace', [
            'openai_api_key' => 'unexpected-residue',
            'anthropic_api_key_ciphertext' => base64_encode(random_bytes(32)),
        ], ['id' => $this->workspaceBytes]);

        $report = $this->migration->run(
            $this->connection,
            ByokMigrationMode::Verify,
            10,
            1,
        );

        self::assertSame(1, $report->plaintextRemaining);
        self::assertSame(1, $report->failed);
        self::assertFalse($report->isSuccessful(ByokMigrationMode::Verify));
    }

    public function testRunIsHardBoundedAndReportsRemainingRecords(): void
    {
        $second = Uuid::uuid7()->getBytes();
        $this->connection->insert('workspace', [
            'id' => $second,
            'openai_api_key' => 'second-legacy-test-value',
        ]);

        $report = $this->migration->run(
            $this->connection,
            ByokMigrationMode::DryRun,
            1,
            1,
        );

        self::assertSame(1, $report->batches);
        self::assertSame(1, $report->records);
        self::assertTrue($report->remaining);
    }

    public function testCommandEmitsCountersWithoutSecretMaterial(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $tester = new CommandTester(new MigrateByokSecretsCommand(
            $entityManager,
            $this->migration,
        ));

        $status = $tester->execute([
            '--mode' => 'dry-run',
            '--batch-size' => '10',
            '--max-batches' => '1',
        ]);
        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('candidates=2', $output);
        self::assertStringContainsString('failed=0', $output);
        self::assertStringNotContainsString('legacy-openai-test-value', $output);
        self::assertStringNotContainsString('legacy-anthropic-test-value', $output);
        self::assertStringNotContainsString($this->workspaceId, $output);
    }

    public function testCommandRejectsUnknownModeInput(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $tester = new CommandTester(new MigrateByokSecretsCommand(
            $entityManager,
            $this->migration,
        ));

        self::assertSame(Command::INVALID, $tester->execute([
            '--mode' => 'unknown',
        ]));
        self::assertStringNotContainsString(
            'legacy-openai-test-value',
            $tester->getDisplay(),
        );
    }

    private function value(string $column): mixed
    {
        return $this->connection->fetchOne(
            'SELECT ' . $column . ' FROM workspace WHERE id = ?',
            [$this->workspaceBytes],
        );
    }

    private function envelope(string $prefix): \Workspace\Domain\ValueObjects\ApiKey
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM workspace WHERE id = ?',
            [$this->workspaceBytes],
        );
        self::assertIsArray($row);

        return \Workspace\Domain\ValueObjects\ApiKey::encrypted(
            (string) $row[$prefix . '_api_key_ciphertext'],
            (string) $row[$prefix . '_api_key_nonce'],
            (string) $row[$prefix . '_api_key_wrapped_dek'],
            (string) $row[$prefix . '_api_key_wrapped_dek_nonce'],
            (int) $row[$prefix . '_api_key_version'],
            (string) $row[$prefix . '_api_key_fingerprint'],
        );
    }
}
