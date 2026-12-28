import assert from 'node:assert/strict';
import { EVENT_TYPES, applyEvent, costOf, foldSteps, fromServer, isBusy, stoppedTurn, turnStart } from './thread-events.js';

/** The page after these events, from an empty thread. */
const play = (...events) => events.reduce((now, [type, data]) => {
    assert.ok(EVENT_TYPES.includes(type), type);
    return applyEvent(now, type, data);
}, []);
const said = (id, text, key) => ['user-message', { message_id: id, text, idempotency_key: key }];
const answer = (id) => ['message', { message_id: id }];
const words = (id, text) => ['text-delta', { message_id: id, text }];
const tool = (id, use) => ['tool-call', { message_id: id, tool_use_id: use, name: 'write_document' }];
const done = (id, use) => ['tool-result', { message_id: id, tool_use_id: use, name: 'write_document', status: 'done' }];
const steps = (id, ...list) => ['progress', { message_id: id, steps: list.map((title) => ({ title, status: 'pending' })) }];
const texts = (messages) => messages.map((m) => m.text);

// An answer cut then asked again: the page keeps the second one only.
assert.deepEqual(texts(play(said('u1', 'Bonjour'), answer('a1'), words('a1', 'Bonj'), ['message-gone', { message_id: 'a1' }], answer('a2'), words('a2', 'Bonjour.'))), ['Bonjour', 'Bonjour.']);

// An action asked with another, that could not run any more: it goes, the answer stays.
assert.deepEqual(play(said('u1', 'En Word'), answer('a1'), tool('a1', 't1'), tool('a1', 's1'), ['message-gone', { message_id: 'a1', tool_use_id: 's1' }])[1].tool_calls.map((c) => c.tool_use_id), ['t1']);

// A document on its way is said once, not at each of its words, until the tool runs.
const wrote = ['tool-input-delta', { message_id: 'a1', tool_use_id: 't1', name: 'write_document', partial: '{"title"' }];
const writes = play(said('u1', 'Une note'), answer('a1'), wrote);
assert.equal(writes[1].writing, 'write_document');
assert.equal(applyEvent(writes, ...wrote), writes, 'the page is not drawn again');
assert.equal(applyEvent(writes, ...tool('a1', 't1'))[1].writing, null);

// Written while the agent works: under the answer in hand, read at the next step, and still the same turn.
const working = play(said('u1', 'Fais tout'), answer('a1'), steps('a1', 'Un', 'Deux'), tool('a1', 't1'), said('u2', 'En rouge', 'sent-1'));
assert.equal(isBusy(working), true);
assert.equal(working.at(-1).key, 'sent-1', 'the bubble keeps its place on the page');
assert.equal(turnStart(working, 2), 0, 'it does not begin a turn');
const next = [done('a1', 't1'), answer('a2'), steps('a2', 'Un', 'Deux', 'Trois')].reduce((now, [type, data]) => applyEvent(now, type, data), working);
assert.deepEqual(next.map((m) => m.progress?.steps?.length ?? null), [null, 0, null, 3], 'one checklist, the last one');
assert.equal(applyEvent(next, 'finish', { status: 'complete' }).at(-1).status, 'complete');

// Stopped there, the whole turn was, words of the creator included.
const stopped = applyEvent(next, 'finish', { status: 'stopped' });
assert.deepEqual([0, 1, 3].map((at) => stoppedTurn(stopped, at)), [true, true, true]);
// What is written after a stop begins a new turn.
const again = [said('u3', 'Autre chose'), answer('a3')].reduce((now, [type, data]) => applyEvent(now, type, data), stopped);
assert.equal(turnStart(again, 5), 4);
assert.equal(stoppedTurn(again, 5), false);

// What an answer cost; the last one says it for the whole request.
const paid = next.map((m) => (m.role === 'assistant' ? { ...m, credits: m.id === 'a1' ? 4 : 1.5 } : m));
assert.deepEqual([1, 3].map((at) => costOf(paid, at)), [{ credits: 4, whole: false }, { credits: 5.5, whole: true }]);
assert.equal(costOf(next, 3), null, 'not known yet');

// A run of steps is one line, in the answer that follows; words of the creator, or of the agent, cut it.
const steppy = [paid[0], paid[1], { ...paid[3], id: 'a2', thinking: 'Je regarde.' }, { ...paid[3], id: 'a3', text: 'Voilà.', credits: 1, progress: null }];
const folded = foldSteps(steppy, (m) => !m.text);
assert.deepEqual(folded.map((m) => [m.id, m.key]), [['u1', undefined], ['a3', 'a1']]);
assert.deepEqual([[3, 4, 5], [3, 4, null]].map((took) => foldSteps(took.map((duration_s, i) => ({ ...steppy[i + 1], duration_s })), (m) => !m.text)[0].duration_s), [12, null], 'the last one still at work: the clock says it');
assert.deepEqual([folded[1].tool_calls.length, folded[1].thinking, folded[1].progress.steps.length, costOf(folded, 1)], [1, 'Je regarde.', 3, { credits: 6.5, whole: false }]);
// The next request is another one: the steps folded into the answer before do not make it a part of it.
const twice = foldSteps([paid[0], paid[1], { ...paid[3], id: 'a3', text: 'Voilà.', tool_calls: [], credits: 1 }, { ...paid[0], id: 'u9' }, { ...paid[3], id: 'a9', text: 'Bonjour.', tool_calls: [], credits: 2 }], (m) => !m.text);
assert.deepEqual([costOf(twice, 1), costOf(twice, 3)], [{ credits: 5, whole: false }, { credits: 2, whole: false }]);
assert.deepEqual(foldSteps(next, (m) => !m.text).map((m) => m.id), ['u1', 'a1', 'u2', 'a2']);
assert.equal(foldSteps([...steppy.slice(0, 2).map((m) => ({ ...m, stopped: true })), steppy[3]], (m) => !m.text).length, 3, 'where it was stopped is still told');

// Stopped before a word was written: the answer of the turn before was not.
const before = play(said('u1', 'Un'), answer('a1'), words('a1', 'Voilà'), ['finish', { status: 'complete' }], said('u2', 'Deux'), ['finish', { status: 'stopped' }]);
assert.equal(before[1].stopped, false);
// Nor did it fail.
assert.equal(applyEvent(before, 'error', { message: 'Panne' })[1].status, 'complete');

// Two cards, clicked in any order.
const cards = play(said('u1', 'Deux films'), answer('a1'), ['confirmation', { message_id: 'a1', tool_use_id: 'c1', status: 'pending' }], ['confirmation', { message_id: 'a1', tool_use_id: 'c2', status: 'pending' }], ['finish', { status: 'waiting' }]);
const clicked = applyEvent(cards, 'tool-result', { message_id: 'a1', tool_use_id: 'c2', status: 'done' });
assert.deepEqual(clicked[1].tool_calls.map((c) => [c.status, c.confirm]), [['pending', true], ['done', true]]);
assert.equal(isBusy(clicked), false);

// The page read again in the middle says the same thing, and the bubbles do not move.
const read = fromServer({ messages: [
    { id: 'u1', role: 'user', status: 'complete', text: 'Fais tout', tool_calls: [] },
    { id: 'a1', role: 'assistant', status: 'complete', text: '', progress: { steps: [1, 2] }, tool_calls: [{ tool_use_id: 't1', status: 'done' }] },
    { id: 'u2', role: 'user', status: 'complete', text: 'En rouge', tool_calls: [] },
    { id: 'a2', role: 'assistant', status: 'stopped', text: '', progress: { steps: [1, 2, 3] }, tool_calls: [] },
] }, working);
assert.equal(read[2].key, 'sent-1');
assert.equal(read[1]._startedAt, working[1]._startedAt, 'its clock goes on');
assert.deepEqual(read.map((m) => m.progress?.steps?.length ?? null), [null, 0, null, 3]);
assert.equal(stoppedTurn(read, 1), true);
console.log('thread-events: ok');

// The helpers of the agent: a line each on its call, moved forward one at a time.
const shared = play(said('u1', 'Compare'), answer('a1'), ['tool-call', { message_id: 'a1', tool_use_id: 'd1', name: 'delegate', agents: [{ id: 'h1', status: 'queued' }, { id: 'h2', status: 'queued' }] }],
    ['agent-progress', { message_id: 'a1', tool_use_id: 'd1', agent: 'h1', status: 'running', focus: 'Recherche…' }], ['agent-progress', { message_id: 'a1', tool_use_id: 'd1', agent: 'h2', status: 'done' }], ['finish', { status: 'delegated' }]);
assert.deepEqual(shared[1].tool_calls[0].agents.map((a) => [a.status, a.focus]), [['running', 'Recherche…'], ['done', undefined]]);
assert.equal(isBusy(shared), true, 'the agent has not given its last word');
