<?php
/**
 * A step alone, 1600×1000: what Chromium takes as a PNG, and what the canvas shows in its preview.
 *
 * @var array<string,mixed> $doc
 * @var int $number
 * @var bool $empty
 * @var callable $e
 */
$s = $doc['steps'][$number] ?? null;
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<?php include __DIR__ . '/styles.php'; ?>
<style>html, body { width: 1600px; height: 1000px; overflow: hidden; background: transparent; }</style>
</head>
<body>
<?php if ($s !== null) {
    include __DIR__ . '/scene.php';
} ?>
</body>
</html>
