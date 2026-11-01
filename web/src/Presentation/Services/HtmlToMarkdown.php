<?php

declare(strict_types=1);

namespace Presentation\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * An imported HTML page or Word file, as the editor's Markdown (r09): headings,
 * lists, tables, quotes, code, bold, italic, underline, strike, links and
 * highlights kept. The document readers give plain text, which is right for
 * search and the AI, but flattened every imported page into one block.
 */
final class HtmlToMarkdown
{
    private const BLOCKS = ['p', 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'body', 'html',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'blockquote', 'pre', 'hr', 'figure'];
    private const SKIP = ['head', 'script', 'style', 'noscript', 'template', 'svg', 'title', 'meta', 'link'];

    public function convert(string $html): string
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementsByTagName('body')->item(0) ?? $dom->documentElement;
        $markdown = $root === null ? '' : $this->container($root);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $markdown));
    }

    /** A node holding blocks and loose inline content: each run of inline content becomes a paragraph. */
    private function container(DOMNode $node, int $depth = 0): string
    {
        $out = '';
        $inline = '';
        $flush = function () use (&$out, &$inline): void {
            $text = trim((string) preg_replace('/[ \t]+/', ' ', $inline));
            if ($text !== '') { $out .= "\n\n" . $text . "\n\n"; }
            $inline = '';
        };
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), self::SKIP, true)) { continue; }
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCKS, true)) {
                $flush();
                $out .= $this->block($child, $depth);
            } else {
                $inline .= $this->inline($child);
            }
        }
        $flush();

        return $out;
    }

    private function block(DOMElement $el, int $depth): string
    {
        $tag = strtolower($el->tagName);
        if (preg_match('/^h([1-6])$/', $tag, $m)) {
            $text = $this->text($el);
            return $text === '' ? '' : "\n\n" . str_repeat('#', min(3, (int) $m[1])) . ' ' . $text . "\n\n";
        }

        return match ($tag) {
            'ul', 'ol' => "\n\n" . $this->list($el, $tag === 'ol', $depth) . "\n\n",
            'table' => "\n\n" . $this->table($el) . "\n\n",
            'blockquote' => "\n\n" . implode("\n", array_map(fn ($l) => '> ' . $l, array_filter(explode("\n", trim($this->container($el, $depth))), fn ($l) => trim($l) !== ''))) . "\n\n",
            'pre' => "\n\n```\n" . rtrim($el->textContent) . "\n```\n\n",
            'hr' => "\n\n---\n\n",
            default => $this->container($el, $depth),
        };
    }

    private function list(DOMElement $list, bool $ordered, int $depth): string
    {
        $lines = [];
        $n = 0;
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement || strtolower($item->tagName) !== 'li') { continue; }
            $text = '';
            $nested = [];
            foreach ($item->childNodes as $child) {
                if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                    $nested[] = $this->list($child, strtolower($child->tagName) === 'ol', $depth + 1);
                } else {
                    $text .= $child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCKS, true)
                        ? ' ' . $this->text($child) . ' '
                        : $this->inline($child);
                }
            }
            $text = trim((string) preg_replace('/\s+/', ' ', $text));
            $lines[] = str_repeat('    ', $depth) . ($ordered ? (++$n) . '.' : '-') . ' ' . $text;
            foreach ($nested as $block) { $lines[] = $block; }
        }

        return implode("\n", $lines);
    }

    private function table(DOMElement $table): string
    {
        $rows = [];
        $headings = false;
        foreach ($table->getElementsByTagName('tr') as $index => $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if (!$cell instanceof DOMElement || !in_array(strtolower($cell->tagName), ['td', 'th'], true)) { continue; }
                if ($index === 0 && strtolower($cell->tagName) === 'th') { $headings = true; }
                $cells[] = str_replace('|', '\|', $this->text($cell));
            }
            if ($cells !== []) { $rows[] = $cells; }
        }
        if ($rows === []) { return ''; }

        $width = max(array_map('count', $rows));
        $pad = fn (array $row) => array_pad($row, $width, '');
        // Markdown needs a header row: an empty one says the table has no headings.
        $head = $headings ? $pad(array_shift($rows)) : array_fill(0, $width, '');
        $line = fn (array $row) => '| ' . implode(' | ', $row) . ' |';

        return implode("\n", [$line($head), $line(array_fill(0, $width, '---')), ...array_map(fn ($r) => $line($pad($r)), $rows)]);
    }

    /** Inline content of a node on one line. */
    private function text(DOMNode $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCKS, true)
                ? ' ' . $this->text($child) . ' '
                : $this->inline($child);
        }

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function inline(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) { return (string) preg_replace('/\s+/', ' ', (string) $node->nodeValue); }
        if (!$node instanceof DOMElement) { return ''; }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::SKIP, true) || $tag === 'img') { return ''; }
        if ($tag === 'br') { return ' '; }
        $inner = '';
        foreach ($node->childNodes as $child) { $inner .= $this->inline($child); }
        $wrap = function (string $mark, string $end = '') use ($inner): string {
            $trimmed = trim($inner);
            if ($trimmed === '') { return $inner; }
            // Spaces stay outside the marks, or « ** bold** » stays unread.
            $lead = str_starts_with($inner, ' ') ? ' ' : '';
            $tail = str_ends_with($inner, ' ') ? ' ' : '';
            return $lead . $mark . $trimmed . ($end !== '' ? $end : $mark) . $tail;
        };

        return match ($tag) {
            'strong', 'b' => $wrap('**'),
            'em', 'i' => $wrap('*'),
            'u', 'ins' => $wrap('<u>', '</u>'),
            's', 'strike', 'del' => $wrap('~~'),
            'mark' => $wrap('=='),
            'code' => $wrap('`'),
            'a' => ($href = trim($node->getAttribute('href'))) !== '' && !str_starts_with(strtolower($href), 'javascript:') && trim($inner) !== ''
                ? '[' . trim($inner) . '](' . $href . ')'
                : $inner,
            // Word's HTML says bold and italic with styles, not tags.
            default => $this->styled($node->getAttribute('style'), $wrap, $inner),
        };
    }

    private function styled(string $style, callable $wrap, string $inner): string
    {
        $style = strtolower(str_replace(' ', '', $style));
        if ($style === '') { return $inner; }
        if (preg_match('/font-weight:(bold|[6-9]00)/', $style)) { return $wrap('**'); }
        if (str_contains($style, 'font-style:italic')) { return $wrap('*'); }
        if (str_contains($style, 'text-decoration:underline')) { return $wrap('<u>', '</u>'); }
        if (str_contains($style, 'text-decoration:line-through')) { return $wrap('~~'); }

        return $inner;
    }
}
