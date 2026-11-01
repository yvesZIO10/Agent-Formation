<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningMemoryCardResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListLearningMemoryCardsRequestHandler extends ProgressionGoalMemoryCardsApi implements RequestHandlerInterface
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private LearningMemoryCardRepositoryInterface $memoryCards
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $goal = $this->findLearningGoal($request, $this->goals, 'goal_id', Permission::PROGRESSION_READ);
        $res = new ListResource();

        foreach ($this->memoryCards->filterByGoal($goal)->nextReviewFirst() as $card) {
            $res->pushData(new LearningMemoryCardResource($card));
        }

        return new JsonResponse($res);
    }
}
