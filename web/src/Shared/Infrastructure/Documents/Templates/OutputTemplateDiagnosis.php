<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use ZipArchive;

/**
 * Works out why a template file cannot be read, from the bytes themselves.
 *
 * "Unreadable" is not something anyone can act on. Nearly every real case has
 * a plain cause and a plain fix — an old .xls renamed, a password, a PDF
 * uploaded by mistake — and they are all visible in the first few bytes or in
 * the archive's entry list.
 */
class OutputTemplateDiagnosis
{
    /** The entry that identifies each OOXML kind inside the archive. */
    private const OOXML_MARKERS = [
        'docx' => 'word/document.xml',
        'xlsx' => 'xl/workbook.xml',
        'pptx' => 'ppt/presentation.xml',
    ];

    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    /**
     * What is wrong with this file, or null when nothing is.
     *
     * Called before reading, not only after a read fails: PhpWord opens any
     * archive it is handed, so a spreadsheet renamed .docx used to be accepted
     * as a template asking for no field at all, and only fell over at export.
     *
     * @param string $expected The format the file was uploaded as.
     */
    public function check(string $contents, string $expected): ?UnreadableOutputTemplateException
    {
        if (trim($contents) === '') {
            return $this->fail($expected, UnreadableOutputTemplateReason::EMPTY_FILE);
        }

        if (str_starts_with($contents, '%PDF')) {
            return $this->fail(
                $expected,
                UnreadableOutputTemplateReason::NOT_AN_OFFICE_FILE,
                'pdf'
            );
        }

        // OLE2: Word, Excel and PowerPoint before 2007, and also the wrapper
        // Office uses for an encrypted OOXML file.
        if (str_starts_with($contents, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return $this->fail(
                $expected,
                str_contains($contents, "E\x00n\x00c\x00r\x00y\x00p\x00t\x00e\x00d")
                    ? UnreadableOutputTemplateReason::PASSWORD_PROTECTED
                    : UnreadableOutputTemplateReason::LEGACY_OFFICE_FORMAT
            );
        }

        // Every modern Office file is a zip. Anything else never will be.
        if (!str_starts_with($contents, "PK\x03\x04")) {
            return $this->fail($expected, UnreadableOutputTemplateReason::NOT_AN_OFFICE_FILE);
        }

        $detected = $this->detectOoxmlKind($contents);

        if ($detected === null) {
            return $this->fail($expected, UnreadableOutputTemplateReason::DAMAGED);
        }

        if ($detected !== $expected) {
            return $this->fail(
                $expected,
                UnreadableOutputTemplateReason::WRONG_OFFICE_FORMAT,
                $detected
            );
        }

        // The container is the right kind. Whatever else may be wrong is
        // inside it, and only reading will tell.
        return null;
    }

    /**
     * The same check, for a file that has already failed to be read: at that
     * point the container being sound only leaves damage.
     */
    public function diagnose(string $contents, string $expected): UnreadableOutputTemplateException
    {
        return $this->check($contents, $expected)
            ?? $this->fail($expected, UnreadableOutputTemplateReason::DAMAGED);
    }

    private function detectOoxmlKind(string $contents): ?string
    {
        $path = $this->files()->temporaryFile('preset-diagnosis-');
        if ($path === false) {
            return null;
        }

        try {
            if (file_put_contents($path, $contents) === false) {
                return null;
            }

            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return null;
            }

            try {
                foreach (self::OOXML_MARKERS as $format => $marker) {
                    if ($zip->locateName($marker) !== false) {
                        return $format;
                    }
                }
            } finally {
                $zip->close();
            }

            return null;
        } finally {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function fail(
        string $expected,
        UnreadableOutputTemplateReason $reason,
        ?string $detected = null,
    ): UnreadableOutputTemplateException {
        return new UnreadableOutputTemplateException($expected, $reason, $detected);
    }
}
