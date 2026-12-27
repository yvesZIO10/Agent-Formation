import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

process.env.PLATFORM_URL ||= 'http://localhost';
process.env.FILM_STUDIO_TOKEN ||= 'essai';
const { texteDuScenario } = await import('./atelier.mjs');

test('the scenario written in this try is read, never the one of a try before nor a file outside', () => {
  const racine = fs.mkdtempSync(path.join(os.tmpdir(), 'scenario-'));
  const dossier = path.join(racine, 'film');
  fs.mkdirSync(path.join(dossier, 'projet'), { recursive: true });
  assert.equal(texteDuScenario(dossier, 0), '');
  const fichier = path.join(dossier, 'projet', 'TREATMENT.md');
  fs.writeFileSync(fichier, '# Ancien');
  fs.utimesSync(fichier, 1000, 1000);
  assert.equal(texteDuScenario(dossier, 2_000_000), '');
  fs.writeFileSync(fichier, '# Nouveau');
  assert.equal(texteDuScenario(dossier, 2_000_000), '# Nouveau');
  fs.writeFileSync(path.join(racine, 'secret.md'), 'secret');
  fs.rmSync(fichier);
  fs.symlinkSync(path.join(racine, 'secret.md'), fichier);
  assert.equal(texteDuScenario(dossier, 0), '');
  fs.rmSync(racine, { recursive: true });
});

test("le film d'un atelier arrêté est rendu une seule fois, celui d'un atelier en vie jamais", async () => {
  const { tenir, orphelins } = await import('./atelier.mjs');
  const donnees = fs.mkdtempSync(path.join(os.tmpdir(), 'ateliers-'));
  const lacher = tenir({ id: 'vivant' }, donnees);
  // Un atelier mort, et la marque unique d'une version d'avant.
  for (const nom of ['en-cours-mort.json', 'en-cours.json']) {
    fs.writeFileSync(path.join(donnees, nom), JSON.stringify({ id: nom }));
    fs.utimesSync(path.join(donnees, nom), new Date(Date.now() - 120_000), new Date(Date.now() - 120_000));
  }
  const pris = orphelins(donnees);
  assert.deepEqual(pris.map((m) => JSON.parse(fs.readFileSync(m, 'utf8')).id).sort(), ['en-cours-mort.json', 'en-cours.json']);
  assert.deepEqual(orphelins(donnees), [], 'un autre atelier ne les reprend pas');
  // L'atelier qui les avait pris s'arrête à son tour : ils ne sont pas perdus.
  assert.equal(orphelins(donnees, Date.now() + 80_000).length, 0);
  lacher();
  assert.equal(fs.existsSync(path.join(donnees, 'en-cours-vivant.json')), false);
  assert.equal(orphelins(donnees, Date.now() + 100_000).length, 2);
  fs.rmSync(donnees, { recursive: true, force: true });
});
