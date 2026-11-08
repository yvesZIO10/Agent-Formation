<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\TrainingRequests;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The request of a thread and where the agent is with it, for the progress
 * bar under the conversation. `null` while the thread has none.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/request', method: RequestMethod::GET)]
class ConversationRequestRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private TrainingRequests $requests,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        $training = $conversation->getTrainingRequest();

        return new JsonResponse(['data' => $training === null ? null : $this->requests->progress($training)]);
    }
}
