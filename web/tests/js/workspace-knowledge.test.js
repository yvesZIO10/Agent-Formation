import { afterEach, describe, expect, it, vi } from 'vitest';
import { workspaceKnowledgeCard, workspaceKnowledgePresentation, microsoftConnectionReturnNotice } from '../../resources/assets/js/app/workspace-knowledge.js';

const translate = value => value;

describe('workspace knowledge presentation', () => {
    it('does not claim documents are usable with an unapproved model', () => {
        const view = workspaceKnowledgePresentation({status:'action_required', reason:'KNOWLEDGE_MODEL_NOT_APPROVED', ready_document_count:1});
        expect(view.statusLabel).toBe('Model not allowed');
        expect(view.chatLabel).toContain('can’t read internal documents');
        expect(view.personalAction).toBeNull();
    });

    it('explains a processing outage without asking the member to relink Microsoft', () => {
        const view = workspaceKnowledgePresentation({status:'unavailable', reason:'AUTOMATIC_PROCESSING_UNAVAILABLE', stages:{microsoft:'ready',user_access:'ready'}});
        expect(view.message).toContain('Avatawork administration');
        expect(view.message).toContain('won’t fix this');
        expect(view.personalAction).toBeNull();
        expect(view.steps[0].complete).toBe(true);
    });

    it('keeps Microsoft ready while Avatawork configuration is incomplete', () => {
        const view = workspaceKnowledgePresentation({
            status: 'action_required',
            reason: 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED',
            action: 'contact_platform_admin',
            workspace_name: "l'Agence X",
            source_count: 1,
            ready_document_count: 0,
            stages: {
                microsoft: 'ready',
                service: 'configuration_required',
                documents: 'selected',
                user_access: 'ready',
            },
        }, translate);

        expect(view.statusLabel).toBe('Avatawork setup in progress');
        expect(view.chatLabel).toBe("Knowledge for “l'Agence X” being set up");
        expect(view.steps[0]).toMatchObject({ title: 'Microsoft 365', label: 'Ready', complete: true });
        expect(view.steps[1]).toMatchObject({ label: 'Avatawork setup in progress', complete: false });
        expect(view.steps[2]).toMatchObject({ label: 'Selected documents · 0 documents available', complete: false });
        expect(view.action).toBeNull();
    });

    it('offers activation without claiming Microsoft is disconnected', () => {
        const view = workspaceKnowledgePresentation({
            status: 'action_required',
            reason: 'WORKSPACE_KNOWLEDGE_DISABLED',
            action: 'activate_knowledge',
            workspace_name: 'Comptabilité',
            stages: { microsoft: 'ready', service: 'activation_required', documents: 'none' },
        }, translate);

        expect(view.statusLabel).toBe('To enable');
        expect(view.steps[0].label).toBe('Ready');
        expect(view.action).toMatchObject({ label: 'Turn on knowledge', activate: true });
        expect(JSON.stringify(view)).not.toContain('Non connecté');
    });

    it('declares availability only with ready documents', () => {
        const view = workspaceKnowledgePresentation({
            status: 'ready',
            reason: 'KNOWLEDGE_READY',
            workspace_name: 'Comptabilité',
            ready_document_count: 2,
            stages: { microsoft: 'ready', service: 'ready', documents: 'ready', user_access: 'ready' },
        }, translate);

        expect(view.ready).toBe(true);
        expect(view.steps.every(step => step.complete)).toBe(true);
        expect(view.steps[2].label).toBe('2 documents available');
    });
});

describe('workspace knowledge recovery', () => {
    afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals(); });
    const card = () => Object.assign(workspaceKnowledgeCard(), {$store:{workspace:{id:'workspace-a'}}});
    const response = capability => ({ok:true, json:async () => capability});

    it('recovers automatically after a network failure', async () => {
        vi.useFakeTimers();
        const fetch = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValue(response({status:'ready',ready_document_count:1}));
        vi.stubGlobal('fetch', fetch);
        const view = card();
        await view.load();
        expect(view.view.status).toBe('unavailable');
        await vi.advanceTimersByTimeAsync(5000);
        expect(view.view.ready).toBe(true);
        expect(fetch).toHaveBeenCalledTimes(2);
        view.destroy();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('never installs a response from the previous workspace', async () => {
        vi.useFakeTimers();
        let resolve;
        vi.stubGlobal('fetch', () => new Promise(done => {resolve = done;}));
        const view = card();
        const pending = view.load();
        view.$store.workspace.id = 'workspace-b';
        resolve(response({status:'ready',workspace_name:'private workspace A'}));
        await pending;
        expect(view.view).toBeNull();
        view.destroy();
    });

    it('aborts outstanding requests and never schedules after leaving the page', async () => {
        vi.useFakeTimers();
        let resolve;
        const fetch = vi.fn(() => new Promise(done => {resolve = done;}));
        vi.stubGlobal('fetch', fetch);
        const view = card();
        const pending = view.load();
        view.destroy();
        expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
        resolve(response({status:'preparing'}));
        await pending;
        expect(view.view).toBeNull();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('explains who must resolve a service configuration blocker without claiming Microsoft is ready', () => {
        const view = workspaceKnowledgePresentation({reason:'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED',action:'contact_platform_admin',stages:{microsoft:'not_configured'}});
        expect(view.message).not.toContain('Microsoft 365 is ready. You can choose');
        expect(view.actionHint).toContain('Avatawork administration');
    });

    it('explains denied personal access separately from source selection', () => {
        const view = workspaceKnowledgePresentation({status:'action_required',reason:'KNOWLEDGE_SOURCE_ACCESS_REQUIRED',action:'contact_owner',stages:{user_access:'denied'}});
        expect(view.statusLabel).toBe('No authorized documents');
        expect(view.steps.find(step => step.key === 'user_access').complete).toBe(false);
        expect(view.actionHint).toContain('owner');
    });
});

describe('Microsoft return in member chat', () => {
    it('acknowledges the connection without promising access to every document', () => {
        const notice=microsoftConnectionReturnNotice(new URL('https://example.test/app/chat?microsoft=connected'));
        expect(notice.type).toBe('success');
        expect(notice.message).toContain('according to your SharePoint permissions');
    });
    it('explains cancellation and never echoes an arbitrary provider error', () => {
        expect(microsoftConnectionReturnNotice(new URL('https://example.test/app/chat?microsoft=error&reason=consent_cancelled')).message).toContain('canceled');
        expect(microsoftConnectionReturnNotice(new URL('https://example.test/app/chat?microsoft=error&reason=secret-in-query')).message).not.toContain('secret-in-query');
        expect(microsoftConnectionReturnNotice(new URL('https://example.test/app/chat?reason=hello'))).toBeNull();
    });
});

describe('personal Microsoft consent during service recovery', () => {
    it.each([
        ['unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', 'link_microsoft', 'Link my Microsoft account'],
        ['unavailable', 'KNOWLEDGE_TEMPORARILY_UNAVAILABLE', 'reconnect_microsoft', 'Renew my Microsoft connection'],
        ['preparing', 'KNOWLEDGE_PREPARING', 'link_microsoft', 'Link my Microsoft account'],
        ['preparing', 'KNOWLEDGE_PREPARING', 'reconnect_microsoft', 'Renew my Microsoft connection'],
        ['action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'link_microsoft', 'Link my Microsoft account'],
        ['action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'reconnect_microsoft', 'Renew my Microsoft connection'],
    ])('keeps %s/%s honest while offering %s', (status, reason, personalAction, label) => {
        const view = workspaceKnowledgePresentation({
            status, reason, personal_action: personalAction, workspace_name: 'Équipe',
            action: reason === 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED' ? 'contact_platform_admin' : null,
            stages: { microsoft: 'ready', service: status === 'preparing' ? 'preparing' : 'unavailable',
                user_access: personalAction === 'link_microsoft' ? 'link_required' : 'reconnect_required' },
        }, translate);
        expect(view.status).toBe(status);
        expect(view.reason).toBe(reason);
        expect(view.ready).toBe(false);
        expect(view.personalAction).toMatchObject({ key: personalAction, label, delegated: true });
        expect(view.action).toMatchObject({ label, delegated: true });
        expect(view.personalActionHint).toContain('Microsoft');
        expect(view.steps.find(step => step.key === 'user_access').complete).toBe(false);
        if (status === 'unavailable') expect(view.chatLabel).toContain('temporarily unavailable');
        if (reason === 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED') expect(view.actionHint).toContain('Avatawork administration');
    });

    it.each(['disabled', 'forbidden'])('hides personal consent for %s even with a stale action', status => {
        const view = workspaceKnowledgePresentation({ status, personal_action: 'link_microsoft' }, translate);
        expect(view.personalAction).toBeNull();
        expect(view.action).toBeNull();
    });

    it('never infers permission to start consent from the personal stage', () => {
        const view = workspaceKnowledgePresentation({
            status: 'action_required', reason: 'SHAREPOINT_EFFECTIVE_ACCESS_APPROVAL_REQUIRED',
            action: 'contact_platform_admin', stages: { microsoft: 'ready', user_access: 'link_required' },
        }, translate);
        expect(view.personalAction).toBeNull();
        expect(view.action).toBeNull();
    });

    it('keeps the existing ready-service connection prompt without duplicating its explanation', () => {
        const view = workspaceKnowledgePresentation({
            status: 'action_required', reason: 'MICROSOFT_LINK_REQUIRED',
            action: 'link_microsoft', personal_action: 'link_microsoft',
        }, translate);
        expect(view.personalAction.key).toBe('link_microsoft');
        expect(view.personalActionHint).toBe('');
        expect(view.chatLabel).toContain('Link your work Microsoft account');
    });
});
