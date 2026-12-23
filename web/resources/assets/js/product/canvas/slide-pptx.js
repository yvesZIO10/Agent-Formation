/**
 * A presentation as a PowerPoint file (.pptx) that stays editable: texts, shapes, tables, arrows and diagrams are
 * objects of PowerPoint. Only the pictures and the icons are images.
 */
import PptxGenJS from 'pptxgenjs';
import { VISUAL_ICONS } from '../visuals/visual-icons.js';
import { adaptElementForDarkUi, isDarkHexSurface, parseHexRgba } from '../visuals/visual-dark-adapt.js';
import { explodeVisualToSlideElements } from '../visuals/visual-layouts.js';
import { SLIDE_H, SLIDE_W, escapeHtml, getTheme, isRichHtmlEmpty, parseDeck, sanitizeSlideHtml } from './slide-deck.js';
import { resolveContrastTextColor, resolveFontFamily, resolveTextColor } from './slide-print.js';
import { buildConnectorPaths, buildElementMap, buildSmoothFreehandPath } from './scene-geometry.js';

const inch = (px) => px / 96;
const pt = (px) => Math.round(px * 7.5) / 10;
const box = (el) => ({ x: inch(el.x), y: inch(el.y), w: inch(el.w), h: inch(el.h) });
/** Left, right, bottom, top: the order the library reads, whatever its documentation says. */
const margins = (top, right, bottom, left) => [pt(left), pt(right), pt(bottom), pt(top)];

/** `{ color, transparency }` of PowerPoint, or null for no color. */
export function pptColor(value, opacity = 1) {
    const text = String(value || '').trim();
    const rgb = text.match(/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:[\s,/]+([\d.]+)(%?))?\s*\)$/i);
    const c = rgb
        ? { r: Number(rgb[1]), g: Number(rgb[2]), b: Number(rgb[3]), a: rgb[4] === undefined ? 1 : Number(rgb[4]) / (rgb[5] ? 100 : 1) }
        : parseHexRgba(text);
    if (!c) return null;
    const hex = [c.r, c.g, c.b].map((n) => Math.max(0, Math.min(255, Math.round(n))).toString(16).padStart(2, '0')).join('').toUpperCase();
    return { color: hex, transparency: Math.round((1 - c.a * opacity) * 100) };
}

/** A font found on every computer: PowerPoint does not carry ours. The font of a brand keeps its name. */
export function pptFont(stack) {
    const first = String(stack || '').replace(/var\([^,)]*,?/g, '').split(',')[0].replace(/["')]/g, '').trim();
    if (/^(|Inter( Variable)?|system-ui|-apple-system|sans-serif)$/i.test(first)) return 'Arial';
    if (/^(Instrument Serif|Newsreader( Variable)?|serif)$/i.test(first)) return 'Georgia';
    if (/^(Caveat|Patrick Hand|cursive)$/i.test(first)) return 'Comic Sans MS';
    if (/^(ui-monospace|SFMono|JetBrains Mono|monospace)/i.test(first)) return 'Consolas';
    return first;
}

const decode = (text) => text
    .replace(/&nbsp;|&#160;/g, '\u00a0').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"')
    .replace(/&#0?39;|&apos;/g, "'").replace(/&amp;/g, '&');

/** The text of a slide as the runs of PowerPoint: one that ends a paragraph has `breakLine`. */
export function htmlToRuns(html, linkColor = null) {
    const runs = [];
    const lists = [];
    const on = {};
    let href = null;
    let bullet = null; // set by an item, taken by its first text
    let open = false; // a paragraph has text and is not ended
    const end = () => {
        if (open) runs[runs.length - 1].options.breakLine = true;
        open = false;
    };
    for (const [, closing, tag, attrs, text] of sanitizeSlideHtml(html).matchAll(/<(\/?)([a-z]+)([^>]*)>|([^<]+)/g)) {
        if (text !== undefined) {
            if (!text.trim() && !open) continue;
            const depth = lists.length - 1;
            const options = {
                ...(on.strong || on.b ? { bold: true } : {}),
                ...(on.em || on.i ? { italic: true } : {}),
                ...(on.u ? { underline: { style: 'sng' } } : {}),
                ...(on.s || on.del ? { strike: 'sngStrike' } : {}),
                ...(on.sub ? { subscript: true } : {}),
                ...(on.sup ? { superscript: true } : {}),
                ...(on.code ? { fontFace: 'Consolas' } : {}),
                ...(on.mark ? { highlight: 'FEF08A' } : {}),
                ...(href ? { hyperlink: { url: href }, ...(linkColor ? { color: linkColor } : {}) } : {}),
                ...(bullet && !open ? { bullet } : {}),
                ...(depth > 0 ? { indentLevel: depth } : {}),
            };
            runs.push({ text: decode(text), options });
            open = true;
            bullet = null;
        } else if (tag === 'br') {
            if (open) end();
            else runs.push({ text: '', options: { breakLine: true } });
        } else if (tag === 'ul' || tag === 'ol') {
            end();
            if (closing) lists.pop();
            else lists.push(tag);
        } else if (tag === 'li') {
            end();
            bullet = closing ? null : (lists[lists.length - 1] === 'ol' ? { type: 'number' } : true);
        } else if (tag === 'p') {
            end();
        } else if (tag === 'a') {
            const url = closing ? null : decode((attrs.match(/href="([^"]*)"/) || [])[1] || '');
            href = url && /^(https?:|mailto:|tel:)/i.test(url) ? url : null;
        } else {
            on[tag] = !closing;
        }
    }
    if (runs.length) delete runs[runs.length - 1].options.breakLine;
    return runs;
}

/** An SVG path of straight, quadratic and cubic lines as a free shape: `{ x, y, w, h, points }`, in inches. */
export function pathToShape(d) {
    const steps = [];
    let x = 0;
    let y = 0;
    for (const [, command, args] of String(d).matchAll(/([MLHVCQZ])([^MLHVCQZ]*)/g)) {
        const n = (args.match(/-?\d*\.?\d+(?:e-?\d+)?/gi) || []).map(Number);
        const size = { M: 2, L: 2, H: 1, V: 1, C: 6, Q: 4 }[command];
        if (!size) {
            steps.push({ close: true });
            continue;
        }
        for (let i = 0; i + size <= n.length; i += size) {
            const a = n.slice(i, i + size);
            if (command === 'H') [x] = a;
            else if (command === 'V') [y] = a;
            else [x, y] = a.slice(-2);
            steps.push({
                x, y,
                ...(command === 'M' && i === 0 ? { moveTo: true } : {}),
                ...(command === 'C' ? { curve: { type: 'cubic', x1: a[0], y1: a[1], x2: a[2], y2: a[3] } } : {}),
                ...(command === 'Q' ? { curve: { type: 'quadratic', x1: a[0], y1: a[1] } } : {}),
            });
        }
    }
    const all = steps.filter((s) => !s.close).flatMap((s) => [[s.x, s.y], ...(s.curve ? [[s.curve.x1, s.curve.y1]] : []), ...(s.curve?.x2 === undefined ? [] : [[s.curve.x2, s.curve.y2]])]);
    if (all.length < 2) return null;
    const left = Math.min(...all.map((p) => p[0]));
    const top = Math.min(...all.map((p) => p[1]));
    const px = (v) => inch(v - left);
    const py = (v) => inch(v - top);
    return {
        x: inch(left),
        y: inch(top),
        // A straight line has no width or no height, and an object of PowerPoint needs both.
        w: Math.max(0.01, px(Math.max(...all.map((p) => p[0])))),
        h: Math.max(0.01, py(Math.max(...all.map((p) => p[1])))),
        points: steps.map((s) => (s.close ? s : {
            ...s,
            x: px(s.x),
            y: py(s.y),
            ...(s.curve ? { curve: { ...s.curve, x1: px(s.curve.x1), y1: py(s.curve.y1), ...(s.curve.x2 === undefined ? {} : { x2: px(s.curve.x2), y2: py(s.curve.y2) }) } } : {}),
        })),
    };
}

const iconSvg = (paths, color, strokeWidth) => `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 24 24" fill="none" stroke="${escapeHtml(color)}" stroke-width="${strokeWidth}" stroke-linecap="round" stroke-linejoin="round">${paths.map((p) => `<path d="${p}"/>`).join('')}</svg>`,
)}`;

/**
 * `picture(src, w, h, { fit, radius })` gives a PNG or a JPEG as a data address, or null when it cannot be read: the
 * browser draws it (`exportPptx`), the tests answer for it.
 *
 * @returns {Promise<{ pptx: PptxGenJS, missing: number }>}
 */
export async function deckToPptx(content, title, picture) {
    const deck = parseDeck(content);
    const theme = getTheme(deck.theme);
    const pptx = new PptxGenJS();
    pptx.defineLayout({ name: 'DEMOBOX', width: inch(SLIDE_W), height: inch(SLIDE_H) });
    pptx.layout = 'DEMOBOX';
    pptx.title = title;
    pptx.theme = { headFontFace: pptFont(theme.headingFont), bodyFontFace: pptFont(theme.bodyFont) };
    // The language PowerPoint checks the spelling in.
    const lang = globalThis.document?.documentElement.lang || 'fr-FR';
    let missing = 0;

    for (const source of deck.slides) {
        const slide = pptx.addSlide();
        const background = source.bg || theme.bg;
        slide.background = { color: (pptColor(background) || { color: 'FFFFFF' }).color };
        if (source.notes) slide.addNotes(source.notes);

        const dark = isDarkHexSurface(background) || theme.id === 'dark';
        const elements = source.elements
            // A diagram opened into its own shapes and texts, as « Dissocier » does in the editor.
            .flatMap((el) => (el.type === 'visual' ? explodeVisualToSlideElements(el.spec, el, el.zIndex || 1).map((part) => ({ ...part, zIndex: (el.zIndex || 1) + (part.zIndex || 0) / 1000 })) : [el]))
            .map((el) => (dark ? adaptElementForDarkUi(el, { cardDarkBg: '#1f1f24' }) : el));
        const byId = buildElementMap(elements);
        const place = async (src, at, options = {}) => {
            const data = await picture(src, at.w, at.h, options);
            if (data) slide.addImage({ data, ...box(at), altText: options.alt || 'Image' });
            return Boolean(data);
        };
        const stroke = (path, color, width, { dashed = false, opacity = 1 } = {}) => {
            const shape = path ? pathToShape(path) : null;
            const ink = pptColor(color, opacity);
            if (shape && ink) slide.addShape('custGeom', { ...shape, line: { ...ink, width: pt(width), ...(dashed ? { dashType: 'dash' } : {}) } });
        };

        const order = (el) => el.zIndex ?? (el.type === 'connector' ? 5 : 1);
        for (const el of [...elements].sort((a, b) => order(a) - order(b))) {
            if (el.type === 'text') {
                if (isRichHtmlEmpty(el.html)) continue;
                const size = el.fontSize || 24;
                const color = pptColor(resolveTextColor(el, theme)) || pptColor(theme.text);
                const fill = pptColor(el.bgColor);
                slide.addText(htmlToRuns(el.html, color.color), {
                    ...box(el),
                    lang,
                    margin: margins(...Array(4).fill(el.padding ?? 8)),
                    align: el.align || 'left',
                    valign: el.valign || 'top',
                    ...color,
                    ...(fill ? { fill } : {}),
                    ...(fill && el.borderRadius ? { shape: 'roundRect', rectRadius: inch(Math.min(el.borderRadius, el.w / 2, el.h / 2)) } : {}),
                    fontFace: pptFont(resolveFontFamily(el, theme)),
                    fontSize: pt(size),
                    bold: Number(el.fontWeight) >= 600 || el.fontWeight === 'bold',
                    lineSpacingMultiple: size >= 48 ? 0.94 : size >= 32 ? 1 : 1.18,
                    paraSpaceAfter: pt(size * 0.3),
                });
            } else if (el.type === 'image') {
                if (el.src && !(await place(el.src, el, { fit: el.fit, radius: el.borderRadius ?? 12, alt: el.alt }))) missing += 1;
            } else if (el.type === 'icon') {
                const icon = VISUAL_ICONS[el.icon] || VISUAL_ICONS.sparkles;
                await place(iconSvg(icon.paths, el.color || theme.text, el.strokeWidth || 1.9), el, { fit: 'contain' });
            } else if (el.type === 'freehand') {
                const path = buildSmoothFreehandPath(el.points, el.w, el.h);
                const shape = path ? pathToShape(path) : null;
                const ink = pptColor(el.stroke || '#1f2328', el.opacity ?? 1);
                if (shape && ink) slide.addShape('custGeom', { ...shape, x: shape.x + inch(el.x), y: shape.y + inch(el.y), line: { ...ink, width: pt(el.strokeWidth || 3.5) } });
            } else if (el.type === 'connector') {
                const built = buildConnectorPaths({ ...el, sketch: false }, byId);
                const color = el.stroke || theme.muted;
                stroke(built.path, color, el.strokeWidth || 2.2, { dashed: el.dashed });
                stroke(built.arrowEndPath, color, el.strokeWidth || 2.2);
                stroke(built.arrowStartPath, color, el.strokeWidth || 2.2);
                if (el.label) {
                    const w = Math.max(60, el.label.length * 9 + 20);
                    slide.addText(el.label, {
                        ...box({ x: built.labelPoint.x - w / 2, y: built.labelPoint.y - 13, w, h: 26 }),
                        lang, margin: 0, align: 'center', valign: 'middle', fontSize: pt(13), fontFace: pptFont(theme.bodyFont),
                        ...pptColor(theme.text), fill: pptColor(background) || undefined,
                    });
                }
            } else if (el.type === 'table') {
                const border = { type: 'solid', pt: 0.75, color: pptColor(theme.border).color };
                slide.addTable(
                    el.rows.map((row, r) => row.map((cell) => ({
                        text: String(cell ?? ''),
                        options: r === 0 && el.headerRow !== false ? { bold: true, fill: pptColor(theme.surface) } : { fill: pptColor(theme.bg) },
                    }))),
                    {
                        ...box(el),
                        colW: el.rows[0].map(() => inch(el.w / el.rows[0].length)),
                        rowH: el.rows.map(() => inch(el.h / el.rows.length)),
                        lang, border, valign: 'middle', fontFace: pptFont(theme.bodyFont), fontSize: pt(el.fontSize || 20), color: pptColor(theme.text).color,
                    },
                );
            } else if (el.type === 'shape') {
                const line = pptColor(el.stroke, el.opacity ?? 1);
                const width = Math.max(0, Number(el.strokeWidth) || 0);
                if (el.shape === 'line' || el.shape === 'arrow') {
                    slide.addShape('line', {
                        x: inch(el.x), y: inch(el.y + el.h / 2), w: inch(el.w), h: 0,
                        line: { ...(line || pptColor(theme.accent)), width: pt(Math.max(2, width)), ...(el.shape === 'arrow' ? { endArrowType: 'triangle' } : {}) },
                    });
                    continue;
                }
                const fill = pptColor(el.fill, el.opacity ?? 1);
                const radius = Math.min(el.borderRadius ?? 16, el.w / 2, el.h / 2);
                const kind = { ellipse: 'ellipse', diamond: 'diamond', rect: 'rect' }[el.shape] || (radius > 0 ? 'roundRect' : 'rect');
                const color = pptColor(resolveContrastTextColor(el.textColor, el.fill || 'transparent', theme)) || pptColor(theme.text);
                const size = el.fontSize || 22;
                const small = el.subtitleSize || 15;
                const icon = VISUAL_ICONS[el.icon];
                const side = icon ? el.iconSide || 'top' : null;
                const pad = el.shape === 'pill' ? [2, 6, 2, 6] : [12, 16, 12, 16];
                // PowerPoint writes in a box drawn inside a diamond or an ellipse, the editor in the whole of the shape.
                const lost = { diamond: 0.25, ellipse: 0.146 }[kind] || 0;
                [el.h, el.w, el.h, el.w].forEach((length, i) => { pad[i] -= length * lost; });
                if (side === 'top') pad[0] += 36;
                if (side === 'left') pad[3] += 36;
                if (side === 'right') pad[1] += 36;
                const runs = [
                    ...(el.text ? [{ text: el.text, options: { bold: true, fontSize: pt(size), breakLine: Boolean(el.subtitle) } }] : []),
                    ...(el.subtitle ? [{ text: el.subtitle, options: { fontSize: pt(small), ...color, transparency: 25 } }] : []),
                ];
                slide.addText(runs.length ? runs : '', {
                    ...box(el),
                    lang,
                    shape: kind,
                    ...(kind === 'roundRect' ? { rectRadius: inch(radius) } : {}),
                    ...(fill ? { fill } : {}),
                    ...(line && width > 0 ? { line: { ...line, width: pt(width) } } : {}),
                    margin: margins(...pad),
                    align: side === 'left' || side === 'right' ? 'left' : 'center',
                    valign: 'middle',
                    ...color,
                    fontSize: pt(size),
                    fontFace: pptFont(el.customFontFamily || resolveFontFamily(el, theme)),
                });
                if (icon) {
                    const inside = Math.max(24, el.w * (1 - 2 * lost) - pad[1] - pad[3]);
                    const lines = (text, px) => (text ? Math.ceil((text.length * px * 0.55) / inside) * px * 1.24 : 0);
                    const height = 36 + lines(el.text, size) + lines(el.subtitle, small);
                    await place(iconSvg(icon.paths, el.iconColor || (line ? el.stroke : `#${color.color}`), 1.9), {
                        x: side === 'left' ? el.x + 16 : side === 'right' ? el.x + el.w - 42 : el.x + el.w / 2 - 13,
                        y: side === 'top' ? el.y + Math.max(8, (el.h - height) / 2) : el.y + el.h / 2 - 13,
                        w: 26,
                        h: 26,
                    }, { fit: 'contain' });
                }
                if (el.badge) {
                    const w = Math.max(24, el.badge.length * 8 + 12);
                    slide.addText(el.badge, {
                        ...box({ x: el.x + el.w - w - 10, y: el.y + 10, w, h: 20 }),
                        shape: 'roundRect', rectRadius: inch(10), lang, margin: 0, align: 'center', valign: 'middle', bold: true,
                        fill: pptColor(el.badgeColor || '#18181b', 0.12) || undefined,
                        ...(pptColor(el.badgeColor) || color), fontSize: pt(11), fontFace: pptFont(theme.bodyFont),
                    });
                }
            }
        }
    }
    return { pptx, missing };
}

/** Draws a picture as PowerPoint shows it: cropped, its corners rounded. WebP and SVG are not read by every version. */
async function drawPicture(src, w, h, { fit = 'cover', radius = 0 } = {}) {
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.src = src;
    try {
        await img.decode();
        const scale = src.startsWith('data:image/svg') ? 4 : 1.5;
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(w * scale));
        canvas.height = Math.max(1, Math.round(h * scale));
        const ctx = canvas.getContext('2d');
        ctx.scale(scale, scale);
        if (radius > 0) {
            ctx.roundRect(0, 0, w, h, Math.min(radius, w / 2, h / 2));
            ctx.clip();
        }
        const ratio = (fit === 'contain' ? Math.min : Math.max)(w / img.naturalWidth, h / img.naturalHeight);
        const [iw, ih] = [img.naturalWidth * ratio, img.naturalHeight * ratio];
        ctx.drawImage(img, (w - iw) / 2, (h - ih) / 2, iw, ih);
        return canvas.toDataURL('image/png');
    } catch {
        return null;
    }
}

/** Downloads the presentation, and says how many of its pictures could not be read. */
export async function exportPptx(content, title) {
    const { pptx, missing } = await deckToPptx(content, title, drawPicture);
    const name = String(title || '').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').trim().slice(0, 120); // eslint-disable-line no-control-regex
    await pptx.writeFile({ fileName: `${name || 'Presentation'}.pptx` });
    return missing;
}
