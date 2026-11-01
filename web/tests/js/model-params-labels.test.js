import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { describeModelParam, optionLabel } from '../../resources/assets/js/app/model-params.js';

/**
 * Exigence 11 : les libellés connus du registre passent par le catalogue.
 * Sans catalogue (ces tests), le libellé source anglais revient tel quel.
 */
describe('les libellés du registre', () => {
    it('nomment le curseur du visage par ce qu’il fait, pas par sa clé', () => {
        expect(describeModelParam({ key: 'guidance_scale', label: 'Enhancement strength' }).label).toBe('Enhancement strength');
        expect(describeModelParam({ key: 'guidance_scale', label: 'Guidance scale' }).label).toBe('Guidance strength');
    });

    it('traduisent les valeurs connues et laissent les autres telles quelles', () => {
        expect(optionLabel({ value: 'mask', label: 'Mask' })).toBe('Mask');
        expect(optionLabel({ value: 'true', label: 'True' })).toBe('True');
        expect(optionLabel({ value: 'none', label: 'None' })).toBe('No option');
        expect(optionLabel({ value: '1080p', label: '1080p' })).toBe('1080p');
        expect(optionLabel('4K')).toBe('4K');
    });
});

describe('un réglage nommé par le registre', () => {
    it('perd l’aide et les bornes de sa clé, qui parlaient d’autre chose', () => {
        const meta = describeModelParam({ key: 'guidance_scale', label: 'Enhancement strength' });
        expect(meta.help).toBeNull();
        expect(meta.minLabel).toBeNull();
    });
});

describe('avec le catalogue français', () => {
    it('affiche le français du catalogue, clé et registre confondus', () => {
        globalThis.locale = { messages: {
            'Enhancement strength': 'Intensité de l’amélioration',
            'Guidance strength': 'Force de guidage',
            'No option': 'Aucun',
        } };

        try {
            expect(describeModelParam({ key: 'guidance_scale', label: 'Enhancement strength' }).label).toBe('Intensité de l’amélioration');
            expect(describeModelParam({ key: 'guidance_scale', label: 'Guidance scale' }).label).toBe('Force de guidage');
            expect(optionLabel({ value: 'none', label: 'None' })).toBe('Aucun');
        } finally {
            delete globalThis.locale;
        }
    });
});

describe('les références vidéo', () => {
    it('se dessinent en vidéo, pas en image cassée', async () => {
        const { modelParamBindings } = await import('../../resources/assets/js/app/model-params.js');
        const isVideo = modelParamBindings().referenceItemIsVideo;
        expect(isVideo({ file: new File([''], 'clip.mp4', { type: 'video/mp4' }) })).toBe(true);
        expect(isVideo({ url: 'https://x/uploads/a/b.webm?v=1' })).toBe(true);
        expect(isVideo({ file: new File([''], 'photo.png', { type: 'image/png' }) })).toBe(false);
    });
});
