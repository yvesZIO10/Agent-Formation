<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Infrastructure\SceneVisualGenerator;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The styles of the film library the studio carries (film-studio/, `styles/<slug>/`), named in French for the
 * gallery and the chat. The list is made from the library at the version the studio pins: resources/styles/film_styles.json.
 */
class FilmStyles
{
    /** @var list<array{slug:string,name:string,name_en:string,category:string,needs?:string}>|null */
    private ?array $all = null;

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $root,
        private SceneVisualGenerator $images,
    ) {
    }

    /**
     * Those the studio can make today: a style that draws with generated images (`needs`) is there when the platform
     * has its image generator set, which the studio borrows (FilmJobs::image).
     *
     * @return list<array{slug:string,name:string,name_en:string,category:string}>
     */
    public function all(): array
    {
        if ($this->all === null) {
            $read = json_decode((string) @file_get_contents(rtrim($this->root, '/\\') . '/resources/styles/film_styles.json'), true);
            $this->all = array_values(array_filter(is_array($read) ? $read : [], fn(mixed $s): bool => is_array($s) && (!isset($s['needs']) || $this->images->isConfigured())));
        }

        return $this->all;
    }

    public const SLUG = '/\A[a-z0-9][a-z0-9-]{1,40}\z/';

    /**
     * The styles a company made with the studio and kept: named like a library style in a brief.
     *
     * @return list<array{slug:string,name:string,base:?string,poster:?string,asset:?string}>
     */
    public function ofCompany(WorkspaceEntity $workspace): array
    {
        $kept = [];
        foreach ($workspace->getFilmStyles() as $slug => $style) {
            if (($style['kept'] ?? false) === true && is_string($style['name'] ?? null)) {
                $kept[] = [
                    'slug' => (string) $slug,
                    'name' => $style['name'],
                    'base' => is_string($style['base'] ?? null) ? $style['base'] : null,
                    'poster' => is_string($style['poster'] ?? null) ? $style['poster'] : null,
                    'asset' => is_string($style['asset'] ?? null) ? $style['asset'] : null,
                ];
            }
        }

        return $kept;
    }

    /** A slug a new style of a company may take: well formed, and not one of the library. */
    public function isFree(string $slug): bool
    {
        return preg_match(self::SLUG, $slug) === 1 && $this->find($slug) === null;
    }

    /** @return array{slug:string,name:string,name_en:string,category:string}|null */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $style) {
            if ($style['slug'] === $slug) {
                return $style;
            }
        }

        return null;
    }
}
