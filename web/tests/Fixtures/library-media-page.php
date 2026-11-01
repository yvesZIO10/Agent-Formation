<?php
// Render the real library templates inside an isolated test shell (no database).
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$kind = $argv[1] ?? 'images';
if (!in_array($kind, ['images', 'videos', 'compositions', 'speeches', 'isolated-voices'], true)) exit(1);
$shell = <<<'HTML'
<!doctype html><html lang="fr" class="group/html" style="--color-main:white;--color-content:#303238;--color-content-dimmed:#676b73;--color-line:#ddd;--color-line-dimmed:#eee;--color-intermediate:#f0f1f3;--color-intermediate-content:#303238;--color-failure:#c52929;--color-button:#303238;--color-button-content:white"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="/"><link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="/icons.css"></head>
<body><main id="content" class="mx-auto max-w-4xl h-screen overflow-y-auto p-6" x-data="{{ xdata|e('html_attr') }}">{% block template %}{% endblock %}</main><script src="/fixture.js"></script></body></html>
HTML;
$loader = new Twig\Loader\ChainLoader([
    new Twig\Loader\ArrayLoader(['layouts/main.twig' => $shell, '/layouts/main.twig' => $shell]),
    new Twig\Loader\FilesystemLoader(dirname(__DIR__, 2) . '/resources/views'),
]);
$twig = new Twig\Environment($loader, ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn ($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn ($context, $text) => $text));
echo $twig->render("templates/app/library/$kind.twig", ['option' => ['features' => ['video' => ['is_enabled' => true]]]]);
