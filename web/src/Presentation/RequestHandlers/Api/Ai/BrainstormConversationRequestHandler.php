<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Services\BrainstormConversationManager;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Opens the persistent conversation behind the floating Brainstorm widget.
 */
#[Route(path: '/brainstorm', method: RequestMethod::POST)]
class BrainstormConversationRequestHandler extends ConversationApi
{
    public function __construct(
        private BrainstormConversationManager $conversations,
        private BrainstormFeatureGate $feature,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->feature->assertEnabled($workspace);

        $payload = (object) ($request->getParsedBody() ?? []);
        $module = trim((string) ($payload->module ?? ''));
        if (!$this->conversations->supports($module)) {
            throw new ValidationException('Unknown brainstorm module.', 'module');
        }

        $contextId = trim((string) ($payload->context_id ?? ''));
        if ($this->conversations->requiresContext($module) && $contextId === '') {
            throw new ValidationException(
                'A side discussion needs the conversation it branches from.',
                'context_id',
            );
        }

        $result = !empty($payload->reset)
            ? $this->conversations->startNew($module, $contextId, $workspace, $user)
            : $this->conversations->open($module, $contextId, $workspace, $user);
        if ($result === null) {
            throw new ValidationException('Unknown source conversation', 'context_id');
        }

        return (new JsonResponse(
            new ConversationResource($result['conversation'], ['messages'])
        ))->withStatus($result['created'] ? 201 : 200);
    }
}
