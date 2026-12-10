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
        private ?CmsRepository $cms = null,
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
        if ($this->cms !== null && $this->cms->isAvailable()) {
            return $this->cms->listPublished($section);
        }
        $items = [];
        foreach (glob(rtrim($this->root, '/\\') . "/resources/content/{$section}/*.md") ?: [] as $file) {
            $items[] = CmsRepository::parseDiskFile($file);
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
        if (!in_array($section, self::SECTIONS, true)) {
            return null;
        }
        if ($this->cms !== null && $this->cms->isAvailable()) {
            return $this->cms->findPublished($section, $slug);
        }
        foreach ($this->all($section) as $item) {
            if ($item['slug'] === $slug) {
                return $item;
            }
        }

        return null;
    }
}
