<?php

declare(strict_types=1);

namespace User\Application\Services;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Shared\Infrastructure\Security\RateLimitDecision;

class AuthenticationRateLimiter
{
    public const ACCOUNT_LOGINS_PER_HOUR = 30;
    public const REAUTHENTICATIONS_PER_HOUR = 10;
    public const TOTP_FAILURES_PER_HOUR = 10;
    public const SIGNUPS_PER_HOUR_EMAIL = 5;
    public const SIGNUPS_PER_HOUR_IP = 20;
    public const VERIFICATION_EMAILS_PER_HOUR = 3;

    public function __construct(
        private PersistentRateLimiter $limiter,
        private LoggerInterface $logger,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function consumeLogin(string $email, string $clientIp): int
    {
        $email = strtolower(trim($email));
        $clientIp = trim($clientIp) !== '' ? trim($clientIp) : 'unknown';

        $decisions = [
            $this->limiter->consume(
                'auth.login.pair.burst',
                $email . "\0" . $clientIp,
                5,
                300,
            ),
            $this->limiter->consume(
                'auth.login.account.hour',
                $email,
                self::ACCOUNT_LOGINS_PER_HOUR,
                3_600,
            ),
            $this->limiter->consume(
                'auth.login.ip.quarter_hour',
                $clientIp,
                50,
                900,
            ),
        ];

        // The account itself is locked: recorded once per window, never mailed.
        if ($decisions[1]->attempts === self::ACCOUNT_LOGINS_PER_HOUR + 1) {
            $this->recordLockout('auth.login.locked', $email, 'password_login');
        }

        return $this->retryAfter($decisions, 'password_login');
    }

    /**
     * The current-password checks of a signed-in person (new password, new
     * e-mail, 2FA, account deletion): a stolen session cannot use them to
     * guess the password.
     */
    public function consumeReauthentication(string $userId): int
    {
        return $this->retryAfter([
            $this->limiter->consume('auth.reauth.user.hour', $userId, self::REAUTHENTICATIONS_PER_HOUR, 3_600),
        ], 'reauthentication');
    }

    /**
     * Seconds before this account may try a 2FA code again, 0 when it may:
     * past ten wrong codes in the hour, whatever the challenge or the
     * address, even the right code waits.
     */
    public function twoFactorLockedFor(string $userId, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();

        return $this->limiter->isExhausted('auth.totp.user.hour', $userId, self::TOTP_FAILURES_PER_HOUR, 3_600, $now)
            ? 3_600 - $now->getTimestamp() % 3_600
            : 0;
    }

    public function recordTwoFactorFailure(string $userId): void
    {
        $decision = $this->limiter->consume('auth.totp.user.hour', $userId, self::TOTP_FAILURES_PER_HOUR, 3_600);

        if ($decision->attempts === self::TOTP_FAILURES_PER_HOUR) {
            $this->logger->warning('Authentication rate limit enforced.', ['operation' => 'two_factor']);
            $this->recordLockout('auth.totp.locked', $userId, 'two_factor');
        }
    }

    public function consumeSignup(string $email, string $clientIp): int
    {
        $clientIp = trim($clientIp) !== '' ? trim($clientIp) : 'unknown';

        return $this->retryAfter([
            $this->limiter->consume('auth.signup.email.hour', strtolower(trim($email)), self::SIGNUPS_PER_HOUR_EMAIL, 3_600),
            $this->limiter->consume('auth.signup.ip.hour', $clientIp, self::SIGNUPS_PER_HOUR_IP, 3_600),
        ], 'signup');
    }

    /** Per account and per mailbox: a resend button cannot flood an inbox. */
    public function consumeVerificationEmail(string $userId, string $email): int
    {
        $email = strtolower(trim($email));

        return $this->retryAfter([
            $this->limiter->consume('auth.verification.user.hour', $userId, self::VERIFICATION_EMAILS_PER_HOUR, 3_600),
            $this->limiter->consume(
                'auth.verification.email.hour',
                $email !== '' ? $email : 'none',
                self::VERIFICATION_EMAILS_PER_HOUR,
                3_600,
            ),
        ], 'verification_email');
    }

    /** @param list<RateLimitDecision> $decisions */
    private function retryAfter(array $decisions, string $operation): int
    {
        $retryAfter = 0;
        foreach ($decisions as $decision) {
            if (!$decision->allowed) {
                $retryAfter = max($retryAfter, $decision->retryAfter);
            }
        }

        if ($retryAfter > 0) {
            $this->logger->warning('Authentication rate limit enforced.', [
                'operation' => $operation,
                'retry_after_seconds' => $retryAfter,
            ]);
        }

        return $retryAfter;
    }

    private function recordLockout(string $eventType, string $account, string $operation): void
    {
        $this->audit?->recordBestEffort(
            $eventType,
            'throttled',
            'anonymous',
            null,
            'account',
            $account,
            metadata: ['operation' => $operation],
        );
    }
}
