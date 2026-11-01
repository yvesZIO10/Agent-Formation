<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;

final class ProviderImageUploadSecurityTest extends TestCase
{
    public function testValidBitmapUsesServerDerivedIdentity(): void
    {
        $png = $this->png();
        $upload = ProviderImageUpload::fromUploadedFile(
            $this->upload($png, 'frame.png', 'image/png'),
        );

        self::assertSame($png, $upload->contents);
        self::assertSame('image/png', $upload->contentType);
        self::assertSame('png', $upload->extension);
        self::assertSame('provider-image.png', $upload->filename);
    }

    public function testValidBitmapMayContainPassiveTextMetadata(): void
    {
        $png = self::pngWithActiveLookingMetadata();
        $upload = ProviderImageUpload::fromUploadedFile(
            $this->upload($png, 'frame.png', 'image/png'),
        );

        self::assertSame($png, $upload->contents);
        self::assertSame('image/png', $upload->contentType);
    }

    /** @dataProvider rejectedUploads */
    public function testRejectsDangerousOrMismatchedImageUploads(
        string $contents,
        string $filename,
        string $contentType,
    ): void {
        $this->expectException(ApiException::class);
        ProviderImageUpload::fromUploadedFile(
            $this->upload($contents, $filename, $contentType),
        );
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function rejectedUploads(): iterable
    {
        $png = self::pngFixture();

        yield 'dangerous PHP extension' => [$png, 'frame.php', 'image/png'];
        yield 'double extension' => [$png, 'frame.png.php', 'image/png'];
        yield 'PHP polyglot trailer' => [
            $png . '<?php echo "owned"; ?>',
            'frame.png',
            'image/png',
        ];
        yield 'generic trailing polyglot data' => [
            $png . 'unexpected-trailer',
            'frame.png',
            'image/png',
        ];
        yield 'MIME mismatch' => [$png, 'frame.jpg', 'image/jpeg'];
        yield 'SVG active content' => [
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'frame.svg',
            'image/svg+xml',
        ];
        yield 'non-image masquerading as PNG' => [
            '<?php echo "owned"; ?>',
            'frame.png',
            'image/png',
        ];
    }

    public function testAllPublicProviderImagePathsUseTheValidatedValue(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (
            [
            'src/Ai/Infrastructure/Services/FalAi/VideoService.php'
                => '->uploadFileToCdn(',
            'src/Ai/Infrastructure/Services/Luma/ImageService.php'
                => '->generatePath(',
            'src/Ai/Infrastructure/Services/Luma/VideoService.php'
                => '->generatePath(',
            ] as $file => $validatedDestination
        ) {
            $source = file_get_contents($root . '/' . $file);
            self::assertIsString($source);
            self::assertStringContainsString(
                'ProviderImageUpload::fromUploadedFile(',
                $source,
                $file,
            );
            self::assertStringContainsString(
                $validatedDestination,
                $source,
                $file,
            );
            self::assertStringNotContainsString(
                '->write($key, $frame->getStream()->getContents()',
                $source,
                $file,
            );
            self::assertStringNotContainsString(
                '->write($key, $image->getStream()->getContents()',
                $source,
                $file,
            );
        }
    }

    private function upload(
        string $contents,
        string $filename,
        string $contentType,
    ): UploadedFile {
        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            $filename,
            $contentType,
        );
    }

    private function png(): string
    {
        return self::pngFixture();
    }

    private static function pngFixture(): string
    {
        $image = imagecreatetruecolor(1, 1);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        if (!is_string($contents)) {
            throw new \RuntimeException('Could not create PNG fixture.');
        }

        return $contents;
    }

    private static function pngWithActiveLookingMetadata(): string
    {
        $png = self::pngFixture();
        $iend = strrpos($png, "\x00\x00\x00\x00IEND");
        if ($iend === false) {
            throw new \RuntimeException('PNG fixture has no IEND chunk.');
        }

        $data = "Comment\x00<script>inert metadata</script>";
        $chunkBody = 'tEXt' . $data;
        $chunk = pack('N', strlen($data))
            . $chunkBody
            . pack('N', crc32($chunkBody));

        return substr($png, 0, $iend) . $chunk . substr($png, $iend);
    }
}
