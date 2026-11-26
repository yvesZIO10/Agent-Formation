<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Public webinar registration & live room shell (`/w/{slug}`, `/w/{slug}/live`) drawn by React (Lot 10, PR 2). */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/w/[:slug]', method: RequestMethod::GET)]
#[Route(path: '/w/[:slug]/live', method: RequestMethod::GET)]
class WebinarViewRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/product.twig');
    }
}
