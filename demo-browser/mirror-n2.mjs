/**
 * Lot 13, PR 13.3: DemoBox Mirror Niveau 2 helpers for `demo-browser`.
 * - Enforces hard maximum session duration (600s / 10 minutes for Mirror N2).
 * - Runs deterministic DOM state verification on the live ephemeral Playwright page
 *   before falling back to hybrid vision verification in PHP.
 */

export const MIRROR_N2_MAX_DURATION_SECONDS = 600;
export const MIN_DURATION_SECONDS = 30;

/**
 * Clamps the requested session duration in seconds.
 * When `isMirrorN2` is true, the ceiling is strictly `600` seconds (10 minutes).
 */
export function clampMaxDurationSeconds(requested, fallbackMaxSeconds = 900, isMirrorN2 = false) {
    const ceiling = isMirrorN2
        ? MIRROR_N2_MAX_DURATION_SECONDS
        : Math.max(MIN_DURATION_SECONDS, Number(fallbackMaxSeconds) || 900);
    const parsed = Number(requested);
    if (!Number.isFinite(parsed) || parsed <= 0) {
        return ceiling;
    }
    return Math.max(MIN_DURATION_SECONDS, Math.min(ceiling, Math.floor(parsed)));
}

/**
 * Pure deterministic DOM matcher against a captured page snapshot.
 *
 * @param {{ url: string, title: string, bodyText: string, inputs: Array<{ value: string, label: string }>, selectorMatched: boolean }} snapshot
 * @param {{ expected_url_contains?: string, expected_text?: string, expected_selector?: string, expected_input?: string }} criteria
 */
export function evaluateDomSignals(snapshot, criteria = {}) {
    const matched = [];
    const missing = [];
    let checks = 0;

    const urlSub = typeof criteria.expected_url_contains === 'string' ? criteria.expected_url_contains.trim().toLowerCase() : '';
    if (urlSub !== '') {
        checks++;
        if (String(snapshot.url || '').toLowerCase().includes(urlSub)) {
            matched.push(`url:${urlSub}`);
        } else {
            missing.push(`url:${urlSub}`);
        }
    }

    const expectedText = typeof criteria.expected_text === 'string' ? criteria.expected_text.trim().toLowerCase() : '';
    if (expectedText !== '') {
        checks++;
        const haystack = `${String(snapshot.title || '')}\n${String(snapshot.bodyText || '')}`.toLowerCase();
        if (haystack.includes(expectedText)) {
            matched.push(`text:${expectedText}`);
        } else {
            missing.push(`text:${expectedText}`);
        }
    }

    const expectedSelector = typeof criteria.expected_selector === 'string' ? criteria.expected_selector.trim() : '';
    if (expectedSelector !== '') {
        checks++;
        if (snapshot.selectorMatched === true) {
            matched.push(`selector:${expectedSelector}`);
        } else {
            missing.push(`selector:${expectedSelector}`);
        }
    }

    const expectedInput = typeof criteria.expected_input === 'string' ? criteria.expected_input.trim().toLowerCase() : '';
    if (expectedInput !== '') {
        checks++;
        const inputs = Array.isArray(snapshot.inputs) ? snapshot.inputs : [];
        const found = inputs.some((inp) => String(inp?.value || '').trim().toLowerCase() === expectedInput
            || String(inp?.value || '').trim().toLowerCase().includes(expectedInput));
        if (found) {
            matched.push('input_value');
        } else {
            missing.push('input_value');
        }
    }

    if (checks === 0) {
        return {
            dom_matched: false,
            confidence: 0,
            checks: 0,
            matched_signals: [],
            missing_signals: [],
        };
    }

    const confidence = Number((matched.length / checks).toFixed(2));
    return {
        dom_matched: matched.length === checks,
        confidence,
        checks,
        matched_signals: matched,
        missing_signals: missing,
    };
}

/**
 * Inspects the live Playwright page for Mirror N2 step verification.
 * Never returns password input values or cookies.
 */
export async function verifyMirrorStep(session, body = {}, captureFallbackFrame = null) {
    if (session.closed) {
        throw Object.assign(new Error('Session navigateur fermée.'), { status: 410 });
    }
    if (session.expiresAt && Date.now() >= session.expiresAt) {
        throw Object.assign(new Error('Session expirée (plafond 10 minutes atteint).'), { status: 410 });
    }

    session.lastActivity = Date.now();
    const expectedSelector = typeof body.expected_selector === 'string' ? body.expected_selector.trim() : '';

    const snapshot = await session.page.evaluate((sel) => {
        const clean = (s, max = 4000) => String(s || '').replace(/\s+/g, ' ').trim().slice(0, max);
        let selectorMatched = false;
        if (sel) {
            try {
                const el = document.querySelector(sel);
                if (el) {
                    const st = window.getComputedStyle(el);
                    const rect = el.getBoundingClientRect();
                    selectorMatched = st.display !== 'none' && st.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
                }
            } catch {
                selectorMatched = false;
            }
        }

        const inputs = [];
        for (const el of document.querySelectorAll('input:not([type="hidden"]), textarea, select')) {
            const type = (el.getAttribute('type') || '').toLowerCase();
            if (type === 'password') {
                continue;
            }
            const name = `${el.getAttribute('name') || ''} ${el.getAttribute('id') || ''} ${el.getAttribute('aria-label') || ''}`.toLowerCase();
            if (/(password|mot.?de.?passe|secret|token|otp|cvv|pin)/.test(name)) {
                continue;
            }
            inputs.push({
                label: clean(el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.getAttribute('name') || '', 80),
                value: clean(el.value || '', 200),
            });
            if (inputs.length >= 40) break;
        }

        return {
            url: window.location.href || '',
            title: document.title || '',
            bodyText: clean(document.body?.innerText || '', 6000),
            inputs,
            selectorMatched,
        };
    }, expectedSelector);

    const evaluation = evaluateDomSignals(snapshot, body);

    let screenshotBase64 = null;
    if (!evaluation.dom_matched && body.include_screenshot !== false) {
        if (typeof captureFallbackFrame === 'function') {
            await captureFallbackFrame(session);
        }
        if (session.lastFrame && session.lastFrame.length > 0) {
            screenshotBase64 = session.lastFrame.toString('base64');
        }
    }

    return {
        ok: true,
        url: snapshot.url,
        title: snapshot.title,
        ...evaluation,
        remaining_seconds: session.expiresAt ? Math.max(0, Math.floor((session.expiresAt - Date.now()) / 1000)) : null,
        ...(screenshotBase64 ? { screenshot_jpeg_base64: screenshotBase64 } : {}),
    };
}
