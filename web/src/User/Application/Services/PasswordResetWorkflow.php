<?php

declare(strict_types=1);

namespace User\Application\Services;

use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ResetPasswordCommand;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\Exceptions\UserNotFoundException;

/**
 * Applies throttling, password mutation and audit as one reset workflow.
 */
final class PasswordResetWorkflow
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PasswordRecoveryRateLimiter $rateLimiter,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function reset(
        string $userId,
        string $recoveryToken,
        string $newPassword,
        string $clientIp,
    ): PasswordResetResult {
        $retryAfter = $this->rateLimiter->consumeReset($userId, $clientIp);
        if ($retryAfter > 0) {
            $this->record($userId, 'throttled', 'rate_limited');

            return new PasswordResetResult(
                PasswordResetResult::THROTTLED,
                $retryAfter,
            );
        }

        try {
            $this->dispatcher->dispatch(new ResetPasswordCommand(
                id: $userId,
                recoveryToken: $recoveryToken,
                newPassword: $newPassword,
            ));
        } catch (UserNotFoundException | InvalidTokenException) {
            $this->record($userId, 'failed', 'invalid_recovery');

            return new PasswordResetResult(PasswordResetResult::INVALID);
        }

        $this->record($userId, 'success', 'password_changed');

        return new PasswordResetResult(PasswordResetResult::SUCCESS);
    }

    public function recordRejected(string $userId, string $reason): void
    {
        $this->record($userId, 'failed', $reason);
    }

    private function record(
        string $userId,
        string $outcome,
        string $reason,
    ): void {
        $this->audit?->recordBestEffort(
            'auth.password_reset',
            $outcome,
            'anonymous',
            null,
            'account',
            $userId,
            metadata: ['reason' => $reason],
        );
    }
}
