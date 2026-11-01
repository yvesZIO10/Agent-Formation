<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningGoalResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadLearningGoalRequestHandler extends ProgressionGoalsApi implements RequestHandlerInterface
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $goal = $this->findLearningGoal($request, $this->goals, 'id', Permission::PROGRESSION_READ);

        return new JsonResponse(new LearningGoalResource($goal));
    }
}
