<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Catalog;

use Easy\Container\Attributes\Inject;
use Gettext\Translation;
use RuntimeException;
use Shared\Infrastructure\I18n\Target\Target;
use Shared\Infrastructure\I18n\Target\TargetLocator;

/**
 * Builds the per-locale dictionary the browser loads.
 *
 * Only strings the JavaScript actually asks for are included — an entry earns
 * its place by having a `.js` reference in the catalog — so the payload is a
 * couple of hundred strings rather than the whole three thousand.
 */
class BrowserCatalog
{
    /** gettext's own separator between a context and its message. */
    public const CONTEXT_GLUE = "\x04";

    public const DIRECTORY = 'locale';
    public const MANIFEST = 'manifest.json';
    public const STATS = 'stats.json';

    public function __construct(
        private TargetLocator $locator,
        private CatalogRepository $catalogs,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
    ) {
    }

    /**
     * Every target that could contribute browser strings: the app plus what
     * is actually installed under extra/extensions.
     *
     * @return Target[]
     */
    public function sources(): array
    {
        $targets = ['core' => $this->locator->core()];

        foreach ($this->locator->packages() as $key => $target) {
            if (str_starts_with($target->localeDir, $this->extensionsDir())) {
                $targets[$key] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param Target[] $targets
     * @return array<string,mixed>|null Null when this locale has nothing
     */
    public function payload(string $language, array $targets, string $dir = 'ltr'): ?array
    {
        $domains = [];
        $flat = [];
        $rules = null;
        $found = false;

        foreach ($targets as $target) {
            $catalog = $this->catalogs->load($target, $language);

            if (!$catalog) {
                continue;
            }

            $found = true;
            $rules ??= PluralRules::forCatalog($catalog, $language);
            $domain = $target->domain;

            foreach ($catalog->getTranslations() as $translation) {
                if (!$this->usedInJs($translation)) {
                    continue;
                }

                $forms = $this->forms($translation, $rules->count);

                if (!$forms) {
                    continue;
                }

                $domains[$domain][$this->key($translation)] = $forms;

                if ($translation->getContext() === null) {
                    $flat[$translation->getOriginal()] = $forms[0];
                }
            }
        }

        // A locale with no translated JS strings still gets a payload: the
        // default language has nothing to translate — its msgids are already
        // English — but the runtime still wants the plural rule and direction.
        if (!$found) {
            return null;
        }

        $rules ??= PluralRules::fallback();

        return [
            'code' => $language,
            'dir' => $dir,
            'plural' => ['n' => $rules->count, 'expr' => $rules->formula],
            'domains' => $domains ?: (object) [],
            // Kept so anything still reading window.locale.messages — a theme
            // built before this change, say — keeps working.
            'messages' => $flat,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function render(array $payload): string
    {
        return 'window.locale=' . json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . ';' . PHP_EOL;
    }

    /**
     * Write one locale's file and return its name.
     */
    public function write(string $language, string $contents): string
    {
        $dir = $this->ensureDirectory();

        $name = sprintf(
            '%s.%s.js',
            $language,
            substr(hash('xxh128', $contents), 0, 10)
        );

        $path = $dir . '/' . $name;

        if (!is_file($path) && file_put_contents($path, $contents) === false) {
            throw new RuntimeException(
                sprintf('Could not write "%s".', $path)
            );
        }

        return $name;
    }

    /**
     * Publish what was just built.
     *
     * Pruning is what stops old hashes piling up, but it can only judge a file
     * against the whole picture: building one language hands this a manifest
     * of one, and every other language's file would look abandoned. So the new
     * entries are folded into the manifest already on disk first.
     *
     * @param array<string,string> $manifest Language => file name
     * @return string[] The files that were removed
     */
    public function commit(array $manifest): array
    {
        $dir = $this->ensureDirectory();

        // A rebuilt language keeps its new file name; the one it replaces is
        // then pruned like any other orphan.
        $manifest += $this->manifest();

        $keep = array_flip($manifest);
        $removed = [];

        foreach (glob($dir . '/*.js') ?: [] as $file) {
            // Only bundles this class wrote in its own public directory, listed by glob, never from input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            if (!isset($keep[basename($file)]) && unlink($file)) {
                $removed[] = basename($file);
            }
        }

        ksort($manifest);

        $path = $dir . '/' . self::MANIFEST;
        $written = file_put_contents(
            $path,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        // Without the manifest nothing can find the files just written, so a
        // failure here has to be heard rather than leaving a silent no-op.
        if ($written === false) {
            throw new RuntimeException(
                sprintf('Could not write "%s".', $path)
            );
        }

        return $removed;
    }

    /**
     * How much of the interface is translated in a language.
     *
     * Counts the core catalog only: themes and plugins are separate domains and
     * the active theme changes, so folding them in would make the number mean
     * different things on different installations.
     *
     * @return array{translated:int,total:int}|null
     */
    public function translationStats(string $language): ?array
    {
        $catalog = $this->catalogs->load($this->locator->core(), $language);

        if (!$catalog) {
            return null;
        }

        $rules = PluralRules::forCatalog($catalog, $language);
        $translated = 0;
        $total = 0;

        foreach ($catalog->getTranslations() as $translation) {
            if ($translation->getOriginal() === '') {
                continue;
            }

            $total++;

            // The same definition the translator works to, so the page and the
            // command never disagree about what is left to do.
            if (!$this->catalogs->needsTranslation($translation, $rules->count)) {
                $translated++;
            }
        }

        return ['translated' => $translated, 'total' => $total];
    }

    /**
     * @param array<string,array{translated:int,total:int}> $stats
     */
    public function writeStats(array $stats): void
    {
        ksort($stats);

        file_put_contents(
            $this->ensureDirectory() . '/' . self::STATS,
            json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    public function directory(): string
    {
        return rtrim($this->webroot, '/') . '/' . self::DIRECTORY;
    }

    /**
     * The manifest as it stands on disk.
     *
     * @return array<string,string>
     */
    public function manifest(): array
    {
        $path = $this->directory() . '/' . self::MANIFEST;

        if (!is_file($path)) {
            return [];
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        return is_array($manifest) ? $manifest : [];
    }

    private function ensureDirectory(): string
    {
        $dir = $this->directory();

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf(
                'Could not create "%s". The web root has to be writable to '
                    . 'build the browser catalogs.',
                $dir
            ));
        }

        return $dir;
    }

    /**
     * A string belongs in the browser payload when the code that asks for it
     * is JavaScript.
     */
    private function usedInJs(Translation $translation): bool
    {
        foreach ($translation->getReferences()->toArray() as $file => $lines) {
            if (str_ends_with((string) $file, '.js')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]|null Null when nothing has been translated yet
     */
    private function forms(Translation $translation, int $nplurals): ?array
    {
        $singular = $translation->getTranslation();

        if ($singular === null || $singular === '') {
            return null;
        }

        if ($translation->getPlural() === null) {
            return [$singular];
        }

        return array_merge(
            [$singular],
            array_map(
                'strval',
                $translation->getPluralTranslations($nplurals - 1)
            )
        );
    }

    private function key(Translation $translation): string
    {
        $context = $translation->getContext();

        return $context === null
            ? $translation->getOriginal()
            : $context . self::CONTEXT_GLUE . $translation->getOriginal();
    }

    private function extensionsDir(): string
    {
        return rtrim($this->locator->core()->baseDir, '/') . '/extra/extensions';
    }
}
