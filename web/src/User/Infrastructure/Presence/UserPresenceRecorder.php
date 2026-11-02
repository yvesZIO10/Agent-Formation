<?php

declare(strict_types=1);

namespace User\Infrastructure\Presence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Records online presence without dirtying the versioned user aggregate.
 *
 * Authenticated pages commonly issue several parallel API requests. Updating
 * last_seen_at through Doctrine's unit of work would make those read requests
 * compete for UserEntity's optimistic lock. Presence is instead persisted as
 * a monotonic, throttled database update that never changes lock_version.
 */
final class UserPresenceRecorder
{
    private const WRITE_INTERVAL_SECONDS = 60;

    public function __construct(
        private ?Connection $connection = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function record(
        UserEntity $user,
        ?DateTimeImmutable $now = null,
    ): void {
        if ($this->connection === null) {
            return;
        }

        $now ??= new DateTimeImmutable();
        $refreshBefore = $now->modify(
            sprintf('-%d seconds', self::WRITE_INTERVAL_SECONDS),
        );
        // The user was just read: seen within the interval, no statement at all (the
        // WHERE clause alone still sent an UPDATE on every request, 27/09).
        $seen = $user->getLastSeenAt();
        if ($seen !== null && $seen >= $refreshBefore) {
            return;
        }

        try {
            $platform = $this->connection->getDatabasePlatform();
            $table = $platform->quoteIdentifier('user');
            $lastSeen = $platform->quoteIdentifier('last_seen_at');
            $userId = $platform->quoteIdentifier('id');

            $this->connection->executeStatement(
                sprintf(
                    'UPDATE %s SET %s = :seen_at WHERE %s = :user_id'
                    . ' AND (%s IS NULL OR %s < :refresh_before)',
                    $table,
                    $lastSeen,
                    $userId,
                    $lastSeen,
                    $lastSeen,
                ),
                [
                    'seen_at' => $now->format('Y-m-d H:i:s'),
                    'user_id' => $user->getId()->getValue()->getBytes(),
                    'refresh_before' => $refreshBefore->format(
                        'Y-m-d H:i:s',
                    ),
                ],
                [
                    'seen_at' => ParameterType::STRING,
                    'user_id' => ParameterType::BINARY,
                    'refresh_before' => ParameterType::STRING,
                ],
            );
        } catch (Throwable $exception) {
            // Presence is observational and must never turn a valid request
            // into a server error. The failure remains visible operationally.
            $this->logger?->warning('User presence update failed', [
                'exception' => $exception,
            ]);
        }
    }
}
