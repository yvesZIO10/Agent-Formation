import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { paramValueLabel, sizeOptionMeta } from '../../resources/assets/js/app/model-params.js';

// Exigence 2·3 — un même nom de format d'un modèle à l'autre : GPT Image 2
// disait « Carré HD », Nano Banana Pro « 16:9 » brut.
describe('format labels are the same whatever the model', () => {
    it('names raw ratios by orientation', () => {
        expect(sizeOptionMeta('16:9').label).toBe('Landscape 16:9');
        expect(sizeOptionMeta('9:16').label).toBe('Portrait 9:16');
        expect(sizeOptionMeta('1:1').label).toBe('Square 1:1');
        expect(sizeOptionMeta('21:9').label).toBe('Cinema 21:9');
        expect(sizeOptionMeta('2.35:1').label).toBe('Cinema 2.35:1');
        expect(sizeOptionMeta('16:9').ratio).toBe('16:9');
    });

    it('names pixel sizes by orientation', () => {
        expect(sizeOptionMeta('1024x1536').label).toBe('Portrait 1024×1536');
        expect(sizeOptionMeta('1536x1024').label).toBe('Landscape 1536×1024');
        expect(sizeOptionMeta('1024x1024').label).toBe('Square 1024×1024');
    });

    it('keeps the named presets and leaves the rest alone', () => {
        expect(sizeOptionMeta('square_hd').label).toBe('Square HD');
        expect(sizeOptionMeta('auto_4K').label).toBe('Auto 4K');
        expect(sizeOptionMeta('1080p').label).toBeNull();
    });

    it('shows the harmonised name on the pill for a ratio field', () => {
        const field = { key: 'aspect_ratio', options: [{ value: '16:9', label: '16:9' }] };
        expect(paramValueLabel(field, '16:9')).toBe('Landscape 16:9');
    });
});
