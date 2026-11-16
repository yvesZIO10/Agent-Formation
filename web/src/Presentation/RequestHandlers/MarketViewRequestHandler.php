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

/** The public shop window of the market place (lot 6, palier 6, PR 2), signed in or not: React draws it. */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/formations', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/formations/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/formations/inscription', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/formations/panier', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/formations/mes-achats', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/formations/mes-achats/[uuid:workspace]/[uuid:course]', method: RequestMethod::GET)]
class MarketViewRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/product.twig');
    }
}
