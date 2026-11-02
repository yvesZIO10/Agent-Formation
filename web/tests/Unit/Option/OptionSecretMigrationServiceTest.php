<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Doctrine\ORM\EntityManagerInterface;
use Option\Application\OptionSecretPolicy;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\Security\OptionPlaintextValueEditor;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionSecretMigrationMode;
use Option\Infrastructure\Security\OptionSecretMigrationService;
use Option\Infrastructure\Security\OptionStorageCodec;
use Option\Infrastructure\Security\OptionStorageException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class OptionSecretMigrationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped(
                'ext-sodium is required for option migration tests.',
            );
        }
    }

    public function testMigrationIsAtomicAndIdempotent(): void
    {
        $codec = $this->codec();
        $option = $this->secretOption('openai', 'legacy-example');
        $repository = $this->repository([$option]);
        $repository->expects(self::exactly(2))->method('flush');
        $service = new OptionSecretMigrationService(
            $repository,
            $codec,
            $this->transactionalEntityManager(2),
        );

        $first = $service->run(
            new OptionSecretMigrationMode('migrate'),
            null,
            50,
        );
        self::assertSame(1, $first->migrated);
        self::assertTrue($codec->isEnvelope($option->getValue()));
        self::assertStringNotContainsString(
            'legacy-example',
            (string) $option->getValue()->value,
        );

        $second = $service->run(
            new OptionSecretMigrationMode('migrate'),
            null,
            50,
        );
        self::assertSame(0, $second->migrated);
        self::assertSame(1, $second->verified);
    }

    public function testVerifyFailsClosedWhenPlaintextRemains(): void
    {
        $option = $this->secretOption('smtp', 'plaintext-example');
        $repository = $this->repository([$option], false);
        $repository->expects(self::never())->method('flush');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('wrapInTransaction');
        $service = new OptionSecretMigrationService(
            $repository,
            $this->codec(),
            $entityManager,
        );

        $report = $service->run(
            new OptionSecretMigrationMode('verify'),
            null,
            50,
        );

        self::assertSame(1, $report->plaintext);
        self::assertSame(1, $report->failed);
        self::assertFalse($report->isSuccessful(
            new OptionSecretMigrationMode('verify'),
        ));
    }

    public function testRekeyKeepsOldReadAndUsesCurrentVersion(): void
    {
        $provider = InMemoryKeyEncryptionKeyProvider::oneVersion();
        $codec = $this->codec($provider);
        $option = $this->secretOption('stripe', 'rotation-example');
        $option->replaceStoredValue(
            $codec->encode($option->getKey(), $option->getValue()),
        );
        self::assertSame(1, $codec->keyVersion($option->getValue()));
        $provider->addVersion(2, random_bytes(32));
        $provider->useVersion(2);

        $repository = $this->repository([$option]);
        $repository->expects(self::once())->method('flush');
        $service = new OptionSecretMigrationService(
            $repository,
            $codec,
            $this->transactionalEntityManager(),
        );
        $report = $service->run(
            new OptionSecretMigrationMode('rekey'),
            null,
            50,
        );

        self::assertSame(1, $report->rekeyed);
        self::assertSame(2, $codec->keyVersion($option->getValue()));
    }

    public function testDeterministicCursorDoesNotProcessLookaheadRecord(): void
    {
        $options = [
            $this->plainOption('beta'),
            $this->plainOption('charlie'),
            $this->plainOption('delta'),
        ];
        $repository = $this->createMock(OptionRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('migrationWindow')
            ->with('alpha', 3)
            ->willReturn($options);
        $repository->expects(self::never())->method('flush');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $service = new OptionSecretMigrationService(
            $repository,
            $this->codec(),
            $entityManager,
        );

        $report = $service->run(
            new OptionSecretMigrationMode('dry-run'),
            'alpha',
            2,
        );

        self::assertSame(2, $report->records);
        self::assertTrue($report->remaining);
        self::assertSame(base64_encode('charlie'), $report->nextCursor);
    }

    public function testTamperAbortsBeforeFlush(): void
    {
        $codec = $this->codec();
        $option = $this->secretOption('openai', 'tamper-example');
        $stored = $codec->encode($option->getKey(), $option->getValue());
        $envelope = json_decode(
            (string) $stored->value,
            true,
            8,
            JSON_THROW_ON_ERROR,
        );
        $envelope['ciphertext'] = base64_encode('invalid');
        $option->replaceStoredValue(new Value(json_encode(
            $envelope,
            JSON_THROW_ON_ERROR,
        )));

        $repository = $this->repository([$option]);
        $repository->expects(self::never())->method('flush');
        $service = new OptionSecretMigrationService(
            $repository,
            $codec,
            $this->transactionalEntityManager(),
        );

        $this->expectException(OptionStorageException::class);
        $service->run(new OptionSecretMigrationMode('rekey'), null, 50);
    }

    /**
     * @param list<OptionEntity> $options
     * @return OptionRepositoryInterface&MockObject
     */
    private function repository(
        array $options,
        bool $locked = true,
    ): OptionRepositoryInterface {
        $repository = $this->createMock(OptionRepositoryInterface::class);
        $method = $locked ? 'lockedMigrationWindow' : 'migrationWindow';
        $repository->method($method)->willReturn($options);

        return $repository;
    }

    /** @return EntityManagerInterface&MockObject */
    private function transactionalEntityManager(int $calls = 1): EntityManagerInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::exactly($calls))
            ->method('wrapInTransaction')
            ->willReturnCallback(static function (callable $operation): mixed {
                return $operation();
            });

        return $entityManager;
    }

    private function secretOption(string $key, string $secret): OptionEntity
    {
        return new OptionEntity(
            new Key($key),
            new Value(json_encode(
                ['api_key' => $secret],
                JSON_THROW_ON_ERROR,
            )),
        );
    }

    private function plainOption(string $key): OptionEntity
    {
        return new OptionEntity(
            new Key($key),
            new Value(json_encode(['enabled' => true], JSON_THROW_ON_ERROR)),
        );
    }

    private function codec(
        ?InMemoryKeyEncryptionKeyProvider $provider = null,
    ): OptionStorageCodec {
        return new OptionStorageCodec(
            new OptionSecretPolicy(),
            new OptionSecretCipher(
                $provider ?? InMemoryKeyEncryptionKeyProvider::oneVersion(),
            ),
            new OptionPlaintextValueEditor(),
            false,
        );
    }
}
