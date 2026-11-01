<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteCoachSessionRequestHandler extends ProgressionSessionsApi implements RequestHandlerInterface
{
    public function __construct(
        private CoachSessionRepositoryInterface $sessions
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->findCoachSession($request, $this->sessions, 'id', Permission::PROGRESSION_DELETE);
        $this->sessions->remove($session)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}
