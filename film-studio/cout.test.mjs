import test from 'node:test';
import assert from 'node:assert/strict';
import { coutDuPassage, coutReel, modeleDe, plafondPourSdk } from './cout.mjs';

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

test('Sonnet 5.6 est compté à son vrai prix, les autres modèles ne bougent pas', () => {
  const dit = { 'claude-sonnet-5-6': { costUSD: 2.3792842, costBasis: 'unknown' } };
  // Les vrais jetons de ce scénario : 44 en entrée, 42 927 en sortie, 1 678 121 lus en cache, 148 118 écrits pour 1 h.
  const vrai = (44 * 2 + 42927 * 10 + 1678121 * 0.1 + 148118 * 4) / 1e6;
  assert.ok(Math.abs(coutReel(2.3792842, dit) - vrai) < 1e-9);
  assert.equal(coutReel(3, { ...dit, 'claude-opus-5-6': { costUSD: 0.6207158, costBasis: 'unknown' } }).toFixed(4), (3 - 1.1896421).toFixed(4));
  assert.equal(coutReel(16.51, { 'claude-opus-5-6': { costUSD: 16.51, costBasis: 'unknown' } }), 16.51);
  // Un SDK qui a appris le prix n'est plus corrigé.
  assert.equal(coutReel(1.19, { 'claude-sonnet-5-6': { costUSD: 1.19, costBasis: 'list' } }), 1.19);
  assert.equal(coutReel(undefined, dit), undefined);
  assert.equal(plafondPourSdk(15, 'claude-sonnet-5-6'), 30);
  assert.equal(plafondPourSdk(15, 'claude-opus-5-6'), 15);
});

test('la qualité choisie décide du modèle', () => {
  const env = { FILM_MODEL: 'claude-opus-5-6' };
  assert.equal(modeleDe('standard', env), 'claude-sonnet-5-6');
  assert.equal(modeleDe('advanced', env), 'claude-opus-5-6');
  assert.equal(modeleDe(null, env), 'claude-opus-5-6', "un film demandé avant ce choix ne change pas de modèle");
  assert.equal(modeleDe('standard', { ...env, FILM_MODEL_STANDARD: 'autre' }), 'autre');
});
