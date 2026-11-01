import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * Quoting must capture what the reader sees, not what the DOM holds.
 *
 * `Range.toString()` concatenates text-node data and ignores CSS, so quoting a
 * sentence dragged in the citation chip's label and the whole of its hover
 * card — hidden with `visibility`, which that method cannot see:
 *
 *     tiser sa productioninstagram+1instagramDormir Au Courant on Instagram…
 *
 * The behaviour itself needs a layout engine and is covered by
 * `npm run test:quote-selection`, which runs it in Chromium. These guard the
 * wiring, which that spec does not reach.
 */
describe('what a quote captures', () => {
    const chat = read('resources/assets/js/app/chat.js');
    const selection = read('resources/assets/js/base/selection.js');

    it('never reads a selection with range.toString()', () => {
        expect(chat).not.toContain('range.toString()');
        expect(chat).toContain("import { selectionText } from '../base/selection'");
    });

    it('uses it at every place a selection becomes text', () => {
        // The popup's dataset and the guard that decides whether to show it at
        // all must read the same rendered text; a fix on one only would be
        // invisible. They share a single binding rather than each calling out.
        expect(chat).toContain('let text = selectionText(range);');
        expect(chat).toContain("if (text.trim() == '') {");
        expect(chat).toContain('this.$refs.quote.dataset.value = text;');
    });

    it('drops what is not rendered, and the attribution chips with it', () => {
        expect(selection).toContain("style.display !== 'none' && style.visibility !== 'hidden'");
        expect(selection).toContain(".watch-cite, [aria-hidden=\"true\"]");
    });

    it('drops the whole subtree of a hidden element, not just its own text', () => {
        expect(selection).toContain('NodeFilter.FILTER_REJECT');
    });

    it('is exercised against a real browser', () => {
        const scripts = JSON.parse(read('package.json')).scripts;

        expect(scripts['test:quote-selection']).toBe('node tests/e2e/quote-selection.mjs');
        expect(fs.existsSync(path.join(root, 'tests/e2e/quote-selection.mjs'))).toBe(true);
    });
});
