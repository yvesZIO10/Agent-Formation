<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\AskQuestionsTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;

final class AskQuestionsToolTest extends TestCase
{
    public function testRegisteredAndRequiresInteractivePause(): void
    {
        self::assertContains(AskQuestionsTool::class, ConversationModuleBootstrapper::TOOLS);
        self::assertContains('ask_questions', ConversationToolbox::CONFIRMED);

        $tool = new AskQuestionsTool();
        $def = $tool->definition();
        self::assertSame('ask_questions', $def['name']);
        self::assertSame(['questions'], $def['input_schema']['required']);
    }

    public function testFormatsSingleSelectMultiSelectCustomAndStyleIds(): void
    {
        $tool = new AskQuestionsTool();
        $conv = $this->createStub(ConversationEntity::class);
        $user = $this->createStub(UserEntity::class);

        $input = [
            'title' => 'Direction créative',
            'questions' => [
                [
                    'id' => 'mood',
                    'question' => 'Quelle ambiance visuelle ?',
                    'multi_select' => false,
                    'options' => [
                        ['label' => 'Éditorial papier', 'swatch' => '#F6F3EC,#18181B,#5C7C67', 'style_id' => 'editorial-paper', 'recommended' => true],
                        ['label' => 'Dark tech ciné', 'swatch' => '#09090B,#FFFFFF,#6366F1', 'style_id' => 'dark-tech'],
                    ],
                ],
                [
                    'id' => 'elements',
                    'question' => 'Quels éléments sonores ?',
                    'multi_select' => true,
                    'options' => [
                        ['label' => 'Voix off FR'],
                        ['label' => 'Musique originale'],
                        ['label' => 'Micro-SFX'],
                    ],
                ],
                [
                    'id' => 'format',
                    'question' => 'Format cible ?',
                    'options' => [
                        ['label' => '1:1 Carré'],
                        ['label' => '16:9 Paysage'],
                    ],
                ],
            ],
            '_response' => [
                'answers' => [
                    'mood' => ['selected' => ['Éditorial papier', 'Dark tech ciné']], // single-select keeps first valid
                    'elements' => ['selected' => ['Voix off FR', 'Musique originale', 'Option inventée'], 'custom' => 'Rythme posé'],
                    'format' => ['selected' => [], 'custom' => '9:16 Vertical Stories'],
                ],
            ],
        ];

        $result = $tool->call($conv, $user, $input);

        self::assertSame('answered', $result['status']);
        self::assertCount(3, $result['answers']);
        self::assertSame(['Éditorial papier'], $result['answers'][0]['selected']);
        self::assertSame(['editorial-paper'], $result['answers'][0]['style_ids']);
        self::assertSame(['Voix off FR', 'Musique originale'], $result['answers'][1]['selected']);
        self::assertSame('Rythme posé', $result['answers'][1]['custom']);
        self::assertSame([], $result['answers'][2]['selected']);
        self::assertSame('9:16 Vertical Stories', $result['answers'][2]['custom']);
    }

    public function testSkippedReturnsCarteBlancheResult(): void
    {
        $tool = new AskQuestionsTool();
        $conv = $this->createStub(ConversationEntity::class);
        $user = $this->createStub(UserEntity::class);

        $result = $tool->call($conv, $user, [
            'questions' => [
                ['id' => 'q1', 'question' => 'Format ?', 'options' => [['label' => '1:1'], ['label' => '16:9']]],
            ],
            '_response' => ['skipped' => true],
        ]);

        self::assertSame('skipped', $result['status']);
        self::assertSame([], $result['answers']);
        self::assertStringContainsString('carte blanche', $result['note']);
    }

    public function testSanitizeStripsInvalidSwatchesAndCapsLimits(): void
    {
        $clean = AskQuestionsTool::sanitizeQuestions([
            [
                'id' => 'a b!',
                'question' => 'Palette ?',
                'options' => [
                    ['label' => 'Clean', 'swatch' => '#FFF, javascript:alert(1), #123456, nothex, #000'],
                ],
            ],
        ]);

        self::assertCount(1, $clean);
        self::assertSame('a_b_', $clean[0]['id']);
        self::assertSame('#FFF,#123456,#000', $clean[0]['options'][0]['swatch']);
    }

    public function testSanitizeStripsIdenticalSwatchesOnNonVisualQuestions(): void
    {
        $clean = AskQuestionsTool::sanitizeQuestions([
            [
                'id' => 'public',
                'question' => 'Quel public ?',
                'options' => [
                    ['label' => 'Débutants', 'swatch' => '#F7F5F0,#17202A,#E65A3A'],
                    ['label' => 'Étudiants', 'swatch' => '#f7f5f0,#17202a,#e65a3a'],
                    ['label' => 'Professionnels', 'swatch' => '#F7F5F0,#17202A,#E65A3A'],
                ],
            ],
            [
                'id' => 'style',
                'question' => 'Quelle ambiance visuelle ?',
                'options' => [
                    ['label' => 'Éditorial papier', 'swatch' => '#F6F3EC,#18181B,#5C7C67'],
                    ['label' => 'Verre liquide', 'swatch' => '#09090B,#FFFFFF,#38BDF8'],
                ],
            ],
        ]);

        self::assertArrayNotHasKey('swatch', $clean[0]['options'][0]);
        self::assertArrayNotHasKey('swatch', $clean[0]['options'][1]);
        self::assertArrayNotHasKey('swatch', $clean[0]['options'][2]);
        self::assertSame('#F6F3EC,#18181B,#5C7C67', $clean[1]['options'][0]['swatch']);
        self::assertSame('#09090B,#FFFFFF,#38BDF8', $clean[1]['options'][1]['swatch']);
    }
}
