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

export const planTierLabels = () => ({
    standard: __('Standard'),
    pro: __('Pro'),
    enterprise: __('Enterprise'),
});

export const planTierVariant = (tier) => ({
    standard: 'outline',
    pro: 'default',
    enterprise: 'success',
}[tier] || 'outline');

/** Default capability matrix aligned with PlanEntitlements.php. */
export const PLAN_TIER_DEFAULTS = {
    standard: {
        cloud_capture: true,
        mirror_n1: true,
        mirror_n2: false,
        recertification_delta: false,
        sso: false,
        scim: false,
        pii_auto_blur: false,
        mcp_server: false,
        copilot_web: false,
        copilot_desktop: false,
        ai_roleplay: false,
        audit_export: false,
        approval_workflow: false,
    },
    pro: {
        cloud_capture: true,
        mirror_n1: true,
        mirror_n2: true,
        recertification_delta: true,
        sso: true,
        scim: false,
        pii_auto_blur: false,
        mcp_server: true,
        copilot_web: true,
        copilot_desktop: false,
        ai_roleplay: true,
        audit_export: true,
        approval_workflow: false,
    },
    enterprise: {
        cloud_capture: true,
        mirror_n1: true,
        mirror_n2: true,
        recertification_delta: true,
        sso: true,
        scim: true,
        pii_auto_blur: true,
        mcp_server: true,
        copilot_web: true,
        copilot_desktop: true,
        ai_roleplay: true,
        audit_export: true,
        approval_workflow: true,
    },
};

export const planFeatureList = () => [
    { key: 'cloud_capture', label: __('Cloud capture'), hint: __('Automated browser capture on platform workers.') },
    { key: 'mirror_n1', label: __('Mirror N1'), hint: __('Interactive guided mirror replays.') },
    { key: 'mirror_n2', label: __('Mirror N2'), hint: __('Multi-step branched sandbox simulations.') },
    { key: 'recertification_delta', label: __('Delta recertification'), hint: __('Retrain learners only on updated chapters.') },
    { key: 'sso', label: __('SSO'), hint: __('Enterprise SAML / OIDC single sign-on.') },
    { key: 'scim', label: __('SCIM provisioning'), hint: __('Automatic user and team directory sync.') },
    { key: 'pii_auto_blur', label: __('Automatic PII blur'), hint: __('Auto-redact sensitive fields in recordings.') },
    { key: 'mcp_server', label: __('MCP server'), hint: __('Expose workspace knowledge to external AI tools.') },
    { key: 'copilot_web', label: __('Web copilot'), hint: __('In-browser guidance overlay for learners.') },
    { key: 'copilot_desktop', label: __('Desktop copilot'), hint: __('Native workstation guidance assistant.') },
    { key: 'ai_roleplay', label: __('AI roleplay'), hint: __('Interactive voice and scenario practice.') },
    { key: 'audit_export', label: __('Audit dossier export'), hint: __('PDF and CSV compliance audit reports and Value dashboard.') },
    { key: 'approval_workflow', label: __('Approval workflow'), hint: __('Formal reviewer sign-off required before course publication.') },
];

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
