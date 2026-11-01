import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * The panel froze the whole page the first time it opened on the Chat.
 *
 * `applySeed()` retried through `$nextTick` until the conversation appeared —
 * a busy loop running for the entire duration of the HTTP request, scheduling
 * thousands of callbacks and starving the main thread. The spinner never moved
 * because nothing else could run.
 *
 * The rule that replaced it: wait on the load promise, never poll. These pin
 * that, and pin that `load()` always returns something chainable — the earlier
 * version returned `undefined` on both early exits, so `.then()` on it would
 * have thrown.
 */
describe('brainstorm panel scheduling', () => {
    const source = read('resources/assets/js/app/brainstorm.js');

    it('never re-schedules itself while waiting for the conversation', () => {
        // A $nextTick whose callback calls applySeed again is the exact shape
        // of the freeze.
        expect(source).not.toMatch(/\$nextTick\(\(\)\s*=>\s*this\.applySeed\(\)\)/);
    });

    it('chains the seed on the load promise', () => {
        expect(source).toContain('this.load(false, contextChanged).then(() => this.applySeed())');
    });

    it('returns a chainable value from every exit of load()', () => {
        const body = source.slice(
            source.indexOf('load(reset = false, force = false)'),
            source.indexOf('newThread()'),
        );

        expect(body).toBeTruthy();

        // Every `return` inside load() must hand back a promise.
        const bareReturns = body.match(/\n\s+return;\s*\n/g) || [];
        expect(bareReturns).toEqual([]);

        expect(body).toContain('return this.loadRequest || Promise.resolve()');
        expect(body).toContain('return Promise.resolve()');
        expect(body).toContain('return this.loadRequest;');
    });

    it('hands the passage over by event rather than through Alpine internals', () => {
        expect(source).toContain("new CustomEvent('brainstorm-seed'");
        expect(source).not.toContain('_x_dataStack');
    });
});

/**
 * The panel is opened from the Chat by a text selection, and the passage must
 * reach the composer's quote strip — not the prompt, which stays the user's to
 * write.
 */
describe('side discussion hand-off', () => {
    const chat = read('resources/assets/js/app/chat.js');

    it('sends the selection and its source conversation', () => {
        expect(chat).toContain("new CustomEvent('brainstorm-open'");
        expect(chat).toContain('context: this.conversation.id');
    });

    it('refuses to open without a source conversation', () => {
        // A side discussion with nothing to branch from would 422 server-side.
        expect(chat).toContain('if (!seed || !this.conversation?.id)');
    });

    it('lands the passage in the quote, never in the prompt', () => {
        const handler = chat.slice(
            chat.indexOf('receiveBrainstormSeed(detail = {})'),
            chat.indexOf('async attachRemoteMedia('),
        );

        expect(handler).toContain('this.quote = quote;');
        // The composer is written from the opening request alone, and only
        // when it is empty: a selected passage, or something already typed,
        // is never overwritten.
        expect(handler).not.toContain('this.prompt = quote');
        expect(handler).toContain("if (ask && !String(this.prompt || '').trim()) {");
    });

    it('joins the named media by reading it back into a file', () => {
        // The message API takes uploaded files, so a URL alone would attach
        // nothing and the assistant would answer about an image it never saw.
        const handler = chat.slice(
            chat.indexOf('async attachRemoteMedia('),
            chat.indexOf('get selectedWorkFolderId()'),
        );

        expect(handler).toContain('await fetch(item.url');
        expect(handler).toContain('new File([blob]');
        expect(handler).toContain('await this.addFiles(files);');
        // A read that fails is said, not swallowed — and what counts is what
        // landed in the composer, since addFiles() drops silently a type the
        // model cannot read.
        expect(handler).toContain('this.files.length - before < items.length');
    });

    it('unbinds its listener when the component is destroyed', () => {
        expect(chat).toContain("removeEventListener('brainstorm-seed'");
    });
});

/**
 * The panel's « use this » button dispatches `brainstorm-apply` with the target
 * the opener asked for. Started from the Chat, that target was left null, so
 * nothing listened and the button silently did nothing.
 */
describe('bringing the answer back', () => {
    const chat = read('resources/assets/js/app/chat.js');

    it('names a target when opening from the Chat', () => {
        const start = chat.indexOf('startSideDiscussion() {');

        // `hideQuoteBar()` is called inside this method before it is declared,
        // so the end marker has to be its definition, searched forward.
        const end = chat.indexOf('hideQuoteBar() {', start);

        expect(start).toBeGreaterThan(-1);
        expect(end).toBeGreaterThan(start);

        expect(chat.slice(start, end)).toContain("target: 'chat-prompt'");
    });

    it('is received by the hosting chat, never by the panel itself', () => {
        // The panel is the sender; only a full-page chat subscribes.
        expect(chat).toContain("window.addEventListener('brainstorm-apply'");
        expect(chat).toContain('receiveBrainstormResult');
        expect(chat).toContain("removeEventListener('brainstorm-apply'");
    });

    it('appends to the composer instead of wiping what is typed', () => {
        const handler = chat.slice(
            chat.indexOf('receiveBrainstormResult(detail = {})'),
            chat.indexOf('receiveBrainstormSeed(detail = {})'),
        );

        expect(handler).toContain("detail.target !== 'chat-prompt'");
        expect(handler).toContain('current ?');
    });
});

/**
 * Two chat instances now render `.message` elements on the same page. Any DOM
 * lookup that walks the whole document reads the other conversation's thread.
 *
 * That is what made the first message from the side panel 404: `submit()` took
 * the last `.message` in the document — one belonging to the Chat page behind
 * it — and sent its id as `parent_id`, which of course does not exist in the
 * side thread.
 */
describe('chat instance DOM isolation', () => {
    const chat = read('resources/assets/js/app/chat.js');

    it('never reaches for messages across the whole document', () => {
        expect(chat).not.toContain('document.getElementsByClassName');
        expect(chat).not.toMatch(/document\.querySelector\(`\.message/);
    });

    it('derives parent_id from its own thread only', () => {
        expect(chat).toContain('lastPersistedMessageId()');

        // Asserted inside the helper, not anywhere in the file: a file-wide
        // `toContain` would still pass with this one reverted to `document`.
        // The thread tree and map belong to the instance, so walking them
        // can never cross into the other chat's conversation.
        const helper = chat.slice(
            chat.indexOf('lastPersistedMessageId() {'),
            chat.indexOf('showOptions(message)'),
        );

        expect(helper).toContain('this.getLastMessage()');
        expect(helper).not.toContain('document');
    });

    it('ignores optimistic ids the server has never seen', () => {
        const helper = chat.slice(
            chat.indexOf('lastPersistedMessageId() {'),
            chat.indexOf('showOptions(message)'),
        );

        expect(helper).toContain("startsWith('tmp-')");
    });

    it('scrolls only within its own thread', () => {
        const start = chat.indexOf('scrollToMessage(messageId');

        // Search forward from the definition: `scrollToBottom()` appears as a
        // call long before it is declared, so indexOf from zero would slice
        // backwards and silently match nothing.
        const end = chat.indexOf('scrollToBottom() {', start);

        expect(start).toBeGreaterThan(-1);
        expect(end).toBeGreaterThan(start);

        const helper = chat.slice(start, end);

        expect(helper).toContain('this.$refs.messages || this.contentElement');
        expect(helper).not.toContain('document.querySelector');
    });
});
