import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { defineConfig } from 'vite';
import { tablerDirectImports } from '../vite.config.mjs';

export default defineConfig({
    root: import.meta.dirname,
    plugins: [tablerDirectImports(), react(), tailwindcss()],
    server: { fs: { allow: ['..'] } },
});
