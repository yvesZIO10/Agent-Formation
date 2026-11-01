import { describe, it, expect, vi } from 'vitest';

const stores = vi.hoisted(() => ({}));
vi.mock('alpinejs', () => ({ default: { store: (name, value) => (value ? (stores[name] = value) : stores[name]) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (text) => text }));
import { montagePick } from '../../resources/assets/js/app/montage.js';

// Node 24 (the CI) has no sessionStorage; Node 25 has one: the test brings its own.
const tab = new Map();
vi.stubGlobal('sessionStorage', { getItem: (k) => tab.get(k) ?? null, setItem: (k, v) => tab.set(k, String(v)) });

describe('montagePick (t27 lot 3)', () => {
    it('numbers the picks in the order of the clicks, renumbers on removal and stops at 30', () => {
        montagePick();
        const pick = stores.montagePick;

        pick.toggle('b'); pick.toggle('a'); pick.toggle('c');
        expect([pick.rank('b'), pick.rank('a'), pick.rank('c')]).toEqual([1, 2, 3]);

        pick.toggle('a');
        expect([pick.rank('a'), pick.rank('c')]).toEqual([0, 2]);

        for (let i = 0; i < 40; i++) pick.toggle(`x${i}`);
        expect(pick.ids).toHaveLength(30);

        // Kept for the tab: a new page reads the same picks.
        montagePick();
        expect(stores.montagePick.ids).toHaveLength(30);
        stores.montagePick.clear();
    });
});
