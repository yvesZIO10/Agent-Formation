<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluationContentGenerator;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\MasteryTracker;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningMasterySnapshotRepository;

final class MasteryTrackerTest extends TestCase
{
    public function testActivityEvaluationUpdatesMasterySnapshot(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'learning_session.v2');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
        $snapshots = new InMemoryLearningMasterySnapshotRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator
            ->method('generate')
            ->willReturnCallback(
                static fn(LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => [
                    'schema_version' => 'activity_evaluation.v1',
                    'attempt_id' => (string) $attempt->getId(),
                    'score' => 88,
                    'verdict' => 'pass',
                    'mastery_delta' => ['target_id' => 'prioritization', 'change' => 0.16],
                    'strengths' => ['La priorite et la prochaine action sont claires.'],
                    'issues' => [
                        [
                            'type' => 'prioritization',
                            'severity' => 'low',
                            'evidence' => 'Risque client et echeance nommes.',
                            'explanation' => 'Le raisonnement peut encore préciser la dependance.',
                        ],
                    ],
                    'corrected_answer' => 'Je securise le risque client, nomme le responsable et fixe une echeance.',
                    'why_it_is_better' => 'La correction rend la priorite observable et mesurable.',
                    'next_step' => ['action' => 'continue', 'reason' => 'La reponse atteint le seuil.'],
                ]
            );

        $attempt = (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            new InMemoryLearningActivityAttemptRepository(),
            new MasteryTracker($snapshots),
            $generator
        ))->submit(
            $activity,
            'Je securise le risque client, je clarifie le responsable du blocage, puis je fixe une echeance de resolution avant de replanifier le reste.'
        );

        $snapshot = iterator_to_array($snapshots->filterByGoal($goal)->filterByTargetKey('prioritization'))[0] ?? null;

        self::assertNotNull($snapshot);
        self::assertSame('prioritization', $snapshot->getTargetKey());
        self::assertGreaterThan(50, $snapshot->getMasteryScore());
        self::assertSame((string) $attempt->getId(), $snapshot->getEvidence()['attempt_id']);
    }
}
