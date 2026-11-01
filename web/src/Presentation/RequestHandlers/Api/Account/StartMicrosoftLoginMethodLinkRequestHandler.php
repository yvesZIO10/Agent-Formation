<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;

#[Route(path: '/login-methods/microsoft/link/start', method: RequestMethod::POST)]
final class StartMicrosoftLoginMethodLinkRequestHandler extends AccountApi implements RequestHandlerInterface
{
    private const RECENT_SESSION_SECONDS = 300;

    public function __construct(
        private IdentityProviderFactoryInterface $providers,
        private OAuthTransactionStore $transactions,
        #[Inject('option.microsoft.sso.login_v2_enabled')]
        private bool $microsoftLoginV2Enabled = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $context = $request->getAttribute(AuthenticationContext::class);
        if (!$this->microsoftLoginV2Enabled) {
            throw new HttpException(
                'Microsoft sign-in is temporarily unavailable.',
                StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'microsoft_login_disabled',
            );
        }
        if (
            !$user instanceof UserEntity
            || $user->getStatus() !== Status::ACTIVE
            || !$context instanceof AuthenticationContext
            || $context->method !== AuthenticationContext::COOKIE
            || $context->session === null
            || !$context->session->wasIssuedWithin(self::RECENT_SESSION_SECONDS)
        ) {
            throw new HttpException(
                'Sign in again before adding a sign-in method.',
                StatusCode::FORBIDDEN,
                errorCode: 'reauthentication_required',
            );
        }

        $provider = $this->providers->getIdentityProvider('microsoft');
        if (!$provider->supportsAccountLinking()) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $transaction = $this->transactions->begin('microsoft', true, $user);
        $cookie = new OAuthTransactionCookie(
            $transaction->state,
            $transaction->browserBinding,
            $transaction->expiresAt,
            'microsoft',
        );

        return (new JsonResponse([
            'authorization_url' => (string) $provider->getAuthUrl($transaction),
        ], headers: ['Cache-Control' => 'no-store']))
            ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue());
    }
}
