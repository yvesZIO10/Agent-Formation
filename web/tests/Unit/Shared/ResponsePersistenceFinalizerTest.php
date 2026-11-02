<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Laminas\Diactoros\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Shared\Infrastructure\Persistence\ResponsePersistenceFinalizer;

final class ResponsePersistenceFinalizerTest extends TestCase
{
    public function testSuccessIsFlushedBeforeResponseIsReturned(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $flushed = false;
        $entityManager
            ->expects(self::once())
            ->method('flush')
            ->willReturnCallback(static function () use (&$flushed): void {
                $flushed = true;
            });
        $entityManager->expects(self::never())->method('clear');
        $finalizer = new ResponsePersistenceFinalizer(
            $entityManager,
            $this->createMock(LoggerInterface::class),
        );

        $response = $finalizer->finalize(new Response(status: 204));

        self::assertTrue($flushed);
        self::assertSame(204, $response->getStatusCode());
    }

    public function testErrorResponseRollsBackAndNeverFlushes(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::once())->method('rollBack');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::never())->method('flush');
        $entityManager->expects(self::once())->method('clear');
        $finalizer = new ResponsePersistenceFinalizer(
            $entityManager,
            $this->createMock(LoggerInterface::class),
        );

        $response = $finalizer->finalize(new Response(status: 422));

        self::assertSame(422, $response->getStatusCode());
    }

    public function testFlushFailureBecomesGenericErrorAndDiscardsState(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager
            ->expects(self::once())
            ->method('flush')
            ->willThrowException(new RuntimeException('database failure'));
        $entityManager->expects(self::once())->method('clear');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('error');
        $finalizer = new ResponsePersistenceFinalizer(
            $entityManager,
            $logger,
        );

        $response = $finalizer->finalize(new Response(status: 200));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', (string) $response->getBody());
    }

    public function testUnchangedGetDoesNotFlush(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->expects(self::once())->method('computeChangeSets');
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionDeletions')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->expects(self::never())->method('flush');
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn('GET');

        $response = (new ResponsePersistenceFinalizer(
            $entityManager,
            $this->createMock(LoggerInterface::class),
        ))->finalize(new Response(status: 200), $request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testGetWithScheduledWriteIsFlushed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([new \stdClass()]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionDeletions')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->expects(self::once())->method('flush');
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn('HEAD');

        (new ResponsePersistenceFinalizer(
            $entityManager,
            $this->createMock(LoggerInterface::class),
        ))->finalize(new Response(status: 200), $request);
    }
}
