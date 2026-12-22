import assert from 'node:assert/strict';
import test from 'node:test';
import { limiteMemoire, parametresRendu, plafondRendu } from './concurrence.mjs';

const gib = 1024 ** 3;

test('La limite du cgroup prime sur les processeurs visibles', () => {
  assert.equal(limiteMemoire(() => '3221225472\n'), 3 * gib);
  assert.equal(limiteMemoire(f => { if (f.endsWith('max')) throw Error(); return '6442450944'; }), 6 * gib);
  assert.equal(limiteMemoire(() => 'max\n'), Infinity);
  assert.equal(limiteMemoire(() => { throw Error(); }), Infinity);
  assert.equal(plafondRendu(2, 3 * gib), 1);
  assert.equal(plafondRendu(6, 6 * gib), 2);
  assert.equal(plafondRendu('1', 12 * gib), 1);
  assert.equal(plafondRendu('invalid', Infinity), 2);
});

test('Deux navigateurs annoncés et trois par défaut sont ramenés à un sur le studio de recette', () => {
  const source = ['affiche', '--fps', '24', '--workers', '2', '--size', '1920x1080'];
  assert.deepEqual(parametresRendu(source, 2, 3 * gib),
    ['affiche', '--fps', '24', '--workers', '1', '--size', '1920x1080']);
  assert.equal(source[4], '2');
  assert.deepEqual(parametresRendu(['affiche'], 2, 3 * gib), ['affiche', '--workers', '1']);
  assert.deepEqual(parametresRendu(['affiche', '--workers', '1'], 3, 9 * gib), ['affiche', '--workers', '1']);
  assert.deepEqual(parametresRendu(['affiche', '--workers', '0'], 2, 3 * gib), ['affiche', '--workers', '0']);
  assert.deepEqual(parametresRendu(['affiche', '--size', '3840x2160'], 3, 6 * gib),
    ['affiche', '--size', '3840x2160', '--workers', '1']);
});
