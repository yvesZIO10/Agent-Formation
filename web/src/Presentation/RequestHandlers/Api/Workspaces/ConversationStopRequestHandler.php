<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Billing\Application\Services\CreditMeter;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The buttons on the work of the agent. `stop`: it stops where it is, what it wrote stays. `pause`: it finishes the
 * action in hand, then waits. `resume`: it goes on from there, without doing again what is done, with another model if
 * the request names one.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/[stop|pause|resume:action]', method: RequestMethod::POST)]
class ConversationStopRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private AfterResponse $after,
        private AiModels $models,
        private CreditMeter $meter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $action = (string) $request->getAttribute('action');
        if ($action !== 'resume') {
            foreach ($this->turns->halt($conversation, $action) as $work) {
                $this->after->later($this->turns->later($work));
            }

            return new EmptyResponse(StatusCode::ACCEPTED);
        }

        $this->ensureSubscribed($workspace);
        // As for a message (402, credits_exhausted).
        $this->meter->assertCanPay($workspace, $this->user($request));
        $since = $this->events->last($conversation);
        $this->useAskedModel($this->models, $conversation, $request);
        $work = $this->turns->resume($conversation, $this->user($request)) ?? throw new HttpException(
            message: 'There is no work to take up again.',
            statusCode: StatusCode::CONFLICT,
            errorCode: 'nothing_to_resume',
        );
        $this->after->later($this->turns->later($work));

        return new JsonResponse(['after' => $since], StatusCode::ACCEPTED);
    }
}
