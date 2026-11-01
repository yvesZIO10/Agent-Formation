<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * Every PHP extension a locked package requires is in the production image:
 * built in the official php image, or installed by the Dockerfile. The V5.1
 * Agents' RoadRunner packages need ext-sockets, which the image lacked, and
 * composer install failed in the image build only.
 */
final class DockerImageExtensionsContractTest extends TestCase
{
    /** Compiled into php:8.2-fpm-bookworm. */
    private const BUILT_IN = [
        'ctype', 'curl', 'date', 'dom', 'fileinfo', 'filter', 'hash', 'iconv', 'json',
        'libxml', 'mbstring', 'mysqlnd', 'openssl', 'pcre', 'pdo', 'pdo_sqlite', 'phar',
        'posix', 'readline', 'reflection', 'session', 'simplexml', 'sodium', 'spl',
        'standard', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zlib',
    ];

    public function testEveryRequiredExtensionIsInTheImage(): void
    {
        $root = dirname(__DIR__, 3);
        $dockerfile = (string) file_get_contents($root . '/Dockerfile');
        self::assertSame(1, preg_match('/RUN install-php-extensions((?:\s*\\\\\n\s*[a-z0-9_]+)+)/', $dockerfile, $match));
        $installed = preg_split('/[\s\\\\]+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $requirements = [$composer['require'] ?? []];
        foreach ($lock['packages'] as $package) {
            $requirements[] = $package['require'] ?? [];
        }

        $missing = [];
        foreach (array_merge(...$requirements) as $name => $constraint) {
            if (!str_starts_with($name, 'ext-')) {
                continue;
            }
            $extension = strtolower(substr($name, 4));
            if (!in_array($extension, self::BUILT_IN, true) && !in_array($extension, $installed, true)) {
                $missing[$extension] = $extension;
            }
        }

        self::assertSame([], array_values($missing), 'Add to install-php-extensions in the Dockerfile');
    }
}
