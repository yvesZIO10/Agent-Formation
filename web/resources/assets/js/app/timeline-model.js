'use strict';

/**
 * The edit as the browser sees it (t24): pure functions, no DOM, no Alpine.
 *
 * The server renders the film (TimelineRenderer.php); this module answers the editor's questions in
 * the same terms -- where a shot sits in the film, which second of its take shows at a film second,
 * what a title looks like at that moment -- so the stage can play the edit live, close to the render.
 * Where the two could disagree (a LUT, the colour match, a green screen, the loudness), the stage
 * says so rather than pretend.
 */

export const TRANSITIONS = ['fade', 'dissolve', 'fadeblack', 'fadewhite', 'wipeleft', 'wiperight', 'wipeup', 'wipedown',
    'slideleft', 'slideright', 'slideup', 'slidedown', 'circleopen', 'circleclose', 'smoothleft', 'smoothright', 'zoomin'];
export const FORMATS = { '16:9': [1920, 1080], '9:16': [1080, 1920], '1:1': [1080, 1080], '4:5': [1080, 1350] };
export const LOOKS = ['none', 'warm', 'cool', 'film', 'bw', 'vivid', 'soft'];
export const ADJUSTMENTS = ['exposure', 'contrast', 'saturation', 'temperature'];
export const EFFECTS = ['blur', 'sharpen', 'grain', 'vignette', 'glow', 'chromatic', 'stutter'];
/** Slow zooms and pans (t16 lot 3): framing at the start and at the end of the shot. */
export const MOTIONS = {
    'zoom-in': { from: { zoom: 1, x: 0, y: 0 }, to: { zoom: 1.3, x: 0, y: 0 } },
    'zoom-out': { from: { zoom: 1.3, x: 0, y: 0 }, to: { zoom: 1, x: 0, y: 0 } },
    'pan-right': { from: { zoom: 1.2, x: -1, y: 0 }, to: { zoom: 1.2, x: 1, y: 0 } },
    'pan-left': { from: { zoom: 1.2, x: 1, y: 0 }, to: { zoom: 1.2, x: -1, y: 0 } },
    'tilt-up': { from: { zoom: 1.2, x: 0, y: 1 }, to: { zoom: 1.2, x: 0, y: -1 } },
    'tilt-down': { from: { zoom: 1.2, x: 0, y: -1 }, to: { zoom: 1.2, x: 0, y: 1 } },
};
/** The Timeline validator's bounds (Timeline.php), so the editor never sends what the server refuses. */
export const LIMITS = { clips: 200, titles: 50, overlays: 10, cues: 600, effects: 8, audio: 20, title: 300, cue: 120, speed: [0.25, 4], transition: [0.1, 3] };

const neutral = () => Object.fromEntries(ADJUSTMENTS.map((key) => [key, 0]));
const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));
const round = (v, digits = 3) => Math.round(v * 10 ** digits) / 10 ** digits;
/** A plain copy: structuredClone refuses Alpine's proxies (DataCloneError), and the document is JSON anyway. */
export const clone = (value) => JSON.parse(JSON.stringify(value));

/** Film seconds for `span` seconds of take: at the shot's speed, or along its ramp (as the server counts). */
export function clipLength(clip, span) {
    const a = Number(clip.speed || 1);
    const b = Number(clip.speed_end ?? a);
    return Math.abs(b - a) < 1e-6 ? span / a : (span / (b - a)) * Math.log(b / a);
}

/** A timeline from before the grading lot gets its neutral grade, so the editor can bind to it. */
export function withDefaults(timeline) {
    const t = clone(timeline);
    t.format = { fit: 'cover', ...(t.format || {}) };
    t.grade = { look: 'none', ...neutral(), ...(t.grade || {}) };
    t.clips = (t.clips || []).map((clip) => ({ speed: 1, speed_end: null, transition: null, motion: null, key: null, volume: 0, focus: null, fit: null, ...clip, effects: clip.effects || [], grade: { ...neutral(), ...(clip.grade || {}) } }));
    t.match = t.match ?? null;
    t.loudness = t.loudness ?? -14;
    t.ducking = t.ducking ?? 0.7;
    t.effects = t.effects || [];
    t.lut = t.lut || null;
    t.titles = (t.titles || []).map((title) => ({ size: 64, color: '#FFFFFF', position: 'bottom', box: false, box_color: '#000000', fade: 0.3, font: null, ...title }));
    t.audio = (t.audio || []).map((track) => ({ start: 0, in: 0, out: null, volume: 1, fade_in: 0, fade_out: 0, role: null, ...track }));
    t.overlays = t.overlays || [];
    t.subtitles = { cues: [], ...(t.subtitles || {}), style: { font: null, size: 54, color: '#FFFFFF', position: 'bottom', box: true, box_color: '#000000', uppercase: false, highlight: null, ...(t.subtitles?.style || {}) } };
    return t;
}

/**
 * A transition's overlap, as the server decides it (Timeline::joins): the whole transition when it
 * fits with 0.05 s to spare in this shot and in what the previous one shows once its own transition
 * is taken, otherwise none -- a straight cut, not a shorter transition.
 */
export function joinOf(clip, index, span, previousShows) {
    if (index === 0 || !clip.transition) return 0;
    const d = Number(clip.transition.duration || 0);
    return d < Math.min(previousShows, span) - 0.05 ? d : 0;
}

/** A shot's end in its take: its out point, never past the end of the take when that is known. */
function endOf(clip, durations) {
    const duration = durations[clip.take];
    const end = clip.out ?? duration;
    return end !== undefined && end !== null && duration !== undefined && duration !== null ? Math.min(Number(end), Number(duration)) : end;
}

/**
 * Where each shot starts and how long it plays, in film seconds, as the server counts them.
 * `join` is the transition's overlap with the previous shot. A shot whose take is not measured yet
 * is drawn 3 s wide, and says so (`known: false`).
 */
export function clipSpans(timeline, durations = {}) {
    let at = 0;
    const spans = [];
    (timeline?.clips || []).forEach((clip, index) => {
        const end = endOf(clip, durations);
        const known = end !== undefined && end !== null;
        const source = known ? Math.max(0, Number(end) - Number(clip.in || 0)) : 3 * Number(clip.speed || 1);
        const span = Math.max(0, clipLength(clip, source));
        const previous = spans[index - 1];
        const join = joinOf(clip, index, span, previous ? previous.span - previous.join : 0);
        at -= join;
        spans.push({ start: at, span, join, known, source });
        at += span;
    });
    return spans;
}

/** Seconds a timeline lasts, counted as the server renders it. */
export function timelineLength(timeline, durations = {}) {
    // The shots whose length is known, joined by the same rule as the film (a shot not measured yet is left out).
    const known = (timeline?.clips || []).filter((clip) => { const end = endOf(clip, durations); return end !== undefined && end !== null; });
    const spans = clipSpans({ clips: known }, durations);
    const last = spans.at(-1);
    return last ? Math.round((last.start + last.span) * 100) / 100 : 0;
}

/**
 * Seconds the server takes to render an edit (t24), as TimelineRenderer::expectedSeconds: a fixed start,
 * then the shots' film seconds times the pixels (1080p = 1, a quarter at least) plus half a second a
 * shot, at `rate` -- the server's measured pace.
 */
export function renderSeconds(timeline, spans, rate = 2.5) {
    const film = spans.reduce((sum, s) => sum + (s.span || 0), 0);
    const pixels = ((timeline?.format?.width || 1920) * (timeline?.format?.height || 1080)) / (1920 * 1080);
    return Math.ceil(15 + (Number(rate) || 2.5) * (film * Math.max(0.25, pixels) + 0.5 * (timeline?.clips?.length || 0)));
}

/** Seconds as the ruler and the timecode show them: m:ss.d. */
export function timecode(seconds) {
    const s = Math.max(0, Number(seconds) || 0);
    const m = Math.floor(s / 60);
    return `${m}:${(s - m * 60).toFixed(1).padStart(4, '0')}`;
}

/** Ruler ticks: the first step that keeps at least `gap` px between two ticks. */
export function ticks(length, pps, gap = 56) {
    const step = [0.5, 1, 2, 5, 10, 15, 30, 60, 120].find((s) => s * pps >= gap) || 300;
    const out = [];
    for (let t = 0; t <= length + 1e-6; t += step) out.push(Math.round(t * 100) / 100);
    return out;
}

/**
 * The take second that shows `local` film seconds into a shot. The speed changes evenly over the
 * take (Timeline::clipLength), so along a ramp the take position is an exponential of film time.
 */
export function sourceAt(clip, local, source) {
    const a = Number(clip.speed || 1);
    const b = Number(clip.speed_end ?? a);
    const t = Math.max(0, local);
    if (Math.abs(b - a) < 1e-6 || !source) return Number(clip.in || 0) + t * a;
    const s = ((a * source) / (b - a)) * (Math.exp((t * (b - a)) / source) - 1);
    return Number(clip.in || 0) + clamp(s, 0, source);
}

/** The shot's speed at a take position (for the player's playbackRate along a ramp). */
export function rateAt(clip, sourceSecond, source) {
    const a = Number(clip.speed || 1);
    const b = Number(clip.speed_end ?? a);
    if (Math.abs(b - a) < 1e-6 || !source) return a;
    return a + ((b - a) * clamp(sourceSecond - Number(clip.in || 0), 0, source)) / source;
}

/**
 * Which shots show at film second `t`: the current one and, while its transition runs, the one it
 * comes from, with the transition's progress (0 → 1).
 */
export function activeAt(spans, t) {
    let current = -1;
    for (let i = 0; i < spans.length; i++) {
        if (t >= spans[i].start - 1e-6) current = i;
        else break;
    }
    if (current < 0) return { current: spans.length ? 0 : -1, previous: -1, progress: 1 };
    const span = spans[current];
    if (t > span.start + span.span + 1e-6 && current === spans.length - 1) return { current, previous: -1, progress: 1, ended: true };
    const inJoin = span.join > 0 && t < span.start + span.join;
    return { current, previous: inJoin ? current - 1 : -1, progress: inJoin ? clamp((t - span.start) / span.join, 0, 1) : 1 };
}

/**
 * How the two pictures meet during a transition, as CSS for the incoming (`to`) and outgoing (`from`)
 * layers -- an impression of ffmpeg's xfade, not a copy.
 */
export function transitionStyle(type, p) {
    const q = 1 - p;
    const pct = (v) => `${(v * 100).toFixed(2)}%`;
    switch (type) {
        case 'fadeblack':
        case 'fadewhite': {
            const veil = p < 0.5 ? p * 2 : (1 - p) * 2;
            return { from: { opacity: p < 0.5 ? 1 : 0 }, to: { opacity: p < 0.5 ? 0 : 1 }, veil: { opacity: veil, color: type === 'fadeblack' ? '#000' : '#fff' } };
        }
        case 'wipeleft': return { from: {}, to: { clipPath: `inset(0 0 0 ${pct(q)})` } };
        case 'wiperight': return { from: {}, to: { clipPath: `inset(0 ${pct(q)} 0 0)` } };
        case 'wipeup': return { from: {}, to: { clipPath: `inset(${pct(q)} 0 0 0)` } };
        case 'wipedown': return { from: {}, to: { clipPath: `inset(0 0 ${pct(q)} 0)` } };
        case 'slideleft': return { from: { transform: `translateX(${pct(-p)})` }, to: { transform: `translateX(${pct(q)})` } };
        case 'slideright': return { from: { transform: `translateX(${pct(p)})` }, to: { transform: `translateX(${pct(-q)})` } };
        case 'slideup': return { from: { transform: `translateY(${pct(-p)})` }, to: { transform: `translateY(${pct(q)})` } };
        case 'slidedown': return { from: { transform: `translateY(${pct(p)})` }, to: { transform: `translateY(${pct(-q)})` } };
        case 'smoothleft': return { from: { transform: `translateX(${pct(-p * 0.3)})`, opacity: q }, to: { transform: `translateX(${pct(q * 0.3)})`, opacity: p } };
        case 'smoothright': return { from: { transform: `translateX(${pct(p * 0.3)})`, opacity: q }, to: { transform: `translateX(${pct(-q * 0.3)})`, opacity: p } };
        case 'circleopen': return { from: {}, to: { clipPath: `circle(${pct(p * 0.75)} at 50% 50%)` } };
        case 'circleclose': return { from: { clipPath: `circle(${pct(q * 0.75)} at 50% 50%)`, zIndex: 2 }, to: {} };
        case 'zoomin': return { from: { transform: `scale(${1 + p * 0.6})`, opacity: q, zIndex: 2 }, to: {} };
        default: return { from: {}, to: { opacity: p } };
    }
}

/** Framing along a slow zoom or pan, at `p` (0 → 1) through the shot. */
export function motionAt(motion, p) {
    if (!motion) return null;
    const lerp = (a, b) => a + (b - a) * clamp(p, 0, 1);
    return { zoom: lerp(motion.from.zoom, motion.to.zoom), x: lerp(motion.from.x, motion.to.x), y: lerp(motion.from.y, motion.to.y) };
}

/**
 * The CSS a shot's picture takes for the film's look, the grade (film + shot, as the server adds them)
 * and the effects that CSS can show. `scale` is stage pixels per output pixel (blur and fringes are
 * sized to the frame, like the render). Temperature, vignette, grain and glow come back as layers.
 */
export function pictureStyle(filmGrade = {}, clipGrade = {}, effects = [], scale = 1) {
    const sum = (key) => clamp(Number(clipGrade[key] || 0) + Number(filmGrade[key] || 0), -1, 1);
    const [e, c, s, t] = [sum('exposure'), sum('contrast'), sum('saturation'), sum('temperature')];
    const filters = [];
    const layers = { warmth: 0, vignette: 0, grain: 0, glow: 0, lift: 0 };
    switch (filmGrade.look) {
        case 'warm': layers.warmth += 0.35; filters.push('saturate(1.06)'); break;
        case 'cool': layers.warmth -= 0.4; filters.push('saturate(0.96)'); break;
        case 'film': filters.push('contrast(1.06)', 'saturate(0.9)'); layers.lift = 0.05; layers.grain += 0.12; break;
        case 'bw': filters.push('grayscale(1)', 'contrast(1.12)'); break;
        case 'vivid': filters.push('contrast(1.08)', 'saturate(1.3)'); break;
        case 'soft': filters.push('contrast(0.92)', 'saturate(0.9)'); layers.lift = 0.04; break;
        default: break;
    }
    // eq=brightness is added to every pixel; a multiplier of the same strength reads alike in the midtones.
    if (e) filters.push(`brightness(${round(1 + e * 0.4)})`);
    if (c) filters.push(`contrast(${round(1 + c * 0.5)})`);
    if (s) filters.push(`saturate(${round(Math.max(0, 1 + s))})`);
    layers.warmth = clamp(layers.warmth + t, -1, 1);
    for (const effect of effects || []) {
        const a = Number(effect.amount || 0);
        if (effect.type === 'blur') filters.push(`blur(${round((0.5 + a * 20) * scale, 2)}px)`);
        else if (effect.type === 'sharpen') filters.push(`contrast(${round(1 + a * 0.12)})`);
        else if (effect.type === 'chromatic') {
            const px = round(Math.max(1, a * 14) * scale, 2);
            filters.push(`drop-shadow(${-px}px 0 rgb(255 0 60 / 0.55)) drop-shadow(${px}px 0 rgb(0 110 255 / 0.55))`);
        } else if (effect.type === 'vignette') layers.vignette = Math.max(layers.vignette, 0.15 + a * 0.85);
        else if (effect.type === 'grain') layers.grain += a * 0.45;
        else if (effect.type === 'glow') layers.glow = Math.max(layers.glow, a);
    }
    return { filter: filters.join(' ') || 'none', ...layers };
}

/**
 * Titles, subtitle and logos showing at film second `t`, each with its opacity (a title fades in and
 * out over `fade` seconds, as drawtext's alpha does).
 */
export function overlaysAt(timeline, t) {
    const titles = [];
    (timeline?.titles || []).forEach((title, index) => {
        if (t < title.start || t > title.end) return;
        const f = Math.max(0.01, Number(title.fade || 0));
        const alpha = t < title.start + f ? (t - title.start) / f : (t > title.end - f ? (title.end - t) / f : 1);
        titles.push({ index, title, alpha: clamp(alpha, 0, 1) });
    });
    const cues = timeline?.subtitles?.cues || [];
    const cueIndex = cues.findIndex((cue) => t >= cue.start && t <= cue.end);
    const cue = cueIndex >= 0 ? cues[cueIndex] : null;
    const word = cue?.words ? cue.words.findIndex((w) => t >= w.start && t <= Math.max(w.end, w.start + 0.05)) : -1;
    const logos = (timeline?.overlays || []).map((overlay, index) => ({ index, overlay })).filter(({ overlay }) => t >= overlay.start && t <= overlay.end);
    return { titles, cue, cueIndex, word, logos };
}

/**
 * Where drawtext puts a line (TimelineRenderer::decorate), as CSS over a frame `height` px high:
 * top at 8 %, centred, lower third at 72 %, or at the bottom with an 8 % (titles) or 10 % (subtitles) margin.
 */
export function textPlacement(position, kind = 'title') {
    switch (position) {
        case 'top': return { top: '8%' };
        case 'center': return { top: '50%', transform: 'translateY(-50%)' };
        case 'lower-third': return kind === 'cue-karaoke' ? { bottom: '25%' } : { top: '72%' };
        default: return { bottom: kind === 'title' ? '8%' : '10%' };
    }
}

/** Where a logo sits (4 % margin, as the render), as CSS inside the frame. */
export function cornerPlacement(position) {
    const m = '4%';
    switch (position) {
        case 'top-left': return { top: `calc(${m} * var(--frame-ratio, 1))`, left: m };
        case 'top-right': return { top: `calc(${m} * var(--frame-ratio, 1))`, right: m };
        case 'bottom-left': return { bottom: `calc(${m} * var(--frame-ratio, 1))`, left: m };
        case 'center': return { top: '50%', left: '50%', transform: 'translate(-50%, -50%)' };
        default: return { bottom: `calc(${m} * var(--frame-ratio, 1))`, right: m };
    }
}

/** A sound track's volume at film second `t`: its level, faded in and out, or 0 outside it. */
export function trackVolumeAt(track, t, duration, filmLength) {
    const start = Number(track.start || 0);
    const inPoint = Number(track.in || 0);
    const end = Math.min(filmLength, start + Math.max(0, (track.out ?? duration ?? Infinity) - inPoint));
    if (t < start || t > end) return 0;
    let v = Number(track.volume ?? 1);
    const fi = Number(track.fade_in || 0);
    const fo = Number(track.fade_out || 0);
    if (fi > 0 && t < start + fi) v *= (t - start) / fi;
    if (fo > 0 && t > end - fo) v *= Math.max(0, (end - t) / fo);
    return clamp(v, 0, 2);
}

/**
 * A shot cut in two at film second `local` into it: two shots that play exactly as the one did.
 * Along a ramp the speed where the cut falls becomes the end of the first and the start of the second.
 */
export function splitClip(clip, local, source) {
    const cut = round(sourceAt(clip, local, source), 3);
    const inPoint = Number(clip.in || 0);
    if (cut <= inPoint + 0.1 || cut >= inPoint + source - 0.1) return null;
    const first = clone(clip);
    const second = clone(clip);
    first.out = cut;
    second.in = cut;
    second.transition = null;
    if (clip.speed_end !== null && clip.speed_end !== undefined) {
        const middle = round(rateAt(clip, cut, source), 3);
        first.speed_end = Math.abs(middle - first.speed) > 0.01 ? middle : null;
        second.speed = clamp(middle, LIMITS.speed[0], LIMITS.speed[1]);
        second.speed_end = Math.abs(clip.speed_end - second.speed) > 0.01 ? clip.speed_end : null;
    }
    if (clip.motion) {
        const p = source ? (cut - inPoint) / source : 0.5;
        const middle = motionAt(clip.motion, p);
        first.motion = { from: clip.motion.from, to: { zoom: round(middle.zoom), x: round(middle.x), y: round(middle.y) } };
        second.motion = { from: { zoom: round(middle.zoom), x: round(middle.x), y: round(middle.y) }, to: clip.motion.to };
    }
    return [first, second];
}

/**
 * What would stop the server from rendering the edit, said the way a person can fix it, with where
 * to look: an empty title, a subtitle line without text, a shot that ends before it starts.
 */
export function problems(timeline, durations = {}) {
    const found = [];
    (timeline?.clips || []).forEach((clip, index) => {
        const end = clip.out ?? durations[clip.take];
        if (end !== undefined && end !== null && Number(end) <= Number(clip.in || 0) + 0.04) found.push({ kind: 'clip', index, code: 'clip-empty' });
    });
    (timeline?.titles || []).forEach((title, index) => {
        if (!String(title.text || '').trim()) found.push({ kind: 'title', index, code: 'title-empty' });
        else if (Number(title.end) <= Number(title.start)) found.push({ kind: 'title', index, code: 'title-time' });
    });
    (timeline?.subtitles?.cues || []).forEach((cue, index) => {
        if (!String(cue.text || '').trim()) found.push({ kind: 'cue', index, code: 'cue-empty' });
        else if (Number(cue.end) <= Number(cue.start)) found.push({ kind: 'cue', index, code: 'cue-time' });
    });
    (timeline?.overlays || []).forEach((overlay, index) => {
        if (Number(overlay.end) <= Number(overlay.start)) found.push({ kind: 'overlay', index, code: 'overlay-time' });
    });
    if (!(timeline?.clips || []).length) found.push({ kind: 'film', index: 0, code: 'no-clip' });
    return found;
}

/** Snaps `t` to the nearest of `points` within `tolerance` seconds. */
export function snap(t, points, tolerance) {
    let best = t;
    let gap = tolerance;
    for (const p of points) {
        const d = Math.abs(p - t);
        if (d < gap) { gap = d; best = p; }
    }
    return best;
}
