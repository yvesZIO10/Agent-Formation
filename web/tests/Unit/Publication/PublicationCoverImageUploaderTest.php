<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Publication\Application\Services\PublicationCoverImageUploader;
use RuntimeException;
use Shared\Infrastructure\Helpers\ImageUploadHelper;

final class PublicationCoverImageUploaderTest extends TestCase
{
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->uploadDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'avatawork-cover-' . bin2hex(random_bytes(8));
        mkdir($this->uploadDir, 0700);
    }

    protected function tearDown(): void
    {
        $files = glob($this->uploadDir . DIRECTORY_SEPARATOR . '*');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        if (is_dir($this->uploadDir)) {
            rmdir($this->uploadDir);
        }
    }

    public function testItUsesSniffedContentAndAServiceGeneratedExtension(): void
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lE'
            . 'QVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
        self::assertIsString($png);

        $file = $this->file($png, 'image/svg+xml');
        $file->expects(self::once())
            ->method('moveTo')
            ->with(self::callback(
                fn (string $path): bool => preg_match(
                    '/[\\\\\/][a-f0-9-]{36}\.png$/',
                    $path,
                ) === 1,
            ));

        $path = $this->uploader()->upload($file);

        self::assertMatchesRegularExpression(
            '/^[\\\\\/]uploads[\\\\\/][a-f0-9-]{36}\.png$/',
            $path,
        );
    }

    public function testItRejectsSvgContentBeforeMovingTheUpload(): void
    {
        $file = $this->file(
            '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/></svg>',
            'image/png',
        );
        $file->expects(self::never())->method('moveTo');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid-cover-type');

        $this->uploader()->upload($file);
    }

    private function uploader(): PublicationCoverImageUploader
    {
        return new PublicationCoverImageUploader(
            $this->uploadDir,
            new ImageUploadHelper(),
        );
    }

    private function file(
        string $contents,
        string $clientMediaType,
    ): UploadedFileInterface {
        $stream = new Stream('php://memory', 'rw');
        $stream->write($contents);
        $stream->rewind();

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getError')->willReturn(UPLOAD_ERR_OK);
        $file->method('getSize')->willReturn(strlen($contents));
        $file->method('getClientMediaType')->willReturn($clientMediaType);
        $file->method('getStream')->willReturn($stream);

        return $file;
    }
}
