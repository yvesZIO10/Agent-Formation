import assert from 'node:assert/strict';
import { heldNotes } from './held-notes.js';

const wait = (ms) => new Promise((done) => setTimeout(done, ms));
const told = [];
const notes = heldNotes((said) => told.push(said.map((n) => n.text).join('+') + (said.some((n) => n.answered) ? '?' : '')) > 0, 60);

// Nobody speaks: told at once.
notes.note('écran');
assert.deepEqual(told, ['écran']);

// The voice speaks: nothing is told before the end of its turn, then everything, in its order.
notes.speaks();
notes.note('lit la fiche');
notes.note('écrit la fiche');
assert.equal(told.length, 1);
notes.ends();
assert.deepEqual(told.splice(0), ['écran', 'lit la fiche+écrit la fiche']);

// News asks for an answer: what comes next waits for that answer.
notes.note('la fiche est prête', true);
notes.note('écran');
assert.deepEqual(told.splice(0), ['la fiche est prête?']);
notes.ends();
assert.deepEqual(told.splice(0), ['écran']);

// The creator speaks over the voice: the end of the turn that was cut is not a silence, the end of the next one is.
notes.speaks();
notes.note('nouvelles', true);
notes.interrupted();
notes.ends();
assert.deepEqual(told, []);
notes.speaks();
notes.ends();
assert.deepEqual(told.splice(0), ['nouvelles?']);

// Typed: at once, with what was waiting. The model waits for a tool: the same.
notes.note('avant');
notes.note('écrit au clavier', true, true);
assert.deepEqual(told.splice(0), ['avant+écrit au clavier?']);
notes.note('outil en cours');
notes.quiet();
assert.deepEqual(told.splice(0), ['outil en cours']);

// The end of a turn that never comes holds nothing back for long, and a closed line says nothing more.
notes.speaks();
notes.note('tard');
await wait(120);
assert.deepEqual(told.splice(0), ['tard']);
notes.speaks();
notes.note('raccroché');
notes.stop();
await wait(120);
assert.deepEqual(told, []);
