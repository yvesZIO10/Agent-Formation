import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const registry = JSON.parse(read('config/registry/base.json'));

const models = registry.directory.flatMap(service => service.models || []);
const videoFrames = models
    .filter(model => model.type === 'video' && model.config?.frames)
    .map(model => ({ key: model.key, frames: model.config.frames }));

/**
 * Lot A — nommer les entrées d'un modèle.
 *
 * Trente-deux cartes vidéo acceptent des frames et l'ordre décidait déjà de
 * l'image de départ et de celle de fin, mais aucune ne le disait : l'écran
 * affichait « Frames 0/2 ». Le nom vient de la carte, pas d'une déduction.
 */
describe('every frame says what it is', () => {
    it('names the start and the end where exactly two are accepted', () => {
        const pairs = videoFrames.filter(m => (m.frames.limit || 1) === 2 && !m.frames.reference_tag);

        expect(pairs.length).toBeGreaterThan(0);

        for (const { key, frames } of pairs) {
            expect(frames.labels, key).toEqual([
                { label: 'Image de départ', short: 'Départ' },
                { label: 'Image de fin', short: 'Fin' },
            ]);
        }
    });

    it('names the single frame of a model that takes only one', () => {
        const singles = videoFrames.filter(m => (m.frames.limit || 1) === 1 && !m.frames.reference_tag);

        expect(singles.length).toBeGreaterThan(0);

        for (const { key, frames } of singles) {
            expect(frames.labels?.[0]?.label, key).toBe('Image de départ');
        }
    });

    it('calls reference images what an invite addresses by rank', () => {
        // With @image1 … @imageN the position is not a start or an end, so the
        // zone is named for what it is and the rank stays on the thumbnail.
        for (const { key, frames } of videoFrames.filter(m => m.frames.reference_tag)) {
            expect(frames.label, key).toBe('Images de référence');
            expect(frames.labels, key).toBeUndefined();
        }
    });

    it('never offers two zones for one provider input', () => {
        // Kling O3 showed « Frames » and « References » side by side: its frames
        // block already routes to the reference endpoint on that very field.
        // Both paths stay valid server-side — a payload test covers the second —
        // so the screen drops the duplicate rather than the registry.
        const doubles = models
            .filter(model => model.config?.frames?.reference_mode)
            .filter(model => (model.config.media_inputs || [])
                .some(input => input.field === model.config.frames.reference_mode))
            .map(model => model.key);

        expect(doubles.length, 'des cartes doublonnent, l’écran doit filtrer').toBeGreaterThan(0);
        expect(read('resources/assets/js/app/video.js'))
            .toContain('inputs.filter(input => input.field !== referenceField)');
    });

    it('leaves no zone unnamed', () => {
        for (const { key, frames } of videoFrames) {
            expect(frames.label, key).toBeTruthy();
            expect(frames.label, key).not.toBe('Frames');
        }
    });
});

describe('no English label survives in a French interface', () => {
    it('has none left on the media inputs', () => {
        const english = [];

        for (const model of models) {
            for (const input of model.config?.media_inputs || []) {
                for (const field of ['label', 'short_label']) {
                    if (['References', 'Reference images', 'Video', 'Reference / start images'].includes(input[field])) {
                        english.push(`${model.key}.${input.key}.${field}`);
                    }
                }
            }
        }

        expect(english).toEqual([]);
    });

    it('has none left in the role fallbacks either', () => {
        expect(read('resources/assets/js/app/model-params.js'))
            .not.toContain("label: 'Frames'");
    });
});

describe('the screen carries those names', () => {
    it('reads the position from the card, on the thumbnail and on the add tile', () => {
        // The frames block of the options modal (V5), and the composer pile.
        const template = read('resources/views/snippets/studio-options-fields.twig');

        expect(template).toContain('x-text="item.positionLabel');
        expect(template).toContain('slot.nextLabel || slot.shortLabel');
        // The full name is the one a tooltip can afford.
        expect(template).toContain(':title="item.positionTitle || item.name || slot.label"');
        expect(read('resources/assets/js/app/model-params.js')).toContain('return entry.item.positionLabel');
    });

    it('derives nothing: an unnamed position falls back to its rank', () => {
        const source = read('resources/assets/js/app/video.js');

        expect(source).toContain('Array.isArray(framesConfig.labels) ? framesConfig.labels : []');
        expect(source).toContain('nextLabel: positions[items.length]?.short || null');
        expect(read('resources/views/snippets/studio-options-fields.twig'))
            .toContain('`@${slot.referenceTag}${index + 1}`');
    });
});
