<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\LearningInteractionContract;

final class LearningInteractionContractTest extends TestCase
{
    public function testRejectsUnsupportedInteractionType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not supported');

        LearningInteractionContract::validate('hologram', ['question' => 'Quoi ?']);
    }

    public function testRejectsEmptyInteractionPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be empty');

        LearningInteractionContract::validate('free_text', []);
    }

    public function testRejectsMultipleChoiceWithLessThanTwoOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least two options');

        LearningInteractionContract::validate('multiple_choice', [
            'question' => 'Quelle reponse est la plus adaptee ?',
            'options' => [['id' => 'a', 'label' => 'Option A']],
        ]);
    }

    public function testRejectsCheckboxListWithLessThanTwoOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least two options');

        LearningInteractionContract::validate('checkbox_list', [
            'question' => 'Selectionne les actions pertinentes.',
            'options' => [['id' => 'risk', 'label' => 'Identifier le risque']],
        ]);
    }

    public function testRejectsDragSortWithLessThanTwoItems(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least two items');

        LearningInteractionContract::validate('drag_sort', [
            'instruction' => 'Classe ces elements.',
            'items' => [['id' => 'budget', 'label' => 'Arbitrage budget']],
        ]);
    }

    public function testRejectsMatchingCardsWithoutPairs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('left and right card lists');

        LearningInteractionContract::validate('matching_cards', [
            'left' => [['id' => 'term-1', 'label' => 'Graphic charter']],
            'right' => [],
        ]);
    }

    public function testRejectsDecisionMatrixWithoutAxes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one axis');

        LearningInteractionContract::validate('decision_matrix', [
            'items' => [['id' => 'task-1', 'label' => 'Preparer la reunion client']],
            'axes' => [],
        ]);
    }

    public function testRejectsVoiceAnswerWithoutTextFallback(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('text_fallback');

        LearningInteractionContract::validate('voice_answer', [
            'prompt' => 'Reponds oralement comme en reunion.',
            'transcript_enabled' => true,
        ]);
    }

    public function testRejectsListenRepeatWithoutTextToSpeak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('text_to_speak');

        LearningInteractionContract::validate('listen_repeat', [
            'repeat_prompt' => 'Repete cette phrase.',
            'text_fallback' => true,
        ]);
    }

    public function testRejectsConversationRoleplayWithoutScenarioOrRoles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('assistant_role');

        LearningInteractionContract::validate('conversation_roleplay', [
            'scenario' => 'Un client hesite a valider le budget.',
            'user_role' => 'consultant',
            'opening_message' => 'Je ne suis pas sur que ce budget soit prioritaire.',
            'text_enabled' => true,
        ]);
    }

    public function testAcceptsCompleteConversationRoleplay(): void
    {
        LearningInteractionContract::validate('conversation_roleplay', [
            'scenario' => 'Un client hesite a valider le budget.',
            'assistant_role' => 'client',
            'user_role' => 'consultant',
            'opening_message' => 'Je ne suis pas sur que ce budget soit prioritaire.',
            'max_turns' => 6,
            'voice_enabled' => true,
            'text_enabled' => true,
        ]);

        self::addToAssertionCount(1);
    }

    public function testEnsureVoiceFallbackForcesTextFallback(): void
    {
        $payload = LearningInteractionContract::ensureVoiceFallback('voice_answer', [
            'prompt' => 'Reponds oralement.',
        ]);

        self::assertTrue($payload['text_fallback']);
    }

    public function testInfersMultipleChoiceFromChoiceChallengeWithOptions(): void
    {
        $type = LearningInteractionContract::inferType('choice_challenge', [
            'options' => [
                ['id' => 'a', 'label' => 'Option A'],
                ['id' => 'b', 'label' => 'Option B'],
            ],
        ]);

        self::assertSame('multiple_choice', $type);
    }

    public function testDerivesDragSortFromBusinessItems(): void
    {
        $payload = LearningInteractionContract::derive('drag_sort', [
            'items' => [
                ['id' => 'budget', 'label' => 'Arbitrage budget'],
                ['id' => 'client', 'label' => 'Retour client'],
            ],
            'expected_output' => 'Un classement du plus prioritaire au moins prioritaire.',
        ]);

        self::assertNotNull($payload);
        self::assertCount(2, $payload['items']);
    }

    public function testDeriveReturnsNullWithoutBusinessData(): void
    {
        self::assertNull(LearningInteractionContract::derive('multiple_choice', [
            'situation' => 'Le livrable est bloque.',
        ]));
    }

    public function testFreeTextDeriveAlwaysProducesAPayload(): void
    {
        $payload = LearningInteractionContract::derive('free_text', [
            'expected_output' => 'Une reponse professionnelle et actionnable.',
        ]);

        self::assertNotNull($payload);
        self::assertSame(['Une reponse professionnelle et actionnable.'], $payload['supporting_points']);
    }
}
