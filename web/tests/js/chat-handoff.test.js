import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { afterEach, beforeAll, describe, expect, it } from 'vitest';

import { storeHandoff, takeHandoff } from '../../resources/assets/js/app/chat-handoff.js';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

/**
 * The narrowest slice of IndexedDB the module actually uses. It is deliberately
 * dumb: what is under test is the module's own contract — a payload survives
 * one journey and one journey only.
 */
const fakeIndexedDb = (records = new Map()) => ({
    records,
    open() {
        const request = {};
        queueMicrotask(() => {
            request.result = {
                objectStoreNames: { contains: () => true },
                createObjectStore: () => {},
                close: () => {},
                transaction: () => ({
                    objectStore: () => ({
                        put(value, key) {
                            const call = {};
                            queueMicrotask(() => {
                                records.set(key, value);
                                call.onsuccess?.();
                            });

                            return call;
                        },
                        get(key) {
                            const call = {};
                            queueMicrotask(() => {
                                call.result = records.get(key);
                                call.onsuccess?.();
                            });

                            return call;
                        },
                        delete(key) {
                            const call = {};
                            queueMicrotask(() => {
                                records.delete(key);
                                call.onsuccess?.();
                            });

                            return call;
                        },
                    }),
                }),
            };
            request.onsuccess?.();
        });

        return request;
    },
});

describe('chat hand-off storage', () => {
    afterEach(() => {
        delete globalThis.indexedDB;
    });

    it('carries a composed message across the navigation', async () => {
        globalThis.indexedDB = fakeIndexedDb();

        const ticket = await storeHandoff({ prompt: 'Et ensuite ?', model: 'gpt-5' });

        expect(ticket).toBeTypeOf('string');
        expect(await takeHandoff(ticket)).toEqual({ prompt: 'Et ensuite ?', model: 'gpt-5' });
    });

    it('consumes the payload on read, so a reload never sends twice', async () => {
        globalThis.indexedDB = fakeIndexedDb();

        const ticket = await storeHandoff({ prompt: 'Et ensuite ?' });
        await takeHandoff(ticket);

        expect(await takeHandoff(ticket)).toBeNull();
    });

    it('reports no ticket rather than throwing when storage is unavailable', async () => {
        expect(await storeHandoff({ prompt: 'Et ensuite ?' })).toBeNull();
        expect(await takeHandoff('any-ticket')).toBeNull();
        expect(await takeHandoff(null)).toBeNull();
    });
});

describe('hosted composer hand-off', () => {
    let chatScript;

    beforeAll(async () => {
        chatScript = await readFile(
            path.join(repositoryRoot, 'resources/assets/js/app/chat.js'),
            'utf8',
        );
    });

    it('never generates on the host page', () => {
        // The reply streams over the request that posts the message: a host
        // page has nowhere to show it, and leaving mid-stream would lose it.
        // So the hand-off happens before any conversation is created.
        const submit = chatScript.slice(chatScript.indexOf('async submit()'));
        const handOff = submit.indexOf('if (this.handoff)');
        const createsConversation = submit.indexOf('await this.createConversation()');

        expect(handOff).toBeGreaterThan(-1);
        expect(handOff).toBeLessThan(createsConversation);
    });

    it('carries the whole message, not just its text', () => {
        expect(chatScript).toContain('files: this.files.map(file => Alpine.raw(file))');
        expect(chatScript).toContain('reasoning: JSON.parse(JSON.stringify(this.reasoning ?? false))');
        expect(chatScript).toContain("target.searchParams.set('handoff', ticket)");
        // Without storage the prompt still travels; attachments cannot.
        expect(chatScript).toContain("target.searchParams.set('q', prompt)");
    });

    it('restores the message on the Chat and sends it from there', () => {
        expect(chatScript).toContain('takeHandoff(ticket).then(payload => this.resumeHandoff(payload))');
        expect(chatScript).toContain('this.applyModel(payload.model)');
        expect(chatScript).toContain('this.resolveWorkFolderSelection(payload.workFolderId)');
    });
});
