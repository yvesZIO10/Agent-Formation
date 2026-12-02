<?php
/**
 * The slides, 16:9 (retours d'essai du 10/11): a cover, then a slide a step, the staged capture large and the text
 * beside it. For a meeting or a classroom.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$accentHex = (string) ($t['accent'] ?? '#fa5d19');
$shown = array_filter($doc['steps'], static fn(array $s): bool => !isset($s['layout']['in']));
$total = count($doc['steps']);
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/editorial-tokens.php'; ?>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page { size: 1600px 900px; margin: 0; }
    .slide { width: 1600px; height: 900px; overflow: hidden; position: relative; break-after: page; background: #ffffff; }
    .slide:last-child { break-after: auto; }
    .cover { color: #111113; background: #faf9f6; display: flex; flex-direction: column; justify-content: center; padding: 0 120px; }
    .cover::before { content: ""; position: absolute; left: 0; top: 0; right: 0; height: 12px; background: var(--accent); }
    .cover .logo { position: absolute; left: 120px; top: 82px; height: 60px; background: #fff; border: 1px solid #e4e4e7; border-radius: 12px; padding: 10px 14px; }
    .cover .kicker { font: 700 20px/1 var(--font-sans); letter-spacing: .14em; text-transform: uppercase; color: var(--accent); }
    .cover h1 { font-family: var(--font-serif); font-weight: 600; font-size: 76px; line-height: 1.08; letter-spacing: -0.02em; margin: 22px 0 18px; max-width: 1200px; color: #111113; }
    .cover .meta { font-size: 24px; color: #52525b; }
    .step { display: flex; align-items: center; gap: 56px; padding: 0 70px; background: #ffffff; }
    .step .staged { flex: none; width: 1000px; height: 625px; border-radius: 18px; border: 1px solid #e4e4e7; overflow: hidden; }
    .step .staged .scene { zoom: .625; }
    .step .text { flex: 1; }
    .step .label { display: inline-block; padding: 6px 14px; border-radius: 8px; background: var(--accent-soft); border: 1px solid var(--accent-border); font: 700 17px/1 var(--font-sans); letter-spacing: 0.06em; color: var(--accent); margin-bottom: 18px; }
    .step h2 { font-family: var(--font-serif); font-weight: 600; font-size: 40px; line-height: 1.18; letter-spacing: -0.015em; margin: 0 0 16px; color: #111113; }
    .step p { font-size: 23px; line-height: 1.55; color: #52525b; margin: 0 0 22px; }
    .folio { position: absolute; right: 60px; bottom: 40px; font-size: 18px; color: #71717a; }
    .brand { position: absolute; left: 70px; bottom: 40px; font: 600 18px/1 var(--font-sans); color: var(--accent); }
</style>
</head>
<body>
<section class="slide cover">
    <?php if ($doc['logo'] !== null): ?><img class="logo" src="<?= $e($doc['logo']) ?>" alt=""><?php endif; ?>
    <span class="kicker">Guide pas à pas</span>
    <h1><?= $e($doc['title']) ?></h1>
    <div class="meta"><?= $total ?> étape<?= $total > 1 ? 's' : '' ?> · <?= $e($doc['company']) ?></div>
</section>
<?php foreach ($shown as $s): $empty = false; $group = $s['layout']['group'] ?? [$s['number']]; ?>
    <section class="slide step">
        <div class="staged"><?php include __DIR__ . '/scene.php'; ?></div>
        <div class="text">
            <?php foreach ($group as $n): $m = $doc['steps'][$n] ?? null; if ($m === null) { continue; } ?>
                <div class="label">ÉTAPE <?= (int) $n ?> / <?= $total ?></div>
                <h2><?= $e($m['title']) ?></h2>
                <?php if (trim((string) $m['comment']) !== ''): ?><p><?= $e($m['comment']) ?></p><?php endif; ?>
            <?php endforeach; ?>
        </div>
        <span class="brand"><?= $e($doc['company']) ?></span>
        <span class="folio"><?= (int) $s['number'] ?> / <?= $total ?></span>
    </section>
<?php endforeach; ?>
</body>
</html>
