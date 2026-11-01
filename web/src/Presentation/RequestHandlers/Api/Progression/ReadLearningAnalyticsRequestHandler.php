<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningAnalyticsResource;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\LearningAnalyticsService;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ReadLearningAnalyticsRequestHandler extends ProgressionGoalAnalyticsApi implements RequestHandlerInterface
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private LearningAnalyticsService $analytics
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $goal = $this->findLearningGoal($request, $this->goals, 'goal_id', Permission::PROGRESSION_READ);

        return new JsonResponse(new LearningAnalyticsResource(
            $this->analytics->summarizeGoal($goal)
        ));
    }
}
