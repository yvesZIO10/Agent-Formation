'use strict';

import '../../css/studio-cinema.css';
import '../../css/timeline.css';
import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { isSuccess } from './item-state.js';
import { __ } from '../base/translate';
import {
    FORMATS, LIMITS, MOTIONS, clipSpans, clone, cornerPlacement, overlaysAt, pictureStyle, problems,
    renderSeconds, snap, splitClip, textPlacement, ticks, timecode, timelineLength, withDefaults,
} from './timeline-model.js';
import { LiveStage } from './timeline-stage.js';
import { cinemaWheelView } from './cinema-wheel.js';
import { resizablePanel } from '../base/panel-resize.js';

/**
 * The retouch editor of an Agent's edit (t16 lot 2, t24). It edits the same timeline the Agent
 * wrote and asks the server for a new version; nothing is rendered in the browser except a live
 * impression of the edit (timeline-stage.js), so a change shows at once.
 *
 * t24 (30/09): rebuilt on the experience of CapCut and Canva with Avatawork's V5 pieces -- a rail of
 * sections, the film on a stage, a timeline with tracks, one section at a time in the right panel,
 * choices made by picking a tile, a notch or a switch rather than typing numbers.
 */
export { ADJUSTMENTS, EFFECTS, FORMATS, LOOKS, MOTIONS, TRANSITIONS, clipLength, clipSpans, ticks, timecode, timelineLength, withDefaults } from './timeline-model.js';

/**
 * A shot's identity on the timeline, so Alpine can move its block when the list is reordered.
 * A duplicated shot is a new object, hence a new key; the document itself carries nothing.
 */
const clipKeys = new WeakMap();
let clipSeq = 0;
/** The brand typefaces loaded in this page, by take (t24). */
const faces = new Map();
/** The Studio box's last priced choices, its timer and the latest request (t24): out of Alpine's state. */
const priced = { key: '', timer: null, seq: 0 };
/** The right panel's width the person chose in the editor (t24). */
const PANEL_WIDTH = 'timeline-panel-width';
const TRACKS_HIDDEN = 'timeline-tracks-hidden';
/** The pictures of the Studio box's « + » already kept in the work, by file (t24). */
const kept = new WeakMap();
export function keyOf(clip) {
    const raw = (typeof Alpine.raw === 'function' ? Alpine.raw(clip) : clip) || clip;
    if (!clipKeys.has(raw)) clipKeys.set(raw, `c${++clipSeq}`);
    return clipKeys.get(raw);
}

/** Choices, as tiles and notches. Labels are read when shown, once the catalogue has loaded. */
export const choices = {
    speeds: () => [0.25, 0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4].map((v) => ({ value: v, big: `${String(v).replace('.', ',')}×`, label: v < 1 ? __('Slow motion') : v > 1 ? __('Faster') : __('Normal') })),
    curves: () => [
        { key: 'none', a: 1, b: null, label: __('Steady') },
        { key: 'accelerate', a: 0.5, b: 2, label: __('Speeds up') },
        { key: 'decelerate', a: 2, b: 0.5, label: __('Slows down') },
        { key: 'flash-in', a: 3, b: 1, label: __('Rush in') },
        { key: 'flash-out', a: 1, b: 3, label: __('Rush out') },
        { key: 'glide', a: 0.5, b: 1, label: __('Glide in') },
    ],
    transitions: () => [
        ['', __('Cut')], ['fade', __('Crossfade')], ['dissolve', __('Dissolve')], ['fadeblack', __('Through black')], ['fadewhite', __('Through white')],
        ['wipeleft', __('Wipe left')], ['wiperight', __('Wipe right')], ['wipeup', __('Wipe up')], ['wipedown', __('Wipe down')],
        ['slideleft', __('Slide left')], ['slideright', __('Slide right')], ['slideup', __('Slide up')], ['slidedown', __('Slide down')],
        ['smoothleft', __('Glide left')], ['smoothright', __('Glide right')], ['circleopen', __('Circle open')], ['circleclose', __('Circle close')], ['zoomin', __('Zoom through')],
    ].map(([value, label]) => ({ value, label })),
    transitionTimes: () => [{ value: 0.3, big: '0,3 s', label: __('Quick') }, { value: 0.5, big: '0,5 s', label: __('Normal') }, { value: 1, big: '1 s', label: __('Slow') }, { value: 2, big: '2 s', label: __('Very slow') }],
    looks: () => [['none', __('Original')], ['warm', __('Warm')], ['cool', __('Cool')], ['film', __('Film')], ['bw', __('Black and white')], ['vivid', __('Vivid')], ['soft', __('Soft')]].map(([value, label]) => ({ value, label })),
    effects: () => [['blur', __('Blur')], ['sharpen', __('Sharpness')], ['grain', __('Grain')], ['vignette', __('Vignette')], ['glow', __('Glow')], ['chromatic', __('Chromatic aberration')], ['stutter', __('Choppy frame rate')]].map(([value, label]) => ({ value, label })),
    amounts: () => [{ value: 0.25, big: '25 %', label: __('Light') }, { value: 0.5, big: '50 %', label: __('Medium') }, { value: 0.75, big: '75 %', label: __('Strong') }, { value: 1, big: '100 %', label: __('Maximum') }],
    motions: () => [['', __('Still')], ['zoom-in', __('Push in')], ['zoom-out', __('Pull out')], ['pan-right', __('Pan right')], ['pan-left', __('Pan left')], ['tilt-up', __('Tilt up')], ['tilt-down', __('Tilt down')]].map(([value, label]) => ({ value, label })),
    strengths: () => [{ value: 1.12, big: '+12 %', label: __('Subtle') }, { value: 1.25, big: '+25 %', label: __('Medium') }, { value: 1.45, big: '+45 %', label: __('Strong') }],
    fits: () => [{ value: 'cover', label: __('Fill the frame'), icon: 'ti-arrows-maximize' }, { value: 'contain', label: __('Whole picture'), icon: 'ti-arrows-minimize' }, { value: 'blur', label: __('Whole, blurred behind'), icon: 'ti-blur' }],
    formats: () => [
        { value: '9:16', label: __('Vertical'), hint: 'TikTok · Reels · Shorts' },
        { value: '16:9', label: __('Landscape'), hint: 'YouTube · web' },
        { value: '1:1', label: __('Square'), hint: 'Instagram · LinkedIn' },
        { value: '4:5', label: __('Portrait'), hint: 'Instagram · Facebook' },
    ],
    loudness: () => [
        { value: -14, label: __('Social networks'), hint: 'YouTube · TikTok · Instagram', icon: 'ti-brand-youtube' },
        { value: -16, label: __('Streaming and podcasts'), hint: 'Spotify · Apple', icon: 'ti-headphones' },
        { value: -23, label: __('European TV'), hint: 'EBU R128', icon: 'ti-device-tv' },
        { value: -24, label: __('US TV'), hint: 'ATSC A/85', icon: 'ti-device-tv-old' },
    ],
    duckings: () => [{ value: 0.4, big: '−40 %', label: __('A little') }, { value: 0.7, big: '−70 %', label: __('Clearly') }, { value: 0.9, big: '−90 %', label: __('Almost off') }],
    fades: () => [{ value: 0, big: '—', label: __('None') }, { value: 0.5, big: '0,5 s', label: __('Short') }, { value: 1.5, big: '1,5 s', label: __('Soft') }, { value: 3, big: '3 s', label: __('Long') }],
    titleFades: () => [{ value: 0, big: '—', label: __('None') }, { value: 0.3, big: '0,3 s', label: __('Quick') }, { value: 0.6, big: '0,6 s', label: __('Soft') }, { value: 1, big: '1 s', label: __('Slow') }],
    roles: () => [{ value: 'music', label: __('Music'), icon: 'ti-music' }, { value: 'voice', label: __('Voice'), icon: 'ti-microphone' }, { value: 'sfx', label: __('Sound effect'), icon: 'ti-wave-sine' }],
    textStyles: () => [
        { key: 'plain', color: '#FFFFFF', box: false, box_color: '#000000', label: __('White') },
        { key: 'band', color: '#FFFFFF', box: true, box_color: '#000000', label: __('White on black') },
        { key: 'paper', color: '#111111', box: true, box_color: '#FFFFFF', label: __('Black on white') },
        { key: 'sun', color: '#FFD600', box: false, box_color: '#000000', label: __('Yellow') },
        { key: 'marker', color: '#111111', box: true, box_color: '#FFD600', label: __('Highlighter') },
        { key: 'ink', color: '#111111', box: false, box_color: '#000000', label: __('Black') },
    ],
    sizes: () => [{ value: 0.7, big: 'S', label: __('Small') }, { value: 1, big: 'M', label: __('Medium') }, { value: 1.35, big: 'L', label: __('Large') }, { value: 1.8, big: 'XL', label: __('Very large') }],
    logoSizes: () => [{ value: 0.1, big: '10 %', label: __('Discreet') }, { value: 0.15, big: '15 %', label: __('Small') }, { value: 0.25, big: '25 %', label: __('Medium') }, { value: 0.4, big: '40 %', label: __('Large') }],
    swatches: () => ['#FFFFFF', '#111111', '#FFD600', '#F2B84B', '#FF5A5F', '#3DDC97', '#4DA3FF', '#B388FF'],
    subtitleModes: () => [
        { value: 'lines', label: __('Short phrases'), hint: __('Two lines at most, as they are said') },
        { value: 'words', label: __('One word at a time'), hint: __('Big, centred, in capitals') },
        { value: 'karaoke', label: __('Karaoke'), hint: __('Each word lights up as it is said') },
    ],
};

/** The base sizes of a title and a subtitle line at 1080 px, scaled to the film's short side. */
const TITLE_BASE = 64;
const CUE_BASE = 54;

export function timelineEditorView() {
    cinemaWheelView();

    Alpine.data('timelineEditor', (missionId, timelineId) => ({
        missionId,
        timelineId,
        loading: true,
        rendering: false,
        data: null,
        timeline: null,
        durations: {},
        dirty: false,
        // The draft (t30): the edit as it stands, kept on the server apart from its versions.
        /** Changes made since the last draft kept: leaving asks first only while this is true. */
        pending: false,
        /** '' | 'saving' | 'saved' | 'failed' */
        draftState: '',
        draftAt: null,
        hasDraft: false,
        /** Only the newest version of an edit takes a draft: an older one keeps the leave prompt. */
        draftable: true,
        _draftTimer: null,
        choices,
        keyOf,
        timecode,
        /** « 0,75 » in French: the wheel showed 0,75× and the sentence 0.75× (04/10). */
        speedLabel: (value) => Number(value || 1).toLocaleString(document.documentElement.lang || undefined),

        // ---- Loading --------------------------------------------------------------------------

        init() {
            // Called from the Studio's box and the capture box, whose scope is their own component (its `select`,
            // its `$root`): these keep the editor as `this` wherever they are called from (t24).
            for (const name of ['prepareIsland', 'launchStudio', 'studioReady', 'studioCost', 'studioEnter', 'schedulePrice', 'importSound', 'importFile']) {
                this[name] = this[name].bind(this);
            }
            this.load();
            this.sizePanel();
            // On a phone the panel covers the film: it opens from the bottom bar, never by itself (t24).
            if (window.matchMedia?.('(max-width: 1023px)').matches && window.sidebar?.isOpen('settings')) window.sidebar.close();
            this.paneOpen = !!window.sidebar?.isOpen('settings');
            window.addEventListener('sidebar-change', (e) => { this.paneOpen = e.detail.open && e.detail.key === 'settings'; });
            // Leaving with retouches not rendered, or while a voice is recorded, is asked first. Only then: with no
            // handler set the page stays in the browser's back-forward cache, as Meetings does (motion-navigation test).
            const guard = () => { window.onbeforeunload = (this.draftable && this.can('edit') ? this.pending : this.dirty) || this.capturing ? (e) => { e.preventDefault(); e.returnValue = ''; return ''; } : null; };
            this.$watch('dirty', guard);
            this.$watch('pending', guard);
            this.$watch('draftable', guard);
            // A hidden tab stops the picture's clock but not the sound: playback pauses instead of running on
            // blind and jumping ahead on the way back (recette 01/10).
            document.addEventListener('visibilitychange', () => { if (document.hidden) { this.flushDraft(); if (this.playing) this.pause(); } });
            window.addEventListener('pagehide', () => this.flushDraft());
            this.$watch('capturing', guard);
        },

        /**
         * The right panel (t24): 440 px rather than the app's 360, so the Studio's box and the tiles breathe, and
         * the person's to size with the handle on its edge (the one Canvas uses). The stage keeps 720 px at least.
         */
        sizePanel() {
            resizablePanel({ handle: document.getElementById('sidebar-resizer'), property: '--sidebar-width', key: PANEL_WIDTH, min: 360, free: 720, initial: 440 });
        },

        load() {
            this.loading = true;
            return api.get(`/missions/${this.missionId}/timelines/${this.timelineId}`)
                .then((response) => {
                    this.data = response.data;
                    // Someone who may only watch the edit gets the film and its timeline, no settings (t24).
                    if (!this.can('edit') && this.paneOpen) window.sidebar?.close();
                    this.reset(withDefaults(response.data.timeline));
                    const draft = this.can('edit') ? response.data.draft : null;
                    if (draft?.timeline) {
                        this.timeline = withDefaults(draft.timeline);
                        this.commit();
                        this.refresh();
                        this.hasDraft = true;
                        this.draftAt = draft.saved_at;
                        this.draftState = 'saved';
                        toast.show(__('Your draft of :time was picked up where you left it.').replace(':time', this.draftTime()), 'ti ti-device-floppy');
                    }
                    if (this.can('edit')) this.restoreTakes();
                    this.previewTakes();
                    if (this.pendingTakes().length) this.watchTakes();
                    if (response.data.upscale?.status === 'pending') this.watchUpscale();
                })
                .catch(() => {})
                .finally(() => { this.loading = false; });
        },

        /** Starts from a document: no history, nothing to render. */
        reset(timeline) {
            this.timeline = timeline;
            this._original = JSON.stringify(timeline);
            this._snapshot = this._original;
            this.history = { past: [], future: [] };
            this.dirty = false;
            clearTimeout(this._draftTimer);
            this.pending = false;
            this.hasDraft = false;
            this.draftState = '';
            this.draftAt = null;
            this.draftable = true;
            if (this.sel && !this.item(this.sel)) this.sel = null;
            this.refresh();
        },

        takes(kind) { return (this.data?.takes || []).filter((take) => take.kind === kind && take.status !== 'pending' && take.status !== 'failed'); },
        takeOf(id) { return (this.data?.takes || []).find((t) => t.id === id) || null; },
        takeTitle(id) { return this.takeOf(id)?.title || __('Take'); },
        takeUrl(id) { return this.takeOf(id)?.url || ''; },
        pendingTakes() { return (this.data?.takes || []).filter((t) => t.status === 'pending'); },
        /**
         * Something is said in the edit (t24): a voice track, or a shot whose own sound is heard -- what the
         * server transcribes into subtitles (a ramped shot is silent in the film).
         */
        hasSpeech() {
            return (this.timeline?.audio || []).some((track) => this.roleOf(track) === 'voice')
                || (this.timeline?.clips || []).some((clip) => Number(clip.volume) > 0 && !clip.speed_end && this.takeOf(clip.take)?.kind === 'video');
        },

        // ---- The brand's typefaces (t24) ---------------------------------------------------------

        /** The CSS family of a typeface of the work, loaded once from its file; the render's default without one. */
        fontFamily(id) {
            const fallback = "'DejaVu Sans', Verdana, Arial, sans-serif";
            if (!id) return fallback;
            // Out of Alpine's state: drawing a text must not change what is drawn.
            if (!faces.has(id) && this.takeUrl(id) && typeof FontFace === 'function') {
                const face = new FontFace(`tl-font-${id}`, `url("${this.takeUrl(id)}")`);
                faces.set(id, face);
                face.load().then((loaded) => document.fonts.add(loaded)).catch(() => {});
            }
            return `"tl-font-${id}", ${fallback}`;
        },
        fontName(take) { return (take?.title || __('Typeface')).replace(/\.(ttf|otf|woff2?)$/i, '').replace(/[-_]+/g, ' '); },

        // ---- Take previews (strip of frames, length, waveform) -----------------------------

        previews: {},
        _queue: [],
        _busy: 0,

        /**
         * Each take's strip of frames, length and waveform, from the server (a few kB each, kept):
         * what the timeline, the tiles and the stage's stills are drawn with. Three at a time.
         */
        previewTakes() {
            for (const take of this.data?.takes || []) {
                if (take.kind === 'lut' || take.status === 'pending' || take.status === 'failed' || this.previews[take.id] || this._queue.includes(take.id)) continue;
                this._queue.push(take.id);
            }
            this.pumpPreviews();
        },
        pumpPreviews() {
            while (this._busy < 3 && this._queue.length) {
                const id = this._queue.shift();
                this._busy++;
                api.get(`/missions/${this.missionId}/timelines/${this.timelineId}/takes/${id}`, {}, { errorHandler: false })
                    .then((response) => this.cutStrip(id, response.data))
                    .catch(() => this.measure(id))
                    .finally(() => { this._busy--; this.pumpPreviews(); });
            }
        },
        /** The strip cut into its frames (one small JPEG each), for <img> tiles that crop as they should. */
        async cutStrip(id, preview) {
            const info = { kind: preview.kind, duration: preview.duration, peaks: preview.peaks || null, frames: [], aspect: 16 / 9 };
            if (preview.duration) this.durations = { ...this.durations, [id]: Math.round(preview.duration * 100) / 100 };
            if (preview.strip && preview.frames) {
                const image = new Image();
                image.src = preview.strip;
                await image.decode().catch(() => null);
                const w = Math.floor(image.naturalWidth / preview.frames);
                const h = image.naturalHeight;
                if (w && h) {
                    info.aspect = w / h;
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    const context = canvas.getContext('2d');
                    for (let f = 0; f < preview.frames; f++) {
                        context.drawImage(image, f * w, 0, w, h, 0, 0, w, h);
                        info.frames.push(canvas.toDataURL('image/jpeg', 0.82));
                    }
                }
            }
            this.previews = { ...this.previews, [id]: info };
            this.refresh();
        },
        /** Without the server's preview (no ffmpeg), the browser reads the length itself. */
        measure(id) {
            const take = this.takeOf(id);
            if (!take?.url || take.kind === 'image' || this.durations[id] !== undefined) return;
            const media = document.createElement(take.kind === 'video' ? 'video' : 'audio');
            media.preload = 'metadata';
            media.onloadedmetadata = () => { this.durations = { ...this.durations, [id]: Math.round(media.duration * 100) / 100 }; this.refresh(); };
            media.src = take.url;
        },
        /** A still of a take near a second of it, from its strip; its image for a picture. */
        frameOf(id, second = null) {
            const info = this.previews[id];
            const take = this.takeOf(id);
            // A picture: its small copy from the server when known (a PNG can weigh megabytes), else the file.
            if (take?.kind === 'image') return info?.frames?.[0] || take.url;
            if (!info?.frames?.length) return null;
            if (second === null || !info.duration) return info.frames[Math.floor(info.frames.length / 2)];
            const f = Math.floor((Math.max(0, second) / info.duration) * info.frames.length);
            return info.frames[Math.max(0, Math.min(info.frames.length - 1, f))];
        },
        /** The film strip of a shot on the timeline: as many stills as fit in its block. */
        strip(index) {
            const clip = this.timeline.clips[index];
            const span = this.spans()[index];
            const info = this.previews[clip.take];
            const width = Math.max(6, this.px(span.span - span.join));
            const cell = Math.max(24, 64 * (info?.aspect || 16 / 9));
            const n = Math.max(1, Math.min(12, Math.round(width / cell)));
            return Array.from({ length: n }, (_, k) => this.frameOf(clip.take, Number(clip.in || 0) + ((k + 0.5) / n) * span.source));
        },
        /** A still of the shot chosen (or of the frame under the playhead): what the tiles preview on. */
        tileFrame() {
            const index = this.sel?.kind === 'clip' ? this.sel.index : this.currentClip();
            const clip = this.timeline?.clips?.[index];
            if (!clip) return null;
            return this.frameOf(clip.take, Number(clip.in || 0) + (this.spans()[index]?.source || 1) / 2);
        },
        /** The stills of the shots either side of a join, for the transition tiles. */
        joinFrames(index) {
            const a = this.timeline?.clips?.[index - 1];
            const b = this.timeline?.clips?.[index];
            return [a ? this.frameOf(a.take, a.out ?? this.durations[a.take] ?? null) : null, b ? this.frameOf(b.take, Number(b.in || 0) + 0.3) : null];
        },
        waveform(track) {
            const peaks = this.previews[track.take]?.peaks;
            if (!peaks?.length) return [];
            const duration = this.previews[track.take].duration || 1;
            const from = Number(track.in || 0) / duration;
            const to = (track.out ?? duration) / duration;
            const slice = peaks.slice(Math.floor(from * peaks.length), Math.ceil(to * peaks.length));
            const width = this.px(this.trackSpan(track));
            const bars = Math.max(4, Math.min(slice.length, Math.floor(width / 3)));
            return Array.from({ length: bars }, (_, k) => Math.max(0.08, slice[Math.floor((k / bars) * slice.length)] || 0));
        },

        // ---- History ---------------------------------------------------------------------------

        history: { past: [], future: [] },
        _snapshot: null,
        _original: null,
        _commit: null,

        /** Something changed: kept for Undo (a burst of slider moves makes one step), and played at once. */
        touch() {
            this.dirty = true;
            this.queueDraft();
            clearTimeout(this._commit);
            this._commit = setTimeout(() => this.commit(), 400);
            this.refresh();
        },
        commit() {
            clearTimeout(this._commit);
            const now = JSON.stringify(this.timeline);
            // A gesture that changed nothing (a click on a shot) leaves the edit as it was: not « modified ».
            if (now === this._snapshot) { this.dirty = now !== this._original; return; }
            this.history.past.push(this._snapshot);
            if (this.history.past.length > 100) this.history.past.shift();
            this.history.future = [];
            this._snapshot = now;
            this.dirty = now !== this._original;
        },
        canUndo() { return this.history.past.length > 0 || (this.timeline && JSON.stringify(this.timeline) !== this._snapshot); },
        canRedo() { return this.history.future.length > 0; },
        undo() {
            this.commit();
            if (!this.history.past.length) return;
            this.history.future.push(this._snapshot);
            this._snapshot = this.history.past.pop();
            this.restore();
        },
        redo() {
            if (!this.history.future.length) return;
            this.history.past.push(this._snapshot);
            this._snapshot = this.history.future.pop();
            this.restore();
        },
        restore() {
            this.timeline = JSON.parse(this._snapshot);
            this.dirty = this._snapshot !== this._original;
            this.queueDraft();
            if (this.sel && !this.item(this.sel)) this.sel = null;
            this.refresh();
        },
        /** Back to the version shown, every change dropped. */
        revert() {
            const had = this.hasDraft;
            this.reset(withDefaults(this.data.timeline));
            // The draft is dropped on the server too: sent as the version itself, it is cleared.
            if (had) { this.hasDraft = true; this.saveDraft(); }
            toast.success(__('Back to the version shown.'));
        },

        // ---- Draft (t30) -------------------------------------------------------------------------

        /** A few seconds after the last change, the edit is kept as a draft: nothing to remember, nothing lost. */
        queueDraft() {
            if (!this.can('edit') || !this.draftable) return;
            this.pending = true;
            clearTimeout(this._draftTimer);
            this._draftTimer = setTimeout(() => this.saveDraft(), 3000);
        },
        /** The tab is hidden or closing: keep what was changed now, in a request that outlives the page. */
        flushDraft() {
            if (this.pending) this.saveDraft({ keepalive: true });
        },
        async saveDraft({ keepalive = false, announce = false } = {}) {
            clearTimeout(this._draftTimer);
            if (!this.can('edit') || !this.draftable || !this.timeline || this.rendering) return;
            this.commit();
            const sending = JSON.stringify(this.timeline);
            // Put back as the version: nothing to keep, unless a draft is there to be cleared.
            if (sending === this._original && !this.hasDraft) { this.pending = false; return; }
            this.draftState = 'saving';
            try {
                const response = await api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/draft`, { timeline: this.timeline }, { errorHandler: false, keepalive });
                const result = response.data || {};
                if (result.reason === 'not_latest') { this.draftable = false; this.draftState = ''; this.pending = false; return; }
                this.hasDraft = !!result.saved;
                this.draftAt = result.saved ? result.saved_at : null;
                this.draftState = result.saved ? 'saved' : '';
                // Changed again while it travelled: the next save follows.
                this.pending = JSON.stringify(this.timeline) !== sending;
                if (this.pending) this.queueDraft();
                else if (announce && result.saved) toast.success(__('Draft saved.'));
            } catch {
                // Stays pending: the leave prompt stays, and the next change tries again.
                this.draftState = 'failed';
            }
        },
        draftTime() {
            return this.draftAt ? new Date(this.draftAt * 1000).toLocaleTimeString(document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' }) : '';
        },
        /** What the head bar says about the draft; nothing when there is nothing to say. */
        draftLabel() {
            if (this.draftState === 'saving') return __('Saving…');
            if (this.draftState === 'failed') return __('Not saved');
            if (this.pending) return __('Not saved yet');
            if (this.draftState === 'saved') return __('Draft saved at :time').replace(':time', this.draftTime());
            return '';
        },

        // ---- Selection and panel -----------------------------------------------------------------

        sel: null,
        section: 'media',
        back: null,
        paneOpen: false,
        more: false,

        item(sel = this.sel) {
            if (!sel || !this.timeline) return null;
            const list = { clip: this.timeline.clips, title: this.timeline.titles, overlay: this.timeline.overlays, track: this.timeline.audio, cue: this.timeline.subtitles.cues }[sel.kind];
            return list?.[sel.index] || null;
        },
        isSel(kind, index) { return this.sel?.kind === kind && this.sel.index === index; },
        /** Picks an item: its bar shows above the stage, the panel follows when it is open. */
        select(kind, index, { seek = true, open = null } = {}) {
            this.sel = { kind, index };
            this.more = false;
            const item = this.item();
            if (!item) { this.sel = null; return; }
            if (seek) {
                const start = kind === 'clip' ? this.spans()[index].start + this.spans()[index].join : Number(item.start || 0);
                const end = kind === 'clip' ? this.spans()[index].start + this.spans()[index].span : Number(item.end ?? start + 1);
                // Inside the item, past a title's fade-in, so what is being edited shows.
                if (this.time < start || this.time > end) this.seek(kind === 'clip' ? start + 0.01 : start + Math.min(Number(item.fade ?? 0.3) + 0.1, (end - start) / 2));
            }
            if (open) this.openSection(open);
            else if (this.paneOpen && !this.section.startsWith(kind)) this.openSection(kind === 'clip' ? 'clip' : kind);
            // The keyboard stays on what was chosen, whichever track it sits on.
            this.$nextTick(() => this.$refs.tracks?.querySelector(`[data-item="${kind}:${index}"]`)?.focus({ preventScroll: true }));
        },
        /** Enter on an item of the timeline: chooses it, then opens its settings. */
        activate(kind, index) {
            if (this.isSel(kind, index)) this.openSection(kind);
            else this.select(kind, index);
        },
        deselect() {
            this.sel = null;
            this.more = false;
            if (this.section && /^(clip|title|overlay|track|cue)/.test(this.section)) this.openSection('media', false);
        },
        /** Opens the right panel on one section; `remember` keeps where Back leads. */
        openSection(key, show = true) {
            // Someone who may only watch the edit has nothing to set (t24).
            if (!this.can('edit')) return;
            if (key.includes(':') && key !== this.section) this.back = this.section?.includes(':') ? this.back : this.section;
            this.section = key;
            if (key === 'audio') this.loadCapture();
            if (show) window.sidebar?.open('settings');
        },
        goBack() { this.openSection(this.back || this.section.split(':')[0]); this.back = null; },
        sectionTitle() {
            return {
                media: __('Media'), generate: __('Create with AI'), text: __('Text'), subtitles: __('Subtitles'), audio: __('Audio'),
                transitions: __('Transitions'), effects: __('Effects'), filters: __('Filters and colour'), logo: __('Logo'), format: __('Format'),
                clip: `${__('Shot')} ${(this.sel?.index ?? 0) + 1}`, 'clip:take': __('Replace the shot'), 'clip:trim': __('Trim'), 'clip:speed': __('Speed'),
                'clip:transition': __('Transition in'), 'clip:frame': __('Framing and camera move'), 'clip:color': __('Colour of the shot'), 'clip:effects': __('Effects of the shot'),
                'clip:sound': __('Sound of the shot'), 'clip:key': __('Green screen'), 'clip:regen': __('Make this shot again'),
                title: __('Title'), overlay: __('Logo'), track: __('Sound track'), cue: __('Subtitle line'),
            }[this.section] || __('Retouch the edit');
        },
        /** A shot's properties with their current value, for the list at the root of its panel. */
        clipSummary(key) {
            const clip = this.item();
            if (!clip) return '';
            const index = this.sel.index;
            switch (key) {
                case 'take': return this.takeTitle(clip.take);
                case 'trim': return timecode(this.spans()[index]?.span || 0);
                case 'speed': return clip.speed_end ? `${this.speedLabel(clip.speed)}× → ${this.speedLabel(clip.speed_end)}×` : `${this.speedLabel(clip.speed)}×`;
                case 'transition': return index === 0 ? __('Opens the film') : (choices.transitions().find((t) => t.value === (clip.transition?.type || ''))?.label || __('Cut'));
                case 'frame': return [choices.fits().find((f) => f.value === (clip.fit || this.timeline.format.fit))?.label, clip.motion ? choices.motions().find((m) => m.value === this.motionName(clip))?.label || __('Custom') : null].filter(Boolean).join(' · ');
                case 'color': return this.graded(clip.grade) ? __('Adjusted') : __('As the film');
                case 'effects': return clip.effects.length ? clip.effects.map((e) => choices.effects().find((c) => c.value === e.type)?.label).join(', ') : __('None');
                case 'sound': return Number(clip.volume) > 0 ? `${Math.round(clip.volume * 100)} %` : __('Off');
                case 'key': return clip.key ? __('On') : __('Off');
                default: return '';
            }
        },

        // ---- Geometry of the timeline ------------------------------------------------------------

        zoom: 1,
        trackWidth: 0,
        snapping: true,
        /** The tracks folded away, the film with all the height (02/10); remembered on this browser only. */
        tracksHidden: (() => { try { return localStorage.getItem(TRACKS_HIDDEN) === '1'; } catch { return false; } })(),
        toggleTracks() {
            this.tracksHidden = !this.tracksHidden;
            try { localStorage.setItem(TRACKS_HIDDEN, this.tracksHidden ? '1' : '0'); } catch { /* private window: not remembered */ }
        },
        spans() { return clipSpans(this.timeline, this.durations); },
        length() { return timelineLength(this.timeline, this.durations); },
        extent() {
            const last = this.spans().at(-1);
            const film = last ? last.start + last.span : 0;
            const tracks = (this.timeline?.audio || []).map((t) => Number(t.start || 0) + this.trackSpan(t));
            const items = [...(this.timeline?.titles || []), ...(this.timeline?.overlays || [])].map((t) => Number(t.end || 0));
            return Math.max(1, film, ...items, ...tracks.filter((v) => v < film + 30));
        },
        pps() { return ((Math.max(240, this.trackWidth) - 48) / Math.max(1, this.extent())) * this.zoom; },
        px(seconds) { return Math.round(Number(seconds || 0) * this.pps()); },
        ticks() { return ticks(this.extent(), this.pps()); },
        tick(t) { return t < 60 ? `${Number.isInteger(t) ? t : t.toFixed(1)}s` : timecode(t); },
        observeTracks(el) {
            this.trackWidth = el.clientWidth;
            new ResizeObserver(() => { this.trackWidth = el.clientWidth; }).observe(el);
        },
        trackSpan(track) {
            const end = track.out ?? this.durations[track.take];
            const span = end ? Math.max(0, Number(end) - Number(track.in || 0)) : Math.max(0, this.length() - Number(track.start || 0));
            return Math.min(span, Math.max(0.1, this.length() - Number(track.start || 0)));
        },
        currentClip() {
            const spans = this.spans();
            let found = 0;
            spans.forEach((s, i) => { if (this.time >= s.start - 1e-6) found = i; });
            return found;
        },
        /** Seconds the film has at a point of the timeline. */
        timeAt(clientX) {
            const box = this.$refs.lanes.getBoundingClientRect();
            return Math.max(0, Math.min(this.length(), (clientX - box.left) / this.pps()));
        },
        /** Points a moved item sticks to: shot boundaries, the playhead, other items' edges. */
        snapPoints(except) {
            const points = [0, this.time, this.length()];
            this.spans().forEach((s) => points.push(s.start, s.start + s.span));
            this.timeline.titles.forEach((t, i) => { if (!(except?.kind === 'title' && except.index === i)) points.push(t.start, t.end); });
            this.timeline.overlays.forEach((t, i) => { if (!(except?.kind === 'overlay' && except.index === i)) points.push(t.start, t.end); });
            return points;
        },

        // ---- The stage (live impression of the edit) ----------------------------------------------

        stage: null,
        time: 0,
        playing: false,
        frameBox: { w: 0, h: 0 },
        _raf: null,
        _clock: 0,

        /** The film's size on the stage as Canva shows it, in % of its real pixels; null: fitted to the room (02/10). */
        stageZoom: null,
        fitScale: 1,
        stagePercent() { return Math.round((this.stageZoom ?? this.fitScale * 100)); },
        /** The stage's frame: as large as the room allows at the film's aspect ratio, or at the size chosen. */
        initStage(room, frame) {
            this.stage = new LiveStage(frame, (id) => this.takeOf(id), (id, s) => this.frameOf(id, s));
            const fit = () => {
                const { width, height } = this.timeline?.format || { width: 1920, height: 1080 };
                // The room's padding is kept clear: the film never runs under the bar above it (t24).
                const pad = getComputedStyle(room);
                const w = room.clientWidth - parseFloat(pad.paddingLeft) - parseFloat(pad.paddingRight);
                const h = room.clientHeight - parseFloat(pad.paddingTop) - parseFloat(pad.paddingBottom);
                this.fitScale = Math.min(w / width, h / height);
                const scale = this.stageZoom === null ? this.fitScale : this.stageZoom / 100;
                this.frameBox = { w: Math.max(1, Math.floor(width * scale)), h: Math.max(1, Math.floor(height * scale)) };
                this.refresh();
            };
            new ResizeObserver(fit).observe(room);
            this.$watch('timeline.format', fit);
            this.$watch('stageZoom', fit);
            fit();
        },
        /** Stage px per output px: what sizes the titles, the blur and the fringes like the render. */
        k() { return this.frameBox.h / Math.max(1, this.timeline?.format?.height || 1080); },
        refresh() {
            if (!this.stage || !this.timeline) return;
            const raw = Alpine.raw(this.timeline);
            this.stage.update(raw, clipSpans(raw, this.durations), this.durations, this.length(), this.k());
            if (!this.playing) this.stage.render(this.time, false);
        },
        togglePlay() { this.playing ? this.pause() : this.play(); },
        play() {
            if (!this.timeline?.clips.length) return;
            if (this.time >= this.length() - 0.05) this.time = 0;
            this.playing = true;
            this._clock = performance.now();
            const frame = (now) => {
                if (!this.playing) return;
                this.time = Math.min(this.length(), this.time + (now - this._clock) / 1000);
                this._clock = now;
                this.stage.render(this.time, true);
                this.follow();
                if (this.time >= this.length()) { this.pause(); return; }
                this._raf = requestAnimationFrame(frame);
            };
            this._raf = requestAnimationFrame(frame);
        },
        pause() {
            this.playing = false;
            cancelAnimationFrame(this._raf);
            this.stage?.pause();
            this.stage?.render(this.time, false);
        },
        seek(t) {
            this.time = Math.max(0, Math.min(this.length(), t));
            this._clock = performance.now();
            if (!this.playing) this.stage?.render(this.time, false);
            this.follow();
        },
        step(frames) {
            this.pause();
            this.seek(this.time + frames / Math.max(12, this.timeline?.format?.fps || 25));
        },
        jump(direction) {
            const bounds = [0, ...this.spans().map((s) => s.start + s.join), this.length()];
            const next = direction > 0 ? bounds.find((b) => b > this.time + 0.02) : [...bounds].reverse().find((b) => b < this.time - 0.02);
            this.seek(next ?? (direction > 0 ? this.length() : 0));
        },
        /** Keeps the playhead in view while the film plays. */
        follow() {
            const lane = this.$refs.tracks;
            if (!lane) return;
            const x = this.px(this.time) + 40;
            if (x < lane.scrollLeft || x > lane.scrollLeft + lane.clientWidth - 40) lane.scrollLeft = Math.max(0, x - lane.clientWidth / 3);
        },
        /** Dragging the playhead or clicking the ruler moves through the film. */
        scrub(event) {
            this.pause();
            this.seek(this.timeAt(event.clientX));
            const target = event.currentTarget;
            try { target.setPointerCapture(event.pointerId); } catch { /* a pointer the browser no longer tracks */ }
            const move = (e) => this.seek(this.timeAt(e.clientX));
            const up = () => { target.removeEventListener('pointermove', move); target.removeEventListener('pointerup', up); };
            target.addEventListener('pointermove', move);
            target.addEventListener('pointerup', up);
        },
        /** Titles, subtitle and logos on the stage, sized like the render. */
        showing() { return this.timeline ? overlaysAt(this.timeline, this.time) : { titles: [], cue: null, logos: [] }; },
        textStyle(size, color, position, kind, alpha = 1, font = null) {
            const k = this.k();
            return { ...textPlacement(position, kind), fontSize: `${size * k}px`, color, opacity: alpha, fontFamily: this.fontFamily(font) };
        },
        bandStyle(box, boxColor, size, alpha = 0.55) {
            if (!box) return {};
            const pad = size * 0.4 * this.k();
            const hex = boxColor.replace('#', '');
            const rgb = [0, 2, 4].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(' ');
            return { background: `rgb(${rgb} / ${alpha})`, padding: `${pad * 0.35}px ${pad}px`, lineHeight: 1.35 };
        },
        cueText(cue) { return this.timeline.subtitles.style.uppercase ? cue.text.toUpperCase() : cue.text; },
        logoStyle(overlay) {
            const w = this.frameBox.w * overlay.width;
            const m = this.frameBox.w * 0.04;
            const at = { 'top-left': { top: m, left: m }, 'top-right': { top: m, right: m }, 'bottom-left': { bottom: m, left: m }, 'bottom-right': { bottom: m, right: m } }[overlay.position];
            return at ? { width: `${w}px`, ...Object.fromEntries(Object.entries(at).map(([k, v]) => [k, `${v}px`])) } : { width: `${w}px`, ...cornerPlacement('center') };
        },
        /** What the stage cannot show, so no one takes it for the film. */
        approximations() {
            const t = this.timeline;
            if (!t) return [];
            return [
                t.lut ? __('the LUT') : null,
                t.match ? __('the colour match') : null,
                t.clips.some((c) => c.key) ? __('the green screen') : null,
                t.clips.some((c) => c.focus === 'auto') ? __('following the subject') : null,
                t.clips.some((c) => c.effects.some((e) => e.type === 'stutter')) || t.effects.some((e) => e.type === 'stutter') ? __('the choppy frame rate') : null,
            ].filter(Boolean);
        },

        // ---- Keyboard ------------------------------------------------------------------------------

        /** CapCut's shortcuts, where they mean the same here. */
        keydown(event) {
            // Ctrl S keeps the draft, from anywhere in the editor (a field included): not the browser's « save page ».
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && this.can('edit') && this.draftable) {
                event.preventDefault();
                this.saveDraft({ announce: true });
                return;
            }
            const target = event.target;
            if (target.closest?.('input, textarea, select, [contenteditable="true"], modal-element.open, .menu[data-open]')) return;
            const mod = event.ctrlKey || event.metaKey;
            const key = event.key;
            if (key === ' ' || key === 'k') { event.preventDefault(); this.togglePlay(); }
            else if (mod && key.toLowerCase() === 'z' && !event.shiftKey) { event.preventDefault(); this.undo(); }
            else if (mod && (key.toLowerCase() === 'y' || (key.toLowerCase() === 'z' && event.shiftKey))) { event.preventDefault(); this.redo(); }
            else if (mod && key.toLowerCase() === 'b') { event.preventDefault(); this.split(); }
            else if (mod && key.toLowerCase() === 'd') { event.preventDefault(); this.duplicateSelected(); }
            else if ((key === 'Delete' || key === 'Backspace') && this.sel) { event.preventDefault(); this.removeSelected(); }
            else if (key === 'Escape') { this.deselect(); }
            else if (key === 'Home') { event.preventDefault(); this.seek(0); }
            else if (key === 'End') { event.preventDefault(); this.seek(this.length()); }
            else if (key === 'ArrowLeft' && this.sel?.kind === 'clip' && event.altKey) { event.preventDefault(); this.moveClip(this.sel.index, -1); }
            else if (key === 'ArrowRight' && this.sel?.kind === 'clip' && event.altKey) { event.preventDefault(); this.moveClip(this.sel.index, 1); }
            else if ((key === 'ArrowLeft' || key === 'ArrowRight') && this.sel && event.altKey) { event.preventDefault(); this.nudge((key === 'ArrowLeft' ? -1 : 1) * (event.shiftKey ? 1 : 0.1)); }
            else if (!mod && !event.altKey && (key === 'q' || key === 'w') && this.sel) { event.preventDefault(); this.trimAtPlayhead(key === 'q' ? 'start' : 'end'); }
            else if (key === 'ArrowLeft') { event.preventDefault(); event.shiftKey ? this.seek(this.time - 1) : this.step(-1); }
            else if (key === 'ArrowRight') { event.preventDefault(); event.shiftKey ? this.seek(this.time + 1) : this.step(1); }
            else if (key === 'ArrowUp') { event.preventDefault(); this.jump(-1); }
            else if (key === 'ArrowDown') { event.preventDefault(); this.jump(1); }
            else if (mod && (key === '=' || key === '+')) { event.preventDefault(); this.zoom = Math.min(16, this.zoom * 1.5); }
            else if (mod && key === '-') { event.preventDefault(); this.zoom = Math.max(1, this.zoom / 1.5); }
        },

        // ---- Shots -------------------------------------------------------------------------------

        /** Cuts the shot under the playhead in two (Ctrl+B): both halves play exactly as the one did. */
        split() {
            const spans = this.spans();
            const index = this.sel?.kind === 'clip' && this.time >= spans[this.sel.index].start && this.time <= spans[this.sel.index].start + spans[this.sel.index].span ? this.sel.index : this.currentClip();
            const clip = this.timeline.clips[index];
            const span = spans[index];
            if (!clip || !span.known) { toast.error(__('Wait for the shot’s length, then cut it.')); return; }
            if (this.timeline.clips.length >= LIMITS.clips) { toast.error(__('An edit keeps 200 shots at most.')); return; }
            const halves = splitClip(clip, this.time - span.start, span.source);
            if (!halves) { toast.error(__('Put the playhead inside the shot, away from its ends, to cut it.')); return; }
            this.timeline.clips.splice(index, 1, ...halves);
            this.touch();
            this.select('clip', index + 1, { seek: false });
        },
        moveClip(index, step) {
            const target = index + step;
            if (target < 0 || target >= this.timeline.clips.length) return;
            const clips = this.timeline.clips;
            [clips[index], clips[target]] = [clips[target], clips[index]];
            // A transition belongs to a join, not a shot: the first shot has none.
            if (clips[0].transition) clips[0].transition = null;
            this.touch();
            this.select('clip', target, { seek: false });
        },
        /**
         * Sortable has already moved the block: put it back, then move the shot in the list and let
         * Alpine move the block again, so the two never disagree (see admin/list.js).
         */
        reorder(key, position, list) {
            const items = Array.from(list.querySelectorAll('[x-sort\\:item]'));
            const from = this.timeline.clips.findIndex((clip) => keyOf(clip) === key);
            const el = items.find((item) => item.dataset.key === key);
            if (from < 0 || !el || from === position) return;
            const rest = items.filter((item) => item !== el);
            if (from >= rest.length) rest.at(-1).after(el); else rest[from].before(el);
            this.timeline.clips.splice(position, 0, this.timeline.clips.splice(from, 1)[0]);
            if (this.timeline.clips[0].transition) this.timeline.clips[0].transition = null;
            this.touch();
            this.select('clip', position, { seek: false });
        },
        /** Drag a shot's edge: its in or out point follows, in the take's own seconds, within the take. */
        trim(event, index, side) {
            const clip = this.timeline.clips[index];
            const max = this.durations[clip.take] ?? (this.takeOf(clip.take)?.kind === 'image' ? 3600 : null);
            const from = { in: Number(clip.in || 0), out: Number(clip.out ?? max) };
            if (side === 'out' && !Number.isFinite(from.out)) return;
            const rate = Number(clip.speed || 1) / this.pps();
            const target = event.currentTarget;
            const x0 = event.clientX;
            try { target.setPointerCapture(event.pointerId); } catch { /* a pointer the browser no longer tracks */ }
            this.select('clip', index, { seek: false });
            const move = (e) => {
                const d = (e.clientX - x0) * rate;
                if (side === 'in') clip.in = Math.round(Math.min(from.out - 0.2, Math.max(0, from.in + d)) * 10) / 10;
                else clip.out = Math.round(Math.max(from.in + 0.2, Math.min(max ?? Infinity, from.out + d)) * 10) / 10;
                this.refresh();
            };
            const up = () => { ['pointermove', 'pointerup', 'pointercancel'].forEach((n) => target.removeEventListener(n, n === 'pointermove' ? move : up)); this.touch(); };
            target.addEventListener('pointermove', move);
            target.addEventListener('pointerup', up);
            target.addEventListener('pointercancel', up);
        },
        /** Replaces a shot's take, keeping its place and, as far as the new take allows, its length. */
        setTake(index, id) {
            const clip = this.timeline.clips[index];
            const take = this.takeOf(id);
            if (!clip || !take) return;
            const film = this.spans()[index]?.span || 3;
            clip.take = id;
            clip.in = 0;
            if (take.kind === 'image') {
                // A still needs its length said (the server cannot measure it).
                clip.out = Math.round(Math.max(1, film) * 10) / 10;
                clip.speed = 1;
                clip.speed_end = null;
            } else {
                const duration = this.durations[id];
                clip.out = duration ? Math.min(duration, Math.round(film * Number(clip.speed || 1) * 10) / 10) : null;
            }
            if (clip.key?.background === id) clip.key.background = null;
            this.touch();
        },
        /** Adds a take to the edit: after the shot chosen, or at the end. */
        addClip(id, at = null) {
            const take = this.takeOf(id);
            if (!take) return;
            if (this.timeline.clips.length >= LIMITS.clips) { toast.error(__('An edit keeps 200 shots at most.')); return; }
            const index = at ?? (this.sel?.kind === 'clip' ? this.sel.index + 1 : this.timeline.clips.length);
            const duration = this.durations[id];
            this.timeline.clips.splice(index, 0, {
                take: id, in: 0, out: take.kind === 'image' ? 3 : (duration ? Math.min(duration, 5) : null), speed: 1, speed_end: null, transition: null,
                grade: { exposure: 0, contrast: 0, saturation: 0, temperature: 0 }, motion: take.kind === 'image' ? clone(MOTIONS['zoom-in']) : null,
                effects: [], key: null, volume: 0, focus: null, fit: null,
            });
            this.touch();
            this.select('clip', index);
            toast.success(__('Shot added.'));
        },
        // ---- Drag and drop from the panel (02/10) ---------------------------------------------------

        /** What is being dragged from the panel, and the time it would land at on the timeline. */
        dragging: null,
        dropAt: null,
        dragTake(event, id, as) {
            this.dragging = { id, as };
            event.dataTransfer.effectAllowed = 'copy';
            event.dataTransfer.setData('text/plain', id);
        },
        dragEnd() { this.dragging = null; this.dropAt = null; },
        dragOver(event) {
            if (!this.dragging || !this.can('edit')) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            const t = Math.max(0, this.timeAt(event.clientX));
            // A shot goes between two shots: the line shows the join it will take.
            this.dropAt = this.dragging.as === 'clip' ? this.joinAt(t).time : Math.round(t * 10) / 10;
        },
        /** The join nearest a time: before the shot whose middle is past it. */
        joinAt(t) {
            const spans = this.spans();
            const index = spans.findIndex((s) => s.start + s.join + (s.span - s.join) / 2 > t);
            const at = index === -1 ? spans.length : index;
            return { index: at, time: at < spans.length ? spans[at].start + spans[at].join : this.length() };
        },
        dropTake(event) {
            const drag = this.dragging;
            this.dragEnd();
            if (!drag || !this.can('edit')) return;
            const t = Math.max(0, this.timeAt(event.clientX));
            if (drag.as === 'clip') { this.addClip(drag.id, this.joinAt(t).index); return; }
            if (drag.as === 'track') { this.addAudio(drag.id, { at: t }); return; }
            // A title carries its kind (title, line of text, call to action) where a take carries its id.
            if (drag.as === 'title') { this.addTitle(drag.id, t); return; }
            this.addOverlay(drag.id);
            const overlay = this.timeline.overlays.at(-1);
            if (overlay && overlay.take === drag.id) {
                overlay.start = Math.min(Math.round(t * 10) / 10, Math.max(0, this.length() - 0.5));
                this.touch();
            }
        },
        duplicateSelected() {
            if (!this.sel) return;
            const list = { clip: this.timeline.clips, title: this.timeline.titles, overlay: this.timeline.overlays, track: this.timeline.audio, cue: this.timeline.subtitles.cues }[this.sel.kind];
            const limit = { clip: LIMITS.clips, title: LIMITS.titles, overlay: LIMITS.overlays, track: LIMITS.audio, cue: LIMITS.cues }[this.sel.kind];
            if (list.length >= limit) { toast.error(__('This track is full.')); return; }
            const copy = clone(list[this.sel.index]);
            if (this.sel.kind !== 'clip' && copy.end !== undefined) { const d = copy.end - copy.start; copy.start = copy.end; copy.end = copy.start + d; }
            list.splice(this.sel.index + 1, 0, copy);
            this.touch();
            this.select(this.sel.kind, this.sel.index + 1, { seek: false });
        },
        removeSelected() {
            if (!this.sel) return;
            const { kind, index } = this.sel;
            if (kind === 'clip' && this.timeline.clips.length === 1) { toast.error(__('Keep at least one shot.')); return; }
            const list = { clip: this.timeline.clips, title: this.timeline.titles, overlay: this.timeline.overlays, track: this.timeline.audio, cue: this.timeline.subtitles.cues }[kind];
            list.splice(index, 1);
            if (kind === 'clip' && this.timeline.clips[0]?.transition) this.timeline.clips[0].transition = null;
            this.touch();
            this.deselect();
        },
        setSpeed(clip, value) { clip.speed = value; clip.speed_end = null; this.touch(); },
        curveOf(clip) { return choices.curves().find((c) => c.a === Number(clip.speed || 1) && (c.b ?? null) === (clip.speed_end ?? null))?.key || (clip.speed_end ? 'custom' : 'none'); },
        setCurve(clip, curve) { clip.speed = curve.a; clip.speed_end = curve.b; this.touch(); },
        /** An SVG path of a speed ramp, for its tile: speed up is up, on a log scale. */
        curvePath(a, b) {
            const y = (v) => 34 - (Math.log2(v) + 2) * 7;
            return `M6 ${y(a)} L58 ${y(b ?? a)}`;
        },
        setTransition(index, type, duration = null) {
            const clip = this.timeline.clips[index];
            if (!clip || index === 0) return;
            clip.transition = type ? { type, duration: duration ?? clip.transition?.duration ?? 0.5 } : null;
            this.touch();
            this.seek(Math.max(0, this.spans()[index].start - 0.4));
        },
        transitionAll(type) {
            this.timeline.clips.forEach((clip, i) => { if (i > 0) clip.transition = type ? { type, duration: clip.transition?.duration ?? 0.5 } : null; });
            this.touch();
            toast.success(type ? __('The same transition at every join.') : __('Straight cuts everywhere.'));
        },
        /** Whether a join's transition happens in the render (it must fit in both shots). */
        joinFits(index) { return !this.timeline.clips[index]?.transition || this.spans()[index].join > 0; },
        motionName(clip) {
            if (!clip.motion) return '';
            const { from, to } = clip.motion;
            const zoom = Math.max(from.zoom, to.zoom);
            for (const name of Object.keys(MOTIONS)) {
                const m = MOTIONS[name];
                const same = (p, q) => Math.sign(p.x - q.x) === Math.sign(m.from.x - m.to.x) && Math.sign(p.y - q.y) === Math.sign(m.from.y - m.to.y);
                if (same(from, to) && Math.sign(to.zoom - from.zoom) === Math.sign(m.to.zoom - m.from.zoom) && (name.startsWith('zoom') || Math.abs(from.zoom - to.zoom) < 0.01)) return name;
            }
            return zoom > 1 ? 'custom' : '';
        },
        motionStrength(clip) { return clip.motion ? Math.max(clip.motion.from.zoom, clip.motion.to.zoom) : 1.25; },
        setMotion(clip, name, strength = null) {
            if (!name) { clip.motion = null; this.touch(); return; }
            const z = strength ?? (clip.motion ? this.motionStrength(clip) : 1.25);
            const m = clone(MOTIONS[name]);
            if (name === 'zoom-in') m.to.zoom = z;
            else if (name === 'zoom-out') m.from.zoom = z;
            else { m.from.zoom = z; m.to.zoom = z; }
            clip.motion = m;
            this.touch();
        },
        setFit(clip, fit) { clip.fit = fit === (this.timeline.format.fit || 'cover') && fit !== 'blur' ? null : fit; this.touch(); },
        /** A click on the still sets where the cropped shot keeps its subject. */
        setFocusAt(clip, event) {
            const box = event.currentTarget.getBoundingClientRect();
            const x = Math.round((((event.clientX - box.left) / box.width) * 2 - 1) * 10) / 10;
            const y = Math.round((((event.clientY - box.top) / box.height) * 2 - 1) * 10) / 10;
            clip.focus = { x: Math.max(-1, Math.min(1, x)), y: Math.max(-1, Math.min(1, y)) };
            if ((clip.fit || this.timeline.format.fit) !== 'cover') clip.fit = 'cover';
            this.touch();
        },
        graded(grade) { return ['exposure', 'contrast', 'saturation', 'temperature'].some((key) => Number(grade?.[key] || 0) !== 0); },
        resetGrade(grade) { ['exposure', 'contrast', 'saturation', 'temperature'].forEach((key) => { grade[key] = 0; }); this.touch(); },
        effectOn(list, type) { return list.find((e) => e.type === type) || null; },
        toggleEffect(list, type) {
            const index = list.findIndex((e) => e.type === type);
            if (index >= 0) list.splice(index, 1);
            else if (list.length < LIMITS.effects) list.push({ type, amount: 0.5 });
            else { toast.error(__('Eight effects at most.')); return; }
            this.touch();
        },
        /** How a tile shows a look or an effect: the same CSS as the stage, on a still. */
        tileStyle(look = 'none', effects = []) {
            const style = pictureStyle({ look }, {}, effects, 0.3);
            return { filter: style.filter };
        },
        tileWarmth(look) {
            const w = pictureStyle({ look }, {}, [], 1).warmth;
            return w > 0 ? `rgb(255 138 36 / ${w * 0.42})` : `rgb(40 130 255 / ${-w * 0.42})`;
        },
        toggleKey(clip) {
            const background = this.takes('image')[0] || this.takes('video').find((t) => t.id !== clip.take);
            clip.key = clip.key ? null : { color: '#00FF00', similarity: 0.15, blend: 0.08, spill: 0.5, background: background?.id || null };
            this.touch();
        },
        toggleMatch() {
            this.timeline.match = this.timeline.match ? null : { reference: null, amount: 0.7 };
            this.touch();
        },

        // ---- Film ---------------------------------------------------------------------------------

        format() {
            const { width, height } = this.timeline?.format || {};
            return Object.entries(FORMATS).find(([, size]) => size[0] === width && size[1] === height)?.[0] || '16:9';
        },
        /**
         * Another shape for this edit (t24): like « Another format », a shot turning from vertical to
         * horizontal (or back) stays whole on a blurred copy of itself, and one that keeps its
         * orientation follows its subject -- unless its framing was set by hand.
         */
        setFormat(name) {
            if (name === this.format()) return;
            const [width, height] = FORMATS[name];
            const turns = (this.timeline.format.height > this.timeline.format.width) !== (height > width);
            this.timeline.format = { ...this.timeline.format, width, height };
            this.timeline.clips.forEach((clip) => {
                if (clip.focus !== null || clip.fit !== null) return;
                if (turns) clip.fit = 'blur'; else clip.focus = 'auto';
            });
            this.touch();
        },
        busyLut: false,
        uploadLut(event) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file) return;
            const form = new FormData();
            form.append('file', file);
            this.busyLut = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/lut`, form, { errorHandler: false })
                .then((response) => {
                    this.data.takes = [...(this.data.takes || []).filter((t) => t.id !== response.data.id), response.data];
                    this.timeline.lut = response.data.id;
                    this.touch();
                })
                .catch((error) => { toast.error(error?.response?.data?.message || __('This file is not a .cube LUT.')); })
                .finally(() => { this.busyLut = false; });
        },

        // ---- Text ---------------------------------------------------------------------------------

        /** A size in the film's pixels for a size choice (S, M, L, XL), at this film's short side. */
        sizeFor(base, factor) { return Math.round(base * factor * Math.min(this.timeline.format.width, this.timeline.format.height) / 1080); },
        sizeFactor(base, size) { return size / (base * Math.min(this.timeline.format.width, this.timeline.format.height) / 1080); },
        /** A title at the playhead, or at the time it was dropped on the timeline. */
        addTitle(kind = 'title', at = null) {
            if (this.timeline.titles.length >= LIMITS.titles) { toast.error(__('Fifty titles at most.')); return; }
            const start = Math.min(at ?? this.time, Math.max(0, this.length() - 1));
            const end = Math.min(this.length(), start + 3) || start + 3;
            const presets = {
                title: { text: __('Your title'), size: this.sizeFor(TITLE_BASE, 1.35), position: 'center', box: false },
                caption: { text: __('A line of text'), size: this.sizeFor(TITLE_BASE, 0.7), position: 'lower-third', box: true },
                end: { text: __('Your call to action'), size: this.sizeFor(TITLE_BASE, 1), position: 'bottom', box: true },
            };
            this.timeline.titles.push({ color: '#FFFFFF', box_color: '#000000', fade: 0.3, font: null, start: Math.round(start * 10) / 10, end: Math.round(end * 10) / 10, ...presets[kind] });
            this.touch();
            this.select('title', this.timeline.titles.length - 1, { seek: false, open: 'title' });
            this.$nextTick(() => document.getElementById('tl-title-text')?.select());
        },
        styleOf(item) { return choices.textStyles().find((s) => s.color === item.color && s.box === !!item.box && (!item.box || s.box_color === item.box_color))?.key || null; },
        applyStyle(item, style) { item.color = style.color; item.box = style.box; item.box_color = style.box_color; this.touch(); },
        /** Sets an item's length from its start, within the film. */
        setLength(item, seconds) { item.end = Math.round(Math.min(this.length(), Number(item.start) + seconds) * 10) / 10; if (item.end <= item.start) item.end = item.start + seconds; this.touch(); },
        /** Alt ← →: moves the chosen title, logo, sound or subtitle line along its track. */
        nudge(seconds) {
            const item = this.item();
            if (!item || this.sel.kind === 'clip') return;
            const start = Math.max(0, Math.round((Number(item.start || 0) + seconds) * 100) / 100);
            if (this.sel.kind !== 'track') item.end = Math.round((Number(item.end) + start - Number(item.start || 0)) * 100) / 100;
            item.start = start;
            this.touch();
        },
        /** Q and W, as in CapCut: the chosen item now starts, or ends, at the playhead. */
        trimAtPlayhead(side) {
            const { kind, index } = this.sel;
            const item = this.item();
            const t = this.time;
            const refuse = () => toast.error(__('Put the playhead inside the item, away from its ends.'));
            if (kind === 'clip') {
                const span = this.spans()[index];
                if (!span.known) { toast.error(__('Wait for the shot’s length, then cut it.')); return; }
                // The shot's halves at the playhead: keeping one is trimming, with speed and motion carried over.
                const halves = splitClip(item, t - span.start, span.source);
                if (!halves) { refuse(); return; }
                const kept = side === 'start' ? { ...halves[1], transition: item.transition } : halves[0];
                this.timeline.clips.splice(index, 1, kept);
            } else {
                const start = Number(item.start || 0);
                const end = kind === 'track' ? start + this.trackSpan(item) : Number(item.end);
                if (t < start + 0.3 || t > end - 0.3) { refuse(); return; }
                const at = Math.round(t * 100) / 100;
                if (kind === 'track' && side === 'start') item.in = Math.round((Number(item.in || 0) + at - start) * 100) / 100;
                if (kind === 'track' && side === 'end') item.out = Math.round((Number(item.in || 0) + at - start) * 100) / 100;
                else if (side === 'end') item.end = at;
                if (side === 'start') item.start = at;
            }
            this.touch();
        },
        startHere(item) { const d = item.end - item.start; item.start = Math.round(this.time * 10) / 10; item.end = Math.round((item.start + d) * 10) / 10; this.touch(); },
        /** Moves or stretches a title, a logo, a sound or a subtitle line on its track. */
        dragItem(event, kind, index, mode) {
            const list = { title: this.timeline.titles, overlay: this.timeline.overlays, track: this.timeline.audio, cue: this.timeline.subtitles.cues }[kind];
            const item = list[index];
            const x0 = event.clientX;
            const from = { start: Number(item.start || 0), end: Number(item.end ?? 0), in: Number(item.in || 0), out: item.out ?? null };
            const span = kind === 'track' ? this.trackSpan(item) : from.end - from.start;
            const target = event.currentTarget;
            const tolerance = 8 / this.pps();
            let moved = false;
            try { target.setPointerCapture(event.pointerId); } catch { /* a pointer the browser no longer tracks */ }
            this.select(kind, index, { seek: false });
            const move = (e) => {
                const d = (e.clientX - x0) / this.pps();
                if (Math.abs(e.clientX - x0) > 3) moved = true;
                if (!moved) return;
                const points = this.snapping ? this.snapPoints({ kind, index }) : [];
                if (mode === 'move') {
                    let start = Math.max(0, from.start + d);
                    if (this.snapping) {
                        const a = snap(start, points, tolerance);
                        const b = snap(start + span, points, tolerance) - span;
                        start = Math.abs(a - start) <= Math.abs(b - start) ? a : b;
                    }
                    item.start = Math.round(Math.max(0, start) * 100) / 100;
                    if (kind !== 'track') item.end = Math.round((item.start + span) * 100) / 100;
                } else if (mode === 'end') {
                    const end = snap(Math.max(from.start + 0.3, (kind === 'track' ? from.start + span : from.end) + d), points, tolerance);
                    if (kind === 'track') {
                        const max = this.durations[item.take];
                        item.out = Math.round(Math.min(max ?? Infinity, from.in + (end - from.start)) * 100) / 100;
                    } else item.end = Math.round(end * 100) / 100;
                } else if (mode === 'start') {
                    const start = snap(Math.min((kind === 'track' ? from.start + span : from.end) - 0.3, Math.max(0, from.start + d)), points, tolerance);
                    if (kind === 'track') {
                        const shift = start - from.start;
                        if (from.in + shift < 0) return;
                        item.in = Math.round((from.in + shift) * 100) / 100;
                    }
                    item.start = Math.round(start * 100) / 100;
                }
                this.refresh();
            };
            const up = (e) => {
                ['pointermove', 'pointerup', 'pointercancel'].forEach((n) => target.removeEventListener(n, n === 'pointermove' ? move : up));
                // A finger that scrolls the timeline cancels the pointer: nothing moves, the playhead stays.
                if (moved) this.touch(); else if (e.type === 'pointerup') this.seek(this.timeAt(x0));
            };
            target.addEventListener('pointermove', move);
            target.addEventListener('pointerup', up);
            target.addEventListener('pointercancel', up);
        },

        // ---- Subtitles ----------------------------------------------------------------------------

        subtitleMode: 'lines',
        subtitling: false,
        generateSubtitles(mode = this.subtitleMode) {
            if (this.subtitling) return;
            if (!this.hasSpeech()) { toast.error(__('Nothing is said in this edit: add a voice-over, or let a shot where someone speaks be heard.')); return; }
            this.subtitleMode = mode;
            this.subtitling = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/subtitles`, { timeline: this.timeline, mode }, { errorHandler: false })
                .then((response) => {
                    this.timeline.subtitles.cues = response.data.cues;
                    const style = this.timeline.subtitles.style;
                    if (mode === 'words') { this.timeline.subtitles.style = { ...style, size: this.sizeFor(CUE_BASE, 1.35), position: 'center', box: false, uppercase: true, highlight: null }; }
                    else if (mode === 'karaoke') { this.timeline.subtitles.style = { ...style, highlight: style.highlight || '#F2B84B' }; }
                    else { this.timeline.subtitles.style = { ...style, highlight: null }; }
                    this.touch();
                    toast.success(__('Subtitles ready (:credits credits). Check the brand name, then render.').replace(':credits', (Math.round(response.data.credits * 100) / 100).toLocaleString(document.documentElement.lang || undefined)));
                })
                .catch((error) => { toast.error(error?.response?.data?.message || __('The subtitles could not be made.')); })
                .finally(() => { this.subtitling = false; });
        },
        addCue() {
            const cues = this.timeline.subtitles.cues;
            if (cues.length >= LIMITS.cues) return;
            const start = Math.round(this.time * 10) / 10;
            const at = cues.findIndex((c) => c.start > start);
            const cue = { text: __('New line'), start, end: Math.round(Math.min(this.length(), start + 2) * 10) / 10 || start + 2 };
            if (at < 0) cues.push(cue); else cues.splice(at, 0, cue);
            this.touch();
            this.select('cue', at < 0 ? cues.length - 1 : at, { seek: false, open: 'cue' });
        },

        // ---- Logo, sound --------------------------------------------------------------------------

        addOverlay(id) {
            if (this.timeline.overlays.length >= LIMITS.overlays) { toast.error(__('Ten overlays at most.')); return; }
            this.timeline.overlays.push({ take: id, start: 0, end: this.length() || 3, position: 'top-right', width: 0.15 });
            this.touch();
            this.select('overlay', this.timeline.overlays.length - 1, { seek: false, open: 'overlay' });
        },
        overlayLength(overlay) { return Math.abs(overlay.start) < 0.05 && Math.abs(overlay.end - this.length()) < 0.05 ? 'all' : (overlay.start < 0.05 ? 'start' : (Math.abs(overlay.end - this.length()) < 0.05 ? 'end' : 'custom')); },
        setOverlayLength(overlay, which) {
            const L = this.length();
            if (which === 'all') { overlay.start = 0; overlay.end = L; }
            if (which === 'start') { overlay.start = 0; overlay.end = Math.min(L, 3); }
            if (which === 'end') { overlay.start = Math.max(0, L - 3); overlay.end = L; }
            this.touch();
        },
        addAudio(id, { at = 0 } = {}) {
            if (this.timeline.audio.length >= LIMITS.audio) { toast.error(__('Twenty sound tracks at most.')); return; }
            const take = this.takeOf(id);
            this.timeline.audio.push({ take: id, start: Math.round(Math.max(0, at) * 10) / 10, in: 0, out: null, volume: 1, fade_in: 0, fade_out: 1.5, role: take?.voice ? 'voice' : null });
            this.touch();
            this.select('track', this.timeline.audio.length - 1, { seek: false, open: 'track' });
        },

        // ---- What the person brings (t24): a voice, a sound, a typeface, a logo --------------------

        /** The capture box of Meetings (the transcriber component), loaded when the sound section opens. */
        captureReady: false,
        /** A voice is being recorded or sent from it: leaving the page is asked first. */
        capturing: false,
        loadCapture() {
            if (this.captureReady) return;
            import('./transcriber.js').then(({ transcriberView }) => { transcriberView(); this.captureReady = true; })
                .catch(() => toast.error(__('Recording is not available here.')));
        },
        /** « Mes créations » (t27 lot 5): the workspace's latest images and videos, null until the tab is opened. */
        mine: null,
        async loadMine() {
            if (this.mine) return;
            this.mine = [];
            const lists = await Promise.all(['images', 'videos'].map((kind) => api.get(`/library/${kind}`, { limit: 24 }).then((r) => r.data?.data || []).catch(() => [])));
            this.mine = lists.flat()
                .filter((item) => isSuccess(item.state) && item.output_file && !item.meta?.montage)
                .sort((a, b) => (b.created_at || 0) - (a.created_at || 0));
        },
        /** A creation of the workspace joins this montage, then goes at the end of the film. */
        async addCreation(item) {
            if (this.importing) return;
            this.importing = 'creation';
            try {
                await api.post(`/missions/${this.missionId}/montage-sources`, { items: [item.id] }, { errorHandler: false });
                const response = await api.get(`/missions/${this.missionId}/timelines/${this.timelineId}`);
                this.data.takes = response.data.takes;
                this.previewTakes();
                if ((this.data.takes || []).some((t) => t.id === item.id)) this.addClip(item.id);
            } catch (error) {
                toast.error(error?.response?.data?.message || __('This creation could not be added. Try again in a moment.'));
            } finally {
                this.importing = null;
            }
        },
        /** What is being brought in ('audio', 'font', 'image'), for the buttons' spinners. */
        importing: null,
        /** A file kept in the work (a sound as an MP3, a typeface, a picture): its take, now listed, or null. */
        async importFile(file, kind, voice = false) {
            if (!file || this.importing) return null;
            const form = new FormData();
            form.append('file', file);
            form.append('kind', kind);
            if (voice) form.append('voice', '1');
            this.importing = kind;
            try {
                const response = await api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/import`, form, { errorHandler: false });
                const take = response.data;
                this.data.takes = [...(this.data.takes || []).filter((t) => t.id !== take.id), take];
                this.previewTakes();
                return take;
            } catch (error) {
                toast.error(error?.response?.data?.message || __('This file could not be brought in.'));
                return null;
            } finally {
                this.importing = null;
            }
        },
        /** The capture box's send: the voice recorded or the sound chosen, on the film at the playhead. */
        async importSound(capture) {
            if (!capture.file || capture.isProcessing) return;
            const recorded = capture.captureMode === 'mic';
            capture.isProcessing = true;
            try {
                const take = await this.importFile(capture.file, 'audio', recorded);
                if (!take) return;
                this.addAudio(take.id, { at: this.time });
                capture.discardRecordedFile();
                toast.success(recorded ? __('Your voice is on the film, at the playhead.') : __('The sound is on the film, at the playhead.'));
            } finally {
                capture.isProcessing = false;
            }
        },
        roleOf(track) { return track.role || (this.takeOf(track.take)?.voice ? 'voice' : 'music'); },

        // ---- Check before rendering ---------------------------------------------------------------

        problems() { return this.timeline ? problems(this.timeline, this.durations).concat(this.lateItems()) : []; },
        /** Titles and lines placed after the film ends: the render would not show them. */
        lateItems() {
            const L = this.length();
            const late = [];
            this.timeline.titles.forEach((t, index) => { if (t.start >= L - 0.05) late.push({ kind: 'title', index, code: 'late' }); });
            this.timeline.subtitles.cues.forEach((c, index) => { if (c.start >= L - 0.05) late.push({ kind: 'cue', index, code: 'late' }); });
            this.pendingTakes().forEach((t) => { if (this.timeline.clips.some((c) => c.take === t.id)) late.push({ kind: 'film', index: 0, code: 'pending' }); });
            return late;
        },
        problemText(p) {
            return {
                'clip-empty': __('Shot :n is empty: lengthen it.'), 'title-empty': __('Title :n has no text.'), 'title-time': __('Title :n ends before it starts.'),
                'cue-empty': __('Subtitle line :n has no text.'), 'cue-time': __('Subtitle line :n ends before it starts.'), 'overlay-time': __('Logo :n ends before it starts.'),
                'no-clip': __('Keep at least one shot.'), late: __('An item starts after the end of the film: it would not show.'), pending: __('A shot is still being made: wait for it.'),
            }[p.code].replace(':n', p.index + 1);
        },
        showProblem(p) {
            if (p.kind === 'film') return;
            this.select(p.kind, p.index, { open: p.kind });
        },

        // ---- Server: preview, render, versions, export, 4K ----------------------------------------

        previewing: false,
        /** The exact look (t16): a low-definition render in a few seconds, in the viewer, nothing saved. */
        preview() {
            if (this.previewing) return;
            const found = this.problems();
            if (found.length) { toast.error(this.problemText(found[0])); this.showProblem(found[0]); return; }
            this.pause();
            this.previewing = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/preview`, { timeline: this.timeline }, { errorHandler: false })
                .then(async (response) => {
                    const blob = await response.blob();
                    window.preview?.open({ src: URL.createObjectURL(blob), title: `${this.data?.name || 'montage'} · ${__('exact preview')}`, type: 'video', size: blob.size, revokeOnClose: true });
                })
                .catch((error) => { toast.error(error?.response?.data?.message || __('The preview could not be made.')); })
                .finally(() => { this.previewing = false; });
        },
        /** The server's time for this edit (t24), at its own measured pace: what the wait is announced as. */
        /**
         * What this person may do here (t24), as the server says it: change the edit (edit), and make takes
         * with each of the workspace's Studios (video, image, composition, transcription). The server refuses
         * the rest anyway; the editor only does not offer it.
         */
        can(what) { return this.data?.can?.[what] ?? true; },

        /** The Create tabs this workspace has, in order; music is the Composer's « composition ». */
        studios() { return ['video', 'image', 'music'].filter((kind) => this.can('edit') && this.can(kind === 'music' ? 'composition' : kind)); },

        renderEstimate() { return this.timeline ? renderSeconds(this.timeline, this.spans(), this.data?.render_rate) : 60; },
        renderEta: 0,
        renderStart: 0,
        renderClock: 0,
        _renderTimer: null,
        /** The banner while the server works: the time left, counted down, rather than « about a minute ». */
        renderingText() {
            if (!this.rendering) return this.previewing ? __('Making the exact preview…') : __('Preparing the export for an editor… a few minutes. You can keep working.');
            const left = Math.round(this.renderEta - (this.renderClock - this.renderStart) / 1000);
            if (left <= 5) return __('Rendering the new version… almost done. You can keep watching.');
            return __('Rendering the new version… about :time left. You can keep watching.').replace(':time', left >= 90 ? `${Math.round(left / 60)} min` : `${left} s`);
        },
        /** A version made by someone else while this one was retouched (t24): the Agent, or another tab. */
        moved: null,
        render(variant = null, force = false) {
            if (this.rendering) return;
            const found = this.problems();
            if (found.length) { toast.error(this.problemText(found[0])); this.showProblem(found[0]); return; }
            this.commit();
            this.pause();
            this.rendering = true;
            this.renderEta = this.renderEstimate();
            this.renderStart = this.renderClock = Date.now();
            this._renderTimer = setInterval(() => { this.renderClock = Date.now(); }, 1000);
            // The version this retouch started from: a newer one is shown before it is replaced unseen.
            const base = variant ? {} : { base_revision: this.data?.revision, ...(force ? { force: true } : {}) };
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/render`, { timeline: this.timeline, ...(variant ? { variant } : {}), ...base }, { errorHandler: false })
                .then((response) => {
                    const id = response.data?.id;
                    toast.success(variant ? __('The edit in :format is ready.').replace(':format', variant) : __('New version ready.'));
                    if (id && id !== this.timelineId) {
                        this.timelineId = id;
                        window.history.replaceState({}, '', `/app/missions/${this.missionId}/timelines/${id}`);
                    }
                    this.load();
                })
                .catch((error) => {
                    const answer = error?.response?.data;
                    if (error?.response?.status === 409 && answer?.code === 'timeline_moved') { this.moved = answer; window.modal.open('timeline-moved'); return; }
                    toast.error(answer?.message || __('The edit could not be rendered.'));
                })
                .finally(() => { this.rendering = false; this.variant = ''; clearInterval(this._renderTimer); });
        },
        /** Renders this retouch over the newer version, which stays in the list of versions. */
        renderAnyway() { window.modal.close(); this.render(null, true); },
        /** Leaves this retouch for the newer version. */
        openMoved() {
            if (!this.moved?.id) return;
            window.modal.close();
            this.dirty = false;
            this.openVersion(this.moved.id);
        },
        openVersion(id) {
            if (id === this.timelineId) return;
            if (this.dirty) { toast.error(__('Render or undo your changes first.')); return; }
            this.pause();
            this.timelineId = id;
            window.history.replaceState({}, '', `/app/missions/${this.missionId}/timelines/${id}`);
            this.load();
        },
        /** The film of the version shown, in the viewer. */
        watchFilm() {
            if (!this.data?.film) return;
            this.pause();
            window.preview?.open({ src: this.data.film.light_url || this.data.film.url, download: this.data.film.url, title: `${this.data.name} · ${__('version')} ${this.data.revision}`, type: 'video' });
        },
        variant: '',
        openVariant() {
            if (this.dirty) { toast.error(__('Render your changes first: the other format takes the version shown.')); return; }
            this.variant = '';
            window.modal.open('timeline-variant');
        },
        renderVariant() {
            if (!this.variant || this.rendering) return;
            window.modal.close();
            this.render(this.variant);
        },
        exporting: false,
        /** The version shown, for an editor (t16 lot 5): takes, OTIO and MLT projects, subtitles, reference film. */
        exportForEditor() {
            if (this.exporting) return;
            if (this.dirty) { toast.error(__('Render your changes first: the export takes the version shown.')); return; }
            this.exporting = true;
            api.get(`/missions/${this.missionId}/timelines/${this.timelineId}/export`)
                .then(async (response) => {
                    const anchor = document.createElement('a');
                    anchor.href = URL.createObjectURL(await response.blob());
                    anchor.download = `${this.data?.name || 'montage'}-v${this.data?.revision || 1}.zip`;
                    document.body.appendChild(anchor);
                    anchor.click();
                    URL.revokeObjectURL(anchor.href);
                    anchor.remove();
                    toast.success(__('Export ready: the download starts.'));
                })
                .catch(() => {})
                .finally(() => { this.exporting = false; });
        },
        /** The version's film in 4K (t18): priced first, then followed until ready. */
        upscale: { estimate: null, size: null, model: '', busy: false, error: null },
        upscalePoller: null,
        openUpscale() {
            if (this.dirty) { toast.error(__('Render your changes first: the 4K takes the version shown.')); return; }
            this.upscale = { estimate: null, size: null, model: '', busy: true, error: null };
            window.modal.open('timeline-upscale');
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/upscale`, { launch: false }, { errorHandler: false })
                .then((response) => { this.upscale = { ...this.upscale, ...response.data }; })
                .catch((error) => { this.upscale.error = error?.response?.data?.message || __('This film cannot be delivered in 4K here.'); })
                .finally(() => { this.upscale.busy = false; });
        },
        launchUpscale() {
            this.upscale.busy = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/upscale`, { launch: true }, { errorHandler: false })
                .then(() => { window.modal.close(); this.data = { ...this.data, upscale: { status: 'pending', size: this.upscale.size } }; toast.success(__('4K on its way. It appears here when ready.')); this.watchUpscale(); })
                .catch((error) => { toast.error(error?.response?.data?.message || __('The 4K could not be launched.')); })
                .finally(() => { this.upscale.busy = false; });
        },
        watchUpscale() {
            if (this.upscalePoller) return;
            this.upscalePoller = setInterval(() => {
                if (this.data?.upscale?.status !== 'pending') { clearInterval(this.upscalePoller); this.upscalePoller = null; return; }
                api.get(`/missions/${this.missionId}/timelines/${this.timelineId}`).then((response) => {
                    this.data = { ...this.data, upscale: response.data.upscale };
                    if (response.data.upscale?.status === 'failed') toast.error(__('The 4K did not work out; no credits were used.'));
                    if (response.data.upscale?.status === 'ready') toast.success(__('The 4K film is ready.'));
                }).catch(() => {});
            }, 15000);
        },

        // ---- New takes: made again, detoured, or made with the Studio ------------------------------

        regen: { index: null, prompt: '', seconds: 0, estimate: null, duration: null, model: '', busy: false, detour: false },
        poller: null,

        openRegen(index, detour = false) {
            const clip = this.timeline.clips[index];
            const span = this.spans()[index];
            this.regen = { index, prompt: '', seconds: Math.max(1, Math.round((span?.source || 3) * 10) / 10), estimate: null, duration: null, model: '', busy: false, detour, error: null };
            this.openSection('clip:regen');
            this.previewRegen(true, clip.take);
        },
        regenBody(launch, take) {
            if (this.regen.detour) return { take_id: take, launch, detour: true };
            return { take_id: take, seconds: this.regen.seconds, launch, ...(this.regen.prompt ? { prompt: this.regen.prompt } : {}) };
        },
        previewRegen(first = false, take = this.timeline.clips[this.regen.index]?.take) {
            this.regen.busy = true;
            this.regen.error = null;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/regenerate`, this.regenBody(false, take), { errorHandler: false })
                .then((response) => {
                    const answer = response.data;
                    this.regen = { ...this.regen, estimate: answer.estimate, duration: answer.duration, model: answer.model, prompt: first ? answer.prompt : this.regen.prompt };
                })
                .catch((error) => { this.regen.error = error?.response?.data?.message || __('This shot cannot be made again here.'); })
                .finally(() => { this.regen.busy = false; });
        },
        launchRegen() {
            const index = this.regen.index;
            const take = this.timeline.clips[index]?.take;
            this.regen.busy = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/regenerate`, this.regenBody(true, take), { errorHandler: false })
                .then((response) => {
                    this.expect(response.data.take_id, { replaces: take, seconds: this.regen.detour ? null : this.regen.seconds, detour: this.regen.detour, kind: 'video' });
                    toast.success(this.regen.detour ? __('Detouring on its way. The shot is replaced when ready.') : __('New take on its way. It replaces the shot when ready.'));
                    this.regen.index = null;
                })
                .catch((error) => { toast.error(error?.response?.data?.message || __('The new take could not be launched.')); })
                .finally(() => { this.regen.busy = false; });
        },

        /**
         * Takes being made (regenerated, detoured or created), by id: what to do when each is ready.
         * Kept with the work on the server (the « replaces » of the take), so a reload does not lose them.
         */
        pending: {},
        expect(id, plan) {
            this.pending = { ...this.pending, [id]: plan };
            this.data.takes = [...(this.data.takes || []).filter((t) => t.id !== id), { id, kind: plan.kind || 'video', title: __('New take'), url: null, status: 'pending', replaces: plan.replaces }];
            this.watchTakes();
        },
        pendingFor(index) {
            const clip = this.timeline?.clips?.[index];
            return !!clip && (this.data?.takes || []).some((t) => t.status === 'pending' && t.replaces === clip.take);
        },
        /** Pending takes known to the server on load are followed like those just launched. */
        watchTakes() {
            if (this.poller) return;
            this.poller = setInterval(() => {
                if (!this.pendingTakes().length) { clearInterval(this.poller); this.poller = null; return; }
                api.get(`/missions/${this.missionId}/timelines/${this.timelineId}`).then((response) => {
                    const before = Object.fromEntries((this.data.takes || []).map((t) => [t.id, t]));
                    this.data.takes = response.data.takes;
                    for (const take of response.data.takes) {
                        const was = before[take.id];
                        if (!was || was.status !== 'pending' || take.status === 'pending') continue;
                        const plan = this.pending[take.id] || { replaces: was.replaces, detour: was.detour };
                        const { [take.id]: done, ...rest } = this.pending;
                        this.pending = rest;
                        if (take.status === 'failed') { toast.error(__('The new take did not work out; no credits were used.')); continue; }
                        this.placeTake(take, plan);
                    }
                    this.previewTakes();
                }).catch(() => {});
            }, 8000);
        },
        /**
         * A new take that came back while the page was open was only put in the unrendered edit:
         * leaving without rendering took it off the timeline (04/10, a 462-credit take). On load,
         * one asked for after the version shown goes back in place, once; Ctrl Z takes it out.
         */
        restoreTakes() {
            const since = Number(this.data?.created_at || 0);
            const used = new Set(this.timeline.clips.map((c) => c.take));
            for (const take of this.data?.takes || []) {
                if (take.status === 'pending' || take.status === 'failed' || !take.replaces || !take.url) continue;
                if (Number(take.made_at || 0) <= since || used.has(take.id) || !used.has(take.replaces)) continue;
                this.placeTake(take, { replaces: take.replaces, detour: !!take.detour });
            }
        },
        /** A ready take goes where it was made for: the shots that used the take it replaces. */
        placeTake(take, plan) {
            const shots = plan.replaces ? this.timeline.clips.map((c, i) => (c.take === plan.replaces ? i : -1)).filter((i) => i >= 0) : [];
            for (const index of shots) {
                const clip = this.timeline.clips[index];
                if (plan.detour) {
                    const background = this.takes('image')[0] || this.takes('video').find((t) => t.id !== take.id);
                    clip.take = take.id;
                    clip.key = { similarity: 0.15, blend: 0.08, spill: 0.5, background: clip.key?.background ?? background?.id ?? null, ...(clip.key || {}), color: '#00FF00' };
                } else {
                    // The length asked for, not the model's (a 2 s shot made again comes back as 5 s).
                    const seconds = plan.seconds ?? this.spans()[index]?.source ?? null;
                    clip.take = take.id;
                    clip.in = 0;
                    clip.out = seconds ? Math.round(seconds * 10) / 10 : null;
                }
            }
            if (shots.length) {
                this.touch();
                toast.success(plan.detour ? __('The shot is detoured. Choose its new background, then render.') : __('The new take is in place. Play it here, then render.'));
            } else {
                toast.success(__('A new take is ready in Media.'));
            }
        },

        /**
         * Creating with the Studio (t24): the Studio's own component (model, settings, style, Cinéma)
         * inside the panel, as the chat's Studio mode does; the take is made by the same engine and
         * belongs to the work. The price comes first; the workspace pays once launched.
         */
        studio: { kind: 'video', services: {}, loading: false, frames: [], estimate: null, model: '', busy: false, pricing: false, error: null, replaces: null, pendingPrompt: '', seconds: null },
        async openStudio(kind = this.studio.kind, { replaces = null, prompt = '', frame = null, seconds = null } = {}) {
            if (!this.studios().includes(kind)) { kind = this.studios()[0]; }
            if (!kind) { return; }
            this.studio = { ...this.studio, kind, replaces, estimate: null, error: null, frames: frame ? [frame] : [], pendingPrompt: prompt, seconds };
            this.openSection('generate');
            if (!this.studio.services[kind]) {
                this.studio.loading = true;
                try {
                    const [services] = await Promise.all([
                        api.get(`/studio-models/${kind}`).then((response) => response.json()).then((list) => list.data || []),
                        { video: () => import('./video.js').then(({ videoView }) => videoView()), image: () => import('./imagine.js').then(({ imagineView }) => imagineView()),
                            music: () => import('./composer.js').then(({ composerView }) => composerView()) }[kind](),
                    ]);
                    // The Music studio reads its models in the shape its page builds (composer.twig).
                    this.studio.services = { ...this.studio.services, [kind]: kind === 'music'
                        ? services.map((s) => ({ ...s, is_available: true, models: s.models.map((m) => ({ ...m, is_available: true, is_enabled: m.granted })) }))
                        : services };
                } catch {
                    toast.error(__('The Studio could not open here.'));
                } finally {
                    this.studio.loading = false;
                }
            }
            const island = this.$root.querySelector('[data-studio-island]');
            if (island) this.$nextTick(() => this.prepareIsland(island));
        },
        /** The Studio set for this film: its shape, the length of the shot it replaces or of the film for a music, the prompt handed over. */
        prepareIsland(el) {
            const island = Alpine.$data(el);
            if (!island) return;
            if (this.studio.pendingPrompt) { island.prompt = this.studio.pendingPrompt; this.studio.pendingPrompt = ''; }
            const fields = island.paramsList || [];
            const field = (key) => fields.find((x) => x.key === key);
            const offer = (key) => { const f = field(key); return f ? (island.paramOptions?.(f) || []).map((o) => String(o.value)) : []; };
            if (offer('aspect_ratio').includes(this.format())) island.params.aspect_ratio = this.format();
            // « Auto » is priced at the model's dearest (4K, its longest take): a film's shot is 1080p.
            if (island.params.resolution === undefined && offer('resolution').includes('1080p')) island.params.resolution = '1080p';
            const seconds = this.studio.kind === 'music' ? Math.ceil(this.length()) : (this.studio.seconds || (this.studio.kind === 'video' ? 5 : null));
            if (!seconds) return;
            const fits = offer('duration').map(Number).filter((v) => v >= seconds - 0.05).sort((a, b) => a - b);
            if (fits.length) island.params.duration = String(fits[0]);
            // A music as long as the film (t24), when the model takes a length rather than a list of them.
            else if (this.studio.kind === 'music' && field('music_length_ms')) island.params.music_length_ms = seconds * 1000;
            else if (this.studio.kind === 'music' && field('duration')) island.params.duration = seconds;
        },
        /** The send button of the Studio's box: something to make, and nothing under way. */
        studioReady() {
            const island = this.island();
            if (!island || this.studio.busy || this.studio.pricing || this.studio.error) return false;
            return String(island.prompt || '').trim() !== ''
                || (this.studio.kind !== 'music' && (this.studio.frames.length > 0 || (island.referenceItems?.() || []).length > 0));
        },
        /** The credits shown in the box: the work's own estimate once asked, the Studio's own figure meanwhile. */
        studioCost() { return this.studio.estimate ?? this.island()?.generationEstimate?.() ?? null; },
        studioEnter(event) {
            if (event.key !== 'Enter' || event.shiftKey) return;
            event.preventDefault();
            if (this.studioReady()) this.launchStudio();
        },
        /** The box's choices changed: their price is asked again a moment later. */
        schedulePrice(key) {
            if (key === priced.key) return;
            clearTimeout(priced.timer);
            priced.key = key;
            priced.timer = setTimeout(() => this.priceStudio(true), 700);
        },
        island() {
            const el = this.$root.querySelector('[data-studio-island]');
            return el ? Alpine.$data(el) : null;
        },
        /**
         * The pictures given in the box's « + » (t24), as takes of the work: one from the library by its id, one
         * from the computer kept in the work first (once), since the work's route takes ids.
         */
        async studioReferences() {
            const island = this.island();
            const ids = [];
            for (const slot of island?.referenceSlots?.() || []) {
                if (slot.key !== 'frames' && slot.key !== 'images') continue;
                for (const item of slot.items) {
                    if (item.file) {
                        if (!kept.has(item.file)) { const take = await this.importFile(item.file, 'image'); if (take) kept.set(item.file, take.id); }
                        if (kept.has(item.file)) ids.push(kept.get(item.file));
                    } else if (item.resource?.id || item.id) {
                        ids.push(String(item.resource?.id || item.id));
                    }
                }
            }
            return ids;
        },
        /** The Studio's choices, in the form the server reads (StudioBrief, as the chat sends it). */
        async studioBrief(launch = false) {
            const studio = this.island();
            if (!studio?.adapter?.model?.key) return null;
            const params = {};
            for (const [key, value] of Object.entries(studio.params || {})) {
                if (value === null || value === undefined || value === '' || (typeof value === 'object' && !Array.isArray(value))) continue;
                params[key] = value;
            }
            if (this.studio.kind === 'music') {
                // As the Music studio sends it: instrumental when the model takes it, a style only as text.
                if (studio.configuredParamKeys?.().has('instrumental')) params.instrumental = studio.isInstrumental(); else delete params.instrumental;
                if (typeof params.style !== 'string' || !params.style.trim()) delete params.style;
                return { kind: 'music', model: studio.adapter.model.key, prompt: studio.prompt || '', params, launch };
            }
            const { on, ...cinema } = studio.cinema || {};
            return {
                kind: this.studio.kind, model: studio.adapter.model.key, prompt: studio.prompt || '', params,
                style: studio.style?.title ? `#${studio.style.title}` : '', cinema: this.studio.kind === 'video' && on ? cinema : {},
                negative_prompt: studio.negativePrompt || '',
                [this.studio.kind === 'video' ? 'frames' : 'images']: [...new Set([...(await this.studioReferences()), ...this.studio.frames])].slice(0, 8),
                replaces: this.studio.replaces, launch,
            };
        },
        toggleStudioFrame(id) {
            const frames = this.studio.frames;
            this.studio.frames = frames.includes(id) ? frames.filter((f) => f !== id) : [...frames, id].slice(-2);
        },
        /**
         * The work's own price for what the box would make (t24): asked as the choices change, so the cost
         * in the box is the one paid. Quiet: nothing to price yet is not an error.
         */
        async priceStudio(quiet = false) {
            const brief = await this.studioBrief(false);
            this.studio.estimate = null;
            this.studio.error = null;
            if (!brief) { if (!quiet) toast.error(__('Choose a model first.')); return; }
            if (!brief.prompt.trim() && !(brief.frames || brief.images || []).length) { if (!quiet) toast.error(__('Describe what to create.')); return; }
            const asked = ++priced.seq;
            this.studio.pricing = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/generate`, brief, { errorHandler: false })
                .then((response) => { if (asked === priced.seq) { this.studio.estimate = response.data.estimate; this.studio.model = response.data.model; } })
                .catch((error) => { if (asked === priced.seq) this.studio.error = error?.response?.data?.message || __('This cannot be made here.'); })
                .finally(() => { if (asked === priced.seq) this.studio.pricing = false; });
        },
        /** The box's send: made by the Studio's engine for this work, paid by the workspace, as in the Studio. */
        async launchStudio() {
            if (!this.studioReady()) return;
            const brief = await this.studioBrief(true);
            if (!brief) return;
            this.studio.busy = true;
            api.post(`/missions/${this.missionId}/timelines/${this.timelineId}/generate`, brief, { errorHandler: false })
                .then(async (response) => {
                    const island = this.island();
                    if (island) island.prompt = '';
                    if (brief.kind === 'music') { await this.musicMade(response.data.take_id); return; }
                    this.expect(response.data.take_id, { replaces: brief.replaces, kind: this.studio.kind, seconds: null });
                    toast.success(brief.replaces ? __('New take on its way. It replaces the shot when ready.') : __('On its way. It will be in Media when ready.'));
                    this.openSection('media');
                })
                .catch((error) => { toast.error(error?.response?.data?.message || __('This could not be launched.')); })
                .finally(() => { this.studio.busy = false; });
        },
        /** The takes of the work again, without touching the edit being retouched. */
        refreshTakes() {
            return api.get(`/missions/${this.missionId}/timelines/${this.timelineId}`).then((response) => {
                this.data.takes = response.data.takes;
                this.previewTakes();
            });
        },
        /** A music made in the panel (t24): on the film when it has none yet, otherwise in Media's sounds. */
        async musicMade(id) {
            await this.refreshTakes().catch(() => {});
            if (!this.timeline.audio.some((track) => this.roleOf(track) === 'music')) {
                this.addAudio(id);
                toast.success(__('The music is on the film. Play it here, then render.'));
                return;
            }
            toast.success(__('The music is ready in Media, with the sounds.'));
            this.openSection('media');
        },
    }));
}
