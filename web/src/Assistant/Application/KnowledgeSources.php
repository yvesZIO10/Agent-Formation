<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Application\MediaPlayback;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;

/**
 * What the assistant may read of a course, cut in fragments (lot 7, PR 1): its presentation; each step of a filmed
 * tutorial with what the voice says and its time in the video; the passages of a text lesson; the title of every
 * other lesson. Never a quiz: the assistant would give its answers away. The documents and the videos sent come in
 * PR 4.
 */
final class KnowledgeSources
{
    /** A passage of a text lesson stays under this many characters: one idea, one citation. */
    private const PASSAGE = 1200;

    public function __construct(private Courses $courses, private MediaPlayback $playback)
    {
    }

    /**
     * @return list<array{lesson: ?LessonEntity, kind: string, label: string, body: string, start_ms: ?int, end_ms: ?int}>
     */
    public function of(CourseEntity $course): array
    {
        $title = $course->getTitle();
        $about = array_filter([
            $title,
            (string) $course->getSubtitle(),
            self::text((string) $course->getDescription()),
            implode("\n", array_map('strval', $course->getObjectives())),
            implode("\n", array_map('strval', $course->getRequirements())),
        ], static fn(string $part): bool => trim($part) !== '');
        $chunks = [self::chunk(null, 'course', $title, implode("\n", $about))];

        foreach ($this->courses->lessons($course) as $lesson) {
            if ($lesson->getType() === LessonEntity::QUIZ) {
                continue;
            }
            $label = "$title › {$lesson->getTitle()}";
            $before = count($chunks);
            $video = $lesson->getType() === LessonEntity::TUTORIAL ? $lesson->getVideo() : null;
            if ($video !== null) {
                foreach ($this->playback->chapters($video) as $chapter) {
                    $chunks[] = self::chunk($lesson, 'step', "$label › {$chapter['title']}", trim("{$chapter['title']}\n{$chapter['comment']}"), $chapter['start_ms'], $chapter['end_ms']);
                }
            }
            foreach (self::passages(self::text((string) $lesson->getBody())) as $passage) {
                $chunks[] = self::chunk($lesson, 'text', $label, $passage);
            }
            // A lesson with nothing to read still has a title that answers « where is… ».
            if (count($chunks) === $before) {
                $chunks[] = self::chunk($lesson, 'lesson', $label, $lesson->getTitle());
            }
        }

        return $chunks;
    }

    /**
     * @return array{lesson: ?LessonEntity, kind: string, label: string, body: string, start_ms: ?int, end_ms: ?int}
     */
    private static function chunk(?LessonEntity $lesson, string $kind, string $label, string $body, ?int $start = null, ?int $end = null): array
    {
        return ['lesson' => $lesson, 'kind' => $kind, 'label' => mb_substr($label, 0, 500), 'body' => $body, 'start_ms' => $start, 'end_ms' => $end];
    }

    /** HTML of the editor as plain text, a line per paragraph, heading or item. */
    public static function text(string $html): string
    {
        $text = (string) preg_replace('#<(br|/p|/h[1-6]|/li|/div|/blockquote|/pre|/tr)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(static fn(string $l): string => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $text));

        return implode("\n", array_filter($lines, static fn(string $l): bool => $l !== ''));
    }

    /**
     * Lines gathered into passages of at most PASSAGE characters; a longer line cut between its sentences.
     *
     * @return list<string>
     */
    public static function passages(string $text): array
    {
        $passages = [];
        $current = '';
        foreach (explode("\n", $text) as $line) {
            foreach (mb_strlen($line) > self::PASSAGE ? self::sentences($line) : [$line] as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 1 > self::PASSAGE) {
                    $passages[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $piece : "$current\n$piece";
            }
        }
        if (trim($current) !== '') {
            $passages[] = $current;
        }

        return $passages;
    }

    /** @return list<string> sentences, none longer than a passage */
    private static function sentences(string $line): array
    {
        $pieces = [];
        foreach (preg_split('/(?<=[.!?…])\s+/u', $line) ?: [$line] as $sentence) {
            foreach (mb_str_split($sentence, self::PASSAGE) as $piece) {
                $pieces[] = $piece;
            }
        }

        return $pieces;
    }
}
