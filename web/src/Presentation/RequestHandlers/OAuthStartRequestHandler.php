<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Container\Attributes\Inject;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;
use User\Infrastructure\SSO\OAuthTransaction;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/oauth/start/[*:provider]', method: RequestMethod::GET)]
final class OAuthStartRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        private OAuthTransactionStore $transactions,
        private ?EnterpriseOnboardingRepositoryInterface $microsoftOnboarding = null,
        private ?OnboardingPolicy $onboardingPolicy = null,
        #[Inject('option.microsoft.sso.login_v2_enabled')]
        private bool $microsoftLoginV2Enabled = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $providerKey = (string) $request->getAttribute('provider');
            $provider = $this->factory->getIdentityProvider($providerKey);
            $user = $request->getAttribute(UserEntity::class);
            $isLink = ($request->getQueryParams()['intent'] ?? null) === 'link';
            $isOnboarding = ($request->getQueryParams()['intent'] ?? null)
                === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING;
            if ($providerKey === 'microsoft' && !$isOnboarding && !$this->microsoftLoginV2Enabled) {
                return new RedirectResponse('/login?error=sso&provider=microsoft&reason=temporarily_unavailable');
            }

            if ($isLink) {
                if (
                    !$user instanceof UserEntity
                    || $user->getStatus() !== Status::ACTIVE
                    || !$provider->supportsAccountLinking()
                ) {
                    return new RedirectResponse('/login?error=sso');
                }
            } elseif (
                $user instanceof UserEntity
                && !$isOnboarding
            ) {
                return new RedirectResponse(
                    $user->getRole() === Role::ADMIN ? '/admin' : '/app'
                );
            }

            if ($providerKey === 'microsoft' && $isOnboarding) {
                $workspaceId = new Id((string) ($request->getQueryParams()['workspace'] ?? ''));
                if (
                    !$user instanceof UserEntity || $this->microsoftOnboarding === null
                    || $this->onboardingPolicy === null
                ) {
                    return new RedirectResponse('/login?error=sso');
                }
                $draftId = new Id((string) ($request->getQueryParams()['draft'] ?? ''));
                $draft = $this->microsoftOnboarding->findForWorkspaceAndId(
                    $workspaceId,
                    $draftId,
                );
                if ($draft === null) {
                    return new RedirectResponse('/login?error=sso');
                }
                $this->onboardingPolicy->assertOperator($draft->getWorkspace(), $user);
                $transaction = $this->transactions->beginWorkspaceScoped(
                    $providerKey,
                    $workspaceId,
                    $draft->getExpectedTenantId(),
                    OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING,
                    $user,
                );
            } else {
                $transaction = $this->transactions->begin(
                    $providerKey,
                    $provider->isOpenIdConnect(),
                    $isLink ? $user : null,
                );
            }
            $cookie = new OAuthTransactionCookie(
                $transaction->state,
                $transaction->browserBinding,
                $transaction->expiresAt,
                $providerKey,
            );

            return (new RedirectResponse($provider->getAuthUrl($transaction)))
                ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue());
        } catch (Throwable) {
            return new RedirectResponse('/login?error=sso');
        }
    }
}
