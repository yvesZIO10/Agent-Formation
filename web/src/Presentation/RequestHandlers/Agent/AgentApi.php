<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The API of the desktop agent, contract in docs/notes/api-agent.md. It shares
 * no authentication with the user routes: no UserMiddleware here, and no
 * WorkstationMiddleware there. Bodies are read by the handlers, within a size,
 * and never by RequestBodyParserMiddleware.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Path('/api/agent')]
abstract class AgentApi
{
    private const MAX_JSON_BYTES = 1024 * 1024;

    /** @throws HttpException Beyond the limit, read or declared. */
    protected function body(ServerRequestInterface $request, int $maxBytes): string
    {
        if ((int) $request->getHeaderLine('Content-Length') <= $maxBytes) {
            $body = (string) $request->getBody();
            if (strlen($body) <= $maxBytes) {
                return $body;
            }
        }

        throw new HttpException(
            message: 'The request body is too large.',
            statusCode: StatusCode::PAYLOAD_TOO_LARGE,
            errorCode: 'body_too_large',
        );
    }

    /** @return array<string,mixed> */
    protected function payload(ServerRequestInterface $request): array
    {
        $data = json_decode($this->body($request, self::MAX_JSON_BYTES), true);

        return is_array($data) ? $data : [];
    }
}
