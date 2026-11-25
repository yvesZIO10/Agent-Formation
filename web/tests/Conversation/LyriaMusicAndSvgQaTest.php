<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Agent\Application\MusicAnalyzer;
use Agent\Application\VoiceProcessor;
use Agent\Infrastructure\MusicGenerator;
use Conversation\Application\ConversationTurns;
use Conversation\Application\Tools\Draft2dVideoTool;
use Conversation\Application\Tools\GenerateMusicTool;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

final class LyriaMusicAndSvgQaTest extends TestCase
{
    public function testMusicAnalyzerMeasuresExactBpmAndDropOnSyntheticTrack(): void
    {
        $sr = 16000;
        $durS = 16.0;
        $n = (int) ($sr * $durS);
        $samples = array_fill(0, $n, 0.0);

        // Soft ambient intro (0..8.0s), then energetic 120 BPM bass + synth drop starting right at 8.00s
        for ($i = 0; $i < $n; $i++) {
            $t = $i / $sr;
            $beatPhase = fmod($t, 0.5); // 120 BPM = 0.500s per beat
            if ($t < 8.0) {
                $samples[$i] = 0.06 * sin(2 * M_PI * 220 * $t) + 0.04 * exp(-$beatPhase * 28.0) * sin(2 * M_PI * 90 * $t);
            } else {
                $kick = 0.72 * exp(-$beatPhase * 18.0) * sin(2 * M_PI * (55 + 80 * exp(-$beatPhase * 22.0)) * $t);
                $pad = 0.22 * sin(2 * M_PI * 440 * $t);
                $samples[$i] = max(-0.98, min(0.98, $kick + $pad));
            }
        }

        $wav = (new VoiceProcessor())->encodeWavMono($sr, $samples);
        $info = (new MusicAnalyzer())->analyzeBytes($wav, 'wav');

        self::assertEqualsWithDelta(16.0, $info['duration_s'], 0.05);
        self::assertGreaterThanOrEqual(116.0, $info['bpm']);
        self::assertLessThanOrEqual(124.0, $info['bpm']);
        self::assertGreaterThanOrEqual(7.6, $info['drop_s'], 'drop should lock near 8.0s');
        self::assertLessThanOrEqual(8.4, $info['drop_s'], 'drop should lock near 8.0s');
        self::assertGreaterThan(0.15, $info['drop_strength']);
        self::assertCount(16, $info['energy_curve']);
        self::assertLessThan($info['energy_curve'][9], $info['energy_curve'][2]);
    }

    public function testMusicGeneratorParsesSseAndRetriesOnRecitation(): void
    {
        $fakeMp3 = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x11", 40), 120);
        $b64 = base64_encode($fakeMp3);
        $half = (int) floor(strlen($b64) / 2);
        $chunk1 = substr($b64, 0, $half);
        $chunk2 = substr($b64, $half);

        $recitationSse = "data: " . json_encode([
            'choices' => [['delta' => ['content' => '<instrumental>'], 'finish_reason' => null]],
        ]) . "\n\n" . "data: " . json_encode([
            'choices' => [['delta' => ['content' => ''], 'finish_reason' => 'error', 'native_finish_reason' => 'RECITATION']],
        ]) . "\n\ndata: [DONE]\n\n";

        $okSse = "data: " . json_encode([
            'choices' => [['delta' => ['content' => '<instrumental>', 'audio' => ['data' => $chunk1]], 'finish_reason' => null]],
        ]) . "\n\n" . "data: " . json_encode([
            'choices' => [['delta' => ['audio' => ['data' => $chunk2]], 'finish_reason' => 'stop', 'native_finish_reason' => 'STOP']],
        ]) . "\n\ndata: [DONE]\n\n";

        $calls = 0;
        $mockClient = new class($recitationSse, $okSse, $calls) implements GuardedClientInterface {
            public function __construct(
                private string $first,
                private string $second,
                private int &$calls,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                $body = $this->calls === 1 ? $this->first : $this->second;
                $stream = (new StreamFactory())->createStream($body);

                return new Response($stream, 200, ['Content-Type' => 'text/event-stream']);
            }

            public function withHttpsOnly(): static { return $this; }
            public function withMaxBytes(int $bytes): static { return $this; }
            public function withMaxDuration(float $seconds): static { return $this; }
            public function withIdleTimeout(float $seconds): static { return $this; }
            public function sendStreaming(RequestInterface $request): StreamedResponse
            {
                throw new \RuntimeException('not used in test');
            }
        };

        $gen = new MusicGenerator(
            $mockClient,
            new RequestFactory(),
            new StreamFactory(),
            'test-openrouter-key',
        );
        $res = $gen->generate('Modern French synth launch track, 120 BPM', 'clip');

        self::assertSame(2, $calls, 'MusicGenerator must retry once automatically on RECITATION');
        self::assertSame('audio/mpeg', $res['mime']);
        self::assertSame('mp3', $res['ext']);
        self::assertSame(MusicGenerator::CLIP_MODEL, $res['model']);
        self::assertSame($fakeMp3, $res['bytes']);
    }

    public function testComputeOffsetAlignsDropCleanly(): void
    {
        // Drop at 12.40s, target at 5.18s -> slice starts at 7.22s
        self::assertEqualsWithDelta(7.22, GenerateMusicTool::computeOffset(12.40, 5.18, 124.0, 30.7), 0.001);
        // No target -> start at 0
        self::assertSame(0.0, GenerateMusicTool::computeOffset(10.0, null, 120.0, 30.0));
        // Drop earlier than target -> bar-aligned shift >= 0
        $shifted = GenerateMusicTool::computeOffset(3.0, 5.0, 120.0, 30.0);
        self::assertGreaterThanOrEqual(0.0, $shifted);
        self::assertLessThan(4.0, $shifted);
    }

    public function testContactSheetPreservesSquareAspectAndSupports12FramesPerSheet(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD extension required');
        }
        $img = imagecreatetruecolor(720, 720);
        $col = imagecolorallocate($img, 16, 185, 129);
        imagefilledrectangle($img, 0, 0, 719, 719, $col);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $chunk12 = [];
        for ($i = 1; $i <= 12; $i++) {
            $chunk12[] = ['scene' => $i, 'raw' => $png];
        }
        [$jpeg, $mime] = ConversationTurns::buildContactSheet($chunk12);
        self::assertSame('image/jpeg', $mime);
        self::assertNotNull($jpeg);

        $out = imagecreatefromstring($jpeg);
        self::assertInstanceOf(\GdImage::class, $out);
        $w = imagesx($out);
        $h = imagesy($out);

        // 4 columns x 3 rows of square 400x400 cells (+ 4px padding): ratio ~4:3 (1.33), NEVER 16:9 squashed!
        $ratio = $w / max(1, $h);
        self::assertGreaterThan(1.25, $ratio);
        self::assertLessThan(1.40, $ratio);
    }

    public function testToolsRegistrationAndSchemaSupportLyriaAnd24Frames(): void
    {
        self::assertContains(GenerateMusicTool::class, ConversationModuleBootstrapper::TOOLS);

        $rc = new \ReflectionClass(Draft2dVideoTool::class);
        /** @var Draft2dVideoTool $tool */
        $tool = $rc->newInstanceWithoutConstructor();
        $props = (array) ($tool->definition()['input_schema']['properties'] ?? []);
        self::assertArrayHasKey('music_target_drop_s', $props);
        self::assertArrayHasKey('music_offset_s', $props);
        self::assertSame(24, $props['preview_times']['maxItems'] ?? null);
    }
}
