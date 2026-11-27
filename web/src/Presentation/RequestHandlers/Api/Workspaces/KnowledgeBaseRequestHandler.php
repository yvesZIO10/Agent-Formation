<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\WorkspaceKnowledge;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Lists the company's Knowledge Base overview (storage stats, folders, items, creators, tags). */
#[Route(path: '/[uuid:id]/knowledge', method: RequestMethod::GET)]
class KnowledgeBaseRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $query = $request->getQueryParams();

        return new JsonResponse([
            'data' => $this->knowledge->overview($workspace, [
                'q' => is_string($query['q'] ?? null) ? $query['q'] : null,
                'kind' => is_string($query['kind'] ?? null) ? $query['kind'] : null,
                'folder_id' => is_string($query['folder_id'] ?? null) ? $query['folder_id'] : null,
                'created_by' => is_string($query['created_by'] ?? null) ? $query['created_by'] : null,
                'status' => is_string($query['status'] ?? null) ? $query['status'] : null,
                'tag' => is_string($query['tag'] ?? null) ? $query['tag'] : null,
                'sort' => is_string($query['sort'] ?? null) ? $query['sort'] : null,
            ]),
        ]);
    }
}
