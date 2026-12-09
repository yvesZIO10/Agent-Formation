<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Ai\Domain\Entities\AiModelEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;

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
        $models = array_values(array_filter($this->models->offeredTo($workspace, 'llm'), static fn(AiModelEntity $m): bool => $m->canConverse()));

        $data = [];
        foreach ($models as $index => $m) {
            $desc = $m->getDescription();
            $data[] = [
                'key' => AiModels::publicKey($m),
                'name' => AiModels::publicLabel($m, $index + 1),
                'description' => $desc !== null && trim($desc) !== '' ? ProviderNames::hide($desc) : null,
                'efforts' => $m->getEfforts(),
                'default_effort' => $m->getDefaultEffort(),
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
