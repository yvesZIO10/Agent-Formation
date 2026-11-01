<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\LearningSessionContractValidator;
use Progression\Application\Services\LearningSessionQualityGate;

final class LearningSessionQualityGateTest extends TestCase
{
    public function testAcceptsContextualEvaluableActivities(): void
    {
        $session = (new LearningSessionContractValidator())->validate($this->session());

        (new LearningSessionQualityGate())->assertAcceptable($session);

        self::assertTrue(true);
    }

    public function testAcceptsActivitiesAnchoredInAuthorizedSources(): void
    {
        $session = $this->session([
            'source_snippets' => ['Le livrable client est bloque depuis deux jours.'],
        ]);

        (new LearningSessionQualityGate())->assertAcceptable($session);

        self::addToAssertionCount(1);
    }

    public function testRejectsTooShortSession(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least three activities');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
            ],
        ]));
    }

    public function testRejectsWeakActivityWithoutRubric(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('hidden rubric');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        $activity['hidden_rubric'] = [];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsStaticReviewInstructionWithoutUserAction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must require a user action');

        $activity = $this->activity('activity-1', 'micro_lesson', 1);
        $activity['instruction'] = 'Review the vocabulary extracted from your work.';

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsActivityWithoutExpectedUserOutput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('expected user output');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        $activity['payload'] = ['situation' => 'Le livrable client est bloque depuis deux jours.'];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsActivityPayloadThatIgnoresAuthorizedSources(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('authorized source evidence');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        $activity['payload'] = [
            'situation' => 'Une reunion interne generale manque de clarte.',
            'expected_output' => 'Une priorite, un risque et une prochaine action mesurable.',
        ];
        $activity['interaction_payload'] = [
            'question' => 'Selectionne les actions pertinentes pour cette reunion.',
            'options' => [
                ['id' => 'ordre', 'label' => 'Clarifier la prochaine reunion'],
                ['id' => 'roles', 'label' => 'Definir qui anime quel sujet'],
            ],
            'min_selected' => 1,
        ];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'source_snippets' => ['Le livrable client est bloque depuis deux jours.'],
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsActivityWithoutMinimumQualityBar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum quality bar');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        unset($activity['hidden_rubric']['minimum_quality_bar']);

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsActivityWithoutRejectRules(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reject rules');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        $activity['hidden_rubric']['reject_if'] = [];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsSessionWithOnlyOneActivityType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('varied activity types');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
                $this->activity('activity-2', 'project_triage', 2),
                $this->activity('activity-3', 'project_triage', 3),
            ],
        ]));
    }

    public function testRejectsSessionThatRepeatsOneActivityTypeTooOften(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('repeats one activity type too often');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
                $this->activity('activity-2', 'project_triage', 2),
                $this->activity('activity-3', 'project_triage', 3),
                $this->activity('activity-4', 'final_assessment', 4),
            ],
        ]));
    }

    public function testRejectsSessionWithoutFinalAssessment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must include a final assessment');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'action_plan_challenge', 3),
            ],
        ]));
    }

    public function testRejectsSessionThatDoesNotEndWithFinalAssessment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must end with a final assessment');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
                $this->activity('activity-2', 'final_assessment', 2),
                $this->activity('activity-3', 'decision_audit', 3),
            ],
        ]));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function session(array $overrides = []): array
    {
        return array_replace([
            'schema_version' => 'learning_session.v2',
            'title' => 'Session projet',
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'pedagogical_goal' => 'Prioriser une situation projet.',
            'domain_context' => 'Gestion de projet',
            'business_context' => 'Projet client',
            'difficulty' => 'intermediate',
            'estimated_duration_minutes' => 8,
            'mastery_targets' => [
                [
                    'id' => 'prioritization',
                    'label' => 'Priorisation',
                    'success_criteria' => ['Identifier le risque.', 'Nommer la prochaine action.'],
                ],
            ],
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1),
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
            'memory_seed' => [
                ['front' => 'Que verifier ?', 'back' => 'Risque et action.', 'context' => 'Projet client'],
            ],
        ], $overrides);
    }

    /**
     * @return array<string,mixed>
     */
    private function activity(string $id, string $type, int $position, ?string $interactionType = null): array
    {
        $interactionType ??= $type === 'final_assessment' ? 'free_text' : 'checkbox_list';

        return [
            'id' => $id,
            'type' => $type,
            'title' => 'Activite projet',
            'instruction' => 'Produisez une reponse operationnelle avec une action mesurable.',
            'interaction_mode' => $interactionType,
            'interaction_type' => $interactionType,
            'interaction_payload' => $this->interactionPayload($interactionType),
            'payload' => [
                'situation' => 'Le livrable client est bloque depuis deux jours.',
                'expected_output' => 'Une priorite, un risque et une prochaine action mesurable.',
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
    private function interactionPayload(string $interactionType): array
    {
        return match ($interactionType) {
            'checkbox_list' => [
                'question' => 'Selectionne les actions pertinentes pour debloquer le livrable client.',
                'options' => [
                    ['id' => 'risk', 'label' => 'Identifier le risque du livrable bloque'],
                    ['id' => 'owner', 'label' => 'Nommer un responsable du deblocage'],
                ],
                'min_selected' => 1,
            ],
            'drag_sort' => [
                'instruction' => 'Classe ces actions du plus prioritaire au moins prioritaire.',
                'items' => [
                    ['id' => 'client', 'label' => 'Relancer le client sur le livrable bloque'],
                    ['id' => 'plan', 'label' => 'Replanifier la prochaine action'],
                ],
            ],
            default => [
                'placeholder' => 'Redige ta reponse...',
                'min_length' => 20,
                'max_length' => 1200,
                'supporting_points' => ['Contexte', 'Action', 'Resultat attendu'],
            ],
        };
    }

    public function testRejectsActivityWithoutInteractionType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('interaction_type');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        unset($activity['interaction_type']);

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsActivityWithoutInteractionPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('interaction_payload');

        $activity = $this->activity('activity-1', 'project_triage', 1);
        $activity['interaction_payload'] = [];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }

    public function testRejectsSessionWithOnlyFreeTextInteractions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('free_text interactions only');

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1, 'free_text'),
                $this->activity('activity-2', 'decision_audit', 2, 'free_text'),
                $this->activity('activity-3', 'final_assessment', 3, 'free_text'),
            ],
        ]));
    }

    public function testAcceptsSessionWithTwoDifferentInteractionTypes(): void
    {
        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $this->activity('activity-1', 'project_triage', 1, 'drag_sort'),
                $this->activity('activity-2', 'decision_audit', 2, 'checkbox_list'),
                $this->activity('activity-3', 'final_assessment', 3, 'free_text'),
            ],
        ]));

        self::addToAssertionCount(1);
    }

    public function testRejectsInteractionPayloadViolatingItsSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least two options');

        $activity = $this->activity('activity-1', 'project_triage', 1, 'checkbox_list');
        $activity['interaction_payload']['options'] = [
            ['id' => 'risk', 'label' => 'Identifier le risque du livrable bloque'],
        ];

        (new LearningSessionQualityGate())->assertAcceptable($this->session([
            'activities' => [
                $activity,
                $this->activity('activity-2', 'decision_audit', 2),
                $this->activity('activity-3', 'final_assessment', 3),
            ],
        ]));
    }
}
