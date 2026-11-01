import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

/**
 * Le parcours mesuré, porté depuis refonte/image-vers-video.
 *
 * Les compteurs ne valent que par l'endroit où ils sont posés. Ce test tient
 * la carte : si un point de mesure disparaît d'un studio, la question à
 * laquelle il répondait devient sans réponse, en silence.
 */
describe('le parcours mesuré', () => {
    const studios = {
        'imagine.js': 'imagine',
        'video.js': 'video',
    };

    it('compte l’ouverture, le modèle choisi et le lancement dans les deux studios', () => {
        for (const [fichier, module] of Object.entries(studios)) {
            const source = read(`resources/assets/js/app/${fichier}`);

            expect(source).toContain(`trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', '${module}')`);
            expect(source).toContain(`trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, adapter.model.key, '${module}')`);
            expect(source).toContain('PRODUCT_EVENTS.GENERATION_STARTED');
            expect(source).toContain(`trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'unknown', '${module}')`);
            expect(source).toContain('PRODUCT_EVENTS.RESULT_REUSED');
        }
    });

    it('compte l’issue d’une génération une seule fois, à son passage au définitif', () => {
        const events = read('resources/assets/js/app/product-events.js');

        expect(events).toContain('export function trackGenerationOutcome(resource, module)');
        expect(events).toContain('PRODUCT_EVENTS.GENERATION_COMPLETED');

        // Counted where the open generation stops being in flight, once.
        for (const [fichier, module] of Object.entries(studios)) {
            const source = read(`resources/assets/js/app/${fichier}`);

            expect(source).toContain(`trackGenerationOutcome(${module === 'imagine' ? 'image' : 'video'}, '${module}')`);
        }
    });
});
