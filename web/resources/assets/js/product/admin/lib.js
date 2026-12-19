import { useCallback, useEffect, useState } from 'react';
import { __ } from '../../base/translate';
import { api, boot } from '../lib';

/** Every call of the super-admin goes under /admin/api. */
export const adminApi = (method, path, body) => api(method, `/admin/api${path}`, body);

/** The currency of the platform, and how many decimals its prices carry. */
export const currencyCode = () => boot.currency || 'XOF';
export const decimals = (code) => new Intl.NumberFormat('en', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits;

/** A price stored in minor units (cents, or francs for XOF). */
export const price = (amount, code = currencyCode()) => {
    const safeCode = code || currencyCode();
    const formatted = new Intl.NumberFormat(document.documentElement.lang || 'fr-FR', {
        style: 'currency',
        currency: safeCode,
    }).format((amount || 0) / 10 ** decimals(safeCode));
    return safeCode === 'XOF' ? formatted.replace(/\bF\s*CFA\b|FCFA/g, 'F CFA') : formatted;
};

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

/** Default structured plan config presets aligned with PlanEntitlements.php. */
export const PLAN_CONFIG_DEFAULTS = {
    standard: {
        modules: {
            courses: true,
            paths: true,
            knowledge_base: true,
            brand_kit: true,
            live_agents: true,
            learner_assistant: true,
            marketplace_sales: true,
            workstations: true,
            cloud_capture: true,
            chrome_capture: true,
            copilot_web: false,
            copilot_desktop: false,
        },
        capabilities: {
            video_vision: true,
            film_studio: true,
            media_generation: true,
            voice_mode: true,
            mirror_n1: true,
            mirror_n2: false,
            ai_roleplay: false,
            recertification_delta: false,
            approval_workflow: false,
            audit_export: false,
            pii_auto_blur: false,
            sso: false,
            scim: false,
            mcp_server: false,
            composio_integrations: true,
        },
        quotas: {
            cloud_captures_per_month: 5,
            live_agents_cap: null,
            knowledge_docs_cap: null,
            workstations_cap: null,
            roleplay_attempts_per_learner: 3,
        },
        models: null,
    },
    pro: {
        modules: {
            courses: true,
            paths: true,
            knowledge_base: true,
            brand_kit: true,
            live_agents: true,
            learner_assistant: true,
            marketplace_sales: true,
            workstations: true,
            cloud_capture: true,
            chrome_capture: true,
            copilot_web: true,
            copilot_desktop: false,
        },
        capabilities: {
            video_vision: true,
            film_studio: true,
            media_generation: true,
            voice_mode: true,
            mirror_n1: true,
            mirror_n2: true,
            ai_roleplay: true,
            recertification_delta: true,
            approval_workflow: false,
            audit_export: true,
            pii_auto_blur: false,
            sso: true,
            scim: false,
            mcp_server: true,
            composio_integrations: true,
        },
        quotas: {
            cloud_captures_per_month: null,
            live_agents_cap: null,
            knowledge_docs_cap: null,
            workstations_cap: null,
            roleplay_attempts_per_learner: 3,
        },
        models: null,
    },
    enterprise: {
        modules: {
            courses: true,
            paths: true,
            knowledge_base: true,
            brand_kit: true,
            live_agents: true,
            learner_assistant: true,
            marketplace_sales: true,
            workstations: true,
            cloud_capture: true,
            chrome_capture: true,
            copilot_web: true,
            copilot_desktop: true,
        },
        capabilities: {
            video_vision: true,
            film_studio: true,
            media_generation: true,
            voice_mode: true,
            mirror_n1: true,
            mirror_n2: true,
            ai_roleplay: true,
            recertification_delta: true,
            approval_workflow: true,
            audit_export: true,
            pii_auto_blur: true,
            sso: true,
            scim: true,
            mcp_server: true,
            composio_integrations: true,
        },
        quotas: {
            cloud_captures_per_month: null,
            live_agents_cap: null,
            knowledge_docs_cap: null,
            workstations_cap: null,
            roleplay_attempts_per_learner: 3,
        },
        models: null,
    },
};

/** Flat default capability matrix aligned with PlanEntitlements.php (backward-compatible). */
export const PLAN_TIER_DEFAULTS = Object.fromEntries(
    Object.entries(PLAN_CONFIG_DEFAULTS).map(([tier, cfg]) => [tier, { ...cfg.modules, ...cfg.capabilities }]),
);

export const planModuleGroups = () => [
    {
        id: 'lms',
        title: __('Creation & LMS'),
        items: [
            { key: 'courses', label: __('Courses & quizzes'), hint: __('Course studio, quizzes, certificates, catalogue and learner tracking.') },
            { key: 'paths', label: __('Learning paths'), hint: __('Multi-course training paths and structured team assignments.'), requires: 'courses' },
            { key: 'knowledge_base', label: __('Knowledge Base & SOPs'), hint: __('Enterprise knowledge library, SOP Studio, presentations and RAG indexing.') },
            { key: 'brand_kit', label: __('Brand Kit'), hint: __('Company colors, fonts, logos and automatic visual branding.') },
            { key: 'marketplace_sales', label: __('Marketplace sales'), hint: __('Sell courses publicly and collect payouts.') },
        ],
    },
    {
        id: 'capture',
        title: __('Capture & Workstations'),
        items: [
            { key: 'workstations', label: __('Windows workstations'), hint: __('Pair local Windows PCs for desktop application capture.') },
            { key: 'cloud_capture', label: __('Cloud web sessions'), hint: __('Automated browser capture on isolated platform workers.') },
            { key: 'chrome_capture', label: __('Direct Chrome capture & video URLs'), hint: __('Record signed-in Chrome tabs at 60 fps and import video links.') },
        ],
    },
    {
        id: 'live',
        title: __('Live Agents, Assistant & Copilot'),
        items: [
            { key: 'live_agents', label: __('Live agents & webinars'), hint: __('Real-time AI demo agents, interactive webinars and public embeds.') },
            { key: 'learner_assistant', label: __('Learner AI assistant'), hint: __('In-app Q&A assistant grounded in published courses and RAG.') },
            { key: 'copilot_web', label: __('Web copilot'), hint: __('Chrome/Edge extension overlay and 1-click capture/sync.') },
            { key: 'copilot_desktop', label: __('Desktop copilot'), hint: __('Native Windows workstation guidance assistant.'), requires: 'copilot_web' },
        ],
    },
];

export const planCapabilityGroups = () => [
    {
        id: 'ai_production',
        title: __('AI Production & Simulations'),
        items: [
            { key: 'video_vision', label: __('AI Video Vision'), hint: __('Native audio + fine gesture video analysis for automatic training dossiers.') },
            { key: 'film_studio', label: __('2D Film Studio'), hint: __('Server-side 2D lesson rendering, voice-over and encrypted HLS montage.') },
            { key: 'media_generation', label: __('AI Visuals & Slides'), hint: __('Generate diagrams, illustrations and branded slide decks with AI.') },
            { key: 'voice_mode', label: __('Live voice mode'), hint: __('Real-time voice conversation in Creator Chat and Learner Assistant.') },
            { key: 'mirror_n1', label: __('Mirror N1'), hint: __('Interactive guided mirror replays.'), requires: 'courses' },
            { key: 'mirror_n2', label: __('Mirror N2'), hint: __('Multi-step branched sandbox simulations.'), requires: 'mirror_n1' },
            { key: 'ai_roleplay', label: __('AI roleplay'), hint: __('Interactive oral voice practice with automated rubric scoring.'), requires: 'courses' },
        ],
    },
    {
        id: 'enterprise',
        title: __('Governance, Security & Integrations'),
        items: [
            { key: 'recertification_delta', label: __('Delta recertification'), hint: __('Retrain learners only on updated chapters.'), requires: 'courses' },
            { key: 'approval_workflow', label: __('Approval workflow'), hint: __('Formal reviewer sign-off required before course publication.'), requires: 'courses' },
            { key: 'audit_export', label: __('Audit dossier export'), hint: __('PDF and CSV compliance audit reports and Value dashboard.') },
            { key: 'pii_auto_blur', label: __('Automatic PII blur'), hint: __('Auto-redact sensitive fields in recordings.') },
            { key: 'sso', label: __('SSO'), hint: __('Enterprise SAML / OIDC single sign-on.') },
            { key: 'scim', label: __('SCIM provisioning'), hint: __('Automatic user and team directory sync.') },
            { key: 'mcp_server', label: __('MCP server'), hint: __('Expose workspace knowledge to external AI tools.') },
            { key: 'composio_integrations', label: __('External integrations'), hint: __('Connect third-party apps (CRM, Slack, Calendar, Notion) via Composio.') },
        ],
    },
];

export const planQuotaList = () => [
    { key: 'cloud_captures_per_month', label: __('Cloud captures per month'), hint: __('Monthly automated cloud browser runs. Leave blank for unlimited, 0 to disable.') },
    { key: 'live_agents_cap', label: __('Active live agents / webinars'), hint: __('Maximum live agents and webinars a workspace can hold. Blank = unlimited.') },
    { key: 'knowledge_docs_cap', label: __('Knowledge Base items'), hint: __('Maximum documents, SOPs, presentations and assets indexed in the Knowledge Base. Blank = unlimited.') },
    { key: 'workstations_cap', label: __('Active Windows workstations'), hint: __('Maximum paired local Windows PCs. Blank = unlimited.') },
    { key: 'roleplay_attempts_per_learner', label: __('Oral roleplay attempts per learner'), hint: __('Hard ceiling per roleplay scenario (max 3). Blank = scenario default, 0 = disabled.') },
];

export const planFeatureList = () => [
    ...planModuleGroups().flatMap((g) => g.items),
    ...planCapabilityGroups().flatMap((g) => g.items),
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
