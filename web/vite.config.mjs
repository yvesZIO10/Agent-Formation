import { defineConfig, loadEnv } from 'vite';
import tailwindcss from "@tailwindcss/vite";
import react from '@vitejs/plugin-react';
import fs from 'fs';
import FullReload from 'vite-plugin-full-reload';

// Tabler ships filled icons as a separate font whose classes collide with the
// outline ones (`.ti-circle-check` exists in both). Re-emit the filled glyphs
// as `.ti-<name>-filled` so both fonts load side by side and existing markup,
// stored icon names and extensions keep working.
function tablerFilled() {
    const marker = '/* @tabler-filled-glyphs */';
    const source = './node_modules/@tabler/icons-webfont/dist/tabler-icons-filled.min.css';

    return {
        name: 'tabler-filled-glyphs',
        enforce: 'pre',
        transform(code, id) {
            if (!id.split('?')[0].endsWith('resources/assets/css/icons.css')) {
                return null;
            }

            const names = [...fs.readFileSync(source, 'utf8')
                .matchAll(/\.ti-([a-z0-9-]+):before\{content:"([^"]+)"\}/g)];

            if (names.length === 0) {
                this.error('No filled glyphs found in ' + source + '; the Tabler CSS format may have changed.');
            }

            const selectors = names.map(([, name]) => `.ti-${name}-filled`).join(',');
            const glyphs = names
                .map(([, name, content]) => `.ti-${name}-filled:before{content:"${content}"}`)
                .join('');

            return code.replace(marker, `${selectors}{font-family:"tabler-icons-filled" !important}${glyphs}`);
        },
    };
}

let input = {
    base: './resources/assets/js/base/index.js',
    app: './resources/assets/js/app/index.js',
    auth: './resources/assets/js/auth/index.js',
    admin: './resources/assets/js/admin/index.js',
    visualStudioShared: './resources/assets/js/visual-studio-shared.jsx',
    clientPresentationPublic: './resources/assets/js/client-presentation-public.js',
    style: './resources/assets/css/index.css',
    icons: './resources/assets/css/icons.css',
    visualStudioSharedStyle: './resources/assets/css/visual-studio-shared.css',
};

if (fs.existsSync('./resources/assets/js/install/index.js')) {
    input.install = './resources/assets/js/install/index.js';
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const devServerHost = env.VITE_DEV_SERVER_HOST || '127.0.0.1';
    const devServerPort = Number(env.VITE_DEV_SERVER_PORT || '5173');

    return {
        root: './', // Source files directory
        base: '/', // Base public path for assets
        publicDir: 'resources/static',
        build: {
            manifest: true,
            outDir: 'public', // Where Vite outputs the built assets
            assetsDir: 'assets', // The directory where Vite places the generated assets
            emptyOutDir: false, // Clean the output directory before each build
            rollupOptions: {
                input: input,
            },
        },
        optimizeDeps: {
            include: [
                'alpinejs',
                'react',
                'react-dom/client',
                '@xyflow/react',
                '@alpinejs/mask',
                '@alpinejs/sort',
                '@ryangjchandler/alpine-tooltip',
                'apexcharts',
                'card-validator',
                'eventsource-parser',
                'fast-blurhash',
                'filesize',
                'highlight.js',
                'jwt-decode',
                'remarkable',
                'restricted-input',
                'wavesurfer.js',
                'katex',
                'libphonenumber-js',
                'morphdom',
                '@tiptap/core',
                '@tiptap/pm/model',
                '@tiptap/pm/state',
                '@tiptap/pm/view',
                '@tiptap/starter-kit',
                '@tiptap/extension-list',
                '@tiptap/extension-table',
                '@tiptap/extension-highlight',
                '@tiptap/extensions',
                'lexical',
                '@lexical/plain-text',
                '@lexical/history',
            ], // Explicitly include required dependencies
        },
        server: {
            host: devServerHost,
            cors: true,
            strictPort: true,
            port: devServerPort,
            hmr: {
                host: devServerHost,
                clientPort: devServerPort,
                overlay: true,
            },
            // Scripts Windows verrouillés (install-local-cron.ps1) faisaient
            // tomber le serveur au démarrage ; le front n'en dépend pas.
            watch: { ignored: ['**/scripts/**', '**/var/**', '**/vendor/**', '**/.pnpm-store/**'] },
        },
        css: {
            devSourcemap: true,
        },
        plugins: [
            tablerFilled(),
            react(),
            tailwindcss(),
            FullReload([
                './resources/**/*.twig',
                // './resources/**/*.css',
            ])
        ]
    };
});
