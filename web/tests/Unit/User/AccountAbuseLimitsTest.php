<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\TwoFactorService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/** Limits kept per person or per address, on an in-memory counter. */
final class AccountAbuseLimitsTest extends TestCase
{
    public function testTenPasswordChecksAnHourPerPerson(): void
    {
        $limits = $this->limits();
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(0, $limits->consumeReauthentication('user-1'));
        }

        self::assertGreaterThan(0, $limits->consumeReauthentication('user-1'));
        self::assertSame(0, $limits->consumeReauthentication('user-2'));
    }

    public function testTheTenthWrongCodeLocksTheAccountAndIsRecordedOnce(): void
    {
        $audit = $this->createMock(Connection::class);
        $audit->expects(self::once())->method('transactional');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')
            ->with('Authentication rate limit enforced.', ['operation' => 'two_factor']);
        $limits = new AuthenticationRateLimiter(
            $this->counter(),
            $logger,
            new SecurityAuditTrail($audit, 'unknown', [1 => str_repeat('k', 32)], 1),
        );

        for ($i = 0; $i < 9; $i++) {
            $limits->recordTwoFactorFailure('user-1');
        }
        self::assertSame(0, $limits->twoFactorLockedFor('user-1'));

        $limits->recordTwoFactorFailure('user-1');
        $limits->recordTwoFactorFailure('user-1');

        self::assertGreaterThan(0, $limits->twoFactorLockedFor('user-1'));
        self::assertSame(0, $limits->twoFactorLockedFor('user-2'));
    }

    public function testTheAccountLockOfThePasswordLoginIsRecordedOnce(): void
    {
        $audit = $this->createMock(Connection::class);
        $audit->expects(self::once())->method('transactional');
        $limits = new AuthenticationRateLimiter(
            $this->counter(),
            new NullLogger(),
            new SecurityAuditTrail($audit, 'unknown', [1 => str_repeat('k', 32)], 1),
        );

        // From as many addresses as attempts: only the account counter fills.
        for ($i = 0; $i < AuthenticationRateLimiter::ACCOUNT_LOGINS_PER_HOUR; $i++) {
            self::assertSame(0, $limits->consumeLogin('awa@example.test', '198.51.100.' . $i));
        }

        self::assertGreaterThan(0, $limits->consumeLogin('awa@example.test', '203.0.113.1'));
        self::assertGreaterThan(0, $limits->consumeLogin('awa@example.test', '203.0.113.2'));
    }

    public function testALockedAccountIsRefusedWithoutEvenReadingTheCode(): void
    {
        $user = $this->user();
        $limits = $this->limits();
        for ($i = 0; $i < AuthenticationRateLimiter::TOTP_FAILURES_PER_HOUR; $i++) {
            $limits->recordTwoFactorFailure((string) $user->getId()->getValue());
        }
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getConnection');

        $twoFactor = new TwoFactorService($em, $this->createStub(EncrypterInterface::class), $limits);

        self::assertNull($twoFactor->verifyForLogin($user, '123456'));
        self::assertGreaterThan(0, $twoFactor->lockedFor($user));
    }

    public function testASessionAloneCannotReplaceAnActiveSecret(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturn(1);
        $db->expects(self::never())->method('executeStatement');
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $encrypter = $this->createStub(EncrypterInterface::class);
        $encrypter->method('isAvailable')->willReturn(true);

        $this->expectException(InvalidArgumentException::class);
        (new TwoFactorService($em, $encrypter, $this->limits()))->beginSetup($this->user());
    }

    public function testSignupsAreCappedPerAddressAndPerNetworkAddress(): void
    {
        $perAddress = $this->limits();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(0, $perAddress->consumeSignup('awa@example.test', '198.51.100.' . $i));
        }
        self::assertGreaterThan(0, $perAddress->consumeSignup(' AWA@example.test', '198.51.100.99'));

        $perNetwork = $this->limits();
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(0, $perNetwork->consumeSignup('person' . $i . '@example.test', '203.0.113.5'));
        }
        self::assertGreaterThan(0, $perNetwork->consumeSignup('one-more@example.test', '203.0.113.5'));
    }

    public function testThreeVerificationEmailsAnHourPerAccountAndPerMailbox(): void
    {
        $limits = $this->limits();
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(0, $limits->consumeVerificationEmail('user-1', 'awa@example.test'));
        }

        self::assertGreaterThan(0, $limits->consumeVerificationEmail('user-1', 'other@example.test'));
        self::assertGreaterThan(0, $limits->consumeVerificationEmail('user-2', 'Awa@example.test'));
    }

    private function limits(): AuthenticationRateLimiter
    {
        return new AuthenticationRateLimiter($this->counter(), new NullLogger());
    }

    /** The limiter on a connection that only counts, like security_rate_limit. */
    private function counter(): PersistentRateLimiter
    {
        $attempts = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $parameters) use (&$attempts): int {
                $attempts[$parameters['key_hash']] = ($attempts[$parameters['key_hash']] ?? 0) + 1;

                return 1;
            }
        );
        $connection->method('fetchOne')->willReturnCallback(
            static function (string $sql, array $parameters) use (&$attempts): int|false {
                return $attempts[$parameters['key_hash']] ?? false;
            }
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new PersistentRateLimiter($em, 'test-hmac-key');
    }

    private function user(): UserEntity
    {
        return new UserEntity(
            new Email('limits@example.test'),
            new FirstName('Awa'),
            new LastName('Tester'),
        );
    }
}
