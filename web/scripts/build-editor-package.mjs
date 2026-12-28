/**
 * The editor of shared documents, built for another project: `node scripts/build-editor-package.mjs <folder> [tokens.css]`.
 * Written there: `dist/` (its code, its styles). React and Yjs stay those of the project; everything else is inside.
 * Its styles apply only under `.ds-editor`, with the colours of `tokens.css` over ours.
 */
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { build } from 'vite';
import { tablerDirectImports } from '../vite.config.mjs';

const root = path.resolve(import.meta.dirname, '..');
const [folder, tokens] = process.argv.slice(2);
if (!folder) {
    console.error('Usage : node scripts/build-editor-package.mjs <dossier du paquet> [tokens.css du projet]');
    process.exit(1);
}
const outDir = path.resolve(folder, 'dist');
const postcss = createRequire(createRequire(import.meta.url).resolve('vite'))('postcss');

/** The French words of the files that are really in the package. */
const all = JSON.parse(fs.readFileSync(path.join(root, 'resources/assets/locales/generated/fr-FR.json'), 'utf8'));
const seen = new Set();
const words = {
    name: 'editor-messages',
    resolveId: (id) => (id === 'virtual:editor-messages' ? `\0${id}` : null),
    load: (id) => (id === '\0virtual:editor-messages' ? 'export default __EDITOR_MESSAGES__;' : null),
    transform(code, id) {
        if (!id.includes('node_modules')) for (const key of Object.keys(all)) if (!seen.has(key) && (code.includes(`'${key.replace(/'/g, "\\'")}'`) || code.includes(JSON.stringify(key)))) seen.add(key);
        return null;
    },
    renderChunk(code) {
        const fr = Object.fromEntries([...seen].sort().map((key) => [key, all[key]]));
        return code.includes('__EDITOR_MESSAGES__') ? { code: code.replace('__EDITOR_MESSAGES__', () => JSON.stringify({ fr })), map: null } : null;
    },
};

const SCOPE = '.ds-editor';
function scoped(selector) {
    const s = selector.trim();
    if (/^(:root|:host|html|body)$/.test(s)) return SCOPE;
    if (/^\[data-(theme|mode)=[^\]]+\]$/.test(s)) return SCOPE + s;
    return `:where(${SCOPE}) ${s.replace(/^(:root|:host|html|body)\s+/, '')}`;
}
function scopeCss(css) {
    const sheet = postcss.parse(css);
    // The fonts are those of the project.
    sheet.walkAtRules('font-face', (rule) => { rule.remove(); });
    sheet.walkRules((rule) => {
        if (rule.parent.type === 'rule' || /keyframes$/.test(rule.parent.name || '')) return;
        rule.selectors = [...new Set(rule.selectors.map(scoped))];
    });
    return sheet.toString();
}

const colours = tokens ? fs.readFileSync(tokens, 'utf8') : '';
const entry = path.join(root, 'resources/assets/js/editor/package.jsx');
fs.rmSync(outDir, { recursive: true, force: true });
await build({
    root,
    configFile: false,
    publicDir: false,
    logLevel: 'warn',
    define: { 'process.env.NODE_ENV': '"production"' },
    plugins: [
        words, tablerDirectImports(), react(), tailwindcss(),
        {
            name: 'scoped-styles',
            enforce: 'post',
            generateBundle(_, bundle) {
                for (const [name, file] of Object.entries(bundle)) {
                    if (/\.(woff2?|ttf)$/.test(name)) delete bundle[name];
                    else if (name.endsWith('.css')) file.source = scopeCss(`${file.source}\n${colours}`);
                }
            },
        },
    ],
    build: {
        outDir,
        emptyOutDir: true,
        target: 'es2022',
        cssCodeSplit: false,
        assetsInlineLimit: 0,
        lib: { entry: { index: entry }, formats: ['es'], cssFileName: 'style' },
        rollupOptions: {
            external: [/^react($|\/)/, /^react-dom($|\/)/, 'yjs'],
            output: { chunkFileNames: '[name].js', entryFileNames: '[name].js' },
        },
    },
});
for (const name of fs.readdirSync(outDir)) if (/\.(woff2?|ttf)$/.test(name)) fs.rmSync(path.join(outDir, name));
const commit = execFileSync('git', ['rev-parse', '--short', 'HEAD'], { cwd: root }).toString().trim();
const index = path.join(outDir, 'index.js');
fs.writeFileSync(index, `/* Made by scripts/build-editor-package.mjs of the editor's own project (${commit}): change it there. */\n${fs.readFileSync(index, 'utf8')}`);
for (const name of fs.readdirSync(outDir)) console.log(name, Math.round(fs.statSync(path.join(outDir, name)).size / 1024), 'Ko');
console.log(`${seen.size} textes français`);
