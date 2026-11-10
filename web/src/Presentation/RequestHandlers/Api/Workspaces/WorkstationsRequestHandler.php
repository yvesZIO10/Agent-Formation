<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\WorkstationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The workstations of a workspace, revoked ones included: that is the history.
 * Who manages the company sees them all; a creator sees their own PCs.
 */
#[Route(path: '/[uuid:id]/workstations', method: RequestMethod::GET)]
class WorkstationsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $all = $workspace->roleOf($user)?->canManage() === true;

        $list = new ListResource();
        $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy($all ? [] : ['user' => $user], ['createdAt' => 'DESC']);
        foreach ($workstations as $workstation) {
            $list->pushData(new WorkstationResource($workstation));
        }

        return new JsonResponse($list);
    }
}
