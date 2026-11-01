import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { modelParamBindings, paramOptions } from '../../resources/assets/js/app/model-params.js';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

function panelOn(params) {
    const panel = { ...modelParamBindings(), params: {}, original: {} };
    panel.activeModelConfig = () => ({ params });
    panel.shouldShowModelParam = () => true;
    panel.refreshQuickParams();

    return panel;
}

const option = (key) => ({ key, label: key, options: [{ value: 'a', label: 'A' }] });

/**
 * One implementation of the parameters, Portia's: a few chips on the
 * composer, every field in the options modal. Both write `params[key]`.
 */
describe('the parameters of a model', () => {
    it('puts at most three common settings on the composer, as Portia does', () => {
        const panel = panelOn([option('seed'), option('quality'), option('aspect_ratio'), option('resolution'), option('duration')]);

        expect(panel.quickParamsList.map(field => field.key)).toEqual(['aspect_ratio', 'resolution', 'duration']);
    });

    it('follows the studio chip list, as V5 does', () => {
        const panel = { ...modelParamBindings(), params: {}, original: {}, quickKeys: ['size', 'quality'] };
        panel.activeModelConfig = () => ({ params: [option('num_images'), option('quality'), option('size')] });
        panel.shouldShowModelParam = () => true;
        panel.refreshQuickParams();

        expect(panel.quickParamsList.map(field => field.key)).toEqual(['size', 'quality']);
    });

    it('lists every field in the options modal, common ones first', () => {
        const panel = panelOn([option('seed'), option('aspect_ratio')]);

        expect(panel.paramsList.map(field => field.key)).toEqual(['aspect_ratio', 'seed']);
    });

    it('offers an image count as a menu of values, not a stepper', () => {
        const count = { key: 'num_images', label: 'Images', type: 'integer', min: 1, max: 4 };

        expect(paramOptions(count).map(o => o.value)).toEqual([1, 2, 3, 4]);
        expect(panelOn([count]).quickParamsList.map(field => field.key)).toEqual(['num_images']);
    });

    it('shows the field name until a value is chosen, then the value', () => {
        const panel = panelOn([{ key: 'aspect_ratio', label: 'Aspect ratio', options: [{ value: '16:9', label: '16:9' }] }]);
        const field = panel.quickParamsList[0];

        expect(panel.paramLabel(field)).toBe('Aspect ratio');

        panel.params.aspect_ratio = '16:9';
        expect(panel.paramLabel(field)).toBe('Landscape 16:9');
    });

    it('draws the chips and the modal fields from those two lists', () => {
        const chips = read('resources/views/snippets/composer-chips.twig');

        expect(chips).toContain('x-for="f in quickParamsList"');
        expect(chips).toContain('x-for="option in paramOptions(f)"');
        expect(read('resources/views/snippets/studio-options-fields.twig')).toContain('x-for="f in paramsList"');
    });
});
