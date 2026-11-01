<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderStorageReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;

final class ProviderStorageReaderSecurityTest extends TestCase
{
    public function testReadsOnlyAnAuthorizedBoundedStreamAndClosesIt(): void
    {
        $stream = $this->stream('safe-media');
        $storage = $this->createMock(CdnInterface::class);
        $storage
            ->expects(self::once())
            ->method('readStream')
            ->with('workspace/media.bin')
            ->willReturn($stream);

        self::assertSame(
            'safe-media',
            ProviderStorageReader::read(
                $storage,
                'workspace/media.bin',
                10,
            ),
        );
        self::assertFalse(is_resource($stream));
    }

    public function testRejectsContentBeyondTheLimitAndClosesTheStream(): void
    {
        $stream = $this->stream('123456');
        $storage = $this->createMock(CdnInterface::class);
        $storage->method('readStream')->willReturn($stream);

        try {
            ProviderStorageReader::read($storage, 'large.bin', 5);
            self::fail('An oversized stored source must be rejected.');
        } catch (ApiException) {
            self::assertFalse(is_resource($stream));
        }
    }

    public function testFailsClosedWhenStorageCannotOpenTheStream(): void
    {
        $storage = $this->createMock(CdnInterface::class);
        $storage
            ->method('readStream')
            ->willThrowException(new RuntimeException('storage unavailable'));

        $this->expectException(ApiException::class);
        ProviderStorageReader::read($storage, 'missing.bin', 5);
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) {
            self::fail('Could not create an in-memory source stream.');
        }
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
