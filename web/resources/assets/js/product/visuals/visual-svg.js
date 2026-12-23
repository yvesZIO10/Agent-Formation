/**
 * Unified pure-JS SVG serializer for DemoBox visuals (`VisualSpec` & atomic `DesignCanvas` elements).
 * Zero React/DOM dependency so it runs identically in:
 * - Browser (`VisualRenderer.jsx`, Chat `ChatMarkdown`, SVG/HD PNG download)
 * - Headless Chromium PDF (`visual-pdf-renderer.js` -> `StudioPdfRenderer` / `demo-browser`)
 * - Node unit tests (`node --test`)
 */

import { VISUAL_ICONS } from './visual-icons.js';
import { canvasDimensions, compileVisualScene } from './visual-layouts.js';
import { getVisualStyle } from './visual-styles.js';
import {
    BRAND_KIT_PALETTE_ID,
    isDarkBrandKitSnapshot,
    resolveVisualStyleWithBrandKit,
} from './visual-brand-kit.js';
import {
    cleanEllipsePath,
    cleanPolygonPath,
    cleanRoundedRectPath,
    sketchEllipsePaths,
    sketchPolygonPaths,
    sketchRoundedRectPaths,
} from './visual-sketch.js';
import { adaptElementForDarkUi, isDarkVisualStyle, parseHexRgba, rgbLuminance } from './visual-dark-adapt.js';
import {
    buildConnectorPaths,
    buildElementMap,
    buildSmoothFreehandPath,
    computeTightVisualFrame,
} from '../canvas/scene-geometry.js';
import { getTheme, sanitizeSlideHtml } from '../canvas/slide-deck.js';
import { safeElementValues } from './visual-spec.js';

const HAND_FONT = '"Caveat", "Patrick Hand", "Comic Sans MS", "Segoe Print", cursive, sans-serif';

export function escapeXml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function diamondPoints(w, h, pad) {
    return [
        [w / 2, pad],
        [w - pad, h / 2],
        [w / 2, h - pad],
        [pad, h / 2],
    ];
}

function resolveContrastTextColor(preferred, fill, fallback) {
    if (preferred) return preferred;
    const p = parseHexRgba(fill);
    if (p && p.a >= 0.5) {
        return rgbLuminance(p.r, p.g, p.b) < 0.42 ? '#ffffff' : '#18181b';
    }
    return fallback || '#18181b';
}

function justifyForValign(valign) {
    if (valign === 'middle') return 'center';
    if (valign === 'bottom') return 'flex-end';
    return 'flex-start';
}

function toXhtmlFragment(html) {
    const clean = sanitizeSlideHtml(html || '');
    // Ensure HTML void elements are XML self-closing for strict SVG <foreignObject> compatibility.
    return clean
        .replace(/<br\s*>/gi, '<br/>')
        .replace(/<hr\s*>/gi, '<hr/>')
        .replace(/&nbsp;/gi, '&#160;');
}

function isHtmlEmpty(html) {
    const stripped = String(html || '')
        .replace(/<[^>]+>/g, '')
        .replace(/&nbsp;|&#160;/gi, '')
        .trim();
    return stripped.length === 0;
}

/** Compute exact text & icon layout coordinates inside a compiled scene node. */
export function computeNodeInternals(node) {
    const hasIcon = Boolean(node.icon && VISUAL_ICONS[node.icon]);
    const hasDesc = node.descLines.length > 0;
    const iconSize = node.iconSize || 28;
    const labelLH = node.labelSize * 1.24;
    const descLH = node.descSize * 1.32;
    const labelBlockH = node.labelLines.length * labelLH;
    const descBlockH = hasDesc ? node.descLines.length * descLH + 6 : 0;

    if (node.layoutKind === 'stacked') {
        const iconBlock = hasIcon ? iconSize + 12 : 0;
        const totalH = iconBlock + labelBlockH + descBlockH;
        const top = node.y + Math.max(14, (node.h - totalH) / 2);
        const cx = node.x + node.w / 2;
        return {
            iconPos: hasIcon ? { x: cx - iconSize / 2, y: top } : null,
            textAnchor: 'middle',
            textX: cx,
            labelStartY: top + iconBlock + node.labelSize * 0.85,
            descStartY: top + iconBlock + labelBlockH + 8 + node.descSize * 0.85,
            labelLH,
            descLH,
        };
    }

    if (node.layoutKind === 'tier') {
        const totalH = labelBlockH + descBlockH;
        const top = node.y + Math.max(8, (node.h - totalH) / 2);
        const cx = node.x + node.w / 2;
        return {
            iconPos: hasIcon ? { x: node.x + Math.max(18, node.w * 0.14), y: node.y + (node.h - iconSize) / 2 } : null,
            textAnchor: 'middle',
            textX: cx,
            labelStartY: top + node.labelSize * 0.85,
            descStartY: top + labelBlockH + 5 + node.descSize * 0.85,
            labelLH,
            descLH,
        };
    }

    const padX = 18;
    const iconOnRight = node.iconSide === 'right';
    const totalTextH = labelBlockH + descBlockH;
    const textTop = node.y + Math.max(12, (node.h - totalTextH) / 2);

    const iconX = iconOnRight
        ? (node.x + node.w - padX - iconSize)
        : (node.x + padX);
    const iconY = hasDesc ? (node.y + Math.min(20, (node.h - iconSize) / 2)) : (node.y + (node.h - iconSize) / 2);

    const textX = iconOnRight
        ? (node.x + padX)
        : (node.x + padX + (hasIcon ? iconSize + 14 : 0));

    return {
        iconPos: hasIcon ? { x: iconX, y: iconY } : null,
        textAnchor: 'start',
        textX,
        labelStartY: textTop + node.labelSize * 0.85,
        descStartY: textTop + labelBlockH + 6 + node.descSize * 0.85,
        labelLH,
        descLH,
    };
}

/**
 * Render an edited atomic `DesignCanvas` element array (`spec.elements`) into a single responsive
 * vector `<svg viewBox="0 0 W H">` (pure SVG shapes/icons/connectors/freehand/images + XHTML foreignObject
 * for rich text boxes & tables).
 */
export function renderElementsSvgString(rawSpec, { transparentBg = false, darkUi = false, uidPrefix = 'vel', trimEmptyBottom = false, fitContent = false } = {}) {
    const spec = rawSpec && typeof rawSpec === 'object' ? rawSpec : {};
    const style = resolveVisualStyleWithBrandKit(getVisualStyle(spec.style), spec);
    const explicitDark = isDarkVisualStyle(style.id)
        || (spec.palette === BRAND_KIT_PALETTE_ID && isDarkBrandKitSnapshot(spec.brandKit));
    const adaptDark = Boolean(darkUi) && !explicitDark;
    const theme = getTheme(adaptDark || explicitDark ? 'dark' : 'minimal');
    const dims = canvasDimensions(spec.aspectRatio || '16:9');

    const rawElements = Array.isArray(spec.elements) ? spec.elements.map(safeElementValues) : [];
    const elements = adaptDark
        ? rawElements.map((el) => adaptElementForDarkUi(el, { cardDarkBg: '#2e2e2b' }))
        : rawElements;

    const useTight = Boolean(fitContent || trimEmptyBottom);
    let viewX = 0;
    let viewY = 0;
    let width = dims.width;
    let height = dims.height;

    if (useTight && elements.length > 0) {
        const tight = computeTightVisualFrame(elements, dims.width, dims.height, {
            padX: 24,
            padTop: 20,
            padBottom: 22,
            minW: 240,
            minH: 100,
        });
        viewX = tight.viewX;
        viewY = tight.viewY;
        width = tight.viewW;
        height = tight.viewH;
    } else {
        // Preserve nominal canvas aspect ratio while safely expanding if a dragged element reaches past the nominal edge
        for (const el of elements) {
            if (!el || el.type === 'connector') continue;
            const r = (Number(el.x) || 0) + (Number(el.w) || 0);
            const b = (Number(el.y) || 0) + (Number(el.h) || 0);
            if (r > width) width = Math.ceil(r + 8);
            if (b > height) height = Math.ceil(b + 8);
        }
    }

    const byId = buildElementMap(elements);
    const sorted = [...elements].sort((a, b) => {
        const za = a?.zIndex ?? (a?.type === 'connector' ? 5 : 1);
        const zb = b?.zIndex ?? (b?.type === 'connector' ? 5 : 1);
        return za - zb;
    });

    const defs = [];
    const uid = `${uidPrefix}_${Math.abs(elements.length * 37 + width * 7 + height * 13)}`;

    const useBg = !transparentBg || explicitDark || (style.bg && style.bg.toLowerCase() !== '#ffffff' && !adaptDark);
    const bgFill = adaptDark ? '#262624' : (style.bg || '#ffffff');
    const bgRect = (useBg && !transparentBg) || explicitDark
        ? `<rect x="${viewX}" y="${viewY}" width="${width}" height="${height}" rx="16" fill="${escapeXml(bgFill)}" />`
        : '';

    const layers = sorted.map((el, idx) => {
        if (!el || typeof el !== 'object') return '';
        const op = el.opacity ?? 1;
        const opAttr = op < 0.999 ? ` opacity="${op}"` : '';

        if (el.type === 'connector') {
            const built = buildConnectorPaths(el, byId);
            const col = escapeXml(el.stroke || theme.muted || '#57606a');
            const sw = el.strokeWidth || 2.1;
            const dash = el.dashed ? ' stroke-dasharray="7 6"' : '';
            return `<g${opAttr}>`
                + `<path d="${built.path}" fill="none" stroke="${col}" stroke-width="${sw}"${dash} stroke-linecap="round" stroke-linejoin="round" />`
                + (built.arrowEndPath ? `<path d="${built.arrowEndPath}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />` : '')
                + (built.arrowStartPath ? `<path d="${built.arrowStartPath}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />` : '')
                + `</g>`;
        }

        const x = Number(el.x) || 0;
        const y = Number(el.y) || 0;
        const w = Math.max(1, Number(el.w) || 1);
        const h = Math.max(1, Number(el.h) || 1);

        if (el.type === 'shape') {
            const sw = Math.max(0, Number(el.strokeWidth) || 0);
            const pad = Math.max(sw / 2 + 1, 2);
            const iw = Math.max(2, w - pad * 2);
            const ih = Math.max(2, h - pad * 2);
            const fill = escapeXml(el.fill || 'transparent');
            const stroke = escapeXml(el.stroke || 'none');
            const rx = el.borderRadius ?? (el.shape === 'pill' ? Math.min(iw, ih) / 2 : el.shape === 'rect' ? 0 : 16);

            let shapeSvg = '';
            if (el.shape === 'ellipse') {
                if (el.sketch) {
                    const f = cleanEllipsePath(w / 2, h / 2, iw / 2, ih / 2);
                    const ps = sketchEllipsePaths(w / 2, h / 2, iw / 2, ih / 2, el.id || `s${idx}`, 1.15);
                    shapeSvg = `<path d="${f}" fill="${fill}" />`
                        + ps.map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-opacity="${i === 0 ? 1 : 0.65}" stroke-linecap="round" />`).join('');
                } else {
                    shapeSvg = `<ellipse cx="${w / 2}" cy="${h / 2}" rx="${iw / 2}" ry="${ih / 2}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
                }
            } else if (el.shape === 'diamond') {
                const pts = diamondPoints(w, h, pad);
                const f = cleanPolygonPath(pts);
                shapeSvg = el.sketch
                    ? `<path d="${f}" fill="${fill}" />`
                        + sketchPolygonPaths(pts, el.id || `s${idx}`, 1.15).map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-linecap="round" />`).join('')
                    : `<path d="${f}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
            } else if (el.shape === 'line') {
                shapeSvg = `<line x1="${pad}" y1="${h / 2}" x2="${Math.max(pad + 1, w - pad)}" y2="${h / 2}" stroke="${escapeXml(el.stroke || theme.accent)}" stroke-width="${Math.max(2, sw)}" stroke-linecap="round" />`;
            } else if (el.shape === 'arrow') {
                const mid = `${uid}_arr_${idx}`;
                const arrCol = escapeXml(el.stroke || theme.accent);
                defs.push(`<marker id="${mid}" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M 0 1 L 10 5 L 0 9 z" fill="${arrCol}" /></marker>`);
                shapeSvg = `<line x1="${pad}" y1="${h / 2}" x2="${Math.max(pad + 1, w - pad - 4)}" y2="${h / 2}" stroke="${arrCol}" stroke-width="${Math.max(2, sw)}" stroke-linecap="round" marker-end="url(#${mid})" />`;
            } else {
                const effRx = el.shape === 'rect' ? 0 : Math.min(rx, iw / 2, ih / 2);
                if (el.sketch) {
                    const f = cleanRoundedRectPath(pad, pad, iw, ih, effRx);
                    const ps = sketchRoundedRectPaths(pad, pad, iw, ih, effRx, el.id || `s${idx}`, 1.15);
                    shapeSvg = `<path d="${f}" fill="${fill}" />`
                        + ps.map((d, i) => `<path d="${d}" fill="none" stroke="${stroke}" stroke-width="${i === 0 ? sw : Math.max(1, sw * 0.72)}" stroke-opacity="${i === 0 ? 1 : 0.65}" stroke-linecap="round" />`).join('');
                } else {
                    shapeSvg = `<rect x="${pad}" y="${pad}" width="${iw}" height="${ih}" rx="${effRx}" ry="${effRx}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}" />`;
                }
            }

            let innerLabel = '';
            const txtColor = escapeXml(resolveContrastTextColor(el.textColor, el.fill, theme.text));
            const font = el.customFontFamily || (el.fontFamily === 'hand' ? HAND_FONT : (theme.bodyFont || 'Inter, system-ui, sans-serif'));

            // Render compact pill badges directly as pure SVG <text> (guaranteed single-line crispness!)
            if (el.shape === 'pill' && el.text && !el.subtitle && !el.icon) {
                const fs = el.fontSize || 12;
                innerLabel = `<text x="${w / 2}" y="${h / 2 + 0.5}" text-anchor="middle" dominant-baseline="central" fill="${txtColor}" font-family="${escapeXml(font)}" font-size="${fs}" font-weight="${el.fontWeight || 700}">${escapeXml(el.text)}</text>`;
            } else if (el.text || el.subtitle || el.icon) {
                const iconEntry = el.icon && VISUAL_ICONS[el.icon] ? VISUAL_ICONS[el.icon] : null;
                const iconColor = escapeXml(el.iconColor || (el.stroke && el.stroke !== 'none' ? el.stroke : txtColor));
                const iconMarkup = iconEntry
                    ? `<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="width:26px;height:26px;min-width:26px;max-width:26px;max-height:26px;display:block;flex-shrink:0;">${iconEntry.paths.map((p) => `<path d="${p}" />`).join('')}</svg>`
                    : '';
                const dir = el.iconSide === 'left' ? 'row' : el.iconSide === 'right' ? 'row-reverse' : 'column';
                const align = el.iconSide === 'left' || el.iconSide === 'right' ? 'left' : 'center';
                const padCss = el.shape === 'pill' ? '2px 6px' : '12px 16px';
                const nowrap = el.shape === 'pill' ? 'white-space:nowrap;' : '';
                innerLabel = `<foreignObject x="0" y="0" width="${w}" height="${h}">`
                    + `<div xmlns="http://www.w3.org/1999/xhtml" class="vis-fo" style="width:100%;height:100%;box-sizing:border-box;display:flex;flex-direction:${dir};align-items:center;justify-content:center;gap:8px;padding:${padCss};text-align:${align};color:${txtColor};font-family:${escapeXml(font)};${nowrap}">`
                    + iconMarkup
                    + `<div style="min-width:0;max-width:100%;overflow-wrap:break-word;">`
                    + (el.text ? `<div style="font-size:${el.fontSize || 20}px;font-weight:${el.fontWeight || 600};line-height:1.22;">${escapeXml(el.text)}</div>` : '')
                    + (el.subtitle ? `<div style="margin-top:4px;font-size:${el.subtitleSize || 14}px;opacity:0.78;line-height:1.3;">${escapeXml(el.subtitle)}</div>` : '')
                    + `</div></div></foreignObject>`;
            }

            let badgeSvg = '';
            if (el.badge) {
                const bTxt = String(el.badge).slice(0, 6);
                const bw = Math.max(24, bTxt.length * 8 + 12);
                const bh = 20;
                const bx = Math.max(6, w - bw - 10);
                const by = 10;
                const bCol = escapeXml(el.badgeColor || txtColor);
                const bFill = el.badgeColor ? escapeXml(`${el.badgeColor}20`) : 'rgba(24,24,27,0.08)';
                badgeSvg = `<g><rect x="${bx}" y="${by}" width="${bw}" height="${bh}" rx="${bh / 2}" fill="${bFill}" /><text x="${bx + bw / 2}" y="${by + bh / 2 + 0.5}" text-anchor="middle" dominant-baseline="central" fill="${bCol}" font-family="${escapeXml(theme.bodyFont || 'Inter, sans-serif')}" font-size="11" font-weight="700">${escapeXml(bTxt)}</text></g>`;
            }

            return `<g transform="translate(${x}, ${y})"${opAttr}>${shapeSvg}${innerLabel}${badgeSvg}</g>`;
        }

        if (el.type === 'icon') {
            const entry = VISUAL_ICONS[el.icon] || VISUAL_ICONS.sparkles;
            const col = escapeXml(el.color || theme.text || '#1f2328');
            const sw = el.strokeWidth || 1.9;
            const sx = w / 24;
            const sy = h / 24;
            const s = Math.min(sx, sy);
            const ox = x + (w - 24 * s) / 2;
            const oy = y + (h - 24 * s) / 2;
            return `<g transform="translate(${ox}, ${oy}) scale(${s})"${opAttr}>${entry.paths.map((p) => `<path d="${p}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />`).join('')}</g>`;
        }

        if (el.type === 'freehand') {
            const d = buildSmoothFreehandPath(el.points, w, h);
            if (!d) return '';
            return `<g transform="translate(${x}, ${y})"${opAttr}><path d="${d}" fill="none" stroke="${escapeXml(el.stroke || '#1f2328')}" stroke-width="${el.strokeWidth || 3.5}" stroke-linecap="round" stroke-linejoin="round" /></g>`;
        }

        if (el.type === 'image' && el.src) {
            const r = Number(el.borderRadius ?? 12);
            const clipId = `${uid}_img_${idx}`;
            const clipAttr = r > 0 ? ` clip-path="url(#${clipId})"` : '';
            if (r > 0) {
                defs.push(`<clipPath id="${clipId}"><rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${r}" ry="${r}" /></clipPath>`);
            }
            const par = el.fit === 'contain' ? 'xMidYMid meet' : 'xMidYMid slice';
            return `<image href="${escapeXml(el.src)}" x="${x}" y="${y}" width="${w}" height="${h}" preserveAspectRatio="${par}"${clipAttr}${opAttr} />`;
        }

        if (el.type === 'text') {
            if (isHtmlEmpty(el.html)) return '';
            const color = escapeXml(el.color || (el.role === 'subtitle' ? theme.muted : theme.text) || '#1f2328');
            const font = el.customFontFamily || (el.fontFamily === 'hand'
                ? HAND_FONT
                : (el.fontFamily === 'heading' ? (theme.headingFont || 'Georgia, serif') : (theme.bodyFont || 'Inter, system-ui, sans-serif')));
            const fs = el.fontSize || 20;
            const lh = fs >= 44 ? 1.14 : fs >= 28 ? 1.22 : 1.38;
            const pad = el.padding ?? 6;
            const bgCss = el.bgColor ? `background:${escapeXml(el.bgColor)};border-radius:${el.borderRadius || 0}px;` : '';
            return `<foreignObject x="${x}" y="${y}" width="${w}" height="${h}"${opAttr}>`
                + `<div xmlns="http://www.w3.org/1999/xhtml" class="vis-fo" style="width:100%;height:100%;box-sizing:border-box;overflow:hidden;display:flex;flex-direction:column;justify-content:${justifyForValign(el.valign)};text-align:${escapeXml(el.align || 'left')};color:${color};font-family:${escapeXml(font)};font-size:${fs}px;font-weight:${escapeXml(el.fontWeight || '400')};line-height:${lh};padding:${pad}px;${bgCss}">`
                + toXhtmlFragment(el.html)
                + `</div></foreignObject>`;
        }

        if (el.type === 'table' && Array.isArray(el.rows) && el.rows.length > 0) {
            const head = el.headerRow !== false;
            const trs = el.rows.map((r, ri) => {
                const bgRow = head && ri === 0 ? `background:${escapeXml(theme.surface)};font-weight:600;` : '';
                const tds = r.map((c) => `<td style="border:1px solid ${escapeXml(theme.border)};padding:8px 12px;">${escapeXml(c)}</td>`).join('');
                return `<tr style="${bgRow}">${tds}</tr>`;
            }).join('');
            return `<foreignObject x="${x}" y="${y}" width="${w}" height="${h}"${opAttr}>`
                + `<div xmlns="http://www.w3.org/1999/xhtml" class="vis-fo" style="width:100%;height:100%;box-sizing:border-box;border:1.5px solid ${escapeXml(theme.border)};border-radius:8px;overflow:hidden;background:${escapeXml(theme.bg)};font-size:${el.fontSize || 18}px;color:${escapeXml(theme.text)};font-family:${escapeXml(theme.bodyFont || 'Inter, sans-serif')};">`
                + `<table style="width:100%;height:100%;border-collapse:collapse;table-layout:fixed;"><tbody>${trs}</tbody></table>`
                + `</div></foreignObject>`;
        }

        if (el.type === 'visual' && el.spec) {
            const innerSvg = renderVisualSvgString(el.spec, { transparentBg: true, darkUi: adaptDark });
            return `<g transform="translate(${x}, ${y})"><svg width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">${innerSvg}</svg></g>`;
        }

        return '';
    }).join('');

    const foResetStyle = '<style>.vis-fo p,.vis-fo ul,.vis-fo ol,.vis-fo h1,.vis-fo h2,.vis-fo h3{margin:0;padding:0;}.vis-fo ul,.vis-fo ol{padding-left:1.25em;}</style>';
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${viewX} ${viewY} ${width} ${height}" width="${width}" height="${height}">${foResetStyle}${defs.length ? `<defs>${defs.join('')}</defs>` : ''}${bgRect}${layers}</svg>`;
}

/** Generate a standalone crisp SVG string (for PDF print, Chat, SVG download, and HD PNG export). */
export function renderVisualSvgString(rawSpec, { transparentBg = false, darkUi = false, preferElements = true, trimEmptyBottom = false, fitContent = false } = {}) {
    const useTight = Boolean(fitContent || trimEmptyBottom);
    if (preferElements && Array.isArray(rawSpec?.elements) && rawSpec.elements.length > 0) {
        return renderElementsSvgString(rawSpec, { transparentBg, darkUi, fitContent: useTight });
    }

    const scene = compileVisualScene(rawSpec, { darkUi });
    const { width, height, style, titleLines, nodes, connectors, decorations, spec } = scene;
    const uid = `vis_${Math.abs(spec.title.length * 31 + nodes.length * 17)}`;
    const bgFill = transparentBg ? 'none' : style.bg;

    let viewX = 0;
    let viewY = 0;
    let viewW = width;
    let viewH = height;

    if (useTight && (nodes.length > 0 || titleLines.length > 0)) {
        let minX = Infinity;
        let minY = Infinity;
        let maxX = -Infinity;
        let maxY = -Infinity;
        if (titleLines.length > 0) {
            const titleHalfW = Math.min(width / 2 - 20, Math.max(...titleLines.map((l) => l.length * 9.5)));
            minX = Math.min(minX, width / 2 - titleHalfW);
            maxX = Math.max(maxX, width / 2 + titleHalfW);
            minY = Math.min(minY, 20);
            maxY = Math.max(maxY, 48 + (titleLines.length - 1) * 36 + 10);
        }
        if (spec.subtitle) {
            const subHalfW = Math.min(width / 2 - 20, spec.subtitle.length * 5);
            minX = Math.min(minX, width / 2 - subHalfW);
            maxX = Math.max(maxX, width / 2 + subHalfW);
            maxY = Math.max(maxY, 48 + titleLines.length * 36 + 14);
        }
        for (const nd of nodes) {
            minX = Math.min(minX, nd.x);
            minY = Math.min(minY, nd.y);
            maxX = Math.max(maxX, nd.x + nd.w);
            maxY = Math.max(maxY, nd.y + nd.h);
        }
        for (const c of connectors) {
            if (Number.isFinite(c.x1) && Number.isFinite(c.y1)) {
                minX = Math.min(minX, c.x1); maxX = Math.max(maxX, c.x1);
                minY = Math.min(minY, c.y1); maxY = Math.max(maxY, c.y1);
            }
            if (Number.isFinite(c.x2) && Number.isFinite(c.y2)) {
                minX = Math.min(minX, c.x2); maxX = Math.max(maxX, c.x2);
                minY = Math.min(minY, c.y2); maxY = Math.max(maxY, c.y2);
            }
        }
        for (const d of decorations) {
            if (d.type === 'circle' && Number.isFinite(d.cx) && Number.isFinite(d.cy)) {
                minX = Math.min(minX, d.cx - d.r); maxX = Math.max(maxX, d.cx + d.r);
                minY = Math.min(minY, d.cy - d.r); maxY = Math.max(maxY, d.cy + d.r);
            }
        }
        if (Number.isFinite(minX) && Number.isFinite(minY)) {
            // Keep centered title/subtitle balanced horizontally
            const halfSpanX = Math.max(120, width / 2 - minX, maxX - width / 2);
            const padX = 24;
            const padTop = 18;
            const padBottom = 22;
            viewX = Math.floor(width / 2 - halfSpanX - padX);
            viewY = Math.floor(minY - padTop);
            viewW = Math.max(240, Math.ceil((halfSpanX + padX) * 2));
            viewH = Math.max(120, Math.ceil((maxY - minY) + padTop + padBottom));
        }
    }

    const defs = [];
    if (!transparentBg && style.bgPattern === 'dots') {
        const dotColor = (style.id === 'dark' || darkUi) ? '#ffffff14' : '#00000012';
        defs.push(`<pattern id="${uid}_dots" width="22" height="22" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="1.15" fill="${dotColor}" /></pattern>`);
    } else if (!transparentBg && style.bgPattern === 'grid') {
        defs.push(`<pattern id="${uid}_grid" width="28" height="28" patternUnits="userSpaceOnUse"><path d="M 28 0 L 0 0 0 28" fill="none" stroke="#7dd3fc20" stroke-width="1" /></pattern>`);
    }
    if (style.shadow) {
        defs.push(`<filter id="${uid}_sh" x="-8%" y="-8%" width="116%" height="120%"><feDropShadow dx="0" dy="4" stdDeviation="6" flood-color="#0f172a" flood-opacity="0.08" /></filter>`);
    }

    const bgRect = transparentBg
        ? ''
        : `<rect x="${viewX}" y="${viewY}" width="${viewW}" height="${viewH}" rx="16" fill="${bgFill}" />`
          + (style.bgPattern === 'dots' ? `<rect x="${viewX}" y="${viewY}" width="${viewW}" height="${viewH}" rx="16" fill="url(#${uid}_dots)" />` : '')
          + (style.bgPattern === 'grid' ? `<rect x="${viewX}" y="${viewY}" width="${viewW}" height="${viewH}" rx="16" fill="url(#${uid}_grid)" />` : '');

    const titleSvg = titleLines.map((ln, idx) => (
        `<text x="${width / 2}" y="${48 + idx * 36}" text-anchor="middle" fill="${style.text}" font-family="${escapeXml(style.titleFont)}" font-size="29" font-weight="700">${escapeXml(ln)}</text>`
    )).join('');

    const subSvg = spec.subtitle
        ? `<text x="${width / 2}" y="${48 + titleLines.length * 36 + 2}" text-anchor="middle" fill="${style.muted}" font-family="${escapeXml(style.bodyFont)}" font-size="16" font-weight="400">${escapeXml(spec.subtitle)}</text>`
        : '';

    const decSvg = decorations.map((d) => {
        if (d.type === 'circle') {
            return `<circle cx="${d.cx}" cy="${d.cy}" r="${d.r}" fill="${d.fill}" stroke="${d.stroke}" stroke-width="${d.strokeWidth}" />`;
        }
        return `<path d="${d.d}" fill="none" stroke="${d.stroke}" stroke-width="${d.strokeWidth}" stroke-linecap="round" stroke-linejoin="round"${d.dashed ? ' stroke-dasharray="6 6"' : ''} />`;
    }).join('');

    const connSvg = connectors.map((c) => (
        `<g>`
        + `<path d="${c.path}" fill="none" stroke="${c.color}" stroke-width="${c.strokeWidth}" stroke-linecap="round" stroke-linejoin="round"${c.dashed ? ' stroke-dasharray="6 6"' : ''} />`
        + (c.arrowPath ? `<path d="${c.arrowPath}" fill="none" stroke="${c.color}" stroke-width="${c.strokeWidth}" stroke-linecap="round" stroke-linejoin="round" />` : '')
        + `</g>`
    )).join('');

    const nodesSvg = nodes.map((nd) => {
        const inner = computeNodeInternals(nd);
        const iconDef = nd.icon ? (VISUAL_ICONS[nd.icon] || VISUAL_ICONS.sparkles) : null;
        const iconColor = (style.id === 'hand-drawn' && scene.palette?.id !== BRAND_KIT_PALETTE_ID) ? style.ink : nd.accent;
        const filterAttr = style.shadow ? ` filter="url(#${uid}_sh)"` : '';

        const strokes = nd.strokePaths.map((p, pi) => (
            `<path d="${p}" fill="none" stroke="${nd.stroke}" stroke-width="${pi === 0 ? style.strokeWidth : Math.max(1, style.strokeWidth * 0.72)}" stroke-linecap="round" stroke-linejoin="round" opacity="${pi === 0 ? 1 : 0.7}" />`
        )).join('');

        const hatch = nd.hatchPath
            ? `<path d="${nd.hatchPath}" fill="none" stroke="${nd.accent}" stroke-width="6" stroke-linecap="round" opacity="0.16" />`
            : '';

        const iconG = inner.iconPos && iconDef
            ? `<g transform="translate(${inner.iconPos.x}, ${inner.iconPos.y}) scale(${(nd.iconSize || 28) / 24})">${iconDef.paths.map((p) => `<path d="${p}" fill="none" stroke="${iconColor}" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" />`).join('')}</g>`
            : '';

        const badgeG = nd.metric
            ? `<g><rect x="${nd.x + nd.w - 58}" y="${nd.y + 10}" width="48" height="22" rx="11" fill="${nd.accent}20" /><text x="${nd.x + nd.w - 34}" y="${nd.y + 25}" text-anchor="middle" fill="${nd.accent}" font-family="${escapeXml(style.bodyFont)}" font-size="11" font-weight="700">${escapeXml(nd.metric.slice(0, 6))}</text></g>`
            : '';

        const labels = nd.labelLines.map((ln, li) => (
            `<text x="${inner.textX}" y="${inner.labelStartY + li * inner.labelLH}" text-anchor="${inner.textAnchor}" fill="${style.text}" font-family="${escapeXml(style.titleFont)}" font-size="${nd.labelSize}" font-weight="700">${escapeXml(ln)}</text>`
        )).join('');

        const descs = nd.descLines.map((ln, di) => (
            `<text x="${inner.textX}" y="${inner.descStartY + di * inner.descLH}" text-anchor="${inner.textAnchor}" fill="${style.muted}" font-family="${escapeXml(style.bodyFont)}" font-size="${nd.descSize}" font-weight="400">${escapeXml(ln)}</text>`
        )).join('');

        return `<g><path d="${nd.fillPath}" fill="${nd.fill}"${filterAttr} />${hatch}${strokes}${iconG}${badgeG}${labels}${descs}</g>`;
    }).join('');

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${viewX} ${viewY} ${viewW} ${viewH}" width="${viewW}" height="${viewH}">${defs.length ? `<defs>${defs.join('')}</defs>` : ''}${bgRect}${titleSvg}${subSvg}${decSvg}${connSvg}${nodesSvg}</svg>`;
}
