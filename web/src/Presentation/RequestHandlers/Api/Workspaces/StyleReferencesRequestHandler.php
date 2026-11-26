<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\StyleLibrary;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves the curated Style DNA reference gallery to the creator Inspiration page
 * so creators can preview motion aesthetics and inject any style into their own brief.
 */
#[Route(path: '/[uuid:id]/style-references', method: RequestMethod::GET)]
class StyleReferencesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private StyleLibrary $styles,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->workspace($this->ac, $request);

        return new JsonResponse([
            'data' => $this->styles->all(),
            'categories' => $this->styles->categories(),
        ]);
    }
}
