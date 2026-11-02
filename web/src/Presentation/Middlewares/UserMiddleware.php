<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use DomainException;
use Easy\Container\Attributes\Inject;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use InvalidArgumentException;
use Override;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use UnexpectedValueException;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Throwable;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\ApiKey;
use User\Infrastructure\Presence\UserPresenceRecorder;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

class UserMiddleware implements MiddlewareInterface
{
    /**
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Dispatcher $dispatcher,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private WorkspaceScope $scope,
        #[Inject('option.features.api.is_enabled')]
        private ?bool $isApiEnabled = null,
        #[Inject('option.features.admin_api.is_enabled')]
        private ?bool $isAdminApiEnabled = null,
        private ?UserPresenceRecorder $presenceRecorder = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        [$session, $sessionMethod] = $this->getSession($request);
        $user = $session?->user;
        $apiUser = $this->getApiUser($request);
        $workspace = $this->getWorkspace($request);

        $path = $request->getUri()->getPath();

        if ($apiUser) {
            if (str_starts_with($path, '/admin/api/')) {
                if ($this->isAdminApiEnabled) {
                    $user = $apiUser;
                    $session = null;
                    $sessionMethod = AuthenticationContext::API_KEY;
                }
            } elseif (str_starts_with($path, '/api/')) {
                if ($this->isApiEnabled) {
                    $user = $apiUser;
                    $session = null;
                    $sessionMethod = AuthenticationContext::API_KEY;
                }
            }
        }

        if ($user) {
            $this->scope->identify($user);
            $request = $request->withAttribute(UserEntity::class, $user);
            $request = $request->withAttribute(
                AuthenticationContext::class,
                new AuthenticationContext($sessionMethod, $session)
            );

            // A header that names no usable workspace leaves the request
            // without one, it never falls back on the current workspace.
            if (!$request->hasHeader('X-Workspace-Id')) {
                $workspace = $user->getCurrentWorkspace();
            }

            if (
                $workspace instanceof WorkspaceEntity
                && $this->memberships->roleOf($workspace, $user) !== null
            ) {
                $this->scope->enter($workspace, $user);
                $request = $request->withAttribute(
                    WorkspaceEntity::class,
                    $workspace
                );
            }
        }

        $response = $handler->handle($request);

        return $sessionMethod === AuthenticationContext::COOKIE && $session instanceof UserJwt && $user === $session->user
            ? self::renewSession($request, $response, $session)
            : $response;
    }

    /**
     * Someone working keeps their session (t28): a page opened or an action taken renews a short
     * session past half its life. Requests the page makes by itself (GETs for JSON: polling, status)
     * do not, so an open tab left alone still ends 2 h after the last gesture.
     */
    private static function renewSession(ServerRequestInterface $request, ResponseInterface $response, UserJwt $session): ResponseInterface
    {
        $byPerson = !in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || str_contains($request->getHeaderLine('Accept'), 'text/html');
        $cookieName = (string) env('COOKIE_PREFIX', '') . 'user=';
        $sets = implode("\n", $response->getHeader('Set-Cookie'));
        // A login or a logout writes its own cookie; a refused request renews nothing.
        if (!$byPerson || $response->getStatusCode() >= 400 || str_contains($sets, $cookieName)) {
            return $response;
        }
        $renewed = $session->renewed();
        $csrf = \Presentation\Cookies\CsrfCookie::createFromRequest($request);
        if ($renewed === null || $csrf === null) {
            return $response;
        }
        try {
            return $response
                ->withAddedHeader('Set-Cookie', (new UserCookie($renewed->getJwtString(), $renewed->getExpiresAt()))->toHeaderValue())
                ->withAddedHeader('Set-Cookie', (new \Presentation\Cookies\CsrfCookie($csrf->getValue(), $renewed->getExpiresAt()))->toHeaderValue());
        } catch (Throwable) {
            return $response;
        }
    }

    private function getApiUser(ServerRequestInterface $request): ?UserEntity
    {
        $apiKey = $this->getTokenFromApiHeader($request);

        if (!$apiKey) {
            return null;
        }

        try {
            $cmd = new ReadUserCommand(new ApiKey($apiKey));

            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch($cmd);
        } catch (\Throwable $th) {
            return null;
        }

        return $user;
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|UserEntity
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     * @throws NoHandlerFoundException
     */
    private function getUser(ServerRequestInterface $request): ?UserEntity
    {
        [$session] = $this->getSession($request);
        return $session?->user;
    }

    /** @return array{0: ?UserJwt, 1: string} */
    private function getSession(ServerRequestInterface $request): array
    {
        $token = $this->getTokenFromAuthorizationHeader($request);
        $method = AuthenticationContext::BEARER;

        if (!$token) {
            $token = $this->getTokenFromCookie($request);
            $method = AuthenticationContext::COOKIE;
        }

        if (!$token) {
            return [null, $method];
        }

        try {
            $jwt = UserJwt::createFromJwtString($token);
        } catch (
            SignatureInvalidException
            | BeforeValidException
            | ExpiredException
            | UnexpectedValueException
            | DomainException
            | InvalidArgumentException
            | NoHandlerFoundException
            | UserNotFoundException
        ) {
            return [null, $method];
        }

        $this->presenceRecorder?->record($jwt->user);
        return [$jwt, $method];
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|string
     */
    private function getTokenFromAuthorizationHeader(
        ServerRequestInterface $request
    ): ?string {
        $header = $request->getHeaderLine('Authorization');

        if (!$header) {
            return null;
        }

        if (preg_match('/\ABearer[ \t]+(\S+)\z/Di', $header, $matches) !== 1) {
            return null;
        }

        $token = $matches[1];
        return strlen($token) <= 4096 ? $token : null;
    }

    private function getTokenFromApiHeader(
        ServerRequestInterface $request
    ): ?string {
        $header = $request->getHeaderLine('X-Api-Key');

        if (!$header) {
            return null;
        }

        return $header;
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|string
     */
    private function getTokenFromCookie(
        ServerRequestInterface $request
    ): ?string {
        $cookie = UserCookie::createFromRequest($request);
        return $cookie ? $cookie->getValue() : null;
    }

    private function getWorkspace(
        ServerRequestInterface $req
    ): ?WorkspaceEntity {
        $header = $req->getHeaderLine('X-Workspace-Id');

        if ($header) {
            try {
                $cmd = new ReadWorkspaceCommand($header);

                /** @var WorkspaceEntity $workspace */
                return $this->dispatcher->dispatch($cmd);
            } catch (Throwable) {
                // Do nothing here
            }
        }

        return null;
    }

    private function isApiRequest(ServerRequestInterface $req): bool
    {
        $path = $req->getUri()->getPath();

        return str_starts_with($path, '/api/')
            || str_starts_with($path, '/admin/api/');
    }
}
