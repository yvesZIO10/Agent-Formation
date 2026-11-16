<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\UserCookie;
use Presentation\Cookies\CsrfCookie;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Route(path: '/logout', method: RequestMethod::POST)]
class LogoutRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private UserRepositoryInterface $users,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cookie = UserCookie::createFromRequest($request);
        $csrfCookie = CsrfCookie::createFromRequest($request);
        $user = $request->getAttribute(UserEntity::class);

        if ($user instanceof UserEntity) {
            $user->revokeSessions();
            $this->users->flush();
            $this->audit?->recordBestEffort(
                'auth.logout',
                'success',
                'user',
                (string) $user->getId()->getValue(),
                'session',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()?->getId()->getValue(),
            );
        }

        $resp = new RedirectResponse('/');

        $query = $request->getQueryParams();
        $redirect = $this->safeRedirect($query['redirect'] ?? null);
        $resp = $resp->withHeader('Location', $redirect);

        if ($cookie) {
            $resp = $resp
                ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue(true));
        }

        if ($csrfCookie) {
            $resp = $resp->withAddedHeader(
                'Set-Cookie',
                $csrfCookie->toHeaderValue(true)
            );
        }

        return $resp;
    }

    private function safeRedirect(mixed $redirect): string
    {
        if (!is_string($redirect)) {
            return '/';
        }

        $redirect = trim($redirect);
        if (
            $redirect === ''
            || !str_starts_with($redirect, '/')
            || str_starts_with($redirect, '//')
            || str_contains($redirect, '\\')
            || preg_match('/[\\x00-\\x1F\\x7F]/', $redirect) === 1
        ) {
            return '/';
        }

        $decoded = $redirect;
        for ($i = 0; $i < 2; $i++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        if (
            str_starts_with($decoded, '//')
            || str_contains($decoded, '\\')
            || preg_match('/[\\x00-\\x1F\\x7F]/', $decoded) === 1
        ) {
            return '/';
        }

        $parts = parse_url($redirect);
        if (
            $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
        ) {
            return '/';
        }

        return $redirect;
    }
}
