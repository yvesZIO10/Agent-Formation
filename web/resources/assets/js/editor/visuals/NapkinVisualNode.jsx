import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import CodeBlock from '@tiptap/extension-code-block';
import { NodeViewContent, NodeViewWrapper, ReactNodeViewRenderer } from '@tiptap/react';
import { IconCheck as Check, IconCopy as Copy, IconDownload as Download, IconPhotoDown as ImageDown, IconStack2 as Layers, IconPalette as Palette, IconPlus as Plus, IconAspectRatio as Ratio, IconSparkles as Sparkles, IconTrash as Trash2, IconBolt as Zap } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { cn, keysOf } from '../../product/lib/ui.js';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../product/ui/dropdown-menu';
import { Tooltip } from '../../product/ui/tooltip';
import { DesignCanvas } from '../DesignCanvas.jsx';
import { renderSlidePrintHtml } from '../slide-print.js';
import { CanvasSelectionToolbar } from '../CanvasSelectionToolbar.jsx';
import {
    alignElements,
    cloneElementsForPaste,
    distributeElements,
    getCanvasClipboard,
    setCanvasClipboard,
    ungroupElements,
} from '../scene-geometry.js';
import { makeId, normalizeSceneElement } from '../slide-deck.js';
import { exportVisualAsPng, exportVisualAsSvg } from './VisualRenderer.jsx';
import { canvasDimensions, compileVisualToDesignElements } from './visual-layouts.js';
import { parseVisualJson, serializeVisualJson } from './visual-spec.js';
import { VISUAL_PALETTES, VISUAL_STYLES, getVisualPalette, getVisualStyle } from './visual-styles.js';
import {
    BRAND_KIT_PALETTE_ID,
    applyBrandKitToElements,
    isDarkBrandKitSnapshot,
    resolveVisualStyleWithBrandKit,
} from './visual-brand-kit.js';
import { ensureBrandFontsLoaded } from './brand-fonts.js';
import { host } from '../host.js';
import { isDarkVisualStyle } from './visual-dark-adapt.js';
import { useAppDarkMode } from './use-app-dark-mode.js';

/** Context bridging the infinite Napkin notebook (`VisualStudioView`) and each inline `NapkinVisualNode`. */
export const NapkinPageContext = createContext(null);

function NapkinVisualCanvasInner({ node, editor, getPos, deleteNode }) {
    const pageCtx = useContext(NapkinPageContext);
    const frameIdRef = useRef(makeId('nvis'));
    const frameId = frameIdRef.current;

    const [selectedIds, setSelectedIds] = useState([]);
    const [editingId, setEditingId] = useState(null);
    const [activeEditor, setActiveEditor] = useState(null);
    const [dirtyLayout, setDirtyLayout] = useState(false);

    const rawContent = node.textContent || '{}';
    const spec = useMemo(() => parseVisualJson(rawContent), [rawContent]);
    const dims = useMemo(() => canvasDimensions(spec.aspectRatio || '16:9'), [spec.aspectRatio]);
    const studioFitPadding = useMemo(() => ({ minW: dims.width }), [dims.width]);
    const styleObj = useMemo(
        () => resolveVisualStyleWithBrandKit(getVisualStyle(spec.style), spec),
        [spec],
    );
    const appDark = useAppDarkMode();
    const { brandTheme, configure } = host.useBrandKit();
    const explicitDarkStyle = isDarkVisualStyle(styleObj.id)
        || (spec.palette === BRAND_KIT_PALETTE_ID && isDarkBrandKitSnapshot(spec.brandKit));
    const adaptDark = appDark && !explicitDarkStyle;

    useEffect(() => {
        if (spec.brandKit) ensureBrandFontsLoaded(spec.brandKit);
    }, [spec.brandKit]);

    const liveElements = useMemo(() => {
        if (Array.isArray(spec.elements) && spec.elements.length > 0) {
            return spec.elements.map((el, i) => normalizeSceneElement(el, i));
        }
        if (spec.blank || spec.archetype === 'blank') {
            return [];
        }
        return compileVisualToDesignElements(spec, { x: 0, y: 0, w: dims.width, h: dims.height }).elements;
    }, [spec, dims.width, dims.height]);

    const isFocused = pageCtx?.activeFrameId === frameId;
    const activeTool = isFocused ? (pageCtx?.activeTool || 'select') : 'select';
    const penSettings = pageCtx?.penSettings || { stroke: '#1f2328', strokeWidth: 3.5, highlighter: false };

    const selectedElements = useMemo(() => {
        if (!selectedIds.length) return [];
        const set = new Set(selectedIds);
        return liveElements.filter((el) => set.has(el.id));
    }, [liveElements, selectedIds]);
    const selectedElement = selectedElements.length === 1 ? selectedElements[0] : null;

    const liveElementsRef = useRef(liveElements);
    liveElementsRef.current = liveElements;
    const specRef = useRef(spec);
    specRef.current = spec;
    const selectedIdsRef = useRef(selectedIds);
    selectedIdsRef.current = selectedIds;
    const dimsRef = useRef(dims);
    dimsRef.current = dims;
    const styleObjRef = useRef(styleObj);
    styleObjRef.current = styleObj;

    const writeSpec = useCallback((nextSpec) => {
        if (!editor || editor.isDestroyed || typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const json = serializeVisualJson(nextSpec);
        const tr = editor.state.tr.replaceWith(
            pos + 1,
            pos + node.nodeSize - 1,
            editor.state.schema.text(json),
        );
        editor.view.dispatch(tr);
    }, [editor, getPos, node.nodeSize]);

    const commitElements = useCallback((nextElements) => {
        setDirtyLayout(true);
        writeSpec({
            ...specRef.current,
            elements: nextElements,
        });
    }, [writeSpec]);

    const handlePatchElement = useCallback((id, patch) => {
        const next = liveElementsRef.current.map((el) => (el.id === id ? { ...el, ...patch } : el));
        commitElements(next);
    }, [commitElements]);

    const handlePatchMany = useCallback((mapper) => {
        const ids = selectedIdsRef.current;
        if (!ids.length) return;
        const set = new Set(ids);
        const next = liveElementsRef.current.map((el) => {
            if (!set.has(el.id)) return el;
            const p = mapper(el);
            return p ? { ...el, ...p } : el;
        });
        commitElements(next);
    }, [commitElements]);

    const applyArchetypeOrSpec = useCallback((nextSpecRaw, { recompile = true } = {}) => {
        const nextSpec = { ...specRef.current, ...nextSpecRaw };
        const nextDims = canvasDimensions(nextSpec.aspectRatio || '16:9');
        if (recompile) {
            delete nextSpec.elements;
            delete nextSpec.blank;
            const compiled = compileVisualToDesignElements(nextSpec, { x: 0, y: 0, w: nextDims.width, h: nextDims.height });
            setDirtyLayout(false);
            setSelectedIds([]);
            setEditingId(null);
            writeSpec({ ...nextSpec, elements: compiled.elements });
            return;
        }
        writeSpec(nextSpec);
    }, [writeSpec]);

    const applyStyleOrPalette = useCallback(({ style = null, palette = null, aspectRatio = null, brandKit = null }) => {
        const cur = specRef.current;
        const nextStyleId = style || cur.style;
        const nextPaletteId = palette || cur.palette;
        const nextRatio = aspectRatio || cur.aspectRatio || '16:9';
        const useBrandKit = nextPaletteId === BRAND_KIT_PALETTE_ID;
        const nextBrandKit = useBrandKit ? (brandKit || cur.brandKit || brandTheme) : null;

        if (useBrandKit && !nextBrandKit) return;
        if (nextBrandKit) ensureBrandFontsLoaded(nextBrandKit);

        const nextSpecBase = {
            ...cur,
            style: nextStyleId,
            palette: nextPaletteId,
            aspectRatio: nextRatio,
            ...(useBrandKit ? { brandKit: nextBrandKit } : {}),
        };
        if (!useBrandKit) delete nextSpecBase.brandKit;

        const stObj = resolveVisualStyleWithBrandKit(getVisualStyle(nextStyleId), nextSpecBase);
        const palObj = useBrandKit
            ? { id: BRAND_KIT_PALETTE_ID, name: nextBrandKit.name, colors: nextBrandKit.colors }
            : getVisualPalette(nextPaletteId);

        if (!dirtyLayout && !cur.blank && cur.archetype !== 'blank') {
            applyArchetypeOrSpec(nextSpecBase, { recompile: true });
            if (palette === BRAND_KIT_PALETTE_ID) toast.success(__('Brand Kit applied'));
            return;
        }

        if (useBrandKit) {
            const restyled = applyBrandKitToElements(liveElementsRef.current, nextBrandKit, stObj);
            writeSpec({ ...nextSpecBase, elements: restyled });
            if (palette === BRAND_KIT_PALETTE_ID) toast.success(__('Brand Kit applied'));
            return;
        }

        const isSketch = (stObj.roughness || 0) > 0;
        const isHand = stObj.id === 'hand-drawn';
        let shapeIdx = 0;
        const restyled = liveElementsRef.current.map((el) => {
            if (el.type === 'shape' && el.shape !== 'line' && el.shape !== 'arrow' && el.shape !== 'pill') {
                const accent = palObj.colors[shapeIdx % palObj.colors.length];
                shapeIdx += 1;
                return {
                    ...el,
                    sketch: isSketch,
                    fill: isHand ? stObj.cardBg : (stObj.id === 'dark' || stObj.id === 'blueprint' ? stObj.cardBg : `${accent}${stObj.tintAlpha}`),
                    stroke: isHand ? stObj.ink : accent,
                    customFontFamily: null,
                };
            }
            if (el.type === 'icon') {
                return { ...el, color: isHand ? stObj.ink : palObj.colors[0] };
            }
            if (el.type === 'connector') {
                return { ...el, sketch: isSketch, stroke: isHand ? stObj.muted : stObj.ink };
            }
            if (el.type === 'text') {
                return { ...el, color: stObj.text, fontFamily: isHand ? 'hand' : 'body', customFontFamily: null };
            }
            return el;
        });
        writeSpec({ ...nextSpecBase, elements: restyled });
    }, [dirtyLayout, applyArchetypeOrSpec, writeSpec, brandTheme]);

    const addElement = useCallback((el, { editImmediately = false } = {}) => {
        const cur = liveElementsRef.current;
        const maxZ = cur.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const placed = { ...el, zIndex: maxZ + 1 };
        commitElements([...cur, placed]);
        pageCtx?.setActiveTool?.('select');
        setSelectedIds([placed.id]);
        setEditingId(editImmediately ? placed.id : null);
    }, [commitElements, pageCtx]);

    const addElements = useCallback((els, { editId = null } = {}) => {
        if (!Array.isArray(els) || !els.length) return;
        const cur = liveElementsRef.current;
        let z = cur.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const placed = els.map((el) => {
            z += 1;
            return { ...el, zIndex: z };
        });
        commitElements([...cur, ...placed]);
        pageCtx?.setActiveTool?.('select');
        setSelectedIds(placed.map((e) => e.id));
        setEditingId(editId || null);
    }, [commitElements, pageCtx]);

    const deleteSelected = useCallback(() => {
        const ids = selectedIdsRef.current;
        if (!ids.length) return;
        const delSet = new Set(ids);
        const next = liveElementsRef.current.filter((el) => {
            if (delSet.has(el.id)) return false;
            if (el.type === 'connector' && (delSet.has(el.fromId) || delSet.has(el.toId))) return false;
            return true;
        });
        commitElements(next);
        setSelectedIds([]);
        setEditingId(null);
    }, [commitElements]);

    const duplicateSelected = useCallback(() => {
        const ids = selectedIdsRef.current;
        if (!ids.length) return;
        const set = new Set(ids);
        const chosen = liveElementsRef.current.filter((el) => set.has(el.id));
        const maxZ = liveElementsRef.current.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const clones = cloneElementsForPaste(chosen, {
            makeIdFn: makeId,
            offsetX: 24,
            offsetY: 24,
            maxZ,
            stageW: dimsRef.current.width,
            stageH: dimsRef.current.height,
        });
        commitElements([...liveElementsRef.current, ...clones]);
        setSelectedIds(clones.map((c) => c.id));
        setEditingId(null);
    }, [commitElements]);

    const copyElements = useCallback(({ wholeIfNone = false } = {}) => {
        const ids = selectedIdsRef.current;
        const set = new Set(ids);
        const chosen = ids.length > 0
            ? liveElementsRef.current.filter((el) => set.has(el.id))
            : (wholeIfNone ? liveElementsRef.current : []);
        if (!chosen.length) return false;
        setCanvasClipboard(chosen);
        toast.success(chosen.length > 1
            ? __(':n elements copied — paste with Ctrl+V.', { n: chosen.length })
            : __('Element copied — paste with Ctrl+V.'));
        return true;
    }, []);

    const pasteElements = useCallback(() => {
        const clip = getCanvasClipboard();
        if (!clip?.length) return false;
        const maxZ = liveElementsRef.current.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const pasted = cloneElementsForPaste(clip, {
            makeIdFn: makeId,
            offsetX: 24,
            offsetY: 24,
            maxZ,
            stageW: dimsRef.current.width,
            stageH: dimsRef.current.height,
        });
        commitElements([...liveElementsRef.current, ...pasted]);
        pageCtx?.setActiveTool?.('select');
        setSelectedIds(pasted.map((p) => p.id));
        setEditingId(null);
        return true;
    }, [commitElements, pageCtx]);

    const handleAlign = useCallback((mode) => {
        if (!selectedIdsRef.current.length) return;
        commitElements(alignElements(liveElementsRef.current, selectedIdsRef.current, mode, {
            stageW: dimsRef.current.width,
            stageH: dimsRef.current.height,
        }));
    }, [commitElements]);

    const handleDistribute = useCallback((axis) => {
        if (selectedIdsRef.current.length < 3) return;
        commitElements(distributeElements(liveElementsRef.current, selectedIdsRef.current, axis));
    }, [commitElements]);

    const handleGroup = useCallback(() => {
        if (selectedIdsRef.current.length < 2) return;
        const grp = makeId('grp');
        const set = new Set(selectedIdsRef.current);
        commitElements(liveElementsRef.current.map((el) => (set.has(el.id) ? { ...el, groupId: grp } : el)));
    }, [commitElements]);

    const handleUngroup = useCallback((deep = false) => {
        if (!selectedIdsRef.current.length) return;
        commitElements(ungroupElements(liveElementsRef.current, selectedIdsRef.current, { deep }));
    }, [commitElements]);

    const reorderLayer = useCallback((dir) => {
        const ids = selectedIdsRef.current;
        if (!ids.length) return;
        const set = new Set(ids);
        const sorted = [...liveElementsRef.current].sort((a, b) => (a.zIndex || 0) - (b.zIndex || 0));
        if (dir > 0) {
            for (let i = sorted.length - 2; i >= 0; i -= 1) {
                if (set.has(sorted[i].id) && !set.has(sorted[i + 1].id)) {
                    [sorted[i], sorted[i + 1]] = [sorted[i + 1], sorted[i]];
                }
            }
        } else {
            for (let i = 1; i < sorted.length; i += 1) {
                if (set.has(sorted[i].id) && !set.has(sorted[i - 1].id)) {
                    [sorted[i], sorted[i - 1]] = [sorted[i - 1], sorted[i]];
                }
            }
        }
        const zMap = new Map(sorted.map((e, i) => [e.id, i + 1]));
        commitElements(liveElementsRef.current.map((e) => ({ ...e, zIndex: zMap.get(e.id) || 1 })));
    }, [commitElements]);

    const getInsertPayload = useCallback(() => ({
        elements: liveElementsRef.current,
        spec: { ...specRef.current, elements: liveElementsRef.current },
        width: dimsRef.current.width,
        height: dimsRef.current.height,
        background: styleObjRef.current.bg || '#ffffff',
    }), []);

    const exportFile = async (format = 'png') => {
        if (!dirtyLayout && !spec.blank && spec.archetype !== 'blank') {
            if (format === 'svg') {
                exportVisualAsSvg(spec, { filename: spec.title });
            } else {
                await exportVisualAsPng(spec, { scale: 2, filename: spec.title });
            }
            return;
        }
        const html = renderSlidePrintHtml(
            { bg: styleObj.bg || '#ffffff', elements: liveElements },
            'minimal',
            { width: dims.width, height: dims.height },
        );
        const w = window.open('', '_blank', 'width=1200,height=740');
        if (w) {
            w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${spec.title || 'Visuel'}</title><style>body{margin:0;display:grid;place-items:center;min-height:100vh;background:#f4f4f5;}</style></head><body>${html}</body></html>`);
            w.document.close();
        }
    };

    // Register imperative handle with parent VisualStudioView so top bar, AI rail & bottom dock drive this frame!
    useEffect(() => {
        if (!pageCtx?.registerFrame) return undefined;
        pageCtx.registerFrame(frameId, {
            id: frameId,
            getSpec: () => specRef.current,
            getDims: () => dimsRef.current,
            getInsertPayload,
            applySpec: applyArchetypeOrSpec,
            applyStyleOrPalette,
            addElement,
            addElements,
            copyElements,
            pasteElements,
            deleteSelected,
            duplicateSelected,
            handleGroup,
            handleUngroup,
            selectAll: () => setSelectedIds(liveElementsRef.current.map((e) => e.id)),
            clearSelection: () => { setSelectedIds([]); setEditingId(null); },
            hasSelection: () => selectedIdsRef.current.length > 0,
            nudgeSelected: (dx, dy) => {
                const ids = selectedIdsRef.current;
                if (!ids.length) return;
                const set = new Set(ids);
                commitElements(liveElementsRef.current.map((el) => {
                    if (!set.has(el.id)) return el;
                    if (el.type === 'connector') {
                        return {
                            ...el,
                            ...(!el.fromId ? { x1: Math.round(el.x1 + dx), y1: Math.round(el.y1 + dy) } : {}),
                            ...(!el.toId ? { x2: Math.round(el.x2 + dx), y2: Math.round(el.y2 + dy) } : {}),
                        };
                    }
                    return { ...el, x: Math.round(el.x + dx), y: Math.round(el.y + dy) };
                }));
            },
        });
        return () => pageCtx.unregisterFrame?.(frameId);
    }, [
        frameId,
        pageCtx,
        getInsertPayload,
        applyArchetypeOrSpec,
        applyStyleOrPalette,
        addElement,
        addElements,
        copyElements,
        pasteElements,
        deleteSelected,
        duplicateSelected,
        handleGroup,
        handleUngroup,
        commitElements,
    ]);

    return (
        <NodeViewWrapper
            as="div"
            data-testid="napkin-visual-frame"
            data-frame-id={frameId}
            className="group/nvis relative my-6 select-none"
        >
            {/* Hidden ProseMirror contentDOM so JSON never leaks visibly */}
            <div className="hidden" aria-hidden="true">
                <NodeViewContent as="code" />
            </div>

            <div
                contentEditable={false}
                onMouseDown={(e) => {
                    e.stopPropagation();
                    pageCtx?.focusFrame?.(frameId);
                }}
                className="relative"
            >
                {/* Floating Canva/Napkin Selection Toolbar right above this frame when objects are selected or Pen is active */}
                {isFocused && (selectedElements.length > 0 || activeTool !== 'select') && (
                    // Over the page, never in it: pushed down, the diagram would leave the second click of a double-click.
                    <div className="pointer-events-none absolute inset-x-0 bottom-full z-20 mb-2 flex justify-center [&>*]:pointer-events-auto">
                        <CanvasSelectionToolbar
                            selectedElements={selectedElements}
                            activeEditor={selectedElement && editingId === selectedElement.id ? activeEditor : null}
                            activeTool={activeTool}
                            penSettings={penSettings}
                            onChangePenSettings={(patch) => pageCtx?.setPenSettings?.((prev) => ({ ...prev, ...patch }))}
                            onExitTool={() => pageCtx?.setActiveTool?.('select')}
                            onPatchElement={handlePatchElement}
                            onPatchMany={handlePatchMany}
                            onAlign={handleAlign}
                            onDistribute={handleDistribute}
                            onGroup={handleGroup}
                            onUngroup={() => handleUngroup(false)}
                            onUngroupAll={() => handleUngroup(true)}
                            onBringForward={() => reorderLayer(1)}
                            onSendBackward={() => reorderLayer(-1)}
                            onCopy={() => copyElements()}
                            onDuplicate={duplicateSelected}
                            onDelete={deleteSelected}
                            onReplaceImage={() => {
                                if (selectedElement) pageCtx?.pickImageForElement?.(frameId, selectedElement.id);
                            }}
                        />
                    </div>
                )}

                <div className="relative flex items-start gap-2.5">
                    {/* Live 60fps Atomic DesignCanvas Frame (flat & native on the page, adapts tightly to content & Light/Dark mode) */}
                    <div
                        className={cn(
                            'relative min-w-0 flex-1 rounded-xl border bg-[var(--ds-surface-1)] transition-colors',
                            isFocused
                                ? 'border-sky-400 ring-2 ring-sky-400/15'
                                : liveElements.length === 0
                                    ? 'border-dashed border-[var(--ds-border)] hover:border-[var(--ds-text-muted)]'
                                    : 'border-transparent hover:border-[var(--ds-border-divider)]',
                        )}
                    >
                        <DesignCanvas
                            elements={liveElements}
                            width={dims.width}
                            height={dims.height}
                            fitContent
                            fitPadding={studioFitPadding}
                            background={adaptDark ? '#262624' : (styleObj.bg || '#ffffff')}
                            themeId={adaptDark || explicitDarkStyle ? 'dark' : 'minimal'}
                            adaptDarkUi={adaptDark}
                            darkCardBg="#2e2e2b"
                            dotGrid={isFocused}
                            selectedIds={isFocused ? selectedIds : []}
                            editingId={isFocused ? editingId : null}
                            activeTool={activeTool}
                            penSettings={penSettings}
                            onSelectIds={(ids) => {
                                pageCtx?.focusFrame?.(frameId);
                                setSelectedIds(ids);
                                if (!ids.includes(editingId)) setEditingId(null);
                            }}
                            onStartEdit={(id) => {
                                pageCtx?.focusFrame?.(frameId);
                                setSelectedIds([id]);
                                setEditingId(id);
                            }}
                            onStopEdit={() => setEditingId(null)}
                            onChangeElements={commitElements}
                            onUploadImage={pageCtx?.onUploadImage}
                            onActiveEditorChange={setActiveEditor}
                            className="rounded-[11px]"
                            testId="visual-studio-canvas"
                        />

                        {liveElements.length === 0 && (
                            <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center p-6 text-center">
                                <p className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Blank visual frame')}</p>
                                <p className="mt-1 text-[12px] text-[var(--ds-text-muted)]">
                                    {__('Add shapes, text, icons or freehand strokes with the dock below.')}
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Napkin Signature Right Vertical Micro-Rail */}
                    <div
                        className={cn(
                            'flex shrink-0 flex-col items-center gap-1 rounded-xl border border-[var(--ds-border)]/80 bg-[var(--ds-surface-1)]/95 p-1 backdrop-blur-md transition-opacity',
                            isFocused ? 'opacity-100' : 'opacity-65 group-hover/nvis:opacity-100',
                        )}
                        data-testid="visual-micro-rail"
                    >
                        {pageCtx?.canInsertAsNewSlide ? (
                            <DropdownMenu modal={false}>
                                <Tooltip label={pageCtx?.insertLabel || __('Insert')} side="left">
                                    <DropdownMenuTrigger
                                        aria-label={pageCtx?.insertLabel || __('Insert')}
                                        data-testid="napkin-frame-insert"
                                        className="grid size-8 place-items-center rounded-lg bg-[var(--ds-text-primary)] text-[var(--ds-surface-1)] transition-opacity hover:opacity-90"
                                    >
                                        <Check className="size-4" />
                                    </DropdownMenuTrigger>
                                </Tooltip>
                                <DropdownMenuContent side="left" align="start" sideOffset={10} className="w-auto min-w-[255px]">
                                    <DropdownMenuItem onSelect={() => pageCtx?.insertFrame?.(frameId, { asNewSlide: false })} className="whitespace-nowrap">
                                        <Check className="size-4 shrink-0" />
                                        <span className="whitespace-nowrap">{__('On current slide (grouped)')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => pageCtx?.insertFrame?.(frameId, { asNewSlide: true })} data-testid="napkin-frame-insert-new-slide" className="whitespace-nowrap">
                                        <Plus className="size-4 shrink-0" />
                                        <span className="whitespace-nowrap">{__('As a new slide')}</span>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : (
                            <Tooltip label={pageCtx?.insertLabel || __('Insert')} side="left">
                                <button
                                    type="button"
                                    aria-label={pageCtx?.insertLabel || __('Insert')}
                                    onClick={() => pageCtx?.insertFrame?.(frameId, { asNewSlide: false })}
                                    data-testid="napkin-frame-insert"
                                    className="grid hit size-8 place-items-center rounded-lg bg-[var(--ds-text-primary)] text-[var(--ds-surface-1)] transition-opacity hover:opacity-90"
                                >
                                    <Check className="size-4" />
                                </button>
                            </Tooltip>
                        )}

                        <Tooltip label={host.generateVisual ? __('AI layouts & variations') : __('Layouts')} side="left">
                            <button
                                type="button"
                                onClick={() => pageCtx?.openVariationsForFrame?.(frameId)}
                                data-testid="visual-rail-variations"
                                className={cn(
                                    'grid hit size-8 place-items-center rounded-lg transition-colors',
                                    isFocused && pageCtx?.aiRailOpen
                                        ? 'bg-sky-500 text-white'
                                        : 'text-sky-600 hover:bg-sky-500/10 dark:text-sky-400',
                                )}
                            >
                                <Zap className="size-4 fill-current" />
                            </button>
                        </Tooltip>

                        {/* Style & Palette Popover */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Style & colors')} side="left">
                                <DropdownMenuTrigger
                                    data-testid="visual-rail-style"
                                    className="grid size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <Palette className="size-4" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent side="left" align="start" sideOffset={10} className="w-auto min-w-[240px] p-2">
                                <p className="mb-1.5 px-1 text-[12px] font-semibold text-[var(--ds-text-secondary)]">{__('Visual style')}</p>
                                <div className="grid gap-0.5">
                                    {Object.values(VISUAL_STYLES).map((st) => (
                                        <button
                                            key={st.id}
                                            type="button"
                                            onClick={() => applyStyleOrPalette({ style: st.id })}
                                            className={cn(
                                                'flex items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs transition-colors',
                                                spec.style === st.id ? 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                            )}
                                        >
                                            <span className="size-4 shrink-0 rounded border border-[var(--ds-border)]" style={{ backgroundColor: st.bg }} />
                                            <span className="flex-1 whitespace-nowrap">{st.name}</span>
                                            {spec.style === st.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </button>
                                    ))}
                                </div>
                                <p className="mb-1.5 mt-3 px-1 text-[12px] font-semibold text-[var(--ds-text-secondary)]">{__('Color palette')}</p>
                                <div className="grid gap-0.5">
                                    {brandTheme ? (
                                        <button
                                            type="button"
                                            onClick={() => applyStyleOrPalette({ palette: BRAND_KIT_PALETTE_ID, brandKit: brandTheme })}
                                            data-testid="studio-apply-brand-kit"
                                            className={cn(
                                                'flex items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs transition-colors',
                                                spec.palette === BRAND_KIT_PALETTE_ID ? 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                            )}
                                        >
                                            <span className="flex shrink-0 items-center -space-x-1">
                                                {brandTheme.colors.slice(0, 4).map((c, idx) => (
                                                    <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                                ))}
                                            </span>
                                            <span className="flex-1 whitespace-nowrap font-medium">{__('Brand Kit')}</span>
                                            {brandTheme.headingFont && (
                                                <span className="shrink-0 text-[12px] text-[var(--ds-text-muted)]">{brandTheme.headingFont.split(',')[0]}</span>
                                            )}
                                            {spec.palette === BRAND_KIT_PALETTE_ID && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </button>
                                    ) : configure ? (
                                        <button
                                            type="button"
                                            onClick={() => configure()}
                                            data-testid="studio-configure-brand-kit"
                                            className="flex items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                        >
                                            <Sparkles className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                            <span className="flex-1 whitespace-nowrap">{__('Configure Brand Kit')}</span>
                                        </button>
                                    ) : null}
                                    {(brandTheme || configure) && <div className="my-1 h-px bg-[var(--ds-border-divider)]" />}
                                    {Object.values(VISUAL_PALETTES).map((pal) => (
                                        <button
                                            key={pal.id}
                                            type="button"
                                            onClick={() => applyStyleOrPalette({ palette: pal.id })}
                                            className={cn(
                                                'flex items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs transition-colors',
                                                spec.palette === pal.id ? 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                            )}
                                        >
                                            <span className="flex shrink-0 items-center -space-x-1">
                                                {pal.colors.slice(0, 4).map((c, idx) => (
                                                    <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                                ))}
                                            </span>
                                            <span className="flex-1 whitespace-nowrap">{pal.name}</span>
                                            {spec.palette === pal.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </button>
                                    ))}
                                </div>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* Aspect Ratio */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Canvas format')} side="left">
                                <DropdownMenuTrigger className="grid size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]">
                                    <Ratio className="size-4" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent side="left" align="start" sideOffset={10} className="w-auto min-w-[140px]">
                                {['16:9', '4:3', '1:1'].map((r) => (
                                    <DropdownMenuItem key={r} onSelect={() => applyStyleOrPalette({ aspectRatio: r })} className="whitespace-nowrap">
                                        <span className="tabular-nums">{r}</span>
                                        {(spec.aspectRatio || '16:9') === r && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <Tooltip label={__('Copy visual')} shortcut={keysOf('Ctrl', 'C')} side="left">
                            <button
                                type="button"
                                onClick={() => copyElements({ wholeIfNone: true })}
                                className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Copy className="size-3.5" />
                            </button>
                        </Tooltip>

                        {/* Export */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Export')} side="left">
                                <DropdownMenuTrigger className="grid size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]">
                                    <Download className="size-4" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent side="left" align="end" sideOffset={10} className="w-auto min-w-[235px]">
                                <DropdownMenuItem onSelect={() => exportFile('png')} className="whitespace-nowrap">
                                    <ImageDown className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download PNG (HD 2×)')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => exportFile('svg')} className="whitespace-nowrap">
                                    <Layers className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download SVG')}</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <span className="my-0.5 h-px w-5 bg-[var(--ds-border-divider)]" />

                        <Tooltip label={__('Delete')} side="left">
                            <button
                                type="button"
                                onClick={deleteNode}
                                className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]"
                            >
                                <Trash2 className="size-3.5" />
                            </button>
                        </Tooltip>
                    </div>
                </div>
            </div>
        </NodeViewWrapper>
    );
}

function NapkinVisualNodeView(props) {
    const language = String(props.node?.attrs?.language || '').toLowerCase();
    if (language !== 'visual') {
        return (
            <NodeViewWrapper as="pre" className="tiptap-code-block">
                <code>
                    <NodeViewContent />
                </code>
            </NodeViewWrapper>
        );
    }
    return <NapkinVisualCanvasInner {...props} />;
}

export const NapkinVisualCodeBlock = CodeBlock.extend({
    addNodeView() {
        return ReactNodeViewRenderer(NapkinVisualNodeView);
    },
});
