vi.mock('../../resources/assets/js/app/api.js', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: {} }));
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import { imageOutputCount, imageOutputFiles } from '../../resources/assets/js/app/image-outputs.js';
import { createAdapterCostEstimate } from '../../resources/assets/js/app/visual-studio/graph.js';
import { quickModelParams } from '../../resources/assets/js/app/model-params.js';
import { canvasFunction } from './helpers/canva-callback.js';

describe('multiple image outputs', () => {
    for (const key of ['num_images', 'num_results', 'num_samples']) {
        it(`surfaces and estimates ${key} in Imagine and Visual Studio`, () => {
            const field = { key, type: 'integer', min: 1, max: 4 };
            const config = { params: [field] };
            const source = fs.readFileSync(new URL('../../resources/assets/js/app/imagine.js', import.meta.url), 'utf8');
            const keys = JSON.parse(source.match(/quickKeys: (\[[^\]]+\])/)[1].replaceAll("'", '"'));
            expect(quickModelParams([field], keys).map(f => f.key)).toEqual([key]);
            expect(imageOutputCount(config, { [key]: 3 })).toBe(3);
            expect(imageOutputCount(config, { [key]: 99 })).toBe(4);
            expect(createAdapterCostEstimate({ model: { config, estimation: 2 } }, 'image', { [key]: 3 }).cost).toBe(6);
        });
    }
    it('preserves old single-image responses and the ordered output list', () => {
        const files = [{ id: 'a', url: '/a' }, { id: 'b', url: '/b' }];
        expect(imageOutputFiles({ output_file: files[0] })).toEqual([files[0]]);
        expect(imageOutputFiles({ output_file: files[1], output_files: files })).toEqual(files);
        expect(imageOutputFiles(null)).toEqual([]);
        expect(imageOutputCount({}, { num_images: 4 })).toBe(1);
    });
    it('preserves every output and the selected image when saving a visual project', () => {
        const sanitize = canvasFunction('sanitizeMediaResourceForStorage', {
            sanitizeMediaFile: canvasFunction('sanitizeMediaFile'),
            sanitizeResourceParams: x => x, sanitizeResourceMeta: x => x,
        });
        const files = [{ id: 'a', url: '/a' }, { id: 'b', url: '/b' }];
        const saved = sanitize({ output_file: files[1], output_files: files });
        expect(saved.output_files.map(f => f.id)).toEqual(['a', 'b']);
        expect(saved.output_file.id).toBe('b');
    });
});
