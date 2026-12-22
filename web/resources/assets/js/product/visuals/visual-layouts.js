import {
    cleanEllipsePath,
    cleanPolygonPath,
    cleanRoundedRectPath,
    sketchArrowheadPath,
    sketchCurvePath,
    sketchEllipsePaths,
    sketchHatchPath,
    sketchLinePath,
    sketchPolygonPaths,
    sketchRoundedRectPaths,
} from './visual-sketch.js';
import { getVisualPalette, getVisualStyle, nodeAccentColor } from './visual-styles.js';
import {
    BRAND_KIT_PALETTE_ID,
    buildFontStack,
    isDarkBrandKitSnapshot,
    resolveVisualPalette,
    resolveVisualStyleWithBrandKit,
} from './visual-brand-kit.js';
import {
    adaptVisualPaletteForDarkUi,
    adaptVisualStyleForDarkUi,
    isDarkVisualStyle,
} from './visual-dark-adapt.js';
import { normalizeVisualSpec } from './visual-spec.js';
import {
    createConnectorElement,
    createIconElement,
    createShapeElement,
    createTextElement,
    escapeHtml,
    makeId,
} from '../canvas/slide-deck.js';

export const VISUAL_W = 1120;
export const VISUAL_H_16_9 = 630;
export const VISUAL_H_4_3 = 760;
export const VISUAL_H_1_1 = 920;

export function canvasDimensions(aspectRatio = '16:9') {
    if (aspectRatio === '1:1') return { width: 960, height: 960 };
    if (aspectRatio === '4:3') return { width: 1080, height: 810 };
    return { width: VISUAL_W, height: VISUAL_H_16_9 };
}

/** Word-wrap text into crisp lines fitting `maxChars` characters per line. */
export function wrapTextLines(text, maxChars = 24, maxLines = 4) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (!clean) return [];
    const words = clean.split(' ');
    const lines = [];
    let current = '';

    for (const word of words) {
        const candidate = current ? `${current} ${word}` : word;
        if (candidate.length <= maxChars) {
            current = candidate;
        } else {
            if (current) lines.push(current);
            if (word.length > maxChars) {
                current = `${word.slice(0, Math.max(4, maxChars - 1))}…`;
            } else {
                current = word;
            }
            if (lines.length >= maxLines) break;
        }
    }
    if (current && lines.length < maxLines) {
        lines.push(current);
    }
    if (lines.length === maxLines && words.join(' ').length > lines.join(' ').length + 2) {
        const last = lines[maxLines - 1];
        lines[maxLines - 1] = last.endsWith('…') ? last : `${last.slice(0, Math.max(3, maxChars - 1))}…`;
    }
    return lines;
}

/** Build stroke + fill paths for a node geometry based on style roughness. */
function buildShapeGeometry(shape, geom, id, style) {
    const rough = style.roughness || 0;
    if (shape === 'ellipse') {
        const { cx, cy, rx, ry } = geom;
        return {
            fillPath: cleanEllipsePath(cx, cy, rx, ry),
            strokePaths: sketchEllipsePaths(cx, cy, rx, ry, id, rough),
            hatchPath: style.hatchFill ? sketchHatchPath(cx - rx * 0.75, cy - ry * 0.75, rx * 1.5, ry * 1.5, `${id}_h`) : '',
        };
    }
    if (shape === 'polygon') {
        const { points, bbox } = geom;
        return {
            fillPath: cleanPolygonPath(points),
            strokePaths: sketchPolygonPaths(points, id, rough),
            hatchPath: style.hatchFill && bbox ? sketchHatchPath(bbox.x + 8, bbox.y + 8, bbox.w - 16, bbox.h - 16, `${id}_h`) : '',
        };
    }
    const { x, y, w, h, rx = style.borderRadius } = geom;
    return {
        fillPath: cleanRoundedRectPath(x, y, w, h, rx),
        strokePaths: sketchRoundedRectPaths(x, y, w, h, rx, id, rough),
        hatchPath: style.hatchFill ? sketchHatchPath(x + 6, y + 6, w - 12, h - 12, `${id}_h`) : '',
    };
}

function makeRectNode({
    id,
    itemIndex,
    item,
    x,
    y,
    w,
    h,
    rx,
    style,
    palette,
    accent,
    layoutKind = 'card',
    iconSide = 'left',
    labelSize = 19,
    descSize = 14,
    showBadge = false,
}) {
    const color = accent || nodeAccentColor(palette, itemIndex, item?.color);
    const geom = buildShapeGeometry('rect', { x, y, w, h, rx: rx ?? style.borderRadius }, id, style);
    const isBrandKit = palette?.id === BRAND_KIT_PALETTE_ID;
    const isDarkSurface = style.id === 'blueprint' || style.id === 'dark' || isDarkBrandKitSnapshot(palette?.brandKit);
    const fill = isBrandKit
        ? (isDarkSurface ? style.cardBg : `${color}14`)
        : (style.id === 'hand-drawn'
            ? style.cardBg
            : (isDarkSurface ? style.cardBg : `${color}${style.tintAlpha}`));
    const stroke = (style.id === 'hand-drawn' && !isBrandKit) ? style.ink : color;

    const iconSize = layoutKind === 'compact' ? 28 : 30;
    const textAvailW = layoutKind === 'stacked' ? (w - 32) : (w - iconSize - 46);
    const labelMaxChars = Math.max(10, Math.floor(textAvailW / (labelSize * 0.56)));
    const descMaxChars = Math.max(14, Math.floor(textAvailW / (descSize * 0.54)));
    const labelLines = wrapTextLines(item?.label || '', labelMaxChars, 2);
    const descLines = item?.description ? wrapTextLines(item.description, descMaxChars, 4) : [];

    return {
        id,
        itemIndex,
        itemId: item?.id || id,
        shape: 'rect',
        x,
        y,
        w,
        h,
        rx: rx ?? style.borderRadius,
        fill,
        stroke,
        accent: color,
        ...geom,
        icon: item?.icon || null,
        iconSize,
        iconSide,
        layoutKind,
        label: item?.label || '',
        labelLines,
        labelSize,
        description: item?.description || '',
        descLines,
        descSize,
        metric: showBadge ? (item?.metric || String(itemIndex + 1)) : '',
    };
}

function makeCurvedConnector(id, x1, y1, x2, y2, style, color, { arrow = true, dashed = null, bend = 0, fromNodeId = null, toNodeId = null } = {}) {
    const dx = x2 - x1;
    const dy = y2 - y1;
    let cx1;
    let cy1;
    let cx2;
    let cy2;
    if (Math.abs(dx) >= Math.abs(dy)) {
        cx1 = x1 + dx * 0.5;
        cy1 = y1 + bend;
        cx2 = x2 - dx * 0.5;
        cy2 = y2 + bend;
    } else {
        cx1 = x1 + bend;
        cy1 = y1 + dy * 0.5;
        cx2 = x2 + bend;
        cy2 = y2 - dy * 0.5;
    }
    const path = sketchCurvePath(x1, y1, cx1, cy1, cx2, cy2, x2, y2, id, style.roughness);
    const angle = Math.atan2(y2 - cy2, x2 - cx2);
    const arrowPath = arrow ? sketchArrowheadPath(x2, y2, angle, 10, `${id}_a`, style.roughness) : '';
    return {
        id,
        fromNodeId,
        toNodeId,
        path,
        arrowPath,
        x1,
        y1,
        x2,
        y2,
        color,
        dashed: dashed !== null ? dashed : style.dashedConnectors,
        strokeWidth: style.connectorWidth,
    };
}

/**
 * Deterministically compile a VisualSpec into a full SVG scene graph:
 * `{ width, height, title, subtitle, nodes, connectors, decorations, style, palette }`.
 */
export function compileVisualScene(rawSpec, { darkUi = false } = {}) {
    const spec = normalizeVisualSpec(rawSpec);
    const baseStyle = resolveVisualStyleWithBrandKit(getVisualStyle(spec.style), spec);
    const basePalette = resolveVisualPalette(spec, getVisualPalette);
    const explicitDark = isDarkVisualStyle(baseStyle.id)
        || (basePalette.id === BRAND_KIT_PALETTE_ID && isDarkBrandKitSnapshot(basePalette.brandKit));
    const applyDark = Boolean(darkUi && !explicitDark);
    const style = applyDark ? adaptVisualStyleForDarkUi(baseStyle) : baseStyle;
    const palette = applyDark ? adaptVisualPaletteForDarkUi(basePalette) : basePalette;
    const { width, height } = canvasDimensions(spec.aspectRatio);

    const hasSub = Boolean(spec.subtitle);
    const titleLines = wrapTextLines(spec.title, Math.floor((width - 120) / 17), 2);
    const headerH = 38 + titleLines.length * 36 + (hasSub ? 28 : 8);
    const padX = 56;
    const padBottom = 38;
    const contentTop = headerH + 14;
    const contentW = width - padX * 2;
    const contentH = Math.max(260, height - contentTop - padBottom);

    const items = spec.items;
    const n = items.length;
    const nodes = [];
    const connectors = [];
    const decorations = [];
    const isBrandKit = palette.id === BRAND_KIT_PALETTE_ID;
    const connColor = isBrandKit
        ? (palette.colors[0] || style.ink)
        : (style.id === 'hand-drawn' ? style.muted : style.ink);

    /* ------------------------------------------------------------------
     * 1. HUB & SPOKE (exact Napkin Tontine archetype: central hub + left/right satellites)
     * ---------------------------------------------------------------- */
    if (spec.archetype === 'hub-spoke') {
        const hubW = Math.min(230, Math.max(176, contentW * 0.21));
        const hubH = Math.min(210, Math.max(156, contentH * 0.44));
        const leftCount = Math.ceil(n / 2);
        const rightCount = n - leftCount;
        const leftItems = items.slice(0, leftCount);
        const rightItems = items.slice(leftCount);

        const maxColLen = Math.max(1, leftCount, rightCount);
        const estGapY = Math.min(28, Math.max(14, (contentH - maxColLen * 100) / Math.max(1, maxColLen + 1)));
        const estMaxH = Math.min(138, (contentH - estGapY * (maxColLen - 1)) / maxColLen);
        const maxSideH = maxColLen * estMaxH + (maxColLen - 1) * estGapY;
        const groupH = Math.max(hubH, maxSideH);
        const groupTop = contentTop + Math.min(28, Math.max(0, (contentH - groupH) / 2));

        const hubX = padX + (contentW - hubW) / 2;
        const hubY = groupTop + (groupH - hubH) / 2;
        const hubTitle = spec.centerLabel || spec.title.split(':')[0].trim().slice(0, 34);

        const hubNode = makeRectNode({
            id: 'hub_center',
            itemIndex: -1,
            item: { id: 'hub_center', label: hubTitle, description: '', icon: spec.centerIcon },
            x: hubX,
            y: hubY,
            w: hubW,
            h: hubH,
            rx: style.borderRadius + 8,
            style,
            palette,
            accent: palette.colors[0],
            layoutKind: 'stacked',
            labelSize: 20,
        });
        hubNode.isCenter = true;
        nodes.push(hubNode);

        const satGapX = Math.max(54, contentW * 0.065);
        const satW = Math.min(340, (contentW - hubW - satGapX * 2) / 2);

        const placeColumn = (list, side, indexOffset) => {
            if (!list.length) return;
            const gapY = Math.min(28, Math.max(14, (contentH - list.length * 100) / Math.max(1, list.length + 1)));
            const maxH = Math.min(138, (contentH - gapY * (list.length - 1)) / list.length);
            const totalColH = list.length * maxH + (list.length - 1) * gapY;
            const startY = groupTop + (groupH - totalColH) / 2;
            const colX = side === 'left' ? (hubX - satGapX - satW) : (hubX + hubW + satGapX);

            list.forEach((item, i) => {
                const idx = indexOffset + i;
                // Auto-reflow: slightly taller card if description is present
                const h = Math.max(76, Math.min(maxH, item.description ? maxH : Math.min(maxH, 92)));
                const y = startY + i * (maxH + gapY) + (maxH - h) / 2;
                const node = makeRectNode({
                    id: `sat_${item.id}`,
                    itemIndex: idx,
                    item,
                    x: colX,
                    y,
                    w: satW,
                    h,
                    style,
                    palette,
                    layoutKind: item.description ? 'card' : 'compact',
                    iconSide: side === 'left' ? 'right' : 'left',
                    labelSize: 18,
                    descSize: 13.5,
                });
                nodes.push(node);

                const fromX = side === 'left' ? hubX - 4 : hubX + hubW + 4;
                const fromY = hubY + hubH * (0.28 + ((i + 0.5) / list.length) * 0.44);
                const toX = side === 'left' ? colX + satW + 4 : colX - 4;
                const toY = y + h / 2;
                connectors.push(makeCurvedConnector(
                    `c_hub_${item.id}`,
                    fromX,
                    fromY,
                    toX,
                    toY,
                    style,
                    style.id === 'hand-drawn' ? style.muted : node.accent,
                    { arrow: false, dashed: style.id === 'hand-drawn' ? true : false, fromNodeId: hubNode.id, toNodeId: node.id },
                ));
            });
        };

        placeColumn(leftItems, 'left', 0);
        placeColumn(rightItems, 'right', leftCount);

    /* ------------------------------------------------------------------
     * 2. PROCESS STEPS (horizontal connected cards with numbered badges & arrows)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'process-steps') {
        const cols = Math.min(n, 4);
        const rows = Math.ceil(n / cols);
        const gapX = 44;
        const gapY = 44;
        const cardW = (contentW - gapX * (cols - 1)) / cols;
        const cardH = Math.min(260, (contentH - gapY * (rows - 1)) / rows);
        const totalH = rows * cardH + (rows - 1) * gapY;
        const startY = contentTop + Math.min(24, Math.max(0, (contentH - totalH) / 2));

        items.forEach((item, idx) => {
            const r = Math.floor(idx / cols);
            const c = idx % cols;
            const rowItems = Math.min(cols, n - r * cols);
            const rowW = rowItems * cardW + (rowItems - 1) * gapX;
            const rowStartX = padX + (contentW - rowW) / 2;
            const x = rowStartX + c * (cardW + gapX);
            const y = startY + r * (cardH + gapY);

            const node = makeRectNode({
                id: `step_${item.id}`,
                itemIndex: idx,
                item,
                x,
                y,
                w: cardW,
                h: cardH,
                style,
                palette,
                layoutKind: 'stacked',
                labelSize: cardW < 230 ? 16 : 18,
                descSize: 13.5,
                showBadge: true,
            });
            nodes.push(node);

            if (idx > 0) {
                const prev = nodes[idx - 1];
                const prevRow = Math.floor((idx - 1) / cols);
                if (prevRow === r) {
                    connectors.push(makeCurvedConnector(
                        `c_step_${idx}`,
                        prev.x + prev.w + 4,
                        prev.y + prev.h / 2,
                        x - 6,
                        y + cardH / 2,
                        style,
                        connColor,
                        { arrow: true, dashed: false, fromNodeId: prev.id, toNodeId: node.id },
                    ));
                } else {
                    connectors.push(makeCurvedConnector(
                        `c_step_${idx}`,
                        prev.x + prev.w / 2,
                        prev.y + prev.h + 4,
                        x + cardW / 2,
                        y - 6,
                        style,
                        connColor,
                        { arrow: true, dashed: false, fromNodeId: prev.id, toNodeId: node.id },
                    ));
                }
            }
        });

    /* ------------------------------------------------------------------
     * 3. PROCESS FLOW (Napkin n8n-style multi-row connected workflow)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'process-flow') {
        const cols = n <= 2 ? n : n <= 4 ? 2 : 3;
        const rows = Math.ceil(n / cols);
        const gapX = 68;
        const gapY = 54;
        const cardW = Math.min(340, (contentW - gapX * (cols - 1)) / cols);
        const cardH = Math.min(185, (contentH - gapY * (rows - 1)) / rows);
        const totalH = rows * cardH + (rows - 1) * gapY;
        const startY = contentTop + Math.min(24, Math.max(0, (contentH - totalH) / 2));

        items.forEach((item, idx) => {
            const r = Math.floor(idx / cols);
            const isReversed = r % 2 === 1; // serpentine S-flow
            const rawC = idx % cols;
            const rowItems = Math.min(cols, n - r * cols);
            const c = isReversed ? (rowItems - 1 - rawC) : rawC;
            const rowW = rowItems * cardW + (rowItems - 1) * gapX;
            const rowStartX = padX + (contentW - rowW) / 2;
            const x = rowStartX + c * (cardW + gapX);
            const y = startY + r * (cardH + gapY);

            nodes.push(makeRectNode({
                id: `flow_${item.id}`,
                itemIndex: idx,
                item,
                x,
                y,
                w: cardW,
                h: cardH,
                style,
                palette,
                layoutKind: 'card',
                iconSide: 'left',
                labelSize: 18,
                descSize: 13.5,
                showBadge: true,
            }));
        });

        const explicitEdges = spec.edges.length > 0
            ? spec.edges
            : items.slice(0, -1).map((it, i) => ({ from: it.id, to: items[i + 1].id }));
        const nodeByItemId = new Map(nodes.map((nd) => [nd.itemId, nd]));

        explicitEdges.forEach((edge, eIdx) => {
            const a = nodeByItemId.get(edge.from);
            const b = nodeByItemId.get(edge.to);
            if (!a || !b) return;
            const sameRow = Math.abs((a.y + a.h / 2) - (b.y + b.h / 2)) < 24;
            if (sameRow) {
                const goRight = b.x >= a.x;
                connectors.push(makeCurvedConnector(
                    `c_flow_${eIdx}`,
                    goRight ? a.x + a.w + 4 : a.x - 4,
                    a.y + a.h / 2,
                    goRight ? b.x - 6 : b.x + b.w + 6,
                    b.y + b.h / 2,
                    style,
                    connColor,
                    { arrow: true, dashed: edge.dashed ?? false, fromNodeId: a.id, toNodeId: b.id },
                ));
            } else {
                connectors.push(makeCurvedConnector(
                    `c_flow_${eIdx}`,
                    a.x + a.w / 2,
                    a.y + a.h + 4,
                    b.x + b.w / 2,
                    b.y - 6,
                    style,
                    connColor,
                    { arrow: true, dashed: edge.dashed ?? false, fromNodeId: a.id, toNodeId: b.id },
                ));
            }
        });

    /* ------------------------------------------------------------------
     * 4. TIMELINE (alternating milestones above/below hand-drawn spine)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'timeline') {
        const spineY = contentTop + contentH / 2;
        const spineX1 = padX + 20;
        const spineX2 = padX + contentW - 20;
        decorations.push({
            id: 'timeline_spine',
            type: 'path',
            d: sketchLinePath(spineX1, spineY, spineX2, spineY, 'tl_spine', style.roughness),
            stroke: style.id === 'hand-drawn' ? style.ink : palette.colors[0],
            strokeWidth: 3,
        });
        decorations.push({
            id: 'timeline_arrow',
            type: 'path',
            d: sketchArrowheadPath(spineX2, spineY, 0, 11, 'tl_arr', style.roughness),
            stroke: style.id === 'hand-drawn' ? style.ink : palette.colors[0],
            strokeWidth: 2.5,
        });

        const stepX = (spineX2 - spineX1 - 60) / Math.max(1, n);
        const cardW = Math.min(250, Math.max(168, stepX * 1.38));
        const cardH = Math.min(168, contentH / 2 - 42);

        items.forEach((item, idx) => {
            const cx = spineX1 + 30 + stepX * (idx + 0.5);
            const above = idx % 2 === 0;
            const accent = nodeAccentColor(palette, idx, item.color);
            const x = Math.max(padX, Math.min(width - padX - cardW, cx - cardW / 2));
            const y = above ? (spineY - 34 - cardH) : (spineY + 34);

            decorations.push({
                id: `tl_dot_${idx}`,
                type: 'circle',
                cx,
                cy: spineY,
                r: 9,
                fill: accent,
                stroke: style.bg,
                strokeWidth: 3,
            });
            connectors.push({
                id: `tl_stem_${idx}`,
                path: sketchLinePath(cx, above ? spineY - 10 : spineY + 10, cx, above ? y + cardH + 2 : y - 2, `stem_${idx}`, style.roughness),
                arrowPath: '',
                x1: cx,
                y1: spineY,
                x2: cx,
                y2: above ? y + cardH : y,
                color: accent,
                dashed: false,
                strokeWidth: 2,
            });

            nodes.push(makeRectNode({
                id: `tl_${item.id}`,
                itemIndex: idx,
                item,
                x,
                y,
                w: cardW,
                h: cardH,
                style,
                palette,
                accent,
                layoutKind: 'card',
                labelSize: 16,
                descSize: 12.5,
                showBadge: true,
            }));
        });

    /* ------------------------------------------------------------------
     * 5. COMPARISON (2 balanced side-by-side panels / cards)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'comparison') {
        const half = Math.ceil(n / 2);
        const leftList = items.slice(0, half);
        const rightList = items.slice(half);
        const colGap = 54;
        const colW = (contentW - colGap) / 2;

        const maxColLen = Math.max(1, leftList.length, rightList.length);
        const gapY = 18;
        const sharedCardH = Math.min(220, (contentH - gapY * (maxColLen - 1)) / maxColLen);
        const maxColH = maxColLen * sharedCardH + (maxColLen - 1) * gapY;
        const colTop = contentTop + Math.min(24, Math.max(0, (contentH - maxColH) / 2));

        // Subtle center divider line hugging the actual column height
        const midX = padX + colW + colGap / 2;
        decorations.push({
            id: 'comp_div',
            type: 'path',
            d: sketchLinePath(midX, colTop + 8, midX, colTop + maxColH - 8, 'comp_div', style.roughness),
            stroke: style.muted,
            strokeWidth: 1.6,
            dashed: true,
        });

        const renderCol = (list, colIdx, offset) => {
            if (!list.length) return;
            const colX = padX + colIdx * (colW + colGap);
            const cardH = Math.min(220, (contentH - gapY * (list.length - 1)) / list.length);
            const totalColH = list.length * cardH + (list.length - 1) * gapY;
            const startY = colTop + Math.max(0, (maxColH - totalColH) / 2);
            const colAccent = palette.colors[colIdx === 0 ? 1 : 2] || palette.colors[colIdx];

            list.forEach((item, i) => {
                nodes.push(makeRectNode({
                    id: `cmp_${item.id}`,
                    itemIndex: offset + i,
                    item,
                    x: colX,
                    y: startY + i * (cardH + gapY),
                    w: colW,
                    h: cardH,
                    style,
                    palette,
                    accent: item.color || colAccent,
                    layoutKind: 'card',
                    labelSize: 19,
                    descSize: 14,
                }));
            });
        };

        renderCol(leftList, 0, 0);
        renderCol(rightList, 1, half);

    /* ------------------------------------------------------------------
     * 6. CYCLE (circular loop with curved directional arrows)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'cycle') {
        const cx = padX + contentW / 2;
        const cy = contentTop + contentH / 2;
        const nodeW = Math.min(240, Math.max(176, contentW * 0.22));
        const nodeH = Math.min(118, Math.max(84, contentH * 0.24));
        const rx = Math.max(120, contentW / 2 - nodeW / 2 - 20);
        const ry = Math.max(96, contentH / 2 - nodeH / 2 - 14);

        // Subtle dotted orbit ring in background
        decorations.push({
            id: 'cycle_orbit',
            type: 'path',
            d: cleanEllipsePath(cx, cy, rx * 0.78, ry * 0.78),
            stroke: style.muted,
            strokeWidth: 1.5,
            dashed: true,
        });

        const centers = [];
        items.forEach((item, idx) => {
            const angle = -Math.PI / 2 + (idx / n) * Math.PI * 2;
            const nx = cx + Math.cos(angle) * rx;
            const ny = cy + Math.sin(angle) * ry;
            centers.push({ x: nx, y: ny, angle });

            nodes.push(makeRectNode({
                id: `cyc_${item.id}`,
                itemIndex: idx,
                item,
                x: nx - nodeW / 2,
                y: ny - nodeH / 2,
                w: nodeW,
                h: nodeH,
                style,
                palette,
                layoutKind: item.description ? 'card' : 'compact',
                labelSize: 16.5,
                descSize: 12.5,
                showBadge: true,
            }));
        });

        for (let i = 0; i < n; i += 1) {
            const a = centers[i];
            const b = centers[(i + 1) % n];
            const dir = Math.atan2(b.y - a.y, b.x - a.x);
            const sx = a.x + Math.cos(dir) * (nodeW * 0.42);
            const sy = a.y + Math.sin(dir) * (nodeH * 0.46);
            const ex = b.x - Math.cos(dir) * (nodeW * 0.46);
            const ey = b.y - Math.sin(dir) * (nodeH * 0.5);
            connectors.push(makeCurvedConnector(
                `c_cyc_${i}`,
                sx,
                sy,
                ex,
                ey,
                style,
                nodes[i].accent,
                { arrow: true, dashed: false, bend: 0, fromNodeId: nodes[i].id, toNodeId: nodes[(i + 1) % n].id },
            ));
        }

    /* ------------------------------------------------------------------
     * 7. PYRAMID (ascending tiered trapezoids)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'pyramid') {
        const tiers = Math.min(n, 6);
        const maxW = Math.min(820, contentW * 0.86);
        const minW = Math.max(220, maxW * 0.34);
        const gapY = 10;
        const tierH = (contentH - gapY * (tiers - 1)) / tiers;
        const centerX = padX + contentW / 2;

        items.slice(0, tiers).forEach((item, idx) => {
            const topRatio = idx / tiers;
            const botRatio = (idx + 1) / tiers;
            const topW = minW + (maxW - minW) * topRatio;
            const botW = minW + (maxW - minW) * botRatio;
            const y = contentTop + idx * (tierH + gapY);
            const points = [
                [centerX - topW / 2, y],
                [centerX + topW / 2, y],
                [centerX + botW / 2, y + tierH],
                [centerX - botW / 2, y + tierH],
            ];
            const bbox = { x: centerX - botW / 2, y, w: botW, h: tierH };
            const accent = nodeAccentColor(palette, idx, item.color);
            const geom = buildShapeGeometry('polygon', { points, bbox }, `pyr_${item.id}`, style);

            nodes.push({
                id: `pyr_${item.id}`,
                itemIndex: idx,
                itemId: item.id,
                shape: 'polygon',
                ...bbox,
                points,
                fill: style.id === 'hand-drawn' ? `${accent}14` : `${accent}${style.tintAlpha}`,
                stroke: (style.id === 'hand-drawn' && !isBrandKit) ? style.ink : accent,
                accent,
                ...geom,
                icon: item.icon,
                iconSize: 24,
                iconSide: 'left',
                layoutKind: 'tier',
                label: item.label,
                labelLines: wrapTextLines(item.label, Math.max(12, Math.floor((topW - 56) / 10)), 1),
                labelSize: 18,
                description: item.description,
                descLines: item.description ? wrapTextLines(item.description, Math.max(18, Math.floor((botW - 80) / 8)), 2) : [],
                descSize: 13,
                metric: '',
            });
        });

    /* ------------------------------------------------------------------
     * 8. FUNNEL (descending conversion tiers with right-side metric callout)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'funnel') {
        const tiers = Math.min(n, 6);
        const maxW = Math.min(820, contentW * 0.86);
        const minW = Math.max(240, maxW * 0.36);
        const gapY = 10;
        const tierH = (contentH - gapY * (tiers - 1)) / tiers;
        const centerX = padX + contentW / 2;

        items.slice(0, tiers).forEach((item, idx) => {
            const topRatio = 1 - idx / tiers;
            const botRatio = 1 - (idx + 1) / tiers;
            const topW = minW + (maxW - minW) * topRatio;
            const botW = minW + (maxW - minW) * botRatio;
            const y = contentTop + idx * (tierH + gapY);
            const points = [
                [centerX - topW / 2, y],
                [centerX + topW / 2, y],
                [centerX + botW / 2, y + tierH],
                [centerX - botW / 2, y + tierH],
            ];
            const bbox = { x: centerX - topW / 2, y, w: topW, h: tierH };
            const accent = nodeAccentColor(palette, idx, item.color);
            const geom = buildShapeGeometry('polygon', { points, bbox }, `fun_${item.id}`, style);

            nodes.push({
                id: `fun_${item.id}`,
                itemIndex: idx,
                itemId: item.id,
                shape: 'polygon',
                ...bbox,
                points,
                fill: style.id === 'hand-drawn' ? `${accent}16` : `${accent}${style.tintAlpha}`,
                stroke: (style.id === 'hand-drawn' && !isBrandKit) ? style.ink : accent,
                accent,
                ...geom,
                icon: item.icon,
                iconSize: 24,
                iconSide: 'left',
                layoutKind: 'tier',
                label: item.label,
                labelLines: wrapTextLines(item.label, Math.max(12, Math.floor((botW - 56) / 10)), 1),
                labelSize: 18,
                description: item.description,
                descLines: item.description ? wrapTextLines(item.description, Math.max(18, Math.floor((botW - 60) / 8)), 2) : [],
                descSize: 13,
                metric: item.metric || '',
            });
        });

    /* ------------------------------------------------------------------
     * 9. MATRIX 2×2 (4 quadrants with crisp axes)
     * ---------------------------------------------------------------- */
    } else if (spec.archetype === 'matrix-2x2') {
        const gap = 24;
        const cellW = (contentW - gap) / 2;
        const cellH = (contentH - gap) / 2;
        const midX = padX + cellW + gap / 2;
        const midY = contentTop + cellH + gap / 2;

        decorations.push({
            id: 'mat_x',
            type: 'path',
            d: sketchLinePath(padX - 8, midY, padX + contentW + 8, midY, 'mat_x', style.roughness),
            stroke: style.muted,
            strokeWidth: 2,
        });
        decorations.push({
            id: 'mat_y',
            type: 'path',
            d: sketchLinePath(midX, contentTop - 8, midX, contentTop + contentH + 8, 'mat_y', style.roughness),
            stroke: style.muted,
            strokeWidth: 2,
        });

        items.slice(0, 4).forEach((item, idx) => {
            const r = Math.floor(idx / 2);
            const c = idx % 2;
            nodes.push(makeRectNode({
                id: `mat_${item.id}`,
                itemIndex: idx,
                item,
                x: padX + c * (cellW + gap),
                y: contentTop + r * (cellH + gap),
                w: cellW,
                h: cellH,
                style,
                palette,
                layoutKind: 'card',
                labelSize: 19,
                descSize: 14,
                showBadge: true,
            }));
        });

    /* ------------------------------------------------------------------
     * 10. PILLARS (vertical structured pillars under a subtle roof bar)
     * ---------------------------------------------------------------- */
    } else {
        const cols = Math.min(n, 5);
        const gapX = 22;
        const colW = (contentW - gapX * (cols - 1)) / cols;
        const roofH = 14;
        const roofY = contentTop + 4;
        const pillarTop = roofY + roofH + 18;
        const pillarH = Math.min(340, contentH - roofH - 22);

        // Subtle roof lintel
        decorations.push({
            id: 'pillars_roof',
            type: 'path',
            d: sketchLinePath(padX, roofY + roofH / 2, padX + contentW, roofY + roofH / 2, 'pil_roof', style.roughness),
            stroke: style.id === 'hand-drawn' ? style.ink : palette.colors[0],
            strokeWidth: 4,
        });

        items.slice(0, cols).forEach((item, idx) => {
            nodes.push(makeRectNode({
                id: `pil_${item.id}`,
                itemIndex: idx,
                item,
                x: padX + idx * (colW + gapX),
                y: pillarTop,
                w: colW,
                h: pillarH,
                style,
                palette,
                layoutKind: 'stacked',
                labelSize: cols >= 4 ? 17 : 19,
                descSize: 13.5,
                showBadge: true,
            }));
        });
    }

    return {
        spec,
        style,
        palette,
        width,
        height,
        titleLines,
        headerH,
        nodes,
        connectors,
        decorations,
    };
}

/**
 * Compile a semantic VisualSpec directly into 100% native, manipulable `DesignCanvas` elements
 * (enriched sketch/clean shapes with icons & inline text + dynamically bound connectors + title).
 * Every generated card can be dragged, resized, multi-selected, re-iconed, and re-styled at 60fps
 * while connected arrows bend & follow automatically!
 */
export function compileVisualToDesignElements(
    rawSpec,
    bounds = { x: 0, y: 0, w: VISUAL_W, h: VISUAL_H_16_9 },
    { baseZ = 1, groupId = null, adaptiveTitleColor = false, centerVertically = false } = {},
) {
    const scene = compileVisualScene(rawSpec);
    const sx = bounds.w / scene.width;
    const sy = bounds.h / scene.height;
    const scale = Math.min(sx, sy);
    const offX = bounds.x + (bounds.w - scene.width * scale) / 2;
    const offY = bounds.y + (bounds.h - scene.height * scale) / 2;

    const tx = (v) => Math.round(offX + v * scale);
    const ty = (v) => Math.round(offY + v * scale);
    const ts = (v) => Math.max(16, Math.round(v * scale));
    const isSketch = (scene.style.roughness || 0) > 0;
    const isHand = scene.style.id === 'hand-drawn';
    const isBrandKit = scene.palette?.id === BRAND_KIT_PALETTE_ID;
    const brandSnap = isBrandKit ? scene.spec?.brandKit : null;
    const brandHeadingStack = brandSnap?.headingFont ? buildFontStack(brandSnap.headingFont) : null;
    const brandBodyStack = brandSnap?.bodyFont ? buildFontStack(brandSnap.bodyFont) : null;

    const out = [];
    let z = baseZ;

    // 1. Title text element
    if (scene.spec.title) {
        out.push(createTextElement({
            id: makeId('txt'),
            groupId,
            x: tx(40),
            y: ty(14),
            w: ts(scene.width - 80),
            h: ts(Math.max(54, scene.headerH - 10)),
            zIndex: z++,
            html: `<p>${scene.spec.title}</p>${scene.spec.subtitle ? `<p>${scene.spec.subtitle}</p>` : ''}`,
            fontSize: Math.max(22, Math.round(32 * scale)),
            fontWeight: '700',
            fontFamily: isHand && !brandHeadingStack ? 'hand' : 'heading',
            customFontFamily: brandHeadingStack || null,
            tone: 'primary',
            color: adaptiveTitleColor ? null : scene.style.text,
            align: 'center',
            valign: 'middle',
            padding: 6,
        }));
    }

    // 2. Nodes -> ATOMIC, 100% DISSOCIABLE Napkin elements per card:
    //    - Frame (`shape`) + Icon (`icon`) + Title/Description (`text`) + optional Badge (`shape: 'pill'`)
    //    All atoms of a card share `cardGroup` so 1 click moves the whole card, double-click grabs any
    //    inner atom (icon/text/badge/frame) directly, and `Dissocier` breaks every piece completely free!
    const nodeIdToElId = new Map();
    for (const node of scene.nodes) {
        const cardGroup = makeId('card');
        const atomGroupId = groupId || cardGroup;
        const atomSubGroupId = groupId ? cardGroup : null;

        const fx = tx(node.x);
        const fy = ty(node.y);
        const fw = ts(node.w);
        const fh = ts(node.h);

        // 2a. Card Frame (`shape`) — connectors attach dynamically to this ID
        const frameId = makeId('shp');
        nodeIdToElId.set(node.id, frameId);
        out.push(createShapeElement('rounded', {
            id: frameId,
            groupId: atomGroupId,
            subGroupId: atomSubGroupId,
            x: fx,
            y: fy,
            w: fw,
            h: fh,
            zIndex: z++,
            fill: node.fill,
            stroke: node.stroke,
            strokeWidth: Math.max(1.8, Math.round((scene.style.strokeWidth || 2.2) * 10) / 10),
            borderRadius: Math.round((node.rx ?? scene.style.borderRadius ?? 16) * scale),
            sketch: isSketch,
            icon: null,
            badge: '',
            text: '',
            subtitle: '',
            textColor: scene.style.text,
            fontFamily: isHand && !brandBodyStack ? 'hand' : 'body',
            customFontFamily: brandBodyStack || null,
        }));

        const isStacked = node.layoutKind === 'stacked';
        const iconSide = isStacked ? 'top' : (node.iconSide === 'right' ? 'right' : 'left');
        const hasIcon = Boolean(node.icon);
        const iconDim = Math.max(24, Math.min(44, Math.round((node.iconSize || 30) * scale * 1.15)));
        const padIn = Math.max(10, Math.round(14 * scale));

        // 2b. Atomic Rich Text (`text`) — sits right above the card frame so icons & badges stay clickable on top!
        if (node.label || node.description) {
            let textX = fx + padIn;
            let textY = fy + padIn;
            let textW = Math.max(48, fw - padIn * 2);
            let textH = Math.max(36, fh - padIn * 2);
            let textAlign = 'center';

            if (hasIcon && iconSide === 'top') {
                const topOffset = Math.max(padIn, Math.round(fh * 0.14)) + iconDim + Math.max(4, Math.round(8 * scale));
                textY = fy + topOffset;
                textH = Math.max(36, fh - topOffset - padIn);
                textAlign = 'center';
            } else if (hasIcon && iconSide === 'left') {
                const leftOffset = padIn + iconDim + Math.max(8, Math.round(10 * scale));
                textX = fx + leftOffset;
                textW = Math.max(48, fw - leftOffset - padIn);
                textAlign = 'left';
            } else if (hasIcon && iconSide === 'right') {
                const rightReserve = padIn + iconDim + Math.max(8, Math.round(10 * scale));
                textX = fx + padIn;
                textW = Math.max(48, fw - rightReserve - padIn);
                textAlign = 'left';
            }

            const htmlParts = [];
            if (node.label) htmlParts.push(`<p><strong>${escapeHtml(node.label)}</strong></p>`);
            if (node.description) htmlParts.push(`<p>${escapeHtml(node.description)}</p>`);

            out.push(createTextElement({
                id: makeId('txt'),
                groupId: atomGroupId,
                subGroupId: atomSubGroupId,
                x: Math.round(textX),
                y: Math.round(textY),
                w: Math.round(textW),
                h: Math.round(textH),
                zIndex: z++,
                html: htmlParts.join(''),
                placeholder: 'Texte…',
                fontSize: Math.max(13, Math.round((node.description ? (node.descSize || 14.5) : (node.labelSize || 18)) * scale)),
                fontWeight: '400',
                fontFamily: isHand && !brandBodyStack ? 'hand' : 'body',
                customFontFamily: brandBodyStack || null,
                tone: 'primary',
                color: scene.style.text,
                align: textAlign,
                valign: 'middle',
                padding: Math.max(4, Math.round(6 * scale)),
            }));
        }

        // 2c. Atomic Badge Pill (`shape: 'pill'`) — above text so always independently clickable/movable!
        if (node.metric) {
            const bw = Math.min(fw / 2, Math.max(32, Math.round(36 * scale), 14 + String(node.metric).length * Math.max(7, 8 * scale)));
            const bh = Math.max(20, Math.round(22 * scale));
            out.push(createShapeElement('pill', {
                id: makeId('shp'),
                groupId: atomGroupId,
                subGroupId: atomSubGroupId,
                x: Math.round(fx + fw - bw - Math.max(8, Math.round(10 * scale))),
                y: Math.round(fy + Math.max(8, Math.round(10 * scale))),
                w: bw,
                h: bh,
                zIndex: z++,
                fill: node.accent ? `${node.accent}22` : '#f4f4f5',
                stroke: 'none',
                strokeWidth: 0,
                sketch: false,
                text: String(node.metric),
                textColor: node.accent || scene.style.text,
                fontSize: Math.max(11, Math.round(12 * scale)),
                fontFamily: 'body',
                customFontFamily: brandBodyStack || null,
            }));
        }

        // 2d. Atomic Icon (`icon`) — topmost zIndex inside the card so always 100% draggable & swappable!
        if (hasIcon) {
            let ix;
            let iy;
            if (iconSide === 'top') {
                ix = Math.round(fx + (fw - iconDim) / 2);
                iy = Math.round(fy + Math.max(padIn, fh * 0.14));
            } else if (iconSide === 'right') {
                ix = Math.round(fx + fw - padIn - iconDim);
                iy = Math.round(fy + (fh - iconDim) / 2);
            } else {
                ix = Math.round(fx + padIn);
                iy = Math.round(fy + (fh - iconDim) / 2);
            }
            out.push(createIconElement(node.icon, {
                id: makeId('icn'),
                groupId: atomGroupId,
                subGroupId: atomSubGroupId,
                x: ix,
                y: iy,
                w: iconDim,
                h: iconDim,
                zIndex: z++,
                color: (isHand && !isBrandKit) ? scene.style.ink : node.accent,
                strokeWidth: 1.9,
            }));
        }
    }

    // 3. Connectors -> native live dynamically bound Connector elements!
    for (const c of scene.connectors) {
        const fromElId = c.fromNodeId ? (nodeIdToElId.get(c.fromNodeId) || null) : null;
        const toElId = c.toNodeId ? (nodeIdToElId.get(c.toNodeId) || null) : null;
        out.push(createConnectorElement({
            id: makeId('con'),
            groupId,
            fromId: fromElId,
            fromPort: 'auto',
            toId: toElId,
            toPort: 'auto',
            x1: tx(c.x1),
            y1: ty(c.y1),
            x2: tx(c.x2),
            y2: ty(c.y2),
            curve: 'curved',
            stroke: c.color || scene.style.muted,
            strokeWidth: Math.max(1.8, Math.round((c.strokeWidth || 2.2) * 10) / 10),
            dashed: Boolean(c.dashed),
            arrowEnd: Boolean(c.arrowPath),
            arrowStart: false,
            sketch: isSketch,
            zIndex: z++,
        }));
    }

    // 4. Timeline spine / Pillars lintel -> clean native line/arrow shape if applicable
    if (scene.spec.archetype === 'timeline') {
        const spineY = ty(scene.headerH + 14 + Math.max(260, scene.height - scene.headerH - 52) / 2);
        out.push(createShapeElement('arrow', {
            id: makeId('shp'),
            groupId,
            x: tx(72),
            y: spineY - 12,
            w: ts(scene.width - 144),
            h: 24,
            zIndex: baseZ,
            fill: 'transparent',
            stroke: isHand ? scene.style.ink : scene.palette.colors[0],
            strokeWidth: 3,
            sketch: isSketch,
        }));
    }

    // Optional vertical centering inside a fixed 16:9 presentation slide box
    if (centerVertically && out.length > 0) {
        let minY = Infinity;
        let maxY = -Infinity;
        for (const el of out) {
            if (el.type === 'connector') {
                if (Number.isFinite(el.y1)) { minY = Math.min(minY, el.y1); maxY = Math.max(maxY, el.y1); }
                if (Number.isFinite(el.y2)) { minY = Math.min(minY, el.y2); maxY = Math.max(maxY, el.y2); }
            } else {
                minY = Math.min(minY, el.y);
                maxY = Math.max(maxY, el.y + el.h);
            }
        }
        const spanH = maxY - minY;
        if (Number.isFinite(spanH) && spanH > 0 && spanH < bounds.h) {
            const dy = Math.round((bounds.y + (bounds.h - spanH) / 2) - minY);
            if (Math.abs(dy) >= 4) {
                for (const el of out) {
                    if (el.type === 'connector') {
                        if (Number.isFinite(el.y1)) el.y1 += dy;
                        if (Number.isFinite(el.y2)) el.y2 += dy;
                    } else {
                        el.y += dy;
                    }
                }
            }
        }
    }

    return {
        elements: out,
        width: bounds.w,
        height: bounds.h,
        background: scene.style.bg,
        spec: scene.spec,
    };
}

/**
 * Explode a smart VisualSpec into native manipulable DesignCanvas elements
 * positioned cleanly inside `bounds` in 1280×720 space!
 */
export function explodeVisualToSlideElements(rawSpec, bounds = { x: 80, y: 45, w: 1120, h: 630 }, baseZ = 1, { groupId = null } = {}) {
    return compileVisualToDesignElements(rawSpec, bounds, {
        baseZ,
        groupId,
        adaptiveTitleColor: true,
        centerVertically: true,
    }).elements;
}
