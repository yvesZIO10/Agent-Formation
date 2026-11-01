import { beforeEach, describe, expect, it, vi } from 'vitest';

// A screen private mode does not cover yet (k04, our Studios and the Agent):
// the mode stays on for the rest of the app, but this page never dims, never
// starts a session, cannot turn the mode on, and tells the server « off ».

let store;
vi.mock('alpinejs', () => ({ default: { store: (name, value) => (value === undefined ? store : (store = value)) } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s, n__: (s) => s }));

const { initPrivateMode } = await import('../../resources/assets/js/app/private-mode.js');

function boot({ excluded, active }) {
    const saved = active ? JSON.stringify({ active: true, sessionId: '01890a5d-ac96-774b-bcce-b302099a8057' }) : null;
    globalThis.localStorage = { getItem: () => saved, setItem: vi.fn(), removeItem: vi.fn() };
    globalThis.document = { cookie: '', documentElement: { dataset: {} } };
    globalThis.window = {
        state: { private_mode: { available: true, retention_days: 1, excluded } },
        location: { pathname: '/app/composer' },
        addEventListener: () => {},
        dispatchEvent: () => {},
        crypto: globalThis.crypto,
    };
    initPrivateMode();

    return store;
}

describe('private mode on a screen it does not cover', () => {
    beforeEach(() => { store = undefined; });

    it('tells the server off while the mode is on elsewhere', () => {
        const s = boot({ excluded: true, active: true });

        expect(s.active).toBe(true);
        expect(s.header()).toBe('off');

        s.ensureSession();
        expect(s.header()).toBe('off');
    });

    it('cannot be turned on from there, and never dims the page', () => {
        const s = boot({ excluded: true, active: false });

        s.on();
        expect(s.active).toBe(false);
        expect(document.documentElement.dataset.temporary).toBeUndefined();
    });

    it('keeps working as before on a covered screen', () => {
        const s = boot({ excluded: false, active: true });

        expect(s.header()).toBe('01890a5d-ac96-774b-bcce-b302099a8057');
    });
});
