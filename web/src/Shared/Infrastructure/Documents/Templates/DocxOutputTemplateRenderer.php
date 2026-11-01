<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpWord\Settings;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class DocxOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function __construct(
        private OutputTemplateFilters $filters = new OutputTemplateFilters(),
        private ?SafeFileRemover $files = null,
    ) {
        // PhpWord writes replacement values into the document XML raw unless
        // told otherwise, and ships with this off. A client called "Dupont &
        // Fils" was enough to produce a file Word refuses to open. The rich
        // text path below writes its own XML and is unaffected.
        Settings::setOutputEscapingEnabled(true);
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
        $inputPath = $this->createTempPath('docx');
        $outputPath = $this->createTempPath('docx');

        try {
            if (file_put_contents($inputPath, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare DOCX output template.');
            }

            $processor = new RichTextTemplateProcessor($inputPath);

            // What the document actually asks for. The row to clone has to be
            // anchored on one of these: anchoring on whichever field came
            // first in the caller's data made PhpWord throw whenever that
            // field was not one the template displays.
            $declared = $processor->getVariables();

            // Blocks before values: a clause that is dropped must not have its
            // placeholders filled first, and a repeated region has to exist in
            // as many copies as it needs before anything is written into them.
            $this->expandBlocks($processor, $declared, $scalars, $collections, $locale);
            $declared = $processor->getVariables();

            // Filled from what the document declares rather than from what the
            // caller happens to hold, so a filter written into the placeholder
            // is applied and a name typed with a stray space still matches.
            foreach ($declared as $raw) {
                [$name, $spec] = OutputTemplateSyntax::split($raw);

                if (str_contains($name, '.') || !array_key_exists($name, $scalars)) {
                    continue;
                }

                $value = $this->filters->apply($scalars[$name], $spec, $locale);

                // The one token that carries markup on purpose. Written as
                // text it would print the tags that spell the formatting, so
                // it becomes real Word paragraphs — and falls back to text
                // when the markup cannot be parsed.
                if ($name === 'document_html' && $processor->setRichValue($raw, $value)) {
                    continue;
                }

                $processor->setValue($raw, $value);
            }

            foreach ($collections as $collection => $rows) {
                if ($rows === []) {
                    continue;
                }

                $anchor = $this->anchorFor($collection, $declared);
                if ($anchor === null) {
                    continue;
                }

                $mappedRows = [];
                foreach ($rows as $row) {
                    $mappedRow = [];

                    // Keyed by the token as written, filters included, because
                    // that is the string PhpWord looks for in the document.
                    foreach ($declared as $raw) {
                        [$name, $spec] = OutputTemplateSyntax::split($raw);
                        $column = substr($name, strlen($collection) + 1);

                        if (!str_starts_with($name, $collection . '.') || !isset($row[$column])) {
                            continue;
                        }

                        $mappedRow[$raw] = $this->filters->apply(
                            (string) $row[$column],
                            $spec,
                            $locale
                        );
                    }

                    // Every clone must carry the anchor, even when the row has
                    // nothing for it, or PhpWord leaves the token behind.
                    $mappedRow[$anchor] ??= '';
                    $mappedRows[] = $mappedRow;
                }

                $processor->cloneRowAndSetValues($anchor, $mappedRows);
            }

            $processor->saveAs($outputPath);
            $content = file_get_contents($outputPath);

            if ($content === false) {
                throw new RuntimeException('Unable to render DOCX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.docx');
        } finally {
            $this->files()->removeFile($inputPath, FileRemovalPurpose::TEMPORARY);
            $this->files()->removeFile($outputPath, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * Renders each block as many times as its data calls for.
     *
     * PhpWord already holds the primitive: cloning a block zero times deletes
     * it, markers included, which is exactly what a condition needs. So there
     * is one call here for both, and only the count differs.
     *
     * Each copy is handed its own values, keyed by the token as written, so an
     * `each` copy resolves against its own row.
     *
     * @param array<int,string> $declared
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    private function expandBlocks(
        RichTextTemplateProcessor $processor,
        array $declared,
        array $scalars,
        array $collections,
        string $locale,
    ): void {
        foreach ($declared as $raw) {
            if (!preg_match(OutputTemplateBlocks::OPEN, '${' . $raw . '}', $marker)) {
                continue;
            }

            [, $directive, $name] = $marker;
            $blockName = $directive . ':' . $name;
            $times = OutputTemplateBlocks::count($directive, $name, $scalars, $collections);

            $processor->cloneBlock(
                $blockName,
                $times,
                true,
                false,
                $directive === 'each'
                    ? $this->rowValues($declared, $name, $collections[$name] ?? [], $locale)
                    : null
            );
        }
    }

    /**
     * One set of replacements per copy, keyed by the tokens the block holds.
     *
     * @param array<int,string> $declared
     * @param array<int,array<string,string>> $rows
     * @return array<int,array<string,string>>
     */
    private function rowValues(array $declared, string $collection, array $rows, string $locale): array
    {
        $values = [];

        foreach ($rows as $row) {
            $copy = [];

            foreach ($declared as $raw) {
                [$name, $spec] = OutputTemplateSyntax::split($raw);
                $column = substr($name, strlen($collection) + 1);

                if (!str_starts_with($name, $collection . '.') || !isset($row[$column])) {
                    continue;
                }

                $copy[$raw] = $this->filters->apply((string) $row[$column], $spec, $locale);
            }

            $values[] = $copy;
        }

        return $values;
    }

    /**
     * The first cell of this collection the document really contains, which is
     * the only thing PhpWord can clone a row from.
     *
     * @param array<int,string> $declared
     */
    private function anchorFor(string $collection, array $declared): ?string
    {
        $prefix = $collection . '.';

        foreach ($declared as $name) {
            if (str_starts_with($name, $prefix) && preg_match(
                OutputTemplateSyntax::COLLECTION,
                '${' . $name . '}'
            )) {
                return $name;
            }
        }

        return null;
    }

    private function createTempPath(string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary DOCX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to prepare a temporary DOCX path.');
        }

        return $target;
    }
}
