<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Editing\Timeline;
use Ai\Infrastructure\Services\Editing\TimelineExport;
use Ai\Infrastructure\Services\Editing\TimelineRenderer;
use PHPUnit\Framework\TestCase;

/** t16 lot 5, 29/09 : le montage remis à un monteur dure exactement le film, transitions comprises. */
final class TimelineExportTest extends TestCase
{
    public function testBothProjectsLastAsLongAsTheFilm(): void
    {
        $timeline = Timeline::normalize(['format' => ['fps' => 25], 'clips' => [
            ['take' => 'a', 'in' => 0.2, 'out' => 3.0],
            ['take' => 'b', 'out' => 2.5, 'transition' => ['type' => 'dissolve', 'duration' => 0.5]],
            ['take' => 'c', 'in' => 0.5, 'out' => 3.5, 'speed' => 0.8, 'transition' => ['type' => 'fadeblack', 'duration' => 0.6]],
        ], 'audio' => [['take' => 'm', 'start' => 1, 'volume' => 0.8]], 'overlays' => [['take' => 'logo', 'start' => 0, 'end' => 20]]]);
        $media = ['a' => ['file' => 'a.mp4', 'duration' => 5.0, 'title' => 'Plan 1', 'kind' => 'video'], 'b' => ['file' => 'b.mp4', 'duration' => 5.0, 'title' => 'Plan 2', 'kind' => 'video'],
            'c' => ['file' => 'c.mp4', 'duration' => 5.0, 'title' => 'Plan 3', 'kind' => 'video'], 'm' => ['file' => 'm.mp3', 'duration' => 30.0, 'title' => 'Musique', 'kind' => 'audio'],
            'logo' => ['file' => 'l.png', 'duration' => null, 'title' => 'Logo', 'kind' => 'image']];
        $names = [...array_map(fn ($m) => 'media/' . $m['file'], $media), 'shot:0' => 's0.mp4', 'shot:1' => 's1.mp4', 'shot:2' => 's2.mp4',
            'transition:1' => 't1.mp4', 'transition:2' => 't2.mp4', 'graphics' => 'graphics.mov'];
        [, , $film] = (new TimelineRenderer('ffmpeg'))->plan($timeline, $media, sys_get_temp_dir());

        // Each transition is a shot of its own, taken whole from both sides: 2.8 + 2.5 − 0.5 + 3.75 − 0.6 = 7.95.
        $items = TimelineExport::shots($timeline, $media);
        self::assertSame($film, round(array_sum(array_column($items, 'film')), 3));
        self::assertSame(['shot', 'transition', 'shot', 'transition', 'shot'], array_column($items, 'kind'));
        // The dissolve joins the last 0.5 s of shot 1 (at 2.3 s in its prepared file, which starts at the take's start) to the first of shot 2.
        self::assertEqualsWithDelta(2.5, $items[1]['a_from'], 1e-9);
        self::assertEqualsWithDelta(0.0, $items[1]['b_from'], 1e-9);
        self::assertEqualsWithDelta(0.5, $items[2]['from'], 1e-9);
        self::assertEqualsWithDelta(0.5 / 0.8 + 0.6, $items[4]['from'], 1e-9, 'the slowed shot starts at in / speed + its transition');

        $export = new TimelineExport(new TimelineRenderer('ffmpeg'));
        $otio = $export->otio($timeline, $media, $names, 'essai');
        $v1 = $otio['tracks']['children'][0]['children'];
        self::assertSame(['s0.mp4', 't1.mp4', 's1.mp4', 't2.mp4', 's2.mp4'], array_column(array_column($v1, 'media_reference'), 'target_url'));
        self::assertEqualsWithDelta($film * 25, array_sum(array_map(fn ($c) => $c['source_range']['duration']['value'], $v1)), 1.0, 'within one frame');
        self::assertSame(['V1', 'V2', 'A1'], array_column($otio['tracks']['children'], 'name'));
        self::assertSame('graphics.mov', $otio['tracks']['children'][1]['children'][0]['media_reference']['target_url']);

        $mlt = simplexml_load_string($export->mlt($timeline, $media, $names));
        self::assertNotFalse($mlt);
        self::assertEqualsWithDelta($film * 25, (int) $mlt->tractor['out'] + 1, 1.0);
        self::assertStringNotContainsString('timewarp', $mlt->asXML(), 'speed is in the prepared shot');

        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'title0.txt');
    }

    public function testSubtitlesBecomeAnSrtFile(): void
    {
        self::assertSame("1\n00:00:05,000 --> 00:00:08,250\nNKOA — Eau de parfum\n\n2\n00:01:02,500 --> 00:01:03,000\nFin\n",
            TimelineExport::srt([['text' => 'NKOA — Eau de parfum', 'start' => 5.0, 'end' => 8.25], ['text' => 'Fin', 'start' => 62.5, 'end' => 63.0]]));
    }
}
