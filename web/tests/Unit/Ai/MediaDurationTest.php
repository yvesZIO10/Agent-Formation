<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\MediaDuration;
use Laminas\Diactoros\{Stream, UploadedFile};
use PHPUnit\Framework\TestCase;

/** La durée d'une vidéo fournie, lue dans son en-tête MP4 : l'hébergement n'a pas ffprobe. */
final class MediaDurationTest extends TestCase
{
    private static function atom(string $type, string $body): string
    {
        return pack('N', 8 + strlen($body)) . $type . $body;
    }

    /** Un MP4 minimal : ftyp, les images (mdat), puis moov/mvhd, comme l'écrit un encodeur sans faststart. */
    private static function mp4(int $scale, int $duration, bool $v1 = false, bool $moovFirst = false): string
    {
        $mvhd = self::atom('mvhd', $v1
            ? "\x01\x00\x00\x00" . str_repeat("\x00", 16) . pack('N', $scale) . pack('J', $duration) . str_repeat("\x00", 80)
            : "\x00\x00\x00\x00" . str_repeat("\x00", 8) . pack('N', $scale) . pack('N', $duration) . str_repeat("\x00", 80));
        $moov = self::atom('moov', $mvhd);
        $mdat = self::atom('mdat', str_repeat("\xAB", 4096));
        $ftyp = self::atom('ftyp', 'isom' . "\x00\x00\x02\x00" . 'isomiso2mp41');

        return $ftyp . ($moovFirst ? $moov . $mdat : $mdat . $moov);
    }

    private static function stream(string $bytes)
    {
        $h = fopen('php://temp', 'w+b'); fwrite($h, $bytes); rewind($h);
        return $h;
    }

    public function testTheDurationIsReadFromTheMovieHeaderWhereverItSits(): void
    {
        self::assertSame(5.042, MediaDuration::seconds(self::stream(self::mp4(1000, 5042))));
        self::assertSame(10.09, MediaDuration::seconds(self::stream(self::mp4(90000, 908100, moovFirst: true))));
        self::assertSame(12.5, MediaDuration::seconds(self::stream(self::mp4(600, 7500, v1: true))));
        self::assertNull(MediaDuration::seconds(self::stream('{"not":"a video"}')));
    }

    public function testWebmAndSoundsAreMeasuredToo(): void
    {
        // Fichiers de 2,5 s produits par ffmpeg (ffprobe : webm 2,508, opus 2,5065, les autres 2,5).
        // Le MP3 compte le remplissage de l'encodeur : 2,534.
        $dir = dirname(__DIR__, 2) . '/Fixtures/media/';
        foreach (['clip.webm' => 2.508, 'voice.wav' => 2.5, 'voice.flac' => 2.5, 'voice.ogg' => 2.5, 'voice.opus' => 2.5,
            'voice.m4a' => 2.5, 'voice-cbr.mp3' => 2.534, 'voice-vbr.mp3' => 2.534] as $name => $seconds) {
            self::assertEqualsWithDelta($seconds, MediaDuration::seconds(fopen($dir . $name, 'rb')), 0.01, $name);
        }
        // Tronqué : durée inconnue, jamais une erreur.
        self::assertNull(MediaDuration::seconds(self::stream(substr((string) file_get_contents($dir . 'clip.webm'), 0, 20))));
    }

    public function testTheLongestVideoGivenInTheNamedInputsCounts(): void
    {
        $file = fn (string $bytes) => new UploadedFile(new Stream(self::stream($bytes)), strlen($bytes), UPLOAD_ERR_OK, 'x.mp4', 'video/mp4');
        $params = ['media_video' => [$file(self::mp4(1000, 5042))], 'media_audio' => [$file("RIFF....WAVE")], 'prompt' => 'x', 'frames' => [$file(self::mp4(1000, 99000))]];

        self::assertSame(5.042, MediaDuration::ofInputs($params), 'les images de frames ne comptent pas');
        $params['media_audio'] = [$file((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/media/voice.wav'))];
        $params['media_video'] = [$file(self::mp4(1000, 1500))];
        self::assertSame(2.5, MediaDuration::ofInputs($params), 'une voix plus longue que la vidéo compte');
        self::assertNull(MediaDuration::ofInputs(['prompt' => 'x']));
    }
}
