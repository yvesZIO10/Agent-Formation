// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import Alpine from 'alpinejs';

// The list filters announce themselves with an `lc.filtered` event. Alpine
// reads a dot in an x-on name as a modifier, so `@lc.filtered` listens to
// `lc` and never fires: the dotted name must be written `@lc-filtered.dot`.
describe('lc.filtered listeners', () => {
    it('reach the page when written with the dot modifier', async () => {
        document.body.innerHTML = `
            <div x-data="{ query: '' }">
                <div @lc-filtered.dot.window="query = $event.detail.query"></div>
                <span x-text="query"></span>
            </div>`;
        Alpine.start();
        window.dispatchEvent(new CustomEvent('lc.filtered', { detail: { query: 'Aurore' } }));
        await Alpine.nextTick();
        expect(document.querySelector('span').textContent).toBe('Aurore');
        Alpine.destroyTree(document.body);
    });

    it('are never written with a bare dot in a template', () => {
        for (const template of [
            'resources/views/templates/app/work-folders.twig',
            'resources/views/templates/admin/agents.twig',
            'resources/views/templates/admin/agent-resources.twig',
        ]) {
            expect(readFileSync(template, 'utf8')).not.toContain('@lc.filtered');
        }
    });
});
