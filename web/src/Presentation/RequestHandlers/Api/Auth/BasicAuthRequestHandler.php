<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\Api\Auth\AuthResponse;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Application\Commands\BasicAuthCommand;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\PasswordVerificationDecoy;
use User\Application\Services\TwoFactorService;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use Workspace\Application\WorkspaceSsoService;

#[Middleware(CaptchaMiddleware::class)]
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/basic', method: RequestMethod::POST)]
class BasicAuthRequestHandler extends AuthApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private AuthenticationRateLimiter $rateLimiter,
        private PasswordVerificationDecoy $decoy,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        private ?SecurityAuditTrail $audit = null,
        private ?TwoFactorService $twoFactor = null,
        private ?WorkspaceSsoService $sso = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $retryAfter = $this->rateLimiter->consumeLogin(
            (string) $payload->email,
            (string) (
                $request->getAttribute(ClientIpMiddleware::class)
                ?: 'unknown'
            ),
        );
        if ($retryAfter > 0) {
            $this->recordAnonymousLogin(
                (string) $payload->email,
                'throttled',
                'rate_limited',
            );
            return new JsonResponse(
                ['message' => function_exists('__') ? __('Too many requests. Please try again later.') : 'Trop de tentatives. Veuillez réessayer plus tard.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $retryAfter],
            );
        }

        $cmd = new BasicAuthCommand(
            email: $payload->email,
            password: $payload->password
        );

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch($cmd);
        } catch (UserNotFoundException) {
            // Match the expensive password check performed for a known
            // account so response timing does not become an account oracle.
            // The decoy never authenticates anything (US-020).
            $this->decoy->verify((string) $payload->password);
            $this->recordAnonymousLogin(
                (string) $payload->email,
                'failed',
                'invalid_credentials',
            );
            return new EmptyResponse(StatusCode::UNAUTHORIZED);
        } catch (InvalidPasswordException) {
            $this->recordAnonymousLogin(
                (string) $payload->email,
                'failed',
                'invalid_credentials',
            );
            return new EmptyResponse(StatusCode::UNAUTHORIZED);
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            $this->recordUserLogin($user, 'denied', 'inactive');
            return new EmptyResponse(StatusCode::UNAUTHORIZED);
        }

        // Lot 14, PR 14.3: Enforce workspace SSO policy (workspace owners retain break-glass access).
        $ssoBlock = $this->sso?->isPasswordLoginBlocked($user);
        if ($ssoBlock !== null) {
            $this->recordUserLogin($user, 'denied', 'sso_enforced');
            return new JsonResponse(
                ['code' => 'sso_enforced', 'message' => $ssoBlock],
                StatusCode::FORBIDDEN,
            );
        }

        // If user accounts are disabled, only admins can login
        if (!$this->userAccountsEnabled && $user->getRole() !== Role::ADMIN) {
            $this->recordUserLogin($user, 'denied', 'accounts_disabled');
            throw new UnauthorizedException();
        }

        $rememberMe = filter_var($payload->remember ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($this->twoFactor !== null && $this->twoFactor->isEnabled($user)) {
            $challenge = $this->twoFactor->issueChallenge($user, $rememberMe, 'password');
            $this->recordUserLogin($user, 'challenge', 'totp_required');

            return new JsonResponse(
                [
                    'authenticated' => false,
                    'requires_two_factor' => true,
                    'challenge_token' => $challenge,
                ],
                headers: ['Cache-Control' => 'no-store'],
            );
        }

        $this->recordUserLogin($user, 'success', 'authenticated');
        return new AuthResponse($user, $rememberMe);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'email' => 'required|email',
            'password' => 'required|string|max:128'
                . '|regex:/\A[^\x00]*\z/D'
        ]);
    }

    private function recordUserLogin(
        UserEntity $user,
        string $outcome,
        string $reason,
    ): void {
        $this->audit?->recordBestEffort(
            'auth.login',
            $outcome,
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()?->getId()->getValue(),
            [
                'method' => 'password',
                'reason' => $reason,
            ],
        );
    }

    private function recordAnonymousLogin(
        string $email,
        string $outcome,
        string $reason,
    ): void {
        $this->audit?->recordBestEffort(
            'auth.login',
            $outcome,
            'anonymous',
            null,
            'account',
            $email,
            metadata: [
                'method' => 'password',
                'reason' => $reason,
            ],
        );
    }
}
