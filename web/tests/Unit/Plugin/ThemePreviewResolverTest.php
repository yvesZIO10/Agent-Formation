<?php

declare(strict_types=1);

namespace Tests\Unit\Plugin;

use Plugin\Infrastructure\ThemePreviewResolver;
use PHPUnit\Framework\TestCase;

final class ThemePreviewResolverTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'avatawork-theme-preview-'
            . bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testItResolvesARegisteredThemeInsideTheExtensionRoot(): void
    {
        $theme = $this->register('vendor/theme');

        self::assertSame(
            realpath($theme),
            (new ThemePreviewResolver($this->root))->resolve('vendor/theme')
        );
    }

    /** @dataProvider unsafeIdentifierProvider */
    public function testItRejectsFreeFormAndTraversalPaths(string $identifier): void
    {
        $this->register('vendor/theme');

        self::assertNull(
            (new ThemePreviewResolver($this->root))->resolve($identifier)
        );
    }

    public function testItRejectsAPluginEvenWhenItsPathLooksValid(): void
    {
        $this->register('vendor/plugin', 'avatawork-plugin');

        self::assertNull(
            (new ThemePreviewResolver($this->root))->resolve('vendor/plugin')
        );
    }

    public function testItRejectsAThemeWhoseRegisteredNameDoesNotMatch(): void
    {
        $this->register('vendor/theme', name: 'vendor/another-theme');

        self::assertNull(
            (new ThemePreviewResolver($this->root))->resolve('vendor/theme')
        );
    }

    public function testItRejectsASymlinkEscapingTheExtensionRoot(): void
    {
        $outside = $this->root . '-outside';
        mkdir($outside . DIRECTORY_SEPARATOR . 'theme', 0700, true);
        $this->writeManifest($outside . DIRECTORY_SEPARATOR . 'theme', 'vendor/theme');
        mkdir($this->root . DIRECTORY_SEPARATOR . 'vendor', 0700, true);

        $link = $this->root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'theme';
        if (!@symlink($outside . DIRECTORY_SEPARATOR . 'theme', $link)) {
            $this->remove($outside);
            self::markTestSkipped('Creating directory symlinks is unavailable on this platform.');
        }

        try {
            self::assertNull(
                (new ThemePreviewResolver($this->root))->resolve('vendor/theme')
            );
        } finally {
            $this->remove($outside);
        }
    }

    public static function unsafeIdentifierProvider(): array
    {
        return [
            'parent traversal' => ['../outside'],
            'nested traversal' => ['vendor/../../outside'],
            'unix absolute path' => ['/var/www/theme'],
            'windows absolute path' => ['C:/theme'],
            'windows separator' => ['vendor\\theme'],
            'double separator' => ['vendor//theme'],
            'encoded traversal' => ['vendor/%2e%2e'],
            'double encoded traversal' => ['vendor/%252e%252e'],
            'null byte encoding' => ['vendor/theme%00'],
            'unknown theme' => ['vendor/missing'],
        ];
    }

    private function register(
        string $identifier,
        string $type = 'avatawork-theme',
        ?string $name = null,
    ): string {
        $path = $this->root . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $identifier);
        mkdir($path, 0700, true);
        $this->writeManifest($path, $name ?? $identifier, $type);

        return $path;
    }

    private function writeManifest(
        string $path,
        string $name,
        string $type = 'avatawork-theme',
    ): void {
        file_put_contents(
            $path . DIRECTORY_SEPARATOR . 'composer.json',
            json_encode([
                'name' => $name,
                'type' => $type,
                'require' => ['avatawork/composer' => '*'],
            ], JSON_THROW_ON_ERROR)
        );
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->remove($path . DIRECTORY_SEPARATOR . $entry);
        }

        @rmdir($path);
    }
}
