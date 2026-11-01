<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\DeleteLearningGoalRequestHandler;
use Progression\Application\Services\ProgressionDataDeletionService;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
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

final class DeleteLearningGoalRequestHandlerTest extends TestCase
{
    public function testDeletesGoalAndAssociatedPedagogicalData(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $goals = (new InMemoryLearningGoalRepository())->add($goal);
        $sources = new InMemoryActivityLearningSourceRepository();
        $sessions = new InMemoryCoachSessionRepository();
        $feedback = new InMemoryCoachSessionFeedbackRepository();
        $activities = new InMemoryLearningActivityRepository();
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $memoryCards = new InMemoryLearningMemoryCardRepository();
        $snapshots = new InMemoryLearningMasterySnapshotRepository();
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

        $sessions->add($session);
        $activities->add($activity);
        $attempts->add(new LearningActivityAttemptEntity($activity, 'Je traite le risque client.'));
        $memoryCards->add(new LearningMemoryCardEntity($goal, 'Recto', 'Verso', 'Contexte', $session, $activity));

        $response = (new DeleteLearningGoalRequestHandler(
            $goals,
            new ProgressionDataDeletionService(
                $goals,
                $sources,
                $sessions,
                $feedback,
                $activities,
                $attempts,
                $memoryCards,
                $snapshots
            )
        ))->handle($this->request($workspace, $user, (string) $goal->getId()));
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertTrue($json['deleted']);
        self::assertSame(1, $json['goals']);
        self::assertSame(1, $json['sessions']);
        self::assertSame(1, $json['activities']);
        self::assertSame(1, $json['attempts']);
        self::assertSame(1, $json['memory_cards']);
        self::assertSame(0, $goals->filterByWorkspace($workspace)->filterByUser($user)->count());
        self::assertSame(0, $sessions->filterByGoal($goal)->count());
        self::assertSame(0, $activities->filterByGoal($goal)->count());
        self::assertSame(0, $attempts->filterByGoal($goal)->count());
        self::assertSame(0, $memoryCards->filterByGoal($goal)->count());
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user, string $goalId): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', $goalId);
    }
}
