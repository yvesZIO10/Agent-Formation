<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Uploads\OutputTemplateUploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use ZipArchive;

/**
 * An output template is stored under the extension its content proves,
 * never under the one the client announces.
 */
final class OutputTemplateUploadPolicyTest extends TestCase
{
    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @dataProvider officePackages */
    public function testAcceptsOfficePackages(string $extension, string $mainPart): void
    {
        $upload = (new OutputTemplateUploadPolicy())->validate(
            $this->upload('Modèle.' . strtoupper($extension), $this->package([$mainPart])),
        );

        self::assertSame($extension, $upload->extension);
        self::assertGreaterThan(0, $upload->size);
    }

    public function testAcceptsHtmlTemplate(): void
    {
        $upload = (new OutputTemplateUploadPolicy())->validate(
            $this->upload('rapport.html', '<!doctype html><html><body><h1>{{ titre }}</h1></body></html>'),
        );

        self::assertSame('html', $upload->extension);
    }

    /** @dataProvider refusedUploads */
    public function testRefusesWhatTheContentDoesNotProve(string $filename, string $contents): void
    {
        $this->expectException(UploadValidationException::class);

        (new OutputTemplateUploadPolicy())->validate($this->upload($filename, $contents, self::WORD));
    }

    public function testRefusesAPackageOfAnotherOfficeType(): void
    {
        $this->expectException(UploadValidationException::class);

        (new OutputTemplateUploadPolicy())->validate(
            $this->upload('tableur.docx', $this->package(['xl/workbook.xml'])),
        );
    }

    public function testRefusesAnArchiveThatIsNotAnOfficePackage(): void
    {
        $this->expectException(UploadValidationException::class);

        (new OutputTemplateUploadPolicy())->validate(
            $this->upload('archive.docx', $this->package(['word/document.xml'], false)),
        );
    }

    public function testRefusesAFileLargerThanTheLimitBeforeReadingIt(): void
    {
        $this->expectException(UploadValidationException::class);
        $this->expectExceptionMessage('too large');

        (new OutputTemplateUploadPolicy())->validate(
            $this->upload('rapport.html', '<p>court</p>', self::WORD, OutputTemplateUploadPolicy::MAX_BYTES + 1),
        );
    }

    public function testRefusesAFailedUpload(): void
    {
        $this->expectException(UploadValidationException::class);

        (new OutputTemplateUploadPolicy())->validate(
            $this->upload('rapport.html', '<p>court</p>', self::WORD, null, UPLOAD_ERR_PARTIAL),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function officePackages(): iterable
    {
        yield 'word' => ['docx', 'word/document.xml'];
        yield 'excel' => ['xlsx', 'xl/workbook.xml'];
        yield 'powerpoint' => ['pptx', 'ppt/presentation.xml'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedUploads(): iterable
    {
        $script = '<?php system($_GET["c"]);';

        yield 'php script announced as a Word document' => ['shell.php', $script];
        yield 'php script behind a double extension' => ['modele.docx.php', $script];
        yield 'php script named html' => ['modele.html', '<html>' . $script . '</html>'];
        yield 'short php tag named html' => ['modele.html', '<html><?= 1 ?></html>'];
        yield 'text named docx' => ['modele.docx', 'not a package'];
        yield 'binary named html' => ['modele.html', "\x89PNG\r\n\x1a\n\0\0\0"];
        yield 'svg' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'];
        yield 'phtml' => ['modele.phtml', '<p>x</p>'];
        yield 'no extension' => ['modele', '<p>x</p>'];
        yield 'empty file' => ['modele.html', ''];
    }

    /** @param list<string> $parts */
    private function package(array $parts, bool $withContentTypes = true): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'template-test-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        if ($withContentTypes) {
            $zip->addFromString('[Content_Types].xml', '<Types/>');
        }
        foreach ($parts as $part) {
            $zip->addFromString($part, '<xml/>');
        }
        $zip->close();

        $contents = (string) file_get_contents($path);
        unlink($path);

        return $contents;
    }

    private function upload(
        string $filename,
        string $contents,
        string $announcedType = self::WORD,
        ?int $announcedSize = null,
        int $error = UPLOAD_ERR_OK,
    ): UploadedFileInterface {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($contents);
        $stream->rewind();

        $file = $this->createStub(UploadedFileInterface::class);
        $file->method('getError')->willReturn($error);
        $file->method('getClientFilename')->willReturn($filename);
        $file->method('getClientMediaType')->willReturn($announcedType);
        $file->method('getSize')->willReturn($announcedSize ?? strlen($contents));
        $file->method('getStream')->willReturn($stream);

        return $file;
    }
}
