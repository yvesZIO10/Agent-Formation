<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Middlewares\AuthorizationMiddleware;
use Presentation\Middlewares\ByokMiddleware;
use Presentation\Middlewares\EmailVerificationMiddleware;
use Presentation\Middlewares\RequestBodyParserMiddleware;
use Presentation\Middlewares\PrivateModeMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Psr\Http\Message\ServerRequestInterface;

#[Middleware(AuthorizationMiddleware::class)]
#[Middleware(EmailVerificationMiddleware::class)]
#[Middleware(ByokMiddleware::class)]
#[Middleware(PrivateModeMiddleware::class)]
#[Path('/api')]
abstract class Api extends AbstractRequestHandler
{
    /**
     * The request body as an array.
     *
     * {@see RequestBodyParserMiddleware} runs on every handler below this one
     * and hands the body back as an object, so this is the one conversion any
     * of them needs. Three route groups had written their own copy of it.
     *
     * @return array<string,mixed>
     */
    protected function payload(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed;
        }

        if (is_object($parsed)) {
            return json_decode(json_encode($parsed), true) ?: [];
        }

        return [];
    }
}
