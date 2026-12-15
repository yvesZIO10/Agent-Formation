// Bundles our pure-JS visual engine into a tiny offline IIFE for Chromium PDF exports
// (`StudioPdfRenderer` inlines `public/assets/visual-pdf-renderer.js` only when a document has ```visual blocks).
import fs from 'node:fs';
import path from 'node:path';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const entry = path.join(root, 'resources/assets/js/product/visuals/visual-pdf-renderer.js');
const outfile = path.join(root, 'public/assets/visual-pdf-bundle.iife.js');

fs.mkdirSync(path.dirname(outfile), { recursive: true });

await build({
    entryPoints: [entry],
    outfile,
    bundle: true,
    format: 'iife',
    platform: 'browser',
    target: ['chrome114'],
    minify: true,
    treeShaking: true,
    plugins: [
        {
            // `visual-dark-adapt.js` imports React only for `useAppDarkMode` (unused in headless PDF renderer).
            name: 'stub-react-for-pdf-renderer',
            setup(b) {
                b.onResolve({ filter: /^react$/ }, () => ({ path: 'react-stub', namespace: 'pdf-stub' }));
                b.onLoad({ filter: /.*/, namespace: 'pdf-stub' }, () => ({
                    contents: 'export const useEffect = () => {}; export const useState = (v) => [v, () => {}];',
                    loader: 'js',
                }));
            },
        },
    ],
});

const sizeKb = (fs.statSync(outfile).size / 1024).toFixed(1);
console.log(`build-visual-pdf-renderer: public/assets/visual-pdf-bundle.iife.js (${sizeKb} Ko)`);
