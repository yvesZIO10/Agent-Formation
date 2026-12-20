<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\ForbiddenActions;
use Agent\Domain\Entities\ForbiddenActionsEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** What the agent must never do, software by software. Those who pair the machines decide it. */
#[Route(path: '/[uuid:id]/forbidden-actions', method: RequestMethod::GET)]
class ForbiddenActionsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private ForbiddenActions $forbidden,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        $data = [];
        foreach (TrainingSoftware::cases() as $software) {
            if (in_array($software, [TrainingSoftware::ANIMATION_2D, TrainingSoftware::INGESTED_VIDEO], true)) {
                continue;
            }
            $row = $this->forbidden->row($workspace, $software);
            $data[] = [
                'software' => $software,
                'actions' => $row?->getActions() ?? ForbiddenActionsEntity::DEFAULTS,
                'customized' => $row !== null,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
