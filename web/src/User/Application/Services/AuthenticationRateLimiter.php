<?php

declare(strict_types=1);

namespace User\Application\Services;

use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;

class AuthenticationRateLimiter
{
    public function __construct(
        private PersistentRateLimiter $limiter,
        private LoggerInterface $logger,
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
                30,
                3_600,
            ),
            $this->limiter->consume(
                'auth.login.ip.quarter_hour',
                $clientIp,
                50,
                900,
            ),
        ];

        $retryAfter = 0;
        foreach ($decisions as $decision) {
            if (!$decision->allowed) {
                $retryAfter = max($retryAfter, $decision->retryAfter);
            }
        }

        if ($retryAfter > 0) {
            $this->logger->warning('Authentication rate limit enforced.', [
                'operation' => 'password_login',
                'retry_after_seconds' => $retryAfter,
            ]);
        }

        return $retryAfter;
    }
}
