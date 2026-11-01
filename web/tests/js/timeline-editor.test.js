import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: {} }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s }));

const { timelineLength } = await import('../../resources/assets/js/app/timeline-editor.js');

describe('timelineLength (t16)', () => {
    it('counts the film as the server renders it', () => {
        const timeline = { clips: [
            { take: 'a', in: 0.2, out: 3.0 },
            { take: 'b', out: 2.5, transition: { type: 'dissolve', duration: 0.5 } },
            { take: 'c', in: 0.5, out: 3.5, speed: 0.8 },
            { take: 'a', in: 3, transition: { type: 'fadeblack', duration: 0.6 } },
        ] };
        // Same edit as the PHP renderer's test: 2.8 + 2.5 − 0.5 + 3.75 + 4 − 0.6.
        expect(timelineLength(timeline, { a: 7 })).toBe(11.95);
    });

    it('counts a speed ramp as the server does', () => {
        // 4 s of take from 0.5× to 2×: 4 / 1.5 × ln 4 ≈ 3.70 s.
        expect(timelineLength({ clips: [{ take: 'a', in: 1, out: 5, speed: 0.5, speed_end: 2 }] })).toBe(3.7);
    });

    it('skips a shot whose length is not known yet', () => {
        expect(timelineLength({ clips: [{ take: 'x', in: 0 }, { take: 'y', out: 2 }] })).toBe(2);
    });
});

describe('the keyboard on the timeline (t24)', async () => {
    const Alpine = (await import('alpinejs')).default;
    const { timelineEditorView } = await import('../../resources/assets/js/app/timeline-editor.js');
    timelineEditorView();
    const factory = Alpine.data.mock.calls.find(([name]) => name === 'timelineEditor')[1];
    const editor = (timeline, time) => Object.assign(factory('m', 't'), { timeline: { titles: [], overlays: [], audio: [], subtitles: { cues: [] }, ...timeline }, time, durations: { a: 10 }, touch() {} });

    it('Q keeps a shot from the playhead on, with its transition; W ends it there', () => {
        const q = editor({ clips: [{ take: 'a', in: 0, out: 2 }, { take: 'a', in: 1, out: 5, transition: { type: 'dissolve', duration: 0.5 } }] }, 3);
        q.sel = { kind: 'clip', index: 1 };
        q.trimAtPlayhead('start');
        expect(q.timeline.clips[1]).toMatchObject({ in: 2.5, out: 5, transition: { type: 'dissolve' } });

        const w = editor({ clips: [{ take: 'a', in: 1, out: 5 }] }, 1.5);
        w.sel = { kind: 'clip', index: 0 };
        w.trimAtPlayhead('end');
        expect(w.timeline.clips[0]).toMatchObject({ in: 1, out: 2.5 });
    });

    it('Q and W trim a sound from its source, and Alt arrows move a title whole', () => {
        const e = editor({ clips: [{ take: 'a', in: 0, out: 10 }], titles: [{ start: 1, end: 3 }], audio: [{ take: 'a', start: 2, in: 1, out: 8 }] }, 4);
        e.sel = { kind: 'track', index: 0 };
        e.trimAtPlayhead('start');
        expect(e.timeline.audio[0]).toMatchObject({ start: 4, in: 3, out: 8 });
        e.time = 5;
        e.trimAtPlayhead('end');
        expect(e.timeline.audio[0]).toMatchObject({ start: 4, in: 3, out: 4 });

        e.sel = { kind: 'title', index: 0 };
        e.nudge(0.1);
        expect(e.timeline.titles[0]).toEqual({ start: 1.1, end: 3.1 });
    });
});

const { clipSpans, ticks, timecode } = await import('../../resources/assets/js/app/timeline-editor.js');

describe('the timeline blocks (t24)', () => {
    it('places each shot where the server would, overlaps included, and flags unmeasured takes', () => {
        const timeline = { clips: [
            { take: 'a', in: 0.2, out: 3.0 },
            { take: 'b', out: 2.5, transition: { type: 'dissolve', duration: 0.5 } },
            { take: 'x' },
        ] };
        const spans = clipSpans(timeline, { a: 7 });
        expect(spans.map((s) => [s.start, s.span, s.join, s.known])).toEqual([[0, 2.8, 0, true], [2.3, 2.5, 0.5, true], [4.8, 3, 0, false]]);
    });

    it('rules the timeline with readable ticks', () => {
        expect(ticks(10, 30)).toEqual([0, 2, 4, 6, 8, 10]);
        expect(ticks(3, 200)).toEqual([0, 0.5, 1, 1.5, 2, 2.5, 3]);
        expect(timecode(65.26)).toBe('1:05.3');
    });
});

describe('a new take that came back before a render (04/10)', async () => {
    const Alpine = (await import('alpinejs')).default;
    const toast = (await import('../../resources/assets/js/base/toast')).toast;
    toast.success = () => {};
    const { timelineEditorView } = await import('../../resources/assets/js/app/timeline-editor.js');
    timelineEditorView();
    const factory = Alpine.data.mock.calls.find(([name]) => name === 'timelineEditor')[1];
    const editor = (takes, createdAt) => {
        const touched = { n: 0 };
        const e = Object.assign(factory('m', 't'), {
            timeline: { titles: [], overlays: [], audio: [], subtitles: { cues: [] }, clips: [{ take: 'old', in: 0.3, out: 2.8 }, { take: 'b', in: 0, out: 2 }] },
            data: { created_at: createdAt, takes }, durations: { old: 5, b: 3 }, touch() { touched.n++; },
        });
        return [e, touched];
    };

    it('goes back in place on load when asked for after the version shown, keeping the shot length', () => {
        const [e, touched] = editor([{ id: 'new', kind: 'video', url: '/new.mp4', replaces: 'old', made_at: 200 }], 100);
        e.restoreTakes();
        expect(e.timeline.clips[0]).toMatchObject({ take: 'new', in: 0, out: 2.5 });
        expect(touched.n).toBe(1);
    });

    it('stays in Media once a later version was rendered, or when still being made', () => {
        const [rendered] = editor([{ id: 'new', kind: 'video', url: '/new.mp4', replaces: 'old', made_at: 200 }], 300);
        rendered.restoreTakes();
        expect(rendered.timeline.clips[0].take).toBe('old');
        const [pending] = editor([{ id: 'new', kind: 'video', url: null, status: 'pending', replaces: 'old', made_at: 200 }], 100);
        pending.restoreTakes();
        expect(pending.timeline.clips[0].take).toBe('old');
    });
});
