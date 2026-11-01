<?php
declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\AudioPreparation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Réunions (t05, 28/09) : un long audio est recompressé en voix légère, découpé en tranches que le fournisseur accepte. */
final class AudioPreparationTest extends TestCase
{
    public function testAMeetingBecomesLightVoiceAndItsLengthIsRead(): void
    {
        $preparation = new AudioPreparation();
        if (!$preparation->available()) { self::markTestSkipped('ffmpeg is not installed here.'); }
        $ffmpeg = (new \Symfony\Component\Process\ExecutableFinder())->find('ffmpeg') ?? (string) env('FFMPEG_BINARY', 'ffmpeg');
        $wav = tempnam(sys_get_temp_dir(), 'tone') . '.wav';
        (new Process([$ffmpeg, '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', $wav]))->mustRun();
        $bytes = (string) file_get_contents($wav);
        unlink($wav);

        self::assertEqualsWithDelta(3.0, $preparation->duration($bytes, 'wav'), 0.1);
        $parts = $preparation->parts($bytes, 'wav');
        self::assertCount(1, $parts, 'short audio stays one part');
        self::assertSame([0.0, 'audio/webm'], [$parts[0]['offset'], $parts[0]['mime_type']]);
        self::assertStringStartsWith("\x1A\x45\xDF\xA3", $parts[0]['bytes'], 'a WebM (Opus) file');
        self::assertLessThan(strlen($bytes), strlen($parts[0]['bytes']));
    }

    /** 27/10 : le modèle des Réunions refuse plus de 1 400 s par fichier ; 67 min partaient d'un bloc. */
    public function testALongMeetingIsCutInPartsTheProviderAccepts(): void
    {
        $preparation = new AudioPreparation();
        if (!$preparation->available()) { self::markTestSkipped('ffmpeg is not installed here.'); }
        $ffmpeg = (new \Symfony\Component\Process\ExecutableFinder())->find('ffmpeg') ?? (string) env('FFMPEG_BINARY', 'ffmpeg');
        $file = tempnam(sys_get_temp_dir(), 'tone') . '.webm';
        $seconds = AudioPreparation::PART_SECONDS * 2 + 60;
        (new Process([$ffmpeg, '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=300:duration=' . $seconds,
            '-ac', '1', '-ar', '16000', '-c:a', 'libopus', '-b:a', '8k', $file]))->setTimeout(300)->mustRun();
        $bytes = (string) file_get_contents($file);
        unlink($file);

        $parts = $preparation->parts($bytes, 'webm');
        $step = (float) AudioPreparation::PART_SECONDS;
        self::assertSame([0.0, $step, $step * 2], array_column($parts, 'offset'));
        self::assertLessThan(1400, AudioPreparation::PART_SECONDS + 30, 'a part stays under the provider limit');
    }
}
