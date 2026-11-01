import { describe, it, expect, vi, beforeEach } from 'vitest';

const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data } }));
vi.mock('../../resources/assets/js/admin/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));

import { missionAdministrationView } from '../../resources/assets/js/admin/missions.js';

function panel(profile) {
    missionAdministrationView();
    const view = mocks.data.mock.calls.at(-1)[1]();
    view.profileAdvanced = true;
    view.profileJson = JSON.stringify(profile);
    view.scheduleFingerprint = vi.fn();

    return view;
}

const profile = () => ({
    credits: { input: 1, cached_input: 1, output: 1, sandbox: 0, web_search: 0 },
    tools: {
        read_document: { handler: 'source', read_only: true, credits: 0, label: 'Lire un document' },
        file_email: { handler: 'composio', credits: 1, label: 'Classer un e-mail' },
        upload: { handler: 'sharepoint_upload', credits: 1 },
    },
});

describe('marking published actions as sensitive', () => {
    beforeEach(() => mocks.data.mockClear());

    it('offers only the actions that write, never a read', () => {
        expect(panel(profile()).writableTools().map(tool => tool.name)).toEqual(['file_email', 'upload']);
    });

    it('falls back to the tool name when the version carries no label', () => {
        expect(panel(profile()).writableTools()[1].label).toBe('upload');
    });

    it('adds the flag to the published profile, and only to what was ticked', () => {
        const view = panel(profile());

        view.toggleSensitive('file_email');

        const published = view.profileInput();
        expect(published.tools.file_email.sensitive).toBe(true);
        expect(published.tools.upload.sensitive).toBeUndefined();
        expect(published.tools.read_document.sensitive).toBeUndefined();
        // L'empreinte de la combinaison change avec le profil : sans ce
        // recalcul, « Publier » resterait grisé sans dire pourquoi.
        expect(view.scheduleFingerprint).toHaveBeenCalled();
    });

    it('never silently erases a flag an expert declared in the profile itself', () => {
        const declared = profile();
        declared.tools.upload.sensitive = true;
        const view = panel(declared);

        const tool = view.writableTools().find(entry => entry.name === 'upload');
        expect(tool.declared).toBe(true);
        expect(view.isSensitive(tool)).toBe(true);

        // Décocher la case ne la retire pas : elle vient du JSON, c'est là
        // qu'elle se retire.
        view.toggleSensitive('upload');
        expect(view.profileInput().tools.upload.sensitive).toBe(true);
    });

    it('marks nothing when the profile cannot be read yet', () => {
        const view = panel(profile());
        view.profileJson = '{ "tools": ';

        expect(view.writableTools()).toEqual([]);
    });
});
