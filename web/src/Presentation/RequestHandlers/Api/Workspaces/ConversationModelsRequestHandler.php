<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The models the plan of the company offers to its conversation, with their
 * efforts: what the picker of the composer shows, and all the server accepts.
 */
#[Route(path: '/[uuid:id]/conversation-models', method: RequestMethod::GET)]
class ConversationModelsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private AiModels $models,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);

        $data = [];
        foreach (AiModels::byPublicKey($this->models->offeredTo($workspace, 'llm')) as $key => $m) {
            $data[] = [
                'key' => $key,
                'name' => AiModels::publicLabel($m, count($data) + 1),
                'description' => AiModels::publicDescription($m),
                'efforts' => $m->getEfforts(),
                'default_effort' => $m->getDefaultEffort(),
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
