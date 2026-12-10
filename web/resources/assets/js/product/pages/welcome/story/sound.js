// sound.js — voice-over and foley of the scroll hero, produced with Lemo-Opuscar (scripts/landing_voice.py, scripts/landing_sfx.py).
//
// The visitor's scroll leads, the voice keeps pace with it:
// - each line owns a beat of story time [t0, t1] (voice/voice.json) and only the scroll starts it: the voice never says
//   what the visitor has not scrolled to;
// - while a line plays, the picture follows the scroll but never runs more than LEAD ahead of the words; when the
//   visitor pushes further, the voice speaks faster (up to FAST, pitch kept) to keep up; when the visitor stops, the
//   picture follows the voice to the end of the line, each key word on its action;
// - a line is never cut by scrolling on: the next beat starts at its end (the one after it, or the beat the scroll has
//   reached when it is far ahead; lines marked 'keep', the opening, are never skipped);
// - scrolling back above a beat silences it and lets it play again; with the sound off, the scroll drives the picture.
// On by default: browsers let a page make sound only after a click, a touch or a key (a wheel does not count), so the
// sound starts at the visitor's first gesture outside the form, and the button turns it off.
import voiceIndex from './voice/voice.json';
import sprite from './voice/sfx.json';
import spriteUrl from './voice/sfx.mp3?url';

const FILES = import.meta.glob('./voice/*/*.mp3', { eager: true, query: '?url', import: 'default' });
// the visitor's choice, shared by the hero and the production episodes (useEpisode.js) through one event.
// It is not remembered: every arrival starts with the sound on (decided on 04/12/2026), « off » lasts for the page.
let choice = true;
export const SOUND_EVENT = 'landing-sound';
export const soundOn = () => choice;
export const write = (v) => {
    choice = v !== 'off';
    window.dispatchEvent(new CustomEvent(SOUND_EVENT));
};
/** True once the visitor has clicked, touched or typed: before that, browsers keep every page silent. */
export const pageActivated = () => navigator.userActivation?.hasBeenActive ?? false;

// the story's foley, in story time (hero.js); the typing follows the ease-out of the prompt
const typing = Array.from({ length: 18 }, (_, i) => ({ t: 0.15 + 1.2 * (1 - Math.cbrt(1 - (i + 1) / 18)), s: `key${i % 6}` }));
export const EVENTS = [
    { t: -2.2, s: 'whoosh' }, // the welcome steps aside
    // the opening (hero.js sceneIntro): the team arrives, nobody knows the software, the weeks go by, the manager does it all
    ...[0, 1, 2, 3].map((k) => ({ t: -1.9 + k * 0.04, s: `land${k % 3}` })), { t: -1.6, s: 'shimmer' },
    ...[0, 1, 2, 3].map((k) => ({ t: -1.52 + k * 0.05, s: `tap${k}` })),
    ...[-1.2, -1.12, -0.85, -0.6, -0.35].map((t, k) => ({ t, s: `tick${k % 4}` })),
    { t: -0.99, s: 'whoosh' }, { t: -0.88, s: 'mouse' }, { t: -0.62, s: 'whoosh' },
    ...Array.from({ length: 8 }, (_, i) => ({ t: -0.36 + i * 0.03, s: `key${i % 6}` })), { t: -0.16, s: 'whooshLong' },
    ...typing,
    { t: 1.62, s: 'press' }, { t: 1.8, s: 'whoosh' }, { t: 2.2, s: 'shimmer' },
    ...[2.8, 3.3, 3.8, 4.3].flatMap((c, k) => [{ t: c, s: 'mouse' }, { t: c + 0.03, s: `tap${k}` }]),
    { t: 3.92, s: 'tick2' }, { t: 4.6, s: 'whoosh' }, { t: 5.0, s: 'tick0' },
    { t: 6.6, s: 'whooshLong' }, { t: 7.25, s: 'land0' }, { t: 7.45, s: 'land1' }, { t: 7.65, s: 'land2' },
    { t: 8.5, s: 'whoosh' }, ...[8.72, 8.8, 8.88, 8.96].map((t, k) => ({ t, s: `tick${k}` })),
    { t: 9.35, s: 'chime' },
].sort((a, b) => a.t - b.t);

export const along = (map, x) => { // audio time → story time, along the key words of a line
    if (x <= map[0][0]) return map[0][1];
    for (let i = 1; i < map.length; i++) {
        const [a, ta] = map[i - 1], [b, tb] = map[i];
        if (x <= b) return ta + ((tb - ta) * (x - a)) / (b - a || 1);
    }
    return map[map.length - 1][1];
};

const JUMP = 1.2; // story time between the next line and the scroll beyond which the voice skips to where the scroll is
/** Which line comes next: the one after `last`, or the one the scroll has reached when it is far ahead; a 'keep' line is skipped only by a jump far beyond the opening. */
export function nextBeat(lines, last, goal) {
    const reached = lines.findLastIndex((l) => l.t0 <= goal);
    if (reached <= last) return -1;
    const next = lines[last + 1];
    // the opening is told in full while the visitor is around it; one who jumps far beyond (a link, a fling) is not held back
    const lastKeep = lines.findLastIndex((l) => l.keep);
    if (next.keep && lines[reached].t0 <= lines[lastKeep].t1 + JUMP) return last + 1;
    return lines[reached].t0 - next.t0 >= JUMP ? reached : last + 1;
}

export const LEAD = 0.12; // story time the picture may run ahead of the words
const FAST = 1.5; // fastest the voice speaks to keep up with the scroll (the browser keeps the pitch)
/** Playback rate for a scroll that is `push` story time ahead of what the picture may show. */
export const rateFor = (push) => 1 + (FAST - 1) * Math.min(1, Math.max(0, push) / 0.5);
/** Where the picture goes while a line plays: with the scroll, never behind the voice nor more than LEAD ahead of it. */
export const pictureFor = (goal, voice) => Math.min(Math.max(goal, voice), voice + LEAD);

export function createStorySound(lang) {
    const lines = voiceIndex[lang] || voiceIndex.en || [];
    let ctx = null, sfx = null, room = null, roomGain = null, sprites = null, loading = null, voices = [];
    let pref = soundOn(), running = false, visible = true, disposed = false;
    let playing = null; // { i, el }
    let last = -1; // index of the last line played (or skipped)
    let held = -Infinity; // story time the last finished line reached: the picture stays there until the scroll goes on
    let lastGoal = lines[0]?.t0 ?? 0, lastT = lastGoal;
    const subs = new Set();
    const status = () => (!pref ? 'off' : running ? 'on' : 'waiting');
    const emit = () => subs.forEach((f) => f(status()));

    // the lines are media elements: preload='none' so arrival on `/` never fires 14 concurrent MP3 downloads;
    // lines are warmed one step ahead only once the visitor activates audio.
    function makeVoices() {
        voices = lines.map((l) => {
            const el = new Audio(FILES[`./voice/${lang}/${l.id}.mp3`]);
            el.preload = 'none';
            el.preservesPitch = true;
            return el;
        });
    }
    // inside the first gesture: unlock only the first element (never trigger all 14 downloads at once)
    function unlock() {
        const first = voices[0];
        if (!first) return Promise.resolve();
        first.preload = 'auto';
        first.muted = true;
        return first.play()
            .then(() => { first.pause(); first.currentTime = 0; })
            .catch(() => {})
            .finally(() => { first.muted = false; });
    }
    async function load() {
        ctx = new AudioContext();
        const bus = ctx.createDynamicsCompressor(); bus.connect(ctx.destination);
        sfx = ctx.createGain(); sfx.gain.value = 0.45; sfx.connect(bus);
        roomGain = ctx.createGain(); roomGain.gain.value = 0; roomGain.connect(bus);
        const buf = await (await fetch(spriteUrl)).arrayBuffer();
        if (disposed) return;
        sprites = await ctx.decodeAudioData(buf);
        if (disposed) return;
        room = ctx.createBufferSource(); room.buffer = sprites; room.loop = true;
        const [rs, rd] = sprite.room; room.loopStart = rs; room.loopEnd = rs + rd;
        room.connect(roomGain); room.start(0, rs);
    }
    // hook: start the first line even above its beat (a click at the top); on arrival without a gesture, wait for the scroll
    async function enable(hook = true) {
        if (!pref || disposed) return;
        if (!voices.length) makeVoices();
        const unlocking = unlock();
        loading ??= load();
        await ctx?.resume(); // inside the gesture: unlocks the context
        await Promise.all([loading, unlocking]);
        if (disposed || !ctx) return;
        running = ctx.state === 'running';
        if (running) {
            // the beat the visitor is in starts now (at the top, the hook); one already behind the picture is left out
            let i = nextBeat(lines, -1, lastGoal);
            if (i < 0 && hook && lines.length && lastGoal < lines[0].t0) i = 0;
            if (i >= 0 && lastGoal <= lines[i].t1) { last = i - 1; startLine(i); } else last = i;
            ambience();
        }
        emit();
    }
    // the first gesture anywhere on the story (outside navigation, links, form controls and the sound button) turns the sound on
    const gesture = (e) => {
        if (!pref || running || disposed) return;
        if (e.target instanceof Element && e.target.closest('a, header, nav, footer, textarea, input, select, [contenteditable="true"], [data-testid="landing-hero-sound"], [data-story-start]')) return;
        enable();
    };
    const EVENTS_IN = ['pointerdown', 'keydown', 'touchend'];
    EVENTS_IN.forEach((e) => window.addEventListener(e, gesture, { capture: true, passive: true }));
    // the choice changed elsewhere (the episodes' button): follow it
    const follow = () => {
        if (disposed) return;
        const on = soundOn();
        if (on === pref) return;
        pref = on;
        if (!on) { running = false; stopVoice(); held = -Infinity; roomGain?.gain.setTargetAtTime(0, ctx.currentTime, 0.1); setTimeout(() => ctx?.suspend(), 300); }
        else if (navigator.userActivation?.hasBeenActive) enable(false);
        emit();
    };
    window.addEventListener(SOUND_EVENT, follow);
    // Never auto-fetch 15 audio files on initial page arrival: wait for the visitor's first real gesture
    // so HTML/CSS/JS chunks and `/api/public/pricing` are never starved on slower links.

    function ambience() {
        if (!roomGain) return;
        const on = running && visible && lastT < 10;
        roomGain.gain.setTargetAtTime(on ? 0.09 : 0, ctx.currentTime, on ? 0.6 : 0.25);
    }
    function play(name) {
        const s = sprite[name]; if (!s || !sprites) return;
        const src = ctx.createBufferSource(); src.buffer = sprites; src.connect(sfx); src.start(ctx.currentTime + 0.01, s[0], s[1]);
    }
    const duck = (on) => sfx?.gain.setTargetAtTime(on ? 0.28 : 0.45, ctx.currentTime, on ? 0.08 : 0.2); // foley steps back under the voice
    function stopVoice() {
        if (!playing) return;
        const { el } = playing; playing = null;
        let k = 4; const id = setInterval(() => { el.volume = Math.max(0, el.volume - 0.25); if (--k <= 0) { clearInterval(id); el.pause(); } }, 15);
        duck(false);
    }
    function startLine(i) {
        stopVoice();
        last = i;
        const l = lines[i], el = voices[i]; if (!el) return;
        el.preload = 'auto';
        if (voices[i + 1]) voices[i + 1].preload = 'auto';
        el.onended = null; el.pause(); el.currentTime = 0; el.playbackRate = 1; el.volume = 1;
        el.play().catch(() => {});
        duck(true);
        const me = { i, el };
        el.onended = () => {
            if (playing !== me) return;
            playing = null;
            held = l.map[l.map.length - 1][1];
            duck(false);
            const n = visible ? nextBeat(lines, last, lastGoal) : -1; // the scroll went on meanwhile: its beat starts now
            if (n >= 0) startLine(n);
        };
        playing = me;
    }

    return {
        subscribe(f) { subs.add(f); f(status()); return () => subs.delete(f); },
        async toggle() {
            if (pref && running) {
                pref = false; running = false; write('off');
                stopVoice(); held = -Infinity;
                roomGain?.gain.setTargetAtTime(0, ctx.currentTime, 0.1); setTimeout(() => ctx?.suspend(), 300);
                emit();
                return;
            }
            pref = true; write(null);
            await enable();
        },
        /** « Listen to the story »: turns the sound on if needed and tells the story from its first line. */
        async begin() {
            if (!pref || !running) { pref = true; write(null); await enable(true); return; }
            if (!playing && last < 0 && lastGoal <= lines[0].t1) startLine(0);
        },
        /** Story time of the words being said, or null when the voice is silent. */
        get voiceAt() { return running && playing ? along(lines[playing.i].map, playing.el.currentTime) : null; },
        /** Where the next line starts (Infinity after the last one); the film waits there for the voice. */
        get nextT0() { return pref ? (lines[last + 1]?.t0 ?? Infinity) : Infinity; },
        /** True while a line plays: the picture may move faster than a scroll would, to stay with the voice. */
        get driving() { return running && !!playing; },
        /** Story time the last line reached while the scroll stayed behind (-Infinity when the scroll is with the story). */
        get ahead() { return running && !playing && held > lastGoal ? held : -Infinity; },
        /** True when the voice has said its line and waits for the visitor to scroll on. */
        get waiting() { return running && !playing && last >= 0 && last < lines.length - 1 && lastGoal < lines[last + 1].t0; },
        /**
         * Each frame: goal = the story time the scroll asks for, t = the story time shown.
         * Returns the story time the picture goes to.
         */
        update(goal, t) {
            let target = goal;
            if (running) {
                if (goal < lastGoal) { // going back rewinds; a beat scrolled above is silenced, and can play again
                    held = -Infinity;
                    if (playing && goal < lines[playing.i].t0 - 0.01) stopVoice();
                    if (!playing) last = Math.min(last, lines.findLastIndex((l) => l.t0 <= goal));
                } else if (!playing) {
                    const n = nextBeat(lines, last, goal);
                    if (n >= 0) startLine(n);
                }
                if (playing) {
                    const v = along(lines[playing.i].map, playing.el.currentTime);
                    target = pictureFor(goal, v);
                    const r = rateFor(goal - v - LEAD);
                    if (Math.abs(r - playing.el.playbackRate) > 0.05) playing.el.playbackRate = r;
                } else if (held > goal) target = held; // the voice went further than the scroll: the picture stays with it
                // foley follows the picture, not when it catches up in one rush
                if (t > lastT && t - lastT < 0.15) EVENTS.forEach((e) => { if (e.t > lastT && e.t <= t) play(e.s); });
            }
            lastGoal = goal;
            lastT = t;
            ambience();
            return target;
        },
        setVisible(v) {
            visible = v;
            if (!v && ctx) { stopVoice(); held = -Infinity; }
            ambience();
        },
        dispose() {
            disposed = true;
            running = false;
            EVENTS_IN.forEach((e) => window.removeEventListener(e, gesture, { capture: true }));
            window.removeEventListener(SOUND_EVENT, follow);
            stopVoice();
            voices.forEach((el) => { el.pause(); el.removeAttribute('src'); });
            ctx?.close();
        },
    };
}
