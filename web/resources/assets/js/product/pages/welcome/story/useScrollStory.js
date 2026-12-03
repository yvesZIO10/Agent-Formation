// Drives the hero story (hero.js) from the scroll: sizes the canvas to the pinned stage, follows the theme,
// and moves the HTML parts (prompt form, chapter label, rail, closing line) with the same t.
import { useEffect, useRef } from 'react';
import { __ } from '../../../../base/translate';
import * as E from './engine';
import { DUR, render, setMode, setText } from './hero';
import { eio, eo, seg } from './lib';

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
    end: [__('One request.'), __('A complete course.')],
    scroll: __('Scroll'),
    alt: __('A typed request becomes a tutorial video, a PDF guide, a course with quiz and an animated capsule, then a trained team.'),
});

const CH = [0, 2.2, 4.6, 6.6, 8.4];
// Scroll → story time. Each row: [t from, t to, share of the scroll]. Rows where t stays put are holds:
// the picture rests while the reader keeps scrolling, so each key moment can be read.
const PLAN = [
    [0, 0, 0.3], // the hero as it is
    [0, 1.4, 1], // the request writes itself
    [1.4, 1.4, 0.4], // hold: the full request
    [1.4, 2.3, 0.6], // sent, it becomes the chip
    [2.3, 2.8, 0.5], // the software lights up
    [2.8, 4.4, 1.8], // four clicks, four steps
    [4.4, 4.4, 0.5], // hold: the four steps
    [4.4, 5.0, 0.5], // the window folds into a video
    [5.0, 6.4, 2.4], // playback: one subtitle per chapter
    [6.4, 6.4, 0.3],
    [6.4, 7.6, 0.9], // four productions snap into the grid
    [7.6, 7.6, 0.7], // hold: read the four labels
    [7.6, 9.6, 1.6], // the course card, the learners, the certificate
    [9.6, 10, 0.4], // the closing line
    [10, 10, 0.6], // hold: the end, before the page moves on
];
const TOTAL = PLAN.reduce((n, [, , w]) => n + w, 0);
const storyTime = (u) => {
    let x = u * TOTAL;
    for (const [a, b, w] of PLAN) {
        if (x <= w) return a + (b - a) * (x / w);
        x -= w;
    }
    return DUR;
};
const MAX_SPEED = 2.2; // story units per second: a fast flick still plays at a readable pace
const STILL = [0, 4.45, 6.3, 8.2, DUR]; // reduced motion: one settled frame per chapter
const chapterAt = (t) => CH.filter((c) => t >= c).length - 1;

export function useScrollStory(refs, { placeholder, typing }) {
    const live = useRef({ placeholder, typing });
    live.current = { placeholder, typing };

    useEffect(() => {
        const text = storyText();
        setText(text);
        setMode({ html: true });
        const section = refs.section.current, stage = refs.stage.current, canvas = refs.canvas.current;
        const g = canvas.getContext('2d');
        const reduce = matchMedia('(prefers-reduced-motion: reduce)');
        let raf = 0, shown = -1, cur = 0, chapter = -1, last = 0;

        const theme = () => {
            E.setTheme(document.documentElement.dataset.mode === 'dark' ? 'dark' : 'light');
            const css = getComputedStyle(document.documentElement);
            // the engine mixes colours as #rrggbb: let the canvas normalise #fff, rgb(), names…
            const v = (n, d) => { const c = css.getPropertyValue(n).trim(); if (!c) return d; g.fillStyle = d; g.fillStyle = c; return g.fillStyle.startsWith('#') ? g.fillStyle : d; };
            const P = E.PAL;
            Object.assign(P, {
                bg0: v('--ground', P.bg0), surf: v('--surface', P.surf), surf2: v('--surface-2', P.surf2),
                text: v('--label-1', P.text), dim: v('--label-2', P.dim), mute: v('--label-3', P.mute), faint: v('--label-4', P.faint),
                vig: 0, // the stage meets the next section edge to edge
            });
            shown = -1;
        };
        const fit = () => {
            const w = stage.clientWidth, h = stage.clientHeight;
            if (!w || !h) return;
            const portrait = w < h;
            const k = portrait ? w / 1240 : Math.min(w / 1920, h / 1080); // css px per logical unit
            E.setSize(w / k, h / k);
            setMode({ portrait });
            const dpr = Math.min(window.devicePixelRatio || 1, 2);
            const b = k * dpr * Math.min(1, 2400 / (w * dpr)); // ponytail: cap at 2400 device px wide, redraw cost grows with area
            E.setBase(b);
            canvas.width = Math.round(E.W * b);
            canvas.height = Math.round(E.H * b);
            shown = -1;
        };
        const progress = () => {
            const top = parseFloat(getComputedStyle(stage).top) || 0;
            const r = section.getBoundingClientRect();
            return Math.min(1, Math.max(0, (top - r.top) / (r.height - stage.offsetHeight)));
        };

        const label = refs.label.current, dots = [...refs.rail.current.children].slice(1);
        const overlays = (t) => {
            const out = seg(t, 1.7, 2.05);
            const head = refs.head.current;
            head.style.opacity = String(1 - out);
            head.style.transform = out > 0 ? `translateY(${-eio(out) * 60}px) scale(${1 - 0.05 * out})` : '';
            head.inert = out >= 0.5;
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
                    d.style.background = i === c ? '#FA5D19' : i < c ? 'var(--label-2)' : '';
                    d.style.borderColor = i === c ? '#FA5D19' : i < c ? 'var(--label-2)' : '';
                    d.style.transform = i === c ? 'scale(1.35)' : '';
                });
            }
            const end = eo(seg(t, 9.45, 9.85));
            refs.end.current.style.opacity = String(end);
            refs.end.current.style.transform = `translateY(${(1 - end) * 16}px)`;
            refs.hint.current.style.opacity = String(1 - seg(t, 0.1, 0.6));
        };

        const frame = () => {
            const now = performance.now(), dt = last ? Math.min(0.05, (now - last) / 1000) : 0;
            last = now;
            const goal = storyTime(progress());
            const step = (goal - cur) * 0.2, cap = MAX_SPEED * dt;
            cur += Math.max(-cap, Math.min(cap, step));
            if (Math.abs(goal - cur) < 0.002) cur = goal;
            const t = reduce.matches ? STILL[chapterAt(goal)] : cur;
            if (t !== shown) {
                render(g, t);
                overlays(t);
                shown = t;
            }
            raf = requestAnimationFrame(frame);
        };
        const start = () => { if (!raf) { last = 0; raf = requestAnimationFrame(frame); } };
        const stop = () => { cancelAnimationFrame(raf); raf = 0; };

        theme();
        fit();
        const io = new IntersectionObserver(([e]) => (e.isIntersecting ? start() : stop()));
        io.observe(section);
        const ro = new ResizeObserver(fit);
        ro.observe(stage);
        const mo = new MutationObserver(theme);
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode', 'style'] });
        document.fonts?.ready.then(() => { shown = -1; });

        return () => { stop(); io.disconnect(); ro.disconnect(); mo.disconnect(); };
    }, []); // eslint-disable-line react-hooks/exhaustive-deps
}
