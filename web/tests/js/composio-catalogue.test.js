import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: () => {} } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: {} }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s, p__: (c, s) => s }));

const { connectorLists, shelvesOf } = await import('../../resources/assets/js/app/composio-catalogue.js');

const apps = [
    { slug: 'gmail', label: 'Gmail', connected: true, category: 'Mail' },
    { slug: 'slack', label: 'Slack', connected: false, category: 'Chat' },
    { slug: 'notion', label: 'Notion', connected: false, description: 'Pages et bases' },
];

describe('the apps page lists', () => {
    it('keeps connected apps in Yours and lists them last in Browse', () => {
        const lists = connectorLists(apps, '');

        expect(lists.mine.map(e => e.app.slug)).toEqual(['gmail']);
        expect(lists.browse.map(e => e.app.slug)).toEqual(['slack', 'notion', 'gmail']);
        expect(lists.browse.at(-1).done).toBe(true);
    });

    it('narrows both lists with one search, description included', () => {
        expect(connectorLists(apps, 'bases').browse.map(e => e.app.slug)).toEqual(['notion']);
        expect(connectorLists(apps, 'GMA').mine.map(e => e.app.slug)).toEqual(['gmail']);
        expect(connectorLists(apps, 'nothing').browse).toEqual([]);
    });
});

describe('the browse shelves', () => {
    it('groups apps by category in the catalogue order, unknown categories after, none last', () => {
        const entries = [
            { slug: 'drive', label: 'Google Drive', category: 'file management & storage' },
            { slug: 'notion', label: 'Notion', category: 'Notes' },
            { slug: 'gmail', label: 'Gmail', category: 'Email' },
            { slug: 'loose', label: 'Loose' },
            { slug: 'outlook', label: 'Outlook', category: 'email' },
        ].map(app => ({ key: app.slug, app }));

        const shelves = shelvesOf(entries);

        expect(shelves.map(s => s.label)).toEqual(['Email', 'Files and storage', 'Notes', 'Others']);
        expect(shelves[0].items.map(e => e.app.slug)).toEqual(['gmail', 'outlook']);
    });
});
