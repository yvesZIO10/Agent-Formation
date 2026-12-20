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
<title>Vérifier une attestation — DemoBox</title>
<link rel="icon" href="/assets/favicon.svg?v=6" type="image/svg+xml">
<style>
    *, *::before, *::after { box-sizing: border-box; }
    :root {
        color-scheme: light dark;
        --bg: #fcfcfc;
        --surface-2: #f9f9f9;
        --card: #ffffff;
        --fill: rgba(11, 11, 11, 0.05);
        --text: #0b0b0b;
        --muted: #515151;
        --subtle: #878787;
        --hairline: rgba(11, 11, 11, 0.10);
        --line: rgba(11, 11, 11, 0.10);
        --accent: #fa5d19;
        --cta: #0b0b0b;
        --on-cta: #ffffff;
        --ok: #006c10;
        --ok-bg: rgba(0, 108, 16, 0.10);
        --no: #a42528;
        --no-bg: rgba(220, 60, 61, 0.11);
        --shadow: inset 0 0 0 1px rgba(11, 11, 11, 0.10);
    }
    @media (prefers-color-scheme: dark) {
        :root {
            --bg: #151515;
            --surface-2: #0b0b0b;
            --card: #1a1a1a;
            --fill: rgba(255, 255, 255, 0.075);
            --text: #efefef;
            --muted: #c2c2c2;
            --subtle: #878787;
            --hairline: rgba(255, 255, 255, 0.10);
            --line: rgba(255, 255, 255, 0.10);
            --accent: #fa5d19;
            --cta: #ffffff;
            --on-cta: #0b0b0b;
            --ok: #53c556;
            --ok-bg: rgba(83, 197, 86, 0.16);
            --no: #f49090;
            --no-bg: rgba(220, 60, 61, 0.20);
            --shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.10);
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
        position: sticky;
        top: 0;
        z-index: 20;
        background: linear-gradient(to bottom, var(--bg) 0%, var(--bg) 62%, transparent 100%);
    }
    .bar {
        max-width: 72rem;
        margin: 0 auto;
        height: 48px;
        padding: 0 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
    }
    .brand {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        color: inherit;
        text-decoration: none;
        font-family: "Newsreader", Georgia, "Times New Roman", serif;
        font-size: 18px;
        font-weight: 500;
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
        border-radius: 12px;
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
    h1 {
        margin: 0 0 8px;
        font-family: "Newsreader", Georgia, "Times New Roman", serif;
        font-size: 24px;
        font-weight: 600;
        letter-spacing: -0.02em;
        line-height: 1.25;
    }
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
        background: var(--surface-2);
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
        background: var(--cta);
        color: var(--on-cta);
        font: inherit;
        font-size: 14px;
        font-weight: 500;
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
    .version-banner {
        margin: 14px 0 18px;
        padding: 12px 14px;
        border-radius: 12px;
        border: 1px solid var(--line);
        background: var(--surface-2);
        font-size: 13.5px;
        line-height: 1.45;
    }
    .version-banner strong { display: block; margin-bottom: 2px; }
    .version-banner a { color: var(--accent); font-weight: 600; text-decoration: none; }
    .version-banner a:hover { text-decoration: underline; }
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
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="5 2 54 61" width="24" height="24" fill="none" aria-hidden="true">
                <path d="M25.5 10.3Q32 6.5 38.5 10.3L48 15.7Q54.5 19.5 54.5 27V38Q54.5 45.5 48 49.3L38.5 54.7Q32 58.5 25.5 54.7L16 49.3Q9.5 45.5 9.5 38V27Q9.5 19.5 16 15.7Z" fill="#fa5d19" stroke="currentColor" stroke-width="4.6" stroke-linejoin="round"/>
                <path d="M11.1 20.4 28.5 30.5Q32 32.5 35.5 30.5L52.9 20.4M32 56.6V33.7" stroke="currentColor" stroke-width="4.2" stroke-linejoin="round" stroke-linecap="round"/>
            </svg>
            <span>DemoBox</span>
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
            <?php if ($found['kind'] === 'course' && $found['valid']): ?>
                <?php if (!($found['is_latest'] ?? true)): ?>
                    <div class="version-banner" role="status">
                        <?php if (!empty($found['superseded_by_code'])): ?>
                            <strong>Mise à jour majeure v<?= (int) $found['latest_version'] ?> disponible — Recertifié en v<?= (int) $found['latest_version'] ?></strong>
                            Cette attestation v<?= (int) $found['version_number'] ?> reste authentique et immuable.
                            <a href="/verifier/<?= $e((string) $found['superseded_by_code']) ?>">Consulter l’attestation v<?= (int) $found['latest_version'] ?> →</a>
                        <?php else: ?>
                            <strong>Attestation v<?= (int) $found['version_number'] ?> toujours valide — Version majeure v<?= (int) $found['latest_version'] ?> publiée</strong>
                            Une version majeure v<?= (int) $found['latest_version'] ?> de cette formation a été publiée<?= !empty($found['latest_published_on']) ? ' le ' . $e(date('d/m/Y', (int) strtotime((string) $found['latest_published_on']))) : '' ?> (recertification en cours).
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <dl>
                <div><dt>Décernée à</dt><dd><?= $e($found['name']) ?></dd></div>
                <?php if ($found['company'] !== null): ?><div><dt>Délivrée par</dt><dd><?= $e($found['company']) ?></dd></div><?php endif; ?>
                <div><dt><?= $found['kind'] === 'path' ? 'Parcours' : 'Formation' ?></dt><dd><?= $e($found['title']) ?></dd></div>
                <?php if ($found['kind'] === 'course'): ?><div><dt>Version certifiée</dt><dd>Version <?= (int) ($found['version_number'] ?? 1) ?><?= ($found['is_latest'] ?? true) ? ' (à jour)' : '' ?></dd></div><?php endif; ?>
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
    <a href="/">DemoBox</a> · <a href="/formations">Catalogue des formations</a>
</footer>
</body>
</html>
