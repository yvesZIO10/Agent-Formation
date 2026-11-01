import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), raw: value => value, store: vi.fn(() => ({})) } }));
vi.mock('../../resources/assets/css/citation.css', () => ({}));
vi.mock('../../resources/assets/js/app/citations.js', () => ({ bindCitationCardPositioning: vi.fn() }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: str => str }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));
const post = vi.fn();
const del = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: (...args) => post(...args), delete: (...args) => del(...args) },
}));

import Alpine from 'alpinejs';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { chat } from '../../resources/assets/js/app/chat.js';

function persisted(id, role, parentId = null) {
    return { id, role, parent_id: parentId, content: 'x', parts: [], temporary: false };
}

function chatWith(messages) {
    Alpine.data.mockClear();
    chat();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null, null, [], 'T', 'P', { preserveCurrentUrl: true });
    instance.$refs = {};
    instance.$nextTick = callback => callback?.();
    instance.conversation = instance.normalizeConversation({ id: 'c1', messages, meta: {} });
    instance.map = new Map(messages.map(message => [message.id, message]));
    instance.generateTree();

    return instance;
}

const ids = instance => instance.conversation.messages.map(message => message.id);

it('refreshes the authoritative conversation cost without replacing agent messages', async () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    api.get.mockResolvedValueOnce({ data: { id: 'c1', cost: 35.357685 } });
    await instance.refreshAgentConversationCost('c1');
    expect(instance.conversation.cost).toBe(35.357685);
    expect(ids(instance)).toEqual(['a1']);
    api.get.mockResolvedValueOnce({ data: { id: 'c1', cost: 999 } });
    instance.conversation = { id: 'c2', cost: 3 };
    await instance.refreshAgentConversationCost('c1');
    expect(instance.conversation.cost).toBe(3);
});

it('keeps Agent work running when the chat stop control is used', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {}, isProcessing: true };
    const instance = chatWith([message]);
    const controller = { isRunning: () => true, canSteer: () => true, stop: vi.fn().mockResolvedValue(), error: '' };
    instance.messageController = () => controller;
    expect(instance.composerShowsStop).toBe(false);
    await instance.stopAllGenerations();
    expect(controller.stop).not.toHaveBeenCalled();
    expect(message.isProcessing).toBe(true);
    expect(instance.isStoppingGeneration).toBe(false);
    await instance.stopAllGenerations(true);
    expect(controller.stop).toHaveBeenCalledOnce();
});

it('resumes from the ordinary composer and preserves the prompt on failure', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    const controller = {
        canSteer: () => true, revoked: () => false, resumeInstruction: () => 'Créer le PDF',
        resume: vi.fn(), error: 'offline',
    };
    instance.messageController = () => controller;
    instance.prepareMessageResume(message);
    expect(instance.prompt).toBe('Créer le PDF');
    instance.prompt = 'Créer le PDF en français';
    await instance.submit();
    expect(controller.resumePrompt).toBe('Créer le PDF en français');
    expect(instance.resumingMessageId).toBe(message.id);
    expect(instance.prompt).toBe('Créer le PDF en français');
    controller.error = '';
    await instance.submit();
    expect(instance.resumingMessageId).toBeNull();
    expect(instance.prompt).toBe('');
});

it('routes a message explicitly to the queue while an Agent works', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    instance.messageController = () => ({ isRunning: () => running, canSteer: () => true, executionStatus: () => 'running' });
    instance.$nextTick = callback => callback();
    instance.composerRoute = 'queue';
    instance.prompt = 'Ajoute une section témoignages';
    await instance.submit();
    expect(instance.queue.map(item => item.text)).toEqual(['Ajoute une section témoignages']);
    expect(instance.prompt).toBe('');
    expect(instance.composerShowsStop).toBe(false);

    instance.submit = vi.fn();
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    running = false;
    instance.flushQueue();
    expect([instance.queue.length, instance.prompt, instance.submit.mock.calls.length]).toEqual([1, 'Ajoute une section témoignages', 1]);
    expect(instance.queue[0].chatKey).toEqual(expect.any(String));
});

it('keeps queued messages waiting when an Agent is paused for budget', () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    instance.messageController = () => ({ isRunning: () => true, canSteer: () => true, executionStatus: () => 'waiting_budget' });
    instance.$nextTick = callback => callback();
    instance.submit = vi.fn();
    instance.queue = [{ id: 'q1', text: 'Suite' }];
    expect(instance.agentWorking).toBe(false);
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    expect(instance.queue).toHaveLength(1);
});

it('sends an explicit precision to the Agent and preserves a late one for chat', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = {
        missionId: 'm1',
        isRunning: () => running, canSteer: () => true, executionStatus: () => 'running',
        command: vi.fn().mockResolvedValueOnce(true).mockResolvedValueOnce(null),
        refresh: vi.fn(() => { running = false; }), errorCode: '',
    };
    instance.messageController = () => thread;
    instance.composerRoute = 'agent';
    instance.prompt = 'Ajoute une conclusion';
    await instance.submit();
    expect(thread.command).toHaveBeenCalledWith('message', { text: 'Ajoute une conclusion' },
        { idempotencyKey: expect.any(String) });
    expect(instance.prompt).toBe('');

    instance.prompt = 'Puis relis le résumé';
    thread.errorCode = 'create_new_mission_for_completed_work';
    await instance.submit();
    expect(thread.refresh).toHaveBeenCalledOnce();
    expect(instance.composerRoute).toBe('chat');
    expect(instance.prompt).toBe('Puis relis le résumé');
});

it('keeps an uncertain precision tied to its original Agent and key after reload', async () => {
    const stored = {};
    globalThis.localStorage = { getItem: key => stored[key] ?? null,
        setItem: (key, value) => { stored[key] = value; }, removeItem: key => { delete stored[key]; } };
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = { missionId: 'm1', isRunning: () => running, canSteer: () => true,
        executionStatus: () => running ? 'running' : 'succeeded',
        command: vi.fn().mockResolvedValueOnce(null).mockResolvedValueOnce({ found: true }),
        refresh: vi.fn(), errorCode: 'connection_lost' };
    instance.messageController = () => thread;
    instance.composerRoute = 'agent';
    instance.prompt = 'Corrige le sommaire';

    await instance.submit();
    expect(instance.prompt).toBe('');
    expect(instance.queuePaused).toBe(true);
    expect(instance.queue).toHaveLength(1);
    const originalKey = instance.queue[0].commandKey;
    instance.clearQueue();
    expect(instance.queue).toHaveLength(1);
    expect(JSON.parse(stored['chat-queue:c1'])[0]).toMatchObject({
        text: 'Corrige le sommaire', agentMissionId: 'm1', commandKey: originalKey,
    });

    const reloaded = chatWith([message]);
    reloaded.messageController = () => thread;
    reloaded.restoreQueue();
    running = false;
    reloaded.submit = vi.fn();
    reloaded.queuePaused = false;
    reloaded.flushQueue();
    expect(reloaded.queuePaused).toBe(true);
    expect(reloaded.submit).not.toHaveBeenCalled();

    await reloaded.sendQueuedNow(reloaded.queue[0]);
    expect(thread.command).toHaveBeenLastCalledWith('message', { text: 'Corrige le sommaire' },
        { idempotencyKey: originalKey });
    expect(reloaded.queue).toEqual([]);
    expect(reloaded.submit).not.toHaveBeenCalled();
    delete globalThis.localStorage;
});

it('keeps the queue across a reload, paused until the person resumes it', () => {
    const store = {};
    globalThis.localStorage = { getItem: key => store[key] ?? null, setItem: (key, value) => { store[key] = value; }, removeItem: key => { delete store[key]; } };
    const instance = chatWith([]);
    instance.conversation = { id: 'c1', messages: [] };
    instance.queue = [{ id: 'q1', text: 'Puis envoie-le à Marc.' }];
    instance.saveQueue();

    const reloaded = chatWith([]);
    reloaded.conversation = { id: 'c1', messages: [] };
    reloaded.restoreQueue();
    expect([reloaded.queue.map(item => item.text), reloaded.queuePaused]).toEqual([['Puis envoie-le à Marc.'], true]);
    delete globalThis.localStorage;
});

it('reuses the same chat turn after a queued send is interrupted and the page reloads', async () => {
    const stored = {};
    globalThis.localStorage = { getItem: key => stored[key] ?? null,
        setItem: (key, value) => { stored[key] = value; }, removeItem: key => { delete stored[key]; } };
    const instance = chatWith([persisted('a1', 'assistant')]);
    instance.generateTree = vi.fn();
    instance.queue = [{ id: 'q1', text: 'Explique le résultat' }];
    let firstKey;
    instance.submit = vi.fn(async () => {
        const item = instance.queue[0];
        const run = instance.startActiveRun({ prompt: instance.prompt, parentId: 'a1',
            idempotencyKey: item.chatKey, queuedItemId: item.id });
        firstKey = run.idempotencyKey;
        instance.stopActiveRun({ failed: true });
    });
    instance.flushQueue();
    await new Promise(resolve => setTimeout(resolve, 0));
    expect(instance.queuePaused).toBe(true);
    expect(instance.prompt).toBe('');
    expect(JSON.parse(stored['chat-queue:c1'])[0].chatKey).toBe(firstKey);

    const reloaded = chatWith([persisted('a1', 'assistant')]);
    reloaded.generateTree = vi.fn();
    reloaded.restoreQueue();
    reloaded.submit = vi.fn(async () => {
        const item = reloaded.queue[0];
        const run = reloaded.startActiveRun({ prompt: reloaded.prompt, parentId: 'a1',
            idempotencyKey: item.chatKey, queuedItemId: item.id });
        expect(run.idempotencyKey).toBe(firstKey);
        run.userAccepted = true;
        reloaded.stopActiveRun();
    });
    await reloaded.sendQueuedNow(reloaded.queue[0]);
    await new Promise(resolve => setTimeout(resolve, 0));
    expect(reloaded.queue).toEqual([]);
    expect(stored['chat-queue:c1']).toBeUndefined();
    delete globalThis.localStorage;
});

it('does not send a queued precision twice when an Agent finishes during its delivery', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    let resolveCommand;
    const thread = {
        isRunning: () => running, canSteer: () => true, executionStatus: () => 'running',
        command: vi.fn(() => new Promise(resolve => { resolveCommand = resolve; })),
    };
    instance.messageController = () => thread;
    instance.submit = vi.fn();
    const item = { id: 'q1', text: 'Ajoute une section' };
    instance.queue = [item];

    const sending = instance.sendQueuedNow(item);
    running = false;
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    resolveCommand(true);
    await sending;
    expect(thread.command).toHaveBeenCalledOnce();
    expect(instance.queue).toEqual([]);
    expect(instance.submit).not.toHaveBeenCalled();
});

it('returns a rejected late precision to the chat once, and pauses uncertain sends', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = {
        isRunning: () => running, canSteer: () => true, executionStatus: () => 'running',
        errorCode: 'create_new_mission_for_completed_work',
        command: vi.fn().mockResolvedValue(null),
        refresh: vi.fn(() => { running = false; }),
    };
    instance.messageController = () => thread;
    instance.submit = vi.fn();
    const item = { id: 'q1', text: 'Ajoute une section' };
    instance.queue = [item];

    await instance.sendQueuedNow(item);
    expect(thread.refresh).toHaveBeenCalledOnce();
    expect(instance.submit).toHaveBeenCalledOnce();
    expect(instance.prompt).toBe('');
    expect(instance.queue[0].chatKey).toEqual(expect.any(String));

    instance.queue = [{ id: 'q2', text: 'Autre précision' }];
    running = true;
    thread.errorCode = 'connection_lost';
    await instance.sendQueuedNow(instance.queue[0]);
    running = false;
    instance.flushQueue();
    expect(instance.queuePaused).toBe(true);
    expect(instance.queue).toHaveLength(1);
    expect(instance.submit).toHaveBeenCalledOnce();
});

it('follows a starting Agent in the work pane once per job, on a wide screen, unless following is off', () => {
    globalThis.window = { matchMedia: () => ({ matches: true }) };
    const instance = chatWith([]);
    instance.openPanel = vi.fn();
    instance.fetchDeliverables = vi.fn();
    instance.following = true;
    const event = { conversationId: 'c1', missionId: 'm1', running: true, artifacts: 0 };
    instance.followAgentThread(event);
    instance.followAgentThread(event);
    expect(instance.openPanel.mock.calls).toEqual([['follow']]);

    instance.following = false;
    instance.followAgentThread({ ...event, missionId: 'm2' });
    expect(instance.openPanel).toHaveBeenCalledTimes(1);
    delete globalThis.window;
});

it('turns the deliverables and the folder an answer names into links, even wrapped in ** or `', () => {
    const instance = chatWith([]);
    instance.workFolder = { name: 'Client X', href: '/app/folders/1' };
    const message = { files: [{ id: 'f1', name: 'note.md' }, { id: 'f2', name: 'note.md.bak' }] };
    expect(instance.linkDeliverables('Voici **note.md**, `note.md.bak` et note.md, rangés dans Client X.', message))
        .toBe('Voici [note.md](#open:f1), [note.md.bak](#open:f2) et [note.md](#open:f1), rangés dans [Client X](#open:folder).');
});

it('opens an older Agent report in the chat Canvas once and reuses its document', async () => {
    post.mockReset().mockResolvedValue({ data: { id: 'canvas-1', version: 1 } });
    const instance = chatWith([]);
    instance.$store = { canvas: { isAvailable: true } };
    instance.openCanvas = vi.fn();
    vi.stubGlobal('crypto', { randomUUID: () => 'gesture-key-123' });
    const file = { id: 'artifact-1', missionId: 'mission-1', name: 'rapport.md' };
    await instance.openAgentCanvas(file);
    expect(post).toHaveBeenCalledWith('/missions/mission-1/artifacts/artifact-1/canvas', {},
        { headers: { 'Idempotency-Key': 'gesture-key-123' } });
    expect(instance.openCanvas).toHaveBeenCalledWith({ id: 'canvas-1', version: 1, title: 'rapport.md' });
    await instance.openAgentCanvas(file);
    expect(post).toHaveBeenCalledTimes(1);
    vi.unstubAllGlobals();
});

it('keeps agent progress and incoming files in the conversation without opening a pane', () => {
    const instance = chatWith([]);
    instance.openPanel = vi.fn();
    instance.fetchDeliverables = vi.fn();
    const event = { conversationId: 'c1', missionId: 'm1', running: true, artifacts: 0 };
    instance.followAgentThread(event);
    instance.followAgentThread({ ...event, artifacts: 1 });
    instance.followAgentThread({ ...event, artifacts: 1, running: false });
    instance.followAgentThread({ ...event, artifacts: 1, running: false });
    expect(instance.openPanel).not.toHaveBeenCalled();
    expect(instance.fetchDeliverables).toHaveBeenCalledTimes(2);
});

describe('stopping a run before the server acknowledged it', () => {
    let instance;

    beforeEach(() => {
        post.mockReset();
        // Anchoring the tree persists last_message_id; only metadata comes back.
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });
        instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
    });

    it('drops both optimistic bubbles, restores the prompt and keeps the thread as parent', () => {
        instance.startActiveRun({ prompt: 'hello', parentId: 'a1' });
        expect(ids(instance)).toHaveLength(4);
        expect(instance.lastPersistedMessageId()).toBe('a1');

        instance.stopActiveRun();

        expect(ids(instance)).toEqual(['u1', 'a1']);
        expect(instance.prompt).toBe('hello');
        expect(instance.lastPersistedMessageId()).toBe('a1');
        expect(instance.getLastMessage().id).toBe('a1');
    });

    it('keeps a failed bubble only once its user message is persisted', () => {
        instance.startActiveRun({ prompt: 'hello', parentId: 'a1' });
        instance.addMessage({ ...persisted('u2', 'user', 'a1'), content: 'hello', conversation: 'c1' });

        instance.stopActiveRun({ failed: true });

        const last = instance.getLastMessage();
        expect(last.role).toBe('assistant');
        expect(last.generation_failed).toBe(true);
        expect(last.parent_id).toBe('u2');
        expect(instance.prompt).toBeNull();
        expect(instance.lastPersistedMessageId()).toBe('u2');
    });
});

describe('stream failure messages', () => {
    it('never shows the browser or proxy wording to the user', () => {
        const instance = chatWith([]);

        expect(instance.errorMessage(new TypeError('Failed to fetch'))).toBe(
            'Can’t reach the server. Check your connection and try again.'
        );
        expect(instance.errorMessage({ response: { data: {} }, message: 'Request Entity Too Large' })).toBe(
            'The server couldn’t process the request. Try again in a moment.'
        );
        expect(instance.errorMessage({ response: { data: { message: 'Crédits insuffisants.' } } })).toBe(
            'Crédits insuffisants.'
        );
    });
});

describe('composer attachments', () => {
    const MB = 1024 * 1024;
    const file = (name, size, type = 'image/png') => ({ name, size, type, lastModified: 1 });

    it('tells the user why a file was not attached and bounds the size like the server', async () => {
        toast.error.mockReset();
        const instance = chatWith([]);
        instance.adapter = { file_types: ['image/png'] };

        await instance.addFiles([
            file('ok.png', 2 * MB),
            file('notes.txt', 1, 'text/plain'),
            file('huge.png', 26 * MB),
            file('big.png', 24 * MB),
            file('overflow.png', 25 * MB),
            file('after-overflow.png', 1),
        ]);

        expect(instance.files.map(item => item.name)).toEqual(['ok.png', 'big.png']);
        expect(toast.error.mock.calls.map(([message]) => message)).toEqual([
            'Unsupported file type: notes.txt',
            'huge.png exceeds the 25 MB size limit.',
            'Attachments can’t exceed 50 MB in total.',
        ]);
    });

    it('refuses an eleventh file with a reason', async () => {
        toast.error.mockReset();
        const instance = chatWith([]);
        instance.adapter = { file_types: ['image/png'] };
        instance.files = Array.from({ length: 10 }, (_, index) => file(`${index}.png`, 1));

        await instance.addFiles([file('eleventh.png', 1)]);

        expect(instance.files).toHaveLength(10);
        expect(toast.error).toHaveBeenCalledWith('You can attach up to 10 files.');
    });

    it('does not send while an IME is composing', () => {
        const instance = chatWith([]);
        instance.prompt = '日本';
        instance.submit = vi.fn();

        instance.enter({ key: 'Enter', isComposing: true, preventDefault() {} });
        instance.enter({ key: 'Enter', keyCode: 229, preventDefault() {} });
        expect(instance.submit).not.toHaveBeenCalled();

        instance.enter({ key: 'Enter', preventDefault() {} });
        expect(instance.submit).toHaveBeenCalledTimes(1);
    });
});

describe('a live generation and the conversation around it', () => {
    const sse = events => new Response(
        events.map(([event, data]) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join('')
    );

    it('never leaves a text-less user message marked as processing', async () => {
        post.mockReset();
        post.mockResolvedValueOnce(sse([
            ['message', { ...persisted('u2', 'user', 'a1'), content: '', conversation: { id: 'c1' } }],
            ['message', { ...persisted('a2', 'assistant', 'u2'), content: 'Bonjour', conversation: { id: 'c1' } }],
            ['finish', { status: 'completed', persisted: true, message_id: 'a2' }],
        ]));
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });

        const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
        instance.startActiveRun({ prompt: '', parentId: 'a1', addUser: true });
        await instance.ask(new FormData());

        expect(instance.findMessage('u2').isProcessing).toBeFalsy();
        expect(instance.findMessage('a2').isProcessing).toBe(false);
        expect(instance.hasActiveGeneration).toBe(false);
    });

    it('stops the stream before deleting the conversation it belongs to', async () => {
        del.mockReset();
        del.mockResolvedValue({});
        globalThis.window = { modal: { close() {} } };

        const instance = chatWith([persisted('u1', 'user')]);
        instance.startActiveRun({ prompt: 'hello', parentId: 'u1' });
        const controller = { abort: vi.fn() };
        instance.generationControllers.push(controller);

        instance.remove(instance.conversation);
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(controller.abort).toHaveBeenCalled();
        expect(instance.activeRun).toBeNull();
        expect(del).toHaveBeenCalledWith('/library/conversations/c1');

        delete globalThis.window;
    });
});

describe('creating the conversation on first send', () => {
    it('carries only the active run into the new conversation', async () => {
        post.mockReset();
        post.mockResolvedValue({ data: { id: 'c2', messages: [], meta: {} } });
        globalThis.document = { documentElement: { dataset: {} }, body: { style: { removeProperty() {} } } };
        globalThis.window = { modal: { close() {} } };

        const instance = chatWith([]);
        instance.conversation = null;
        // A stale optimistic bubble from an earlier send that never reached the server.
        instance.startActiveRun({ prompt: 'first try' });
        const stale = instance.activeRunAssistantMessage();
        instance.activeRun = null;

        const run = instance.startActiveRun({ prompt: 'second try' });
        await instance.createConversation();

        expect(post).toHaveBeenCalledWith('/ai/conversations', {});
        expect(ids(instance)).toEqual([run.userTempId, run.assistantTempId]);
        expect(ids(instance)).not.toContain(stale.id);
        expect(instance.activeRun.conversationId).toBe('c2');

        delete globalThis.document;
        delete globalThis.window;
    });
});

describe('an answer that the page never managed to show', () => {
    const sse = events => new Response(
        events.map(([event, data]) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join('')
    );

    it('reads an assistant turn holding nothing as empty', () => {
        const instance = chatWith([]);

        expect(instance.isMessageEmpty(null)).toBe(true);
        expect(instance.isMessageEmpty({ content: '', parts: [] })).toBe(true);
        // The streamer opens a blank text part before the first delta lands.
        expect(instance.isMessageEmpty({ content: '', parts: [{ type: 'text', text: '  ' }] })).toBe(true);
        expect(instance.isMessageEmpty({ content: 'Bonjour', parts: [] })).toBe(false);
        expect(instance.isMessageEmpty({ content: '', parts: [{ type: 'tool', name: 'web_search' }] })).toBe(false);
    });

    it('fetches the stored answer when the run completes with a blank bubble', async () => {
        post.mockReset();
        api.get.mockReset();
        toast.error.mockClear();
        post.mockResolvedValueOnce(sse([
            ['message', { ...persisted('u2', 'user', 'a1'), conversation: { id: 'c1' } }],
            // The answer is announced, then its deltas never reach this page.
            ['message', {
                ...persisted('a2', 'assistant', 'u2'),
                content: '',
                parts: [],
                conversation: { id: 'c1' },
            }],
            ['finish', { status: 'completed', persisted: true, message_id: 'a2' }],
        ]));
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });
        api.get.mockResolvedValue({
            data: {
                id: 'c1',
                meta: {},
                messages: [
                    persisted('u1', 'user'),
                    persisted('a1', 'assistant', 'u1'),
                    persisted('u2', 'user', 'a1'),
                    {
                        id: 'a2',
                        role: 'assistant',
                        parent_id: 'u2',
                        content: 'La réponse écrite par le serveur',
                        parts: [{ type: 'text', text: 'La réponse écrite par le serveur' }],
                        temporary: false,
                    },
                ],
            },
        });

        globalThis.document = { documentElement: { dataset: {} }, body: { style: { removeProperty() {} } } };
        const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
        instance.startActiveRun({ prompt: 'question', parentId: 'a1', addUser: true });
        await instance.ask(new FormData());
        delete globalThis.document;

        expect(api.get).toHaveBeenCalledWith(
            '/library/conversations/c1',
            {},
            { errorHandler: false, cache: 'no-store' }
        );
        expect(toast.error).not.toHaveBeenCalled();
        expect(instance.findMessage('a2').content).toBe('La réponse écrite par le serveur');
        expect(instance.hasActiveGeneration).toBe(false);
    });
});

describe('an image attached from the library', () => {
    it('names the file after what the bytes are, not after a guess', () => {
        const instance = chatWith([]);

        // The trigger appends ".png" to the item title whatever the format is.
        expect(instance.remoteMediaName({ name: 'Un cahier de chant.png' }, { type: 'image/jpeg' }))
            .toBe('Un cahier de chant.jpg');
        expect(instance.remoteMediaName({ name: 'affiche.png' }, { type: 'image/webp' }))
            .toBe('affiche.webp');
        expect(instance.remoteMediaName({ name: 'visuel.png' }, { type: 'image/png' }))
            .toBe('visuel.png');
        // A title carrying its own dots keeps them, the extension is appended.
        expect(instance.remoteMediaName({ name: 'v1.2 affiche' }, { type: 'image/jpeg' }))
            .toBe('v1.2 affiche.jpg');
        expect(instance.remoteMediaName({}, {})).toBe('image.png');
    });
});

describe('the chat actions kept in place while scrolling', () => {
    it('measures what the layout already pins above them', () => {
        const instance = chatWith([]);
        const heights = [37, 12];
        instance.contentElement = {
            children: [
                // The bar itself is skipped: it must not push itself down.
                { hasAttribute: name => name === 'data-chat-pinned-actions', getBoundingClientRect: () => ({ height: 99 }) },
                ...heights.map(height => ({ hasAttribute: () => false, getBoundingClientRect: () => ({ height }) })),
            ],
            getBoundingClientRect: () => ({ top: 0 }),
        };
        globalThis.getComputedStyle = () => ({ position: 'sticky' });

        instance.measurePinnedBarOffset();
        expect(instance.pinnedBarOffset).toBe(49);
    });

    it('lands at the very top when nothing is pinned above', () => {
        const instance = chatWith([]);
        instance.contentElement = {
            children: [{ hasAttribute: () => false, getBoundingClientRect: () => ({ height: 80 }) }],
            getBoundingClientRect: () => ({ top: 0 }),
        };
        globalThis.getComputedStyle = () => ({ position: 'static' });

        instance.measurePinnedBarOffset();
        expect(instance.pinnedBarOffset).toBe(0);
    });
});

it('adds what an automation wrote to the open conversation, without reloading it', async () => {
    const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
    const automation = [persisted('u2', 'user', 'a1'), persisted('a2', 'assistant', 'u2')];
    api.get.mockReset();
    api.get
        .mockResolvedValueOnce({ data: { data: [{ status: 'active', payload: { mission: { conversation_id: 'c1' } } }] } })
        .mockResolvedValueOnce({ data: { id: 'c1', meta: { last_message_id: 'a2' },
            messages: [persisted('u1', 'user'), persisted('a1', 'assistant', 'u1'), ...automation] } });
    await instance.refreshFromAutomation();
    expect(ids(instance)).toEqual(['u1', 'a1', 'u2', 'a2']);
    expect(instance.getLastMessage().id).toBe('a2');

    // Sans automatisme actif dans cette conversation, rien n'est relu.
    instance.automationCheck = { id: 'c1', at: Date.now(), active: false };
    api.get.mockClear();
    await instance.refreshFromAutomation();
    expect(api.get).not.toHaveBeenCalled();
});

it('asks all of an Agent’s questions in one card and answers even the skipped one', async () => {
    const instance = chatWith([persisted('agent-answer', 'assistant')]);
    const questions = [
        // One call carrying two questions (more_questions, 26/09), then a separate one.
        { id: 'q1', arguments: { question: 'Ton ?', options: ['Sobre', 'Vif'], more_questions: [{ question: 'Public ?', options: ['Direction', 'Équipe'] }] } },
        { id: 'q2', arguments: { question: 'Longueur ?', options: ['Court', 'Long'], multiple: true } },
    ];
    const controller = {
        canSteer: () => true, busy: false, answer: vi.fn().mockResolvedValue(),
        pendingQuestions: () => questions, pendingApprovals: () => [],
        askedIn: operation => [operation.arguments, ...(operation.arguments.more_questions || [])].map((asked, index) => ({
            key: index ? `${operation.id}#${index}` : operation.id, question: asked.question, options: asked.options, multiple: asked.multiple === true })),
    };
    instance.messageController = () => controller;
    const [request] = instance.messageRequests({ id: 'agent-answer' });
    expect(request.type).toBe('questions');
    const part = instance.agentQuestionPart({ id: 'agent-answer' }, request.operations);
    expect(part.params.questions.map(question => [question.id, question.multiple, question.allow_other])).toEqual([['q1', false, true], ['q1#1', false, true], ['q2', true, true]]);
    await instance.respondToMessage({ id: 'agent-answer' }, request, { answers: [
        { id: 'q1', selected: ['Vif'], other: null }, { id: 'q1#1', selected: [], other: 'Les deux' }, { id: 'q2', selected: [], other: null }] });
    expect(controller.answer.mock.calls).toEqual([
        [questions[0], ['Vif'], '', [{ selected: [], text: 'Les deux' }]],
        [questions[1], [], 'No preference: use your judgment.', []],
    ]);
});

it('queues a message for after the work while the chat is still writing its handoff', async () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    Object.defineProperty(instance, 'hasActiveGeneration', { get: () => true });
    Object.defineProperty(instance, 'agentWorking', { get: () => true });
    vi.stubGlobal('crypto', { randomUUID: () => 'queued-1' });
    instance.composerRoute = 'queue';
    instance.prompt = 'Résume-moi le guide en une phrase.';
    await instance.submit();
    expect(instance.queue.map(item => item.text)).toEqual(['Résume-moi le guide en une phrase.']);
    expect(instance.prompt).toBe('');

    // A chat turn still waits for the chat to finish.
    instance.composerRoute = 'chat';
    instance.prompt = 'Une question au chat.';
    await instance.submit();
    expect(instance.prompt).toBe('Une question au chat.');
    vi.unstubAllGlobals();
});

it('keeps the queue waiting until the Agent is seen done, even between two thread objects', () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    instance.queue = [{ id: 'q1', text: 'Après le travail' }];
    instance.submit = vi.fn();
    instance.fetchDeliverables = vi.fn();
    instance.followAgentThread({ conversationId: 'c1', missionId: 'm1', running: true, artifacts: 0 });
    // The old thread is gone and the new one has not reported yet: nothing is known to run.
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();

    instance.followAgentThread({ conversationId: 'c1', missionId: 'm1', running: false, artifacts: 1 });
    instance.flushQueue();
    expect(instance.submit).toHaveBeenCalledTimes(1);
});

it('records the first opening of an Agent deliverable once, without delaying it', async () => {
    post.mockReset().mockResolvedValue({ data: {} });
    const instance = chatWith([]);
    const file = { id: 'artifact-1', missionId: 'mission-1', url: 'https://cdn/x.pdf', extension: 'pdf' };
    globalThis.window = { open: vi.fn() };
    instance.openDeliverable(file);
    instance.markOpened(file);
    instance.markOpened({ id: 'no-mission' });
    expect(post.mock.calls.map(call => call[0])).toEqual(['/missions/mission-1/artifacts/artifact-1/opened']);
    expect(window.open).toHaveBeenCalledTimes(1);
    delete globalThis.window;
});
