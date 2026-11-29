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
<title>Vérifier une attestation — Agent-Formation</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<style>
    *, *::before, *::after { box-sizing: border-box; }
    :root {
        color-scheme: light dark;
        --bg: #fbfaf9;
        --card: #ffffff;
        --fill: rgba(0, 0, 0, 0.03);
        --text: rgba(0, 0, 0, 0.9);
        --muted: rgba(0, 0, 0, 0.6);
        --subtle: rgba(0, 0, 0, 0.45);
        --hairline: rgba(0, 0, 0, 0.06);
        --line: rgba(0, 0, 0, 0.1);
        --accent: #1d4b3e;
        --on-accent: #ffffff;
        --ok: #16a34a;
        --ok-bg: rgba(22, 163, 74, 0.1);
        --no: #c0392b;
        --no-bg: rgba(192, 57, 43, 0.1);
        --shadow: 0 4px 12px 0 rgba(0, 0, 0, 0.03), 0 5px 16px -4px rgba(0, 0, 0, 0.07);
    }
    @media (prefers-color-scheme: dark) {
        :root {
            --bg: #181817;
            --card: #121212;
            --fill: rgba(255, 255, 255, 0.05);
            --text: rgba(255, 255, 255, 0.86);
            --muted: rgba(255, 255, 255, 0.56);
            --subtle: rgba(255, 255, 255, 0.42);
            --hairline: rgba(255, 255, 255, 0.08);
            --line: rgba(255, 255, 255, 0.13);
            --accent: #9fd0b9;
            --on-accent: #10231b;
            --ok: #86cfa9;
            --ok-bg: rgba(134, 207, 169, 0.14);
            --no: #ec8a78;
            --no-bg: rgba(236, 138, 120, 0.14);
        }
    }
    body {
        margin: 0;
        min-height: 100dvh;
        display: flex;
        flex-direction: column;
        background: var(--bg);
        color: var(--text);
        font: 15px/1.5 "Inter Variable", Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", system-ui, sans-serif;
        font-optical-sizing: auto;
        font-feature-settings: "cv02", "cv03", "cv04", "cv11";
        -webkit-font-smoothing: antialiased;
    }
    header {
        border-bottom: 1px solid var(--hairline);
        background: var(--card);
    }
    .bar {
        max-width: 72rem;
        margin: 0 auto;
        padding: 12px 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
    }
    .brand {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: inherit;
        text-decoration: none;
        font-size: 16px;
        font-weight: 600;
        letter-spacing: -0.02em;
    }
    .brand img { width: 24px; height: 24px; display: block; }
    .nav { display: flex; align-items: center; gap: 16px; font-size: 14px; }
    .nav a {
        color: var(--muted);
        text-decoration: none;
        padding: 6px 10px;
        border-radius: 8px;
        transition: background-color 150ms, color 150ms;
    }
    .nav a:hover { background: var(--fill); color: var(--text); }
    .stage {
        flex: 1;
        display: grid;
        place-items: center;
        padding: 32px 16px 48px;
    }
    main {
        width: 100%;
        max-width: 500px;
        background: var(--card);
        border: 1px solid var(--line);
        border-radius: 20px;
        padding: 28px;
        box-shadow: var(--shadow);
    }
    .eyebrow {
        margin: 0 0 6px;
        font-size: 12px;
        font-weight: 600;
        color: var(--accent);
        letter-spacing: 0.01em;
    }
    h1 { margin: 0 0 6px; font-size: 22px; font-weight: 600; letter-spacing: -0.02em; }
    .muted { color: var(--muted); margin: 0; font-size: 14px; }
    .state {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        margin: 20px 0 16px;
        padding: 6px 12px;
        border-radius: 999px;
        font-size: 13px;
        font-weight: 600;
    }
    .state.ok { background: var(--ok-bg); color: var(--ok); }
    .state.no { background: var(--no-bg); color: var(--no); }
    dl { margin: 0; display: grid; gap: 12px; }
    dt { font-size: 12px; color: var(--subtle); }
    dd { margin: 2px 0 0; font-weight: 600; overflow-wrap: anywhere; }
    form {
        display: flex;
        gap: 8px;
        margin-top: 24px;
        padding-top: 20px;
        border-top: 1px solid var(--hairline);
    }
    input {
        flex: 1;
        min-width: 0;
        height: 40px;
        padding: 0 12px;
        border-radius: 10px;
        border: 1px solid var(--line);
        background: var(--bg);
        color: inherit;
        font: 600 14px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        letter-spacing: .05em;
        text-transform: uppercase;
    }
    input:focus { outline: 1.5px solid var(--text); outline-offset: 1px; }
    button {
        height: 40px;
        padding: 0 18px;
        border: 0;
        border-radius: 10px;
        background: var(--accent);
        color: var(--on-accent);
        font: inherit;
        font-size: 14px;
        font-weight: 600;
        cursor: pointer;
    }
    button:hover { opacity: 0.92; }
    .code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    .issuer {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 20px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--hairline);
        font-weight: 600;
    }
    .issuer img { height: 36px; width: auto; max-width: 120px; object-fit: contain; border-radius: 6px; background: #fff; padding: 3px; }
    footer {
        border-top: 1px solid var(--hairline);
        padding: 16px 20px;
        text-align: center;
        font-size: 13px;
        color: var(--subtle);
    }
    footer a { color: var(--muted); text-decoration: none; }
    footer a:hover { color: var(--text); }
    @media (max-width: 480px) {
        form { flex-direction: column; }
        .nav { gap: 8px; }
    }
</style>
</head>
<body>
<header>
    <div class="bar">
        <a class="brand" href="/">
            <img src="/assets/favicon.svg" alt="">
            <span>Agent-Formation</span>
        </a>
        <nav class="nav" aria-label="Navigation">
            <a href="/formations">Formations</a>
            <a href="/login">Connexion</a>
        </nav>
    </div>
</header>
<div class="stage">
    <main>
        <?php if ($found !== null && $found['company'] !== null): ?>
            <div class="issuer">
                <?php if ($found['logo'] !== null): ?><img src="<?= $e($found['logo']) ?>" alt=""><?php endif; ?>
                <span><?= $e($found['company']) ?></span>
            </div>
        <?php endif; ?>
        <p class="eyebrow">Contrôle officiel</p>
        <h1>Vérifier une attestation</h1>
        <?php if ($code === ''): ?>
            <p class="muted">Saisissez le code inscrit en bas de l'attestation pour vérifier son authenticité.</p>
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
</div>
<footer>
    <a href="/">Agent-Formation</a> · <a href="/formations">Catalogue des formations</a>
</footer>
</body>
</html>
