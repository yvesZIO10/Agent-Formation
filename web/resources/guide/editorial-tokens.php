<?php
/**
 * Shared DemoBox Swiss / Anthropic Editorial Print Design System.
 * Self-contained offline: embeds Source Serif 4 Variable woff2 from `public/assets/` alongside native Inter.
 *
 * @var string $accentHex  Brand Kit or DemoBox accent (#fa5d19)
 * @var callable $e        HTML escaper
 */
$accent = (isset($accentHex) && is_string($accentHex) && preg_match('/\A#[0-9a-f]{6}\z/i', $accentHex) === 1)
    ? strtolower($accentHex)
    : '#fa5d19';

// Locate self-hosted Source Serif 4 woff2 files (latin + latin-ext, normal + italic) for offline Chromium rendering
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
    --paper: #ffffff;
    --warm: #faf8f5;
    --warm-2: #f3f0ea;
    --ground: #faf8f5;
    --surface: #ffffff;
    --surface-2: #f3f0ea;
    --ink-1: #141413;
    --ink-2: #3d3d3a;
    --ink-3: #73726c;
    --ink-4: #a3a199;
    --hairline: #e6e3dc;
    --stroke: #d4d0c7;
    --accent: <?= $e($accent) ?>;
    --accent-soft: color-mix(in srgb, <?= $e($accent) ?> 7%, #ffffff);
    --accent-border: color-mix(in srgb, <?= $e($accent) ?> 24%, #ffffff);
    --success: #15803d;
    --warning: #a16207;
    --font-sans: "Inter Variable", "Inter", "DejaVu Sans", system-ui, -apple-system, sans-serif;
    --font-serif: "Source Serif 4", "Source Serif 4 Variable", Georgia, "Liberation Serif", serif;
    --font-mono: "DejaVu Sans Mono", "Liberation Mono", ui-monospace, monospace;
}

*, *::before, *::after { box-sizing: border-box; }
html, body {
    margin: 0;
    padding: 0;
    background: var(--paper);
    color: var(--ink-1);
    font-family: var(--font-sans);
    font-size: 9.4pt;
    line-height: 1.66;
    font-feature-settings: "cv02", "cv03", "cv04", "cv11";
    -webkit-font-smoothing: antialiased;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}

/* Swiss / Anthropic Editorial Prose (zero stacked grey boxes!) */
.pdf-prose > *:first-child { margin-top: 0; }
.pdf-prose > *:last-child { margin-bottom: 0; }

.pdf-prose p {
    margin: 0 0 8.5pt;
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
    text-decoration-thickness: 0.6pt;
    text-decoration-color: var(--accent-border);
    text-underline-offset: 2pt;
}

.pdf-prose h3 {
    margin: 13pt 0 5pt;
    font-family: var(--font-sans);
    font-size: 10pt;
    font-weight: 600;
    color: var(--ink-1);
    letter-spacing: -0.01em;
    break-after: avoid;
}

.pdf-prose h4 {
    margin: 10pt 0 4pt;
    font-family: var(--font-sans);
    font-size: 9pt;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--ink-3);
    break-after: avoid;
}

/* Minimalist Unordered Lists (clean en-dash markers) */
.pdf-prose ul:not(.pdf-checklist) {
    list-style: none;
    margin: 0 0 10pt;
    padding: 0;
}
.pdf-prose ul:not(.pdf-checklist) > li {
    position: relative;
    padding-left: 14pt;
    margin-bottom: 4.5pt;
    color: var(--ink-2);
    break-inside: avoid;
}
.pdf-prose ul:not(.pdf-checklist) > li::before {
    content: "—";
    position: absolute;
    left: 0;
    top: 0;
    color: var(--accent);
    font-weight: 500;
}
.pdf-prose ul:not(.pdf-checklist) > li > p {
    margin: 0 0 3pt;
}

/* Editorial Timeline Ordered Steps (clean hairlines & outlined accent numerals — zero grey boxes) */
.pdf-prose ol {
    list-style: none;
    counter-reset: pdf-step;
    margin: 6pt 0 12pt;
    padding: 0;
    border-top: 0.5pt solid var(--hairline);
}
.pdf-prose ol > li {
    counter-increment: pdf-step;
    position: relative;
    padding: 8.5pt 4pt 8.5pt 28pt;
    margin: 0;
    border-bottom: 0.5pt solid var(--hairline);
    color: var(--ink-2);
    break-inside: avoid;
}
.pdf-prose ol > li::before {
    content: counter(pdf-step);
    position: absolute;
    left: 0;
    top: 8.5pt;
    width: 17pt;
    height: 17pt;
    border-radius: 50%;
    background: var(--paper);
    border: 0.9pt solid var(--accent);
    color: var(--accent);
    font-family: var(--font-sans);
    font-size: 8pt;
    font-weight: 600;
    line-height: 15.2pt;
    text-align: center;
    font-variant-numeric: tabular-nums;
}
.pdf-prose ol > li > p {
    margin: 0 0 3pt;
}
.pdf-prose ol > li > p:last-child {
    margin-bottom: 0;
}

/* Minimalist Hairline Print Checklists (zero outer grey box) */
.pdf-prose ul.pdf-checklist {
    list-style: none;
    margin: 4pt 0 10pt;
    padding: 0;
    border-top: 0.5pt solid var(--hairline);
}
.pdf-prose ul.pdf-checklist > li {
    position: relative;
    padding: 7pt 4pt 7pt 24pt;
    margin: 0;
    color: var(--ink-1);
    border-bottom: 0.5pt solid var(--hairline);
    break-inside: avoid;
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
    left: 0;
    top: 8pt;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

/* Editorial Pull-Quote Callout */
.pdf-prose blockquote {
    margin: 9pt 0 11pt;
    padding: 7pt 0 7pt 13pt;
    background: transparent;
    border: none;
    border-left: 1.8pt solid var(--accent);
    color: var(--ink-1);
    break-inside: avoid;
}
.pdf-prose blockquote p {
    color: var(--ink-1);
    font-family: var(--font-serif);
    font-size: 10.2pt;
    font-style: italic;
}
.pdf-prose blockquote p:last-child { margin-bottom: 0; }

/* Inline Code & Fenced Code Blocks */
.pdf-prose code {
    font-family: var(--font-mono);
    font-size: 8.2pt;
    background: var(--warm-2);
    color: var(--ink-1);
    padding: 1pt 3.5pt;
    border-radius: 2.5pt;
}
.pdf-prose pre,
.pdf-code {
    margin: 8pt 0 10pt;
    padding: 9pt 11pt;
    background: var(--warm);
    border-left: 1.5pt solid var(--stroke);
    border-radius: 2pt;
    overflow-x: hidden;
    white-space: pre-wrap;
    word-break: break-word;
    break-inside: avoid;
}
.pdf-prose pre code,
.pdf-code code {
    background: transparent;
    padding: 0;
    font-size: 8pt;
    line-height: 1.55;
}

/* Swiss Booktabs Editorial Tables (horizontal rules only) */
.pdf-prose table {
    width: 100%;
    border-collapse: collapse;
    margin: 9pt 0 12pt;
    font-size: 8.6pt;
    border-top: 1pt solid var(--ink-1);
    border-bottom: 1pt solid var(--ink-1);
}
.pdf-prose thead th {
    color: var(--ink-1);
    font-weight: 600;
    text-align: left;
    padding: 6.5pt 8pt 6.5pt 0;
    border-bottom: 0.7pt solid var(--ink-1);
}
.pdf-prose tbody td {
    padding: 6pt 8pt 6pt 0;
    color: var(--ink-2);
    border-bottom: 0.5pt solid var(--hairline);
    vertical-align: top;
}
.pdf-prose tbody tr:last-child td {
    border-bottom: none;
}

/* Architectural Editorial Plate for Mermaid Diagrams */
.pdf-diagram {
    margin: 9pt 0 11pt;
    padding: 14pt 14pt;
    background: var(--warm);
    border: 0.6pt solid var(--hairline);
    border-radius: 4pt;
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

/* Frameless Native Print Plate for Interactive Visual Diagrams */
.pdf-diagram.pdf-visual {
    margin: 10pt 0 12pt;
    padding: 2pt 0;
    background: transparent;
    border: none;
    border-radius: 0;
    text-align: center;
    break-inside: avoid;
}
.pdf-diagram.pdf-visual .pdf-visual-source {
    width: 100%;
    display: block;
}
.pdf-diagram.pdf-visual .pdf-visual-source > svg {
    width: 100%;
    height: auto;
    max-height: 155mm;
    display: block;
    margin: 0 auto;
}

/* Embedded Screenshot / Visual Figure */
.pdf-figure {
    margin: 10pt 0 12pt;
    padding: 7pt;
    background: var(--warm);
    border: 0.6pt solid var(--hairline);
    border-radius: 4pt;
    text-align: center;
    break-inside: avoid;
}
.pdf-figure img {
    display: block;
    max-width: 100%;
    max-height: 118mm;
    width: auto;
    height: auto;
    margin: 0 auto;
    border-radius: 2pt;
    border: 0.5pt solid var(--hairline);
}
.pdf-figure figcaption {
    margin-top: 6pt;
    font-size: 7.8pt;
    color: var(--ink-3);
    letter-spacing: 0.01em;
}

.pdf-prose hr {
    border: none;
    border-top: 0.6pt solid var(--hairline);
    margin: 12pt 0;
}
</style>
