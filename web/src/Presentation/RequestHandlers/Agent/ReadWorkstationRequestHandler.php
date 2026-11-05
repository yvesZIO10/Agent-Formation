<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Who this token is, and whether the company may run anything today. */
#[Route(path: '/workstation', method: RequestMethod::GET)]
class ReadWorkstationRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workstation = $this->workstation($request);
        $workspace = $workstation->getWorkspace();

        return new JsonResponse([
            'workstation' => new WorkstationResource($workstation),
            'workspace' => ['id' => $workspace->getId(), 'name' => $workspace->getName()],
            'is_entitled' => $workspace->getEntitledSubscription() !== null,
        ]);
    }
}
