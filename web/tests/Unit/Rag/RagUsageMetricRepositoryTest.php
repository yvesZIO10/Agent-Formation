<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Application;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagUsageMetricRepository;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class RagUsageMetricRepositoryTest extends TestCase
{
    public function testWorkspaceUsageIncludesOnlyItsRecentMetricsInTheRequestedUnit(): void
    {
        $previous = array_intersect_key($_ENV, array_flip(['DB_DRIVER', 'SQLITE_PATH']));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        $em = null;
        try {
            $container = new Container();
            (new DoctrineBootstrapper(new Application($container, true),
                $this->createMock(CacheItemPoolInterface::class), dirname(__DIR__, 3) . '/src',
                sys_get_temp_dir(), true, false))->bootstrap();
            $em = $container->get(EntityManagerInterface::class);
            $db = $em->getConnection();
            $db->executeStatement('CREATE TABLE rag_usage_metric (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, quantity INTEGER NOT NULL, unit VARCHAR(24) NOT NULL, recorded_at DATETIME NOT NULL)');
            $workspace = new Id();
            $otherWorkspace = new Id();
            foreach ([
                [$workspace, 3, 'query', '2026-09-05 12:00:00'],
                [$workspace, 4, 'query', '2026-09-05 12:01:00'],
                [$otherWorkspace, 100, 'query', '2026-09-05 12:00:00'],
                [$workspace, 50, 'query', '2026-08-01 12:00:00'],
                [$workspace, 9, 'ingestion_unit', '2026-09-05 12:00:00'],
            ] as [$rowWorkspace, $quantity, $unit, $recordedAt]) {
                $db->insert('rag_usage_metric', [
                    'id' => (new Id())->getValue(), 'workspace_id' => $rowWorkspace->getValue(),
                    'quantity' => $quantity, 'unit' => $unit, 'recorded_at' => new DateTimeImmutable($recordedAt),
                ], ['id' => UuidBinaryType::NAME, 'workspace_id' => UuidBinaryType::NAME, 'recorded_at' => Types::DATETIME_IMMUTABLE]);
            }
            $repository = new RagUsageMetricRepository($em);
            $since = new DateTimeImmutable('2026-09-01 00:00:00');
            self::assertSame(7, $repository->sumForWorkspace($workspace, $since, 'query'));
            self::assertSame(100, $repository->sumForWorkspace($otherWorkspace, $since, 'query'));
            self::assertSame(9, $repository->sumForWorkspace($workspace, $since, 'ingestion_unit'));
            self::assertSame(0, $repository->sumForWorkspace(new Id(), $since, 'query'));
            self::assertSame(107, $repository->sumAllSince($since, 'query'));
        } finally {
            $em?->close();
            unset($_ENV['DB_DRIVER'], $_ENV['SQLITE_PATH']);
            $_ENV = $previous + $_ENV;
        }
    }
}