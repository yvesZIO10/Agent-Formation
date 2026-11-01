<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;

#[Route(path: '/sources', method: RequestMethod::GET)]
class SourcesView extends AppView implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse(
            '/templates/app/sources.twig'
        );
    }
}
