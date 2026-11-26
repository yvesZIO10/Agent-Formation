<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\WorkstationSupervision;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The workstations of a workspace, revoked ones included: that is the history.
 * Who manages the company sees them all; a creator sees their own PCs.
 * Enriched with live supervision telemetry, queue depth and 7-day run stats (Lot 9, PR 1).
 */
#[Route(path: '/[uuid:id]/workstations', method: RequestMethod::GET)]
class WorkstationsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkstationSupervision $supervision,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $all = $workspace->roleOf($user)?->canManage() === true;

        $snapshot = $this->supervision->summarizeWorkspace($workspace, $all ? null : $user);
        $data = array_map(
            static fn(array $row): WorkstationResource => new WorkstationResource($row['workstation'], $row['stats']),
            $snapshot['items'],
        );

        return new JsonResponse([
            'object' => 'list',
            'data' => $data,
            'summary' => $snapshot['summary'],
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
