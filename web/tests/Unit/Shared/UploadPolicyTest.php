<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Shared\Infrastructure\Uploads\ValidatedUpload;

final class UploadPolicyTest extends TestCase
{
    public function testAcceptsPlainTextSourceUsingDetectedMime(): void
    {
        $upload = (new UploadPolicy())->validate(
            $this->upload('notes.txt', 'hello world'),
            UploadKind::SOURCE,
        );

        self::assertSame('txt', $upload->extension);
        self::assertSame('text/plain', $upload->mimeType);
        self::assertSame(11, $upload->size);
    }

    /** @dataProvider rejectedFiles */
    public function testRejectsDangerousOrMismatchedFiles(
        string $filename,
        string $contents,
    ): void {
        $this->expectException(UploadValidationException::class);

        (new UploadPolicy())->validate(
            $this->upload($filename, $contents),
            UploadKind::SOURCE,
        );
    }

    /** @return iterable<string,array{string,string}> */
    public static function rejectedFiles(): iterable
    {
        yield 'svg' => ['icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'];
        yield 'html' => ['payload.html', '<script>alert(1)</script>'];
        yield 'executable' => ['payload.exe', "MZ\x90\x00"];
        yield 'fake pdf' => ['report.pdf', 'not a pdf'];
    }

    public function testRejectsDeclaredFileLargerThanPolicyBeforeReading(): void
    {
        $file = $this->upload(
            'notes.txt',
            'small',
            UploadPolicy::SOURCE_MAX_BYTES + 1,
        );

        $this->expectException(UploadValidationException::class);
        (new UploadPolicy())->validate($file, UploadKind::SOURCE);
    }

    public function testEnforcesChatCountAndCombinedSize(): void
    {
        $policy = new UploadPolicy();
        $small = new ValidatedUpload('x', 'a.txt', 'txt', 'text/plain', 1);

        try {
            $policy->assertChatCollection(array_fill(0, 11, $small));
            self::fail('Expected the chat file-count limit to be enforced.');
        } catch (UploadValidationException) {
            self::assertTrue(true);
        }

        $large = new ValidatedUpload(
            '',
            'large.txt',
            'txt',
            'text/plain',
            UploadPolicy::CHAT_MAX_TOTAL_BYTES,
        );
        $this->expectException(UploadValidationException::class);
        $policy->assertChatCollection([$large, $small]);
    }

    private function upload(
        string $filename,
        string $contents,
        ?int $declaredSize = null,
    ): UploadedFileInterface {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($contents);
        $stream->rewind();

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getError')->willReturn(UPLOAD_ERR_OK);
        $file->method('getClientFilename')->willReturn($filename);
        $file->method('getSize')->willReturn($declaredSize ?? strlen($contents));
        $file->method('getStream')->willReturn($stream);

        return $file;
    }
}
