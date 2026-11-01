<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachSessionResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Application\Services\AttemptPublicationPolicy;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/sessions/[uuid:id]/start', method: RequestMethod::POST)]
#[Route(path: '/sessions/[uuid:id]/complete', method: RequestMethod::POST)]
class UpdateCoachSessionRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsCoachSession;

    public function __construct(
        private Validator $validator,
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private LearningActivityAttemptRepositoryInterface $attempts,
        private AttemptPublicationPolicy $attemptPublicationPolicy,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, []);

        $session = $this->findCoachSession($request, $this->sessions, 'id', Permission::PROGRESSION_EDIT);
        $target = str_ends_with($request->getUri()->getPath(), '/complete')
            ? CoachSessionStatus::COMPLETED
            : CoachSessionStatus::STARTED;
        $this->assertAllowedTransition($session, $target);
        $session->setStatus($target);

        $this->sessions->flush();

        return new JsonResponse(
            new CoachSessionResource(
                $session,
                $this->activities->filterBySession($session)->manualOrder(),
                $this->memoryCards->filterBySession($session)->nextReviewFirst()
            )
        );
    }

    private function assertAllowedTransition($session, CoachSessionStatus $target): void
    {
        $current = $session->getStatus();

        if ($current === $target) {
            return;
        }

        if ($current === CoachSessionStatus::READY && $target === CoachSessionStatus::STARTED) {
            return;
        }

        if ($target === CoachSessionStatus::FAILED && $current !== CoachSessionStatus::COMPLETED) {
            return;
        }

        if ($current === CoachSessionStatus::STARTED && $target === CoachSessionStatus::COMPLETED) {
            $this->assertCompletable($session);
            return;
        }

        throw new ValidationException('Invalid session status transition.', 'status');
    }

    private function assertCompletable($session): void
    {
        $activityCount = 0;

        foreach ($this->activities->filterBySession($session)->manualOrder() as $activity) {
            $activityCount++;

            if ($activity->getStatus() === LearningActivityStatus::IGNORED) {
                continue;
            }

            $latestAttempt = null;
            foreach ($this->attempts->filterByActivity($activity)->recentFirst() as $attempt) {
                $latestAttempt = $attempt;
                break;
            }

            if ($latestAttempt === null || !$this->attemptPublicationPolicy->isPublishable($latestAttempt)) {
                throw new ValidationException('All required activities need a validated attempt before completion.', 'status');
            }
        }

        if ($activityCount === 0) {
            throw new ValidationException('A session without activities cannot be completed.', 'status');
        }
    }
}
