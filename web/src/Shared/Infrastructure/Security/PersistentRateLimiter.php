<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Security;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;

/**
 * Database-backed fixed-window limiter.
 *
 * The increment is performed by a database upsert so concurrent requests
 * cannot bypass a limit through a read/modify/write race. Identifiers are
 * stored only as keyed digests; neither email addresses nor IPs enter the
 * audit table.
 */
final class PersistentRateLimiter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Inject('config.security.rate_limit_hmac_key')]
        private string $hmacKey,
    ) {
        if ($this->hmacKey === '') {
            throw new InvalidArgumentException(
                'The rate-limit HMAC key must not be empty.'
            );
        }
    }

    public function consume(
        string $scope,
        string $identifier,
        int $limit,
        int $windowSeconds,
        ?DateTimeImmutable $now = null,
    ): RateLimitDecision {
        if ($scope === '' || $identifier === '' || $limit < 1 || $windowSeconds < 1) {
            throw new InvalidArgumentException('Invalid rate-limit policy.');
        }

        $now ??= new DateTimeImmutable();
        $timestamp = $now->getTimestamp();
        $windowStart = intdiv($timestamp, $windowSeconds) * $windowSeconds;
        $expiresAt = $windowStart + $windowSeconds;
        $keyHash = hash_hmac(
            'sha256',
            $scope . "\0" . $identifier . "\0" . $windowStart,
            $this->hmacKey
        );

        $connection = $this->entityManager->getConnection();
        $parameters = [
            'key_hash' => $keyHash,
            'window_expires_at' => $expiresAt,
        ];

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement(
                'INSERT INTO security_rate_limit '
                . '(key_hash, attempts, window_expires_at) '
                . 'VALUES (:key_hash, 1, :window_expires_at) '
                . 'ON CONFLICT(key_hash) DO UPDATE SET '
                . 'attempts = security_rate_limit.attempts + 1',
                $parameters
            );
        } else {
            $connection->executeStatement(
                'INSERT INTO security_rate_limit '
                . '(key_hash, attempts, window_expires_at) '
                . 'VALUES (:key_hash, 1, :window_expires_at) '
                . 'ON DUPLICATE KEY UPDATE attempts = attempts + 1',
                $parameters
            );
        }

        $attempts = (int) $connection->fetchOne(
            'SELECT attempts FROM security_rate_limit WHERE key_hash = :key_hash',
            ['key_hash' => $keyHash]
        );

        return new RateLimitDecision(
            allowed: $attempts <= $limit,
            retryAfter: $attempts <= $limit
                ? 0
                : max(1, $expiresAt - $timestamp),
            attempts: $attempts,
        );
    }

    /**
     * Whether the limit is already used up in the current window, without
     * counting an attempt: a guard that counts only failures checks this
     * before trusting a correct answer.
     */
    public function isExhausted(
        string $scope,
        string $identifier,
        int $limit,
        int $windowSeconds,
        ?DateTimeImmutable $now = null,
    ): bool {
        $windowStart = intdiv(($now ?? new DateTimeImmutable())->getTimestamp(), $windowSeconds) * $windowSeconds;
        $attempts = (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT attempts FROM security_rate_limit WHERE key_hash = :key_hash',
            ['key_hash' => hash_hmac('sha256', $scope . "\0" . $identifier . "\0" . $windowStart, $this->hmacKey)]
        );

        return $attempts >= $limit;
    }

    public function prune(?DateTimeImmutable $now = null): int
    {
        return $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM security_rate_limit WHERE window_expires_at < :now',
            ['now' => ($now ?? new DateTimeImmutable())->getTimestamp()]
        );
    }
}
