<?php
/**
 * The public page that checks a certificate (lot 6, palier 4, PR 5): valid or revoked, the name, the course or the
 * path, the date. Nothing else, and never a hint of who else holds one.
 *
 * @var array{valid: bool, name: string, title: string, kind: string, completed_on: string, company: ?string, logo: ?string}|null $found
 * @var string $code
 * @var callable $e
 */
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Vérifier une attestation</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<style>
    *, *::before, *::after { box-sizing: border-box; }
    :root { color-scheme: light dark; --bg: #f6f6f4; --card: #fff; --text: #1a1a1a; --muted: #6b6b6b; --line: #e6e6e6; --ok: #1d7a4a; --ok-bg: #e7f4ec; --no: #b42318; --no-bg: #fdeceb; }
    @media (prefers-color-scheme: dark) { :root { --bg: #141414; --card: #1e1e1e; --text: #f2f2f2; --muted: #a3a3a3; --line: #333; --ok: #5fd08f; --ok-bg: #16301f; --no: #ff8a80; --no-bg: #3a1714; } }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: var(--bg); color: var(--text); font: 15px/1.5 "Inter Variable", Inter, "Segoe UI Variable Text", "Segoe UI", system-ui, sans-serif; font-optical-sizing: auto; font-feature-settings: "cv02", "cv03", "cv04", "cv11"; }
    main { width: 100%; max-width: 460px; background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 28px; }
    h1 { margin: 0 0 4px; font-size: 20px; }
    .muted { color: var(--muted); margin: 0; }
    .state { display: inline-flex; align-items: center; gap: 8px; margin: 20px 0 16px; padding: 6px 12px; border-radius: 999px; font-weight: 600; }
    .state.ok { background: var(--ok-bg); color: var(--ok); }
    .state.no { background: var(--no-bg); color: var(--no); }
    dl { margin: 0; display: grid; gap: 12px; }
    dt { font-size: 12px; color: var(--muted); }
    dd { margin: 2px 0 0; font-weight: 600; overflow-wrap: anywhere; }
    form { display: flex; gap: 8px; margin-top: 24px; padding-top: 20px; border-top: 1px solid var(--line); }
    input { flex: 1; min-width: 0; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid var(--line); background: transparent; color: inherit; font: 600 14px ui-monospace, Consolas, monospace; letter-spacing: .04em; text-transform: uppercase; }
    button { height: 40px; padding: 0 16px; border: 0; border-radius: 10px; background: #1d4b3e; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
    .code { font-family: ui-monospace, Consolas, monospace; }
    .issuer { display: flex; align-items: center; gap: 12px; margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid var(--line); font-weight: 600; }
    .issuer img { height: 36px; width: auto; max-width: 120px; object-fit: contain; }
</style>
</head>
<body>
<main>
    <?php if ($found !== null && $found['company'] !== null): ?>
        <div class="issuer">
            <?php if ($found['logo'] !== null): ?><img src="<?= $e($found['logo']) ?>" alt=""><?php endif; ?>
            <span><?= $e($found['company']) ?></span>
        </div>
    <?php endif; ?>
    <h1>Vérifier une attestation</h1>
    <?php if ($code === ''): ?>
        <p class="muted">Saisissez le code inscrit en bas de l'attestation.</p>
    <?php elseif ($found === null): ?>
        <p class="state no">Aucune attestation ne porte ce code</p>
        <p class="muted">Code saisi : <span class="code"><?= $e($code) ?></span></p>
    <?php else: ?>
        <p class="state <?= $found['valid'] ? 'ok' : 'no' ?>"><?= $found['valid'] ? 'Attestation valide' : 'Attestation révoquée' ?></p>
        <dl>
            <div><dt>Décernée à</dt><dd><?= $e($found['name']) ?></dd></div>
            <?php if ($found['company'] !== null): ?><div><dt>Délivrée par</dt><dd><?= $e($found['company']) ?></dd></div><?php endif; ?>
            <div><dt><?= $found['kind'] === 'path' ? 'Parcours' : 'Formation' ?></dt><dd><?= $e($found['title']) ?></dd></div>
            <div><dt><?= $found['kind'] === 'path' ? 'Terminé' : 'Terminée' ?> le</dt><dd><?= $e(date('d/m/Y', (int) strtotime($found['completed_on']))) ?></dd></div>
            <div><dt>Code</dt><dd class="code"><?= $e($code) ?></dd></div>
        </dl>
    <?php endif; ?>
    <form method="get" action="/verifier">
        <input name="code" value="<?= $e($code) ?>" placeholder="XXXX-XXXX-XXXX" aria-label="Code de vérification" maxlength="20" autocomplete="off" spellcheck="false">
        <button type="submit">Vérifier</button>
    </form>
</main>
</body>
</html>
