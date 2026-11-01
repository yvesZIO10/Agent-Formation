<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningActivityResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/sessions/[uuid:session_id]/activities', method: RequestMethod::GET)]
class ListLearningActivitiesRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsCoachSession;

    public function __construct(
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningActivityAttemptRepositoryInterface $attempts,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $session = $this->findCoachSession($request, $this->sessions, 'session_id', Permission::PROGRESSION_READ);
        $res = new ListResource();

        foreach ($this->activities->filterBySession($session)->manualOrder() as $activity) {
            $res->pushData(new LearningActivityResource($activity, $this->latestAttempt($activity)));
        }

        return new JsonResponse($res);
    }

    private function latestAttempt(LearningActivityEntity $activity): ?LearningActivityAttemptEntity
    {
        foreach ($this->attempts->filterByActivity($activity)->recentFirst() as $attempt) {
            return $attempt;
        }

        return null;
    }
}
