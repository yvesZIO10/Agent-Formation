import test from 'node:test';
import assert from 'node:assert/strict';
import { coutDuPassage, coutReel, plafondPourSdk } from './cout.mjs';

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

test('un modèle que le SDK ne connaît pas est recompté à ses jetons, aux prix de la plateforme', () => {
  const prix = { input: 2, output: 10, cache_read: 0.1, cache_write: 2.5 };
  const u = { inputTokens: 44, outputTokens: 42927, cacheReadInputTokens: 1678121, cacheCreationInputTokens: 148118, costUSD: 2.3792842, costBasis: 'unknown' };
  assert.ok(Math.abs(coutReel(2.3792842, { 'claude-sonnet-9': u }, prix, 'claude-sonnet-9') - 1.1896421) < 1e-6);
  assert.equal(coutReel(2, { 'claude-sonnet-9': { ...u, costUSD: 2, costBasis: 'list' } }, prix, 'claude-sonnet-9'), 2);
  assert.equal(coutReel(2, { autre: { ...u, costUSD: 2 } }, prix, 'claude-sonnet-9'), 2, 'les prix ne valent que pour le modèle réglé');
});
