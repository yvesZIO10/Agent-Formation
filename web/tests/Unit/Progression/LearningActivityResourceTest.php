<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\LearningActivityResource;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;

final class LearningActivityResourceTest extends TestCase
{
    public function testActivityResourceDoesNotExposeHiddenRubric(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'learning_session.v2');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization'], 'minimum_quality_bar' => 'secret'],
            1
        );

        $json = (new LearningActivityResource($activity))->jsonSerialize();

        self::assertArrayHasKey('payload', $json);
        self::assertArrayNotHasKey('hidden_rubric', $json);
        self::assertArrayNotHasKey('hidden_rubric_json', $json);
    }

    public function testActivityResourceExposesPublicInteractionContractAndMasksInternals(): void
    {
        $activity = $this->activity('drag_sort', [
            'situation' => 'Le projet client est bloque.',
            'evidence_ids' => ['task:evidence-1'],
            'interaction_payload' => [
                'instruction' => 'Classe ces actions.',
                'items' => [
                    ['id' => 'a', 'label' => 'Action A'],
                    ['id' => 'b', 'label' => 'Action B'],
                ],
            ],
        ]);

        $json = (new LearningActivityResource($activity))->jsonSerialize();

        self::assertSame('drag_sort', $json['interaction_type']);
        self::assertCount(2, $json['interaction_payload']['items']);
        self::assertSame('pending', $json['evaluation_status']);
        self::assertNull($json['latest_attempt']);

        // Internal fields must never leak through the public resource.
        self::assertArrayNotHasKey('type', $json);
        self::assertArrayNotHasKey('status', $json);
        self::assertArrayNotHasKey('hidden_rubric', $json);
        self::assertArrayNotHasKey('evidence_ids', $json['payload']);
        self::assertArrayNotHasKey('interaction_payload', $json['payload']);
    }

    public function testLegacyActivityFallsBackToFreeTextInteraction(): void
    {
        $activity = $this->activity('free_text', [
            'situation' => 'Le projet client est bloque.',
            'expected_output' => 'Une action priorisee avec responsable.',
        ]);

        $json = (new LearningActivityResource($activity))->jsonSerialize();

        self::assertSame('free_text', $json['interaction_type']);
        self::assertNotEmpty($json['interaction_payload']);
        self::assertSame(['Une action priorisee avec responsable.'], $json['interaction_payload']['supporting_points']);
    }

    public function testVoiceInteractionAlwaysExposesTextFallback(): void
    {
        $activity = $this->activity('voice_answer', [
            'situation' => 'Reunion client.',
            'interaction_payload' => [
                'prompt' => 'Reponds oralement comme en reunion.',
                'transcript_enabled' => true,
            ],
        ]);

        $json = (new LearningActivityResource($activity))->jsonSerialize();

        self::assertSame('voice_answer', $json['interaction_type']);
        self::assertTrue($json['interaction_payload']['text_fallback']);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function activity(string $interactionMode, array $payload): LearningActivityEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'learning_session.v2');

        return new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            $interactionMode,
            $payload,
            ['criteria' => ['prioritization'], 'minimum_quality_bar' => 'secret'],
            1
        );
    }
}
