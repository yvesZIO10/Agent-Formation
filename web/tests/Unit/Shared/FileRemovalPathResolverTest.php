<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\FileRemovalOutcome;
use Shared\Infrastructure\FileSystem\FileRemovalPathResolver;
use Shared\Infrastructure\FileSystem\FileRemovalTarget;

/**
 * C2-16: a deletion area is a directory of the application. The root of
 * the file system is refused as an area: before this correction "/" was
 * trimmed to an empty prefix that every absolute path matched.
 */
final class FileRemovalPathResolverTest extends TestCase
{
    private string $area;

    protected function setUp(): void
    {
        $this->area = sys_get_temp_dir() . '/portia-resolver-' . bin2hex(random_bytes(4));
        mkdir($this->area, 0700);
        touch($this->area . '/inside.txt');
    }

    protected function tearDown(): void
    {
        @unlink($this->area . '/inside.txt');
        @rmdir($this->area);
    }

    public function testTheFileSystemRootIsNotADeletionArea(): void
    {
        $resolver = new FileRemovalPathResolver();
        $resolver->addRoot('everything', '/');

        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $resolver->resolve($this->area . '/inside.txt'));
        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $resolver->resolve('/etc/hostname'));
    }

    /** @dataProvider ignoredRoots */
    public function testAnAbsentOrEmptyRootIsIgnored(?string $root): void
    {
        $resolver = new FileRemovalPathResolver();
        $resolver->addRoot('nothing', $root);

        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $resolver->resolve($this->area . '/inside.txt'));
    }

    /** @return iterable<string, array{?string}> */
    public static function ignoredRoots(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'missing directory' => ['/definitely/not/here'];
    }

    public function testADirectoryOfTheApplicationIsADeletionArea(): void
    {
        $resolver = new FileRemovalPathResolver();
        $resolver->addRoot('area', $this->area);

        $target = $resolver->resolve($this->area . '/inside.txt');

        self::assertInstanceOf(FileRemovalTarget::class, $target);
        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $resolver->resolve('/etc/hostname'));
    }

    /** Relecture du 15/10 : un dossier créé après le démarrage restait refusé jusqu'au redémarrage. */
    public function testARootThatAppearsAfterStartupIsAcceptedOnceItExists(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-late-root-' . bin2hex(random_bytes(4));
        $resolver = new FileRemovalPathResolver();
        $resolver->addRoot('artifacts', $root);

        mkdir($root);
        file_put_contents($root . '/plugin.zip', 'zip');
        try {
            self::assertInstanceOf(FileRemovalTarget::class, $resolver->resolve($root . '/plugin.zip'));
        } finally {
            @unlink($root . '/plugin.zip');
            @rmdir($root);
        }
    }
}
