<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningMasterySnapshotResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListLearningMasterySnapshotsRequestHandler extends ProgressionGoalMasterySnapshotsApi implements RequestHandlerInterface
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private LearningMasterySnapshotRepositoryInterface $snapshots
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $goal = $this->findLearningGoal($request, $this->goals, 'goal_id', Permission::PROGRESSION_READ);
        $res = new ListResource();

        foreach ($this->snapshots->filterByGoal($goal) as $snapshot) {
            $res->pushData(new LearningMasterySnapshotResource($snapshot));
        }

        return new JsonResponse($res);
    }
}
