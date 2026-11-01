import { beforeEach, describe, expect, it, vi } from 'vitest';

const appels = [];

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: {
        get: vi.fn((url, params) => {
            appels.push({ url, params });
            const page = pages.shift() || [];
            return Promise.resolve({ json: () => Promise.resolve({ object: 'list', data: page }) });
        }),
        post: vi.fn(),
        delete: vi.fn(),
    },
}));

import { getPlanList } from '../../resources/assets/js/app/helpers.js';

let pages = [];

/**
 * Lot E — moins d'allers-retours pour la même information.
 */
describe('la liste des forfaits', () => {
    beforeEach(() => {
        appels.length = 0;
        pages = [];
    });

    it('ne demande pas une page vide pour apprendre qu’elle est vide', async () => {
        pages = [[{ id: 'p1' }, { id: 'p2' }]];

        expect(await getPlanList()).toHaveLength(2);
        expect(appels).toHaveLength(1);
    });

    it('va chercher la suite quand la page est pleine, et l’attend', async () => {
        const pleine = Array.from({ length: 100 }, (_, i) => ({ id: `p${i}` }));
        pages = [pleine, [{ id: 'dernier' }]];

        const forfaits = await getPlanList();

        expect(forfaits).toHaveLength(101);
        expect(forfaits[100].id).toBe('dernier');
        expect(appels).toHaveLength(2);
        expect(appels[1].params.starting_after).toBe('p99');
    });
});

/**
 * Les mesures d'une page partaient une par requête alors qu'elles étaient
 * déjà groupées : trois appels au chargement d'un Studio.
 */
describe('les mesures de performance', () => {
    it('partent en un seul envoi', () => {
        const source = require('node:fs').readFileSync(
            require('node:path').resolve(__dirname, '../../resources/assets/js/app/performance.js'),
            'utf8',
        );

        expect(source).toContain('body: JSON.stringify({ metrics: payload })');
        expect(source).not.toMatch(/for \(const metric of payload\)/);
    });
});
