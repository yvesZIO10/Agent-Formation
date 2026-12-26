import assert from 'node:assert/strict';
import test from 'node:test';
import { createDraftQueue } from './draft-queue.js';

const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
/** A server that takes `delay` ms and fails with the statuses given, in order. */
const server = (failures = [], delay = 5) => {
    const saved = [];
    let open = 0;
    return {
        saved,
        send: async (patch, force) => {
            open += 1;
            assert.equal(open, 1, 'one save at a time');
            await wait(delay);
            open -= 1;
            const status = failures.shift();
            if (status !== undefined) throw Object.assign(new Error('no'), { status });
            saved.push({ ...patch, ...(force ? { force } : {}) });
        },
    };
};

test('what is typed while a save is on its way is saved after it', async () => {
    const s = server();
    const q = createDraftQueue(s);
    q.push({ draft_markdown: 'a' }, 0);
    await wait(2);
    q.push({ draft_markdown: 'ab' });
    q.push({ title: 't' });
    assert.equal(await q.flush(), true);
    assert.deepEqual(s.saved, [{ draft_markdown: 'a' }, { draft_markdown: 'ab', title: 't' }]);
    assert.equal(q.dirty, false);
    assert.equal(q.busy, false);
});

test('leaving the page at once saves what was just typed', async () => {
    const s = server();
    const q = createDraftQueue(s);
    q.push({ draft_markdown: 'a' });
    assert.equal(await q.flush(), true);
    assert.deepEqual(s.saved, [{ draft_markdown: 'a' }]);
});

test('a save that failed is kept, said once and tried again', async () => {
    const s = server([0, 503]);
    const errors = [];
    const q = createDraftQueue({ ...s, onError: (e) => errors.push(e.status), retryDelay: 5 });
    q.push({ title: 't', draft_markdown: 'a' });
    assert.equal(await q.flush(), false);
    assert.equal(q.dirty, true);
    // As long as a busy computer needs, never a fixed time.
    for (let i = 0; i < 500 && q.dirty; i += 1) await wait(10);
    assert.deepEqual(s.saved, [{ title: 't', draft_markdown: 'a' }]);
    assert.deepEqual(errors, [0]);
});

test('after a conflict nothing is sent until someone chooses', async () => {
    const s = server([409]);
    const q = createDraftQueue({ ...s, retryDelay: 1 });
    q.push({ draft_markdown: 'a' });
    assert.equal(await q.flush(), false);
    q.push({ draft_markdown: 'ab' }, 0);
    await wait(20);
    assert.equal(await q.flush(), false);
    assert.deepEqual(s.saved, []);
    assert.equal(await q.flush({ force: true }), true);
    assert.deepEqual(s.saved, [{ draft_markdown: 'ab', force: true }]);

    const other = server([409]);
    const dropped = createDraftQueue(other);
    dropped.push({ draft_markdown: 'a' });
    await dropped.flush();
    dropped.clear();
    assert.equal(dropped.dirty, false);
    assert.equal(await dropped.flush(), true);
    assert.deepEqual(other.saved, []);
});
