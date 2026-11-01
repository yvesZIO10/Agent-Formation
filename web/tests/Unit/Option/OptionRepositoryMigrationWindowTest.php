<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class OptionRepositoryMigrationWindowTest extends TestCase
{
    public function testCursorWindowIsOrderedAndLockableOnSqlite(): void
    {
        $previous = [
            'DB_DRIVER' => $_ENV['DB_DRIVER'] ?? null,
            'SQLITE_PATH' => $_ENV['SQLITE_PATH'] ?? null,
        ];
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        try {
            $entityManager = $this->entityManager();
            (new SchemaTool($entityManager))->createSchema([
                $entityManager->getClassMetadata(OptionEntity::class),
            ]);
            $repository = new OptionRepository($entityManager);
            foreach (['delta', 'alpha', 'charlie', 'beta'] as $key) {
                $repository->add(new OptionEntity(
                    new Key($key),
                    new Value('{"enabled":true}'),
                ));
            }

            self::assertSame(
                ['alpha', 'beta', 'charlie'],
                $this->keys($repository->migrationWindow(null, 3)),
            );
            self::assertSame(
                ['charlie', 'delta'],
                $this->keys($repository->migrationWindow('beta', 3)),
            );

            $locked = $entityManager->wrapInTransaction(
                static fn (): array => [
                    ...$repository->lockedMigrationWindow('beta', 3),
                ],
            );
            self::assertSame(['charlie', 'delta'], $this->keys($locked));
            $entityManager->close();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key]);
                    continue;
                }
                $_ENV[$key] = $value;
            }
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();

        return $container->get(EntityManagerInterface::class);
    }

    /**
     * @param iterable<OptionEntity> $options
     * @return list<string>
     */
    private function keys(iterable $options): array
    {
        $keys = [];
        foreach ($options as $option) {
            $keys[] = $option->getKey()->value;
        }

        return $keys;
    }
}
