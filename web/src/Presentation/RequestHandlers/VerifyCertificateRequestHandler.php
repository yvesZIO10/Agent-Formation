<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Agent\Application\GuidePages;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Learning\Application\Certificates;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The public page of a certificate (lot 6, palier 4, PR 5), with no sign-in: /verifier/{code}, or /verifier?code=,
 * the form at the bottom. Valid or revoked, the name, the course and the date.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/verifier', method: RequestMethod::GET)]
#[Route(path: '/verifier/[*:code]', method: RequestMethod::GET)]
class VerifyCertificateRequestHandler implements RequestHandlerInterface
{
    public function __construct(private Certificates $certificates)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $typed = $request->getAttribute('code') ?? ($request->getQueryParams()['code'] ?? '');
        $code = mb_substr(strtoupper(trim(is_string($typed) ? rawurldecode($typed) : '')), 0, 20);
        $found = $code === '' ? null : $this->certificates->verify($code);
        $stream = new Stream('php://temp', 'wb+');
        $stream->write(GuidePages::template('verify', ['found' => $found, 'code' => $code]));
        $stream->rewind();

        return new Response($stream, $code !== '' && $found === null ? StatusCode::NOT_FOUND : StatusCode::OK, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
