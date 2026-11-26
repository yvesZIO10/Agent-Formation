<?php

declare(strict_types=1);

namespace Conversation\Application;

use Easy\Container\Attributes\Inject;

/**
 * Curated, subject-agnostic Style DNA reference library (motion choreography,
 * palette discipline, camera continuity, sound direction, and anti-cliché rules).
 *
 * Strictly consultable (non-deterministic): both the creative agent (`search_style_references`)
 * and the creator UI (`/app/inspiration`) read from the same source of truth.
 */
class StyleLibrary
{
    /** @var list<array<string,mixed>>|null */
    private ?array $cache = null;

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $root,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $path = rtrim($this->root, '/\\') . '/resources/styles/style_dna.json';
        if (!is_file($path)) {
            return $this->cache = [];
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return $this->cache = [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $this->cache = [];
        }
        $this->cache = array_values(array_filter($decoded, static fn(mixed $item): bool => is_array($item) && is_string($item['id'] ?? null)));

        return $this->cache;
    }

    /** @return list<string> */
    public function categories(): array
    {
        $cats = [];
        foreach ($this->all() as $style) {
            $cat = is_string($style['category'] ?? null) ? trim($style['category']) : '';
            if ($cat !== '' && !in_array($cat, $cats, true)) {
                $cats[] = $cat;
            }
        }

        return $cats;
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $needle = strtolower(trim($id));
        if ($needle === '') {
            return null;
        }
        foreach ($this->all() as $style) {
            if (strtolower((string) ($style['id'] ?? '')) === $needle) {
                return $style;
            }
        }

        return null;
    }

    /**
     * Fuzzy accent-insensitive search across tags, categories, taglines, and Style DNA fields.
     *
     * @return list<array<string,mixed>>
     */
    public function search(?string $query = null, ?string $category = null, int $limit = 6): array
    {
        $limit = max(1, min(20, $limit));
        $items = $this->all();

        $catNeedle = $category !== null ? self::normalize($category) : '';
        if ($catNeedle !== '') {
            $items = array_values(array_filter(
                $items,
                static fn(array $s): bool => str_contains(self::normalize((string) ($s['category'] ?? '')), $catNeedle),
            ));
        }

        $q = $query !== null ? self::normalize($query) : '';
        if ($q === '') {
            return array_slice($items, 0, $limit);
        }

        $tokens = array_values(array_filter(
            preg_split('/[^a-z0-9]+/', $q) ?: [],
            static fn(string $t): bool => strlen($t) >= 2,
        ));
        if ($tokens === []) {
            return array_slice($items, 0, $limit);
        }

        $scored = [];
        foreach ($items as $idx => $style) {
            $name = self::normalize((string) ($style['name'] ?? ''));
            $cat = self::normalize((string) ($style['category'] ?? ''));
            $tagline = self::normalize((string) ($style['tagline'] ?? ''));
            $medium = self::normalize((string) ($style['recommended_medium'] ?? ''));
            $bestFor = self::normalize(implode(' ', is_array($style['best_for'] ?? null) ? $style['best_for'] : []));
            $dnaText = self::normalize(implode(' ', is_array($style['style_dna'] ?? null) ? array_values($style['style_dna']) : []));

            $score = 0;
            foreach ($tokens as $tok) {
                if (str_contains($name, $tok)) {
                    $score += 6;
                }
                if (str_contains($bestFor, $tok)) {
                    $score += 5;
                }
                if (str_contains($cat, $tok) || str_contains($medium, $tok)) {
                    $score += 4;
                }
                if (str_contains($tagline, $tok)) {
                    $score += 3;
                }
                if (str_contains($dnaText, $tok)) {
                    $score += 1;
                }
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'idx' => $idx, 'style' => $style];
            }
        }

        if ($scored === []) {
            return array_slice($items, 0, $limit);
        }

        usort($scored, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));

        return array_slice(array_column($scored, 'style'), 0, $limit);
    }

    /**
     * Compact card view (ideal for browsing or plugging options directly into `ask_questions`).
     *
     * @param array<string,mixed> $style
     * @return array<string,mixed>
     */
    public static function summaryOf(array $style): array
    {
        return [
            'id' => $style['id'] ?? '',
            'name' => $style['name'] ?? '',
            'category' => $style['category'] ?? '',
            'tagline' => $style['tagline'] ?? '',
            'swatch' => $style['swatch'] ?? '',
            'recommended_medium' => $style['recommended_medium'] ?? 'svg',
            'recommended_aspect' => $style['recommended_aspect'] ?? '16:9',
            'bpm_range' => $style['bpm_range'] ?? '116–126 BPM',
            'best_for' => $style['best_for'] ?? [],
        ];
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return is_string($trans) && $trans !== '' ? strtolower($trans) : $text;
    }
}
