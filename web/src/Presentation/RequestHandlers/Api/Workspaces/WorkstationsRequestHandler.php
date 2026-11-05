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

/** The workstations of a workspace, revoked ones included: that is the history. */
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

        $this->ac->denyUnlessGranted(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        $list = new ListResource();
        $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy([], ['createdAt' => 'DESC']);
        foreach ($workstations as $workstation) {
            $list->pushData(new WorkstationResource($workstation));
        }

        return new JsonResponse($list);
    }
}
