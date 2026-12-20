<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\Api\Auth\AuthResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Commands\ReadUserCommand;
use User\Application\Services\TwoFactorService;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * Completes a login after a primary factor (password or OAuth) when 2FA TOTP is enabled.
 */
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/two-factor', method: RequestMethod::POST)]
class VerifyTwoFactorRequestHandler extends AuthApi implements RequestHandlerInterface
{
    public const ATTEMPTS_PER_5MIN_CHALLENGE = 5;
    public const ATTEMPTS_PER_5MIN_IP = 20;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private TwoFactorService $twoFactor,
        private PersistentRateLimiter $limiter,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'challenge_token' => 'required|string|max:2048',
            'code' => 'required|string|max:32',
        ]);

        $payload = (object) $request->getParsedBody();
        $challengeToken = trim((string) $payload->challenge_token);
        $code = trim((string) $payload->code);
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';

        $ipDecision = $this->limiter->consume('auth-totp-ip', $clientIp, self::ATTEMPTS_PER_5MIN_IP, 300);
        if (!$ipDecision->allowed) {
            return new JsonResponse(
                ['message' => 'Trop de tentatives. Réessayez dans quelques minutes.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $ipDecision->retryAfter)],
            );
        }

        $claims = $this->twoFactor->verifyChallenge($challengeToken);
        if ($claims === null) {
            return new JsonResponse(
                ['message' => 'Session de vérification expirée. Veuillez vous reconnecter.'],
                StatusCode::UNAUTHORIZED,
                ['Cache-Control' => 'no-store'],
            );
        }

        $jtiDecision = $this->limiter->consume('auth-totp-jti', $claims['jti'], self::ATTEMPTS_PER_5MIN_CHALLENGE, 300);
        if (!$jtiDecision->allowed) {
            return new JsonResponse(
                ['message' => 'Trop de tentatives sur ce code. Veuillez vous reconnecter.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $jtiDecision->retryAfter)],
            );
        }

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch(new ReadUserCommand($claims['user_id']));
        } catch (UserNotFoundException) {
            return new JsonResponse(
                ['message' => 'Code de vérification invalide.'],
                StatusCode::UNAUTHORIZED,
                ['Cache-Control' => 'no-store'],
            );
        }

        if ($user->getSessionVersion() !== $claims['sv'] || $user->getStatus() !== Status::ACTIVE) {
            $this->recordLogin($user, 'denied', 'session_invalid', $claims['primary_method']);

            return new JsonResponse(
                ['message' => 'Session de vérification expirée. Veuillez vous reconnecter.'],
                StatusCode::UNAUTHORIZED,
                ['Cache-Control' => 'no-store'],
            );
        }

        if (!$this->userAccountsEnabled && $user->getRole() !== Role::ADMIN) {
            $this->recordLogin($user, 'denied', 'accounts_disabled', $claims['primary_method']);
            throw new UnauthorizedException();
        }

        $verifiedMethod = $this->twoFactor->verifyForLogin($user, $code);
        // Past ten wrong codes in the hour for this account, whatever the
        // challenge or the address, every code waits for the window to pass.
        $lockedFor = $verifiedMethod === null ? $this->twoFactor->lockedFor($user) : 0;
        if ($lockedFor > 0) {
            $this->recordLogin($user, 'throttled', 'totp_locked', $claims['primary_method']);

            return new JsonResponse(
                ['message' => 'Trop de codes erronés pour ce compte. Réessayez plus tard.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $lockedFor, 'Cache-Control' => 'no-store'],
            );
        }
        if ($verifiedMethod === null) {
            $this->recordLogin($user, 'failed', 'invalid_totp_code', $claims['primary_method']);

            return new JsonResponse(
                ['message' => 'Code de vérification invalide ou expiré.'],
                StatusCode::UNAUTHORIZED,
                ['Cache-Control' => 'no-store'],
            );
        }

        $this->recordLogin($user, 'success', 'authenticated', $verifiedMethod);

        return new AuthResponse($user, $claims['remember']);
    }

    private function recordLogin(UserEntity $user, string $outcome, string $reason, string $method): void
    {
        $this->audit?->recordBestEffort(
            'auth.login',
            $outcome,
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()?->getId()->getValue(),
            [
                'method' => $method,
                'reason' => $reason,
            ],
        );
    }
}
