<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Editing\Subtitles;
use Ai\Application\Editing\Timeline;
use Ai\Infrastructure\Services\Editing\TimelineRenderer;
use PHPUnit\Framework\TestCase;

/** t16 lot 3, 29/09 : des sous-titres à partir des mots minutés de la voix. */
final class SubtitlesTest extends TestCase
{
    private function words(): array
    {
        $words = [];
        $t = 1.0;
        foreach (explode(' ', 'NKOA, l’eau de parfum des soirs d’été. Portez la lumière sur votre peau et gardez-la toute la nuit') as $w) {
            $words[] = ['text' => $w, 'start' => $t, 'end' => $t + 0.3];
            $t += str_ends_with($w, '.') ? 1.0 : 0.35;
        }
        return $words;
    }

    public function testAPerformedReadsTagsAreNeitherSaidNorSubtitled(): void
    {
        // t17: Eleven v3 plays [tags]; the subtitles and the other voices get the plain text.
        self::assertSame('NKOA, une eau de parfum née du bois. Portez-la, c’est l’été [2026].',
            \Ai\Infrastructure\Services\ElevenLabs\SpeechService::withoutTags('[warmly] NKOA, une eau de parfum [pause] née du bois. [laughs] Portez-la, c’est l’été [2026].'));
    }

    public function testPhrasesStopAtASentenceAPauseOrSevenWords(): void
    {
        $cues = Subtitles::cues($this->words());
        self::assertSame('NKOA, l’eau de parfum des soirs d’été.', $cues[0]['text']);
        self::assertSame(1.0, $cues[0]['start']);
        foreach ($cues as $i => $cue) {
            self::assertLessThanOrEqual(7, count(explode(' ', $cue['text'])));
            if (isset($cues[$i + 1])) { self::assertLessThanOrEqual($cues[$i + 1]['start'], $cue['end'], 'no overlap'); }
        }
        self::assertSame('Portez la lumière sur votre peau et', $cues[1]['text']);
    }

    public function testOneWordAtATimeLastsUntilTheNextWord(): void
    {
        $cues = Subtitles::cues($this->words(), 'words');
        self::assertSame(['NKOA,', 1.0, 1.35], [$cues[0]['text'], $cues[0]['start'], $cues[0]['end']]);
        self::assertSame(count($this->words()), count($cues));
    }

    public function testWordsGetBackTheTranscriptsPunctuationAndElisions(): void
    {
        // What whisper returned on 29/09 for « …des soirs d'été. Portez… gardez-la… ».
        $words = [['text' => 'soirs', 'start' => 1.7, 'end' => 2.0], ['text' => 'd', 'start' => 2.0, 'end' => 2.1], ['text' => 'été', 'start' => 2.1, 'end' => 2.4],
            ['text' => 'gardez', 'start' => 5.7, 'end' => 6.0], ['text' => 'la', 'start' => 6.0, 'end' => 6.1]];
        self::assertSame([['text' => 'soirs', 'start' => 1.7, 'end' => 2.0], ['text' => "d'été.", 'start' => 2.0, 'end' => 2.4], ['text' => 'gardez-la', 'start' => 5.7, 'end' => 6.1]],
            Subtitles::align($words, "soirs d'été. gardez-la"));
        // A transcript that says something else leaves the words as they are.
        self::assertSame($words, Subtitles::align($words, 'autre chose'));
        // The voice's own text spells the brand the model misheard (« et Khoa » for « NKOA, »).
        $heard = [['text' => 'et', 'start' => 0.0, 'end' => 0.3], ['text' => 'Khoa', 'start' => 0.3, 'end' => 0.9], ['text' => 'le', 'start' => 1.0, 'end' => 1.1],
            ['text' => 'parfum', 'start' => 1.1, 'end' => 1.5], ['text' => 'des', 'start' => 1.5, 'end' => 1.7], ['text' => 'soirs', 'start' => 1.7, 'end' => 2.0]];
        self::assertSame(['NKOA,', 'le', 'parfum', 'des', 'soirs'], array_column(Subtitles::align($heard, 'NKOA, le parfum des soirs'), 'text'));
    }

    public function testKaraokeTurnsEachWordToTheHighlightAsItIsSaid(): void
    {
        $cues = Subtitles::cues($this->words(), 'karaoke');
        self::assertCount(count(explode(' ', $cues[0]['text'])), $cues[0]['words']);

        $cue = ['text' => 'NKOA, le parfum', 'start' => 1.0, 'end' => 2.5,
            'words' => [['text' => 'Nkoa', 'start' => 1.2, 'end' => 1.6], ['text' => 'le', 'start' => 1.7, 'end' => 1.8], ['text' => 'parfum', 'start' => 1.8, 'end' => 2.3]]];
        $style = ['size' => 60, 'color' => '#FFFFFF', 'highlight' => '#F2B84B', 'position' => 'bottom', 'box' => true, 'box_color' => '#000000', 'uppercase' => false];
        $ass = TimelineRenderer::ass([$cue], $style, 1920, 1080, 'Arial');
        // 0.2 s before the first word, then each word until the next one; the corrected spelling wins.
        self::assertStringContainsString('Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,{\k20}{\k50}NKOA, {\k10}le {\k70}parfum', $ass);
        self::assertStringContainsString('&H004BB8F2', $ass, 'highlight as ASS &HAABBGGRR');
        // A line rewritten with another number of words shows plain.
        $cue['text'] = 'NKOA';
        self::assertStringContainsString(',,NKOA', TimelineRenderer::ass([$cue], $style, 1920, 1080, 'Arial'));
    }

    public function testCuesAreRenderedInTheirStyle(): void
    {
        $timeline = Timeline::normalize(['clips' => [['take' => 'a', 'out' => 4]],
            'subtitles' => ['cues' => [['text' => 'NKOA', 'start' => 1, 'end' => 2]], 'style' => ['size' => 60, 'color' => '#F4EDE2', 'uppercase' => true, 'position' => 'lower-third']]]);
        [, $graph] = (new TimelineRenderer('ffmpeg'))->plan($timeline, ['a' => ['file' => 'a.mp4', 'duration' => 5.0]], sys_get_temp_dir());
        self::assertStringContainsString("textfile=sub0-0.txt:expansion=none:fontsize=60:fontcolor=0xF4EDE2:x=(w-text_w)/2:y=h*0.72+0*75+(75-60)/2", $graph);
        self::assertStringContainsString("enable='between(t,1,2)'", $graph);
        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sub0.txt');
    }
}
