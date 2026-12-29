/**
 * A slide as a list of paths, texts and pictures, each at its place: what a server without a browser needs to write a PDF
 * or an SVG that looks like the editor. Pure: `measure(text, style, size)` gives the width of a text in the fonts of who draws.
 */
import { VISUAL_ICONS } from './visuals/visual-icons.js';
import { adaptElementForDarkUi, isDarkHexSurface } from './visuals/visual-dark-adapt.js';
import { explodeVisualToSlideElements } from './visuals/visual-layouts.js';
import { cleanEllipsePath, cleanPolygonPath, cleanRoundedRectPath, sketchEllipsePaths, sketchPolygonPaths, sketchRoundedRectPaths } from './visuals/visual-sketch.js';
import { SLIDE_H, SLIDE_W, barsLayout, escapeHtml, getTheme } from './slide-deck.js';
import { buildConnectorPaths, buildElementMap, buildSmoothFreehandPath } from './scene-geometry.js';
import { diamondPoints, resolveContrastTextColor, resolveFontFamily, resolveTextColor } from './slide-print.js';
import { htmlToRuns } from './slide-text.js';

/** The elements of a slide as they are drawn: diagrams opened into their shapes, colors for a dark slide, back to front. */
export function drawnElements(slide, theme) {
    const dark = isDarkHexSurface(slide.bg || theme.bg) || theme.id === 'dark';
    const order = (el) => el.zIndex ?? (el.type === 'connector' ? 5 : 1);
    return (slide.elements || [])
        // A diagram opened into its own shapes and texts, as « Dissocier » does in the editor.
        .flatMap((el) => (el.type === 'visual' ? explodeVisualToSlideElements(el.spec, el, el.zIndex || 1).map((part) => ({ ...part, zIndex: (el.zIndex || 1) + (part.zIndex || 0) / 1000 })) : [el]))
        .map((el) => (dark ? adaptElementForDarkUi(el, { cardDarkBg: '#1f1f24' }) : el))
        .sort((a, b) => order(a) - order(b));
}

/** 'serif' | 'hand' | 'mono' | 'sans': the families a server has. */
export function familyOf(stack) {
    const names = String(stack || '').toLowerCase().replace(/sans-serif/g, '');
    if (/mono|consolas|menlo/.test(names)) return 'mono';
    if (/caveat|patrick|comic|cursive/.test(names)) return 'hand';
    return /serif|georgia|newsreader|playfair|times|garamond/.test(names) ? 'serif' : 'sans';
}

/** The lines of runs in a width: `[{ runs: [{ text, x, ...style }], width }]`. A word longer than the line is cut. */
function wrap(runs, width, size, measure) {
    const lines = [{ runs: [], width: 0 }];
    const add = (text, run, w) => {
        const line = lines[lines.length - 1];
        const last = line.runs[line.runs.length - 1];
        if (last?.from === run) last.text += text;
        else line.runs.push({ ...run, from: run, text, x: line.width });
        line.width += w;
    };
    for (const run of runs) {
        for (const part of run.text.split(/([ \n\t]+)/)) {
            if (!part) continue;
            const line = lines[lines.length - 1];
            const blank = !part.trim();
            const word = blank ? ' ' : part;
            const w = measure(word, run, size);
            if (blank) {
                if (line.runs.length) add(word, run, w);
            } else if (line.width + w <= width || (!line.runs.length && w <= width)) {
                add(word, run, w);
            } else {
                if (line.runs.length) lines.push({ runs: [], width: 0 });
                if (w <= width) add(word, run, w);
                else {
                    for (const letter of word) {
                        const l = measure(letter, run, size);
                        if (lines[lines.length - 1].width + l > width && lines[lines.length - 1].runs.length) lines.push({ runs: [], width: 0 });
                        add(letter, run, l);
                    }
                }
            }
        }
    }
    return lines;
}

/** Paragraphs in a box, as `slide-text.css` sets them. `style` is that of the box, over which the marks of a run win. */
function textBlock(paragraphs, { width, size, line, style, measure }) {
    const out = [];
    let y = 0;
    let number = [];
    paragraphs.forEach((runs, i) => {
        const { bullet, indentLevel = 0 } = runs[0] || {};
        const listed = Boolean(bullet) || (indentLevel > 0);
        if (i) y += size * (listed && out.listed ? 0.22 : 0.35);
        if (!bullet) number = listed ? number : [];
        else number = [...number.slice(0, indentLevel), (number[indentLevel] || 0) + 1];
        const indent = listed ? size * 1.3 * (indentLevel + 1) : 0;
        const styled = runs.map((r) => ({ ...style, ...r }));
        for (const [n, row] of wrap(styled, Math.max(size, width - indent), size, measure).entries()) {
            const mark = bullet && n === 0 ? (bullet === true ? '•' : `${number[indentLevel]}.`) : null;
            out.push({ y, height: size * line, indent, width: row.width, size, runs: row.runs, ...(mark ? { mark: { ...style, text: mark, x: -size * 0.35 - measure(mark, style, size) } } : {}) });
            y += size * line;
        }
        out.listed = listed;
    });
    return { rows: out, height: y };
}

const paragraphsOf = (html, linkColor) => {
    const out = [[]];
    for (const { text, options: o } of htmlToRuns(html, linkColor)) {
        out[out.length - 1].push({
            text,
            ...(o.bold ? { bold: true } : {}), ...(o.italic ? { italic: true } : {}), ...(o.underline || o.hyperlink ? { underline: true } : {}), ...(o.strike ? { strike: true } : {}),
            ...(o.fontFace ? { family: 'mono' } : {}), ...(o.hyperlink ? { href: o.hyperlink.url } : {}), ...(o.bullet ? { bullet: o.bullet } : {}), ...(o.indentLevel ? { indentLevel: o.indentLevel } : {}),
        });
        if (o.breakLine) out.push([]);
    }
    return out;
};

const lineOf = (size) => (size >= 48 ? 1.12 : size >= 32 ? 1.2 : 1.42);

/**
 * What to draw, in order, in the 1280 × 720 points of a slide:
 * `{ type: 'path', d, x, y, scale, fill, stroke, width, opacity, dashed }`,
 * `{ type: 'text', x, y, size, color, opacity, runs: [{ text, x, family, bold, italic, underline, strike, href }] }` (y: the base of the letters),
 * `{ type: 'image', src, x, y, w, h, fit, radius, alt }`.
 */
export function slideOps(slide, themeId, measure) {
    const theme = getTheme(themeId);
    const background = slide.bg || theme.bg;
    const ops = [{ type: 'path', d: cleanRoundedRectPath(0, 0, SLIDE_W, SLIDE_H, 0), fill: background }];
    const path = (d, look) => { if (d) ops.push({ type: 'path', d, ...look }); };
    const write = (rows, x, y, width, { align = 'left', color, opacity = 1 }) => {
        for (const row of rows) {
            const left = x + row.indent + (align === 'center' ? (width - row.indent - row.width) / 2 : align === 'right' ? width - row.indent - row.width : 0);
            const runs = [...(row.mark ? [row.mark] : []), ...row.runs].map(({ from, bullet, indentLevel, ...run }) => run);
            if (runs.length) ops.push({ type: 'text', x: left, y: y + row.y + row.height / 2 + row.size * 0.355, size: row.size, color, opacity, runs });
        }
    };

    const elements = drawnElements(slide, theme);
    const byId = buildElementMap(elements);
    for (const el of elements) {
        const at = { x: el.x, y: el.y };
        if (el.type === 'text') {
            const size = el.fontSize || 24;
            const pad = el.padding ?? 8;
            const color = resolveTextColor(el, theme);
            if (el.bgColor) path(cleanRoundedRectPath(0, 0, el.w, el.h, Math.min(el.borderRadius || 0, el.w / 2, el.h / 2)), { ...at, fill: el.bgColor });
            const style = { family: familyOf(resolveFontFamily(el, theme)), ...(Number(el.fontWeight) >= 600 || el.fontWeight === 'bold' ? { bold: true } : {}) };
            const { rows, height } = textBlock(paragraphsOf(el.html, color), { width: el.w - 2 * pad, size, line: lineOf(size), style, measure });
            const free = el.h - 2 * pad - height;
            write(rows, el.x + pad, el.y + pad + (el.valign === 'middle' ? free / 2 : el.valign === 'bottom' ? free : 0), el.w - 2 * pad, { align: el.align, color });
        } else if (el.type === 'image') {
            if (el.src) ops.push({ type: 'image', ...at, w: el.w, h: el.h, src: el.src, fit: el.fit === 'contain' ? 'contain' : 'cover', radius: el.borderRadius ?? 12, alt: el.alt || '' });
        } else if (el.type === 'icon') {
            icon(el.icon, el.x + (el.w - Math.min(el.w, el.h)) / 2, el.y + (el.h - Math.min(el.w, el.h)) / 2, Math.min(el.w, el.h), el.color || theme.text, el.strokeWidth || 1.9, el.opacity ?? 1);
        } else if (el.type === 'freehand') {
            path(buildSmoothFreehandPath(el.points, el.w, el.h), { ...at, stroke: el.stroke || '#1f2328', width: el.strokeWidth || 3.5, opacity: el.opacity ?? (el.highlighter ? 0.36 : 1) });
        } else if (el.type === 'connector') {
            const built = buildConnectorPaths(el, byId);
            const look = { stroke: el.stroke || theme.muted, width: el.strokeWidth || 2.2 };
            path(built.path, { ...look, dashed: Boolean(el.dashed) });
            path(built.arrowEndPath, look);
            path(built.arrowStartPath, look);
            if (el.label) {
                const w = Math.max(60, measure(el.label, { family: 'sans', bold: true }, 13) + 20);
                path(cleanRoundedRectPath(0, 0, w, 24, 8), { x: built.labelPoint.x - w / 2, y: built.labelPoint.y - 12, fill: background, stroke: theme.border, width: 1 });
                centered(el.label, built.labelPoint.x, built.labelPoint.y, 13, theme.text, { bold: true });
            }
        } else if (el.type === 'table') {
            table(el);
        } else if (el.type === 'shape') {
            shape(el);
        }
    }
    return ops;

    function icon(name, x, y, side, stroke, width, opacity = 1) {
        for (const d of (VISUAL_ICONS[name] || VISUAL_ICONS.sparkles).paths) path(d, { x, y, scale: side / 24, stroke, width, opacity });
    }

    function centered(text, x, y, size, color, style = {}, opacity = 1) {
        const run = { family: 'sans', ...style, text, x: 0 };
        ops.push({ type: 'text', x: x - measure(text, run, size) / 2, y: y + size * 0.355, size, color, opacity, runs: [run] });
    }

    function table(el) {
        const bars = barsLayout(el);
        if (bars) {
            for (const b of bars) {
                const { rows } = textBlock([[{ text: b.label }]], { width: b.x - 12, size: b.size, line: 1.1, style: { family: 'sans' }, measure });
                write(rows, el.x, el.y + b.y + b.h / 2 - (rows.length * b.size * 1.1) / 2, b.x, { color: theme.text });
                path(cleanRoundedRectPath(0, 0, b.w, b.h, Math.min(4, b.w / 2)), { x: el.x + b.x, y: el.y + b.y, fill: el.stroke || theme.accent });
                const value = { family: 'sans', bold: true, text: b.text, x: 0 };
                ops.push({ type: 'text', x: el.x + b.x + b.w + 10, y: el.y + b.y + b.h / 2 + b.size * 0.355, size: b.size, color: theme.text, opacity: 1, runs: [value] });
            }
            return;
        }
        const size = el.fontSize || 20;
        const columns = Math.max(1, ...el.rows.map((r) => r.length));
        const w = el.w / columns;
        const head = el.headerRow !== false;
        const rows = el.rows.map((row, r) => row.map((cell) => textBlock([[{ text: String(cell) }]], { width: w - 28, size, line: 1.35, style: { family: 'sans', ...(head && r === 0 ? { bold: true } : {}) }, measure })));
        const tall = rows.map((row) => Math.max(size * 1.35, ...row.map((c) => c.height)) + 20);
        const spare = Math.max(0, el.h - tall.reduce((a, b) => a + b, 0)) / rows.length;
        const h = Math.max(el.h, tall.reduce((a, b) => a + b, 0));
        path(cleanRoundedRectPath(0, 0, el.w, h, 8), { ...at(el), fill: theme.bg });
        let y = el.y;
        rows.forEach((row, r) => {
            const height = tall[r] + spare;
            if (head && r === 0) path(cleanRoundedRectPath(0, 0, el.w, height, 8), { x: el.x, y, fill: theme.surface });
            row.forEach((cell, c) => write(cell.rows, el.x + c * w + 14, y + (height - cell.height) / 2, w - 28, { color: theme.text }));
            y += height;
            if (r < rows.length - 1) path(`M 0 0 L ${el.w} 0`, { x: el.x, y, stroke: theme.border, width: 1 });
        });
        for (let c = 1; c < columns; c += 1) path(`M 0 0 L 0 ${h}`, { x: el.x + c * w, y: el.y, stroke: theme.border, width: 1 });
        path(cleanRoundedRectPath(0, 0, el.w, h, 8), { ...at(el), stroke: theme.border, width: 1.5 });
    }

    function shape(el) {
        const sw = Math.max(0, Number(el.strokeWidth) || 0);
        const pad = Math.max(sw / 2 + 1, 3);
        const iw = Math.max(2, el.w - pad * 2);
        const ih = Math.max(2, el.h - pad * 2);
        const stroke = el.stroke && el.stroke !== 'none' && sw > 0 ? el.stroke : null;
        const opacity = el.opacity ?? 1;
        if (el.shape === 'line' || el.shape === 'arrow') {
            const ink = el.stroke || theme.accent;
            const width = Math.max(2, sw);
            const end = Math.max(pad + 1, el.w - pad);
            const mid = el.h / 2;
            path(`M ${pad} ${mid} L ${el.shape === 'arrow' ? end - width * 2 : end} ${mid}`, { ...at(el), stroke: ink, width, opacity });
            if (el.shape === 'arrow') path(`M ${end - width * 4} ${mid - width * 2.4} L ${end} ${mid} L ${end - width * 4} ${mid + width * 2.4} Z`, { ...at(el), fill: ink, opacity });
            return;
        }
        const radius = Math.min(el.shape === 'rect' ? 0 : el.borderRadius ?? (el.shape === 'pill' ? 999 : 16), iw / 2, ih / 2);
        const [outline, sketch] = el.shape === 'ellipse'
            ? [cleanEllipsePath(el.w / 2, el.h / 2, iw / 2, ih / 2), () => sketchEllipsePaths(el.w / 2, el.h / 2, iw / 2, ih / 2, el.id, 1.15)]
            : el.shape === 'diamond'
                ? [cleanPolygonPath(diamondPoints(el.w, el.h, pad)), () => sketchPolygonPaths(diamondPoints(el.w, el.h, pad), el.id, 1.15)]
                : [cleanRoundedRectPath(pad, pad, iw, ih, radius), () => sketchRoundedRectPaths(pad, pad, iw, ih, radius, el.id, 1.15)];
        const fill = el.fill && el.fill !== 'transparent' && el.fill !== 'none' ? el.fill : null;
        if (el.sketch) {
            if (fill) path(outline, { ...at(el), fill, opacity });
            if (stroke) sketch().forEach((d, i) => path(d, { ...at(el), stroke, width: i ? Math.max(1, sw * 0.72) : sw, opacity: opacity * (i ? 0.65 : 1) }));
        } else if (fill || stroke) {
            path(outline, { ...at(el), fill, stroke, width: sw, opacity });
        }

        const color = resolveContrastTextColor(el.textColor, el.fill || 'transparent', theme);
        const side = VISUAL_ICONS[el.icon] ? el.iconSide || 'top' : null;
        const beside = side === 'left' || side === 'right';
        const [px, py] = el.shape === 'pill' ? [6, 2] : [16, 12];
        const width = Math.max(10, el.w - px * 2 - (beside ? 36 : 0));
        const style = { family: familyOf(el.customFontFamily || resolveFontFamily(el, theme)) };
        const title = el.text ? textBlock([[{ text: el.text }]], { width, size: el.fontSize || 22, line: 1.24, style: { ...style, bold: true }, measure }) : { rows: [], height: 0 };
        const small = el.subtitle ? textBlock([[{ text: el.subtitle }]], { width, size: el.subtitleSize || 15, line: 1.3, style, measure }) : { rows: [], height: 0 };
        const words = title.height + (small.height ? small.height + 4 : 0);
        const inner = Math.min(width, Math.max(0, ...title.rows.map((r) => r.width), ...small.rows.map((r) => r.width)));
        let top = el.y + py + (el.h - 2 * py - words - (side === 'top' ? 26 + (words ? 10 : 0) : 0)) / 2;
        let left = el.x + px;
        if (side) {
            const start = el.x + (el.w - (beside ? inner + (inner ? 36 : 26) : 26)) / 2;
            const ink = el.iconColor || stroke || el.textColor || theme.text;
            if (side === 'top') { icon(el.icon, start, top, 26, ink, 1.9, opacity); top += 36; }
            else { icon(el.icon, side === 'left' ? start : start + inner + 10, el.y + el.h / 2 - 13, 26, ink, 1.9, opacity); left = side === 'left' ? start + 36 : start; }
        }
        write(title.rows, left, top, width, { align: beside ? 'left' : 'center', color, opacity });
        write(small.rows, left, top + title.height + (title.height ? 4 : 0), width, { align: beside ? 'left' : 'center', color, opacity: opacity * 0.75 });
        if (el.badge) {
            const w = Math.max(24, measure(el.badge, { family: 'sans', bold: true }, 11) + 12);
            const ink = el.badgeColor || '#18181b';
            path(cleanRoundedRectPath(0, 0, w, 18, 9), { x: el.x + el.w - w - 10, y: el.y + 10, fill: ink, opacity: 0.12 });
            centered(el.badge, el.x + el.w - 10 - w / 2, el.y + 19, 11, el.badgeColor || color, { bold: true });
        }
    }

    function at(el) { return { x: el.x, y: el.y }; }
}

/**
 * What the project adds on every slide, over the elements and never among them: the band and the logo of the company, a
 * mention. The editor, the PDF, the SVG and PowerPoint draw the same.
 */
export function frameOps({ band = null, logo = null, mention = '', background = '#ffffff' }) {
    const color = isDarkHexSurface(background) ? '#a1a1aa' : '#6b7280';
    const by = logo ? Math.min(150 / logo.width, 34 / logo.height) : 0;
    return [
        ...(band ? [{ type: 'path', d: cleanRoundedRectPath(0, 0, SLIDE_W, 6, 0), fill: band }] : []),
        ...(logo ? [{ type: 'image', src: logo.uri, x: SLIDE_W - 48 - logo.width * by, y: 22, w: logo.width * by, h: logo.height * by, fit: 'contain', radius: 0, alt: 'Logo' }] : []),
        ...(mention ? [{ type: 'text', x: 48, y: 702, size: 13, color, opacity: 1, runs: [{ family: 'sans', text: mention, x: 0 }] }] : []),
    ];
}

const round = (n) => Math.round(n * 100) / 100;

/** Those operations as SVG. `font(run)` gives the family to write; every value of the slide is escaped. */
export function opsToSvg(ops, font = (run) => ({ serif: 'Georgia, serif', mono: 'monospace', hand: 'cursive' }[run.family] || 'sans-serif'), id = 's') {
    return ops.map((op, i) => {
        if (op.type === 'path') {
            const move = op.x || op.y || op.scale ? ` transform="translate(${round(op.x || 0)} ${round(op.y || 0)})${op.scale ? ` scale(${round(op.scale * 100) / 100})` : ''}"` : '';
            const ink = op.stroke ? ` stroke="${escapeHtml(op.stroke)}" stroke-width="${round(op.width || 1)}" stroke-linecap="round" stroke-linejoin="round"${op.dashed ? ' stroke-dasharray="7 6"' : ''}` : '';
            return `<path d="${escapeHtml(op.d)}" fill="${escapeHtml(op.fill || 'none')}"${ink}${(op.opacity ?? 1) < 1 ? ` opacity="${round(op.opacity)}"` : ''}${move}/>`;
        }
        if (op.type === 'image') {
            const clip = `${id}-${i}`;
            return `<clipPath id="${clip}"><rect x="${op.x}" y="${op.y}" width="${op.w}" height="${op.h}" rx="${op.radius || 0}"/></clipPath>`
                + `<image x="${op.x}" y="${op.y}" width="${op.w}" height="${op.h}" href="${escapeHtml(op.src)}" clip-path="url(#${clip})" preserveAspectRatio="xMidYMid ${op.fit === 'contain' ? 'meet' : 'slice'}"><title>${escapeHtml(op.alt)}</title></image>`;
        }
        return op.runs.map((run) => {
            const lines = [run.underline ? 'underline' : '', run.strike ? 'line-through' : ''].filter(Boolean).join(' ');
            return `<text x="${round(op.x + run.x)}" y="${round(op.y)}" font-size="${round(op.size)}" font-family="${escapeHtml(font(run))}" fill="${escapeHtml(op.color)}" xml:space="preserve"`
                + `${run.bold ? ' font-weight="700"' : ''}${run.italic ? ' font-style="italic"' : ''}${lines ? ` text-decoration="${lines}"` : ''}${(op.opacity ?? 1) < 1 ? ` opacity="${round(op.opacity)}"` : ''}>${escapeHtml(run.text)}</text>`;
        }).join('');
    }).join('');
}
