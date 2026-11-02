<?php

declare(strict_types=1);

namespace User\Application\Services;

use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;

class PasswordRecoveryRateLimiter
{
    public function __construct(
        private PersistentRateLimiter $limiter,
        private LoggerInterface $logger,
    ) {
    }

    public function consumeRequest(string $email, string $ip): int
    {
        $email = strtolower(trim($email));
        $ip = $ip !== '' ? $ip : 'unknown';

        $decisions = [
            $this->limiter->consume('recovery.email.burst', $email, 3, 300),
            $this->limiter->consume('recovery.email.hour', $email, 6, 3600),
            $this->limiter->consume('recovery.ip.hour', $ip, 20, 3600),
        ];

        return $this->retryAfter($decisions, 'recovery_request');
    }

    public function consumeReset(string $userId, string $ip): int
    {
        $ip = $ip !== '' ? $ip : 'unknown';
        $decisions = [
            $this->limiter->consume('recovery.reset.user', $userId, 5, 900),
            $this->limiter->consume('recovery.reset.ip', $ip, 20, 3600),
        ];

        return $this->retryAfter($decisions, 'password_reset');
    }

    /** @param array<\Shared\Infrastructure\Security\RateLimitDecision> $decisions */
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
}
