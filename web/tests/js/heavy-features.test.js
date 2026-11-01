import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import {
    getHighlighter,
    highlightCode,
    loadHighlightLanguage,
} from '../../resources/assets/js/base/highlight.js';

const root = process.cwd();
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

describe('heavy feature loading', () => {
    it('registers only the approved common Highlight.js languages initially', async () => {
        expect(getHighlighter().listLanguages().sort()).toEqual([
            'bash',
            'css',
            'diff',
            'javascript',
            'json',
            'markdown',
            'php',
            'plaintext',
            'python',
            'sql',
            'typescript',
            'xml',
            'yaml',
        ]);

        await loadHighlightLanguage('go');
        expect(getHighlighter().getLanguage('go')).toBeTruthy();
        expect(await highlightCode('package main', 'go')).toContain('package');
    });

    it('creates Chat audio infrastructure only from an audio action', () => {
        const source = read('resources/assets/js/app/chat.js');
        const init = source.slice(source.indexOf('        init() {'), source.indexOf('        destroy() {'));
        const recording = source.slice(source.indexOf('        startRecording() {'));

        expect(init).not.toContain('ensureAudioContext()');
        expect(recording).toContain('ensureAudioContext()');
        expect(init).not.toContain('fetchHistory()');
        expect(init).not.toContain('getAssistants()');
    });

    it('loads ApexCharts only after its chart is near the viewport', () => {
        const source = read('resources/assets/js/base/chart.js');

        expect(source).not.toMatch(/^import ApexCharts/m);
        expect(source).toContain("import('apexcharts')");
        expect(source).toContain('new IntersectionObserver');
    });

    it('suspends Editor collaboration and backs off unchanged polling', () => {
        const source = read('resources/assets/js/app/editor.js');

        expect(source).toContain("document.addEventListener('visibilitychange'");
        expect(source).toContain('nextDelay = 30000');
        expect(source).toContain('nextDelay = 60000');
        expect(source).toContain('this.$refs.holder.addEventListener');
        expect(source).not.toContain('this.toolboxObserver.observe(document.body');
    });

    it('keeps a new Visual Studio canvas local until its first edit', () => {
        const source = read('resources/assets/js/app/visual-studio.jsx');
        const hydration = source.slice(
            source.indexOf('const hydrateProjectFromServer'),
            source.indexOf('const onInit'),
        );

        expect(hydration).not.toContain("api.post('/visual-studio/projects'");
        expect(source).toContain('createProjectOnFirstChange');
        expect(source).toContain('onlyRenderVisibleElements');
        expect(source).toContain("lazy(() => import('./visual-studio/media-preview.jsx'))");
    });
});
