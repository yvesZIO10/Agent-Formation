<?php
/**
 * A certificate (lot 6, palier 4, PR 5): A4 landscape, a band in the colours of the company with its logo, the title
 * and the sentence of its template, the name, the course or the path, the date, who signs, the code to check.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$tpl = $doc['template'];
// French typography: a guillemet never ends or starts a line alone.
$quoted = "«\u{A0}" . $doc['title'] . "\u{A0}»";
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($tpl['title']) ?></title>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page { size: A4 landscape; margin: 0; }
    html, body { width: 297mm; height: 210mm; }
    .sheet { position: relative; width: 297mm; height: 210mm; overflow: hidden; display: grid; grid-template-columns: 78mm 1fr; background: #fff; }
    .band { background: <?= $e($t['background']) ?>; color: #fff; padding: 16mm 12mm; display: flex; flex-direction: column; justify-content: space-between; }
    .band .logo { max-width: 52mm; max-height: 24mm; background: #fff; border-radius: 3mm; padding: 2.5mm 3.5mm; align-self: flex-start; }
    .band .company { font: 700 13pt/1.3 Inter, "Segoe UI", sans-serif; }
    .band .kind { font: 700 8.5pt Inter, "Segoe UI", sans-serif; letter-spacing: .14em; opacity: .85; margin-top: 2mm; }
    .body { padding: 18mm 20mm 14mm; display: flex; flex-direction: column; }
    .main { flex: 1; display: flex; flex-direction: column; justify-content: center; }
    h1 { margin: 0; font: 700 30pt/1.15 Inter, "Segoe UI", sans-serif; color: <?= $e($t['accent']) ?>; }
    .to { margin: 12mm 0 0; font-size: 12pt; color: #6b6b6b; }
    .name { margin: 2mm 0 0; font: 700 36pt/1.15 Inter, "Segoe UI", sans-serif; overflow-wrap: anywhere; }
    .sentence { margin: 10mm 0 0; font-size: 14pt; color: #444; }
    .what { margin: 2mm 0 0; font: 600 21pt/1.3 Inter, "Segoe UI", sans-serif; overflow-wrap: anywhere; }
    .date { margin: 6mm 0 0; font-size: 12pt; color: #6b6b6b; }
    .foot { margin-top: auto; display: flex; justify-content: space-between; align-items: flex-end; gap: 10mm; border-top: 1px solid #e6e6e6; padding-top: 6mm; }
    .sign strong { display: block; font-size: 11.5pt; }
    .sign span { font-size: 10pt; color: #6b6b6b; }
    .check { text-align: right; font-size: 9pt; color: #6b6b6b; }
    .check .code { display: block; font: 700 13pt/1.3 ui-monospace, "Cascadia Mono", Consolas, monospace; color: #1a1a1a; letter-spacing: .06em; }
</style>
</head>
<body>
<div class="sheet">
    <aside class="band">
        <div>
            <?php if ($doc['logo'] !== null): ?><img class="logo" src="<?= $e($doc['logo']) ?>" alt=""><?php endif; ?>
        </div>
        <div>
            <div class="company"><?= $e($tpl['company'] ?? '') ?></div>
            <div class="kind"><?= $doc['kind'] === 'path' ? 'PARCOURS' : 'FORMATION' ?></div>
        </div>
    </aside>
    <main class="body">
        <div class="main">
        <h1><?= $e($tpl['title']) ?></h1>
        <p class="to">Décernée à</p>
        <p class="name"><?= $e($doc['name']) ?></p>
        <p class="sentence"><?= $e($tpl['sentence']) ?></p>
        <p class="what"><?= $e($quoted) ?></p>
        <p class="date"><?= $doc['kind'] === 'path' ? 'Terminé' : 'Terminée' ?> le <?= $e($doc['date']) ?></p>
        </div>
        <div class="foot">
            <div class="sign">
                <?php if (($tpl['signer_name'] ?? '') !== ''): ?>
                    <strong><?= $e($tpl['signer_name']) ?></strong>
                    <?php if (($tpl['signer_role'] ?? '') !== ''): ?><span><?= $e($tpl['signer_role']) ?></span><?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="check">
                Code de vérification
                <span class="code"><?= $e($doc['code']) ?></span>
                <?= $e($doc['verify']) ?>
            </div>
        </div>
    </main>
</div>
</body>
</html>
