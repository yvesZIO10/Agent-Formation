<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Translation;

/**
 * Keeps interpolation tokens intact through a machine translation.
 *
 * A model that drops `:count` or turns `%s` into `%S` produces a string that
 * renders wrong at runtime, and nothing downstream would notice. Word order
 * changes freely between languages, so the check is on the multiset of tokens
 * rather than their positions.
 */
class PlaceholderGuard
{
    /**
     * Ordered so the broader token wins: a whole tag before the `:url` inside
     * its attribute, `%1$s` before `%s`, `{{ x }}` before `{x}`.
     */
    private const PATTERNS = [
        '/<\/?[A-Za-z][^<>]*>/',                    // <b>, </b>, <a href=":url">
        '/%%/',                                     // literal percent
        '/%\d+\$[bcdeEfFgGosuxX]/',                 // %1$s
        '/%[bcdeEfFgGosuxX]/',                      // %s, %d
        '/\{\{\s*[A-Za-z_][A-Za-z0-9_.]*\s*\}\}/',  // {{ name }}
        '/\{[A-Za-z_][A-Za-z0-9_.]*\}/',            // {name}
        '/(?<![A-Za-z0-9_:]):[A-Za-z_][A-Za-z0-9_]*/', // :name
    ];

    /**
     * @return string[] Every token found, in order of appearance
     */
    public function extract(string $text): array
    {
        $found = [];

        foreach (self::PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$value, $offset]) {
                    $found[$offset] = $value;
                }
            }

            // Blank out what matched so a later, looser pattern cannot match
            // inside it — `<a href=":url">` must not also yield `:url"`.
            $text = preg_replace_callback(
                $pattern,
                fn(array $m) => str_repeat("\0", strlen($m[0])),
                $text
            ) ?? $text;
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * The tokens present in $original but missing from $translation, and any
     * the translation invented.
     *
     * @return array{missing:string[],unexpected:string[]}
     */
    public function diff(string $original, string $translation): array
    {
        $expected = $this->counts($this->extract($original));
        $actual = $this->counts($this->extract($translation));
        $missing = [];
        $unexpected = [];

        foreach ($expected as $token => $count) {
            $short = $count - ($actual[$token] ?? 0);

            for ($i = 0; $i < $short; $i++) {
                $missing[] = (string) $token;
            }
        }

        foreach ($actual as $token => $count) {
            $extra = $count - ($expected[$token] ?? 0);

            for ($i = 0; $i < $extra; $i++) {
                $unexpected[] = (string) $token;
            }
        }

        return ['missing' => $missing, 'unexpected' => $unexpected];
    }

    public function isIntact(string $original, string $translation): bool
    {
        $diff = $this->diff($original, $translation);

        return !$diff['missing'] && !$diff['unexpected'];
    }

    /**
     * @param string[] $tokens
     * @return array<string,int>
     */
    private function counts(array $tokens): array
    {
        $counts = [];

        foreach ($tokens as $token) {
            $counts[$token] = ($counts[$token] ?? 0) + 1;
        }

        return $counts;
    }
}
