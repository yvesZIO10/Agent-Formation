// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { toolTemplates } from '../../resources/assets/js/app/templates.js';

// 15/10: « add a photo to use this model » read as if the AI model wanted one; the hint names the template.
describe('templateInputsHint', () => {
    const studio = (title) => ({
        ...toolTemplates,
        selectedTemplate: title ? { title } : null,
        labels: {
            needs_one_image: ':name starts from your photo: add one with the +',
            needs_images: ':name needs :count photos: add them with the +',
        },
    });

    it('names the template and counts what is missing', () => {
        expect(studio('Mini moi').templateInputsHint(1)).toBe('Mini moi starts from your photo: add one with the +');
        expect(studio('Duo').templateInputsHint(2)).toBe('Duo needs 2 photos: add them with the +');
    });

    it('says nothing once everything is there', () => {
        expect(studio('Mini moi').templateInputsHint(0)).toBe('');
    });
});
