<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Easy\Http\Message\StatusCode;
use Presentation\Cookies\CsrfCookie;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        if (in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        $context = $request->getAttribute(AuthenticationContext::class);
        if (
            !$context instanceof AuthenticationContext
            || $context->method !== AuthenticationContext::COOKIE
        ) {
            return $handler->handle($request);
        }

        $session = $context->session;
        $cookie = CsrfCookie::createFromRequest($request);
        $headerToken = trim($request->getHeaderLine('X-CSRF-Token'));

        if (
            $session === null
            || $cookie === null
            || $headerToken === ''
            || !hash_equals($cookie->getValue(), $headerToken)
            || !$session->validatesCsrfToken($headerToken)
            || !$this->isSameOrigin($request)
        ) {
            return new JsonResponse(
                ['message' => function_exists('__') ? __('The request could not be verified.') : 'La requête n’a pas pu être vérifiée.'],
                StatusCode::FORBIDDEN,
                ['Cache-Control' => 'no-store']
            );
        }

        return $handler->handle($request);
    }

    private function isSameOrigin(ServerRequestInterface $request): bool
    {
        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin === '') {
            return strtolower($request->getHeaderLine('Sec-Fetch-Site'))
                === 'same-origin';
        }

        $parts = parse_url($origin);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== ''
        ) {
            return false;
        }

        $uri = $request->getUri();
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        $originScheme = strtolower((string) $parts['scheme']);
        if (!in_array($originScheme, ['http', 'https'], true)) {
            return false;
        }

        $originPort = $parts['port'] ?? $this->defaultPort($originScheme);
        $requestPort = $uri->getPort() ?? $this->defaultPort($scheme);

        return hash_equals($scheme, $originScheme)
            && hash_equals($host, strtolower((string) $parts['host']))
            && $originPort === $requestPort;
    }

    private function defaultPort(string $scheme): ?int
    {
        return match (strtolower($scheme)) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
    }
}
