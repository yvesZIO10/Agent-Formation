<?php
/**
 * The A4 guide (retours d'essai du 10/11): a cover with the logo and the last screen in perspective, the contents,
 * the introduction, two staged steps a page (never cut), the conclusion. Numbered pages, the title above.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$accentHex = (string) ($t['accent'] ?? '#fa5d19');
$css = static fn(string $text): string => '"' . addcslashes(str_replace(["\r", "\n"], ' ', $text), "\"\\") . '"';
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
        margin: 22mm 16mm 20mm;
        @top-left { content: <?= $css($doc['title']) ?>; font: 500 8pt Inter, "DejaVu Sans", sans-serif; color: #71717a; border-bottom: 0.5pt solid #e4e4e7; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @top-center { content: ""; border-bottom: 0.5pt solid #e4e4e7; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @top-right { content: <?= $css($doc['company']) ?>; font: 600 8pt Inter, "DejaVu Sans", sans-serif; color: <?= $e($accentHex) ?>; border-bottom: 0.5pt solid #e4e4e7; padding-bottom: 5pt; margin-bottom: 9pt; vertical-align: bottom; }
        @bottom-left { content: <?= $css($doc['company'] . ' · DemoBox') ?>; font: 400 7.8pt Inter, "DejaVu Sans", sans-serif; color: #71717a; border-top: 0.5pt solid #e4e4e7; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
        @bottom-center { content: ""; border-top: 0.5pt solid #e4e4e7; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
        @bottom-right { content: "Page " counter(page) " / " counter(pages); font: 500 7.8pt Inter, "DejaVu Sans", sans-serif; color: #71717a; border-top: 0.5pt solid #e4e4e7; padding-top: 5pt; margin-top: 6pt; vertical-align: top; }
    }
    @page cover { margin: 0; @top-left { content: none; border-bottom: none; } @top-center { content: none; border-bottom: none; } @top-right { content: none; border-bottom: none; } @bottom-left { content: none; border-top: none; } @bottom-center { content: none; border-top: none; } @bottom-right { content: none; border-top: none; } }
    body { font-size: 10pt; line-height: 1.58; color: var(--ink-1); }
    .cover { page: cover; position: relative; height: 297mm; width: 210mm; overflow: hidden; color: #111113; background: #faf9f6; break-after: page; }
    .cover::before { content: ""; position: absolute; left: 0; top: 0; right: 0; height: 4mm; background: var(--accent); }
    .cover .head { position: absolute; left: 18mm; top: 18mm; display: flex; align-items: center; gap: 4mm; }
    .cover .logo { height: 13mm; background: #fff; border: 0.75pt solid #e4e4e7; border-radius: 3mm; padding: 2mm 3.5mm; }
    .cover .kicker { font: 700 8.5pt var(--font-sans); letter-spacing: .14em; text-transform: uppercase; color: var(--accent); }
    .cover .titles { position: absolute; left: 18mm; right: 18mm; top: 46mm; display: grid; gap: 4mm; }
    .cover h1 { margin: 0; font-family: var(--font-serif); font-weight: 600; font-size: 31pt; line-height: 1.12; letter-spacing: -0.02em; color: #111113; }
    .cover .count { display: inline-flex; width: fit-content; padding: 2mm 4.5mm; border-radius: 999pt; background: var(--accent-soft); border: 0.75pt solid var(--accent-border); color: var(--accent); font-size: 9.5pt; font-weight: 600; }
    .cover .hero { position: absolute; left: 18mm; right: 18mm; bottom: 32mm; display: flex; justify-content: center; }
    .cover .hero .tilt { border-radius: 4mm; overflow: hidden; border: 0.75pt solid #e4e4e7; box-shadow: 0 22px 48px -18px rgba(17,17,19,.18); zoom: .34; }
    .cover .foot { position: absolute; left: 18mm; right: 18mm; bottom: 14mm; display: flex; justify-content: space-between; font-size: 9pt; color: #71717a; border-top: 0.75pt solid #e4e4e7; padding-top: 4mm; }
    .cover .foot strong { color: #111113; font-weight: 600; }
    h2 { font-family: var(--font-serif); font-weight: 600; font-size: 16pt; line-height: 1.2; letter-spacing: -0.015em; margin: 0 0 4.5mm; color: var(--ink-1); }
    .contents { margin: 0 0 7mm; padding: 4.5mm 5.5mm; background: var(--ground); border: 0.75pt solid var(--hairline); border-radius: 3mm; break-inside: avoid; <?= $count > 12 ? 'break-after: page;' : '' ?> }
    .contents h2 { font-family: var(--font-sans); font-size: 8pt; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: var(--ink-3); margin: 0 0 3mm; }
    .contents ol { list-style: none; padding: 0; margin: 0; display: grid; grid-template-columns: repeat(<?= $count >= 4 ? 2 : 1 ?>, minmax(0, 1fr)); gap: 1.8mm 8mm; }
    .contents li { break-inside: avoid; padding: 1mm 0; }
    .contents a { color: inherit; text-decoration: none; display: flex; align-items: baseline; gap: 2.8mm; font-size: 9pt; }
    .contents .n { color: var(--accent); font-weight: 700; font-variant-numeric: tabular-nums; min-width: 6mm; font-size: 8.2pt; }
    .intro { margin-bottom: 7mm; padding: 4mm 5mm; background: var(--ground); border: 0.75pt solid var(--hairline); border-left: 2.5pt solid var(--accent); border-radius: 0 3mm 3mm 0; color: var(--ink-2); break-inside: avoid; }
    .intro h2 { font-size: 12.5pt; margin-bottom: 2mm; }
    .intro p { margin: 0; }
    .step { display: block; width: 100%; break-inside: avoid; margin: 0 0 7mm; padding-bottom: 5mm; border-bottom: 0.6pt solid var(--hairline); }
    .step:last-of-type { border-bottom: none; }
    .step .label { display: inline-block; padding: 0.8mm 2.5mm; border-radius: 2mm; background: var(--accent-soft); border: 0.6pt solid var(--accent-border); font: 700 7.5pt var(--font-sans); letter-spacing: 0.06em; color: var(--accent); margin-bottom: 2mm; }
    .step h3 { font-family: var(--font-serif); font-weight: 600; font-size: 14pt; line-height: 1.26; margin: 0 0 2mm; color: var(--ink-1); }
    .step p { margin: 0 0 3.5mm; color: var(--ink-2); }
    .step .staged { width: 154mm; height: 96.25mm; margin: 0 auto; border-radius: 3mm; border: 0.75pt solid var(--hairline); overflow: hidden; line-height: 0; }
    .step .staged .scene { transform: scale(0.3638); transform-origin: top left; }
    .end { break-before: avoid; margin-top: 4mm; padding: 4mm 5mm; background: var(--ground); border: 0.75pt solid var(--hairline); border-radius: 3mm; color: var(--ink-2); }
    .end h2 { font-size: 13pt; margin-bottom: 2mm; }
    .end p { margin: 0; }
</style>
</head>
<body>
<section class="cover">
    <div class="head">
        <?php if ($doc['logo'] !== null): ?><img class="logo" src="<?= $e($doc['logo']) ?>" alt=""><?php endif; ?>
    </div>
    <div class="titles">
        <span class="kicker">Guide pas à pas</span>
        <h1><?= $e($doc['title']) ?></h1>
        <div class="count"><?= $count ?> étape<?= $count > 1 ? 's' : '' ?></div>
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

<?php if (trim((string) $doc['introduction']) !== ''): ?>
    <section class="intro"><h2>Introduction</h2><p><?= $e($doc['introduction']) ?></p></section>
<?php endif; ?>

<?php foreach ($shown as $s): $empty = false;
    $group = $s['layout']['group'] ?? [$s['number']]; ?>
    <article class="step" id="step-<?= (int) $s['number'] ?>">
        <?php foreach ($group as $n): $m = $doc['steps'][$n] ?? null; if ($m === null) { continue; } ?>
            <span class="label">ÉTAPE <?= (int) $n ?></span>
            <h3><?= $e($m['title']) ?></h3>
            <?php if (trim((string) $m['comment']) !== ''): ?><p><?= $e($m['comment']) ?></p><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($s['image'] !== null || ($s['before'] ?? null) !== null): ?>
            <div class="staged"><?php include __DIR__ . '/scene.php'; ?></div>
        <?php endif; ?>
    </article>
<?php endforeach; ?>

<?php if (trim((string) $doc['conclusion']) !== ''): ?>
    <section class="end"><h2>Pour conclure</h2><p><?= $e($doc['conclusion']) ?></p></section>
<?php endif; ?>
</body>
</html>
