<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/** Revokes a workstation: its next request is refused, its running work ends. */
#[Route(path: '/[uuid:id]/workstations/[uuid:sid]', method: RequestMethod::DELETE)]
class WorkstationRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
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
        if (!$workstation instanceof WorkstationEntity) {
            throw new NotFoundException(param: 'sid');
        }

        $workstation->revoke();

        $running = $this->em->getRepository(AgentRunEntity::class)->findBy([
            'workstation' => $workstation,
            'status' => AgentRunStatus::RUNNING,
        ]);
        foreach ($running as $run) {
            $run->finish(AgentRunStatus::FAILED);
        }

        $this->audit->recordBestEffort(
            'agent.workstation.revoked',
            'success',
            'user',
            (string) $user->getId(),
            'workstation',
            (string) $workstation->getId(),
            (string) $workspace->getId(),
        );

        return new JsonResponse(new WorkstationResource($workstation));
    }
}
