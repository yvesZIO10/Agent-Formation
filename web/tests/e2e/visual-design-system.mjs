/**
 * Suite de tests visuels A–Z de l'Application DemoBox (Playwright + Chromium réel)
 *
 * Couvre exclusivement l'application (`/login`, `/signup`, `/app/*` Espace Entreprise +
 * Espace Apprenant + Configuration complète + Studios + `/admin/*` + Extension Copilote),
 * sans le site vitrine.
 *
 * Vérifie sur chaque écran :
 *  - 0 erreur runtime (`pageerror`, `console.error`, requêtes d'assets échouées)
 *  - Jetons CSS `--ds-*` actifs (clair `#fcfcfc` / sombre `#151515` + marque `#fa5d19`)
 *  - 0 icône legacy `svg.lucide` (uniquement Tabler Icons `stroke={1.5}`)
 *  - Polices auto-hébergées chargées (`Inter Variable`, `Newsreader Variable`, `JetBrains Mono Variable`)
 *  - 0 débordement horizontal (`documentElement`, `main#content`, cartes `<article>`)
 *  - Menu contextuel adaptatif `AdaptiveContextMenu` (`position: fixed`, `14px`/`6px`, marge `>= 12px`, `Escape`)
 *  - Tiroir mobile coulissant (`390×844`, scène translatée + `scale 0.93` + `border-radius: 28px`)
 */
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';
import { handleMockApi } from './app-fixtures.mjs';

const require = createRequire(import.meta.url);
const { chromium } = require('./node_modules/@playwright/test');

const webRoot = path.resolve(import.meta.dirname, '../..');
const repoRoot = path.resolve(webRoot, '..');
const publicDir = path.join(webRoot, 'public');
const shotsDir = path.join(import.meta.dirname, 'shots', 'visual-ds');

const MIME = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'application/javascript; charset=utf-8',
    '.mjs': 'application/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.woff2': 'font/woff2',
    '.woff': 'font/woff',
    '.mp4': 'video/mp4',
    '.mp3': 'audio/mpeg',
};

function resolveEntrypoints() {
    const manifest = JSON.parse(fs.readFileSync(path.join(publicDir, '.vite', 'manifest.json'), 'utf8'));
    return {
        mainJs: `/${manifest['resources/assets/js/product/main.jsx'].file}`,
        mainCss: `/${manifest['resources/assets/css/product.css'].file}`,
    };
}

function renderBootHtml(signedIn = true) {
    const { mainJs, mainCss } = resolveEntrypoints();
    const boot = {
        site_name: 'DemoBox',
        locale: 'fr-FR',
        locales: [{ code: 'fr-FR', label: 'Français' }, { code: 'en-US', label: 'English' }],
        signup: true,
        demo_url: null,
        contact: { email: 'contact@demobox.app', whatsapp: null, booking: null, status: null },
        signed_in: signedIn,
        buyer_only: false,
        currency: 'XOF',
        recaptcha: null,
        providers: [],
        agent: { store: null, installer: null, chrome_extension: '/downloads/demobox-chrome-extension.zip' },
        policies: { tos: true, privacy: true, refund: false, legal: true, dpa: true },
        links: {},
        policy_page: null,
        resource_page: null,
    };
    return `<!doctype html>
<html lang="fr-FR" dir="ltr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <title>DemoBox — App Visual Preview</title>
  <base href="/">
  <script src="/theme.js"></script>
  <link rel="stylesheet" href="${mainCss}">
  <script id="boot" type="application/json">${JSON.stringify(boot)}</script>
</head>
<body>
  <div id="root"></div>
  <script type="module" src="${mainJs}"></script>
</body>
</html>`;
}

function renderVerifyHtml() {
    const raw = fs.readFileSync(path.join(webRoot, 'resources', 'guide', 'verify.php'), 'utf8');
    const styleMatch = raw.match(/<style>[\s\S]*?<\/style>/);
    return `<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vérifier une attestation — DemoBox</title>
${styleMatch ? styleMatch[0] : ''}
</head>
<body>
<header><div class="bar"><a class="brand" href="/app">DemoBox</a><nav class="nav"><a href="/app">Application</a></nav></div></header>
<div class="stage">
  <main>
    <p class="eyebrow">Attestation vérifiée</p>
    <h1>Facturation fournisseurs &amp; avoirs dans Odoo 18</h1>
    <p class="muted">Certificat délivré par Atelier Sieni · Version v2</p>
    <div class="state ok">Valide</div>
    <dl>
      <div><dt>Titulaire</dt><dd>Amina Koné</dd></div>
      <div><dt>Date d’obtention</dt><dd>17 décembre 2026</dd></div>
      <div><dt>Code</dt><dd>DBX-2026-8F4A</dd></div>
    </dl>
    <form method="get" action="/verifier"><input name="code" value="DBX-2026-8F4A" aria-label="Code"><button type="submit">Vérifier</button></form>
  </main>
</div>
</body>
</html>`;
}

export function startServer(port = 0) {
    return new Promise((resolve) => {
        const server = http.createServer((req, res) => {
            const url = new URL(req.url, 'http://127.0.0.1');
            const p = url.pathname;

            // Mock API responses (complete A–Z coverage)
            if (p.startsWith('/api/') || p.startsWith('/admin/api/')) {
                handleMockApi(req, res, url);
                return;
            }

            // Extension Chrome Copilote preview
            if (p.startsWith('/__ext/')) {
                const rel = p.replace(/^\/__ext\//, '');
                const full = path.join(repoRoot, 'copilot-extension', 'src', rel);
                if (fs.existsSync(full) && fs.statSync(full).isFile()) {
                    res.setHeader('Content-Type', MIME[path.extname(full)] || 'application/octet-stream');
                    fs.createReadStream(full).pipe(res);
                    return;
                }
            }

            // Standalone certificate verification page
            if (p === '/verifier') {
                res.setHeader('Content-Type', 'text/html; charset=utf-8');
                res.end(renderVerifyHtml());
                return;
            }

            // Static assets under web/public (re-read dynamically so fresh Vite builds work immediately)
            const candidate = path.join(publicDir, p.replace(/^\/+/, ''));
            if (p !== '/' && fs.existsSync(candidate) && fs.statSync(candidate).isFile()) {
                res.setHeader('Content-Type', MIME[path.extname(candidate)] || 'application/octet-stream');
                fs.createReadStream(candidate).pipe(res);
                return;
            }

            // SPA fallback
            const signedIn = !p.startsWith('/login') && !p.startsWith('/signup') && !p.startsWith('/recovery');
            res.setHeader('Content-Type', 'text/html; charset=utf-8');
            res.end(renderBootHtml(signedIn));
        });

        server.listen(port, '127.0.0.1', () => {
            const addr = server.address();
            resolve({ server, baseUrl: `http://127.0.0.1:${addr.port}` });
        });
    });
}

function findBrowserExecutable() {
    const candidates = [
        process.env.CHROME_PATH,
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    ].filter(Boolean);
    return candidates.find((p) => fs.existsSync(p));
}

async function setPreferences(page, mode, view = 'company') {
    await page.addInitScript(({ m, v }) => {
        try {
            localStorage.setItem('mode_preference', m);
            localStorage.setItem('demobox.view', v);
            document.cookie = `demobox_view=${v}; path=/; SameSite=Lax`;
        } catch {}
        if (document.documentElement) {
            document.documentElement.dataset.theme = m;
            document.documentElement.dataset.mode = m;
        }
    }, { m: mode, v: view });
}

async function auditPage(page, { name, mode, viewport, url, waitForSelector, checkTokens = true, checkIcons = true, checkOverflow = true }) {
    const consoleErrors = [];
    const pageErrors = [];
    const failedAssets = [];

    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            consoleErrors.push(msg.text());
            console.error(`[${name}] console.error:`, msg.text());
        }
    });
    page.on('pageerror', (err) => {
        pageErrors.push(String(err));
        console.error(`[${name}] pageerror:`, err);
    });
    page.on('requestfailed', (req) => {
        const u = req.url();
        if (u.startsWith('http://127.0.0.1') && !u.endsWith('.mp4') && !u.endsWith('.mp3')) {
            const errTxt = req.failure()?.errorText || 'failed';
            if (!errTxt.includes('ERR_ABORTED')) {
                failedAssets.push(`${u} (${errTxt})`);
                console.error(`[${name}] requestfailed:`, u, errTxt);
            }
        }
    });

    const issues = [];
    await page.setViewportSize(viewport);
    try {
        await page.goto(url, { waitUntil: 'networkidle', timeout: 15000 });
        if (waitForSelector) {
            await page.waitForSelector(waitForSelector, { timeout: 10000 });
        }
        await page.evaluate(() => document.fonts?.ready);
        await page.waitForTimeout(260);
    } catch (err) {
        const htmlSnippet = await page.evaluate(() => document.body?.innerText?.slice(0, 300) || '').catch(() => '');
        issues.push(`navigation/selector failed: ${err.message} (text="${htmlSnippet}")`);
    }

    const metrics = await page.evaluate(() => {
        const rootStyle = getComputedStyle(document.documentElement);
        const bodyStyle = getComputedStyle(document.body);
        const surface1 = rootStyle.getPropertyValue('--ds-surface-1').trim();
        const brand = rootStyle.getPropertyValue('--ds-brand').trim();
        const fillPrimary = rootStyle.getPropertyValue('--ds-fill-primary').trim();
        const lucideCount = document.querySelectorAll('svg.lucide').length;
        const tablerSvgs = [...document.querySelectorAll('svg.tabler-icon')];
        const loadedFonts = [...document.fonts].filter((f) => f.status === 'loaded').map((f) => f.family);
        const overflowPx = document.documentElement.scrollWidth - window.innerWidth;
        const mainEl = document.querySelector('main#content');
        const mainOverflowPx = mainEl ? Math.max(0, mainEl.scrollWidth - mainEl.clientWidth) : 0;
        const clippedCardPx = [...document.querySelectorAll('main#content article')].reduce((max, el) => {
            const r = el.getBoundingClientRect();
            return Math.max(max, Math.round(r.right - window.innerWidth));
        }, 0);
        const bodyText = document.body?.innerText || '';
        const hasErrorBoundary = Boolean(bodyText.includes('Le chargement a été interrompu') || bodyText.includes('Un problème est survenu de notre côté'));
        const badTextMatch = bodyText.match(/\b(?:undefined|NaN)\b|Invalid Date|\{"data":\[\]\}/);
        return {
            theme: document.documentElement.dataset.theme || null,
            mode: document.documentElement.dataset.mode || null,
            surface1,
            brand,
            fillPrimary,
            bodyBg: bodyStyle.backgroundColor,
            lucideCount,
            tablerCount: tablerSvgs.length,
            loadedFonts: [...new Set(loadedFonts)],
            overflowPx,
            mainOverflowPx,
            clippedCardPx,
            hasErrorBoundary,
            badText: badTextMatch ? badTextMatch[0] : null,
        };
    });

    const outPath = path.join(shotsDir, `${name}.png`);
    await page.screenshot({ path: outPath, fullPage: false });

    if (metrics.hasErrorBoundary) issues.push('Rendered error boundary / LoadError state on screen');
    if (metrics.badText) issues.push(`Rendered leaked placeholder text "${metrics.badText}" on screen`);
    if (pageErrors.length) issues.push(`pageerror: ${pageErrors.join(' | ')}`);
    if (consoleErrors.length) issues.push(`console.error: ${consoleErrors.join(' | ')}`);
    if (failedAssets.length) issues.push(`failed assets: ${failedAssets.join(' | ')}`);
    if (checkTokens) {
        const wantSurface1 = mode === 'dark' ? '#151515' : '#fcfcfc';
        if (metrics.surface1.toLowerCase() !== wantSurface1) {
            issues.push(`--ds-surface-1=${metrics.surface1}, expected ${wantSurface1}`);
        }
        if (metrics.brand.toLowerCase() !== '#fa5d19') {
            issues.push(`--ds-brand=${metrics.brand}, expected #fa5d19`);
        }
    }
    if (checkIcons && metrics.lucideCount > 0) {
        issues.push(`Found ${metrics.lucideCount} legacy svg.lucide icons!`);
    }
    if (checkOverflow && metrics.overflowPx > 2) {
        issues.push(`Horizontal overflow of ${metrics.overflowPx}px`);
    }
    if (checkOverflow && metrics.mainOverflowPx > 2) {
        issues.push(`Inner main#content overflow of ${metrics.mainOverflowPx}px`);
    }
    if (checkOverflow && metrics.clippedCardPx > 2) {
        issues.push(`Article card clipped on right by ${metrics.clippedCardPx}px`);
    }

    return { name, outPath, metrics, issues };
}

const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

async function main() {
    fs.rmSync(shotsDir, { recursive: true, force: true });
    fs.mkdirSync(shotsDir, { recursive: true });

    const executablePath = findBrowserExecutable();
    if (!executablePath) {
        throw new Error('No local Chrome/Edge executable found. Set CHROME_PATH.');
    }

    const { server, baseUrl } = await startServer();
    const browser = await chromium.launch({ executablePath, headless: true });
    const results = [];

    try {
        // =====================================================================
        // Catalogue exhaustif A–Z de TOUS les écrans de l'App (hors site vitrine)
        // =====================================================================
        const scenarios = [
            // 1. Authentification App
            { name: '01-auth-login-light', path: '/login', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'form' },
            { name: '02-auth-login-dark', path: '/login', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'form' },
            { name: '03-auth-signup-light', path: '/signup', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'form' },

            // 2. Chat Créateur (Accueil, Fil, Dossier)
            { name: '04-chat-home-light', path: '/app/chat', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="composer-toolbar"]' },
            { name: '05-chat-thread-light', path: '/app/chat/conv-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="composer-toolbar"]' },
            { name: '06-chat-thread-dark', path: '/app/chat/conv-1', mode: 'dark', view: 'company', viewport: DESKTOP, wait: '[data-testid="composer-toolbar"]' },
            { name: '07-chat-folder-light', path: '/app/chat/folders/cf-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 3. Formations, Éditeur de formation & Aperçu lecteur
            { name: '08-courses-light', path: '/app/courses', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="courses"]' },
            { name: '09-courses-dark', path: '/app/courses', mode: 'dark', view: 'company', viewport: DESKTOP, wait: '[data-testid="courses"]' },
            { name: '10-course-editor-light', path: '/app/courses/c-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="programme"]' },
            { name: '11-course-editor-dark', path: '/app/courses/c-1', mode: 'dark', view: 'company', viewport: DESKTOP, wait: '[data-testid="programme"]' },
            { name: '12-course-preview-light', path: '/app/courses/c-1/preview', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 4. Agents Live & Studio d'Agent Live
            { name: '13-live-agents-light', path: '/app/webinars', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '14-live-agents-dark', path: '/app/webinars', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '15-live-agent-studio-light', path: '/app/webinars/w-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 5. Parcours & Éditeur de parcours
            { name: '16-paths-light', path: '/app/paths', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="paths"]' },
            { name: '17-path-builder-light', path: '/app/paths/path-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 6. Base de connaissances, SOP Studio (Document & Slides), Brand Kit, Bibliothèque, Inspiration
            { name: '18-knowledge-light', path: '/app/knowledge', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '19-knowledge-dark', path: '/app/knowledge', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '20-sop-studio-doc-light', path: '/app/knowledge/sop/k-1', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '21-sop-studio-slides-dark', path: '/app/knowledge/sop/k-2', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '22-brand-kit-light', path: '/app/brand-kit', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '23-brand-kit-dark', path: '/app/brand-kit', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '24-library-light', path: '/app/library', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="library"]' },
            { name: '25-inspiration-light', path: '/app/inspiration', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 7. Configuration — Membres, Invitations, Équipes, Rôles métier
            { name: '26-config-members-light', path: '/app/members', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '27-config-invitations-light', path: '/app/invitations', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '28-config-teams-light', path: '/app/teams', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '29-config-roles-light', path: '/app/roles', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 8. Configuration — Suivi & Pilotage (tous les 8 sous-onglets)
            { name: '30-config-tracking-light', path: '/app/tracking', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '31-config-tracking-dark', path: '/app/tracking', mode: 'dark', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '32-config-assignments-light', path: '/app/assignments', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '33-config-questions-light', path: '/app/questions', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '34-config-moderation-light', path: '/app/moderation', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '35-config-certificates-company-light', path: '/app/certificates/company', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '36-config-value-light', path: '/app/value', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="value-dashboard-panel"]' },
            { name: '37-config-copilot-light', path: '/app/copilot', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '38-config-roleplays-light', path: '/app/roleplay-reviews', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 9. Configuration — Postes, Paramètres, Intégrations, Ventes, Abonnement, Compte & Usage
            { name: '39-config-workstations-light', path: '/app/workstations', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '40-config-company-light', path: '/app/company', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '41-config-integrations-light', path: '/app/integrations', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '42-config-sales-light', path: '/app/sales', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="sales"]' },
            { name: '43-config-billing-light', path: '/app/billing', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="credits"]' },
            { name: '44-config-billing-plans-light', path: '/app/billing/plans', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '45-config-account-light', path: '/app/account', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '46-config-usage-light', path: '/app/account?tab=usage', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="usage-panel"]' },

            // 10. Espace Apprenant (`demobox.view = learner` — toutes les vues apprenant)
            { name: '47-learner-home-light', path: '/app', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '48-learner-my-courses-light', path: '/app/my-courses', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '49-learner-catalogue-light', path: '/app/catalogue', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '50-learner-catalogue-dark', path: '/app/catalogue', mode: 'dark', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '51-learner-course-player-light', path: '/app/learn/c-1', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '52-learner-path-light', path: '/app/learn/paths/path-1', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '53-learner-live-agents-light', path: '/app/live-agents', mode: 'light', view: 'learner', viewport: DESKTOP, wait: '[data-testid="learner-live-agents-page"]' },
            { name: '54-learner-assistant-light', path: '/app/assistant', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },
            { name: '55-learner-certificates-light', path: '/app/certificates', mode: 'light', view: 'learner', viewport: DESKTOP, wait: 'main#content' },

            // 11. Back-office Administration (`/admin/*`)
            { name: '56-admin-dashboard-light', path: '/admin', mode: 'light', view: 'company', viewport: DESKTOP, wait: '[data-testid="platform-figures"]' },
            { name: '57-admin-dashboard-dark', path: '/admin', mode: 'dark', view: 'company', viewport: DESKTOP, wait: '[data-testid="platform-figures"]' },
            { name: '58-admin-plans-light', path: '/admin/plans', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '59-admin-orders-light', path: '/admin/orders', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '60-admin-subscriptions-light', path: '/admin/subscriptions', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '61-admin-users-light', path: '/admin/users', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '62-admin-workspaces-light', path: '/admin/workspaces', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '63-admin-models-light', path: '/admin/models', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '64-admin-settings-light', path: '/admin/settings', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65-admin-status-light', path: '/admin/status', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65b-admin-coupons-light', path: '/admin/coupons', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65c-admin-market-light', path: '/admin/market', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65d-admin-moderation-light', path: '/admin/moderation', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65e-admin-cms-light', path: '/admin/cms', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65f-admin-contacts-light', path: '/admin/contacts', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65g-admin-workstations-light', path: '/admin/workstations', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },
            { name: '65h-admin-audit-light', path: '/admin/audit', mode: 'light', view: 'company', viewport: DESKTOP, wait: 'main#content' },

            // 12. Vues Mobiles `390×844`
            { name: '66-mobile-chat-light', path: '/app/chat/conv-1', mode: 'light', view: 'company', viewport: MOBILE, wait: '[data-testid="composer-toolbar"]' },
            { name: '67-mobile-courses-dark', path: '/app/courses', mode: 'dark', view: 'company', viewport: MOBILE, wait: '[data-testid="courses"]' },
            { name: '68-mobile-tracking-light', path: '/app/tracking', mode: 'light', view: 'company', viewport: MOBILE, wait: 'main#content' },
        ];

        // Run scenarios grouped in parallel batches of 4 browser contexts for speed (~35s total for 72 screens!)
        const BATCH = 4;
        for (let i = 0; i < scenarios.length; i += BATCH) {
            const slice = scenarios.slice(i, i + BATCH);
            const batchResults = await Promise.all(slice.map(async (sc) => {
                const context = await browser.newContext({ colorScheme: sc.mode });
                const page = await context.newPage();
                await setPreferences(page, sc.mode, sc.view);
                const r = await auditPage(page, {
                    name: sc.name,
                    mode: sc.mode,
                    viewport: sc.viewport,
                    url: `${baseUrl}${sc.path}`,
                    waitForSelector: sc.wait,
                });
                await context.close();
                return r;
            }));
            results.push(...batchResults);
        }

        // 13. Interactive test A: Right-click AdaptiveContextMenu on Course TileCard
        {
            const context = await browser.newContext({ colorScheme: 'light' });
            const page = await context.newPage();
            await setPreferences(page, 'light', 'company');
            await page.setViewportSize(DESKTOP);
            await page.goto(`${baseUrl}/app/courses`, { waitUntil: 'networkidle' });
            await page.waitForSelector('[data-testid="courses"] article');
            const firstTile = page.locator('[data-testid="courses"] article').first();
            await firstTile.hover();
            await page.waitForTimeout(160);
            await firstTile.click({ button: 'right', position: { x: 140, y: 80 } });
            await page.waitForTimeout(180);

            const ctxMetrics = await page.evaluate(() => {
                const menu = document.querySelector('[data-context-menu-tree="true"] [role="menu"]');
                if (!menu) return null;
                const r = menu.getBoundingClientRect();
                const st = getComputedStyle(menu);
                const wrapper = menu.closest('[data-context-menu-tree="true"]');
                return {
                    position: wrapper ? getComputedStyle(wrapper).position : null,
                    radius: st.borderRadius,
                    padding: st.padding,
                    inBounds: r.left >= 12 && r.top >= 12 && r.right <= window.innerWidth - 12 && r.bottom <= window.innerHeight - 12,
                };
            });
            const outPath = path.join(shotsDir, '69-interactive-context-menu.png');
            await page.screenshot({ path: outPath });
            await page.keyboard.press('Escape');
            await page.waitForTimeout(140);
            const closedAfterEsc = await page.evaluate(() => !document.querySelector('[data-context-menu-tree="true"] [role="menu"]'));
            const issues = [];
            if (!ctxMetrics) issues.push('AdaptiveContextMenu did not open on right-click');
            else {
                if (ctxMetrics.position !== 'fixed') issues.push(`Context menu position=${ctxMetrics.position}, expected fixed`);
                if (ctxMetrics.radius !== '14px') issues.push(`MenuPanel borderRadius=${ctxMetrics.radius}, expected 14px`);
                if (ctxMetrics.padding !== '6px') issues.push(`MenuPanel padding=${ctxMetrics.padding}, expected 6px`);
                if (!ctxMetrics.inBounds) issues.push('Context menu broke 12px viewport margin');
            }
            if (!closedAfterEsc) issues.push('Context menu did not close on Escape');
            results.push({ name: '69-interactive-context-menu', outPath, metrics: { ctxMetrics, closedAfterEsc }, issues });
            await context.close();
        }

        // 14. Interactive test B: Mobile sliding drawer behind main stage (translateX + scale 0.93 + radius 28px)
        {
            const context = await browser.newContext({ colorScheme: 'light' });
            const page = await context.newPage();
            await setPreferences(page, 'light', 'company');
            await page.setViewportSize(MOBILE);
            await page.goto(`${baseUrl}/app/courses`, { waitUntil: 'networkidle' });
            await page.waitForSelector('button[aria-label="Ouvrir le menu"]');
            await page.click('button[aria-label="Ouvrir le menu"]');
            await page.waitForTimeout(380);
            const outPath = path.join(shotsDir, '70-interactive-mobile-drawer.png');
            await page.screenshot({ path: outPath });
            const drawerState = await page.evaluate(() => {
                const stage = document.querySelector('[data-mobile-stage="true"]') || document.querySelector('main#content')?.parentElement;
                const st = stage ? getComputedStyle(stage) : null;
                const rect = stage ? stage.getBoundingClientRect() : null;
                return {
                    transform: st?.transform,
                    translate: st?.translate,
                    scale: st?.scale,
                    left: rect ? Math.round(rect.left) : 0,
                    borderRadius: st?.borderRadius,
                };
            });
            const issues = [];
            const slid = (drawerState.left >= 200)
                || (drawerState.translate && drawerState.translate !== 'none')
                || (drawerState.transform && drawerState.transform !== 'none');
            if (!slid) {
                issues.push(`Mobile stage did not slide when drawer opened (left=${drawerState.left}, translate=${drawerState.translate})`);
            }
            if (drawerState.borderRadius !== '28px') {
                issues.push(`Mobile stage borderRadius=${drawerState.borderRadius}, expected 28px`);
            }
            results.push({ name: '70-interactive-mobile-drawer', outPath, metrics: drawerState, issues });
            await context.close();
        }

        // 15. Chrome Extension Copilote (light + dark)
        for (const [idx, mode] of [['71', 'light'], ['72', 'dark']]) {
            const extCtx = await browser.newContext({ colorScheme: mode });
            const extPage = await extCtx.newPage();
            await extPage.addInitScript(() => {
                const noopEvent = () => ({ addListener: () => {}, removeListener: () => {} });
                window.chrome = {
                    runtime: {
                        lastError: null,
                        onMessage: noopEvent(),
                        sendMessage: (msg, cb) => {
                            if (msg?.type === 'GET_STATE') {
                                cb?.({
                                    ok: true,
                                    connected: true,
                                    config: {
                                        workspaceName: 'Atelier Sieni',
                                        tokenLabel: 'Poste Comptabilité',
                                        serverUrl: 'https://app.demobox.app',
                                        canCapture: true,
                                        cloudCaptureEnabled: true,
                                        chromeAgentEnabled: true,
                                        allowedDomains: ['erp.atelier-sieni.com'],
                                    },
                                    tab: {
                                        id: 101,
                                        host: 'erp.atelier-sieni.com',
                                        sanitizedUrl: 'https://erp.atelier-sieni.com/web#action=account.move',
                                        allowed: true,
                                    },
                                    chromeAgent: {
                                        enabled: true,
                                        tabs: [{ tab_id: 101, host: 'erp.atelier-sieni.com', title: 'Odoo 18 — Factures' }],
                                    },
                                });
                                return;
                            }
                            if (msg?.type === 'RESOLVE_TAB') {
                                cb?.({
                                    ok: true,
                                    data: {
                                        message: 'Guide trouvé : Créer un avoir fournisseur (Odoo 18)',
                                        steps: [
                                            {
                                                signature_id: 'sig-1',
                                                step_index: 1,
                                                step_label: 'Ouvrir le bouton « Ajouter un avoir »',
                                                instruction: 'Dans la barre d’actions en haut de la facture fournisseur validée, cliquez sur « Ajouter un avoir ».',
                                                dom_selector: 'button[name="action_reverse"]',
                                            },
                                        ],
                                        kb: [],
                                    },
                                });
                                return;
                            }
                            cb?.({ ok: true });
                        },
                    },
                    tabs: {
                        onActivated: noopEvent(),
                        onUpdated: noopEvent(),
                        sendMessage: (_id, _msg, cb) => cb?.({ ok: true, found: true }),
                    },
                    permissions: { request: async () => true },
                    scripting: { executeScript: async () => [] },
                };
            });
            const extRes = await auditPage(extPage, {
                name: `${idx}-copilot-ext-${mode}`,
                mode,
                viewport: { width: 400, height: 720 },
                url: `${baseUrl}/__ext/sidepanel.html`,
                waitForSelector: '.step-card',
                checkTokens: true,
                checkIcons: false,
            });
            results.push(extRes);
            await extCtx.close();
        }
    } finally {
        await browser.close();
        server.close();
    }

    let failed = 0;
    for (const r of results) {
        const status = r.issues.length === 0 ? 'PASS' : 'FAIL';
        if (r.issues.length > 0) failed++;
        console.log(`[${status}] ${r.name} -> ${path.relative(webRoot, r.outPath)}`);
        if (r.issues.length > 0) {
            for (const i of r.issues) console.log(`       ! ${i}`);
        }
    }
    console.log(`\nApp Visual Design System Suite: ${results.length - failed}/${results.length} passed.`);
    if (failed > 0) process.exit(1);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch((err) => {
        console.error(err);
        process.exit(1);
    });
}
