<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents;

use JsonException;
use RuntimeException;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class XlsxGenerator
{
    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function generate(string $title, string $content, ?array $sheets = null): string
    {
        $workbookSheets = $this->normalizeSheets($title, $content, $sheets);
        if ($workbookSheets === []) {
            throw new RuntimeException('Missing spreadsheet content.');
        }

        $overrides = [];
        $sheetXml = [];
        $sheetRels = [];
        $entries = [];

        foreach (array_values($workbookSheets) as $index => $sheet) {
            $number = $index + 1;
            $entries['xl/worksheets/sheet' . $number . '.xml'] = $this->worksheetXml($sheet['rows']);
            $overrides[] = '<Override PartName="/xl/worksheets/sheet' . $number . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetXml[] = '<sheet name="' . $this->xmlAttr($sheet['name']) . '" sheetId="' . $number . '" r:id="rId' . $number . '"/>';
            $sheetRels[] = '<Relationship Id="rId' . $number . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $number . '.xml"/>';
        }

        $entries += [
            '[Content_Types].xml' => $this->contentTypesXml($overrides),
            '_rels/.rels' => $this->rootRelationshipsXml(),
            'docProps/core.xml' => $this->corePropertiesXml($title !== '' ? $title : 'Generated XLSX'),
            'docProps/app.xml' => $this->appPropertiesXml(array_column($workbookSheets, 'name')),
            'xl/workbook.xml' => $this->workbookXml($sheetXml),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelationshipsXml($sheetRels),
            'xl/styles.xml' => $this->stylesXml(),
        ];

        return $this->zip($entries, 'xlsx_');
    }

    private function normalizeSheets(string $title, string $content, ?array $sheets): array
    {
        $fromParam = $this->fromToolSheets($sheets);
        if ($fromParam !== []) {
            return $fromParam;
        }

        $content = trim(str_replace(["\r\n", "\r"], "\n", $this->stripCodeFence($content)));
        if ($content === '') {
            return [];
        }

        $fromJson = $this->fromJson($title, $content);
        if ($fromJson !== []) {
            return $fromJson;
        }

        $rows = $this->parseDelimited($content);
        if ($rows === []) {
            $rows = array_map(
                fn(string $line): array => [trim($line)],
                array_values(array_filter(preg_split('/\n+/', $content) ?: [], fn(string $line): bool => trim($line) !== ''))
            );
        }

        // Une variable, pas un littéral : le paramètre est passé par référence
        // et « [] » faisait planter tout export de texte (audit C2-22).
        $used = [];
        return $rows === [] ? [] : [[
            'name' => $this->uniqueSheetName($title !== '' ? $title : 'Sheet 1', $used),
            'rows' => $rows,
        ]];
    }

    private function fromToolSheets(?array $sheets): array
    {
        if (!is_array($sheets) || $sheets === []) {
            return [];
        }

        $used = [];
        $normalized = [];
        foreach ($sheets as $index => $sheet) {
            if (!is_array($sheet) || !isset($sheet['rows']) || !is_array($sheet['rows'])) {
                continue;
            }

            $rows = [];
            foreach ($sheet['rows'] as $row) {
                $rows[] = is_array($row) ? array_values($row) : [$row];
            }

            if ($rows === []) {
                continue;
            }

            $name = is_string($sheet['name'] ?? null) ? $sheet['name'] : 'Sheet ' . ($index + 1);
            $normalized[] = [
                'name' => $this->uniqueSheetName($name, $used),
                'rows' => $rows,
            ];
        }

        return $normalized;
    }

    private function fromJson(string $title, string $content): array
    {
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        if ($this->isList($decoded)) {
            $rows = $this->rowsFromValue($decoded);
            $used = [];
            return $rows === [] ? [] : [[
                'name' => $this->uniqueSheetName($title !== '' ? $title : 'Sheet 1', $used),
                'rows' => $rows,
            ]];
        }

        $used = [];
        $normalized = [];
        foreach ($decoded as $name => $value) {
            if (!is_array($value)) {
                continue;
            }

            $rows = $this->rowsFromValue($value);
            if ($rows === []) {
                continue;
            }

            $normalized[] = [
                'name' => $this->uniqueSheetName(is_string($name) ? $name : 'Sheet ' . (count($normalized) + 1), $used),
                'rows' => $rows,
            ];
        }

        return $normalized;
    }

    private function rowsFromValue(array $value): array
    {
        if ($value === []) {
            return [];
        }

        if ($this->isList($value)) {
            $first = $value[0] ?? null;
            if (is_array($first) && !$this->isList($first)) {
                $headers = [];
                foreach ($value as $record) {
                    if (!is_array($record)) {
                        continue;
                    }
                    foreach (array_keys($record) as $key) {
                        $headers[(string) $key] = true;
                    }
                }
                $headerRow = array_keys($headers);
                $rows = [$headerRow];
                foreach ($value as $record) {
                    if (!is_array($record)) {
                        continue;
                    }
                    $row = [];
                    foreach ($headerRow as $header) {
                        $row[] = $record[$header] ?? null;
                    }
                    $rows[] = $row;
                }
                return $rows;
            }

            return array_map(fn(mixed $row): array => is_array($row) ? array_values($row) : [$row], $value);
        }

        return [array_keys($value), array_values($value)];
    }

    private function parseDelimited(string $content): array
    {
        $lines = array_values(array_filter(preg_split('/\n/', $content) ?: [], fn(string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            return [];
        }

        $delimiter = null;
        foreach ([",", "\t", ";", "|"] as $candidate) {
            if (substr_count($lines[0], $candidate) > 0) {
                $delimiter = $candidate;
                break;
            }
        }

        if ($delimiter === null) {
            return [];
        }

        return array_map(fn(string $line): array => str_getcsv($line, $delimiter), $lines);
    }

    private function contentTypesXml(array $overrides): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . implode('', $overrides)
            . '</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function corePropertiesXml(string $title): string
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $this->xml($title) . '</dc:title>'
            . '<dc:creator>Avatawork</dc:creator>'
            . '<cp:lastModifiedBy>Avatawork</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $timestamp . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $timestamp . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function appPropertiesXml(array $sheetNames): string
    {
        $items = implode('', array_map(fn(string $name): string => '<vt:lpstr>' . $this->xml($name) . '</vt:lpstr>', $sheetNames));
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Microsoft Excel</Application>'
            . '<HeadingPairs><vt:vector size="2" baseType="variant"><vt:variant><vt:lpstr>Worksheets</vt:lpstr></vt:variant><vt:variant><vt:i4>' . max(count($sheetNames), 1) . '</vt:i4></vt:variant></vt:vector></HeadingPairs>'
            . '<TitlesOfParts><vt:vector size="' . max(count($sheetNames), 1) . '" baseType="lpstr">' . $items . '</vt:vector></TitlesOfParts>'
            . '</Properties>';
    }

    private function workbookXml(array $sheets): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="240" yWindow="15" windowWidth="16095" windowHeight="9660"/></bookViews>'
            . '<sheets>' . implode('', $sheets) . '</sheets>'
            . '</workbook>';
    }

    private function workbookRelationshipsXml(array $sheetRels): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . implode('', $sheetRels)
            . '<Relationship Id="rId' . (count($sheetRels) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>
  <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F2937"/><bgColor indexed="64"/></patternFill></fill></fills>
  <borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/></cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
    }

    private function worksheetXml(array $rows): string
    {
        $rowXml = [];
        $widths = [];
        $maxCols = 0;

        foreach ($rows as $rowIndex => $row) {
            $cells = [];
            $maxCols = max($maxCols, count($row));
            foreach (array_values($row) as $colIndex => $value) {
                $cells[] = $this->cellXml($rowIndex + 1, $colIndex + 1, $value, $rowIndex === 0 ? 1 : 0);
                $widths[$colIndex] = max($widths[$colIndex] ?? 10, min($this->length($value) + 2, 40));
            }
            $rowXml[] = '<row r="' . ($rowIndex + 1) . '">' . implode('', $cells) . '</row>';
        }

        $dimension = $maxCols > 0 ? 'A1:' . $this->column($maxCols) . count($rows) : 'A1';
        $cols = '';
        if ($widths !== []) {
            $defs = [];
            foreach ($widths as $index => $width) {
                $defs[] = '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
            }
            $cols = '<cols>' . implode('', $defs) . '</cols>';
        }

        $filter = count($rows) > 1 && $maxCols > 0 ? '<autoFilter ref="' . $dimension . '"/>' : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="' . $dimension . '"/><sheetViews><sheetView workbookViewId="0"/></sheetViews><sheetFormatPr defaultRowHeight="15"/>'
            . $cols . '<sheetData>' . implode('', $rowXml) . '</sheetData>' . $filter
            . '</worksheet>';
    }

    private function cellXml(int $row, int $column, mixed $value, int $style): string
    {
        $ref = $this->column($column) . $row;
        if ($value === null || $value === '') {
            return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t/></is></c>';
        }
        if (is_bool($value)) {
            return '<c r="' . $ref . '" s="' . $style . '" t="b"><v>' . ($value ? '1' : '0') . '</v></c>';
        }
        if (is_int($value) || is_float($value)) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }
        $text = (string) $value;
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $text) === 1 && !preg_match('/^0\d+/', $text)) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $text . '</v></c>';
        }
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $this->xml($text) . '</t></is></c>';
    }

    private function zip(array $entries, string $prefix): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZipArchive extension is required to generate XLSX files.');
        }

        $path = $this->files()->temporaryFile($prefix);
        if ($path === false) {
            throw new RuntimeException('Unable to prepare the XLSX archive.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to open the XLSX archive for writing.');
        }

        $isOpen = true;
        try {
            foreach ($entries as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();
            $isOpen = false;
            $binary = file_get_contents($path);
            if ($binary === false) {
                throw new RuntimeException('Unable to finalize the generated XLSX file.');
            }
            return $binary;
        } finally {
            if ($isOpen) {
                @$zip->close();
            }
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function stripCodeFence(string $content): string
    {
        $content = trim($content);
        if (preg_match('/\A```(?:[a-z0-9_+-]+)?\s*\R([\s\S]*?)\R```\s*\z/i', $content, $m) === 1) {
            return trim($m[1]);
        }
        return $content;
    }

    private function uniqueSheetName(string $name, array &$used): string
    {
        $name = trim(preg_replace('/[\\\\\\/\\?\\*\\[\\]:]+/', ' ', $name) ?? 'Sheet');
        $name = $name !== '' ? $name : 'Sheet';
        $base = function_exists('mb_substr') ? mb_substr($name, 0, 31) : substr($name, 0, 31);
        $candidate = $base;
        $i = 2;
        while (in_array($candidate, $used, true)) {
            $suffix = ' ' . $i;
            $limit = 31 - strlen($suffix);
            $candidateBase = function_exists('mb_substr') ? mb_substr($base, 0, $limit) : substr($base, 0, $limit);
            $candidate = rtrim($candidateBase) . $suffix;
            $i++;
        }
        $used[] = $candidate;
        return $candidate;
    }

    private function column(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = intdiv($index, 26);
        }
        return $name;
    }

    private function length(mixed $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen((string) $value) : strlen((string) $value);
    }

    private function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function xmlAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
