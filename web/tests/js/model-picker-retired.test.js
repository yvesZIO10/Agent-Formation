import { describe, expect, it } from 'vitest';
import { adapterRetired, byRankThenName, featuredAdapters, groupAdaptersByBrand } from '../../resources/assets/js/app/model-picker.js';

/**
 * Exigence 8 : un modèle « en retrait » reste utilisable mais n'est plus mis
 * en avant. Il sort de « À la une », ferme la liste, et se regroupe à part.
 */
const adapter = (key, rank, deprecated = false, family = key) => ({
    model: { key, name: key, granted: true, attributes: { deprecated }, config: { product: { rank, family } } },
});

describe('un modèle en retrait', () => {
    const fresh = adapter('gpt-image-2', 1);
    const old = adapter('old-tool', 0, true, 'Old');

    it('est reconnu par son attribut', () => {
        expect(adapterRetired(old)).toBe(true);
        expect(adapterRetired(fresh)).toBe(false);
    });

    it('ne figure pas à la une, même mieux classé', () => {
        expect(featuredAdapters([old, fresh]).map(a => a.model.key)).toEqual(['gpt-image-2']);
    });

    it('passe après les autres au tri', () => {
        expect([old, fresh].sort(byRankThenName).map(a => a.model.key)).toEqual(['gpt-image-2', 'old-tool']);
    });

    it('rejoint un groupe « En retrait » en fin de liste', () => {
        const groups = groupAdaptersByBrand([old, fresh]);
        expect(groups.at(-1).key).toBe('_retired');
        expect(groups.at(-1).adapters).toEqual([old]);
        expect(groups.some(g => g.label === 'Old')).toBe(false);
    });
});
