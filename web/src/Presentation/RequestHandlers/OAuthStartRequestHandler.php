<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;
use User\Infrastructure\SSO\OAuthTransaction;

#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/oauth/start/[*:provider]', method: RequestMethod::GET)]
final class OAuthStartRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    /** Every start writes a transaction row: an anonymous GET cannot fill the table. */
    public const STARTS_PER_5MIN_IP = 60;

    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        private OAuthTransactionStore $transactions,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $providerKey = (string) $request->getAttribute('provider');
            $provider = $this->factory->getIdentityProvider($providerKey);
            $user = $request->getAttribute(UserEntity::class);
            $isLink = ($request->getQueryParams()['intent'] ?? null) === 'link';

            if ($isLink) {
                if (
                    !$user instanceof UserEntity
                    || $user->getStatus() !== Status::ACTIVE
                    || !$provider->supportsAccountLinking()
                ) {
                    return new RedirectResponse('/login?error=sso');
                }
            } elseif ($user instanceof UserEntity) {
                return new RedirectResponse(
                    $user->getRole() === Role::ADMIN ? '/admin' : '/app'
                );
            }

            $ip = $request->getAttribute(ClientIpMiddleware::class);
            if (!$this->limiter->consume('oauth-start-ip', is_string($ip) && $ip !== '' ? $ip : 'unknown', self::STARTS_PER_5MIN_IP, 300)->allowed) {
                return new RedirectResponse('/login?error=sso');
            }

            $transaction = $this->transactions->begin(
                $providerKey,
                $provider->isOpenIdConnect(),
                $isLink ? $user : null,
            );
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
