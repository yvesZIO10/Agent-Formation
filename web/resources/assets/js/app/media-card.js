'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { __ } from '../base/translate.js';
import { isInFlight, isFailed } from './item-state.js';

/**
 * Polls the generations that have not finished, on behalf of every card on the
 * page.
 *
 * One poller rather than a timer per card: a single turn can produce several
 * generations, and a conversation scrolled back through can hold dozens. Each
 * card registers the item it is waiting on and gets a callback when the server
 * has something new to say.
 *
 * Nothing here is chat-specific -- the endpoint takes any library item id and
 * answers with the right resource for its kind, so video, speech and
 * transcription need no new code when they arrive.
 */
const poller = {
    /** @type {Map<string, Set<Function>>} */
    waiting: new Map(),
    timer: null,

    /** How long between sweeps, and how far it backs off while nothing changes. */
    interval: 3000,
    maxInterval: 15000,

    /** Stop eventually: a generation the server has forgotten must not poll for ever.
     *  EndFailedGenerations sweeps stale items to FAILED after an hour anyway. */
    maxAttempts: 200,
    attempts: 0,

    watch(id, onUpdate) {
        if (!this.waiting.has(id)) {
            this.waiting.set(id, new Set());
        }

        this.waiting.get(id).add(onUpdate);
        this.start();

        return () => {
            const subs = this.waiting.get(id);

            if (!subs) {
                return;
            }

            subs.delete(onUpdate);

            if (subs.size === 0) {
                this.waiting.delete(id);
            }

            if (this.waiting.size === 0) {
                this.stop();
            }
        };
    },

    start() {
        if (this.timer || this.waiting.size === 0) {
            return;
        }

        this.attempts = 0;
        this.interval = 3000;
        this.timer = setTimeout(() => this.sweep(), this.interval);
    },

    stop() {
        clearTimeout(this.timer);
        this.timer = null;
    },

    async sweep() {
        this.timer = null;

        if (this.waiting.size === 0) {
            return;
        }

        // A hidden tab is a tab nobody is watching the image appear in. Wait
        // for it to come back rather than polling into the void.
        if (document.hidden) {
            this.timer = setTimeout(() => this.sweep(), this.interval);
            return;
        }

        this.attempts++;

        let changed = false;

        for (const id of [...this.waiting.keys()]) {
            try {
                // Quietly: an item that went out of reach (private mode turned
                // off) answers 404, and that is not worth a toast.
                const response = await api.get(`/library/${id}`, {}, { errorHandler: false });
                const item = await response.json();

                for (const cb of this.waiting.get(id) ?? []) {
                    cb(item);
                }

                if (!isInFlight(item.state)) {
                    changed = true;
                }
            } catch (e) {
                // A generation the server cannot answer for is not worth
                // hammering. The card keeps whatever it last knew.
                this.waiting.delete(id);
            }
        }

        if (this.waiting.size === 0 || this.attempts > this.maxAttempts) {
            this.stop();
            return;
        }

        // Slow down while nothing is happening; snap back when it does.
        this.interval = changed
            ? 3000
            : Math.min(this.interval * 1.25, this.maxInterval);

        this.timer = setTimeout(() => this.sweep(), this.interval);
    },
};

document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
        poller.start();
    }
});

/**
 * A generation rendered in the conversation: the image itself rather than a
 * chip pointing at it somewhere else.
 *
 * The card is built from the tool result -- see MediaResult on the server --
 * which is why it can be drawn mid-stream and why it survives a reload: that
 * result is persisted on the message's tool part. When the message also
 * carries the item in `items`, the group builder passes the fresher of the two
 * in, so a page opened long after the fact shows the finished image rather
 * than the "processing" the envelope was frozen with.
 */
export function mediaCardView() {
    Alpine.data('mediaCard', (card) => ({
        card,
        menuOpen: false,
        unwatch: null,

        init() {
            this.follow();

            // A card replaced in place by a later render should not keep the
            // old subscription alive.
            this.$watch('card.id', () => this.follow());
        },

        destroy() {
            this.unwatch?.();
            this.unwatch = null;
        },

        follow() {
            this.unwatch?.();
            this.unwatch = null;

            if (!this.card?.id || !this.isProcessing) {
                return;
            }

            this.unwatch = poller.watch(this.card.id, (item) => {
                this.card = {
                    ...this.card,
                    state: item.state,
                    progress: item.progress,
                    url: item.output_file?.url ?? this.card.url,
                    width: item.output_file?.width ?? this.card.width,
                    height: item.output_file?.height ?? this.card.height,
                    blur_hash: item.output_file?.blur_hash ?? this.card.blur_hash,
                    title: item.title ?? this.card.title,
                    cover: item.cover_image?.url ?? this.card.cover,
                };

                if (!this.isProcessing) {
                    this.destroy();
                }
            });
        },

        /**
         * Two sources spell a state differently, so both are understood here
         * rather than at each call site: the tool result states it as a word,
         * the polled resource as the numeric enum.
         */
        get isProcessing() {
            const state = this.card?.state;

            if (state === 'processing') {
                return true;
            }

            if (state === 'completed' || state === 'failed') {
                return false;
            }

            return typeof state === 'number' ? isInFlight(state) : false;
        },

        get hasFailed() {
            const state = this.card?.state;

            return state === 'failed'
                || (typeof state === 'number' && isFailed(state));
        },

        /** Has something to show, whatever kind it is. */
        get isReady() {
            if (this.isProcessing || this.hasFailed) {
                return false;
            }

            // A transcript's output is its text; it has no file to point at.
            return this.card?.kind === 'transcription'
                ? !!this.card?.text
                : !!this.card?.url;
        },

        get kindIcon() {
            switch (this.card?.kind) {
                case 'video': return 'ti-video';
                case 'speech': return 'ti-volume';
                case 'music': return 'ti-music';
                case 'transcription': return 'ti-file-text';
                default: return 'ti-photo';
            }
        },

        /** Kinds that fill a frame, as opposed to a player or a block of text. */
        get isVisual() {
            const kind = this.card?.kind;

            return kind === 'image' || kind === 'video' || !kind;
        },

        get hasSegments() {
            return Array.isArray(this.card?.segments)
                && this.card.segments.length > 0;
        },

        /** Seconds as m:ss, or h:mm:ss once there is an hour to show. */
        stamp(seconds) {
            const t = Math.max(0, Math.floor(Number(seconds) || 0));
            const h = Math.floor(t / 3600);
            const m = Math.floor((t % 3600) / 60);
            const s = t % 60;

            return h > 0
                ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
                : `${m}:${String(s).padStart(2, '0')}`;
        },

        /** A finished video, which sizes itself rather than filling a frame. */
        get isReadyVideo() {
            return this.isReady && this.card?.kind === 'video';
        },

        get hasSize() {
            return !!(this.card?.width && this.card?.height);
        },

        /** Finished, one way or the other -- nothing more is coming. */
        get isSettled() {
            return this.isReady || this.hasFailed;
        },

        get hasInputs() {
            return (this.card?.inputs?.length ?? 0) > 0;
        },

        /** One reference is described by its size, several by their count. */
        get referenceDetail() {
            const inputs = this.card?.inputs ?? [];

            if (inputs.length > 1) {
                return __('%d images').replace('%d', inputs.length);
            }

            const only = inputs[0];

            return (only?.width && only?.height)
                ? `${only.width} × ${only.height}`
                : __('1 image');
        },

        /**
         * The card's name. Never the prompt: it is a paragraph, it is already
         * shown in its own row below, and it would be replaced by the real
         * title a moment later -- so the head bar would rewrite itself.
         */
        get label() {
            if (this.card?.title) {
                return this.card.title;
            }

            switch (this.card?.kind) {
                case 'video': return __('Generated video');
                case 'speech': return __('Voice-over');
                case 'music': return __('Music');
                case 'transcription': return __('Transcript');
                default: return __('Generated image');
            }
        },

        /**
         * The provider has taken the job and it now outlives this page. Until
         * then the request is still in flight and there is nothing to promise.
         */
        get isQueued() {
            return this.isProcessing && !!this.card?.id;
        },

        /**
         * As soon as the item exists it has a page of its own, whether or not
         * it has finished -- which is the point of offering it while a slow
         * generation runs: the tool shows the same job with its progress, and
         * the user can wait there instead of on this card. A failed one is
         * worth opening too, since that page says what went wrong.
         *
         * Unless that tool is switched off for the workspace, in which case
         * its view redirects to /app and the link goes nowhere. Chat's own
         * generation is deliberately independent of those switches, so this
         * combination is reachable rather than theoretical. Absent config
         * means yes, so an older cached page keeps the button it had.
         */
        get canOpenInApp() {
            if (!this.card?.id) {
                return false;
            }

            const apps = this.config?.apps;

            return apps ? apps[this.appKey] !== false : true;
        },

        /**
         * Opens the message's whole set, positioned on this one, so the arrows
         * page through a turn that produced several images.
         */
        preview() {
            if (!this.isReady || !this.isVisual) {
                return;
            }

            const siblings = (this.$el.closest('[data-media-group]')
                ? [...this.$el.closest('[data-media-group]').querySelectorAll('[data-media-item]')]
                : [this.$el]);

            const items = siblings
                .map((el) => ({
                    src: el.dataset.mediaUrl,
                    title: el.dataset.mediaTitle || __('Generated image'),
                    type: el.dataset.mediaKind === 'video' ? 'video' : 'image',
                }))
                .filter((o) => o.src);

            const index = Math.max(
                items.findIndex((o) => o.src === this.card.url),
                0
            );

            window.preview.open({ items, index });
        },

        /**
         * The references as their own set, opened on the one clicked. Kept
         * apart from the output deliberately: paging from a reference into
         * the finished image would make them one sequence, and they are the
         * before and after of the same thing rather than a gallery.
         */
        previewInput(index) {
            const items = (this.card.inputs || []).map((input, i) => ({
                src: input.url,
                title: (this.card.inputs.length > 1
                    ? `${__('Reference')} ${i + 1}`
                    : __('Reference')),
                type: 'image',
            }));

            if (items.length === 0) {
                return;
            }

            window.preview.open({ items, index });
        },

        async copyText() {
            try {
                await navigator.clipboard.writeText(this.card.text ?? '');
                window.toast.show(__('Copied to clipboard'), 'ti ti-copy');
            } catch (e) {
                window.toast.error(__('Copy is not supported in this browser'));
            }
        },

        async copyUrl() {
            try {
                await navigator.clipboard.writeText(this.card.url);
                window.toast.show(__('Copied to clipboard'), 'ti ti-copy');
            } catch (e) {
                window.toast.error(__('Copy is not supported in this browser'));
            }
        },

        /**
         * The standalone tool that owns this kind. Mirrors chat.js toolKey(),
         * which maps the same library objects for the fallback chip.
         */
        get appKey() {
            switch (this.card?.kind) {
                case 'video': return 'video';
                case 'speech': return 'voiceover';
                case 'music': return 'composer';
                case 'transcription': return 'transcriber';
                default: return 'imagine';
            }
        },

        get appLabel() {
            switch (this.card?.kind) {
                case 'video': return __('Open in Video');
                case 'speech': return __('Open in Voiceover');
                case 'music': return __('Open in Music');
                case 'transcription': return __('Open in Transcriber');
                default: return __('Open in Imagine');
            }
        },

        openInApp() {
            window.open(
                `/app/${this.appKey}/${this.card.id}`,
                '_blank',
                'noopener'
            );
        },
    }));
}
