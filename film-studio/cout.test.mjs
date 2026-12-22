import test from 'node:test';
import assert from 'node:assert/strict';
import { coutDuPassage } from './cout.mjs';

test('le scénario, le film puis la retouche ne paient chacun que leur part', () => {
  assert.equal(coutDuPassage(0.86, 's', null), 0.86);
  // Un bilan d'avant cette correction : son seul montant est déjà le total.
  assert.equal(coutDuPassage(2.03, 's', { session: 's', cout_usd_estime: 0.86 }).toFixed(2), '1.17');
  assert.equal(coutDuPassage(2.5, 's', { session: 's', cout_usd_estime: 1.17, cout_total_usd: 2.03 }).toFixed(2), '0.47');
});

test('une autre session, un total remis à zéro, un prix absent', () => {
  assert.equal(coutDuPassage(0.5, 'b', { session: 'a', cout_total_usd: 2 }), 0.5);
  assert.equal(coutDuPassage(0.5, 's', { session: 's', cout_total_usd: 2 }), 0.5);
  assert.equal(coutDuPassage(undefined, 's', null), null);
});
