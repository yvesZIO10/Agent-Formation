<?php

declare(strict_types=1);

namespace Presentation\Security;

use DateTimeImmutable;
use DateTimeZone;
use Presentation\Cookies\PasswordRecoveryCookie;
use Presentation\Cookies\PasswordRecoveryCookieManager;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\RecoveryToken;

/**
 * Validates a legacy bearer link and exchanges it for a scoped browser cookie.
 */
final class PasswordRecoveryExchange
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PasswordRecoveryCookieManager $cookies,
    ) {
    }

    public function exchange(string $userId, string $rawToken): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $rawToken) !== 1) {
            return null;
        }

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch(new ReadUserCommand($userId));
            $user->validateRecoveryToken(new RecoveryToken($rawToken));
        } catch (UserNotFoundException | InvalidTokenException) {
            return null;
        }

        return $this->cookies->issue(
            $userId,
            $rawToken,
            $this->exchangeExpiration($user),
        );
    }

    private function exchangeExpiration(UserEntity $user): DateTimeImmutable
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $maximum = $now->modify(
            '+' . PasswordRecoveryCookie::TTL_SECONDS . ' seconds'
        );
        $tokenExpiration = $user->getRecoveryTokenExpiresAt();

        return $tokenExpiration !== null && $tokenExpiration < $maximum
            ? $tokenExpiration
            : $maximum;
    }
}
