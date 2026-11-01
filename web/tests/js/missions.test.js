import { describe, it, expect, vi, beforeEach } from 'vitest';
const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
import { missionsView, statusLabel, friendlyError } from '../../resources/assets/js/app/missions.js';

// Les retours passent par le toast V5, plus par un message inline.
const toast = { error: vi.fn(), success: vi.fn(), show: vi.fn() };

describe('durable mission commands', () => {
    beforeEach(() => { vi.stubGlobal('window', { toast }); Object.values(toast).forEach(fn => fn.mockClear()); });
    it('reads everything the form needs at once, and one failure does not blank the rest', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        const inFlight = []; const release = [];
        mocks.get.mockReset();
        mocks.get.mockImplementation(path => {
            inFlight.push(path);
            return new Promise((resolve, reject) => release.push({ path, resolve, reject }));
        });

        const settings = view.loadSettings();
        await Promise.resolve();

        // Les six lectures sont parties ensemble : aucune n'attend la réponse
        // d'une autre, sans quoi la liste passerait derrière la file.
        expect(inFlight).toEqual(['/missions/catalogue', '/missions', '/missions/connections',
            '/missions/triggers', '/missions/mandates', '/missions/sources?type=work_folder']);

        for (const call of release) {
            if (call.path === '/missions/connections') { call.reject(new Error('indisponible')); continue; }
            call.resolve({ data: { models: [{ id: 'model' }], data: [{ id: call.path }] } });
        }
        await settings;

        // Celle qui échoue le dit, et ne prive pas les autres de leur réponse.
        expect(toast.error).toHaveBeenCalled();
        expect(view.connections).toEqual([]);
        expect(view.triggers).toEqual([{ id: '/missions/triggers' }]);
        expect(view.folders).toEqual([{ id: '/missions/sources?type=work_folder' }]);
    });
    it('stops the live connection after the saved execution becomes terminal', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        const close = vi.fn(); view.stream = { close }; view.selected = { id: 'completed' };
        view.loadHistory = vi.fn().mockResolvedValue(); view.follow = vi.fn();
        mocks.get.mockResolvedValueOnce({ data: { id: 'completed', execution_status: 'succeeded', collaborators: [], items: [] } });
        await view.open('completed', false);
        expect(close).toHaveBeenCalledOnce(); expect(view.stream).toBeNull(); expect(view.follow).not.toHaveBeenCalled();
    });
    it('removes revoked content and ignores a history response already in flight', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        view.selected = { id: 'private' }; view.list = [{ id: 'private', prompt: 'Secret' }];
        view.prompt = 'Secret'; view.liveText = 'Secret'; view.conversationHistory = [{ id: 'old', text: 'Secret' }];
        view.stream = { close: vi.fn() }; const close = view.stream.close;
        let resolveHistory;
        mocks.get.mockImplementationOnce(() => new Promise(resolve => { resolveHistory = resolve; }));
        const pending = view.loadHistory();
        mocks.get.mockRejectedValueOnce({ response: { status: 403 } });
        await view.open('private', false);
        resolveHistory({ data: { data: [{ id: 'late', text: 'Secret' }] } }); await pending;
        expect(close).toHaveBeenCalled(); expect(view.selected).toBeNull(); expect(view.list).toEqual([]);
        expect(view.prompt).toBe(''); expect(view.liveText).toBe(''); expect(view.conversationHistory).toEqual([]);
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('no longer have access'));
    });
    it('replaces an expired history cursor and exposes unvisited exchanges after a gap', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1](); view.selected = { id: 'mission' };
        view.conversationHistory = [{ id: 'old', created_at: 1 }]; view.historyBefore = 'expired';
        mocks.get.mockResolvedValueOnce({ data: { data: [{ id: 'latest', created_at: 2 }], next_cursor: 'middle', cursor_reset: true } });
        await view.loadHistory(true);
        expect(view.conversationHistory.map(e => e.id)).toEqual(['latest']); expect(view.historyBefore).toBe('middle');
        mocks.get.mockResolvedValueOnce({ data: { data: [{ id: 'newer', created_at: 3 }], next_cursor: 'gap' } });
        await view.loadHistory(false);
        expect(view.conversationHistory.map(e => e.id)).toEqual(['newer']); expect(view.historyBefore).toBe('gap');
        expect(toast.show).toHaveBeenCalledWith(expect.stringContaining('while you were away'), expect.any(String));
    });
    it('keeps root message fragments separate from subagents and saved messages', () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        view.selected = { items: [{ item: { id: 'saved' } }] };
        view.acceptLivePart({ item_id: 'a', turn_id: 'one', delta: 'Bonjour' });
        view.acceptLivePart({ item_id: 'b', turn_id: 'two', delta: 'Autre réponse' });
        view.acceptLivePart({ item_id: 'a', turn_id: 'one', delta: ' !' });
        view.acceptLivePart({ item_id: 'child', subagent_id: 'delegate', delta: 'Sous-agent' });
        view.acceptLivePart({ item_id: 'saved', delta: 'Déjà enregistré' });
        expect(view.liveText).toBe('Bonjour !\nAutre réponse');
    });
    it('never starts new work from the supervision screen and keeps the typed precision', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        view.submit = vi.fn();
        view.selected = { id: 'finished', status: 'succeeded', model: 'original', credit_cap: 42 };
        view.prompt = 'Poursuivre avec les données autorisées';
        await view.submitComposer();
        expect(view.submit).not.toHaveBeenCalled();
        expect(view.prompt).toBe('Poursuivre avec les données autorisées');
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('chat'));
    });
    it('resumes an interrupted request on its own confirmed documents, only once confirmed', async () => {
        missionsView(); const view = mocks.data.mock.calls.at(-1)[1]();
        view.submit = vi.fn().mockResolvedValue({ id: 'finished' }); view.open = vi.fn();
        view.selected = {
            id: 'finished', status: 'failed', prompt: 'Demande initiale',
            sources: [{ type: 'assistant', id: 'a' }], connections: { tool: { connection_id: 'c' } },
        };
        await view.prepareResume();
        expect(view.submit).not.toHaveBeenCalled();
        view.resumeConfirmed = true;
        await view.prepareResume();
        expect(view.submit.mock.calls[0][0]).toBe('/missions/finished/resume');
        expect(view.submit.mock.calls[0][1]).toMatchObject({
            confirm_context: true, prompt: 'Demande initiale',
            sources: [{ type: 'assistant', id: 'a' }],
        });
        expect(view.resumeConfirmed).toBe(false);
    });
    it('uses understandable French execution labels', () => {
        expect(statusLabel('waiting_approval')).toBe('Action to approve');
        expect(statusLabel('succeeded')).toBe('Completed');
    });
    it('retains the same idempotency key after a lost acknowledgement', async () => {
        missionsView();
        const view = mocks.data.mock.calls.at(-1)[1]();
        mocks.post.mockRejectedValueOnce(new Error('connection lost')).mockResolvedValueOnce({ data: { id: 'mission' } });
        expect(await view.submit('/missions', { prompt: 'work' })).toBeNull();
        expect(await view.submit('/missions', { prompt: 'work' })).toEqual({ id: 'mission' });
        expect(mocks.post.mock.calls[0][2].headers['Idempotency-Key']).toBe(mocks.post.mock.calls[1][2].headers['Idempotency-Key']);
        expect(view.pendingRequests).toEqual({});
    });
    it('preserves the request identifier across page reload without persisting the prompt', async () => {
        const stored = new Map();
        vi.stubGlobal('localStorage', { getItem: key => stored.get(key), setItem: (key, value) => stored.set(key, value) });
        try {
            mocks.post.mockClear(); mocks.post.mockRejectedValueOnce(new Error('lost')).mockResolvedValueOnce({ data: { id: 'mission' } });
            missionsView(); await mocks.data.mock.calls.at(-1)[1]().submit('/missions', { prompt: 'Confidential unique content' });
            expect([...stored.values()].join('')).not.toContain('Confidential');
            missionsView(); await mocks.data.mock.calls.at(-1)[1]().submit('/missions', { prompt: 'Confidential unique content' });
            expect(mocks.post.mock.calls[0][2].headers['Idempotency-Key']).toBe(mocks.post.mock.calls[1][2].headers['Idempotency-Key']);
        } finally { vi.unstubAllGlobals(); }
    });
});

it('explains provider billing and pending usage without exposing raw codes', () => {
 for (const code of ['usage_limit_exceeded', 'usage_pending', 'attempt_cost_reconciliation_required']) {
 const message = friendlyError({ response: { data: { code, message: code } } });
 expect(message).not.toContain(code);
 expect(message).not.toContain('vous pouvez réessayer');
 }
});
