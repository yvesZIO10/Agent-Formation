// Retire de public/assets les bundles hachés absents du manifeste Vite
// (vite.config.mjs garde emptyOutDir:false car outDir = public).
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const manifestPath = path.join(root, 'public', '.vite', 'manifest.json');
const assetsDir = path.join(root, 'public', 'assets');

const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
const live = new Set();
for (const entry of Object.values(manifest)) {
    for (const file of [entry.file, ...(entry.css || []), ...(entry.assets || [])]) {
        const base = path.basename(file);
        live.add(base);
        live.add(`${base}.map`);
        live.add(`${base}.gz`);
    }
}
// Vite ?worker bundles are emitted in public/assets without a manifest entry; keep any worker referenced by a live chunk.
const workerRef = /assets\/([A-Za-z0-9._-]+-[A-Za-z0-9_-]{8}\.js)\b/g;
for (const name of [...live]) {
    if (!name.endsWith('.js')) {
        continue;
    }
    const full = path.join(assetsDir, name);
    if (!fs.existsSync(full)) {
        continue;
    }
    const source = fs.readFileSync(full, 'utf8');
    for (const match of source.matchAll(workerRef)) {
        live.add(match[1]);
        live.add(`${match[1]}.map`);
        live.add(`${match[1]}.gz`);
    }
}

let removed = 0;
for (const name of fs.readdirSync(assetsDir)) {
    if (!/-[A-Za-z0-9_-]{8}\.(js|css|json|svg)(\.map|\.gz)?$/.test(name) || live.has(name)) {
        continue;
    }
    fs.unlinkSync(path.join(assetsDir, name));
    removed++;
}

console.log(`prune-stale-assets: ${removed} fichier(s) retiré(s) de public/assets`);
