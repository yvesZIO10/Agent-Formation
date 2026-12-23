import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { EditorContent, useEditor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Highlight from '@tiptap/extension-highlight';
import { Placeholder } from '@tiptap/extensions';
import { IconPhotoPlus as ImagePlus, IconLoader2 as Loader2 } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { CommentMarks, commentMarksKey } from './comment-marks.js';
import { BubbleBar } from './menus.jsx';
import { VisualRenderer, renderVisualSvgString } from '../visuals/VisualRenderer.jsx';
import { VISUAL_ICONS } from '../visuals/visual-icons.js';
import { adaptElementForDarkUi, isDarkHexSurface } from '../visuals/visual-dark-adapt.js';
import {
    cleanEllipsePath,
    cleanPolygonPath,
    cleanRoundedRectPath,
    sketchArrowheadPath,
    sketchEllipsePaths,
    sketchLinePath,
    sketchPolygonPaths,
    sketchRoundedRectPaths,
} from '../visuals/visual-sketch.js';
import {
    SLIDE_H,
    SLIDE_W,
    createConnectorElement,
    createFreehandElement,
    escapeHtml,
    getTheme,
    isRichHtmlEmpty,
    sanitizeSlideHtml,
} from './slide-deck.js';
import {
    buildConnectorPaths,
    buildElementMap,
    buildLiveFreehandPath,
    buildSmoothFreehandPath,
    computeSmartSnap,
    computeTightVisualFrame,
    expandSelectionWithGroups,
    findIntersectingElementIds,
    getNodePorts,
    getSelectionBounds,
    normalizeFreehandPoints,
    scaleElementsInBounds,
} from './scene-geometry.js';

const HAND_FONT = '"Caveat", "Patrick Hand", "Comic Sans MS", "Segoe Print", cursive';

const HANDLES = [
    { key: 'nw', x: 0, y: 0, cursor: 'nwse-resize' },
    { key: 'n', x: 0.5, y: 0, cursor: 'ns-resize' },
    { key: 'ne', x: 1, y: 0, cursor: 'nesw-resize' },
    { key: 'e', x: 1, y: 0.5, cursor: 'ew-resize' },
    { key: 'se', x: 1, y: 1, cursor: 'nwse-resize' },
    { key: 's', x: 0.5, y: 1, cursor: 'ns-resize' },
    { key: 'sw', x: 0, y: 1, cursor: 'nesw-resize' },
    { key: 'w', x: 0, y: 0.5, cursor: 'ew-resize' },
];

const CONNECT_PORTS = [
    { key: 'top', x: 0.5, y: 0, ox: 0, oy: -1 },
    { key: 'right', x: 1, y: 0.5, ox: 1, oy: 0 },
    { key: 'bottom', x: 0.5, y: 1, ox: 0, oy: 1 },
    { key: 'left', x: 0, y: 0.5, ox: -1, oy: 0 },
];

function resolveTextColor(el, theme) {
    if (el.color) return el.color;
    if (el.tone === 'muted') return theme.muted;
    if (el.tone === 'accent') return theme.accent;
    return theme.text;
}

function resolveFontFamily(el, theme) {
    if (el.customFontFamily) return el.customFontFamily;
    if (el.fontFamily === 'heading') return theme.headingFont;
    if (el.fontFamily === 'hand') return HAND_FONT;
    if (el.fontFamily === 'mono') return 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace';
    return theme.bodyFont;
}

function justifyForValign(valign) {
    if (valign === 'middle') return 'center';
    if (valign === 'bottom') return 'flex-end';
    return 'flex-start';
}

function hexLuminance(hex) {
    if (typeof hex !== 'string' || !/^#[0-9a-f]{3,6}$/i.test(hex.trim())) return null;
    let h = hex.trim().slice(1);
    if (h.length === 3) h = h.split('').map((c) => c + c).join('');
    const r = parseInt(h.slice(0, 2), 16) / 255;
    const g = parseInt(h.slice(2, 4), 16) / 255;
    const b = parseInt(h.slice(4, 6), 16) / 255;
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function resolveContrastTextColor(explicitColor, fill, theme) {
    if (explicitColor) return explicitColor;
    const lum = hexLuminance(fill);
    if (lum !== null) {
        return lum > 0.56 ? '#1f2328' : '#f4f4f5';
    }
    return theme.text;
}

function diamondPoints(w, h, pad) {
    return [
        [w / 2, pad],
        [w - pad, h / 2],
        [w / 2, h - pad],
        [pad, h / 2],
    ];
}

/**
 * Focused inline TipTap editor mounted for the active text box:
 * shares the EXACT same BubbleBar (Ask AI, Generate Visual, Comments, marks, links)
 * and CommentMarks highlights as Word-style TipTap documents.
 */
function CanvasTextBoxEditor({
    element,
    theme,
    onUpdateHtml,
    onBlurExit,
    onActiveEditorChange,
    assist = null,
    onComment = null,
    comments = null,
    onOpenComment = null,
    onGenerateVisual = null,
    startPointRef = null,
}) {
    const updateRef = useRef(onUpdateHtml);
    updateRef.current = onUpdateHtml;
    const exitRef = useRef(onBlurExit);
    exitRef.current = onBlurExit;
    const commentRef = useRef(onComment);
    commentRef.current = onComment;
    const openCommentRef = useRef(onOpenComment);
    openCommentRef.current = onOpenComment;

    const editor = useEditor({
        extensions: [
            StarterKit.configure({
                heading: false,
                blockquote: false,
                codeBlock: false,
                horizontalRule: false,
                // Else an empty line follows each list, and the caret starts there, out of the list.
                trailingNode: false,
                link: { openOnClick: false, autolink: true },
            }),
            Highlight,
            Placeholder.configure({
                placeholder: element.placeholder || __('Write…'),
            }),
            CommentMarks.configure({ onOpen: (id) => openCommentRef.current?.(id) }),
        ],
        content: element.html || '<p></p>',
        autofocus: 'end',
        // Runs after the autofocus: the caret goes where the text was clicked.
        onCreate: ({ editor: e }) => {
            const point = startPointRef?.current;
            const at = point && e.view.posAtCoords(point);
            if (at) e.commands.setTextSelection(at.pos);
            if (startPointRef) startPointRef.current = null;
        },
        immediatelyRender: true,
        editorProps: {
            attributes: {
                class: 'slide-tiptap outline-none w-full min-h-[1em]',
                'data-testid': 'slide-textbox-editor',
            },
            handleKeyDown: (view, event) => {
                const mod = event.ctrlKey || event.metaKey;
                const key = event.key.toLowerCase();
                if (event.key === 'Escape') {
                    event.preventDefault();
                    exitRef.current?.();
                    return true;
                }
                if (mod && !event.shiftKey && !event.altKey && key === 'k') {
                    event.preventDefault();
                    view.dom.dispatchEvent(new CustomEvent('demobox:open-link-editor'));
                    return true;
                }
                if (mod && event.altKey && key === 'm' && commentRef.current) {
                    const { from, to } = view.state.selection;
                    const quote = view.state.doc.textBetween(from, to, ' ').trim();
                    if (quote) {
                        event.preventDefault();
                        const coords = view.coordsAtPos(from);
                        commentRef.current({ quote, top: coords?.top ?? null });
                        return true;
                    }
                }
                return false;
            },
        },
        onUpdate: ({ editor: e }) => {
            const html = e.getHTML();
            updateRef.current(isRichHtmlEmpty(html) ? '' : html);
        },
    });

    const quoted = JSON.stringify((comments || []).filter((c) => c.quote).map((c) => ({ id: c.id, quote: c.quote })));
    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.view.dispatch(editor.state.tr.setMeta(commentMarksKey, JSON.parse(quoted)));
        }
    }, [editor, quoted]);

    useEffect(() => {
        onActiveEditorChange?.(editor || null);
        return () => onActiveEditorChange?.(null);
    }, [editor, onActiveEditorChange]);

    if (!editor) return null;
    return (
        <div
            className="flex h-full w-full flex-col overflow-hidden"
            style={{
                justifyContent: justifyForValign(element.valign),
                textAlign: element.align || 'left',
                color: resolveTextColor(element, theme),
                fontFamily: resolveFontFamily(element, theme),
                fontSize: `${element.fontSize || 24}px`,
                fontWeight: element.fontWeight || '400',
                lineHeight: element.fontSize >= 48 ? 1.12 : element.fontSize >= 32 ? 1.2 : 1.42,
                letterSpacing: element.fontSize >= 44 ? '-0.02em' : 'normal',
                padding: `${element.padding ?? 8}px`,
            }}
            onPointerDown={(e) => e.stopPropagation()}
        >
            <BubbleBar
                editor={editor}
                assist={assist}
                onComment={onComment}
                onGenerateVisual={onGenerateVisual}
                hideTurnInto
            />
            <EditorContent editor={editor} />
        </div>
    );
}

/**
 * Enriched Shape renderer: supports clean vector OR Napkin hand-drawn dual-pass sketch outlines,
 * vector icons (`VISUAL_ICONS`), numbered badge pills, title + subtitle, and direct inline editing.
 */
function ShapeVisual({ element, theme, editing, onChangeFields, onExitEdit }) {
    const {
        id,
        shape = 'rounded',
        w,
        h,
        fill,
        stroke,
        strokeWidth = 2,
        opacity = 1,
        borderRadius,
        sketch = false,
        icon = null,
        iconSide = 'top',
        iconColor = null,
        badge = '',
        badgeColor = null,
        text = '',
        subtitle = '',
        textColor,
        fontSize = 22,
        subtitleSize = 15,
        fontFamily = 'body',
    } = element;

    const sw = Math.max(0, Number(strokeWidth) || 0);
    const pad = Math.max(sw / 2 + 1, 3);
    const resolvedFill = fill || 'transparent';
    const resolvedStroke = stroke || 'none';
    const markerId = `arrow_${id}`;
    const rx = borderRadius ?? (shape === 'pill' ? Math.min(w, h) / 2 : shape === 'rect' ? 0 : 16);
    const resolvedFont = element.customFontFamily || (fontFamily === 'hand' ? HAND_FONT : (fontFamily === 'heading' ? theme.headingFont : theme.bodyFont));
    const resolvedTextColor = resolveContrastTextColor(textColor, resolvedFill, theme);
    const iconEntry = icon && VISUAL_ICONS[icon] ? VISUAL_ICONS[icon] : null;
    const strokeLum = hexLuminance(stroke);
    const fillLum = hexLuminance(resolvedFill);
    const strokeMatchesFill = strokeLum !== null && fillLum !== null && Math.abs(strokeLum - fillLum) < 0.2;
    const resolvedIconColor = iconColor || (!strokeMatchesFill && stroke && stroke !== 'none' ? stroke : resolvedTextColor);
    const iconPx = Math.max(20, Math.min(34, Math.round(Math.min(w, h) * 0.22)));
    const isLine = shape === 'line' || shape === 'arrow';

    const shapeSvg = useMemo(() => {
        const iw = Math.max(2, w - pad * 2);
        const ih = Math.max(2, h - pad * 2);
        if (shape === 'line') {
            if (sketch) {
                const d = sketchLinePath(pad, h / 2, Math.max(pad + 1, w - pad), h / 2, id, 1.1);
                return <path d={d} fill="none" stroke={stroke || theme.accent} strokeWidth={Math.max(2, sw)} strokeLinecap="round" />;
            }
            return <line x1={pad} y1={h / 2} x2={Math.max(pad + 1, w - pad)} y2={h / 2} stroke={stroke || theme.accent} strokeWidth={Math.max(2, sw)} strokeLinecap="round" />;
        }
        if (shape === 'arrow') {
            if (sketch) {
                const x2 = Math.max(pad + 4, w - pad - 4);
                const d = sketchLinePath(pad, h / 2, x2, h / 2, id, 1.1);
                const ah = sketchArrowheadPath(x2, h / 2, 0, 11, `${id}_ah`, 0.9);
                return (
                    <>
                        <path d={d} fill="none" stroke={stroke || theme.accent} strokeWidth={Math.max(2, sw)} strokeLinecap="round" />
                        <path d={ah} fill="none" stroke={stroke || theme.accent} strokeWidth={Math.max(2, sw)} strokeLinecap="round" strokeLinejoin="round" />
                    </>
                );
            }
            return (
                <>
                    <defs>
                        <marker id={markerId} viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                            <path d="M 0 1 L 10 5 L 0 9 z" fill={stroke || theme.accent} />
                        </marker>
                    </defs>
                    <line x1={pad} y1={h / 2} x2={Math.max(pad + 1, w - pad - 4)} y2={h / 2} stroke={stroke || theme.accent} strokeWidth={Math.max(2, sw)} strokeLinecap="round" markerEnd={`url(#${markerId})`} />
                </>
            );
        }
        if (shape === 'ellipse') {
            if (sketch) {
                const fillD = cleanEllipsePath(w / 2, h / 2, Math.max(1, iw / 2), Math.max(1, ih / 2));
                const passes = sketchEllipsePaths(w / 2, h / 2, Math.max(1, iw / 2), Math.max(1, ih / 2), id, 1.15);
                return (
                    <>
                        <path d={fillD} fill={resolvedFill} stroke="none" />
                        {sw > 0 && resolvedStroke !== 'none' && passes.map((d, i) => (
                            <path key={i} d={d} fill="none" stroke={resolvedStroke} strokeWidth={i === 0 ? sw : Math.max(1, sw * 0.72)} strokeOpacity={i === 0 ? 1 : 0.65} strokeLinecap="round" strokeLinejoin="round" />
                        ))}
                    </>
                );
            }
            return <ellipse cx={w / 2} cy={h / 2} rx={Math.max(1, iw / 2)} ry={Math.max(1, ih / 2)} fill={resolvedFill} stroke={resolvedStroke} strokeWidth={sw} />;
        }
        if (shape === 'diamond') {
            const pts = diamondPoints(w, h, pad);
            const fillD = cleanPolygonPath(pts);
            if (sketch) {
                const passes = sketchPolygonPaths(pts, id, 1.15);
                return (
                    <>
                        <path d={fillD} fill={resolvedFill} stroke="none" />
                        {sw > 0 && resolvedStroke !== 'none' && passes.map((d, i) => (
                            <path key={i} d={d} fill="none" stroke={resolvedStroke} strokeWidth={i === 0 ? sw : Math.max(1, sw * 0.72)} strokeOpacity={i === 0 ? 1 : 0.65} strokeLinecap="round" strokeLinejoin="round" />
                        ))}
                    </>
                );
            }
            return <path d={fillD} fill={resolvedFill} stroke={resolvedStroke} strokeWidth={sw} strokeLinejoin="round" />;
        }
        // rect, rounded, pill
        const effectiveRx = shape === 'rect' ? 0 : shape === 'pill' ? Math.min(iw, ih) / 2 : Math.min(rx, iw / 2, ih / 2);
        if (sketch) {
            const fillD = cleanRoundedRectPath(pad, pad, iw, ih, effectiveRx);
            const passes = sketchRoundedRectPaths(pad, pad, iw, ih, effectiveRx, id, 1.15);
            return (
                <>
                    <path d={fillD} fill={resolvedFill} stroke="none" />
                    {sw > 0 && resolvedStroke !== 'none' && passes.map((d, i) => (
                        <path key={i} d={d} fill="none" stroke={resolvedStroke} strokeWidth={i === 0 ? sw : Math.max(1, sw * 0.72)} strokeOpacity={i === 0 ? 1 : 0.65} strokeLinecap="round" strokeLinejoin="round" />
                    ))}
                </>
            );
        }
        return <rect x={pad} y={pad} width={iw} height={ih} rx={effectiveRx} ry={effectiveRx} fill={resolvedFill} stroke={resolvedStroke} strokeWidth={sw} />;
    }, [id, shape, w, h, pad, sw, rx, sketch, resolvedFill, resolvedStroke, stroke, theme.accent, markerId]);

    const hasContent = !isLine && (editing || text || subtitle || iconEntry);
    const horizontalIcon = iconEntry && (iconSide === 'left' || iconSide === 'right');

    const iconNode = iconEntry ? (
        <svg
            width={iconPx}
            height={iconPx}
            viewBox="0 0 24 24"
            fill="none"
            stroke={resolvedIconColor}
            strokeWidth={1.9}
            strokeLinecap="round"
            strokeLinejoin="round"
            className="shrink-0"
            aria-hidden="true"
        >
            {iconEntry.paths.map((d, i) => <path key={i} d={d} />)}
        </svg>
    ) : null;

    return (
        <div className="relative h-full w-full select-none" style={{ opacity }}>
            <svg width={w} height={h} viewBox={`0 0 ${w} ${h}`} className="block h-full w-full overflow-visible">
                {shapeSvg}
            </svg>

            {/* Optional subtle numbered step badge */}
            {!isLine && badge && (
                <span
                    className="pointer-events-none absolute right-2.5 top-2.5 grid min-w-[24px] place-items-center rounded-full px-1.5 py-0.5 text-[12px] font-bold leading-none"
                    style={{
                        backgroundColor: badgeColor ? `${badgeColor}20` : 'rgba(24,24,27,0.08)',
                        color: badgeColor || resolvedTextColor,
                        fontFamily: theme.bodyFont,
                    }}
                >
                    {badge}
                </span>
            )}

            {hasContent && (
                <div
                    className={cn(
                        'pointer-events-none absolute inset-0 flex items-center justify-center overflow-hidden',
                        shape === 'pill'
                            ? 'gap-1 whitespace-nowrap px-1.5 py-0.5'
                            : 'gap-2.5 px-4 py-3',
                        horizontalIcon
                            ? (iconSide === 'right' ? 'flex-row-reverse justify-between text-left' : 'flex-row text-left')
                            : 'flex-col text-center',
                    )}
                >
                    {iconNode}

                    {editing ? (
                        <div
                            className="pointer-events-auto flex min-w-0 flex-1 flex-col items-center justify-center gap-1"
                            onPointerDown={(e) => e.stopPropagation()}
                        >
                            <input
                                type="text"
                                autoFocus
                                value={text}
                                onChange={(e) => onChangeFields?.({ text: e.target.value })}
                                onKeyDown={(e) => {
                                    if (e.key === 'Escape' || (e.key === 'Enter' && !e.shiftKey)) {
                                        e.preventDefault();
                                        onExitEdit?.();
                                    }
                                }}
                                placeholder={__('Label…')}
                                style={{
                                    color: resolvedTextColor,
                                    fontSize: `${fontSize}px`,
                                    fontFamily: resolvedFont,
                                    textAlign: horizontalIcon ? 'left' : 'center',
                                }}
                                className="w-full bg-transparent font-semibold leading-snug outline-none placeholder:opacity-40"
                            />
                            {(subtitle || h >= 108) && (
                                <textarea
                                    rows={2}
                                    value={subtitle}
                                    onChange={(e) => onChangeFields?.({ subtitle: e.target.value })}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Escape') {
                                            e.preventDefault();
                                            onExitEdit?.();
                                        }
                                    }}
                                    placeholder={__('Details…')}
                                    style={{
                                        color: resolvedTextColor,
                                        opacity: 0.76,
                                        fontSize: `${subtitleSize}px`,
                                        fontFamily: resolvedFont,
                                        textAlign: horizontalIcon ? 'left' : 'center',
                                    }}
                                    className="w-full resize-none bg-transparent leading-snug outline-none placeholder:opacity-35"
                                />
                            )}
                        </div>
                    ) : (
                        (text || subtitle) && (
                            <div className={cn('min-w-0', horizontalIcon ? 'flex-1' : 'w-full')}>
                                {text && (
                                    <div
                                        style={{
                                            color: resolvedTextColor,
                                            fontSize: `${fontSize}px`,
                                            fontFamily: resolvedFont,
                                            lineHeight: 1.24,
                                        }}
                                        className={cn(
                                            'font-semibold',
                                            shape === 'pill' ? 'whitespace-nowrap leading-none' : 'whitespace-pre-wrap break-words',
                                        )}
                                    >
                                        {text}
                                    </div>
                                )}
                                {subtitle && (
                                    <div
                                        style={{
                                            color: resolvedTextColor,
                                            opacity: 0.74,
                                            fontSize: `${subtitleSize}px`,
                                            fontFamily: resolvedFont,
                                            lineHeight: 1.32,
                                        }}
                                        className="mt-1 whitespace-pre-wrap break-words font-normal"
                                    >
                                        {subtitle}
                                    </div>
                                )}
                            </div>
                        )
                    )}
                </div>
            )}
        </div>
    );
}

/** Editable or read-only Table element rendered inside its bounding box. */
function TableVisual({ element, theme, readOnly, selected, onUpdateCell }) {
    const rows = Array.isArray(element.rows) && element.rows.length ? element.rows : [['', '']];
    const headerRow = element.headerRow !== false;
    const fontSize = element.fontSize || 20;

    return (
        <div
            className="h-full w-full overflow-hidden rounded-lg"
            style={{
                border: `1.5px solid ${theme.border}`,
                backgroundColor: theme.bg,
                fontFamily: theme.bodyFont,
                fontSize: `${fontSize}px`,
                color: theme.text,
            }}
        >
            <table className="h-full w-full border-collapse table-fixed">
                <tbody>
                    {rows.map((row, rIdx) => {
                        const isHead = headerRow && rIdx === 0;
                        return (
                            <tr
                                key={rIdx}
                                style={{
                                    backgroundColor: isHead ? theme.surface : 'transparent',
                                    borderBottom: rIdx < rows.length - 1 ? `1px solid ${theme.border}` : 'none',
                                }}
                            >
                                {row.map((cell, cIdx) => (
                                    <td
                                        key={cIdx}
                                        style={{
                                            borderRight: cIdx < row.length - 1 ? `1px solid ${theme.border}` : 'none',
                                            padding: '10px 14px',
                                            fontWeight: isHead ? 600 : 400,
                                            verticalAlign: 'middle',
                                        }}
                                        className="overflow-hidden"
                                    >
                                        {!readOnly && selected ? (
                                            <input
                                                type="text"
                                                value={cell}
                                                onPointerDown={(e) => e.stopPropagation()}
                                                onChange={(e) => onUpdateCell?.(rIdx, cIdx, e.target.value)}
                                                placeholder={isHead ? `Colonne ${cIdx + 1}` : ''}
                                                style={{ color: 'inherit', fontWeight: 'inherit', fontSize: 'inherit' }}
                                                className="w-full bg-transparent outline-none placeholder:opacity-40"
                                            />
                                        ) : (
                                            <span className="block truncate">{cell || '\u00a0'}</span>
                                        )}
                                    </td>
                                ))}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

/**
 * Unified 60fps Direct-Manipulation DesignCanvas:
 * Shared by 16:9 Presentations, Napkin-style Atelier Visuel, and inline TipTap Visual blocks.
 *
 * Features:
 * - Multi-selection (rubber-band marquee, Shift+Click, group bounding box & Canva drill-down)
 * - 60fps rAF interaction pipeline (zero parent React re-renders or Markdown serialization during drag/resize/draw)
 * - Smart magnetic guides + equal-spacing Canva pills (hold Alt to bypass)
 * - Dynamic bound connectors with live re-routing + Napkin drag-to-connect midpoint ports & snap landmarks
 * - Native Freehand Pen & Highlighter drawing tool
 * - Enriched clean & hand-drawn sketch shapes with icons, badges & inline editing
 * - Unified TipTap inline text boxes with BubbleBar & CommentMarks
 */
export function DesignCanvas({
    elements = [],
    width = SLIDE_W,
    height = SLIDE_H,
    fitContent = false,
    fitPadding = null,
    background = null,
    themeId = 'minimal',
    adaptDarkUi = false,
    darkCardBg = '#2e2e2b',
    readOnly = false,
    showGrid = false,
    dotGrid = false,
    showEmptyPlaceholders = false,
    selectedIds = [],
    editingId = null,
    activeTool = 'select', // 'select' | 'pen' | 'highlighter'
    penSettings = null,
    onSelectIds = null,
    onStartEdit = null,
    onStopEdit = null,
    onChangeElements = null,
    onUpdateElement = null,
    onCommitElement = null,
    onUploadImage = null,
    onActiveEditorChange = null,
    assist = null,
    onComment = null,
    comments = null,
    onOpenComment = null,
    onGenerateVisual = null,
    onEditVisual = null,
    className = '',
    testId = null,
}) {
    const containerRef = useRef(null);
    const stageRef = useRef(null);
    const [scale, setScale] = useState(0.5);
    const [uploadingId, setUploadingId] = useState(null);
    const fileInputRef = useRef(null);
    const editPointRef = useRef(null);
    const uploadTargetIdRef = useRef(null);

    // 60fps local interaction state (never triggers parent re-renders or serialization until pointerup!)
    const [liveOverrides, setLiveOverrides] = useState(null); // Map<id, Partial<el>> | null
    const [guides, setGuides] = useState({ x: null, y: null, spacing: [] });
    const [marquee, setMarquee] = useState(null); // { x, y, w, h } | null
    const [connectDrag, setConnectDrag] = useState(null); // { fromId, fromPort, x1, y1, x2, y2, snapTarget } | null
    const [livePenPoints, setLivePenPoints] = useState(null); // Array<{x, y}> | null
    const [hoveredId, setHoveredId] = useState(null);

    const theme = getTheme(themeId);
    const stageBg = background || theme.bg;
    const selectedSet = useMemo(() => new Set(selectedIds || []), [selectedIds]);

    const sortedElements = useMemo(
        () => [...(elements || [])].sort((a, b) => (a.zIndex || 0) - (b.zIndex || 0)),
        [elements],
    );

    const isInteracting = Boolean(liveOverrides || marquee || connectDrag || livePenPoints);

    // Content-hugging viewport for adaptive visual frames (always disabled on fixed 16:9 slides).
    // Frozen while dragging/resizing/drawing so pointer math stays 100% jitter-free, then hugs tightly on drop!
    const rawFrame = useMemo(() => {
        if (!fitContent) {
            return { viewX: 0, viewY: 0, viewW: width, viewH: height, isEmpty: sortedElements.length === 0 };
        }
        return computeTightVisualFrame(sortedElements, width, height, fitPadding || undefined);
    }, [fitContent, sortedElements, width, height, fitPadding]);

    const frozenFrameRef = useRef(rawFrame);
    if (!isInteracting) {
        frozenFrameRef.current = rawFrame;
    }
    const frame = (fitContent && isInteracting) ? frozenFrameRef.current : rawFrame;

    const effectiveElements = useMemo(() => {
        if (!liveOverrides || liveOverrides.size === 0) return sortedElements;
        return sortedElements.map((el) => {
            const ov = liveOverrides.get(el.id);
            return ov ? { ...el, ...ov } : el;
        });
    }, [sortedElements, liveOverrides]);

    const displayElements = useMemo(() => {
        if (!adaptDarkUi) return effectiveElements;
        return effectiveElements.map((el) => adaptElementForDarkUi(el, { cardDarkBg: darkCardBg }));
    }, [effectiveElements, adaptDarkUi, darkCardBg]);

    const elementsById = useMemo(
        () => buildElementMap(displayElements),
        [displayElements],
    );

    const connectors = useMemo(
        () => displayElements.filter((el) => el.type === 'connector'),
        [displayElements],
    );

    const nonConnectors = useMemo(
        () => displayElements.filter((el) => el.type !== 'connector'),
        [displayElements],
    );

    const commitElements = useCallback((nextElements, { commit = true, recordHistory = true } = {}) => {
        if (onChangeElements) {
            onChangeElements(nextElements, { commit, recordHistory });
        }
    }, [onChangeElements]);

    const patchSingleElement = useCallback((id, patch, commit = false) => {
        if (onUpdateElement && !onChangeElements) {
            onUpdateElement(id, patch, commit);
            return;
        }
        const next = (elements || []).map((el) => (el.id === id ? { ...el, ...patch } : el));
        if (onChangeElements) {
            onChangeElements(next, { commit, recordHistory: commit });
        } else if (commit && onCommitElement) {
            onCommitElement(id, patch);
        } else {
            onUpdateElement?.(id, patch, commit);
        }
    }, [elements, onChangeElements, onUpdateElement, onCommitElement]);

    useLayoutEffect(() => {
        const el = containerRef.current;
        if (!el) return undefined;
        const measure = () => {
            const rect = el.getBoundingClientRect();
            if (rect.width > 0 && frame.viewW > 0) {
                setScale(rect.width / frame.viewW);
            }
        };
        measure();
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    }, [frame.viewW]);

    const clientToStage = useCallback((clientX, clientY) => {
        const rect = stageRef.current?.getBoundingClientRect();
        if (!rect || rect.width <= 0) return { x: 0, y: 0 };
        return {
            x: ((clientX - rect.left) / rect.width) * width,
            y: ((clientY - rect.top) / rect.height) * height,
        };
    }, [width, height]);

    const handleFileChosen = useCallback(async (file, elementId) => {
        if (!file || !elementId) return;
        setUploadingId(elementId);
        try {
            let url = '';
            if (onUploadImage) {
                url = await onUploadImage(file);
            } else {
                url = await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(String(reader.result || ''));
                    reader.onerror = () => reject(new Error('Image non lisible'));
                    reader.readAsDataURL(file);
                });
            }
            if (url) {
                patchSingleElement(elementId, { src: url, alt: file.name.replace(/\.[^.]+$/, '') }, true);
            }
        } finally {
            setUploadingId(null);
        }
    }, [onUploadImage, patchSingleElement]);

    /** Find the nearest sibling node port within `maxDist` stage pixels (for Napkin snap landmarks). */
    const findNearestSnapPort = useCallback((pt, excludeId = null, maxDist = 28) => {
        let best = null;
        let bestDist = maxDist;
        for (const el of nonConnectors) {
            if (el.id === excludeId || el.type === 'freehand') continue;
            const ports = getNodePorts(el);
            for (const [portKey, coords] of Object.entries(ports)) {
                const d = Math.hypot(pt.x - coords.x, pt.y - coords.y);
                if (d < bestDist) {
                    bestDist = d;
                    best = { id: el.id, port: portKey, x: coords.x, y: coords.y };
                }
            }
            // Also allow dropping anywhere inside the shape body -> auto port
            if (pt.x >= el.x && pt.x <= el.x + el.w && pt.y >= el.y && pt.y <= el.y + el.h) {
                const cx = el.x + el.w / 2;
                const cy = el.y + el.h / 2;
                const d = Math.hypot(pt.x - cx, pt.y - cy) * 0.35;
                if (d < bestDist) {
                    bestDist = d;
                    best = { id: el.id, port: 'auto', x: pt.x, y: pt.y };
                }
            }
        }
        return best;
    }, [nonConnectors]);

    /* -----------------------------------------------------------------------
     * 1. STAGE POINTER DOWN: Freehand Pen/Highlighter OR Rubber-Band Marquee
     * --------------------------------------------------------------------- */
    const handleStagePointerDown = (event) => {
        if (readOnly || event.button !== 0) return;

        // A. FREEHAND PEN / HIGHLIGHTER MODE
        if (activeTool === 'pen' || activeTool === 'highlighter') {
            event.stopPropagation();
            event.preventDefault();
            onStopEdit?.();
            onSelectIds?.([]);

            const isHighlighter = activeTool === 'highlighter' || Boolean(penSettings?.highlighter);
            const startPt = clientToStage(event.clientX, event.clientY);
            const pts = [startPt];
            let raf = 0;

            setLivePenPoints([startPt]);

            const onMove = (e) => {
                const p = clientToStage(e.clientX, e.clientY);
                const last = pts[pts.length - 1];
                if (Math.hypot(p.x - last.x, p.y - last.y) < 2) return;
                pts.push(p);
                if (!raf) {
                    raf = requestAnimationFrame(() => {
                        raf = 0;
                        setLivePenPoints([...pts]);
                    });
                }
            };

            const onUp = () => {
                window.removeEventListener('pointermove', onMove);
                window.removeEventListener('pointerup', onUp);
                window.removeEventListener('pointercancel', onUp);
                if (raf) cancelAnimationFrame(raf);
                setLivePenPoints(null);

                const norm = normalizeFreehandPoints(pts, 3);
                if (!norm) return;
                const maxZ = (elements || []).reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
                const ink = createFreehandElement({
                    ...norm,
                    zIndex: maxZ + 1,
                    stroke: penSettings?.stroke || (isHighlighter ? '#facc15' : '#1f2328'),
                    strokeWidth: penSettings?.strokeWidth || (isHighlighter ? 20 : 3.5),
                    opacity: isHighlighter ? 0.36 : 1,
                    highlighter: isHighlighter,
                });
                commitElements([...(elements || []), ink], { commit: true, recordHistory: true });
            };

            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', onUp);
            window.addEventListener('pointercancel', onUp);
            return;
        }

        // B. SELECT TOOL: MARQUEE RUBBER-BAND SELECTION ON EMPTY CANVAS
        onStopEdit?.();
        const origin = clientToStage(event.clientX, event.clientY);
        const additive = event.shiftKey;
        const baseIds = additive ? [...(selectedIds || [])] : [];
        if (!additive) {
            onSelectIds?.([]);
        }
        let draggingMarquee = false;
        let raf = 0;
        let latestRect = null;

        const onMove = (e) => {
            const cur = clientToStage(e.clientX, e.clientY);
            if (!draggingMarquee && Math.hypot(cur.x - origin.x, cur.y - origin.y) < 4) return;
            draggingMarquee = true;
            latestRect = {
                x: Math.min(origin.x, cur.x),
                y: Math.min(origin.y, cur.y),
                w: Math.abs(cur.x - origin.x),
                h: Math.abs(cur.y - origin.y),
            };
            if (!raf) {
                raf = requestAnimationFrame(() => {
                    raf = 0;
                    if (!latestRect) return;
                    setMarquee(latestRect);
                    const hit = findIntersectingElementIds(elements, latestRect);
                    const merged = additive ? [...new Set([...baseIds, ...hit])] : hit;
                    onSelectIds?.(merged);
                });
            }
        };

        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            if (raf) cancelAnimationFrame(raf);
            setMarquee(null);
        };

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    /* -----------------------------------------------------------------------
     * 2. ELEMENT DRAG (Single OR Multi-selection Group Drag at 60fps!)
     * --------------------------------------------------------------------- */
    const startElementDrag = (event, el) => {
        if (readOnly || event.button !== 0 || activeTool !== 'select') return;
        event.stopPropagation();

        // If already inline-editing this element, let the editor handle pointer events.
        if (editingId === el.id) return;
        editPointRef.current = { left: event.clientX, top: event.clientY };
        onStopEdit?.();

        const targetIds = el.groupId
            ? expandSelectionWithGroups(elements, [el.id])
            : [el.id];

        const wasOnlySelected = selectedIds.length === 1 && selectedIds[0] === el.id;
        const alreadyInSelection = selectedSet.has(el.id);

        let dragIds;
        if (event.shiftKey) {
            if (alreadyInSelection) {
                const removeSet = new Set(wasOnlySelected ? [el.id] : targetIds);
                const next = selectedIds.filter((id) => !removeSet.has(id));
                onSelectIds?.(next);
                return;
            }
            dragIds = [...new Set([...selectedIds, ...targetIds])];
            onSelectIds?.(dragIds);
        } else if (wasOnlySelected) {
            // Drilled-down inner atom (icon, text, badge, frame) -> drag ONLY this atom freely!
            dragIds = [el.id];
        } else if (alreadyInSelection && selectedIds.length > 1) {
            // Dragging inside an existing multi-selection / group moves the ENTIRE selection!
            dragIds = [...selectedIds];
        } else {
            dragIds = targetIds;
            onSelectIds?.(dragIds);
        }

        const dragSet = new Set(dragIds);
        const startClientX = event.clientX;
        const startClientY = event.clientY;
        const origBounds = getSelectionBounds(elements, dragIds);
        if (!origBounds) return;

        const siblings = (elements || []).filter((s) => !dragSet.has(s.id));
        const origPositions = new Map();
        for (const item of elements || []) {
            if (!dragSet.has(item.id)) continue;
            if (item.type === 'connector') {
                origPositions.set(item.id, { x1: item.x1, y1: item.y1, x2: item.x2, y2: item.y2, fromId: item.fromId, toId: item.toId });
            } else {
                origPositions.set(item.id, { x: item.x, y: item.y });
            }
        }

        let moved = false;
        let raf = 0;
        let lastDx = 0;
        let lastDy = 0;
        let lastGuides = { x: null, y: null, spacing: [] };

        const buildOverrides = (dx, dy) => {
            const ov = new Map();
            for (const [id, orig] of origPositions.entries()) {
                if ('x1' in orig) {
                    const patch = {};
                    if (!orig.fromId) { patch.x1 = Math.round(orig.x1 + dx); patch.y1 = Math.round(orig.y1 + dy); }
                    if (!orig.toId) { patch.x2 = Math.round(orig.x2 + dx); patch.y2 = Math.round(orig.y2 + dy); }
                    if (Object.keys(patch).length) ov.set(id, patch);
                } else {
                    ov.set(id, { x: Math.round(orig.x + dx), y: Math.round(orig.y + dy) });
                }
            }
            return ov;
        };

        const onMove = (e) => {
            const rawDx = (e.clientX - startClientX) / scale;
            const rawDy = (e.clientY - startClientY) / scale;
            if (!moved && Math.hypot(e.clientX - startClientX, e.clientY - startClientY) < 4) return;
            moved = true;

            const candidateBox = {
                x: origBounds.x + rawDx,
                y: origBounds.y + rawDy,
                w: origBounds.w,
                h: origBounds.h,
            };
            const snapped = e.altKey
                ? { x: Math.round(candidateBox.x), y: Math.round(candidateBox.y), guideX: null, guideY: null, spacingGuides: [] }
                : computeSmartSnap(candidateBox, siblings, width, height);

            lastDx = snapped.x - origBounds.x;
            lastDy = snapped.y - origBounds.y;
            lastGuides = { x: snapped.guideX, y: snapped.guideY, spacing: snapped.spacingGuides || [] };

            if (!raf) {
                raf = requestAnimationFrame(() => {
                    raf = 0;
                    setLiveOverrides(buildOverrides(lastDx, lastDy));
                    setGuides(lastGuides);
                });
            }
        };

        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            if (raf) cancelAnimationFrame(raf);
            setLiveOverrides(null);
            setGuides({ x: null, y: null, spacing: [] });

            if (moved) {
                const finalOv = buildOverrides(lastDx, lastDy);
                const next = (elements || []).map((item) => (finalOv.has(item.id) ? { ...item, ...finalOv.get(item.id) } : item));
                commitElements(next, { commit: true, recordHistory: true });
                return;
            }

            // Click without drag inside an already-selected group/multi-selection:
            // Napkin / Canva drill-down -> outer diagram group -> card subgroup -> exact inner atom (icon/text/badge/frame)!
            if (!event.shiftKey && alreadyInSelection && selectedIds.length > 1) {
                if (el.subGroupId) {
                    const subPeers = (elements || []).filter((item) => item.subGroupId === el.subGroupId).map((item) => item.id);
                    const sameAsSub = subPeers.length === selectedIds.length && subPeers.every((id) => selectedSet.has(id));
                    if (sameAsSub) {
                        // Already selected this exact card subgroup -> drill straight down to the clicked inner atom!
                        onSelectIds?.([el.id]);
                        return;
                    }
                    if (subPeers.length > 1) {
                        // Outer diagram group selected -> step down to this card subgroup first!
                        onSelectIds?.(subPeers);
                        return;
                    }
                }
                const clickedGroup = el.groupId ? expandSelectionWithGroups(elements, [el.id]) : [el.id];
                const sameAsGroup = clickedGroup.length === selectedIds.length && clickedGroup.every((id) => selectedSet.has(id));
                if (!sameAsGroup && clickedGroup.length < selectedIds.length) {
                    onSelectIds?.(clickedGroup);
                    return;
                }
                // Already selected this exact group -> drill straight down into the clicked inner atom!
                onSelectIds?.([el.id]);
                return;
            }

            if (el.type === 'text' && (isRichHtmlEmpty(el.html) || wasOnlySelected)) {
                onStartEdit?.(el.id);
            } else if (el.type === 'image' && !el.src) {
                uploadTargetIdRef.current = el.id;
                fileInputRef.current?.click();
            }
        };

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    /* -----------------------------------------------------------------------
     * 3. SINGLE OR GROUP 8-HANDLE RESIZE AT 60fps
     * --------------------------------------------------------------------- */
    const startSelectionResize = (event, handleKey, targetIds) => {
        if (readOnly || event.button !== 0) return;
        event.stopPropagation();
        event.preventDefault();

        const origBounds = getSelectionBounds(elements, targetIds);
        if (!origBounds) return;
        const singleEl = targetIds.length === 1 ? elements.find((e) => e.id === targetIds[0]) : null;
        const isLine = singleEl?.type === 'shape' && (singleEl.shape === 'line' || singleEl.shape === 'arrow');
        const isSmallAtom = singleEl?.type === 'icon' || singleEl?.type === 'freehand' || (singleEl?.type === 'shape' && singleEl.shape === 'pill');
        const minW = isLine ? 40 : isSmallAtom ? 18 : (targetIds.length > 1 ? 64 : 36);
        const minH = isLine ? 16 : isSmallAtom ? 18 : (targetIds.length > 1 ? 48 : 24);

        const startX = event.clientX;
        const startY = event.clientY;
        let raf = 0;
        let latestNextElements = null;

        const computeNext = (e) => {
            const dx = (e.clientX - startX) / scale;
            const dy = (e.clientY - startY) / scale;
            let { x, y, w, h } = origBounds;

            if (handleKey.includes('e')) w = Math.max(minW, origBounds.w + dx);
            if (handleKey.includes('w')) {
                const nw = Math.max(minW, origBounds.w - dx);
                x = origBounds.x + (origBounds.w - nw);
                w = nw;
            }
            if (handleKey.includes('s')) h = Math.max(minH, origBounds.h + dy);
            if (handleKey.includes('n')) {
                const nh = Math.max(minH, origBounds.h - dy);
                y = origBounds.y + (origBounds.h - nh);
                h = nh;
            }
            if (e.shiftKey && handleKey.length === 2 && origBounds.h > 0) {
                const ratio = origBounds.w / origBounds.h;
                h = Math.max(minH, w / ratio);
            }

            const nextBounds = {
                x: Math.round(x),
                y: Math.round(y),
                w: Math.round(w),
                h: Math.round(h),
            };

            if (singleEl && singleEl.type !== 'connector') {
                return elements.map((item) => (item.id === singleEl.id ? { ...item, ...nextBounds } : item));
            }
            return scaleElementsInBounds(elements, targetIds, origBounds, nextBounds, {
                scaleFonts: handleKey.length === 2,
            });
        };

        const onMove = (e) => {
            latestNextElements = computeNext(e);
            if (!raf) {
                raf = requestAnimationFrame(() => {
                    raf = 0;
                    if (!latestNextElements) return;
                    const ov = new Map();
                    for (const item of latestNextElements) {
                        if (targetIds.includes(item.id)) ov.set(item.id, item);
                    }
                    setLiveOverrides(ov);
                });
            }
        };

        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            if (raf) cancelAnimationFrame(raf);
            setLiveOverrides(null);
            if (latestNextElements) {
                commitElements(latestNextElements, { commit: true, recordHistory: true });
            }
        };

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    /* -----------------------------------------------------------------------
     * 4. NAPKIN-STYLE DRAG-TO-CONNECT FROM MIDPOINT PORT DOT
     * --------------------------------------------------------------------- */
    const startConnectFromPort = (event, fromEl, portKey) => {
        if (readOnly || event.button !== 0) return;
        event.stopPropagation();
        event.preventDefault();

        const ports = getNodePorts(fromEl);
        const startPt = ports[portKey] || ports.right;
        let latest = {
            fromId: fromEl.id,
            fromPort: portKey,
            x1: startPt.x,
            y1: startPt.y,
            x2: startPt.x,
            y2: startPt.y,
            snapTarget: null,
        };
        setConnectDrag(latest);

        const onMove = (e) => {
            const pt = clientToStage(e.clientX, e.clientY);
            const snap = findNearestSnapPort(pt, fromEl.id);
            latest = {
                ...latest,
                x2: snap ? snap.x : pt.x,
                y2: snap ? snap.y : pt.y,
                snapTarget: snap,
            };
            setConnectDrag({ ...latest });
        };

        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            setConnectDrag(null);

            const dist = Math.hypot(latest.x2 - latest.x1, latest.y2 - latest.y1);
            if (!latest.snapTarget && dist < 24) return;

            const maxZ = (elements || []).reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
            const stageLum = hexLuminance(stageBg);
            const fromStrokeLum = hexLuminance(fromEl.stroke);
            const lowContrastStroke = stageLum !== null && fromStrokeLum !== null && Math.abs(stageLum - fromStrokeLum) < 0.22;
            const defaultConnStroke = (!fromEl.stroke || fromEl.stroke === 'none' || lowContrastStroke)
                ? (stageLum !== null && stageLum < 0.35 ? '#d4d4d8' : theme.muted)
                : fromEl.stroke;
            const conn = createConnectorElement({
                fromId: fromEl.id,
                fromPort: portKey,
                toId: latest.snapTarget?.id || null,
                toPort: latest.snapTarget?.port || 'auto',
                x1: Math.round(latest.x1),
                y1: Math.round(latest.y1),
                x2: Math.round(latest.x2),
                y2: Math.round(latest.y2),
                stroke: defaultConnStroke,
                sketch: Boolean(fromEl.sketch),
                zIndex: maxZ + 1,
            });
            commitElements([...(elements || []), conn], { commit: true, recordHistory: true });
            onSelectIds?.([conn.id]);
        };

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    /* -----------------------------------------------------------------------
     * 5. RE-ANCHOR CONNECTOR ENDPOINT HANDLE
     * --------------------------------------------------------------------- */
    const startConnectorEndpointDrag = (event, conn, whichEnd) => {
        if (readOnly || event.button !== 0) return;
        event.stopPropagation();
        event.preventDefault();

        const isStart = whichEnd === 'start';
        const otherId = isStart ? conn.toId : conn.fromId;
        let patch = null;

        const onMove = (e) => {
            const pt = clientToStage(e.clientX, e.clientY);
            const snap = findNearestSnapPort(pt, otherId);
            if (isStart) {
                patch = {
                    fromId: snap?.id || null,
                    fromPort: snap?.port || 'auto',
                    x1: Math.round(snap ? snap.x : pt.x),
                    y1: Math.round(snap ? snap.y : pt.y),
                };
            } else {
                patch = {
                    toId: snap?.id || null,
                    toPort: snap?.port || 'auto',
                    x2: Math.round(snap ? snap.x : pt.x),
                    y2: Math.round(snap ? snap.y : pt.y),
                };
            }
            const ov = new Map([[conn.id, patch]]);
            setLiveOverrides(ov);
            setConnectDrag({
                fromId: isStart ? otherId : conn.fromId,
                snapTarget: snap,
                reanchorOnly: true,
            });
        };

        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            setLiveOverrides(null);
            setConnectDrag(null);
            if (patch) {
                const next = (elements || []).map((item) => (item.id === conn.id ? { ...item, ...patch } : item));
                commitElements(next, { commit: true, recordHistory: true });
            }
        };

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    const invScale = scale > 0.01 ? 1 / scale : 1;
    const handleSize = Math.max(8, Math.min(26, 9 * invScale));
    const outlineWidth = Math.max(1.25, Math.min(4.5, 1.75 * invScale));
    const portDotSize = Math.max(8, Math.min(22, 9 * invScale));
    const portOffset = Math.max(14, Math.min(34, 16 * invScale));

    const selectionBounds = useMemo(
        () => (!readOnly && selectedIds.length > 0 ? getSelectionBounds(effectiveElements, selectedIds) : null),
        [readOnly, effectiveElements, selectedIds],
    );

    const singleSelected = !readOnly && selectedIds.length === 1
        ? effectiveElements.find((e) => e.id === selectedIds[0]) || null
        : null;

    const showGroupBox = !readOnly && selectedIds.length >= 2 && selectionBounds;
    const showSingleBox = !readOnly && singleSelected && singleSelected.type !== 'connector';
    const showConnectPorts = Boolean(
        showSingleBox
        && activeTool === 'select'
        && editingId !== singleSelected.id
        && singleSelected.type !== 'freehand'
        && singleSelected.type !== 'icon'
        && !(singleSelected.type === 'shape' && (singleSelected.shape === 'line' || singleSelected.shape === 'arrow' || singleSelected.shape === 'pill')),
    );

    const cursorClass = readOnly
        ? 'cursor-default'
        : activeTool === 'pen' || activeTool === 'highlighter'
            ? 'cursor-crosshair'
            : 'cursor-default';

    return (
        <div
            ref={containerRef}
            className={cn(
                'relative w-full select-none',
                fitContent && isInteracting ? 'z-20 overflow-visible' : 'overflow-hidden',
                cursorClass,
                className,
            )}
            style={{
                aspectRatio: `${frame.viewW} / ${frame.viewH}`,
                backgroundColor: stageBg,
            }}
            onPointerDown={handleStagePointerDown}
            data-testid={testId || (readOnly ? 'slide-canvas-readonly' : 'slide-canvas')}
            data-fit-frame={fitContent ? `${frame.viewX},${frame.viewY},${frame.viewW},${frame.viewH}` : undefined}
        >
            {/* Optional alignment grid or Napkin calm dot-grid covering the full visible frame */}
            {!readOnly && (dotGrid || showGrid) && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 overflow-hidden rounded-[inherit]"
                >
                    {dotGrid && (
                        <div
                            className="absolute inset-0"
                            style={{
                                backgroundImage: `radial-gradient(${theme.border} 1.25px, transparent 1.25px)`,
                                backgroundSize: `${Math.max(12, Math.round(24 * scale))}px ${Math.max(12, Math.round(24 * scale))}px`,
                            }}
                        />
                    )}
                    {showGrid && (
                        <div
                            className="absolute inset-0"
                            style={{
                                backgroundImage: `linear-gradient(to right, ${theme.border}55 1px, transparent 1px), linear-gradient(to bottom, ${theme.border}55 1px, transparent 1px)`,
                                backgroundSize: `${Math.max(24, Math.round(64 * scale))}px ${Math.max(24, Math.round(64 * scale))}px`,
                            }}
                        />
                    )}
                </div>
            )}

            <div
                ref={stageRef}
                style={{
                    width,
                    height,
                    transform: fitContent && (frame.viewX !== 0 || frame.viewY !== 0)
                        ? `translate(${-frame.viewX * scale}px, ${-frame.viewY * scale}px) scale(${scale})`
                        : `scale(${scale})`,
                    transformOrigin: 'top left',
                    backgroundColor: fitContent ? 'transparent' : stageBg,
                    position: 'relative',
                }}
            >

                {/* DYNAMIC BOUND CONNECTORS SVG LAYER */}
                {connectors.length > 0 && (
                    <svg
                        width={width}
                        height={height}
                        viewBox={`0 0 ${width} ${height}`}
                        className="pointer-events-none absolute inset-0 overflow-visible"
                        style={{ zIndex: 5 }}
                    >
                        {connectors.map((conn) => {
                            const built = buildConnectorPaths(conn, elementsById);
                            const isSelected = !readOnly && selectedSet.has(conn.id);
                            const strokeColor = conn.stroke || theme.muted;
                            const sw = conn.strokeWidth || 2.2;
                            return (
                                <g key={conn.id} data-slide-element-id={conn.id} data-slide-element-type="connector">
                                    {/* Wide invisible hit target for easy clicking */}
                                    {!readOnly && (
                                        <path
                                            d={built.path}
                                            fill="none"
                                            stroke="transparent"
                                            strokeWidth={Math.max(18, sw * 6)}
                                            style={{ pointerEvents: activeTool === 'select' ? 'stroke' : 'none', cursor: 'pointer' }}
                                            onPointerDown={(e) => {
                                                if (e.button !== 0) return;
                                                e.stopPropagation();
                                                onStopEdit?.();
                                                if (e.shiftKey) {
                                                    const next = selectedSet.has(conn.id)
                                                        ? selectedIds.filter((id) => id !== conn.id)
                                                        : [...selectedIds, conn.id];
                                                    onSelectIds?.(next);
                                                } else {
                                                    const grp = conn.groupId ? expandSelectionWithGroups(elements, [conn.id]) : [conn.id];
                                                    onSelectIds?.(grp);
                                                }
                                            }}
                                        />
                                    )}
                                    {isSelected && (
                                        <path
                                            d={built.path}
                                            fill="none"
                                            stroke="var(--ds-blue-dot)"
                                            strokeOpacity={0.28}
                                            strokeWidth={sw + 7}
                                            strokeLinecap="round"
                                        />
                                    )}
                                    <path
                                        d={built.path}
                                        fill="none"
                                        stroke={isSelected ? 'var(--ds-blue-dot)' : strokeColor}
                                        strokeWidth={sw}
                                        strokeDasharray={conn.dashed ? '7 6' : undefined}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                    {built.arrowEndPath && (
                                        <path
                                            d={built.arrowEndPath}
                                            fill="none"
                                            stroke={isSelected ? 'var(--ds-blue-dot)' : strokeColor}
                                            strokeWidth={sw}
                                            strokeLinecap="round"
                                            strokeLinejoin="round"
                                        />
                                    )}
                                    {built.arrowStartPath && (
                                        <path
                                            d={built.arrowStartPath}
                                            fill="none"
                                            stroke={isSelected ? 'var(--ds-blue-dot)' : strokeColor}
                                            strokeWidth={sw}
                                            strokeLinecap="round"
                                            strokeLinejoin="round"
                                        />
                                    )}
                                    {conn.label && (
                                        <g transform={`translate(${built.labelPoint.x}, ${built.labelPoint.y})`}>
                                            <rect
                                                x={-Math.max(30, conn.label.length * 4.5 + 10)}
                                                y={-13}
                                                width={Math.max(60, conn.label.length * 9 + 20)}
                                                height={24}
                                                rx={8}
                                                fill={stageBg}
                                                stroke={theme.border}
                                                strokeWidth={1}
                                            />
                                            <text
                                                textAnchor="middle"
                                                dominantBaseline="central"
                                                fill={theme.text}
                                                fontSize={13}
                                                fontFamily={theme.bodyFont}
                                                fontWeight={500}
                                            >
                                                {conn.label}
                                            </text>
                                        </g>
                                    )}

                                    {/* Draggable re-anchor endpoints when this connector is selected */}
                                    {isSelected && selectedIds.length === 1 && (
                                        <>
                                            <circle
                                                cx={built.x1}
                                                cy={built.y1}
                                                r={Math.max(6, handleSize * 0.55)}
                                                fill="var(--ds-surface-2)"
                                                stroke="var(--ds-blue-dot)"
                                                strokeWidth={outlineWidth}
                                                style={{ pointerEvents: 'all', cursor: 'grab' }}
                                                onPointerDown={(e) => startConnectorEndpointDrag(e, conn, 'start')}
                                            />
                                            <circle
                                                cx={built.x2}
                                                cy={built.y2}
                                                r={Math.max(6, handleSize * 0.55)}
                                                fill="var(--ds-surface-2)"
                                                stroke="var(--ds-blue-dot)"
                                                strokeWidth={outlineWidth}
                                                style={{ pointerEvents: 'all', cursor: 'grab' }}
                                                onPointerDown={(e) => startConnectorEndpointDrag(e, conn, 'end')}
                                            />
                                        </>
                                    )}
                                </g>
                            );
                        })}
                    </svg>
                )}

                {/* NON-CONNECTOR ELEMENTS (Text, Shape, Image, Table, Freehand, Visual) */}
                {nonConnectors.map((el) => {
                    const isSelected = !readOnly && selectedSet.has(el.id);
                    const isEditing = !readOnly && editingId === el.id;
                    const isEmptyText = el.type === 'text' && isRichHtmlEmpty(el.html);
                    const isHovered = !readOnly && hoveredId === el.id && !isSelected && activeTool === 'select';

                    return (
                        <div
                            key={el.id}
                            data-slide-element-id={el.id}
                            data-slide-element-type={el.type}
                            data-group-id={el.groupId || undefined}
                            style={{
                                position: 'absolute',
                                left: el.x,
                                top: el.y,
                                width: el.w,
                                height: el.h,
                                zIndex: el.type === 'freehand' ? (el.zIndex || 20) + 10 : (el.zIndex || 1),
                                cursor: readOnly || activeTool !== 'select' ? 'inherit' : isEditing ? 'text' : 'move',
                                backgroundColor: el.type === 'text' && el.bgColor ? el.bgColor : undefined,
                                borderRadius: el.type === 'text' && el.borderRadius ? `${el.borderRadius}px` : undefined,
                                pointerEvents: activeTool !== 'select' ? 'none' : 'auto',
                            }}
                            onPointerEnter={() => !readOnly && setHoveredId(el.id)}
                            onPointerLeave={() => !readOnly && setHoveredId((prev) => (prev === el.id ? null : prev))}
                            onPointerDown={(e) => startElementDrag(e, el)}
                            onDoubleClick={(e) => {
                                if (readOnly || activeTool !== 'select') return;
                                e.stopPropagation();
                                // Canva/Napkin drill-down: double-clicking any child inside a group/multi-selection focuses JUST that atom!
                                if (selectedIds.length > 1) {
                                    onSelectIds?.([el.id]);
                                }
                                if (el.type === 'text' || (el.type === 'shape' && el.shape !== 'line' && el.shape !== 'arrow')) {
                                    onStartEdit?.(el.id);
                                } else if (el.type === 'image') {
                                    uploadTargetIdRef.current = el.id;
                                    fileInputRef.current?.click();
                                } else if (el.type === 'visual') {
                                    onEditVisual?.(el);
                                }
                            }}
                            onDragOver={(e) => {
                                if (!readOnly && el.type === 'image') e.preventDefault();
                            }}
                            onDrop={(e) => {
                                if (readOnly || el.type !== 'image') return;
                                e.preventDefault();
                                e.stopPropagation();
                                const file = e.dataTransfer?.files?.[0];
                                if (file && file.type.startsWith('image/')) {
                                    handleFileChosen(file, el.id);
                                }
                            }}
                        >
                            {/* 1. TEXT ELEMENT */}
                            {el.type === 'text' && (
                                isEditing ? (
                                    <CanvasTextBoxEditor
                                        startPointRef={editPointRef}
                                        element={el}
                                        theme={theme}
                                        onUpdateHtml={(html) => patchSingleElement(el.id, { html }, true)}
                                        onBlurExit={() => onStopEdit?.()}
                                        onActiveEditorChange={onActiveEditorChange}
                                        assist={assist}
                                        onComment={onComment}
                                        comments={comments}
                                        onOpenComment={onOpenComment}
                                        onGenerateVisual={onGenerateVisual}
                                    />
                                ) : (
                                    <div
                                        className="slide-text-view flex h-full w-full flex-col overflow-hidden"
                                        style={{
                                            justifyContent: justifyForValign(el.valign),
                                            textAlign: el.align || 'left',
                                            color: resolveTextColor(el, theme),
                                            fontFamily: resolveFontFamily(el, theme),
                                            fontSize: `${el.fontSize || 24}px`,
                                            fontWeight: el.fontWeight || '400',
                                            lineHeight: el.fontSize >= 48 ? 1.12 : el.fontSize >= 32 ? 1.2 : 1.42,
                                            letterSpacing: el.fontSize >= 44 ? '-0.02em' : 'normal',
                                            padding: `${el.padding ?? 8}px`,
                                        }}
                                    >
                                        {isEmptyText ? (
                                            (!readOnly || showEmptyPlaceholders) ? (
                                                <span style={{ opacity: 0.48 }}>{el.placeholder || ''}</span>
                                            ) : null
                                        ) : (
                                            <div
                                                className="slide-tiptap w-full"
                                                dangerouslySetInnerHTML={{ __html: sanitizeSlideHtml(el.html) }}
                                            />
                                        )}
                                    </div>
                                )
                            )}

                            {/* 2. IMAGE ELEMENT */}
                            {el.type === 'image' && (el.src || !readOnly || showEmptyPlaceholders) && (
                                <div
                                    className="relative h-full w-full overflow-hidden"
                                    style={{
                                        borderRadius: `${el.borderRadius ?? 12}px`,
                                        backgroundColor: el.src ? 'transparent' : theme.surface,
                                        border: el.src ? 'none' : `1.5px solid ${theme.border}`,
                                    }}
                                >
                                    {el.src ? (
                                        <img
                                            src={el.src}
                                            alt={el.alt || ''}
                                            draggable={false}
                                            className="h-full w-full"
                                            style={{ objectFit: el.fit === 'contain' ? 'contain' : 'cover' }}
                                        />
                                    ) : (
                                        <div className="flex h-full w-full flex-col items-center justify-center gap-3 p-6 text-center" style={{ color: theme.muted }}>
                                            {uploadingId === el.id ? (
                                                <Loader2 className="size-10 animate-spin" />
                                            ) : !readOnly ? (
                                                <>
                                                    <ImagePlus className="size-11 opacity-60" />
                                                    <span style={{ fontSize: '20px', fontWeight: 500 }}>
                                                        {__('Click or drop an image here')}
                                                    </span>
                                                </>
                                            ) : null}
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* 3. SHAPE ELEMENT (Clean OR Hand-drawn Sketch + Icon + Badge + Title/Subtitle) */}
                            {el.type === 'shape' && (
                                <ShapeVisual
                                    element={el}
                                    theme={theme}
                                    editing={isEditing}
                                    onChangeFields={(fields) => patchSingleElement(el.id, fields, true)}
                                    onExitEdit={() => onStopEdit?.()}
                                />
                            )}

                            {/* 3b. ATOMIC VECTOR ICON ELEMENT (independently draggable, resizable, swappable like Napkin!) */}
                            {el.type === 'icon' && (() => {
                                const entry = VISUAL_ICONS[el.icon] || VISUAL_ICONS.sparkles;
                                return (
                                    <div className="flex h-full w-full items-center justify-center" style={{ opacity: el.opacity ?? 1 }}>
                                        <svg
                                            width="100%"
                                            height="100%"
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke={el.color || theme.text}
                                            strokeWidth={el.strokeWidth || 1.9}
                                            strokeLinecap="round"
                                            strokeLinejoin="round"
                                            className="block h-full w-full"
                                        >
                                            {entry.paths.map((d, i) => <path key={i} d={d} />)}
                                        </svg>
                                    </div>
                                );
                            })()}

                            {/* 4. FREEHAND INK / HIGHLIGHTER ELEMENT */}
                            {el.type === 'freehand' && (
                                <svg
                                    width={el.w}
                                    height={el.h}
                                    viewBox={`0 0 ${el.w} ${el.h}`}
                                    className="block h-full w-full overflow-visible"
                                    style={{ mixBlendMode: el.highlighter ? (adaptDarkUi ? 'screen' : 'multiply') : 'normal' }}
                                >
                                    <path
                                        d={buildSmoothFreehandPath(el.points, el.w, el.h)}
                                        fill="none"
                                        stroke={el.stroke || '#1f2328'}
                                        strokeWidth={el.strokeWidth || 3.5}
                                        strokeOpacity={el.opacity ?? (el.highlighter ? 0.36 : 1)}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                </svg>
                            )}

                            {/* 5. TABLE ELEMENT */}
                            {el.type === 'table' && (
                                <TableVisual
                                    element={el}
                                    theme={theme}
                                    readOnly={readOnly}
                                    selected={isSelected && selectedIds.length === 1}
                                    onUpdateCell={(rIdx, cIdx, val) => {
                                        const nextRows = el.rows.map((r, ri) => (
                                            ri === rIdx ? r.map((c, ci) => (ci === cIdx ? val : c)) : r
                                        ));
                                        patchSingleElement(el.id, { rows: nextRows }, true);
                                    }}
                                />
                            )}

                            {/* 6. LEGACY SMART VISUAL ELEMENT (backwards compatibility) */}
                            {el.type === 'visual' && el.spec && (
                                <div className="pointer-events-none flex h-full w-full items-center justify-center overflow-hidden rounded-xl">
                                    <VisualRenderer spec={el.spec} darkUi={adaptDarkUi} transparentBg={adaptDarkUi} />
                                </div>
                            )}

                            {/* SUBTLE HOVER OUTLINE OR MEMBER OUTLINE IN MULTI-SELECTION */}
                            {isHovered && (
                                <div
                                    aria-hidden="true"
                                    className="pointer-events-none absolute inset-0"
                                    style={{
                                        border: `${Math.max(1, outlineWidth * 0.7)}px solid color-mix(in srgb, var(--ds-blue-dot) 45%, transparent)`,
                                        borderRadius: '3px',
                                    }}
                                />
                            )}
                            {isSelected && selectedIds.length >= 2 && (
                                <div
                                    aria-hidden="true"
                                    className="pointer-events-none absolute inset-0"
                                    style={{
                                        border: `${Math.max(1, outlineWidth * 0.65)}px dashed color-mix(in srgb, var(--ds-blue-dot) 55%, transparent)`,
                                        borderRadius: '3px',
                                    }}
                                />
                            )}
                        </div>
                    );
                })}

                {/* SINGLE ELEMENT SELECTION BOX + 8 HANDLES + 4 NAPKIN CONNECTOR PORTS */}
                {showSingleBox && (
                    <div
                        data-testid="canvas-selection-box"
                        style={{
                            position: 'absolute',
                            left: singleSelected.x,
                            top: singleSelected.y,
                            width: singleSelected.w,
                            height: singleSelected.h,
                            zIndex: 120,
                            pointerEvents: 'none',
                        }}
                    >
                        <div
                            aria-hidden="true"
                            className="absolute inset-0"
                            style={{
                                border: `${outlineWidth}px solid var(--ds-blue-dot)`,
                                borderRadius: singleSelected.type === 'image' ? `${singleSelected.borderRadius ?? 12}px` : '2px',
                            }}
                        />
                        {HANDLES.map((h) => (
                            <div
                                key={h.key}
                                role="presentation"
                                data-resize-handle={h.key}
                                onPointerDown={(e) => startSelectionResize(e, h.key, [singleSelected.id])}
                                style={{
                                    position: 'absolute',
                                    left: `${h.x * 100}%`,
                                    top: `${h.y * 100}%`,
                                    width: handleSize,
                                    height: handleSize,
                                    transform: 'translate(-50%, -50%)',
                                    cursor: h.cursor,
                                    backgroundColor: 'var(--ds-surface-2)',
                                    border: `${outlineWidth}px solid var(--ds-blue-dot)`,
                                    borderRadius: '2px',
                                    pointerEvents: 'auto',
                                    zIndex: 130,
                                }}
                            />
                        ))}

                        {/* Napkin-style drag-to-connect midpoint port dots */}
                        {showConnectPorts && CONNECT_PORTS.map((p) => (
                            <button
                                key={p.key}
                                type="button"
                                aria-label={__('Connect')}
                                data-connect-port={p.key}
                                onPointerDown={(e) => startConnectFromPort(e, singleSelected, p.key)}
                                style={{
                                    position: 'absolute',
                                    left: `calc(${p.x * 100}% + ${p.ox * portOffset}px)`,
                                    top: `calc(${p.y * 100}% + ${p.oy * portOffset}px)`,
                                    width: portDotSize,
                                    height: portDotSize,
                                    transform: 'translate(-50%, -50%)',
                                    borderRadius: '9999px',
                                    backgroundColor: 'var(--ds-blue-dot)',
                                    border: `${Math.max(1.5, outlineWidth)}px solid var(--ds-surface-2)`,
                                    boxShadow: '0 1px 4px color-mix(in srgb, var(--ds-blue-dot) 35%, transparent)',
                                    cursor: 'crosshair',
                                    pointerEvents: 'auto',
                                    opacity: 0.78,
                                    zIndex: 132,
                                }}
                                className="transition-transform hover:scale-125 hover:opacity-100"
                            />
                        ))}
                    </div>
                )}

                {/* UNIFIED MULTI-SELECTION GROUP BOUNDING BOX + 8 PROPORTIONAL RESIZE HANDLES */}
                {showGroupBox && (
                    <div
                        data-testid="canvas-group-selection-box"
                        style={{
                            position: 'absolute',
                            left: selectionBounds.x,
                            top: selectionBounds.y,
                            width: selectionBounds.w,
                            height: selectionBounds.h,
                            zIndex: 120,
                            pointerEvents: 'none',
                        }}
                    >
                        <div
                            aria-hidden="true"
                            className="absolute inset-0"
                            style={{
                                border: `${outlineWidth}px solid var(--ds-blue-dot)`,
                                borderRadius: '3px',
                            }}
                        />
                        {HANDLES.map((h) => (
                            <div
                                key={h.key}
                                role="presentation"
                                data-group-resize-handle={h.key}
                                onPointerDown={(e) => startSelectionResize(e, h.key, selectedIds)}
                                style={{
                                    position: 'absolute',
                                    left: `${h.x * 100}%`,
                                    top: `${h.y * 100}%`,
                                    width: handleSize,
                                    height: handleSize,
                                    transform: 'translate(-50%, -50%)',
                                    cursor: h.cursor,
                                    backgroundColor: 'var(--ds-surface-2)',
                                    border: `${outlineWidth}px solid var(--ds-blue-dot)`,
                                    borderRadius: '2px',
                                    pointerEvents: 'auto',
                                    zIndex: 130,
                                }}
                            />
                        ))}
                    </div>
                )}

                {/* RUBBER-BAND MARQUEE RECTANGLE */}
                {marquee && (
                    <div
                        data-testid="canvas-marquee"
                        aria-hidden="true"
                        className="pointer-events-none absolute"
                        style={{
                            left: marquee.x,
                            top: marquee.y,
                            width: marquee.w,
                            height: marquee.h,
                            backgroundColor: 'color-mix(in srgb, var(--ds-blue-dot) 8%, transparent)',
                            border: `${Math.max(1.2, outlineWidth * 0.85)}px solid var(--ds-blue-dot)`,
                            borderRadius: '2px',
                            zIndex: 180,
                        }}
                    />
                )}

                {/* LIVE OVERLAY SVG: Connect Drag Landmarks + Live Preview Curve + Freehand Pen Stroke */}
                {(connectDrag || livePenPoints) && (
                    <svg
                        width={width}
                        height={height}
                        viewBox={`0 0 ${width} ${height}`}
                        className="pointer-events-none absolute inset-0 overflow-visible"
                        style={{ zIndex: 190 }}
                    >
                        {/* Snap landmark dots on all sibling nodes during connector drag (Napkin style!) */}
                        {connectDrag && nonConnectors.map((node) => {
                            if (node.id === connectDrag.fromId || node.type === 'freehand') return null;
                            const ports = getNodePorts(node);
                            return Object.entries(ports).map(([pk, pt]) => {
                                const snapped = connectDrag.snapTarget?.id === node.id && connectDrag.snapTarget?.port === pk;
                                return (
                                    <circle
                                        key={`${node.id}_${pk}`}
                                        cx={pt.x}
                                        cy={pt.y}
                                        r={snapped ? Math.max(7, portDotSize * 0.72) : Math.max(4.5, portDotSize * 0.42)}
                                        fill={snapped ? 'var(--ds-blue-dot)' : 'var(--ds-surface-2)'}
                                        stroke="var(--ds-blue-dot)"
                                        strokeWidth={Math.max(1.5, outlineWidth)}
                                    />
                                );
                            });
                        })}

                        {/* Live connecting curve */}
                        {connectDrag && !connectDrag.reanchorOnly && (() => {
                            const preview = buildConnectorPaths({
                                id: 'preview_conn',
                                fromId: null,
                                toId: null,
                                x1: connectDrag.x1,
                                y1: connectDrag.y1,
                                x2: connectDrag.x2,
                                y2: connectDrag.y2,
                                curve: 'curved',
                                arrowEnd: true,
                                sketch: false,
                            });
                            return (
                                <>
                                    <path d={preview.path} fill="none" stroke="var(--ds-blue-dot)" strokeWidth={2.5} strokeDasharray="6 4" strokeLinecap="round" />
                                    {preview.arrowEndPath && (
                                        <path d={preview.arrowEndPath} fill="none" stroke="var(--ds-blue-dot)" strokeWidth={2.5} strokeLinecap="round" strokeLinejoin="round" />
                                    )}
                                </>
                            );
                        })()}

                        {/* Live 60fps freehand ink stroke */}
                        {livePenPoints && livePenPoints.length > 0 && (
                            <path
                                d={buildLiveFreehandPath(livePenPoints)}
                                fill="none"
                                stroke={penSettings?.stroke || (activeTool === 'highlighter' ? '#facc15' : '#1f2328')}
                                strokeWidth={penSettings?.strokeWidth || (activeTool === 'highlighter' ? 20 : 3.5)}
                                strokeOpacity={activeTool === 'highlighter' || penSettings?.highlighter ? 0.36 : 1}
                                strokeLinecap="round"
                                strokeLinejoin="round"
                            />
                        )}
                    </svg>
                )}

                {/* LIVE ALIGNMENT SNAP GUIDES & CANVA EQUAL-SPACING PILLS */}
                {!readOnly && guides.x !== null && (
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute"
                        style={{ left: guides.x, top: frame.viewY, height: frame.viewH, width: Math.max(1.5, invScale), backgroundColor: 'var(--ds-brand)', zIndex: 200 }}
                    />
                )}
                {!readOnly && guides.y !== null && (
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute"
                        style={{ top: guides.y, left: frame.viewX, width: frame.viewW, height: Math.max(1.5, invScale), backgroundColor: 'var(--ds-brand)', zIndex: 200 }}
                    />
                )}
                {!readOnly && guides.spacing?.length > 0 && guides.spacing.map((sg, i) => (
                    <div
                        key={i}
                        aria-hidden="true"
                        className="pointer-events-none absolute flex items-center justify-center"
                        style={{
                            left: sg.start,
                            top: sg.pos - 10,
                            width: Math.max(2, sg.end - sg.start),
                            height: 20,
                            zIndex: 201,
                        }}
                    >
                        <div className="h-[1.5px] w-full bg-[var(--ds-brand)]" />
                        <span className="absolute rounded bg-[var(--ds-brand)] px-1.5 py-0.5 text-[12px] font-semibold text-white">
                            {sg.gap}
                        </span>
                    </div>
                ))}
            </div>

            {/* Hidden image file picker for direct placeholder click */}
            {!readOnly && (
                <input
                    ref={fileInputRef}
                    type="file"
                    accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
                    className="hidden"
                    onChange={(e) => {
                        const file = e.target.files?.[0];
                        e.target.value = '';
                        if (file && uploadTargetIdRef.current) {
                            handleFileChosen(file, uploadTargetIdRef.current);
                        }
                    }}
                />
            )}
        </div>
    );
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
                + (built.arrowStartPath ? `<path d="${built.arrowStartPath}" fill="none" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" />` : '');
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
            return `<div style="${boxStyle}display:flex;align-items:center;justify-content:center;">${renderVisualSvgString(el.spec)}</div>`;
        }

        if (el.type === 'table' && Array.isArray(el.rows) && el.rows.length) {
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
