<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\LearningSessionContractRepairer;
use Progression\Application\Services\LearningSessionQualityGate;

final class LearningSessionContractRepairerTest extends TestCase
{
    public function testRepairsMissingFinalAssessmentAndExpectedOutput(): void
    {
        $contract = $this->contract();
        $contract['activities'] = [
            $this->activity('a1', 'diagnostic_probe', 1),
            $this->activity('a2', 'project_triage', 2),
        ];
        unset($contract['activities'][0]['payload']['expected_output']);

        $repaired = (new LearningSessionContractRepairer())->repair($contract, $this->plan(), 'missing final assessment');

        self::assertSame('final_assessment', $repaired['activities'][array_key_last($repaired['activities'])]['type']);
        self::assertNotEmpty($repaired['activities'][0]['payload']['expected_output']);
        self::assertSame(1, $repaired['session_repair_count']);

        (new LearningSessionQualityGate())->assertAcceptable($repaired + [
            'source_snippets' => $this->plan()['source_snippets'],
            'evidence_ids' => $this->plan()['evidence_ids'],
        ]);
    }

    public function testRepairsMissingInteractionFromObviousMapping(): void
    {
        $contract = $this->contract();

        $repaired = (new LearningSessionContractRepairer())->repair($contract, $this->plan(), 'missing interaction');

        $byType = array_column($repaired['activities'], null, 'type');

        self::assertSame('drag_sort', $byType['project_triage']['interaction_type']);
        self::assertCount(2, $byType['project_triage']['interaction_payload']['items']);
        self::assertSame('free_text', $byType['diagnostic_probe']['interaction_type']);
        self::assertNotEmpty($byType['diagnostic_probe']['interaction_payload']);
    }

    public function testRepairsMissingVoiceTextFallback(): void
    {
        $contract = $this->contract();
        $contract['activities'][0]['interaction_type'] = 'voice_answer';
        $contract['activities'][0]['interaction_payload'] = [
            'prompt' => 'Reponds oralement comme en reunion budget.',
            'transcript_enabled' => true,
        ];

        $repaired = (new LearningSessionContractRepairer())->repair($contract, $this->plan(), 'missing fallback');

        self::assertSame('voice_answer', $repaired['activities'][0]['interaction_type']);
        self::assertTrue($repaired['activities'][0]['interaction_payload']['text_fallback']);
    }

    public function testDoesNotInventInteractionDataWithoutBusinessPayload(): void
    {
        $contract = $this->contract();
        $contract['activities'][0]['interaction_type'] = 'multiple_choice';
        $contract['activities'][0]['interaction_payload'] = [];

        $repaired = (new LearningSessionContractRepairer())->repair($contract, $this->plan(), 'no options data');

        // No options in the business payload: the repairer must fall back to
        // free_text instead of inventing choices.
        self::assertSame('free_text', $repaired['activities'][0]['interaction_type']);
    }

    public function testDoesNotRepairInventedEvidenceIds(): void
    {
        $contract = $this->contract();
        $contract['activities'][0]['payload']['evidence_ids'] = ['invented:evidence'];

        $repaired = (new LearningSessionContractRepairer())->repair($contract, $this->plan(), 'invented evidence');

        self::assertSame(['invented:evidence'], $repaired['activities'][0]['payload']['evidence_ids']);
    }

    /**
     * @return array<string,mixed>
     */
    private function plan(): array
    {
        return [
            'activity_types' => ['diagnostic_probe', 'project_triage', 'final_assessment'],
            'evidence_ids' => ['task:evidence-1'],
            'source_snippets' => ['[task:evidence-1] [task: Budget client] Le budget client doit etre arbitre avant vendredi.'],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function contract(): array
    {
        return [
            'activities' => [
                $this->activity('a1', 'diagnostic_probe', 1),
                $this->activity('a2', 'project_triage', 2),
                $this->activity('a3', 'final_assessment', 3),
            ],
            'memory_seed' => [],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function activity(string $id, string $type, int $position): array
    {
        $payload = [
            'evidence_ids' => ['task:evidence-1'],
            'situation' => '[task:evidence-1] Le budget client doit etre arbitre avant vendredi.',
            'expected_output' => 'Une prochaine action priorisée avec responsable.',
        ];

        if ($type === 'project_triage') {
            $payload['items'] = [
                ['id' => 'budget', 'label' => 'Arbitrer le budget client'],
                ['id' => 'jalon', 'label' => 'Securiser le jalon de vendredi'],
            ];
        }

        return [
            'id' => $id,
            'type' => $type,
            'title' => 'Budget client',
            'instruction' => 'Produis une réponse concrète reliée au budget client avant vendredi.',
            'interaction_mode' => 'free_text',
            'payload' => $payload,
            'hidden_rubric' => [
                'criteria' => ['prioritization', 'business_relevance'],
                'minimum_quality_bar' => 'La réponse doit nommer le risque, la priorité et la prochaine action.',
                'reject_if' => ['generic_answer', 'no_source_context'],
            ],
            'position' => $position,
        ];
    }
}
