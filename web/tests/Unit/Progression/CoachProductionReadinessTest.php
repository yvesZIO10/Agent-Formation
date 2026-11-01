<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Ai\Application\Services\EditorDocumentFormatter;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Laminas\Diactoros\Uri;
use Billing\Domain\ValueObjects\Title;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\ProgressionAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Progression\GenerateCoachSessionRequestHandler;
use Presentation\RequestHandlers\Api\Progression\GetCoachTodayRequestHandler;
use Presentation\RequestHandlers\Api\Progression\UpdateCoachSessionRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Application\Services\ActivityLearningSourceService;
use Progression\Application\Services\AttemptPublicationPolicy;
use Progression\Application\Services\CoachContextCollector;
use Progression\Application\Services\CoachDocumentLearningSourceCollector;
use Progression\Application\Services\CoachEvidencePackBuilder;
use Progression\Application\Services\CoachGenerationService;
use Progression\Application\Services\LearningSessionContentGenerator;
use Progression\Application\Services\LearningSessionContractValidator;
use Progression\Application\Services\LearningSessionGenerator;
use Progression\Application\Services\LearningSessionQualityGate;
use Progression\Application\Services\PedagogicalPlanner;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Application\Services\CoachReadinessMetrics;
use Progression\Application\Services\ConversationLearningSourceCollector;
use Progression\Application\Services\WorkFolderItemLearningSourceCollector;
use Progression\Application\Services\WorkFolderProjectLearningSourceCollector;
use Progression\Application\Services\WorkFolderTaskLearningSourceCollector;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryActivityLearningSourceRepository;
use Tests\Support\InMemoryCoachGenerationAttemptRepository;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningGoalRepository;
use Tests\Support\InMemoryLearningMasterySnapshotRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class CoachProductionReadinessTest extends TestCase
{
    public function testPublicationPolicyRejectsFallbackAndAcceptsValidatedAiSession(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $policy = new CoachPublicationPolicy();

        $fallback = (new CoachSessionEntity($goal, 'Fallback', 'learning_session.v2', [
            'content_source' => 'fallback',
            'quality_status' => 'degraded_fallback',
        ]))->setRelevanceScore(85);

        $ai = (new CoachSessionEntity($goal, 'AI', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
        ]))->setRelevanceScore(85);

        self::assertFalse($policy->isPublishable($fallback));
        self::assertTrue($policy->isPublishable($ai));
    }

    public function testCoachTodayReturnsSeparateProgramsAndHidesFallbackSession(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $fallbackGoal = $this->goal($workspace, $user, 'Fallback goal');
        $readyGoal = $this->goal($workspace, $user, 'Ready goal');

        $fallbackSession = (new CoachSessionEntity($fallbackGoal, 'Fallback lesson', 'learning_session.v2', [
            'content_source' => 'fallback',
            'quality_status' => 'degraded_fallback',
        ]))->setRelevanceScore(85);
        $readySession = (new CoachSessionEntity($readyGoal, 'Reliable lesson', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
        ]))->setRelevanceScore(85);

        $response = (new GetCoachTodayRequestHandler(
            (new InMemoryLearningGoalRepository())->add($fallbackGoal)->add($readyGoal),
            (new InMemoryCoachSessionRepository())->add($fallbackSession)->add($readySession),
            new InMemoryCoachGenerationAttemptRepository(),
            new InMemoryLearningMemoryCardRepository(),
            new InMemoryLearningMasterySnapshotRepository(),
            new CoachPublicationPolicy(),
            $this->emptyCoachContextCollector()
        ))->handle($this->request($workspace, $user));

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $programsById = [];
        foreach ($json['programs'] as $entry) {
            $programsById[$entry['program']['id']] = $entry;
        }

        self::assertCount(2, $json['programs']);
        self::assertArrayNotHasKey('program', $json);
        self::assertSame('ready', $programsById[(string) $readyGoal->getId()]['session_state']);
        self::assertSame('no_session', $programsById[(string) $fallbackGoal->getId()]['session_state']);
        self::assertNull($programsById[(string) $fallbackGoal->getId()]['session']);
    }

    public function testCoachTodayNoSessionWithContextUsesProgramPreparationMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user, 'Programme avec contexte');
        $sources = (new InMemoryActivityLearningSourceRepository())->add(new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::DOCUMENT,
            'Le livrable client est bloque et demande une prochaine action mesurable.',
            'doc-1'
        ));

        $response = (new GetCoachTodayRequestHandler(
            (new InMemoryLearningGoalRepository())->add($goal),
            new InMemoryCoachSessionRepository(),
            new InMemoryCoachGenerationAttemptRepository(),
            new InMemoryLearningMemoryCardRepository(),
            new InMemoryLearningMasterySnapshotRepository(),
            new CoachPublicationPolicy(),
            $this->coachContextCollector($sources)
        ))->handle($this->request($workspace, $user));

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('no_session', $json['programs'][0]['session_state']);
        self::assertSame(
            'Prepare a first reliable session from your recent work.',
            $json['programs'][0]['message']
        );
    }

    public function testWorkFolderCollectorsOnlyUseCurrentUserSources(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $other = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('User'));
        $goal = $this->goal($workspace, $user)->setAllowedSourceTypes([
            ActivityLearningSourceType::TASK->value,
            ActivityLearningSourceType::NOTE->value,
            ActivityLearningSourceType::PROJECT->value,
        ]);

        $ownFolder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Own project', $user))->setSummary('Owned project context');
        $otherFolder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Other project', $other))->setSummary('Other project context');
        $document = Fixtures::document($workspace, $user, 'Task doc');

        $ownTask = new WorkFolderTaskEntity($ownFolder, 'Own task', $document, $user);
        $otherTask = new WorkFolderTaskEntity($ownFolder, 'Other task', $document, $other);
        $ownItem = (new WorkFolderItemEntity($ownFolder, WorkFolderItemType::NOTE, 'Own note', $user))->setBody('Owned note body');
        $otherItem = (new WorkFolderItemEntity($ownFolder, WorkFolderItemType::NOTE, 'Other note', $other))->setBody('Other note body');

        $taskSources = (new WorkFolderTaskLearningSourceCollector(
            (new InMemoryWorkFolderTaskRepository())->add($ownTask)->add($otherTask)
        ))->collect($goal);
        $itemSources = (new WorkFolderItemLearningSourceCollector(
            (new InMemoryWorkFolderItemRepository())->add($ownItem)->add($otherItem)
        ))->collect($goal);
        $projectSources = (new WorkFolderProjectLearningSourceCollector(
            (new InMemoryWorkFolderRepository())->add($ownFolder)->add($otherFolder)
        ))->collect($goal);

        self::assertCount(1, $taskSources);
        self::assertSame('Own task', $taskSources[0]->getSourceTitle());
        self::assertCount(1, $itemSources);
        self::assertSame('Own note', $itemSources[0]->getSourceTitle());
        self::assertCount(1, $projectSources);
        self::assertSame('Own project', $projectSources[0]->getSourceTitle());
    }

    public function testPrepareProgramReturnsPublishedCoachSessionWithoutTechnicalFields(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $session = (new CoachSessionEntity($goal, 'Séance fiable', 'learning_session.v2', [
            'schema_version' => 'learning_session.v2',
            'title' => 'Séance fiable',
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
            'prompt_payload' => ['private' => true],
            'quality_metrics' => ['source_count' => 1],
            'fallback_reason' => null,
            'activities' => [],
            'memory_seed' => [],
        ]))->setRelevanceScore(85);
        $activity = $this->activity($session);
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::once())
            ->method('generate')
            ->willReturn($session);

        $response = (new GenerateCoachSessionRequestHandler(
            $this->validator(),
            (new InMemoryLearningGoalRepository())->add($goal),
            (new InMemoryLearningActivityRepository())->add($activity),
            new InMemoryLearningMemoryCardRepository(),
            $generation,
            new CoachPublicationPolicy()
        ))->handle($this->request($workspace, $user)
            ->withAttribute('goal_id', (string) $goal->getId())
            ->withParsedBody(['trigger' => 'manual']));

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('coach_session', $json['object']);
        self::assertArrayNotHasKey('session_type', $json);
        self::assertArrayNotHasKey('status', $json);
        self::assertArrayNotHasKey('content_source', $json['content']);
        self::assertArrayNotHasKey('quality_status', $json['content']);
        self::assertArrayNotHasKey('prompt_payload', $json['content']);
        self::assertArrayNotHasKey('quality_metrics', $json['content']);
        self::assertArrayNotHasKey('type', $json['activities'][0]);
        self::assertArrayNotHasKey('status', $json['activities'][0]);
    }

    public function testPrepareProgramQualityRejectionReturnsClearProductState(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::once())
            ->method('generate')
            ->willThrowException(new CoachSessionGenerationFailedException(
                CoachGenerationReason::QUALITY_REJECTED,
                'Pedagogical plan business_context is too vague.'
            ));

        $response = (new GenerateCoachSessionRequestHandler(
            $this->validator(),
            (new InMemoryLearningGoalRepository())->add($goal),
            new InMemoryLearningActivityRepository(),
            new InMemoryLearningMemoryCardRepository(),
            $generation,
            new CoachPublicationPolicy()
        ))->handle($this->request($workspace, $user)
            ->withAttribute('goal_id', (string) $goal->getId())
            ->withParsedBody(['trigger' => 'manual']));
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('coach_generation_state', $json['object']);
        self::assertSame('blocked', $json['status']);
        self::assertSame('quality_rejected', $json['reason']);
        self::assertStringContainsString('isn’t reliable enough yet', $json['message']);
    }

    public function testSessionCannotCompleteWithoutValidatedAttempts(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $session = (new CoachSessionEntity($goal, 'Reliable lesson', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
        ]))->setStatus(CoachSessionStatus::STARTED);
        $activity = $this->activity($session);
        $sessions = (new InMemoryCoachSessionRepository())->add($session);
        $activities = (new InMemoryLearningActivityRepository())->add($activity);
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $handler = new UpdateCoachSessionRequestHandler(
            $this->validator(),
            $sessions,
            $activities,
            new InMemoryLearningMemoryCardRepository(),
            $attempts,
            new AttemptPublicationPolicy()
        );

        $this->expectException(ValidationException::class);
        $handler->handle($this->request($workspace, $user)
            ->withAttribute('id', (string) $session->getId())
            ->withUri(new Uri('/api/coach/sessions/' . $session->getId() . '/complete')));
    }

    public function testSessionCompletesWithValidatedAttempts(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $session = (new CoachSessionEntity($goal, 'Reliable lesson', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
        ]))->setStatus(CoachSessionStatus::STARTED);
        $activity = $this->activity($session);
        $attempt = (new LearningActivityAttemptEntity($activity, 'Answer'))->setEvaluation([
            'schema_version' => 'activity_evaluation.v1',
            'evaluation_source' => 'ai',
            'quality_status' => 'ai_validated',
            'verdict' => 'pass',
        ], 82, LearningEvaluationVerdict::PASS);

        $response = (new UpdateCoachSessionRequestHandler(
            $this->validator(),
            (new InMemoryCoachSessionRepository())->add($session),
            (new InMemoryLearningActivityRepository())->add($activity),
            new InMemoryLearningMemoryCardRepository(),
            (new InMemoryLearningActivityAttemptRepository())->add($attempt),
            new AttemptPublicationPolicy()
        ))->handle($this->request($workspace, $user)
            ->withAttribute('id', (string) $session->getId())
            ->withUri(new Uri('/api/coach/sessions/' . $session->getId() . '/complete')));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(CoachSessionStatus::COMPLETED, $session->getStatus());
    }

    public function testProgressionAccessControlRejectsDisabledCoachPlan(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('No Coach'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['coach' => ['is_enabled' => false]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        self::assertFalse((new ProgressionAccessControl())->isGranted(
            Permission::PROGRESSION_READ,
            $user,
            $workspace
        ));
    }

    public function testCoachApiRejectsWhenCoachIsDisabledGlobally(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $handler = new GetCoachTodayRequestHandler(
            new InMemoryLearningGoalRepository(),
            new InMemoryCoachSessionRepository(),
            new InMemoryCoachGenerationAttemptRepository(),
            new InMemoryLearningMemoryCardRepository(),
            new InMemoryLearningMasterySnapshotRepository(),
            new CoachPublicationPolicy(),
            $this->emptyCoachContextCollector(),
            false
        );

        $this->expectException(HttpException::class);
        $this->expectExceptionCode(403);
        $handler->handle($this->request($workspace, $user));
    }

    public function testReadinessMetricsMathUsesStableLaunchThresholds(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $goal = new LearningGoalEntity($workspace, $user, 'QA readiness', GoalType::PROJECT_MANAGEMENT, CoachType::PROJECT);

        for ($index = 0; $index < 20; $index++) {
            $attempt = (new CoachGenerationAttemptEntity($goal, CoachGenerationTrigger::MANUAL))
                ->captureContext([
                    'eligible_source_count' => 6,
                    'source_type_counts' => ['document' => 4, 'task' => 2],
                    'status' => 'usable',
                ])
                ->captureEvidencePack([
                    'evidence_count' => 6,
                    'evidence_type_counts' => ['document' => 4, 'task' => 2],
                ]);

            if ($index < 16) {
                $session = (new CoachSessionEntity($goal, 'Session fiable', 'learning_session.v2', [
                    'content_source' => 'ai',
                    'quality_status' => 'ai_validated',
                ]))->setRelevanceScore(90);
                $attempt->publish($session);
            } else {
                $attempt
                    ->recordQualityRejection('business_context_not_evidenced', 'Plan not anchored enough.')
                    ->quarantine(CoachGenerationReason::QUALITY_REJECTED);
            }

            $attempts->add($attempt);
        }

        $snapshot = (new CoachReadinessMetrics($attempts))->snapshot();

        self::assertSame(20, $snapshot['usable_context_attempt_count']);
        self::assertSame(80.0, $snapshot['usable_context_success_rate']);
        self::assertSame(0, $snapshot['fallback_published_count']);
        self::assertSame(100.0, $snapshot['stable_failure_rate']);
        self::assertTrue($snapshot['launch_threshold_success']);
        self::assertTrue($snapshot['launch_ready']);
        self::assertSame([], $snapshot['launch_blockers']);
    }

    public function testSalesReadinessUsesTwentyRealisticQaScenariosThroughGenerationPipeline(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $sourceRepo = new InMemoryActivityLearningSourceRepository();
        $activities = new InMemoryLearningActivityRepository();
        $memoryCards = new InMemoryLearningMemoryCardRepository();
        $scenarios = [
            ['Document seul - priorisation hebdo', GoalType::PROJECT_MANAGEMENT, CoachType::PROJECT, ['document' => 7]],
            ['Document seul - rituel productivite', GoalType::PRODUCTIVITY, CoachType::PRODUCTIVITY, ['document' => 6]],
            ['Taches seules - suivi client', GoalType::CUSTOMER_SUCCESS, CoachType::CUSTOMER_SUCCESS, ['task' => 8]],
            ['Taches seules - pipeline commercial', GoalType::SALES, CoachType::SALES, ['task' => 9]],
            ['Conversations seules - cadrage strategie', GoalType::STRATEGY, CoachType::STRATEGY, ['ai_conversation' => 6]],
            ['Conversations seules - communication', GoalType::COMMUNICATION, CoachType::COMMUNICATION, ['ai_conversation' => 7]],
            ['Mix complet - management projet', GoalType::PROJECT_MANAGEMENT, CoachType::PROJECT, ['document' => 4, 'task' => 3, 'project' => 2]],
            ['Mix complet - anglais pro', GoalType::PROFESSIONAL_ENGLISH, CoachType::ENGLISH, ['document' => 3, 'note' => 2, 'ai_conversation' => 3]],
            ['Notes seules - leadership', GoalType::LEADERSHIP, CoachType::LEADERSHIP, ['note' => 6]],
            ['Projets seuls - strategie', GoalType::STRATEGY, CoachType::STRATEGY, ['project' => 5]],
            ['Documents et taches - productivite', GoalType::PRODUCTIVITY, CoachType::PRODUCTIVITY, ['document' => 5, 'task' => 4]],
            ['Documents et notes - competence metier', GoalType::JOB_SKILLS, CoachType::SKILL, ['document' => 4, 'note' => 3]],
            ['Projet et conversations - succes client', GoalType::CUSTOMER_SUCCESS, CoachType::CUSTOMER_SUCCESS, ['project' => 3, 'ai_conversation' => 3]],
            ['Taches et notes - commercial', GoalType::SALES, CoachType::SALES, ['task' => 5, 'note' => 2]],
            ['Mix faible mais utilisable - communication', GoalType::COMMUNICATION, CoachType::COMMUNICATION, ['document' => 2, 'task' => 2, 'note' => 1]],
            ['Mix faible mais utilisable - leadership', GoalType::LEADERSHIP, CoachType::LEADERSHIP, ['document' => 2, 'project' => 2, 'note' => 1]],
            ['Contexte rejet qualite - plan vague', GoalType::PROJECT_MANAGEMENT, CoachType::PROJECT, ['document' => 5, 'task' => 2]],
            ['Contexte rejet qualite - preuve non citee', GoalType::PRODUCTIVITY, CoachType::PRODUCTIVITY, ['document' => 5, 'ai_conversation' => 1]],
            ['Contexte rejet qualite - activite passive', GoalType::STRATEGY, CoachType::STRATEGY, ['project' => 4, 'note' => 2]],
            ['Contexte rejet qualite - hors programme', GoalType::PROFESSIONAL_ENGLISH, CoachType::ENGLISH, ['document' => 6, 'task' => 1]],
        ];
        $badTitles = array_map(
            static fn(array $scenario): string => $scenario[0],
            array_slice($scenarios, 16)
        );
        $contentGenerator = new class($badTitles) extends LearningSessionContentGenerator {
            /** @param list<string> $badTitles */
            public function __construct(private array $badTitles)
            {
            }

            public function generate(array $plan, ?\Progression\Domain\Entities\LearningGoalEntity $goal = null): ?array
            {
                $isBad = in_array((string) ($plan['goal_title'] ?? ''), $this->badTitles, true);
                $sourceText = $isBad
                    ? 'Une reunion interne generale manque de clarte.'
                    : $this->sourceText($plan);

                return (new LearningSessionContractValidator())->validate([
                    'schema_version' => 'learning_session.v2',
                    'title' => 'Session QA ' . (string) ($plan['goal_title'] ?? 'Coach'),
                    'goal_type' => (string) $plan['goal_type'],
                    'coach_type' => (string) $plan['coach_type'],
                    'pedagogical_goal' => (string) $plan['pedagogical_goal'],
                    'domain_context' => (string) $plan['domain_context'],
                    'business_context' => (string) $plan['business_context'],
                    'difficulty' => (string) $plan['difficulty'],
                    'estimated_duration_minutes' => 8,
                    'mastery_targets' => $plan['mastery_targets'],
                    'activities' => $this->activities($plan, $sourceText, $isBad),
                    'memory_seed' => [
                        [
                            'front' => 'Quel reflexe garder ?',
                            'back' => 'Nommer une priorite, un risque et une prochaine action mesurable.',
                            'context' => $sourceText,
                        ],
                    ],
                ]);
            }

            private function sourceText(array $plan): string
            {
                $snippets = is_array($plan['source_snippets'] ?? null) ? $plan['source_snippets'] : [];
                $text = trim((string) ($snippets[0] ?? 'Le livrable client est bloque depuis deux jours.'));

                return mb_substr($text, 0, 220);
            }

            /**
             * @return list<array<string,mixed>>
             */
            private function activities(array $plan, string $sourceText, bool $inventEvidence = false): array
            {
                $types = array_values(array_filter(
                    is_array($plan['activity_types'] ?? null) ? $plan['activity_types'] : [],
                    static fn(mixed $type): bool => is_string($type) && $type !== 'final_assessment'
                ));
                $first = (string) ($types[0] ?? 'diagnostic_probe');
                $second = (string) ($types[1] ?? 'case_study');

                return [
                    $this->activity('qa-1', $first, 1, 'checkbox_list', $sourceText, $inventEvidence),
                    $this->activity('qa-2', $second, 2, 'drag_sort', $sourceText, $inventEvidence),
                    $this->activity('qa-3', 'final_assessment', 3, 'free_text', $sourceText, $inventEvidence),
                ];
            }

            /**
             * @return array<string,mixed>
             */
            private function activity(
                string $id,
                string $type,
                int $position,
                string $interactionType,
                string $sourceText,
                bool $inventEvidence = false
            ): array {
                return [
                    'id' => $id,
                    'type' => $type,
                    'title' => 'Exercice ancre sources',
                    'instruction' => 'Produis une reponse operationnelle avec une action mesurable a partir de cette preuve.',
                    'interaction_mode' => $interactionType,
                    'interaction_type' => $interactionType,
                    'interaction_payload' => $this->interactionPayload($interactionType, $sourceText),
                    'payload' => [
                        'situation' => $sourceText,
                        'expected_output' => 'Une priorite, un risque et une prochaine action mesurable.',
                        'evidence_ids' => $inventEvidence ? ['invented-evidence'] : [],
                    ],
                    'hidden_rubric' => [
                        'criteria' => ['business_relevance', 'actionability'],
                        'minimum_quality_bar' => 'La reponse doit citer la preuve, nommer le risque et donner une prochaine action.',
                        'reject_if' => ['generic_answer', 'no_source_evidence', 'no_next_action'],
                    ],
                    'position' => $position,
                ];
            }

            /**
             * @return array<string,mixed>
             */
            private function interactionPayload(string $interactionType, string $sourceText): array
            {
                return match ($interactionType) {
                    'checkbox_list' => [
                        'question' => 'Selectionne les actions pertinentes pour cette preuve.',
                        'options' => [
                            ['id' => 'risk', 'label' => 'Identifier le risque lie a ' . $sourceText],
                            ['id' => 'owner', 'label' => 'Nommer un responsable de la prochaine action'],
                        ],
                        'min_selected' => 1,
                    ],
                    'drag_sort' => [
                        'instruction' => 'Classe les actions pour debloquer cette preuve.',
                        'items' => [
                            ['id' => 'client', 'label' => 'Clarifier la priorite liee a ' . $sourceText],
                            ['id' => 'plan', 'label' => 'Planifier la prochaine action mesurable'],
                        ],
                    ],
                    default => [
                        'placeholder' => 'Redige ta synthese...',
                        'min_length' => 20,
                        'max_length' => 1200,
                        'supporting_points' => ['Preuve', 'Priorite', 'Action'],
                    ],
                };
            }
        };
        $generator = new LearningSessionGenerator(
            new ActivityLearningSourceService($sourceRepo),
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            $sessions,
            $activities,
            $memoryCards,
            $contentGenerator,
            qualityGate: new LearningSessionQualityGate()
        );
        $service = new CoachGenerationService(
            $sessions,
            $attempts,
            $generator,
            new CoachContextCollector(
                new ActivityLearningSourceService($sourceRepo),
                $this->emptyCollector(WorkFolderTaskLearningSourceCollector::class),
                $this->emptyCollector(WorkFolderItemLearningSourceCollector::class),
                $this->emptyCollector(WorkFolderProjectLearningSourceCollector::class),
                $this->emptyCollector(ConversationLearningSourceCollector::class),
                new CoachDocumentLearningSourceCollector(
                    new InMemoryLibraryItemRepository(),
                    new EditorDocumentFormatter()
                )
            ),
            new CoachEvidencePackBuilder(),
            new CoachPublicationPolicy()
        );

        foreach ($scenarios as $index => [$title, $goalType, $coachType, $typeCounts]) {
            $goal = new LearningGoalEntity($workspace, $user, $title, $goalType, $coachType);
            foreach ($typeCounts as $type => $count) {
                for ($sourceIndex = 1; $sourceIndex <= $count; $sourceIndex++) {
                    $sourceRepo->add(new ActivityLearningSourceEntity(
                        $workspace,
                        $user,
                        ActivityLearningSourceType::from($type),
                        sprintf(
                            '%s preuve %d : livrable client bloque, risque prioritaire et prochaine action mesurable.',
                            $title,
                            $sourceIndex
                        ),
                        $type . '-' . $index . '-' . $sourceIndex
                    ));
                }
            }

            try {
                $service->generate($goal, trigger: CoachGenerationTrigger::MANUAL);
                self::assertLessThan(16, $index, 'Only the first 16 QA scenarios should publish.');
            } catch (CoachSessionGenerationFailedException $th) {
                self::assertGreaterThanOrEqual(16, $index, 'Only explicit rejection fixtures should fail.');
                self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
                self::assertNotSame('', (string) ($th->diagnostics()['failure_code'] ?? ''));
            }
        }

        $snapshot = (new CoachReadinessMetrics($attempts))->snapshot();

        self::assertSame(20, $snapshot['usable_context_attempt_count']);
        self::assertSame(80.0, $snapshot['usable_context_success_rate']);
        self::assertSame(0, $snapshot['fallback_published_count']);
        self::assertSame(100.0, $snapshot['stable_failure_rate']);
        self::assertTrue($snapshot['launch_threshold_success']);
        self::assertTrue($snapshot['launch_ready']);
        self::assertSame([], $snapshot['launch_blockers']);
    }

    private function emptyCoachContextCollector(): CoachContextCollector
    {
        return $this->coachContextCollector(new InMemoryActivityLearningSourceRepository());
    }

    private function coachContextCollector(InMemoryActivityLearningSourceRepository $sourceRepo): CoachContextCollector
    {
        return new CoachContextCollector(
            new ActivityLearningSourceService($sourceRepo),
            $this->emptyCollector(WorkFolderTaskLearningSourceCollector::class),
            $this->emptyCollector(WorkFolderItemLearningSourceCollector::class),
            $this->emptyCollector(WorkFolderProjectLearningSourceCollector::class),
            $this->emptyCollector(ConversationLearningSourceCollector::class),
            new CoachDocumentLearningSourceCollector(
                new InMemoryLibraryItemRepository(),
                new EditorDocumentFormatter()
            )
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    private function emptyCollector(string $className): object
    {
        $collector = $this->createMock($className);
        $collector->method('collect')->willReturn([]);

        return $collector;
    }

    private function goal(WorkspaceEntity $workspace, UserEntity $user, string $title = 'Mieux prioriser'): LearningGoalEntity
    {
        return new LearningGoalEntity(
            $workspace,
            $user,
            $title,
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
    }

    private function activity(CoachSessionEntity $session): LearningActivityEntity
    {
        return new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }

    private function validator(): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }
}
