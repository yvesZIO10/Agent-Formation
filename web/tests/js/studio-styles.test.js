import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { success: vi.fn(), error: vi.fn() },
}));

import {
    composeStyledPrompt,
    studioStylesBindings,
} from '../../resources/assets/js/app/studio-styles.js';

const lagune = { id: 'a', title: 'lagune', template: 'Golden hour over the lagoon.' };

describe('composeStyledPrompt', () => {
    it('ajoute le rendu du style après la consigne', () => {
        expect(composeStyledPrompt('Une femme en boubou.', lagune))
            .toBe('Une femme en boubou. Golden hour over the lagoon.');
    });

    it('ne rajoute pas le style à une consigne remixée qui le contient déjà (r16)', () => {
        expect(composeStyledPrompt('Une femme en boubou. Golden hour over the lagoon.', lagune))
            .toBe('Une femme en boubou. Golden hour over the lagoon.');
    });

    it('laisse la consigne intacte sans style', () => {
        expect(composeStyledPrompt('Une femme en boubou.', null)).toBe('Une femme en boubou.');
        expect(composeStyledPrompt('', null)).toBeNull();
    });

    it('le style seul suffit quand le modèle n’exige pas de consigne', () => {
        expect(composeStyledPrompt('', lagune)).toBe(lagune.template);
    });
});

describe('studioStylesBindings', () => {
    it('met le style actif en tête du menu et ne dépasse pas six styles', () => {
        const scope = studioStylesBindings();
        scope.styles.system = ['1', '2', '3', '4', '5', '6', '7', '8'].map(id => ({ id, title: id }));
        scope.style = scope.styles.system[7];

        const quick = scope.quickStyles();

        expect(quick).toHaveLength(6);
        expect(quick.map(s => s.id)).toEqual(['8', '1', '2', '3', '4', '5']);
    });

    it('un second clic sur le style actif le retire', () => {
        const scope = studioStylesBindings();
        scope.toggleStyle(lagune);
        expect(scope.styledPrompt('Portrait')).toContain('lagoon');
        scope.toggleStyle(lagune);
        expect(scope.style).toBeNull();
    });
});
