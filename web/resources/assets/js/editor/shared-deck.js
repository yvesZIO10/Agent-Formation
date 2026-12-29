/**
 * A presentation several people change at once, and the HTML that keeps it. Pure: the browser and a server without one run
 * the same file.
 *
 * - Shared: a Yjs document, one node by slide and one by element, so two people changing two elements both keep their work.
 * - Kept: the text of the slides as plain HTML, which anything can read, then the design in one hidden attribute. When the
 *   text is changed without the editor (by an AI, for instance), `redrawDeck` puts its words in the slides, whose look stays.
 */
import * as Y from 'yjs';
import {
    SLIDE_H, createSlideFromLayout, digest, escapeHtml, makeId, markdownChunkToSlides, normalizeDeck,
    normalizeSceneElement, parseDeck, readBars, serializeDeck, slideItems, splitDeckBlock, stripHtmlTags, textLinesToHtml,
} from './slide-deck.js';
import { applyBrandKitToElements, buildBrandKitSnapshot } from './visuals/visual-brand-kit.js';

const FIELD = 'default';
export const LOCAL = 'deck';

/* ---------------------------------- Shared ---------------------------------- */

const nodes = (parent, name) => parent.toArray().filter((n) => n instanceof Y.XmlElement && n.nodeName === name);
const rootOf = (ydoc) => nodes(ydoc.getXmlFragment(FIELD), 'deck')[0] || null;
const once = (list) => { const seen = new Set(); return list.filter((n) => !seen.has(n.getAttribute('id')) && seen.add(n.getAttribute('id'))); };
const lookOf = ({ elements, id, ...slide }) => JSON.stringify(slide);
const parse = (text) => { try { return JSON.parse(text) || {}; } catch { return {}; } };
const read = new WeakMap();

/** The deck of a shared document. An element nobody changed since the last call is the same object. */
export function readDeck(ydoc) {
    const root = rootOf(ydoc);
    if (!root) return { version: 1, theme: 'minimal', slides: [] };
    const slides = once(nodes(root, 'slide'));
    const deck = normalizeDeck({ theme: root.getAttribute('theme'), slides: slides.map((s) => ({ ...parse(s.getAttribute('look')), id: s.getAttribute('id') })) });
    return {
        ...deck,
        slides: deck.slides.map((slide, n) => ({ ...slide, elements: once(nodes(slides[n], 'element')).map((node, i) => {
            const json = node.getAttribute('data');
            const known = read.get(node);
            if (known?.json === json) return known.el;
            const el = normalizeSceneElement({ ...parse(json), id: node.getAttribute('id') }, i);
            read.set(node, { json, el });
            return el;
        }) })),
    };
}

/** Makes the children of `parent` follow a change from `base` to `next`: what the change did not touch stays as others left it. */
function follow(parent, name, base, next, { make, update }) {
    const at = (id) => { const list = parent.toArray(); return list.findIndex((n) => n.nodeName === name && n.getAttribute('id') === id); };
    const before = new Map(base.map((item) => [item.id, item]));
    const after = new Set(next.map((item) => item.id));
    for (const { id } of base) if (!after.has(id)) for (let i = at(id); i >= 0; i = at(id)) parent.delete(i, 1);
    // Those that stay and changed place: all but the longest run already in order.
    const kept = next.filter((item) => before.has(item.id)).map((item) => item.id);
    const old = base.filter((item) => after.has(item.id)).map((item) => item.id);
    const moved = new Set();
    if (kept.join('\n') !== old.join('\n')) {
        const rank = new Map(old.map((id, i) => [id, i]));
        const run = [];
        kept.forEach((id, i) => {
            let best = { size: 0, from: -1 };
            for (let j = 0; j < i; j += 1) if (rank.get(kept[j]) < rank.get(id) && run[j].size > best.size) best = { size: run[j].size, from: j };
            run[i] = { size: best.size + 1, from: best.from };
        });
        const stay = new Set();
        for (let i = run.reduce((top, r, j) => (r.size > run[top].size ? j : top), 0); i >= 0; i = run[i].from) stay.add(kept[i]);
        for (const id of kept) if (!stay.has(id)) moved.add(id);
    }
    next.forEach((item, i) => {
        const was = before.get(item.id);
        const here = at(item.id);
        // Removed by someone else meanwhile: a change of ours does not bring it back.
        if (was && here < 0) return;
        if (was && !moved.has(item.id)) {
            if (was !== item) update(parent.get(here), was, item);
            return;
        }
        if (here >= 0) parent.delete(here, 1);
        let place = 0;
        for (let j = i - 1; j >= 0; j -= 1) {
            const previous = at(next[j].id);
            if (previous >= 0) { place = previous + 1; break; }
        }
        parent.insert(place, [make(item)]);
    });
}

const elementNode = (el) => {
    const node = new Y.XmlElement('element');
    const { id, ...data } = el;
    node.setAttribute('id', id);
    node.setAttribute('data', JSON.stringify(data));
    return node;
};
const slideNode = (slide) => {
    const node = new Y.XmlElement('slide');
    node.setAttribute('id', slide.id);
    node.setAttribute('look', lookOf(slide));
    node.insert(0, slide.elements.map(elementNode));
    return node;
};

/** Two elements with one id would be one for the others. */
function withOwnIds(deck) {
    const own = (list, prefix) => {
        const seen = new Set();
        return list.map((item) => {
            const id = item.id && !seen.has(item.id) ? item.id : makeId(prefix);
            seen.add(id);
            return id === item.id ? item : { ...item, id };
        });
    };
    return { ...deck, slides: own(deck.slides, 'sld').map((s) => ({ ...s, elements: own(s.elements, 'el') })) };
}

/** Writes in the shared document what changed from `base` (the deck last read) to `next`. */
export function writeDeck(ydoc, next, base = readDeck(ydoc)) {
    const deck = withOwnIds(next);
    ydoc.transact(() => {
        let root = rootOf(ydoc);
        if (!root) {
            root = new Y.XmlElement('deck');
            ydoc.getXmlFragment(FIELD).insert(0, [root]);
        }
        if (root.getAttribute('theme') !== deck.theme && (deck.theme !== base.theme || !root.getAttribute('theme'))) root.setAttribute('theme', deck.theme);
        follow(root, 'slide', base.slides, deck.slides, {
            make: slideNode,
            update: (node, was, slide) => {
                if (lookOf(was) !== lookOf(slide)) node.setAttribute('look', lookOf(slide));
                if (was.elements !== slide.elements) follow(node, 'element', was.elements, slide.elements, {
                    make: elementNode,
                    update: (child, before, el) => {
                        const { id, ...data } = el;
                        const { id: _, ...old } = before;
                        const json = JSON.stringify(data);
                        if (json !== JSON.stringify(old)) child.setAttribute('data', json);
                    },
                });
            },
        });
    }, LOCAL);
}

/** What `SlidesEditor` needs to edit a shared document (its `live` property), and `getHTML` to keep it. */
export function openSharedDeck(ydoc) {
    const content = ydoc.getXmlFragment(FIELD);
    const history = new Y.UndoManager(content, { trackedOrigins: new Set([LOCAL]) });
    return {
        read: () => readDeck(ydoc),
        write: (next, base) => writeDeck(ydoc, next, base),
        subscribe: (run) => {
            const said = (events, tr) => run(tr.origin === LOCAL);
            content.observeDeep(said);
            for (const name of ['stack-item-added', 'stack-item-popped']) history.on(name, run);
            return () => {
                content.unobserveDeep(said);
                for (const name of ['stack-item-added', 'stack-item-popped']) history.off(name, run);
            };
        },
        undo: () => history.undo(),
        redo: () => history.redo(),
        flags: () => ({ canUndo: history.canUndo(), canRedo: history.canRedo() }),
        close: () => history.destroy(),
    };
}

export function sharedFromDeck(deck) {
    const ydoc = new Y.Doc();
    writeDeck(ydoc, deck, { theme: '', slides: [] });
    return ydoc;
}

/** Whether a shared document received from a browser is a presentation and nothing else. `picture(src)`: the addresses it may show. */
export function isSharedDeck(ydoc, picture) {
    const content = ydoc.getXmlFragment(FIELD).toArray();
    if (content.length !== 1 || content[0].nodeName !== 'deck') return false;
    let count = 0;
    const only = (node, names) => Object.entries(node.getAttributes()).every(([k, v]) => names.includes(k) && typeof v === 'string' && !v.includes('\0'));
    const valid = (json) => {
        try {
            let ok = true;
            const value = JSON.parse(json, (key, v) => { if (key === 'src' && v && !(typeof v === 'string' && picture(v))) ok = false; return v; });
            return ok && Boolean(value) && typeof value === 'object' && !Array.isArray(value);
        } catch { return false; }
    };
    const children = (parent, name, check) => parent.toArray().every((n) => (count += 1) <= 20_000 && n instanceof Y.XmlElement && n.nodeName === name && check(n));
    return only(content[0], ['theme']) && children(content[0], 'slide', (slide) => only(slide, ['id', 'look']) && valid(slide.getAttribute('look'))
        && children(slide, 'element', (el) => only(el, ['id', 'data']) && valid(el.getAttribute('data')) && !el.length));
}

/* ----------------------------------- Kept ----------------------------------- */

const BLOCK = /<div data-deck="([^"]*)"><\/div>/;
const unescape = (text) => text.replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

function slideHtml(slide, themeId) {
    return slideItems(slide, { themeId }).map(({ kind, els, md, heading }) => {
        const [el] = els;
        if (kind === 'text') {
            const html = el.html.replace(/<\/?(?:span|mark)\b[^>]*>/g, '');
            return heading ? html.replace(/^\s*<p[^>]*>([\s\S]*?)<\/p>/, '<h2>$1</h2>') : html;
        }
        if (kind === 'image') return `<img src="${escapeHtml(el.src)}" alt="${escapeHtml(el.alt || '')}">`;
        if (kind === 'visual') return `<div data-visual="${escapeHtml(md.replace(/^```visual\s*\n|\n?```\s*$/g, ''))}"></div>`;
        const tag = (r) => (r === 0 && el.headerRow !== false ? 'th' : 'td');
        return `<table><tbody>${el.rows.map((row, r) => `<tr>${row.map((cell) => `<${tag(r)}><p>${escapeHtml(cell)}</p></${tag(r)}>`).join('')}</tr>`).join('')}</tbody></table>`;
    }).join('');
}

/** The text of the slides, one `<hr>` between two, then their design. */
export function deckToHtml(deck) {
    const { json } = splitDeckBlock(serializeDeck(deck));
    return json === null ? '' : `${deck.slides.map((s) => slideHtml(s, deck.theme)).join('<hr>')}<div data-deck="${escapeHtml(json)}"></div>`;
}

/** What `deckToHtml` kept, or null when this HTML has no design yet. */
export function deckFromHtml(html) {
    const found = BLOCK.exec(String(html || ''));
    if (!found) return null;
    const json = parse(unescape(found[1]));
    return Array.isArray(json.slides) ? withOwnIds(normalizeDeck(json)) : null;
}

export const withoutDeck = (html) => String(html || '').replace(new RegExp(BLOCK, 'g'), '');

/** The diagrams of a presentation, as its HTML carries them. */
export const deckDrawings = (deck) => [...deckToHtml(deck).matchAll(/<div data-visual="([^"]*)">/g)].map((m) => unescape(m[1]));

/** The words of a presentation, slide by slide. */
export const deckText = (deck) => deck.slides.map((s) => stripHtmlTags(withoutVisuals(slideHtml(s, deck.theme)))).filter(Boolean).join('\n\n');
const withoutVisuals = (html) => html.replace(/<div data-visual="([^"]*)"><\/div>/g, (_, json) => {
    const { title, items = [], elements } = parse(unescape(json));
    const said = elements?.length ? elements.map((e) => stripHtmlTags(e.html || e.text || '')) : [title, ...items.flatMap((i) => [i.label, i.description])];
    return `<p>${said.filter(Boolean).map(escapeHtml).join('<br>')}</p>`;
});

/* ------------------------------- Drawn from text ------------------------------ */

const BOTTOM = SLIDE_H - 48;
/** The height a text needs, from the mean width of a letter: enough to keep it in its box, a server has the exact one. */
function heightOf(html, width, size) {
    const line = size >= 48 ? 1.12 : size >= 32 ? 1.2 : 1.42;
    const paragraphs = stripHtmlTags(html).split('\n').filter((l) => l.trim());
    return paragraphs.reduce((h, l) => h + Math.max(1, Math.ceil((l.length * size * 0.53) / Math.max(size, width - (/<li>/.test(html) ? size * 1.3 : 0)))) * size * line + size * 0.35, 0);
}

/** Each text and table drawn from a text stays in the slide: its box first takes the free room under it, then its letters get smaller. */
function fit(slide) {
    const elements = slide.elements.map((el) => ({ ...el }));
    const under = (el) => Math.min(BOTTOM, ...elements.filter((o) => o !== el && o.y > el.y && o.x < el.x + el.w && el.x < o.x + o.w).map((o) => o.y - 8));
    for (const el of elements) {
        if (el.type === 'text' && el.html) {
            const inside = el.w - 2 * (el.padding ?? 8);
            const need = (size) => heightOf(el.html, inside, size) + 2 * (el.padding ?? 8);
            if (need(el.fontSize) > el.h && el.valign !== 'bottom') el.h = Math.max(el.h, Math.min(need(el.fontSize), under(el) - el.y));
            while (el.fontSize > 14 && need(el.fontSize) > el.h) el.fontSize -= 1;
        } else if (el.type === 'table' && !el.chart) {
            const need = (size) => el.rows.reduce((h, row) => h + Math.max(...row.map((c) => Math.ceil((c.length * size * 0.55) / Math.max(size, el.w / row.length - 28)))) * size * 1.35 + 20, 0);
            if (need(el.fontSize) > el.h) el.h = Math.max(el.h, Math.min(need(el.fontSize), BOTTOM - el.y));
            while (el.fontSize > 11 && need(el.fontSize) > el.h) el.fontSize -= 1;
        }
    }
    return { ...slide, elements };
}

const kitOf = (brand) => brand && buildBrandKitSnapshot({
    colors: [brand.primary, brand.accent].filter(Boolean).map((hex, i) => ({ hex, role: i ? 'accent' : 'primary' })),
    fonts: [{ role: 'heading', family: brand.headingFont }, { role: 'body', family: brand.bodyFont }].filter((f) => f.family),
});
export { kitOf as brandKitOf };

/** Markdown always has a first row of titles: an empty one says there is none. Values under it are drawn as bars. */
function chartOrTable(el, brand) {
    if (el.type !== 'table' || el.rows.length < 2 || el.rows[0].some((c) => c.trim())) return el;
    const rows = el.rows.slice(1);
    const bars = readBars(rows) && !el.chart ? { chart: true, h: Math.min(el.h, rows.length * 72), stroke: brand?.primary || null } : {};
    return { ...el, rows, headerRow: false, ...bars };
}

/** Slides just drawn from a text: tables of values become bars, texts stay in their box, the colors and fonts are the company's. */
function finish(slide, { brand = null, titleFont = null, titleWeight = null } = {}) {
    const charts = slide.elements.map((el) => chartOrTable(el, brand));
    const kit = kitOf(brand);
    const branded = kit ? applyBrandKitToElements(charts, kit, { id: 'clean', bg: '#ffffff', cardBg: '#ffffff' }) : charts;
    const styled = branded.map((el) => (el.type === 'text' && el.fontFamily === 'heading'
        ? { ...el, ...(titleFont && !kit ? { customFontFamily: titleFont } : {}), ...(titleWeight ? { fontWeight: titleWeight } : {}) } : el));
    return fit({ ...slide, elements: styled });
}

/** One slide has one table or one picture: the others of the same text follow on their own slides. */
function drawChunk(chunk, index, look) {
    const all = (kind) => [...chunk.matchAll(kind)];
    const tables = all(/(?:^\|.*\|[ \t]*$\n?)+/gm);
    const more = [...tables.slice(1), ...all(/^!\[[^\]]*\]\([^)]+\)$/gm).slice(tables.length ? 0 : 1)];
    const slides = markdownChunkToSlides(more.reduce((text, t) => text.replace(t[0], () => ''), chunk), index);
    const heading = /^#{1,3} .+$/m.exec(chunk)?.[0] || '';
    return [...slides, ...more.flatMap((t) => markdownChunkToSlides(`${heading}\n\n${t[0]}`, index + 1))].map((s) => finish(s, look));
}

/** The first design of a presentation that has only a text: one Markdown by slide. */
export function drawDeck(chunks, look = {}) {
    const slides = [];
    for (const chunk of chunks) if (chunk.trim()) slides.push(...drawChunk(chunk, slides.length, look));
    return withOwnIds(normalizeDeck({ theme: 'minimal', slides: slides.length ? slides : [createSlideFromLayout('title')] }));
}

/** A deck whose text was changed elsewhere: `before` and `after`, one Markdown by slide, read from both HTML the same way. */
export function redrawDeck(deck, before, after, look = {}) {
    const chunks = after.filter((c) => c.trim());
    if (!chunks.length) return deck;
    const signed = {
        ...deck,
        slides: deck.slides.map((s, i) => ({ ...s, ...(before[i]?.trim() ? { md: digest(before[i]) } : {}) })),
        md: digest(before.filter((c) => c.trim()).join('\n\n---\n\n')),
    };
    const known = new Map(deck.slides.map((s) => [s.id, s]));
    const next = parseDeck(`${chunks.join('\n\n---\n\n')}\n\n<!-- slides-deck:v1\n${JSON.stringify(signed).replace(/-->/g, '--\\u003e')}\n-->\n`);
    return withOwnIds({ ...next, slides: next.slides.map((s) => {
        const was = known.get(s.id);
        if (!was) return finish(s, look);
        if (JSON.stringify(was.elements) === JSON.stringify(s.elements)) return was;
        const old = new Map(was.elements.map((el) => [el.id, el]));
        // Only what the change wrote may need room.
        const roomy = fit(s);
        return { ...s, elements: s.elements.map((el, i) => (JSON.stringify(old.get(el.id)) === JSON.stringify(el) ? el : chartOrTable(roomy.elements[i], look.brand))) };
    }) });
}
