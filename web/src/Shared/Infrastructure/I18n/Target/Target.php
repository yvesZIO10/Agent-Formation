<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Target;

/**
 * One thing that owns a set of locale catalogs: the app itself, an installed
 * plugin, a theme, or an arbitrary directory passed with `--path`.
 *
 * Every locale command works in terms of these, so `--path` behaves the same
 * whether you are extracting, translating or building.
 */
class Target
{
    public const KIND_CORE = 'core';
    public const KIND_PLUGIN = 'plugin';
    public const KIND_THEME = 'theme';
    public const KIND_CUSTOM = 'custom';

    /**
     * @param string $key Stable identifier used by `--target`
     * @param string $label Human readable name shown in the picker
     * @param string $kind One of the KIND_* constants
     * @param string $baseDir Reference paths in the .po are relative to this
     * @param string $localeDir Directory holding `<code>/LC_MESSAGES/*.po`
     * @param string $domain Gettext domain the catalog belongs to
     * @param string $filename Catalog file name, without the extension
     * @param string[] $scanDirs Directories to walk, absolute
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $kind,
        public readonly string $baseDir,
        public readonly string $localeDir,
        public readonly string $domain,
        public readonly string $filename,
        public readonly array $scanDirs,
    ) {
    }

    public function catalogPath(string $language): string
    {
        return sprintf(
            '%s/%s/LC_MESSAGES/%s.po',
            rtrim($this->localeDir, '/'),
            $language,
            $this->filename
        );
    }

    /**
     * Languages this target already has catalogs for.
     *
     * @return string[]
     */
    public function languages(): array
    {
        $dirs = glob(rtrim($this->localeDir, '/') . '/*', GLOB_ONLYDIR) ?: [];

        return array_map('basename', $dirs);
    }

    public function isCore(): bool
    {
        return $this->kind === self::KIND_CORE;
    }
}
