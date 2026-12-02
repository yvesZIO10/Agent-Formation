<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Pdf;

/**
 * A PDF without a library: light Markdown, the fonts every reader has, and
 * JPEG images (lot 5, D: the written guide). A line `![](image:N)` draws the
 * Nth image across the page; the logo, when there is one, sits above the title.
 */
final class SimplePdfGenerator
{
    private const IMAGE_MAX_HEIGHT = 380.0;
    private const LOGO_HEIGHT = 40.0;

    /** @var list<array{data:string,px:int,py:int,channels:int}> */
    private array $images = [];

    private const PAGE_WIDTH = 595.28;
    private const PAGE_HEIGHT = 841.89;
    private const MARGIN_LEFT = 56.0;
    private const MARGIN_RIGHT = 56.0;
    private const MARGIN_TOP = 64.0;
    private const MARGIN_BOTTOM = 56.0;

    /**
     * @param list<string> $images JPEG
     * @param ?string $logo JPEG
     */
    public function generate(string $title, string $content, array $images = [], ?string $logo = null): string
    {
        $title = PdfText::cleanPlain($title);
        $title = $title !== '' ? $title : 'Document';
        $this->images = [];
        $indexes = array_map(fn(string $jpeg): ?int => $this->addImage($jpeg), $images);
        $blocks = $this->buildBlocks($title, $content);
        // The images, where their line names them; the logo first.
        $width = self::PAGE_WIDTH - self::MARGIN_LEFT - self::MARGIN_RIGHT;
        $placed = [];
        $logoIndex = $logo === null ? null : $this->addImage($logo);
        if ($logoIndex !== null) {
            $placed[] = $this->imageBlock($logoIndex, $width, self::LOGO_HEIGHT);
        }
        foreach ($blocks as $block) {
            if (isset($block['image'])) {
                $index = $indexes[$block['image']] ?? null;
                if ($index !== null) {
                    $placed[] = $this->imageBlock($index, $width, self::IMAGE_MAX_HEIGHT);
                }
                continue;
            }
            $placed[] = $block;
        }
        $blocks = $placed;
        $pages = $this->paginate($blocks);

        return $this->buildDocument($title, $pages);
    }

    private function buildBlocks(string $title, string $content): array
    {
        $blocks = [[
            'text' => $this->normalizeInlineMarkdown($title),
            'font' => 'F2',
            'size' => 20,
            'indent' => 0.0,
            'spacing_before' => 0.0,
            'spacing_after' => 10.0,
        ]];

        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));
        if ($content === '') {
            return $blocks;
        }

        $lines = explode("\n", $content);
        $isCodeBlock = false;

        foreach ($lines as $line) {
            $line = rtrim($line);

            if (preg_match('/^\s*```/', $line) === 1) {
                $isCodeBlock = !$isCodeBlock;
                $blocks[] = ['type' => 'spacer', 'height' => 6.0];
                continue;
            }

            if ($line === '') {
                $blocks[] = ['type' => 'spacer', 'height' => 8.0];
                continue;
            }

            if (!$isCodeBlock && preg_match('/^!\[\]\(image:(\d+)\)$/', trim($line), $matches) === 1) {
                $blocks[] = ['image' => (int) $matches[1]];
                continue;
            }

            if ($isCodeBlock) {
                $blocks[] = [
                    'text' => $line,
                    'font' => 'F3',
                    'size' => 10,
                    'indent' => 14.0,
                    'spacing_before' => 0.0,
                    'spacing_after' => 2.0,
                ];
                continue;
            }

            if (preg_match('/^\s*(#{1,3})\s+(.*)$/', $line, $matches) === 1) {
                $level = strlen($matches[1]);
                $blocks[] = [
                    'text' => $this->normalizeInlineMarkdown($matches[2]),
                    'font' => 'F2',
                    'size' => match ($level) {
                        1 => 16,
                        2 => 14,
                        default => 12,
                    },
                    'indent' => 0.0,
                    'spacing_before' => $level === 1 ? 8.0 : 4.0,
                    'spacing_after' => 4.0,
                ];
                continue;
            }

            if (preg_match('/^\s*[-*+]\s+(.*)$/', $line, $matches) === 1) {
                $blocks[] = [
                    'text' => '- ' . $this->normalizeInlineMarkdown($matches[1]),
                    'font' => 'F1',
                    'size' => 11,
                    'indent' => 10.0,
                    'spacing_before' => 0.0,
                    'spacing_after' => 2.0,
                ];
                continue;
            }

            if (preg_match('/^\s*(\d+[.)])\s+(.*)$/', $line, $matches) === 1) {
                $blocks[] = [
                    'text' => $matches[1] . ' ' . $this->normalizeInlineMarkdown($matches[2]),
                    'font' => 'F1',
                    'size' => 11,
                    'indent' => 10.0,
                    'spacing_before' => 0.0,
                    'spacing_after' => 2.0,
                ];
                continue;
            }

            if (preg_match('/^\s*>\s?(.*)$/', $line, $matches) === 1) {
                $blocks[] = [
                    'text' => 'Quote: ' . $this->normalizeInlineMarkdown($matches[1]),
                    'font' => 'F1',
                    'size' => 11,
                    'indent' => 10.0,
                    'spacing_before' => 2.0,
                    'spacing_after' => 2.0,
                ];
                continue;
            }

            $blocks[] = [
                'text' => $this->normalizeInlineMarkdown($line),
                'font' => 'F1',
                'size' => 11,
                'indent' => 0.0,
                'spacing_before' => 0.0,
                'spacing_after' => 4.0,
            ];
        }

        return $blocks;
    }

    private function paginate(array $blocks): array
    {
        $pages = [[]];
        $pageIndex = 0;
        $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'image') {
                if ($cursorY - $block['height'] < self::MARGIN_BOTTOM) {
                    $pages[++$pageIndex] = [];
                    $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;
                }
                $cursorY -= $block['height'];
                $pages[$pageIndex][] = ['image' => $block['index'], 'x' => self::MARGIN_LEFT, 'y' => $cursorY, 'w' => $block['width'], 'h' => $block['height']];
                $cursorY -= 12.0;
                continue;
            }

            if (($block['type'] ?? null) === 'spacer') {
                $height = (float) $block['height'];
                if ($cursorY - $height < self::MARGIN_BOTTOM) {
                    $pages[++$pageIndex] = [];
                    $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;
                }

                $cursorY -= $height;
                continue;
            }

            $font = $block['font'];
            $size = (int) $block['size'];
            $indent = (float) $block['indent'];
            $spacingBefore = (float) $block['spacing_before'];
            $spacingAfter = (float) $block['spacing_after'];
            $lineHeight = $size + 4.0;

            $maxWidth = self::PAGE_WIDTH - self::MARGIN_LEFT - self::MARGIN_RIGHT - $indent;
            $lines = $this->wrapText($block['text'], $size, $font, $maxWidth);

            if ($cursorY - $spacingBefore < self::MARGIN_BOTTOM) {
                $pages[++$pageIndex] = [];
                $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;
            }

            $cursorY -= $spacingBefore;

            foreach ($lines as $line) {
                if ($cursorY - $lineHeight < self::MARGIN_BOTTOM) {
                    $pages[++$pageIndex] = [];
                    $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;
                }

                $pages[$pageIndex][] = [
                    'x' => self::MARGIN_LEFT + $indent,
                    'y' => $cursorY,
                    'font' => $font,
                    'size' => $size,
                    'text' => $line,
                ];

                $cursorY -= $lineHeight;
            }

            if ($cursorY - $spacingAfter < self::MARGIN_BOTTOM) {
                $pages[++$pageIndex] = [];
                $cursorY = self::PAGE_HEIGHT - self::MARGIN_TOP;
            } else {
                $cursorY -= $spacingAfter;
            }
        }

        return array_values(array_filter(
            $pages,
            static fn(array $page): bool => $page !== []
        )) ?: [[]];
    }

    private function wrapText(string $text, int $fontSize, string $font, float $maxWidth): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }

        $averageWidth = match ($font) {
            'F3' => 0.60,
            'F2' => 0.57,
            default => 0.53,
        };

        $maxChars = max(12, (int) floor($maxWidth / ($fontSize * $averageWidth)));
        $words = preg_split('/\s+/', $text) ?: [];

        $lines = [];
        $currentLine = '';

        foreach ($words as $word) {
            $candidate = $currentLine === '' ? $word : $currentLine . ' ' . $word;

            if ($this->stringLength($candidate) <= $maxChars) {
                $currentLine = $candidate;
                continue;
            }

            if ($currentLine !== '') {
                $lines[] = $currentLine;
                $currentLine = '';
            }

            while ($this->stringLength($word) > $maxChars) {
                $lines[] = $this->stringSlice($word, 0, $maxChars);
                $word = $this->stringSlice($word, $maxChars);
            }

            $currentLine = $word;
        }

        if ($currentLine !== '') {
            $lines[] = $currentLine;
        }

        return $lines ?: [''];
    }

    private function buildDocument(string $title, array $pages): string
    {
        $objects = [];
        $pageIds = [];
        $fontRegularId = 3;
        $fontBoldId = 4;
        $fontMonoId = 5;
        $nextId = 6;

        $imageIds = [];
        foreach ($this->images as $i => $image) {
            $imageIds[$i] = $nextId++;
            $objects[$imageIds[$i]] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $image['px'],
                $image['py'],
                match ($image['channels']) {
                    1 => 'DeviceGray',
                    4 => 'DeviceCMYK',
                    default => 'DeviceRGB',
                },
                strlen($image['data']),
                $image['data'],
            );
        }

        foreach ($pages as $page) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageIds[] = $pageId;

            $stream = [];
            $used = [];
            foreach ($page as $line) {
                if (isset($line['image'])) {
                    $used[$line['image']] = true;
                    $stream[] = sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q', $line['w'], $line['h'], $line['x'], $line['y'], $line['image']);
                    continue;
                }
                $stream[] = sprintf(
                    "BT /%s %d Tf %.2F %.2F Td (%s) Tj ET",
                    $line['font'],
                    $line['size'],
                    $line['x'],
                    $line['y'],
                    $this->escapePdfString($line['text'])
                );
            }

            $streamData = implode("\n", $stream);

            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($streamData),
                $streamData
            );

            $xobjects = implode(' ', array_map(static fn(int $i): string => "/Im{$i} {$imageIds[$i]} 0 R", array_keys($used)));
            $objects[$pageId] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R /F3 %d 0 R >>%s >> /Contents %d 0 R >>",
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $fontRegularId,
                $fontBoldId,
                $fontMonoId,
                $xobjects === '' ? '' : " /XObject << {$xobjects} >>",
                $contentId
            );
        }

        $pagesRef = implode(' ', array_map(
            static fn(int $id): string => $id . ' 0 R',
            $pageIds
        ));

        $infoId = $nextId;

        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[2] = sprintf(
            "<< /Type /Pages /Kids [%s] /Count %d >>",
            $pagesRef,
            count($pageIds)
        );
        $objects[$fontRegularId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[$fontBoldId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        $objects[$fontMonoId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>";
        $objects[$infoId] = sprintf(
            "<< /Title (%s) /Producer (%s) >>",
            $this->escapePdfString($title),
            $this->escapePdfString('DemoBox')
        );

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $objectCount = max(array_keys($objects)) + 1;

        $pdf .= "xref\n";
        $pdf .= "0 " . $objectCount . "\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id < $objectCount; $id++) {
            $offset = $offsets[$id] ?? 0;
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n";
        $pdf .= sprintf(
            "<< /Size %d /Root 1 0 R /Info %d 0 R >>\n",
            $objectCount,
            $infoId
        );
        $pdf .= "startxref\n";
        $pdf .= $xrefOffset . "\n";
        $pdf .= "%%EOF";

        return $pdf;
    }

    /** A JPEG the PDF can carry as it is; null for anything else, which is left out. */
    private function addImage(string $jpeg): ?int
    {
        $size = @getimagesizefromstring($jpeg);
        if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $this->images[] = ['data' => $jpeg, 'px' => $size[0], 'py' => $size[1], 'channels' => (int) ($size['channels'] ?? 3)];

        return count($this->images) - 1;
    }

    /** @return array{type:string,index:int,width:float,height:float} The image as large as it fits. */
    private function imageBlock(int $index, float $maxWidth, float $maxHeight): array
    {
        $image = $this->images[$index];
        $scale = min($maxWidth / $image['px'], $maxHeight / $image['py']);

        return ['type' => 'image', 'index' => $index, 'width' => $image['px'] * $scale, 'height' => $image['py'] * $scale];
    }

    private function normalizeInlineMarkdown(string $text): string
    {
        $text = PdfText::cleanPlain($text);
        $replacements = [
            '/`([^`]+)`/' => '$1',
            '/\*\*([^*]+)\*\*/' => '$1',
            '/__([^_]+)__/' => '$1',
            '/\*([^*]+)\*/' => '$1',
            '/_([^_]+)_/' => '$1',
            '/~~([^~]+)~~/' => '$1',
            '/!\[([^\]]*)\]\(([^)]+)\)/' => '$1 ($2)',
            '/\[([^\]]+)\]\(([^)]+)\)/' => '$1 ($2)',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return trim($text);
    }

    private function escapePdfString(string $text): string
    {
        if (function_exists('iconv')) {
            $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($encoded !== false) {
                $text = $encoded;
            }
        }

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';

        return str_replace(
            ['\\', '(', ')'],
            ['\\\\', '\\(', '\\)'],
            $text
        );
    }

    private function stringLength(string $value): int
    {
        return function_exists('mb_strlen')
            ? mb_strlen($value)
            : strlen($value);
    }

    private function stringSlice(string $value, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return $length === null
                ? mb_substr($value, $start)
                : mb_substr($value, $start, $length);
        }

        return $length === null
            ? substr($value, $start)
            : substr($value, $start, $length);
    }
}
