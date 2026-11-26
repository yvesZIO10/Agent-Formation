<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Application\MediaPlayback;
use Learning\Application\Courses;
use Learning\Application\Webinars;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;

/**
 * What the assistant may read of a course, cut in fragments (lot 7, PR 1): its presentation; each step of a filmed
 * tutorial with what the voice says and its time in the video; the passages of a text lesson; the title of every
 * other lesson; the pages of its PDF and Word files, what is said in its videos and sounds sent, with their times
 * (PR 4); and the chapters & Q&A replay of embedded webinars (lot 10, PR 4). Never a quiz: the assistant would give
 * its answers away.
 */
final class KnowledgeSources
{
    /** A passage of a text lesson stays under this many characters: one idea, one citation. */
    private const PASSAGE = 1200;
    /** What is said is cut every minute or so, at the end of a sentence: a moment to open the video at. */
    private const MOMENT_MS = 60_000;

    public function __construct(
        private Courses $courses,
        private MediaPlayback $playback,
        private KnowledgeFiles $files,
        private Webinars $webinars,
    ) {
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
            if ($lesson->getType() === LessonEntity::WEBINAR && $lesson->getWebinarId() !== null) {
                foreach ($this->webinars->knowledgeChunks($course->getWorkspace(), $lesson->getWebinarId()) as $item) {
                    $where = $item['subtitle'] !== '' ? "$label › {$item['subtitle']}" : $label;
                    foreach (self::passages($item['body']) as $passage) {
                        $chunks[] = self::chunk($lesson, $item['kind'], $where, $passage);
                    }
                }
            }
            foreach ($this->files->ofLesson($lesson) as $file) {
                if ($file['kind'] === 'transcript') {
                    foreach (self::moments($file['content']) as $moment) {
                        $chunks[] = self::chunk($lesson, 'transcript', $label, $moment['text'], $moment['start_ms'], $moment['end_ms']);
                    }
                    continue;
                }
                foreach ($file['content'] as $page) {
                    $where = $page['page'] === null ? "$label › {$file['name']}" : "$label › {$file['name']}, page {$page['page']}";
                    foreach (self::passages((string) $page['text']) as $passage) {
                        $chunks[] = self::chunk($lesson, 'document', $where, $passage);
                    }
                }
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

    /**
     * The segments said, gathered a minute or so at a time: each moment with where it starts and ends.
     *
     * @param list<array<string,mixed>> $segments
     * @return list<array{start_ms: int, end_ms: int, text: string}>
     */
    public static function moments(array $segments): array
    {
        $moments = [];
        $current = null;
        foreach ($segments as $s) {
            if ($current !== null && ((int) $s['end_ms'] - $current['start_ms'] > self::MOMENT_MS || mb_strlen($current['text']) > self::PASSAGE)) {
                $moments[] = $current;
                $current = null;
            }
            $current = $current === null
                ? ['start_ms' => (int) $s['start_ms'], 'end_ms' => (int) $s['end_ms'], 'text' => (string) $s['text']]
                : ['start_ms' => $current['start_ms'], 'end_ms' => (int) $s['end_ms'], 'text' => "{$current['text']} {$s['text']}"];
        }
        if ($current !== null) {
            $moments[] = $current;
        }

        return $moments;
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
