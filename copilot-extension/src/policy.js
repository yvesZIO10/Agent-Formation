/**
 * Lot 16, PR 16.2: Client-side enterprise domain allowlist & zero-PII URL sanitizer
 * for the DemoBox Copilot Chrome/Edge Manifest V3 extension.
 *
 * Security invariants:
 * - Zero API requests leave the browser when the active tab hostname is not in `allowedDomains`.
 * - Query strings, fragments, UUIDs, numeric IDs, and emails are stripped from URLs before transit.
 * - Input values and sensitive DOM elements (`password`, payment fields, `data-pii`) are never read.
 */

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const NUM_RE = /^\d{2,}$/;
const EMAIL_RE = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
const LONG_TOKEN_RE = /^[A-Za-z0-9_-]{24,}$/;

const SENSITIVE_AUTOCOMPLETE = new Set([
  'current-password',
  'new-password',
  'one-time-code',
  'cc-number',
  'cc-csc',
  'cc-exp',
  'cc-name',
]);

const SENSITIVE_HINT_RE = /(password|mot.?de.?passe|secret|token|iban|carte.?bancaire|cvv|cvc|ssn|nir|secu)/i;

/**
 * Normalizes a single allowlist domain pattern (`https://CRM.Acme.com/x` -> `crm.acme.com`).
 * Returns `null` if the pattern is invalid or overly broad (`*`, `*.com`, IP address).
 *
 * @param {string} raw
 * @returns {string|null}
 */
export function normalizeDomainPattern(raw) {
  if (typeof raw !== 'string') return null;
  let value = raw.trim().toLowerCase();
  if (!value) return null;

  if (value.includes('://')) {
    try {
      value = new URL(value).hostname.toLowerCase();
    } catch {
      return null;
    }
  } else {
    value = value.split('/')[0].split(':')[0].replace(/\.+$/, '');
  }

  const isWildcard = value.startsWith('*.');
  const base = isWildcard ? value.slice(2) : value;
  if (!base || base.length > 253) return null;

  // Reject IPv4 addresses
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(base)) return null;

  const labels = base.split('.');
  if (labels.length < 2) return null;

  for (const label of labels) {
    if (!label || label.length > 63 || !/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/.test(label)) {
      return null;
    }
  }

  return isWildcard ? `*.${base}` : base;
}

/**
 * Checks whether a tab hostname is explicitly permitted by the enterprise allowlist.
 *
 * @param {string|null|undefined} host
 * @param {string[]} allowedDomains
 * @returns {boolean}
 */
export function isHostAllowed(host, allowedDomains) {
  if (!host || !Array.isArray(allowedDomains) || allowedDomains.length === 0) {
    return false;
  }
  const cleanHost = String(host).trim().toLowerCase().replace(/\.+$/, '');
  if (!cleanHost) return false;

  for (const entry of allowedDomains) {
    const pattern = String(entry || '').trim().toLowerCase();
    if (!pattern) continue;
    if (pattern === cleanHost) return true;
    if (pattern.startsWith('*.')) {
      const suffix = pattern.slice(1); // ".acme.com"
      if (cleanHost.length > suffix.length && cleanHost.endsWith(suffix)) {
        return true;
      }
    }
  }
  return false;
}

/**
 * Strips query parameters, fragments, numeric IDs, UUIDs, and emails from a URL
 * so zero PII ever leaves the browser.
 *
 * @param {string|null|undefined} rawUrl
 * @returns {{ host: string, path: string, sanitizedUrl: string } | null}
 */
export function sanitizeUrlForCopilot(rawUrl) {
  if (!rawUrl || typeof rawUrl !== 'string') return null;
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    return null;
  }
  if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
    return null;
  }

  const host = parsed.hostname.toLowerCase();
  const segments = parsed.pathname
    .split('/')
    .filter(Boolean)
    .map((seg) => {
      if (UUID_RE.test(seg) || NUM_RE.test(seg) || EMAIL_RE.test(seg) || LONG_TOKEN_RE.test(seg)) {
        return ':id';
      }
      return seg.toLowerCase().slice(0, 64);
    });

  const path = '/' + segments.join('/');
  return {
    host,
    path,
    sanitizedUrl: `${parsed.protocol}//${host}${path}`,
  };
}

/**
 * Checks whether a DOM element (or metadata descriptor in tests) is sensitive
 * and must never have its value or label inspected.
 *
 * @param {{ tagName?: string, type?: string, autocomplete?: string, name?: string, id?: string, dataset?: Record<string,string> } | null} el
 * @returns {boolean}
 */
export function isSensitiveElement(el) {
  if (!el) return false;
  const type = String(el.type || '').toLowerCase();
  if (type === 'password' || type === 'hidden') return true;

  const ac = String(el.autocomplete || '').toLowerCase().trim();
  if (ac && SENSITIVE_AUTOCOMPLETE.has(ac)) return true;

  if (el.dataset && (el.dataset.pii !== undefined || el.dataset.sensitive !== undefined)) {
    return true;
  }

  const hint = `${el.name || ''} ${el.id || ''}`;
  if (hint.trim() && SENSITIVE_HINT_RE.test(hint)) return true;

  return false;
}

/**
 * Converts Chrome `chrome.cookies.getAll()` records + active origin `localStorage` entries
 * into Playwright-compatible `storageState` scoped strictly to `originUrl`'s host.
 *
 * @param {Array<Record<string, any>>} chromeCookies
 * @param {string} originUrl
 * @param {Array<{ name: string, value: string }>} [localStorageEntries]
 * @returns {{ cookies: Array<Record<string, any>>, origins: Array<{ origin: string, localStorage: Array<{ name: string, value: string }> }> }}
 */
export function chromeCookiesToPlaywrightStorageState(chromeCookies, originUrl, localStorageEntries = []) {
  let parsed;
  try {
    parsed = new URL(originUrl);
  } catch {
    return { cookies: [], origins: [] };
  }
  const targetHost = parsed.hostname.toLowerCase();
  const cookies = [];

  for (const c of Array.isArray(chromeCookies) ? chromeCookies : []) {
    if (!c || typeof c.name !== 'string' || !c.name.trim() || typeof c.domain !== 'string') continue;
    const rawDomain = c.domain.trim().toLowerCase();
    const cleanDomain = rawDomain.replace(/^\.+/, '');
    if (!cleanDomain.includes('.')) continue;
    if (cleanDomain !== targetHost && !targetHost.endsWith(`.${cleanDomain}`)) continue;

    const sameSite = (() => {
      const ss = String(c.sameSite || '').toLowerCase();
      if (ss === 'strict') return 'Strict';
      if (ss === 'no_restriction' || ss === 'none') return 'None';
      return 'Lax';
    })();

    cookies.push({
      name: c.name,
      value: String(c.value ?? ''),
      domain: rawDomain,
      path: typeof c.path === 'string' && c.path ? c.path : '/',
      expires: typeof c.expirationDate === 'number' && Number.isFinite(c.expirationDate) ? c.expirationDate : -1,
      httpOnly: Boolean(c.httpOnly),
      secure: Boolean(c.secure),
      sameSite,
    });
  }

  const origins = [];
  const cleanLs = (Array.isArray(localStorageEntries) ? localStorageEntries : [])
    .filter((kv) => kv && typeof kv.name === 'string' && kv.name.length > 0 && typeof kv.value === 'string')
    .slice(0, 120)
    .map((kv) => ({ name: kv.name, value: kv.value }));

  if (cleanLs.length > 0) {
    origins.push({ origin: parsed.origin, localStorage: cleanLs });
  }

  return { cookies: cookies.slice(0, 200), origins };
}

export const MAX_OPENSCREEN_CURSOR_SAMPLES = 20_000;

const ALLOWED_CURSOR_TYPES = new Set([
  'arrow',
  'pointer',
  'text',
  'crosshair',
  'grab',
  'grabbing',
  'move',
  'not-allowed',
  'help',
  'wait',
  'progress',
  'ew-resize',
  'ns-resize',
  'nesw-resize',
  'nwse-resize',
]);

const ALLOWED_INTERACTION_TYPES = new Set([
  'move',
  'click',
  'double-click',
  'right-click',
  'middle-click',
  'mouseup',
]);

const CLICK_INTERACTION_TYPES = new Set([
  'click',
  'double-click',
  'right-click',
  'middle-click',
]);

/**
 * Builds a sanitized OpenScreen v2 `.cursor.json` sidecar from raw normalized
 * browser cursor samples (`{ timeMs, cx, cy, visible, cursorType, interactionType }`).
 *
 * Security & size invariants:
 * - Zero PII, zero DOM labels, zero URLs: strictly normalized coordinates + cursor state.
 * - Coordinates are clamped to `[0, 1]`; timestamps are monotonic and bounded to `[0, durationMs]`.
 * - If a long capture exceeds `MAX_OPENSCREEN_CURSOR_SAMPLES`, all click/mouseup/visibility
 *   transitions are preserved and dense `move` samples are uniformly downsampled.
 *
 * @param {Array<Record<string, any>>} rawSamples
 * @param {number} [durationMs]
 * @returns {{ version: 2, provider: 'native', samples: Array<Record<string, any>>, assets: [] }}
 */
export function buildOpenScreenCursorTrack(rawSamples, durationMs = 0) {
  const maxDuration = Number.isFinite(durationMs) && durationMs > 0
    ? Math.min(7_200_000, Math.round(durationMs))
    : 7_200_000;

  const cleaned = [];
  for (const item of Array.isArray(rawSamples) ? rawSamples : []) {
    if (!item || typeof item !== 'object') continue;
    const rawTime = Number(item.timeMs ?? item.t_ms);
    const rawX = Number(item.cx ?? item.x);
    const rawY = Number(item.cy ?? item.y);
    if (!Number.isFinite(rawTime) || !Number.isFinite(rawX) || !Number.isFinite(rawY)) continue;

    const timeMs = Math.max(0, Math.min(maxDuration, Math.round(rawTime)));
    const cx = Number(Math.max(0, Math.min(1, rawX)).toFixed(5));
    const cy = Number(Math.max(0, Math.min(1, rawY)).toFixed(5));
    const visible = item.visible === false ? false : true;

    const rawCursor = String(item.cursorType || 'arrow').trim().toLowerCase();
    const cursorType = ALLOWED_CURSOR_TYPES.has(rawCursor) ? rawCursor : 'arrow';

    const rawInteraction = String(item.interactionType || 'move').trim().toLowerCase();
    const interactionType = ALLOWED_INTERACTION_TYPES.has(rawInteraction) ? rawInteraction : 'move';

    cleaned.push({
      timeMs,
      cx,
      cy,
      visible,
      assetId: null,
      cursorType,
      interactionType,
    });
  }

  cleaned.sort((a, b) => a.timeMs - b.timeMs);

  // Deduplicate identical consecutive move samples at the same millisecond
  const deduped = [];
  for (const s of cleaned) {
    const prev = deduped[deduped.length - 1];
    if (
      prev
      && prev.timeMs === s.timeMs
      && prev.interactionType === 'move'
      && s.interactionType === 'move'
      && prev.visible === s.visible
    ) {
      deduped[deduped.length - 1] = s;
      continue;
    }
    deduped.push(s);
  }

  let samples = deduped;
  if (samples.length > MAX_OPENSCREEN_CURSOR_SAMPLES) {
    const important = [];
    const moves = [];
    let prevVisible = true;
    for (let i = 0; i < samples.length; i += 1) {
      const s = samples[i];
      const isEdge = i === 0 || i === samples.length - 1;
      const isInteractive = CLICK_INTERACTION_TYPES.has(s.interactionType) || s.interactionType === 'mouseup';
      const visibilityChanged = s.visible !== prevVisible;
      prevVisible = s.visible;
      if (isEdge || isInteractive || visibilityChanged) {
        important.push(s);
      } else {
        moves.push(s);
      }
    }

    const importantCapped = important.slice(0, MAX_OPENSCREEN_CURSOR_SAMPLES);
    const budgetForMoves = Math.max(0, MAX_OPENSCREEN_CURSOR_SAMPLES - importantCapped.length);
    const keptMoves = [];
    if (budgetForMoves > 0 && moves.length > 0) {
      const stride = moves.length / budgetForMoves;
      for (let i = 0; i < budgetForMoves; i += 1) {
        const idx = Math.min(moves.length - 1, Math.floor(i * stride));
        keptMoves.push(moves[idx]);
      }
    }
    samples = [...importantCapped, ...keptMoves].sort((a, b) => a.timeMs - b.timeMs);
  }

  return {
    version: 2,
    provider: 'native',
    samples,
    assets: [],
  };
}
