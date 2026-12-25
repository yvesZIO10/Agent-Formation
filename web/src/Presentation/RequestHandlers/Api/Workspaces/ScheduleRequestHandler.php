<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\Schedules;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Deletes a reminder or a task of the signed-in creator: the agent makes them, in a thread (ScheduleTool). */
#[Route(path: '/[uuid:id]/schedules/[uuid:sid]', method: RequestMethod::DELETE)]
class ScheduleRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Schedules $schedules,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $schedule = $this->schedules->find($this->workspace($this->ac, $request), $this->user($request), (string) $request->getAttribute('sid'))
            ?? throw new NotFoundException(param: 'sid');
        $this->schedules->drop($schedule);

        return new EmptyResponse();
    }
}
