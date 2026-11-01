import { beforeEach, describe, expect, it, vi } from 'vitest';

// Exigence 13 — une image générée devient l'image de départ d'une vidéo, par
// id, sans téléchargement.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));

const get = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: (...args) => get(...args), post: vi.fn(), delete: vi.fn() },
}));

const show = vi.fn();
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: (...args) => show(...args), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const IMAGE = {
    id: 'img-1',
    title: 'Phare dans la tempête',
    state: 3,
    output_file: { url: 'https://example.test/img-1.png' },
};

function adapter(key, config, granted = true) {
    return { model: { key, name: key, granted, config } };
}

function studioOn(current, others = []) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = 'all';
    studio.adapter = current;
    studio.adapters = [current, ...others];
    studio.$nextTick = callback => callback();
    // selectModel() is exercised elsewhere; here only the choice matters.
    studio.selectModel = vi.fn(key => { studio.adapter = studio.findAdapter(key); });

    return studio;
}

function respondWith(resource) {
    get.mockResolvedValue({ json: () => Promise.resolve(resource) });
}

describe('image → vidéo sans détour', () => {
    beforeEach(() => {
        get.mockReset();
        show.mockReset();
    });

    it('place l’image générée en première frame, par id, sans changer de modèle', async () => {
        const studio = studioOn(adapter('video/i2v', { frames: { limit: 2, mime: ['image/png'] } }));
        studio.frameItems = [{ source: 'file', file: { name: 'fin.png', type: 'image/png' } }];
        respondWith(IMAGE);

        await studio.attachHandoffImage('img-1');

        expect(get).toHaveBeenCalledWith('/library/images/img-1');
        expect(studio.selectModel).not.toHaveBeenCalled();
        expect(studio.frameItems.map(entry => entry.source)).toEqual(['library', 'file']);
        expect(studio.frameItems[0].resource).toBe(IMAGE);
        expect(show.mock.calls[0][0]).toContain('Phare dans la tempête');
    });

    it('bascule vers un modèle accordé qui accepte une frame, et le dit', async () => {
        const textOnly = adapter('video/t2v', { params: [] });
        const locked = adapter('video/locked', { frames: { limit: 1 } }, false);
        const capable = adapter('video/i2v', { frames: { limit: 1 } });
        const studio = studioOn(textOnly, [locked, capable]);
        respondWith(IMAGE);

        await studio.attachHandoffImage('img-1');

        expect(studio.selectModel).toHaveBeenCalledWith('video/i2v');
        expect(studio.frameItems).toEqual([{ source: 'library', resource: IMAGE }]);
        expect(show.mock.calls[0][0]).toMatch(/start image/);
    });

    it('n’attache rien quand l’image est introuvable ou sans fichier', async () => {
        const studio = studioOn(adapter('video/i2v', { frames: { limit: 1 } }));
        respondWith({ id: 'img-1', output_file: null });

        await studio.attachHandoffImage('img-1');

        expect(studio.frameItems).toEqual([]);
        expect(show.mock.calls[0][0]).toMatch(/can’t be found/);
    });
});
