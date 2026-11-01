import { describe, expect, it } from 'vitest';
import {
    activeAt, clipSpans, joinOf, motionAt, overlaysAt, pictureStyle, problems, rateAt, renderSeconds, snap, sourceAt, splitClip,
    timelineLength, trackVolumeAt, transitionStyle,
} from '../../resources/assets/js/app/timeline-model.js';

describe('the edit as the browser plays it (t24)', () => {
    it('drops a transition that does not fit, as the renderer does, instead of shortening it', () => {
        // Shot 2 lasts 1 s and takes 0.5 s of transition: a 1.2 s transition out of what it still shows
        // (0.5 s) does not fit, and the film cuts there (Timeline::joins).
        const timeline = { clips: [
            { take: 'a', out: 3 },
            { take: 'b', out: 1, transition: { type: 'fade', duration: 0.5 } },
            { take: 'c', out: 4, transition: { type: 'fade', duration: 1.2 } },
        ] };
        expect(clipSpans(timeline).map((s) => s.join)).toEqual([0, 0.5, 0]);
        expect(joinOf({ transition: { duration: 0.5 } }, 1, 1, 3)).toBe(0.5);
        expect(timelineLength({ clips: [{ take: 'a', out: 3 }, { take: 'b', out: 2, transition: { type: 'fade', duration: 0.5 } }] })).toBe(4.5);
    });

    it('stops a shot at the end of its take', () => {
        expect(clipSpans({ clips: [{ take: 'a', in: 1, out: 9 }] }, { a: 5 })[0].span).toBe(4);
        expect(timelineLength({ clips: [{ take: 'a', out: 9 }] }, { a: 5 })).toBe(5);
    });

    it('finds the take second under a film second, along a ramp too', () => {
        expect(sourceAt({ in: 1, speed: 2 }, 1.5, 4)).toBe(4);
        // 0.5× → 2× over 4 s of take: the film lasts 4 / 1.5 × ln 4 ≈ 3.70 s and ends at the take's end.
        const ramp = { in: 0, speed: 0.5, speed_end: 2 };
        expect(sourceAt(ramp, 3.6968, 4)).toBeCloseTo(4, 2);
        expect(rateAt(ramp, 2, 4)).toBeCloseTo(1.25, 5);
    });

    it('knows which shots show during a transition', () => {
        const spans = clipSpans({ clips: [{ take: 'a', out: 3 }, { take: 'b', out: 3, transition: { type: 'fade', duration: 1 } }] });
        expect(activeAt(spans, 1)).toEqual({ current: 0, previous: -1, progress: 1 });
        expect(activeAt(spans, 2.5)).toEqual({ current: 1, previous: 0, progress: 0.5 });
        expect(activeAt(spans, 3.5).previous).toBe(-1);
        expect(transitionStyle('wipeleft', 0.25).to.clipPath).toBe('inset(0 0 0 75.00%)');
        expect(transitionStyle('fadeblack', 0.25).veil).toEqual({ opacity: 0.5, color: '#000' });
    });

    it('cuts a shot in two that play as the one did', () => {
        const [a, b] = splitClip({ take: 'a', in: 1, out: 5, speed: 1, speed_end: null, transition: { type: 'fade', duration: 0.5 } }, 1.5, 4);
        expect([a.in, a.out, b.in, b.out, b.transition]).toEqual([1, 2.5, 2.5, 5, null]);
        const [c, d] = splitClip({ take: 'a', in: 0, out: 4, speed: 0.5, speed_end: 2, motion: { from: { zoom: 1, x: 0, y: 0 }, to: { zoom: 1.4, x: 0, y: 0 } } }, 1.8484, 4);
        expect(c.speed_end).toBeCloseTo(d.speed, 2);
        expect(c.motion.to).toEqual(d.motion.from);
        expect(splitClip({ in: 0, out: 4, speed: 1 }, 0.05, 4)).toBeNull();
    });

    it('draws titles with their fade, the line said and the logos', () => {
        const timeline = {
            titles: [{ text: 'A', start: 1, end: 3, fade: 0.5 }],
            subtitles: { cues: [{ text: 'bonjour à tous', start: 0, end: 2, words: [{ text: 'bonjour', start: 0, end: 0.6 }, { text: 'à', start: 0.7, end: 0.8 }, { text: 'tous', start: 0.9, end: 1.5 }] }] },
            overlays: [{ take: 'logo', start: 0, end: 10 }],
        };
        const at = overlaysAt(timeline, 1.25);
        expect(at.titles[0].alpha).toBe(0.5);
        expect(at.word).toBe(2);
        expect(at.logos).toHaveLength(1);
        expect(overlaysAt(timeline, 5).titles).toEqual([]);
    });

    it('sums the film and shot grades like the render, and turns effects into CSS', () => {
        const style = pictureStyle({ look: 'bw', exposure: 0.5 }, { exposure: 0.8, temperature: 0.5 }, [{ type: 'blur', amount: 0.5 }, { type: 'vignette', amount: 1 }], 0.5);
        expect(style.filter).toBe('grayscale(1) contrast(1.12) brightness(1.4) blur(5.25px)');
        expect(style.warmth).toBe(0.5);
        expect(style.vignette).toBe(1);
        expect(motionAt({ from: { zoom: 1, x: -1, y: 0 }, to: { zoom: 1.2, x: 1, y: 0 } }, 0.5)).toEqual({ zoom: 1.1, x: 0, y: 0 });
    });

    it('fades a sound track in and out, and says nothing outside it', () => {
        const track = { start: 2, in: 0, out: 10, volume: 1, fade_in: 1, fade_out: 2 };
        expect(trackVolumeAt(track, 1, 30, 20)).toBe(0);
        expect(trackVolumeAt(track, 2.5, 30, 20)).toBe(0.5);
        expect(trackVolumeAt(track, 11, 30, 20)).toBe(0.5);
        // The film ends at 8 s: the fade ends with it.
        expect(trackVolumeAt(track, 7, 30, 8)).toBe(0.5);
    });

    it('says what would stop the render, in the person’s terms', () => {
        const found = problems({ clips: [{ take: 'a', in: 2, out: 2 }], titles: [{ text: ' ', start: 0, end: 1 }], subtitles: { cues: [{ text: 'ok', start: 2, end: 1 }] }, overlays: [] });
        expect(found.map((p) => p.code)).toEqual(['clip-empty', 'title-empty', 'cue-time']);
        expect(snap(4.96, [0, 5, 8], 0.1)).toBe(5);
        expect(snap(4.5, [0, 5, 8], 0.1)).toBe(4.5);
    });

    it('announces a render as the server foresees it, at its own pace', () => {
        // The same edit as TimelineTest: 8 shots of a vertical film, 20.5 s, at 1.5 s a unit -> 52 s.
        const timeline = { format: { width: 1080, height: 1920 }, clips: Array.from({ length: 8 }, (_, n) => ({ take: `t${n}`, out: n < 7 ? 2.5 : null, speed: 1 })) };
        expect(renderSeconds(timeline, clipSpans(timeline, { t7: 3 }), 1.5)).toBe(52);
        expect(renderSeconds(timeline, clipSpans(timeline, { t7: 3 }))).toBe(Math.ceil(15 + 2.5 * 24.5));
    });
});
