<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Pdf;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * Encoding & Markdown utilities for the DemoBox Studio PDF Engine:
 * - Fixes HTML double-encoding (`&amp;`, `&gt;`, `&lt;`, `&quot;`, `&#39;`, `&nbsp;`, numeric entities)
 *   outside code fences & inline code spans so saved TipTap drafts never leak raw entities into PDFs.
 * - Converts full GFM Markdown (headings, bold/italic, bullet/ordered lists, checklists, tables,
 *   blockquotes, code blocks, inline images, and Mermaid flowcharts) into clean, print-ready HTML.
 */
final class PdfText
{
    /**
     * Decodes stray HTML entities (including double-encoded `&amp;amp;`) outside fenced code blocks
     * while preserving clean UTF-8 characters (French accents, `€`, `→`, `« »`, typography).
     */
    public static function decodeEntities(string $text): string
    {
        if ($text === '' || !str_contains($text, '&')) {
            return self::normalizeUtf8($text);
        }

        // Split by fenced code blocks (``` ... ```) so literal code samples stay untouched.
        $parts = preg_split('/(```[\s\S]*?```)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return self::normalizeUtf8(self::decodePlain($text));
        }

        $out = '';
        foreach ($parts as $idx => $part) {
            if ($idx % 2 === 1) {
                // Inside a fenced block: decode ONLY mermaid blocks (TipTap may encode `>` inside mermaid!).
                if (preg_match('/\A```mermaid\b/i', $part) === 1) {
                    $out .= self::decodePlain($part);
                } else {
                    $out .= $part;
                }
                continue;
            }
            // Outside fenced blocks: also preserve inline `code` spans untouched.
            $inlineParts = preg_split('/(`[^`\n]+`)/u', $part, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (!is_array($inlineParts)) {
                $out .= self::decodePlain($part);
                continue;
            }
            foreach ($inlineParts as $iIdx => $iPart) {
                $out .= ($iIdx % 2 === 1) ? $iPart : self::decodePlain($iPart);
            }
        }

        return self::normalizeUtf8($out);
    }

    /**
     * Decodes a plain string (title, metadata field, heading, caption) cleanly to UTF-8.
     */
    public static function cleanPlain(string $text): string
    {
        return trim(self::normalizeUtf8(self::decodePlain($text)));
    }

    /**
     * French micro-typography: non-breaking spaces inside guillemets (`« … »`).
     */
    public static function frenchTypography(string $text): string
    {
        return str_replace(['« ', ' »'], ["«\u{A0}", "\u{A0}»"], $text);
    }

    /**
     * Converts Markdown (including GFM tables, checklists, blockquotes, code blocks, local images,
     * and ```mermaid diagrams) into safe, styled HTML for Chromium editorial PDF printing.
     *
     * @param ?callable(string): ?string $imageResolver Maps relative capture/asset URLs to `data:image/...` URIs.
     */
    public static function markdownToEditorialHtml(string $markdown, ?callable $imageResolver = null): string
    {
        // Strip hidden presentation slide-deck metadata blocks so they never leak as escaped text in PDFs.
        $stripped = preg_replace('/\n?<!--\s*slides-deck:v1\s*\n[\s\S]*?(?:\n-->|$)\s*/u', "\n", $markdown) ?? $markdown;
        $clean = str_replace(["\r\n", "\r"], "\n", self::decodeEntities($stripped));
        $clean = trim($clean);
        if ($clean === '') {
            return '';
        }

        // Extract Napkin-style ```visual blocks BEFORE CommonMark so Chromium renders them as crisp vector SVGs.
        $visualPlaceholders = [];
        $clean = preg_replace_callback(
            '/```visual\s*\n([\s\S]*?)```/i',
            static function (array $m) use (&$visualPlaceholders, $imageResolver): string {
                $rawJson = trim($m[1]);
                if ($rawJson === '') {
                    return '';
                }
                $decoded = json_decode($rawJson, true);
                if (!is_array($decoded)) {
                    $decoded = json_decode(self::decodePlain($rawJson), true);
                }
                if (is_array($decoded)) {
                    // Resolve any embedded relative image elements inside atomic canvas visuals to offline data URIs.
                    if ($imageResolver !== null && isset($decoded['elements']) && is_array($decoded['elements'])) {
                        foreach ($decoded['elements'] as $ei => $el) {
                            if (
                                is_array($el)
                                && ($el['type'] ?? '') === 'image'
                                && is_string($el['src'] ?? null)
                                && $el['src'] !== ''
                                && !str_starts_with($el['src'], 'data:image/')
                            ) {
                                $resolved = $imageResolver($el['src']);
                                $decoded['elements'][$ei]['src'] = ($resolved !== null && $resolved !== '') ? $resolved : '';
                            }
                        }
                    }
                    $encodedJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (is_string($encodedJson) && $encodedJson !== '') {
                        $rawJson = $encodedJson;
                    }
                }
                $idx = count($visualPlaceholders);
                $token = "DEMOBOXVISUALBLOCK{$idx}TOKEN";
                $visualPlaceholders[$token] = base64_encode($rawJson);

                return "\n\n{$token}\n\n";
            },
            $clean,
        ) ?? $clean;

        // Extract Mermaid blocks BEFORE CommonMark so they become clean `.mermaid-source` figure cards.
        $mermaidPlaceholders = [];
        $clean = preg_replace_callback(
            '/```mermaid\s*\n([\s\S]*?)```/i',
            static function (array $m) use (&$mermaidPlaceholders): string {
                $idx = count($mermaidPlaceholders);
                $token = "DEMOBOXMERMAIDBLOCK{$idx}TOKEN";
                $mermaidPlaceholders[$token] = trim($m[1]);

                return "\n\n{$token}\n\n";
            },
            $clean,
        ) ?? $clean;

        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 24,
        ]);

        $html = (string) $converter->convert($clean);

        // Replace Visual tokens with vector figure containers rendered offline in headless Chromium.
        foreach ($visualPlaceholders as $token => $b64Json) {
            $safeB64 = htmlspecialchars($b64Json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $figure = '<figure class="pdf-diagram pdf-visual"><div class="pdf-visual-source" data-visual="' . $safeB64 . '"></div></figure>';
            $html = str_replace(["<p>{$token}</p>", $token], $figure, $html);
        }

        // Replace Mermaid tokens with vector figure containers rendered offline by demo-browser's mermaid.min.js
        foreach ($mermaidPlaceholders as $token => $code) {
            $escaped = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $figure = '<figure class="pdf-diagram"><div class="mermaid-source" data-mermaid="' . $escaped . '"></div></figure>';
            $html = str_replace(["<p>{$token}</p>", $token], $figure, $html);
        }

        // Upgrade GFM task list checkboxes (<input disabled="" type="checkbox">) into crisp SVG print checkboxes!
        $checkedSvg = '<span class="pdf-check pdf-check-on" aria-hidden="true"><svg viewBox="0 0 14 14" width="13" height="13"><rect x="0.75" y="0.75" width="12.5" height="12.5" rx="3.2" fill="var(--accent)" stroke="var(--accent)" stroke-width="1.2"/><path d="M3.6 7.2L6.0 9.6L10.6 4.6" fill="none" stroke="#ffffff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>';
        $uncheckedSvg = '<span class="pdf-check" aria-hidden="true"><svg viewBox="0 0 14 14" width="13" height="13"><rect x="0.75" y="0.75" width="12.5" height="12.5" rx="3.2" fill="#ffffff" stroke="#a1a1aa" stroke-width="1.25"/></svg></span>';

        $html = preg_replace('/<input\b[^>]*\bchecked\b[^>]*>/i', $checkedSvg, $html) ?? $html;
        $html = preg_replace('/<input\b[^>]*type="checkbox"[^>]*>/i', $uncheckedSvg, $html) ?? $html;
        // Mark <ul> containing checkboxes as `.pdf-checklist` for refined card styling
        $html = preg_replace_callback(
            '/<ul>([\s\S]*?)<\/ul>/i',
            static function (array $m): string {
                if (str_contains($m[1], 'class="pdf-check')) {
                    return '<ul class="pdf-checklist">' . $m[1] . '</ul>';
                }

                return $m[0];
            },
            $html,
        ) ?? $html;

        // Resolve embedded local images into inline base64 data URIs; hide unresolvable remote URLs safely.
        $html = preg_replace_callback(
            '/<img\b([^>]*)\bsrc="([^"]+)"([^>]*)>/i',
            static function (array $m) use ($imageResolver): string {
                $src = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $alt = '';
                if (preg_match('/\balt="([^"]*)"/i', $m[1] . $m[3], $am) === 1) {
                    $alt = trim(html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                if (str_starts_with($src, 'data:image/')) {
                    $resolved = $src;
                } elseif ($imageResolver !== null) {
                    $resolved = $imageResolver($src);
                } else {
                    $resolved = null;
                }
                if ($resolved === null || $resolved === '') {
                    return '';
                }
                $safeSrc = htmlspecialchars($resolved, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $cap = $alt !== '' ? '<figcaption>' . htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</figcaption>' : '';

                return '<figure class="pdf-figure"><img src="' . $safeSrc . '" alt="' . htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $cap . '</figure>';
            },
            $html,
        ) ?? $html;

        // Unwrap <p><figure ...>...</figure></p> produced when an image was alone in a paragraph
        $html = preg_replace('/<p>\s*(<figure\b[\s\S]*?<\/figure>)\s*<\/p>/i', '$1', $html) ?? $html;

        return $html;
    }

    /**
     * The same Markdown as text alone, for the PDF made without Chromium: none of its signs, a line per item or row.
     */
    public static function markdownToPlain(string $markdown): string
    {
        $text = preg_replace_callback(
            '/```visual\s*\n([\s\S]*?)```/i',
            static function (array $m): string {
                $spec = json_decode(trim($m[1]), true);
                $title = is_array($spec) && is_string($spec['title'] ?? null) ? trim($spec['title']) : '';

                return "\n\n[Schéma visuel" . ($title !== '' ? " : {$title}" : '') . "]\n\n";
            },
            $markdown,
        ) ?? $markdown;
        $text = preg_replace('/```mermaid[\s\S]*?```/i', "\n\n[Diagramme]\n\n", $text) ?? $text;
        $html = self::markdownToEditorialHtml($text);
        $lists = [];
        $html = preg_replace_callback(
            '/<(\/?)(ol|ul|li)\b(?: start="(\d+)")?[^>]*>(?:\s*<p>)?/i',
            static function (array $m) use (&$lists): string {
                if ($m[1] !== '') {
                    if ($m[2] !== 'li') {
                        array_pop($lists);
                    }

                    return "\n";
                }
                if ($m[2] !== 'li') {
                    // The next number of an ordered list, null for one with bullets.
                    $lists[] = $m[2] === 'ol' ? (int) ($m[3] ?? 1) : null;

                    return "\n";
                }
                $last = array_key_last($lists);

                return $last === null || $lists[$last] === null ? '• ' : $lists[$last]++ . '. ';
            },
            $html,
        ) ?? $html;
        $html = preg_replace(
            ['/<span class="pdf-check pdf-check-on"[\s\S]*?<\/span>\s*/', '/<span class="pdf-check"[\s\S]*?<\/span>\s*/', '/<\/t[hd]>\s*<t[hd]\b[^>]*>/i', '/\s*<\/tr>\s*/i', '/<\/(?:p|h\d|table|blockquote|pre)>|<br\s*\/?>/i'],
            ['[x] ', '[ ] ', ' · ', "\n", "\n"],
            $html,
        ) ?? $html;
        $lines = array_map('trim', explode("\n", self::decodePlain(strip_tags($html))));

        return trim(preg_replace(['/^• (\[[x ]\] )/m', '/\n{2,}/'], ['$1', "\n"], implode("\n", $lines)) ?? '');
    }

    /**
     * Inlines the offline self-contained visual diagram renderer IIFE right before `</body>`
     * when the PDF HTML contains `.pdf-visual-source` blocks (zero overhead when absent).
     */
    public static function injectVisualRendererScript(string $html): string
    {
        if (!str_contains($html, 'pdf-visual-source')) {
            return $html;
        }
        static $cachedBundle = null;
        if ($cachedBundle === null) {
            $path = dirname(__DIR__, 4) . '/public/assets/visual-pdf-bundle.iife.js';
            $raw = is_readable($path) ? @file_get_contents($path) : false;
            $cachedBundle = is_string($raw) ? str_replace('</script', '<\/script', $raw) : '';
        }
        if ($cachedBundle === '') {
            return $html;
        }
        $tag = "\n<script>{$cachedBundle}</script>\n";
        $pos = stripos($html, '</body>');
        if ($pos !== false) {
            return substr($html, 0, $pos) . $tag . substr($html, $pos);
        }

        return $html . $tag;
    }

    private static function decodePlain(string $text): string
    {
        $prev = $text;
        for ($pass = 0; $pass < 3; $pass++) {
            $next = html_entity_decode($prev, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Replace non-breaking space from `&nbsp;` with normal space to avoid awkward line-wrapping glitches
            $next = str_replace("\u{00A0}", ' ', $next);
            if ($next === $prev) {
                break;
            }
            $prev = $next;
        }

        return $prev;
    }

    private static function normalizeUtf8(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $fixed = @mb_convert_encoding($text, 'UTF-8', 'UTF-8, Windows-1252, ISO-8859-1');
            if (is_string($fixed)) {
                $text = $fixed;
            }
        }
        // Strip non-printable control characters except tab, LF, CR
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
    }
}
