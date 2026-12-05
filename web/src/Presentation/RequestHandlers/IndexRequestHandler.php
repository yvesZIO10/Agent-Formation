<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The public landing page of the platform, accessible to visitors and signed-in users alike. */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?', method: RequestMethod::GET)]
class IndexRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private CanonicalPublicUrl $urls,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(
        ServerRequestInterface $request
    ): ResponseInterface {
        // the landing page: search engines may see it once the administration allows it (site.search_engines)
        return new ViewResponse('/templates/product.twig', [
            'page' => [
                'description' => __('Software tutorials filmed by an AI and kept up to date, for companies.'),
                'indexable' => true,
                'url' => $this->urls->forPath('/'),
                'image' => $this->urls->forPath('/images/og/landing.jpg'),
            ],
        ]);
    }
}
