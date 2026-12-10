// Plays one production episode (episodes.js) on a canvas while `playing`, told by its voice-over (voice/episodes.json):
// each line starts when the episode reaches it, then the voice is the clock and each key word lands on its action;
// without sound (turned off, not allowed yet, or reduced motion) the episode runs on the wall clock.
// It starts over when the episode changes or when the section comes back on screen; reduced motion shows the last frame.
import { useEffect, useRef } from 'react';
import { __ } from '../../../../base/translate';
import { BEATS, EP_DUR, renderEpisode } from './episodes';
import { setText } from './hero';
import { applyTheme, measure, storyText, use } from './useScrollStory';
import { along, soundOn } from './sound';
import voices from './voice/episodes.voice.json';

const FILES = import.meta.glob('./voice/ep/*/*.mp3', { eager: true, query: '?url', import: 'default' });
const lang = () => ((document.documentElement.lang || 'en').toLowerCase().startsWith('fr') ? 'fr' : 'en');
const players = {};
const player = (l) => {
    const key = `${lang()}/${l.id}`;
    if (!players[key]) { players[key] = new Audio(FILES[`./voice/ep/${key}.mp3`]); players[key].preload = 'auto'; }
    return players[key];
};
// sound only after the visitor has touched the page (browsers forbid it before) and unless they turned it off
const mayPlay = () => soundOn() && (navigator.userActivation?.hasBeenActive ?? false);

export { EP_DUR };

export const episodeText = () => ({
    asks: {
        tutorial: __('Film how to enter a supplier invoice.'),
        capsule: __('A 45-second capsule to welcome new hires.'),
        webinar: __('A live onboarding session, every day.'),
        course: __('The onboarding course for our accountants.'),
        sop: __('Our procedure for validating a purchase order.'),
        learners: __('How do I cancel an invoice already validated?'),
    },
    procedure: __('Procedure'),
    role: __('@Accountant'),
    published: __('Published'),
    diagram: __('Diagram'),
    assistant: __('Assistant'),
    source: __('Create a credit note · 01:24'),
    step: __('Step'),
    subs: storyText().subs,
    video: __('Video'),
    pdf: __('PDF guide'),
    quiz: __('Quiz'),
    scene: __('Scene'),
    approve: __('Approve the script'),
    approved: __('Script approved'),
    voice: __('Voice'),
    music: __('Music'),
    live: __('Live'),
    floor: __('The floor is yours.'),
    hand: __('Raised hand'),
    registration: __('Registration page'),
    invite: __('Calendar invite'),
    reminders: __('Reminders'),
    replay: __('Replay'),
    module: __('Module'),
    courseName: __('Accounting onboarding'),
    export: __('SCORM export'),
    certificate: __('Certificate'),
    verified: __('Verified'),
});

const beatAt = (t) => BEATS.filter((b) => t >= b).length - 1;

export function useEpisode(canvasRef, id, { playing, onBeat, onEnd, onProgress }) {
    const live = useRef({ onBeat, onEnd, onProgress });
    live.current = { onBeat, onEnd, onProgress };
    const state = useRef({ t: 0, id: null, view: null, g: null, text: null, draw: () => {} });

    // one-time setup: text, theme, size
    useEffect(() => {
        const canvas = canvasRef.current, s = state.current;
        if (!canvas) return undefined;
        let disposed = false;
        s.g = canvas.getContext('2d');
        s.text = episodeText();
        setText(storyText()); // the tutorial reuses the hero's window and its words
        const draw = () => { if (!disposed && s.view && s.id) { use(s.view); renderEpisode(s.g, s.id, s.t, s.text); } };
        s.draw = draw;
        const fit = () => {
            if (disposed) return;
            const w = canvas.clientWidth, h = canvas.clientHeight;
            if (w && h) { s.view = measure(canvas, w, h, 1200, 750); draw(); }
        };
        const theme = () => { if (disposed) return; applyTheme(s.g); draw(); };
        theme();
        fit();
        const ro = new ResizeObserver(fit);
        ro.observe(canvas);
        const mo = new MutationObserver(theme);
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode', 'style'] });
        document.fonts?.ready.then(draw);
        return () => { disposed = true; ro.disconnect(); mo.disconnect(); };
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    // play: restart on a new episode or when the section comes back
    useEffect(() => {
        const s = state.current;
        s.id = id;
        const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        s.t = reduce ? EP_DUR : 0;
        let beat = -1, voiced = false;
        const lines = (voices[lang()] || voices.en || []).filter((l) => l.episode === id);
        // told by the voice, the episode ends a moment after its last line; silent, it keeps its own length
        const end = () => (voiced && lines.length ? Math.min(EP_DUR, Math.max(lines[lines.length - 1].t1 + 2.2, 11.5)) : EP_DUR);
        const show = () => {
            s.draw();
            const b = beatAt(s.t);
            if (b !== beat) { beat = b; live.current.onBeat?.(b); }
            live.current.onProgress?.(Math.min(1, s.t / end()));
        };
        show();
        if (!playing || reduce) return undefined;
        if (mayPlay()) lines.forEach(player); // preload episode lines only when audio is allowed & enabled
        let raf = 0, last = 0, next = 0, line = null, el = null, failed = false;
        const stopVoice = () => { if (el) { el.onended = null; el.pause(); } line = null; el = null; };
        const startLine = () => {
            line = lines[next++]; el = player(line); voiced = true;
            const me = line;
            el.currentTime = 0;
            el.onended = () => { // the next line, when it follows closely, starts right away: no gap, whatever the frame rate
                if (line !== me) return;
                line = null; el = null;
                s.t = Math.max(s.t, me.map[me.map.length - 1][1]);
                if (next < lines.length && lines[next].t0 - s.t < 0.6 && mayPlay()) { s.t = Math.max(s.t, lines[next].t0); startLine(); }
            };
            el.play().catch(() => { failed = true; line = null; el = null; }); // not allowed: the wall clock goes on
        };
        const frame = (now) => {
            const dt = last ? Math.min(1, (now - last) / 1000) : 0; // wall-clock time, even at a few frames a second
            last = now;
            if (!line && !failed && next < lines.length && s.t >= lines[next].t0) {
                if (mayPlay()) startLine(); else next++;
            }
            if (line) s.t = Math.max(s.t, along(line.map, el.currentTime)); // the voice is the clock
            else s.t = Math.min(end(), s.t + dt);
            show();
            if (s.t < end() || line) raf = requestAnimationFrame(frame);
            else live.current.onEnd?.();
        };
        raf = requestAnimationFrame(frame);
        return () => { cancelAnimationFrame(raf); stopVoice(); };
    }, [id, playing]);
}
