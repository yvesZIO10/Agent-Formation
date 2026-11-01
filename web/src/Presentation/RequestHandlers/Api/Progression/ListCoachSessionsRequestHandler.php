<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachSessionResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;

#[Route(path: '/programs/[uuid:goal_id]/sessions', method: RequestMethod::GET)]
class ListCoachSessionsRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningGoal;

    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private CoachSessionRepositoryInterface $sessions,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $goal = $this->findLearningGoal($request, $this->goals, 'goal_id', Permission::PROGRESSION_READ);
        $params = (object) $request->getQueryParams();
        $sessions = $this->sessions->filterByGoal($goal);

        if (property_exists($params, 'status') && $params->status) {
            $sessions = $sessions->filterByStatus(CoachSessionStatus::from((string) $params->status));
        }

        if (property_exists($params, 'limit')) {
            $sessions = $sessions->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($sessions->sortByGenerated(SortDirection::DESC) as $session) {
            $res->pushData(new CoachSessionResource($session));
        }

        return new JsonResponse($res);
    }
}
