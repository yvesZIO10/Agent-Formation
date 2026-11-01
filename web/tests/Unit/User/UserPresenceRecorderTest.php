<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\Presence\UserPresenceRecorder;

final class UserPresenceRecorderTest extends TestCase
{
    public function testPresenceUpdateDoesNotCompeteForOptimisticLock(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE "user" ('
            . 'id BLOB PRIMARY KEY, '
            . 'last_seen_at DATETIME DEFAULT NULL, '
            . 'lock_version INTEGER NOT NULL)'
        );

        $id = new Id();
        $connection->insert(
            'user',
            [
                'id' => $id->getValue()->getBytes(),
                'last_seen_at' => null,
                'lock_version' => 7,
            ],
            [
                'id' => ParameterType::BINARY,
                'last_seen_at' => ParameterType::NULL,
                'lock_version' => ParameterType::INTEGER,
            ],
        );

        $user = $this->createStub(UserEntity::class);
        $user->method('getId')->willReturn($id);
        $recorder = new UserPresenceRecorder($connection, new NullLogger());

        $recorder->record($user, new DateTimeImmutable('2026-07-15 12:00:00'));
        $recorder->record($user, new DateTimeImmutable('2026-07-15 12:00:30'));

        $row = $connection->fetchAssociative(
            'SELECT last_seen_at, lock_version FROM "user" WHERE id = ?',
            [$id->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('2026-07-15 12:00:00', $row['last_seen_at']);
        self::assertSame(7, (int) $row['lock_version']);

        $recorder->record($user, new DateTimeImmutable('2026-07-15 12:01:01'));

        self::assertSame(
            '2026-07-15 12:01:01',
            $connection->fetchOne(
                'SELECT last_seen_at FROM "user" WHERE id = ?',
                [$id->getValue()->getBytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testAUserSeenWithinTheMinuteSendsNoStatement(): void
    {
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects(self::never())->method('executeStatement');
        $user = $this->createStub(UserEntity::class);
        $user->method('getLastSeenAt')->willReturn(new DateTimeImmutable('2026-07-15 12:00:00'));

        (new UserPresenceRecorder($connection, new NullLogger()))->record($user, new DateTimeImmutable('2026-07-15 12:00:45'));
    }
}
