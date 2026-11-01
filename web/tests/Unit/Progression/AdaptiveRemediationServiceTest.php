<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\AdaptiveRemediationContentGenerator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityRepository;

final class AdaptiveRemediationServiceTest extends TestCase
{
    public function testCreatesAiGeneratedRemediationAfterWeakValidatedAttempt(): void
    {
        [$activity, $attempt, $activities] = $this->attemptFixture();
        $contentGenerator = $this->createMock(AdaptiveRemediationContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generateForAttempt')
            ->with($attempt, 'remediate')
            ->willReturn($this->aiContract());

        $remediation = (new AdaptiveRemediationService($activities, $contentGenerator))
            ->createForAttempt($attempt);
        $stored = iterator_to_array($activities->filterBySession($activity->getSession())->manualOrder());

        self::assertInstanceOf(LearningActivityEntity::class, $remediation);
        self::assertCount(2, $stored);
        self::assertSame('phrase_builder', $stored[1]->getType()->value);
        self::assertSame('ai', $stored[1]->getHiddenRubric()['remediation_content_source']);
        self::assertSame((string) $attempt->getId(), $stored[1]->getHiddenRubric()['source_attempt_id']);
    }

    public function testDoesNotCreateFallbackRemediationWhenAiIsUnavailable(): void
    {
        [$activity, $attempt, $activities] = $this->attemptFixture();

        $remediation = (new AdaptiveRemediationService($activities))
            ->createForAttempt($attempt);

        self::assertNull($remediation);
        self::assertCount(1, $activities->filterBySession($activity->getSession()));
    }

    public function testDoesNotCreateFallbackWhenAiContractIsOutsideCoachScope(): void
    {
        [$activity, $attempt, $activities] = $this->attemptFixture();
        $contentGenerator = $this->createMock(AdaptiveRemediationContentGenerator::class);
        $contentGenerator->method('generateForAttempt')->willReturn($this->aiContract('project_triage'));

        $remediation = (new AdaptiveRemediationService($activities, $contentGenerator))
            ->createForAttempt($attempt);

        self::assertNull($remediation);
        self::assertCount(1, $activities->filterBySession($activity->getSession()));
    }

    public function testManualRetryDoesNotCreateFallbackWhenAiIsUnavailable(): void
    {
        [$activity,, $activities] = $this->attemptFixture();

        $retry = (new AdaptiveRemediationService($activities))
            ->createRetry($activity, 'Trop facile');

        self::assertNull($retry);
        self::assertCount(1, $activities->filterBySession($activity->getSession()));
    }

    /**
     * @return array{LearningActivityEntity, LearningActivityAttemptEntity, InMemoryLearningActivityRepository}
     */
    private function attemptFixture(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux formuler mes messages',
            GoalType::COMMUNICATION,
            CoachType::COMMUNICATION
        );
        $session = new CoachSessionEntity($goal, 'Session Communication Coach', 'learning_session.v2');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::REWRITE_TASK,
            'Relance trop brusque',
            'Reformulez la relance sans braquer le destinataire.',
            'free_text',
            ['situation' => 'Un collegue doit valider un point aujourd hui.'],
            ['criteria' => ['tone', 'clarity']],
            1
        );
        $attempt = new LearningActivityAttemptEntity($activity, 'Faites-le maintenant.');
        $attempt->setEvaluation([
            'schema_version' => 'activity_evaluation.v1',
            'attempt_id' => (string) $attempt->getId(),
            'evaluation_source' => 'ai',
            'quality_status' => 'ai_validated',
            'score' => 38,
            'verdict' => 'remediate',
            'mastery_delta' => ['target_id' => 'communication_tone', 'change' => -0.1],
            'strengths' => [],
            'issues' => [
                [
                    'type' => 'tone',
                    'severity' => 'high',
                    'evidence' => 'La tentative est trop brusque.',
                    'explanation' => 'Le ton doit etre corrige.',
                ],
            ],
            'corrected_answer' => 'Pouvez-vous livrer la reponse aujourd hui, ou me dire ce qui bloque ?',
            'why_it_is_better' => 'La correction garde le contexte et une prochaine etape.',
            'next_step' => ['action' => 'remediate', 'reason' => 'Corriger le ton.'],
        ], 38, LearningEvaluationVerdict::REMEDIATE);

        return [$activity, $attempt, (new InMemoryLearningActivityRepository())->add($activity)];
    }

    /**
     * @return array<string,mixed>
     */
    private function aiContract(string $type = 'phrase_builder'): array
    {
        return [
            'type' => $type,
            'title' => 'Construire une relance ferme et acceptable',
            'instruction' => 'Composez une relance qui conserve l urgence sans accusation.',
            'interaction_mode' => 'free_text',
            'payload' => [
                'situation' => 'Un collegue doit valider un point aujourd hui.',
                'constraints' => ['urgence explicite', 'ton respectueux', 'prochaine etape observable'],
            ],
            'hidden_rubric' => [
                'criteria' => ['tone', 'clarity', 'next_action'],
                'minimum_quality_bar' => 'La relance doit etre utilisable telle quelle.',
                'reject_if' => ['generic_answer', 'wrong_tone', 'no_next_action'],
            ],
            'ai_cost' => 0.42,
        ];
    }
}
