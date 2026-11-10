<?php
/**
 * One step, staged on 1600×1000 (retours d'essai du 10/11): the background of the company, the capture in its frame,
 * laid out as its step asks. Shared by the step page, the guide and the slides.
 *
 * @var array<string,mixed> $doc
 * @var array<string,mixed> $s the step
 * @var bool $empty the frame without its capture (the background of an animation)
 * @var callable $e
 */
$t = $doc['theme'];
$frame = static fn(?string $src, string $style = ''): string => '<div class="frame" style="' . $style . '">'
    . ($src === null ? '<div class="blank"></div>' : '<img src="' . htmlspecialchars($src, ENT_QUOTES) . '" alt="">') . '</div>';
$cursor = '<svg class="cursor" viewBox="0 0 24 24" width="44" height="44" aria-hidden="true"><path d="M4 2l15 11-6.5 1.2L16 21l-3 1.4-3.3-6.6L5 20z" fill="#fff" stroke="#111" stroke-width="1.4" stroke-linejoin="round"/></svg>';
$kind = $empty ? 'clip' : $s['layout']['kind'];
?>
<div class="scene scene-<?= $e($kind) ?>" style="background: <?= $e($t['background']) ?>; --radius: <?= (int) $t['radius'] ?>px; --shadow: <?= $e($t['shadow']) ?>; --accent: <?= $e($t['accent']) ?>">
<?php if ($kind === 'clip'): ?>
    <div class="frame clip" style="left: <?= \Agent\Application\GuidePages::CLIP_FRAME['x'] ?>px; top: <?= \Agent\Application\GuidePages::CLIP_FRAME['y'] ?>px; width: <?= \Agent\Application\GuidePages::CLIP_FRAME['width'] ?>px; height: <?= \Agent\Application\GuidePages::CLIP_FRAME['height'] ?>px"><div class="blank"></div></div>
<?php elseif ($kind === 'zoom' && $s['point'] !== null && $s['image'] !== null):
    [$px, $py] = $s['point']; ?>
    <div class="overview">
        <?= $frame($s['image']) ?>
        <span class="ring" style="left: <?= round($px * 100, 3) ?>%; top: <?= round($py * 100, 3) ?>%"></span>
    </div>
    <div class="loupe">
        <div class="lens" style="--x: <?= round($px, 5) ?>; --y: <?= round($py, 5) ?>">
            <img src="<?= $e($s['image']) ?>" alt="">
            <span class="here" style="left: <?= round($px * 100, 3) ?>%; top: <?= round($py * 100, 3) ?>%"><?= $cursor ?></span>
        </div>
    </div>
<?php elseif ($kind === 'before_after'): ?>
    <div class="pair">
        <figure><figcaption>Avant</figcaption><?= $frame($s['before']) ?></figure>
        <span class="arrow" aria-hidden="true">→</span>
        <figure><figcaption>Après</figcaption><?= $frame($s['after']) ?></figure>
    </div>
<?php elseif ($kind === 'sequence' && isset($s['layout']['group'])): ?>
    <div class="row n<?= count($s['layout']['group']) ?>">
        <?php foreach ($s['layout']['group'] as $n): $m = $doc['steps'][$n] ?? null; if ($m === null) { continue; } ?>
            <figure><figcaption><span class="badge"><?= (int) $n ?></span></figcaption><?= $frame($m['image']) ?></figure>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="single">
        <?= $frame($s['image']) ?>
        <?php if ($s['point'] !== null): ?>
            <span class="pin" style="left: <?= round($s['point'][0] * 100, 3) ?>%; top: <?= round($s['point'][1] * 100, 3) ?>%"><?= $cursor ?></span>
        <?php endif; ?>
    </div>
<?php endif; ?>
</div>
