import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(
    path.join(root, 'resources/views/templates/app/chat.twig'),
    'utf8'
);

/**
 * The last exchange reserves a screen of height so the question stays at the
 * top while the answer writes itself underneath. That reserve used to stay
 * after the answer was finished: a short reply left a screen of emptiness and
 * the scroll to the bottom pushed every earlier message out of view.
 */
describe('the height the chat reserves under the last exchange', () => {
    it('is bound to a running generation, never applied unconditionally', () => {
        const reserve = /last:min-h-\[calc\(100dvh-18rem\)\]/g;
        const occurrences = template.match(reserve) || [];

        // One place only: inside the class expression that reads the run state.
        expect(occurrences).toHaveLength(1);
        expect(template).toMatch(
            /:class="hasActiveGeneration \? 'last:min-h-\[calc\(100dvh-18rem\)\] lg:last:min-h-\[calc\(100dvh-15\.5rem\)\]' : ''"/
        );
    });

    it('keeps the reserve out of the static class list of the wrapper', () => {
        const wrapper = template
            .split('\n')
            .find(line => line.includes('has-[[data-editing]]:[&_[data-branch-nav]]:hidden'));

        expect(wrapper).toBeTruthy();
        expect(wrapper).not.toContain('min-h-[calc(100dvh');
    });
});
