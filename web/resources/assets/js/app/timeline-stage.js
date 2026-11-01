'use strict';

import { activeAt, motionAt, pictureStyle, rateAt, sourceAt, trackVolumeAt, transitionStyle } from './timeline-model.js';

/**
 * The edit played live in the browser (t24): what the editor shows while the person works, so a
 * change is seen at once instead of after a render.
 *
 * Three picture layers take turns: the shot on screen, the one it comes from while a transition
 * runs, and the next one, already loaded and parked on its first frame. Speed (and ramps) go
 * through playbackRate, framing and slow zooms through CSS transforms, the look, the grade and most
 * effects through CSS filters and a few veils. The sound tracks play in <audio> elements with their
 * fades and the music dipping under the voices. It is an impression of the render, drawn from the
 * same numbers (timeline-model.js mirrors TimelineRenderer.php); the LUT, the colour match, a green
 * screen and the loudness only exist in the rendered film, and the page says so.
 */
const POOL = 3;
/** Seconds a playing layer may drift from the film clock before it is put back in place. */
const DRIFT = 0.25;
const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));
const smooth = (p) => p * p * (3 - 2 * p);

export class LiveStage {
    /**
     * @param {HTMLElement} frame the element drawn at the film's aspect ratio
     * @param {(id: string) => ({url?: string, kind?: string} | null)} take a take's file and kind
     * @param {(id: string, second: number) => (string | null)} poster a still of a take at a second, if known
     */
    constructor(frame, take, poster = () => null) {
        this.frame = frame;
        this.take = take;
        this.poster = poster;
        this.layers = Array.from({ length: POOL }, () => this.layer());
        this.veil = this.element('div', 'tl-veil');
        this.frame.prepend(this.veil);
        this.sounds = [];
        this.timeline = null;
        this.spans = [];
        this.durations = {};
        this.length = 0;
        this.scale = 1;
        this.playing = false;
        // Chrome drops a paused video's picture when the frame is resized (a panel opening): the
        // stage turned black until the next seek. Seeking to the same second paints it again.
        this.resized = new ResizeObserver(() => {
            if (this.playing) return;
            this.layers.forEach((layer) => {
                if (layer.kind === 'video' && layer.video.readyState >= 1) layer.video.currentTime = layer.video.currentTime;
            });
        });
        this.resized.observe(frame);
    }

    element(tag, className) {
        const el = document.createElement(tag);
        el.className = className;
        return el;
    }

    layer() {
        const box = this.element('div', 'tl-layer');
        const backdrop = this.element('img', 'tl-backdrop');
        const picture = this.element('div', 'tl-picture');
        const video = this.element('video', 'tl-media');
        const image = this.element('img', 'tl-media');
        const warmth = this.element('div', 'tl-warmth');
        const vignette = this.element('div', 'tl-vignette');
        const grain = this.element('div', 'tl-grain');
        const glow = this.element('div', 'tl-glow');
        backdrop.alt = image.alt = '';
        video.playsInline = true;
        video.muted = true;
        video.preload = 'auto';
        video.disablePictureInPicture = true;
        picture.append(video, image);
        box.append(backdrop, picture, glow, warmth, vignette, grain);
        this.frame.prepend(box);
        const layer = { box, backdrop, picture, video, image, warmth, vignette, grain, glow, clip: -1, src: null, kind: null, pending: null, styles: new Map() };
        video.addEventListener('loadedmetadata', () => {
            if (layer.pending !== null) { video.currentTime = layer.pending; layer.pending = null; }
        });
        return layer;
    }

    /** The edit to play, measured: `spans` from clipSpans(), `scale` stage px per output px. */
    update(timeline, spans, durations, length, scale) {
        this.timeline = timeline;
        this.spans = spans;
        this.durations = durations;
        this.length = length;
        this.scale = scale;
        // A shot moved or replaced: its layer loads it again at the next frame.
        for (const layer of this.layers) {
            const clip = timeline?.clips?.[layer.clip];
            if (!clip || this.take(clip.take)?.url !== layer.src) layer.clip = -1;
        }
    }

    /** Sets a style property only when it changes: this runs sixty times a second. */
    set(layer, el, property, value) {
        const key = `${el === layer.box ? 'b' : el === layer.picture ? 'p' : el.className}:${property}`;
        if (layer.styles.get(key) === value) return;
        layer.styles.set(key, value);
        el.style[property] = value;
    }

    seek(layer, second) {
        const video = layer.video;
        if (video.readyState >= 1) {
            try { video.currentTime = second; } catch { layer.pending = second; }
        } else {
            layer.pending = second;
        }
    }

    /** Puts shot `index` in its layer (index mod 3), parked on its first frame. */
    assign(index) {
        const clip = this.timeline.clips[index];
        const layer = this.layers[index % POOL];
        if (layer.clip === index) return layer;
        const media = this.take(clip.take) || {};
        layer.clip = index;
        layer.kind = media.kind === 'image' ? 'image' : 'video';
        layer.src = media.url || null;
        layer.styles.clear();
        ['transform', 'filter', 'opacity', 'clipPath', 'zIndex', 'visibility'].forEach((p) => { layer.box.style[p] = ''; layer.picture.style[p] = ''; });
        const still = this.poster(clip.take, Number(clip.in || 0) + 0.2);
        layer.backdrop.src = still || '';
        if (layer.kind === 'image') {
            layer.video.pause();
            layer.video.removeAttribute('src');
            layer.video.hidden = true;
            layer.image.hidden = false;
            if (layer.image.getAttribute('src') !== layer.src) layer.image.src = layer.src || '';
        } else {
            layer.image.hidden = true;
            layer.video.hidden = false;
            if (still) layer.video.poster = still;
            if (layer.video.getAttribute('src') !== layer.src) {
                layer.video.src = layer.src || '';
                layer.pending = Number(clip.in || 0);
            } else {
                this.seek(layer, Number(clip.in || 0));
            }
        }
        return layer;
    }

    /** Draws film second `t`, playing or still. */
    render(t, playing) {
        const clips = this.timeline?.clips || [];
        this.playing = playing;
        if (!clips.length) { this.layers.forEach((layer) => { layer.box.style.visibility = 'hidden'; }); return; }
        const { current, previous, progress } = activeAt(this.spans, t);
        const showing = new Set([current, previous].filter((i) => i >= 0));
        [previous, current, current + 1].filter((i) => i >= 0 && i < clips.length).forEach((i) => this.assign(i));

        let style = { from: {}, to: {}, veil: null };
        if (previous >= 0) style = transitionStyle(clips[current].transition?.type, progress);
        this.set(this.layers[0], this.veil, 'opacity', style.veil ? String(style.veil.opacity) : '0');
        if (style.veil) this.set(this.layers[0], this.veil, 'background', style.veil.color);

        for (const layer of this.layers) {
            const index = layer.clip;
            const clip = clips[index];
            if (!clip || !showing.has(index)) {
                this.set(layer, layer.box, 'visibility', 'hidden');
                if (!layer.video.paused) layer.video.pause();
                layer.video.muted = true;
                continue;
            }
            const span = this.spans[index];
            const local = clamp(t - span.start, 0, span.span);
            const second = sourceAt(clip, local, span.source);
            const role = index === current ? style.to : style.from;
            this.set(layer, layer.box, 'visibility', 'visible');
            this.set(layer, layer.box, 'zIndex', String(role.zIndex ?? (index === current ? 1 : 0)));
            this.set(layer, layer.box, 'opacity', String(role.opacity ?? 1));
            this.set(layer, layer.box, 'clipPath', role.clipPath || 'none');
            this.set(layer, layer.box, 'transform', role.transform || 'none');
            this.frameShot(layer, clip, local / Math.max(0.04, span.span));

            if (layer.kind === 'video') {
                const video = layer.video;
                if (playing) {
                    const rate = clamp(rateAt(clip, second, span.source), 0.0625, 16);
                    if (Math.abs(video.playbackRate - rate) > 0.005) video.playbackRate = rate;
                    if (video.paused) { this.seek(layer, second); video.play().catch(() => {}); }
                    else if (Math.abs(video.currentTime - second) > DRIFT) this.seek(layer, second);
                } else {
                    if (!video.paused) video.pause();
                    if (Math.abs(video.currentTime - second) > 0.02) this.seek(layer, second);
                }
                // The shot's own sound (t17), crossfaded like the picture.
                const level = Number(clip.volume || 0) * (previous >= 0 ? (index === current ? progress : 1 - progress) : 1);
                video.muted = !playing || level <= 0;
                video.volume = clamp(level, 0, 1);
            }
        }
        this.sound(t, playing);
    }

    /** Fit, subject, slow zoom, look, grade and effects of one shot, `p` through it (0 → 1). */
    frameShot(layer, clip, p) {
        const timeline = this.timeline;
        const fit = clip.fit ?? timeline.format?.fit ?? 'cover';
        const media = layer.kind === 'image' ? layer.image : layer.video;
        this.set(layer, media, 'objectFit', fit === 'cover' ? 'cover' : 'contain');
        const focus = clip.focus && typeof clip.focus === 'object' ? clip.focus : { x: 0, y: 0 };
        this.set(layer, media, 'objectPosition', fit === 'cover' ? `${((1 + focus.x) / 2) * 100}% ${((1 + focus.y) / 2) * 100}%` : '50% 50%');
        this.set(layer, layer.backdrop, 'opacity', fit === 'blur' ? '1' : '0');

        const m = motionAt(clip.motion, smooth(clamp(p, 0, 1)));
        this.set(layer, layer.picture, 'transform', m
            ? `translate(${(-(m.zoom - 1) * (1 + m.x) / 2) * 100}%, ${(-(m.zoom - 1) * (1 + m.y) / 2) * 100}%) scale(${m.zoom})`
            : 'none');

        const look = pictureStyle(timeline.grade, clip.grade, [...(clip.effects || []), ...(timeline.effects || [])], this.scale);
        this.set(layer, layer.picture, 'filter', look.filter);
        const w = look.warmth;
        this.set(layer, layer.warmth, 'background', w > 0 ? `rgb(255 138 36 / ${(w * 0.42).toFixed(3)})` : `rgb(40 130 255 / ${(-w * 0.42).toFixed(3)})`);
        this.set(layer, layer.vignette, 'opacity', look.vignette.toFixed(3));
        this.set(layer, layer.grain, 'opacity', Math.min(0.6, look.grain).toFixed(3));
        this.set(layer, layer.glow, 'opacity', (look.glow * 0.55).toFixed(3));
    }

    /** The sound tracks: each in its own <audio>, faded, the music dipping under the voices. */
    sound(t, playing) {
        const tracks = this.timeline?.audio || [];
        while (this.sounds.length > tracks.length) { const el = this.sounds.pop(); el.pause(); el.removeAttribute('src'); }
        const voiced = tracks.some((track) => track.role === 'voice' && trackVolumeAt(track, t, this.durations[track.take], this.length) > 0);
        tracks.forEach((track, j) => {
            let el = this.sounds[j];
            if (!el) { el = new Audio(); el.preload = 'auto'; this.sounds[j] = el; }
            const url = this.take(track.take)?.url || '';
            if (el.getAttribute('src') !== url) el.src = url;
            let level = trackVolumeAt(track, t, this.durations[track.take], this.length);
            if (voiced && track.role !== 'voice' && track.role !== 'sfx') level *= 1 - 0.8 * Number(this.timeline.ducking ?? 0.7);
            const second = Number(track.in || 0) + (t - Number(track.start || 0));
            if (playing && level > 0) {
                el.volume = clamp(level, 0, 1);
                if (el.paused) { try { el.currentTime = second; } catch { /* not loaded yet */ } el.play().catch(() => {}); }
                else if (Math.abs(el.currentTime - second) > DRIFT) el.currentTime = second;
            } else if (!el.paused) {
                el.pause();
            }
        });
    }

    pause() {
        this.playing = false;
        this.layers.forEach((layer) => { layer.video.pause(); layer.video.muted = true; });
        this.sounds.forEach((el) => el.pause());
    }

    destroy() {
        this.resized.disconnect();
        this.pause();
        this.layers.forEach((layer) => { layer.video.removeAttribute('src'); layer.video.load(); layer.box.remove(); });
        this.sounds.forEach((el) => el.removeAttribute('src'));
        this.veil.remove();
    }
}
