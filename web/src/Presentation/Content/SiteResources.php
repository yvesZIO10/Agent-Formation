<?php

declare(strict_types=1);

namespace Presentation\Content;

use Easy\Container\Attributes\Inject;

/**
 * Public showcase resources (`/aide`, `/guides`, `/nouveautes`): read from the CMS database (`cms_article`, managed
 * in `/admin/cms`) with automatic seeding & fallback to repository Markdown files (`resources/content/<section>/*.md`).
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
