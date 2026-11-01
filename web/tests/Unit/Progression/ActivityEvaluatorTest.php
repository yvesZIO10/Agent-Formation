<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Application\Services\ActivityEvaluationContentGenerator;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluationQualityGate;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\MasteryTracker;
use Progression\Application\Services\MemoryCardService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningMasterySnapshotRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;

final class ActivityEvaluatorTest extends TestCase
{
    public function testSubmitStoresFallbackEvaluationWithoutCompletingActivity(): void
    {
        $activity = $this->projectTriageActivity(['criteria' => ['prioritization', 'business_relevance']]);
        $repo = new InMemoryLearningActivityAttemptRepository();

        $attempt = (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $repo
        ))->submit(
            $activity,
            'Je securise le risque client, je clarifie le responsable du blocage, puis je fixe une echeance de resolution avant de replanifier le reste.'
        );

        self::assertSame(LearningActivityStatus::STARTED, $activity->getStatus());
        self::assertSame($activity, $attempt->getActivity());
        self::assertNull($attempt->getScore());
        self::assertNull($attempt->getVerdict());
        self::assertSame('activity_evaluation.v1', $attempt->getEvaluationJson()['schema_version']);
        self::assertSame('fallback', $attempt->getEvaluationJson()['evaluation_source']);
        self::assertSame('degraded_fallback', $attempt->getEvaluationJson()['quality_status']);
        self::assertSame('ai_evaluator_not_configured', $attempt->getEvaluationJson()['fallback_reason']);
        self::assertArrayNotHasKey('issues', $attempt->getEvaluationJson());
        self::assertArrayNotHasKey('corrected_answer', $attempt->getEvaluationJson());
        self::assertCount(1, $repo->filterByActivity($activity));
    }

    public function testFallbackEvaluationDoesNotCreateMasteryRemediationOrMemory(): void
    {
        $activity = $this->projectTriageActivity(['criteria' => ['prioritization', 'business_relevance']]);
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $activities = (new InMemoryLearningActivityRepository())->add($activity);
        $memoryCards = new InMemoryLearningMemoryCardRepository();
        $snapshots = new InMemoryLearningMasterySnapshotRepository();

        (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $attempts,
            new MasteryTracker($snapshots),
            remediationService: new AdaptiveRemediationService($activities),
            memoryCardService: new MemoryCardService($memoryCards)
        ))->submit($activity, 'Je relance Yves.');

        self::assertSame(LearningActivityStatus::STARTED, $activity->getStatus());
        self::assertCount(1, $attempts->filterByActivity($activity));
        self::assertCount(1, $activities->filterBySession($activity->getSession()));
        self::assertCount(0, $memoryCards->filterByGoal($activity->getGoal()));
        self::assertCount(0, $snapshots->filterByGoal($activity->getGoal()));
    }

    public function testSubmitUsesAiEvaluationWhenAvailable(): void
    {
        $activity = $this->projectTriageActivity();
        $repo = new InMemoryLearningActivityAttemptRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(
                fn (LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => $this->validAiEvaluation((string) $attempt->getId())
            );

        $attempt = (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $repo,
            null,
            $generator
        ))->submit($activity, 'Je traite le blocage client maintenant.');

        self::assertSame(91, $attempt->getScore());
        self::assertSame('Correction IA operationnelle.', $attempt->getEvaluationJson()['corrected_answer']);
        self::assertSame('ai', $attempt->getEvaluationJson()['evaluation_source']);
        self::assertSame('ai_validated', $attempt->getEvaluationJson()['quality_status']);
        self::assertNull($attempt->getEvaluationJson()['fallback_reason']);
    }

    public function testSubmitRejectsAiEvaluationForAnotherAttempt(): void
    {
        $activity = $this->projectTriageActivity();
        $repo = new InMemoryLearningActivityAttemptRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(fn (): array => $this->validAiEvaluation('not-the-current-attempt'));

        $attempt = (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $repo,
            null,
            $generator
        ))->submit($activity, 'Je traite le blocage client maintenant.');

        self::assertSame('fallback', $attempt->getEvaluationJson()['evaluation_source']);
        self::assertSame('degraded_fallback', $attempt->getEvaluationJson()['quality_status']);
        self::assertSame('quality_gate_rejected', $attempt->getEvaluationJson()['fallback_reason']);
    }

    public function testSubmitRejectsAiPassWithWeakScore(): void
    {
        $activity = $this->projectTriageActivity();
        $repo = new InMemoryLearningActivityAttemptRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(
                fn (LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => $this->validAiEvaluation(
                    (string) $attempt->getId(),
                    ['score' => 42]
                )
            );

        $attempt = (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $repo,
            null,
            $generator
        ))->submit($activity, 'Je traite le blocage client maintenant.');

        self::assertSame('fallback', $attempt->getEvaluationJson()['evaluation_source']);
        self::assertSame('quality_gate_rejected', $attempt->getEvaluationJson()['fallback_reason']);
    }

    public function testQualityGateRejectsPassWithHighSeverityIssue(): void
    {
        $activity = $this->projectTriageActivity();
        $attempt = new LearningActivityAttemptEntity(
            $activity,
            'Je securise le risque client, je clarifie le responsable du blocage, puis je fixe une echeance.'
        );
        $evaluation = $this->validAiEvaluation((string) $attempt->getId(), [
            'issues' => [
                [
                    'type' => 'prioritization',
                    'severity' => 'high',
                    'evidence' => 'blocage client',
                    'explanation' => 'Le risque principal reste insuffisamment traite.',
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pass verdict cannot contain high severity issues.');

        (new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
    }

    public function testQualityGateRejectsNonPassingEvaluationWithoutExplicitIssue(): void
    {
        $activity = $this->projectTriageActivity();
        $attempt = new LearningActivityAttemptEntity(
            $activity,
            'Je traite le blocage client maintenant.'
        );
        $evaluation = $this->validAiEvaluation((string) $attempt->getId(), [
            'score' => 62,
            'verdict' => 'remediate',
            'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
            'issues' => [],
            'corrected_answer' => 'Je nomme le risque client, je fixe le responsable et je pose une echeance avant de replanifier.',
            'why_it_is_better' => 'La correction explicite le probleme et rend la prochaine action verifiable.',
            'next_step' => ['action' => 'remediate', 'reason' => 'Le raisonnement de priorisation doit etre precise.'],
        ]);
        $evaluation['issues'] = [];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Non-passing evaluations must identify at least one issue.');

        (new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
    }

    public function testQualityGateRejectsNonPassingEvaluationWithRepeatedAnswerAsCorrection(): void
    {
        $activity = $this->projectTriageActivity();
        $attempt = new LearningActivityAttemptEntity(
            $activity,
            'Je traite le blocage client maintenant.'
        );
        $evaluation = $this->validAiEvaluation((string) $attempt->getId(), [
            'score' => 58,
            'verdict' => 'retry',
            'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
            'issues' => [
                [
                    'type' => 'prioritization',
                    'severity' => 'medium',
                    'evidence' => 'blocage client',
                    'explanation' => 'La reponse ne dit pas comment le risque sera traite ni sous quel delai.',
                ],
            ],
            'corrected_answer' => '  Je traite le blocage client maintenant.  ',
            'why_it_is_better' => 'La correction devrait apporter un delai et une responsabilite mesurable.',
            'next_step' => ['action' => 'retry', 'reason' => 'Reprendre avec un delai et un responsable.'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Non-passing evaluations must provide a correction different from the submitted answer.');

        (new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
    }

    public function testQualityGateRejectsNonPassingCorrectionDetachedFromActivityContext(): void
    {
        $activity = $this->projectTriageActivity();
        $attempt = new LearningActivityAttemptEntity(
            $activity,
            'Je traite le blocage client maintenant.'
        );
        $evaluation = $this->validAiEvaluation((string) $attempt->getId(), [
            'score' => 58,
            'verdict' => 'retry',
            'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
            'issues' => [
                [
                    'type' => 'prioritization',
                    'severity' => 'medium',
                    'evidence' => 'blocage client',
                    'explanation' => 'La reponse ne dit pas comment le risque sera traite ni sous quel delai.',
                ],
            ],
            'corrected_answer' => 'Adoptez une formulation plus claire avec une prochaine action mesurable.',
            'why_it_is_better' => 'La correction ajoute une structure, mais elle reste detachee du contexte source.',
            'next_step' => ['action' => 'retry', 'reason' => 'Reprendre avec un delai et un responsable.'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('anchored in the activity context');

        (new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
    }

    public function testQualityGateRejectsMasteryTargetOutsideSessionTargets(): void
    {
        $activity = $this->projectTriageActivity(
            ['criteria' => ['prioritization']],
            ['project_prioritization']
        );
        $attempt = new LearningActivityAttemptEntity(
            $activity,
            'Je traite le blocage client maintenant.'
        );
        $evaluation = $this->validAiEvaluation((string) $attempt->getId(), [
            'mastery_delta' => ['target_id' => 'unrelated_target', 'change' => 0.15],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mastery target is not part of the session');

        (new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
    }

    /**
     * @param array<string,mixed> $hiddenRubric
     * @param array<int,string> $masteryTargetIds
     */
    private function projectTriageActivity(
        array $hiddenRubric = ['criteria' => ['prioritization']],
        array $masteryTargetIds = []
    ): LearningActivityEntity {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity(
            $goal,
            'Session Project Coach',
            'learning_session.v2',
            $masteryTargetIds === []
                ? null
                : [
                    'mastery_targets' => array_map(
                        static fn(string $id): array => [
                            'id' => $id,
                            'label' => $id,
                            'success_criteria' => ['Critere mesurable.'],
                        ],
                        $masteryTargetIds
                    ),
                ]
        );

        return new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            $hiddenRubric,
            1
        );
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function validAiEvaluation(string $attemptId, array $overrides = []): array
    {
        return array_replace_recursive([
            'schema_version' => 'activity_evaluation.v1',
            'attempt_id' => $attemptId,
            'score' => 91,
            'verdict' => 'pass',
            'mastery_delta' => ['target_id' => 'prioritization', 'change' => 0.15],
            'strengths' => ['Priorite claire.'],
            'issues' => [
                [
                    'type' => 'prioritization',
                    'severity' => 'low',
                    'evidence' => 'client',
                    'explanation' => 'Reste a preciser le delai.',
                ],
            ],
            'corrected_answer' => 'Correction IA operationnelle.',
            'why_it_is_better' => 'Plus actionnable et mesurable.',
            'next_step' => ['action' => 'continue', 'reason' => 'OK'],
        ], $overrides);
    }
}
