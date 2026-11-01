<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\LearningSessionContractValidator;

final class LearningSessionContractValidatorTest extends TestCase
{
    public function testAcceptsProjectLearningSessionWithDomainActivities(): void
    {
        $session = (new LearningSessionContractValidator())->validate($this->session([
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'activities' => [
                $this->activity('act-1', 'project_triage', 1),
                $this->activity('act-2', 'decision_audit', 2),
            ],
        ]));

        self::assertSame('learning_session.v2', $session['schema_version']);
        self::assertSame('project_management', $session['goal_type']);
        self::assertSame('project_coach', $session['coach_type']);
        self::assertSame('project_triage', $session['activities'][0]['type']);
        self::assertSame('decision_audit', $session['activities'][1]['type']);
    }

    public function testRejectsLanguageDrillForProjectCoach(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('translation_drill');

        (new LearningSessionContractValidator())->validate($this->session([
            'goal_type' => 'project_management',
            'coach_type' => 'project_coach',
            'activities' => [
                $this->activity('act-1', 'translation_drill', 1),
            ],
        ]));
    }

    public function testRequiresGoalAndCoachCoherence(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('coach_type must be "sales_coach"');

        (new LearningSessionContractValidator())->validate($this->session([
            'goal_type' => 'sales',
            'coach_type' => 'project_coach',
            'activities' => [
                $this->activity('act-1', 'project_triage', 1),
            ],
        ]));
    }

    public function testNormalizesLegacyJobSkillsGoalCode(): void
    {
        $session = (new LearningSessionContractValidator())->validate($this->session([
            'goal_type' => 'job_skills',
            'coach_type' => 'skill_coach',
            'activities' => [
                $this->activity('act-1', 'case_study', 1),
            ],
        ]));

        self::assertSame('job_skill', $session['goal_type']);
        self::assertSame('skill_coach', $session['coach_type']);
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
            'pedagogical_goal' => 'Prioriser une situation projet reelle.',
            'domain_context' => 'Gestion de projet',
            'business_context' => 'Projet client avec delai court.',
            'difficulty' => 'intermediate',
            'estimated_duration_minutes' => 8,
            'mastery_targets' => [
                [
                    'id' => 'target-1',
                    'label' => 'Prioriser sous contrainte',
                    'success_criteria' => [
                        'Identifie le risque principal.',
                        'Choisit une prochaine action mesurable.',
                    ],
                ],
            ],
            'activities' => [
                $this->activity('act-1', 'project_triage', 1),
            ],
            'memory_seed' => [
                [
                    'front' => 'Que verifier avant de prioriser ?',
                    'back' => 'Impact, urgence, risque et dependances.',
                    'context' => 'Projet client',
                ],
            ],
        ], $overrides);
    }

    /**
     * @return array<string,mixed>
     */
    private function activity(string $id, string $type, int $position): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'title' => 'Exercice',
            'instruction' => 'Produisez une reponse operationnelle.',
            'interaction_mode' => 'free_text',
            'payload' => [
                'situation' => 'Un livrable client est en retard.',
            ],
            'hidden_rubric' => [
                'criteria' => ['clarity', 'business_relevance'],
            ],
            'position' => $position,
        ];
    }
}
