<?php

declare(strict_types=1);

namespace Tests\Unit\File;

use League\Flysystem\Config;
use League\Flysystem\Visibility;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\FileSystem\Adapters\LocalCdnAdapter;

final class LocalCdnAdapterTest extends TestCase
{
    public function testUsesRootRelativeUrlWhenSiteDomainIsNotConfigured(): void
    {
        $adapter = new LocalCdnAdapter(
            sys_get_temp_dir(),
            false,
            '',
        );

        self::assertSame(
            '/uploads/workspace/image.png',
            $adapter->getUrl('/workspace//image.png'),
        );
    }

    public function testPublicFilesCreateWebReadableDirectories(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX modes are verified on Linux CI.');
        }

        $root = sys_get_temp_dir() . '/avatawork-public-cdn-'
            . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);

        try {
            $adapter = new LocalCdnAdapter($root, true, 'example.test');
            $adapter->write(
                'workspace/image.png',
                'image-bytes',
                new Config(['visibility' => Visibility::PUBLIC]),
            );
            clearstatcache();

            self::assertSame(
                '0755',
                substr(sprintf('%o', fileperms($root . '/uploads')), -4),
            );
            self::assertSame(
                '0755',
                substr(sprintf(
                    '%o',
                    fileperms($root . '/uploads/workspace'),
                ), -4),
            );
            self::assertSame(
                '0644',
                substr(sprintf(
                    '%o',
                    fileperms($root . '/uploads/workspace/image.png'),
                ), -4),
            );
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function removeDirectory(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root,
                RecursiveDirectoryIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($root);
    }
}
