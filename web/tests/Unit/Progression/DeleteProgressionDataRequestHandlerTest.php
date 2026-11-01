<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\DeleteProgressionDataRequestHandler;
use Progression\Application\Services\ProgressionDataDeletionService;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachSessionFeedbackRating;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryActivityLearningSourceRepository;
use Tests\Support\InMemoryCoachSessionFeedbackRepository;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningGoalRepository;
use Tests\Support\InMemoryLearningMasterySnapshotRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class DeleteProgressionDataRequestHandlerTest extends TestCase
{
    public function testDeletesOnlyCurrentWorkspaceAndUserProgressionData(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $otherGoal = new LearningGoalEntity(
            $otherWorkspace,
            $otherUser,
            'Autre objectif',
            GoalType::SALES,
            CoachType::SALES
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Source autorisee.'
        );
        $otherSource = new ActivityLearningSourceEntity(
            $otherWorkspace,
            $otherUser,
            ActivityLearningSourceType::TASK,
            'Autre source.'
        );
        $goals = (new InMemoryLearningGoalRepository())
            ->add($goal)
            ->add($otherGoal);
        $sources = (new InMemoryActivityLearningSourceRepository())
            ->add($source)
            ->add($otherSource);
        $repos = $this->childRepositories();
        $this->seedPedagogicalData($goal, $repos);
        $this->seedPedagogicalData($otherGoal, $repos);

        $response = (new DeleteProgressionDataRequestHandler($this->deletion($goals, $sources, $repos)))
            ->handle($this->request($workspace, $user));
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertTrue($json['deleted']);
        self::assertSame(1, $json['goals']);
        self::assertSame(1, $json['sources']);
        self::assertSame(1, $json['sessions']);
        self::assertSame(1, $json['feedback']);
        self::assertSame(1, $json['activities']);
        self::assertSame(1, $json['attempts']);
        self::assertSame(1, $json['memory_cards']);
        self::assertSame(1, $json['mastery_snapshots']);
        self::assertSame(0, $goals->filterByWorkspace($workspace)->filterByUser($user)->count());
        self::assertSame(1, $goals->filterByWorkspace($otherWorkspace)->filterByUser($otherUser)->count());
        self::assertSame(0, $sources->filterByWorkspace($workspace)->filterByUser($user)->count());
        self::assertSame(1, $sources->filterByWorkspace($otherWorkspace)->filterByUser($otherUser)->count());
        self::assertSame(0, $repos['sessions']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['sessions']->filterByGoal($otherGoal)->count());
        self::assertSame(0, $repos['feedback']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['feedback']->filterByGoal($otherGoal)->count());
        self::assertSame(0, $repos['activities']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['activities']->filterByGoal($otherGoal)->count());
        self::assertSame(0, $repos['attempts']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['attempts']->filterByGoal($otherGoal)->count());
        self::assertSame(0, $repos['memoryCards']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['memoryCards']->filterByGoal($otherGoal)->count());
        self::assertSame(0, $repos['snapshots']->filterByGoal($goal)->count());
        self::assertSame(1, $repos['snapshots']->filterByGoal($otherGoal)->count());
    }

    /**
     * @return array{
     *     sessions: InMemoryCoachSessionRepository,
     *     feedback: InMemoryCoachSessionFeedbackRepository,
     *     activities: InMemoryLearningActivityRepository,
     *     attempts: InMemoryLearningActivityAttemptRepository,
     *     memoryCards: InMemoryLearningMemoryCardRepository,
     *     snapshots: InMemoryLearningMasterySnapshotRepository
     * }
     */
    private function childRepositories(): array
    {
        return [
            'sessions' => new InMemoryCoachSessionRepository(),
            'feedback' => new InMemoryCoachSessionFeedbackRepository(),
            'activities' => new InMemoryLearningActivityRepository(),
            'attempts' => new InMemoryLearningActivityAttemptRepository(),
            'memoryCards' => new InMemoryLearningMemoryCardRepository(),
            'snapshots' => new InMemoryLearningMasterySnapshotRepository(),
        ];
    }

    /**
     * @param array{
     *     sessions: InMemoryCoachSessionRepository,
     *     feedback: InMemoryCoachSessionFeedbackRepository,
     *     activities: InMemoryLearningActivityRepository,
     *     attempts: InMemoryLearningActivityAttemptRepository,
     *     memoryCards: InMemoryLearningMemoryCardRepository,
     *     snapshots: InMemoryLearningMasterySnapshotRepository
     * } $repos
     */
    private function seedPedagogicalData(LearningGoalEntity $goal, array $repos): void
    {
        $session = new CoachSessionEntity($goal, 'Session test', 'learning_session.v2');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Projet bloque.'],
            ['criteria' => ['prioritization']],
            1
        );

        $repos['sessions']->add($session);
        $repos['feedback']->add(new CoachSessionFeedbackEntity($session, CoachSessionFeedbackRating::USEFUL));
        $repos['activities']->add($activity);
        $repos['attempts']->add(new LearningActivityAttemptEntity($activity, 'Je traite le risque client.'));
        $repos['memoryCards']->add(new LearningMemoryCardEntity($goal, 'Recto', 'Verso', 'Contexte', $session, $activity));
        $repos['snapshots']->add(new LearningMasterySnapshotEntity($goal, 'prioritization', 'Priorisation', 42));
    }

    /**
     * @param array{
     *     sessions: InMemoryCoachSessionRepository,
     *     feedback: InMemoryCoachSessionFeedbackRepository,
     *     activities: InMemoryLearningActivityRepository,
     *     attempts: InMemoryLearningActivityAttemptRepository,
     *     memoryCards: InMemoryLearningMemoryCardRepository,
     *     snapshots: InMemoryLearningMasterySnapshotRepository
     * } $repos
     */
    private function deletion(
        InMemoryLearningGoalRepository $goals,
        InMemoryActivityLearningSourceRepository $sources,
        array $repos
    ): ProgressionDataDeletionService {
        return new ProgressionDataDeletionService(
            $goals,
            $sources,
            $repos['sessions'],
            $repos['feedback'],
            $repos['activities'],
            $repos['attempts'],
            $repos['memoryCards'],
            $repos['snapshots']
        );
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
