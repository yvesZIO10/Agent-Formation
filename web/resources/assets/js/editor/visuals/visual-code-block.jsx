import { useEffect, useMemo, useRef, useState } from 'react';
import CodeBlock from '@tiptap/extension-code-block';
import { NodeViewContent, NodeViewWrapper, ReactNodeViewRenderer } from '@tiptap/react';
import { IconCheck as Check, IconCopy as Copy, IconDownload as Download, IconPhotoDown as ImageDown, IconStack2 as Layers, IconPalette as Palette, IconRefresh as RefreshCw, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconTrash as Trash2, IconWand as Wand2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { cn } from '../../product/lib/ui.js';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../../product/ui/dropdown-menu';
import { Tooltip } from '../../product/ui/tooltip';
import { DesignCanvas } from '../DesignCanvas.jsx';
import { computeTightVisualFrame, setCanvasClipboard } from '../scene-geometry.js';
import { normalizeSceneElement } from '../slide-deck.js';
import {
    exportVisualAsPng,
    exportVisualAsSvg,
} from './VisualRenderer.jsx';
import { canvasDimensions, compileVisualToDesignElements } from './visual-layouts.js';
import { parseVisualJson, serializeVisualJson } from './visual-spec.js';
import { VISUAL_PALETTES, VISUAL_STYLES, getVisualStyle } from './visual-styles.js';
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

/**
 * TipTap NodeView for CodeBlock:
 * - Regular code blocks render normally (`<pre><code><NodeViewContent /></code></pre>`).
 * - Fenced ```visual blocks render using the EXACT SAME 60fps `DesignCanvas` engine as
 *   Presentations & Atelier Visuel — directly editable inline (drag cards, bend connectors,
 *   marquee multi-select, double-click text) with 1-click "Atelier" view switch & Copy!
 */
export function VisualCodeBlockCanvas({ node, editor, getPos, deleteNode, extension }) {
    const wrapperRef = useRef(null);
    const [selectedIds, setSelectedIds] = useState([]);
    const [editingId, setEditingId] = useState(null);

    const editable = Boolean(editor?.isEditable);
    const appDark = useAppDarkMode();
    const { brandTheme, configure } = host.useBrandKit();

    // Clear inner canvas selection automatically when user clicks back into document text outside this visual
    useEffect(() => {
        if (!selectedIds.length && !editingId) return undefined;
        const onPointerDown = (e) => {
            if (e.target?.closest?.('[data-radix-popper-content-wrapper]')) return;
            if (wrapperRef.current && !wrapperRef.current.contains(e.target)) {
                setSelectedIds([]);
                setEditingId(null);
            }
        };
        document.addEventListener('pointerdown', onPointerDown, true);
        return () => document.removeEventListener('pointerdown', onPointerDown, true);
    }, [selectedIds.length, editingId]);
    // In a shared document the drawing is one value of its node: two people cannot mix the letters of its JSON.
    const isNode = node.type.name === 'visual';
    const rawContent = (isNode ? node.attrs.spec : node.textContent) || '{}';
    const spec = useMemo(() => parseVisualJson(rawContent), [rawContent]);
    const dims = useMemo(() => canvasDimensions(spec.aspectRatio || '16:9'), [spec.aspectRatio]);
    const styleObj = useMemo(
        () => resolveVisualStyleWithBrandKit(getVisualStyle(spec.style), spec),
        [spec],
    );

    useEffect(() => {
        if (spec.brandKit) ensureBrandFontsLoaded(spec.brandKit);
    }, [spec.brandKit]);

    const liveElements = useMemo(() => {
        if (Array.isArray(spec.elements) && spec.elements.length > 0) {
            return spec.elements.map((el, i) => normalizeSceneElement(el, i));
        }
        if (spec.blank) {
            return [];
        }
        return compileVisualToDesignElements(spec, { x: 0, y: 0, w: dims.width, h: dims.height }).elements;
    }, [spec, dims.width, dims.height]);

    const replaceSpec = (nextSpec) => {
        if (!editor || typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const json = serializeVisualJson(nextSpec);
        if (isNode) {
            editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, undefined, { spec: json }));
            return;
        }
        const tr = editor.state.tr.replaceWith(
            pos + 1,
            pos + node.nodeSize - 1,
            editor.state.schema.text(json),
        );
        editor.view.dispatch(tr);
    };

    const handleChangeElements = (nextElements) => {
        replaceSpec({
            ...spec,
            elements: nextElements,
        });
    };

    const handleQuickStyleChange = (patch) => {
        const nextSpec = { ...spec, ...patch };
        if (patch.palette && patch.palette !== BRAND_KIT_PALETTE_ID) {
            delete nextSpec.brandKit;
        }
        delete nextSpec.elements;
        const compiled = compileVisualToDesignElements(nextSpec, { x: 0, y: 0, w: dims.width, h: dims.height });
        replaceSpec({ ...nextSpec, elements: compiled.elements });
    };

    const handleApplyBrandKit = () => {
        if (!brandTheme) return;
        ensureBrandFontsLoaded(brandTheme);
        const nextSpec = { ...spec, palette: BRAND_KIT_PALETTE_ID, brandKit: brandTheme };
        const nextStyle = resolveVisualStyleWithBrandKit(getVisualStyle(nextSpec.style), nextSpec);
        if (Array.isArray(spec.elements) && spec.elements.length > 0) {
            const restyled = applyBrandKitToElements(liveElements, brandTheme, nextStyle);
            replaceSpec({ ...nextSpec, elements: restyled });
        } else {
            const compiled = compileVisualToDesignElements(nextSpec, { x: 0, y: 0, w: dims.width, h: dims.height });
            replaceSpec({ ...nextSpec, elements: compiled.elements });
        }
        toast.success(__('Brand Kit applied'));
    };

    const openStudio = () => {
        extension.options.onEditVisual?.({
            spec: { ...spec, elements: liveElements },
            onSave: replaceSpec,
        });
    };

    const resyncWithText = () => {
        if (!spec.sourceText) {
            openStudio();
            return;
        }
        extension.options.onResyncVisual?.({
            spec,
            sourceText: spec.sourceText,
            onSave: replaceSpec,
        });
    };

    const copyElements = () => {
        setCanvasClipboard(liveElements);
        toast.success(__('Visual copied — paste with Ctrl+V in any slide or canvas.'));
    };

    const hasSelection = editable && selectedIds.length > 0;
    const explicitDarkStyle = isDarkVisualStyle(styleObj.id)
        || (spec.palette === BRAND_KIT_PALETTE_ID && isDarkBrandKitSnapshot(spec.brandKit));
    const adaptDark = appDark && !explicitDarkStyle;
    const isTintedBg = Boolean(styleObj.bg && styleObj.bg.toLowerCase() !== '#ffffff') && !adaptDark;
    const tightFrame = useMemo(
        () => computeTightVisualFrame(liveElements, dims.width, dims.height),
        [liveElements, dims.width, dims.height],
    );

    return (
        <NodeViewWrapper
            as="div"
            data-testid="tiptap-visual-block"
            className="group/vis relative my-4 select-none"
        >
            {/* Hidden contentDOM required by ProseMirror so CodeBlock's JSON text never leaks visibly */}
            {!isNode && (
                <div className="hidden" aria-hidden="true">
                    <NodeViewContent as="code" />
                </div>
            )}

            <div
                ref={wrapperRef}
                className="relative mx-auto w-full"
                style={!tightFrame.isEmpty ? { maxWidth: `${tightFrame.viewW}px` } : undefined}
            >
                <div
                    contentEditable={false}
                    onMouseDown={(e) => e.stopPropagation()}
                    className={cn(
                        'relative rounded-xl border transition-colors',
                        hasSelection
                            ? 'border-sky-400/60'
                            : editable
                                ? (isTintedBg ? 'border-[var(--ds-border-divider)]/50 hover:border-[var(--ds-border)]' : 'border-transparent hover:border-[var(--ds-border-divider)]')
                                : 'border-transparent',
                    )}
                >
                    <DesignCanvas
                        elements={liveElements}
                        width={dims.width}
                        height={dims.height}
                        fitContent
                        background={adaptDark ? 'transparent' : (styleObj.bg || '#ffffff')}
                        themeId={adaptDark || explicitDarkStyle ? 'dark' : 'minimal'}
                        adaptDarkUi={adaptDark}
                        darkCardBg="#2e2e2b"
                        readOnly={!editable}
                        selectedIds={editable ? selectedIds : []}
                        editingId={editable ? editingId : null}
                        onSelectIds={(ids) => {
                            setSelectedIds(ids);
                            if (!ids.includes(editingId)) setEditingId(null);
                        }}
                        onStartEdit={(id) => {
                            setSelectedIds([id]);
                            setEditingId(id);
                        }}
                        onStopEdit={() => setEditingId(null)}
                        onChangeElements={editable ? handleChangeElements : null}
                        className="rounded-[11px]"
                        testId="tiptap-visual-canvas"
                    />
                </div>

                {/* Quiet hover-only action pill (invisible at rest so the visual sits natively like an inline image) */}
                <div
                    contentEditable={false}
                    onMouseDown={(e) => e.stopPropagation()}
                    className={cn(
                        'absolute right-2 top-2 z-10 flex items-center gap-0.5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/95 p-1 shadow-[var(--ds-shadow-tile-more)] backdrop-blur-md transition-opacity',
                        hasSelection
                            ? 'opacity-100'
                            : 'opacity-0 group-hover/vis:opacity-100 focus-within:opacity-100',
                    )}
                    data-testid="visual-frame-toolbar"
                >
                {editable && (
                    <>
                        <Tooltip label={__('Open in visual studio')} side="top">
                            <button
                                type="button"
                                aria-label={__('Open in visual studio')}
                                onClick={openStudio}
                                data-testid="visual-frame-edit"
                                className="inline-flex hit h-7 items-center gap-1 rounded-lg bg-[var(--ds-brand)]/10 px-2 text-xs font-medium text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-brand)]/20"
                            >
                                <SlidersHorizontal className="size-3.5" />
                                <span className="hidden sm:inline">{__('Studio')}</span>
                            </button>
                        </Tooltip>

                        {/* Style preset quick switcher */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Style')} side="top">
                                <DropdownMenuTrigger
                                    aria-label={__('Style')}
                                    className="grid size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Wand2 className="size-3.5" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent align="end" className="w-auto min-w-[235px] p-1">
                                {Object.values(VISUAL_STYLES).map((st) => (
                                    <DropdownMenuItem key={st.id} onSelect={() => handleQuickStyleChange({ style: st.id })} className="whitespace-nowrap">
                                        <span className="size-4 shrink-0 rounded border border-[var(--ds-border)]" style={{ backgroundColor: st.bg }} />
                                        <span className="flex-1 whitespace-nowrap text-xs">{st.name}</span>
                                        {spec.style === st.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* Palette quick switcher */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Colors')} side="top">
                                <DropdownMenuTrigger
                                    aria-label={__('Colors')}
                                    className="grid size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Palette className="size-3.5" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent align="end" className="w-auto min-w-[245px] p-1">
                                {brandTheme ? (
                                    <DropdownMenuItem
                                        onSelect={handleApplyBrandKit}
                                        data-testid="visual-apply-brand-kit"
                                        className="whitespace-nowrap"
                                    >
                                        <span className="flex shrink-0 items-center -space-x-1">
                                            {brandTheme.colors.slice(0, 4).map((c, idx) => (
                                                <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                            ))}
                                        </span>
                                        <span className="flex-1 whitespace-nowrap text-xs font-medium">{__('Brand Kit')}</span>
                                        {brandTheme.headingFont && (
                                            <span className="shrink-0 text-[12px] text-[var(--ds-text-muted)]">{brandTheme.headingFont.split(',')[0]}</span>
                                        )}
                                        {spec.palette === BRAND_KIT_PALETTE_ID && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ) : configure ? (
                                    <DropdownMenuItem
                                        onSelect={() => configure()}
                                        data-testid="visual-configure-brand-kit"
                                        className="whitespace-nowrap text-[var(--ds-text-secondary)]"
                                    >
                                        <Sparkles className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                        <span className="flex-1 whitespace-nowrap text-xs">{__('Configure Brand Kit')}</span>
                                    </DropdownMenuItem>
                                ) : null}
                                {(brandTheme || configure) && <DropdownMenuSeparator />}
                                {Object.values(VISUAL_PALETTES).map((pal) => (
                                    <DropdownMenuItem key={pal.id} onSelect={() => handleQuickStyleChange({ palette: pal.id })} className="whitespace-nowrap">
                                        <span className="flex shrink-0 items-center -space-x-1">
                                            {pal.colors.slice(0, 4).map((c, idx) => (
                                                <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                            ))}
                                        </span>
                                        <span className="flex-1 whitespace-nowrap text-xs">{pal.name}</span>
                                        {spec.palette === pal.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {spec.sourceText && (
                            <Tooltip label={__('Sync with text')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Sync with text')}
                                    onClick={resyncWithText}
                                    className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <RefreshCw className="size-3.5" />
                                </button>
                            </Tooltip>
                        )}
                    </>
                )}

                {/* Copy to universal canvas clipboard */}
                <Tooltip label={__('Copy elements')} side="top">
                    <button
                        type="button"
                        aria-label={__('Copy elements')}
                        onClick={copyElements}
                        data-testid="visual-frame-copy"
                        className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <Copy className="size-3.5" />
                    </button>
                </Tooltip>

                {/* Export SVG / PNG */}
                <DropdownMenu modal={false}>
                    <Tooltip label={__('Export')} side="top">
                        <DropdownMenuTrigger
                            aria-label={__('Export')}
                            className="grid size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            <Download className="size-3.5" />
                        </DropdownMenuTrigger>
                    </Tooltip>
                    <DropdownMenuContent align="end" className="w-auto min-w-[255px]">
                        <DropdownMenuItem onSelect={() => exportVisualAsSvg(spec, { filename: spec.title })} className="whitespace-nowrap">
                            <Layers className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download SVG')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => exportVisualAsPng(spec, { scale: 2, filename: spec.title })} className="whitespace-nowrap">
                            <ImageDown className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download PNG (HD 2×)')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => exportVisualAsPng(spec, { scale: 2, transparentBg: true, filename: `${spec.title}-transparent` })} className="whitespace-nowrap">
                            <ImageDown className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download PNG (transparent)')}</span>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                {editable && (
                    <Tooltip label={__('Delete')} side="top">
                        <button
                            type="button"
                            aria-label={__('Delete')}
                            onClick={deleteNode}
                            className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]"
                        >
                            <Trash2 className="size-3.5" />
                        </button>
                    </Tooltip>
                )}
                </div>
            </div>
        </NodeViewWrapper>
    );
}

/** Wrapper that keeps React Hooks order strictly invariant if a code block's language attribute changes. */
function VisualCodeBlockView(props) {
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
    return <VisualCodeBlockCanvas {...props} />;
}

/**
 * Drop-in replacement for TipTap's default CodeBlock that renders ```visual blocks
 * via our unified `DesignCanvas` engine while leaving all other code blocks intact.
 */
export const VisualCodeBlock = CodeBlock.extend({
    addOptions() {
        return {
            ...this.parent?.(),
            onEditVisual: null,
            onResyncVisual: null,
        };
    },
    addNodeView() {
        return ReactNodeViewRenderer(VisualCodeBlockView);
    },
});
