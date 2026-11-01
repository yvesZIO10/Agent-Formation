<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\PasswordRecoveryRateLimiter;

/**
 * US-104: the limits of login, password recovery and password reset, with
 * the real counters in a database.
 */
final class AuthenticationRateLimitingTest extends TestCase
{
    private Connection $connection;

    /** @var list<array{string, array<string, mixed>}> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );
    }

    public function testFiveLoginAttemptsPerAccountAndAddressThenBlocked(): void
    {
        $limiter = $this->login();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertSame(0, $limiter->consumeLogin('user@example.test', '203.0.113.9'), 'attempt ' . $attempt);
        }

        $retryAfter = $limiter->consumeLogin('user@example.test', '203.0.113.9');

        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(300, $retryAfter);
    }

    public function testBlockedPairDoesNotBlockAnotherAccountOrAnotherAddress(): void
    {
        $limiter = $this->login();
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $limiter->consumeLogin('user@example.test', '203.0.113.9');
        }

        self::assertSame(0, $limiter->consumeLogin('other@example.test', '203.0.113.9'));
        self::assertSame(0, $limiter->consumeLogin('user@example.test', '198.51.100.7'));
    }

    public function testAccountIsCountedWhateverItsSpelling(): void
    {
        $limiter = $this->login();
        foreach (['user@example.test', 'USER@example.test', '  User@Example.Test ', 'user@example.test', 'user@EXAMPLE.test'] as $email) {
            self::assertSame(0, $limiter->consumeLogin($email, '203.0.113.9'));
        }

        self::assertGreaterThan(0, $limiter->consumeLogin('User@example.test', '203.0.113.9'));
    }

    public function testAccountAttackedFromManyAddressesIsBlockedAfterThirtyAttempts(): void
    {
        $limiter = $this->login();

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            self::assertSame(0, $limiter->consumeLogin('user@example.test', '203.0.113.' . $attempt));
        }

        $retryAfter = $limiter->consumeLogin('user@example.test', '203.0.113.200');

        // The wait ends with the hourly window, wherever the clock is in it.
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(3600, $retryAfter);
    }

    public function testAddressTryingManyAccountsIsBlockedAfterFiftyAttempts(): void
    {
        $limiter = $this->login();

        for ($attempt = 1; $attempt <= 50; $attempt++) {
            self::assertSame(0, $limiter->consumeLogin('user' . $attempt . '@example.test', '203.0.113.9'));
        }

        self::assertGreaterThan(0, $limiter->consumeLogin('someone-else@example.test', '203.0.113.9'));
    }

    public function testUnknownAddressesShareOneCounter(): void
    {
        $limiter = $this->login();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $limiter->consumeLogin('user@example.test', $attempt % 2 === 0 ? '' : '   ');
        }

        self::assertGreaterThan(0, $limiter->consumeLogin('user@example.test', ''));
    }

    public function testBlockedLoginIsLoggedWithoutTheAccountOrTheAddress(): void
    {
        $limiter = $this->login();
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $limiter->consumeLogin('user@example.test', '203.0.113.9');
        }

        self::assertCount(1, $this->warnings);
        [$message, $context] = $this->warnings[0];
        self::assertSame('Authentication rate limit enforced.', $message);
        self::assertSame('password_login', $context['operation']);
        self::assertStringNotContainsString('user@example.test', json_encode($this->warnings, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('203.0.113.9', json_encode($this->warnings, JSON_THROW_ON_ERROR));
    }

    public function testNoAccountOrAddressIsStoredInClear(): void
    {
        $this->login()->consumeLogin('user@example.test', '203.0.113.9');

        $stored = json_encode($this->connection->fetchAllAssociative('SELECT * FROM security_rate_limit'), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('user@example.test', $stored);
        self::assertStringNotContainsString('203.0.113.9', $stored);
    }

    public function testThreeRecoveryRequestsPerAccountThenBlocked(): void
    {
        $limiter = $this->recovery();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            self::assertSame(0, $limiter->consumeRequest('user@example.test', '203.0.113.' . $attempt));
        }

        self::assertGreaterThan(0, $limiter->consumeRequest(' USER@example.test ', '203.0.113.50'));
        self::assertSame(0, $limiter->consumeRequest('other@example.test', '203.0.113.50'));
        self::assertSame('recovery_request', $this->warnings[0][1]['operation']);
    }

    public function testAddressAskingRecoveryForManyAccountsIsBlockedAfterTwenty(): void
    {
        $limiter = $this->recovery();

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            self::assertSame(0, $limiter->consumeRequest('user' . $attempt . '@example.test', '203.0.113.9'));
        }

        self::assertGreaterThan(0, $limiter->consumeRequest('someone-else@example.test', '203.0.113.9'));
    }

    public function testFiveResetAttemptsPerAccountThenBlocked(): void
    {
        $limiter = $this->recovery();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertSame(0, $limiter->consumeReset('user-id-1', '203.0.113.' . $attempt));
        }

        $retryAfter = $limiter->consumeReset('user-id-1', '203.0.113.60');

        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(900, $retryAfter);
        self::assertSame(0, $limiter->consumeReset('user-id-2', '203.0.113.60'));
        self::assertSame('password_reset', $this->warnings[0][1]['operation']);
    }

    public function testLoginAndRecoveryDoNotShareTheirCounters(): void
    {
        $login = $this->login();
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $login->consumeLogin('user@example.test', '203.0.113.9');
        }

        self::assertSame(0, $this->recovery()->consumeRequest('user@example.test', '203.0.113.9'));
    }

    private function login(): AuthenticationRateLimiter
    {
        return new AuthenticationRateLimiter($this->limiter(), $this->logger());
    }

    private function recovery(): PasswordRecoveryRateLimiter
    {
        return new PasswordRecoveryRateLimiter($this->limiter(), $this->logger());
    }

    private function limiter(): PersistentRateLimiter
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return new PersistentRateLimiter($entityManager, 'test-hmac-key');
    }

    private function logger(): AbstractLogger
    {
        return new class ($this->warnings) extends AbstractLogger {
            /** @param list<array{string, array<string, mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
    }
}
