/**
 * Address rules shared by the pages, kept free of any import so that
 * base/safe-urls.test.mjs checks them with node --test alone.
 */

/**
 * Only a path of this site after signing in: the query string comes from
 * anywhere. The browser drops tabs and line breaks (/\t/evil.example is
 * //evil.example), so the address is judged as the browser will read it.
 */
export function safeRedirect(path, origin = window.location.origin) {
    if (typeof path !== 'string' || !path.startsWith('/')) return null;
    try {
        const url = new URL(path, origin);
        return url.origin === origin ? url.pathname + url.search + url.hash : null;
    } catch {
        return null;
    }
}

/** True for an address of this site: a path, or an absolute URL of the same origin. */
export function isSameOriginUrl(value, origin = window.location.origin) {
    try {
        return new URL(String(value || '').trim(), origin).origin === origin;
    } catch {
        return false;
    }
}

/**
 * The Markdown images of a document that are not on this site: //host, /\host,
 * any absolute address and reference images ![a][ref], whose target is elsewhere.
 * A document cannot make the page call out (no tracking, no leak).
 */
export const OUTSIDE_IMAGE = /!\[[^\]]*\]\((?!\s*\/(?![/\\]))[^)]*\)|!\[[^\]]*\](?:\[[^\]]*\])?(?!\()/g;
