<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

use finfo;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use ZipArchive;

/**
 * Output templates are Word, Excel, PowerPoint or HTML files. The type is
 * proven by the content of the file: neither the extension nor the media type
 * announced by the client decides what is stored.
 */
final class OutputTemplateUploadPolicy
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    private const MAX_ARCHIVE_ENTRIES = 10_000;
    private const MAX_ARCHIVE_BYTES = 100 * 1024 * 1024;

    /** Part that an Office Open XML package of each type always contains. */
    private const OFFICE_PARTS = [
        'docx' => 'word/document.xml',
        'xlsx' => 'xl/workbook.xml',
        'pptx' => 'ppt/presentation.xml',
    ];

    private const HTML_TYPES = ['text/html', 'text/plain'];

    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    public function validate(UploadedFileInterface $file): ValidatedUpload
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new UploadValidationException('The uploaded file is invalid.');
        }

        $filename = trim((string) $file->getClientFilename());
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($extension !== 'html' && !isset(self::OFFICE_PARTS[$extension])) {
            throw new UploadValidationException('This file type is not allowed.');
        }

        $contents = $this->read($file);
        $mimeType = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents));
        $proven = $extension === 'html'
            ? $this->isHtml($contents, $mimeType)
            : $this->isOfficePackage($contents, self::OFFICE_PARTS[$extension]);
        if (!$proven) {
            throw new UploadValidationException('This file type is not allowed.');
        }

        return new ValidatedUpload($contents, $filename, $extension, $mimeType, strlen($contents));
    }

    private function read(UploadedFileInterface $file): string
    {
        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw new UploadValidationException('The uploaded file is too large.');
        }

        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $contents = '';
        while (!$stream->eof() && strlen($contents) <= self::MAX_BYTES) {
            $contents .= $stream->read(8192);
        }

        if ($contents === '') {
            throw new UploadValidationException('The uploaded file is empty.');
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new UploadValidationException('The uploaded file is too large.');
        }

        return $contents;
    }

    private function isHtml(string $contents, string $mimeType): bool
    {
        return in_array($mimeType, self::HTML_TYPES, true)
            && mb_check_encoding($contents, 'UTF-8')
            && !str_contains($contents, "\0")
            && stripos($contents, '<?php') === false
            && !str_contains($contents, '<?=');
    }

    private function isOfficePackage(string $contents, string $mainPart): bool
    {
        if (!str_starts_with($contents, "PK\x03\x04")) {
            return false;
        }

        $path = $this->remover()->temporaryFile('avata-template-');
        if ($path === false) {
            return false;
        }

        try {
            file_put_contents($path, $contents);

            return $this->archiveContains($path, $mainPart);
        } finally {
            $this->remover()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function archiveContains(string $path, string $mainPart): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }

        try {
            return $this->isBounded($zip)
                && $zip->locateName('[Content_Types].xml') !== false
                && $zip->locateName($mainPart) !== false;
        } finally {
            $zip->close();
        }
    }

    private function isBounded(ZipArchive $zip): bool
    {
        if ($zip->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            return false;
        }

        $bytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $bytes += is_array($entry) ? (int) $entry['size'] : self::MAX_ARCHIVE_BYTES + 1;
            if ($bytes > self::MAX_ARCHIVE_BYTES) {
                return false;
            }
        }

        return true;
    }

    private function remover(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }
}
