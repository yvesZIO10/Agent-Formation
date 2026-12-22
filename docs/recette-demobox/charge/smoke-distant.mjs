import { request } from 'node:https';
import { setTimeout as pause } from 'node:timers/promises';

// A read-only baseline for this named recipe server, pending a candidate release.
const origin = 'https://demobox.yves-sieni.com';
const samples = [];
for (let n = 0; n < 12; n++) {
    for (const path of ['/health/ready', '/health/version']) {
        const start = performance.now();
        samples.push(await new Promise(resolve => {
            const req = request(origin + path, {method:'GET', headers:{accept:'application/json'}}, response => {
                let body = '';
                response.setEncoding('utf8');
                response.on('data', chunk => {
                    body += chunk;
                    if (body.length > 16384) req.destroy(new Error('unexpected response size'));
                });
                response.on('end', () => {
                    let healthy = false;
                    let sha;
                    try {
                        const json = JSON.parse(body);
                        if (path.endsWith('/version') && /^[a-f0-9]{40}$/.test(json.sha)) sha = json.sha;
                        healthy = response.statusCode === 200 && (path.endsWith('/ready') ? json.status === 'ready' : Boolean(sha));
                    } catch {}
                    resolve({path, healthy, sha, code:response.statusCode, ms:Math.round(performance.now()-start)});
                });
            });
            req.on('error', () => resolve({path, healthy:false, code:0, ms:Math.round(performance.now()-start)}));
            req.setTimeout(4000, () => req.destroy(new Error('timeout')));
            req.end();
        }));
    }
    await pause(600);
}
const byRoute = Object.fromEntries(Object.entries(Object.groupBy(samples,s => s.path)).map(([route, list]) => {
    const sorted = list.map(x=>x.ms).sort((a,b)=>a-b);
    return [route,{calls:list.length, success:list.filter(x=>x.healthy).length,
        versions:[...new Set(list.map(x=>x.sha).filter(Boolean))],
        medianMs:sorted[Math.floor(sorted.length/2)],maxMs:sorted.at(-1),codes:[...new Set(list.map(x=>x.code))]}];
}));
console.log(JSON.stringify({origin, samples:byRoute}));
process.exitCode = samples.every(s=>s.healthy) ? 0 : 2;
