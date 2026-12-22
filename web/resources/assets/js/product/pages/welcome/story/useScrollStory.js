// Drives the hero story (hero.js) from the scroll: sizes the canvas to the pinned stage, follows the theme,
// and moves the HTML parts (prompt form, chapter label, rail, closing line) with the same t.
import { useEffect, useRef, useState } from 'react';
import { __ } from '../../../../base/translate';
import * as E from './engine';
import { DUR, START, render, setMode, setText } from './hero';
import { eio, eo, seg } from './lib';
import { createStorySound } from './sound';
import voiceIndex from './voice/voice.json';

export const storyText = () => ({
    chapters: [__('You ask'), __('The agent works on your computer'), __('It records and explains'), __('You get'), __('Your teams learn')],
    prompt: __('Record a 2-minute tutorial: create a credit note in our ERP, with voice-over.'),
    app: __('ERP — Credit notes'),
    button: __('Create a credit note'),
    confirm: __('Confirm'),
    step: __('Step'),
    subs: [__('Open the Sales menu'), __('Choose the invoice'), __('Click “Create a credit note”'), __('Confirm the amount')],
    products: [__('Tutorial video'), __('PDF guide'), __('Course with quiz'), __('Animated capsule')],
    course: __('Create a credit note in the ERP'),
    meta: __('4 formats · 6 min'),
    certificate: __('Certificate'),
    end: [__('One sentence.'), __('A trained team.')],
    pain: [__('Film it'), __('Edit it'), __('Write it up')],
    week: __('Week'),
    newApp: __('New software'),
    welcome: {
        eyebrow: __('For teams who train on software'),
        title: [__('Your software tutorials,'), __('filmed by an AI.')],
        sub: __('No shoot, no editing: describe the task, the agent opens your software, films it and writes the guide.'),
        story: __('Watch the story (30 s)'),
    },
    deliverables: [__('Video with voice-over'), __('PDF guide'), __('Validation quiz'), __('Chapters and subtitles')],
    slowly: __('Scroll slowly'),
    slower: __('Slower, to follow the story'),
    takeOver: __('Scroll to take over'),
    continue: __('Continue'),
    scroll: __('Scroll'),
    alt: __('A typed request becomes a tutorial video, a PDF guide, a course with quiz and an animated capsule, then a trained team.'),
});

const CH = [0, 2.2, 4.6, 6.6, 8.4];
// Scroll → story time. Each row: [t from, t to, share of the scroll]; a row where t stays put is a hold.
// The voice sets the plan (voice/voice.json): each line gets as much scroll as it lasts, cut at its key words, so that
// at a reading pace the scroll, the picture and the words arrive together; sound.js keeps them together at any pace.
// The story starts at START: the opening (training takes weeks) is told before the request writes itself.
const SCROLL_PER_SECOND = 0.42; // share of the scroll for one second of voice
const MIN_LINE = 1.0; // seconds of scroll every line gets at least
const planFor = (lines) => {
    const rows = [[START, START, 0.3]]; // the hero as it is
    let at = START;
    for (const l of lines) {
        if (l.t0 > at) rows.push([at, l.t0, at === START ? 0.6 : (l.t0 - at) * 0.9]); // no voice here: the picture alone (first: the welcome leaves)
        const stretch = Math.max(1, MIN_LINE / l.dur);
        for (let i = 1; i < l.map.length; i++) {
            const [a, ta] = l.map[i - 1], [b, tb] = l.map[i];
            rows.push([ta, tb, (b - a) * SCROLL_PER_SECOND * stretch]);
        }
        at = Math.max(at, l.map[l.map.length - 1][1]);
    }
    if (at < DUR) rows.push([at, DUR, (DUR - at) * 0.9]);
    rows.push([DUR, DUR, 0.6]); // hold: the end, before the page moves on
    return rows;
};
// story time → share of the scroll (the inverse of timeAlong), to bring the page to where the story is
const shareFor = (plan, T) => {
    const total = plan.reduce((n, [, , w]) => n + w, 0);
    let acc = 0;
    for (const [a, b, w] of plan) {
        if (b > a && T >= a && T <= b) return (acc + (w * (T - a)) / (b - a)) / total;
        acc += w;
    }
    return T <= plan[0][0] ? 0 : 1;
};
const timeAlong = (plan) => {
    const total = plan.reduce((n, [, , w]) => n + w, 0);
    return (u) => {
        let x = u * total;
        for (const [a, b, w] of plan) {
            if (x <= w) return a + (b - a) * (x / (w || 1));
            x -= w;
        }
        return DUR;
    };
};
const FILM_GAP = 0.7; // story units per second where the film plays without voice (the welcome leaving, the pull-out)
const CUT = 2.5; // story units between the picture and the scroll beyond which the picture cuts to it
const MAX_SPEED = 2.2; // story units per second: a fast flick still plays at a readable pace
const STILL = [0, 4.45, 6.3, 8.2, DUR]; // reduced motion: one settled frame per chapter
const chapterAt = (t) => Math.max(0, CH.filter((c) => t >= c).length - 1);

/** Palette from the theme tokens (--ds-*); the engine mixes colours as #rrggbb, so the canvas normalises #fff, rgb()… */
export function applyTheme(g) {
    E.setTheme(document.documentElement.dataset.mode === 'dark' ? 'dark' : 'light');
    const css = getComputedStyle(document.documentElement);
    const v = (n, d) => { const c = css.getPropertyValue(n).trim(); if (!c) return d; g.fillStyle = d; g.fillStyle = c; return g.fillStyle.startsWith('#') ? g.fillStyle : d; };
    const P = E.PAL;
    Object.assign(P, {
        bg0: v('--ds-surface-0', P.bg0), surf: v('--ds-surface-1', P.surf), surf2: v('--ds-surface-2', P.surf2),
        text: v('--ds-text-primary', P.text), dim: v('--ds-text-secondary', P.dim), mute: v('--ds-text-muted', P.mute),
        vig: 0, // canvases meet the page edge to edge
    });
}

/**
 * Sizes a canvas to its box: the design (dw × dh logical units) is contained, the logical size grows to the box's
 * aspect, and the backing store is sharp on dense screens. The engine is shared by every canvas of the page, so
 * use(view) must run before each render.
 */
export function measure(canvas, w, h, dw, dh, portraitW = 0) {
    const portrait = portraitW > 0 && w < h;
    const k = portrait ? w / portraitW : Math.min(w / dw, h / dh); // css px per logical unit
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const B = k * dpr * Math.min(1, 2400 / (w * dpr)); // ponytail: cap at 2400 device px wide, redraw cost grows with area
    const view = { W: w / k, H: h / k, B, portrait };
    canvas.width = Math.round(view.W * B);
    canvas.height = Math.round(view.H * B);
    return view;
}
export function use(view) {
    E.setSize(view.W, view.H);
    E.setBase(view.B);
}

/** Drives the hero; returns the sound status ('on' | 'waiting' for a first gesture | 'off') and its switch. */
export function useScrollStory(refs, { placeholder, typing }) {
    const live = useRef({ placeholder, typing });
    live.current = { placeholder, typing };
    const sound = useRef(null), filmStart = useRef(null);
    const lang = (document.documentElement.lang || 'en').toLowerCase().startsWith('fr') ? 'fr' : 'en';
    sound.current ??= createStorySound(lang);
    const [soundStatus, setSoundStatus] = useState('waiting');
    useEffect(() => sound.current.subscribe(setSoundStatus), []);

    useEffect(() => {
        const text = storyText();
        setText(text);
        setMode({ html: true });
        const section = refs.section.current, stage = refs.stage.current, canvas = refs.canvas.current;
        const label = refs.label.current, rail = refs.rail.current, hint = refs.hint.current;
        if (!section || !stage || !canvas || !label || !rail || !hint) return undefined;
        const g = canvas.getContext('2d');
        const reduce = matchMedia('(prefers-reduced-motion: reduce)');
        let disposed = false;
        let raf = 0, shown = -1, cur = null, chapter = -1, last = 0, view = null; // cur: null until the first frame, which starts where the page is
        // the page opens on the welcome: no scroll restored from a previous visit (unless a link aims at a section)
        const restoration = history.scrollRestoration;
        if (!location.hash) { history.scrollRestoration = 'manual'; window.scrollTo(0, 0); }
        const audio = sound.current;
        const plan = planFor(voiceIndex[lang] || voiceIndex.en), storyTime = timeAlong(plan);

        const theme = () => { if (disposed) return; applyTheme(g); shown = -1; };
        const fit = () => {
            if (disposed) return;
            const w = stage.clientWidth, h = stage.clientHeight;
            if (!w || !h) return;
            view = measure(canvas, w, h, 1920, 1080, 1240);
            shown = -1;
        };
        const progress = () => {
            const top = parseFloat(getComputedStyle(stage).top) || 0;
            const r = section.getBoundingClientRect();
            return Math.min(1, Math.max(0, (top - r.top) / (r.height - stage.offsetHeight)));
        };

        const dots = [...rail.children].slice(1);
        const hintText = hint.lastElementChild;
        const overlays = (t) => {
            const head = refs.head.current, welcome = refs.welcome.current, next = refs.next.current, endEl = refs.end.current;
            if (disposed || !head || !welcome || !next || !endEl) return;
            // the title and the form arrive once the opening is told, and leave when the request is sent
            const arrive = eo(seg(t, -0.12, 0.08)), out = seg(t, 1.7, 2.05);
            head.style.opacity = String(arrive * (1 - out));
            head.style.transform = out > 0 ? `translateY(${-eio(out) * 60}px) scale(${1 - 0.05 * out})` : arrive < 1 ? `translateY(${(1 - arrive) * 28}px)` : '';
            head.inert = arrive < 0.5 || out >= 0.5;
            label.style.opacity = rail.style.opacity = String(arrive);
            const leave = eio(seg(t, START + 0.02, START + 0.22)); // the welcome steps aside for the story
            welcome.style.opacity = String(1 - leave);
            welcome.style.transform = leave > 0 ? `translateY(${-leave * 40}px)` : '';
            welcome.inert = leave > 0.5;
            const ta = refs.textarea.current;
            if (ta) {
                const { placeholder: ph, typing: ty } = live.current;
                ta.placeholder = ty && t >= 0.15 ? text.prompt.slice(0, Math.round(text.prompt.length * eo(seg(t, 0.15, 1.35)))) : ph;
            }
            const press = Math.exp(-(((t - 1.62) / 0.07) ** 2));
            if (refs.submit.current) refs.submit.current.style.transform = press > 0.01 ? `scale(${1 - 0.08 * press})` : '';
            const c = chapterAt(t);
            if (c !== chapter) {
                chapter = c;
                label.children[0].textContent = `0${c + 1}`;
                label.children[2].textContent = text.chapters[c];
                dots.forEach((d, i) => {
                    d.style.background = i === c ? '#FA5D19' : i < c ? 'var(--ds-text-secondary)' : '';
                    d.style.borderColor = i === c ? '#FA5D19' : i < c ? 'var(--ds-text-secondary)' : '';
                    d.style.transform = i === c ? 'scale(1.35)' : '';
                });
            }
            const fin = t >= DUR - 0.08; // the story is over: the arrow leads on down the page
            next.style.opacity = fin ? '1' : '0';
            next.style.pointerEvents = fin ? 'auto' : 'none';
            next.tabIndex = fin ? 0 : -1;
            const end = eo(seg(t, 9.45, 9.85));
            endEl.style.opacity = String(end);
            endEl.style.transform = `translateY(${(1 - end) * 16}px)`;
        };

        // when a line has taken the story further than the scroll (the visitor stopped, or « Listen to the story » at
        // the top), the page glides to where the story is, once, so that the next scroll goes on from there
        const yFor = (T) => {
            const top = parseFloat(getComputedStyle(stage).top) || 0, r = section.getBoundingClientRect();
            return window.scrollY + r.top - top + shareFor(plan, T) * (r.height - stage.offsetHeight);
        };
        let aligned = -Infinity;
        const align = () => {
            const at = audio.ahead;
            if (film || at === -Infinity || at === aligned) return;
            aligned = at;
            const y = yFor(at - 0.01);
            if (y > window.scrollY + 2) window.scrollTo({ top: y, behavior: reduce.matches ? 'auto' : 'smooth' });
        };

        // « Listen to the story »: the whole story plays like a video. The voice is the clock, the picture between lines
        // moves at FILM_GAP, and the page scrolls with it; any wheel, touch or key gives the scroll back to the visitor.
        let film = false, filmT = 0, stuck = 0;
        filmStart.current = () => { film = true; filmT = Math.max(START, cur ?? START); stuck = 0; start(); };
        const takeOver = () => { film = false; };
        const TAKE = ['wheel', 'touchstart', 'keydown'];
        TAKE.forEach((e) => window.addEventListener(e, takeOver, { passive: true }));
        const filmFrame = (dt) => {
            const v = audio.voiceAt;
            if (v !== null) { filmT = Math.max(filmT, v); stuck = 0; } else {
                const wait = audio.nextT0; // the next line starts there: wait for the voice (not forever if it fails)
                const nx = Math.min(DUR, filmT + FILM_GAP * dt);
                if (nx >= wait && (stuck += dt) < 1.5) filmT = Math.max(filmT, wait); else filmT = nx;
            }
            window.scrollTo({ top: yFor(filmT), behavior: 'instant' });
            if (filmT >= DUR) film = false;
            return filmT;
        };
        // « scroll slowly »: on arrival, and again for a moment whenever the scroll runs ahead of the story
        let fastUntil = 0, hintState = '';
        const hinting = (t, goal, now) => {
            if (!film && goal - t > 0.3 && !reduce.matches) fastUntil = now + 1600;
            const fast = now < fastUntil, start = t < START + 0.3 || audio.waiting; // also while the voice waits for the scroll
            const state = film ? 'film' : fast && !start ? 'fast' : start ? 'start' : 'off';
            if (state === hintState) return;
            hintState = state;
            hint.style.opacity = state === 'off' ? '0' : '1';
            hintText.style.color = state === 'fast' ? '#FA5D19' : '';
            hintText.textContent = state === 'fast' ? text.slower : state === 'film' ? text.takeOver : text.slowly;
        };

        const frame = () => {
            if (disposed) return;
            const now = performance.now(), dt = last ? Math.min(0.05, (now - last) / 1000) : 0;
            last = now;
            const goal = film ? filmFrame(dt) : storyTime(progress());
            // with sound, the picture stays with the words of the line being said (sound.js)
            cur ??= goal;
            const target = audio.update(goal, cur);
            const step = (target - cur) * 0.2, cap = (audio.driving ? 4 * MAX_SPEED : MAX_SPEED) * dt;
            cur += Math.max(-cap, Math.min(cap, step));
            if (Math.abs(target - cur) < 0.002 || Math.abs(target - cur) > CUT) cur = target; // a jump far away cuts, it does not fast-forward
            const t = reduce.matches ? STILL[chapterAt(goal)] : cur;
            hinting(t, goal, now);
            align();
            if (t !== shown && view) {
                use(view);
                setMode({ portrait: view.portrait });
                render(g, t);
                overlays(t);
                shown = t;
            }
            if (!disposed) raf = requestAnimationFrame(frame);
        };
        const start = () => { if (disposed) return; if (!raf) { last = 0; raf = requestAnimationFrame(frame); } audio.setVisible(true); };
        const stop = () => { cancelAnimationFrame(raf); raf = 0; audio.setVisible(false); };

        theme();
        fit();
        const io = new IntersectionObserver(([e]) => (e.isIntersecting ? start() : stop()));
        io.observe(section);
        const ro = new ResizeObserver(fit);
        ro.observe(stage);
        const mo = new MutationObserver(theme);
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode', 'style'] });
        document.fonts?.ready.then(() => { if (!disposed) shown = -1; });

        return () => { disposed = true; history.scrollRestoration = restoration; TAKE.forEach((e) => window.removeEventListener(e, takeOver)); stop(); io.disconnect(); ro.disconnect(); mo.disconnect(); audio.dispose(); };
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    return { soundStatus, toggleSound: () => sound.current.toggle(), startStory: () => { filmStart.current?.(); sound.current.begin(); } };
}
