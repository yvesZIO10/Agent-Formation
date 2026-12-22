// Local dry run only. Node 22+, Docker. Pass two paths to 24 kHz mono PCM16LE questions and an output prefix.
// Require QA_WORKSPACE and QA_WEBINAR. The app issues two short-lived dry-run attendee tickets on stdin.
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { randomUUID } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';

const [first, second, output] = process.argv.slice(2);
const tracks = [first, second].map(p => readFileSync(p));
const run = randomUUID().replaceAll('-', '');
const bootstrap = String.raw`<?php
use Learning\Application\WebinarRelayClient;
use Learning\Application\WebinarLiveSessions;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

$app = require 'bootstrap/app.php';
$ws = new Id(getenv('QA_WORKSPACE'));
$app->get(WorkspaceScope::class)->within($ws, function () use ($app, $ws) {
    $ctx = $app->get(WebinarLiveSessions::class)->resolveInternalRelayContext(getenv('QA_WEBINAR'), true, '');
    if (!$ctx || !$ctx['workspace']->getId()->equals($ws) || $ctx['webinar']['status'] !== 'draft'
        || $ctx['webinar']['agent_mode'] !== 'webinar' || !str_starts_with($ctx['webinar']['title'], 'Atlas ')
        || !$ctx['webinar']['deck_kb_item_id']) {
        throw new RuntimeException('Brouillon Atlas avec PDF requis dans cet espace.');
    }
    $ctx['rehearsal_id'] = getenv('QA_RUN');
    $relay = $app->get(WebinarRelayClient::class);
    foreach (['Ana', 'Lou'] as $person) {
        $ctx['participant_name'] = $person;
        $paths[] = $relay->issueJoinTicket($ctx, 'attendee', 300)['ws_path'];
    }
    echo json_encode($paths, JSON_THROW_ON_ERROR);
});
`;
const ticketPaths = JSON.parse(execFileSync('docker', [
    'exec','-i','-e','QA_WORKSPACE','-e','QA_WEBINAR','-e','QA_RUN=' + run, 'agent_formation_app','php'
], {input: bootstrap, encoding:'utf8'}));
assert.equal(ticketPaths.length, 2);
const start = performance.now();
const elapsed = () => Math.round(performance.now() - start);
const events = [];
function log(event, value) {
    events.push({ms:elapsed(), event, value});
    console.log(elapsed(), event, value);
}
let busy = null;
let error;
const queue = [];
const grants = [];
const users = [];
const received = [[], []];
const audio = [[], []];
const connected = new Set();
let sessionCount = 0;
let queuedTogether = false;
let finished = false;
let lastRelease = 0;
function send(i, type) { clients[i].send(JSON.stringify({type})); }
async function speak(i) {
    assert.equal(busy, null);
    busy = i;
    grants.push(i);
    const data = tracks[i];
    const t = performance.now();
    // Also send one frame from the waiting peer. It must never be heard.
    if (grants.length === 1) clients[1-i].send(Buffer.concat([Buffer.from([2]), Buffer.alloc(960, 4)]));
    for (let pos = 0; pos < data.length; pos += 960) {
        clients[i].send(Buffer.concat([Buffer.from([2]), data.subarray(pos,pos+960)]));
        await delay(Math.max(0, t + (pos+960)/48 - performance.now()));
    }
    send(i,'floor_release');
    lastRelease = elapsed();
}
const clients = ticketPaths.map((path,i) => {
    assert.ok(path.startsWith('/live-webinar/ws/') && path.includes('_rehearsal_' + run + '?'));
    const s = new WebSocket('ws://127.0.0.1:8000' + path);
    s.binaryType = 'arraybuffer';
    s.onerror = () => { error = 'Connexion au relais impossible'; };
    s.onclose = () => { if (!finished) error = 'Déconnexion pendant la répétition'; };
    s.onmessage = ({data}) => {
        if (typeof data !== 'string') {
            const frame = Buffer.from(data);
            if (frame[0] === 1) audio[i].push(frame.subarray(1));
            if (frame[0] === 2) received[i].push(frame.subarray(1));
            return;
        }
        const m = JSON.parse(data);
        if (m.type === 'room_snapshot') users.push(m.participant_id);
        if (m.live_status === 'error') error = 'Hôte en erreur';
        if (m.live_status === 'live') connected.add(i);
        if (m.host_session_count) sessionCount = Math.max(sessionCount,m.host_session_count);
        if (m.type === 'floor_state' && m.floor.active_speaker && m.floor.queue.length) queuedTogether = true;
        if (m.type === 'floor_granted') {
            log('parole',i);
            speak(i).catch(e => { error = e.message; });
        }
        if (m.type === 'floor_ended') {
            log('fin',i + '/' + m.reason);
            if (busy !== i || m.reason !== 'released') error = 'Micro coupé prématurément';
            busy = null;
            queue.push(i);
        }
        if (m.type === 'guardrail_notice') error = m.code;
        if (i === 0 && m.type === 'transcript_turn') log(m.turn.author_name, m.turn.content);
        if (i === 0 && m.type === 'stage_command') log('scène',m.command?.page);
    };
    return s;
});
try {
    while (elapsed()<32000 && connected.size<2 && !error) await delay(100);
    if (error) throw new Error(error);
    assert.equal(connected.size,2);
    assert.equal(new Set(users).size,2);
    log('session',sessionCount);
    await delay(4000);
    clients.forEach((s,i) => send(i,'hand_raise'));
    while (elapsed()<110000 && !error && (queue.length<2 || elapsed() - lastRelease<20000)) await delay(200);
    if (error) throw new Error(error);
    assert.equal(sessionCount,1);
    assert.ok(queuedTogether);
    assert.deepEqual([...grants].sort(),[0,1]);
    assert.deepEqual(queue,grants);
    for (const i of [0,1]) {
        assert.ok(Buffer.concat(received[i]).equals(tracks[1-i]), 'Trame non autorisée ou audio participant incomplet');
    }
    const x = Buffer.concat(audio[0]);
    const y = Buffer.concat(audio[1]);
    assert.ok(x.length>48000 && x.subarray(0,Math.min(x.length,y.length)).equals(y.subarray(0,Math.min(x.length,y.length))) && Math.abs(x.length-y.length) <= 4096);
    log('audio commun, secondes',Math.min(x.length,y.length)/48000);
} finally {
    finished = true;
    clients.forEach(s=>s.close());
    writeFileSync(output+'.pcm',Buffer.concat(audio[0]));
    writeFileSync(output+'.json',JSON.stringify({run,events},null,2));
}
