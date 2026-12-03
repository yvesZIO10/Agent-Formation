<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use ZipArchive;

/**
 * A Word file or a PDF turned into the Markdown of a SOP, as faithfully as its format allows: headings and their
 * levels, paragraphs, bulleted and numbered lists with their nesting, tables, bold, italic, links, pictures, in
 * the order one reads them. A Word file is read from its structure (styles, numbering, tables); a PDF from its
 * layer of text as poppler places it on the page (`pdftohtml -xml`). A scan is refused: nothing is read by OCR.
 *
 * A picture is written `![…](sop-image:N)`, N being its place in `images`: the caller stores it and puts its
 * address there.
 *
 * A run of text is `[text, bold, italic, link]`; a block is a heading, a paragraph, a list item or a table.
 *
 * @phpstan-type Seg array{0: string, 1: bool, 2: bool, 3: ?string}
 * @phpstan-type Block array<string,mixed>
 */
final class DocumentMarkdown
{
    /** The SOP editor has three levels of headings. */
    private const HEADING_LEVELS = 3;
    /** Fewer letters than this on a page that is one large picture: a scanned page. */
    private const SCANNED_PAGE_LETTERS = 40;
    private const SECONDS = 120;
    private const MAX_PART_BYTES = 64 * 1024 * 1024;
    /** Between the lines of one cell: a Markdown table has one line a cell, and the editor shows `<br>` as text. */
    private const CELL_BREAK = ' / ';
    private const BULLETS = '•◦▪■●○‣·∙⁃–—*-';
    /** A list marker alone in its fragment: a bullet (Word's « o » and its symbol fonts too), « 1. », « a) ». */
    private const MARKER = '/^(?:[•◦▪■●○‣·∙⁃–—*\-o\x{F000}-\x{F0FF}]|\d{1,3}[.)]?|[a-z][.)])$/u';
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public function __construct(private string $pdftohtml = '/usr/bin/pdftohtml')
    {
    }

    // ───────────────────────────────────────────── Word ─────────────────────────────────────────────

    /**
     * @return array{markdown: string, images: list<array{name: string, bytes: string}>}
     */
    public function docx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw DocumentRefused::unreadable();
        }
        try {
            $doc = self::xml(self::part($zip, 'word/document.xml'));
            if ($doc === null) {
                throw DocumentRefused::unreadable();
            }
            $rels = [];
            foreach (self::elements(self::xml(self::part($zip, 'word/_rels/document.xml.rels')), '//*[local-name()="Relationship"]') as $rel) {
                $rels[$rel->getAttribute('Id')] = ['target' => $rel->getAttribute('Target'), 'external' => $rel->getAttribute('TargetMode') === 'External'];
            }
            [$headings, $styleLists, $styleIndents] = self::docxStyles(self::xml(self::part($zip, 'word/styles.xml')));
            $numbering = self::docxNumbering(self::xml(self::part($zip, 'word/numbering.xml')));

            $images = [];
            $image = static function (string $rid) use (&$images, $rels, $zip): string {
                $target = $rels[$rid]['target'] ?? '';
                $bytes = $target === '' || ($rels[$rid]['external'] ?? true) ? false : self::part($zip, str_starts_with($target, '/') ? ltrim($target, '/') : 'word/' . $target);
                if (!is_string($bytes) || $bytes === '') {
                    return '';
                }
                $images[] = ['name' => basename($target), 'bytes' => $bytes];

                return sprintf('![Image %d](sop-image:%d)', count($images), count($images) - 1);
            };

            $blocks = [];
            $letters = 0;
            foreach (self::docxBlocks($doc, $doc->query('/w:document/w:body')->item(0)) as $node) {
                if ($node->localName === 'tbl') {
                    $rows = [];
                    foreach (self::elements($doc, './w:tr | ./w:sdt/w:sdtContent/w:tr', $node) as $tr) {
                        $row = [];
                        foreach (self::elements($doc, './w:tc | ./w:sdt/w:sdtContent/w:tc', $tr) as $tc) {
                            $lines = [];
                            foreach (self::elements($doc, './/w:p', $tc) as $p) {
                                $text = self::inline(self::docxSegs($doc, $p, $rels, $image), self::CELL_BREAK);
                                if ($text !== '') {
                                    $lines[] = $text;
                                }
                            }
                            // A cell merged with the one above is left empty; one that spans columns keeps its width.
                            $row[] = $doc->query('./w:tcPr/w:vMerge[not(@w:val) or @w:val="continue"]', $tc)->length > 0 ? '' : implode(self::CELL_BREAK, $lines);
                            $span = (int) $doc->evaluate('string(./w:tcPr/w:gridSpan/@w:val)', $tc);
                            for ($i = 1; $i < $span; $i++) {
                                $row[] = '';
                            }
                        }
                        $rows[] = $row;
                        $letters += self::letters(implode(' ', $row));
                    }
                    $blocks[] = ['type' => 'table', 'rows' => $rows];
                    continue;
                }

                $style = $doc->evaluate('string(./w:pPr/w:pStyle/@w:val)', $node);
                $segs = self::docxSegs($doc, $node, $rels, $image);
                $text = self::inline($segs);
                if ($text === '') {
                    continue;
                }
                $letters += self::letters($text);

                $outline = $doc->evaluate('string(./w:pPr/w:outlineLvl/@w:val)', $node);
                $level = $outline !== '' && (int) $outline < 9 ? (int) $outline + 1 : ($headings[$style] ?? null);
                if ($level !== null) {
                    // A heading is already strong: its own bold is not written twice.
                    $blocks[] = ['type' => 'heading', 'level' => $level, 'text' => self::inline(array_map(static fn(array $s): array => [str_replace("\n", ' ', $s[0]), false, $s[2], $s[3]], $segs))];
                    continue;
                }

                $numId = $doc->evaluate('string(./w:pPr/w:numPr/w:numId/@w:val)', $node);
                $ilvl = $doc->evaluate('string(./w:pPr/w:numPr/w:ilvl/@w:val)', $node);
                if ($numId === '') {
                    [$numId, $styleLvl] = $styleLists[$style] ?? ['', ''];
                    $ilvl = $ilvl !== '' ? $ilvl : $styleLvl;
                }
                $list = $numId !== '' && $numId !== '0' ? ($numbering[$numId][(int) $ilvl] ?? ['ordered' => false, 'indent' => null]) : null;
                if ($list !== null) {
                    $indent = $doc->evaluate('string(./w:pPr/w:ind/@w:left | ./w:pPr/w:ind/@w:start)', $node);
                    $indent = $indent !== '' ? (float) $indent : ($styleIndents[$style] ?? $list['indent'] ?? 720.0 * ((int) $ilvl + 1));
                    $blocks[] = ['type' => 'item', 'ordered' => $list['ordered'], 'indent' => $indent, 'key' => "$numId/" . (int) $ilvl, 'text' => $text];
                    continue;
                }
                $blocks[] = ['type' => 'paragraph', 'text' => $text];
            }
        } finally {
            $zip->close();
        }

        if ($letters < self::SCANNED_PAGE_LETTERS && $images !== []) {
            throw DocumentRefused::scanned();
        }
        if ($letters === 0) {
            throw DocumentRefused::unreadable();
        }

        return ['markdown' => self::markdown($blocks), 'images' => $images];
    }

    /** The paragraphs and tables of a part, in order, through the content controls that wrap them. */
    private static function docxBlocks(DOMXPath $doc, ?DOMNode $parent): iterable
    {
        foreach ($parent?->childNodes ?? [] as $node) {
            if ($node->localName === 'p' || $node->localName === 'tbl') {
                yield $node;
            } elseif ($node->localName === 'sdt') {
                yield from self::docxBlocks($doc, $doc->query('./w:sdtContent', $node)->item(0));
            }
        }
    }

    /**
     * @param array<string, array{target: string, external: bool}> $rels
     * @param callable(string): string $image
     * @return list<Seg>
     */
    private static function docxSegs(DOMXPath $doc, DOMNode $node, array $rels, callable $image, ?string $link = null): array
    {
        $segs = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            switch ($child->localName) {
                case 'r':
                    $on = static fn(string $tag): bool => ($el = $doc->query("./w:rPr/w:$tag", $child)->item(0)) instanceof DOMElement
                        && !in_array($el->getAttributeNS(self::W, 'val'), ['0', 'false', 'off'], true);
                    $text = '';
                    foreach ($child->childNodes as $part) {
                        $text .= match ($part->localName) {
                            't' => $part->textContent,
                            'tab' => ' ',
                            'noBreakHyphen' => '-',
                            'br', 'cr' => $part instanceof DOMElement && $part->getAttributeNS(self::W, 'type') === 'page' ? '' : "\n",
                            'drawing', 'pict', 'object' => self::docxImage($doc, $part, $image),
                            default => '',
                        };
                    }
                    if ($text !== '') {
                        $segs[] = [$text, $on('b'), $on('i'), $link];
                    }
                    break;
                case 'hyperlink':
                    $rel = $rels[$child->getAttributeNS(self::R, 'id')] ?? null;
                    array_push($segs, ...self::docxSegs($doc, $child, $rels, $image, $rel !== null && $rel['external'] ? $rel['target'] : $link));
                    break;
                case 'del':
                case 'moveFrom':
                case 'pPr':
                    break; // text struck out by the revision marks is not part of the document
                default:
                    array_push($segs, ...self::docxSegs($doc, $child, $rels, $image, $link));
            }
        }

        return $segs;
    }

    /** @param callable(string): string $image */
    private static function docxImage(DOMXPath $doc, DOMNode $part, callable $image): string
    {
        $rid = $doc->evaluate('string(.//*[local-name()="blip"]/@*[local-name()="embed"] | .//*[local-name()="imagedata"]/@*[local-name()="id"])', $part);

        return $rid === '' ? '' : "\x01" . $image($rid) . "\x01";
    }

    /**
     * @return array{0: array<string,int>, 1: array<string, array{0: string, 1: string}>, 2: array<string,float>}
     *         the heading level of a style, its list, its left indent
     */
    private static function docxStyles(?DOMXPath $styles): array
    {
        $headings = $lists = $indents = [];
        foreach (self::elements($styles, '//w:style[@w:type="paragraph"]') as $style) {
            $id = $style->getAttributeNS(self::W, 'styleId');
            $name = strtolower($styles->evaluate('string(./w:name/@w:val)', $style));
            $outline = $styles->evaluate('string(./w:pPr/w:outlineLvl/@w:val)', $style);
            if (preg_match('/^(?:heading|titre) ?([1-9])$/', $name, $m) === 1) {
                $headings[$id] = (int) $m[1];
            } elseif ($name === 'title' || $name === 'titre') {
                $headings[$id] = 0;
            } elseif ($outline !== '' && (int) $outline < 9) {
                $headings[$id] = (int) $outline + 1;
            }
            $numId = $styles->evaluate('string(./w:pPr/w:numPr/w:numId/@w:val)', $style);
            if ($numId !== '') {
                $lists[$id] = [$numId, $styles->evaluate('string(./w:pPr/w:numPr/w:ilvl/@w:val)', $style)];
            }
            $left = $styles->evaluate('string(./w:pPr/w:ind/@w:left | ./w:pPr/w:ind/@w:start)', $style);
            if ($left !== '') {
                $indents[$id] = (float) $left;
            }
        }

        return [$headings, $lists, $indents];
    }

    /** @return array<string, array<int, array{ordered: bool, indent: ?float}>> by list number, then by level */
    private static function docxNumbering(?DOMXPath $numbering): array
    {
        $abstract = [];
        foreach (self::elements($numbering, '//w:abstractNum') as $a) {
            foreach (self::elements($numbering, './w:lvl', $a) as $lvl) {
                $left = $numbering->evaluate('string(./w:pPr/w:ind/@w:left | ./w:pPr/w:ind/@w:start)', $lvl);
                $abstract[$a->getAttributeNS(self::W, 'abstractNumId')][(int) $lvl->getAttributeNS(self::W, 'ilvl')] = [
                    'ordered' => !in_array($numbering->evaluate('string(./w:numFmt/@w:val)', $lvl), ['bullet', 'none'], true),
                    'indent' => $left === '' ? null : (float) $left,
                ];
            }
        }
        $nums = [];
        foreach (self::elements($numbering, '//w:num') as $num) {
            $nums[$num->getAttributeNS(self::W, 'numId')] = $abstract[$numbering->evaluate('string(./w:abstractNumId/@w:val)', $num)] ?? [];
        }

        return $nums;
    }

    /** @return list<DOMElement> */
    private static function elements(?DOMXPath $xpath, string $query, ?DOMNode $context = null): array
    {
        $found = $xpath?->query($query, $context);

        return $found instanceof DOMNodeList ? array_values(array_filter(iterator_to_array($found), static fn(DOMNode $n): bool => $n instanceof DOMElement)) : [];
    }

    /** A part of the archive, unless it unpacks to more than a Word file holds (an archive made to fill the memory). */
    private static function part(ZipArchive $zip, string $name): string|false
    {
        $stat = $zip->statName($name);

        return $stat === false || $stat['size'] > self::MAX_PART_BYTES ? false : $zip->getFromName($name);
    }

    /**
     * What poppler reads of the PDF: its pages, their fragments of text and, unless `-i`, their pictures in files.
     *
     * @param list<string> $options
     */
    private function pdfXml(string $path, string $out, array $options = []): DOMXPath
    {
        $this->run([$this->pdftohtml, '-xml', '-nodrm', ...$options, $path, $out], "$out.err");
        $xml = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) @file_get_contents("$out.xml"));
        $dom = new DOMDocument();
        if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET | LIBXML_RECOVER | LIBXML_NOERROR)) {
            throw DocumentRefused::unreadable();
        }

        return new DOMXPath($dom);
    }

    private static function xml(string|false $bytes): ?DOMXPath
    {
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        $dom = new DOMDocument();
        if (!@$dom->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT)) {
            return null;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::W);

        return $xpath;
    }

    // ───────────────────────────────────────────── PDF ──────────────────────────────────────────────

    /**
     * @return array{markdown: string, images: list<array{name: string, bytes: string}>}
     */
    public function pdf(string $path): array
    {
        $dir = sys_get_temp_dir() . '/sop_import_' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw DocumentRefused::unreadable();
        }
        try {
            // Hidden text (the layer an OCR lays under a scan) is left out by pdftohtml unless asked for. Read first
            // without the pictures: a scan, the heaviest of files, is refused before any page is written to the disk.
            if (self::letters((string) $this->pdfXml($path, "$dir/t", ['-i'])->document->textContent) === 0) {
                throw DocumentRefused::scanned();
            }

            return $this->pdfPages($this->pdfXml($path, "$dir/p"), $dir);
        } finally {
            foreach (glob("$dir/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * @return array{markdown: string, images: list<array{name: string, bytes: string}>}
     */
    private function pdfPages(DOMXPath $doc, string $dir): array
    {
        $sizes = [];
        foreach (self::elements($doc, '//fontspec') as $font) {
            $sizes[$font->getAttribute('id')] = (float) $font->getAttribute('size');
        }

        // What is read, page by page: the fragments of text and the pictures, with their place.
        $pages = [];
        $repeated = [];
        foreach (self::elements($doc, '//page') as $n => $page) {
            $height = (float) $page->getAttribute('height') ?: 1.0;
            $width = (float) $page->getAttribute('width') ?: 1.0;
            $frags = [];
            foreach (self::elements($doc, './text', $page) as $t) {
                $segs = self::pdfSegs($t);
                $text = trim(implode('', array_column($segs, 0)));
                if ($text === '') {
                    continue;
                }
                $frag = [
                    'top' => (float) $t->getAttribute('top'), 'left' => (float) $t->getAttribute('left'),
                    'width' => (float) $t->getAttribute('width'), 'height' => max(1.0, (float) $t->getAttribute('height')),
                    'size' => $sizes[$t->getAttribute('font')] ?? 0.0, 'segs' => $segs, 'text' => $text, 'edge' => null,
                ];
                // In the top or bottom margin: a running header or footer if the same words come back on other pages.
                if ($frag['top'] + $frag['height'] < 0.07 * $height || $frag['top'] > 0.92 * $height) {
                    $frag['edge'] = (string) preg_replace('/\d+/', '#', $text);
                    $repeated[$frag['edge']][$n] = true;
                }
                $frags[] = $frag;
            }
            $pictures = [];
            $large = false;
            foreach (self::elements($doc, './image', $page) as $img) {
                $w = (float) $img->getAttribute('width');
                $h = (float) $img->getAttribute('height');
                $large = $large || $w * $h >= 0.5 * $width * $height;
                // Neither a rule or an ornament, nor the background of the page.
                if (min($w, $h) >= 40 && $w * $h < 0.85 * $width * $height) {
                    $pictures[] = ['top' => (float) $img->getAttribute('top'), 'file' => $dir . '/' . basename($img->getAttribute('src'))];
                }
            }
            $pages[] = ['frags' => $frags, 'pictures' => $pictures, 'large' => $large, 'letters' => self::letters(implode(' ', array_column($frags, 'text')))];
        }

        $scanned = count(array_filter($pages, static fn(array $p): bool => $p['large'] && $p['letters'] < self::SCANNED_PAGE_LETTERS));
        if (array_sum(array_column($pages, 'letters')) === 0 || 2 * $scanned >= count($pages)) {
            throw DocumentRefused::scanned();
        }

        // The size most of the text is written in: what is clearly larger is a heading.
        $weights = [];
        foreach ($pages as $page) {
            foreach ($page['frags'] as $f) {
                $weights[(string) $f['size']] = ($weights[(string) $f['size']] ?? 0) + mb_strlen($f['text']);
            }
        }
        arsort($weights);
        $body = (float) array_key_first($weights);
        // The step from one line to the next most of the text keeps: a wider step ends the paragraph.
        $steps = [];
        foreach ($pages as $page) {
            $tops = array_map(static fn(array $f): float => $f['top'], array_filter($page['frags'], static fn(array $f): bool => $f['size'] === $body));
            sort($tops);
            foreach ($tops as $i => $top) {
                if ($i > 0 && $top - $tops[$i - 1] > 2 && $top - $tops[$i - 1] < 3 * $body) {
                    $steps[] = $top - $tops[$i - 1];
                }
            }
        }
        sort($steps);
        $step = $steps[intdiv(count($steps), 2)] ?? 0.0;
        $running = count($pages) < 2 ? [] : array_filter($repeated, static fn(array $on): bool => count($on) >= max(2, (int) ceil(count($pages) / 2)));

        $images = [];
        $blocks = [];
        foreach ($pages as $page) {
            $frags = array_values(array_filter($page['frags'], static fn(array $f): bool => $f['edge'] === null || !isset($running[$f['edge']])));
            $lines = self::pdfRows($frags);
            foreach ($page['pictures'] as $picture) {
                $bytes = (string) @file_get_contents($picture['file']);
                if ($bytes !== '') {
                    $images[] = ['name' => basename($picture['file']), 'bytes' => $bytes];
                    $lines[] = ['top' => $picture['top'], 'height' => 0.0, 'cells' => [], 'image' => sprintf('![Image %d](sop-image:%d)', count($images), count($images) - 1)];
                }
            }
            usort($lines, static fn(array $a, array $b): int => $a['top'] <=> $b['top']);
            array_push($blocks, ...self::pdfBlocks($lines, $body, $step));
        }

        return ['markdown' => self::markdown($blocks), 'images' => $images];
    }

    /** @return list<Seg> */
    private static function pdfSegs(DOMNode $node, bool $bold = false, bool $italic = false, ?string $link = null): array
    {
        $segs = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                array_push($segs, ...self::pdfSegs(
                    $child,
                    $bold || $child->nodeName === 'b',
                    $italic || $child->nodeName === 'i',
                    $child->nodeName === 'a' ? $child->getAttribute('href') : $link,
                ));
            } elseif ($child->textContent !== '') {
                $segs[] = [$child->textContent, $bold, $italic, $link];
            }
        }

        return $segs;
    }

    /**
     * The fragments of a page gathered in rows from top to bottom, and each row in cells from left to right: two
     * fragments a word apart are one cell, further apart they are two (a list marker and its text, the columns
     * of a table).
     *
     * @param list<array<string,mixed>> $frags
     * @return list<array{top: float, height: float, cells: list<array<string,mixed>>}>
     */
    private static function pdfRows(array $frags): array
    {
        usort($frags, static fn(array $a, array $b): int => [$a['top'], $a['left']] <=> [$b['top'], $b['left']]);
        $rows = [];
        foreach ($frags as $f) {
            $last = count($rows) - 1;
            $middle = $f['top'] + $f['height'] / 2;
            if ($last >= 0 && abs($middle - $rows[$last]['middle']) <= 0.4 * max($f['height'], $rows[$last]['height'])) {
                $rows[$last]['frags'][] = $f;
            } else {
                $rows[] = ['top' => $f['top'], 'height' => $f['height'], 'middle' => $middle, 'frags' => [$f]];
            }
        }
        $lines = [];
        foreach ($rows as $row) {
            usort($row['frags'], static fn(array $a, array $b): int => $a['left'] <=> $b['left']);
            $cells = [];
            foreach ($row['frags'] as $f) {
                $last = count($cells) - 1;
                $gap = $last >= 0 ? $f['left'] - $cells[$last]['right'] : 0.0;
                if ($last >= 0 && $gap <= max($f['size'], $cells[$last]['size']) && preg_match(self::MARKER, trim(self::plain($cells[$last]['segs']))) !== 1) {
                    if ($gap > 0.15 * $f['size']) {
                        $cells[$last]['segs'][] = [' ', false, false, null];
                    }
                    array_push($cells[$last]['segs'], ...$f['segs']);
                    $cells[$last]['right'] = max($cells[$last]['right'], $f['left'] + $f['width']);
                } else {
                    $cells[] = ['left' => $f['left'], 'right' => $f['left'] + $f['width'], 'size' => $f['size'], 'segs' => $f['segs']];
                }
            }
            $lines[] = ['top' => $row['top'], 'height' => $row['height'], 'cells' => $cells];
        }

        return $lines;
    }

    /**
     * The rows of a page turned into headings, list items, tables, pictures and paragraphs.
     *
     * ponytail: read as one column, from the place of the words alone. Text set in columns comes out as a table,
     * a table with cells of several lines or merged cells may come out with rows split or joined, and a paragraph
     * cut by the end of a page is two paragraphs. A tagged PDF's structure tree (`pdfinfo -struct`) is the way
     * up if this falls short.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<Block>
     */
    private static function pdfBlocks(array $rows, float $body, float $step): array
    {
        // Where the lines of the page end on the right: a line that stops well before ends its paragraph.
        $edge = max([0.0, ...array_map(static fn(array $r): float => max([0.0, ...array_column($r['cells'], 'right')]), $rows)]);
        $blocks = [];
        $open = null;      // the paragraph, heading or item the next line may continue
        $table = null;     // the table being read: its columns and rows
        $last = null;      // the row before

        foreach ($rows as $row) {
            if (isset($row['image'])) {
                $blocks = [...$blocks, ...self::tableBlocks($table)];
                $table = null;
                $blocks[] = ['type' => 'paragraph', 'text' => $row['image']];
                $open = $last = null;
                continue;
            }
            $cells = $row['cells'];
            $tall = max($row['height'], $last['height'] ?? 0.0);
            $near = $last !== null && $row['top'] - $last['top'] <= max(1.45 * $tall, min(1.25 * $step, 2.6 * $tall));

            // A list marker alone in its cell (« • », « 1. », « a) »), or at the head of the line.
            $marker = null;
            while (count($cells) >= 2 && count($cells) <= 3 && preg_match(self::MARKER, trim(self::plain($cells[0]['segs']))) === 1) {
                $marker = array_shift($cells);
            }
            if ($marker === null && count($cells) === 1 && preg_match('/^\s*(?:[' . preg_quote(self::BULLETS, '/') . '\x{F000}-\x{F0FF}]|\d{1,3}[.)]|[a-z]\))\s+(?=\S)/u', self::plain($cells[0]['segs']), $m) === 1) {
                $marker = ['left' => $cells[0]['left'], 'segs' => [[$m[0], false, false, null]]];
                $cells[0]['segs'] = self::cut($cells[0]['segs'], mb_strlen($m[0]));
            }
            if ($marker !== null && count($cells) === 1 && self::isHeading($cells[0], $body)) {
                // « 2. Déroulement » in large letters is a numbered heading, not the second item of a list.
                $row['cells'] = [[...$cells[0], 'left' => $marker['left'], 'segs' => [[trim(self::plain($marker['segs'])) . ' ', false, false, null], ...$cells[0]['segs']]]];
                $marker = null;
            }
            if ($marker !== null && count($cells) === 1) {
                $blocks = [...$blocks, ...self::tableBlocks($table)];
                $table = null;
                $sign = trim(self::plain($marker['segs']));
                $blocks[] = [
                    'type' => 'item', 'ordered' => preg_match('/^(?:\d{1,3}[.)]?|[a-z][.)])$/', $sign) === 1, 'number' => ctype_digit(rtrim($sign, '.)')) ? (int) $sign : null,
                    'indent' => $marker['left'], 'key' => 'pdf', 'segs' => $cells[0]['segs'], 'left' => $cells[0]['left'], 'right' => $cells[0]['right'],
                ];
                $open = array_key_last($blocks);
                $last = $row;
                continue;
            }
            $cells = $row['cells'];

            // A table: rows of several cells whose cells stand one under the other.
            if ($table !== null) {
                $placed = self::place($cells, $table['columns']);
                $lefts = array_map(static fn(array $column): float => $column[0], $table['columns']);
                $wrapped = $placed !== null && $near && array_diff_key($placed, $table['columns']) === [];
                foreach ($wrapped ? $placed : [] as $c => $cell) {
                    // The column ends where the next one starts, less the margins of the two cells (about a letter's height).
                    $limit = min([$edge + $cell['size'], ...array_filter($lefts, static fn(float $left): bool => $left > $table['columns'][$c][0])]) - $cell['size'];
                    $wrapped = $wrapped && self::wraps($table['ends'][$c] ?? $limit, $cell, $limit);
                }
                if ($wrapped) {
                    // Right under, cells that would not have held on the line above: the next line of those cells.
                    $r = array_key_last($table['rows']);
                    foreach ($placed as $c => $cell) {
                        $table['rows'][$r][$c] = [...($table['rows'][$r][$c] ?? []), [' ', false, false, null], ...$cell['segs']];
                        $table['ends'][$c] = $cell['right'];
                    }
                    $last = $row;
                    continue;
                }
                if ($placed !== null && count($cells) >= 2) {
                    foreach ($placed as $c => $cell) {
                        $table['columns'][$c] = isset($table['columns'][$c])
                            ? [min($table['columns'][$c][0], $cell['left']), max($table['columns'][$c][1], $cell['right'])]
                            : [$cell['left'], $cell['right']];
                    }
                    ksort($table['columns']);
                    $table['rows'][] = array_map(static fn(array $cell): array => $cell['segs'], $placed);
                    $table['ends'] = array_map(static fn(array $cell): float => $cell['right'], $placed);
                    $last = $row;
                    continue;
                }
                $blocks = [...$blocks, ...self::tableBlocks($table)];
                $table = null;
            }
            if (count($cells) >= 2) {
                $table = ['columns' => [], 'rows' => [[]], 'ends' => []];
                foreach ($cells as $i => $cell) {
                    $table['ends'][($i + 1) * 1000] = $cell['right'];
                    // Keys leave room for a column found later between two others.
                    $table['columns'][($i + 1) * 1000] = [$cell['left'], $cell['right']];
                    $table['rows'][0][($i + 1) * 1000] = $cell['segs'];
                }
                $open = null;
                $last = $row;
                continue;
            }

            // One cell: a line of a heading, of the item above, or of a paragraph.
            $cell = $cells[0];
            $heading = self::isHeading($cell, $body);
            $continues = $open !== null && $near && match ($blocks[$open]['type']) {
                'heading' => $heading && abs($blocks[$open]['size'] - $cell['size']) < 0.5,
                'item' => !$heading && $cell['left'] >= $blocks[$open]['left'] - 2 && self::wraps($blocks[$open]['right'], $cell, $edge),
                default => !$heading && abs($blocks[$open]['size'] - $cell['size']) < 1.5 && self::wraps($blocks[$open]['right'], $cell, $edge),
            };
            if ($continues) {
                // A word cut by a hyphen at the end of the line is put back in one piece.
                $before = self::plain($blocks[$open]['segs']);
                $glue = preg_match('/\p{L}-$/u', $before) === 1 && preg_match('/^\p{Ll}/u', self::plain($cell['segs'])) === 1 ? '' : ' ';
                $blocks[$open]['segs'] = [...$blocks[$open]['segs'], [$glue, false, false, null], ...$cell['segs']];
                $blocks[$open]['right'] = $cell['right'];
            } else {
                $blocks[] = $heading
                    ? ['type' => 'heading', 'size' => $cell['size'], 'segs' => $cell['segs'], 'right' => $cell['right']]
                    : ['type' => 'paragraph', 'size' => $cell['size'], 'segs' => $cell['segs'], 'right' => $cell['right']];
                $open = array_key_last($blocks);
            }
            $last = $row;
        }
        $blocks = [...$blocks, ...self::tableBlocks($table)];
        $table = null;

        foreach ($blocks as &$block) {
            if (isset($block['segs'])) {
                $block['text'] = $block['type'] === 'heading'
                    ? self::inline(array_map(static fn(array $s): array => [$s[0], false, $s[2], $s[3]], $block['segs']))
                    : self::inline($block['segs']);
                if ($block['type'] === 'heading') {
                    // The larger the letters, the higher the heading: `markdown()` ranks the levels found.
                    $block['level'] = (int) round(-10 * $block['size']);
                }
            }
        }

        return array_values(array_filter($blocks, static fn(array $b): bool => $b['type'] === 'table' || ($b['text'] ?? '') !== ''));
    }

    /**
     * The table read so far as a block; rows that made no table (one row, one column) go back to plain lines.
     *
     * @param array{columns: array<int, array{0: float, 1: float}>, rows: list<array<int, list<Seg>>>}|null $table
     * @return list<Block>
     */
    private static function tableBlocks(?array $table): array
    {
        if ($table === null) {
            return [];
        }
        if (count($table['rows']) >= 2 && count($table['columns']) >= 2) {
            return [['type' => 'table', 'rows' => array_map(
                static fn(array $r): array => array_map(static fn(int $c): string => self::inline($r[$c] ?? [], ' '), array_keys($table['columns'])),
                $table['rows'],
            )]];
        }
        $blocks = [];
        foreach ($table['rows'] as $r) {
            ksort($r);
            $blocks[] = ['type' => 'paragraph', 'text' => self::inline(array_merge(...array_map(static fn(array $c): array => [...$c, [' ', false, false, null]], array_values($r))))];
        }

        return $blocks;
    }

    /**
     * Each cell in the column it stands under, by the room it takes across the page; null when a cell lies
     * across two columns (the row is not of this table).
     *
     * @param list<array<string,mixed>> $cells
     * @param array<int, array{0: float, 1: float}> $columns
     * @return array<int, array<string,mixed>>|null
     */
    private static function place(array $cells, array $columns): ?array
    {
        $placed = [];
        $keys = array_keys($columns);
        foreach ($cells as $cell) {
            $over = array_values(array_filter($keys, static fn(int $k): bool => $cell['left'] < $columns[$k][1] && $cell['right'] > $columns[$k][0]));
            if (count($over) > 1 || (count($over) === 1 && isset($placed[$over[0]]))) {
                return null;
            }
            if ($over === []) {
                // A column not seen yet: between the one on its left and the one on its right.
                $before = max([0, ...array_filter($keys, static fn(int $k): bool => $columns[$k][1] <= $cell['left'])]);
                $after = min([PHP_INT_MAX, ...array_filter($keys, static fn(int $k): bool => $columns[$k][0] >= $cell['right'])]);
                $key = $after === PHP_INT_MAX ? $before + 1000 : intdiv($before + $after, 2);
                if (isset($columns[$key]) || isset($placed[$key])) {
                    return null;
                }
                $placed[$key] = $cell;
                $columns[$key] = [$cell['left'], $cell['right']];
                $keys[] = $key;
            } else {
                $placed[$over[0]] = $cell;
            }
        }

        return $placed;
    }

    /**
     * A short line in letters clearly larger than the text, or a little larger and all in bold.
     *
     * @param array<string,mixed> $cell
     */
    private static function isHeading(array $cell, float $body): bool
    {
        $bold = array_filter($cell['segs'], static fn(array $s): bool => !$s[1] && trim($s[0]) !== '') === [];

        return ($cell['size'] >= 1.1 * $body || ($bold && $cell['size'] > $body)) && mb_strlen(self::plain($cell['segs'])) <= 200;
    }

    /**
     * Whether a line is the rest of the one above: its first word would not have held at the end of that line,
     * which stopped at `$end` in a room that goes up to `$limit`. A line that had the room starts something new.
     *
     * @param array<string,mixed> $cell
     */
    private static function wraps(float $end, array $cell, float $limit): bool
    {
        $text = trim(self::plain($cell['segs']));
        $word = mb_strlen((string) strtok($text, " \u{00A0}"));

        return $end + 0.25 * $cell['size'] + ($cell['right'] - $cell['left']) * $word / max(1, mb_strlen($text)) > $limit - 2;
    }

    /** @param list<string> $command Run without a shell: no argument is ever interpreted. */
    private function run(array $command, string $errors): void
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $errors, 'w']], $pipes);
        if (!is_resource($process)) {
            throw DocumentRefused::unreadable();
        }
        $end = microtime(true) + self::SECONDS;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $end) {
                proc_terminate($process, 9);
                proc_close($process);
                throw DocumentRefused::unreadable();
            }
            usleep(50_000);
        }
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            throw stripos((string) @file_get_contents($errors), 'password') !== false ? DocumentRefused::protected() : DocumentRefused::unreadable();
        }
    }

    // ─────────────────────────────────────────── Markdown ───────────────────────────────────────────

    /**
     * @param list<Block> $blocks
     */
    private static function markdown(array $blocks): string
    {
        // The levels found, ranked: the highest is « # », down to the third the editor has.
        $levels = array_values(array_unique(array_column(array_filter($blocks, static fn(array $b): bool => $b['type'] === 'heading'), 'level')));
        sort($levels);
        $rank = array_flip($levels);

        $out = '';
        $stack = [];     // the indents of the list being written, one per depth
        $offsets = [];   // the column where the text of an item starts, per depth
        $counts = [];    // where each numbered depth is
        $list = null;   // the numbering the counts are of
        $before = null;
        foreach ($blocks as $block) {
            $type = $block['type'];
            if ($type !== 'item') {
                $stack = [];
            }
            if ($type !== 'item' && $type !== 'paragraph') {
                $counts = [];
            }
            $text = match ($type) {
                'heading' => str_repeat('#', min(self::HEADING_LEVELS, $rank[$block['level']] + 1)) . ' ' . str_replace(["  \n", "\n"], ' ', $block['text']),
                'table' => self::table($block['rows']),
                // A paragraph that starts like a heading, a bullet or a number is kept a paragraph.
                'paragraph' => (string) preg_replace(['/^(#{1,6}\s|[-+]\s|>)/', '/^(\d+)([.)]\s)/'], ['\\\\$1', '$1\\\\$2'], $block['text']),
                default => '',
            };
            if ($type === 'item') {
                while ($stack !== [] && $block['indent'] < end($stack) - 8) {
                    array_pop($stack);
                    $counts = array_slice($counts, 0, count($stack), true);
                }
                if ($stack === [] || $block['indent'] > end($stack) + 8) {
                    $stack[] = $block['indent'];
                }
                $depth = count($stack) - 1;
                $counts = array_filter($counts, static fn(int $d): bool => $d <= $depth, ARRAY_FILTER_USE_KEY);
                if ($depth === 0 && $list !== $block['key']) {
                    $counts = [];
                }
                $list = $depth === 0 ? $block['key'] : $list;
                $counts[$depth] = $block['ordered'] ? ($block['number'] ?? ($counts[$depth] ?? 0) + 1) : 0;
                // A list inside an item starts right under the text of that item: « 1. » is three columns, « - » two.
                $sign = str_repeat(' ', $depth > 0 ? $offsets[$depth - 1] : 0) . ($block['ordered'] ? $counts[$depth] . '. ' : '- ');
                $offsets[$depth] = strlen($sign);
                $text = $sign . str_replace("\n", "\n" . str_repeat(' ', $offsets[$depth]), $block['text']);
            }
            if ($text === '') {
                continue;
            }
            $out .= ($out === '' ? '' : ($type === 'item' && $before === 'item' ? "\n" : "\n\n")) . $text;
            $before = $type;
        }

        return $out;
    }

    /** @param list<list<string>> $rows */
    private static function table(array $rows): string
    {
        $width = max(array_map('count', $rows) ?: [0]);
        if ($width === 0) {
            return '';
        }
        $line = static fn(array $row): string => '| ' . implode(' | ', array_map(
            static fn(string $cell): string => str_replace(["  \n", "\n"], self::CELL_BREAK, $cell),
            array_pad($row, $width, ''),
        )) . ' |';
        $lines = array_map($line, $rows);
        array_splice($lines, 1, 0, ['|' . str_repeat(' --- |', $width)]);

        return implode("\n", $lines);
    }

    /**
     * The runs of a line written in Markdown: neighbours written alike are one, the spaces stay outside the marks.
     *
     * @param list<Seg> $segs
     */
    private static function inline(array $segs, string $break = "  \n"): string
    {
        $merged = [];
        foreach ($segs as $seg) {
            $last = count($merged) - 1;
            // A space takes the writing of what comes before: « **a** **b** » is « **a b** ».
            if ($last >= 0 && (trim($seg[0]) === '' || [$merged[$last][1], $merged[$last][2], $merged[$last][3]] === [$seg[1], $seg[2], $seg[3]])) {
                $merged[$last][0] .= $seg[0];
            } else {
                $merged[] = $seg;
            }
        }
        $out = '';
        foreach ($merged as [$text, $bold, $italic, $link]) {
            preg_match('/^(\s*)(.*?)(\s*)$/su', $text, $m);
            $core = '';
            // A picture (between \x01) is written as it is; the rest has its Markdown signs escaped.
            foreach (explode("\x01", $m[2] ?? '') as $i => $piece) {
                $core .= $i % 2 === 1 ? $piece : (string) preg_replace('/([\\\\`*_\[\]<>|~])/', '\\\\$1', $piece);
            }
            if ($core !== '' && !str_contains($core, '](sop-image:')) {
                $core = $bold && $italic ? "***$core***" : ($bold ? "**$core**" : ($italic ? "*$core*" : $core));
                if ($link !== null && preg_match('#^(https?://|mailto:)#i', $link) === 1) {
                    $core = "[$core](" . str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $link) . ')';
                }
            }
            $out .= ($m[1] ?? '') . $core . ($m[3] ?? '');
        }
        $out = trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $out));

        return str_replace("\n", $break, (string) preg_replace('/ ?\n ?/', "\n", $out));
    }

    /** @param list<Seg> $segs */
    private static function plain(array $segs): string
    {
        return implode('', array_column($segs, 0));
    }

    /**
     * @param list<Seg> $segs
     * @return list<Seg> without their first `$chars` characters
     */
    private static function cut(array $segs, int $chars): array
    {
        foreach ($segs as $i => $seg) {
            $length = mb_strlen($seg[0]);
            $segs[$i][0] = mb_substr($seg[0], min($chars, $length));
            $chars -= min($chars, $length);
        }

        return $segs;
    }

    private static function letters(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $text));
    }
}
