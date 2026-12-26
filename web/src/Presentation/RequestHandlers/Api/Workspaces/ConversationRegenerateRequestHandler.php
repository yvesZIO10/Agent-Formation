<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Billing\Application\Services\Credits;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Regenerate: drops the last answer and lets Claude (or another chosen model) answer again. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/regenerate', method: RequestMethod::POST)]
class ConversationRegenerateRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationWorks $works,
        private ConversationEvents $events,
        private AfterResponse $after,
        private AiModels $models,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $user = $this->user($request);
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $since = $this->events->last($conversation);
        if (!$this->works->lockAtRest($conversation)) {
            throw $this->busy();
        }
        try {
            $this->useAskedModel($this->models, $conversation, $request);
            $work = $this->turns->regenerate($conversation, $user) ?? throw new HttpException(
                message: 'There is nothing to answer again.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'nothing_to_regenerate',
            );
        } finally {
            $this->works->unlock($conversation);
        }
        $this->after->later($this->turns->later($work));

        return new JsonResponse(['after' => $since, 'model' => $conversation->getModel()], StatusCode::ACCEPTED);
    }
}
