<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use RuntimeException;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class PptxOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function __construct(
        private OutputTemplateFilters $filters = new OutputTemplateFilters(),
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
        string $locale = OutputTemplateFilters::DEFAULT_LOCALE,
    ): TemplateRenderResult {
        $path = $this->createTempPath('pptx');
        $zip = new ZipArchive();
        $zipIsOpen = false;

        try {
            if (file_put_contents($path, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare PPTX output template.');
            }

            if ($zip->open($path) !== true) {
                throw new RuntimeException('Unable to open PPTX output template.');
            }
            $zipIsOpen = true;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if (!is_string($name) || !preg_match('#^ppt/(slides|notesSlides)/.+\.xml$#', $name)) {
                    continue;
                }

                $contents = $zip->getFromIndex($index);
                if (!is_string($contents)) {
                    continue;
                }

                $contents = $this->repairSplitTokens($contents);
                $contents = preg_replace(OutputTemplateSyntax::COLLECTION, '', $contents) ?? $contents;
                $contents = preg_replace_callback(
                    OutputTemplateSyntax::SCALAR,
                    function (array $matches) use ($scalars, $locale): string {
                        return htmlspecialchars(
                            $this->filters->apply(
                                $scalars[$matches[1]] ?? '',
                                $matches[2] ?? '',
                                $locale
                            ),
                            ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE,
                            'UTF-8'
                        );
                    },
                    $contents
                ) ?? $contents;

                $zip->addFromString($name, $contents);
            }

            if (!$zip->close()) {
                throw new RuntimeException('Unable to finalize PPTX output template.');
            }
            $zipIsOpen = false;

            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Unable to render PPTX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.pptx');
        } finally {
            if ($zipIsOpen) {
                $zip->close();
            }

            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * Rejoins a token PowerPoint split across text runs.
     *
     * Typing `${client_name}` into a slide often leaves the XML holding it in
     * several fragments — a spell-check pass or a language tag is enough. The
     * token was then never recognised, and the documentation asked authors not
     * to split something they cannot see. PhpWord repairs Word documents the
     * same way: drop the markup sitting inside the token, keeping the run that
     * opens it, so the placeholder reads as one string again.
     */
    private function repairSplitTokens(string $xml): string
    {
        return preg_replace_callback(
            '/\$(?:\{|[^{$]*>\{)[^}$]*\}/U',
            static fn(array $match): string => strip_tags($match[0]),
            $xml
        ) ?? $xml;
    }

    private function createTempPath(string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary PPTX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to prepare a temporary PPTX path.');
        }

        return $target;
    }
}
