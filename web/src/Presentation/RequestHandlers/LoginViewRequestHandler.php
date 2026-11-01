<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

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
use Easy\Container\Attributes\Inject;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/login', method: RequestMethod::GET)]
class LoginViewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        #[Inject('option.microsoft.sso.login_v2_enabled')]
        private bool $microsoftLoginV2Enabled = true,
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
            $query = $request->getQueryParams();
            if (($query['error'] ?? null) === 'sso') {
                $reason = in_array($query['reason'] ?? null, [
                    'account_already_linked', 'account_link_required', 'consent_cancelled',
                    'transaction_invalid', 'microsoft_rejected', 'temporarily_unavailable',
                ], true) ? $query['reason'] : 'connection_failed';
                return new RedirectResponse('/app/account?error=sso&reason=' . rawurlencode($reason));
            }
            return new RedirectResponse(
                $user->getRole() == Role::ADMIN ? '/admin' : '/app'
            );
        }

        $query = $request->getQueryParams();
        $ssoProvider = ($query['provider'] ?? null) === 'microsoft'
            ? 'microsoft'
            : null;
        $ssoReason = is_string($query['reason'] ?? null)
            ? $query['reason']
            : null;

        $providers = $this->factory->listAll();
        if (!$this->microsoftLoginV2Enabled) {
            unset($providers['microsoft']);
        }
        // Le compte de démonstration ne s'affiche que sur un serveur de démo :
        // ailleurs, une variable oubliée publiait des identifiants (audit C2-18).
        $demo = env('ENVIRONMENT') === 'demo';
        $data = [
            'demo_account_email' => $demo ? env('DEMO_ACCOUNT_EMAIL') : null,
            'demo_account_password' => $demo ? env('DEMO_ACCOUNT_PASSWORD') : null,
            'identity_providers' => $providers,
            'sso_error' => ($query['error'] ?? null) === 'sso',
            'sso_provider' => $ssoProvider,
            'sso_reason' => $ssoReason,
        ];

        return new ViewResponse(
            '/templates/auth/login.twig',
            $data
        );
    }
}
