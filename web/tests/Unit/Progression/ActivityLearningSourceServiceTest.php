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
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryActivityLearningSourceRepository;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;

final class ActivityLearningSourceServiceTest extends TestCase
{
    public function testForGoalExcludesPrivateSensitiveWrongTypeAndExcludedProjectSources(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $repo = $this->sourceRepo($workspace, $user);
        $service = new ActivityLearningSourceService($repo);

        $sources = $service->forGoal($goal, null, null, 10);

        self::assertCount(1, $sources);
        self::assertSame('AUTHORIZED_VISIBLE_TASK source for coaching.', $sources[0]->getSourceText());
    }

    public function testSessionPromptContainsOnlyAuthorizedLearningSources(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = $this->goal($workspace, $user);
        $service = new ActivityLearningSourceService($this->sourceRepo($workspace, $user));
        $contentGenerator = $this->createMock(LearningSessionContentGenerator::class);
        $contentGenerator
            ->expects(self::once())
            ->method('generate')
            ->with(self::callback(static function (array $plan): bool {
                $snippets = $plan['source_snippets'] ?? [];
                $evidence = $plan['evidence'] ?? [];
                $evidenceIds = $plan['evidence_ids'] ?? [];

                if (!is_array($snippets) || count($snippets) !== 1 || !is_array($evidence) || count($evidence) !== 1) {
                    return false;
                }

                return is_array($evidence[0])
                    && is_array($evidenceIds)
                    && count($evidenceIds) === 1
                    && str_contains((string) $snippets[0], 'AUTHORIZED_VISIBLE_TASK')
                    && str_contains((string) ($evidence[0]['excerpt'] ?? ''), 'AUTHORIZED_VISIBLE_TASK')
                    && !str_contains(json_encode($plan, JSON_THROW_ON_ERROR), 'FORBIDDEN');
            }))
            ->willReturn($this->validAiContract());
        $session = (new LearningSessionGenerator(
            $service,
            new PedagogicalPlanner(),
            new LearningSessionContractValidator(),
            new InMemoryCoachSessionRepository(),
            new InMemoryLearningActivityRepository(),
            new InMemoryLearningMemoryCardRepository(),
            $contentGenerator
        ))->generate($goal);

        $content = $session->getContent();
        $encoded = json_encode($content, JSON_THROW_ON_ERROR);

        self::assertCount(1, $content['prompt_payload']['source_snippets']);
        self::assertStringContainsString('AUTHORIZED_VISIBLE_TASK', $content['prompt_payload']['source_snippets'][0]);
        self::assertCount(1, $content['prompt_payload']['evidence_ids']);
        self::assertStringContainsString('AUTHORIZED_VISIBLE_TASK', $encoded);
        self::assertStringNotContainsString('PRIVATE_FORBIDDEN_TASK', $encoded);
        self::assertStringNotContainsString('SENSITIVE_FORBIDDEN_TASK', $encoded);
        self::assertStringNotContainsString('WRONG_TYPE_FORBIDDEN_NOTE', $encoded);
        self::assertStringNotContainsString('EXCLUDED_PROJECT_FORBIDDEN_TASK', $encoded);
        self::assertStringNotContainsString('EXCLUDED_PROJECT_ID_FORBIDDEN_PROJECT', $encoded);
    }

    /**
     * @return array<string,mixed>
     */
    private function validAiContract(): array
    {
        return [
            'schema_version' => 'learning_session.v2',
            'title' => 'Session sources autorisees',
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'pedagogical_goal' => 'Prioriser a partir de la source autorisee.',
            'domain_context' => 'Gestion de projet',
            'business_context' => 'AUTHORIZED_VISIBLE_TASK source for coaching.',
            'difficulty' => 'intermediate',
            'estimated_duration_minutes' => 8,
            'mastery_targets' => [
                [
                    'id' => 'source_prioritization',
                    'label' => 'Priorisation source',
                    'success_criteria' => ['Utilise la source autorisee.'],
                ],
            ],
            'activities' => [
                $this->activity('a1', 'diagnostic_probe', 1),
                $this->activity('a2', 'project_triage', 2),
                $this->activity('a3', 'final_assessment', 3),
            ],
            'memory_seed' => [
                [
                    'front' => 'Quelle source utiliser ?',
                    'back' => 'AUTHORIZED_VISIBLE_TASK source for coaching.',
                    'context' => 'Sources Coach.',
                ],
            ],
            'ai_cost' => 0.1,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function activity(string $id, string $type, int $position): array
    {
        $interaction = $type === 'project_triage'
            ? [
                'interaction_type' => 'drag_sort',
                'interaction_payload' => [
                    'instruction' => 'Classe ces actions selon la source AUTHORIZED_VISIBLE_TASK.',
                    'items' => [
                        ['id' => 'priorite', 'label' => 'Identifier la priorite de la source'],
                        ['id' => 'action', 'label' => 'Proposer une action avec echeance'],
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
            'instruction' => 'Identifie la priorite, propose une action et justifie-la uniquement avec AUTHORIZED_VISIBLE_TASK source for coaching.',
            'interaction_mode' => $interaction['interaction_type'],
            'payload' => [
                'situation' => 'AUTHORIZED_VISIBLE_TASK source for coaching.',
                'expected_output' => 'Une action priorisee avec responsable et echeance.',
            ],
            'hidden_rubric' => [
                'criteria' => ['prioritization', 'business_relevance'],
                'minimum_quality_bar' => 'La reponse doit rester reliee a la source autorisee.',
                'reject_if' => ['generic_answer', 'source_not_used'],
            ],
            'position' => $position,
        ];
    }

    private function goal(WorkspaceEntity $workspace, UserEntity $user): LearningGoalEntity
    {
        return (new LearningGoalEntity(
            $workspace,
            $user,
            'Apprendre avec sources autorisees',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))
            ->setAllowedSourceTypes(['task', 'project'])
            ->setExcludedProjectIds(['blocked-project']);
    }

    private function sourceRepo(
        WorkspaceEntity $workspace,
        UserEntity $user
    ): InMemoryActivityLearningSourceRepository {
        $repo = new InMemoryActivityLearningSourceRepository();
        $repo->add($this->source($workspace, $user, ActivityLearningSourceType::TASK, 'AUTHORIZED_VISIBLE_TASK source for coaching.'));
        $repo->add($this->source($workspace, $user, ActivityLearningSourceType::TASK, 'PRIVATE_FORBIDDEN_TASK hidden source.', SensitivityLevel::PRIVATE));
        $repo->add($this->source($workspace, $user, ActivityLearningSourceType::TASK, 'SENSITIVE_FORBIDDEN_TASK hidden source.', SensitivityLevel::SENSITIVE));
        $repo->add($this->source($workspace, $user, ActivityLearningSourceType::NOTE, 'WRONG_TYPE_FORBIDDEN_NOTE hidden source.'));
        $repo->add($this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'EXCLUDED_PROJECT_FORBIDDEN_TASK hidden source.',
            SensitivityLevel::NORMAL,
            ['project_id' => 'blocked-project']
        ));
        $repo->add($this->source(
            $workspace,
            $user,
            ActivityLearningSourceType::PROJECT,
            'EXCLUDED_PROJECT_ID_FORBIDDEN_PROJECT hidden source.',
            SensitivityLevel::NORMAL,
            null,
            'blocked-project'
        ));

        return $repo;
    }

    /**
     * @param array<string,string>|null $metadata
     */
    private function source(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ActivityLearningSourceType $type,
        string $text,
        SensitivityLevel $sensitivityLevel = SensitivityLevel::NORMAL,
        ?array $metadata = null,
        ?string $sourceId = null
    ): ActivityLearningSourceEntity {
        return (new ActivityLearningSourceEntity($workspace, $user, $type, $text, $sourceId))
            ->setSensitivityLevel($sensitivityLevel)
            ->setMetadata($metadata);
    }
}
