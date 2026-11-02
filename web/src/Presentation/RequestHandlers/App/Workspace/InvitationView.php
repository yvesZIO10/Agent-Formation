<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The page behind the link of an invitation email. It only asks: mail
 * scanners open links, so joining takes a POST from the person
 * ({@see \Presentation\RequestHandlers\Api\Workspaces\AcceptInvitationRequestHandler}).
 */
#[Route(path: '/invitations/[a:token]', method: RequestMethod::GET)]
class InvitationView extends WorkspaceView implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse(
            '/templates/app/workspace/overview.twig',
            ['invitation_token' => $request->getAttribute('token')]
        );
    }
}
