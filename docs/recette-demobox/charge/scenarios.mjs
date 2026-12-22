import { connect } from 'node:http2';
import { setTimeout as pause } from 'node:timers/promises';
import assert from 'node:assert/strict';

const target = 'https://edge';
const input = [];
for await (const chunk of process.stdin) input.push(chunk);
const fixture = JSON.parse(Buffer.concat(input).toString('utf8'));
const {workspace, other, users, courses, paths} = fixture;
assert.equal(users.length, 96);
const base = '/api/workspaces/' + workspace;
const duration = Number(process.env.CHARGE_SECONDS ?? 30);
const profile = process.env.CHARGE_PROFILE ?? 'mixed';
const only = Number(process.env.CHARGE_SESSIONS ?? 0);
assert.ok(Number.isInteger(duration) && duration >= 5 && duration <= 600);
assert.ok(['smoke', 'mixed', 'library', 'streams', 'enrollment', 'rate'].includes(profile));
assert.ok([0,16,24,48,96].includes(only));
const report = {profile, duration, phases: []};

const seats = users.map(user => ({...user, conn: null}));
const manager = {...fixture.manager, conn: null};

function connection(seat) {
    if (seat.conn) return seat.conn;
    const conn = connect(target, {settings: {enablePush:false}});
    conn.on('error', () => {});
    seat.conn = conn;
    return conn;
}

function send(seat, method, path, body, timeout = 5000) {
    const start = performance.now();
    return new Promise(resolve => {
        let status, type, headersAt;
        let data = '';
        let done = false;
        const finish = error => {
            if (done) return;
            done = true;
            const ms = performance.now() - start;
            resolve({status: status ?? 0, type, error, data, ms, ttfb: headersAt ? headersAt - start : ms});
        };
        let stream;
        try {
            stream = connection(seat).request({
                ':path': path, ':method': method, 'authorization': 'Bearer ' + seat.token,
                ...(body ? {'content-type':'application/json'} : {}),
            });
        } catch {
            finish('connection');
            return;
        }
        stream.setEncoding('utf8');
        stream.setTimeout(timeout, () => {
            finish('timeout');
            stream.close();
        });
        stream.on('response', h => {
            headersAt = performance.now();
            status = h[':status'];
            type = h['content-type'];
        });
        stream.on('data', chunk => {data += chunk;});
        stream.on('error', () => finish('stream'));
        stream.on('end', () => finish());
        stream.on('close', () => finish('closed'));
        stream.end(body ? JSON.stringify(body) : undefined);
    });
}

const checks = {
    health: ['/health/ready', r => r.status === 200],
    library: [base + '/library?state=active&limit=18', r => r.status === 200
        && JSON.parse(r.data).catalogue === 600 && JSON.parse(r.data).data.length === 18],
    filter: [base + '/library?state=active&limit=18&q=etape%20musee%20155&sort=az', r => r.status === 200
        && JSON.parse(r.data).total === 1 && JSON.parse(r.data).data[0].title === 'Étape du musée 155'],
    courses: [base + '/courses', r => r.status === 200 && JSON.parse(r.data).data.length >= 1],
    catalogue: [base + '/catalogue', r => r.status === 200 && Array.isArray(JSON.parse(r.data).data)],
    paths: [base + '/catalogue/paths', r => r.status === 200 && JSON.parse(r.data).data.length === 12],
    path: [base + '/catalogue/paths/' + paths[0], r => r.status === 200 && JSON.parse(r.data).data.courses_count === 10],
    brand: [base + '/brand-kit', r => r.status === 200 && r.type?.includes('json')],
    knowledge: [base + '/knowledge', r => r.status === 200 && r.type?.includes('json')],
    webinars: [base + '/webinars', r => r.status === 200 && r.type?.includes('json')],
    inspiration: [base + '/assistant/unanswered', r => {
        if (r.status !== 200) return false;
        const {data} = JSON.parse(r.data);
        return Array.isArray(data?.open) && Array.isArray(data?.requested);
    }],
    company: [base, r => r.status === 200 && JSON.parse(r.data).users?.length >= 96 && Array.isArray(JSON.parse(r.data).invitations)],
    teams: [base + '/teams', r => r.status === 200 && Array.isArray(JSON.parse(r.data).data)],
    roles: [base + '/roles', r => r.status === 200 && JSON.parse(r.data).data?.members?.length >= 96],
    denied: ['/api/workspaces/' + other + '/catalogue', r => [401, 403, 404].includes(r.status)],
};

const creatorMix = ['library','courses','brand','filter','knowledge','webinars','chat','library','inspiration'];
const learnerMix = ['catalogue','path','course','paths','course','path'];
const configurationMix = ['company', 'teams', 'roles'];

function read(seat, key) {
    if (key === 'chat') return [base + '/conversations/' + seat.thread, r => r.status === 200 && r.type?.includes('json')];
    if (key === 'course') return [base + '/catalogue/' + courses[0].id, r => r.status === 200 && r.type?.includes('json')];
    if (key === 'events') return [base + '/conversations/' + seat.thread + '/events?after=' + (seat.first_seq - 1),
        r => r.status === 200 && r.type?.includes('text/event-stream') && r.data.includes('Bienvenue au musée.')];
    if (key === 'denied-event') return ['/api/workspaces/' + other + '/conversations/' + seat.thread + '/events',
        r => r.status === 404 && !r.type?.includes('text/event-stream')];
    return checks[key];
}

function percentile(xs, p) {
    const sorted = xs.slice().sort((a,b) => a-b);
    return Math.round(sorted[Math.max(0, Math.ceil(sorted.length * p) - 1)]);
}
function summarise(values, field) {
    return {p50:percentile(values.map(r => r[field]), .5), p95:percentile(values.map(r => r[field]), .95),
        p99:percentile(values.map(r => r[field]), .99), max:Math.round(Math.max(...values.map(r => r[field])))};
}
function compact(name, results, seconds) {
    const by = Object.groupBy(results, r => r.key);
    const routes = Object.fromEntries(Object.entries(by).map(([k, v]) => {
        const codes = {};
        for (const r of v) codes[r.status] = (codes[r.status] ?? 0) + 1;
        return [k, {n:v.length, errors:v.filter(r => !r.ok).length, codes, totalMs:summarise(v,'ms'),
            firstByteMs:summarise(v,'ttfb'), ...(v.some(r => !r.ok) ? {diagnostic:v.find(r => !r.ok).diagnostic} : {})}];
    }));
    return {name, seconds:Math.round(seconds * 10)/10, requests:results.length,
        rps:Number((results.length / seconds).toFixed(2)), errors:results.filter(r => !r.ok).length, routes};
}
async function measured(seat, key, method = 'GET', path, condition, data) {
    const [url, validate] = path ? [path, condition] : read(seat, key);
    const r = await send(seat, method, url, data, key === 'events' ? 18000 : 5000);
    let ok = false;
    try {ok = !r.error && Boolean(validate(r));} catch {}
    // Diagnostic never contains response bodies, credentials or signed URLs.
    let diagnostic = r.error ?? ('contract ' + r.status + ' ' + (r.type ?? '?'));
    if (!ok && r.status === 200 && (key === 'library' || key === 'filter')) {
        try {
            const result = JSON.parse(r.data);
            diagnostic += ' (catalogue=' + result.catalogue + ', total=' + result.total + ', rows=' + result.data?.length + ')';
        } catch {}
    }
    return {key, status:r.status, ok, ms:r.ms, ttfb:r.ttfb, ...(!ok ? {diagnostic} : {})};
}
async function mixed(count, seconds, kind) {
    const results = [];
    const workers = [...seats.slice(0,count/2), ...seats.slice(48,48+count/2)];
    const start = performance.now();
    const end = start + seconds*1000;
    await Promise.all(workers.map(async (seat, i) => {
        await pause((i*71)%900);
        let n = i;
        while (performance.now() < end) {
            const choices = kind === 'library' ? ['library','filter'] : seat.creator ? creatorMix : learnerMix;
            if (kind !== 'library' || seat.creator) {
                const result = await measured(seat, choices[n++ % choices.length]);
                results.push(result);
            }
            await pause((kind === 'library' ? 1350 : 1900)+((i*133+n*157)%650));
        }
    }));
    return compact(kind + '-' + count, results, (performance.now()-start)/1000);
}
async function liveStreams(count, seconds) {
    const start = performance.now();
    const streams = seats.slice(0,count).map(async (seat, i) => {
        await pause(i*25);
        return measured(seat,'events');
    });
    await pause(900);
    const concurrent = await mixed(24, seconds, 'mixed');
    return [concurrent, compact('chat-streams-' + count, await Promise.all(streams), (performance.now()-start)/1000)];
}
async function fixedRate(seconds) {
    const rate = 40;
    const start = performance.now();
    const results = [];
    const inFlight = new Map();
    let skipped = 0;
    for (let i = 0; i < seconds * rate; i++) {
        const delay = start + i * 1000 / rate - performance.now();
        if (delay > 1) await pause(delay);
        // Configuration opens three concurrent reads when the owner enters the page.
        const settingsRead = i % (3 * rate);
        const settings = settingsRead < configurationMix.length;
        const index = settings ? -(settingsRead + 1) : i % seats.length;
        if (inFlight.has(index)) {
            ++skipped;
            continue;
        }
        const seat = settings ? manager : seats[index];
        const mix = seat.creator ? creatorMix : learnerMix;
        const slot = index + Math.floor(i / seats.length);
        const route = settings ? configurationMix[settingsRead] : mix[slot % mix.length];
        const task = measured(seat, route).then(result => {
            results.push(result);
            inFlight.delete(index);
        });
        inFlight.set(index, task);
    }
    await Promise.all(inFlight.values());
    const outcome = compact('constant-40', results, (performance.now()-start)/1000);
    return {...outcome, offered:seconds * rate, skipped, errors:outcome.errors + skipped};
}
async function enrollment() {
    const start = performance.now();
    const cohort = Number(process.env.CHARGE_COHORT ?? 0);
    assert.ok(Number.isInteger(cohort) && cohort >= 0 && cohort < paths.length);
    const firstCourse = courses[cohort*10];
    const secondCourse = courses[cohort*10+1];
    const results = await Promise.all(seats.slice(48).map(async (seat, i) => {
        await pause(i*17);
        const prefix = base + '/catalogue/' + firstCourse.id;
        const blocked = await measured(seat,'prerequisite','GET',base+'/catalogue/'+secondCourse.id,
            r => r.status === 200 && Boolean(JSON.parse(r.data).data.waiting_for));
        const enroll = () => measured(seat,'enrollment','POST',prefix + '/enrollment',r => r.status === 200, {});
        let writes;
        if (i < 8 && process.env.CHARGE_DOUBLE_CLICK === '1') {
            writes = await Promise.all([enroll(), enroll()]);
        } else {
            writes = [await enroll()];
            if (i < 8) writes.push(await enroll());
        }
        const results = [blocked, ...writes];
        results.push(await measured(seat,'progress','PUT',prefix+'/lessons/'+firstCourse.lesson+'/progress',r => r.status === 200,{completed:true}));
        results.push(await measured(seat,'path-progress','GET',base+'/catalogue/paths/'+paths[cohort],r => {
            if (r.status !== 200) return false;
            const data = JSON.parse(r.data).data;
            return data.courses?.[0]?.done === 1 && data.courses?.[1]?.locked && data.courses_done === 0;
        }));
        return results;
    }));
    return compact('enrollment-48', results.flat(), (performance.now()-start)/1000);
}
try {
    if (profile === 'smoke') {
        const results = await Promise.all([
            ...['health','library','filter','courses','brand','knowledge','webinars','chat','denied','denied-event'].map(k => measured(seats[0], k)),
            ...['catalogue','paths','path','course','denied'].map(k => measured(seats[48], k)),
            measured(seats[0], 'inspiration'),
            ...configurationMix.map(k => measured(manager, k)),
        ]);
        report.phases.push(compact('smoke',results,1));
    } else if (profile === 'streams') {
        assert.ok([0,24,48].includes(only));
        for (const count of only ? [only] : [24,48]) report.phases.push(...await liveStreams(count,12));
    } else if (profile === 'enrollment') {
        report.phases.push(await enrollment());
    } else if (profile === 'rate') {
        await mixed(24,8,'mixed');
        report.phases.push(await fixedRate(duration));
    } else {
        await mixed(8,5,profile);
        for (const count of only ? [only] : [16, 48, 96]) {
            report.phases.push(await mixed(count,duration,profile));
        }
    }
    const ceiling = phase => {
        if (phase.name.startsWith('chat-streams-')) return 750;
        if (phase.name.startsWith('enrollment-')) return 3000;
        return 500;
    };
    report.gates = report.phases.map(phase => {
        const field = phase.name.startsWith('chat-streams-') ? 'firstByteMs' : 'totalMs';
        return {phase:phase.name, field, p95CeilingMs:ceiling(phase),
            slowRoutes:Object.entries(phase.routes).filter(([, route]) => route[field].p95 > ceiling(phase)).map(([route]) => route)};
    });
    console.log(JSON.stringify(report));
    process.exitCode = report.phases.some(p => p.errors > 0)
        || (profile !== 'smoke' && report.gates.some(gate => gate.slowRoutes.length > 0)) ? 2 : 0;
} finally {
    for (const seat of seats) seat.conn?.destroy();
    manager.conn?.destroy();
}
