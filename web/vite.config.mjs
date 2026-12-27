import { defineConfig, loadEnv } from 'vite';
import tailwindcss from "@tailwindcss/vite";
import react from '@vitejs/plugin-react';
import FullReload from 'vite-plugin-full-reload';

/**
 * Rewrites named barrel imports from `@tabler/icons-react` to direct per-icon ESM imports
 * so Vite/Rollup only parses the ~250 icons actually used instead of all 5,900+ icons.
 */
export function tablerDirectImports() {
    const re = /import\s*\{([^}]*)\}\s*from\s*['"]@tabler\/icons-react['"]\s*;?/g;
    return {
        name: 'tabler-direct-imports',
        enforce: 'pre',
        transform(code, id) {
            if (!/\.(?:jsx?|tsx?)(?:\?.*)?$/.test(id) || id.includes('node_modules') || !code.includes('@tabler/icons-react')) {
                return null;
            }
            const next = code.replace(re, (_match, inner) => {
                const lines = [];
                for (const raw of inner.split(',')) {
                    const clean = raw.trim();
                    if (!clean) continue;
                    const [imported, local] = clean.split(/\s+as\s+/).map((s) => s.trim());
                    lines.push(`import ${local || imported} from '@tabler/icons-react/dist/esm/icons/${imported}.mjs';`);
                }
                return lines.join('\n');
            });
            return next === code ? null : { code: next, map: null };
        },
    };
}

const input = {
    product: './resources/assets/js/product/main.jsx',
    productStyle: './resources/assets/css/product.css',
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
                output: {
                    manualChunks(id) {
                        if (!id.includes('node_modules')) return undefined;
                        if (/[\\/]node_modules[\\/](react|react-dom|scheduler|react-router|react-router-dom|@remix-run)[\\/]/.test(id)) {
                            return 'vendor-react';
                        }
                        if (/[\\/]node_modules[\\/](@radix-ui|@tabler[\\/]icons-react|sonner|clsx|tailwind-merge|class-variance-authority)[\\/]/.test(id)) {
                            return 'vendor-ui';
                        }
                        if (/[\\/]node_modules[\\/](@tiptap|prosemirror-|orderedmap|rope-sequence|w3c-keyname)[\\/]/.test(id)) {
                            return 'vendor-editor';
                        }
                        return undefined;
                    },
                },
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
            tablerDirectImports(),
            react(),
            tailwindcss(),
            FullReload([
                './resources/**/*.twig',
            ])
        ]
    };
});
