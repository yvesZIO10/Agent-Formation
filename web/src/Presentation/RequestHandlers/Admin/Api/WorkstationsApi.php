<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Agent\Application\WorkstationSupervision;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Super-admin global workstation fleet supervision (Lot 9, PR 1):
 * lists all workstations across companies with live status, agent version,
 * queue depth, 7-day success rate and recent runs.
 */
#[Route(path: '/workstations', method: RequestMethod::GET)]
class WorkstationsApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private WorkstationSupervision $supervision)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $workspaceId = is_string($query['workspace_id'] ?? null) ? trim($query['workspace_id']) : null;
        $status = is_string($query['status'] ?? null) ? trim($query['status']) : null;

        $fleet = $this->supervision->summarizeFleet($workspaceId, $status);

        return new JsonResponse([
            'object' => 'list',
            'summary' => $fleet['summary'],
            'data' => $fleet['data'],
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
