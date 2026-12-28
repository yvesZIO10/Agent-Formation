// The editor (documents, slides, diagrams, Word and PowerPoint files) is used outside DemoBox too: what it loads must
// stay in its folder and in the few shared files below, none of which knows the page, the account or the server.
import path from 'node:path';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const js = 'resources/assets/js/';
const shared = [
    'base/highlight.js', 'base/markdown.js', 'base/safe-urls.js', 'base/translate.js',
    'product/lib/ui.js', 'product/components/ui/Controls.jsx', 'product/components/ui/Icon.jsx', 'product/components/ui/Overlays.jsx',
    ...['button', 'dialog', 'dropdown-menu', 'icon-button', 'input', 'keys', 'tooltip'].map((name) => `product/ui/${name}.jsx`),
    'product/ui/layer.js', 'product/ui/popdown.js',
].map((file) => js + file);

const { metafile } = await build({
    absWorkingDir: root,
    entryPoints: [`${js}editor/index.js`],
    bundle: true,
    write: false,
    metafile: true,
    format: 'esm',
    outdir: 'unused',
    jsx: 'automatic',
    packages: 'external',
    logLevel: 'error',
});

const errors = Object.entries(metafile.inputs)
    .filter(([file]) => !file.startsWith(`${js}editor/`) && !shared.includes(file))
    .map(([file]) => {
        const from = Object.entries(metafile.inputs).filter(([, input]) => input.imports.some((i) => i.path === file)).map(([name]) => name);
        return `${file}, demandé par ${from.join(', ')}`;
    });
if (errors.length > 0) {
    console.error(`L'éditeur dépend de DemoBox (passer par editor/host.js ou une propriété) :\n${errors.join('\n')}`);
    process.exit(1);
}
console.log(`check-editor-module: ${Object.keys(metafile.inputs).length} fichiers, aucun lien avec DemoBox`);
