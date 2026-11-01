<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachTodayResource;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\CoachContext;
use Progression\Application\Services\CoachContextCollector;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\GoalStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/today', method: RequestMethod::GET)]
class GetCoachTodayRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    private const MIN_RELEVANCE = 40;
    private const RUNNING_TIMEOUT_MINUTES = 15;

    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private CoachSessionRepositoryInterface $sessions,
        private CoachGenerationAttemptRepositoryInterface $attempts,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private LearningMasterySnapshotRepositoryInterface $snapshots,
        private CoachPublicationPolicy $publicationPolicy,
        private CoachContextCollector $contextCollector,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_READ, $request, $workspace);

        return new JsonResponse(new CoachTodayResource(
            $this->buildProgramEntries($workspace, $user)
        ));
    }

    /**
     * @return list<array{
     *     program: LearningGoalEntity,
     *     session_state: string,
     *     generation: ?CoachGenerationAttemptEntity,
     *     session: ?CoachSessionEntity,
     *     context: array<string,mixed>,
     *     reflexes: array,
     *     progress: array,
     *     message: string
     * }>
     */
    private function buildProgramEntries(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $entries = [];
        $repaired = false;

        foreach ($this->activeGoals($workspace, $user) as $goal) {
            if ($goal->usesLegacyDefaultSourceTypes()) {
                $goal->setAllowedSourceTypes(LearningGoalEntity::defaultAllowedSourceTypes());
                $repaired = true;
            }

            $context = $this->contextCollector->collect($goal);
            $session = $this->findTodaySession($goal);
            $generation = $this->latestGenerationAttempt($goal);
            $this->failStaleRunningAttempt($generation);
            $state = $this->sessionState($session, $generation);

            $entries[] = [
                'program' => $goal,
                'session_state' => $state,
                'generation' => $generation,
                'session' => $session,
                'context' => $context->summary(),
                'reflexes' => $this->dueReflexes($goal),
                'progress' => $this->snapshots($goal),
                'message' => $this->messageFor($state, $session, $generation, $context),
            ];
        }

        if ($repaired) {
            $this->goals->flush();
        }

        return $entries;
    }

    /**
     * @return list<LearningGoalEntity>
     */
    private function activeGoals(WorkspaceEntity $workspace, UserEntity $user): array
    {
        return iterator_to_array($this->goals
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->filterByStatus(GoalStatus::ACTIVE)
            ->sortByCreated(SortDirection::DESC)
            ->setMaxResults(new MaxResults(50)));
    }

    private function findTodaySession(LearningGoalEntity $goal): ?CoachSessionEntity
    {
        $now = new DateTimeImmutable();
        $start = $now->setTime(0, 0);
        $sessions = $this->sessions
            ->filterByGoal($goal)
            ->filterByStatus(CoachSessionStatus::READY)
            ->filterByMinRelevance(self::MIN_RELEVANCE)
            ->generatedBetween($start, $now)
            ->sortByGenerated(SortDirection::DESC);

        foreach ($sessions as $session) {
            if ($this->publicationPolicy->isPublishable($session, self::MIN_RELEVANCE)) {
                return $session;
            }
        }

        return null;
    }

    private function latestGenerationAttempt(LearningGoalEntity $goal): ?CoachGenerationAttemptEntity
    {
        foreach ($this->attempts->filterByGoal($goal)->recentFirst()->slice(0, 1) as $attempt) {
            return $attempt;
        }

        return null;
    }

    private function failStaleRunningAttempt(?CoachGenerationAttemptEntity $generation): void
    {
        if ($generation?->getStatus() !== CoachGenerationStatus::RUNNING) {
            return;
        }

        $timeout = (new DateTimeImmutable())->modify('-' . self::RUNNING_TIMEOUT_MINUTES . ' minutes');
        if ($generation->getStartedAt() > $timeout) {
            return;
        }

        $generation->fail(CoachGenerationReason::PROVIDER_UNAVAILABLE);
        $this->attempts->flush();
    }

    private function sessionState(
        ?CoachSessionEntity $session,
        ?CoachGenerationAttemptEntity $generation
    ): string {
        if ($session !== null) {
            return 'ready';
        }

        return match ($generation?->getStatus()) {
            CoachGenerationStatus::RUNNING => 'preparing',
            CoachGenerationStatus::QUARANTINED => 'blocked',
            CoachGenerationStatus::FAILED => 'failed',
            default => 'no_session',
        };
    }

    private function messageFor(
        string $state,
        ?CoachSessionEntity $session,
        ?CoachGenerationAttemptEntity $generation,
        CoachContext $context
    ): string
    {
        if ($session !== null) {
            $content = $session->getContent();
            $sourceCount = $content['source_count']
                ?? $content['quality_metrics']['source_count']
                ?? count($content['source_snippets'] ?? []);

            if ($sourceCount > 0) {
                return sprintf(
                    $sourceCount > 1
                        ? __('Today’s session draws on %d recent sources.')
                        : __('Today’s session draws on %d recent source.'),
                    $sourceCount
                );
            }

            return sprintf(__('Ready for a new session: %s.'), $session->getTitle());
        }

        if ($generation?->getReason() === CoachGenerationReason::INSUFFICIENT_SOURCES) {
            return __('I can’t find a usable source for this program yet.');
        }

        if ($generation?->getReason() === CoachGenerationReason::QUALITY_REJECTED) {
            if ($context->sourceCount() >= 5 || in_array($context->status(), ['usable', 'strong'], true)) {
                return __('I found sources, but I need to strengthen the session. Try again.');
            }

            return __('I found sources, but the session isn’t reliable enough yet.');
        }

        if ($state === 'no_session' && $context->sourceCount() === 0) {
            return __('I can’t find a usable source for this program yet.');
        }

        return match ($state) {
            'preparing' => __('I’m preparing a reliable session from your recent work.'),
            'blocked' => __('The session isn’t ready yet. I’d rather not give you a rough answer.'),
            'failed' => __('The session couldn’t be prepared right now. You can try again.'),
            default => __('Prepare a first reliable session from your recent work.'),
        };
    }

    /**
     * @return array
     */
    private function dueReflexes(LearningGoalEntity $goal): array
    {
        return iterator_to_array($this->memoryCards
            ->filterByGoal($goal)
            ->dueBefore(new DateTimeImmutable())
            ->nextReviewFirst()
            ->slice(0, 5));
    }

    /**
     * @return array
     */
    private function snapshots(LearningGoalEntity $goal): array
    {
        return iterator_to_array($this->snapshots->filterByGoal($goal));
    }
}
