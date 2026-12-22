import assert from 'node:assert/strict';
import { get } from 'node:https';
import { createDecipheriv } from 'node:crypto';
import { setTimeout as pause } from 'node:timers/promises';

const input = [];
for await (const chunk of process.stdin) input.push(chunk);
const {workspace, token, jobs} = JSON.parse(Buffer.concat(input).toString('utf8'));
const ready = jobs.filter(job => job.status === 'ready' && Number(job.renditions) > 0);
assert.ok(ready.length >= 1, 'No encoded fixture is available');
const origin = 'https://edge';
const n = 48;
const clocks = [];
async function app(url) {
    const target = new URL(url, origin);
    assert.equal(target.origin, origin);
    return new Promise((resolve, reject) => {
        const req = get(target, {headers:{Authorization:'Bearer ' + token}}, res => {
            if (res.statusCode !== 200) {
                res.resume();
                reject(new Error('Application response ' + res.statusCode));
                return;
            }
            const chunks = [];
            res.on('data', chunk => chunks.push(chunk));
            res.on('end', () => resolve(Buffer.concat(chunks)));
            res.on('error', reject);
        });
        req.setTimeout(5000, () => req.destroy(new Error('Application timeout')));
        req.on('error', reject);
    });
}

function uris(list) {
    return list.split('\n').map(s=>s.trim()).filter(s=>s && !s.startsWith('#'));
}
async function playback(index) {
    await pause(index * 30);
    const start = performance.now();
    const job = ready[index % ready.length];
    const meta = JSON.parse((await app('/api/workspaces/'+workspace+'/media/'+job.id)).toString('utf8')).data;
    assert.equal(meta.status, 'ready');
    const master = (await app(meta.master_url)).toString('utf8');
    const rendition = (await app(new URL(uris(master)[0], new URL(meta.master_url, origin)))).toString('utf8');
    const cue = rendition.match(/#EXT-X-KEY:METHOD=AES-128,URI="([^"]+)"(?:,IV=0x([a-fA-F0-9]{32}))?/);
    assert.ok(cue, 'Missing encryption marker');
    const key = await app(new URL(cue[1], origin));
    assert.equal(key.length,16);
    const segments = uris(rendition);
    assert.ok(segments.length >= 1);
    let bytes = 0;
    for (const [number, link] of segments.entries()) {
        const object = new URL(link);
        assert.equal(object.hostname, 'storage');
        assert.equal(object.port, '8333');
        const response = await fetch(object, {signal:AbortSignal.timeout(5000)});
        assert.equal(response.status,200);
        const encrypted = Buffer.from(await response.arrayBuffer());
        const sequence = Number(rendition.match(/#EXT-X-MEDIA-SEQUENCE:(\d+)/)?.[1] ?? 0);
        const iv = Buffer.from(cue[2] ?? BigInt(sequence+number).toString(16).padStart(32,'0'),'hex');
        const cipher = createDecipheriv('aes-128-cbc',key,iv);
        const ts = Buffer.concat([cipher.update(encrypted),cipher.final()]);
        assert.ok(ts.length >= 188 && ts.length % 188 === 0 && ts[0] === 0x47 && ts[188] === 0x47);
        bytes += ts.length;
    }
    const vtt = (await app(meta.subtitles_url)).toString('utf8');
    assert.ok(vtt.startsWith('WEBVTT') && vtt.includes('Son et image de test.'));
    clocks.push({ms:performance.now()-start, segments:segments.length, bytes});
}
const outcomes = await Promise.allSettled(Array.from({length:n}, (_,i)=>playback(i)));
const times = clocks.map(row=>row.ms).sort((a,b)=>a-b);
const errors = outcomes.filter(r=>r.status==='rejected').map(r=>r.reason.message);
console.log(JSON.stringify({
    sessions:n, successful:clocks.length, errors:errors.length, firstError:errors[0] ?? null,
    segments:clocks.reduce((sum,row)=>sum+row.segments,0), bytes:clocks.reduce((sum,row)=>sum+row.bytes,0),
    p95Ms:Math.round(times[Math.ceil(times.length*.95)-1]),
}));
process.exitCode = errors.length ? 2 : 0;
