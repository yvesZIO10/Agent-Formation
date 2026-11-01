<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Throwable;
use ZipArchive;

/**
 * Lists the fields an output template asks for, without filling it.
 *
 * The rule the whole feature rests on: each format is read the way its own
 * renderer reads it, so what is listed here is what would actually be filled.
 * A DOCX goes through PhpWord, which repairs the macros Word splits across
 * runs; the other three are matched with {@see OutputTemplateSyntax}, exactly
 * as their renderer does. Announcing a field a renderer cannot reach would be
 * worse than staying silent — the author would trust a promise nothing keeps.
 */
class OutputTemplateInventory
{
    /**
     * Repeating a region means rewriting the document's own structure, and
     * only these two can. A template of another format carrying a block is
     * refused rather than exported with the markers printed in it.
     */
    private const FORMATS_WITH_BLOCKS = ['docx', 'html'];

    /**
     * What this reader knows how to find. Bumped whenever that changes, so a
     * template read by an older version is read again rather than trusted.
     *
     * Version 1 knew fields and collections. Version 2 added the repeated and
     * conditional sections — and the refusals that go with them, which is the
     * part that matters: a template stored under version 1 was never checked
     * for them, and would otherwise keep that free pass forever. Version 3
     * added the room each value has, read from its `max` filter. Version 4 added
     * the sentence a slide value sits in (« ${marque} SOUHAITE ${ambition} »),
     * so whoever fills it writes words that read right there (t04, 28/09).
     */
    public const VERSION = 4;

    public function __construct(
        private OutputTemplateDiagnosis $diagnosis = new OutputTemplateDiagnosis(),
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    /**
     * @return array{fields: array<int,string>, collections: array<string,array<int,string>>}
     * @throws UnreadableOutputTemplateException
     */
    public function analyze(string $contents, string $format): array
    {
        $format = strtolower(trim($format));

        // The container is checked before anything is read from it. The
        // libraries below open whatever archive they are handed, so a file of
        // the wrong kind used to be stored as a template asking for nothing.
        if ($format !== 'html') {
            $problem = $this->diagnosis->check($contents, $format);

            if ($problem !== null) {
                throw $problem;
            }
        }

        $contexts = [];
        $names = match ($format) {
            'docx' => $this->readDocx($contents),
            'xlsx' => $this->readXlsx($contents),
            'html' => $this->readTokens($contents),
            'pptx' => $this->readPptx($contents, $contexts),
            default => throw new UnreadableOutputTemplateException(
                $format,
                UnreadableOutputTemplateReason::UNSUPPORTED_FORMAT
            ),
        };

        return $this->split($names, $format) + ['contexts' => $contexts];
    }

    /** An inventory for a template that could not be read. */
    public static function empty(): array
    {
        return [
            'version' => self::VERSION,
            'fields' => [],
            'blocks' => [],
            'collections' => [],
            'limits' => [],
            'contexts' => [],
        ];
    }

    /**
     * Splits a flat list of token names into single values and repeated rows.
     *
     * @param array<int,string> $names
     * @return array{fields: array<int,string>, collections: array<string,array<int,string>>}
     */
    private function split(array $names, string $format): array
    {
        $fields = [];
        $collections = [];
        $markers = [];
        $limits = [];

        // A name arrives here as the author wrote it — stray spaces, and the
        // filters that follow it. Both are stripped the same way the renderers
        // strip them, so the listing is the names, not the tokens.
        foreach ($names as $raw) {
            [$name, $filters] = OutputTemplateSyntax::split($raw);

            // The room a slot has, so whoever fills it can write to fit. The
            // tightest wins when the same value appears in several places.
            foreach (OutputTemplateFilters::parse($filters) as [$filter, $argument]) {
                if ($filter === 'max' && (int) $argument > 0) {
                    $limits[$name] = min($limits[$name] ?? PHP_INT_MAX, (int) $argument);
                }
            }

            if (preg_match(OutputTemplateBlocks::ANY, '${' . $name . '}')) {
                $markers[] = $name;
                continue;
            }

            if (!str_contains($name, '.')) {
                if (preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
                    $fields[$name] = true;
                }

                continue;
            }

            [$collection, $column] = explode('.', $name, 2);
            if (
                !preg_match('/^[a-zA-Z0-9_]+$/', $collection)
                || !preg_match('/^[a-zA-Z0-9_]+$/', $column)
            ) {
                continue;
            }

            $collections[$collection][$column] = true;
        }

        ksort($fields);
        ksort($collections);
        ksort($limits);

        $inspection = OutputTemplateBlocks::inspect($markers);
        if ($inspection['problem'] !== null) {
            throw new UnreadableOutputTemplateException($format, $inspection['problem']);
        }

        if ($inspection['blocks'] !== [] && !in_array($format, self::FORMATS_WITH_BLOCKS, true)) {
            throw new UnreadableOutputTemplateException(
                $format,
                UnreadableOutputTemplateReason::BLOCKS_NOT_SUPPORTED
            );
        }

        return [
            'version' => self::VERSION,
            'fields' => array_keys($fields),
            'blocks' => $inspection['blocks'],
            'collections' => array_map(
                static function (array $columns): array {
                    ksort($columns);

                    return array_keys($columns);
                },
                $collections
            ),
            'limits' => $limits,
        ];
    }

    /**
     * PhpWord is asked rather than the XML, because the DOCX renderer fills
     * through PhpWord: it repairs the macros Word splits across runs, and it
     * covers headers and footers as well as the body.
     *
     * @return array<int,string>
     */
    private function readDocx(string $contents): array
    {
        $path = $this->writeTemporaryFile($contents, 'docx');

        try {
            return (new TemplateProcessor($path))->getVariables();
        } catch (Throwable $error) {
            throw $this->explain($contents, 'docx', $error);
        } finally {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * @return array<int,string>
     */
    private function readXlsx(string $contents): array
    {
        $path = $this->writeTemporaryFile($contents, 'xlsx');

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
        } catch (Throwable $error) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);

            throw $this->explain($contents, 'xlsx', $error);
        }

        try {
            $names = [];

            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = $row->getCellIterator();
                    $cells->setIterateOnlyExistingCells(true);

                    foreach ($cells as $cell) {
                        $value = $cell->getValue();
                        if (is_scalar($value)) {
                            $names = [...$names, ...$this->readTokens((string) $value)];
                        }
                    }
                }
            }

            return $names;
        } finally {
            $spreadsheet->disconnectWorksheets();
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * The slide XML is matched raw, the way the PPTX renderer matches it. A
     * token PowerPoint split across two text fragments is invisible to both.
     *
     * @param array<string,string> $contexts filled with the sentence each value sits in
     * @return array<int,string>
     */
    private function readPptx(string $contents, array &$contexts = []): array
    {
        $path = $this->writeTemporaryFile($contents, 'pptx');
        $zip = new ZipArchive();

        try {
            if ($zip->open($path) !== true) {
                throw $this->explain($contents, 'pptx');
            }

            $names = [];

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if (!is_string($name) || !preg_match('#^ppt/(slides|notesSlides)/.+\.xml$#', $name)) {
                    continue;
                }

                $part = $zip->getFromIndex($index);
                if (is_string($part)) {
                    $names = [...$names, ...$this->readTokens($part)];
                    $contexts += $this->contexts($part);
                }
            }

            $zip->close();

            return $names;
        } catch (UnreadableOutputTemplateException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw $this->explain($contents, 'pptx', $error);
        } finally {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * A paragraph where a value sits among words of the layout, rewritten with
     * bare names: « Nom : ${persona_1_nom} ». A paragraph that is only the value
     * says nothing and is left out. The first place a value appears wins.
     *
     * @return array<string,string>
     */
    private function contexts(string $xml): array
    {
        $contexts = [];
        preg_match_all('#<a:p\b[^>]*>(.*?)</a:p>#s', $xml, $paragraphs);

        foreach ($paragraphs[1] as $paragraph) {
            preg_match_all('#<a:t(?:\s[^>]*)?>([^<]*)</a:t>#', $paragraph, $runs);
            $text = html_entity_decode(implode('', $runs[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = preg_replace(OutputTemplateSyntax::SCALAR, '${$1}', $text) ?? $text;

            if (
                !preg_match_all('/\$\{([a-zA-Z0-9_]+)\}/', $text, $tokens)
                || !preg_match('/\pL/u', preg_replace('/\$\{[a-zA-Z0-9_]+\}/', '', $text) ?? '')
            ) {
                continue;
            }

            foreach ($tokens[1] as $name) {
                $contexts[$name] ??= trim(mb_substr($text, 0, 240));
            }
        }

        return $contexts;
    }

    /**
     * @return array<int,string>
     */
    private function readTokens(string $text): array
    {
        $names = [];

        $names = [...$names, ...OutputTemplateBlocks::markers($text)];

        // Filters are kept, as PhpWord keeps them for a DOCX: split() reads
        // the room a value has from them.
        if (preg_match_all(OutputTemplateSyntax::COLLECTION, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $names[] = $match[1] . '.' . $match[2] . $match[3];
            }
        }

        if (preg_match_all(OutputTemplateSyntax::SCALAR, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $names[] = $match[1] . $match[2];
            }
        }

        return $names;
    }

    /**
     * A failed read is handed to the diagnosis, so the screen can name the
     * cause instead of repeating that the file is unreadable.
     */
    private function explain(
        string $contents,
        string $format,
        ?Throwable $previous = null,
    ): UnreadableOutputTemplateException {
        $explained = $this->diagnosis->diagnose($contents, $format);

        return new UnreadableOutputTemplateException(
            $explained->format,
            $explained->reason,
            $explained->detectedFormat,
            $previous,
        );
    }

    private function writeTemporaryFile(string $contents, string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-inventory-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);

            throw new RuntimeException('Unable to prepare a temporary path.');
        }

        if (file_put_contents($target, $contents) === false) {
            $this->files()->removeFile($target, FileRemovalPurpose::TEMPORARY);

            throw new RuntimeException('Unable to write a temporary file.');
        }

        return $target;
    }
}
