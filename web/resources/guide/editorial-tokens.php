<?php
/**
 * Shared Claude-like DemoBox Editorial Print Design System (fonts + tokens + rich prose CSS).
 * Self-contained offline: embeds Source Serif 4 Variable woff2 from `public/assets/` alongside native Inter.
 *
 * @var string $accentHex  Brand Kit or DemoBox accent (#fa5d19)
 * @var callable $e        HTML escaper
 */
$accent = (isset($accentHex) && is_string($accentHex) && preg_match('/\A#[0-9a-f]{6}\z/i', $accentHex) === 1)
    ? strtolower($accentHex)
    : '#fa5d19';

// Locate self-hosted Source Serif 4 woff2 files (latin + latin-ext) for offline Chromium rendering
$fontCss = '';
$assetsDir = dirname(__DIR__, 2) . '/public/assets';
if (is_dir($assetsDir)) {
    static $cachedFontCss = null;
    if ($cachedFontCss === null) {
        $chunks = [];
        $patterns = [
            'latin-ext-normal' => [
                'glob' => 'source-serif-4-latin-ext-*-normal-*.woff2',
                'style' => 'normal',
                'range' => 'U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF',
            ],
            'latin-normal' => [
                'glob' => 'source-serif-4-latin-*-normal-*.woff2',
                'style' => 'normal',
                'range' => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
            ],
            'latin-italic' => [
                'glob' => 'source-serif-4-latin-*-italic-*.woff2',
                'style' => 'italic',
                'range' => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
            ],
        ];
        foreach ($patterns as $spec) {
            $matches = glob($assetsDir . '/' . $spec['glob']) ?: [];
            if ($matches !== [] && is_readable($matches[0])) {
                $raw = @file_get_contents($matches[0]);
                if (is_string($raw) && $raw !== '') {
                    $b64 = base64_encode($raw);
                    $style = $spec['style'];
                    $chunks[] = "@font-face { font-family: 'Source Serif 4'; font-style: {$style}; font-weight: 300 800; font-display: block; src: url('data:font/woff2;base64,{$b64}') format('woff2'); unicode-range: {$spec['range']}; }";
                }
            }
        }
        $cachedFontCss = implode("\n", $chunks);
    }
    $fontCss = $cachedFontCss;
}
?>
<style>
<?= $fontCss ?>

:root {
    --ground: #f7f7f8;
    --surface: #ffffff;
    --surface-2: #f2f3f5;
    --ink-1: #111113;
    --ink-2: #3f3f46;
    --ink-3: #71717a;
    --ink-4: #a1a1aa;
    --hairline: #e4e4e7;
    --stroke: #d4d4d8;
    --accent: <?= $e($accent) ?>;
    --accent-soft: color-mix(in srgb, <?= $e($accent) ?> 8%, #ffffff);
    --accent-border: color-mix(in srgb, <?= $e($accent) ?> 24%, #ffffff);
    --success: #15803d;
    --success-bg: #f0fdf4;
    --success-border: #bbf7d0;
    --warning: #b45309;
    --warning-bg: #fffbeb;
    --warning-border: #fde68a;
    --font-sans: "Inter Variable", "Inter", "DejaVu Sans", system-ui, -apple-system, sans-serif;
    --font-serif: "Source Serif 4", "Source Serif 4 Variable", Georgia, "Liberation Serif", serif;
    --font-mono: "DejaVu Sans Mono", "Liberation Mono", ui-monospace, monospace;
}

*, *::before, *::after { box-sizing: border-box; }
html, body {
    margin: 0;
    padding: 0;
    background: var(--surface);
    color: var(--ink-1);
    font-family: var(--font-sans);
    font-size: 9.75pt;
    line-height: 1.62;
    font-feature-settings: "cv02", "cv03", "cv04", "cv11";
    -webkit-font-smoothing: antialiased;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}

/* Editorial Prose Styling (Shared across SOPs, Docs, and Rich Guide Comments) */
.pdf-prose > *:first-child { margin-top: 0; }
.pdf-prose > *:last-child { margin-bottom: 0; }

.pdf-prose p {
    margin: 0 0 8pt;
    color: var(--ink-2);
    orphans: 3;
    widows: 3;
}

.pdf-prose strong {
    color: var(--ink-1);
    font-weight: 600;
}

.pdf-prose em {
    font-style: italic;
}

.pdf-prose a {
    color: var(--accent);
    text-decoration: underline;
    text-decoration-color: var(--accent-border);
    text-underline-offset: 2pt;
}

.pdf-prose h3 {
    margin: 12pt 0 5pt;
    font-family: var(--font-sans);
    font-size: 10.5pt;
    font-weight: 650;
    color: var(--ink-1);
    letter-spacing: -0.01em;
    break-after: avoid;
}

.pdf-prose h4 {
    margin: 10pt 0 4pt;
    font-family: var(--font-sans);
    font-size: 9.5pt;
    font-weight: 600;
    color: var(--ink-2);
    break-after: avoid;
}

/* Unordered lists with clean Claude-like accent dots */
.pdf-prose ul:not(.pdf-checklist) {
    list-style: none;
    margin: 0 0 10pt;
    padding: 0;
}
.pdf-prose ul:not(.pdf-checklist) > li {
    position: relative;
    padding-left: 13pt;
    margin-bottom: 4.5pt;
    color: var(--ink-2);
    break-inside: avoid;
}
.pdf-prose ul:not(.pdf-checklist) > li::before {
    content: "";
    position: absolute;
    left: 2pt;
    top: 6.2pt;
    width: 4pt;
    height: 4pt;
    border-radius: 50%;
    background: var(--accent);
}
.pdf-prose ul:not(.pdf-checklist) > li > p {
    margin: 0 0 3pt;
}

/* Ordered procedure steps with crisp circular number pills */
.pdf-prose ol {
    list-style: none;
    counter-reset: pdf-step;
    margin: 4pt 0 11pt;
    padding: 0;
}
.pdf-prose ol > li {
    counter-increment: pdf-step;
    position: relative;
    padding: 7pt 10pt 7pt 30pt;
    margin-bottom: 6pt;
    background: var(--ground);
    border: 0.75pt solid var(--hairline);
    border-radius: 7pt;
    color: var(--ink-2);
    break-inside: avoid;
}
.pdf-prose ol > li::before {
    content: counter(pdf-step);
    position: absolute;
    left: 9pt;
    top: 7.5pt;
    width: 15pt;
    height: 15pt;
    border-radius: 50%;
    background: var(--accent-soft);
    border: 0.75pt solid var(--accent-border);
    color: var(--accent);
    font-size: 8pt;
    font-weight: 700;
    line-height: 14pt;
    text-align: center;
}
.pdf-prose ol > li > p {
    margin: 0 0 3pt;
}
.pdf-prose ol > li > p:last-child {
    margin-bottom: 0;
}

/* Print Checklist Rows (from GFM `- [ ]` / `- [x]`) */
.pdf-prose ul.pdf-checklist {
    list-style: none;
    margin: 4pt 0 10pt;
    padding: 0;
    border: 0.75pt solid var(--hairline);
    border-radius: 7pt;
    overflow: hidden;
    background: var(--surface);
}
.pdf-prose ul.pdf-checklist > li {
    position: relative;
    padding: 6.5pt 10pt 6.5pt 27pt;
    margin: 0;
    color: var(--ink-1);
    border-bottom: 0.6pt solid var(--hairline);
    break-inside: avoid;
}
.pdf-prose ul.pdf-checklist > li:last-child {
    border-bottom: none;
}
.pdf-prose ul.pdf-checklist > li:nth-child(even) {
    background: var(--ground);
}
.pdf-prose ul.pdf-checklist > li > p {
    margin: 0 0 3pt;
    color: var(--ink-1);
}
.pdf-prose ul.pdf-checklist > li > p:last-child {
    margin-bottom: 0;
}
.pdf-check {
    position: absolute;
    left: 9pt;
    top: 7.2pt;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

/* Blockquote Callout */
.pdf-prose blockquote {
    margin: 8pt 0 10pt;
    padding: 8pt 12pt;
    background: var(--accent-soft);
    border: 0.75pt solid var(--accent-border);
    border-left: 2.5pt solid var(--accent);
    border-radius: 0 7pt 7pt 0;
    color: var(--ink-1);
    break-inside: avoid;
}
.pdf-prose blockquote p:last-child { margin-bottom: 0; }

/* Inline Code & Fenced Code Blocks */
.pdf-prose code {
    font-family: var(--font-mono);
    font-size: 8.4pt;
    background: var(--surface-2);
    color: var(--ink-1);
    padding: 1pt 4pt;
    border-radius: 3.5pt;
    border: 0.5pt solid var(--hairline);
}
.pdf-prose pre,
.pdf-code {
    margin: 8pt 0 10pt;
    padding: 9pt 11pt;
    background: var(--ground);
    border: 0.75pt solid var(--hairline);
    border-radius: 7pt;
    overflow-x: hidden;
    white-space: pre-wrap;
    word-break: break-word;
    break-inside: avoid;
}
.pdf-prose pre code,
.pdf-code code {
    background: transparent;
    border: none;
    padding: 0;
    font-size: 8.2pt;
    line-height: 1.5;
}

/* Clean Editorial Tables */
.pdf-prose table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    margin: 8pt 0 11pt;
    font-size: 8.8pt;
    border: 0.75pt solid var(--hairline);
    border-radius: 7pt;
    overflow: hidden;
}
.pdf-prose thead th {
    background: var(--ground);
    color: var(--ink-1);
    font-weight: 600;
    text-align: left;
    padding: 6.5pt 9pt;
    border-bottom: 0.75pt solid var(--stroke);
}
.pdf-prose tbody td {
    padding: 6pt 9pt;
    color: var(--ink-2);
    border-bottom: 0.6pt solid var(--hairline);
    vertical-align: top;
}
.pdf-prose tbody tr:last-child td {
    border-bottom: none;
}
.pdf-prose tbody tr:nth-child(even) td {
    background: #fafafa;
}

/* Framed Vector Mermaid Diagram Figure */
.pdf-diagram {
    margin: 8pt 0 10pt;
    padding: 11pt 12pt;
    background: var(--ground);
    border: 0.75pt solid var(--hairline);
    border-radius: 9pt;
    text-align: center;
    break-inside: avoid;
}
.pdf-diagram .mermaid-source {
    display: flex;
    justify-content: center;
    align-items: center;
}
.pdf-diagram .mermaid-source svg {
    max-width: 100%;
    height: auto;
    display: block;
    margin: 0 auto;
}

/* Embedded Screenshot / Visual Figure */
.pdf-figure {
    margin: 10pt 0 12pt;
    padding: 6pt;
    background: var(--ground);
    border: 0.75pt solid var(--hairline);
    border-radius: 9pt;
    text-align: center;
    break-inside: avoid;
}
.pdf-figure img {
    display: block;
    max-width: 100%;
    max-height: 120mm;
    width: auto;
    height: auto;
    margin: 0 auto;
    border-radius: 5pt;
    border: 0.5pt solid var(--hairline);
}
.pdf-figure figcaption {
    margin-top: 6pt;
    font-size: 8.2pt;
    color: var(--ink-3);
}

.pdf-prose hr {
    border: none;
    border-top: 0.75pt solid var(--hairline);
    margin: 12pt 0;
}
</style>
