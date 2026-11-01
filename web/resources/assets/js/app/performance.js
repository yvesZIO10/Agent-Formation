import { onCLS, onINP, onLCP } from 'web-vitals';
import { getCsrfToken } from '../helpers.js';

const METRIC_ENDPOINT = '/api/performance/vitals';

function normalizeRoute(pathname) {
    return String(pathname || '/')
        .replace(/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/gi, ':id')
        .replace(/\/(\d+)(?=\/|$)/g, '/:number');
}

function navigationType() {
    const entry = performance.getEntriesByType('navigation')[0];
    return entry?.type || 'unknown';
}

export function initPerformanceMonitoring(config = window.avataworkPerformance || {}) {
    const sampleRate = Math.max(0, Math.min(1, Number(config.sampleRate) || 0));
    if (!config.enabled || sampleRate === 0 || Math.random() > sampleRate) {
        return () => {};
    }

    const metrics = new Map();
    let timer = null;
    const route = normalizeRoute(window.location.pathname);
    const navType = navigationType();

    const enqueue = (metric, value, delta = 0, rating = 'unknown') => {
        metrics.set(metric, {
            metric,
            value: Number(value) || 0,
            delta: Number(delta) || 0,
            rating,
            route,
            navigation_type: navType,
            build: config.build || 'dev',
        });

        clearTimeout(timer);
        timer = setTimeout(flush, 5_000);
    };

    const flush = () => {
        if (metrics.size === 0) {
            return;
        }

        const csrf = getCsrfToken();
        const payload = [...metrics.values()];
        metrics.clear();

        // Les mesures sont déjà groupées le temps d'un envoi : elles partent
        // ensemble. Une par requête, c'était trois appels au chargement d'un
        // Studio, et trois jetons pris au limiteur pour la même page.
        fetch(METRIC_ENDPOINT, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...(csrf ? { 'X-CSRF-Token': decodeURIComponent(csrf) } : {}),
            },
            body: JSON.stringify({ metrics: payload }),
        }).catch(() => {});
    };

    const capture = ({ name, value, delta, rating }) => enqueue(name, value, delta, rating);
    onCLS(capture);
    onINP(capture);
    onLCP(capture);

    const navigation = performance.getEntriesByType('navigation')[0];
    if (navigation) {
        enqueue('TTFB', navigation.responseStart, navigation.responseStart, 'unknown');
    }

    let longTaskObserver = null;
    if ('PerformanceObserver' in window && PerformanceObserver.supportedEntryTypes?.includes('longtask')) {
        longTaskObserver = new PerformanceObserver((list) => {
            const longest = Math.max(...list.getEntries().map((entry) => entry.duration), 0);
            if (longest > 0) {
                enqueue('LONG_TASK', longest, longest, longest <= 50 ? 'good' : 'poor');
            }
        });
        longTaskObserver.observe({ type: 'longtask', buffered: true });
    }

    const onVisibilityChange = () => {
        if (document.visibilityState === 'hidden') {
            flush();
        }
    };
    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('pagehide', flush);

    return () => {
        clearTimeout(timer);
        longTaskObserver?.disconnect();
        document.removeEventListener('visibilitychange', onVisibilityChange);
        window.removeEventListener('pagehide', flush);
        flush();
    };
}
