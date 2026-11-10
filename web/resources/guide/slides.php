<?php
/**
 * The slides, 16:9 (retours d'essai du 10/11): a cover, then a slide a step, the staged capture large and the text
 * beside it. For a meeting or a classroom.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$shown = array_filter($doc['steps'], static fn(array $s): bool => !isset($s['layout']['in']));
$total = count($doc['steps']);
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page { size: 1600px 900px; margin: 0; }
    .slide { width: 1600px; height: 900px; overflow: hidden; position: relative; break-after: page; background: #fff; }
    .slide:last-child { break-after: auto; }
    .cover { color: #fff; background: <?= $e($t['background']) ?>; display: flex; flex-direction: column; justify-content: center; padding: 0 120px; }
    .cover .logo { position: absolute; left: 120px; top: 90px; height: 64px; background: #fff; border-radius: 12px; padding: 10px 14px; }
    .cover .kicker { font: 700 22px/1 Inter, "Segoe UI", sans-serif; letter-spacing: .14em; text-transform: uppercase; opacity: .85; }
    .cover h1 { font: 700 76px/1.08 Inter, "Segoe UI", sans-serif; margin: 22px 0 18px; max-width: 1200px; }
    .cover .meta { font-size: 26px; opacity: .85; }
    .step { display: flex; align-items: center; gap: 56px; padding: 0 70px; }
    .step .staged { flex: none; width: 1000px; height: 625px; border-radius: 18px; overflow: hidden; }
    .step .staged .scene { zoom: .625; }
    .step .text { flex: 1; }
    .step .label { font: 700 20px/1 Inter, "Segoe UI", sans-serif; color: <?= $e($t['accent']) ?>; margin-bottom: 14px; }
    .step h2 { font: 700 38px/1.2 Inter, "Segoe UI", sans-serif; margin: 0 0 16px; }
    .step p { font-size: 24px; line-height: 1.5; color: #555; margin: 0 0 22px; }
    .folio { position: absolute; right: 60px; bottom: 40px; font-size: 18px; color: #9a9a9a; }
    .brand { position: absolute; left: 70px; bottom: 40px; font: 600 18px/1 Inter, "Segoe UI", sans-serif; color: <?= $e($t['accent']) ?>; }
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
