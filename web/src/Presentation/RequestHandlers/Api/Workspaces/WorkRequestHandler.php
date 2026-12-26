<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AgentLimits;
use Conversation\Application\ConversationEvents;
use Conversation\Application\Schedules;
use Conversation\Application\WorkInProgress;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;

/**
 * « En cours », for the signed-in creator, with what they asked for later; the page sorts the lines (product/work.js).
 * `thread` is the one open on the page: at rest it holds no stream, and learns here that something came to it.
 */
#[Route(path: '/[uuid:id]/work', method: RequestMethod::GET)]
class WorkRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkInProgress $work,
        private Schedules $schedules,
        private ConversationEvents $events,
        private EntityManagerInterface $em,
        private AgentLimits $limits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $thread = $request->getQueryParams()['thread'] ?? null;
        try {
            $open = is_string($thread) && Uuid::isValid($thread) ? $this->conversation($this->em, $request->withAttribute('cid', $thread), $workspace) : null;
        } catch (NotFoundException) {
            $open = null;
        }

        return new JsonResponse([
            'data' => $this->work->of($workspace, $this->user($request)),
            'schedules' => array_map(Schedules::view(...), $this->schedules->of($workspace, $this->user($request))),
            'last_event' => $open === null ? null : $this->events->last($open),
            // Who stopped the agents of the company, if someone did.
            'agent_stopped' => $this->limits->stoppedBy($workspace->getId()),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
