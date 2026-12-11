<?php
/**
 * Swiss / Anthropic Modern Editorial A4 Guide Template.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$accentHex = (string) ($t['accent'] ?? '#fa5d19');
// A CSS string inside <style>: quotes and backslashes escaped, and "<" written \3c so a
// title holding </style> cannot close the style element.
$css = static fn(string $text): string => '"' . str_replace('<', '\\3c ', addcslashes(str_replace(["\r", "\n"], ' ', $text), "\"\\")) . '"';
$shown = array_filter($doc['steps'], static fn(array $s): bool => !isset($s['layout']['in']));
$last = $doc['steps'] === [] ? null : $doc['steps'][array_key_last($doc['steps'])];
$count = count($doc['steps']);
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/editorial-tokens.php'; ?>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page {
        size: A4;
        margin: 22mm 18mm 19mm;
        @top-left { content: <?= $css($doc['title']) ?>; font: 400 7.6pt Inter, "DejaVu Sans", sans-serif; color: #73726c; border-bottom: 0.45pt solid #e6e3dc; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @top-center { content: ""; border-bottom: 0.45pt solid #e6e3dc; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @top-right { content: <?= $css(mb_strtoupper((string) $doc['company'], 'UTF-8')) ?>; font: 600 7pt Inter, "DejaVu Sans", sans-serif; letter-spacing: 0.08em; color: <?= $e($accentHex) ?>; border-bottom: 0.45pt solid #e6e3dc; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @bottom-left { content: <?= $css($doc['company'] . '  ·  DemoBox') ?>; font: 400 7.4pt Inter, "DejaVu Sans", sans-serif; color: #73726c; border-top: 0.45pt solid #e6e3dc; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
        @bottom-center { content: ""; border-top: 0.45pt solid #e6e3dc; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
        @bottom-right { content: counter(page, decimal-leading-zero) " / " counter(pages, decimal-leading-zero); font: 500 7.6pt Inter, "DejaVu Sans", sans-serif; font-variant-numeric: tabular-nums; color: #3d3d3a; border-top: 0.45pt solid #e6e3dc; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
    }
    @page cover { margin: 0; @top-left { content: none; border-bottom: none; } @top-center { content: none; border-bottom: none; } @top-right { content: none; border-bottom: none; } @bottom-left { content: none; border-top: none; } @bottom-center { content: none; border-top: none; } @bottom-right { content: none; border-top: none; } }

    body { font-size: 9.5pt; line-height: 1.64; color: var(--ink-1); }

    /* Architectural Editorial Cover */
    .cover { page: cover; position: relative; height: 297mm; width: 210mm; overflow: hidden; color: var(--ink-1); background: var(--warm); break-after: page; }
    .cover::before { content: ""; position: absolute; left: 0; top: 0; right: 0; height: 2.5mm; background: var(--accent); }
    .cover .head { position: absolute; left: 18mm; right: 18mm; top: 18mm; display: flex; align-items: center; justify-content: space-between; }
    .cover .brand { display: flex; align-items: center; gap: 3.5mm; }
    .cover .logo { max-height: 11mm; max-width: 38mm; width: auto; height: auto; object-fit: contain; }
    .cover .company-top { font: 600 9.5pt var(--font-sans); color: var(--ink-1); }
    .cover .doc-tag { font: 600 7.5pt var(--font-sans); letter-spacing: 0.14em; text-transform: uppercase; color: var(--ink-3); }
    .cover .titles { position: absolute; left: 18mm; right: 18mm; top: 48mm; display: grid; gap: 4.5mm; }
    .cover .kicker { font: 600 8pt var(--font-sans); letter-spacing: 0.14em; text-transform: uppercase; color: var(--accent); }
    .cover h1 { margin: 0; font-family: var(--font-serif); font-weight: 400; font-size: 34pt; line-height: 1.08; letter-spacing: -0.028em; color: var(--ink-1); max-width: 165mm; }
    .cover .lead { margin: 0; max-width: 145mm; font-size: 10.5pt; line-height: 1.58; color: var(--ink-2); }
    .cover .hero { position: absolute; left: 18mm; right: 18mm; bottom: 30mm; display: flex; justify-content: center; }
    .cover .hero .tilt { border-radius: 3mm; overflow: hidden; border: 0.6pt solid var(--hairline); box-shadow: 0 24px 54px -20px rgba(20,20,19,.16); zoom: .34; }
    .cover .foot { position: absolute; left: 18mm; right: 18mm; bottom: 13mm; display: flex; justify-content: space-between; font-size: 8.4pt; color: var(--ink-3); border-top: 0.5pt solid var(--stroke); padding-top: 4mm; }
    .cover .foot strong { color: var(--ink-1); font-weight: 600; }

    /* Minimalist Hairline Sommaire */
    .contents { margin: 0 0 10mm; padding: 0 0 6mm; border-bottom: 0.6pt solid var(--hairline); break-inside: avoid; <?= $count > 12 ? 'break-after: page;' : '' ?> }
    .contents h2 { font-family: var(--font-sans); font-size: 7.2pt; font-weight: 600; text-transform: uppercase; letter-spacing: 0.14em; color: var(--ink-3); margin: 0 0 4mm; }
    .contents ol { list-style: none; padding: 0; margin: 0; display: grid; grid-template-columns: repeat(<?= $count >= 4 ? 2 : 1 ?>, minmax(0, 1fr)); gap: 2mm 10mm; }
    .contents li { break-inside: avoid; }
    .contents a { color: var(--ink-1); text-decoration: none; display: flex; align-items: baseline; gap: 3mm; font-size: 9pt; }
    .contents .n { font-family: var(--font-serif); color: var(--accent); font-weight: 500; font-variant-numeric: tabular-nums; min-width: 6mm; font-size: 9.2pt; }

    /* Asymmetric Editorial Steps */
    .step { display: grid; grid-template-columns: 16mm minmax(0, 1fr); gap: 0 7mm; break-inside: avoid; margin: 0 0 8mm; padding-top: 6mm; border-top: 0.5pt solid var(--hairline); }
    .step:first-of-type { border-top: none; padding-top: 0; }
    .step .rail { padding-top: 0.5mm; }
    .step .num { display: block; font-family: var(--font-serif); font-size: 18pt; font-weight: 400; line-height: 1; color: var(--accent); font-variant-numeric: tabular-nums; }
    .step .content { min-width: 0; }
    .step h3 { font-family: var(--font-serif); font-weight: 500; font-size: 14.5pt; line-height: 1.2; letter-spacing: -0.015em; margin: 0 0 2.5mm; color: var(--ink-1); }
    .step p { margin: 0 0 4.5mm; color: var(--ink-2); }
    .step .staged { width: 148mm; height: 92.5mm; border-radius: 2.5mm; border: 0.6pt solid var(--hairline); overflow: hidden; line-height: 0; }
    .step .staged .scene { transform: scale(0.3496); transform-origin: top left; }

    .end { break-inside: avoid; margin-top: 8mm; padding-top: 6mm; border-top: 0.6pt solid var(--stroke); display: grid; grid-template-columns: 16mm minmax(0, 1fr); gap: 0 7mm; }
    .end .rail { font: 600 7pt var(--font-sans); letter-spacing: 0.12em; text-transform: uppercase; color: var(--accent); padding-top: 2pt; }
    .end p { margin: 0; font-family: var(--font-serif); font-size: 11pt; line-height: 1.55; color: var(--ink-1); }
</style>
</head>
<body>
<section class="cover">
    <div class="head">
        <div class="brand">
            <?php if ($doc['logo'] !== null): ?><img class="logo" src="<?= $e($doc['logo']) ?>" alt=""><?php endif; ?>
            <span class="company-top"><?= $e($doc['company']) ?></span>
        </div>
        <span class="doc-tag"><?= sprintf('%02d', $count) ?> étape<?= $count > 1 ? 's' : '' ?></span>
    </div>
    <div class="titles">
        <span class="kicker">Guide pas à pas</span>
        <h1><?= $e($doc['title']) ?></h1>
        <?php if (trim((string) $doc['introduction']) !== ''): ?>
            <p class="lead"><?= $e($doc['introduction']) ?></p>
        <?php endif; ?>
    </div>
    <?php if ($last !== null && $last['image'] !== null): $s = $last; $s['layout'] = ['kind' => 'full']; $empty = false; ?>
        <div class="hero"><div class="tilt"><?php include __DIR__ . '/scene.php'; ?></div></div>
    <?php endif; ?>
    <div class="foot"><strong><?= $e($doc['company']) ?></strong><span><?= $e($doc['date']) ?> · DemoBox</span></div>
</section>

<?php if ($count > 1): ?>
<section class="contents">
    <h2>Sommaire</h2>
    <ol>
        <?php foreach ($doc['steps'] as $s): ?>
            <li><a href="#step-<?= (int) $s['number'] ?>"><span class="n"><?= sprintf('%02d', (int) $s['number']) ?></span><span><?= $e($s['title']) ?></span></a></li>
        <?php endforeach; ?>
    </ol>
</section>
<?php endif; ?>

<?php foreach ($shown as $s): $empty = false;
    $group = $s['layout']['group'] ?? [$s['number']]; ?>
    <article class="step" id="step-<?= (int) $s['number'] ?>">
        <div class="rail">
            <span class="num"><?= sprintf('%02d', (int) $s['number']) ?></span>
        </div>
        <div class="content">
            <?php foreach ($group as $n): $m = $doc['steps'][$n] ?? null; if ($m === null) { continue; } ?>
                <h3><?= $e($m['title']) ?></h3>
                <?php if (trim((string) $m['comment']) !== ''): ?><p><?= $e($m['comment']) ?></p><?php endif; ?>
            <?php endforeach; ?>
            <?php if ($s['image'] !== null || ($s['before'] ?? null) !== null): ?>
                <div class="staged"><?php include __DIR__ . '/scene.php'; ?></div>
            <?php endif; ?>
        </div>
    </article>
<?php endforeach; ?>

<?php if (trim((string) $doc['conclusion']) !== ''): ?>
    <section class="end">
        <div class="rail">Fin</div>
        <p><?= $e($doc['conclusion']) ?></p>
    </section>
<?php endif; ?>
</body>
</html>
