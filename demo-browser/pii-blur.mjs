/**
 * Lot 14, PR 14.4: Local PII detector, DOM blur overlay, and guide redactor for `demo-browser`.
 * Runs strictly INSIDE the ephemeral Chromium container BEFORE any screenshot, screencast frame,
 * or `guide.json` payload leaves the runner.
 */

export const PII_MASK = '[PII MASQUÉE]';

const EMAIL_RE = /\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/g;
const IBAN_RE = /\b[A-Z]{2}\d{2}(?:[ -]?[A-Z0-9]){11,30}\b/g;
const CARD_CANDIDATE_RE = /(?<![\d+])(?:\d[ -]?){13,19}(?!\d)/g;
const PHONE_RE = /(?<![\d+])(?:\+\d{1,3}[\s.-]?)?(?:\(?\d{2,4}\)?[\s.-]?){2,5}\d{2,4}(?!\d)/g;
const SECRET_RE = /\b(?:sk-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,}|dbx_scim_[a-f0-9]{16,}|eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}|Bearer\s+[A-Za-z0-9._-]{16,})\b/g;

/**
 * ISO/IEC 7812 Luhn checksum check so plain 13-19 digit order/invoice IDs do not trigger false positives.
 */
export function isValidLuhn(raw) {
    const digits = String(raw || '').replace(/\D+/g, '');
    if (digits.length < 13 || digits.length > 19) {
        return false;
    }
    if (/^(\d)\1+$/.test(digits)) {
        return false;
    }
    let sum = 0;
    let alt = false;
    for (let i = digits.length - 1; i >= 0; i -= 1) {
        let n = digits.charCodeAt(i) - 48;
        if (alt) {
            n *= 2;
            if (n > 9) n -= 9;
        }
        sum += n;
        alt = !alt;
    }
    return sum % 10 === 0;
}

export function redactPiiText(text) {
    const str = String(text ?? '');
    if (!str) return '';

    let out = str.replace(SECRET_RE, PII_MASK);
    out = out.replace(EMAIL_RE, PII_MASK);
    out = out.replace(IBAN_RE, (m) => {
        const compact = m.replace(/[\s-]+/g, '');
        return compact.length >= 15 && compact.length <= 34 ? PII_MASK : m;
    });
    out = out.replace(CARD_CANDIDATE_RE, (m) => (isValidLuhn(m) ? PII_MASK : m));
    out = out.replace(PHONE_RE, (m) => {
        const digits = m.replace(/\D+/g, '');
        const trimmed = m.trim();
        const isIntl = trimmed.startsWith('+');
        const hasFmt = isIntl || /[\s.\-()]/.test(trimmed);
        const minLen = isIntl ? 8 : 10;
        return hasFmt && digits.length >= minLen && digits.length <= 15 ? PII_MASK : m;
    });
    return out;
}

export function containsPii(text) {
    const str = String(text ?? '');
    return str !== '' && redactPiiText(str) !== str;
}

/**
 * Redacts PII in guide steps before returning from `demo-browser`.
 */
export function redactGuideSteps(steps) {
    if (!Array.isArray(steps)) return [];
    return steps.map((step) => {
        if (!step || typeof step !== 'object') return step;
        const next = { ...step };
        for (const field of ['label', 'title', 'text', 'description']) {
            if (typeof next[field] === 'string') {
                next[field] = redactPiiText(next[field]);
            }
        }
        if (typeof next.expected_input === 'string' && containsPii(next.expected_input)) {
            next.expected_input = null;
            next.redacted = true;
        }
        return next;
    });
}

export const SENSITIVE_ATTR_RE = /\b(?:password|passwd|mot\s*de\s*passe|secret|token|jeton|api[\s_-]?key|otp|2fa|cvv|cvc|iban|ssn|nir|credit[\s_-]?card|card[\s_-]?(?:number|num|pan|exp|cvc|cvv)|carte[\s_-]?(?:bancaire|bleue|de\s*cr[eé]dit|cr[eé]dit))\b/i;
const SENSITIVE_AC_RE = /\b(?:current-password|new-password|one-time-code|cc-number|cc-csc|cc-exp|cc-name)\b/i;

/**
 * Checks whether a field's metadata (`name`, `id`, `aria-label`, `placeholder`) refers to a
 * sensitive credential/payment/identity field without false positives on common French verbs
 * ("Définir", "Fournir", "Obtenir") or non-payment "Carte Kanban".
 */
export function isSensitiveFieldMeta(meta, autocomplete = '', type = '') {
    if (String(type || '').toLowerCase().trim() === 'password') {
        return true;
    }
    if (SENSITIVE_AC_RE.test(String(autocomplete || ''))) {
        return true;
    }
    return SENSITIVE_ATTR_RE.test(String(meta || ''));
}

/**
 * Builds a self-contained init script registered via `context.addInitScript()` when
 * `auto_pii_blur` is enabled. Installs a continuous `MutationObserver` + `input`/`change`
 * listeners so SPA DOM updates, modals, and typed PII are blurred immediately before the
 * next CDP screencast frame or screenshot.
 */
export function buildContinuousPiiBlurScript() {
    return `(() => {
        if (window.__demoboxApplyPiiBlur) return;
        const STYLE_ID = '__demobox_pii_blur_style__';
        const ensureStyle = () => {
            if (document.getElementById(STYLE_ID)) return;
            const host = document.head || document.documentElement;
            if (!host) return;
            const style = document.createElement('style');
            style.id = STYLE_ID;
            style.textContent = '[data-demobox-pii-blur="1"]{filter:blur(11px)!important;-webkit-filter:blur(11px)!important;user-select:none!important;}';
            host.appendChild(style);
        };

        const SENSITIVE_ATTR_RE = /\\b(?:password|passwd|mot\\s*de\\s*passe|secret|token|jeton|api[\\s_-]?key|otp|2fa|cvv|cvc|iban|ssn|nir|credit[\\s_-]?card|card[\\s_-]?(?:number|num|pan|exp|cvc|cvv)|carte[\\s_-]?(?:bancaire|bleue|de\\s*cr[eé]dit|cr[eé]dit))\\b/i;
        const SENSITIVE_AC_RE = /\\b(?:current-password|new-password|one-time-code|cc-number|cc-csc|cc-exp|cc-name)\\b/i;
        const EMAIL_RE = /\\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}\\b/;
        const IBAN_RE = /\\b[A-Z]{2}\\d{2}(?:[ -]?[A-Z0-9]){11,30}\\b/;
        const CARD_RE = /(?<!\\d)(?:\\d[ -]?){13,19}(?!\\d)/g;
        const PHONE_RE = /(?<![\\d+])(?:\\+\\d{1,3}[\\s.-]?)?(?:\\(?\\d{2,4}\\)?[\\s.-]?){2,5}\\d{2,4}(?!\\d)/g;
        const SECRET_RE = /\\b(?:sk-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,}|dbx_scim_[a-f0-9]{16,}|eyJ[A-Za-z0-9_-]{10,}\\.[A-Za-z0-9_-]{10,}\\.[A-Za-z0-9_-]{10,}|Bearer\\s+[A-Za-z0-9._-]{16,})\\b/;

        const isLuhn = (raw) => {
            const d = String(raw || '').replace(/\\D+/g, '');
            if (d.length < 13 || d.length > 19 || /^(\\d)\\1+$/.test(d)) return false;
            let s = 0;
            let alt = false;
            for (let i = d.length - 1; i >= 0; i -= 1) {
                let n = d.charCodeAt(i) - 48;
                if (alt) { n *= 2; if (n > 9) n -= 9; }
                s += n;
                alt = !alt;
            }
            return s % 10 === 0;
        };

        const hasPiiText = (txt) => {
            if (!txt || txt.length > 2000) return false;
            if (SECRET_RE.test(txt) || EMAIL_RE.test(txt)) return true;
            const iban = txt.match(IBAN_RE);
            if (iban && iban[0].replace(/[\\s-]+/g, '').length >= 15) return true;
            const cards = txt.match(CARD_RE) || [];
            for (const c of cards) {
                if (isLuhn(c)) return true;
            }
            const phones = txt.match(PHONE_RE) || [];
            for (const p of phones) {
                const digits = p.replace(/\\D+/g, '');
                const trimmed = p.trim();
                const isIntl = trimmed.startsWith('+');
                const hasFmt = isIntl || /[\\s.\\-()]/.test(trimmed);
                const minLen = isIntl ? 8 : 10;
                if (hasFmt && digits.length >= minLen && digits.length <= 15) return true;
            }
            return false;
        };

        const scan = () => {
            ensureStyle();
            let blurred = 0;
            document.querySelectorAll('input, textarea').forEach((el) => {
                const type = (el.getAttribute('type') || '').toLowerCase();
                const ac = el.getAttribute('autocomplete') || '';
                const meta = (el.getAttribute('name') || '') + ' ' + (el.id || '') + ' ' + (el.getAttribute('aria-label') || '') + ' ' + (el.getAttribute('placeholder') || '');
                const val = typeof el.value === 'string' ? el.value : '';
                if (type === 'password' || SENSITIVE_AC_RE.test(ac) || SENSITIVE_ATTR_RE.test(meta) || hasPiiText(val)) {
                    el.setAttribute('data-demobox-pii-blur', '1');
                    blurred += 1;
                }
            });
            const root = document.body || document.documentElement;
            if (root) {
                const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
                let node;
                let scanned = 0;
                while ((node = walker.nextNode()) && scanned < 2500) {
                    scanned += 1;
                    const parent = node.parentElement;
                    if (!parent || parent.tagName === 'SCRIPT' || parent.tagName === 'STYLE') continue;
                    if (parent.getAttribute('data-demobox-pii-blur') === '1') continue;
                    const text = (node.nodeValue || '').trim();
                    if (text.length >= 6 && hasPiiText(text)) {
                        parent.setAttribute('data-demobox-pii-blur', '1');
                        blurred += 1;
                    }
                }
            }
            return blurred;
        };

        window.__demoboxApplyPiiBlur = scan;

        let scheduled = false;
        const scheduleScan = () => {
            if (scheduled) return;
            scheduled = true;
            setTimeout(() => {
                scheduled = false;
                try { scan(); } catch {}
            }, 25);
        };

        const startObserver = () => {
            try { scan(); } catch {}
            const target = document.documentElement || document.body;
            if (!target) return;
            const obs = new MutationObserver(scheduleScan);
            obs.observe(target, { childList: true, subtree: true, characterData: true });
            document.addEventListener('input', scheduleScan, true);
            document.addEventListener('change', scheduleScan, true);
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', startObserver, { once: true });
        } else {
            startObserver();
        }
    })();`;
}

/**
 * Injects a local CSS + DOM PII blur overlay directly inside the Chromium page BEFORE
 * taking screenshots or recording frames. Reuses the continuous init script when present.
 */
export async function applyLocalPiiBlur(page) {
    try {
        return await page.evaluate((script) => {
            if (typeof window.__demoboxApplyPiiBlur !== 'function') {
                // eslint-disable-next-line no-eval
                (0, eval)(script);
            }
            return typeof window.__demoboxApplyPiiBlur === 'function' ? window.__demoboxApplyPiiBlur() : 0;
        }, buildContinuousPiiBlurScript());
    } catch {
        return 0;
    }
}
