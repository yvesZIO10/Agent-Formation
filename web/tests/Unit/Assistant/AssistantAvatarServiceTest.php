<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Services\AssistantAvatarService;
use ReflectionClass;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;

final class AssistantAvatarServiceTest extends TestCase
{
    public function testSvgAvatarIsRejectedBeforeStorage(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $this->expectException(UploadValidationException::class);
        $this->service($cdn)->store(base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        ));
    }

    public function testRasterAvatarIsReencodedAsWebp(): void
    {
        if (!function_exists('imagewebp')) {
            self::markTestSkipped('GD WebP support is required.');
        }

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('avatar.webp');
        $cdn->expects(self::once())
            ->method('write')
            ->with(
                '/avatar.webp',
                self::callback(static fn(string $data): bool =>
                    str_starts_with($data, 'RIFF')
                    && str_contains(substr($data, 0, 16), 'WEBP')),
                self::isType('array')
            );
        $cdn->method('getUrl')->willReturn('https://cdn.example/avatar.webp');

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );

        self::assertSame(
            'https://cdn.example/avatar.webp',
            $this->service($cdn)->store(base64_encode((string) $png))
        );
    }

    private function service(CdnInterface $cdn): AssistantAvatarService
    {
        /** @var PublicHttpFetcher $fetcher */
        $fetcher = (new ReflectionClass(PublicHttpFetcher::class))
            ->newInstanceWithoutConstructor();

        return new AssistantAvatarService(
            $cdn,
            $fetcher,
            new UploadPolicy(),
            new StreamFactory(),
            new UploadedFileFactory()
        );
    }
}
