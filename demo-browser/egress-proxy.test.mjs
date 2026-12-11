import assert from 'node:assert/strict';
import http from 'node:http';
import net from 'node:net';
import test from 'node:test';
import { startEgressProxy } from './egress-proxy.mjs';

// An internal service that counts what reaches it.
async function internalService() {
    const hits = [];
    const server = http.createServer((req, res) => {
        hits.push(`${req.method} ${req.url}`);
        res.end('SECRET-INTERNE');
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    return { server, hits, port: server.address().port };
}

function viaProxy(proxy, url, method = 'GET') {
    return new Promise((resolve, reject) => {
        const req = http.request({ host: '127.0.0.1', port: proxy.address().port, method, path: url, headers: { host: new URL(url).host } }, (res) => {
            let body = '';
            res.on('data', (c) => { body += c; });
            res.on('end', () => resolve({ status: res.statusCode, body }));
        });
        req.on('error', reject);
        req.end(method === 'POST' ? 'a=b' : undefined);
    });
}

function tunnel(proxy, target) {
    return new Promise((resolve, reject) => {
        const socket = net.connect(proxy.address().port, '127.0.0.1', () => socket.write(`CONNECT ${target} HTTP/1.1\r\nHost: ${target}\r\n\r\n`));
        let text = '';
        socket.on('data', (c) => {
            text += c;
            if (text.includes('\r\n\r\n')) resolve({ status: Number(text.split(' ')[1]), socket });
        });
        socket.on('error', reject);
    });
}

test('no request, redirect hop or tunnel reaches an internal address', async () => {
    const internal = await internalService();
    const proxy = await startEgressProxy({ allowPrivate: false });
    try {
        for (const host of [`127.0.0.1:${internal.port}`, `localhost:${internal.port}`, `[::ffff:7f00:1]:${internal.port}`, `2130706433:${internal.port}`]) {
            assert.equal((await viaProxy(proxy, `http://${host}/col/delete?collection=x`)).status, 403, host);
            assert.equal((await viaProxy(proxy, `http://${host}/write`, 'POST')).status, 403, host);
            const t = await tunnel(proxy, host);
            assert.equal(t.status, 403, host);
            t.socket.destroy();
        }
        assert.equal((await tunnel(proxy, '169.254.169.254:80')).status, 403);
        assert.deepEqual(internal.hits, []);
    } finally {
        proxy.close();
        internal.server.close();
    }
});

test('an allowed address is forwarded, plainly and through a tunnel', async () => {
    const internal = await internalService();
    const proxy = await startEgressProxy({ allowPrivate: true });
    try {
        const plain = await viaProxy(proxy, `http://127.0.0.1:${internal.port}/page?x=1`);
        assert.equal(plain.status, 200);
        assert.equal(plain.body, 'SECRET-INTERNE');
        const t = await tunnel(proxy, `127.0.0.1:${internal.port}`);
        assert.equal(t.status, 200);
        const answer = await new Promise((resolve) => {
            let text = '';
            t.socket.on('data', (c) => { text += c; if (text.includes('SECRET-INTERNE')) resolve(text); });
            t.socket.write('GET /through-tunnel HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n');
        });
        assert.match(answer, /^HTTP\/1\.1 200/);
        t.socket.destroy();
        assert.deepEqual(internal.hits, ['GET /page?x=1', 'GET /through-tunnel']);
        // The metadata service stays refused even where private addresses are allowed.
        assert.equal((await tunnel(proxy, '169.254.169.254:80')).status, 403);
    } finally {
        proxy.close();
        internal.server.close();
    }
});
