<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use User\Domain\Events\PasswordRecoveryCreatedEvent;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\RecoveryToken;
use User\Domain\ValueObjects\Password;
use User\Infrastructure\Listeners\SendPasswordRecoveryEmail;

final class PasswordRecoverySecurityTest extends TestCase
{
    public function testGeneratedTokenIsStoredAsDigestWithShortExpiry(): void
    {
        $user = $this->user();
        $now = new DateTimeImmutable('2026-07-15T12:00:00+00:00');

        $plaintext = $user->generateRecoveryToken($now);

        self::assertNotNull($plaintext->value);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $plaintext->value);
        self::assertNotSame($plaintext->value, $user->getRecoveryToken()->value);
        self::assertSame(
            hash('sha256', $plaintext->value),
            $user->getRecoveryToken()->value
        );
        self::assertSame(
            '2026-07-15T12:30:00+00:00',
            $user->getRecoveryTokenExpiresAt()?->format(DATE_ATOM)
        );
        self::assertTrue($user->validateRecoveryToken(
            $plaintext,
            $now->modify('+29 minutes')
        ));
    }

    public function testExpiredTokenIsRejected(): void
    {
        $user = $this->user();
        $now = new DateTimeImmutable('2026-07-15T12:00:00+00:00');
        $plaintext = $user->generateRecoveryToken($now);

        $this->expectException(InvalidTokenException::class);
        $user->validateRecoveryToken($plaintext, $now->modify('+30 minutes'));
    }

    public function testWrongAndSupersededTokensAreRejected(): void
    {
        $user = $this->user();
        $now = new DateTimeImmutable('2026-07-15T12:00:00+00:00');
        $first = $user->generateRecoveryToken($now);
        $second = $user->generateRecoveryToken($now->modify('+1 minute'));

        try {
            $user->validateRecoveryToken($first, $now->modify('+2 minutes'));
            self::fail('A superseded recovery token was accepted.');
        } catch (InvalidTokenException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidTokenException::class);
        $user->validateRecoveryToken(
            new RecoveryToken(str_repeat('x', 43)),
            $now->modify('+2 minutes')
        );
    }

    public function testPasswordResetConsumesTokenAndRevokesSessions(): void
    {
        $user = $this->user();
        $token = $user->generateRecoveryToken();
        $version = $user->getSessionVersion();

        $user->resetPassword($token, new Password('a-secure-new-password'));

        self::assertSame($version + 1, $user->getSessionVersion());
        self::assertNull($user->getRecoveryToken()->value);
        self::assertNull($user->getRecoveryTokenExpiresAt());

        $this->expectException(InvalidTokenException::class);
        $user->validateRecoveryToken($token);
    }

    public function testRecoveryEmailIgnoresHostHeaderAndUsesCanonicalOrigin(): void
    {
        $user = $this->user();
        $token = new RecoveryToken(str_repeat('a', 43));
        $email = $this->createMock(EmailService::class);
        $email->expects(self::once())
            ->method('sendTemplate')
            ->with(
                'recovery@example.test',
                '@emails/password-reset.twig',
                self::callback(function (array $data) use ($user, $token): bool {
                    self::assertSame(
                        'https://app.avatawork.test/recovery/'
                        . (string) $user->getId()->getValue()
                        . '/' . $token->value,
                        $data['reset_url'] ?? null
                    );
                    self::assertStringNotContainsString(
                        'attacker.test',
                        (string) ($data['reset_url'] ?? '')
                    );

                    return true;
                })
            );

        $_SERVER['HTTP_HOST'] = 'attacker.test';
        try {
            (new SendPasswordRecoveryEmail(
                $email,
                new CanonicalPublicUrl('app.avatawork.test', true)
            ))(new PasswordRecoveryCreatedEvent($user, $token));
        } finally {
            unset($_SERVER['HTTP_HOST']);
        }
    }

    private function user(): UserEntity
    {
        return new UserEntity(
            new Email('recovery@example.test'),
            new FirstName('Recovery'),
            new LastName('Tester')
        );
    }
}
