import assert from 'node:assert/strict';
import test from 'node:test';

const kept = new Map();
globalThis.localStorage = { getItem: (k) => kept.get(k) ?? null, setItem: (k, v) => kept.set(k, String(v)), removeItem: (k) => kept.delete(k) };
const { readDraft, readDraftChoices, saveDraft } = await import('./draft.js');

test('a draft comes back with its mode, and both leave once it is sent', () => {
    saveDraft('a', 'Un film de 15 secondes', { creationMode: 'capsule', targetDurationS: 15 });
    saveDraft('a', 'Un film de 15 secondes.');
    assert.equal(readDraft('a'), 'Un film de 15 secondes.');
    assert.deepEqual(readDraftChoices('a'), { creationMode: 'capsule', targetDurationS: 15 });
    saveDraft('a', '');
    assert.equal(readDraftChoices('a'), null);
    assert.equal(kept.size, 0);
});
