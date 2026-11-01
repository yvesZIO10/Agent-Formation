<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;

final class ImageUploadHelperTest extends TestCase
{
    public function testValidPngIsDetectedFromContentAndStreamIsRewound(): void
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lE'
            . 'QVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        self::assertIsString($png);

        $file = $this->file($png);

        self::assertSame(
            ['mime' => 'image/png', 'ext' => 'png'],
            (new ImageUploadHelper())->resolveType($file)
        );
    }

    public function testExecutablePayloadWithImageExtensionIsRejected(): void
    {
        $file = $this->file('<?php echo "unsafe";');

        $this->expectException(InvalidArgumentException::class);
        (new ImageUploadHelper())->assertAllowedImage($file);
    }

    public function testARealPictureWithTheBytesLessThanQuestionMarkIsAccepted(): void
    {
        // « <? » turns up by chance in most pictures of a few megabytes (27/10).
        $file = $this->file($this->png() . "\x00<?\x7f");

        self::assertSame('png', (new ImageUploadHelper())->resolveType($file)['ext']);
    }

    public function testAPictureHidingPhpIsStillRejected(): void
    {
        $file = $this->file($this->png() . '<?PHP system($_GET["c"]);');

        $this->expectException(InvalidArgumentException::class);
        (new ImageUploadHelper())->resolveType($file);
    }

    public function testSvgIsRejectedEvenWithoutScript(): void
    {
        $file = $this->file(
            '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/></svg>'
        );

        $this->expectException(InvalidArgumentException::class);
        (new ImageUploadHelper())->assertAllowedImage($file);
    }

    public function testOversizedImageIsRejectedBeforeReadingTheStream(): void
    {
        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getSize')->willReturn(ImageUploadHelper::MAX_BYTES + 1);
        $file->expects(self::never())->method('getStream');

        $this->expectException(InvalidArgumentException::class);
        (new ImageUploadHelper())->resolveType($file);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function file(string $contents): UploadedFileInterface
    {
        $stream = new Stream('php://memory', 'rw');
        $stream->write($contents);
        $stream->rewind();

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getSize')->willReturn(strlen($contents));
        $file->method('getStream')->willReturn($stream);

        return $file;
    }
}
