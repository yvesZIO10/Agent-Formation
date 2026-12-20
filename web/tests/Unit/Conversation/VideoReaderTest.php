<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Infrastructure\VideoReader;
use PHPUnit\Framework\TestCase;

/** The video reading model writes on what ffmpeg measured: the duration, the image, the cuts between shots. */
final class VideoReaderTest extends TestCase
{
    public function testTheMeasuresOfFfmpegAreRead(): void
    {
        $log = <<<LOG
            Input #0, mov,mp4,m4a,3gp,3g2,mj2, from 'video.mp4':
              Duration: 00:01:23.45, start: 0.000000, bitrate: 1205 kb/s
              Stream #0:0[0x1](und): Video: h264 (High) (avc1 / 0x31637661), yuv420p(progressive), 1920x1080 [SAR 1:1 DAR 16:9], 1070 kb/s, 30 fps
              Stream #0:1[0x2](und): Audio: aac (LC) (mp4a / 0x6134706D), 48000 Hz, stereo, fltp, 128 kb/s
            [Parsed_showinfo_1 @ 0x55d] n:   0 pts:  123000 pts_time:4.1     duration:   1000 fmt:yuv420p
            [Parsed_showinfo_1 @ 0x55d] n:   1 pts:  310000 pts_time:10.333  duration:   1000 fmt:yuv420p
            [Parsed_showinfo_1 @ 0x55d] n:   2 pts:  310100 pts_time:10.34   duration:   1000 fmt:yuv420p
            LOG;

        self::assertSame(['duration' => 83.45, 'size' => '1920x1080', 'cuts' => [4.1, 10.3]], VideoReader::facts($log));
    }

    public function testTheTimesReadInMinutesAndTheMeasuresReachThePrompt(): void
    {
        self::assertSame('1:05.3', VideoReader::time(65.3));
        self::assertSame('0:04.1', VideoReader::time(4.1));

        $prompt = VideoReader::prompt(['duration' => 83.45, 'size' => '1920x1080', 'cuts' => [4.1, 65.3]], 'Bonjour à tous.');
        self::assertStringContainsString('Durée : 1:23.5. Résolution : 1920x1080.', $prompt);
        self::assertStringContainsString('Coupes mesurées : 0:04.1, 1:05.3.', $prompt);
        self::assertStringContainsString('Bonjour à tous.', $prompt);
        self::assertStringContainsString('## Plans', $prompt);
    }
}
