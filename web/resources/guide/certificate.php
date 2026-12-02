<?php
/**
 * A certificate (lot 6, palier 4, PR 5): A4 landscape, a band in the colours of the company with its logo, the title
 * and the sentence of its template, the name, the course or the path, the date, who signs, the code to check.
 *
 * @var array<string,mixed> $doc
 * @var callable $e
 */
$t = $doc['theme'];
$accentHex = (string) ($t['accent'] ?? '#fa5d19');
$tpl = $doc['template'];
// French typography: a guillemet never ends or starts a line alone.
$quoted = "«\u{A0}" . $doc['title'] . "\u{A0}»";
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= $e($tpl['title']) ?></title>
<?php include __DIR__ . '/editorial-tokens.php'; ?>
<?php include __DIR__ . '/styles.php'; ?>
<style>
    @page { size: A4 landscape; margin: 0; }
    html, body { width: 297mm; height: 210mm; }
    .sheet { position: relative; width: 297mm; height: 210mm; overflow: hidden; display: grid; grid-template-columns: 74mm 1fr; background: #ffffff; }
    .band { background: #141413; color: #faf9f6; padding: 16mm 12mm; display: flex; flex-direction: column; justify-content: space-between; position: relative; }
    .band::after { content: ""; position: absolute; right: 0; top: 0; bottom: 0; width: 2.2mm; background: var(--accent); }
    .band .logo { max-width: 48mm; max-height: 22mm; background: #fff; border-radius: 3mm; padding: 2.5mm 3.5mm; align-self: flex-start; }
    .band .company { font: 600 13pt/1.3 var(--font-sans); color: #ffffff; }
    .band .kind { font: 700 8pt var(--font-sans); letter-spacing: .16em; color: var(--accent); margin-top: 2.5mm; }
    .body { padding: 18mm 22mm 14mm; display: flex; flex-direction: column; background: #faf9f6; }
    .main { flex: 1; display: flex; flex-direction: column; justify-content: center; }
    h1 { margin: 0; font-family: var(--font-serif); font-weight: 600; font-size: 32pt; line-height: 1.12; letter-spacing: -0.02em; color: var(--accent); }
    .to { margin: 11mm 0 0; font-size: 11pt; color: var(--ink-3); text-transform: uppercase; letter-spacing: .1em; font-weight: 600; }
    .name { margin: 2.5mm 0 0; font-family: var(--font-serif); font-weight: 600; font-size: 36pt; line-height: 1.14; color: var(--ink-1); overflow-wrap: anywhere; }
    .sentence { margin: 9mm 0 0; font-size: 13pt; color: var(--ink-2); }
    .what { margin: 2.5mm 0 0; font: 600 20pt/1.3 var(--font-sans); color: var(--ink-1); overflow-wrap: anywhere; }
    .date { margin: 6mm 0 0; font-size: 11pt; color: var(--ink-3); }
    .foot { margin-top: auto; display: flex; justify-content: space-between; align-items: flex-end; gap: 10mm; border-top: 0.75pt solid var(--hairline); padding-top: 6mm; }
    .sign strong { display: block; font-size: 11.5pt; color: var(--ink-1); }
    .sign span { font-size: 9.5pt; color: var(--ink-3); }
    .check { text-align: right; font-size: 8.5pt; color: var(--ink-3); }
    .check .code { display: block; font: 700 12.5pt/1.3 var(--font-mono); color: var(--ink-1); letter-spacing: .06em; }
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
