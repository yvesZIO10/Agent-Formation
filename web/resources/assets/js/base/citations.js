'use strict';

import { position } from '../base/anchored';

/**
 * Turns the [S1] markers an answer carries into the source chips a watch
 * article uses.
 *
 * The model writes the marker and nothing else — the URL, the title and the
 * lead all come from the tool result stored on the message. It is never asked
 * to reproduce an address, so it cannot get one wrong.
 *
 * A marker with no matching source is left exactly as it was: a chip that goes
 * nowhere is worse than plain text.
 */

/**
 * `[S1]`, and the grouped `[S2, S3]` models write unprompted. Web pages are
 * S1, S2…; the workspace's own documents are D1, D2….
 */
const MARKER = /\[([SD]\d+(?:\s*,\s*[SD]\d+)*)\]/g;

/** « Sources : », « **Références** », « ## Sources » — the heading a model opens with. */
const SOURCE_HEADING =
    /^\s*(?:#{1,6}\s*)?(?:\*\*|__)?\s*(?:sources?|références?|references?)\s*:?\s*(?:\*\*|__)?\s*:?\s*$/i;

/** A line of that block: a marker, a bare URL, or both. */
const SOURCE_ENTRY = /^\s*(?:[-*+]\s*|\d+[.)]\s*)?(?:\[[SD]\d+\]|https?:\/\/\S+)/i;

/**
 * The whole bibliography folded onto its heading line:
 * `Sources : [S1], [S2], [S3]`.
 *
 * Models alternate between this and the one-entry-per-line form without any
 * apparent reason, so both have to be recognised.
 */
const SOURCE_LINE =
    /^\s*(?:#{1,6}\s*)?(?:\*\*|__)?\s*(?:sources?|références?|references?)\s*:?\s*(?:\*\*|__)?\s*:?\s*(?:\[[SD]\d+\]|https?:\/\/\S+)(?:\s*[,;]\s*(?:\[[SD]\d+\]|https?:\/\/\S+))*\s*\.?\s*$/i;

const FENCE = /^\s*(?:```|~~~)/;

/** Documents already carrying the delegated citation positioning handlers. */
const positionedRoots = new WeakSet();

/**
 * Keeps citation cards inside the viewport instead of assuming every citation
 * sits at the right-hand end of a line.
 *
 * Delegation matters here: chat citations are rebuilt while an answer streams,
 * and watch citations are rendered later by Alpine. One listener therefore
 * covers both surfaces and every card they add afterwards.
 */
export function bindCitationCardPositioning(root = globalThis.document) {
    if (!root?.addEventListener || positionedRoots.has(root)) {
        return () => {};
    }

    positionedRoots.add(root);
    let active = null;

    const citationFor = (target) => target?.closest?.('.watch-cite') || null;
    const place = (wrapper) => {
        if (!wrapper || !root.contains(wrapper)) {
            return;
        }

        const chip = wrapper.querySelector('.watch-cite-chip');
        const card = wrapper.querySelector('.watch-cite-card');

        if (!chip || !card) {
            return;
        }

        active = wrapper;
        card.classList.add('watch-cite-card--floating');
        position(card, chip, { placement: 'bottom', align: 'start' });
    };

    const onOpen = (event) => place(citationFor(event.target));
    const onViewportChange = () => place(active);

    root.addEventListener('pointerover', onOpen);
    root.addEventListener('focusin', onOpen);
    window.addEventListener('scroll', onViewportChange, true);
    window.addEventListener('resize', onViewportChange);

    return () => {
        active = null;
        positionedRoots.delete(root);
        root.removeEventListener('pointerover', onOpen);
        root.removeEventListener('focusin', onOpen);
        window.removeEventListener('scroll', onViewportChange, true);
        window.removeEventListener('resize', onViewportChange);
    };
}

/**
 * Drops the bibliography a model appends on its own initiative.
 *
 * The product shows the pages it actually opened, with titles and links, built
 * from the tool results. Models still add their own list underneath — this one
 * has produced four different shapes across as many answers, none of them
 * useful next to the real thing. Removing it at render keeps the stored answer
 * untouched.
 *
 * Only ever removes a run at the very end whose every line is a marker or a
 * URL: the moment one line is ordinary prose, nothing is removed. A heading
 * inside a fenced block is part of the sample and is left alone.
 */
export function stripTrailingSourceList(text) {
    // Normalised once so every exit returns the same type.
    const value = String(text ?? '');
    const lines = value.split('\n');
    let fenced = false;
    let headingAt = -1;

    let inlineAt = -1;

    for (let i = 0; i < lines.length; i++) {
        if (FENCE.test(lines[i])) {
            fenced = !fenced;
            continue;
        }

        if (fenced) {
            continue;
        }

        if (SOURCE_LINE.test(lines[i])) {
            inlineAt = i;
            headingAt = -1;
        } else if (SOURCE_HEADING.test(lines[i])) {
            headingAt = i;
            inlineAt = -1;
        }
    }

    if (fenced) {
        return value;
    }

    // The single-line form carries its entries with it: nothing may follow.
    if (inlineAt !== -1) {
        const trailing = lines.slice(inlineAt + 1).join('').trim();

        return trailing === ''
            ? lines.slice(0, inlineAt).join('\n').replace(/\s+$/, '')
            : value;
    }

    if (headingAt === -1) {
        return value;
    }

    let sawEntry = false;

    for (let i = headingAt + 1; i < lines.length; i++) {
        const line = lines[i];

        if (line.trim() === '') {
            continue;
        }

        if (!SOURCE_ENTRY.test(line)) {
            // Prose after the heading: this was a section of the answer, not a
            // bibliography. Leave the message exactly as written.
            return value;
        }

        sawEntry = true;
    }

    if (!sawEntry) {
        return value;
    }

    return lines.slice(0, headingAt).join('\n').replace(/\s+$/, '');
}

/** Elements whose text is quoted verbatim and must not be rewritten. */
const VERBATIM = new Set(['CODE', 'PRE', 'KBD', 'SCRIPT', 'STYLE', 'MATH', 'A']);

function host(url) {
    try {
        return new URL(url).hostname;
    } catch {
        return '';
    }
}

/**
 * The outlet, not its address: "lemonde", not "www.lemonde.fr".
 * Mirrors citationLabel() in veille.js, which shapes the same chip.
 */
export function citationLabel(url) {
    return host(url)
        .replace(/^www\./, '')
        .replace(/\.[a-z.]{2,8}$/i, '');
}

/**
 * @param {Array} sources message source parts, each {citation_id, url, title, snippet}
 * @returns {Map<string, object>} marker id -> source
 */
export function indexSources(sources) {
    const index = new Map();

    for (const source of sources || []) {
        const id = source?.citation_id;
        if (id && source.url && !index.has(id)) {
            index.set(id, source);
        }
    }

    return index;
}

/**
 * One chip per outlet, not per page.
 *
 * A sentence backed by two articles of the same site produced two chips reading
 * `instagram instagram`, which looks like a fault rather than an attribution.
 * Two different sites still get two chips — that reads as what it is.
 *
 * @param {Array} sources
 * @returns {Array<{first: object, count: number}>}
 */
export function byDomain(sources) {
    const groups = new Map();

    for (const source of sources) {
        // Every SharePoint file shares one host: a document is its own chip.
        const key = isDocument(source) ? source.url : (host(source.url) || source.url);
        const group = groups.get(key);

        if (group) {
            group.count++;
            continue;
        }

        groups.set(key, { first: source, count: 1 });
    }

    return [...groups.values()];
}

/** A document of the workspace (D1, D2…), as opposed to a web page. */
export function isDocument(source) {
    return /^D\d+$/.test(source?.citation_id || '');
}

const FILE_ICONS = {
    pdf: 'ti-file-type-pdf', doc: 'ti-file-type-docx', docx: 'ti-file-type-docx', csv: 'ti-file-type-csv',
    html: 'ti-file-type-html', htm: 'ti-file-type-html', json: 'ti-file-code', md: 'ti-file-text', txt: 'ti-file-text',
};

function sourceIcon(source) {
    if (!isDocument(source)) {
        return 'ti-world';
    }
    const extension = (source.title || '').split('.').pop().toLowerCase();

    return FILE_ICONS[extension] || 'ti-file';
}

/** The file's name, shortened for the chip; the card shows it whole. */
function documentLabel(source) {
    const name = source.title || host(source.url);

    return name.length > 36 ? `${name.slice(0, 33).trimEnd()}…` : name;
}

function chip(document, source, overflow = 0) {
    const label = isDocument(source) ? documentLabel(source) : (citationLabel(source.url) || host(source.url));
    const icon = sourceIcon(source);

    const wrapper = document.createElement('span');
    wrapper.className = 'watch-cite';

    const link = document.createElement('a');
    link.className = 'watch-cite-chip';
    link.href = source.url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.setAttribute('aria-label', `${source.title || label} — ${host(source.url)}`);

    const globe = document.createElement('i');
    globe.className = `ti ${icon}`;
    globe.setAttribute('aria-hidden', 'true');
    link.appendChild(globe);

    const name = document.createElement('span');
    name.textContent = label;
    link.appendChild(name);

    // The first source is named, the rest are counted — the way a watch article
    // does it. Without this, a sentence backed by two pages of the same site
    // showed two identical chips and read as a rendering fault.
    if (overflow > 0) {
        const more = document.createElement('span');
        more.textContent = `+${overflow}`;
        link.appendChild(more);
    }

    wrapper.appendChild(link);

    const card = document.createElement('span');
    card.className = 'watch-cite-card';
    card.setAttribute('role', 'presentation');

    const head = document.createElement('span');
    head.className = 'watch-cite-card-head';
    const headIcon = document.createElement('i');
    headIcon.className = `ti ${isDocument(source) ? 'ti-brand-office' : icon}`;
    headIcon.setAttribute('aria-hidden', 'true');
    head.appendChild(headIcon);
    const headLabel = document.createElement('span');
    headLabel.textContent = isDocument(source) ? 'SharePoint' : label;
    head.appendChild(headLabel);
    card.appendChild(head);

    const title = document.createElement('span');
    title.className = 'watch-cite-card-title';
    title.textContent = source.title || host(source.url);
    card.appendChild(title);

    if (source.snippet) {
        const body = document.createElement('span');
        body.className = 'watch-cite-card-body';
        body.textContent = source.snippet;
        card.appendChild(body);
    }

    wrapper.appendChild(card);

    return wrapper;
}

/**
 * Rewrites markers in place. Walks text nodes so a marker that happens to sit
 * inside a code sample, or inside a link the author already wrote, is left
 * alone.
 */
export function renderCitations(root, sources) {
    const index = indexSources(sources);

    if (index.size === 0 || !root) {
        return;
    }

    const document = root.ownerDocument;
    const pending = [];

    const walk = (node) => {
        if (node.nodeType === Node.ELEMENT_NODE) {
            if (VERBATIM.has(node.tagName) || node.classList?.contains('watch-cite')) {
                return;
            }

            node.childNodes.forEach(walk);
            return;
        }

        if (node.nodeType === Node.TEXT_NODE && MARKER.test(node.textContent)) {
            pending.push(node);
        }

        // `test` on a global regex carries lastIndex between calls.
        MARKER.lastIndex = 0;
    };

    walk(root);

    for (const node of pending) {
        const fragment = document.createDocumentFragment();
        const text = node.textContent;
        let cursor = 0;

        MARKER.lastIndex = 0;

        for (let match; (match = MARKER.exec(text)) !== null;) {
            const ids = match[1].split(',').map((id) => id.trim());
            const resolved = ids.map((id) => index.get(id)).filter(Boolean);

            // All or nothing: a half-resolved group would silently drop an
            // attribution the writer meant to make.
            if (resolved.length !== ids.length) {
                continue;
            }

            // The chip carries its own leading margin, so the space the writer
            // put before the marker would double it and leave the sentence's
            // full stop stranded.
            const before = text.slice(cursor, match.index).replace(/[ \t]+$/, '');

            fragment.appendChild(document.createTextNode(before));

            for (const group of byDomain(resolved)) {
                fragment.appendChild(
                    chip(document, group.first, group.count - 1)
                );
            }

            cursor = match.index + match[0].length;
        }

        if (cursor === 0) {
            continue;
        }

        fragment.appendChild(document.createTextNode(text.slice(cursor)));
        node.parentNode.replaceChild(fragment, node);
    }
}
