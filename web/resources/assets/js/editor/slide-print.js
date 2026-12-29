/**
 * A slide as static HTML, without React: printed by the browser (`Slides.jsx`), by the server
 * (`visuals/slides-pdf-renderer.js`) and read by the PowerPoint export (`slide-pptx.js`).
 */
import { VISUAL_ICONS } from './visuals/visual-icons.js';
import { adaptElementForDarkUi, isDarkHexSurface } from './visuals/visual-dark-adapt.js';
import {
    cleanEllipsePath,
    cleanPolygonPath,
    cleanRoundedRectPath,
    sketchEllipsePaths,
    sketchPolygonPaths,
    sketchRoundedRectPaths,
} from './visuals/visual-sketch.js';
import { renderVisualSvgString } from './visuals/visual-svg.js';
import { SLIDE_H, SLIDE_W, barsHtml, escapeHtml, getTheme, isRichHtmlEmpty, sanitizeSlideHtml } from './slide-deck.js';
import { buildConnectorPaths, buildElementMap, buildSmoothFreehandPath } from './scene-geometry.js';

export const HAND_FONT = '"Caveat", "Patrick Hand", "Comic Sans MS", "Segoe Print", cursive';

export function resolveTextColor(el, theme) {
    if (el.color) return el.color;
    if (el.tone === 'muted') return theme.muted;
    if (el.tone === 'accent') return theme.accent;
    return theme.text;
}

export function resolveFontFamily(el, theme) {
    if (el.customFontFamily) return el.customFontFamily;
    if (el.fontFamily === 'heading') return theme.headingFont;
    if (el.fontFamily === 'hand') return HAND_FONT;
    if (el.fontFamily === 'mono') return 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace';
    return theme.bodyFont;
}

export function justifyForValign(valign) {
    if (valign === 'middle') return 'center';
    if (valign === 'bottom') return 'flex-end';
    return 'flex-start';
}

export function hexLuminance(hex) {
    if (typeof hex !== 'string' || !/^#[0-9a-f]{3,6}$/i.test(hex.trim())) return null;
    let h = hex.trim().slice(1);
    if (h.length === 3) h = h.split('').map((c) => c + c).join('');
    const r = parseInt(h.slice(0, 2), 16) / 255;
    const g = parseInt(h.slice(2, 4), 16) / 255;
    const b = parseInt(h.slice(4, 6), 16) / 255;
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function resolveContrastTextColor(explicitColor, fill, theme) {
    if (explicitColor) return explicitColor;
    const lum = hexLuminance(fill);
    if (lum !== null) {
        return lum > 0.56 ? '#1f2328' : '#f4f4f5';
    }
    return theme.text;
}

export function diamondPoints(w, h, pad) {
    return [
        [w / 2, pad],
        [w - pad, h / 2],
        [w / 2, h - pad],
        [pad, h / 2],
    ];
}

function connectorLabel(label, { x, y }, theme, bg) {
    const w = Math.max(60, label.length * 9 + 20);
    return `<rect x="${x - w / 2}" y="${y - 13}" width="${w}" height="24" rx="8" fill="${bg}" stroke="${theme.border}" /><text x="${x}" y="${y}" text-anchor="middle" dominant-baseline="central" fill="${theme.text}" font-family="${escapeHtml(theme.bodyFont)}" font-size="13" font-weight="500">${escapeHtml(label)}</text>`;
}

/** Generate exact static HTML for landscape PDF printing (`window.print`) supporting all unified elements. */
export function renderSlidePrintHtml(slide, themeId = 'minimal', { width = SLIDE_W, height = SLIDE_H } = {}) {
    const theme = getTheme(themeId);
    const bg = slide?.bg || theme.bg;
    const darkSurface = isDarkHexSurface(bg) || theme.id === 'dark';
    const rawElements = [...(slide?.elements || [])].sort((a, b) => (a.zIndex || 0) - (b.zIndex || 0));
    const elements = darkSurface
        ? rawElements.map((el) => adaptElementForDarkUi(el, { cardDarkBg: '#1f1f24' }))
        : rawElements;
    const byId = buildElementMap(elements);

    const connectors = elements.filter((e) => e.type === 'connector');
    const connectorLayer = connectors.length > 0
        ? `<svg width="${width}" height="${height}" viewBox="0 0 ${width} ${height}" style="position:absolute;inset:0;z-index:5;overflow:visible;">${connectors.map((c) => {
            const built = buildConnectorPaths(c, byId);
            const col = escapeHtml(c.stroke || theme.muted);
            const sw = c.strokeWidth || 2.2;
            const dash = c.dashed ? ' stroke-dasharray="7 6"' : '';
            return `<path d="${built.path}" fill="none" stroke="${col}" stroke-width="${sw}"${dash} stroke-linecap="round" stroke-linejoin="round" />`
                + (built.arrowEndPath ? `<path d="${built.arrowEndPath}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />` : '')
                + (built.arrowStartPath ? `<path d="${built.arrowStartPath}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />` : '')
                + (c.label ? connectorLabel(c.label, built.labelPoint, theme, bg) : '');
        }).join('')}</svg>`
        : '';

    const body = elements.filter((e) => e.type !== 'connector').map((el) => {
        const boxStyle = `position:absolute;left:${el.x}px;top:${el.y}px;width:${el.w}px;height:${el.h}px;z-index:${el.zIndex || 1};box-sizing:border-box;overflow:hidden;`;

        if (el.type === 'text') {
            if (isRichHtmlEmpty(el.html)) return '';
            const color = resolveTextColor(el, theme);
            // The quotes of a font name would close the attribute, and lose the size and the weight written after it.
            const font = escapeHtml(resolveFontFamily(el, theme));
            const lh = el.fontSize >= 48 ? 1.12 : el.fontSize >= 32 ? 1.2 : 1.42;
            const bgCss = el.bgColor ? `background:${el.bgColor};border-radius:${el.borderRadius || 0}px;` : '';
            return `<div class="slide-tiptap" style="${boxStyle}${bgCss}display:flex;flex-direction:column;justify-content:${justifyForValign(el.valign)};text-align:${el.align || 'left'};color:${color};font-family:${font};font-size:${el.fontSize || 24}px;font-weight:${el.fontWeight || '400'};line-height:${lh};padding:${el.padding ?? 8}px;">${sanitizeSlideHtml(el.html)}</div>`;
        }

        if (el.type === 'image' && el.src) {
            return `<div style="${boxStyle}border-radius:${el.borderRadius ?? 12}px;"><img src="${escapeHtml(el.src)}" alt="${escapeHtml(el.alt || '')}" style="width:100%;height:100%;object-fit:${el.fit === 'contain' ? 'contain' : 'cover'};display:block;" /></div>`;
        }

        if (el.type === 'shape') {
            const sw = Math.max(0, Number(el.strokeWidth) || 0);
            const pad = Math.max(sw / 2 + 1, 3);
            const iw = Math.max(2, el.w - pad * 2);
            const ih = Math.max(2, el.h - pad * 2);
            const fill = el.fill || 'transparent';
            const stroke = el.stroke || 'none';
            const rx = el.borderRadius ?? (el.shape === 'pill' ? Math.min(iw, ih) / 2 : el.shape === 'rect' ? 0 : 16);
            let shapeSvg = '';
            if (el.shape === 'ellipse') {
                if (el.sketch) {
                    const f = cleanEllipsePath(el.w / 2, el.h / 2, iw / 2, ih / 2);
                    const ps = sketchEllipsePaths(el.w / 2, el.h / 2, iw / 2, ih / 2, el.id, 1.15);
                    shapeSvg = `<path d="${f}" fill="${fill}" />` + ps.map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-opacity="${i === 0 ? 1 : 0.65}" stroke-linecap="round" />`).join('');
                } else {
                    shapeSvg = `<ellipse cx="${el.w / 2}" cy="${el.h / 2}" rx="${iw / 2}" ry="${ih / 2}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
                }
            } else if (el.shape === 'diamond') {
                const pts = diamondPoints(el.w, el.h, pad);
                const f = cleanPolygonPath(pts);
                shapeSvg = el.sketch
                    ? `<path d="${f}" fill="${fill}" />` + sketchPolygonPaths(pts, el.id, 1.15).map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-linecap="round" />`).join('')
                    : `<path d="${f}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
            } else if (el.shape === 'line') {
                shapeSvg = `<line x1="${pad}" y1="${el.h / 2}" x2="${Math.max(pad + 1, el.w - pad)}" y2="${el.h / 2}" stroke="${el.stroke || theme.accent}" stroke-width="${Math.max(2, sw)}" stroke-linecap="round" />`;
            } else if (el.shape === 'arrow') {
                const mid = `p_arr_${escapeHtml(el.id)}`;
                shapeSvg = `<defs><marker id="${mid}" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M 0 1 L 10 5 L 0 9 z" fill="${el.stroke || theme.accent}" /></marker></defs><line x1="${pad}" y1="${el.h / 2}" x2="${Math.max(pad + 1, el.w - pad - 4)}" y2="${el.h / 2}" stroke="${el.stroke || theme.accent}" stroke-width="${Math.max(2, sw)}" stroke-linecap="round" marker-end="url(#${mid})" />`;
            } else {
                const effRx = el.shape === 'rect' ? 0 : Math.min(rx, iw / 2, ih / 2);
                if (el.sketch) {
                    const f = cleanRoundedRectPath(pad, pad, iw, ih, effRx);
                    const ps = sketchRoundedRectPaths(pad, pad, iw, ih, effRx, el.id, 1.15);
                    shapeSvg = `<path d="${f}" fill="${fill}" />` + ps.map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-opacity="${i === 0 ? 1 : 0.65}" stroke-linecap="round" />`).join('');
                } else {
                    shapeSvg = `<rect x="${pad}" y="${pad}" width="${iw}" height="${ih}" rx="${effRx}" ry="${effRx}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
                }
            }
            const iconEntry = el.icon && VISUAL_ICONS[el.icon] ? VISUAL_ICONS[el.icon] : null;
            const iconColor = el.iconColor || (el.stroke && el.stroke !== 'none' ? el.stroke : (el.textColor || theme.text));
            const iconHtml = iconEntry
                ? `<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="${escapeHtml(iconColor)}" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;">${iconEntry.paths.map((p) => `<path d="${p}" />`).join('')}</svg>`
                : '';
            const font = escapeHtml(el.fontFamily === 'hand' ? HAND_FONT : theme.bodyFont);
            const txtColor = resolveContrastTextColor(el.textColor, fill, theme);
            const dir = el.iconSide === 'left' ? 'row' : el.iconSide === 'right' ? 'row-reverse' : 'column';
            const align = el.iconSide === 'left' || el.iconSide === 'right' ? 'left' : 'center';
            const labelHtml = (el.text || el.subtitle || iconHtml)
                ? `<div style="position:absolute;inset:0;display:flex;flex-direction:${dir};align-items:center;justify-content:center;gap:10px;padding:${el.shape === 'pill' ? '2px 6px' : '12px 16px'};text-align:${align};color:${txtColor};font-family:${font};${el.shape === 'pill' ? 'white-space:nowrap;' : ''}">${iconHtml}<div>${el.text ? `<div style="font-size:${el.fontSize || 22}px;font-weight:600;line-height:1.24;">${escapeHtml(el.text)}</div>` : ''}${el.subtitle ? `<div style="margin-top:4px;font-size:${el.subtitleSize || 15}px;opacity:0.75;line-height:1.3;">${escapeHtml(el.subtitle)}</div>` : ''}</div></div>`
                : '';
            const badgeHtml = el.badge
                ? `<span style="position:absolute;right:10px;top:10px;display:inline-grid;min-width:24px;place-items:center;border-radius:999px;padding:2px 6px;font-size:11px;font-weight:700;line-height:1;background:${escapeHtml(el.badgeColor ? `${el.badgeColor}20` : 'rgba(24,24,27,0.08)')};color:${escapeHtml(el.badgeColor || txtColor)};font-family:${escapeHtml(theme.bodyFont)};">${escapeHtml(el.badge)}</span>`
                : '';
            return `<div style="${boxStyle}opacity:${el.opacity ?? 1};overflow:visible;"><svg width="${el.w}" height="${el.h}" viewBox="0 0 ${el.w} ${el.h}" style="overflow:visible;">${shapeSvg}</svg>${labelHtml}${badgeHtml}</div>`;
        }

        if (el.type === 'icon') {
            const entry = VISUAL_ICONS[el.icon] || VISUAL_ICONS.sparkles;
            return `<div style="${boxStyle}opacity:${el.opacity ?? 1};display:flex;align-items:center;justify-content:center;"><svg width="${el.w}" height="${el.h}" viewBox="0 0 24 24" fill="none" stroke="${escapeHtml(el.color || theme.text)}" stroke-width="${el.strokeWidth || 1.9}" stroke-linecap="round" stroke-linejoin="round">${entry.paths.map((p) => `<path d="${p}" />`).join('')}</svg></div>`;
        }

        if (el.type === 'freehand') {
            const d = buildSmoothFreehandPath(el.points, el.w, el.h);
            return `<div style="${boxStyle}overflow:visible;"><svg width="${el.w}" height="${el.h}" viewBox="0 0 ${el.w} ${el.h}" style="overflow:visible;"><path d="${d}" fill="none" stroke="${escapeHtml(el.stroke || '#1f2328')}" stroke-width="${el.strokeWidth || 3.5}" stroke-opacity="${el.opacity ?? 1}" stroke-linecap="round" stroke-linejoin="round" /></svg></div>`;
        }

        if (el.type === 'visual' && el.spec) {
            return `<div style="${boxStyle}display:flex;align-items:center;justify-content:center;">${renderVisualSvgString(el.spec, { darkUi: darkSurface, transparentBg: darkSurface }).replace('<svg ', '<svg style="width:100%;height:100%;" ')}</div>`;
        }

        if (el.type === 'table' && Array.isArray(el.rows) && el.rows.length) {
            const bars = barsHtml(el, theme);
            if (bars) return `<div style="${boxStyle}color:${theme.text};">${bars}</div>`;
            const head = el.headerRow !== false;
            const trs = el.rows.map((r, ri) => {
                const bgRow = head && ri === 0 ? `background:${theme.surface};font-weight:600;` : '';
                const tds = r.map((c) => `<td style="border:1px solid ${theme.border};padding:10px 14px;">${escapeHtml(c) || '&nbsp;'}</td>`).join('');
                return `<tr style="${bgRow}">${tds}</tr>`;
            }).join('');
            return `<div style="${boxStyle}border:1.5px solid ${theme.border};border-radius:8px;background:${theme.bg};font-size:${el.fontSize || 20}px;color:${theme.text};"><table style="width:100%;height:100%;border-collapse:collapse;table-layout:fixed;"><tbody>${trs}</tbody></table></div>`;
        }

        return '';
    }).join('');

    return `<section class="slides-print-page" style="position:relative;width:${width}px;height:${height}px;overflow:hidden;background:${bg};color:${theme.text};font-family:${escapeHtml(theme.bodyFont)};">${connectorLayer}${body}</section>`;
}
