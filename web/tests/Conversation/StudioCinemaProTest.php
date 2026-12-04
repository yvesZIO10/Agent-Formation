<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Agent\Application\VoiceProcessor;
use Conversation\Application\Tools\Draft2dVideoTool;
use Conversation\Application\Tools\FetchStockMediaTool;
use Conversation\Application\Tools\PrepareVoiceoverTool;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use PHPUnit\Framework\TestCase;

final class StudioCinemaProTest extends TestCase
{
    public function testVoiceProcessorTrimsLongPausesAndLevelsPhrases(): void
    {
        $proc = new VoiceProcessor();
        $sr = 16000;
        // Build synthetic WAV: quiet phrase (0.3s @ amp 0.12) + long pause (0.60s silence) + loud phrase (0.3s @ amp 0.50)
        $samples = [];
        for ($i = 0; $i < (int) ($sr * 0.30); $i++) {
            $samples[] = 0.12 * sin(2 * M_PI * 300 * $i / $sr);
        }
        for ($i = 0; $i < (int) ($sr * 0.60); $i++) {
            $samples[] = 0.0;
        }
        for ($i = 0; $i < (int) ($sr * 0.30); $i++) {
            $samples[] = 0.50 * sin(2 * M_PI * 300 * $i / $sr);
        }
        $rawWav = $proc->encodeWavMono($sr, $samples);

        $res = $proc->processWav($rawWav, trimPauses: true, levelPhrases: true);
        self::assertSame(1, $res['trimmed_pauses'], '0.60s pause (>0.28s) must be trimmed once to ~0.20s');
        self::assertLessThan(950, $res['duration_ms'], 'Total duration must shrink from 1200ms to ~800ms');
        self::assertGreaterThan(650, $res['duration_ms']);
        self::assertCount(2, $res['segments']);

        // Verify quiet phrase was boosted toward median level (gain ratio between phrases tightened)
        $decoded = $proc->decodeWavMono($res['wav']);
        self::assertNotNull($decoded);
        $s0 = $res['segments'][0];
        $s1 = $res['segments'][1];
        $rms = static function (array $arr, int $a, int $b): float {
            $sum = 0.0;
            $n = max(1, $b - $a);
            for ($k = $a; $k < $b && $k < count($arr); $k++) {
                $sum += $arr[$k] * $arr[$k];
            }

            return sqrt($sum / $n);
        };
        $r0 = $rms($decoded['samples'], (int) ($s0['start_ms'] * $sr / 1000), (int) ($s0['end_ms'] * $sr / 1000));
        $r1 = $rms($decoded['samples'], (int) ($s1['start_ms'] * $sr / 1000), (int) ($s1['end_ms'] * $sr / 1000));
        // From 0.24 before: the quiet phrase is doubled, never more (+6 dB), so that its noise is not amplified with it.
        self::assertGreaterThan(0.45, $r0 / max($r1, 1e-6), 'phrase leveling must bring the quiet phrase to twice its level');
        self::assertLessThan(0.5, $r0 / max($r1, 1e-6), 'never beyond the +6 dB cap');
    }

    public function testNewStudioToolsAreRegisteredInBootstrapper(): void
    {
        self::assertContains(FetchStockMediaTool::class, ConversationModuleBootstrapper::TOOLS);
        // Since 03/12/2026 a film is made by the film studio alone: the server 2D engine is no longer given to the agent,
        // and the tools that gather real media stay, for a hybrid film.
        self::assertContains(\Conversation\Application\Tools\MakeFilmTool::class, ConversationModuleBootstrapper::TOOLS);
        self::assertNotContains(PrepareVoiceoverTool::class, ConversationModuleBootstrapper::TOOLS);
        self::assertNotContains(Draft2dVideoTool::class, ConversationModuleBootstrapper::TOOLS);
    }

    public function testDraft2dVideoSchemaExposesMultiFormatAnd8Subframes(): void
    {
        $ref = new \ReflectionClass(Draft2dVideoTool::class);
        $tool = $ref->newInstanceWithoutConstructor();
        $def = $tool->definition();
        $props = (array) ($def['input_schema']['properties'] ?? []);

        self::assertArrayHasKey('aspect_ratio', $props);
        self::assertSame(['16:9', '1:1', '9:16', '4:5'], $props['aspect_ratio']['enum']);
        self::assertArrayHasKey('width', $props);
        self::assertArrayHasKey('height', $props);
        self::assertArrayHasKey('motion_blur_subframes', $props);
        self::assertSame(8, $props['motion_blur_subframes']['maximum']);
        self::assertArrayHasKey('end_fade_s', $props);
    }
}
