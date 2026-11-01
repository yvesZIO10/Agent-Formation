`use strict`;

const UNSAFE_PATH = /(^|\/)(?:logout|sign-out|download|export|delete|destroy)(?:\/|$)/i;
const PREFETCH_REL = 'prefetch';

let initialized = false;

function currentConnection() {
    return navigator.connection || navigator.mozConnection || navigator.webkitConnection || null;
}

export function connectionAllowsPrefetch(connection = currentConnection()) {
    if (!connection) {
        return true;
    }

    return !connection.saveData && !String(connection.effectiveType || '').toLowerCase().includes('2g');
}

// document.baseURI follows <base href="/">: "app" from /admin/plans means /app, not /admin/app.
export function prefetchUrlForLink(link, baseUrl = document.baseURI) {
    if (!link?.hasAttribute?.('data-prefetch') || link.hasAttribute('data-no-prefetch')) {
        return null;
    }

    if (
        link.hasAttribute('download')
        || link.getAttribute('target') === '_blank'
        || link.getAttribute('aria-disabled') === 'true'
        || String(link.dataset.method || 'GET').toUpperCase() !== 'GET'
    ) {
        return null;
    }

    const rawHref = String(link.getAttribute('href') || '').trim();
    if (!rawHref || rawHref.startsWith('#') || /^(?:mailto|tel|javascript):/i.test(rawHref)) {
        return null;
    }

    let url;
    try {
        url = new URL(rawHref, baseUrl);
    } catch {
        return null;
    }

    const current = new URL(baseUrl);
    if (url.origin !== current.origin || !['http:', 'https:'].includes(url.protocol)) {
        return null;
    }

    if (UNSAFE_PATH.test(url.pathname)) {
        return null;
    }

    url.hash = '';
    return url.href;
}

export function initIntentPrefetch({ hoverDelay = 100 } = {}) {
    if (initialized) {
        return;
    }

    initialized = true;
    const prefetched = new Set();
    let timer = null;
    let pendingUrl = null;
    let activePrefetch = null;

    const clearTimer = () => {
        if (timer !== null) {
            window.clearTimeout(timer);
            timer = null;
        }
        pendingUrl = null;
    };

    const removeActivePrefetch = () => {
        activePrefetch?.remove();
        activePrefetch = null;
    };

    const prefetch = (link) => {
        if (document.hidden || !connectionAllowsPrefetch()) {
            return;
        }

        const url = prefetchUrlForLink(link);
        if (!url || prefetched.has(url)) {
            return;
        }

        removeActivePrefetch();
        const resource = document.createElement('link');
        resource.rel = PREFETCH_REL;
        resource.as = 'document';
        resource.href = url;
        resource.addEventListener('load', removeActivePrefetch, { once: true });
        resource.addEventListener('error', removeActivePrefetch, { once: true });
        activePrefetch = resource;
        prefetched.add(url);
        document.head.appendChild(resource);
    };

    const schedule = (link, delay) => {
        const url = prefetchUrlForLink(link);
        if (!url || url === pendingUrl || prefetched.has(url)) {
            return;
        }

        clearTimer();
        pendingUrl = url;
        timer = window.setTimeout(() => {
            timer = null;
            pendingUrl = null;
            prefetch(link);
        }, delay);
    };

    document.addEventListener('pointerover', (event) => {
        const link = event.target.closest?.('a[data-prefetch]');
        if (!link || link.contains(event.relatedTarget)) {
            return;
        }

        schedule(link, hoverDelay);
    });

    document.addEventListener('pointerout', (event) => {
        const link = event.target.closest?.('a[data-prefetch]');
        if (link && !link.contains(event.relatedTarget)) {
            clearTimer();
        }
    });

    document.addEventListener('focusin', (event) => {
        const link = event.target.closest?.('a[data-prefetch]');
        if (link) {
            schedule(link, 0);
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clearTimer();
            removeActivePrefetch();
        }
    });

    window.addEventListener('pagehide', () => {
        clearTimer();
        removeActivePrefetch();
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.dispatchEvent(new CustomEvent('avatawork:bfcache-restored'));
        }
    });
}
