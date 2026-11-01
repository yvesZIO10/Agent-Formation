<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use DomainException;
use Presentation\Cookies\CsrfCookie;
use Presentation\Cookies\ReferralCookie;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\IpService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Throwable;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftDelegatedConsentException;
use User\Domain\Entities\FederatedIdentityEntity;
use Microsoft\Application\Commands\CompleteEnterpriseOnboardingCommand;
use Microsoft\Application\Onboarding\MicrosoftAdminConsentEvidence;
use Microsoft\Infrastructure\Identity\MicrosoftSsoIdentityProvider;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;
use User\Infrastructure\SSO\Exceptions\AccountLinkRequiresReauthenticationException;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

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
        private ?EnterpriseOnboardingRepositoryInterface $microsoftOnboarding = null,
        private ?Dispatcher $dispatcher = null,
        private ?WorkspaceAccessControl $workspaceAccess = null,
        private ?WorkspaceRepositoryInterface $workspaces = null,
        private ?MicrosoftTenantConnectionRepositoryInterface $microsoftConnections = null,
        private ?MicrosoftWorkspaceIdentityRepositoryInterface $microsoftIdentities = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?MicrosoftApplicationRegistrationPolicy $registrationPolicy = null,
        #[Inject('option.microsoft.graph.is_enabled')]
        private bool $microsoftGraphEnabled = false,
        #[Inject('option.microsoft.sso.client_id')]
        private ?string $microsoftSsoClientId = null,
        #[Inject('option.microsoft.graph.delegated.client_id')]
        private ?string $microsoftDelegatedClientId = null,
        #[Inject('option.microsoft.graph.service.client_id')]
        private ?string $microsoftServiceClientId = null,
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
            if (in_array($transaction->intent, [
                OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP,
                OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING,
            ], true)) {
                return $this->rejectOnboarding($state, $providerKey, $reason, $cleanupCookie);
            }
            $target = $transaction->isAccountLink()
                ? '/app/account?error=sso&reason=' . $reason
                : '/login?error=sso&provider=' . rawurlencode($providerKey) . '&reason=' . $reason;
            return (new RedirectResponse($target))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($transaction->intent === OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP) {
            return $this->completeWorkspaceMicrosoftSetup(
                $authenticatedUser,
                $provider,
                $transaction,
                $code,
                $state,
                $providerKey,
                $cleanupCookie,
            );
        }

        if ($transaction->intent === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING) {
            if (
                !$authenticatedUser instanceof UserEntity
                || $authenticatedUser->getStatus() !== Status::ACTIVE
                || $transaction->linkUserId === null
                || !$transaction->linkUserId->equals($authenticatedUser->getId())
                || !$provider instanceof MicrosoftSsoIdentityProvider
                || $transaction->expectedWorkspaceId === null
                || $transaction->expectedTenantId === null
                || $this->microsoftOnboarding === null
                || $this->dispatcher === null
            ) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'context_invalid',
                    $cleanupCookie,
                );
            }
            $draft = $this->microsoftOnboarding->findForWorkspaceAndTenant(
                $transaction->expectedWorkspaceId,
                $transaction->expectedTenantId,
            );
            if ($draft === null) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'draft_missing',
                    $cleanupCookie,
                );
            }

            try {
                $claims = $provider->authenticateClaims($code, $transaction);
            } catch (MicrosoftAuthenticationException $exception) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    $this->microsoftAuthenticationReason($exception),
                    $cleanupCookie,
                );
            } catch (InvalidCodeException) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'code_exchange_rejected',
                    $cleanupCookie,
                );
            } catch (Throwable) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'identity_rejected',
                    $cleanupCookie,
                );
            }

            if (!in_array('Avatawork.TenantAdmin', $claims->roles, true)) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'role_missing',
                    $cleanupCookie,
                );
            }

            try {
                $evidence = MicrosoftAdminConsentEvidence::fromConsumedCallback(
                    $claims->tenantId,
                    hash('sha256', $transaction->state),
                    true,
                    true,
                );
                $this->dispatcher->dispatch(new CompleteEnterpriseOnboardingCommand(
                    $draft->getWorkspace(),
                    $authenticatedUser,
                    $draft->getId(),
                    $evidence,
                    $claims,
                ));
            } catch (DomainException $exception) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    $this->onboardingDomainReason($exception),
                    $cleanupCookie,
                );
            } catch (Throwable) {
                return $this->rejectOnboarding(
                    $state,
                    $providerKey,
                    'persistence_rejected',
                    $cleanupCookie,
                );
            }

            return (new RedirectResponse('/app/workspace/microsoft?onboarding=active'))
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

            $ref = $request->getCookieParams()['ref'] ?? null;
            if ($ref) {
                $params['ref'] = $ref;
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
        } catch (MicrosoftAuthenticationException $exception) {
            // Microsoft rejection codes are deliberately bounded. They are
            // useful to the person completing the Entra setup, but never
            // include token contents, tenant data, or upstream error text.
            $reason = $this->microsoftAuthenticationReason($exception);
            $this->recordFailure($state, $providerKey, $reason);
            return (new RedirectResponse(
                '/login?error=sso&provider=microsoft&reason=' . rawurlencode($reason),
            ))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        } catch (InvalidCodeException) {
            $reason = $providerKey === 'microsoft'
                ? 'microsoft_rejected'
                : 'provider_rejected';
            $this->recordFailure($state, $providerKey, $reason);
            $target = '/login?error=sso';
            if ($providerKey === 'microsoft') {
                $target .= '&provider=microsoft&reason=' . $reason;
            }
            return (new RedirectResponse($target))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        } catch (Throwable $exception) {
            $this->recordFailure($state, $providerKey, 'provider_rejected', $exception);
            $target = $providerKey === 'microsoft'
                ? '/login?error=sso&provider=microsoft&reason=temporarily_unavailable'
                : '/login?error=sso';
            return (new RedirectResponse($target))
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
                (string) $user->getCurrentWorkspace()->getId()->getValue(),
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

        $csrfToken = rtrim(strtr(
            base64_encode(random_bytes(32)),
            '+/',
            '-_'
        ), '=');
        $jwt = new UserJwt($user, UserJwt::TTL_SHORT, $csrfToken);
        $tokenString = $jwt->getJwtString();
        $cookie = new UserCookie($tokenString, $jwt->getExpiresAt());
        $csrfCookie = new CsrfCookie($csrfToken, $jwt->getExpiresAt());

        $refCookie = new ReferralCookie('');

        $this->audit?->recordBestEffort(
            'auth.login',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()->getId()->getValue(),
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
            ->withAddedHeader('Set-Cookie', $refCookie->toHeaderValue(true))
            ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
    }

    private function completeWorkspaceMicrosoftSetup(
        mixed $authenticatedUser,
        mixed $provider,
        OAuthTransaction $transaction,
        string $code,
        string $state,
        string $providerKey,
        OAuthTransactionCookie $cleanupCookie,
    ): ResponseInterface {
        if (
            !$authenticatedUser instanceof UserEntity
            || $authenticatedUser->getStatus() !== Status::ACTIVE
            || !$provider instanceof MicrosoftSsoIdentityProvider
            || $transaction->expectedWorkspaceId === null
            || $transaction->expectedTenantId !== null
            || $transaction->linkUserId === null
            || !$transaction->linkUserId->equals($authenticatedUser->getId())
            || $this->workspaceAccess === null
            || $this->workspaces === null
            || $this->microsoftConnections === null
            || $this->microsoftIdentities === null
            || $this->entityManager === null
            || !$this->microsoftGraphEnabled
        ) {
            return $this->rejectOnboarding($state, $providerKey, 'context_invalid', $cleanupCookie);
        }

        try {
            $workspace = $this->workspaces->ofId($transaction->expectedWorkspaceId);
            $this->workspaceAccess->denyUnlessGranted(Permission::WORKSPACE_OWNER, $authenticatedUser, $workspace);
            $claims = $provider->authenticateClaims($code, $transaction);
            if (!in_array('Avatawork.TenantAdmin', $claims->roles, true)) {
                // Its own reason: the generic one sent the owner round in circles.
                throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::ROLE_MISSING);
            }
            foreach ($this->microsoftConnections->listForWorkspace($workspace->getId()) as $existing) {
                if ($existing->isActive() && !$existing->getTenantId()->equals($claims->tenantId)) {
                    throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::TENANT_MISMATCH);
                }
            }
            $loginIdentity = $this->entityManager->getRepository(FederatedIdentityEntity::class)
                ->findOneBy(['user' => $authenticatedUser, 'provider' => 'microsoft']);
            if (
                $loginIdentity instanceof FederatedIdentityEntity
                && !hash_equals($loginIdentity->getSubject(), strtolower($claims->tenantId->value . ':' . $claims->objectId->value))
            ) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH);
            }
            $ids = ($this->registrationPolicy ?? new MicrosoftApplicationRegistrationPolicy())->validate(
                $this->microsoftSsoClientId ?? '',
                $this->microsoftDelegatedClientId ?? '',
                $this->microsoftServiceClientId ?? '',
            );
            $connection = $this->microsoftConnections->findForWorkspaceAndTenant(
                $workspace->getId(),
                $claims->tenantId,
            );
            $this->entityManager->wrapInTransaction(function () use (
                &$connection,
                $workspace,
                $claims,
                $authenticatedUser,
                $ids,
            ): void {
                if ($connection === null) {
                    $connection = new MicrosoftTenantConnectionEntity($workspace, $claims->tenantId);
                    $this->microsoftConnections?->add($connection);
                }
                $connection->activate();
                $connection->configureGraphApplications($ids['sso'], $ids['delegated'], $ids['service']);
                $identity = $this->microsoftIdentities?->findForWorkspaceConnectionAndObject(
                    $workspace->getId(),
                    $connection,
                    $claims->objectId,
                );
                if ($identity !== null && !$identity->getUser()->getId()->equals($authenticatedUser->getId())) {
                    throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_LINKED);
                }
                $userIdentity = $this->microsoftIdentities?->findForWorkspaceConnectionAndUser(
                    $workspace->getId(),
                    $connection,
                    $authenticatedUser,
                );
                if ($userIdentity !== null && !$userIdentity->getObjectId()->equals($claims->objectId)) {
                    throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH);
                }
                if ($identity !== null && !$identity->isActive()) {
                    throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::IDENTITY);
                }
                if ($identity === null) {
                    $this->microsoftIdentities?->add(new MicrosoftWorkspaceIdentityEntity(
                        $workspace,
                        $connection,
                        $authenticatedUser,
                        $claims->objectId,
                        $claims->displayName,
                    ));
                }
                $this->entityManager?->flush();
            });
            $this->audit?->recordBestEffort(
                'microsoft.workspace_connected',
                'success',
                'user',
                (string) $authenticatedUser->getId(),
                'microsoft_connection',
                (string) $connection?->getId(),
                (string) $workspace->getId(),
                ['tenant_ref' => substr(hash('sha256', $claims->tenantId->value), 0, 12)],
            );
        } catch (MicrosoftAuthenticationException $exception) {
            return $this->rejectOnboarding(
                $state, $providerKey, $this->microsoftAuthenticationReason($exception), $cleanupCookie,
            );
        } catch (MicrosoftDelegatedConsentException $exception) {
            $reason = match ($exception->publicCode) {
                MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH => 'account_mismatch',
                MicrosoftDelegatedConsentException::ACCOUNT_LINKED => 'account_already_linked',
                default => 'connection_unavailable',
            };
            return $this->rejectOnboarding($state, $providerKey, $reason, $cleanupCookie);
        } catch (Throwable) {
            return $this->rejectOnboarding($state, $providerKey, 'workspace_connection_rejected', $cleanupCookie);
        }

        return (new RedirectResponse('/app/workspace?microsoft=connected'))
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

    private function rejectOnboarding(
        string $state,
        string $provider,
        string $reason,
        OAuthTransactionCookie $cleanupCookie,
    ): ResponseInterface {
        $this->recordFailure($state, $provider, $reason);

        return (new RedirectResponse(
            '/app/workspace/microsoft?error=onboarding&reason=' . rawurlencode($reason),
        ))->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
    }

    private function microsoftAuthenticationReason(
        MicrosoftAuthenticationException $exception,
    ): string {
        return match ($exception->publicCode) {
            MicrosoftAuthenticationException::TENANT_MISMATCH => 'tenant_mismatch',
            MicrosoftAuthenticationException::ROLE_MISSING => 'role_missing',
            MicrosoftAuthenticationException::GROUP_CLAIMS_INCOMPLETE => 'group_claims_incomplete',
            default => 'entra_token_invalid',
        };
    }

    private function onboardingDomainReason(DomainException $exception): string
    {
        unset($exception);
        return 'completion_domain_rejected';
    }

    private function safeProvider(string $provider): string
    {
        return preg_match('/\A[a-z0-9_-]{1,32}\z/D', $provider) === 1
            ? $provider
            : 'invalid';
    }
}
