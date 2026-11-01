<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Application;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Easy\Container\Container;
use Exception;
use Option\Infrastructure\Security\OptionStorageException;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Infrastructure\OptionModuleBootstrapper;
use Option\Infrastructure\OptionResolver;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use PHPUnit\Framework\TestCase;

final class OptionModuleBootstrapperTest extends TestCase
{
    public function testProductionBootPerformsStrictStorageVerification(): void
    {
        $application = $this->createMock(Application::class);
        $application
            ->expects(self::once())
            ->method('set')
            ->with(OptionRepositoryInterface::class, OptionRepository::class)
            ->willReturnSelf();
        $container = $this->createMock(Container::class);
        $container
            ->expects(self::once())
            ->method('pushResolver')
            ->willReturnSelf();
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->expects(self::once())->method('verifyStorage');

        (new OptionModuleBootstrapper(
            $application,
            $container,
            $resolver,
            'prod',
        ))->bootstrap();
    }

    public function testAdminSettingsWinOverDotenvAndEmptyOnesKeepIt(): void
    {
        $previous = [$_ENV['PINECONE_MIN_SCORE'] ?? null, $_ENV['INTERNAL_KNOWLEDGE_MODELS'] ?? null, $_ENV['PRIVACY_RETENTION_POLICY_VERSION'] ?? null];
        $_ENV['PINECONE_MIN_SCORE'] = '0.2';
        $_ENV['PRIVACY_RETENTION_POLICY_VERSION'] = 'server-v1';
        try {
            $resolver = $this->createMock(OptionResolver::class);
            $resolver->method('resolve')->willReturnCallback(fn (string $id) => match ($id) {
                'option.knowledge.min_score' => 0.45,
                'option.knowledge.internal_models' => ['gpt-5.4', ' claude-sonnet-5 ', ''],
                default => null,
            });

            (new OptionModuleBootstrapper(
                $this->createMock(Application::class),
                $this->createMock(Container::class),
                $resolver,
                'dev',
            ))->bootstrap();

            self::assertSame('0.45', env('PINECONE_MIN_SCORE'));
            self::assertSame('gpt-5.4,claude-sonnet-5', env('INTERNAL_KNOWLEDGE_MODELS'));
            self::assertSame('server-v1', env('PRIVACY_RETENTION_POLICY_VERSION'));
        } finally {
            foreach (['PINECONE_MIN_SCORE', 'INTERNAL_KNOWLEDGE_MODELS', 'PRIVACY_RETENTION_POLICY_VERSION'] as $i => $name) {
                if ($previous[$i] === null) { unset($_ENV[$name]); } else { $_ENV[$name] = $previous[$i]; }
            }
        }
    }

    public function testMissingOptionTableLeavesDotenvAlone(): void
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('resolve')->willThrowException(new \RuntimeException('no such table: option'));

        $previous = $_ENV['PINECONE_MIN_SCORE'] ?? null;
        $_ENV['PINECONE_MIN_SCORE'] = '0.2';
        try {
            (new OptionModuleBootstrapper(
                $this->createMock(Application::class),
                $this->createMock(Container::class),
                $resolver,
                'install',
            ))->bootstrap();

            self::assertSame('0.2', env('PINECONE_MIN_SCORE'));
        } finally {
            if ($previous === null) { unset($_ENV['PINECONE_MIN_SCORE']); } else { $_ENV['PINECONE_MIN_SCORE'] = $previous; }
        }
    }

    public function testProductionBootToleratesANotYetMigratedOptionTable(): void
    {
        $driverException = new class ('Table option does not exist') extends Exception implements DriverExceptionInterface {
            public function getSQLState(): ?string
            {
                return '42S02';
            }
        };
        $resolver = $this->createMock(OptionResolver::class);
        $resolver
            ->expects(self::once())
            ->method('verifyStorage')
            ->willThrowException(new TableNotFoundException($driverException, null));

        (new OptionModuleBootstrapper(
            $this->createStub(Application::class),
            $this->createStub(Container::class),
            $resolver,
            'prod',
        ))->bootstrap();

        // Reaching this point without an exception is the assertion: a fresh
        // database must be able to boot the console that runs the migrations.
        $this->addToAssertionCount(1);
    }

    public function testProductionBootStillFailsOnTamperedStorage(): void
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver
            ->method('verifyStorage')
            ->willThrowException(new OptionStorageException('The option storage record is invalid.'));

        $this->expectException(OptionStorageException::class);

        (new OptionModuleBootstrapper(
            $this->createStub(Application::class),
            $this->createStub(Container::class),
            $resolver,
            'prod',
        ))->bootstrap();
    }
}
