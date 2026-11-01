import { describe, expect, it, vi } from 'vitest';

let store;
vi.mock('alpinejs', () => ({ default: { store: (name, value) => { store = value; } } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn() } }));

const { initRecentsStore } = await import('../../resources/assets/js/app/recents-store.js');

describe('pinned items lead Recents', () => {
    it('puts pinned rows first, newest pin on top, without duplicates', () => {
        initRecentsStore();
        store.configure('conversations');
        store.items = [{ id: 'a' }, { id: 'b', is_pinned: true, pinned_at: 5 }, { id: 'c' }];
        store.pinned = [{ id: 'b', is_pinned: true, pinned_at: 5 }, { id: 'old', is_pinned: true, pinned_at: 9 }];

        expect(store.ordered.map(i => i.id)).toEqual(['old', 'b', 'a', 'c']);
    });

    it('moves a row out of the pinned group when it is unpinned', () => {
        initRecentsStore();
        store.configure('conversations');
        const row = { id: 'x' };
        store.items = [{ id: 'a' }];

        store.setPinned(row, true);
        expect(store.ordered.map(i => i.id)).toEqual(['x', 'a']);

        store.setPinned(row, false);
        expect(store.ordered.map(i => i.id)).toEqual(['x', 'a']);
        expect(store.pinned).toEqual([]);
        expect(row.is_pinned).toBe(false);
    });
});
