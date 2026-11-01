<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\ProgressionDataDeletionService;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/programs/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteLearningGoalRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningGoal;

    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private ProgressionDataDeletionService $deletion,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $goal = $this->findLearningGoal($request, $this->goals, 'id', Permission::PROGRESSION_DELETE);

        return new JsonResponse([
            'deleted' => true,
        ] + $this->deletion->deleteGoal($goal));
    }
}
