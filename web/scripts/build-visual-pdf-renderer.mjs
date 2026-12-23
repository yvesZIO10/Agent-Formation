// Bundles our pure-JS engines into offline IIFEs for the Chromium PDF exports of `StudioPdfRenderer`: the diagrams
// (inlined only when a document has ```visual blocks) and the slides of a presentation.
import fs from 'node:fs';
import path from 'node:path';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const visuals = path.join(root, 'resources/assets/js/product/visuals');
const outdir = path.join(root, 'public/assets');

fs.mkdirSync(outdir, { recursive: true });

await build({
    entryPoints: {
        'visual-pdf-bundle.iife': path.join(visuals, 'visual-pdf-renderer.js'),
        'slides-pdf-bundle.iife': path.join(visuals, 'slides-pdf-renderer.js'),
    },
    outdir,
    loader: { '.css': 'text' },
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

for (const name of ['visual-pdf-bundle.iife.js', 'slides-pdf-bundle.iife.js']) {
    const sizeKb = (fs.statSync(path.join(outdir, name)).size / 1024).toFixed(1);
    console.log(`build-visual-pdf-renderer: public/assets/${name} (${sizeKb} Ko)`);
}
