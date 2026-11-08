import { useCallback, useEffect, useState } from 'react';
import { __ } from '../../base/translate';
import { api, boot } from '../lib';

/** Every call of the super-admin goes under /admin/api. */
export const adminApi = (method, path, body) => api(method, `/admin/api${path}`, body);

/** The currency of the platform, and how many decimals its prices carry. */
export const currencyCode = () => boot.currency || 'XOF';
export const decimals = (code) => new Intl.NumberFormat('en', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits;

/** A price stored in minor units (cents, or francs for XOF). */
export const price = (amount, code = currencyCode()) => new Intl.NumberFormat(document.documentElement.lang, {
    style: 'currency',
    currency: code,
}).format((amount || 0) / 10 ** decimals(code));

export const billingCycleLabels = () => ({
    monthly: __('Monthly'),
    yearly: __('Yearly'),
    'one-time': __('One time pack'),
    lifetime: __('Lifetime'),
});

export const subscriptionStatusLabels = () => ({
    trialing: __('Trialing'),
    active: __('Active'),
    canceled: __('Cancelled'),
    ended: __('Ended'),
});

export const orderStatusLabels = () => ({
    draft: __('Draft'),
    pending: __('Pending'),
    failed: __('Failed'),
    processing: __('Processing'),
    completed: __('Completed'),
    cancelled: __('Cancelled'),
});

export const planStatusLabels = () => ({ 0: __('Inactive'), 1: __('Active'), 2: __('Hidden') });

/** The colour a status takes in a badge. */
export const statusVariant = (status) => ({
    active: 'success',
    completed: 'success',
    trialing: 'warning',
    pending: 'warning',
    processing: 'warning',
    failed: 'destructive',
    canceled: 'default',
    cancelled: 'default',
    ended: 'default',
    draft: 'outline',
}[status] || 'default');

const LIMIT = 25;

/**
 * A list of the admin API, page after page from the last id seen, with the
 * total that matches the filters. `query` is a query string, the key of the list.
 */
export function useList(path, query) {
    const [state, setState] = useState({ items: [], busy: true, error: null, more: false });
    const [total, setTotal] = useState(null);

    const fetchPage = useCallback(async (after) => {
        const params = new URLSearchParams(query);
        params.set('limit', LIMIT);
        if (after) {
            params.set('starting_after', after);
        }
        setState((now) => ({ ...now, busy: true, error: null }));
        try {
            const page = await adminApi('GET', `${path}?${params}`);
            setState((now) => ({
                items: after ? [...now.items, ...page.data] : page.data,
                busy: false,
                error: null,
                more: page.data.length >= LIMIT,
            }));
        } catch (error) {
            if (error.status === 401) {
                window.location.href = `/login?redirect=${encodeURIComponent(window.location.pathname)}`;
                return;
            }
            setState((now) => ({ ...now, busy: false, error }));
        }
    }, [path, query]);

    const count = useCallback(() => {
        adminApi('GET', `${path}/count?${query}`).then((r) => setTotal(r.count)).catch(() => setTotal(null));
    }, [path, query]);

    useEffect(() => {
        fetchPage(null);
        count();
    }, [fetchPage, count]);

    return {
        ...state,
        total,
        loadMore: () => fetchPage(state.items.at(-1)?.id),
        reload: () => {
            count();
            return fetchPage(null);
        },
        /** Changes one item in place, without reading the page again. */
        patch: (id, change) => setState((now) => ({ ...now, items: now.items.map((item) => (item.id === id ? { ...item, ...change } : item)) })),
    };
}
