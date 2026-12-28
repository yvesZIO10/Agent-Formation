// Generates lean `<locale>.public.json` catalogs containing only the translations
// needed by public/marketing/auth/formation/webinar-public pages (plus shared UI/base),
// so visitors on `/`, `/tarifs`, `/guides`, `/aide`, `/login` never download the full
// `/app` + `/admin` dictionary.
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const localesDir = path.join(root, 'resources', 'assets', 'locales', 'generated');
const jsRoot = path.join(root, 'resources', 'assets', 'js');

const PUBLIC_SEEDS = [
    'product/main.jsx',
    'product/lib.js',
    'product/common.jsx',
    'product/ui',
    'base',
    'product/pages/public-frame.jsx',
    'product/pages/mega-menu.jsx',
    'product/pages/LandingFooter.jsx',
    'product/pages/welcome',
    'product/pages/tarifs.jsx',
    'product/pages/resources.jsx',
    'product/pages/contact.jsx',
    'product/pages/securite.jsx',
    'product/pages/policy.jsx',
    'product/pages/auth.jsx',
    'product/pages/modules',
    'product/pages/solutions',
    'product/pages/market.jsx',
    'product/pages/basket.jsx',
    'product/pages/purchases.jsx',
    'product/pages/webinar-public.jsx',
    'product/pages/webinar-live.jsx',
];

const APP_ONLY_PREFIXES = [
    path.join(jsRoot, 'product', 'admin'),
    path.join(jsRoot, 'product', 'shell.jsx'),
    path.join(jsRoot, 'product', 'canvas'),
    path.join(jsRoot, 'editor'),
];

const files = new Set();

function isAppOnly(absPath) {
    return APP_ONLY_PREFIXES.some((prefix) => absPath === prefix || absPath.startsWith(prefix + path.sep));
}

function resolveJsFile(baseDir, spec) {
    if (!spec.startsWith('.')) return null;
    const raw = path.resolve(baseDir, spec);
    const candidates = [
        raw,
        `${raw}.js`,
        `${raw}.jsx`,
        path.join(raw, 'index.js'),
        path.join(raw, 'index.jsx'),
    ];
    for (const c of candidates) {
        if (fs.existsSync(c) && fs.statSync(c).isFile()) {
            return c;
        }
    }
    return null;
}

function addFileOrDir(absPath) {
    if (!fs.existsSync(absPath) || isAppOnly(absPath)) return;
    const stat = fs.statSync(absPath);
    if (stat.isDirectory()) {
        for (const entry of fs.readdirSync(absPath)) {
            addFileOrDir(path.join(absPath, entry));
        }
        return;
    }
    if (!/\.(jsx?|mjs)$/.test(absPath) || files.has(absPath)) return;
    files.add(absPath);

    // Follow static relative imports only (never lazy dynamic imports from main.jsx).
    const code = fs.readFileSync(absPath, 'utf8');
    const dir = path.dirname(absPath);
    for (const match of code.matchAll(/\b(?:import|export)\s+(?:[^'"]*?\s+from\s+)?['"](\.[^'"]+)['"]/g)) {
        const target = resolveJsFile(dir, match[1]);
        if (target && !isAppOnly(target)) {
            addFileOrDir(target);
        }
    }
}

for (const rel of PUBLIC_SEEDS) {
    addFileOrDir(path.join(jsRoot, rel));
}

const unescape = (s) => s.replace(/\\(.)/g, '$1');
const publicKeys = new Set([
    // Common server/API auth & public form messages translated dynamically in lib.js
    'Invalid credentials',
    'Invalid email or password.',
    'Email already in use.',
    'This email is already registered.',
    'Too many requests. Please try again later.',
    'Validation failed.',
    'Something went wrong.',
    'Unauthorized',
    'Forbidden',
    'Not found',
    'Session expired',
    'This link has expired.',
    'Invalid token.',
]);

const CALL_RE = /\b(__|noop__|n__|p__)\s*\(\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")(?:\s*,\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)"))?/g;

for (const file of files) {
    const code = fs.readFileSync(file, 'utf8');
    for (const match of code.matchAll(CALL_RE)) {
        const fn = match[1];
        const arg1 = match[2] ?? match[3];
        const arg2 = match[4] ?? match[5];
        if (arg1 != null) {
            const k1 = unescape(arg1);
            publicKeys.add(k1);
            if (fn === 'p__' && arg2 != null) {
                const k2 = unescape(arg2);
                publicKeys.add(k2);
                publicKeys.add(`${k1}\u0004${k2}`);
            }
            if (fn === 'n__' && arg2 != null) {
                publicKeys.add(unescape(arg2));
            }
        }
    }
}

let generated = 0;
for (const entry of fs.readdirSync(localesDir)) {
    if (!entry.endsWith('.json') || entry.endsWith('.public.json')) {
        continue;
    }
    const fullPath = path.join(localesDir, entry);
    const fullCatalog = JSON.parse(fs.readFileSync(fullPath, 'utf8'));
    const slim = {};
    for (const key of publicKeys) {
        if (Object.prototype.hasOwnProperty.call(fullCatalog, key)) {
            slim[key] = fullCatalog[key];
        }
    }
    const outName = entry.replace(/\.json$/, '.public.json');
    const outPath = path.join(localesDir, outName);
    const json = JSON.stringify(slim);
    fs.writeFileSync(outPath, json, 'utf8');
    generated++;
    if (entry === 'fr-FR.json') {
        const fullKb = (fs.statSync(fullPath).size / 1024).toFixed(1);
        const slimKb = (Buffer.byteLength(json, 'utf8') / 1024).toFixed(1);
        console.log(
            `split-locales: ${outName} = ${Object.keys(slim).length}/${Object.keys(fullCatalog).length} clés (${fullKb} Ko -> ${slimKb} Ko)`
        );
    }
}
console.log(`split-locales: ${generated} catalogue(s) public généré(s) depuis ${files.size} fichier(s) source`);
