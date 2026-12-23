<?php

declare(strict_types=1);

namespace Assistant\Application;

/**
 * A presentation is a Markdown text (what it says) and a design (where and how it says it). They are kept apart: the
 * search, the assistant, the previews and the PDF read a text, and none of them can damage the design. The editor
 * receives and sends both as one string, the design in a comment at the end, as it always did.
 */
final class SlideDeck
{
    private const OPEN = '/\n?<!--[ \t]*slides-deck:v1[ \t]*\n/';
    private const CLOSE = "\n-->";

    /**
     * The text alone and the design, as written, or null when there is none. The design is found wherever it stands: a
     * text written after it stays text.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function split(string $raw): array
    {
        $text = str_replace("\r\n", "\n", $raw);
        $deck = null;
        while (preg_match(self::OPEN, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $at = $m[0][1];
            $start = $at + strlen($m[0][0]);
            $end = strpos($text, self::CLOSE, $start);
            $deck = $end === false ? substr($text, $start) : substr($text, $start, $end - $start);
            $after = $end === false ? '' : ltrim(substr($text, $end + strlen(self::CLOSE)));
            $text = rtrim(substr($text, 0, $at)) . ($after !== '' ? "\n\n" . $after : '');
        }

        return [$deck === null ? $raw : $text, $deck];
    }

    /** The string of the editor: the text, then its design when there is one. */
    public static function join(string $markdown, ?string $deck): string
    {
        if ($deck === null || trim($deck) === '' || str_contains($deck, self::CLOSE)) {
            return $markdown;
        }
        $text = rtrim($markdown);

        return ($text !== '' ? $text . "\n\n" : '') . "<!-- slides-deck:v1\n{$deck}\n-->\n";
    }

    public static function isValid(string $deck): bool
    {
        // On one line and without the end of a comment, it can only be read back as itself.
        if (str_contains($deck, "\n") || str_contains($deck, '-->')) {
            return false;
        }
        $data = json_decode($deck, true);

        return is_array($data) && is_array($data['slides'] ?? null);
    }

    /**
     * Rewrites the slide titled `$heading` with what `$edit` makes of its text, or adds one at the end. Slides are the
     * ones the editor shows: a new one after a `---` line and at each level-1 title.
     *
     * @param callable(string): string $edit
     */
    public static function editSlide(string $markdown, string $heading, callable $edit): string
    {
        $slides = self::slides($markdown);
        $key = SopStudio::normalizeHeadingKey($heading);
        $found = null;
        foreach ($slides as $i => $slide) {
            foreach (WorkspaceKnowledge::splitMarkdownSections($slide) as $section) {
                if ($section['heading'] !== '' && SopStudio::normalizeHeadingKey($section['heading']) === $key) {
                    $found = $i;
                    break 2;
                }
            }
        }
        // The tools write sections (`##`); the title of a slide is a level-1 title.
        $edited = trim((string) preg_replace('/\A##\s/', '# ', trim($edit($found === null ? '' : (string) preg_replace('/\A#\s/', '## ', $slides[$found])))));
        if ($found === null) {
            $slides[] = $edited;
        } else {
            $slides[$found] = $edited;
        }

        return implode("\n\n---\n\n", $slides);
    }

    /** @return list<string> */
    public static function slides(string $markdown): array
    {
        $slides = [[]];
        $fence = null;
        $previous = '';
        foreach (explode("\n", str_replace("\r\n", "\n", $markdown)) as $line) {
            $last = array_key_last($slides);
            if (preg_match('/^\s*(```|~~~)/', $line, $m) === 1) {
                $fence = $fence === null ? $m[1] : (str_starts_with(trim($line), $fence) ? null : $fence);
            } elseif ($fence === null) {
                if ($previous === '' && preg_match('/^\s*(-{3,}|\*{3,}|_{3,})\s*$/', $line) === 1) {
                    $slides[] = [];
                    $previous = trim($line);
                    continue;
                }
                if (str_starts_with($line, '# ') && trim(implode('', $slides[$last])) !== '') {
                    $slides[] = [];
                    $last++;
                }
            }
            $slides[$last][] = $line;
            $previous = trim($line);
        }

        return array_values(array_filter(array_map(static fn(array $s): string => trim(implode("\n", $s)), $slides), static fn(string $s): bool => $s !== ''));
    }
}
