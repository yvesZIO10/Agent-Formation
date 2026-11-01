<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Catalog;

use RuntimeException;
use Shared\Infrastructure\I18n\LocaleSettings;

/**
 * Rebuilds the per-locale dictionaries served to the browser.
 *
 * Sits between the console command and everything else that needs them
 * refreshed, so installing a plugin does not leave an operator with a stale
 * dictionary and no way to fix it short of a terminal.
 */
class BrowserCatalogBuilder
{
    public function __construct(
        private BrowserCatalog $catalog,
        private LocaleSettings $localeSettings,
    ) {
    }

    /**
     * Build the given locales, or every configured one.
     *
     * Languages that were not asked for keep the files they already have.
     *
     * @param string[] $codes
     * @return array{
     *     built: array<int,array{code:string,file:?string,strings:int,bytes:int}>,
     *     removed: string[]
     * }
     * @throws RuntimeException When the web root cannot be written to
     */
    public function build(array $codes = []): array
    {
        $targets = $this->catalog->sources();
        $manifest = [];
        $built = [];
        $stats = [];

        foreach ($this->localeSettings->all() as $locale) {
            $code = $locale['code'] ?? null;

            if (!$code || ($codes && !in_array($code, $codes, true))) {
                continue;
            }

            // The source language has nothing to translate, so it has no
            // completeness to report.
            if ($code !== LocaleSettings::SOURCE) {
                $figures = $this->catalog->translationStats($code);

                if ($figures) {
                    $stats[$code] = $figures;
                }
            }

            $payload = $this->catalog->payload(
                $code,
                $targets,
                $locale['dir'] ?? 'ltr'
            );

            if (!$payload) {
                $built[] = [
                    'code' => $code,
                    'file' => null,
                    'strings' => 0,
                    'bytes' => 0,
                ];

                continue;
            }

            $contents = $this->catalog->render($payload);
            $manifest[$code] = $this->catalog->write($code, $contents);

            $built[] = [
                'code' => $code,
                'file' => $manifest[$code],
                'strings' => array_sum(
                    array_map('count', (array) $payload['domains'])
                ),
                'bytes' => strlen($contents),
            ];
        }

        $removed = $this->catalog->commit($manifest);

        // Only a full build has seen every language; a narrowed one would
        // publish a partial picture and wipe the rest.
        if (!$codes) {
            $this->catalog->writeStats($stats);
        }

        return ['built' => $built, 'removed' => $removed];
    }

    public function directory(): string
    {
        return $this->catalog->directory();
    }
}
