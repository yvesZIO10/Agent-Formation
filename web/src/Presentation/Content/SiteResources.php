<?php

declare(strict_types=1);

namespace Presentation\Content;

use Easy\Container\Attributes\Inject;

/**
 * The resources of the public site, kept as Markdown files in the repository (resources/content/<section>/<slug>.md),
 * so that a help article is changed by a pull request, without an admin screen. Each file opens on a header:
 *
 *     ---
 *     title: Installer l'agent
 *     description: One line for the list and the share preview.
 *     date: 2026-12-05
 *     order: 1
 *     ---
 *
 * The help is listed by `order`, the guides and what's new by `date`, latest first.
 */
class SiteResources
{
    public const SECTIONS = ['aide', 'guides', 'nouveautes'];

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $root,
    ) {
    }

    /**
     * @return list<array{slug: string, title: string, description: string, date: string, order: int, content: string}>
     */
    public function all(string $section): array
    {
        if (!in_array($section, self::SECTIONS, true)) {
            return [];
        }
        $items = [];
        foreach (glob(rtrim($this->root, '/\\') . "/resources/content/{$section}/*.md") ?: [] as $file) {
            $items[] = $this->read($file);
        }
        usort($items, $section === 'aide'
            ? fn (array $a, array $b): int => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]
            : fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return $items;
    }

    /**
     * @return array{slug: string, title: string, description: string, date: string, order: int, content: string}|null
     */
    public function one(string $section, string $slug): ?array
    {
        foreach ($this->all($section) as $item) {
            if ($item['slug'] === $slug) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array{slug: string, title: string, description: string, date: string, order: int, content: string}
     */
    private function read(string $file): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        $meta = [];
        if (preg_match('/\A---\n(.*?)\n---\n/s', $text, $m)) {
            $text = substr($text, strlen($m[0]));
            foreach (explode("\n", $m[1]) as $line) {
                if (preg_match('/^(\w+):\s*(.*)$/', $line, $kv)) {
                    $meta[$kv[1]] = trim($kv[2]);
                }
            }
        }

        return [
            'slug' => basename($file, '.md'),
            'title' => $meta['title'] ?? basename($file, '.md'),
            'description' => $meta['description'] ?? '',
            'date' => $meta['date'] ?? '',
            'order' => (int) ($meta['order'] ?? 100),
            'content' => trim($text),
        ];
    }
}
