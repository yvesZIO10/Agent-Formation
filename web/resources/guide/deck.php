<?php
/**
 * A presentation, one slide a page (16:9). `slides-pdf-bundle.iife.js` draws the slides in the page, with the code the
 * editor prints them with.
 *
 * @var array{title: string, data: string, script: string} $doc
 * @var callable $e
 */
$face = static function (string $pattern, string $style): string {
    $file = (glob(dirname(__DIR__, 2) . '/public/assets/' . $pattern) ?: [])[0] ?? null;
    $bytes = $file === null ? false : file_get_contents($file);

    return $bytes === false ? '' : "@font-face { font-family: 'Newsreader'; font-style: {$style}; font-weight: 200 800; font-display: block; src: url('data:font/woff2;base64," . base64_encode($bytes) . "') format('woff2'); }\n";
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<style>
<?= $face('newsreader-latin-standard-normal-*.woff2', 'normal') . $face('newsreader-latin-standard-italic-*.woff2', 'italic') ?>
:root {
    --font-sans: Inter;
    --ds-font-ui: Inter;
    --font-editorial: Newsreader;
    --ds-font-serif: Newsreader;
    --ds-font-mono: 'JetBrains Mono', ui-monospace, Menlo, Consolas, monospace;
    --ds-fill-secondary: rgba(24, 24, 27, 0.06);
}
@page { size: 1280px 720px; margin: 0; }
* { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
html, body { margin: 0; padding: 0; }
a { color: inherit; }
.slides-print-page { break-after: page; }
.slides-print-page:last-child { break-after: auto; }
</style>
</head>
<body>
<script type="application/json" id="slides-data"><?= $doc['data'] ?></script>
<script><?= $doc['script'] ?></script>
</body>
</html>
