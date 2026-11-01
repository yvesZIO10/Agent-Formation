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

        return new ViewResponse(
            '/templates/product.twig',
            ['identity_providers' => $this->factory->listAll()]
        );
    }
}
