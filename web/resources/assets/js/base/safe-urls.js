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
export function isSameOriginUrl(value, origin = globalThis.location?.origin || 'http://localhost') {
    try {
        return new URL(String(value || '').trim(), origin).origin === origin;
    } catch {
        return false;
    }
}

/** The picture of a drawing: of this site or carried in the drawing itself. Any other, and showing it would call its site. */
export const ownPicture = (src, origin) => (/^\s*data:image\//i.test(src || '') || isSameOriginUrl(src, origin) ? src : '');

/**
 * A mermaid diagram that would fetch something: an image, or a style with an address in it. Written with an escape (\75 is
 * « u »), it hides one. Its words are shown instead.
 */
export const drawsFromOutside = (source) => /\bimg["']?\s*:|\b(url|image-set|src)\s*\(|@import|themecss|\\[0-9a-fxu]/i.test(source);

/**
 * The Markdown images of a document that are not on this site: //host, /\host,
 * any absolute address and reference images ![a][ref], whose target is elsewhere.
 * A document cannot make the page call out (no tracking, no leak).
 */
export const OUTSIDE_IMAGE = /!\[[^\]]*\]\((?!\s*\/(?![/\\]))[^)]*\)|!\[[^\]]*\](?:\[[^\]]*\])?(?!\()/g;
