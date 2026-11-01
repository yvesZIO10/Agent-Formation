import { describe, expect, it } from 'vitest';
import { contextDate } from '../../resources/assets/js/app/visual-studio/context-date.js';
describe('contextDate', () => {
    it('converts API seconds without shifting the date to 1970', () => {
        expect(contextDate(1788609600).toISOString()).toBe('2026-09-05T12:00:00.000Z');
    });
    it('preserves legacy ISO dates', () => {
        expect(contextDate('2026-09-05T12:00:00Z').toISOString()).toBe('2026-09-05T12:00:00.000Z');
    });
    it('omits missing and invalid dates', () => {
        for (const value of [null, undefined, '', 'invalid']) expect(contextDate(value)).toBeNull();
    });
});


it('affiche la date API correcte dans les vignettes image et vidéo', async () => {
    const { canvasFunction } = await import('./helpers/canva-callback.js');
    for (const name of ['formatLibraryImageMeta', 'formatLibraryVideoMeta']) {
        const format = canvasFunction(name, { contextDate, VS_LOCALE: 'fr', summarizeText: (text) => text });
        expect(format({ created_at: 1788688605, model: 'recette' })).toBe('06 sept. / recette');
    }
});
