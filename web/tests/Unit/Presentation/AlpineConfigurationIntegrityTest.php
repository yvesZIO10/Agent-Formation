<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class AlpineConfigurationIntegrityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
    }

    public function testEveryTwigTemplateElementIsBalanced(): void
    {
        $directory = new RecursiveDirectoryIterator(
            $this->root . '/resources/views',
            RecursiveDirectoryIterator::SKIP_DOTS
        );

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($directory) as $file) {
            if ($file->getExtension() !== 'twig') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/<template\b|<\/template\s*>/i', $source, $matches, PREG_OFFSET_CAPTURE);
            $depth = 0;
            $firstInvalidOffset = null;

            foreach ($matches[0] as [$token, $offset]) {
                $depth += str_starts_with(strtolower($token), '</') ? -1 : 1;

                if ($depth < 0 && $firstInvalidOffset === null) {
                    $firstInvalidOffset = $offset;
                }
            }

            self::assertNull(
                $firstInvalidOffset,
                $this->relative($file->getPathname()) . " closes a template before offset {$firstInvalidOffset}"
            );
            self::assertSame(
                0,
                $depth,
                $this->relative($file->getPathname()) . ' has unbalanced <template> elements that can swallow scripts'
            );
        }
    }

    public function testEveryLazyLoadedAlpineComponentIsRegistered(): void
    {
        $index = (string) file_get_contents(
            $this->root . '/resources/assets/js/app/index.js'
        );
        preg_match_all('/names:\s*\[([^\]]*)\]/s', $index, $groups);
        $loaded = [];

        foreach ($groups[1] as $group) {
            preg_match_all('/[\'\"]([^\'\"]+)[\'\"]/', $group, $names);
            $loaded = [...$loaded, ...$names[1]];
        }

        $registered = [];
        foreach (glob($this->root . '/resources/assets/js/app/*.{js,jsx}', GLOB_BRACE) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/Alpine\.data\(\s*[\'\"]([^\'\"]+)[\'\"]/', $source, $names);
            $registered = [...$registered, ...$names[1]];
        }

        $missing = array_values(array_diff(array_unique($loaded), array_unique($registered)));
        self::assertSame([], $missing, 'Missing Alpine.data registrations: ' . implode(', ', $missing));
    }

    public function testPrimaryApplicationScriptsAreOutsideTemplateElements(): void
    {
        $files = [
            '/resources/views/layouts/base.twig' => '/resources/assets/js/base/index.js',
            '/resources/views/layouts/main.twig' => "/resources/assets/js/' ~ view_namespace ~ '/index.js",
        ];

        foreach ($files as $file => $needle) {
            $source = (string) file_get_contents($this->root . $file);
            $offset = strpos($source, $needle);
            self::assertNotFalse($offset, "Primary script not found in {$file}");
            self::assertSame(
                0,
                $this->templateDepth(substr($source, 0, $offset)),
                "Primary script is nested in a template in {$file}"
            );
        }
    }

    public function testSidebarSectionsUseAnExplicitAlpineVisibilityContract(): void
    {
        $template = (string) file_get_contents(
            $this->root . '/resources/views/snippets/navigation.twig'
        );
        $component = (string) file_get_contents(
            $this->root . '/resources/assets/js/base/nav-section.js'
        );

        // Version 5 renders app and admin sections from one loop, namespaced by view.
        self::assertStringContainsString('data-nav-section-toggle="{{ view_namespace }}.{{ state_key }}"', $template);
        self::assertGreaterThanOrEqual(1, substr_count($template, 'x-show="expanded"'));
        self::assertGreaterThanOrEqual(1, substr_count($template, ':aria-expanded="expanded.toString()"'));
        self::assertStringContainsString('typeof stored[id] === \'boolean\'', $component);
        self::assertStringContainsString('writeState(namespace, key, this.expanded)', $component);
    }

    private function templateDepth(string $source): int
    {
        preg_match_all('/<template\b|<\/template\s*>/i', $source, $matches);

        return array_reduce(
            $matches[0],
            static fn(int $depth, string $token): int => $depth + (str_starts_with(strtolower($token), '</') ? -1 : 1),
            0
        );
    }

    private function relative(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen($this->root) + 1));
    }
}
