<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Ai\Application\VideoVision\TrainingOutline;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Conversation\Application\VideoVisionAssetBridge;
use PHPUnit\Framework\TestCase;

final class TrainingOutlineTest extends TestCase
{
    private function question(string $prompt, array $answers = [1]): array
    {
        return [
            'type' => 'single', 'prompt' => $prompt, 'choices' => ['Jardin', 'Musée', 'Rivage'],
            'answers' => $answers, 'explanation' => 'Le musée est le premier arrêt après Rivage.',
            'grounded_at_ms' => 6500,
        ];
    }

    public function testNeverGuessAnAnswerOrShiftACorrectChoice(): void
    {
        $raw = [
            $this->question('Mauvais indice ?', [8]),
            $this->question('Aucune réponse ?', []),
            $this->question('Deux bonnes réponses pour un choix unique ?', [0, 1]),
            ['type' => 'true_false', 'choices' => ['Oui', 'Non'], 'prompt' => 'Incomplet', 'answers' => []],
            ['type' => 'true_false', 'choices' => ['Faux', 'Vrai'], 'prompt' => 'Jardin est le musée.', 'answers' => [0]],
            ['choices' => ['Jardin', 'Musée', 'musée']] + $this->question('Deux réponses identiques ?'),
            ['choices' => ['', 'Musée', 'Jardin']] + $this->question('Où sortir ?'),
            ['choices' => ['Musée', '', 'Jardin']] + $this->question('Option supprimée ?'),
            ['type' => 'multiple'] + $this->question('Une option est absente ?', [1, 4]),
        ];
        $clean = VideoVisionAssetBridge::normalizeQuizForCourse($raw);
        self::assertSame(['Jardin est le musée.', 'Où sortir ?'], array_column($clean, 'prompt'));
        self::assertSame([false], $clean[0]['answers']);
        self::assertSame(['Musée', 'Jardin'], $clean[1]['choices']);
        self::assertSame([0], $clean[1]['answers']);
    }

    private function dossier(): array
    {
        $steps = [];
        foreach (['Entrer', 'Changer', 'Descendre', 'Vérifier'] as $i => $title) {
            $steps[] = [
                'step_no' => $i + 1, 'title' => $title, 'start_ms' => 2000 * $i, 'end_ms' => 2000 * ($i + 1),
                'key_moment_ms' => 2000 * $i + 1300, 'gesture_detail' => $title,
                'visual_check' => 'Repérer le cercle.', 'warnings' => $i === 1 ? ['Ne pas rester sur la ligne orange.'] : [],
                'narration_script' => $i < 2 ? 'Changez à Rivage.' : 'Descendez à Musée.',
                'keep_original_audio' => $i === 1, 'audio_cues' => $i === 1 ? [['at_ms' => 3060, 'sound' => 'Signal']] : [],
                'annotation_targets' => $i === 2 ? [['at_ms' => 5800, 'type' => 'arrow', 'x' => 0.4, 'y' => 0.6]] : [],
            ];
        }
        return [
            'summary' => ['title' => 'Rejoindre le musée', 'introduction_script' => 'Bonjour', 'conclusion_script' => 'Merci'],
            'steps' => array_reverse($steps),
            'quiz' => [
                $this->question('Question non corrigeable ?', [9]),
                $this->question('Où un voyageur doit-il descendre ?'),
                $this->question('Où un voyageur doit il descendre ?'),
                $this->question('À quelle station faut-il changer ?', [2]),
            ],
            'montage_notes' => [
                'recommended_audio_mode' => 'keep_original',
                'source_captions' => [['start_ms' => 2500, 'end_ms' => 3600, 'text' => 'Changez à Rivage.']],
            ],
        ];
    }

    public function testSingleReminderRetainsTheWholeActionSourceCaptionsAndWarnings(): void
    {
        $raw = $this->dossier();
        $short = TrainingOutline::prepare($raw, 8000, null);
        self::assertCount(1, $short['steps']);
        $one = $short['steps'][0];
        self::assertSame([1, 0, 8000], [$one['step_no'], $one['start_ms'], $one['end_ms']]);
        self::assertSame('Changez à Rivage. Descendez à Musée.', $one['narration_script']);
        self::assertSame(['Ne pas rester sur la ligne orange.'], $one['warnings']);
        self::assertSame(3060, $one['audio_cues'][0]['at_ms']);
        self::assertTrue($one['keep_original_audio']);
        self::assertSame(5800, $one['annotation_targets'][0]['at_ms']);
        self::assertSame($raw['montage_notes'], $short['montage_notes']);
        self::assertSame('', $short['summary']['introduction_script']);
        self::assertSame('', $short['summary']['conclusion_script']);
        self::assertCount(1, $short['quiz']);
        self::assertSame('Où un voyageur doit-il descendre ?', $short['quiz'][0]['prompt']);
        self::assertSame($short, TrainingOutline::prepare($short, 8000, null));
    }

    public function testOtherLengthsAndExplicitFormatsAreRespected(): void
    {
        $raw = $this->dossier();
        foreach ([null, 0, 46000, 240000] as $ms) {
            $prepared = TrainingOutline::prepare($raw, $ms, null);
            self::assertCount(4, $prepared['steps']);
            self::assertCount(2, $prepared['quiz']);
            self::assertSame('Bonjour', $prepared['summary']['introduction_script']);
        }
        $medium = TrainingOutline::prepare($raw, 23000, '');
        self::assertCount(2, $medium['steps']);
        self::assertSame(23000, $medium['steps'][1]['end_ms']);
        self::assertCount(2, $medium['quiz']);
        $many = TrainingOutline::prepare($raw, 9200, 'Garde les quatre étapes et deux questions.');
        self::assertCount(4, $many['steps']);
        self::assertCount(2, $many['quiz']);
        self::assertCount(1, TrainingOutline::prepare($raw, 9200, 'Un quiz avec deux questions.')['steps']);
        self::assertCount(2, TrainingOutline::prepare($raw, 9200, 'Un quiz avec deux questions.')['quiz']);
    }

    public function testPromptTargetsOneDecisionOnlyForTrainingAndOnlyWhenShort(): void
    {
        $prompt = static fn(string $mode, float $duration): string => VideoVisionPrompts::buildPrompt(
            new VideoVisionRequest('', 'video/mp4', 'consigne.mp4', $mode, 'test',
                facts: ['duration' => $duration, 'size' => null, 'fps' => 24.0, 'has_audio' => true, 'cuts' => []]),
            true,
        );
        self::assertStringContainsString('une seule question', $prompt('training', 10));
        self::assertStringNotContainsString('3 à 6 questions', $prompt('training', 10));
        self::assertStringNotContainsString('une seule question', $prompt('training', 150));
        self::assertStringNotContainsString('une seule question', $prompt('qa', 10));
    }
}
