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

/**
 * The page behind the link of an invitation, open to someone without an
 * account. It only asks: mail scanners open links, so joining takes a POST
 * from the person ({@see \Presentation\RequestHandlers\Api\Workspaces\AcceptInvitationRequestHandler}).
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/invitations/[a:token]', method: RequestMethod::GET)]
class InvitationViewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/product.twig');
    }
}
