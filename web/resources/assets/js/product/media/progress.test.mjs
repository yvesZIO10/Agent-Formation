import assert from 'node:assert/strict';
import { describeVideo, elapsed, progressKey, reportVideo } from './progress.js';

const film = (stage, more = {}, top = {}) => ({ phase: 'film', waiting: false, since: 1, now: 1, film: { stage, ahead: 0, new_style: null, reached: null, step: null, detail: '', ...more }, ...top });
const at = { startedAt: 1, now: 12 * 60000 + 1 };

// A montage says no step: none is shown, only the real time.
const montage = describeVideo({ phase: 'montage', waiting: false }, at);
assert.deepEqual([montage.title, montage.steps, montage.line], ['Montage en cours', [], 'En cours depuis 12\u00a0min.']);
assert.equal(describeVideo({ phase: 'montage', waiting: true }, at).state, 'waiting');
// The queue, then the studio silent, then a step said, then a picture drawn again: never a step back.
assert.match(describeVideo(film('make', { ahead: 2 }, { waiting: true })).title, /2 demandes passent/);
assert.equal(describeVideo(film('make'), at).active, 0.5);
const render = describeVideo(film('make', { reached: 'rendu', step: 'rendu', detail: '1 240 images sur 2 400' }), at);
assert.deepEqual([render.active, render.line], [4, 'Rendu, étape 5 sur 8 · 1 240 images sur 2 400. En cours depuis 12\u00a0min.']);
const redo = describeVideo(film('make', { reached: 'rendu', step: 'dessin', detail: 'Une image' }), at);
assert.equal(redo.active, 4);
assert.match(redo.line, /Reprise, dessin : Une image/);
// While the scenario is written, its pictures do not light the steps of the film.
assert.equal(describeVideo(film('plan', { reached: 'dessin', step: 'dessin' }), at).active, 0);
// Its words are written, its pictures are not: said, and the panels read the film again.
const written = film('plan', { reached: 'dessin', step: 'dessin', draft_at: 5 });
assert.equal(describeVideo(written, at).title, 'Le texte du scénario est écrit');
assert.match(describeVideo(written, at).hint, /déjà le lire/);
assert.notEqual(progressKey(written), progressKey(film('plan', { reached: 'dessin', step: 'dessin' })));
// To read: nothing says the page may be closed.
assert.doesNotMatch(describeVideo(film('review')).hint, /fermer/);
assert.equal(describeVideo({ phase: 'failed', reason: 'crédit épuisé' }).reason, 'Crédit épuisé.');
assert.equal(describeVideo({ phase: 'cancelled' }).state, 'cancelled');
assert.equal(describeVideo(null), null);
assert.equal(elapsed(0, 65 * 60000), 'depuis 1\u00a0h\u00a005');
// A finished video has no progress: its first reading must not break the reading of the request.
assert.doesNotThrow(() => reportVideo('finished', null, 1));
console.log('progress OK');
