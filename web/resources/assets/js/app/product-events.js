'use strict';

import api from './api';

/**
 * Anonymous product events (B9.1). The schema, the privacy rules and the
 * server-side enforcement live in docs/ANALYTICS_EVENTS.md — this module only
 * queues whitelisted (name, module, attribute) triples and ships them in
 * batches. It must never carry user content: attributes are restricted to
 * model keys and error categories, and anything else is dropped before it
 * leaves the browser (the server re-checks anyway).
 *
 * Failures are silent by design: analytics can never disturb the product.
 */

export const PRODUCT_EVENTS = Object.freeze({
    MODULE_OPENED: 'module_opened',
    MODEL_SELECTED: 'model_selected',
    GENERATION_STARTED: 'generation_started',
    GENERATION_COMPLETED: 'generation_completed',
    GENERATION_FAILED: 'generation_failed',
    HISTORY_OPENED: 'history_opened',
    RESULT_REUSED: 'result_reused',
    ADVANCED_OPENED: 'advanced_opened',
    FEEDBACK_SENT: 'feedback_sent',
});

/**
 * The outcome of a generation, counted once by the caller, when the resource
 * leaves the in-flight states: 3 and 6 (unread) succeeded, 4 failed.
 */
export function trackGenerationOutcome(resource, module) {
    const state = Number(resource?.state);

    if (state === 3 || state === 6) {
        trackProductEvent(PRODUCT_EVENTS.GENERATION_COMPLETED, resource.model || '', module);
    } else if (state === 4) {
        trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'provider_failed', module);
    }
}

const KNOWN_NAMES = new Set(Object.values(PRODUCT_EVENTS));
const KNOWN_MODULES = new Set(['imagine', 'video']);

/** Mirrors ProductEventAttribute::sanitize() server side. */
const ATTRIBUTE_RE = /^[a-z0-9][a-z0-9_.:\/-]{0,63}$/i;

const MAX_BATCH = 25;
const FLUSH_DELAY_MS = 3000;

let queue = [];
let timer = null;

function currentModule() {
    if (typeof window === 'undefined') {
        return '';
    }

    const match = window.location.pathname.match(/^\/app\/(imagine|video)\b/);

    return match ? match[1] : '';
}

function sanitizeAttribute(value) {
    if (typeof value !== 'string') {
        return '';
    }

    value = value.trim();

    if (!ATTRIBUTE_RE.test(value) || value.includes('://')) {
        return '';
    }

    return value.toLowerCase();
}

function scheduleFlush() {
    if (timer) {
        return;
    }

    timer = setTimeout(() => {
        timer = null;
        flushProductEvents();
    }, FLUSH_DELAY_MS);
}

/**
 * @param {string} name      one of PRODUCT_EVENTS
 * @param {string} attribute model key or error category, never free text
 * @param {string} module    'imagine' | 'video'; inferred from the URL when omitted
 */
export function trackProductEvent(name, attribute = '', module = currentModule()) {
    if (!KNOWN_NAMES.has(name)) {
        return;
    }

    queue.push({
        name,
        module: KNOWN_MODULES.has(module) ? module : '',
        attribute: sanitizeAttribute(attribute),
    });

    if (queue.length >= MAX_BATCH) {
        flushProductEvents();
        return;
    }

    scheduleFlush();
}

export function flushProductEvents({ keepalive = false } = {}) {
    if (timer) {
        clearTimeout(timer);
        timer = null;
    }

    if (queue.length === 0) {
        return;
    }

    const events = queue.splice(0, MAX_BATCH);

    api.post('/product-events', { events }, { errorHandler: false, keepalive })
        .catch(() => {
            // Dropped analytics are acceptable; a retry loop is not.
        });

    if (queue.length > 0) {
        scheduleFlush();
    }
}

/** Test seam: forgets pending events and cancels the scheduled flush. */
export function resetProductEvents() {
    queue = [];

    if (timer) {
        clearTimeout(timer);
        timer = null;
    }
}

if (typeof window !== 'undefined') {
    // pagehide covers tab close, refresh and navigation; keepalive lets the
    // last batch survive the page teardown.
    window.addEventListener('pagehide', () => flushProductEvents({ keepalive: true }));
}
