<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The retouch editor of an Agent's edit (t16 lot 2); the page reads it from the API. */
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]', RequestMethod::GET)]
final class TimelineView extends AppView implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/app/timeline.twig', [
            'mission_id' => (string) $request->getAttribute('missionId'),
            'timeline_id' => (string) $request->getAttribute('timelineId'),
        ]);
    }
}
