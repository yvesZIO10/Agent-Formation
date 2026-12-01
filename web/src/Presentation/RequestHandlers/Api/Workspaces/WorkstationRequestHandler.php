<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\WorkstationRevocation;
use Agent\Domain\Entities\WorkstationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** Revokes a workstation: its next request is refused, its running work ends. */
#[Route(path: '/[uuid:id]/workstations/[uuid:sid]', method: RequestMethod::DELETE)]
class WorkstationRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private WorkstationRevocation $revocation,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_MANAGE,
            $user,
            $request->getAttribute('id')
        );

        $workstation = $this->em->find(WorkstationEntity::class, new Id($request->getAttribute('sid')));
        if (
            !$workstation instanceof WorkstationEntity
            || !$workstation->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'sid');
        }

        if (!$workstation->isActive()) {
            $this->em->remove($workstation);
            $this->em->flush();

            return new EmptyResponse();
        }

        $this->revocation->revoke($workstation, 'user', (string) $user->getId());

        return new JsonResponse(new WorkstationResource($workstation));
    }
}
