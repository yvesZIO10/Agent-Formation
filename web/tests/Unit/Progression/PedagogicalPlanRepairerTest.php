<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\PedagogicalPlanQualityGate;
use Progression\Application\Services\PedagogicalPlanRepairer;

final class PedagogicalPlanRepairerTest extends TestCase
{
    public function testRepairsBusinessContextMissingEvidenceId(): void
    {
        $context = $this->context();
        $plan = $this->plan();
        unset($plan['evidence_ids']);
        $plan['business_context'] = 'Le budget client doit être arbitré avant vendredi.';

        $repaired = (new PedagogicalPlanRepairer())->repair($plan, $context, 'missing evidence id');

        self::assertSame(['task:evidence-1'], $repaired['evidence_ids']);
        self::assertStringContainsString('task:evidence-1', $repaired['business_context']);
        self::assertSame(1, $repaired['planner_repair_count']);

        (new PedagogicalPlanQualityGate())->assertAcceptable($repaired, $context);
    }

    public function testRepairsFinalAssessmentOrderAndConcreteRules(): void
    {
        $context = $this->context();
        $plan = $this->plan();
        $plan['activity_types'] = ['final_assessment', 'diagnostic_probe'];
        $plan['rules'] = ['Use context.'];

        $repaired = (new PedagogicalPlanRepairer())->repair($plan, $context, 'final assessment order');

        self::assertSame('final_assessment', $repaired['activity_types'][array_key_last($repaired['activity_types'])]);
        self::assertGreaterThanOrEqual(3, count($repaired['activity_types']));
        self::assertGreaterThanOrEqual(2, count($repaired['rules']));

        (new PedagogicalPlanQualityGate())->assertAcceptable($repaired, $context);
    }

    /**
     * @return array<string,mixed>
     */
    private function context(): array
    {
        return [
            'evidence_ids' => ['task:evidence-1'],
            'source_snippets' => ['[task:evidence-1] [task: Budget client] Le budget client doit etre arbitre avant vendredi.'],
            'evidence' => [
                [
                    'evidence_id' => 'task:evidence-1',
                    'title' => 'Budget client',
                    'excerpt' => 'Le budget client doit etre arbitre avant vendredi.',
                ],
            ],
            'allowed_activity_types' => ['diagnostic_probe', 'project_triage', 'decision_audit', 'final_assessment'],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function plan(): array
    {
        return [
            'schema_version' => 'learning_session.v2',
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'difficulty' => 'intermediate',
            'estimated_duration_minutes' => 8,
            'pedagogical_goal' => 'Prioriser le budget client et produire une prochaine action concrète.',
            'domain_context' => 'Gestion de projet',
            'business_context' => 'Preuve task:evidence-1: budget client à arbitrer avant vendredi.',
            'evidence_ids' => ['task:evidence-1'],
            'mastery_targets' => [
                [
                    'id' => 'project_prioritization',
                    'label' => 'Priorisation projet',
                    'success_criteria' => ['Identifier le risque bloquant.'],
                ],
            ],
            'allowed_activity_types' => ['diagnostic_probe', 'project_triage', 'decision_audit', 'final_assessment'],
            'activity_types' => ['diagnostic_probe', 'project_triage', 'final_assessment'],
            'source_snippets' => ['[task:evidence-1] [task: Budget client] Le budget client doit etre arbitre avant vendredi.'],
            'rules' => [
                'Anchor every activity in task:evidence-1 and the budget client source.',
                'Reject generic answers without a next action.',
            ],
        ];
    }
}
