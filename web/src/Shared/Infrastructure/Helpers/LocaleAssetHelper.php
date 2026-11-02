<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Helpers;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\I18n\Catalog\BrowserCatalog;

/**
 * Resolves the browser locale catalog built by `app:locale:build`, the same
 * way AssetHelper resolves Vite's manifest.
 */
class LocaleAssetHelper
{
    /** @var array<string,string>|null */
    private ?array $manifest = null;

    public function __construct(
        #[Inject('config.dirs.webroot')]
        private string $webroot,
    ) {
    }

    /**
     * The URL of a locale's dictionary, or null when it has not been built.
     *
     * Returning null is not an error: the template then renders no script tag
     * and the interface falls back to the English source strings.
     */
    public function getScriptUrl(?string $code): ?string
    {
        if (!$code) {
            return null;
        }

        $file = $this->manifest()[$code] ?? null;

        return $file
            ? sprintf('/%s/%s', BrowserCatalog::DIRECTORY, $file)
            : null;
    }

    /**
     * How complete each language's translation is, as the last build measured.
     *
     * Read rather than computed: counting means parsing thirty catalogs of
     * fifteen thousand lines, which is not something to do while somebody waits
     * for a page. Missing or stale until the next build, which is why the admin
     * page shows a dash rather than a wrong number.
     *
     * @return array<string,array{translated:int,total:int}>
     */
    public function stats(): array
    {
        $stats = $this->read(BrowserCatalog::STATS);

        return is_array($stats) ? $stats : [];
    }

    /**
     * @return array<string,string>
     */
    private function manifest(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $manifest = $this->read(BrowserCatalog::MANIFEST);

        return $this->manifest = is_array($manifest) ? $manifest : [];
    }

    private function read(string $file): mixed
    {
        $path = sprintf(
            '%s/%s/%s',
            rtrim($this->webroot, '/'),
            BrowserCatalog::DIRECTORY,
            $file
        );

        return is_file($path)
            ? json_decode((string) file_get_contents($path), true)
            : null;
    }
}
