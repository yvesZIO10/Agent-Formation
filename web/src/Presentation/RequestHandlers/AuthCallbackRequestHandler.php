<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\CsrfCookie;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\IpService;
use User\Application\Services\TwoFactorService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Throwable;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;
use User\Infrastructure\SSO\Exceptions\AccountLinkRequiresReauthenticationException;
use Workspace\Application\WorkspaceSsoService;

#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/auth/[*:provider]', method: RequestMethod::GET)]
class AuthCallbackRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        private OAuthTransactionStore $transactions,
        private IpService $ipService,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        private ?SecurityAuditTrail $audit = null,
        private ?TwoFactorService $twoFactor = null,
        private ?WorkspaceSsoService $sso = null,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authenticatedUser = $request->getAttribute(UserEntity::class);
        $query = $request->getQueryParams();
        $state = $query['state'] ?? null;
        $code = $query['code'] ?? null;
        $providerKey = (string) $request->getAttribute('provider');
        if (!is_string($state) || $state === '') {
            $this->recordFailure(null, $providerKey, 'missing_state');
            return new RedirectResponse('/login?error=sso');
        }

        $browserBinding = OAuthTransactionCookie::valueFromRequest(
            $request,
            $state,
        );
        if ($browserBinding === null) {
            $this->recordFailure($state, $providerKey, 'browser_binding');
            return new RedirectResponse('/login?error=sso');
        }

        $cleanupCookie = new OAuthTransactionCookie(
            $state,
            $browserBinding,
            new \DateTimeImmutable('@1'),
            $providerKey,
        );

        try {
            $provider = $this->factory->getIdentityProvider(
                $providerKey
            );
            $transaction = $this->transactions->consume(
                $state,
                $providerKey,
                $browserBinding,
            );
        } catch (Throwable) {
            $this->recordFailure($state, $providerKey, 'transaction_invalid');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if (!is_string($code) || trim($code) === '') {
            $reason = ($query['error'] ?? null) === 'access_denied' ? 'consent_cancelled' : 'missing_code';
            $this->recordFailure($state, $providerKey, $reason);
            $target = $transaction->isAccountLink()
                ? '/app/account?error=sso&reason=' . $reason
                : '/login?error=sso&provider=' . rawurlencode($providerKey) . '&reason=' . $reason;
            return (new RedirectResponse($target))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($transaction->isAccountLink()) {
            if (
                !$authenticatedUser instanceof UserEntity
                || $authenticatedUser->getStatus() !== Status::ACTIVE
                || $transaction->linkUserId === null
                || !$authenticatedUser->getId()->equals($transaction->linkUserId)
                || !$provider->supportsAccountLinking()
            ) {
                $this->recordFailure($state, $providerKey, 'link_denied');
                return (new RedirectResponse('/login?error=sso'))
                    ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
            }
        } elseif ($authenticatedUser instanceof UserEntity) {
            $this->recordFailure($state, $providerKey, 'session_conflict');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        try {
            $ip = $request->getAttribute(ClientIpMiddleware::class);
            $params = [];

            if (is_string($ip) && $ip !== '') {
                $params['ip'] = $ip;
            }

            $ipInfo = is_string($ip) && $ip !== ''
                ? $this->ipService->getIpInfo($ip)
                : null;
            if ($ipInfo && $ipInfo['countryCode']) {
                $params['country_code'] = $ipInfo['countryCode'];
            }

            if ($ipInfo && $ipInfo['cityName']) {
                $params['city_name'] = $ipInfo['cityName'];
            }

            $params['registration_allowed'] = $this->userAccountsEnabled;

            $user = $provider->getUser(
                $code,
                $transaction,
                $params
            );
        } catch (AccountLinkRequiresReauthenticationException) {
            $reason = $transaction->isAccountLink() ? 'account_already_linked' : 'account_link_required';
            $this->recordFailure($state, $providerKey, $reason);
            return (new RedirectResponse(
                '/login?error=sso&provider=' . rawurlencode($providerKey)
                . '&reason=' . $reason,
            ))->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        } catch (InvalidCodeException) {
            $this->recordFailure($state, $providerKey, 'provider_rejected');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        } catch (Throwable $exception) {
            $this->recordFailure($state, $providerKey, 'provider_rejected', $exception);
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($transaction->isAccountLink()) {
            $this->audit?->recordBestEffort(
                'auth.oauth_link',
                'success',
                'user',
                (string) $user->getId()->getValue(),
                'account',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()?->getId()->getValue(),
                ['provider' => $this->safeProvider($providerKey)],
            );
            return (new RedirectResponse('/app/account?linked=' . rawurlencode($providerKey)))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            $this->recordFailure($state, $providerKey, 'inactive');
            return (new RedirectResponse('/login'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        // If user accounts are disabled, only an already-linked administrator
        // can reach this point. FederatedIdentityService refuses new accounts.
        if (!$this->userAccountsEnabled && $user->getRole() !== Role::ADMIN) {
            $this->recordFailure($state, $providerKey, 'accounts_disabled');
            return (new RedirectResponse('/login'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        // Lot 14, PR 14.3: Auto-provision into SSO-configured workspaces matching domain/tenant & run C3 rules.
        if (in_array($providerKey, ['microsoft', 'google'], true)) {
            $this->sso?->applyOnFederatedLogin($user, $providerKey);
        }

        if ($this->twoFactor !== null && $this->twoFactor->isEnabled($user)) {
            $challenge = $this->twoFactor->issueChallenge($user, false, 'oauth');
            $this->audit?->recordBestEffort(
                'auth.login',
                'challenge',
                'user',
                (string) $user->getId()->getValue(),
                'account',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()?->getId()->getValue(),
                [
                    'method' => 'oauth',
                    'provider' => $this->safeProvider($providerKey),
                    'reason' => 'totp_required',
                ],
            );

            return (new RedirectResponse('/login?challenge=' . rawurlencode($challenge)))
                ->withHeader('Cache-Control', 'no-store')
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        $csrfToken = rtrim(strtr(
            base64_encode(random_bytes(32)),
            '+/',
            '-_'
        ), '=');
        $jwt = new UserJwt($user, UserJwt::TTL_SHORT, $csrfToken);
        $tokenString = $jwt->getJwtString();
        $cookie = new UserCookie($tokenString, $jwt->getExpiresAt());
        $csrfCookie = new CsrfCookie($csrfToken, $jwt->getExpiresAt());


        $this->audit?->recordBestEffort(
            'auth.login',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()?->getId()->getValue(),
            [
                'method' => 'oauth',
                'provider' => $this->safeProvider($providerKey),
            ],
        );

        return (new RedirectResponse(
            $user->getRole() === Role::ADMIN ? '/admin' : '/app'
        ))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue())
            ->withAddedHeader('Set-Cookie', $csrfCookie->toHeaderValue())
            ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
    }

    private function recordFailure(
        ?string $state,
        string $provider,
        string $reason,
        ?Throwable $exception = null,
    ): void {
        $this->audit?->recordBestEffort(
            'auth.oauth_callback',
            'failed',
            'anonymous',
            null,
            'oauth_transaction',
            $state,
            metadata: [
                'provider' => $this->safeProvider($provider),
                'reason' => $reason,
                ...($exception === null ? [] : [
                    'exception_class' => get_class($exception),
                    'exception_file' => basename($exception->getFile()),
                    'exception_line' => $exception->getLine(),
                ]),
            ],
        );
    }

    private function safeProvider(string $provider): string
    {
        return preg_match('/\A[a-z0-9_-]{1,32}\z/D', $provider) === 1
            ? $provider
            : 'invalid';
    }
}
