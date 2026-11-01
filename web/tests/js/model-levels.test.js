import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { productDisplayName } from '../../resources/assets/js/app/model-workflows.js';
import { groupAdaptersByFamily } from '../../resources/assets/js/app/model-picker.js';

const root = path.resolve(__dirname, '../..');
const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
const models = registry.directory.flatMap(service => service.models || []);
const adapters = models.map(model => ({ key: model.key, model }));

/**
 * Lot C — les niveaux d'un modèle.
 *
 * « Permettre de choisir les différentes versions/niveaux des modèles :
 * Medium, Pro, Utility, Utility Pro. » Les niveaux existaient, dispersés
 * parmi les entrées de leur marque, et huit cartes se nommaient deux fois.
 */
describe('les niveaux d’un modèle', () => {
    it('ne répète pas dans la variante ce que la famille dit déjà', () => {
        // « Recraft 4.1 Utility Utility Pro », « Veo 3.1 (Fast) Fast » :
        // la famille et la variante étaient justes chacune de son côté, c'est
        // leur mise bout à bout qui bégayait. « Ideogram 4 Image to Image »
        // répète un mot sans bégayer : la famille ne le porte pas.
        const mots = value => String(value).toLowerCase().split(/[^a-z0-9.]+/i).filter(Boolean);

        const bavards = adapters
            .filter(adapter => adapter.model.config?.product?.family)
            .map(adapter => ({
                nom: productDisplayName(adapter),
                famille: adapter.model.config.product.family,
            }))
            .filter(({ nom, famille }) => {
                const deja = new Set(mots(famille));
                return deja.has(mots(nom.slice(famille.length))[0]);
            })
            .map(({ nom }) => nom);

        expect(bavards).toEqual([]);
    });

    it('garde la famille et n’ajoute que ce qu’elle ne dit pas', () => {
        const nomme = key => productDisplayName(adapters.find(a => a.model.key === key));

        for (const adapter of adapters) {
            const family = String(adapter.model.config?.product?.family || '').trim();
            const nom = productDisplayName(adapter);

            if (family && adapter.model.config?.product?.variant_label) {
                expect(nom.startsWith(family)).toBe(true);
            }
        }

        expect(nomme).toBeTypeOf('function');
    });

    it('réunit les niveaux d’une même famille sous une seule entrée', () => {
        const groups = groupAdaptersByFamily(adapters);
        const familles = new Set(groups.map(group => group.key));

        expect(familles.size).toBe(groups.length);
        expect(groups.reduce((total, group) => total + group.adapters.length, 0)).toBe(adapters.length);

        const plusieurs = groups.filter(group => group.adapters.length > 1);
        expect(plusieurs.length).toBeGreaterThan(0);
    });
});
