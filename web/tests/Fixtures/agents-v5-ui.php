<?php
// Production snippets with synthetic data. No application bootstrap or database.
require dirname(__DIR__, 2) . '/bootstrap/autoload.php';
$root = dirname(__DIR__, 2);
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($root . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn ($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn ($context, $text) => $text === 'Close' ? 'Fermer' : $text));
$twig->addFunction(new Twig\TwigFunction('n__', fn ($one, $many, $n) => $n === 1 ? $one : $many));
$colors = $twig->render('snippets/css-variables.twig', ['option' => []]);
$panels = ['configuration' => 'snippets/admin/agent-capabilities.twig', 'claude' => 'snippets/admin/claude-managed-agents.twig', 'details' => 'snippets/details/missions.twig', 'assistant' => 'snippets/assistant-agent-mode.twig'];
$html = '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Recette Agents V5 — données fictives</title><link rel="stylesheet" href="/assets/fixture.css">' . $colors;
$html .= <<<'HTML'
<body class="bg-main text-content"><main class="max-w-4xl mx-auto px-4 py-8 flex flex-col gap-8" x-data="qa"><header class="flex flex-col gap-3"><h1>Recette Agents V5</h1><p class="text-sm text-content-dimmed">Données fictives. Aucun appel fournisseur ni modification d’Avatawork.</p><div class="flex flex-wrap gap-2"><template x-for="tab in tabs"><button class="button button-sm button-outline" @click="screen = tab.id" x-text="tab.label"></button></template><button class="button button-sm button-outline" @click="dark = !dark; document.documentElement.dataset.mode = dark ? 'dark' : 'light'">Clair / sombre</button></div></header>
HTML;
foreach ($panels as $id => $file) {
    $scope = $id === 'claude' ? ' x-data="missionAdministration"' : '';
    $expression = htmlspecialchars('screen === ' . json_encode($id), ENT_QUOTES);
    $html .= '<section x-show="' . $expression . '"' . $scope . '>' . $twig->render($file) . '</section>';
}
$html .= <<<'HTML'
<section x-show="screen === 'memories'" x-data="memoryFixture"><div class="flex flex-wrap gap-3"><button class="button" @click="openMemories()">Mémoires des agents</button><button class="button button-outline" @click="openClaudeTransfer()">Continuer avec Claude</button></div>
HTML;
$html .= $twig->render('snippets/missions/agent-resources.twig');
$html .= '<p class="text-sm" role="status" x-text="notice"></p></section></main><script src="/fixture.js"></script></body></html>';
$directory = $root . '/var/reports/agents-v5-ui';
if (!is_dir($directory)) mkdir($directory, 0777, true);
file_put_contents($directory . '/index.html', $html);
echo $directory . '/index.html';
