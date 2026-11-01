<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/knowledge', method: RequestMethod::GET)]
final class KnowledgeWorkspaceView extends WorkspaceView implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // AX Brain is now a capability of Sources and Chat. Keep this legacy
        // route only so old bookmarks land in the consolidated product flow.
        return new RedirectResponse('/app/sources');
    }
}
