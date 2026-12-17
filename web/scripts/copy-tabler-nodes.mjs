// Copies Tabler's 5,000+ outline icon node definitions into public/assets so the
// admin plan icon picker can lazy-fetch them without bloating Vite JS bundles.
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const src = path.join(root, 'node_modules', '@tabler', 'icons', 'tabler-nodes-outline.json');
const dstDir = path.join(root, 'public', 'assets');
const dst = path.join(dstDir, 'tabler-nodes-outline.json');

fs.mkdirSync(dstDir, { recursive: true });
fs.copyFileSync(src, dst);
const sizeKb = (fs.statSync(dst).size / 1024).toFixed(1);
console.log(`copy-tabler-nodes: public/assets/tabler-nodes-outline.json (${sizeKb} Ko)`);
