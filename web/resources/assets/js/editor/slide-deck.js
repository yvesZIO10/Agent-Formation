import { splitSlides } from './slide-split.js';
import { normalizeVisualSpec, parseVisualJson, safeColor, safeElementValues, serializeVisualMarkdown } from './visuals/visual-spec.js';

export const SLIDE_W = 1280;
export const SLIDE_H = 720;

const DECK_OPEN_RE = /\n?<!--[ \t]*slides-deck:v1[ \t]*\n/;
const DECK_CLOSE = '\n-->';
const OUTSIDE_IMAGE_RE = /^!\[([^\]]*)\]\(([^)]+)\)$/;

export const SLIDE_THEMES = {
    minimal: {
        id: 'minimal',
        name: 'Minimal light',
        bg: '#ffffff',
        surface: '#f4f4f5',
        text: '#18181b',
        muted: '#6b7280',
        accent: '#2563eb',
        border: '#e4e4e7',
        headingFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
    },
    editorial: {
        id: 'editorial',
        name: 'Warm editorial',
        bg: '#faf8f4',
        surface: '#f1ede4',
        text: '#1c1917',
        muted: '#78716c',
        accent: '#fa5d19',
        border: '#e5dfd3',
        headingFont: 'var(--font-editorial, "Instrument Serif", Georgia, serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
    },
    dark: {
        id: 'dark',
        name: 'Dark slate',
        bg: '#141417',
        surface: '#222228',
        text: '#f4f4f5',
        muted: '#a1a1aa',
        accent: '#fa5d19',
        border: '#2e2e36',
        headingFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
    },
    executive: {
        id: 'executive',
        name: 'Executive navy',
        bg: '#ffffff',
        surface: '#eff6ff',
        text: '#0f172a',
        muted: '#475569',
        accent: '#1d4ed8',
        border: '#cbd5e1',
        headingFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
    },
    sage: {
        id: 'sage',
        name: 'Sage studio',
        bg: '#f4f7f5',
        surface: '#e6efe9',
        text: '#143326',
        muted: '#4b6358',
        accent: '#15803d',
        border: '#d1e0d7',
        headingFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
    },
};

export const SLIDE_BG_SWATCHES = [
    null,
    '#ffffff',
    '#faf8f4',
    '#f4f4f5',
    '#eff6ff',
    '#f4f7f5',
    '#fef3c7',
    '#141417',
    '#0f172a',
    '#1c1917',
];

export const ELEMENT_COLOR_SWATCHES = [
    null,
    '#18181b',
    '#6b7280',
    '#ffffff',
    '#fa5d19',
    '#2563eb',
    '#16a34a',
    '#d97706',
    '#dc2626',
    '#7c3aed',
];

export const SHAPE_FILL_SWATCHES = [
    'transparent',
    '#f4f4f5',
    '#e4e4e7',
    '#dbeafe',
    '#ffedd5',
    '#dcfce7',
    '#fef3c7',
    '#fee2e2',
    '#2563eb',
    '#fa5d19',
    '#18181b',
];

export const STARTER_LAYOUT_KEYS = ['title', 'bullets', 'image-caption', 'blank'];
export const ALL_LAYOUT_KEYS = ['title', 'title-body', 'bullets', 'two-columns', 'image-caption', 'blank'];

let uidCounter = 1;
export function makeId(prefix = 'el') {
    uidCounter += 1;
    return `${prefix}_${Date.now().toString(36)}_${uidCounter.toString(36)}`;
}

export function getTheme(themeId) {
    return SLIDE_THEMES[themeId] || SLIDE_THEMES.minimal;
}

export function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

export function stripHtmlTags(html) {
    return String(html || '')
        .replace(/<\/(p|div|li|h[1-6]|tr)>/gi, '\n')
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<[^>]+>/g, '')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#39;/gi, "'")
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

export function isRichHtmlEmpty(html) {
    return stripHtmlTags(html).trim().length === 0;
}

const SAFE_TAGS = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'code', 'mark', 'span', 'a', 'ul', 'ol', 'li', 'sub', 'sup']);
const DROPPED_WITH_CONTENT_RE = /<(script|style|iframe|object|embed|form|template|noscript|textarea|title|svg|math)\b[\s\S]*?(?:<\/\1\s*>|$)/gi;
const HTML_TOKEN_RE = /<!--[\s\S]*?(?:-->|$)|<(\/?)([a-zA-Z][a-zA-Z0-9]*)((?:"[^"]*"|'[^']*'|[^"'<>])*)>|<|[^<]+/g;

/** The address of a link once its entities are read, or null when it is not one a slide may open. */
function safeHref(attrs) {
    const m = String(attrs || '').match(/(?:^|[\s"'/])href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'>]+))/i);
    if (!m) return null;
    const url = (m[1] ?? m[2] ?? m[3] ?? '')
        .replace(/&#x([0-9a-f]+);?/gi, (_, h) => String.fromCodePoint(Math.min(parseInt(h, 16), 0x10ffff)))
        .replace(/&#(\d+);?/g, (_, d) => String.fromCodePoint(Math.min(Number(d), 0x10ffff)))
        .replace(/&quot;/gi, '"')
        .replace(/&amp;/gi, '&')
        // eslint-disable-next-line no-control-regex
        .replace(/[\u0000-\u0020]/g, '');
    return /^(https?:\/\/|mailto:|tel:|\/(?![/\\])|#)/i.test(url) ? url : null;
}

/**
 * Allowlist sanitizer of the text of a slide (reading, PDF print, SVG). A presentation can be written by anyone invited
 * to edit it: no markup of the source is copied. The allowed tags are written again without their attributes, a link
 * keeps its address when it is a safe one, and any other `<` is shown as text.
 */
export function sanitizeSlideHtml(html) {
    return String(html || '')
        .replace(DROPPED_WITH_CONTENT_RE, '')
        .replace(HTML_TOKEN_RE, (token, closing, name, attrs) => {
            if (token === '<') return '&lt;';
            if (name === undefined) return token.startsWith('<') ? '' : token;
            const tag = name.toLowerCase();
            if (!SAFE_TAGS.has(tag)) return '';
            if (closing) return tag === 'br' ? '' : `</${tag}>`;
            if (tag !== 'a') return `<${tag}>`;
            const href = safeHref(attrs);
            return href === null ? '<a>' : `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer">`;
        });
}

/** Convert simple inline Markdown (`**bold**`, `*italic*`, `` `code` ``, `[text](url)`) to safe HTML. */
function inlineMdToHtml(line) {
    const escaped = [];
    let s = escapeHtml(String(line ?? '').replace(/\\([\\`*_{}[\]()#+\-.!|~>])/g, (_, c) => {
        escaped.push(c);
        return `\u0001${escaped.length - 1}\u0002`;
    }));
    s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
    s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    s = s.replace(/__([^_]+)__/g, '<strong>$1</strong>');
    s = s.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    s = s.replace(/~~([^~]+)~~/g, '<s>$1</s>');
    s = s.replace(/\[([^\]]+)\]\(([^)]+)\)/g, (_, label, url) => {
        const safeUrl = /^(https?:\/\/|mailto:|\/|#)/i.test(url.trim()) ? url.trim() : '#';
        return `<a href="${escapeHtml(safeUrl)}" target="_blank" rel="noreferrer">${label}</a>`;
    });
    // eslint-disable-next-line no-control-regex
    return s.replace(/\u0001(\d+)\u0002/g, (_, n) => escapeHtml(escaped[Number(n)]));
}

/** Convert plain text or simple markdown paragraphs/lists to clean HTML for a text box. */
export function textLinesToHtml(lines, { asBullets = false } = {}) {
    const clean = (Array.isArray(lines) ? lines : String(lines || '').split('\n'))
        .map((l) => String(l || '').trimEnd())
        .filter(Boolean);
    if (!clean.length) return '';

    if (asBullets) {
        const items = clean.map((l) => l.trim().replace(/^([-*+]|\d+\.)\s+/, '').trim()).filter(Boolean);
        return items.length ? `<ul>${items.map((it) => `<li><p>${inlineMdToHtml(it)}</p></li>`).join('')}</ul>` : '';
    }

    const blocks = [];
    // The open lists, the outer one first: an item set further to the right than the last one opens a list inside it.
    const open = [];
    const close = (depth) => {
        while (open.length > depth) {
            const list = open.pop();
            const html = `<${list.type}>${list.items.map((it) => `<li>${it}</li>`).join('')}</${list.type}>`;
            if (open.length) {
                const outer = open[open.length - 1].items;
                outer[outer.length - 1] += html;
            } else {
                blocks.push(html);
            }
        }
    };

    for (const line of clean) {
        const item = line.match(/^(\s*)([-*+]|\d+\.)\s+(.*)$/);
        if (!item) {
            close(0);
            blocks.push(`<p>${inlineMdToHtml(line.trim().replace(/^#{1,6}\s+/, ''))}</p>`);
            continue;
        }
        const indent = item[1].length;
        const type = /\d/.test(item[2]) ? 'ol' : 'ul';
        while (open.length > 1 && indent < open[open.length - 1].indent) close(open.length - 1);
        const list = open[open.length - 1];
        if (!list || indent > list.indent + 1) {
            open.push({ type, indent, items: [] });
        } else if (list.type !== type) {
            close(open.length - 1);
            open.push({ type, indent, items: [] });
        }
        open[open.length - 1].items.push(`<p>${inlineMdToHtml(item[3])}</p>`);
    }
    close(0);
    return blocks.join('');
}

export function createTextElement(overrides = {}) {
    return {
        id: makeId('txt'),
        type: 'text',
        slot: null,
        groupId: null,
        subGroupId: null,
        x: 96,
        y: 200,
        w: 560,
        h: 120,
        zIndex: 1,
        html: '',
        placeholder: 'Texte…',
        fontSize: 24,
        fontWeight: '400',
        fontFamily: 'body',
        customFontFamily: null,
        tone: 'primary',
        color: null,
        align: 'left',
        valign: 'top',
        bgColor: null,
        borderRadius: 0,
        padding: 12,
        ...overrides,
    };
}

export function createImageElement(overrides = {}) {
    return {
        id: makeId('img'),
        type: 'image',
        slot: null,
        groupId: null,
        subGroupId: null,
        x: 240,
        y: 88,
        w: 800,
        h: 480,
        zIndex: 1,
        src: '',
        alt: '',
        fit: 'cover',
        borderRadius: 12,
        ...overrides,
    };
}

export function createShapeElement(shape = 'rounded', overrides = {}) {
    const isLine = shape === 'line' || shape === 'arrow';
    return {
        id: makeId('shp'),
        type: 'shape',
        slot: null,
        groupId: null,
        subGroupId: null,
        shape,
        x: isLine ? 240 : 440,
        y: isLine ? 340 : 220,
        w: isLine ? 420 : 280,
        h: isLine ? 32 : 180,
        zIndex: 1,
        fill: isLine ? 'transparent' : '#dbeafe',
        stroke: isLine ? '#2563eb' : '#93c5fd',
        strokeWidth: isLine ? 4 : 2,
        opacity: 1,
        borderRadius: shape === 'pill' ? 999 : shape === 'rect' ? 0 : 16,
        sketch: false,
        icon: null,
        iconSide: 'top',
        iconColor: null,
        badge: '',
        badgeColor: null,
        text: '',
        subtitle: '',
        textColor: null,
        fontSize: 22,
        subtitleSize: 15,
        fontFamily: 'body',
        customFontFamily: null,
        ...overrides,
    };
}

export function createIconElement(icon = 'sparkles', overrides = {}) {
    return {
        id: makeId('icn'),
        type: 'icon',
        slot: null,
        groupId: null,
        subGroupId: null,
        icon: typeof icon === 'string' && icon ? icon : 'sparkles',
        x: 580,
        y: 300,
        w: 44,
        h: 44,
        zIndex: 1,
        color: '#1f2328',
        strokeWidth: 1.9,
        opacity: 1,
        ...overrides,
    };
}

export function createConnectorElement(overrides = {}) {
    return {
        id: makeId('con'),
        type: 'connector',
        slot: null,
        groupId: null,
        subGroupId: null,
        fromId: null,
        fromPort: 'auto',
        toId: null,
        toPort: 'auto',
        x1: 240,
        y1: 320,
        x2: 520,
        y2: 320,
        curve: 'curved',
        stroke: '#3f3f46',
        strokeWidth: 2.2,
        dashed: false,
        arrowEnd: true,
        arrowStart: false,
        sketch: true,
        label: '',
        zIndex: 1,
        ...overrides,
    };
}

export function createFreehandElement(overrides = {}) {
    return {
        id: makeId('ink'),
        type: 'freehand',
        slot: null,
        groupId: null,
        subGroupId: null,
        x: 200,
        y: 200,
        w: 180,
        h: 90,
        zIndex: 1,
        points: [[0.05, 0.5], [0.5, 0.2], [0.95, 0.7]],
        stroke: '#1f2328',
        strokeWidth: 3.5,
        opacity: 1,
        highlighter: false,
        ...overrides,
    };
}

export function createTableElement(rows = 3, cols = 3, overrides = {}) {
    const grid = Array.from({ length: rows }, (_, r) =>
        Array.from({ length: cols }, (_, c) => (r === 0 ? `Colonne ${c + 1}` : '')),
    );
    return {
        id: makeId('tbl'),
        type: 'table',
        slot: null,
        groupId: null,
        x: 104,
        y: 190,
        w: 1072,
        h: 340,
        zIndex: 1,
        rows: grid,
        headerRow: true,
        fontSize: 20,
        ...overrides,
    };
}

/** The values of a table of two columns, « name, number », to draw as bars. Null when one cannot be read or units differ. */
export function readBars(rows) {
    const bars = (rows || []).map((row) => {
        const m = row.length === 2 && /^(\d[\d \u00a0\u202f]*(?:[.,]\d+)?)[ \u00a0\u202f]*(\D*)$/.exec(String(row[1]).trim());
        return m && { label: String(row[0]).trim(), text: String(row[1]).trim(), unit: m[2].trim(), value: Number(m[1].replace(/[ \u00a0\u202f]/g, '').replace(',', '.')) };
    });
    return bars.length > 1 && bars.every((b) => b && b.unit === bars[0].unit) ? bars : null;
}

/** Where a table shown as bars draws them, in its own box; null when it has to stay a table. */
export function barsLayout(el) {
    const bars = el.chart ? readBars(el.headerRow === false ? el.rows : el.rows.slice(1)) : null;
    if (!bars) return null;
    const step = el.h / bars.length;
    const size = Math.min(el.fontSize || 20, step * 0.62);
    const longest = (key) => Math.max(...bars.map((b) => b[key].length)) * size * 0.56 + 16;
    const label = Math.min(el.w * 0.42, longest('label'));
    const room = Math.max(20, el.w - label - Math.min(el.w * 0.3, longest('text')));
    const top = Math.max(...bars.map((b) => b.value)) || 1;
    return bars.map((b, i) => ({ ...b, size, x: label, w: Math.max(2, (room * b.value) / top), y: i * step + step * 0.2, h: step * 0.6 }));
}

/** Those bars as HTML: the editor and the printed page show the same. */
export function barsHtml(el, theme) {
    const text = 'position:absolute;white-space:nowrap;display:flex;align-items:center;';
    return (barsLayout(el) || []).map((b) => `<div style="${text}left:0;width:${b.x - 12}px;top:${b.y}px;height:${b.h}px;font-size:${b.size}px;overflow:hidden;">${escapeHtml(b.label)}</div>`
        + `<div style="position:absolute;left:${b.x}px;top:${b.y}px;width:${b.w}px;height:${b.h}px;border-radius:4px;background:${escapeHtml(el.stroke || theme.accent)};"></div>`
        + `<div style="${text}left:${b.x + b.w + 10}px;top:${b.y}px;height:${b.h}px;font-size:${b.size}px;font-weight:600;">${escapeHtml(b.text)}</div>`).join('');
}

export function createVisualElement(spec, overrides = {}) {
    return {
        id: makeId('vis'),
        type: 'visual',
        slot: null,
        groupId: null,
        x: 80,
        y: 45,
        w: 1120,
        h: 630,
        zIndex: 1,
        spec: normalizeVisualSpec(spec),
        ...overrides,
    };
}

/** Build a fresh slide populated with positioned elements matching one of Claude Slides' 6 layouts. */
export function createSlideFromLayout(layout = 'title', seed = {}) {
    const id = seed.id || makeId('sld');
    const bg = seed.bg ?? null;
    const notes = seed.notes ?? '';

    switch (layout) {
        case 'title':
            return {
                id,
                layout: 'title',
                bg,
                notes,
                elements: [
                    createTextElement({
                        slot: 'title',
                        x: 96,
                        y: 232,
                        w: 1088,
                        h: 136,
                        zIndex: 1,
                        html: seed.titleHtml ?? '',
                        placeholder: 'Titre de la présentation',
                        fontSize: 64,
                        fontWeight: '700',
                        fontFamily: 'heading',
                        tone: 'primary',
                        align: 'left',
                        valign: 'bottom',
                        padding: 8,
                    }),
                    createTextElement({
                        slot: 'subtitle',
                        x: 96,
                        y: 376,
                        w: 980,
                        h: 96,
                        zIndex: 2,
                        html: seed.subtitleHtml ?? '',
                        placeholder: 'Un sous-titre en une ligne pour présenter le sujet.',
                        fontSize: 26,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'muted',
                        align: 'left',
                        valign: 'top',
                        padding: 8,
                    }),
                ],
            };

        case 'title-body':
            return {
                id,
                layout: 'title-body',
                bg,
                notes,
                elements: [
                    createTextElement({
                        slot: 'heading',
                        x: 84,
                        y: 64,
                        w: 1112,
                        h: 92,
                        zIndex: 1,
                        html: seed.headingHtml ?? '',
                        placeholder: 'Titre de la diapositive',
                        fontSize: 44,
                        fontWeight: '700',
                        fontFamily: 'heading',
                        tone: 'primary',
                        align: 'left',
                        valign: 'middle',
                        padding: 8,
                    }),
                    createTextElement({
                        slot: 'body',
                        x: 84,
                        y: 176,
                        w: 1112,
                        h: 468,
                        zIndex: 2,
                        html: seed.bodyHtml ?? '',
                        placeholder: 'Développez votre idée principale ici…',
                        fontSize: 25,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'primary',
                        align: 'left',
                        valign: 'top',
                        padding: 8,
                    }),
                ],
            };

        case 'bullets':
            return {
                id,
                layout: 'bullets',
                bg,
                notes,
                elements: [
                    createTextElement({
                        slot: 'heading',
                        x: 84,
                        y: 64,
                        w: 1112,
                        h: 92,
                        zIndex: 1,
                        html: seed.headingHtml ?? '',
                        placeholder: 'Points clés',
                        fontSize: 44,
                        fontWeight: '700',
                        fontFamily: 'heading',
                        tone: 'primary',
                        align: 'left',
                        valign: 'middle',
                        padding: 8,
                    }),
                    createTextElement({
                        slot: 'body',
                        x: 84,
                        y: 176,
                        w: 1112,
                        h: 468,
                        zIndex: 2,
                        html: seed.bulletsHtml ?? '<ul><li><p>Premier point clé</p></li><li><p>Deuxième point clé</p></li><li><p>Troisième point clé</p></li></ul>',
                        placeholder: '• Premier point',
                        fontSize: 26,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'primary',
                        align: 'left',
                        valign: 'top',
                        padding: 8,
                    }),
                ],
            };

        case 'two-columns':
            return {
                id,
                layout: 'two-columns',
                bg,
                notes,
                elements: [
                    createTextElement({
                        slot: 'heading',
                        x: 84,
                        y: 64,
                        w: 1112,
                        h: 92,
                        zIndex: 1,
                        html: seed.headingHtml ?? '',
                        placeholder: 'Titre de la comparaison',
                        fontSize: 44,
                        fontWeight: '700',
                        fontFamily: 'heading',
                        tone: 'primary',
                        align: 'left',
                        valign: 'middle',
                        padding: 8,
                    }),
                    createTextElement({
                        slot: 'col-left',
                        x: 84,
                        y: 180,
                        w: 532,
                        h: 460,
                        zIndex: 2,
                        html: seed.leftHtml ?? '',
                        placeholder: 'Colonne de gauche…',
                        fontSize: 23,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'primary',
                        align: 'left',
                        valign: 'top',
                        padding: 12,
                    }),
                    createTextElement({
                        slot: 'col-right',
                        x: 664,
                        y: 180,
                        w: 532,
                        h: 460,
                        zIndex: 3,
                        html: seed.rightHtml ?? '',
                        placeholder: 'Colonne de droite…',
                        fontSize: 23,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'primary',
                        align: 'left',
                        valign: 'top',
                        padding: 12,
                    }),
                ],
            };

        case 'image-caption':
            return {
                id,
                layout: 'image-caption',
                bg,
                notes,
                elements: [
                    createImageElement({
                        slot: 'image',
                        x: 208,
                        y: 68,
                        w: 864,
                        h: 504,
                        zIndex: 1,
                        src: seed.imageSrc ?? '',
                        alt: seed.imageAlt ?? '',
                        fit: seed.imageFit ?? 'cover',
                        borderRadius: 12,
                    }),
                    createTextElement({
                        slot: 'caption',
                        x: 160,
                        y: 592,
                        w: 960,
                        h: 72,
                        zIndex: 2,
                        html: seed.captionHtml ?? '',
                        placeholder: 'Légende de l’image',
                        fontSize: 22,
                        fontWeight: '400',
                        fontFamily: 'body',
                        tone: 'muted',
                        align: 'center',
                        valign: 'middle',
                        padding: 8,
                    }),
                ],
            };

        case 'blank':
        default:
            return {
                id,
                layout: 'blank',
                bg,
                notes,
                elements: [],
            };
    }
}

/**
 * Intelligently switch a slide's layout while preserving existing user text and images.
 * Extra non-slot shapes/tables are preserved on top when switching between non-blank layouts.
 */
export function applyLayoutToSlide(slide, nextLayout) {
    if (!slide) return createSlideFromLayout(nextLayout);
    if (nextLayout === 'blank') {
        // Keep only non-empty non-slot custom elements, or make truly blank if all elements are slot placeholders.
        const custom = slide.elements.filter((el) => !el.slot);
        return {
            ...slide,
            layout: 'blank',
            elements: custom,
        };
    }

    // Keep diagram-member elements (shapes, icons, connectors, freehand, AND grouped card text boxes) intact as extras
    const isDiagramMember = (el) => (
        el.type === 'shape'
        || el.type === 'icon'
        || el.type === 'connector'
        || el.type === 'freehand'
        || el.type === 'table'
        || el.type === 'visual'
        || (el.type === 'text' && !el.slot && (Boolean(el.groupId) || Boolean(el.subGroupId)))
    );
    const texts = slide.elements.filter((el) => el.type === 'text' && !isDiagramMember(el));
    const images = slide.elements.filter((el) => el.type === 'image');
    const extras = slide.elements.filter(isDiagramMember);

    const bySlot = (slot) => texts.find((t) => t.slot === slot);
    const primaryTitle = bySlot('title') || bySlot('heading') || texts[0] || null;
    const otherTexts = texts.filter((t) => t !== primaryTitle);
    const bodyText = bySlot('body') || bySlot('subtitle') || bySlot('caption') || otherTexts[0] || null;
    const leftText = bySlot('col-left') || bodyText || null;
    const rightText = bySlot('col-right') || otherTexts.find((t) => t !== leftText) || null;
    const primaryImage = images.find((i) => i.slot === 'image') || images[0] || null;
    // The pictures the new layout has no box for stay; the one of « image-caption » goes to the right, off the text.
    const pictures = images
        .filter((el) => el.src && !(nextLayout === 'image-caption' && el === primaryImage))
        .map((el) => (el.slot === 'image' ? { ...el, slot: null, x: 644, y: 176, w: 552, h: 460, fit: 'contain' } : el));

    const used = new Set();
    const nonEmptyHtml = (el) => {
        if (!el || isRichHtmlEmpty(el.html)) return '';
        used.add(el);
        return el.html;
    };

    let next;
    if (nextLayout === 'title') {
        next = createSlideFromLayout('title', {
            id: slide.id,
            bg: slide.bg,
            notes: slide.notes,
            titleHtml: nonEmptyHtml(primaryTitle),
            subtitleHtml: nonEmptyHtml(bodyText),
        });
    } else if (nextLayout === 'title-body') {
        next = createSlideFromLayout('title-body', {
            id: slide.id,
            bg: slide.bg,
            notes: slide.notes,
            headingHtml: nonEmptyHtml(primaryTitle),
            bodyHtml: nonEmptyHtml(bodyText),
        });
    } else if (nextLayout === 'bullets') {
        const rawBody = nonEmptyHtml(bodyText);
        const bulletsHtml = rawBody
            ? (rawBody.includes('<ul') || rawBody.includes('<ol')
                ? rawBody
                : textLinesToHtml(stripHtmlTags(rawBody).split('\n'), { asBullets: true }))
            : undefined;
        next = createSlideFromLayout('bullets', {
            id: slide.id,
            bg: slide.bg,
            notes: slide.notes,
            headingHtml: nonEmptyHtml(primaryTitle),
            bulletsHtml,
        });
    } else if (nextLayout === 'two-columns') {
        let leftHtml = nonEmptyHtml(leftText);
        let rightHtml = nonEmptyHtml(rightText);
        if (leftHtml && !rightHtml && !pictures.length) {
            const plain = stripHtmlTags(leftHtml).split('\n').filter(Boolean);
            if (plain.length >= 2) {
                const mid = Math.ceil(plain.length / 2);
                leftHtml = textLinesToHtml(plain.slice(0, mid));
                rightHtml = textLinesToHtml(plain.slice(mid));
            }
        }
        next = createSlideFromLayout('two-columns', {
            id: slide.id,
            bg: slide.bg,
            notes: slide.notes,
            headingHtml: nonEmptyHtml(primaryTitle),
            leftHtml,
            rightHtml,
        });
        if (pictures.length && !rightHtml) next.elements = next.elements.filter((el) => el.slot !== 'col-right');
    } else if (nextLayout === 'image-caption') {
        next = createSlideFromLayout('image-caption', {
            id: slide.id,
            bg: slide.bg,
            notes: slide.notes,
            imageSrc: primaryImage?.src || '',
            imageAlt: primaryImage?.alt || '',
            imageFit: primaryImage?.fit || 'cover',
            captionHtml: nonEmptyHtml(bySlot('caption')) || nonEmptyHtml(bodyText) || nonEmptyHtml(primaryTitle),
        });
    } else {
        next = createSlideFromLayout(nextLayout, { id: slide.id, bg: slide.bg, notes: slide.notes });
    }

    // A text the new layout has no box for goes on in the last one.
    const left = texts.filter((el) => !used.has(el) && !isRichHtmlEmpty(el.html));
    const lastText = next.elements.findLast((el) => el.type === 'text');
    if (left.length && lastText) {
        const parts = [lastText.html, ...left.filter((el) => el !== primaryTitle).map((el) => el.html)].filter((html) => !isRichHtmlEmpty(html));
        lastText.html = [...(left.includes(primaryTitle) ? [primaryTitle.html] : []), ...parts].join('');
    }
    for (const box of next.elements.filter((el) => el.type === 'text')) {
        const beside = pictures.find((el) => el.x > box.x + 240 && el.x < box.x + box.w && el.y < box.y + box.h && box.y < el.y + el.h);
        if (beside) box.w = beside.x - box.x - 24;
    }
    extras.push(...pictures);

    if (extras.length > 0) {
        const baseZ = next.elements.length;
        next.elements = [
            ...next.elements,
            ...extras.map((el, idx) => ({ ...el, zIndex: baseZ + idx + 1 })),
        ];
    }
    return next;
}

/**
 * The readable Markdown of a presentation and its design, apart. The design is found wherever it stands: text written
 * after it is text, not the loss of the design.
 */
export function splitDeckBlock(raw) {
    let text = String(raw || '').replace(/\r\n/g, '\n');
    let json = null;
    for (let open = text.match(DECK_OPEN_RE); open; open = text.match(DECK_OPEN_RE)) {
        const start = open.index + open[0].length;
        const end = text.indexOf(DECK_CLOSE, start);
        json = text.slice(start, end < 0 ? undefined : end);
        const after = end < 0 ? '' : text.slice(end + DECK_CLOSE.length).replace(/^[ \t]*\n/, '');
        text = `${text.slice(0, open.index).trimEnd()}${after.trim() ? `\n\n${after}` : ''}`;
    }
    return { markdown: text.trimEnd(), json };
}

/** Remove the embedded `<!-- slides-deck:v1 ... -->` metadata block from Markdown text. */
export function stripSlideDeckBlock(raw) {
    return splitDeckBlock(raw).markdown;
}

/** The text as edited in the page, still carrying the design of its slides: going back to slides finds it again. */
export function withDeckOf(markdown, previous) {
    const { json } = splitDeckBlock(previous);
    const text = stripSlideDeckBlock(markdown);
    return json === null || !text.trim() ? text : `${text}\n\n<!-- slides-deck:v1\n${json}\n-->\n`;
}

/** Parse a Markdown table block into a 2D array of cell strings. */
export function parseMarkdownTable(lines) {
    const parseRow = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split(/(?<!\\)\|/).map((c) => c.trim().replace(/\\\|/g, '|'));
    const rows = [];
    for (let i = 0; i < lines.length; i += 1) {
        if (i === 1 && /^\s*\|?[\s:-]+(?:\|[\s:-]+)*\|?\s*$/.test(lines[i])) {
            continue;
        }
        rows.push(parseRow(lines[i]));
    }
    const maxCols = Math.max(1, ...rows.map((r) => r.length));
    return rows.map((r) => [...r, ...Array(Math.max(0, maxCols - r.length)).fill('')]);
}

const VISUAL_FENCE_RE = /```visual\s*\n([\s\S]*?)```/g;

function visualCanvasDims(aspectRatio = '16:9') {
    if (aspectRatio === '4:3') return { width: 1000, height: 750 };
    if (aspectRatio === '1:1') return { width: 840, height: 840 };
    return { width: 1120, height: 630 };
}

function isDarkHexColor(hex) {
    if (typeof hex !== 'string') return false;
    const clean = hex.trim().replace(/^#/, '');
    if (!/^[0-9a-f]{3}$|^[0-9a-f]{6}$/i.test(clean)) return false;
    const full = clean.length === 3 ? clean.split('').map((c) => c + c).join('') : clean;
    const r = parseInt(full.slice(0, 2), 16) / 255;
    const g = parseInt(full.slice(2, 4), 16) / 255;
    const b = parseInt(full.slice(4, 6), 16) / 255;
    return (0.2126 * r + 0.7152 * g + 0.0722 * b) < 0.35;
}

/**
 * Uniformly scale a set of DesignCanvas elements from a source stage (`srcW × srcH`) into a destination
 * stage (`dstW × dstH`) while preserving connector bindings (`fromId`/`toId`) and 2-level group hierarchy.
 */
function scaleSceneElementsBetweenStages(elements, srcW, srcH, dstW, dstH, { forceGroupId = null, remapIds = false } = {}) {
    if (!Array.isArray(elements) || elements.length === 0) return [];
    const ratio = Math.min(dstW / srcW, dstH / srcH);
    const ox = (dstW - srcW * ratio) / 2;
    const oy = (dstH - srcH * ratio) / 2;

    const idMap = new Map();
    const grpMap = new Map();
    const subMap = new Map();
    if (remapIds) {
        for (const el of elements) {
            idMap.set(el.id, makeId((el.type || 'el').slice(0, 3)));
            if (el.groupId && !grpMap.has(el.groupId)) grpMap.set(el.groupId, makeId('grp'));
            if (el.subGroupId && !subMap.has(el.subGroupId)) subMap.set(el.subGroupId, makeId('card'));
        }
    }

    const sx = (v) => Math.round(ox + (Number(v) || 0) * ratio);
    const sy = (v) => Math.round(oy + (Number(v) || 0) * ratio);
    const sd = (v, min = 12) => Math.max(min, Math.round((Number(v) || 0) * ratio));

    return elements.map((raw, idx) => {
        const el = normalizeSceneElement(raw, idx);
        const nextId = remapIds ? idMap.get(el.id) : el.id;
        let nextGroupId;
        let nextSubGroupId;
        if (forceGroupId !== null) {
            nextGroupId = forceGroupId;
            const prevSub = el.subGroupId ? (remapIds ? subMap.get(el.subGroupId) : el.subGroupId) : null;
            const prevGrp = el.groupId ? (remapIds ? grpMap.get(el.groupId) : el.groupId) : null;
            nextSubGroupId = prevSub || prevGrp || null;
        } else {
            nextGroupId = el.groupId ? (remapIds ? grpMap.get(el.groupId) : el.groupId) : null;
            nextSubGroupId = el.subGroupId ? (remapIds ? subMap.get(el.subGroupId) : el.subGroupId) : null;
        }

        const common = {
            ...el,
            id: nextId,
            slot: null,
            groupId: nextGroupId,
            subGroupId: nextSubGroupId,
        };

        if (el.type === 'connector') {
            return {
                ...common,
                fromId: el.fromId ? (remapIds ? (idMap.get(el.fromId) || null) : el.fromId) : null,
                toId: el.toId ? (remapIds ? (idMap.get(el.toId) || null) : el.toId) : null,
                x1: sx(el.x1),
                y1: sy(el.y1),
                x2: sx(el.x2),
                y2: sy(el.y2),
                strokeWidth: Math.max(1.2, Math.round((el.strokeWidth || 2.2) * ratio * 10) / 10),
            };
        }

        const out = {
            ...common,
            x: sx(el.x),
            y: sy(el.y),
            w: sd(el.w, el.type === 'icon' ? 14 : 18),
            h: sd(el.h, el.type === 'icon' ? 14 : 18),
        };
        if (el.type === 'text') {
            out.fontSize = Math.max(12, Math.round((el.fontSize || 24) * ratio));
            out.padding = Math.max(2, Math.round((el.padding ?? 8) * ratio));
        } else if (el.type === 'shape') {
            out.fontSize = Math.max(10, Math.round((el.fontSize || 20) * ratio));
            out.subtitleSize = Math.max(10, Math.round((el.subtitleSize || 14) * ratio));
            out.strokeWidth = Math.max(0, Math.round((el.strokeWidth ?? 2) * ratio * 10) / 10);
            if (el.shape !== 'pill' && Number.isFinite(el.borderRadius)) {
                out.borderRadius = Math.round(el.borderRadius * ratio);
            }
        } else if (el.type === 'freehand') {
            out.strokeWidth = Math.max(1, Math.round((el.strokeWidth || 3.5) * ratio * 10) / 10);
        }
        return out;
    });
}

/** Hydrate a ` ```visual ` fenced JSON spec into a full 16:9 native atomic DesignCanvas slide. */
function visualFenceToSlide(rawJson) {
    const spec = parseVisualJson(rawJson);
    const bg = spec.style === 'dark'
        ? '#141417'
        : spec.style === 'blueprint'
            ? '#0f172a'
            : null;

    if (Array.isArray(spec.elements) && spec.elements.length > 0) {
        const dims = visualCanvasDims(spec.aspectRatio || '16:9');
        // Check if elements already share one outer groupId; if not, wrap in a slide diagram group while preserving card subgroups!
        const allGroups = new Set(spec.elements.map((e) => e.groupId).filter(Boolean));
        const needsOuterGroup = spec.elements.length > 1 && !(allGroups.size === 1 && spec.elements.every((e) => e.groupId));
        const scaled = scaleSceneElementsBetweenStages(spec.elements, dims.width, dims.height, SLIDE_W, SLIDE_H, {
            forceGroupId: needsOuterGroup ? makeId('grp') : null,
            remapIds: true,
        });
        return {
            ...createSlideFromLayout('blank', { bg }),
            elements: scaled,
        };
    }

    return {
        ...createSlideFromLayout('blank', { bg }),
        elements: [createVisualElement(spec)],
    };
}

/**
 * A title, three short lines at most and one diagram: one slide, as the assistant counts them. A longer text would leave
 * no room for the diagram, and one already taken apart fills its slide: null for them.
 */
function titleAndVisualToSlide(rawChunk, match) {
    const lines = rawChunk.replace(match[0], '').split('\n').map((l) => l.trim()).filter(Boolean);
    const heading = lines.shift()?.match(/^#{1,3}\s+(.+?)\s*#*$/)?.[1];
    const words = lines.join(' ');
    const drawn = visualFenceToSlide(match[1]);
    const visual = drawn.elements.length === 1 && drawn.elements[0].type === 'visual' ? drawn.elements[0] : null;
    if (!heading || !visual || lines.length > 3 || words.length > 240 || lines.some((l) => /^(#|\||!\[|```)/.test(l))) return null;

    const slide = createSlideFromLayout('title-body', {
        bg: drawn.bg,
        headingHtml: `<p>${inlineMdToHtml(heading)}</p>`,
        bodyHtml: lines.length ? textLinesToHtml(lines) : '',
    });
    const body = slide.elements.find((e) => e.slot === 'body');
    let top = 164;
    if (lines.length) {
        body.y = top;
        body.h = 44 * Math.max(lines.length, Math.ceil(words.length / 90)) + 8;
        top += body.h + 8;
    } else {
        slide.elements = slide.elements.filter((e) => e !== body);
    }
    const h = SLIDE_H - top - 28;
    const w = Math.round((h * 16) / 9);
    slide.elements.push({
        ...visual, x: Math.round((SLIDE_W - w) / 2), y: top, w, h, zIndex: 3,
        // Its title is not said twice.
        ...(visual.spec.title?.trim().toLowerCase() === heading.trim().toLowerCase() ? { spec: { ...visual.spec, title: '' } } : {}),
    });
    return slide;
}

/**
 * Hydrate a Markdown chunk into 1 or more positioned 16:9 slides.
 * Any ` ```visual ` fenced blocks inside a Document are preserved intact as native atomic 16:9 slides
 * (never flattened into raw JSON text!), alongside any surrounding prose slides in exact document order.
 */
export function markdownChunkToSlides(chunk, startIndex = 0) {
    const rawChunk = String(chunk || '').replace(/\r\n/g, '\n');
    const matches = [...rawChunk.matchAll(VISUAL_FENCE_RE)];
    if (matches.length === 0) {
        return [markdownChunkToSlide(rawChunk, startIndex)];
    }

    const together = matches.length === 1 ? titleAndVisualToSlide(rawChunk, matches[0]) : null;
    if (together) return [together];

    const slides = [];
    let cursor = 0;
    let slideIdx = startIndex;

    for (const m of matches) {
        const before = rawChunk.slice(cursor, m.index).trim();
        if (before) {
            slides.push(markdownChunkToSlide(before, slideIdx));
            slideIdx += 1;
        }
        slides.push(visualFenceToSlide(m[1]));
        slideIdx += 1;
        cursor = m.index + m[0].length;
    }

    const after = rawChunk.slice(cursor).trim();
    if (after) {
        slides.push(markdownChunkToSlide(after, slideIdx));
    }

    return slides.length > 0 ? slides : [createSlideFromLayout('blank')];
}

/** Hydrate a single plain Markdown slide string into a true positioned 16:9 Slide object. */
/** A slide added by hand takes the fonts the presentation already wears, and the weight and colour of its titles. */
export function inheritLook(slide, slides) {
    const worn = slides.flatMap((s) => s.elements || []).filter((el) => el.type === 'text' && el.slot && el.customFontFamily);
    const isTitle = (el) => el.fontFamily === 'heading';
    return { ...slide, elements: slide.elements.map((el) => {
        const from = el.type === 'text' && worn.find((other) => isTitle(other) === isTitle(el));
        if (!from) return el;
        return { ...el, customFontFamily: from.customFontFamily, ...(isTitle(el) ? { fontWeight: from.fontWeight, color: from.color } : {}) };
    }) };
}

export function markdownChunkToSlide(chunk, index = 0) {
    const rawChunk = String(chunk || '').replace(/\r\n/g, '\n');
    const visualMatch = rawChunk.match(/```visual\s*\n([\s\S]*?)```/);
    if (visualMatch) {
        const rest = rawChunk.replace(visualMatch[0], '').trim();
        if (!rest) {
            return visualFenceToSlide(visualMatch[1]);
        }
    }

    const lines = rawChunk.split('\n');
    let heading = '';
    const images = [];
    const tableLines = [];
    const bodyLines = [];
    let bulletCount = 0;
    let nonEmptyBodyCount = 0;

    for (let i = 0; i < lines.length; i += 1) {
        const trimmed = lines[i].trim();
        if (!trimmed) continue;

        const hMatch = trimmed.match(/^#{1,3}\s+(.+?)\s*#*$/);
        if (hMatch && !heading && bodyLines.length === 0 && images.length === 0) {
            heading = hMatch[1].trim();
            continue;
        }

        const imgMatch = trimmed.match(OUTSIDE_IMAGE_RE);
        if (imgMatch) {
            const url = imgMatch[2].trim();
            if (/^(\/|https?:\/\/|data:image\/)/i.test(url)) {
                images.push({ alt: imgMatch[1].trim(), src: url });
            }
            continue;
        }

        if (trimmed.startsWith('|') && trimmed.endsWith('|')) {
            tableLines.push(trimmed);
            continue;
        }

        if (/^[-*+]\s+/.test(trimmed) || /^\d+\.\s+/.test(trimmed)) {
            bulletCount += 1;
        }
        nonEmptyBodyCount += 1;
        bodyLines.push(lines[i].trimEnd());
    }

    // 1. Image + caption slide (image with at most 1 short caption/heading)
    if (images.length > 0 && nonEmptyBodyCount + (heading ? 1 : 0) <= 1 && tableLines.length === 0) {
        const caption = bodyLines[0]?.trim() || heading || images[0].alt || '';
        return createSlideFromLayout('image-caption', {
            imageSrc: images[0].src,
            imageAlt: images[0].alt,
            imageFit: 'contain',
            captionHtml: caption ? `<p>${inlineMdToHtml(caption)}</p>` : '',
        });
    }

    // 2. Title slide (opening slide with heading and 0-1 subtitle line, no bullets/images/tables)
    if (index === 0 && heading && bulletCount === 0 && nonEmptyBodyCount <= 1 && images.length === 0 && tableLines.length === 0) {
        return createSlideFromLayout('title', {
            titleHtml: `<p>${inlineMdToHtml(heading)}</p>`,
            subtitleHtml: bodyLines[0] ? `<p>${inlineMdToHtml(bodyLines[0].trim())}</p>` : '',
        });
    }

    // 3. Bullets slide
    if (bulletCount > 0 && images.length === 0 && tableLines.length === 0) {
        return createSlideFromLayout('bullets', {
            headingHtml: heading ? `<p>${inlineMdToHtml(heading)}</p>` : '',
            bulletsHtml: textLinesToHtml(bodyLines),
        });
    }

    // 4. Title + table / Title + image + body / Title + body
    const slide = createSlideFromLayout('title-body', {
        headingHtml: heading ? `<p>${inlineMdToHtml(heading)}</p>` : '',
        bodyHtml: bodyLines.length ? textLinesToHtml(bodyLines) : '',
    });

    if (images.length > 0) {
        const bodyEl = slide.elements.find((e) => e.slot === 'body');
        if (bodyLines.length > 0 && bodyEl) {
            bodyEl.w = 520;
            slide.elements.push(createImageElement({
                x: 644,
                y: 176,
                w: 552,
                h: 460,
                zIndex: 3,
                src: images[0].src,
                alt: images[0].alt,
                fit: 'contain',
            }));
        } else {
            slide.elements = slide.elements.filter((e) => e.slot !== 'body');
            slide.elements.push(createImageElement({
                x: 120,
                y: heading ? 172 : 72,
                w: 1040,
                h: heading ? 488 : 576,
                zIndex: 2,
                src: images[0].src,
                alt: images[0].alt,
                fit: 'contain',
            }));
        }
    }

    if (tableLines.length >= 2) {
        const rows = parseMarkdownTable(tableLines);
        const bodyEl = slide.elements.find((e) => e.slot === 'body');
        if (bodyLines.length === 0 && bodyEl) {
            slide.elements = slide.elements.filter((e) => e !== bodyEl);
            slide.elements.push(createTableElement(rows.length, rows[0].length, {
                x: 84,
                y: heading ? 176 : 84,
                w: 1112,
                h: Math.min(460, Math.max(180, rows.length * 64)),
                zIndex: 3,
                rows,
                headerRow: true,
            }));
        } else {
            if (bodyEl) bodyEl.h = 180;
            slide.elements.push(createTableElement(rows.length, rows[0].length, {
                x: 84,
                y: 372,
                w: 1112,
                h: 280,
                zIndex: 4,
                rows,
                headerRow: true,
            }));
        }
    }

    return slide;
}

/** Normalize a single scene element so both Slides and Atelier Visuel share identical validation. */
export function normalizeSceneElement(source, idx = 0) {
    const el = safeElementValues(source);
    const base = {
        id: typeof el?.id === 'string' && el.id ? el.id : makeId('el'),
        x: Number.isFinite(Number(el?.x)) ? Number(el.x) : 80,
        y: Number.isFinite(Number(el?.y)) ? Number(el.y) : 80,
        w: Math.max(12, Number.isFinite(Number(el?.w)) ? Number(el.w) : 320),
        h: Math.max(12, Number.isFinite(Number(el?.h)) ? Number(el.h) : 80),
        zIndex: Number.isFinite(Number(el?.zIndex)) ? Number(el.zIndex) : idx + 1,
        slot: typeof el?.slot === 'string' ? el.slot : null,
        groupId: typeof el?.groupId === 'string' && el.groupId ? el.groupId : null,
        subGroupId: typeof el?.subGroupId === 'string' && el.subGroupId ? el.subGroupId : null,
    };
    if (el?.type === 'icon') {
        return createIconElement(typeof el.icon === 'string' && el.icon ? el.icon : 'sparkles', {
            ...base,
            color: typeof el.color === 'string' && el.color ? el.color : '#1f2328',
            strokeWidth: Number.isFinite(Number(el.strokeWidth)) ? Math.max(1, Math.min(4, Number(el.strokeWidth))) : 1.9,
            opacity: Number.isFinite(Number(el.opacity)) ? Math.max(0.1, Math.min(1, Number(el.opacity))) : 1,
        });
    }
    if (el?.type === 'image') {
        return createImageElement({
            ...base,
            src: typeof el.src === 'string' ? el.src : '',
            alt: typeof el.alt === 'string' ? el.alt : '',
            fit: el.fit === 'contain' ? 'contain' : 'cover',
            borderRadius: Number.isFinite(Number(el.borderRadius)) ? Number(el.borderRadius) : 12,
        });
    }
    if (el?.type === 'shape') {
        const shapeKind = ['rect', 'rounded', 'ellipse', 'diamond', 'pill', 'line', 'arrow'].includes(el.shape)
            ? el.shape
            : 'rounded';
        return createShapeElement(shapeKind, {
            ...base,
            fill: el.fill ?? 'transparent',
            stroke: el.stroke ?? null,
            strokeWidth: Number.isFinite(Number(el.strokeWidth)) ? Number(el.strokeWidth) : 2,
            opacity: Number.isFinite(Number(el.opacity)) ? Math.max(0.05, Math.min(1, Number(el.opacity))) : 1,
            borderRadius: Number.isFinite(Number(el.borderRadius)) ? Number(el.borderRadius) : (shapeKind === 'pill' ? 999 : shapeKind === 'rect' ? 0 : 16),
            sketch: Boolean(el.sketch),
            icon: typeof el.icon === 'string' && el.icon ? el.icon : null,
            iconSide: ['top', 'left', 'right'].includes(el.iconSide) ? el.iconSide : 'top',
            iconColor: typeof el.iconColor === 'string' ? el.iconColor : null,
            badge: typeof el.badge === 'string' ? el.badge : '',
            badgeColor: typeof el.badgeColor === 'string' ? el.badgeColor : null,
            text: typeof el.text === 'string' ? el.text : '',
            subtitle: typeof el.subtitle === 'string' ? el.subtitle : '',
            textColor: typeof el.textColor === 'string' ? el.textColor : null,
            fontSize: Number.isFinite(Number(el.fontSize)) ? Number(el.fontSize) : 22,
            subtitleSize: Number.isFinite(Number(el.subtitleSize)) ? Number(el.subtitleSize) : 15,
            fontFamily: ['body', 'heading', 'hand'].includes(el.fontFamily) ? el.fontFamily : 'body',
            customFontFamily: typeof el.customFontFamily === 'string' && el.customFontFamily.trim() ? el.customFontFamily.trim().slice(0, 180) : null,
        });
    }
    if (el?.type === 'connector') {
        return createConnectorElement({
            id: base.id,
            slot: null,
            groupId: base.groupId,
            subGroupId: base.subGroupId,
            zIndex: base.zIndex,
            fromId: typeof el.fromId === 'string' && el.fromId ? el.fromId : null,
            fromPort: ['auto', 'top', 'right', 'bottom', 'left'].includes(el.fromPort) ? el.fromPort : 'auto',
            toId: typeof el.toId === 'string' && el.toId ? el.toId : null,
            toPort: ['auto', 'top', 'right', 'bottom', 'left'].includes(el.toPort) ? el.toPort : 'auto',
            x1: Number.isFinite(Number(el.x1)) ? Number(el.x1) : 240,
            y1: Number.isFinite(Number(el.y1)) ? Number(el.y1) : 320,
            x2: Number.isFinite(Number(el.x2)) ? Number(el.x2) : 520,
            y2: Number.isFinite(Number(el.y2)) ? Number(el.y2) : 320,
            curve: ['curved', 'elbow', 'straight'].includes(el.curve) ? el.curve : 'curved',
            stroke: typeof el.stroke === 'string' && el.stroke ? el.stroke : '#3f3f46',
            strokeWidth: Number.isFinite(Number(el.strokeWidth)) ? Math.max(1, Math.min(12, Number(el.strokeWidth))) : 2.2,
            dashed: Boolean(el.dashed),
            arrowEnd: el.arrowEnd !== false,
            arrowStart: Boolean(el.arrowStart),
            sketch: el.sketch !== false,
            label: typeof el.label === 'string' ? el.label.slice(0, 60) : '',
        });
    }
    if (el?.type === 'freehand') {
        const pts = Array.isArray(el.points)
            ? el.points
                .filter((p) => Array.isArray(p) && p.length >= 2 && Number.isFinite(Number(p[0])) && Number.isFinite(Number(p[1])))
                .map((p) => [Number(p[0]), Number(p[1])])
            : [[0.05, 0.5], [0.95, 0.5]];
        return createFreehandElement({
            ...base,
            points: pts.length ? pts : [[0.05, 0.5], [0.95, 0.5]],
            stroke: typeof el.stroke === 'string' && el.stroke ? el.stroke : '#1f2328',
            strokeWidth: Number.isFinite(Number(el.strokeWidth)) ? Math.max(1, Math.min(36, Number(el.strokeWidth))) : 3.5,
            opacity: Number.isFinite(Number(el.opacity)) ? Math.max(0.08, Math.min(1, Number(el.opacity))) : (el.highlighter ? 0.36 : 1),
            highlighter: Boolean(el.highlighter),
        });
    }
    if (el?.type === 'visual') {
        return createVisualElement(el.spec || {}, { ...base });
    }
    if (el?.type === 'table') {
        const rows = Array.isArray(el.rows) && el.rows.length
            ? el.rows.map((r) => (Array.isArray(r) ? r.map((c) => String(c ?? '')) : ['']))
            : [['Colonne 1', 'Colonne 2'], ['', '']];
        return {
            ...createTableElement(rows.length, rows[0].length),
            ...base,
            rows,
            headerRow: el.headerRow !== false,
            fontSize: Number.isFinite(Number(el.fontSize)) ? Number(el.fontSize) : 20,
            ...(el.chart ? { chart: true, stroke: el.stroke || null } : {}),
        };
    }
    return createTextElement({
        ...base,
        html: typeof el?.html === 'string' ? el.html : '',
        placeholder: typeof el?.placeholder === 'string' ? el.placeholder : 'Texte…',
        fontSize: Number.isFinite(Number(el?.fontSize)) ? Math.max(12, Math.min(140, Number(el.fontSize))) : 24,
        fontWeight: typeof el?.fontWeight === 'string' ? el.fontWeight : '400',
        fontFamily: ['heading', 'body', 'mono', 'hand'].includes(el?.fontFamily) ? el.fontFamily : 'body',
        customFontFamily: typeof el?.customFontFamily === 'string' && el.customFontFamily.trim() ? el.customFontFamily.trim().slice(0, 180) : null,
        tone: ['primary', 'muted', 'accent'].includes(el?.tone) ? el.tone : 'primary',
        color: typeof el?.color === 'string' ? el.color : null,
        align: ['left', 'center', 'right'].includes(el?.align) ? el.align : 'left',
        valign: ['top', 'middle', 'bottom'].includes(el?.valign) ? el.valign : 'top',
        bgColor: typeof el?.bgColor === 'string' ? el.bgColor : null,
        borderRadius: Number.isFinite(Number(el?.borderRadius)) ? Number(el.borderRadius) : 0,
        padding: Number.isFinite(Number(el?.padding)) ? Number(el.padding) : 12,
    });
}

/** Normalize a parsed deck object so every slide and element has safe valid defaults. */
export function normalizeDeck(raw) {
    const theme = SLIDE_THEMES[raw?.theme] ? raw.theme : 'minimal';
    const rawSlides = Array.isArray(raw?.slides) ? raw.slides : [];
    const slides = rawSlides.map((s) => ({
        id: typeof s?.id === 'string' && s.id ? s.id : makeId('sld'),
        layout: ALL_LAYOUT_KEYS.includes(s?.layout) ? s.layout : 'blank',
        bg: s?.bg ? safeColor(s.bg) : null,
        notes: typeof s?.notes === 'string' ? s.notes : '',
        elements: Array.isArray(s?.elements) ? s.elements.map((el, idx) => normalizeSceneElement(el, idx)) : [],
        // Left to draw by the assistant (`SlideEdits.php`): `drawSlide` does it, no slide read has them.
        ...(typeof s?.text === 'string' && s.text.trim() && !Array.isArray(s.elements) ? { text: s.text } : {}),
        ...(ALL_LAYOUT_KEYS.includes(s?.relayout) ? { relayout: s.relayout } : {}),
        ...(Array.isArray(s?.looks) ? { looks: s.looks } : {}),
    }));
    return { version: 1, theme, slides };
}

/** The parts of a slide the assistant names without an id. */
const SLIDE_PARTS = {
    title: (el) => ['title', 'heading'].includes(el.slot),
    body: (el) => ['body', 'subtitle', 'col-left', 'caption'].includes(el.slot),
    image: (el) => el.type === 'image',
    table: (el) => el.type === 'table',
};

/** A slide the assistant wrote or laid out, drawn: it only knows its text, its layout and the look of its parts. */
function drawSlide({ text, relayout, looks, ...slide }, index) {
    const slides = [slide];
    if (text) {
        const [first, ...more] = markdownChunkToSlides(text, index);
        slides.splice(0, 1, { ...first, id: slide.id, bg: slide.bg || first.bg, notes: slide.notes }, ...more);
    }
    if (relayout) slides[0] = applyLayoutToSlide(slides[0], relayout);
    for (const { on, ...look } of (looks || []).filter((l) => l && Object.hasOwn(SLIDE_PARTS, l.on))) {
        const part = slides.flatMap((s) => s.elements).find(SLIDE_PARTS[on]);
        if (part) Object.assign(part, normalizeSceneElement({ ...part, ...look, id: part.id, type: part.type }));
    }
    return slides;
}

/**
 * Parse a document content string into a structured Slide Deck.
 * - With a design (`<!-- slides-deck:v1 ... -->`), the exact slides, and in them what the text says since: a page edited
 *   in Document mode or by the assistant changes its words, not the look of the presentation.
 * - If empty, returns `{ version: 1, theme: 'minimal', slides: [] }` so the Claude Slides empty picker shows.
 * - If plain Markdown (e.g. written by AI or switched from Document mode), auto-hydrates 16:9 slides.
 */
export function parseDeck(raw) {
    const { markdown, json } = splitDeckBlock(raw);
    if (json !== null) {
        try {
            const parsed = JSON.parse(json);
            if (parsed && typeof parsed === 'object' && Array.isArray(parsed.slides)) {
                const deck = reconcileDeck(normalizeDeck(parsed), parsed, markdown);
                return { ...deck, slides: deck.slides.flatMap(drawSlide) };
            }
        } catch {
            // Fall through to Markdown hydration if metadata JSON was truncated.
        }
    }

    if (!markdown.trim()) {
        return { version: 1, theme: 'minimal', slides: [] };
    }

    const slides = [];
    for (const chunk of splitSlides(markdown).filter((c) => c.trim().length > 0)) {
        slides.push(...markdownChunkToSlides(chunk, slides.length));
    }
    return {
        version: 1,
        theme: 'minimal',
        slides,
    };
}

/** The lines of a Markdown text that carry something, a table or a diagram as one. `key` ignores how it is written. */
export function markdownLines(text) {
    const out = [];
    const lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
    for (let i = 0; i < lines.length; i += 1) {
        const raw = lines[i].trim();
        if (!raw) continue;
        if (/^```visual\b/.test(raw)) {
            const body = [];
            for (i += 1; i < lines.length && !/^\s*```\s*$/.test(lines[i]); i += 1) body.push(lines[i]);
            const spec = body.join('\n');
            out.push({ kind: 'visual', raw: spec, key: `visual:${spec.replace(/\s+/g, '')}` });
        } else if (raw.startsWith('|') && raw.endsWith('|')) {
            const rows = [raw];
            while (i + 1 < lines.length && /^\s*\|.*\|\s*$/.test(lines[i + 1])) rows.push(lines[(i += 1)].trim());
            out.push({ kind: 'table', raw: rows, key: `table:${JSON.stringify(parseMarkdownTable(rows).map((r) => r.map(lineKey)))}` });
        } else {
            out.push({ kind: OUTSIDE_IMAGE_RE.test(raw) ? 'image' : 'text', raw, line: lines[i], key: lineKey(raw) });
        }
    }
    return out;
}

function lineKey(line) {
    let s = line;
    for (let pass = 0; pass < 3; pass += 1) {
        s = s.replace(/&lt;/gi, '<').replace(/&gt;/gi, '>').replace(/&quot;/gi, '"').replace(/&(?:#0*39|#x0*27|apos);/gi, "'").replace(/&nbsp;/gi, ' ').replace(/&amp;/gi, '&');
    }
    return s
        .replace(/^[*+]\s+/, '- ')
        .replace(/^(\d+)[.)]\s+/, '1. ')
        .replace(/\\([\\`*_{}[\]()#+\-.!|~>])/g, '$1')
        .replace(/\\$/, '')
        .replace(/__/g, '**')
        .replace(/(^|[^\w])_([^_]+)_(?!\w)/g, '$1*$2*')
        .replace(/\s+/g, ' ')
        .trim();
}

/** A short print of what a text says, kept with the design: when it no longer matches, the text was edited since. */
export function digest(text) {
    const str = splitSlides(text).map((c) => markdownLines(c).map((l) => l.key).join('\n')).join('\n---\n');
    let a = 0xdeadbeef;
    let b = 0x41c6ce57;
    for (let i = 0; i < str.length; i += 1) {
        const ch = str.charCodeAt(i);
        a = Math.imul(a ^ ch, 2654435761);
        b = Math.imul(b ^ ch, 1597334677);
    }
    a = Math.imul(a ^ (a >>> 16), 2246822507) ^ Math.imul(b ^ (b >>> 13), 3266489909);
    b = Math.imul(b ^ (b >>> 16), 2246822507) ^ Math.imul(a ^ (a >>> 13), 3266489909);
    return (4294967296 * (2097151 & b) + (a >>> 0)).toString(36);
}

/** Two lists side by side: runs of `{ a, b, same }` (indexes), in order, from their longest common part. */
function align(a, b, eq) {
    const len = Array.from({ length: a.length + 1 }, () => new Array(b.length + 1).fill(0));
    for (let i = a.length - 1; i >= 0; i -= 1) {
        for (let j = b.length - 1; j >= 0; j -= 1) {
            len[i][j] = eq(a[i], b[j]) ? len[i + 1][j + 1] + 1 : Math.max(len[i + 1][j], len[i][j + 1]);
        }
    }
    const runs = [];
    const differ = () => {
        if (!runs.length || runs[runs.length - 1].same) runs.push({ a: [], b: [], same: false });
        return runs[runs.length - 1];
    };
    let i = 0;
    let j = 0;
    while (i < a.length || j < b.length) {
        if (i < a.length && j < b.length && eq(a[i], b[j])) {
            runs.push({ a: [i], b: [j], same: true });
            i += 1;
            j += 1;
        } else if (j >= b.length || (i < a.length && len[i + 1][j] >= len[i][j + 1])) {
            differ().a.push(i);
            i += 1;
        } else {
            differ().b.push(j);
            j += 1;
        }
    }
    return runs;
}

const plainWords = (text) => String(text || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');

/** Everything a slide says, for a presentation saved before the prints existed. */
function slideWords(slide) {
    return plainWords([slide.text, ...(slide.elements || []).map((el) => [
        stripHtmlTags(el.html), el.text, el.subtitle, el.alt, (el.rows || []).flat().join(' '),
    ].join(' '))].join(' '));
}

const saysNothingMore = (chunk, words) => markdownLines(chunk).every((l) => l.kind !== 'text' || words.includes(plainWords(l.raw)));

function reconcileDeck(deck, stored, markdown) {
    const chunks = splitSlides(markdown).filter((c) => c.trim());
    if (!chunks.length || !deck.slides.length) return deck;
    const signed = typeof stored.md === 'string';
    if (signed ? stored.md === digest(markdown) : saysNothingMore(markdown, deck.slides.map(slideWords).join(' '))) {
        return deck;
    }

    // The slides the text cannot show (an empty one) are not compared: they stay after the one they follow.
    const seen = deck.slides
        .map((slide, index) => ({ slide, index, md: slide.text ?? slideToMarkdown(slide, { themeId: deck.theme }) }))
        .filter((s) => s.md.trim())
        .map((s) => ({ ...s, print: s.slide.text ? digest(s.slide.text) : (signed ? stored.slides[s.index]?.md : null), words: signed ? '' : slideWords(s.slide) }));
    const texts = chunks.map((text) => ({ text, print: digest(text), title: markdownLines(text)[0]?.key || '' }));
    const eq = (s, t) => (signed ? s.print === t.print : saysNothingMore(t.text, s.words));

    const hidden = deck.slides.map((slide, index) => index).filter((i) => !seen.some((s) => s.index === i));
    const out = [];
    const showHiddenBefore = (index) => {
        while (hidden.length && hidden[0] < index) out.push(deck.slides[hidden.shift()]);
    };
    for (const run of align(seen, texts, eq)) {
        if (run.same) {
            showHiddenBefore(seen[run.a[0]].index);
            out.push(seen[run.a[0]].slide);
            continue;
        }
        // Edited slides: one for one when the count is the same, else those that kept their title, else another line.
        const left = [...run.a];
        const keys = (md) => markdownLines(md).map((l) => l.key);
        const sameLine = (i, j) => !run.b.some((b) => texts[b].title === keys(seen[i].md)[0]) && keys(seen[i].md).some((key) => keys(texts[j].text).includes(key));
        run.b.forEach((j, k) => {
            let from = run.a.length === run.b.length ? run.a[k] : left.find((i) => keys(seen[i].md)[0] === texts[j].title) ?? left.find((i) => sameLine(i, j));
            if (from !== undefined) {
                left.splice(left.indexOf(from), 1);
                showHiddenBefore(seen[from].index);
                out.push(...updateSlide(seen[from].slide, texts[j].text, out.length, deck.theme));
            } else {
                out.push(...markdownChunkToSlides(texts[j].text, out.length));
            }
        });
    }
    showHiddenBefore(Infinity);
    return { ...deck, slides: out };
}

/**
 * The slide with the words of an edited text: an element whose text did not move keeps everything, the others keep
 * their place and their style. A diagram added to a slide comes as a slide of its own, as in any Markdown.
 */
function updateSlide(slide, text, index, themeId) {
    if (slide.text) return [{ ...slide, text }];
    const items = slideItems(slide, { themeId }).map((item) => ({ ...item, lines: markdownLines(item.md), next: [] }));
    const now = markdownLines(text);
    let elements = [...slide.elements];
    const removed = new Set();
    const changes = new Map();
    const topZ = () => Math.max(0, ...elements.map((e) => e.zIndex || 0)) + 1;
    const rebuild = () => {
        const [first, ...rest] = markdownChunkToSlides(text, index);
        return [{ ...first, id: slide.id, bg: slide.bg || first.bg, notes: slide.notes }, ...rest];
    };

    // Text, line by line: each new line goes to the box of the line it replaces, or of the one before it.
    const emptyBox = (slots) => {
        const el = elements.find((e) => e.type === 'text' && isRichHtmlEmpty(e.html) && slots.includes(e.slot) && !items.some((i) => i.els[0] === e));
        if (!el) return null;
        const item = { kind: 'text', els: [el], lines: [], next: [] };
        items.push(item);
        return item;
    };
    const nowText = now.filter((l) => l.kind === 'text');
    let titleItem = items.find((i) => i.heading) || null;
    if (nowText.length && /^#{1,3}\s/.test(nowText[0].raw)) {
        titleItem = titleItem || emptyBox(['title', 'heading']);
        if (!titleItem) return rebuild();
        titleItem.next.push(nowText.shift());
    }
    const oldText = items.filter((i) => i.kind === 'text').flatMap((item) => item.lines.filter((_, n) => !(item.heading && n === 0)).map((l) => ({ ...l, item })));
    const waiting = [];
    let last = null;
    for (const run of align(oldText, nowText, (a, b) => a.key === b.key)) {
        run.b.forEach((j, k) => {
            const item = run.a.length ? oldText[run.a[Math.min(k, run.a.length - 1)]].item : last;
            if (item) {
                item.next.push(...waiting.splice(0), nowText[j]);
                last = item;
            } else {
                waiting.push(nowText[j]);
            }
        });
        if (run.a.length) last = oldText[run.a[run.a.length - 1]].item;
    }
    if (waiting.length) {
        const box = emptyBox(['body', 'col-left', 'col-right', 'subtitle', 'caption']) || (items.filter((i) => i.kind === 'text' && !i.heading)[0] ?? null);
        if (!box) return rebuild();
        box.next.push(...waiting);
    }
    for (const item of items.filter((i) => i.kind === 'text')) {
        const [el] = item.els;
        if (!item.next.length) {
            if (item.lines.length) removed.add(el.id);
        } else if (item.next.map((l) => l.key).join('\n') !== item.lines.map((l) => l.key).join('\n')) {
            changes.set(el.id, { html: textLinesToHtml(item.next.map((l) => l.line)) });
        }
    }

    // Pictures, tables and diagrams: those that did not change first, the others in order.
    const extraSlides = [];
    for (const kind of ['image', 'table', 'visual']) {
        const olds = items.filter((i) => i.kind === kind);
        const news = now.filter((l) => l.kind === kind).filter((l) => {
            const at = olds.findIndex((o) => o.lines[0]?.key === l.key);
            if (at >= 0) olds.splice(at, 1);
            return at < 0;
        });
        for (const line of news) {
            const old = olds.shift();
            if (kind === 'visual') {
                const drawn = visualFenceToSlide(line.raw);
                if (!old) {
                    extraSlides.push(drawn);
                    continue;
                }
                const gone = new Set(old.els.map((e) => e.id));
                elements = [...elements.filter((e) => !gone.has(e.id)), ...drawn.elements];
            } else if (kind === 'table') {
                const rows = parseMarkdownTable(line.raw);
                if (old) {
                    changes.set(old.els[0].id, { rows });
                } else {
                    elements.push(createTableElement(rows.length, rows[0].length, { x: 84, y: 372, w: 1112, h: 280, zIndex: topZ(), rows, headerRow: true }));
                }
            } else {
                const [, alt, src] = line.raw.match(OUTSIDE_IMAGE_RE);
                if (!/^(\/|https?:\/\/|data:image\/)/i.test(src.trim())) continue;
                if (old) {
                    changes.set(old.els[0].id, { src: src.trim(), alt });
                } else {
                    for (const e of elements) {
                        if (e.type === 'text' && ['body', 'col-left'].includes(e.slot) && e.x + e.w > 620) changes.set(e.id, { ...changes.get(e.id), w: Math.max(240, 620 - e.x) });
                    }
                    elements.push(createImageElement({ x: 644, y: 176, w: 552, h: 460, zIndex: topZ(), src: src.trim(), alt, fit: 'contain' }));
                }
            }
        }
        for (const old of olds) old.els.forEach((e) => removed.add(e.id));
    }

    return [{
        ...slide,
        elements: elements.filter((e) => !removed.has(e.id)).map((e) => (changes.has(e.id) ? { ...e, ...changes.get(e.id) } : e)),
    }, ...extraSlides];
}

/**
 * A presentation saved before its text was complete, with the text as it is written today. One saved since is returned
 * as it is: its text may have been edited, and is the one to read.
 */
export function refreshDeckMarkdown(raw) {
    const str = String(raw || '');
    const { json } = splitDeckBlock(str);
    if (json === null || /"md":"[0-9a-z]+"\}$/.test(json.trim())) return str;
    return serializeDeck(parseDeck(str)) || str;
}

/** Convert rich HTML of a text box to clean readable Markdown for RAG / Document fallback. */
function textHtmlToMarkdown(html, { isHeading = false } = {}) {
    const lines = [];
    const lists = [];
    const marks = [];
    let line = '';
    let bullet = null;
    const MARKS = { strong: '**', b: '**', em: '*', i: '*', s: '~~', del: '~~', code: '`' };
    const flush = () => {
        const text = line.trim();
        line = '';
        marks.forEach((m) => { m.at = 0; });
        if (!text) return;
        const depth = Math.max(0, lists.length - 1);
        // A line that would read as a title, a break between slides or a code block is text.
        const safe = /^(#{1,6}\s|(?:-{3,}|\*{3,}|_{3,})\s*$|```|~~~)/.test(text) ? `\\${text}` : text;
        lines.push({ text: `${'   '.repeat(depth)}${bullet ?? ''}${bullet === null ? safe : text}`, list: lists.length > 0 });
        if (bullet !== null) bullet = '';
    };
    const wrap = (at, open, close) => {
        const inner = line.slice(at);
        if (!inner.trim()) return;
        const [, before, body, after] = inner.match(/^(\s*)([\s\S]*?)(\s*)$/);
        line = `${line.slice(0, at)}${before}${open}${body}${close}${after}`;
    };
    for (const token of sanitizeSlideHtml(html).match(/<[^>]+>|[^<]+/g) || []) {
        const tag = token.match(/^<(\/?)([a-z0-9]+)/);
        if (!tag) {
            line += decodeText(token).replace(/\s+/g, ' ');
        } else if (tag[2] === 'ul' || tag[2] === 'ol') {
            flush();
            if (tag[1]) lists.pop();
            else lists.push({ ordered: tag[2] === 'ol', n: 0 });
        } else if (tag[2] === 'li') {
            flush();
            const list = lists[lists.length - 1];
            if (!tag[1] && list) {
                list.n += 1;
                bullet = list.ordered ? `${list.n}. ` : '- ';
            } else {
                bullet = null;
            }
        } else if (tag[2] === 'p' || tag[2] === 'br') {
            flush();
        } else if (MARKS[tag[2]] || tag[2] === 'a') {
            if (!tag[1]) {
                marks.push({ tag: tag[2], at: line.length, href: tag[2] === 'a' ? decodeText(token.match(/href="([^"]*)"/)?.[1] || '') : null });
            } else {
                const at = marks.map((m) => m.tag).lastIndexOf(tag[2]);
                if (at >= 0) {
                    const [mark] = marks.splice(at, 1);
                    if (mark.tag !== 'a') wrap(mark.at, MARKS[mark.tag], MARKS[mark.tag]);
                    else if (mark.href) wrap(mark.at, '[', `](${mark.href.replace(/[()\s]/g, encodeURIComponent)})`);
                }
            }
        }
    }
    flush();
    if (isHeading && lines.length && !lines[0].list) lines[0].text = `# ${lines[0].text.replace(/^\\/, '')}`;
    return lines.map((l, i) => (i === 0 ? l.text : `${l.list && lines[i - 1].list ? '\n' : '\n\n'}${l.text}`)).join('');
}

function decodeText(text) {
    return String(text || '')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#39;/g, "'")
        .replace(/&amp;/gi, '&');
}

function isGraphicElement(el) {
    return el?.type === 'shape' || el?.type === 'icon' || el?.type === 'connector' || el?.type === 'freehand';
}

/** Pack a slide's graphic diagram elements into a live editable `VisualSpec` (1120×630) for Document mode. */
function buildVisualSpecFromSlideElements(clusterElements, { darkSlide = false } = {}) {
    const scaled = scaleSceneElementsBetweenStages(clusterElements, SLIDE_W, SLIDE_H, 1120, 630, {
        forceGroupId: null,
        remapIds: false,
    });

    // If all elements were wrapped in one slide-level groupId and have subGroupId cards, unwrap one level for clean Document editing
    const allGroupIds = new Set(scaled.map((e) => e.groupId).filter(Boolean));
    const hasSubGroups = scaled.some((e) => e.subGroupId);
    const docElements = (allGroupIds.size === 1 && hasSubGroups)
        ? scaled.map((e) => ({ ...e, groupId: e.subGroupId || null, subGroupId: null }))
        : scaled;

    // Extract title & semantic card items so Read-mode SVG / export / search also reflect the real content
    const nonCardTexts = docElements
        .filter((e) => e.type === 'text' && !e.groupId && stripHtmlTags(e.html).trim())
        .sort((a, b) => a.y - b.y);
    const titleLines = nonCardTexts.length > 0 ? stripHtmlTags(nonCardTexts[0].html).split('\n').map((s) => s.trim()).filter(Boolean) : [];
    const title = titleLines[0] || 'Schéma visuel';
    const subtitle = titleLines.slice(1).join(' ');

    const items = [];
    const seenCardGroups = new Set();
    const cardFrames = docElements
        .filter((e) => e.type === 'shape' && e.shape !== 'pill' && e.shape !== 'line' && e.shape !== 'arrow')
        .sort((a, b) => (a.y - b.y) || (a.x - b.x));

    for (const frame of cardFrames) {
        if (frame.groupId && seenCardGroups.has(frame.groupId)) continue;
        if (frame.groupId) seenCardGroups.add(frame.groupId);
        const peers = frame.groupId ? docElements.filter((e) => e.groupId === frame.groupId) : [frame];
        const textPeer = peers.find((e) => e.type === 'text' && stripHtmlTags(e.html).trim());
        const iconPeer = peers.find((e) => e.type === 'icon');
        const pillPeer = peers.find((e) => e.type === 'shape' && e.shape === 'pill' && e.text?.trim());
        let label = frame.text?.trim() || '';
        let description = frame.subtitle?.trim() || '';
        if (!label && textPeer) {
            const parts = stripHtmlTags(textPeer.html).split('\n').map((s) => s.trim()).filter(Boolean);
            label = parts[0] || '';
            description = parts.slice(1).join(' ');
        }
        if (label || description) {
            items.push({
                id: frame.id,
                label: label || 'Bloc',
                description,
                icon: iconPeer?.icon || frame.icon || 'sparkles',
                metric: pillPeer?.text?.trim() || frame.badge || '',
            });
        }
    }

    return normalizeVisualSpec({
        title,
        subtitle,
        archetype: items.length >= 2 ? 'process-steps' : 'hub-spoke',
        style: darkSlide ? 'dark' : 'hand-drawn',
        aspectRatio: '16:9',
        items,
        blank: items.length === 0,
        elements: docElements,
    });
}

/** What a slide says, element by element: `{ kind, els, md, heading }`, the title first, then from top to bottom. */
export function slideItems(slide, { themeId = 'minimal' } = {}) {
    const els = slide.elements || [];
    const darkSlide = slide.bg ? isDarkHexColor(slide.bg) : themeId === 'dark';

    const graphicEls = els.filter(isGraphicElement);
    const consumedIds = new Set();
    const renderItems = []; // { y, x, kind, els, md, heading }

    // If the slide contains any graphic elements (grouped, card-grouped, or fully dissociated),
    // keep the entire spatial diagram together as ONE live editable ```visual block so arrows,
    // card positions, icons, pills, and diagram titles survive Presentation <-> Document 100% intact!
    if (graphicEls.length > 0) {
        const graphicGroupIds = new Set(graphicEls.map((g) => g.groupId).filter(Boolean));
        const visualCluster = els.filter((el) => {
            if (isGraphicElement(el)) return true;
            if (el.groupId && graphicGroupIds.has(el.groupId)) return true;
            // Include non-slot text boxes (diagram titles, dissociated card text) belonging to the visual canvas
            if (el.type === 'text' && !el.slot) return true;
            return false;
        });
        for (const m of visualCluster) consumedIds.add(m.id);
        const minY = Math.min(...visualCluster.map((m) => (m.type === 'connector' ? Math.min(m.y1, m.y2) : m.y)));
        const minX = Math.min(...visualCluster.map((m) => (m.type === 'connector' ? Math.min(m.x1, m.x2) : m.x)));
        const spec = buildVisualSpecFromSlideElements(visualCluster, { darkSlide });
        renderItems.push({ y: minY, x: minX, kind: 'visual', els: visualCluster, md: serializeVisualMarkdown(spec) });
    }

    // Regular slide content (slot headings/body prose, standalone images, tables, legacy visual blocks)
    const remaining = els
        .filter((el) => !consumedIds.has(el.id))
        .sort((a, b) => (a.y - b.y) || (a.x - b.x));
    let usedHeading = false;

    for (const el of remaining) {
        if (el.type === 'text') {
            const isHeading = !usedHeading && (el.slot === 'title' || el.slot === 'heading' || el.fontSize >= 40);
            const md = textHtmlToMarkdown(el.html, { isHeading });
            if (md) {
                const heading = isHeading && md.startsWith('# ');
                if (heading) usedHeading = true;
                renderItems.push({ y: el.y, x: el.x, kind: 'text', els: [el], md, heading });
            }
        } else if (el.type === 'image' && el.src) {
            renderItems.push({ y: el.y, x: el.x, kind: 'image', els: [el], md: `![${(el.alt || 'Image').replace(/[[\]\n]/g, ' ')}](${el.src})` });
        } else if (el.type === 'visual' && el.spec) {
            renderItems.push({ y: el.y, x: el.x, kind: 'visual', els: [el], md: serializeVisualMarkdown(el.spec) });
        } else if (el.type === 'table' && Array.isArray(el.rows) && el.rows.length) {
            const cols = Math.max(1, ...el.rows.map((r) => r.length));
            const formatRow = (r) => `| ${Array.from({ length: cols }, (_, i) => String(r[i] ?? '').replace(/\s*\n\s*/g, ' ').replace(/\|/g, '\\|')).join(' | ')} |`;
            const sep = `| ${Array.from({ length: cols }, () => '---').join(' | ')} |`;
            const lines = [formatRow(el.rows[0]), sep, ...el.rows.slice(1).map(formatRow)];
            renderItems.push({ y: el.y, x: el.x, kind: 'table', els: [el], md: lines.join('\n') });
        }
    }

    // The title opens the slide, wherever it is drawn: in Markdown a title after something starts another slide.
    return renderItems
        .filter((item) => item.md)
        .sort((a, b) => (Number(Boolean(b.heading)) - Number(Boolean(a.heading))) || (a.y - b.y) || (a.x - b.x));
}

/** Render a single slide to clean human-readable Markdown (used for RAG, previews, and lossless Document view). */
export function slideToMarkdown(slide, options = {}) {
    return slideItems(slide, options).map((item) => item.md).join('\n\n');
}

/**
 * Serialize a Slide Deck back to a single content string:
 * clean human-readable Markdown at the top (with live ```visual blocks for Document mode & RAG)
 * + exact structured JSON deck block at the bottom (`<!-- slides-deck:v1 ... -->`).
 */
export function serializeDeck(deck) {
    const normalized = normalizeDeck(deck);
    if (normalized.slides.length === 0) {
        return '';
    }
    const texts = normalized.slides.map((s) => slideToMarkdown(s, { themeId: normalized.theme }));
    const readable = texts.filter((s) => s.trim().length > 0).join('\n\n---\n\n');
    // What the text says is noted with the design: read again, an edit made in the text alone is seen.
    const signed = {
        ...normalized,
        slides: normalized.slides.map((s, i) => (texts[i].trim() ? { ...s, md: digest(texts[i]) } : s)),
        md: digest(readable),
    };

    // Escape any accidental `-->` inside user text so the HTML comment stays valid.
    const json = JSON.stringify(signed).replace(/-->/g, '--\\u003e');
    return `${readable ? `${readable}\n\n` : ''}<!-- slides-deck:v1\n${json}\n-->\n`;
}

/** Duplicate a slide with fresh IDs for the slide, elements, groups, subgroups, and bound connectors. */
export function duplicateSlide(slide) {
    const srcEls = slide.elements || [];
    const idMap = new Map();
    const groupMap = new Map();
    for (const el of srcEls) {
        idMap.set(el.id, makeId((el.type || 'el').slice(0, 3)));
        if (el.groupId && !groupMap.has(el.groupId)) {
            groupMap.set(el.groupId, makeId('grp'));
        }
        if (el.subGroupId && !groupMap.has(el.subGroupId)) {
            groupMap.set(el.subGroupId, makeId('card'));
        }
    }
    return {
        ...slide,
        id: makeId('sld'),
        elements: srcEls.map((el) => ({
            ...el,
            id: idMap.get(el.id),
            groupId: el.groupId ? groupMap.get(el.groupId) : null,
            subGroupId: el.subGroupId ? groupMap.get(el.subGroupId) : null,
            ...(el.type === 'connector' ? {
                fromId: el.fromId && idMap.has(el.fromId) ? idMap.get(el.fromId) : null,
                toId: el.toId && idMap.has(el.toId) ? idMap.get(el.toId) : null,
            } : {}),
            ...(el.type === 'table' ? { rows: el.rows.map((r) => [...r]) } : {}),
            ...(el.type === 'freehand' && Array.isArray(el.points) ? { points: el.points.map((pt) => [...pt]) } : {}),
            ...(el.type === 'visual' && el.spec ? { spec: normalizeVisualSpec(el.spec) } : {}),
        })),
    };
}
