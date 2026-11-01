<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\ReferenceHelper;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class XlsxOutputTemplateRenderer implements OutputTemplateRendererInterface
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
        $inputPath = $this->createTempPath('xlsx');
        $outputPath = $this->createTempPath('xlsx');

        try {
            if (file_put_contents($inputPath, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare XLSX output template.');
            }

            $spreadsheet = IOFactory::load($inputPath);
            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                $this->renderSheet($sheet, $scalars, $collections, $locale);
            }

            $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
            $writer->save($outputPath);

            $content = file_get_contents($outputPath);
            if ($content === false) {
                throw new RuntimeException('Unable to render XLSX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.xlsx');
        } finally {
            $this->files()->removeFile($inputPath, FileRemovalPurpose::TEMPORARY);
            $this->files()->removeFile($outputPath, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    private function renderSheet(
        Worksheet $sheet,
        array $scalars,
        array $collections,
        string $locale,
    ): void
    {
        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($row = 1; $row <= $sheet->getHighestRow(); $row++) {
            $collectionName = $this->detectCollectionRow($sheet, $row, $highestColumnIndex);

            if (!$collectionName || !array_key_exists($collectionName, $collections)) {
                $this->replaceScalarTokensInRow($sheet, $row, $highestColumnIndex, $scalars, $locale);
                continue;
            }

            $templateValues = $this->captureRowValues($sheet, $row, $highestColumnIndex);
            $collectionRows = $collections[$collectionName];

            if (count($collectionRows) > 1) {
                $sheet->insertNewRowBefore($row + 1, count($collectionRows) - 1);
            }

            $iterations = max(count($collectionRows), 1);
            for ($offset = 0; $offset < $iterations; $offset++) {
                $targetRow = $row + $offset;
                $rowData = $collectionRows[$offset] ?? [];

                if ($offset > 0) {
                    $this->copyRowFormatting($sheet, $row, $targetRow, $highestColumnIndex);
                }

                foreach ($templateValues as $columnIndex => $value) {
                    $coordinate = Coordinate::stringFromColumnIndex($columnIndex) . $targetRow;
                    $filled = $this->replaceCollectionTokens(
                        $this->replaceScalarTokens($value, $scalars, $locale),
                        $collectionName,
                        $rowData,
                        $locale
                    );
                    $this->write(
                        $sheet->getCell($coordinate),
                        $value,
                        $filled === $value ? $this->shiftFormula($value, $sheet, $row, $offset) : $filled
                    );
                }
            }

            $row += $iterations - 1;
        }
    }

    /**
     * @return array<int,string>
     */
    private function captureRowValues(Worksheet $sheet, int $row, int $highestColumnIndex): array
    {
        $values = [];
        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);
            $value = $cell->getValue();
            $values[$column] = is_scalar($value) || $value === null
                ? (string) $value
                : '';
        }

        return $values;
    }

    private function detectCollectionRow(Worksheet $sheet, int $row, int $highestColumnIndex): ?string
    {
        $collections = [];

        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);
            $value = $cell->getValue();
            if (!is_scalar($value) || $value === null) {
                continue;
            }

            if (preg_match_all(OutputTemplateSyntax::COLLECTION, (string) $value, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $collections[$match[1]] = true;
                }
            }
        }

        if (count($collections) !== 1) {
            return null;
        }

        return array_key_first($collections);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokensInRow(
        Worksheet $sheet,
        int $row,
        int $highestColumnIndex,
        array $scalars,
        string $locale,
    ): void
    {
        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $coordinate = Coordinate::stringFromColumnIndex($column) . $row;
            $cell = $sheet->getCell($coordinate);
            $value = $cell->getValue();

            if (!is_scalar($value) || $value === null) {
                continue;
            }

            $this->write($cell, (string) $value, $this->replaceScalarTokens((string) $value, $scalars, $locale));
        }
    }

    /**
     * Une cellule qui a reçu des données ne devient jamais une formule : un
     * texte commençant par « = » (=HYPERLINK…) aurait été évalué par le
     * tableur du destinataire (audit C2-22). Les nombres restent des nombres ;
     * une cellule sans jeton garde ce que l'auteur du modèle a écrit, formules
     * comprises.
     */
    private function write(Cell $cell, string $template, string $rendered): void
    {
        if ($rendered === $template || !str_contains($template, '${')) {
            $cell->setValue($rendered);
            return;
        }

        if (is_numeric($rendered) && !preg_match('/^\s|\s$|^0\d/', $rendered)) {
            $cell->setValueExplicit($rendered, DataType::TYPE_NUMERIC);
            return;
        }

        $cell->setValueExplicit($rendered, DataType::TYPE_STRING);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokens(string $value, array $scalars, string $locale): string
    {
        return preg_replace_callback(
            OutputTemplateSyntax::SCALAR,
            fn(array $matches): string => $this->filters->apply(
                $scalars[$matches[1]] ?? '',
                $matches[2] ?? '',
                $locale
            ),
            $value
        ) ?? $value;
    }

    /**
     * @param array<string,string> $row
     */
    private function replaceCollectionTokens(
        string $value,
        string $collectionName,
        array $row,
        string $locale,
    ): string {
        return preg_replace_callback(
            OutputTemplateSyntax::columnsOf($collectionName),
            fn(array $matches): string => $this->filters->apply(
                $row[$matches[1]] ?? '',
                $matches[2] ?? '',
                $locale
            ),
            $value
        ) ?? $value;
    }

    /**
     * Moves a copied formula down with its row.
     *
     * The template row is captured before the clones are written, so a
     * `=B5*C5` used to land verbatim on every line below it and every invoice
     * line showed the first line's total. Relative references follow the row;
     * absolute ones, written `$5`, stay where the author pinned them.
     */
    private function shiftFormula(
        string $value,
        Worksheet $sheet,
        int $sourceRow,
        int $offset,
    ): string {
        if ($offset === 0 || !str_starts_with($value, '=')) {
            return $value;
        }

        return ReferenceHelper::getInstance()->updateFormulaReferences(
            $value,
            'A' . $sourceRow,
            0,
            $offset,
            $sheet->getTitle()
        );
    }

    private function copyRowFormatting(Worksheet $sheet, int $sourceRow, int $targetRow, int $highestColumnIndex): void
    {
        $sheet->getRowDimension($targetRow)->setRowHeight(
            $sheet->getRowDimension($sourceRow)->getRowHeight()
        );

        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $sourceCoordinate = Coordinate::stringFromColumnIndex($column) . $sourceRow;
            $targetCoordinate = Coordinate::stringFromColumnIndex($column) . $targetRow;

            $sheet->duplicateStyle(
                $sheet->getStyle($sourceCoordinate),
                $targetCoordinate
            );
        }
    }

    private function createTempPath(string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary XLSX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to prepare a temporary XLSX path.');
        }

        return $target;
    }
}
