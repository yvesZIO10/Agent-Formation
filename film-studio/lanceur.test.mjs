import test from 'node:test';
import assert from 'node:assert/strict';

process.env.PLATFORM_URL ||= 'http://localhost';
process.env.FILM_STUDIO_TOKEN ||= 'essai';
const { aAllumer, copie } = await import('./lanceur.mjs');

test("un atelier par film, jamais deux pour le même, jamais plus que la machine n'en porte", () => {
  const atelier = (age, State = 'running') => ({ State, Created: 1000 - age });
  const n = (films, ateliers, max) => aAllumer(films, ateliers, max, 1000);
  assert.equal(n(0, [], 5), 0);
  assert.equal(n(3, [], 5), 3);
  assert.equal(n(8, [], 5), 5);
  assert.equal(n(1, [atelier(4)], 5), 0, 'celui qui démarre va prendre ce film');
  assert.equal(n(1, [atelier(600)], 5), 1, 'celui qui travaille ne le prendra pas');
  assert.equal(n(2, [atelier(600), atelier(500)], 2), 0);
  assert.equal(n(2, [atelier(600), atelier(500, 'exited')], 2), 1, 'un atelier fini laisse sa place');
});

test("un atelier est la copie du lanceur, sans la prise de Docker", () => {
  const prise = '/var/run/docker.sock';
  const fait = copie({
    Image: 'sha256:abc',
    Config: { Env: ['A=1'], Labels: { 'com.docker.compose.project': 'web' } },
    HostConfig: {
      Memory: 3, CapDrop: ['ALL'], NetworkMode: 'web_film_isolated', RestartPolicy: { Name: 'unless-stopped' },
      Binds: ['film_studio_data:/data:rw', `${prise}:${prise}:rw`], Mounts: [{ Type: 'bind', Source: prise, Target: prise }],
    },
  });
  assert.equal(JSON.stringify(fait).includes('docker.sock'), false);
  assert.deepEqual(fait.HostConfig.Binds, ['film_studio_data:/data:rw']);
  assert.deepEqual([fait.HostConfig.Memory, fait.HostConfig.CapDrop, fait.HostConfig.NetworkMode], [3, ['ALL'], 'web_film_isolated']);
  assert.equal(fait.HostConfig.RestartPolicy.Name, 'no');
  assert.deepEqual(fait.Labels, { 'demobox.film': 'web' });
});
