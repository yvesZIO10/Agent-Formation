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

const input = {
    base: './resources/assets/js/base/index.js',
    product: './resources/assets/js/product/main.jsx',
    productStyle: './resources/assets/css/product.css',
    admin: './resources/assets/js/admin/index.js',
    style: './resources/assets/css/index.css',
    icons: './resources/assets/css/icons.css',
};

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
