<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityLearningSourceService;
use Progression\Application\Services\LearningSessionContractValidator;
use Progression\Application\Services\LearningSessionContentGenerator;
use Progression\Application\Services\LearningSessionGenerator;
use Progression\Application\Services\PedagogicalPlanner;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Tests\Support\Fixtures;

final class LearningSessionGeneratorTest extends TestCase
{
    public function testGeneratesV2SessionActivitiesAndMemoryForProjectGoal(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))->setDesiredOutcome('Prioriser un lancement client.');
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le lancement client ADS est en retard et le budget doit etre arbitre.'
        );

        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->expects(self::once())
            ->method('forGoal')
            ->with($goal, null, null)
            ->willReturn([$source]);

        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(CoachSessionEntity $session): bool =>
                    $session->getGoal() === $goal
                    && $session->getSessionType() === 'learning_session.v2'
                    && $session->getContent()['schema_version'] === 'learning_session.v2'
                    && $session->getContent()['coach_type'] === 'project_coach'
                    && $session->getContent()['content_source'] === 'ai'
                    && $session->getContent()['quality_status'] === 'ai_validated'
                    && $session->getContent()['quality_metrics']['source_count'] === 1
            ))
            ->willReturnSelf();
        $sessions->expects(self::once())->method('flush');

        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))
            ->method('add')
            ->with(self::callback(
                fn(LearningActivityEntity $activity): bool =>
                    $activity->getGoal() === $goal
                    && $activity->getSession()->getGoal() === $goal
                    && $activity->getHiddenRubric() !== []
                    && $activity->getType()->value !== 'translation_drill'
            ))
            ->willReturnSelf();

        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(LearningMemoryCardEntity $card): bool =>
                    $card->getGoal() === $goal
                    && $card->getSourceSession() instanceof CoachSessionEntity
                    && $card->getFront() !== ''
            ))
            ->willReturnSelf();
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(fn(array $plan): array => $this->validAiContractWithCost($plan['evidence_ids'] ?? []));

        $session = (new LearningSessionGenerator(
            $sourceService,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        ))->generate($goal);

        self::assertSame('learning_session.v2', $session->getSessionType());
        self::assertSame('project_management', $session->getContent()['goal_type']);
        self::assertContains('project_triage', array_column($session->getContent()['activities'], 'type'));
        self::assertNotContains('translation_drill', array_column($session->getContent()['activities'], 'type'));
    }

    public function testRejectsWeakAiSessionWithoutPersistingUserContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );

        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->expects(self::never())->method('add');
        $sessions->expects(self::never())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::never())->method('add');
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::never())->method('add');
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::exactly(2))
            ->method('generate')
            ->willReturn([
                'schema_version' => 'learning_session.v2',
                'title' => 'Weak AI session',
                'goal_type' => 'project_management',
                'coach_type' => 'project_coach',
                'pedagogical_goal' => 'Weak',
                'domain_context' => 'Project',
                'business_context' => 'Project',
                'difficulty' => 'intermediate',
                'estimated_duration_minutes' => 8,
                'mastery_targets' => [['id' => 'x', 'label' => 'x', 'success_criteria' => ['x']]],
                'activities' => [],
                'memory_seed' => [],
            ]);

        try {
            (new LearningSessionGenerator(
                $sourceService,
                new PedagogicalPlanner(),
                new LearningSessionContractValidator(),
                $sessions,
                $activities,
                $memoryCards,
                $contentGenerator
            ))->generate($goal);
            self::fail('Weak AI sessions must be rejected.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
        }
    }

    public function testRejectsDegradedAiPlannerBeforeGeneratingUserContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Booster ma productivite',
            GoalType::PRODUCTIVITY,
            CoachType::PRODUCTIVITY
        );

        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([]);
        $planner = $this->createMock(PedagogicalPlanner::class);
        $planner->expects(self::once())
            ->method('plan')
            ->willReturn([
                'schema_version' => 'learning_session.v2',
                'goal_id' => (string) $goal->getId(),
                'goal_title' => $goal->getTitle(),
                'goal_type' => 'productivity',
                'coach_type' => 'productivity_coach',
                'difficulty' => 'intermediate',
                'estimated_duration_minutes' => 8,
                'pedagogical_goal' => 'Transformer une charge de travail en prochaine action priorisee.',
                'domain_context' => 'Productivite',
                'business_context' => 'Aucun contexte source recent disponible.',
                'mastery_targets' => [
                    [
                        'id' => 'execution_system',
                        'label' => 'Systeme execution',
                        'success_criteria' => ['Priorite principale explicite.'],
                    ],
                ],
                'allowed_activity_types' => ['diagnostic_probe', 'prioritization_drill', 'final_assessment'],
                'activity_types' => ['diagnostic_probe', 'prioritization_drill', 'final_assessment'],
                'source_snippets' => [],
                'feedback_context' => [],
                'rules' => ['Reject generic answers.', 'Anchor in sources.'],
                'plan_source' => 'fallback',
                'plan_quality_status' => 'degraded_fallback',
                'plan_fallback_reason' => 'ai_unavailable_or_invalid',
            ]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->expects(self::never())->method('add');
        $sessions->expects(self::never())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::never())->method('add');
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::never())->method('add');
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::never())->method('generate');

        try {
            (new LearningSessionGenerator(
                $sourceService,
                $planner,
                new LearningSessionContractValidator(),
                $sessions,
                $activities,
                $memoryCards,
                $contentGenerator
            ))->generate($goal);
            self::fail('Degraded AI planner output must stop generation.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
        }
    }

    public function testRuntimeSourcesAreFilteredByGoalAuthorizationBeforePlanning(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))
            ->setAllowedSourceTypes(['task'])
            ->setExcludedProjectIds(['blocked-project']);
        $allowed = $this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'ALLOWED_RUNTIME_SOURCE budget client a arbitrer.',
            metadata: ['project_id' => 'allowed-project']
        );
        $private = $this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'PRIVATE_RUNTIME_SOURCE must not enter prompt.',
            sensitivityLevel: SensitivityLevel::PRIVATE
        );
        $wrongType = $this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::NOTE,
            'NOTE_RUNTIME_SOURCE must not enter prompt.'
        );
        $blockedProject = $this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'BLOCKED_PROJECT_RUNTIME_SOURCE must not enter prompt.',
            metadata: ['project_id' => 'blocked-project']
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->method('add')->willReturnSelf();
        $sessions->expects(self::once())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))->method('add')->willReturnSelf();
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())->method('add')->willReturnSelf();
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generate')
            ->with(self::callback(function (array $plan): bool {
                $encodedPayload = json_encode($plan, JSON_THROW_ON_ERROR);

                return str_contains($encodedPayload, 'ALLOWED_RUNTIME_SOURCE')
                    && !str_contains($encodedPayload, 'PRIVATE_RUNTIME_SOURCE')
                    && !str_contains($encodedPayload, 'NOTE_RUNTIME_SOURCE')
                    && !str_contains($encodedPayload, 'BLOCKED_PROJECT_RUNTIME_SOURCE');
            }))
            ->willReturnCallback(fn(array $plan): array => $this->validAiContractWithCost($plan['evidence_ids'] ?? []));

        $session = (new LearningSessionGenerator(
            $sourceService,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        ))->generate($goal, runtimeSources: [$allowed, $private, $wrongType, $blockedProject]);

        self::assertSame('ai', $session->getContent()['content_source']);
    }

    public function testRepairsMissingActivityEvidenceIdsBeforeQualityGate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->method('add')->willReturnSelf();
        $sessions->expects(self::once())->method('flush');
        $storedActivities = [];
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))
            ->method('add')
            ->willReturnCallback(function (LearningActivityEntity $activity) use (&$storedActivities, $activities): LearningActivityRepositoryInterface {
                $storedActivities[] = $activity;

                return $activities;
            });
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())->method('add')->willReturnSelf();
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(function (array $plan): array {
                $contract = $this->validAiContractWithCost($plan['evidence_ids'] ?? []);

                foreach ($contract['activities'] as &$activity) {
                    unset($activity['payload']['evidence_ids']);
                }

                return $contract;
            });

        $session = (new LearningSessionGenerator(
            $sourceService,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        ))->generate($goal);

        self::assertSame('ai_validated', $session->getContent()['quality_status']);
        self::assertCount(3, $storedActivities);

        foreach ($storedActivities as $activity) {
            $evidenceIds = $activity->getPayload()['evidence_ids'] ?? [];
            self::assertNotEmpty($evidenceIds);
            self::assertStringStartsWith('task:', $evidenceIds[0]);
        }
    }

    public function testRejectsInventedActivityEvidenceIdsWithoutPersistingContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->expects(self::never())->method('add');
        $sessions->expects(self::never())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::never())->method('add');
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::never())->method('add');
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::exactly(2))
            ->method('generate')
            ->willReturnCallback(function (array $plan): array {
                $contract = $this->validAiContractWithCost($plan['evidence_ids'] ?? []);

                foreach ($contract['activities'] as &$activity) {
                    $activity['payload']['evidence_ids'] = ['invented:evidence'];
                }

                return $contract;
            });

        try {
            (new LearningSessionGenerator(
                $sourceService,
                new PedagogicalPlanner(),
                new LearningSessionContractValidator(),
                $sessions,
                $activities,
                $memoryCards,
                $contentGenerator
            ))->generate($goal);
            self::fail('Invented evidence ids must remain rejected.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
            self::assertSame('missing_evidence_id', $th->diagnostics()['failure_code'] ?? null);
        }
    }

    public function testRejectsAiSessionThatIgnoresAuthorizedSources(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->expects(self::never())->method('add');
        $sessions->expects(self::never())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::never())->method('add');
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::never())->method('add');
        $contract = $this->validAiContractWithCost();
        $contract['activities'] = [
            $this->genericAiActivity('a1', 'diagnostic_probe', 1),
            $this->genericAiActivity('a2', 'project_triage', 2),
            $this->genericAiActivity('a3', 'final_assessment', 3),
        ];
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::exactly(2))
            ->method('generate')
            ->willReturn($contract);

        try {
            (new LearningSessionGenerator(
                $sourceService,
                new PedagogicalPlanner(),
                new LearningSessionContractValidator(),
                $sessions,
                $activities,
                $memoryCards,
                $contentGenerator
            ))->generate($goal);
            self::fail('AI sessions that ignore authorized sources must be rejected.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
        }
    }

    public function testAiSessionStoresKnownCostInQualityMetrics(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->method('add')->willReturnSelf();
        $sessions->expects(self::once())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))->method('add')->willReturnSelf();
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())->method('add')->willReturnSelf();
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(fn(array $plan): array => $this->validAiContractWithCost($plan['evidence_ids'] ?? []));

        $session = (new LearningSessionGenerator(
            $sourceService,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        ))->generate($goal);

        self::assertSame('ai', $session->getContent()['content_source']);
        self::assertSame('ai_validated', $session->getContent()['quality_status']);
        self::assertSame('fallback', $session->getContent()['quality_metrics']['planner_source']);
        self::assertSame('ai_planner_not_configured', $session->getContent()['quality_metrics']['planner_fallback_reason']);
        self::assertNull($session->getContent()['quality_metrics']['planner_ai_cost']);
        self::assertSame(2.25, $session->getContent()['quality_metrics']['ai_cost']);
        self::assertSame(2.25, $session->getContent()['quality_metrics']['total_ai_cost']);
    }

    public function testRetriesSessionGenerationOnceWithQualityFeedback(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->method('add')->willReturnSelf();
        $sessions->expects(self::once())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))->method('add')->willReturnSelf();
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())->method('add')->willReturnSelf();
        $calls = [];
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::exactly(2))
            ->method('generate')
            ->willReturnCallback(function (array $plan) use (&$calls): array {
                $calls[] = $plan;

                if (count($calls) === 1) {
                    $contract = $this->validAiContractWithCost($plan['evidence_ids'] ?? []);
                    $contract['activities'] = [
                        $this->genericAiActivity('a1', 'diagnostic_probe', 1),
                        $this->genericAiActivity('a2', 'project_triage', 2),
                        $this->genericAiActivity('a3', 'final_assessment', 3),
                    ];

                    return $contract;
                }

                return $this->validAiContractWithCost($plan['evidence_ids'] ?? []);
            });

        $generator = new LearningSessionGenerator(
            $sourceService,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        );
        $session = $generator->generate($goal);

        self::assertSame(1, $generator->lastSessionRetryCount());
        self::assertSame(1, $session->getContent()['quality_metrics']['session_retry_count']);
        self::assertSame(1, $calls[1]['retry_attempt']);
        self::assertStringContainsString('Activity payload must be anchored in authorized source evidence', $calls[1]['quality_feedback']);
    }

    public function testAiSessionAddsPlannerAndGenerationCosts(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le budget client doit etre arbitre avant vendredi.'
        );
        $sourceService = $this->createMock(ActivityLearningSourceService::class);
        $sourceService->method('forGoal')->willReturn([$source]);
        $planner = $this->createMock(PedagogicalPlanner::class);
        $planner->expects(self::once())
            ->method('plan')
            ->willReturn([
                'schema_version' => 'learning_session.v2',
                'goal_id' => (string) $goal->getId(),
                'goal_title' => $goal->getTitle(),
                'goal_type' => 'project_management',
                'coach_type' => 'project_coach',
                'difficulty' => 'advanced',
                'estimated_duration_minutes' => 14,
                'pedagogical_goal' => 'Prioriser sous contrainte budget.',
                'domain_context' => 'Gestion de projet',
                'business_context' => 'Budget client a arbitrer.',
                'mastery_targets' => [
                    [
                        'id' => 'project_prioritization',
                        'label' => 'Priorisation projet',
                        'success_criteria' => ['Risque principal identifie.'],
                    ],
                ],
                'allowed_activity_types' => ['diagnostic_probe', 'project_triage', 'final_assessment'],
                'activity_types' => ['diagnostic_probe', 'project_triage', 'final_assessment'],
                'source_snippets' => ['Le budget client doit etre arbitre avant vendredi.'],
                'feedback_context' => [],
                'rules' => ['Reject generic answers.'],
                'plan_source' => 'ai',
                'plan_quality_status' => 'ai_validated',
                'plan_ai_cost' => 0.75,
            ]);
        $sessions = $this->createMock(CoachSessionRepositoryInterface::class);
        $sessions->method('add')->willReturnSelf();
        $sessions->expects(self::once())->method('flush');
        $activities = $this->createMock(LearningActivityRepositoryInterface::class);
        $activities->expects(self::exactly(3))->method('add')->willReturnSelf();
        $memoryCards = $this->createMock(LearningMemoryCardRepositoryInterface::class);
        $memoryCards->expects(self::once())->method('add')->willReturnSelf();
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator->expects(self::once())
            ->method('generate')
            ->willReturnCallback(fn(array $plan): array => $this->validAiContractWithCost($plan['evidence_ids'] ?? []));

        $session = (new LearningSessionGenerator(
            $sourceService,
            $planner,
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator
        ))->generate($goal);

        self::assertSame('ai', $session->getContent()['quality_metrics']['planner_source']);
        self::assertSame('ai_validated', $session->getContent()['quality_metrics']['planner_quality_status']);
        self::assertSame(0.75, $session->getContent()['quality_metrics']['planner_ai_cost']);
        self::assertSame(2.25, $session->getContent()['quality_metrics']['ai_cost']);
        self::assertSame(3.0, $session->getContent()['quality_metrics']['total_ai_cost']);
    }

    /**
     * @return array<string,mixed>
     */
    private function validAiContractWithCost(array $evidenceIds = []): array
    {
        return [
            'schema_version' => 'learning_session.v2',
            'title' => 'Session Project Coach',
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'pedagogical_goal' => 'Prioriser un lancement client.',
            'domain_context' => 'Gestion de projet',
            'business_context' => 'Budget client a arbitrer.',
            'difficulty' => 'intermediate',
            'estimated_duration_minutes' => 8,
            'mastery_targets' => [
                [
                    'id' => 'project_prioritization',
                    'label' => 'Priorisation projet',
                    'success_criteria' => ['Risque principal identifie.'],
                ],
            ],
            'activities' => [
                $this->validAiActivity('a1', 'diagnostic_probe', 1, $evidenceIds),
                $this->validAiActivity('a2', 'project_triage', 2, $evidenceIds),
                $this->validAiActivity('a3', 'final_assessment', 3, $evidenceIds),
            ],
            'memory_seed' => [
                [
                    'front' => 'Que prioriser en premier ?',
                    'back' => 'Le risque qui bloque le jalon client.',
                    'context' => 'Lancement client.',
                ],
            ],
            'ai_cost' => 2.25,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function validAiActivity(string $id, string $type, int $position, array $evidenceIds = []): array
    {
        $interaction = $type === 'project_triage'
            ? [
                'interaction_type' => 'drag_sort',
                'interaction_payload' => [
                    'instruction' => 'Classe ces actions du plus prioritaire au moins prioritaire.',
                    'items' => [
                        ['id' => 'budget', 'label' => 'Arbitrer le budget client'],
                        ['id' => 'jalon', 'label' => 'Securiser le jalon de vendredi'],
                    ],
                ],
            ]
            : [
                'interaction_type' => 'free_text',
                'interaction_payload' => [
                    'placeholder' => 'Redige ta reponse...',
                    'min_length' => 20,
                    'max_length' => 1200,
                    'supporting_points' => ['Une action priorisee avec responsable et echeance.'],
                ],
            ];

        return $interaction + [
            'id' => $id,
            'type' => $type,
            'title' => 'Activite ' . $position,
            'instruction' => 'Produisez une reponse concrete et reliee au contexte client.',
            'interaction_mode' => $interaction['interaction_type'],
            'payload' => [
                'evidence_ids' => $evidenceIds,
                'situation' => 'Le budget client doit etre arbitre avant vendredi.',
                'expected_output' => 'Une action priorisee avec responsable et echeance.',
            ],
            'hidden_rubric' => [
                'criteria' => ['prioritization', 'business_relevance'],
                'minimum_quality_bar' => 'La reponse doit nommer le risque, la priorite et la prochaine action.',
                'reject_if' => ['generic_answer', 'no_priority', 'no_next_action'],
            ],
            'position' => $position,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function genericAiActivity(string $id, string $type, int $position): array
    {
        $interaction = $type === 'project_triage'
            ? [
                'interaction_type' => 'drag_sort',
                'interaction_payload' => [
                    'instruction' => 'Classe ces sujets de reunion par ordre de clarte.',
                    'items' => [
                        ['id' => 'ordre', 'label' => 'Clarifier la prochaine reunion interne'],
                        ['id' => 'roles', 'label' => 'Definir qui anime quel sujet'],
                    ],
                ],
            ]
            : [
                'interaction_type' => 'free_text',
                'interaction_payload' => [
                    'placeholder' => 'Redige ta reponse...',
                    'min_length' => 20,
                    'max_length' => 1200,
                    'supporting_points' => ['Une action priorisee avec responsable et echeance.'],
                ],
            ];

        return $interaction + [
            'id' => $id,
            'type' => $type,
            'title' => 'Activite ' . $position,
            'instruction' => 'Produisez une reponse concrete pour une situation professionnelle.',
            'interaction_mode' => $interaction['interaction_type'],
            'payload' => [
                'situation' => 'Une reunion interne generale manque de clarte.',
                'expected_output' => 'Une action priorisee avec responsable et echeance.',
            ],
            'hidden_rubric' => [
                'criteria' => ['prioritization', 'business_relevance'],
                'minimum_quality_bar' => 'La reponse doit nommer le risque, la priorite et la prochaine action.',
                'reject_if' => ['generic_answer', 'no_priority', 'no_next_action'],
            ],
            'position' => $position,
        ];
    }

    /**
     * @param array<string,mixed>|null $metadata
     */
    private function source(
        mixed $workspace,
        mixed $user,
        ActivityLearningSourceType $type,
        string $text,
        ?string $sourceId = null,
        SensitivityLevel $sensitivityLevel = SensitivityLevel::NORMAL,
        ?array $metadata = null
    ): ActivityLearningSourceEntity {
        return (new ActivityLearningSourceEntity($workspace, $user, $type, $text, $sourceId))
            ->setSensitivityLevel($sensitivityLevel)
            ->setMetadata($metadata);
    }
}
