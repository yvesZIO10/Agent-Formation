/**
 * Lot 12, PR 12.2: Cloud Capture Web engine (`explore` / `rehearse` / `record`)
 * for `demo-browser`.
 *
 * - Runs inside an isolated Playwright Chromium context with optional decrypted `storageState`.
 * - Enforces strict SSRF validation on every navigation hop (`validateNavigationUrl`).
 * - Detects expired sessions / auth walls cleanly (`auth_required: true`) so PHP triggers C18.
 * - Injects a pixel-aligned synthetic cursor overlay (`1280x720`) captured natively by CDP screencast.
 * - Emits a canonical `guide` payload (`hotspot_rect`, robust DOM selector, redacted `expected_input`,
 *   before-action screenshot) ready for Lot 13 DemoBox Mirror N1.
 * - In `record` mode, encodes CFR 25fps H.264 MP4 via FFmpeg and optionally PUTs directly to
 *   presigned S3/R2 URLs without ever logging cookies, tokens, or secrets.
 */

import { spawn } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { applyLocalPiiBlur, buildContinuousPiiBlurScript, redactGuideSteps } from './pii-blur.mjs';

export const ALLOWED_CAPTURE_MODES = new Set(['explore', 'rehearse', 'record']);
const ALLOWED_STEP_ACTIONS = new Set([
    'click',
    'fill',
    'type',
    'hover',
    'scroll',
    'press_key',
    'wait',
    'navigate',
    'select',
]);

const SENSITIVE_FIELD_RE = /(password|passwd|mot\s*de\s*passe|secret(?!a)|token|jeton|api[_-]?key|cl[eé]\s*api|otp|2fa|code\s*pin|pin\s*code)/i;
const SENSITIVE_AUTOCOMPLETE_RE = /(current-password|new-password|one-time-code)/i;
const LOGIN_PATH_RE = /\/(login|log-in|signin|sign-in|auth|oauth|sso|connexion|se-connecter|identif)(\/|$|\?)/i;
const LOGIN_TITLE_RE = /(sign\s*in|log\s*in|connexion|se\s*connecter|authentification|s'identifier)/i;
const SSO_HOST_RE = /(^(login|auth|sso|accounts|account|id|signin|oauth|identity)\.|auth0\.com$|okta\.com$|oktapreview\.com$|microsoftonline\.com$|accounts\.google\.com$|appleid\.apple\.com$|onelogin\.com$|pingidentity\.com$)/i;

/**
 * Detects whether a resolved DOM input node is sensitive (`type="password"`,
 * `autocomplete="current-password"|"new-password"|"one-time-code"`, or sensitive attributes)
 * regardless of selector or label.
 */
export function isSensitiveDomInput({
    type = '',
    autocomplete = '',
    name = '',
    id = '',
    ariaLabel = '',
    placeholder = '',
} = {}) {
    if (String(type).toLowerCase().trim() === 'password') {
        return true;
    }
    if (SENSITIVE_AUTOCOMPLETE_RE.test(String(autocomplete))) {
        return true;
    }
    const hay = `${name} ${id} ${ariaLabel} ${placeholder}`;
    return SENSITIVE_FIELD_RE.test(hay);
}

const PERSON_RE = /mail|phone|\bt[eé]l|nom\b|name\b|adresse|address/i;
const SEARCH_RE = /search|recherch|cherch|query|keyword|mots?.?cl|^[qs]$/i;

/** In the page: what a field is for; of a button, the text fields of the form it sends. */
export function aboutFields(el) {
    const form = el.form || el.closest('form');
    const texts = form ? [...form.querySelectorAll('textarea, input:not([type=hidden], [type=submit], [type=button], [type=image], [type=reset], [type=checkbox], [type=radio], [type=file]), [contenteditable=""], [contenteditable=true], [role=textbox]')] : [];
    // Without an address nor a method, a script sends the form: a message box looks just like a search then.
    const method = (form?.getAttribute('method') || '').toLowerCase();
    const reads = method === 'get' || (method === '' && /^(?!#|javascript:)\S/i.test(form?.getAttribute('action') || ''));
    return (el.matches('button, input[type=submit], input[type=image]') ? texts : [el]).map((field) => {
        const attr = (name) => field.getAttribute(name) || '';
        return {
            type: attr('type'), autocomplete: attr('autocomplete'), name: attr('name'), id: field.id, ariaLabel: attr('aria-label'), placeholder: attr('placeholder'),
            label: (attr('aria-label') || [...(field.labels || [])].map((l) => l.innerText).join(' ') || attr('placeholder') || attr('name')).replace(/\s+/g, ' ').replace(/[\s:*]+$/, '').trim(),
            search: attr('type') === 'search' || ['searchbox', 'combobox'].includes(attr('role')) || attr('aria-autocomplete') !== '' || field.hasAttribute('list') || Boolean(field.closest('[role=search], search')),
            alone: reads && texts.length === 1,
        };
    });
}

/** A search looks for something; any other text says it. */
export function isSearch(about) {
    const said = [about.name, about.id, about.ariaLabel, about.placeholder, about.label];
    return !['email', 'tel'].includes(about.type) && (about.search || ((about.alone || said.some((s) => SEARCH_RE.test(s))) && !said.some((s) => PERSON_RE.test(s))));
}

/** In the page: the button around the drawing or the word that was hit; the box of a label. */
function controlOf(hit) {
    const near = hit.closest('a[href], button, summary, select, input, textarea, label, [onclick], [contenteditable=""], [contenteditable=true], ' + ['button', 'link', 'tab', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'option', 'checkbox', 'switch', 'radio', 'combobox', 'treeitem', 'textbox', 'searchbox'].map((role) => `[role=${role}]`).join()) ?? hit;
    return near.control ?? near;
}

/** In the page: what this control says, and what it does. The extension asks the same (copilot-extension/src/chrome-agent.js). */
function aimedAt(on) {
    const clean = (text) => String(text ?? '').replace(/\s+/g, ' ').trim().slice(0, 200);
    const form = on.form ?? on.closest('form');
    const link = on.matches('a[href]') && /^https?:/i.test(on.href) && !on.matches('[role=button], [onclick], [data-method], [data-confirm], [data-turbo-method], [data-turbo-confirm]');
    let banner = on;
    while (banner && !(banner !== document.body && /cookie|consent|onetrust|didomi|axeptio|tarteaucitron|\bcmp\b|gdpr|rgpd/i.test(`${banner.id} ${banner.getAttribute('class') || ''}`) && !banner.querySelector('main, [role=main], nav'))) banner = banner.parentElement;
    return {
        on: on === document.body || on === document.documentElement ? 'page'
            : on.isContentEditable || on.matches('textarea, [role=textbox], [role=searchbox], input:not([type=submit], [type=button], [type=image], [type=reset], [type=checkbox], [type=radio], [type=file], [type=range], [type=color])') ? 'text'
                : on.matches('select') || (form && on.matches('input[type=checkbox], input[type=radio], [role=checkbox], [role=radio], [role=option]')) ? 'box'
                    : link ? 'link' : 'button',
        // The page of another inside this one, a drawing: nothing to read there.
        says: on.matches('iframe, frame, object, embed, canvas') ? [] : [...new Set([
            on.tagName === 'INPUT' ? on.value || on.alt || (on.type === 'submit' || on.type === 'image' ? 'Envoyer' : '') : on.innerText,
            on.getAttribute('aria-label'), on.getAttribute('title'),
            ...(on.getAttribute('aria-labelledby') || '').split(/\s+/).map((id) => (id ? document.getElementById(id)?.textContent : '')),
            ...[...on.querySelectorAll('img[alt], [aria-label], [title]')].slice(0, 3).map((one) => one.getAttribute('alt') || one.getAttribute('aria-label') || one.getAttribute('title')),
            on.querySelector('svg title')?.textContent,
        ].map(clean).filter(Boolean))],
        href: link ? on.href : '',
        submits: Boolean(form) && on.matches('button, input') && ['submit', 'image'].includes(on.type),
        opens: on.matches('[aria-haspopup]:not([aria-haspopup=false]), summary'),
        cookies: Boolean(banner),
    };
}

/**
 * Whether a gesture does something for real. The rule is EngagingGesture.php, for the Chrome of a creator, and so are the
 * words; there a doubt asks for a click, here nobody is there to give it.
 *
 * ponytail: an application that saves as one types is not held, nor an icon without a name while nothing was written.
 */
export function engages({ on, says = [], href = '', submits, searches, opens, cookies }, { key = null, wrote = false, words = {} } = {}) {
    if (key !== null && !['Enter', 'Space', ' ', 'Backspace', 'Delete'].includes(key)) return false;
    if (on === 'text') return key === 'Enter' && !searches;
    if (on === 'page') return key !== null && key !== 'Space' && key !== ' ';
    if (['Backspace', 'Delete'].includes(key)) return true;
    if (cookies) return false;
    if (submits && !searches) return true;
    if (on === 'box') return false;
    if (href === '' && !says.some((name) => /[\p{L}\p{N}×✕✖⨯‹›«»<>←→↑↓+−…⋮⋯☰≡]/u.test(name))) return wrote;
    const fits = (rule, text) => new RegExp(rule ?? '', 'iu').test(text);
    if (href !== '') {
        const { pathname, searchParams } = new URL(href);
        // The name of an article (« comment-supprimer-son-compte ») gives no order, nor what is looked for.
        const parts = [
            ...pathname.split('/').filter((part) => part.split(/[-_.]+/).length <= 3).map((part) => new URLSearchParams(`p=${part.replaceAll('+', '%2B')}`).get('p')),
            ...[...searchParams].filter(([name]) => !SEARCH_RE.test(name)).flat(),
        ];
        if (parts.some((part) => part && fits(words.address, part.replace(/(\p{Ll})(?=\p{Lu})/gu, '$1 ')))) return true;
    }
    return !opens && says.some((name) => fits(on === 'link' ? words.link : words.button, name.replace(new RegExp(words.own ?? '(?!)', 'giu'), ' ')));
}

/** What a step of a rehearsal would do for real, as the page names it; null when it is free. */
async function realEffect(page, step, target, rule) {
    if (step.irreversible) return step.label;
    // The right button opens a menu.
    if (!['click', 'press_key'].includes(step.action) || step.button === 'right') return null;
    const { cx, cy } = target.hotspotRect ?? {};
    const hit = step.action === 'click' && target.locator
        ? await target.locator.elementHandle({ timeout: 4000 })
        : await page.evaluateHandle((at) => {
            let el = at ? document.elementFromPoint(at[0], at[1]) : document.activeElement;
            for (let inner = el; (inner = at ? el?.shadowRoot?.elementFromPoint(at[0], at[1]) : el?.shadowRoot?.activeElement) && inner !== el;) el = inner;
            return el ?? document.body;
        }, step.action === 'click' ? [cx, cy] : null);
    const control = await hit.evaluateHandle(controlOf);
    const aimed = await control.evaluate(aimedAt);
    const fields = aimed.on === 'text' || aimed.submits ? await control.evaluate(aboutFields) : [];
    aimed.searches = fields.length > 0 && fields.every(isSearch);
    return engages(aimed, { ...rule, key: step.action === 'press_key' ? step.key : null }) ? aimed.says[0] ?? '' : null;
}

const ACTION_ALIASES = {
    left_click: 'click',
    double_click: 'click',
    triple_click: 'click',
    right_click: 'click',
    key: 'press_key',
};

const KEY_ALIASES = {
    return: 'Enter',
    enter: 'Enter',
    'entrée': 'Enter',
    entree: 'Enter',
    backspace: 'Backspace',
    esc: 'Escape',
    escape: 'Escape',
    echap: 'Escape',
    'échap': 'Escape',
    tab: 'Tab',
    space: 'Space',
    espace: 'Space',
    delete: 'Delete',
    suppr: 'Delete',
};

function looksLikeCssSelector(raw) {
    const s = String(raw || '').trim();
    if (!s || s.length > 300) return false;
    if (/^[#.\[]/.test(s)) return true;
    if (/^[a-z][a-z0-9-]*(\[[^\]]+\]|#[A-Za-z0-9_-]+|\.[A-Za-z0-9_-]+)+$/i.test(s)) return true;
    return false;
}

function normalizeKeyName(raw) {
    const trimmed = String(raw || '').trim().slice(0, 32);
    if (!trimmed) return '';
    return KEY_ALIASES[trimmed.toLowerCase()] || trimmed;
}

/**
 * Normalizes and bounds a list of capture steps. Never keeps raw passwords in `expected_input`.
 * Accepts both canonical cloud capture steps (`selector`/`text`/`value`/`key`) and
 * French TrainingRequest scenario steps (`left_click`/`key`, `cible`, `valeur`).
 *
 * @param {unknown} rawSteps
 * @returns {Array<Record<string, any>>}
 */
export function normalizeCaptureSteps(rawSteps) {
    if (!Array.isArray(rawSteps)) {
        return [];
    }
    const out = [];
    for (const [index, raw] of rawSteps.slice(0, 40).entries()) {
        if (!raw || typeof raw !== 'object') {
            continue;
        }
        const rawAction = String(raw.action || raw.type || '').toLowerCase().trim();
        const action = ACTION_ALIASES[rawAction] || rawAction;
        if (!ALLOWED_STEP_ACTIONS.has(action)) {
            continue;
        }
        const cible = typeof raw.cible === 'string' ? raw.cible.trim().slice(0, 400) : '';
        const rawSelecteur = typeof raw.selecteur === 'string' ? raw.selecteur.trim().slice(0, 400) : '';
        let selector = typeof raw.selector === 'string' && raw.selector.trim()
            ? raw.selector.trim().slice(0, 400)
            : rawSelecteur;
        let text = typeof raw.text === 'string' ? raw.text.trim().slice(0, 160) : '';
        if (!selector && !text && cible) {
            if (looksLikeCssSelector(cible)) {
                selector = cible;
            } else {
                text = cible.slice(0, 160);
            }
        }
        const label = typeof raw.label === 'string' && raw.label.trim()
            ? raw.label.trim().slice(0, 180)
            : (cible ? cible.slice(0, 180) : (text || selector || action));
        const isSecret = raw.secret === true
            || SENSITIVE_FIELD_RE.test(selector)
            || SENSITIVE_FIELD_RE.test(label);
        const rawVal = raw.value !== undefined && raw.value !== null
            ? raw.value
            : (raw.valeur !== undefined && raw.valeur !== null ? raw.valeur : '');
        const value = rawVal !== '' ? String(rawVal).slice(0, 500) : '';
        const rawKey = typeof raw.key === 'string' && raw.key.trim()
            ? raw.key
            : (action === 'press_key' ? value : '');
        const key = normalizeKeyName(rawKey);
        const clickCount = rawAction === 'double_click' ? 2 : (rawAction === 'triple_click' ? 3 : 1);
        const button = rawAction === 'right_click' ? 'right' : 'left';

        out.push({
            number: index + 1,
            irreversible: raw.irreversible === true,
            action,
            selector,
            text,
            label,
            value,
            secret: isSecret,
            key,
            clickCount,
            button,
            url: typeof raw.url === 'string' ? raw.url.trim().slice(0, 2048) : '',
            x: typeof raw.x === 'number' && Number.isFinite(raw.x) ? Math.round(raw.x) : null,
            y: typeof raw.y === 'number' && Number.isFinite(raw.y) ? Math.round(raw.y) : null,
            dy: typeof raw.dy === 'number' && Number.isFinite(raw.dy)
                ? Math.max(-2400, Math.min(2400, Math.round(raw.dy)))
                : (typeof raw.delta_y === 'number' && Number.isFinite(raw.delta_y)
                    ? Math.max(-2400, Math.min(2400, Math.round(raw.delta_y)))
                    : 420),
            ms: typeof raw.ms === 'number' && Number.isFinite(raw.ms)
                ? Math.max(100, Math.min(6000, Math.round(raw.ms)))
                : 600,
        });
    }
    return out;
}

/**
 * Pure auth-wall / expired session heuristic.
 * Returns `{ auth_required: true, reason }` when an authenticated run lands on a login screen.
 */
export function detectAuthWall({
    url = '',
    title = '',
    hasPasswordInput = false,
    hasLoginForm = false,
    initialUrl = '',
} = {}) {
    const currentStr = String(url || '');
    const initialStr = String(initialUrl || '');
    let currentPath = '';
    let initialPath = '';
    try {
        currentPath = new URL(currentStr).pathname;
    } catch {
        currentPath = currentStr;
    }
    try {
        initialPath = initialStr ? new URL(initialStr).pathname : '';
    } catch {
        initialPath = initialStr;
    }

    const initialWasLogin = LOGIN_PATH_RE.test(initialPath);
    const landedOnLoginPath = LOGIN_PATH_RE.test(currentPath);
    const titleLooksLogin = LOGIN_TITLE_RE.test(String(title || ''));

    if (hasPasswordInput && !initialWasLogin && (landedOnLoginPath || hasLoginForm || titleLooksLogin)) {
        return {
            auth_required: true,
            reason: 'La session web a expiré ou redirige vers un écran de connexion.',
        };
    }
    if (!initialWasLogin && landedOnLoginPath && (hasLoginForm || titleLooksLogin)) {
        return {
            auth_required: true,
            reason: 'Redirection détectée vers une page d’authentification.',
        };
    }

    return { auth_required: false, reason: '' };
}

/**
 * Detects whether an out-of-domain navigation during an authenticated run is an SSO / login redirect.
 */
export function isSsoAuthRedirect({ targetUrl = '', allowedDomains = [], isRedirect = false } = {}) {
    let parsed;
    try {
        parsed = new URL(String(targetUrl || ''));
    } catch {
        return false;
    }
    const host = parsed.hostname.toLowerCase();
    const inAllowed = Array.isArray(allowedDomains) && allowedDomains.some((d) => {
        const clean = String(d || '').toLowerCase().trim();
        return clean !== '' && (host === clean || host.endsWith(`.${clean}`));
    });
    if (inAllowed) {
        return false;
    }
    return Boolean(isRedirect) || SSO_HOST_RE.test(host) || LOGIN_PATH_RE.test(parsed.pathname);
}

/**
 * Validates that an element-targeting step actually resolved a DOM locator or viewport hotspot.
 */
export function validateResolvedStepTarget(step, target) {
    const action = String(step?.action || '');
    const label = String(step?.label || step?.selector || action);
    if (action === 'fill' || action === 'select') {
        if (!target?.locator) {
            return {
                ok: false,
                reason: `Élément de saisie introuvable pour l’étape « ${label} ».`,
            };
        }
    } else if (action === 'type') {
        // Allow `type` without a target only when neither selector nor text was provided (types into focused field).
        const wantsTarget = Boolean(step?.selector || step?.text);
        if (wantsTarget && !target?.locator && !target?.hotspotRect) {
            return {
                ok: false,
                reason: `Élément de saisie introuvable pour l’étape « ${label} ».`,
            };
        }
    } else if (action === 'click' || action === 'hover') {
        if (!target?.locator && !target?.hotspotRect) {
            return {
                ok: false,
                reason: `Élément cible introuvable pour l’étape « ${label} ».`,
            };
        }
    }
    return { ok: true, reason: '' };
}

/**
 * Validates that an optional presigned upload URL uses http(s) only.
 */
export function validatePresignedUploadUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || !rawUrl.trim()) {
        return '';
    }
    let parsed;
    try {
        parsed = new URL(rawUrl.trim());
    } catch {
        throw Object.assign(new Error('URL d’upload signée invalide.'), { status: 422 });
    }
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
        throw Object.assign(new Error('Protocole d’upload non autorisé.'), { status: 422 });
    }
    return parsed.href;
}

/**
 * Builds a canonical `guide.json` step ready for Lot 13 DemoBox Mirror N1.
 * Strictly clamps `hotspot_rect` inside `[0..viewport.width] × [0..viewport.height]`
 * and emits normalized `[0..1]` ratios (`norm_rect`) for HiDPI / aspect-ratio independence.
 */
export function buildGuideStep({
    stepIndex,
    action,
    selector = '',
    label = '',
    hotspotRect = null,
    viewport = { width: 1280, height: 720 },
    expectedInput = null,
    secret = false,
    url = '',
    timestampMs = 0,
    beforeScreenshotBase64 = null,
}) {
    const vw = Math.max(1, Math.round(Number(viewport?.width) || 1280));
    const vh = Math.max(1, Math.round(Number(viewport?.height) || 720));
    const round4 = (v) => Math.round(Math.max(0, Math.min(1, v)) * 10000) / 10000;

    let safeRect = null;
    let normRect = null;
    if (hotspotRect && typeof hotspotRect === 'object') {
        const rawW = Math.max(1, Math.round(Number(hotspotRect.w) || 1));
        const rawH = Math.max(1, Math.round(Number(hotspotRect.h) || 1));
        const w = Math.min(vw, rawW);
        const h = Math.min(vh, rawH);
        const x = Math.max(0, Math.min(vw - w, Math.round(Number(hotspotRect.x) || 0)));
        const y = Math.max(0, Math.min(vh - h, Math.round(Number(hotspotRect.y) || 0)));
        const cx = Math.max(x, Math.min(x + w, Math.round(Number(hotspotRect.cx ?? (x + w / 2)))));
        const cy = Math.max(y, Math.min(y + h, Math.round(Number(hotspotRect.cy ?? (y + h / 2)))));
        safeRect = { x, y, w, h, cx, cy };
        normRect = {
            x: round4(x / vw),
            y: round4(y / vh),
            w: round4(w / vw),
            h: round4(h / vh),
            cx: round4(cx / vw),
            cy: round4(cy / vh),
        };
    }

    const safeExpectedInput = secret
        ? null
        : (typeof expectedInput === 'string' && expectedInput !== '' ? expectedInput.slice(0, 500) : null);

    const entry = {
        step_index: Math.max(0, Number(stepIndex) || 0),
        action: String(action || ''),
        selector: String(selector || ''),
        label: String(label || ''),
        hotspot_rect: safeRect,
        norm_rect: normRect,
        expected_input: safeExpectedInput,
        url: String(url || ''),
        timestamp_ms: Math.max(0, Math.round(Number(timestampMs) || 0)),
    };
    if (typeof beforeScreenshotBase64 === 'string' && beforeScreenshotBase64.length > 0) {
        entry.before_screenshot_base64 = beforeScreenshotBase64;
    }
    return entry;
}

/**
 * Returns a DOM script that draws a crisp synthetic cursor + click ripple aligned on the viewport.
 */
export function buildSyntheticCursorScript() {
    return `(() => {
        if (window.__demoboxCursor) return;
        const root = document.createElement('div');
        root.id = 'demobox-synthetic-cursor-layer';
        root.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:2147483647;overflow:hidden;';
        const cursor = document.createElement('div');
        cursor.id = 'demobox-synthetic-cursor';
        cursor.style.cssText = [
            'position:fixed;left:0;top:0;width:24px;height:24px;margin:-2.5px 0 0 -4px;pointer-events:none;',
            'transform:translate3d(640px,360px,0);transition:transform 260ms cubic-bezier(0.22,1,0.36,1);',
            'filter:drop-shadow(0 2px 4px rgba(15,23,42,0.38));opacity:0;'
        ].join('');
        cursor.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 2.5L19.5 11.2L12.1 13.1L9.2 20.5L4 2.5Z" fill="#0F172A" stroke="#FFFFFF" stroke-width="1.8" stroke-linejoin="round"/></svg>';
        const ripple = document.createElement('div');
        ripple.id = 'demobox-synthetic-ripple';
        ripple.style.cssText = [
            'position:fixed;left:0;top:0;width:36px;height:36px;margin:-18px 0 0 -18px;border-radius:9999px;',
            'border:2.5px solid #2563EB;background:rgba(37,99,235,0.18);pointer-events:none;',
            'transform:translate3d(640px,360px,0) scale(0.4);opacity:0;transition:transform 320ms ease-out, opacity 320ms ease-out;'
        ].join('');
        root.appendChild(ripple);
        root.appendChild(cursor);
        (document.body || document.documentElement).appendChild(root);

        window.__demoboxCursor = {
            move(x, y) {
                cursor.style.opacity = '1';
                cursor.style.transform = 'translate3d(' + Math.round(x) + 'px,' + Math.round(y) + 'px,0)';
            },
            click(x, y) {
                this.move(x, y);
                ripple.style.transition = 'none';
                ripple.style.opacity = '0.95';
                ripple.style.transform = 'translate3d(' + Math.round(x) + 'px,' + Math.round(y) + 'px,0) scale(0.45)';
                void ripple.offsetWidth;
                ripple.style.transition = 'transform 320ms ease-out, opacity 320ms ease-out';
                ripple.style.opacity = '0';
                ripple.style.transform = 'translate3d(' + Math.round(x) + 'px,' + Math.round(y) + 'px,0) scale(1.45)';
            }
        };
    })();`;
}

/**
 * Inspects the current page DOM to see if an auth wall / login form is displayed.
 */
async function inspectPageAuthWall(page, initialUrl) {
    const info = await page.evaluate(() => {
        const isVisible = (el) => {
            if (!el) return false;
            const style = window.getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden' || Number(style.opacity) === 0) {
                return false;
            }
            const rect = el.getBoundingClientRect();
            return rect.width > 4 && rect.height > 4;
        };
        const pwInputs = Array.from(document.querySelectorAll('input[type="password"]'));
        const hasPasswordInput = pwInputs.some(isVisible);
        const forms = Array.from(document.querySelectorAll('form'));
        const hasLoginForm = forms.some((f) => {
            const txt = (f.innerText || '').toLowerCase();
            const act = (f.getAttribute('action') || '').toLowerCase();
            return /(sign\s*in|log\s*in|connexion|se\s*connecter|password|mot\s*de\s*passe)/.test(txt)
                || /(login|signin|auth|connexion)/.test(act);
        });
        return {
            url: window.location.href,
            title: document.title || '',
            hasPasswordInput,
            hasLoginForm,
        };
    }).catch(() => ({
        url: page.url(),
        title: '',
        hasPasswordInput: false,
        hasLoginForm: false,
    }));

    return detectAuthWall({ ...info, initialUrl });
}

/**
 * Extracts visible interactive elements with robust selectors and `hotspot_rect` for `explore` mode.
 * Prioritizes primary workspace inputs/composers (`[contenteditable="true"]`, `[role="textbox"]`,
 * `textarea`, `input`) and controls outside navigation sidebars so the main task area is always discovered.
 */
async function discoverInteractiveElements(page, limit = 60) {
    return page.evaluate((maxItems) => {
        const cssEscape = (s) => (window.CSS && typeof window.CSS.escape === 'function'
            ? window.CSS.escape(s)
            : String(s).replace(/([^\w-])/g, '\\$1'));

        const buildSelector = (el) => {
            const testId = el.getAttribute('data-testid');
            if (testId) return `[data-testid="${cssEscape(testId)}"]`;
            if (el.id) return `#${cssEscape(el.id)}`;
            const aria = el.getAttribute('aria-label');
            if (aria && aria.trim()) {
                return `${el.tagName.toLowerCase()}[aria-label="${cssEscape(aria.trim().slice(0, 80))}"]`;
            }
            const name = el.getAttribute('name');
            if (name && name.trim()) {
                return `${el.tagName.toLowerCase()}[name="${cssEscape(name.trim())}"]`;
            }
            if (el.getAttribute('contenteditable') === 'true') {
                return `${el.tagName.toLowerCase()}[contenteditable="true"]`;
            }
            const role = el.getAttribute('role');
            if (role) return `${el.tagName.toLowerCase()}[role="${cssEscape(role)}"]`;
            return el.tagName.toLowerCase();
        };

        const candidates = Array.from(document.querySelectorAll(
            'input:not([type="hidden"]), textarea, [contenteditable="true"], [role="textbox"], select, button, [role="button"], [role="tab"], [role="menuitem"], a[href], [data-testid]',
        ));

        const seen = new Set();
        const scored = [];
        for (const el of candidates) {
            if (seen.has(el)) continue;
            seen.add(el);
            const style = window.getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden' || Number(style.opacity) === 0) continue;
            const r = el.getBoundingClientRect();
            if (r.width < 8 || r.height < 8 || r.bottom < 0 || r.right < 0 || r.top > window.innerHeight || r.left > window.innerWidth) {
                continue;
            }
            const tag = el.tagName.toLowerCase();
            // Skip huge container divs with data-testid (like the entire sidebar wrapper) unless editable/button.
            const isEditable = tag === 'input' || tag === 'textarea' || tag === 'select'
                || el.getAttribute('contenteditable') === 'true'
                || el.getAttribute('role') === 'textbox';
            if (tag === 'div' && !isEditable && el.getAttribute('role') !== 'button' && (r.width > 600 || r.height > 260)) {
                continue;
            }
            const inNav = Boolean(el.closest('nav, aside, [data-testid="sidebar"], [role="navigation"]'));
            const inMain = Boolean(el.closest('main, [role="main"], form'));
            const priority = (isEditable ? 0 : 10) + (inMain ? 0 : 20) + (inNav ? 40 : 0);

            const type = (el.getAttribute('type') || (isEditable ? 'textbox' : '')).toLowerCase();
            const label = (
                el.getAttribute('aria-label')
                || el.getAttribute('placeholder')
                || el.getAttribute('data-placeholder')
                || el.getAttribute('aria-placeholder')
                || (el.innerText || '').trim().replace(/\s+/g, ' ')
                || el.getAttribute('title')
                || el.getAttribute('name')
                || tag
            ).slice(0, 120);

            scored.push({
                priority,
                item: {
                    tag,
                    type,
                    selector: buildSelector(el),
                    label,
                    hotspot_rect: {
                        x: Math.round(r.left),
                        y: Math.round(r.top),
                        w: Math.round(r.width),
                        h: Math.round(r.height),
                        cx: Math.round(r.left + r.width / 2),
                        cy: Math.round(r.top + r.height / 2),
                    },
                },
            });
        }

        scored.sort((a, b) => a.priority - b.priority);
        return scored.slice(0, maxItems).map((s) => s.item);
    }, limit).catch(() => []);
}

/**
 * Resolves a step target locator and returns `{ locator, selector, hotspotRect, label }`.
 */
async function resolveStepTarget(page, step) {
    const candidates = [];
    if (step.selector) {
        candidates.push(page.locator(step.selector).first());
    }
    if (step.text) {
        if (step.action === 'fill' || step.action === 'type') {
            candidates.push(page.getByRole('textbox', { name: step.text }).first());
            candidates.push(page.getByPlaceholder(step.text, { exact: false }).first());
            candidates.push(page.getByLabel(step.text, { exact: false }).first());
            candidates.push(page.locator('[contenteditable="true"], [role="textbox"], textarea, input[type="text"], input:not([type])').first());
        } else {
            candidates.push(page.getByRole('button', { name: step.text }).first());
            candidates.push(page.getByLabel(step.text, { exact: false }).first());
            candidates.push(page.getByRole('link', { name: step.text }).first());
            candidates.push(page.getByPlaceholder(step.text, { exact: false }).first());
        }
        candidates.push(page.getByText(step.text, { exact: false }).first());
    }

    for (const locator of candidates) {
        const timeout = candidates.length > 1 ? 1500 : 4500;
        await locator.scrollIntoViewIfNeeded({ timeout: Math.min(timeout, 2500) }).catch(() => {});
        const box = await locator.boundingBox({ timeout }).catch(() => null);
        if (box) {
            const resolvedSelector = step.selector || await locator.evaluate((el) => {
                const esc = (s) => (window.CSS && CSS.escape ? CSS.escape(s) : String(s).replace(/([^\w-])/g, '\\$1'));
                if (el.getAttribute('data-testid')) return `[data-testid="${esc(el.getAttribute('data-testid'))}"]`;
                if (el.id) return `#${esc(el.id)}`;
                if (el.getAttribute('aria-label')) return `${el.tagName.toLowerCase()}[aria-label="${esc(el.getAttribute('aria-label'))}"]`;
                if (el.getAttribute('contenteditable') === 'true') return `${el.tagName.toLowerCase()}[contenteditable="true"]`;
                return el.tagName.toLowerCase();
            }).catch(() => step.selector || '');

            const domMeta = await locator.evaluate((el) => ({
                type: el.getAttribute('type') || '',
                autocomplete: el.getAttribute('autocomplete') || '',
                name: el.getAttribute('name') || '',
                id: el.id || '',
                ariaLabel: el.getAttribute('aria-label') || '',
                placeholder: el.getAttribute('placeholder') || '',
            })).catch(() => ({}));

            return {
                locator,
                selector: resolvedSelector,
                isSensitive: isSensitiveDomInput(domMeta),
                hotspotRect: {
                    x: Math.round(box.x),
                    y: Math.round(box.y),
                    w: Math.round(box.width),
                    h: Math.round(box.height),
                    cx: Math.round(box.x + box.width / 2),
                    cy: Math.round(box.y + box.height / 2),
                },
            };
        }
    }

    if (step.x !== null && step.y !== null) {
        return {
            locator: null,
            selector: step.selector || '',
            hotspotRect: {
                x: Math.max(0, step.x - 16),
                y: Math.max(0, step.y - 16),
                w: 32,
                h: 32,
                cx: step.x,
                cy: step.y,
            },
        };
    }

    return { locator: null, selector: step.selector || '', hotspotRect: null };
}

async function uploadBufferToPresignedUrl(uploadUrl, buffer, contentType) {
    const resp = await fetch(uploadUrl, {
        method: 'PUT',
        headers: {
            'Content-Type': contentType,
            'Content-Length': String(buffer.length),
        },
        body: buffer,
    });
    if (!resp.ok) {
        throw Object.assign(
            new Error(`Échec de l’upload média signé (HTTP ${resp.status}).`),
            { status: 502 },
        );
    }
}

const POINTER_STEP_MS = 33;
const POINTER_TRAVEL_MS = 600;
const CLICK_HOLD_MS = 80;

/**
 * Builds an OpenScreen v2 `.cursor.json` sidecar from normalized pointer events
 * (`{ atMs, x, y, click, cursorType }`), mirroring OpenScreen's `pointerSamples()`
 * (`electron/mcp/media-tools.ts`) so `openscreen-compositor` renders the exact
 * spring-smoothed cursor, click bounce, and click-driven auto-zooms.
 *
 * @param {Array<{ atMs: number, x: number, y: number, click?: boolean, cursorType?: string | null }>} events
 * @param {number} durationMs
 */
export function buildOpenScreenCursorTrack(events, durationMs) {
    const totalMs = Math.max(0, Math.round(Number(durationMs) || 0));
    const sorted = (Array.isArray(events) ? events : [])
        .filter((e) => e && Number.isFinite(e.atMs) && Number.isFinite(e.x) && Number.isFinite(e.y))
        .map((e) => ({
            atMs: Math.max(0, Math.min(totalMs || e.atMs, e.atMs)),
            x: Math.max(0, Math.min(1, e.x)),
            y: Math.max(0, Math.min(1, e.y)),
            click: Boolean(e.click),
            cursorType: typeof e.cursorType === 'string' && e.cursorType ? e.cursorType : 'arrow',
        }))
        .sort((a, b) => a.atMs - b.atMs);

    if (sorted.length === 0 || totalMs <= 0) {
        return { version: 2, provider: 'native', samples: [], assets: [] };
    }

    const sample = (timeMs, cx, cy, interactionType = 'move', cursorType = 'arrow') => ({
        timeMs: Math.round(timeMs),
        cx: Number(cx.toFixed(5)),
        cy: Number(cy.toFixed(5)),
        visible: true,
        assetId: null,
        cursorType,
        interactionType,
    });

    const samples = [];
    // Start resting gently near center-top or first target so the cursor glides naturally into view.
    let from = { t: 0, x: sorted[0].x, y: sorted[0].y, cursorType: 'arrow' };
    for (const ev of sorted) {
        const t = Math.min(Math.max(ev.atMs, from.t), totalMs);
        const glideStart = Math.max(from.t, t - POINTER_TRAVEL_MS);
        for (let s = from.t; s < glideStart; s += POINTER_STEP_MS) {
            samples.push(sample(s, from.x, from.y, 'move', from.cursorType));
        }
        const travel = Math.max(1, t - glideStart);
        for (let s = glideStart; s < t; s += POINTER_STEP_MS) {
            const k = (s - glideStart) / travel;
            const eased = k < 0.5 ? 2 * k * k : 1 - ((-2 * k + 2) ** 2) / 2;
            const x = from.x + (ev.x - from.x) * eased;
            const y = from.y + (ev.y - from.y) * eased;
            const ct = k > 0.75 ? ev.cursorType : 'arrow';
            samples.push(sample(s, x, y, 'move', ct));
        }
        samples.push(sample(t, ev.x, ev.y, ev.click ? 'click' : 'move', ev.cursorType));
        if (ev.click) {
            const upAt = Math.min(totalMs, t + CLICK_HOLD_MS);
            samples.push(sample(upAt, ev.x, ev.y, 'mouseup', ev.cursorType));
            from = { t: upAt, x: ev.x, y: ev.y, cursorType: ev.cursorType };
        } else {
            from = { t, x: ev.x, y: ev.y, cursorType: ev.cursorType };
        }
    }
    for (let s = from.t + POINTER_STEP_MS; s <= totalMs; s += POINTER_STEP_MS) {
        samples.push(sample(s, from.x, from.y, 'move', 'arrow'));
    }

    return {
        version: 2,
        provider: 'native',
        samples,
        assets: [],
    };
}

/**
 * Runs a Cloud Capture Web workflow in `explore`, `rehearse`, or `record` mode.
 */
export async function runCloudCapture({
    body,
    getBrowser,
    validateNavigationUrl,
    makeRequestGuard,
    watchFrames,
    egressProxy,
    pageGuardScript,
    safeKeys,
}) {
    const mode = String(body?.mode || '').toLowerCase().trim();
    if (!ALLOWED_CAPTURE_MODES.has(mode)) {
        throw Object.assign(new Error('Mode de capture invalide (explore, rehearse ou record attendu).'), { status: 422 });
    }

    const rawUrl = String(body?.url || '').trim();
    if (!rawUrl) {
        throw Object.assign(new Error('Une URL cible est requise pour lancer la capture cloud.'), { status: 422 });
    }

    let parsedInitial;
    try {
        parsedInitial = new URL(rawUrl);
    } catch {
        throw Object.assign(new Error('URL cible invalide.'), { status: 422 });
    }

    const allowedDomains = Array.from(new Set([
        parsedInitial.hostname.toLowerCase(),
        ...(Array.isArray(body.allowed_domains) ? body.allowed_domains.map((d) => String(d || '').toLowerCase().trim()) : []),
    ].filter(Boolean)));

    const safeUrl = await validateNavigationUrl(rawUrl, allowedDomains);
    const width = Math.max(480, Math.min(1920, Number(body.width || 1280))) & ~1;
    const height = Math.max(360, Math.min(1920, Number(body.height || 720))) & ~1;
    const cursorUploadUrl = validatePresignedUploadUrl(body.cursor_upload_url);
    const useOpenScreenCursor = cursorUploadUrl !== '' || body.openscreen_cursor === true;
    const fps = Math.max(15, Math.min(30, Number(body.fps || (useOpenScreenCursor ? 30 : 25))));
    const maxDurationMs = Math.max(2000, Math.min(180_000, Number(body.max_duration_ms || 90_000)));
    const steps = normalizeCaptureSteps(body.steps);
    const expectAuthenticated = body.expect_authenticated !== undefined
        ? Boolean(body.expect_authenticated)
        : Boolean(body.storage_state && typeof body.storage_state === 'object');
    const captureBeforeScreenshots = body.capture_before_screenshots !== false;
    const uploadUrl = validatePresignedUploadUrl(body.upload_url);
    const posterUploadUrl = validatePresignedUploadUrl(body.poster_upload_url);
    const includeInlineMedia = body.include_inline_media !== undefined
        ? Boolean(body.include_inline_media)
        : (uploadUrl === '');

    const tmpDir = mode === 'record' ? await fs.mkdtemp(path.join(os.tmpdir(), 'af-cloudcap-')) : null;
    const outMp4 = tmpDir ? path.join(tmpDir, 'capture.mp4') : null;
    const browser = await getBrowser();
    let context = null;
    let cdp = null;
    let ff = null;
    let ffDone = null;
    let ticker = null;

    try {
        const contextOptions = {
            viewport: { width, height },
            // A service worker's requests would escape the request guard.
            serviceWorkers: 'block',
            proxy: egressProxy,
            deviceScaleFactor: 1,
            locale: typeof body.locale === 'string' && /^[a-z]{2}(-[A-Z]{2})?$/.test(body.locale) ? body.locale : 'fr-FR',
            acceptDownloads: false,
            ignoreHTTPSErrors: false,
        };
        if (body.storage_state && typeof body.storage_state === 'object') {
            contextOptions.storageState = body.storage_state;
        }

        const autoPiiBlur = body.auto_pii_blur === true;
        context = await browser.newContext(contextOptions);
        await context.addInitScript(pageGuardScript);
        if (autoPiiBlur) {
            await context.addInitScript(buildContinuousPiiBlurScript());
        }
        if (mode === 'record' && !useOpenScreenCursor) {
            await context.addInitScript(buildSyntheticCursorScript());
        }

        // Strict SSRF + allowedDomains guard on all top-level navigations.
        // If an authenticated run redirects to an external public SSO/login host, capture it cleanly
        // so we return `auth_required: true` (needs_reauth + C18) instead of a raw network error.
        let detectedAuthRedirect = null;
        // Frames, images, scripts and fetches of the page: never the private network either.
        const allowedRequest = makeRequestGuard();
        await context.route('**/*', async (route) => {
            const req = route.request();
            if (!(await allowedRequest(req.url()))) {
                await route.abort('blockedbyclient');
                return;
            }
            if (req.isNavigationRequest() && req.frame() === context.pages()[0]?.mainFrame()) {
                const reqUrl = req.url();
                // 1. Absolute SSRF firewall (private IPs, localhost, metadata) — never bypassed.
                try {
                    await validateNavigationUrl(reqUrl, []);
                } catch {
                    await route.abort('blockedbyclient');
                    return;
                }
                // 2. Domain containment check (detects external SSO auth walls when authenticated).
                try {
                    await validateNavigationUrl(reqUrl, allowedDomains);
                } catch {
                    if (
                        expectAuthenticated
                        && isSsoAuthRedirect({
                            targetUrl: reqUrl,
                            allowedDomains,
                            isRedirect: Boolean(req.redirectedFrom()),
                        })
                    ) {
                        detectedAuthRedirect = {
                            url: reqUrl,
                            reason: 'La session web a expiré et redirige vers un portail de connexion externe.',
                        };
                    }
                    await route.abort('blockedbyclient');
                    return;
                }
            }
            await route.continue();
        });

        const page = await context.newPage();
        watchFrames(page, allowedRequest);
        let questioned = null;
        page.on('dialog', async (dialog) => {
            // « Supprimer pour de bon ? »: only the film says yes.
            const refused = mode !== 'record' && ['confirm', 'prompt'].includes(dialog.type());
            if (refused) questioned = dialog.message().slice(0, 200);
            try { await (refused ? dialog.dismiss() : dialog.accept()); } catch {}
        });

        try {
            await page.goto(safeUrl, { waitUntil: 'domcontentloaded', timeout: 20_000 });
            await page.waitForLoadState('networkidle', { timeout: 4500 }).catch(() => {});
        } catch (navErr) {
            if (detectedAuthRedirect) {
                return {
                    ok: false,
                    auth_required: true,
                    mode,
                    step_index: 0,
                    step_label: 'Authentification requise',
                    url: detectedAuthRedirect.url,
                    reason: detectedAuthRedirect.reason,
                    guide: {
                        version: 1,
                        mode,
                        viewport: { width, height },
                        url: detectedAuthRedirect.url,
                        title: '',
                        steps: [],
                    },
                };
            }
            throw navErr;
        }
        if (detectedAuthRedirect) {
            return {
                ok: false,
                auth_required: true,
                mode,
                step_index: 0,
                step_label: 'Authentification requise',
                url: detectedAuthRedirect.url,
                reason: detectedAuthRedirect.reason,
                guide: {
                    version: 1,
                    mode,
                    viewport: { width, height },
                    url: detectedAuthRedirect.url,
                    title: await page.title().catch(() => ''),
                    steps: [],
                },
            };
        }
        const landedUrl = page.url();
        if (landedUrl && landedUrl !== 'about:blank') {
            await validateNavigationUrl(landedUrl, allowedDomains);
        }

        if (expectAuthenticated) {
            const authCheck = await inspectPageAuthWall(page, safeUrl);
            if (authCheck.auth_required) {
                return {
                    ok: false,
                    auth_required: true,
                    mode,
                    step_index: 0,
                    step_label: 'Authentification requise',
                    url: landedUrl,
                    reason: authCheck.reason,
                    guide: {
                        version: 1,
                        mode,
                        viewport: { width, height },
                        url: landedUrl,
                        title: await page.title().catch(() => ''),
                        steps: [],
                    },
                };
            }
        }

        let posterBuf = null;
        let latestJpeg = null;
        let framesWritten = 0;
        const startedAt = Date.now();
        const pointerEvents = [];
        const videoTimeMs = () => (mode === 'record'
            ? Math.round((framesWritten / fps) * 1000)
            : Math.max(0, Date.now() - startedAt));

        if (autoPiiBlur) {
            await applyLocalPiiBlur(page);
        }

        if (mode === 'record') {
            if (!useOpenScreenCursor) {
                await page.evaluate(buildSyntheticCursorScript()).catch(() => {});
            }
            posterBuf = await page.screenshot({ type: 'png' });
            latestJpeg = await page.screenshot({ type: 'jpeg', quality: 88 });

            cdp = await context.newCDPSession(page);
            cdp.on('Page.screencastFrame', async (ev) => {
                try {
                    if (ev.data) {
                        latestJpeg = Buffer.from(ev.data, 'base64');
                    }
                    await cdp.send('Page.screencastFrameAck', { sessionId: ev.sessionId }).catch(() => {});
                } catch {}
            });
            await cdp.send('Page.startScreencast', {
                format: 'jpeg',
                quality: 88,
                maxWidth: width,
                maxHeight: height,
                everyNthFrame: 1,
            });

            ff = spawn('ffmpeg', [
                '-hide_banner', '-loglevel', 'error', '-y',
                '-f', 'image2pipe', '-vcodec', 'mjpeg', '-r', String(fps), '-i', 'pipe:0',
                '-vf', `scale=${width}:${height}:force_original_aspect_ratio=decrease,pad=${width}:${height}:(ow-iw)/2:(oh-ih)/2`,
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '19',
                '-pix_fmt', 'yuv420p', '-an', '-movflags', '+faststart',
                outMp4,
            ]);
            let ffErr = '';
            ff.stderr.on('data', (d) => { ffErr += d.toString(); });
            ffDone = new Promise((resolve, reject) => {
                ff.on('close', (code) => (code === 0 ? resolve() : reject(new Error(`ffmpeg capture failed (${code}): ${ffErr}`))));
            });

            const frameIntervalMs = Math.round(1000 / fps);
            const maxFrames = Math.round((maxDurationMs / 1000) * fps);
            ticker = setInterval(() => {
                if (framesWritten >= maxFrames) return;
                if (latestJpeg && ff && !ff.stdin.destroyed) {
                    ff.stdin.write(latestJpeg);
                    framesWritten += 1;
                }
            }, frameIntervalMs);
        }

        const stopRecordingCleanly = async () => {
            if (ticker) {
                clearInterval(ticker);
                ticker = null;
            }
            if (ff && !ff.stdin.destroyed) {
                ff.stdin.end();
                await ffDone.catch(() => {});
            }
            if (cdp) {
                await cdp.send('Page.stopScreencast').catch(() => {});
            }
        };

        if (mode === 'record') {
            // Opening wide shot so the viewer (and OpenScreen auto-zoom) sees the full page cleanly before step 1.
            await page.waitForTimeout(useOpenScreenCursor ? 1200 : 600);
        }

        const guideSteps = [];
        let stoppedBefore = null;
        let wrote = false;
        for (let i = 0; i < steps.length; i += 1) {
            if (Date.now() - startedAt >= maxDurationMs) {
                break;
            }
            const step = steps[i];
            const timestampMs = videoTimeMs();
            const target = await resolveStepTarget(page, step);
            const targetCheck = validateResolvedStepTarget(step, target);
            if (!targetCheck.ok) {
                await stopRecordingCleanly();
                return {
                    ok: false,
                    auth_required: false,
                    mode,
                    failed_step_index: i,
                    failed_step_label: step.label,
                    url: page.url(),
                    reason: targetCheck.reason,
                    guide: {
                        version: 1,
                        mode,
                        viewport: { width, height },
                        url: page.url(),
                        title: await page.title().catch(() => ''),
                        steps: guideSteps,
                    },
                };
            }

            if (mode !== 'record') {
                const effect = await realEffect(page, step, target, { wrote, words: body.engaging });
                if (effect !== null) {
                    stoppedBefore = { step: step.number, label: step.label, says: effect };
                    break;
                }
                wrote ||= ['fill', 'type', 'select'].includes(step.action);
            }

            if (autoPiiBlur) {
                await applyLocalPiiBlur(page);
            }

            let beforeB64 = null;
            if (captureBeforeScreenshots) {
                const shot = await page.screenshot({ type: 'jpeg', quality: 72 }).catch(() => null);
                if (shot) {
                    beforeB64 = shot.toString('base64');
                }
            }

            if (mode === 'record' && target.hotspotRect) {
                const isClickAction = step.action === 'click' || step.action === 'fill' || step.action === 'type' || step.action === 'select';
                if (useOpenScreenCursor) {
                    // Let the cursor glide into view before clicking so OpenScreen zoom-in & bounce land cleanly.
                    await page.waitForTimeout(450);
                    pointerEvents.push({
                        atMs: videoTimeMs(),
                        x: target.hotspotRect.cx / width,
                        y: target.hotspotRect.cy / height,
                        click: isClickAction,
                        cursorType: (step.action === 'fill' || step.action === 'type') ? 'text' : 'pointer',
                    });
                } else {
                    await page.evaluate(({ cx, cy, isClick }) => {
                        if (!window.__demoboxCursor) return;
                        if (isClick) {
                            window.__demoboxCursor.click(cx, cy);
                        } else {
                            window.__demoboxCursor.move(cx, cy);
                        }
                    }, {
                        cx: target.hotspotRect.cx,
                        cy: target.hotspotRect.cy,
                        isClick: step.action === 'click',
                    }).catch(() => {});
                    await page.waitForTimeout(280);
                }
            }

            try {
                if (step.action === 'wait') {
                    await page.waitForTimeout(step.ms);
                } else if (step.action === 'scroll') {
                    await page.evaluate((dy) => window.scrollBy({ top: dy, behavior: 'smooth' }), step.dy).catch(() => {});
                    await page.waitForTimeout(450);
                } else if (step.action === 'click') {
                    const clickOpts = {
                        timeout: 5000,
                        clickCount: step.clickCount || 1,
                        button: step.button || 'left',
                    };
                    if (target.locator) {
                        await target.locator.click(clickOpts);
                    } else if (target.hotspotRect) {
                        await page.mouse.click(target.hotspotRect.cx, target.hotspotRect.cy, {
                            clickCount: clickOpts.clickCount,
                            button: clickOpts.button,
                        });
                    }
                    await page.waitForTimeout(mode === 'record' ? (useOpenScreenCursor ? 950 : 650) : 400);
                } else if (step.action === 'hover') {
                    if (target.locator) {
                        await target.locator.hover({ timeout: 4000 });
                    } else if (target.hotspotRect) {
                        await page.mouse.move(target.hotspotRect.cx, target.hotspotRect.cy, { steps: 10 });
                    }
                    await page.waitForTimeout(250);
                } else if (step.action === 'fill' || step.action === 'type') {
                    // Typed key by key, a new line is Enter, which sends.
                    const keys = mode === 'record' ? step.value : step.value.replace(/[\r\n]+/g, ' ');
                    if (target.locator) {
                        try {
                            await target.locator.fill(step.value, { timeout: 5000 });
                        } catch {
                            await target.locator.click({ timeout: 4000 });
                            await page.keyboard.type(keys, { delay: 18 });
                        }
                    } else if (step.action === 'type' && keys) {
                        await page.keyboard.type(keys, { delay: 18 });
                    }
                    await page.waitForTimeout(mode === 'record' ? (useOpenScreenCursor ? 750 : 500) : 300);
                } else if (step.action === 'select' && target.locator) {
                    await target.locator.selectOption(step.value, { timeout: 5000 });
                    await page.waitForTimeout(300);
                } else if (step.action === 'press_key' && step.key && safeKeys.has(step.key)) {
                    await page.keyboard.press(step.key);
                    await page.waitForTimeout(250);
                } else if (step.action === 'navigate' && step.url) {
                    const nextSafe = await validateNavigationUrl(step.url, allowedDomains);
                    await page.goto(nextSafe, { waitUntil: 'domcontentloaded', timeout: 15_000 });
                    await page.waitForLoadState('networkidle', { timeout: 3500 }).catch(() => {});
                    if (autoPiiBlur) {
                        await applyLocalPiiBlur(page);
                    }
                    if (mode === 'record' && !useOpenScreenCursor) {
                        await page.evaluate(buildSyntheticCursorScript()).catch(() => {});
                    }
                }
            } catch (stepErr) {
                await stopRecordingCleanly();
                if (detectedAuthRedirect) {
                    return {
                        ok: false,
                        auth_required: true,
                        mode,
                        step_index: i + 1,
                        step_label: step.label,
                        url: detectedAuthRedirect.url,
                        reason: detectedAuthRedirect.reason,
                        guide: {
                            version: 1,
                            mode,
                            viewport: { width, height },
                            url: detectedAuthRedirect.url,
                            title: await page.title().catch(() => ''),
                            steps: guideSteps,
                        },
                    };
                }
                if (stepErr && Number(stepErr.status) === 403) {
                    throw stepErr;
                }
                return {
                    ok: false,
                    auth_required: false,
                    mode,
                    failed_step_index: i,
                    failed_step_label: step.label,
                    url: page.url(),
                    reason: `Échec de l’étape « ${step.label} » : ${stepErr?.message || 'action impossible'}`,
                    guide: {
                        version: 1,
                        mode,
                        viewport: { width, height },
                        url: page.url(),
                        title: await page.title().catch(() => ''),
                        steps: guideSteps,
                    },
                };
            }

            if (detectedAuthRedirect) {
                await stopRecordingCleanly();
                return {
                    ok: false,
                    auth_required: true,
                    mode,
                    step_index: i + 1,
                    step_label: step.label,
                    url: detectedAuthRedirect.url,
                    reason: detectedAuthRedirect.reason,
                    guide: {
                        version: 1,
                        mode,
                        viewport: { width, height },
                        url: detectedAuthRedirect.url,
                        title: await page.title().catch(() => ''),
                        steps: guideSteps,
                    },
                };
            }

            if (questioned !== null) {
                stoppedBefore = { step: step.number, label: step.label, says: questioned };
                break;
            }

            const currentUrl = page.url();
            if (currentUrl && currentUrl !== 'about:blank') {
                await validateNavigationUrl(currentUrl, allowedDomains);
            }

            if (autoPiiBlur) {
                await applyLocalPiiBlur(page);
            }

            guideSteps.push(buildGuideStep({
                stepIndex: i,
                action: step.action,
                selector: target.selector,
                label: step.label,
                hotspotRect: target.hotspotRect,
                viewport: { width, height },
                expectedInput: (step.action === 'fill' || step.action === 'type' || step.action === 'select') ? step.value : null,
                secret: step.secret || Boolean(target.isSensitive),
                url: currentUrl,
                timestampMs,
                beforeScreenshotBase64: beforeB64,
            }));

            if (expectAuthenticated) {
                const midAuth = await inspectPageAuthWall(page, safeUrl);
                if (midAuth.auth_required) {
                    await stopRecordingCleanly();
                    return {
                        ok: false,
                        auth_required: true,
                        mode,
                        step_index: i + 1,
                        step_label: step.label,
                        url: currentUrl,
                        reason: midAuth.reason,
                        guide: {
                            version: 1,
                            mode,
                            viewport: { width, height },
                            url: currentUrl,
                            title: await page.title().catch(() => ''),
                            steps: guideSteps,
                        },
                    };
                }
            }
        }

        const discoveredElements = mode === 'explore' ? await discoverInteractiveElements(page, 60) : [];
        const finalUrl = page.url();
        const title = await page.title().catch(() => '');
        const guide = {
            version: 1,
            mode,
            viewport: { width, height },
            url: finalUrl,
            title,
            auto_pii_blur: autoPiiBlur,
            steps: autoPiiBlur ? redactGuideSteps(guideSteps) : guideSteps,
        };

        if (mode !== 'record') {
            return {
                ok: true,
                auth_required: false,
                mode,
                width,
                height,
                final_url: finalUrl,
                title,
                guide,
                discovered_elements: discoveredElements,
                ...(stoppedBefore ? { stopped_before: stoppedBefore } : {}),
            };
        }

        // Hold briefly after the last step so live app reactions (e.g. sent message, response, toast)
        // appear on screen before FFmpeg closes, while keeping total duration within `maxDurationMs`.
        const remainingBudgetMs = Math.max(0, maxDurationMs - (Date.now() - startedAt));
        const outroHoldMs = Math.min(2800, remainingBudgetMs);
        if (outroHoldMs >= 400) {
            await page.waitForTimeout(outroHoldMs);
        }

        // Ensure at least 1.2s of video for short step sequences
        const minFrames = Math.round(1.2 * fps);
        if (Date.now() - startedAt < 1200) {
            await page.waitForTimeout(Math.max(200, 1200 - (Date.now() - startedAt)));
        }
        if (ticker) {
            clearInterval(ticker);
            ticker = null;
        }
        while (framesWritten < minFrames && latestJpeg && ff && !ff.stdin.destroyed) {
            ff.stdin.write(latestJpeg);
            framesWritten += 1;
        }
        if (ff && !ff.stdin.destroyed) {
            ff.stdin.end();
        }
        if (cdp) {
            await cdp.send('Page.stopScreencast').catch(() => {});
        }
        await ffDone;

        const mp4Buf = await fs.readFile(outMp4);
        const sha256 = crypto.createHash('sha256').update(mp4Buf).digest('hex');
        const durationMs = Math.max(1000, Math.round((framesWritten / fps) * 1000));
        const cursorSidecar = useOpenScreenCursor
            ? buildOpenScreenCursorTrack(pointerEvents, durationMs)
            : null;
        let uploaded = false;
        let cursorUploaded = false;

        if (uploadUrl) {
            await uploadBufferToPresignedUrl(uploadUrl, mp4Buf, 'video/mp4');
            uploaded = true;
            if (posterUploadUrl && posterBuf) {
                await uploadBufferToPresignedUrl(posterUploadUrl, posterBuf, 'image/png');
            }
            if (cursorUploadUrl && cursorSidecar) {
                const cursorBuf = Buffer.from(JSON.stringify(cursorSidecar), 'utf8');
                await uploadBufferToPresignedUrl(cursorUploadUrl, cursorBuf, 'application/json');
                cursorUploaded = true;
            }
        }

        const result = {
            ok: true,
            auth_required: false,
            mode,
            width,
            height,
            duration_ms: durationMs,
            size_bytes: mp4Buf.length,
            sha256,
            uploaded,
            cursor_uploaded: cursorUploaded,
            cursor_samples: cursorSidecar ? cursorSidecar.samples.length : 0,
            final_url: finalUrl,
            title,
            guide,
        };

        if (includeInlineMedia) {
            result.mp4_base64 = mp4Buf.toString('base64');
            if (posterBuf) {
                result.poster_png_base64 = posterBuf.toString('base64');
            }
        }

        return result;
    } finally {
        if (ticker) {
            clearInterval(ticker);
        }
        if (cdp) {
            await cdp.detach().catch(() => {});
        }
        if (context) {
            await context.close().catch(() => {});
        }
        if (tmpDir) {
            await fs.rm(tmpDir, { recursive: true, force: true }).catch(() => {});
        }
    }
}
