<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\PedagogicalPlanContentGenerator;
use Progression\Application\Services\PedagogicalPlanner;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;

final class PedagogicalPlannerTest extends TestCase
{
    public function testUsesAiPlanWhenAvailable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $generator = $this->createMock(PedagogicalPlanContentGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->with(self::callback(
                static fn(array $context): bool =>
                    $context['goal_type'] === 'project_management'
                    && $context['coach_type'] === 'project_coach'
                    && in_array('project_triage', $context['allowed_activity_types'], true)
            ))
            ->willReturn([
                'schema_version' => 'learning_session.v2',
                'goal_id' => (string) $goal->getId(),
                'goal_title' => $goal->getTitle(),
                'goal_type' => 'project_management',
                'coach_type' => 'project_coach',
                'difficulty' => 'advanced',
                'estimated_duration_minutes' => 14,
                'pedagogical_goal' => 'Auditer une decision projet sous contrainte.',
                'domain_context' => 'Gestion de projet avancee',
                'business_context' => 'Projet ADS.',
                'mastery_targets' => [
                    [
                        'id' => 'decision_quality',
                        'label' => 'Qualite de decision',
                        'success_criteria' => ['Risque et arbitrage explicites.'],
                    ],
                ],
                'allowed_activity_types' => ['diagnostic_probe', 'decision_audit', 'final_assessment'],
                'activity_types' => ['diagnostic_probe', 'decision_audit', 'final_assessment'],
                'source_snippets' => [],
                'feedback_context' => [],
                'rules' => ['Reject generic answers.'],
                'plan_source' => 'ai',
                'plan_quality_status' => 'ai_validated',
            ]);

        $plan = (new PedagogicalPlanner($generator))->plan($goal, []);

        self::assertSame('ai', $plan['plan_source']);
        self::assertSame('advanced', $plan['difficulty']);
        self::assertSame(['diagnostic_probe', 'decision_audit', 'final_assessment'], $plan['activity_types']);
    }

    public function testFallsBackWhenAiPlanIsUnavailable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $generator = $this->createMock(PedagogicalPlanContentGenerator::class);
        $generator->method('generate')->willReturn(null);

        $plan = (new PedagogicalPlanner($generator))->plan($goal, []);

        self::assertSame('fallback', $plan['plan_source']);
        self::assertSame('degraded_fallback', $plan['plan_quality_status']);
        self::assertSame('ai_unavailable_or_invalid', $plan['plan_fallback_reason']);
        self::assertContains('project_triage', $plan['activity_types']);
    }

    public function testRetriesPlannerOnceWithQualityFeedback(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $calls = [];
        $generator = $this->createMock(PedagogicalPlanContentGenerator::class);
        $generator->expects(self::exactly(2))
            ->method('generate')
            ->willReturnCallback(function (array $context) use (&$calls, $goal): ?array {
                $calls[] = $context;

                if (count($calls) === 1) {
                    return null;
                }

                return [
                    'schema_version' => 'learning_session.v2',
                    'goal_id' => (string) $goal->getId(),
                    'goal_title' => $goal->getTitle(),
                    'goal_type' => 'project_management',
                    'coach_type' => 'project_coach',
                    'difficulty' => 'advanced',
                    'estimated_duration_minutes' => 14,
                    'pedagogical_goal' => 'Auditer une decision projet sous contrainte.',
                    'domain_context' => 'Gestion de projet avancee',
                    'business_context' => 'Projet ADS.',
                    'mastery_targets' => [
                        [
                            'id' => 'decision_quality',
                            'label' => 'Qualite de decision',
                            'success_criteria' => ['Risque et arbitrage explicites.'],
                        ],
                    ],
                    'allowed_activity_types' => ['diagnostic_probe', 'decision_audit', 'final_assessment'],
                    'activity_types' => ['diagnostic_probe', 'decision_audit', 'final_assessment'],
                    'source_snippets' => [],
                    'feedback_context' => [],
                    'rules' => ['Anchor in sources.', 'Reject generic answers.'],
                    'plan_source' => 'ai',
                    'plan_quality_status' => 'ai_validated',
                ];
            });

        $plan = (new PedagogicalPlanner($generator))->plan($goal, []);

        self::assertSame('ai', $plan['plan_source']);
        self::assertSame(1, $plan['planner_retry_count']);
        self::assertSame(1, $calls[1]['retry_attempt']);
        self::assertArrayHasKey('quality_feedback', $calls[1]);
    }

    public function testProjectPlanUsesProjectActivitiesAndNoTranslationDrill(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))
            ->setJobTitle('Product manager')
            ->setCurrentLevel('intermediate')
            ->setDesiredOutcome('Prioriser proprement un lancement client.');
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Le lancement client ADS est en retard et le budget doit etre arbitre.'
        );

        $plan = (new PedagogicalPlanner())->plan($goal, [$source]);

        self::assertSame('project_management', $plan['goal_type']);
        self::assertSame('project_coach', $plan['coach_type']);
        self::assertSame('intermediate', $plan['difficulty']);
        self::assertContains('project_triage', $plan['activity_types']);
        self::assertContains('decision_audit', $plan['activity_types']);
        self::assertNotContains('translation_drill', $plan['activity_types']);
        self::assertStringContainsString('Le lancement client ADS est en retard et le budget doit etre arbitre.', $plan['source_snippets'][0]);
    }

    public function testEnglishPlanCanUseTranslationDrill(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Ameliorer mon anglais pro',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );

        $plan = (new PedagogicalPlanner())->plan($goal, []);

        self::assertSame('professional_english', $plan['goal_type']);
        self::assertSame('professional_english', $plan['coach_type']);
        self::assertContains('translation_drill', $plan['activity_types']);
    }

    public function testPlanCarriesFeedbackContextForAdaptiveGeneration(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Ameliorer mes relances',
            GoalType::COMMUNICATION,
            CoachType::COMMUNICATION
        ))
            ->setCurrentLevel('passable');
        $feedbackContext = [
            'recent_ratings' => ['too_easy' => 2],
            'recommendations' => ['increase_difficulty', 'use_more_context'],
        ];

        $plan = (new PedagogicalPlanner())->plan($goal, [], $feedbackContext);

        self::assertSame($feedbackContext, $plan['feedback_context']);
        self::assertSame('intermediate', $plan['difficulty']);
        self::assertSame(12, $plan['estimated_duration_minutes']);
        self::assertContains('rewrite_task', $plan['activity_types']);
        self::assertLessThan(
            array_search('final_assessment', $plan['activity_types'], true),
            array_search('roleplay_simulation', $plan['activity_types'], true)
        );
        self::assertContains('Do not generate static generic lessons or mere summaries.', $plan['rules']);
        self::assertContains(
            'Adaptation: user found the previous session too easy; raise difficulty, require applied reasoning, and avoid basic recall.',
            $plan['rules']
        );
        self::assertContains(
            'Adaptation: user questioned relevance; anchor every activity in a named authorized source snippet and reject generic examples.',
            $plan['rules']
        );
    }

    public function testTooDifficultFeedbackReducesDifficultyAndPrioritizesScaffolding(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Structurer mes decisions',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))
            ->setCurrentLevel('senior');

        $plan = (new PedagogicalPlanner())->plan($goal, [], [
            'recent_ratings' => ['too_difficult' => 1],
            'adjustments' => ['Reduce difficulty and add more scaffolding.'],
        ]);

        self::assertSame('intermediate', $plan['difficulty']);
        self::assertSame(6, $plan['estimated_duration_minutes']);
        self::assertLessThan(
            array_search('decision_audit', $plan['activity_types'], true),
            array_search('process_builder', $plan['activity_types'], true)
        );
        self::assertContains(
            'Adaptation: user found the previous session too difficult; add scaffolding, examples, and one constrained practice step before assessment.',
            $plan['rules']
        );
    }
}
