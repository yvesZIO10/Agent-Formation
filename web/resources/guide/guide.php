<?php
/**
 * The A4 guide (retours d'essai du 10/11): a cover with the logo and the last screen in perspective, the contents,
 * the introduction, two staged steps a page (never cut), the conclusion. Numbered pages, the title above.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$css = static fn(string $text): string => '"' . addcslashes(str_replace(["\r", "\n"], ' ', $text), "\"\\") . '"';
$shown = array_filter($doc['steps'], static fn(array $s): bool => !isset($s['layout']['in']));
$last = $doc['steps'] === [] ? null : $doc['steps'][array_key_last($doc['steps'])];
$count = count($doc['steps']);
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page {
        size: A4;
        margin: 22mm 16mm 20mm;
        @top-left { content: <?= $css($doc['title']) ?>; font: 8.5pt Inter, "Segoe UI", sans-serif; color: #8a8a8a; }
        @top-right { content: <?= $css($doc['company']) ?>; font: 600 8.5pt Inter, "Segoe UI", sans-serif; color: <?= $e($t['accent']) ?>; }
        @bottom-right { content: "Page " counter(page) " / " counter(pages); font: 8.5pt Inter, "Segoe UI", sans-serif; color: #8a8a8a; }
    }
    @page cover { margin: 0; @top-left { content: none; } @top-right { content: none; } @bottom-right { content: none; } }
    body { font-size: 10.5pt; line-height: 1.55; }
    .cover { page: cover; position: relative; height: 297mm; width: 210mm; overflow: hidden; color: #fff; background: <?= $e($t['background']) ?>; break-after: page; }
    .cover .head { position: absolute; left: 18mm; top: 18mm; display: flex; align-items: center; gap: 4mm; }
    .cover .logo { height: 14mm; background: #fff; border-radius: 3mm; padding: 2mm 3mm; }
    .cover .kicker { font: 700 9pt Inter, "Segoe UI", sans-serif; letter-spacing: .14em; text-transform: uppercase; opacity: .85; }
    .cover .titles { position: absolute; left: 18mm; right: 18mm; top: 48mm; display: grid; gap: 4mm; }
    .cover h1 { margin: 0; font: 700 28pt/1.14 Inter, "Segoe UI", sans-serif; }
    .cover .count { font-size: 12pt; opacity: .85; }
    .cover .hero { position: absolute; left: 20mm; bottom: 34mm; perspective: 2400px; }
    .cover .hero .tilt { transform: rotateX(14deg) rotateY(-16deg) rotateZ(2deg); transform-origin: 50% 50%; zoom: .36; }
    .cover .hero .scene { background: transparent !important; }
    .cover .foot { position: absolute; left: 18mm; right: 18mm; bottom: 16mm; display: flex; justify-content: space-between; font-size: 9.5pt; border-top: 1px solid rgba(255,255,255,.35); padding-top: 4mm; }
    h2 { font: 700 17pt/1.2 Inter, "Segoe UI", sans-serif; margin: 0 0 5mm; }
    .contents { break-after: page; }
    .contents ol { list-style: none; padding: 0; margin: 0; columns: <?= $count > 24 ? 2 : 1 ?>; column-gap: 10mm; }
    .contents li { break-inside: avoid; padding: 1.6mm 0; border-bottom: 1px solid #eee; }
    .contents a { color: inherit; text-decoration: none; display: flex; gap: 3mm; }
    .contents .n { color: <?= $e($t['accent']) ?>; font-weight: 700; min-width: 8mm; }
    .intro { margin-bottom: 8mm; color: #444; }
    /* An inline block never breaks: a step and its capture stay on one page, never a stray letter below. */
    .step { display: inline-block; width: 100%; break-inside: avoid; margin: 0 0 7mm; }
    /* Written in capitals, not transformed: Chrome printed a stray first letter of a transformed label. */
    .step .label { display: block; font: 700 8pt Inter, "Segoe UI", sans-serif; color: <?= $e($t['accent']) ?>; margin-bottom: 1mm; }
    .step h3 { font: 700 13pt/1.3 Inter, "Segoe UI", sans-serif; margin: 1mm 0 1.5mm; }
    .step p { margin: 0 0 3mm; color: #555; }
    .step .staged { display: inline-block; border-radius: 3mm; overflow: hidden; line-height: 0; }
    .step .staged .scene { zoom: .38; }
    .end { break-before: avoid; margin-top: 4mm; color: #444; }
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
    <div class="foot"><strong><?= $e($doc['company']) ?></strong><span><?= $e($doc['date']) ?> · Agent-Formation</span></div>
</section>

<?php if ($count > 1): ?>
<section class="contents">
    <h2>Sommaire</h2>
    <ol>
        <?php foreach ($doc['steps'] as $s): ?>
            <li><a href="#step-<?= (int) $s['number'] ?>"><span class="n"><?= (int) $s['number'] ?></span><span><?= $e($s['title']) ?></span></a></li>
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
            <h3><span class="label">ÉTAPE <?= (int) $n ?></span><?= $e($m['title']) ?></h3>
            <?php if (trim((string) $m['comment']) !== ''): ?><p><?= $e($m['comment']) ?></p><?php endif; ?>
        <?php endforeach; ?>
        <div class="staged"><?php include __DIR__ . '/scene.php'; ?></div>
    </article>
<?php endforeach; ?>

<?php if (trim((string) $doc['conclusion']) !== ''): ?>
    <section class="end"><h2>Pour conclure</h2><p><?= $e($doc['conclusion']) ?></p></section>
<?php endif; ?>
</body>
</html>
