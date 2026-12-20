// Offline regression test on the compiled application. Requires FFmpeg and Chrome.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { setTimeout as elapsed } from 'node:timers/promises';
import { mkdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { chromium } from '@playwright/test';
import { CONVERSATION_DETAIL } from './app-fixtures.mjs';
import { startServer } from './visual-design-system.mjs';

const out = process.env.ATLAS_SCREENSHOTS;
if (out) mkdirSync(out, { recursive: true });
const input = process.env.ATLAS_PLAYBACK_FILE;
const stream = execFileSync('ffmpeg', ['-v', 'error', '-nostdin',
    ...(input ? ['-i', input] : ['-f', 'lavfi', '-i', 'color=c=RoyalBlue:s=640x360:r=24']),
    '-t', '8', '-an', '-c:v', 'libx264', '-g', '24', '-pix_fmt', 'yuv420p', '-f', 'mpegts', 'pipe:1'],
    { maxBuffer: 32 * 1024 * 1024, windowsHide: true });
const { server, baseUrl } = await startServer();
const errors = [];
let browser;

// Optional test with actual media and signed links. All secrets stay in memory.
function actualStream() {
    for (const key of ['QA_WORKSPACE', 'ATLAS_FILM']) {
        if (!/^[a-f0-9-]{36}$/.test(process.env[key] || '')) throw Error('Missing ' + key);
    }
    const body = execFileSync('docker', ['exec', '-i', '-e', 'QA_WORKSPACE', '-e', 'ATLAS_FILM', '-e', 'ATLAS_PLAYBACK_MODE=soak',
        'agent_formation_app', 'php'], {windowsHide: true, input: readFileSync(new URL('../../../docs/recette-demobox/atlas-hls.php', import.meta.url))});
    try { return JSON.parse(body); } catch { throw Error('Playlist unavailable'); }
}

async function check(mode) {
    const page = await browser.newPage({ viewport: {width: 1350, height: 945} });
    page.setDefaultTimeout(10500);
    page.on('pageerror', error => errors.push(error.message));
    const id = 'atlas-player-' + mode;
    const title = 'Atlas ' + mode;
    const root = '**/conversations/' + id;
    const detail = { ...structuredClone(CONVERSATION_DETAIL), id };
    const video = { id, title, status: 'ready' };
    const master = '/atlas-stream/main';
    const meta = { ...video, master_url: master, subtitles_url: '/atlas-stream/subtitles',
        chapters: [{step: 1, title: 'Trouver le bon horaire', start_ms: 0, end_ms: mode === 'outage' ? 4000 : 8000},
            ...(mode === 'outage' ? [{step: 2, title: 'Choisir une séance', start_ms: 4000, end_ms: 8000}] : [])],
        montage_version: 1, captions: {shown: true, position: 'bottom', size_px: 48, plate: 'dark', color: 'white'} };
    const actual = mode === 'soak';
    let source = actual ? actualStream() : null;
    if (actual && process.env.ATLAS_EXPECTED_VTT) {
        const normalise = text => text.replaceAll('\r\n', '\n').trim();
        const original = readFileSync(process.env.ATLAS_EXPECTED_VTT, 'utf8');
        assert.ok(normalise(original) === normalise(source.subtitles), 'The service changed the studio cues');
    }
    let failed = false;
    let previousUrl;
    let rotations = 0;
    if (actual) page.on('response', response => {
        if (response.ok() && new URL(response.url()).pathname.endsWith('.ts')) files++;
    });
    let playlists = 0;
    let files = 0;
    let subtitles = 0;
    const gate = Promise.withResolvers();
    await page.route(root, r => r.fulfill({ json: detail }));
    await page.route(root + '/request', r => r.fulfill({ json: { data: { id, prompt: title, status: 'completed', version: 1, video } } }));
    await page.route('**/media/' + id, r => r.fulfill({ json: { data: meta } }));
    await page.route('**/assets/hls-*.js', async r => {
        // Browser can fetch its native VTT before the lazy HLS chunk arrives.
        if (mode === 'cold') await gate.promise;
        await r.continue();
    });
    await page.route('**/atlas-stream/**', r => {
        const name = new URL(r.request().url()).pathname.split('/').pop();
        if (actual) {
            if (failed) return r.abort('internetdisconnected');
            if (name === 'subtitles') {
                subtitles++;
                return r.fulfill({contentType: 'text/vtt; charset=utf-8', body: source.subtitles});
            }
            if (name === 'key') return r.fulfill({contentType: 'application/octet-stream', body: Buffer.from(source.key, 'base64')});
            if (name === 'main' && playlists++) source = actualStream();
            const data = name === 'main' ? source.main : source.tracks[name];
            if (typeof data !== 'string') return r.fulfill({status: 404});
            const firstUrl = data.split('\n').find(line => /^https?:/.test(line));
            if (firstUrl) {
                if (previousUrl && firstUrl !== previousUrl) rotations++;
                previousUrl = firstUrl;
            }
            return r.fulfill({contentType: 'application/vnd.apple.mpegurl', body: data});
        }
        if (name === 'subtitles') {
            subtitles++;
            return r.fulfill({ contentType: 'text/vtt; charset=utf-8', body:
                'WEBVTT\n\n00:00:00.200 --> 00:00:03.900\nDirection Port\n\n00:00:04.000 --> 00:00:07.900\nDescendez à Théâtre\n' });
        }
        if (failed) return r.fulfill({status: 403, body: 'Expired'});
        if (name === 'part.ts') {
            files++;
            return r.fulfill({contentType: 'video/mp2t', body: stream});
        }
        if (name === 'main') playlists++;
        return r.fulfill({contentType: 'application/vnd.apple.mpegurl', body: name === 'main'
            ? '#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=1800000\nlevel\n'
            : '#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:8\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXTINF:8,\npart.ts\n#EXT-X-ENDLIST\n'});
    });
    await page.addInitScript(() => {
        const interval = window.setInterval;
        window.setInterval = (fn, ms, ...args) => {
            if (ms === 240000) window.refreshAtlasLinks = fn;
            return interval(fn, ms, ...args);
        };
    });
    const selector = '.video-stage video';
    const player = page.locator(selector).last();
    const state = () => player.evaluate(el => ({
        cues: el.textTracks[0]?.cues?.length, active: el.textTracks[0]?.activeCues?.[0]?.text,
        mode: el.textTracks[0]?.mode, time: el.currentTime, paused: el.paused,
    }));
    const ready = async () => {
        await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1)?.readyState >= 2, selector);
    };
    try {
        await page.goto(baseUrl + '/app/chat/' + id, {waitUntil: 'domcontentloaded'});
        await player.waitFor();
        if (mode === 'cold') {
            await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1)?.textTracks[0]?.cues?.length === 2, selector);
            gate.resolve();
        }
        await ready();
        const inPicture = page.locator('.video-stage').last().getByTestId('video-current-step');
        assert.equal(await inPicture.count(), mode === 'outage' ? 1 : 0, 'A single chapter has no navigation to overlay');
        assert.ok(await page.getByText('Trouver le bon horaire', { exact: true }).count() >= 1, 'The chapter must remain available');
        if (actual) {
            await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1)?.textTracks[0]?.cues?.length >= 2, selector);
        }
        // Some real films open with a silent establishing shot. Pause on a cue, not in that silence.
        const nextCue = await player.evaluate((el, actual) => {
            const [first, second] = el.textTracks[0].cues;
            el.currentTime = actual && !(first.startTime <= 1.75 && first.endTime > 1.75)
                ? (first.startTime + first.endTime) / 2 : 1.75;
            return actual ? (second.startTime + second.endTime) / 2 : null;
        }, actual);
        await page.waitForFunction(s => ![...document.querySelectorAll(s)].at(-1).seeking, selector);
        const first = await state();
        console.log(mode, first);
        assert.equal(first.cues, actual ? source.subtitles.split('-->').length - 1 : 2, 'HLS removed the native subtitles');
        assert.equal(first.mode, 'showing');
        if (actual) assert.ok(first.active?.length > 0);
        else assert.equal(first.active, 'Direction Port');
        const captions = page.locator('.video-stage').last().getByRole('button', {name: 'Sous-titres'});
        await captions.click();
        await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1).textTracks[0].mode === 'hidden', selector);
        await captions.click();
        if (out) {
            await player.screenshot({path: path.join(out, 'subtitles-' + mode + '.png')});
            await page.locator('.video-stage').last().screenshot({path: path.join(out, 'controls-' + mode + '.png')});
        }
        if (actual) {
            assert.ok(files > 0);
            assert.equal(source.ttl, 300);
            await player.evaluate(el => { el.playbackRate = 1.25; });
            const slept = Date.now();
            const delay = process.env.ATLAS_QUICK ? 15000 : 1000 * (source.ttl + 15);
            console.log('HLS ready. Offline for', delay / 1000, 's');
            failed = true;
            await page.context().setOffline(true);
            if (process.env.ATLAS_QUICK) await page.evaluate(() => window.refreshAtlasLinks());
            await elapsed(delay);
            const interrupted = await page.getByTestId('video-retry').last().isVisible();
            failed = false;
            await page.context().setOffline(false);
            await page.waitForFunction(s => {
                const el = [...document.querySelectorAll(s)].at(-1);
                return !document.querySelector('[data-testid=video-retry]') && el?.readyState >= 2 && !el.seeking && el.currentTime > 1.4;
            }, selector, {timeout: 30000});
            const after = await state();
            console.log('restored', (Date.now() - slept) / 1000, 's', {interrupted, playlists, rotations, files, subtitles}, after);
            assert.equal(interrupted, true);
            assert.ok(rotations >= 1 && playlists >= 2);
            assert.equal(after.active, first.active);
            assert.ok(after.paused && Math.abs(after.time - first.time) < 0.25);
            assert.equal(await player.evaluate(el => el.playbackRate), 1.25);
            await page.locator('.video-stage').last().getByRole('button', {name: 'Lire', exact: true}).first().click();
            await page.waitForFunction(([s, at]) => [...document.querySelectorAll(s)].at(-1)?.currentTime > at, [selector, nextCue]);
            const later = await state();
            assert.ok(later.active && later.active !== first.active, 'Next caption is missing');
            assert.equal(later.cues, first.cues);
            assert.equal(later.mode, 'showing');
            if (out) await player.screenshot({path: path.join(out, 'after-outage.png')});
            assert.equal(subtitles, 1, 'A valid caption track should survive the outage');
            await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1)?.ended, selector, {timeout: 30000});
            console.log('Playback to end OK');
            return;
        }
        failed = mode === 'outage';
        const refetch = page.waitForResponse(r => r.url().endsWith(master));
        await page.evaluate(() => window.refreshAtlasLinks());
        await refetch;
        if (failed) {
            await page.getByTestId('video-retry').last().waitFor();
            failed = false;
            await page.getByTestId('video-retry').last().click();
        }
        await page.waitForFunction(s => {
            const el = [...document.querySelectorAll(s)].at(-1);
            return el?.readyState >= 2 && !el.seeking && el.currentTime > 1.5;
        }, selector);
        const after = await state();
        assert.equal(subtitles, 1, 'Replacing a valid track leaves the active cue stale in Chromium');
        assert.equal(after.cues, 2, 'VTT lost on playlist renewal');
        assert.equal(after.active, first.active);
        assert.equal(after.paused, true);
        assert.ok(Math.abs(first.time - after.time) < 0.25);
        await player.evaluate(el => { el.currentTime = 5.1; });
        await page.waitForFunction(s => [...document.querySelectorAll(s)].at(-1).textTracks[0]?.activeCues?.[0]?.text === 'Descendez à Théâtre', selector);
        console.log(mode, 'OK', {playlists, files, subtitles});
    } finally {
        gate.resolve();
        await page.close();
    }
}

try {
    browser = await chromium.launch({executablePath: process.env.CHROME_PATH || (process.platform === 'win32'
        ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined)});
    for (const mode of process.env.ATLAS_PLAYBACK_MODE?.split(',') ?? ['cold', 'outage']) await check(mode);
    assert.deepEqual(errors, []);
} finally {
    await browser?.close();
    server.close();
}
