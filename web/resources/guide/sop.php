<?php
/**
 * Claude-like Editorial SOP Procedure PDF Template (A4).
 *
 * @var array{
 *   title: string,
 *   company: string,
 *   date: string,
 *   version_label: string,
 *   is_published: bool,
 *   kicker: string,
 *   objective: string,
 *   logo: ?string,
 *   accent: string,
 *   meta_cards: list<array{label: string, value: string}>,
 *   tags: list<string>,
 *   sections: list<array{number: int, id: string, heading: string, html: string}>,
 *   footer_note: string
 * } $doc
 * @var callable $e
 */
$accentHex = $doc['accent'];
$sectionCount = count($doc['sections']);
$showToc = $sectionCount >= 3;
$cssStr = static fn(string $text): string => '"' . addcslashes(str_replace(["\r", "\n"], ' ', $text), "\"\\") . '"';
$headTitle = mb_strlen($doc['title']) > 68 ? rtrim(mb_substr($doc['title'], 0, 67)) . '…' : $doc['title'];
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/editorial-tokens.php'; ?>
<style>
    @page {
        size: A4;
        margin: 22mm 15mm 19mm;
        @top-left {
            content: <?= $cssStr($headTitle) ?>;
            font: 500 8pt Inter, "DejaVu Sans", sans-serif;
            color: #71717a;
            border-bottom: 0.5pt solid #e4e4e7;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @top-center {
            content: "";
            border-bottom: 0.5pt solid #e4e4e7;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @top-right {
            content: <?= $cssStr($doc['company']) ?>;
            font: 600 8pt Inter, "DejaVu Sans", sans-serif;
            color: <?= $e($accentHex) ?>;
            border-bottom: 0.5pt solid #e4e4e7;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @bottom-left {
            content: <?= $cssStr($doc['company'] . ' · ' . $doc['version_label'] . ' · DemoBox') ?>;
            font: 400 7.8pt Inter, "DejaVu Sans", sans-serif;
            color: #71717a;
            border-top: 0.5pt solid #e4e4e7;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
        @bottom-center {
            content: "";
            border-top: 0.5pt solid #e4e4e7;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
        @bottom-right {
            content: "Page " counter(page) " / " counter(pages);
            font: 500 7.8pt Inter, "DejaVu Sans", sans-serif;
            color: #71717a;
            border-top: 0.5pt solid #e4e4e7;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
    }
    @page :first {
        margin-top: 12mm;
        @top-left { content: none; border-bottom: none; }
        @top-center { content: none; border-bottom: none; }
        @top-right { content: none; border-bottom: none; }
    }

    /* Executive Editorial Masthead (Page 1 — crisp, zero wasted empty cover!) */
    .sop-accent-bar {
        height: 3.5pt;
        width: 100%;
        background: var(--accent);
        border-radius: 2pt;
        margin-bottom: 13pt;
    }

    .sop-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12pt;
        margin-bottom: 16pt;
    }
    .sop-brand {
        display: flex;
        align-items: center;
        gap: 8pt;
        min-width: 0;
    }
    .sop-logo {
        max-height: 24pt;
        max-width: 88pt;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 4pt;
    }
    .sop-company {
        font-size: 10pt;
        font-weight: 600;
        color: var(--ink-1);
        letter-spacing: -0.01em;
    }
    .sop-badges {
        display: flex;
        align-items: center;
        gap: 6pt;
        flex: none;
    }
    .sop-pill {
        display: inline-flex;
        align-items: center;
        gap: 4pt;
        padding: 2.5pt 8pt;
        border-radius: 999pt;
        font-size: 7.8pt;
        font-weight: 600;
        letter-spacing: 0.01em;
        border: 0.75pt solid var(--hairline);
        background: var(--ground);
        color: var(--ink-2);
    }
    .sop-pill.published {
        background: var(--success-bg);
        border-color: var(--success-border);
        color: var(--success);
    }
    .sop-pill.draft {
        background: var(--warning-bg);
        border-color: var(--warning-border);
        color: var(--warning);
    }
    .sop-pill-dot {
        width: 4.5pt;
        height: 4.5pt;
        border-radius: 50%;
        background: currentColor;
    }

    .sop-kicker {
        font-size: 7.8pt;
        font-weight: 700;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        color: var(--accent);
        margin: 0 0 5pt;
    }
    .sop-title {
        margin: 0 0 12pt;
        font-family: var(--font-serif);
        font-size: 24pt;
        font-weight: 600;
        line-height: 1.14;
        letter-spacing: -0.02em;
        color: var(--ink-1);
    }

    .sop-objective {
        margin: 0 0 13pt;
        padding: 10pt 13pt;
        background: var(--ground);
        border: 0.75pt solid var(--hairline);
        border-left: 2.8pt solid var(--accent);
        border-radius: 0 8pt 8pt 0;
        color: var(--ink-1);
        font-size: 9.8pt;
        line-height: 1.55;
    }

    .sop-meta-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 7pt;
        margin: 0 0 11pt;
    }
    .sop-meta-grid[data-count="1"] { grid-template-columns: minmax(0, 1fr); }
    .sop-meta-grid[data-count="2"] { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sop-meta-grid[data-count="4"] { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .sop-meta-grid[data-count="5"] { grid-template-columns: repeat(6, minmax(0, 1fr)); }
    .sop-meta-grid[data-count="5"] .sop-meta-card:nth-child(-n+3) { grid-column: span 2; }
    .sop-meta-grid[data-count="5"] .sop-meta-card:nth-child(n+4) { grid-column: span 3; }
    .sop-meta-card {
        padding: 7pt 9.5pt;
        background: var(--surface);
        border: 0.75pt solid var(--hairline);
        border-radius: 7pt;
        break-inside: avoid;
    }
    .sop-meta-label {
        display: block;
        font-size: 7.2pt;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: var(--ink-3);
        margin-bottom: 2pt;
    }
    .sop-meta-value {
        display: block;
        font-size: 9pt;
        font-weight: 500;
        color: var(--ink-1);
        line-height: 1.35;
    }

    .sop-tags {
        display: flex;
        flex-wrap: wrap;
        gap: 5pt;
        margin: 0 0 14pt;
    }
    .sop-tag {
        padding: 2pt 7.5pt;
        border-radius: 999pt;
        background: var(--surface-2);
        color: var(--ink-2);
        font-size: 7.8pt;
        font-weight: 500;
    }

    /* Compact Inline Sommaire (2-column sleek directory — zero empty wasted TOC page!) */
    .sop-toc {
        margin: 0 0 18pt;
        padding: 10pt 12pt;
        background: var(--ground);
        border: 0.75pt solid var(--hairline);
        border-radius: 9pt;
        break-inside: avoid;
    }
    .sop-toc-title {
        margin: 0 0 7pt;
        font-size: 7.8pt;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: var(--ink-3);
    }
    .sop-toc-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 4.5pt 16pt;
    }
    .sop-toc-item a {
        display: flex;
        align-items: baseline;
        gap: 6.5pt;
        text-decoration: none;
        color: var(--ink-1);
        font-size: 8.8pt;
        line-height: 1.38;
    }
    .sop-toc-num {
        font-size: 7.8pt;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--accent);
        min-width: 14pt;
    }

    /* Structured Content Sections */
    .sop-section {
        margin: 0 0 14pt;
        padding-top: 2pt;
    }
    .sop-section:has(.pdf-diagram) {
        break-inside: avoid;
    }
    .sop-section-head {
        display: flex;
        align-items: center;
        gap: 8.5pt;
        margin: 0 0 8pt;
        padding-bottom: 5.5pt;
        border-bottom: 0.75pt solid var(--hairline);
        break-after: avoid;
    }
    .sop-section-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 21pt;
        height: 17pt;
        padding: 0 5.5pt;
        border-radius: 5pt;
        background: var(--accent-soft);
        border: 0.75pt solid var(--accent-border);
        color: var(--accent);
        font-size: 8pt;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        flex: none;
    }
    .sop-section-title {
        margin: 0;
        font-family: var(--font-serif);
        font-size: 14.5pt;
        font-weight: 600;
        line-height: 1.22;
        letter-spacing: -0.015em;
        color: var(--ink-1);
    }

    /* Colophon closing strip */
    .sop-colophon {
        margin-top: 18pt;
        padding-top: 9pt;
        border-top: 0.75pt solid var(--hairline);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12pt;
        font-size: 8pt;
        color: var(--ink-3);
        break-inside: avoid;
    }
</style>
</head>
<body>
    <div class="sop-accent-bar"></div>

    <header class="sop-topbar">
        <div class="sop-brand">
            <?php if (!empty($doc['logo'])): ?>
                <img class="sop-logo" src="<?= $e($doc['logo']) ?>" alt="">
            <?php endif; ?>
            <span class="sop-company"><?= $e($doc['company']) ?></span>
        </div>
        <div class="sop-badges">
            <span class="sop-pill <?= $doc['is_published'] ? 'published' : 'draft' ?>">
                <span class="sop-pill-dot"></span>
                <?= $e($doc['version_label']) ?><?= $doc['is_published'] ? ' · Publié' : ($doc['version_label'] !== 'Brouillon' ? ' · Brouillon' : '') ?>
            </span>
            <span class="sop-pill"><?= $e($doc['date']) ?></span>
        </div>
    </header>

    <p class="sop-kicker"><?= $e($doc['kicker']) ?></p>
    <h1 class="sop-title"><?= $e($doc['title']) ?></h1>

    <?php if ($doc['objective'] !== ''): ?>
        <div class="sop-objective"><?= $e($doc['objective']) ?></div>
    <?php endif; ?>

    <?php if ($doc['meta_cards'] !== []): ?>
        <section class="sop-meta-grid" data-count="<?= count($doc['meta_cards']) ?>" aria-label="Métadonnées">
            <?php foreach ($doc['meta_cards'] as $card): ?>
                <div class="sop-meta-card">
                    <span class="sop-meta-label"><?= $e($card['label']) ?></span>
                    <span class="sop-meta-value"><?= $e($card['value']) ?></span>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($doc['tags'] !== []): ?>
        <div class="sop-tags">
            <?php foreach ($doc['tags'] as $tag): ?>
                <span class="sop-tag">#<?= $e($tag) ?></span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($showToc): ?>
        <nav class="sop-toc" aria-label="Sommaire">
            <p class="sop-toc-title">Sommaire · <?= $sectionCount ?> sections</p>
            <ol class="sop-toc-list">
                <?php foreach ($doc['sections'] as $sec): ?>
                    <li class="sop-toc-item">
                        <a href="#<?= $e($sec['id']) ?>">
                            <span class="sop-toc-num"><?= sprintf('%02d', $sec['number']) ?></span>
                            <span><?= $e($sec['heading']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>

    <main>
        <?php foreach ($doc['sections'] as $sec): ?>
            <section class="sop-section" id="<?= $e($sec['id']) ?>">
                <div class="sop-section-head">
                    <span class="sop-section-badge"><?= sprintf('%02d', $sec['number']) ?></span>
                    <h2 class="sop-section-title"><?= $e($sec['heading']) ?></h2>
                </div>
                <div class="pdf-prose">
                    <?= $sec['html'] ?>
                </div>
            </section>
        <?php endforeach; ?>
    </main>

    <footer class="sop-colophon">
        <span><?= $e($doc['footer_note']) ?></span>
        <span><?= $e($doc['company']) ?> · <?= $e($doc['version_label']) ?> · <?= $e($doc['date']) ?></span>
    </footer>
</body>
</html>
