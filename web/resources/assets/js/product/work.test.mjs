import assert from 'node:assert/strict';
import { describeWork } from './work.js';

const film = (progress, extra = {}) => ({ id: 'c', title: 'Fil', running: false, question: null, request: { title: 'Film', status: 'completed', software: 'animation_2d', video: { id: 'v', status: 'uploading', progress, ...extra } } });
const p = (stage, waiting = false) => ({ phase: 'film', waiting, since: 100, now: 160, is_film: true, film: { stage, ahead: 0, reached: null, step: null, detail: '' } });

const review = describeWork(film(p('review')));
assert.equal(review.group, 'you');
assert.deepEqual(review.canvas, { kind: 'video', mediaId: 'v' });
assert.equal(describeWork(film(p('make'))).group, 'working');
assert.equal(describeWork(film(p('make'))).film, 'v', 'a film being made can be cancelled');
assert.equal(describeWork(film(null, { status: 'ready' })).action, 'Regarder');
assert.equal(describeWork(film({ phase: 'failed', reason: 'panne', film: null })).group, 'stopped');
assert.equal(describeWork(film({ phase: 'cancelled', film: null })), null, 'a film cancelled is no longer work');
assert.equal(describeWork({ ...film(p('make')), question: 'send_email' }, { question: 'Envoyer' }).text, 'Votre accord est attendu : Envoyer');
assert.equal(describeWork({ id: 'c', title: '', running: true, question: null, request: null }).group, 'working');
assert.equal(describeWork({ id: 'c', title: 'x', running: false, question: null, request: { status: 'proposed', software: 'web', version: 2 } }).group, 'you');
assert.equal(describeWork({ id: 'c', title: 'x', running: false, question: null, request: null }), null);
const held = describeWork({ ...film(p('make')), held: 'budget' });
assert.deepEqual([held.group, held.action, held.title], ['you', 'Continuer', 'Fil'], 'the agent waits for them, whatever is being made meanwhile');
assert.equal(describeWork({ id: 'c', title: 'x', running: false, question: null, held: 'paused', request: null }).action, 'Reprendre');
console.log('work: ok');
