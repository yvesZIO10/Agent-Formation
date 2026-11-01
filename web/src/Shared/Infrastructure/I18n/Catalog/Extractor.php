<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Catalog;

use FilesystemIterator;
use Gettext\Scanner\PhpScanner;
use Gettext\Translations;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\I18n\Js\Scanner as JsScanner;
use Shared\Infrastructure\I18n\Target\Target;
use Shared\Infrastructure\I18n\Twig\Scanner as TwigScanner;
use SplFileInfo;
use Throwable;
use Twig\Environment;

/**
 * Walks a target's sources and collects every translatable string.
 */
class Extractor
{
    /** The gettext domain `__()` and the other domainless calls resolve to. */
    private const DEFAULT_DOMAIN = 'messages';

    private const SKIP_DIRECTORIES = [
        'node_modules', 'vendor', '.git', 'locale', 'var', 'release', 'public',
    ];

    /**
     * Source lines are not this long; bundler output always is. Themes and
     * plugins ship their built assets next to their templates, and those
     * bundles would otherwise flood the catalog with mangled fragments.
     */
    private const MINIFIED_LINE_LENGTH = 500;

    public function __construct(
        private Environment $twig,
    ) {}

    /**
     * @return SplFileInfo[]
     */
    public function files(Target $target): array
    {
        $files = [];

        foreach ($target->scanDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dir,
                    FilesystemIterator::SKIP_DOTS
                ),
                RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $file) {
                /** @var SplFileInfo $file */
                if ($file->isDir()) {
                    continue;
                }

                if ($this->isSkipped($file, $dir)) {
                    continue;
                }

                if (!in_array($file->getExtension(), ['twig', 'php', 'js'], true)) {
                    continue;
                }

                $files[] = $file;
            }
        }

        usort($files, fn($a, $b) => strcmp($a->getPathname(), $b->getPathname()));

        return $files;
    }

    /**
     * Scan one file into the given catalog.
     *
     * @param callable|null $onError Receives (SplFileInfo, Throwable)
     */
    public function scanFile(
        Target $target,
        Translations $translations,
        SplFileInfo $file,
        ?callable $onError = null
    ): void {
        $scanner = $this->scannerFor($target, $translations, $file);

        if (!$scanner) {
            return;
        }

        // A call that names no domain is looked up in the default one at
        // runtime, whatever the file belongs to. A theme's plain __() is
        // therefore not the theme's string, and must not enter its catalog.
        $scanner->setDefaultDomain(self::DEFAULT_DOMAIN);

        try {
            $scanner->scanFile($file->getPathname());
        } catch (Throwable $e) {
            // One unparseable template must not abandon the whole run.
            if ($onError) {
                $onError($file, $e);
            }
        }
    }

    private function scannerFor(
        Target $target,
        Translations $translations,
        SplFileInfo $file
    ): PhpScanner|TwigScanner|JsScanner|null {
        $base = rtrim($target->baseDir, '/') . '/';

        switch ($file->getExtension()) {
            case 'twig':
                $scanner = new TwigScanner($this->twig, $base, $translations);
                $scanner->addReferences(true);

                return $scanner;

            case 'js':
                $scanner = new JsScanner($base, $translations);
                $scanner->addReferences(true);

                return $scanner;

            case 'php':
                $scanner = new PhpScanner($translations);
                // PHP call sites move constantly and nothing reads their
                // references; leaving them out keeps catalog diffs readable.
                $scanner->addReferences(false);

                return $scanner;
        }

        return null;
    }

    private function isSkipped(SplFileInfo $file, string $root): bool
    {
        $relative = trim(
            str_replace($root, '', $file->getPath()),
            '/'
        );

        if ($relative !== '') {
            foreach (explode('/', $relative) as $segment) {
                if (in_array($segment, self::SKIP_DIRECTORIES, true)) {
                    return true;
                }
            }
        }

        if (preg_match('/\.(min|bundle)\.js$/', $file->getFilename())) {
            return true;
        }

        return $file->getExtension() === 'js' && $this->looksMinified($file);
    }

    private function looksMinified(SplFileInfo $file): bool
    {
        $handle = @fopen($file->getPathname(), 'rb');

        if (!$handle) {
            return false;
        }

        $minified = false;

        while (($line = fgets($handle, self::MINIFIED_LINE_LENGTH + 2)) !== false) {
            if (strlen($line) > self::MINIFIED_LINE_LENGTH) {
                $minified = true;
                break;
            }
        }

        fclose($handle);

        return $minified;
    }
}
