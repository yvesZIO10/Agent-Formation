<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\PedagogicalPlanQualityGate;

final class PedagogicalPlanQualityGateTest extends TestCase
{
    public function testAcceptsContextualCoachSpecificPlan(): void
    {
        $gate = new PedagogicalPlanQualityGate();

        $gate->assertAcceptable($this->validPlan(), $this->context());

        self::addToAssertionCount(1);
    }

    public function testRejectsGenericPlanEvenWhenShapeIsValid(): void
    {
        $plan = $this->validPlan([
            'pedagogical_goal' => 'Apply the skill in a professional situation.',
            'business_context' => 'Use the provided context for a professional situation.',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pedagogical_goal is too generic');

        (new PedagogicalPlanQualityGate())->assertAcceptable($plan, $this->context());
    }

    public function testRejectsPlanThatIgnoresAuthorizedSourceEvidence(): void
    {
        $plan = $this->validPlan([
            'business_context' => 'A general leadership communication practice for internal alignment.',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('business context must cite authorized source evidence');

        (new PedagogicalPlanQualityGate())->assertAcceptable($plan, $this->context());
    }

    public function testRejectsFinalAssessmentBeforeTheEnd(): void
    {
        $plan = $this->validPlan([
            'activity_types' => ['diagnostic_probe', 'final_assessment', 'project_triage'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must end with a final assessment');

        (new PedagogicalPlanQualityGate())->assertAcceptable($plan, $this->context());
    }

    public function testRejectsSharedOnlyPlanForSpecializedCoach(): void
    {
        $plan = $this->validPlan([
            'activity_types' => ['diagnostic_probe', 'micro_lesson', 'roleplay_simulation', 'final_assessment'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('coach-specific activity type');

        (new PedagogicalPlanQualityGate())->assertAcceptable($plan, $this->context());
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function validPlan(array $overrides = []): array
    {
        return $overrides + [
            'schema_version' => 'learning_session.v2',
            'goal_id' => 'goal-1',
            'goal_title' => 'Mieux prioriser',
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'difficulty' => 'advanced',
            'estimated_duration_minutes' => 14,
            'pedagogical_goal' => 'Prioriser le lancement ADS sous contrainte budget.',
            'domain_context' => 'Gestion de projet avancee',
            'business_context' => 'Le lancement client ADS est en retard et le budget doit etre arbitre.',
            'mastery_targets' => [
                [
                    'id' => 'risk_triage',
                    'label' => 'Triage du risque',
                    'success_criteria' => [
                        'Identifier le risque bloquant.',
                        'Nommer la prochaine decision.',
                    ],
                ],
            ],
            'allowed_activity_types' => [
                'diagnostic_probe',
                'micro_lesson',
                'project_triage',
                'decision_audit',
                'action_plan_challenge',
                'final_assessment',
            ],
            'activity_types' => [
                'diagnostic_probe',
                'decision_audit',
                'project_triage',
                'final_assessment',
            ],
            'source_snippets' => [
                'Le lancement client ADS est en retard et le budget doit etre arbitre.',
            ],
            'feedback_context' => [],
            'rules' => [
                'Anchor each activity in ADS budget arbitration.',
                'Reject summaries without a concrete next action.',
            ],
            'plan_source' => 'ai',
            'plan_quality_status' => 'ai_validated',
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function context(): array
    {
        return [
            'source_snippets' => [
                'Le lancement client ADS est en retard et le budget doit etre arbitre.',
            ],
        ];
    }
}
