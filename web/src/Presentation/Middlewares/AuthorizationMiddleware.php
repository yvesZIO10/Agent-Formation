<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

class AuthorizationMiddleware implements MiddlewareInterface
{
    public function __construct(private ?WorkspaceScope $scope = null)
    {
    }

    /**
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     * @throws HttpException
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();

        // Le début du chemin, jamais une sous-chaîne : « /api/x/auth/y » ouvrait
        // la route aux anonymes (audit Infosoluces C2-35).
        if (self::under($path, '/api/auth')) {
            return $handler->handle($request);
        }

        if (!$user) {
            throw new UnauthorizedException();
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            throw new UnauthorizedException();
        }

        if (self::under($path, '/admin') && $user->getRole() !== Role::ADMIN) {
            // Connecté mais pas admin : une page d'admin renvoie vers l'app. Le 401
            // envoyait vers la connexion en effaçant le cookie, donc déconnectait (24/09).
            if (!str_starts_with($path, '/admin/api')) {
                return new \Laminas\Diactoros\Response\RedirectResponse('/app');
            }
            throw new UnauthorizedException();
        }

        // The super-admin works across the workspaces, in /admin and nowhere else.
        if (self::under($path, '/admin')) {
            $this->scope?->disable();
            $this->scope?->setLearnerView(false);
        } else {
            $activeView = strtolower(trim($request->getHeaderLine('X-DemoBox-View')));
            if ($activeView === '') {
                $cookies = $request->getCookieParams();
                $activeView = strtolower(trim((string) ($cookies['demobox_view'] ?? '')));
            }
            $this->scope?->setLearnerView(
                $activeView === 'learner'
                && !self::under($path, '/api/account')
                && !self::under($path, '/api/auth')
            );
        }

        return $handler->handle($request);
    }

    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
