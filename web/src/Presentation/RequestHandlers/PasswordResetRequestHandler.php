<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Security\PasswordRecoveryExchange;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\RecoveryToken;
use User\Domain\ValueObjects\Role;

/**
 * Class PasswordResetRequestHandler
 *
 * A class representing an API route for handling user requests to reset their
 * passwords.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/recovery/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/recovery/[uuid:id]/[*:token]', method: RequestMethod::GET)]
class PasswordResetRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    /**
     * Constructs an instance of this class.
     */
    public function __construct(
        private PasswordRecoveryExchange $exchange,
        private Dispatcher $dispatcher,
    ) {
    }

    /**
     * Handles incoming server requests for password recovery.
     *
     * If user is already recovered, it will redirect accordingly to its role.
     * Otherwise, it tries to read user and validate the recovery token. If user
     * is not found or recovery token is invalid, redirect to login page. Upon
     * successful validation, it will render the password reset view.
     *
     * @param ServerRequestInterface $request The incoming server request
     * @return ResponseInterface Returns a view response to display the password
     * reset form, or redirects in case of errors or if user is already logged
     * in.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        if ($user) {
            return new RedirectResponse(
                $user->getRole() == Role::ADMIN ? '/admin' : '/app',
                headers: self::sensitiveHeaders(),
            );
        }

        $userId = (string) $request->getAttribute('id');
        $rawToken = $request->getAttribute('token');
        if ($rawToken === null || $rawToken === '') {
            return new ViewResponse(
                '/templates/product.twig',
                [],
                headers: self::sensitiveHeaders(),
            );
        }

        if (!is_string($rawToken)) {
            return new RedirectResponse(
                '/login',
                headers: self::sensitiveHeaders(),
            );
        }

        $freshToken = $this->freshToken($userId, $rawToken);
        $cookieHeader = $freshToken === null
            ? null
            : $this->exchange->exchange($userId, $freshToken);
        if ($cookieHeader === null) {
            return new RedirectResponse(
                '/login',
                headers: self::sensitiveHeaders(),
            );
        }

        return new RedirectResponse(
            '/recovery/' . rawurlencode($userId),
            StatusCode::SEE_OTHER,
            [
                ...self::sensitiveHeaders(),
                'Set-Cookie' => $cookieHeader,
            ],
        );
    }

    /**
     * The link works once: its token is traded for a fresh one that only the
     * cookie carries, so the URL left in a history or a log is already dead.
     */
    private function freshToken(string $userId, string $rawToken): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $rawToken) !== 1) {
            return null;
        }

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch(new ReadUserCommand($userId));

            return $user->exchangeRecoveryToken(new RecoveryToken($rawToken))->value;
        } catch (UserNotFoundException | InvalidTokenException) {
            return null;
        }
    }

    /** @return array<string,string> */
    private static function sensitiveHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; "
                . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
                . "script-src 'self'; "
                . "style-src 'self'; "
                . "img-src 'self' data:; font-src 'self' data:; "
                . "connect-src 'self'",
        ];
    }
}
