<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Editing\Timeline;
use Ai\Infrastructure\Services\Editing\TimelineRenderer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** t16 lot 1, 28/09 : le montage comme données, rendu par le serveur. */
final class TimelineTest extends TestCase
{
    public function testAnEditAddsUpToTheFrameWithItsTransitions(): void
    {
        $timeline = Timeline::normalize([
            'clips' => [
                ['take' => 'a', 'in' => 0.2, 'out' => 3.0],
                ['take' => 'b', 'out' => 2.5, 'transition' => ['type' => 'dissolve', 'duration' => 0.5]],
                ['take' => 'c', 'in' => 0.5, 'out' => 3.5, 'speed' => 0.8],
                ['take' => 'a', 'in' => 3, 'transition' => ['type' => 'fadeblack', 'duration' => 0.6]],
            ],
            'audio' => [['take' => 'music', 'fade_out' => 1.5]],
            'titles' => [['text' => 'NKOA — Eau de parfum', 'start' => 10, 'end' => 12, 'font' => 'font']],
        ]);
        self::assertSame(['a', 'b', 'c', 'music', 'font'], Timeline::takes($timeline));

        $media = ['a' => ['file' => 'a.mp4', 'duration' => 7.0], 'b' => ['file' => 'b.mp4', 'duration' => 5.0], 'c' => ['file' => 'c.mp4', 'duration' => 5.0],
            'music' => ['file' => 'm.mp3', 'duration' => 30.0], 'font' => ['file' => 'f.ttf', 'duration' => null]];
        [$args, $graph, $length] = (new TimelineRenderer('ffmpeg'))->plan($timeline, $media, sys_get_temp_dir());

        // 2.8 + 2.5 − 0.5 + 3/0.8 + 4 (the last clip runs to the end of its take) − 0.6
        self::assertSame(11.95, $length);
        self::assertStringContainsString('xfade=transition=dissolve:duration=0.5:offset=2.3', $graph);
        self::assertStringContainsString('xfade=transition=fadeblack:duration=0.6:offset=7.95', $graph);
        self::assertStringContainsString('concat=n=2', $graph);
        self::assertStringContainsString('fontfile=f.ttf:textfile=title0-0.txt', $graph);
        self::assertStringContainsString('loudnorm=I=-14', $graph);
        self::assertSame('11.95', $args[array_search('-t', array_reverse($args, true), true) + 1]);
        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'title0.txt');
    }

    public function testAShotsGradeAddsToTheFilmsAndTheLookComesLast(): void
    {
        // Warmer shot on a film that is already a little warm: 6500 − (0.6 + 0.2) × 2500.
        self::assertSame('colortemperature=temperature=4500', TimelineRenderer::grade(['temperature' => 0.6], ['temperature' => 0.2]));
        self::assertSame('eq=brightness=0.040:contrast=1.250:saturation=1.000', TimelineRenderer::grade(['exposure' => 0.2], ['contrast' => 0.5]));
        self::assertSame('', TimelineRenderer::grade([], []));

        $timeline = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 2, 'grade' => ['exposure' => 5]]], 'grade' => ['look' => 'bw']]);
        self::assertSame(1.0, $timeline['clips'][0]['grade']['exposure'], 'bounded to 1');
        [, $graph] = (new TimelineRenderer('ffmpeg'))->plan($timeline, ['a' => ['file' => 'a.mp4', 'duration' => 3.0]], sys_get_temp_dir());
        self::assertStringContainsString('hue=s=0', $graph);
        self::assertStringContainsString('eq=brightness=0.200', $graph);
    }

    public function testRampsMovesGreenScreensAndEffectsReachTheGraph(): void
    {
        $timeline = Timeline::normalize(['clips' => [
            ['take' => 'a', 'in' => 1, 'out' => 5, 'speed' => 0.5, 'speed_end' => 2, 'motion' => ['to' => ['zoom' => 1.5, 'x' => 1]], 'effects' => [['type' => 'glow', 'amount' => 0.5]]],
            ['take' => 'g', 'out' => 2, 'key' => ['background' => 'bg'], 'effects' => [['type' => 'blur', 'amount' => 2]]],
        ], 'effects' => [['type' => 'grain', 'amount' => 0.25]], 'titles' => [['text' => 'NKOA', 'start' => 0, 'end' => 1, 'size' => 90]]]);
        self::assertSame(1.0, $timeline['clips'][1]['effects'][0]['amount'], 'bounded to 1');
        self::assertSame(['a', 'g', 'bg'], Timeline::takes($timeline));
        // 4 s of take from 0.5× to 2×: 4 / 1.5 × ln 4.
        self::assertEqualsWithDelta(4 / 1.5 * log(4), Timeline::clipLength($timeline['clips'][0], 4), 1e-9);

        $media = ['a' => ['file' => 'a.mp4', 'duration' => 6.0], 'g' => ['file' => 'g.mp4', 'duration' => 3.0], 'bg' => ['file' => 'bg.png', 'duration' => null, 'kind' => 'image']];
        [$args, $graph, $length] = (new TimelineRenderer('ffmpeg'))->plan($timeline, $media, sys_get_temp_dir());
        self::assertSame(round(4 / 1.5 * log(4) + 2, 3), $length);
        self::assertStringContainsString('log((0.5+(1.5)*', $graph);
        self::assertStringContainsString("scale=w='2*trunc(1920*", $graph);
        self::assertStringContainsString('chromakey=color=0x00FF00', $graph);
        self::assertStringContainsString('blend=all_mode=screen', $graph);
        self::assertStringContainsString('noise=alls=10', $graph);
        self::assertContains('-loop', $args, 'the background image lasts the shot');

        // The preview is the same edit at 640 px, titles scaled with it.
        $small = TimelineRenderer::small($timeline);
        self::assertSame([640, 360, 30], [$small['format']['width'], $small['format']['height'], $small['titles'][0]['size']]);
        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'title0.txt');
    }

    public function testTheMusicDipsUnderTheVoiceAndTheShotsKeepTheirSound(): void
    {
        $timeline = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 3, 'volume' => 0.8, 'speed' => 0.5], ['take' => 'b', 'out' => 2, 'transition' => ['type' => 'fade', 'duration' => 0.5]]],
            'audio' => [['take' => 'm'], ['take' => 'v', 'start' => 1], ['take' => 'fx', 'role' => 'sfx']], 'loudness' => -23]);
        self::assertSame(0.7, $timeline['ducking']);
        self::assertSame(0.0, $timeline['clips'][1]['volume'], 'a shot is silent unless asked');
        $media = ['a' => ['file' => 'a.mp4', 'duration' => 6.0, 'audio' => true], 'b' => ['file' => 'b.mp4', 'duration' => 3.0, 'audio' => true],
            'm' => ['file' => 'm.mp3', 'duration' => 20.0, 'role' => null], 'v' => ['file' => 'v.mp3', 'duration' => 4.0, 'role' => 'voice'], 'fx' => ['file' => 'fx.wav', 'duration' => 1.0]];
        $renderer = new TimelineRenderer('ffmpeg');
        [, $graph] = $renderer->plan($timeline, $media, sys_get_temp_dir());
        // The voice keys the compressor on the music; the effect is mixed without dipping.
        self::assertStringContainsString('[a1]asplit=2[vkey][vmix]', $graph);
        self::assertStringContainsString('[a0][vkey]sidechaincompress=', $graph);
        self::assertStringContainsString('mix=0.7[ducked]', $graph);
        self::assertStringContainsString('[vmix][ducked][a2][sj1]amix=inputs=4', $graph);
        // The first shot's sound at half speed, crossfaded into the silent second shot like the picture.
        self::assertStringContainsString('atempo=0.5,volume=0.8', $graph);
        self::assertStringContainsString('[sa0][sa1]acrossfade=d=0.5', $graph);
        self::assertStringContainsString('loudnorm=I=-23:TP=-1.5:LRA=11,', $graph);
        self::assertStringContainsString('alimiter=limit=0.89', $graph);

        // Second pass: the first pass's measure corrects linearly.
        [, $graph] = $renderer->plan($timeline, $media, sys_get_temp_dir(), false, ['input_i' => '-19.2', 'input_tp' => '-3.1', 'input_lra' => '4.0', 'input_thresh' => '-29.5', 'target_offset' => '0.2']);
        self::assertStringContainsString('measured_I=-19.2:measured_TP=-3.1:measured_LRA=4.0:measured_thresh=-29.5:offset=0.2:linear=true', $graph);
    }

    public function testShotsAreMatchedInColourAndCropsFollowTheSubject(): void
    {
        // A warm, flat shot pulled all the way to a neutral reference: same level and spread per channel.
        [$r, $g, $b] = TimelineRenderer::transfer(['mean' => [150, 110, 80], 'std' => [30, 30, 30]], ['mean' => [120, 120, 120], 'std' => [36, 36, 36]], 1.0);
        self::assertSame([1.2, -60.0], $r);
        self::assertEqualsWithDelta(120, 150 * $r[0] + $r[1], 1e-9);
        self::assertEqualsWithDelta(120, 80 * $b[0] + $b[1], 1e-9);
        self::assertSame([1.0, 0.0], TimelineRenderer::transfer(['mean' => [1, 2, 3], 'std' => [9, 9, 9]], ['mean' => [5, 5, 5], 'std' => [9, 9, 9]], 0.0)[0]);

        // Detail on the right of a 16:9 frame: the 9:16 crop slides right; detail in the middle stays centred.
        $frame = str_repeat("\x10\x10\x10", 16 * 9);
        for ($y = 3; $y < 6; $y++) { for ($x = 12; $x < 15; $x++) { $frame = substr_replace($frame, "\xF0\xF0\xF0", ($y * 16 + $x) * 3, 3); } }
        $stats = TimelineRenderer::measure([$frame], 16, 9);
        self::assertGreaterThan(0.75, $stats['center'][0]);
        self::assertGreaterThan(0.8, TimelineRenderer::aim($stats, 9 / 16)['x']);
        self::assertNull(TimelineRenderer::aim(['center' => [0.5, 0.5], 'aspect' => 16 / 9], 9 / 16));

        $timeline = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 2, 'focus' => ['x' => 1]]], 'match' => ['reference' => 'style']]);
        self::assertSame(['a', 'style'], Timeline::takes($timeline));
        $timeline['clips'][0]['_match'] = [[1.1, -5], [1, 0], [0.9, 4]];
        [, $graph] = (new TimelineRenderer('ffmpeg'))->plan($timeline, ['a' => ['file' => 'a.mp4', 'duration' => 3.0]], sys_get_temp_dir());
        self::assertStringContainsString("lutrgb=r='clip(val*1.1+-5,0,255)'", $graph);
        self::assertStringContainsString('crop=1920:1080:(iw-ow)*1:(ih-oh)*0.5', $graph);
    }

    public function testAShotCanStayWholeOnABlurredCopyOfItself(): void
    {
        // t09 idea (Fal Agent, 29/09): a vertical app screen in a horizontal film is not cut in half.
        $timeline = Timeline::normalize(['format' => ['width' => 1920, 'height' => 1080], 'clips' => [['take' => 'a', 'out' => 2, 'fit' => 'blur'], ['take' => 'a', 'out' => 2, 'fit' => 'nope']]]);
        self::assertSame(['blur', null], array_column($timeline['clips'], 'fit'));
        [, $graph] = (new TimelineRenderer('ffmpeg'))->plan($timeline, ['a' => ['file' => 'a.mp4', 'duration' => 3.0]], sys_get_temp_dir());
        self::assertStringContainsString('split[c0s1][c0s2]', $graph);
        self::assertStringContainsString('crop=1920:1080,gblur=sigma=30', $graph);
        self::assertStringContainsString('[c0bg][c0fg]overlay=(W-w)/2:(H-h)/2', $graph);
        self::assertStringNotContainsString('split[c1s1]', $graph, 'the film’s own framing for the other shot');
    }

    public function testACardIsAShotAsLongAsItsLine(): void
    {
        // A still (render_card) held for its whole line, not a single frame then a freeze.
        $timeline = Timeline::normalize(['clips' => [['take' => 'card', 'out' => 4]]]);
        [$args] = (new TimelineRenderer('ffmpeg'))->plan($timeline, ['card' => ['file' => 'card.png', 'duration' => null, 'kind' => 'image']], sys_get_temp_dir());
        self::assertSame(['-loop', '1', '-framerate', '25', '-t', '4', '-i', 'card.png'], array_slice($args, array_search('-loop', $args, true), 8));
    }

    public function testThePersonsRetouchesAreSaidLineByLine(): void
    {
        $before = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 2], ['take' => 'b', 'out' => 2]]]);
        $after = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 2], ['take' => 'c', 'out' => 1.5, 'transition' => ['type' => 'dissolve']]],
            'titles' => [['text' => 'NKOA', 'start' => 0, 'end' => 1]], 'grade' => ['look' => 'warm']]);
        self::assertSame(['plan 2 : autre prise (c)', 'plan 2 : fin 2 → 1.5', 'plan 2 : transition coupe franche → dissolve 0.5 s', 'titres modifiés', 'étalonnage du film retouché (look warm)'],
            Timeline::changes($before, $after));
        self::assertSame([], Timeline::changes($before, $before));
        // t24: a transition made slower is a retouch too.
        $slower = $after;
        $slower['clips'][1]['transition']['duration'] = 1.2;
        self::assertSame(['plan 2 : transition dissolve 0.5 s → dissolve 1.2 s'], Timeline::changes($after, $slower));
    }

    public function testTheWholeFilmCanBeShownWholeOnABlurredCopy(): void
    {
        // Recette 01/10: the editor offers « Whole, blurred behind » for the film, and the server dropped it to cover.
        self::assertSame('blur', Timeline::normalize(['format' => ['fit' => 'blur'], 'clips' => [['take' => 'a', 'out' => 2]]])['format']['fit']);
        self::assertSame('cover', Timeline::normalize(['format' => ['fit' => 'stretch'], 'clips' => [['take' => 'a', 'out' => 2]]])['format']['fit']);
    }

    public function testARenderIsForeseenFromItsShotsItsPixelsAndThisServersPace(): void
    {
        // t24: 19.6 s of a vertical film in 8 shots took 51 s here where 20 s were announced (a shot
        // without an out point counted as nothing, the shots themselves as nothing).
        $timeline = Timeline::normalize(['format' => ['width' => 1080, 'height' => 1920],
            'clips' => array_map(fn ($n) => ['take' => "t$n", 'out' => $n < 7 ? 2.5 : null], range(0, 7))]);
        self::assertSame(7 * 2.5 + 5.0 + 8 * 0.5, TimelineRenderer::workload($timeline), 'the last shot runs to its take, 5 s when unknown');
        self::assertSame(7 * 2.5 + 3.0 + 8 * 0.5, TimelineRenderer::workload($timeline, ['t7' => 3.0]));
        self::assertSame(82, TimelineRenderer::expectedSeconds($timeline));
        self::assertSame(52, TimelineRenderer::expectedSeconds($timeline, ['t7' => 3.0], 1.5), 'at this server\'s own pace');
        // A shot at twice its speed lasts half as long; a small format counts a quarter of 1080p at least.
        $fast = Timeline::normalize(['format' => ['width' => 640, 'height' => 360], 'clips' => [['take' => 'a', 'out' => 4, 'speed' => 2]]]);
        self::assertSame(2.0 * 0.25 + 0.5, TimelineRenderer::workload($fast));
    }

    public function testWhatTheEditorAuditFoundStaysFixed(): void
    {
        // t24: a transition that does not fit in what the previous shot shows is a straight cut, in the
        // film and in the editor alike (the previous shot is 1 s, the second transition 1.2 s).
        self::assertSame([0.0, 0.5, 0.0], Timeline::joins(
            [['transition' => null], ['transition' => ['type' => 'fade', 'duration' => 0.5]], ['transition' => ['type' => 'fade', 'duration' => 1.2]]],
            [3.0, 1.0, 4.0]));

        $timeline = Timeline::normalize([
            // An out point past the end of the take stops at its end: 9 s asked of a 5 s take.
            'clips' => [['take' => 'a', 'out' => 9], ['take' => 'b', 'out' => 2, 'effects' => [['type' => 'blur', 'amount' => 0]]]],
            // A music bed longer than the film fades out before its last frame; a track starting after it is dropped.
            'audio' => [['take' => 'music', 'fade_out' => 1], ['take' => 'late', 'start' => 30]],
            'titles' => [['text' => '50 % offerts \\ jusqu’à dimanche', 'start' => 0, 'end' => 2, 'font' => 'font']],
            'overlays' => [['take' => 'logo', 'start' => 0, 'end' => 7]],
        ]);
        $media = ['a' => ['file' => 'a.mp4', 'duration' => 5.0], 'b' => ['file' => 'b.mp4', 'duration' => 5.0], 'music' => ['file' => 'm.mp3', 'duration' => 60.0],
            'late' => ['file' => 'l.mp3', 'duration' => 10.0], 'font' => ['file' => 'f.ttf', 'duration' => null], 'logo' => ['file' => 'logo.gif', 'duration' => null, 'kind' => 'image']];
        $dir = sys_get_temp_dir();
        [$args, $graph, $length] = (new TimelineRenderer('ffmpeg'))->plan($timeline, $media, $dir);

        self::assertSame(7.0, $length);
        self::assertStringContainsString('afade=t=out:st=6:d=1', $graph);
        self::assertNotContains('l.mp3', $args);
        // A « % » or a backslash is drawn as typed.
        self::assertStringContainsString('textfile=title0-0.txt:expansion=none', $graph);
        // An effect at 0 is off.
        self::assertStringNotContainsString('gblur', $graph);
        // An animated GIF is played again and again: the gif demuxer has no -loop.
        self::assertSame(['-stream_loop', '-1', '-t', '7', '-i', 'logo.gif'], array_slice($args, array_search('logo.gif', $args, true) - 5, 6));

        // A subtitle longer than the frame is broken into lines.
        self::assertSame("Une phrase bien trop longue pour\ntenir sur une seule ligne d’un\nfilm vertical",TimelineRenderer::wrap('Une phrase bien trop longue pour tenir sur une seule ligne d’un film vertical', 54, 1080));
    }

    public function testAWrongLineSaysWhereAndWhy(): void
    {
        foreach ([
            [['clips' => []], 'au moins un plan'],
            [['clips' => [['take' => 'a'], ['take' => 'b', 'transition' => ['type' => 'spin']]]], 'transition.type'],
            [['clips' => [['take' => 'a', 'in' => 3, 'out' => 2]]], 'out doit dépasser in'],
            [['clips' => [['take' => 'a']], 'titles' => [['text' => 'X', 'start' => 1, 'end' => 2, 'color' => 'red']]], 'titles[0].color'],
        ] as [$input, $says]) {
            try { Timeline::normalize($input); self::fail($says); }
            catch (InvalidArgumentException $error) { self::assertStringContainsString($says, $error->getMessage()); }
        }
    }

    public function testTheFilmIsWatchedInALightCopyAndDeliveredWhole(): void
    {
        // t24 step 7: 43 MB for 29 s at 1080p was slow to open; on screen, 720 px and about 2.5 Mb/s.
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'light-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $film = $dir . DIRECTORY_SEPARATOR . 'film.mp4';
        $made = new \Symfony\Component\Process\Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=1080x1920:rate=25', '-f', 'lavfi', '-i', 'sine',
            '-t', '2', '-c:v', 'libx264', '-crf', '18', '-c:a', 'aac', '-shortest', $film]);
        $made->run();
        if (!$made->isSuccessful()) { self::markTestSkipped('ffmpeg is not available here.'); }
        $light = new \ReflectionMethod(TimelineRenderer::class, 'light');
        $bytes = $light->invoke(new TimelineRenderer('ffmpeg'), $film, ['width' => 1080, 'height' => 1920], $dir, 60);
        file_put_contents($copy = $dir . DIRECTORY_SEPARATOR . 'copy.mp4', (string) $bytes);
        $probe = new \Symfony\Component\Process\Process(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', $copy]);
        $probe->run();
        $size = filesize($film);
        array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*')); rmdir($dir);

        self::assertSame('720,1280', trim($probe->getOutput()), 'a vertical film keeps its shape, 720 px across');
        self::assertLessThan($size, strlen((string) $bytes));
    }
}
