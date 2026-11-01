<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachRecapResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/recap', method: RequestMethod::GET)]
class GetCoachRecapRequestHandler extends CoachSessionRecapApi implements RequestHandlerInterface
{
    public function __construct(
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningActivityAttemptRepositoryInterface $attempts,
        private LearningMasterySnapshotRepositoryInterface $snapshots,
        private LearningMemoryCardRepositoryInterface $memoryCards,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $session = $this->findCoachSession($request, $this->sessions, 'session_id', Permission::PROGRESSION_READ);

        $activities = $this->activities->filterBySession($session)->manualOrder();
        $attempts = $this->attempts->filterBySession($session)->recentFirst();
        $snapshotList = $this->snapshots->filterByGoal($session->getGoal());
        $cardsAdded = $this->memoryCards->filterBySession($session)->nextReviewFirst();

        return new JsonResponse(new CoachRecapResource(
            session: $session,
            activities: $activities,
            attempts: $attempts,
            snapshots: $snapshotList,
            cardsAdded: $cardsAdded
        ));
    }
}
