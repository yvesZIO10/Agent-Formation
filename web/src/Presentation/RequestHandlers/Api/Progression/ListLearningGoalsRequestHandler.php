<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningGoalResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListLearningGoalsRequestHandler extends ProgressionGoalsApi implements RequestHandlerInterface
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_READ, $request, $workspace);

        $params = (object) $request->getQueryParams();
        $goals = $this->goals->filterByWorkspace($workspace)->filterByUser($user);

        if (property_exists($params, 'status') && $params->status) {
            $goals = $goals->filterByStatus(GoalStatus::from((string) $params->status));
        }

        if (property_exists($params, 'goal_type') && $params->goal_type) {
            $goals = $goals->filterByType(GoalType::from((string) $params->goal_type));
        }

        if (property_exists($params, 'limit')) {
            $goals = $goals->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($goals->sortByCreated(SortDirection::DESC) as $goal) {
            $res->pushData(new LearningGoalResource($goal));
        }

        return new JsonResponse($res);
    }
}
