import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn(() => Promise.resolve({}));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: {
        get: vi.fn(),
        post: (...args) => post(...args),
        delete: vi.fn(),
    },
}));

import {
    PRODUCT_EVENTS,
    flushProductEvents,
    resetProductEvents,
    trackProductEvent,
} from '../../resources/assets/js/app/product-events.js';

describe('product events (B9.1)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        post.mockClear();
        resetProductEvents();
    });

    afterEach(() => {
        resetProductEvents();
        vi.useRealTimers();
    });

    it('groups events and ships them once, after the flush delay', () => {
        trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'imagine');
        trackProductEvent(PRODUCT_EVENTS.GENERATION_STARTED, 'fal-ai/flux-pro', 'imagine');

        expect(post).not.toHaveBeenCalled();

        vi.advanceTimersByTime(3000);

        expect(post).toHaveBeenCalledTimes(1);
        const [url, body, options] = post.mock.calls[0];
        expect(url).toBe('/product-events');
        expect(body.events).toEqual([
            { name: 'module_opened', module: 'imagine', attribute: '' },
            { name: 'generation_started', module: 'imagine', attribute: 'fal-ai/flux-pro' },
        ]);
        expect(options.errorHandler).toBe(false);
    });

    it('refuses unknown event names entirely', () => {
        trackProductEvent('prompt_typed', 'whatever', 'imagine');

        vi.advanceTimersByTime(3000);

        expect(post).not.toHaveBeenCalled();
    });

    it('strips attributes that could carry user content', () => {
        // A prompt has spaces, a private URL has "://": both must degrade to
        // an empty attribute while the journey step itself still counts.
        trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'un chat astronaute sur mars', 'imagine');
        trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, 'https://private.example/file.png', 'video');
        trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, 'FLUX-Pro.v1_1:dev/base', 'video');

        vi.advanceTimersByTime(3000);

        expect(post.mock.calls[0][1].events).toEqual([
            { name: 'generation_failed', module: 'imagine', attribute: '' },
            { name: 'model_selected', module: 'video', attribute: '' },
            { name: 'model_selected', module: 'video', attribute: 'flux-pro.v1_1:dev/base' },
        ]);
    });

    it('normalizes unknown modules to empty', () => {
        trackProductEvent(PRODUCT_EVENTS.ADVANCED_OPENED, '', 'writer');

        vi.advanceTimersByTime(3000);

        expect(post.mock.calls[0][1].events).toEqual([
            { name: 'advanced_opened', module: '', attribute: '' },
        ]);
    });

    it('caps a batch at 25 events and keeps the rest for the next flush', () => {
        for (let i = 0; i < 30; i++) {
            trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'imagine');
        }

        // The 25th push flushes immediately.
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][1].events).toHaveLength(25);

        vi.advanceTimersByTime(3000);

        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[1][1].events).toHaveLength(5);
    });

    it('asks for keepalive when flushing at page teardown', () => {
        trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'video');

        flushProductEvents({ keepalive: true });

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][2].keepalive).toBe(true);
    });

    it('stays silent when the endpoint rejects the batch', async () => {
        post.mockImplementationOnce(() => Promise.reject(new Error('offline')));

        trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'imagine');
        vi.advanceTimersByTime(3000);

        // A rejection handled inside the module: advancing the microtask
        // queue must not surface an unhandled rejection.
        await vi.runAllTimersAsync();
    });
});
