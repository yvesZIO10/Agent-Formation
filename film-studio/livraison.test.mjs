import test from 'node:test';
import assert from 'node:assert/strict';
import { deposer } from './livraison.mjs';

test('a lost response and a 503 retry exactly the same object', async () => {
  const body = Buffer.from('test');
  const sent = [];
  const result = await deposer('local', 'video/mp4', body, async (url, request) => {
    sent.push([url, request.method, request.body]);
    if (sent.length === 1) throw new Error('lost');
    return new Response(null, { status: sent.length === 2 ? 503 : 200 });
  }, async () => {});
  assert.equal(result.ok, true);
  assert.deepEqual(sent, Array(3).fill(['local', 'PUT', body]));
});

test('a refused probe stops immediately', async () => {
  const result = await deposer('local', 'application/octet-stream', Buffer.alloc(0),
    async () => new Response(null, { status: 403 }), () => assert.fail());
  assert.equal(result.status, 403);
});
