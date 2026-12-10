<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The screens of the administration drawn by React, after the same guard as
 * the rest of /admin: anyone but a super-admin is sent to the application.
 */
#[Route(path: '/[dashboard]?', method: RequestMethod::GET)]
#[Route(path: '/[users|workspaces|plans|subscriptions|orders|coupons|credits|models|market|moderation|audit|workstations|cms|contacts:view]', method: RequestMethod::GET)]
#[Route(path: '/workspaces/[uuid:id]/support', method: RequestMethod::GET)]
#[Route(path: '/[users|plans|coupons:view]/new', method: RequestMethod::GET)]
#[Route(path: '/[users|workspaces|plans|subscriptions|orders|coupons|plan-snapshots|cms:view]/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/plans/duplicate/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/[settings|status:view]', method: RequestMethod::GET)]
#[Route(path: '/settings/[**:page]', method: RequestMethod::GET)]
class AdminProductView extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/product.twig');
    }
}
