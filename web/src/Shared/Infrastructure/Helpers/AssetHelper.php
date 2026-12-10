<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Helpers;

use Easy\Container\Attributes\Inject;
use stdClass;

class AssetHelper
{
    private object $manifest;

    public function __construct(
        #[Inject('config.dirs.webroot')]
        string $webroot
    ) {
        $this->manifest = file_exists($webroot . '/.vite/manifest.json')
            ? json_decode(file_get_contents($webroot . '/.vite/manifest.json'))
            : new stdClass();
    }

    public function getAssetUrl(string $asset): string
    {
        // Return as is if it's a full valid URL
        if (filter_var($asset, FILTER_VALIDATE_URL)) {
            return $asset;
        }

        if (env('HMR')) {
            return rtrim(env('ASSETS_SERVER', 'http://localhost:5173'), '/')
                . '/' . ltrim($asset, "/");
        }

        $file = $this->manifest->{ltrim($asset, "/")}->file ?? null;

        return $file ? '/' . ltrim($file, '/') : $asset;
    }

    /**
     * Static JS module graph (`entry` + direct imports such as `vendor-react` & `vendor-ui`)
     * for `<link rel="modulepreload">` in `<head>`, eliminating serial JS chunk waterfalls.
     *
     * @return list<string>
     */
    public function getPreloadModules(string $entry): array
    {
        if (env('HMR')) {
            return [];
        }
        $key = ltrim($entry, '/');
        $node = $this->manifest->{$key} ?? null;
        if (!is_object($node) || empty($node->file)) {
            return [];
        }
        $urls = ['/' . ltrim((string) $node->file, '/')];
        $imports = is_array($node->imports ?? null) ? $node->imports : [];
        foreach ($imports as $imp) {
            $child = $this->manifest->{$imp} ?? null;
            if (is_object($child) && !empty($child->file)) {
                $urls[] = '/' . ltrim((string) $child->file, '/');
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * Resolves the built Vite URL for a locale JSON catalog (`fr-FR.public.json` on public pages,
     * `fr-FR.json` in `/app` & `/admin`) so `<head>` can emit `<link rel="preload" as="fetch" crossorigin>`.
     */
    public function getLocaleAssetUrl(string $locale, string $scope = 'app'): ?string
    {
        if (env('HMR')) {
            return null;
        }
        $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $locale) ?: 'fr-FR';
        $candidates = $scope === 'public'
            ? ["{$clean}.public.json", "{$clean}.json"]
            : ["{$clean}.json"];

        foreach ($candidates as $filename) {
            $key = "resources/assets/locales/generated/{$filename}";
            $node = $this->manifest->{$key} ?? null;
            if (is_object($node) && !empty($node->file)) {
                return '/' . ltrim((string) $node->file, '/');
            }
            foreach (get_object_vars($this->manifest) as $k => $v) {
                if (is_object($v) && !empty($v->file) && str_ends_with((string) $k, "/{$filename}")) {
                    return '/' . ltrim((string) $v->file, '/');
                }
            }
        }

        return null;
    }
}
