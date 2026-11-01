<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ReadLearningAnalyticsRequestHandler;
use Progression\Application\Services\ActivityEvaluationContentGenerator;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Application\Services\LearningAnalyticsService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningGoalRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ReadLearningAnalyticsRequestHandlerTest extends TestCase
{
    public function testReadsGoalAnalyticsWithoutSensitiveContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $aiSession = (new CoachSessionEntity($goal, 'Session IA', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
            'quality_metrics' => [
                'planner_source' => 'ai',
                'planner_quality_status' => 'ai_validated',
                'planner_ai_cost' => 0.12,
                'ai_cost' => 0.42,
                'total_ai_cost' => 0.54,
            ],
        ]))->setStatus(CoachSessionStatus::COMPLETED);
        $fallbackSession = new CoachSessionEntity($goal, 'Session fallback', 'learning_session.v2', [
            'content_source' => 'fallback',
            'quality_status' => 'degraded_fallback',
            'quality_metrics' => [
                'planner_source' => 'fallback',
                'planner_quality_status' => 'degraded_fallback',
                'planner_fallback_reason' => 'ai_unavailable_or_invalid',
                'fallback_reason' => 'quality_gate_rejected',
            ],
        ]);
        $activity = new LearningActivityEntity(
            $aiSession,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
        $retryActivity = new LearningActivityEntity(
            $aiSession,
            LearningActivityType::PROJECT_TRIAGE,
            'Retry - Triage projet',
            'Reprenez la priorite avec plus de precision.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            [
                'criteria' => ['prioritization'],
                'retry_requested_from_activity_id' => (string) $activity->getId(),
                'remediation_content_source' => 'ai',
                'remediation_ai_cost' => 0.31,
            ],
            2
        );
        $reviewActivity = (new LearningActivityEntity(
            $aiSession,
            LearningActivityType::DECISION_AUDIT,
            'Audit a revoir',
            'Expliquez votre decision avec le risque principal.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['judgment']],
            3
        ))->setStatus(LearningActivityStatus::NEEDS_REVIEW);
        $ignoredActivity = (new LearningActivityEntity(
            $aiSession,
            LearningActivityType::ACTION_PLAN_CHALLENGE,
            'Plan ignore',
            'Produisez un plan d action court.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['execution_quality']],
            4
        ))->setStatus(LearningActivityStatus::IGNORED);
        $sessions = (new InMemoryCoachSessionRepository())
            ->add($aiSession)
            ->add($fallbackSession);
        $activities = (new InMemoryLearningActivityRepository())
            ->add($activity)
            ->add($retryActivity)
            ->add($reviewActivity)
            ->add($ignoredActivity);
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator
            ->method('generate')
            ->willReturnCallback(
                static fn(LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => [
                    'schema_version' => 'activity_evaluation.v1',
                    'attempt_id' => (string) $attempt->getId(),
                    'score' => 36,
                    'verdict' => 'remediate',
                    'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
                    'strengths' => [],
                    'issues' => [
                        [
                            'type' => 'prioritization',
                            'severity' => 'high',
                            'evidence' => 'La priorite est incomplete.',
                            'explanation' => 'La prochaine action doit nommer risque, responsable et echeance.',
                        ],
                    ],
                    'corrected_answer' => 'Priorite: securiser le risque client avec un responsable et une echeance.',
                    'why_it_is_better' => 'La correction rend la prochaine action mesurable et contextualisee.',
                    'next_step' => ['action' => 'remediate', 'reason' => 'La priorisation reste trop vague.'],
                ]
            );
        $aiEvaluator = new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $attempts,
            null,
            $generator,
            remediationService: new AdaptiveRemediationService($activities)
        );
        $fallbackEvaluator = new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            $attempts,
            remediationService: new AdaptiveRemediationService($activities)
        );

        $firstAttempt = $aiEvaluator->submit(
            $activity,
            'Je securise le risque client, je clarifie le responsable du blocage, puis je fixe une echeance de resolution avant de replanifier le reste.'
        );
        $firstAttempt->setEvaluation(
            $firstAttempt->getEvaluationJson() + ['ai_cost' => 0.19],
            $firstAttempt->getScore(),
            $firstAttempt->getVerdict()
        );
        $fallbackEvaluator->submit($activity, 'Je regarde ca.');

        $response = (new ReadLearningAnalyticsRequestHandler(
            (new InMemoryLearningGoalRepository())->add($goal),
            new LearningAnalyticsService($sessions, $activities, $attempts)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('goal_id', (string) $goal->getId())
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('progression_learning_analytics', $json['object']);
        self::assertSame(2, $json['session_count']);
        self::assertSame(2, $json['learning_session_v2_count']);
        self::assertSame(1, $json['ai_session_count']);
        self::assertSame(1, $json['fallback_session_count']);
        self::assertSame(1, $json['ai_planner_session_count']);
        self::assertSame(1, $json['fallback_planner_session_count']);
        self::assertSame(1, $json['degraded_planner_session_count']);
        self::assertSame(['ai_unavailable_or_invalid' => 1], $json['planner_fallback_reasons']);
        self::assertSame(1, $json['quality_rejected_session_count']);
        self::assertSame(0.5, $json['session_completion_rate']);
        self::assertSame(2, $json['attempt_count']);
        self::assertSame(1, $json['ai_evaluation_count']);
        self::assertSame(1, $json['fallback_evaluation_count']);
        self::assertSame(0, $json['remediation_activity_count']);
        self::assertSame(1, $json['retry_activity_count']);
        self::assertSame(1, $json['ai_generated_adaptive_activity_count']);
        self::assertSame(0, $json['fallback_generated_adaptive_activity_count']);
        self::assertSame(1, $json['review_activity_count']);
        self::assertSame(1, $json['ignored_activity_count']);
        self::assertSame(0, $json['remediation_rate']);
        self::assertSame(0.54, $json['known_ai_cost_total']);
        self::assertSame(1, $json['known_ai_cost_session_count']);
        self::assertSame(0.19, $json['known_ai_evaluation_cost_total']);
        self::assertSame(1, $json['known_ai_evaluation_cost_count']);
        self::assertSame(0.31, $json['known_ai_remediation_cost_total']);
        self::assertSame(1, $json['known_ai_remediation_cost_count']);
        self::assertArrayNotHasKey('source_text', $json);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
