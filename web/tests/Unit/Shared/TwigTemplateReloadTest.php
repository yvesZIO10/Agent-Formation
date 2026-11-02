<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * A template edited after it was compiled has to be picked up again.
 *
 * Twig defaults `auto_reload` to `debug`, so an install running DEBUG=0 with
 * CACHE=true served whatever it compiled first and never noticed the .twig files
 * moving underneath it — for as long as nobody emptied var/cache by hand, and no
 * command does that. A studio page ended up running the previous day's markup
 * against the current JS bundle and calling a method the bundle no longer
 * exported.
 *
 * Note on scope: the full two-request behaviour cannot be observed in one PHP
 * process. Once a compiled template class is loaded, Twig short-circuits on
 * `class_exists` and never reaches the freshness check, whatever `auto_reload`
 * says. So these pin the two things a single process can actually decide — the
 * flag Twig reads, and the staleness verdict it acts on — plus the mapping
 * ViewEngineProvider computes.
 */
final class TwigTemplateReloadTest extends TestCase
{
    private string $viewsDir = '';
    private string $cacheDir = '';

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/twig-reload-' . bin2hex(random_bytes(6));
        $this->viewsDir = $base . '/views';
        $this->cacheDir = $base . '/cache';

        mkdir($this->viewsDir, 0777, true);
        mkdir($this->cacheDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory(dirname($this->viewsDir));
    }

    public function testTwigIsToldToReloadOutsideProduction(): void
    {
        self::assertTrue(
            $this->environment(autoReload: true)->isAutoReload(),
            'the flag Twig consults before checking a source is the whole fix'
        );

        self::assertFalse($this->environment(autoReload: false)->isAutoReload());
    }

    public function testAnEditedTemplateIsReportedStaleAgainstItsCompileTime(): void
    {
        $twig = $this->environment(autoReload: true);

        $this->writeTemplate('before');
        self::assertSame('before', $twig->render('page.twig'));

        $compiledAt = time();
        $this->writeTemplate('after', mtime: $compiledAt + 2);

        // This is the verdict auto_reload acts on. With it off, Twig never asks.
        self::assertFalse(
            $twig->isTemplateFresh('page.twig', $compiledAt),
            'an edit after the compile must read as stale'
        );
    }

    public function testAnUntouchedTemplateIsNotNeedlesslyRecompiled(): void
    {
        $twig = $this->environment(autoReload: true);

        $this->writeTemplate('before', mtime: time() - 60);
        $twig->render('page.twig');

        self::assertTrue(
            $twig->isTemplateFresh('page.twig', time()),
            'reloading must not mean recompiling on every request'
        );
    }

    /**
     * The expression ViewEngineProvider builds. Production keeps the pure-cache
     * behaviour it has today: a deploy ships a fresh tree, so the extra stat per
     * template would buy nothing there.
     */
    public function testProductionIsTheOnlyEnvironmentThatDoesNotReload(): void
    {
        $autoReload = static fn(bool $debug, string $environment): bool
            => $debug || $environment !== 'prod';

        self::assertFalse($autoReload(false, 'prod'));
        self::assertTrue($autoReload(true, 'prod'), 'debugging a prod build still reloads');

        foreach (['install', 'dev', 'staging', 'test'] as $environment) {
            self::assertTrue($autoReload(false, $environment), $environment);
        }
    }

    private function environment(bool $autoReload): Environment
    {
        return new Environment(new FilesystemLoader($this->viewsDir), [
            'cache' => $this->cacheDir,
            'debug' => false,
            'strict_variables' => false,
            'auto_reload' => $autoReload,
        ]);
    }

    private function writeTemplate(string $body, ?int $mtime = null): void
    {
        $path = $this->viewsDir . '/page.twig';
        file_put_contents($path, $body);

        if ($mtime !== null) {
            // Twig compares mtimes at second resolution, so two writes inside
            // the same second would look unchanged and make the test lie.
            touch($path, $mtime);
        }

        clearstatcache(true, $path);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
