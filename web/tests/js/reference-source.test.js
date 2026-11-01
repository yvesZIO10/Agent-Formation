import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { modelParamBindings } from '../../resources/assets/js/app/model-params.js';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

function studio(slots) {
    const opened = [];
    const clicked = [];

    global.document = { querySelector: selector => ({ click: () => clicked.push(selector) }) };

    const panel = {
        ...modelParamBindings(),
        referenceSlots: () => slots,
        openReferenceLibrary: slot => opened.push(slot.key),
    };

    return { panel, opened, clicked };
}

const withLibrary = { key: 'frames', label: 'Images clés', nextTitle: 'Image de fin', supportsLibrary: true, canAdd: true, items: [] };
const withoutLibrary = { key: 'media:audio', label: 'Audio', supportsLibrary: false, canAdd: true, items: [] };

/**
 * Lot B — le clic pose la question.
 *
 * Cliquer sur une zone de référence ouvrait le disque dur d'autorité. Le choix
 * depuis la Bibliothèque existait, réduit à une pastille de vingt pixels sans
 * libellé : les testeurs téléchargeaient une image générée pour la réimporter
 * aussitôt.
 */
describe('adding a reference asks where it comes from', () => {
    it('offers the choice in the composer "+" menu, named after the frame it will fill', () => {
        const { panel } = studio([withLibrary]);
        global.window = { modal: { open: () => {}, close: () => {} } };

        panel.addReference();

        expect(panel.referenceMenuOpen).toBe(true);
        expect(panel.referenceActions().map(action => [action.source, action.label]))
            .toEqual([['file', 'Image de fin'], ['library', 'Image de fin']]);
    });

    it('asks nothing when there is only one answer', () => {
        // A zone with no library source opens the disk straight away (V5 "+").
        const { panel, clicked } = studio([withoutLibrary]);
        global.window = { modal: { open: () => {}, close: () => {} } };

        panel.addReference();

        expect(panel.referenceMenuOpen).toBe(false);
        expect(clicked).toEqual(['[id="reference-input-media:audio"]']);
    });

    it('hands the chosen zone to the library picker', () => {
        const { panel, opened } = studio([withLibrary]);

        panel.runReferenceAction(panel.referenceActions().find(action => action.source === 'library'));

        expect(opened).toEqual(['frames']);
        expect(panel.referenceMenuOpen).toBe(false);
    });

    it('clicks the file field of that same zone for the computer', () => {
        const { panel, clicked } = studio([withLibrary]);

        panel.runReferenceAction(panel.referenceActions().find(action => action.source === 'file'));

        expect(clicked).toEqual(['[id="reference-input-frames"]']);
    });

    it('opens the options once every zone is full', () => {
        const opened = [];
        const { panel } = studio([{ ...withLibrary, canAdd: false }]);
        global.window = { modal: { open: name => opened.push(name), close: () => {} } };

        panel.addReference();

        expect(opened).toEqual(['options']);
    });
});

describe('the composer carries the zones', () => {
    const template = read('resources/views/snippets/composer-attachments.twig');

    it('keeps one file field per zone, which the « computer » answer opens', () => {
        expect(template).toContain(':id="`reference-input-${slot.key}`"');
        expect(template).toContain('@click="addReference()"');
    });

    it('mounts it in both studios that show references', () => {
        for (const studioName of ['imagine', 'video']) {
            expect(read(`resources/views/templates/app/${studioName}.twig`), studioName)
                .toContain('attachments: true');
        }
    });
});
