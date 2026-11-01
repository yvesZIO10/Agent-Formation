'use strict';

import Alpine from 'alpinejs';
import '../../css/chat-narrow.css';
import api from './api.js';
import { toast } from '../base/toast';

/**
 * The floating brainstorm panel.
 *
 * It owns only the shell: open state, geometry, and the conversation it hands
 * to the real `chat` component nested inside it. Every chat behaviour —
 * streaming, attachments, model picker, tools, memory — comes from `chat.js`
 * untouched.
 *
 * Hosts talk to it exclusively through window events, never through the Alpine
 * scope chain: most module pages carry their component on <body>, but veille,
 * coach and work-folder declare theirs on an inner div. Events are the one
 * channel that works the same everywhere.
 */

const STORAGE_KEY = 'avata.brainstorm.geometry';

/** Never let the panel be dragged fully off-screen. */
const MIN_VISIBLE = 64;

const MIN_WIDTH = 320;
const MIN_HEIGHT = 320;

const DEFAULT_WIDTH = 420;
const DEFAULT_HEIGHT = 560;

/** Distance from the viewport edge when no geometry has been stored yet. */
const EDGE_GAP = 24;

export function readGeometry(storage = window.localStorage) {
    try {
        const raw = storage.getItem(STORAGE_KEY);
        if (!raw) {
            return null;
        }

        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') {
            return null;
        }

        const geometry = {
            left: Number(parsed.left),
            top: Number(parsed.top),
            width: Number(parsed.width),
            height: Number(parsed.height),
        };

        return Object.values(geometry).every(Number.isFinite) ? geometry : null;
    } catch {
        return null;
    }
}

/**
 * Keeps a stored position usable after the window was resized or the panel was
 * last closed on a wider screen.
 */
export function clampGeometry(geometry, viewport) {
    const width = Math.min(
        Math.max(geometry.width, MIN_WIDTH),
        Math.max(MIN_WIDTH, viewport.width - EDGE_GAP)
    );
    const height = Math.min(
        Math.max(geometry.height, MIN_HEIGHT),
        Math.max(MIN_HEIGHT, viewport.height - EDGE_GAP)
    );

    return {
        width,
        height,
        left: Math.min(
            Math.max(geometry.left, MIN_VISIBLE - width),
            viewport.width - MIN_VISIBLE
        ),
        top: Math.min(Math.max(geometry.top, 0), viewport.height - MIN_VISIBLE),
    };
}

export function defaultGeometry(viewport) {
    const width = Math.min(DEFAULT_WIDTH, Math.max(MIN_WIDTH, viewport.width - EDGE_GAP * 2));
    const height = Math.min(DEFAULT_HEIGHT, Math.max(MIN_HEIGHT, viewport.height - EDGE_GAP * 2));

    return {
        width,
        height,
        left: viewport.width - width - EDGE_GAP,
        top: viewport.height - height - EDGE_GAP,
    };
}

/**
 * Subscribes a host module to the panel's result.
 *
 * The host owns the write, which is what lets a plain form field or a React
 * surface subscribe on the same terms as an Alpine one. Returns nothing: the
 * listener lives as long as the page.
 *
 * @param {string} target  field name the host answers for
 * @param {(content: string) => void} write
 */
export function onBrainstormApply(target, write) {
    window.addEventListener('brainstorm-apply', (event) => {
        const detail = event.detail || {};

        if (detail.target !== target) {
            return;
        }

        const content = (detail.content || '').trim();
        if (content) {
            write(content);
        }
    });
}

export function brainstormView() {
    Alpine.data('brainstormWidget', (module, labels = {}) => ({
        module,
        labels,

        isOpen: false,
        conversation: null,
        isLoading: false,
        loadFailed: false,

        history: [],
        historyOpen: false,
        historyLoading: false,

        /** What the next « use this » click writes into, set by the opener. */
        target: null,
        targetLabel: '',

        /** Conversation this side discussion branches from, when there is one. */
        contextId: null,

        /** Selected passage waiting for the chat component to mount. */
        seed: null,

        /**
         * An opening request the panel writes into the composer, and media it
         * attaches. Both ride the same wait as the seed: the chat only mounts
         * once its conversation has loaded. A trigger that passes neither opens
         * the panel exactly as before.
         */
        ask: null,
        attach: [],

        /** In-flight load, so concurrent openings share one request. */
        loadRequest: null,

        left: 0,
        top: 0,
        width: DEFAULT_WIDTH,
        height: DEFAULT_HEIGHT,

        drag: null,
        resize: null,

        init() {
            this.applyGeometry(readGeometry() || defaultGeometry(this.viewport()));

            window.addEventListener('brainstorm-open', (event) => {
                this.open(event.detail || {});
            });

            window.addEventListener('resize', () => {
                if (this.isOpen) {
                    this.applyGeometry(this.geometry());
                }
            });

            // Pointer move/up live on the window so a fast drag that leaves the
            // panel does not strand it mid-gesture.
            window.addEventListener('pointermove', (event) => this.onPointerMove(event));
            window.addEventListener('pointerup', () => this.endGesture());
            window.addEventListener('pointercancel', () => this.endGesture());
        },

        viewport() {
            return { width: window.innerWidth, height: window.innerHeight };
        },

        geometry() {
            return { left: this.left, top: this.top, width: this.width, height: this.height };
        },

        applyGeometry(geometry) {
            const next = clampGeometry(geometry, this.viewport());

            this.left = next.left;
            this.top = next.top;
            this.width = next.width;
            this.height = next.height;
        },

        storeGeometry() {
            try {
                window.localStorage.setItem(STORAGE_KEY, JSON.stringify(this.geometry()));
            } catch {
                // A full or unavailable storage must not break the panel.
            }
        },

        get panelStyle() {
            return `left:${this.left}px;top:${this.top}px;width:${this.width}px;height:${this.height}px`;
        },

        get title() {
            return this.targetLabel
                ? `${this.labels.title || ''} · ${this.targetLabel}`
                : this.labels.title || '';
        },

        open(detail = {}) {
            this.target = detail.target || null;
            this.targetLabel = detail.label || '';
            this.isOpen = true;

            // A side discussion branches from a specific conversation, so a
            // change of source is a change of thread.
            const context = detail.context || null;
            const contextChanged = context !== this.contextId;
            this.contextId = context;

            // Reopening after a resize should not leave the panel off-screen.
            this.applyGeometry(this.geometry());

            // The selected passage is what the side discussion is about, so it
            // rides along as the composer's quote rather than being pasted into
            // the prompt the user still has to write.
            this.seed = (detail.seed || '').trim() || null;
            this.ask = (detail.ask || '').trim() || null;
            this.attach = Array.isArray(detail.attach) ? detail.attach : [];

            // Chained on the load, never polled: an earlier version retried on
            // every $nextTick until the conversation appeared, which is a busy
            // loop for the whole duration of the request — it froze the page.
            this.load(false, contextChanged).then(() => this.applySeed());
        },

        /**
         * Hands the selected passage to the nested chat component.
         *
         * By event rather than through the scope chain: Alpine resolves child
         * to parent, never the reverse, and the chat only mounts once its
         * conversation has loaded.
         */
        applySeed() {
            if (!this.conversation || !this.hasOpening()) {
                return;
            }

            // One frame so the `x-if` that mounts the chat has rendered and its
            // listener is bound.
            this.$nextTick(() => {
                if (!this.hasOpening()) {
                    return;
                }

                window.dispatchEvent(new CustomEvent('brainstorm-seed', {
                    detail: { quote: this.seed || '', ask: this.ask || '', attach: this.attach },
                }));

                this.seed = null;
                this.ask = null;
                this.attach = [];
            });
        },

        /** Anything the opener asked the panel to start from. */
        hasOpening() {
            return Boolean(this.seed || this.ask || (this.attach || []).length);
        },

        close() {
            this.isOpen = false;
        },

        toggle() {
            this.isOpen ? this.close() : this.open({ target: this.target, label: this.targetLabel });
        },

        /**
         * Always returns a promise, including on the early exits, so a caller
         * can chain on it without guarding.
         */
        load(reset = false, force = false) {
            if (this.isLoading) {
                return this.loadRequest || Promise.resolve();
            }

            if (this.conversation && !reset && !force) {
                return Promise.resolve();
            }

            this.isLoading = true;
            this.loadFailed = false;

            const payload = { module: this.module, reset };

            if (this.contextId) {
                payload.context_id = this.contextId;
            }

            this.loadRequest = api
                .post('/ai/conversations/brainstorm', payload, { errorHandler: false })
                .then((response) => response.json())
                .then((conversation) => {
                    this.conversation = conversation;
                })
                .catch(() => {
                    this.loadFailed = true;
                })
                .finally(() => {
                    this.isLoading = false;
                    this.loadRequest = null;
                });

            return this.loadRequest;
        },

        /** Starts a clean thread; the previous one stays in the library. */
        newThread() {
            this.historyOpen = false;
            this.conversation = null;
            this.load(true);
        },

        toggleHistory() {
            this.historyOpen = !this.historyOpen;

            if (this.historyOpen) {
                this.fetchHistory();
            }
        },

        fetchHistory() {
            this.historyLoading = true;

            api.get('/ai/conversations/brainstorm', { module: this.module }, { errorHandler: false })
                .then((response) => response.json())
                .then((payload) => {
                    this.history = Array.isArray(payload?.data) ? payload.data : [];
                })
                .catch(() => {
                    this.history = [];
                })
                .finally(() => {
                    this.historyLoading = false;
                });
        },

        /**
         * Reopens a past thread. The conversation is swapped wholesale so the
         * nested chat component remounts on it rather than merging two threads.
         */
        openThread(entry) {
            if (!entry?.id || entry.id === this.conversation?.id) {
                this.historyOpen = false;
                return;
            }

            this.historyOpen = false;
            this.isLoading = true;
            this.loadFailed = false;
            this.conversation = null;

            api.get(`/library/conversations/${entry.id}`, {}, { errorHandler: false })
                .then((response) => response.json())
                .then((conversation) => {
                    this.conversation = conversation;
                })
                .catch(() => {
                    this.loadFailed = true;
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        get pinnedHistory() {
            return this.history.filter((entry) => entry.is_pinned);
        },

        get recentHistory() {
            return this.history.filter((entry) => !entry.is_pinned);
        },

        historyLabel(entry) {
            return entry?.title || this.labels.untitled || '';
        },

        startDrag(event) {
            if (event.button !== undefined && event.button !== 0) {
                return;
            }

            this.drag = {
                offsetX: event.clientX - this.left,
                offsetY: event.clientY - this.top,
            };
        },

        startResize(event) {
            if (event.button !== undefined && event.button !== 0) {
                return;
            }

            event.stopPropagation();

            this.resize = {
                startX: event.clientX,
                startY: event.clientY,
                width: this.width,
                height: this.height,
            };
        },

        onPointerMove(event) {
            if (this.drag) {
                this.applyGeometry({
                    ...this.geometry(),
                    left: event.clientX - this.drag.offsetX,
                    top: event.clientY - this.drag.offsetY,
                });

                return;
            }

            if (this.resize) {
                this.applyGeometry({
                    ...this.geometry(),
                    width: this.resize.width + (event.clientX - this.resize.startX),
                    height: this.resize.height + (event.clientY - this.resize.startY),
                });
            }
        },

        endGesture() {
            if (!this.drag && !this.resize) {
                return;
            }

            this.drag = null;
            this.resize = null;
            this.storeGeometry();
        },

        /**
         * Hands an assistant answer to the module that opened the panel. The
         * host owns the write, so a React surface or a plain form field can
         * subscribe just as well as an Alpine one.
         */
        apply(content) {
            const text = (content || '').trim();

            if (!text) {
                return;
            }

            window.dispatchEvent(new CustomEvent('brainstorm-apply', {
                detail: { target: this.target, module: this.module, content: text },
            }));

            toast.success(this.labels.applied || '');
            this.close();
        },
    }));
}
