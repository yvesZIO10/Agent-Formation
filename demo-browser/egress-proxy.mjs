// Every connection a page chosen by a client opens goes through this proxy,
// redirect hops included: Chromium follows a 302 or a 307 itself, where
// Playwright's request guard never sees it. The name is resolved here once,
// judged, and the connection goes to that very address (no DNS rebinding).
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';
import { isMetadataIp, isPrivateOrLoopbackIp } from './addresses.mjs';

/** The address to connect to for this host, or null when it is refused. */
export async function checkedAddress(host, allowPrivate = false) {
    const name = String(host || '').replace(/^\[|\]$/g, '');
    const refused = (ip) => isMetadataIp(ip) || (!allowPrivate && isPrivateOrLoopbackIp(ip));
    if (net.isIP(name)) return refused(name) ? null : name;
    try {
        const records = await dns.lookup(name, { all: true });
        return records.length > 0 && !records.some((r) => refused(r.address)) ? records[0].address : null;
    } catch {
        return null;
    }
}

/** Starts the proxy on a free loopback port; resolves to the listening server. */
export function startEgressProxy({ allowPrivate = false } = {}) {
    const server = http.createServer(async (req, res) => {
        let target = null;
        try {
            target = new URL(req.url);
        } catch {
            // Not a proxy request.
        }
        const address = target?.protocol === 'http:' ? await checkedAddress(target.hostname, allowPrivate) : null;
        if (!address) {
            res.writeHead(403, { 'Content-Type': 'text/plain; charset=utf-8' }).end('Adresse refusée.');
            return;
        }
        const headers = { ...req.headers };
        delete headers['proxy-connection'];
        delete headers['proxy-authorization'];
        const upstream = http.request({
            host: address,
            port: Number(target.port) || 80,
            method: req.method,
            path: target.pathname + target.search,
            headers,
            setHost: false,
        }, (answer) => {
            res.writeHead(answer.statusCode || 502, answer.headers);
            answer.pipe(res);
        });
        upstream.on('error', () => (res.headersSent ? res.destroy() : res.writeHead(502).end()));
        req.pipe(upstream);
    });
    // HTTPS and WebSockets: a tunnel to the checked address only.
    server.on('connect', async (req, client, head) => {
        client.on('error', () => {});
        const at = req.url.lastIndexOf(':');
        const port = Number(req.url.slice(at + 1));
        const address = at > 0 && port > 0 && port < 65536 ? await checkedAddress(req.url.slice(0, at), allowPrivate) : null;
        if (!address) {
            client.end('HTTP/1.1 403 Forbidden\r\n\r\n');
            return;
        }
        const upstream = net.connect(port, address, () => {
            client.write('HTTP/1.1 200 Connection Established\r\n\r\n');
            if (head?.length) upstream.write(head);
            upstream.pipe(client);
            client.pipe(upstream);
        });
        upstream.on('error', () => client.destroy());
        client.on('close', () => upstream.destroy());
    });
    server.on('clientError', (_err, socket) => socket.destroy());
    return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server)));
}
