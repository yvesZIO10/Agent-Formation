<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Pdf;

/**
 * The written guide of a tutorial as a PDF a company can hand out (retours
 * d'essai du 10/11), made for a hundred steps and more:
 * - a cover: the logo, the title, the number of steps, the company, the date;
 * - a table of contents, each step with its page;
 * - on every page, the title and the company above, the page number below;
 * - each step kept in one piece with its capture: a step that does not fit
 *   what is left of the page starts the next one.
 *
 * No library: the fonts every reader has, and the JPEG captures as they are.
 */
final class GuidePdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const LEFT = 56.0;
    private const RIGHT = 56.0;
    private const TOP = 84.0;
    private const BOTTOM = 64.0;
    private const IMAGE_MAX_HEIGHT = 240.0; // two steps and their captures a page
    private const TOC_LINES = 30;

    // DemoBox Claude-editorial light palette: terracotta accent (#FA5D19), neutral ink (#111113), muted slate, hairline.
    private const ACCENT = [0.980, 0.365, 0.098];
    private const INK = [0.067, 0.067, 0.075];
    private const GREY = [0.322, 0.322, 0.357];
    private const LINE = [0.894, 0.894, 0.906];

    /** @var list<array{data:string,px:int,py:int,channels:int}> */
    private array $images = [];

    /**
     * @param list<array{title:string,comment:string,image:?string}> $steps The images are JPEG.
     */
    public function render(
        string $title,
        string $company,
        string $introduction,
        array $steps,
        string $conclusion,
        ?string $logo,
        string $date,
    ): string {
        $this->images = [];
        $title = PdfText::cleanPlain($title);
        $title = $title !== '' ? $title : 'Guide';
        $company = PdfText::cleanPlain($company);
        $introduction = PdfText::decodeEntities($introduction);
        $conclusion = PdfText::decodeEntities($conclusion);
        $steps = array_map(static fn(array $s): array => [
            'title' => PdfText::cleanPlain((string) ($s['title'] ?? '')),
            'comment' => PdfText::decodeEntities((string) ($s['comment'] ?? '')),
            'image' => $s['image'] ?? null,
        ], $steps);
        $logoIndex = $logo === null ? null : $this->addImage($logo);
        $width = self::W - self::LEFT - self::RIGHT;

        // The steps first, to know their pages; the table of contents comes before them.
        $tocPages = count($steps) > 1 ? (int) ceil(count($steps) / self::TOC_LINES) : 0;
        $first = 2 + $tocPages;
        $content = [[]];
        $y = self::H - self::TOP;
        $newPage = function () use (&$content, &$y): void {
            $content[] = [];
            $y = self::H - self::TOP;
        };
        // By reference: an arrow function would keep the height of the page it was made on.
        $room = function (float $height) use (&$y): bool {
            return $y - $height >= self::BOTTOM;
        };
        $paragraph = function (string $text, string $font, int $size, array $color, float $after) use (&$content, &$y, $width, $room, $newPage): void {
            foreach ($this->wrap($text, $size, $font, $width) as $line) {
                if (!$room($size + 5.0)) {
                    $newPage();
                }
                $content[array_key_last($content)][] = ['text', self::LEFT, $y - $size, $font, $size, $color, $line];
                $y -= $size + 5.0;
            }
            $y -= $after;
        };

        if (trim($introduction) !== '') {
            $paragraph('Introduction', 'F2', 15, self::INK, 6.0);
            $paragraph($introduction, 'F1', 11, self::GREY, 18.0);
        }
        $pageOf = [];
        foreach ($steps as $i => $step) {
            $number = $i + 1;
            $titleLines = $this->wrap($step['title'], 14, 'F2', $width);
            $commentLines = trim($step['comment']) === '' ? [] : $this->wrap($step['comment'], 11, 'F1', $width);
            $image = $step['image'] === null ? null : $this->addImage($step['image']);
            [$iw, $ih] = $image === null ? [0.0, 0.0] : $this->fit($image, $width, self::IMAGE_MAX_HEIGHT);
            $height = 16.0 + count($titleLines) * 19.0 + count($commentLines) * 16.0 + ($image === null ? 0.0 : $ih + 14.0) + 26.0;
            // A step and its capture stay together, unless the step alone is taller than a page.
            if (!$room($height) && $y < self::H - self::TOP) {
                $newPage();
            }
            $pageOf[$number] = $first + count($content) - 1;
            $page = array_key_last($content);
            $content[$page][] = ['text', self::LEFT, $y - 9, 'F2', 9, self::ACCENT, "ÉTAPE {$number}"];
            $y -= 16.0;
            foreach ($titleLines as $line) {
                $content[$page][] = ['text', self::LEFT, $y - 14, 'F2', 14, self::INK, $line];
                $y -= 19.0;
            }
            foreach ($commentLines as $line) {
                if (!$room(16.0)) {
                    $newPage();
                    $page = array_key_last($content);
                }
                $content[$page][] = ['text', self::LEFT, $y - 11, 'F1', 11, self::GREY, $line];
                $y -= 16.0;
            }
            if ($image !== null) {
                if (!$room($ih + 14.0)) {
                    $newPage();
                    $page = array_key_last($content);
                }
                $y -= 6.0;
                $x = self::LEFT + ($width - $iw) / 2;
                $content[$page][] = ['frame', $x - 0.5, $y - $ih - 0.5, $iw + 1.0, $ih + 1.0];
                $content[$page][] = ['image', $x, $y - $ih, $iw, $ih, $image];
                $y -= $ih + 8.0;
            }
            $y -= 12.0;
            if ($number < count($steps) && $room(14.0)) {
                $content[$page][] = ['rule', self::LEFT, $y + 6.0, $width];
            }
        }
        if (trim($conclusion) !== '') {
            $y -= 6.0;
            $paragraph('Pour conclure', 'F2', 15, self::INK, 6.0);
            $paragraph($conclusion, 'F1', 11, self::GREY, 0.0);
        }

        $pages = [$this->cover($title, $company, count($steps), $date, $logoIndex, $width)];
        for ($t = 0; $t < $tocPages; $t++) {
            $pages[] = $this->contents($steps, $pageOf, $t, $width);
        }
        array_push($pages, ...$content);
        $total = count($pages);
        foreach ($pages as $n => &$page) {
            if ($n > 0) {
                $page = array_merge($page, $this->frame($title, $company, $n + 1, $total, $width));
            }
        }
        unset($page);

        return $this->document($title, $pages);
    }

    /** @return list<array<int,mixed>> */
    private function cover(string $title, string $company, int $steps, string $date, ?int $logo, float $width): array
    {
        $items = [['band', 0.0, self::H - 10.0, self::W, 10.0]];
        $y = self::H - 120.0;
        if ($logo !== null) {
            [$lw, $lh] = $this->fit($logo, 200.0, 56.0);
            $items[] = ['image', self::LEFT, $y - $lh, $lw, $lh, $logo];
        }
        $y = self::H * 0.58;
        $items[] = ['text', self::LEFT, $y, 'F2', 11, self::ACCENT, 'GUIDE PAS À PAS'];
        $y -= 22.0;
        foreach ($this->wrap($title, 28, 'F2', $width) as $line) {
            $y -= 30.0;
            $items[] = ['text', self::LEFT, $y, 'F2', 28, self::INK, $line];
            $y -= 6.0;
        }
        $y -= 14.0;
        $items[] = ['text', self::LEFT, $y, 'F1', 13, self::GREY, $steps . ($steps > 1 ? ' étapes' : ' étape')];
        $items[] = ['rule', self::LEFT, self::BOTTOM + 40.0, $width];
        $items[] = ['text', self::LEFT, self::BOTTOM + 20.0, 'F2', 11, self::INK, $company];
        $right = $date . '  ·  DemoBox';
        $items[] = ['text', self::W - self::RIGHT - $this->measure($right, 10, 'F1'), self::BOTTOM + 20.0, 'F1', 10, self::GREY, $right];

        return $items;
    }

    /**
     * @param list<array{title:string,comment:string,image:?string}> $steps
     * @param array<int,int> $pageOf
     * @return list<array<int,mixed>>
     */
    private function contents(array $steps, array $pageOf, int $part, float $width): array
    {
        $items = [];
        $y = self::H - self::TOP;
        if ($part === 0) {
            $items[] = ['text', self::LEFT, $y - 20, 'F2', 20, self::INK, 'Sommaire'];
            $y -= 44.0;
        }
        foreach (array_slice($steps, $part * self::TOC_LINES, self::TOC_LINES, true) as $i => $step) {
            $number = $i + 1;
            $page = (string) ($pageOf[$number] ?? '');
            $label = $this->fitLine("{$number}.  " . $step['title'], 11, 'F1', $width - 50.0);
            $items[] = ['text', self::LEFT, $y - 11, 'F1', 11, self::INK, $label];
            $items[] = ['text', self::W - self::RIGHT - $this->measure($page, 11, 'F1'), $y - 11, 'F1', 11, self::GREY, $page];
            $items[] = ['dots', self::LEFT + $this->measure($label, 11, 'F1') + 6.0, $y - 10, self::W - self::RIGHT - $this->measure($page, 11, 'F1') - 6.0];
            $y -= 21.0;
        }

        return $items;
    }

    /** @return list<array<int,mixed>> The title and the company above, the page below. */
    private function frame(string $title, string $company, int $page, int $total, float $width): array
    {
        $top = self::H - 44.0;
        $head = $this->fitLine($title, 9, 'F1', $width * 0.6);
        $folio = "Page {$page} / {$total}";

        return [
            ['text', self::LEFT, $top, 'F1', 9, self::GREY, $head],
            ['text', self::W - self::RIGHT - $this->measure($company, 9, 'F2'), $top, 'F2', 9, self::ACCENT, $company],
            ['rule', self::LEFT, $top - 8.0, $width],
            ['text', self::W - self::RIGHT - $this->measure($folio, 9, 'F1'), 34.0, 'F1', 9, self::GREY, $folio],
        ];
    }

    /** @param list<list<array<int,mixed>>> $pages */
    private function document(string $title, array $pages): string
    {
        $objects = [];
        $nextId = 5;
        $imageIds = [];
        foreach ($this->images as $i => $image) {
            $imageIds[$i] = $nextId++;
            $space = match ($image['channels']) {
                1 => 'DeviceGray',
                4 => 'DeviceCMYK',
                default => 'DeviceRGB',
            };
            $objects[$imageIds[$i]] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $image['px'],
                $image['py'],
                $space,
                strlen($image['data']),
                $image['data'],
            );
        }
        $pageIds = [];
        foreach ($pages as $page) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageIds[] = $pageId;
            $stream = [];
            $used = [];
            foreach ($page as $item) {
                $stream[] = match ($item[0]) {
                    'text' => sprintf('BT %s rg /%s %d Tf %.2F %.2F Td (%s) Tj ET', $this->rgb($item[5]), $item[3], $item[4], $item[1], $item[2], $this->escape($item[6])),
                    'band' => sprintf('%s rg %.2F %.2F %.2F %.2F re f', $this->rgb(self::ACCENT), $item[1], $item[2], $item[3], $item[4]),
                    'rule' => sprintf('%s RG 0.6 w %.2F %.2F m %.2F %.2F l S', $this->rgb(self::LINE), $item[1], $item[2], $item[1] + $item[3], $item[2]),
                    'frame' => sprintf('%s RG 0.8 w %.2F %.2F %.2F %.2F re S', $this->rgb(self::LINE), $item[1], $item[2], $item[3], $item[4]),
                    'dots' => sprintf('%s RG 0.8 w [1 3] 0 d %.2F %.2F m %.2F %.2F l S [] 0 d', $this->rgb(self::LINE), $item[1], $item[2], $item[3], $item[2]),
                    'image' => sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q', $item[3], $item[4], $item[1], $item[2], $item[5]),
                    default => '',
                };
                if ($item[0] === 'image') {
                    $used[$item[5]] = true;
                }
            }
            $data = implode("\n", $stream);
            $objects[$contentId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($data), $data);
            $xobjects = implode(' ', array_map(static fn(int $i): string => "/Im{$i} {$imageIds[$i]} 0 R", array_keys($used)));
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
                self::W,
                self::H,
                $xobjects === '' ? '' : " /XObject << {$xobjects} >>",
                $contentId,
            );
        }
        $infoId = $nextId;
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', array_map(static fn(int $id): string => "{$id} 0 R", $pageIds)), count($pageIds));
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[$infoId] = sprintf('<< /Title (%s) /Producer (DemoBox) >>', $this->escape($title));
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($id = 1; $id < $count; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        return $pdf . "trailer\n<< /Size {$count} /Root 1 0 R /Info {$infoId} 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    /** @param array{0:float,1:float,2:float} $c */
    private function rgb(array $c): string
    {
        return sprintf('%.3F %.3F %.3F', $c[0], $c[1], $c[2]);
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

    /** @return array{0:float,1:float} The image as large as it fits. */
    private function fit(int $index, float $maxWidth, float $maxHeight): array
    {
        $image = $this->images[$index];
        $scale = min($maxWidth / $image['px'], $maxHeight / $image['py']);

        return [$image['px'] * $scale, $image['py'] * $scale];
    }

    /**
     * How wide a text is, from the average widths of Helvetica: wide enough
     * to never cross the margin.
     */
    private function measure(string $text, int $size, string $font): float
    {
        return mb_strlen($text) * $size * ($font === 'F2' ? 0.58 : 0.53);
    }

    /** @return list<string> Preserves explicit line breaks so lists and paragraphs never collapse onto one line. */
    private function wrap(string $text, int $size, string $font, float $width): array
    {
        $paragraphs = preg_split('/\R/u', trim($text)) ?: [];
        $lines = [];
        foreach ($paragraphs as $para) {
            $para = trim($para);
            if ($para === '') {
                continue;
            }
            $words = preg_split('/\s+/u', $para) ?: [];
            $line = '';
            foreach ($words as $word) {
                $candidate = $line === '' ? $word : "{$line} {$word}";
                if ($line !== '' && $this->measure($candidate, $size, $font) > $width) {
                    $lines[] = $line;
                    $candidate = $word;
                }
                $line = $candidate;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines ?: [''];
    }

    /** One line, cut with an ellipsis when it is too long. */
    private function fitLine(string $text, int $size, string $font, float $width): string
    {
        if ($this->measure($text, $size, $font) <= $width) {
            return $text;
        }
        $keep = max(4, (int) floor($width / ($size * ($font === 'F2' ? 0.58 : 0.53))) - 1);

        return rtrim(mb_substr($text, 0, $keep)) . '…';
    }

    private function escape(string $text): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $encoded === false ? $text : $encoded) ?? '';

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
