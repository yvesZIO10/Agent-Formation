<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/signup', method: RequestMethod::GET)]
class SignupViewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        #[Inject('option.microsoft.sso.login_v2_enabled')]
        private bool $microsoftLoginV2Enabled = true,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        #[Inject('option.site.user_signup_enabled')]
        private bool $userSignupEnabled = true,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        if ($user) {
            return new RedirectResponse(
                $user->getRole() == Role::ADMIN ? '/admin' : '/app'
            );
        }

        if (!$this->userAccountsEnabled || !$this->userSignupEnabled) {
            return new RedirectResponse('/login');
        }

        $providers = $this->factory->listAll();
        if (!$this->microsoftLoginV2Enabled) {
            unset($providers['microsoft']);
        }
        // Seulement sur un serveur de démo (audit C2-18).
        $demo = env('ENVIRONMENT') === 'demo';
        $data = [
            'demo_account_email' => $demo ? env('DEMO_ACCOUNT_EMAIL') : null,
            'demo_account_password' => $demo ? env('DEMO_ACCOUNT_PASSWORD') : null,
            'identity_providers' => $providers,
        ];

        return new ViewResponse(
            '/templates/auth/signup.twig',
            $data
        );
    }
}
