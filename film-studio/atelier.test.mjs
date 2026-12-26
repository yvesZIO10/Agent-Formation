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
