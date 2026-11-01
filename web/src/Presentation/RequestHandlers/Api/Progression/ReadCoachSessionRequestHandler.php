<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachSessionResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/sessions/[uuid:id]', method: RequestMethod::GET)]
class ReadCoachSessionRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsCoachSession;

    public function __construct(
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningMemoryCardRepositoryInterface $memoryCards,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $session = $this->findCoachSession($request, $this->sessions, 'id', Permission::PROGRESSION_READ);

        return new JsonResponse(
            new CoachSessionResource(
                $session,
                $this->activities->filterBySession($session)->manualOrder(),
                $this->memoryCards->filterBySession($session)->nextReviewFirst()
            )
        );
    }
}
