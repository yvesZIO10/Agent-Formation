<?php
/**
 * The shape of the animation's frame: white where the video shows, black around. ffmpeg uses it to round its corners.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$f = \Agent\Application\GuidePages::CLIP_FRAME;
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>mask</title>
<style>
    html, body { margin: 0; width: <?= $f['width'] ?>px; height: <?= $f['height'] ?>px; background: #000; overflow: hidden; }
    div { width: 100%; height: 100%; background: #fff; border-radius: <?= (int) $doc['theme']['radius'] ?>px; }
</style>
</head>
<body><div></div></body>
</html>
