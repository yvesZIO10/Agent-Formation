<?php
/**
 * Swiss / Anthropic Modern Editorial SOP Procedure PDF Template (A4).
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
$statusText = $doc['version_label'] . ($doc['is_published'] ? ' · Publié' : ($doc['version_label'] !== 'Brouillon' ? ' · Brouillon' : ''));
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/editorial-tokens.php'; ?>
<style>
    @page {
        size: A4;
        margin: 22mm 18mm 19mm;
        @top-left {
            content: <?= $cssStr($headTitle) ?>;
            font: 400 7.6pt Inter, "DejaVu Sans", sans-serif;
            color: #73726c;
            border-bottom: 0.45pt solid #e6e3dc;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @top-center {
            content: "";
            border-bottom: 0.45pt solid #e6e3dc;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @top-right {
            content: <?= $cssStr(mb_strtoupper($doc['company'], 'UTF-8')) ?>;
            font: 600 7pt Inter, "DejaVu Sans", sans-serif;
            letter-spacing: 0.08em;
            color: <?= $e($accentHex) ?>;
            border-bottom: 0.45pt solid #e6e3dc;
            padding-bottom: 5pt;
            margin-bottom: 9pt;
            vertical-align: bottom;
        }
        @bottom-left {
            content: <?= $cssStr($doc['company'] . '  ·  ' . $doc['version_label'] . '  ·  DemoBox') ?>;
            font: 400 7.4pt Inter, "DejaVu Sans", sans-serif;
            color: #73726c;
            border-top: 0.45pt solid #e6e3dc;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
        @bottom-center {
            content: "";
            border-top: 0.45pt solid #e6e3dc;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
        @bottom-right {
            content: counter(page, decimal-leading-zero) " / " counter(pages, decimal-leading-zero);
            font: 500 7.6pt Inter, "DejaVu Sans", sans-serif;
            font-variant-numeric: tabular-nums;
            color: #3d3d3a;
            border-top: 0.45pt solid #e6e3dc;
            padding-top: 5pt;
            margin-top: 6pt;
            vertical-align: top;
        }
    }
    @page :first {
        margin-top: 14mm;
        @top-left { content: none; border-bottom: none; }
        @top-center { content: none; border-bottom: none; }
        @top-right { content: none; border-bottom: none; }
    }

    /* Editorial Masthead — refined warm alabaster architectural plate, zero stacked boxes */
    .sop-masthead {
        background: var(--warm);
        border-top: 2pt solid var(--accent);
        border-bottom: 0.6pt solid var(--hairline);
        padding: 13pt 16pt 13pt;
        margin: 0 0 15pt;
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
        gap: 7pt;
        min-width: 0;
    }
    .sop-logo {
        max-height: 19pt;
        max-width: 72pt;
        width: auto;
        height: auto;
        object-fit: contain;
    }
    .sop-company {
        font-size: 8.6pt;
        font-weight: 600;
        color: var(--ink-1);
        letter-spacing: -0.01em;
    }
    .sop-docmeta {
        font-size: 7.5pt;
        font-weight: 500;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: var(--ink-3);
        font-variant-numeric: tabular-nums;
    }
    .sop-docmeta .status {
        color: <?= $doc['is_published'] ? 'var(--success)' : 'var(--accent)' ?>;
        font-weight: 600;
    }

    .sop-kicker {
        font-size: 7.2pt;
        font-weight: 600;
        letter-spacing: 0.14em;
        text-transform: uppercase;
        color: var(--accent);
        margin: 0 0 5pt;
    }

    .sop-title {
        margin: 0 0 9pt;
        font-family: var(--font-serif);
        font-size: 27pt;
        font-weight: 400;
        line-height: 1.09;
        letter-spacing: -0.026em;
        color: var(--ink-1);
    }

    .sop-objective {
        margin: 0 0 13pt;
        max-width: 94%;
        color: var(--ink-2);
        font-size: 10pt;
        line-height: 1.56;
    }

    /* Architectural Metadata Strip — pure hairlines, zero rounded boxes */
    .sop-meta-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        border-top: 0.5pt solid var(--stroke);
        padding-top: 8.5pt;
        margin-top: 4pt;
    }
    .sop-meta-strip[data-count="1"] { grid-template-columns: minmax(0, 1fr); }
    .sop-meta-strip[data-count="2"] { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sop-meta-strip[data-count="4"] { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .sop-meta-strip[data-count="5"] { grid-template-columns: repeat(5, minmax(0, 1fr)); }

    .sop-meta-cell {
        padding: 0 9pt;
        border-left: 0.5pt solid var(--hairline);
    }
    .sop-meta-cell:first-child {
        padding-left: 0;
        border-left: none;
    }
    .sop-meta-label {
        display: block;
        font-size: 6.7pt;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: var(--ink-3);
        margin-bottom: 2pt;
    }
    .sop-meta-value {
        display: block;
        font-size: 8.6pt;
        font-weight: 500;
        color: var(--ink-1);
        line-height: 1.35;
    }

    .sop-tags {
        margin: 9pt 0 0;
        padding-top: 7pt;
        border-top: 0.45pt solid var(--hairline);
        font-size: 7.5pt;
        color: var(--ink-3);
        letter-spacing: 0.02em;
    }
    .sop-tags span + span::before {
        content: "  ·  ";
        color: var(--ink-4);
    }

    /* Minimalist Architectural Directory (zero grey box) */
    .sop-toc {
        margin: 0 0 16pt;
        padding: 0 0 11pt;
        border-bottom: 0.6pt solid var(--hairline);
        break-inside: avoid;
    }
    .sop-toc-title {
        margin: 0 0 7pt;
        font-size: 7pt;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.14em;
        color: var(--ink-3);
    }
    .sop-toc-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 3.5pt 22pt;
    }
    .sop-toc-item a {
        display: flex;
        align-items: baseline;
        gap: 7pt;
        text-decoration: none;
        color: var(--ink-1);
        font-size: 8.6pt;
        line-height: 1.4;
    }
    .sop-toc-num {
        font-family: var(--font-serif);
        font-size: 9pt;
        font-weight: 500;
        font-variant-numeric: tabular-nums;
        color: var(--accent);
        min-width: 14pt;
    }

    /* Asymmetric Swiss 2-Column Editorial Sections (block flow + absolute left numeral rail for flawless print pagination) */
    .sop-section {
        position: relative;
        padding-left: 23mm;
        margin: 0 0 11pt;
        padding-top: 9pt;
        border-top: 0.5pt solid var(--hairline);
    }
    .sop-section:first-child {
        border-top: none;
        padding-top: 0;
    }
    .sop-section:first-child .sop-rail {
        top: 1pt;
    }
    .sop-section:has(.pdf-diagram),
    .sop-section:has(.pdf-checklist) {
        break-inside: avoid;
    }
    .sop-rail {
        position: absolute;
        left: 0;
        top: 10pt;
        width: 16mm;
        break-after: avoid;
    }
    .sop-section-num {
        display: block;
        font-family: var(--font-serif);
        font-size: 17pt;
        font-weight: 400;
        line-height: 1;
        letter-spacing: -0.02em;
        font-variant-numeric: tabular-nums;
        color: var(--accent);
    }
    .sop-section-body {
        min-width: 0;
    }
    .sop-section-title {
        margin: 0 0 8pt;
        font-family: var(--font-serif);
        font-size: 15pt;
        font-weight: 500;
        line-height: 1.18;
        letter-spacing: -0.016em;
        color: var(--ink-1);
        break-after: avoid;
    }

    /* Refined Editorial Colophon */
    .sop-colophon {
        margin-top: 18pt;
        padding-top: 8pt;
        border-top: 0.5pt solid var(--hairline);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12pt;
        font-size: 7.5pt;
        color: var(--ink-3);
        break-inside: avoid;
    }
</style>
</head>
<body>
    <section class="sop-masthead">
        <header class="sop-topbar">
            <div class="sop-brand">
                <?php if (!empty($doc['logo'])): ?>
                    <img class="sop-logo" src="<?= $e($doc['logo']) ?>" alt="">
                <?php endif; ?>
                <span class="sop-company"><?= $e($doc['company']) ?></span>
            </div>
            <div class="sop-docmeta">
                <span class="status"><?= $e($statusText) ?></span>
                <span> · <?= $e($doc['date']) ?></span>
            </div>
        </header>

        <p class="sop-kicker"><?= $e($doc['kicker']) ?></p>
        <h1 class="sop-title"><?= $e($doc['title']) ?></h1>

        <?php if ($doc['objective'] !== ''): ?>
            <p class="sop-objective"><?= $e($doc['objective']) ?></p>
        <?php endif; ?>

        <?php if ($doc['meta_cards'] !== []): ?>
            <div class="sop-meta-strip" data-count="<?= count($doc['meta_cards']) ?>" aria-label="Métadonnées">
                <?php foreach ($doc['meta_cards'] as $card): ?>
                    <div class="sop-meta-cell">
                        <span class="sop-meta-label"><?= $e($card['label']) ?></span>
                        <span class="sop-meta-value"><?= $e($card['value']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($doc['tags'] !== []): ?>
            <div class="sop-tags">
                <?php foreach ($doc['tags'] as $tag): ?>
                    <span><?= $e($tag) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($showToc): ?>
        <nav class="sop-toc" aria-label="Sommaire">
            <p class="sop-toc-title">Sommaire</p>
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
                <div class="sop-rail">
                    <span class="sop-section-num"><?= sprintf('%02d', $sec['number']) ?></span>
                </div>
                <div class="sop-section-body">
                    <h2 class="sop-section-title"><?= $e($sec['heading']) ?></h2>
                    <div class="pdf-prose">
                        <?= $sec['html'] ?>
                    </div>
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
