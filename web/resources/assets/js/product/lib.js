import { clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';
import { useCallback, useEffect, useRef, useState } from 'react';
import { getCsrfToken } from '../helpers';
import { __ } from '../base/translate';

export const cn = (...inputs) => twMerge(clsx(inputs));

export const boot = JSON.parse(document.getElementById('boot').textContent);
boot.providers = Object.values(boot.providers);
boot.locales = Object.values(boot.locales);

export class ApiError extends Error {
    constructor(status, data = {}, retryAfter = null) {
        super(data.message || `HTTP ${status}`);
        Object.assign(this, { status, code: data.code, param: data.param, retryAfter, data: data.data });
    }
}

export const VIEW_KEY = 'demobox.view';

export function getActiveView() {
    try {
        const v = localStorage.getItem(VIEW_KEY);
        return v === 'learner' || v === 'company' ? v : null;
    } catch {
        return null;
    }
}

export function setActiveView(view) {
    if (view !== 'learner' && view !== 'company') return;
    try {
        localStorage.setItem(VIEW_KEY, view);
    } catch { /* ignore */ }
    try {
        document.cookie = `demobox_view=${view}; path=/; max-age=31536000; SameSite=Lax`;
    } catch { /* ignore */ }
    window.dispatchEvent(new Event(VIEW_KEY));
}

export function clearActiveView() {
    try {
        localStorage.removeItem(VIEW_KEY);
    } catch { /* ignore */ }
    try {
        document.cookie = 'demobox_view=; path=/; max-age=0; SameSite=Lax';
    } catch { /* ignore */ }
    window.dispatchEvent(new Event(VIEW_KEY));
}

/** Standard headers for raw streaming/SSE fetch calls (CSRF + active view parity). */
export function requestHeaders(extra = {}, includeCsrf = true) {
    const headers = { ...extra };
    const activeView = getActiveView();
    if (activeView) {
        headers['X-DemoBox-View'] = activeView;
    }
    if (includeCsrf) {
        const csrf = getCsrfToken();
        if (csrf) {
            headers['X-CSRF-Token'] = decodeURIComponent(csrf);
        }
    }
    return headers;
}

/** Where the creator is: « demain 9 h » said to the agent is their hour, not the server's. */
export const timezone = () => Intl.DateTimeFormat().resolvedOptions().timeZone;

/** A multipart POST (a file, a recording), with the same errors as `api`. */
export async function upload(path, form) {
    const headers = { Accept: 'application/json' };
    const activeView = getActiveView();
    if (activeView) {
        headers['X-DemoBox-View'] = activeView;
    }
    const csrf = getCsrfToken();
    if (csrf) {
        headers['X-CSRF-Token'] = decodeURIComponent(csrf);
    }
    let response;
    try {
        response = await fetch(path, { method: 'POST', headers, credentials: 'same-origin', body: form });
    } catch {
        throw new ApiError(0, { code: 'network' });
    }
    const text = await response.text();
    let data = null;
    try {
        data = text ? JSON.parse(text) : null;
    } catch {
        // An HTML error page: its status says enough.
    }
    if (!response.ok) {
        if (response.status === 402 && isCreditsExhaustedCode(data?.code)) {
            announceCreditsExhausted(data.code);
        }
        throw new ApiError(response.status, data || {}, response.headers.get('Retry-After'));
    }
    return data;
}

export async function api(method, path, body) {
    const headers = { Accept: 'application/json' };
    const activeView = getActiveView();
    if (activeView) {
        headers['X-DemoBox-View'] = activeView;
    }
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    const csrf = getCsrfToken();
    if (csrf && method !== 'GET') {
        headers['X-CSRF-Token'] = decodeURIComponent(csrf);
    }

    let response;
    try {
        response = await fetch(path, {
            method,
            headers,
            credentials: 'same-origin',
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch {
        throw new ApiError(0, { code: 'network' });
    }

    const text = await response.text();
    let data = null;
    try {
        data = text ? JSON.parse(text) : null;
    } catch {
        // An HTML error page: its status says enough.
    }

    if (!response.ok) {
        if (response.status === 402 && isCreditsExhaustedCode(data?.code)) {
            announceCreditsExhausted(data.code);
        }
        throw new ApiError(response.status, data || {}, response.headers.get('Retry-After'));
    }
    return data;
}

let pendingAccountPrefetch = null;

/** Starts fetching `/api/account` at boot in parallel with locale & shell chunks. */
export function prefetchAccount() {
    if (!pendingAccountPrefetch) {
        pendingAccountPrefetch = api('GET', '/api/account').catch((err) => {
            pendingAccountPrefetch = null;
            throw err;
        });
    }
    return pendingAccountPrefetch;
}

/** Consumes any in-flight boot prefetch once; subsequent reloads always hit `/api/account` fresh. */
export function fetchAccount() {
    if (pendingAccountPrefetch) {
        const promise = pendingAccountPrefetch;
        pendingAccountPrefetch = null;
        return promise;
    }
    return api('GET', '/api/account');
}

/**
 * Crédit unifié (PR 3d): a live voice (the voice mode, the dictation, an Agent Live) signals each minute it lasts, then
 * its end; the server pays the minutes. `onExhausted` runs when the company's credit is used up: the caller hangs up.
 * Returns `end`, to call when the call stops, once or more.
 */
export function meterVoice(voiceId, onExhausted) {
    if (!voiceId) return () => {};
    const path = `/api/voice/${voiceId}`;
    let ended = false;
    const timer = setInterval(() => {
        api('POST', path, {}).catch((error) => {
            if (isCreditsExhaustedCode(error.code) && !ended) {
                end();
                onExhausted?.(error);
            }
        });
    }, 60000);
    function end() {
        if (ended) return;
        ended = true;
        clearInterval(timer);
        window.removeEventListener('pagehide', end);
        const csrf = getCsrfToken();
        // keepalive: the signal leaves even when the page closes.
        fetch(path, {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', ...(csrf ? { 'X-CSRF-Token': decodeURIComponent(csrf) } : {}) },
            body: JSON.stringify({ end: true }),
        }).catch(() => {});
    }
    window.addEventListener('pagehide', end);
    return end;
}

/** Crédit unifié, PR 4: the company's credit is used up; the shell opens the dialog with Recharger / Demander. */
export const CREDITS_EXHAUSTED = 'credits-exhausted';
export const CREDITS_UPDATED = 'credits-updated';
export const CREDITS_UPDATED_STORAGE_KEY = 'demobox:credits-updated';
export const isMemberCapCode = (code) => code === 'member_credits_exhausted' || code === 'member_credit_cap';
export const isCreditsExhaustedCode = (code) => code === 'credits_exhausted' || isMemberCapCode(code);
export function announceCreditsExhausted(code = 'credits_exhausted') {
    const normalized = isMemberCapCode(code) ? 'member_credits_exhausted' : 'credits_exhausted';
    window.dispatchEvent(new CustomEvent(CREDITS_EXHAUSTED, { detail: { code: normalized } }));
}
/** Broadcasts a credit balance/cap change to the current tab and all other open tabs of this origin. */
export function announceCreditsUpdated(workspaceId = null) {
    window.dispatchEvent(new CustomEvent(CREDITS_UPDATED, { detail: { workspaceId } }));
    try {
        localStorage.setItem(CREDITS_UPDATED_STORAGE_KEY, JSON.stringify({ at: Date.now(), workspaceId }));
    } catch {
        // Ignore storage quota or private-mode restrictions; same-tab event already fired.
    }
}

/** The message a person can act on, for every error the API can give. */
export function humanError(error) {
    const codes = {
        network: __('The connection failed. Check your network and try again.'),
        too_many_messages: __('Several messages have already left from this connection. Try again in an hour, or write to us directly.'),
        invalid_contact: __('Your name and a valid e-mail address are needed to answer you.'),
        contact_unavailable: __('The contact form is not set up yet. Write to us directly.'),
        contact_not_sent: __('The message could not be sent. Try again in a moment.'),
        member_cap_reached: __('Your plan has no room left for another member. Remove a pending invitation or change plan.'),
        member_already_joined: __('This person is already a member of the company.'),
        seats_exhausted: __('Every seat of this type is taken. The owner adds seats on the Subscription page.'),
        seats_invalid: __('Choose at least as many seats as the people of the company and the invitations pending, within the plan.'),
        seats_not_bought: __('This subscription is not bought by the seat: choose a plan first.'),
        invitation_email_failed: __('The e-mail could not be sent. Nothing was saved: try again in a moment.'),
        invitation_email_mismatch: __('This invitation was sent to another address. Sign in with that address.'),
        invitation_email_unverified: __('Confirm your e-mail address first, using the link we sent you, then open this invitation again.'),
        team_name_taken: __('A team already has this name.'),
        request_not_proposed: __('This request has already been decided, or has no scenario yet.'),
        owned_workspace_cap: __('You have reached the number of companies your account can own.'),
        lesson_locked: __('This lesson opens once the one before is finished.'),
        quiz_no_attempt_left: __('No attempt left for this quiz.'),
        quiz_attempt_closed: __('This attempt is already handed in. Reload the page to see its result.'),
        quiz_empty: __('This quiz has no question yet.'),
        quiz_not_written: __('The AI could not write the quiz this time. Try again in a moment, or write the questions yourself.'),
        audit_unavailable: __('The audit journal cannot be written right now, so nothing was opened. Try again in a moment.'),
        too_many_requests: __('Too many requests. Wait a moment before asking again.'),
        claude_unavailable: __('The assistant is not available on this platform yet.'),
        turn_running: __('The assistant is still answering. Wait for the end of the answer.'),
        nothing_to_resume: 'Il n’y a plus rien à reprendre ici.',
        credits_exhausted: __('The credit of the company is used up.'),
        member_credits_exhausted: __('Your credit cap for these 30 days is reached.'),
        member_credit_cap: __('Your credit cap for these 30 days is reached.'),
        subscription_required: __('This company has no active subscription.'),
        index_unavailable: __('The search index cannot be reached right now. Try again in a moment.'),
        payment_gateway_error: __('The payment could not be started. No money was taken: try again in a moment.'),
        sop_import_scanned: __('This document is a scan: its text cannot be brought in faithfully. Import the original file (exported PDF or Word).'),
        sop_import_protected: __('This PDF is protected by a password. Remove the protection, then import it again.'),
        sop_import_too_large: __('This file is over 25 MB. Make it lighter, or import it in several parts.'),
        sop_import_too_long: __('This document is too long for a single SOP. Import it in several parts.'),
        sop_import_format: __('This format is not supported. Save the document as Word (.docx) or PDF, then import it.'),
        sop_import_unreadable: __('This file could not be read: it is empty or damaged.'),
        unexpected_error: __('Something went wrong on our side. Try again in a moment.'),
        contact_reply_failed: 'L’e-mail de réponse n’a pas pu être envoyé. Vérifiez Paramètres → E-mail / SMTP et votre domaine vérifié sur Resend.',
        cms_ai_unavailable: 'L’assistant IA est momentanément indisponible. Vérifiez vos clés dans Paramètres → Claude / OpenRouter.',
        cms_upload_failed: 'L’image n’a pas pu être enregistrée sur le serveur.',
    };

    if (codes[error.code]) {
        return codes[error.code];
    }

    if (error.status === 401) {
        return __('Your session has ended. Sign in again.');
    }
    if (error.status === 402) {
        return error.message || __('The credit of the company is used up.');
    }
    if (error.status === 403) {
        return error.message === 'The request could not be verified.'
            ? __('Your session has changed. Reload the page and try again.')
            : __('You do not have the right to do this.');
    }
    if (error.status === 404) {
        return __('This item no longer exists.');
    }
    // The emergency stop: the server says who holds it.
    if (error.code === 'agent_stopped') {
        return error.message;
    }
    if (error.status === 429) {
        const minutes = Math.ceil(Number(error.retryAfter || 60) / 60);
        return __('Too many attempts. Try again in :minutes min.', { minutes });
    }
    if (error.status >= 500) {
        return codes.unexpected_error;
    }

    // The validator speaks English: what it says is told again per field.
    if (/only allows letters, numbers/.test(error.message || '')) {
        return 'Un nom ne contient que des lettres, des chiffres, des espaces, des tirets et des apostrophes.';
    }
    if (error.param === 'email') {
        return __('This is not a valid e-mail address.');
    }
    if (error.param === 'password') {
        return error.message.startsWith('This password is too common')
            ? __('This password is too common: choose another one.')
            : __('Use at least 8 characters, different from your e-mail address.');
    }
    // A rule of the builder (invalid_programme, invalid_course…) says what is wrong in English: told again in French when known,
    // the rank of a question of a quiz kept aside.
    if (error.status === 422 && error.code?.startsWith('invalid_') && error.message) {
        const [, n, what] = error.message.match(/^Question (\d+): (.*)$/) ?? [];
        return n ? __('Question :n: :what', { n, what: __(what) }) : __(error.message);
    }
    return error.param ? __('Check this field: it is empty or too long.') : codes.unexpected_error;
}

/** « 34 crédits »: whole above ten. */
export function creditsText(credits) {
    const n = Number(credits || 0);
    const shown = n < 10 ? Math.round(n * 10) / 10 : Math.round(n);
    return `${shown.toLocaleString('fr-FR')} crédit${shown >= 2 ? 's' : ''}`;
}

/** Loads on mount and when the key changes. */
export function useResource(load, key = '') {
    const [state, setState] = useState({ loading: true, data: null, error: null });
    const sequence = useRef(0);
    const latest = useRef(load);
    latest.current = load;

    const reload = useCallback(async () => {
        const ticket = ++sequence.current;
        try {
            const data = await latest.current();
            if (ticket !== sequence.current) return null;
            setState({ loading: false, data, error: null });
            return data;
        } catch (error) {
            if (ticket !== sequence.current) return null;
            if (error.status === 401) {
                window.location.href = `/login?redirect=${encodeURIComponent(window.location.pathname)}`;
                return null;
            }
            setState((previous) => ({ ...previous, loading: false, error }));
            return null;
        }
    }, []);

    useEffect(() => {
        setState((previous) => ({ ...previous, loading: true, error: null }));
        reload();
    }, [key, reload]);

    return { ...state, reload };
}

/** A form submitted once, its error kept for display. */
export function useSubmit(action) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const submit = async (event) => {
        event?.preventDefault?.();
        if (busy) {
            return;
        }
        const values = event?.currentTarget instanceof HTMLFormElement
            ? Object.fromEntries(new FormData(event.currentTarget))
            : event;
        setBusy(true);
        setError(null);
        try {
            await action(values);
        } catch (failure) {
            setError(failure);
        } finally {
            setBusy(false);
        }
    };

    return { busy, error, submit, message: error ? humanError(error) : null };
}

function toSafeDate(timestamp) {
    if (timestamp === null || timestamp === undefined || timestamp === '') {
        return null;
    }
    if (typeof timestamp === 'number' && Number.isFinite(timestamp)) {
        const d = new Date(timestamp > 1e12 ? timestamp : timestamp * 1000);
        return Number.isNaN(d.getTime()) ? null : d;
    }
    if (typeof timestamp === 'string') {
        const num = Number(timestamp);
        if (Number.isFinite(num) && timestamp.trim() !== '') {
            const d = new Date(num > 1e12 ? num : num * 1000);
            return Number.isNaN(d.getTime()) ? null : d;
        }
        const d = new Date(timestamp);
        return Number.isNaN(d.getTime()) ? null : d;
    }
    return null;
}

export const dateOf = (timestamp) => {
    const d = toSafeDate(timestamp);
    return d
        ? new Intl.DateTimeFormat(document.documentElement.lang, { dateStyle: 'long' }).format(d)
        : '—';
};

/** « 18 nov. 2026, 09:30:12 », from a UTC ISO instant or a Unix timestamp in seconds. */
export const instantOf = (at) => {
    if (typeof at === 'number' && Number.isFinite(at)) {
        return dateTimeOf(at);
    }
    if (!at || typeof at !== 'string') {
        return '—';
    }
    const d = toSafeDate(at.endsWith('Z') || /[+-]\d\d:\d\d$/.test(at) ? at : `${at.slice(0, 23)}Z`);
    return d
        ? d.toLocaleString(document.documentElement.lang, { dateStyle: 'medium', timeStyle: 'medium' })
        : '—';
};

export const dateTimeOf = (timestamp) => {
    const d = toSafeDate(timestamp);
    return d
        ? new Intl.DateTimeFormat(document.documentElement.lang, { dateStyle: 'short', timeStyle: 'short' }).format(d)
        : '—';
};

export const money = (amount, code = 'XOF') => new Intl.NumberFormat(document.documentElement.lang, {
    style: 'currency',
    currency: code,
    maximumFractionDigits: 0,
}).format(amount);

export const gigabytes = (bytes) => new Intl.NumberFormat(document.documentElement.lang, {
    maximumFractionDigits: bytes && bytes < 10737418240 ? 1 : 0,
}).format((bytes || 0) / 1073741824);

export const roleLabels = () => ({
    owner: __('Owner'),
    admin: __('Administrator'),
    creator: __('Creator'),
    learner: __('Learner'),
});

export const canManage = (role) => role === 'owner' || role === 'admin';
export const canSeeTeams = (role) => canManage(role) || role === 'creator';
/** Who follows learning: who builds the courses, or a member marked lead of a team (lot 6, palier 7, PR 4). */
export const canFollow = (role, leads) => canSeeTeams(role) || (leads?.length ?? 0) > 0;

/** Turns a raw memory filename (`savoir-faire/compte-rendu.md`) into a calm, scannable human label. */
export function humanMemoryTitle(name) {
    if (!name || typeof name !== 'string') return 'Note';
    const stem = name.split('/').pop().replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').trim();
    if (!stem) return name;
    return stem.charAt(0).toUpperCase() + stem.slice(1);
}

/** A narrow window, where the canvas would cover the whole thread. */
export const onPhone = () => window.matchMedia('(max-width: 767px)').matches;

/** The cursor back in the message field of the page, if it has one. On a phone it would open the keyboard: only a person does. */
export const focusComposer = () => window.requestAnimationFrame(() => {
    if (!onPhone()) {
        document.querySelector('textarea[data-composer]:not(:disabled)')?.focus({ preventScroll: true });
    }
});

/** Something closed: the cursor returns where it was, else to the message field. */
export const giveFocusBack = (before) => {
    if (before && before !== document.body && before.isConnected && before.getClientRects().length > 0) {
        before.focus({ preventScroll: true });
    } else {
        focusComposer();
    }
};

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);
const MAC_KEYS = { Ctrl: '⌘', Maj: '⇧', Alt: '⌥' };
/** The keys of a shortcut, as this computer names them. */
export const keysOf = (...keys) => (isMac ? keys.map((key) => MAC_KEYS[key] || key) : keys);

/** What is being written in a thread, kept on this device until it is sent. */
const DRAFT_KEY = (id) => `chat-draft:${id}`;
export const readDraft = (id) => {
    try {
        return localStorage.getItem(DRAFT_KEY(id)) || '';
    } catch {
        return '';
    }
};
export const saveDraft = (id, value) => {
    try {
        if (value) {
            localStorage.setItem(DRAFT_KEY(id), value);
        } else {
            localStorage.removeItem(DRAFT_KEY(id));
        }
    } catch {
        // Storage unavailable.
    }
};

/** The request of someone without a plan yet, kept on this device until the plan is paid, then sent (one per thread). */
const PLAN_REQUEST = 'chat-plan:';
export function readPlanRequest(id) {
    try {
        return JSON.parse(localStorage.getItem(PLAN_REQUEST + id)) || null;
    } catch {
        return null;
    }
}
export function savePlanRequest(id, request) {
    try {
        if (request) {
            localStorage.setItem(PLAN_REQUEST + id, JSON.stringify(request));
        } else {
            localStorage.removeItem(PLAN_REQUEST + id);
        }
    } catch { /* Storage unavailable: the request stays in the page. */ }
}
/** The thread where a request waits for the plan of this company. */
export function threadWaitingForPlan(workspaceId) {
    try {
        return Object.keys(localStorage)
            .filter((key) => key.startsWith(PLAN_REQUEST))
            .map((key) => key.slice(PLAN_REQUEST.length))
            .find((id) => readPlanRequest(id)?.workspace === workspaceId) || null;
    } catch {
        return null;
    }
}
