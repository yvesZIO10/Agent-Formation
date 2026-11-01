import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

import { modelParamBindings } from '../../resources/assets/js/app/model-params.js';

// 27/10: Remix gave back the prompt alone; each reference picture now goes back to its zone.
describe('Remix puts every reference back where it was', () => {
    it('fills the model\'s own zones and hands the main references to the studio', async () => {
        globalThis.fetch = vi.fn(async url => ({ blob: async () => new Blob(['x'], { type: url.endsWith('.mp4') ? 'video/mp4' : 'image/png' }) }));
        const studio = { ...modelParamBindings(), media: {}, activeMediaInputs: () => [{ key: 'style_reference' }] };

        const rest = await studio.restoreInputFiles({
            input_files: [
                { url: 'https://cdn.test/main.png', meta: { name: 'main.png', slot: 'images' } },
                { url: 'https://cdn.test/style.png', meta: { name: 'style.png', slot: 'media_style_reference' } },
                { url: 'https://cdn.test/gone.png', meta: { name: 'gone.png', slot: 'media_other_model_zone' } },
                { url: 'https://cdn.test/old.png', meta: { name: 'old.png' } },
            ],
        });

        expect(studio.media.style_reference.map(file => file.name)).toEqual(['style.png']);
        expect(rest.map(file => file.name)).toEqual(['main.png', 'gone.png', 'old.png']);
    });
});
