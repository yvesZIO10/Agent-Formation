import { useState } from 'react';
import { IconAlignCenter as AlignCenter, IconLayoutAlignCenter as AlignCenterHorizontal, IconLayoutAlignMiddle as AlignCenterVertical, IconLayoutAlignRight as AlignEndHorizontal, IconLayoutAlignBottom as AlignEndVertical, IconLayoutDistributeHorizontal as AlignHorizontalDistributeCenter, IconAlignLeft as AlignLeft, IconAlignRight as AlignRight, IconLayoutAlignLeft as AlignStartHorizontal, IconLayoutAlignTop as AlignStartVertical, IconLayoutDistributeVertical as AlignVerticalDistributeCenter, IconAlignBoxCenterMiddle as AlignVerticalJustifyCenter, IconAlignBoxBottomCenter as AlignVerticalJustifyEnd, IconAlignBoxTopCenter as AlignVerticalJustifyStart, IconArrowDown as ArrowDown, IconArrowRight as ArrowRight, IconArrowUp as ArrowUp, IconBold as Bold, IconCheck as Check, IconChevronDown as ChevronDown, IconCopy as Copy, IconDownload as Download, IconLayersUnion as Group, IconHighlight as Highlighter, IconPhotoDown as ImageDown, IconItalic as Italic, IconStack2 as Layers, IconList as List, IconListNumbers as ListOrdered, IconMinus as Minus, IconDots as MoreHorizontal, IconPalette as Palette, IconPencil as PenTool, IconPlus as Plus, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconVectorSpline as Spline, IconTrash as Trash2, IconUnderline as Underline, IconLayersSubtract as Ungroup, IconUpload as Upload, IconWand as Wand2, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn, keysOf } from '../lib';
import { Keys } from '../ui/keys';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../ui/dropdown-menu';
import { Tooltip } from '../ui/tooltip';
import { VISUAL_ICONS } from '../visuals/visual-icons.js';
import { VISUAL_PALETTES, VISUAL_STYLES } from '../visuals/visual-styles.js';
import { useWorkspaceBrandKit } from '../visuals/use-brand-kit.js';
import { exportVisualAsPng, exportVisualAsSvg } from '../visuals/VisualRenderer.jsx';
import { ELEMENT_COLOR_SWATCHES, SHAPE_FILL_SWATCHES } from './slide-deck.js';

const PEN_COLORS = ['#1f2328', '#2563eb', '#fa5d19', '#16a34a', '#dc2626', '#7c3aed', '#facc15'];
const ICON_ENTRIES = Object.entries(VISUAL_ICONS);

/**
 * Shared Claude-minimal floating contextual toolbar for DesignCanvas
 * (reused across Presentations 16:9 AND Atelier Visuel).
 *
 * - In pen/highlighter mode: renders a compact ink/thickness pill.
 * - With ≥ 2 elements selected: renders the PowerPoint/Canva multi-selection pill
 *   (Align/Distribute, Group/Ungroup, Batch color, Sketch toggle, Copy, Duplicate, Delete).
 * - With 1 element selected: renders tailored controls for text, shape (+sketch/+icon),
 *   connector, freehand, image, table, or legacy visual.
 */
export function CanvasSelectionToolbar({
    selectedElements = [],
    activeEditor = null,
    activeTool = 'select',
    penSettings = null,
    onChangePenSettings = null,
    onExitTool = null,
    onPatchElement = null,
    onPatchMany = null,
    onAlign = null,
    onDistribute = null,
    onGroup = null,
    onUngroup = null,
    onUngroupAll = null,
    onBringForward = null,
    onSendBackward = null,
    onCopy = null,
    onDuplicate = null,
    onDelete = null,
    onReplaceImage = null,
    onEditVisual = null,
    onExplodeVisual = null,
}) {
    const [iconMenuOpen, setIconMenuOpen] = useState(false);
    const { brandTheme } = useWorkspaceBrandKit();
    const brandSwatches = brandTheme?.allColors?.slice(0, 5) || [];

    const renderBrandSwatchRow = (onPick, currentColor, rounded = 'rounded-full') => {
        if (!brandSwatches.length) return null;
        return (
            <div className="mb-2 border-b border-[var(--ds-border-divider)] pb-2" data-testid="toolbar-brand-swatches">
                <p className="mb-1.5 text-[12px] font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">{__('Brand Kit')}</p>
                <div className="grid grid-cols-5 gap-1.5">
                    {brandSwatches.map((c) => (
                        <button
                            key={c}
                            type="button"
                            onClick={() => onPick(c)}
                            className={cn(
                                `hit size-6 ${rounded} border border-[var(--ds-border)] transition-transform hover:scale-110`,
                                currentColor?.toLowerCase?.() === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                            )}
                            style={{ backgroundColor: c }}
                            title={c}
                        />
                    ))}
                </div>
            </div>
        );
    };

    const btn = (active = false) => cn(
        'grid size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
        active && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]',
    );

    /* -----------------------------------------------------------------------
     * 1. ACTIVE FREEHAND PEN / HIGHLIGHTER TOOL PILL
     * --------------------------------------------------------------------- */
    if (activeTool === 'pen' || activeTool === 'highlighter') {
        const isHi = activeTool === 'highlighter';
        const stroke = penSettings?.stroke || (isHi ? '#facc15' : '#1f2328');
        const width = penSettings?.strokeWidth || (isHi ? 20 : 3.5);
        const widths = isHi ? [14, 20, 28] : [2, 3.5, 6];

        return (
            <div
                className="flex items-center gap-1 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] px-2 py-1 text-xs shadow-[var(--ds-shadow-popover)]"
                data-testid="canvas-pen-bar"
            >
                <span className="inline-flex items-center gap-1.5 px-1.5 font-medium text-[var(--ds-text-primary)]">
                    {isHi ? <Highlighter className="size-3.5 text-[var(--ds-yellow)]" /> : <PenTool className="size-3.5 text-[var(--ds-brand)]" />}
                    <span>{isHi ? __('Highlighter') : __('Freehand pen')}</span>
                </span>
                <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                <div className="flex items-center gap-1 px-1">
                    {PEN_COLORS.map((c) => (
                        <button
                            key={c}
                            type="button"
                            onClick={() => onChangePenSettings?.({ stroke: c })}
                            className={cn(
                                'hit size-4 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110',
                                stroke === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                            )}
                            style={{ backgroundColor: c }}
                            aria-label={c}
                        />
                    ))}
                </div>

                <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                <div className="flex items-center gap-0.5">
                    {widths.map((w, idx) => (
                        <Tooltip key={w} label={`${w}px`} side="top">
                            <button
                                type="button"
                                aria-label={`${w}px`}
                                onClick={() => onChangePenSettings?.({ strokeWidth: w })}
                                className={cn(
                                    'grid hit size-7 place-items-center rounded-md transition-colors hover:bg-[var(--ds-fill-ghost-hover)]',
                                    width === w && 'bg-[var(--ds-fill-nav-active)]',
                                )}
                            >
                                <span
                                    className="rounded-full bg-[var(--ds-text-primary)]"
                                    style={{ width: 5 + idx * 3, height: 5 + idx * 3 }}
                                />
                            </button>
                        </Tooltip>
                    ))}
                </div>

                <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                <button
                    type="button"
                    onClick={onExitTool}
                    data-testid="canvas-pen-done"
                    className="inline-flex hit h-7 items-center gap-1 rounded-md bg-[var(--ds-fill-nav-active)] px-2 font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-border-strong)]"
                >
                    <Check className="size-3.5" />
                    <span>{__('Done')}</span>
                </button>
            </div>
        );
    }

    if (!selectedElements || selectedElements.length === 0) {
        return null;
    }

    /* -----------------------------------------------------------------------
     * 2. MULTI-SELECTION GROUP PILL (≥ 2 ELEMENTS — PowerPoint & Canva)
     * --------------------------------------------------------------------- */
    if (selectedElements.length >= 2) {
        const groupIds = new Set(selectedElements.map((e) => e.groupId).filter(Boolean));
        const hasAnyGroup = groupIds.size > 0;
        const isSingleGroup = groupIds.size === 1 && selectedElements.every((e) => e.groupId);
        const hasSubGroups = selectedElements.some((e) => Boolean(e.subGroupId));
        const nonConnCount = selectedElements.filter((e) => e.type !== 'connector').length;
        const hasSketchable = selectedElements.some((e) => e.type === 'shape' || e.type === 'connector');
        const allSketch = hasSketchable && selectedElements
            .filter((e) => e.type === 'shape' || e.type === 'connector')
            .every((e) => Boolean(e.sketch));

        return (
            <div
                className="flex items-center gap-1 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] px-2 py-1 text-xs shadow-[var(--ds-shadow-popover)]"
                data-testid="canvas-multi-format-bar"
            >
                <span className="whitespace-nowrap px-1.5 font-medium tabular-nums text-[var(--ds-text-secondary)]" data-testid="canvas-selection-count">
                    {__(':n selected', { n: selectedElements.length })}
                </span>

                <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                {/* Align & Distribute dropdown */}
                <DropdownMenu modal={false}>
                    <DropdownMenuTrigger
                        data-testid="canvas-align-menu"
                        className="inline-flex h-7 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <AlignStartVertical className="size-3.5 shrink-0" />
                        <span>{__('Align')}</span>
                        <ChevronDown className="size-3 shrink-0 text-[var(--ds-text-muted)]" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="center" className="w-auto min-w-[235px]">
                        <DropdownMenuLabel>{__('Align')}</DropdownMenuLabel>
                        <DropdownMenuItem onSelect={() => onAlign?.('left')} className="whitespace-nowrap">
                            <AlignStartVertical className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Align left')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onAlign?.('center')} className="whitespace-nowrap">
                            <AlignCenterVertical className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Center horizontally')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onAlign?.('right')} className="whitespace-nowrap">
                            <AlignEndVertical className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Align right')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => onAlign?.('top')} className="whitespace-nowrap">
                            <AlignStartHorizontal className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Align top')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onAlign?.('middle')} className="whitespace-nowrap">
                            <AlignCenterHorizontal className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Center vertically')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onAlign?.('bottom')} className="whitespace-nowrap">
                            <AlignEndHorizontal className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Align bottom')}</span>
                        </DropdownMenuItem>
                        {nonConnCount >= 3 && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel>{__('Distribute')}</DropdownMenuLabel>
                                <DropdownMenuItem onSelect={() => onDistribute?.('horizontal')} className="whitespace-nowrap">
                                    <AlignHorizontalDistributeCenter className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Distribute horizontally')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => onDistribute?.('vertical')} className="whitespace-nowrap">
                                    <AlignVerticalDistributeCenter className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Distribute vertically')}</span>
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>

                {/* Group / Ungroup / Ungroup All */}
                {isSingleGroup ? (
                    hasSubGroups && onUngroupAll ? (
                        <div className="inline-flex h-7 items-center rounded-md">
                            <Tooltip label={__('Ungroup')} shortcut={keysOf('Ctrl', 'Maj', 'G')} side="top">
                                <button
                                    type="button"
                                    onClick={onUngroup}
                                    data-testid="canvas-ungroup-btn"
                                    className="inline-flex hit h-7 items-center gap-1 whitespace-nowrap rounded-l-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Ungroup className="size-3.5 shrink-0" />
                                    <span>{__('Ungroup')}</span>
                                </button>
                            </Tooltip>
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger className="grid h-7 w-5 place-items-center rounded-r-md text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                    <ChevronDown className="size-3" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="center" className="w-auto min-w-[230px]">
                                    <DropdownMenuItem onSelect={onUngroup} className="whitespace-nowrap">
                                        <Ungroup className="size-4 shrink-0" />
                                        <span className="whitespace-nowrap">{__('Ungroup into blocks')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={onUngroupAll} data-testid="canvas-ungroup-all-btn" className="whitespace-nowrap">
                                        <Ungroup className="size-4 shrink-0" />
                                        <span className="whitespace-nowrap">{__('Ungroup everything')}</span>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    ) : (
                        <Tooltip label={__('Ungroup')} shortcut={keysOf('Ctrl', 'Maj', 'G')} side="top">
                            <button
                                type="button"
                                onClick={onUngroup}
                                data-testid="canvas-ungroup-btn"
                                className="inline-flex hit h-7 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Ungroup className="size-3.5 shrink-0" />
                                <span>{__('Ungroup')}</span>
                            </button>
                        </Tooltip>
                    )
                ) : (
                    <>
                        <Tooltip label={__('Group')} shortcut={keysOf('Ctrl', 'G')} side="top">
                            <button
                                type="button"
                                onClick={onGroup}
                                data-testid="canvas-group-btn"
                                className="inline-flex hit h-7 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Group className="size-3.5 shrink-0" />
                                <span>{__('Group')}</span>
                            </button>
                        </Tooltip>
                        {hasAnyGroup && onUngroupAll && (
                            <Tooltip label={__('Ungroup everything')} side="top">
                                <button
                                    type="button"
                                    onClick={onUngroupAll}
                                    data-testid="canvas-ungroup-all-btn"
                                    className="inline-flex hit h-7 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Ungroup className="size-3.5 shrink-0" />
                                    <span>{__('Ungroup all')}</span>
                                </button>
                            </Tooltip>
                        )}
                    </>
                )}

                {/* Batch Color swatch */}
                <DropdownMenu modal={false}>
                    <Tooltip label={__('Color')} side="top">
                        <DropdownMenuTrigger aria-label={__('Color')} className="grid size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <Palette className="size-3.5" />
                        </DropdownMenuTrigger>
                    </Tooltip>
                    <DropdownMenuContent align="center" className="w-44 p-2">
                        {renderBrandSwatchRow((c) => onPatchMany?.((el) => {
                            if (el.type === 'text' || el.type === 'icon') return { color: c };
                            if (el.type === 'shape') return { stroke: c, iconColor: c };
                            if (el.type === 'connector' || el.type === 'freehand') return { stroke: c };
                            return null;
                        }), null)}
                        <p className="mb-1.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Stroke / Text')}</p>
                        <div className="grid grid-cols-5 gap-1.5">
                            {ELEMENT_COLOR_SWATCHES.filter(Boolean).map((c) => (
                                <button
                                    key={c}
                                    type="button"
                                    onClick={() => onPatchMany?.((el) => {
                                        if (el.type === 'text') return { color: c };
                                        if (el.type === 'icon') return { color: c };
                                        if (el.type === 'shape') return { stroke: c, iconColor: c };
                                        if (el.type === 'connector' || el.type === 'freehand') return { stroke: c };
                                        return null;
                                    })}
                                    className="hit size-6 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110"
                                    style={{ backgroundColor: c }}
                                />
                            ))}
                        </div>
                        <p className="mb-1.5 mt-2.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Fill')}</p>
                        <div className="grid grid-cols-5 gap-1.5">
                            {SHAPE_FILL_SWATCHES.slice(0, 10).map((c) => (
                                <button
                                    key={c}
                                    type="button"
                                    onClick={() => onPatchMany?.((el) => (
                                        el.type === 'shape' && el.shape !== 'line' && el.shape !== 'arrow' ? { fill: c } : null
                                    ))}
                                    className="hit size-6 rounded-md border border-[var(--ds-border)] transition-transform hover:scale-110"
                                    style={{ backgroundColor: c === 'transparent' ? undefined : c }}
                                />
                            ))}
                        </div>
                    </DropdownMenuContent>
                </DropdownMenu>

                {/* Batch Hand-drawn Sketch toggle */}
                {hasSketchable && (
                    <Tooltip label={allSketch ? __('Clean vector style') : __('Hand-drawn sketch style')} side="top">
                        <button
                            type="button"
                            onClick={() => onPatchMany?.((el) => (
                                el.type === 'shape' || el.type === 'connector' ? { sketch: !allSketch } : null
                            ))}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                allSketch && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Wand2 className="size-3.5" />
                            <span>{allSketch ? __('Sketch') : __('Clean')}</span>
                        </button>
                    </Tooltip>
                )}

                <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                <Tooltip label={__('Duplicate')} shortcut={keysOf('Ctrl', 'D')} side="top">
                    <button type="button" aria-label={__('Duplicate')} onClick={onDuplicate} className={btn()}>
                        <Copy className="size-3.5" />
                    </button>
                </Tooltip>
                <Tooltip label={__('Delete')} side="top">
                    <button
                        type="button"
                        aria-label={__('Delete')}
                        onClick={onDelete}
                        className="grid hit size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]"
                    >
                        <Trash2 className="size-3.5" />
                    </button>
                </Tooltip>
            </div>
        );
    }

    /* -----------------------------------------------------------------------
     * 3. SINGLE ELEMENT CONTEXTUAL PILL
     * --------------------------------------------------------------------- */
    const element = selectedElements[0];
    const onPatch = (patch, commit = true) => onPatchElement?.(element.id, patch, commit);

    const toggleBold = () => {
        if (activeEditor) {
            activeEditor.chain().focus().toggleBold().run();
            return;
        }
        onPatch({ fontWeight: Number(element.fontWeight) >= 600 ? '400' : '700' }, true);
    };

    return (
        <div
            className="flex items-center gap-1 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] px-2 py-1 text-xs shadow-[var(--ds-shadow-popover)]"
            data-testid="slides-element-bar"
        >
            {/* TEXT CONTROLS */}
            {element.type === 'text' && (
                <>
                    <div className="flex items-center gap-0.5">
                        <Tooltip label={__('Decrease font size')} side="top">
                            <button
                                type="button"
                                aria-label={__('Decrease font size')}
                                onClick={() => onPatch({ fontSize: Math.max(14, (element.fontSize || 24) - 4) }, true)}
                                className={btn()}
                            >
                                <Minus className="size-3.5" />
                            </button>
                        </Tooltip>
                        <span className="min-w-[2.2rem] text-center font-medium tabular-nums text-[var(--ds-text-primary)]">
                            {element.fontSize || 24}
                        </span>
                        <Tooltip label={__('Increase font size')} side="top">
                            <button
                                type="button"
                                aria-label={__('Increase font size')}
                                onClick={() => onPatch({ fontSize: Math.min(120, (element.fontSize || 24) + 4) }, true)}
                                className={btn()}
                            >
                                <Plus className="size-3.5" />
                            </button>
                        </Tooltip>
                    </div>

                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                    <Tooltip label={__('Bold')} side="top">
                        <button type="button" aria-label={__('Bold')} onMouseDown={(e) => e.preventDefault()} onClick={toggleBold} className={btn(activeEditor ? activeEditor.isActive('bold') : Number(element.fontWeight) >= 600)}>
                            <Bold className="size-3.5" />
                        </button>
                    </Tooltip>
                    {activeEditor && (
                        <>
                            <Tooltip label={__('Italic')} side="top">
                                <button type="button" aria-label={__('Italic')} onMouseDown={(e) => e.preventDefault()} onClick={() => activeEditor.chain().focus().toggleItalic().run()} className={btn(activeEditor.isActive('italic'))}>
                                    <Italic className="size-3.5" />
                                </button>
                            </Tooltip>
                            <Tooltip label={__('Underline')} side="top">
                                <button type="button" aria-label={__('Underline')} onMouseDown={(e) => e.preventDefault()} onClick={() => activeEditor.chain().focus().toggleUnderline?.().run()} className={btn(activeEditor.isActive('underline'))}>
                                    <Underline className="size-3.5" />
                                </button>
                            </Tooltip>
                            <Tooltip label={__('Bulleted list')} side="top">
                                <button type="button" aria-label={__('Bulleted list')} onMouseDown={(e) => e.preventDefault()} onClick={() => activeEditor.chain().focus().toggleBulletList().run()} className={btn(activeEditor.isActive('bulletList'))}>
                                    <List className="size-3.5" />
                                </button>
                            </Tooltip>
                            <Tooltip label={__('Numbered list')} side="top">
                                <button type="button" aria-label={__('Numbered list')} onMouseDown={(e) => e.preventDefault()} onClick={() => activeEditor.chain().focus().toggleOrderedList().run()} className={btn(activeEditor.isActive('orderedList'))}>
                                    <ListOrdered className="size-3.5" />
                                </button>
                            </Tooltip>
                        </>
                    )}

                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                    {[
                        ['left', AlignLeft, __('Align left')],
                        ['center', AlignCenter, __('Align center')],
                        ['right', AlignRight, __('Align right')],
                    ].map(([al, Icon, label]) => (
                        <Tooltip key={al} label={label} side="top">
                            <button type="button" aria-label={label} onClick={() => onPatch({ align: al }, true)} className={btn((element.align || 'left') === al)}>
                                <Icon className="size-3.5" />
                            </button>
                        </Tooltip>
                    ))}

                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                    {[
                        ['top', AlignVerticalJustifyStart, __('Align top')],
                        ['middle', AlignVerticalJustifyCenter, __('Align middle')],
                        ['bottom', AlignVerticalJustifyEnd, __('Align bottom')],
                    ].map(([va, Icon, label]) => (
                        <Tooltip key={va} label={label} side="top">
                            <button type="button" aria-label={label} onClick={() => onPatch({ valign: va }, true)} className={btn((element.valign || 'top') === va)}>
                                <Icon className="size-3.5" />
                            </button>
                        </Tooltip>
                    ))}

                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

                    {/* Text color picker */}
                    <DropdownMenu modal={false}>
                        <Tooltip label={__('Text color')} side="top">
                            <DropdownMenuTrigger aria-label={__('Text color')} className="inline-flex h-7 items-center gap-1 rounded-md px-1.5 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                <span className="size-3.5 rounded-full border border-[var(--ds-border)]" style={{ backgroundColor: element.color || '#18181b' }} />
                                <ChevronDown className="size-3" />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="center" className="w-44 p-2">
                            {renderBrandSwatchRow((c) => onPatch({ color: c }, true), element.color)}
                            <p className="mb-1.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Text color')}</p>
                            <div className="grid grid-cols-5 gap-1.5">
                                {ELEMENT_COLOR_SWATCHES.map((c, idx) => (
                                    <button
                                        key={idx}
                                        type="button"
                                        onClick={() => onPatch({ color: c }, true)}
                                        className={cn(
                                            'grid hit size-6 place-items-center rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110',
                                            element.color === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                        )}
                                        style={{ backgroundColor: c || 'transparent' }}
                                        title={c || __('Theme default')}
                                    >
                                        {c === null && <span className="text-[12px] font-semibold text-[var(--ds-text-secondary)]">A</span>}
                                    </button>
                                ))}
                            </div>
                            <p className="mb-1.5 mt-2.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Box background')}</p>
                            <div className="grid grid-cols-5 gap-1.5">
                                {SHAPE_FILL_SWATCHES.slice(0, 10).map((c, idx) => (
                                    <button
                                        key={idx}
                                        type="button"
                                        onClick={() => onPatch({ bgColor: c === 'transparent' ? null : c, borderRadius: c === 'transparent' ? 0 : 12 }, true)}
                                        className={cn(
                                            'hit size-6 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110',
                                            (element.bgColor || 'transparent') === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                        )}
                                        style={{ backgroundColor: c === 'transparent' ? 'transparent' : c }}
                                    />
                                ))}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </>
            )}

            {/* IMAGE CONTROLS */}
            {element.type === 'image' && (
                <>
                    <button type="button" onClick={onReplaceImage} className="inline-flex hit h-7 items-center gap-1.5 rounded-md px-2 font-medium text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]">
                        <Upload className="size-3.5 text-[var(--ds-text-secondary)]" />
                        <span>{element.src ? __('Replace image') : __('Upload image')}</span>
                    </button>
                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />
                    <button type="button" onClick={() => onPatch({ fit: element.fit === 'contain' ? 'cover' : 'contain' }, true)} className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                        <span>{element.fit === 'contain' ? __('Fit: Contain') : __('Fit: Cover')}</span>
                    </button>
                    <button type="button" onClick={() => onPatch({ borderRadius: element.borderRadius === 0 ? 12 : element.borderRadius === 12 ? 24 : 0 }, true)} className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                        <span>{__('Corners')} {element.borderRadius ?? 12}px</span>
                    </button>
                </>
            )}

            {/* SHAPE CONTROLS (Clean + Sketch + Icon picker!) */}
            {element.type === 'shape' && (
                <>
                    {element.shape !== 'line' && element.shape !== 'arrow' && (
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger className="inline-flex h-7 items-center gap-1.5 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                <span className="size-3.5 rounded-sm border border-[var(--ds-border)]" style={{ backgroundColor: element.fill === 'transparent' ? undefined : element.fill }} />
                                <span>{__('Fill')}</span>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="center" className="w-44 p-2">
                                {renderBrandSwatchRow((c) => onPatch({ fill: c }, true), element.fill, 'rounded-md')}
                                <div className="grid grid-cols-5 gap-1.5">
                                    {SHAPE_FILL_SWATCHES.map((c, idx) => (
                                        <button
                                            key={idx}
                                            type="button"
                                            onClick={() => onPatch({ fill: c }, true)}
                                            className={cn(
                                                'hit size-6 rounded-md border border-[var(--ds-border)] transition-transform hover:scale-110',
                                                element.fill === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                            )}
                                            style={{ backgroundColor: c === 'transparent' ? undefined : c }}
                                            title={c}
                                        />
                                    ))}
                                </div>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}

                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger className="inline-flex h-7 items-center gap-1.5 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <span className="size-3.5 rounded-full border-2" style={{ borderColor: element.stroke || '#71717a' }} />
                            <span>{__('Stroke')}</span>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="center" className="w-44 p-2">
                            {renderBrandSwatchRow((c) => onPatch({ stroke: c, strokeWidth: Math.max(2, element.strokeWidth || 2) }, true), element.stroke)}
                            <div className="grid grid-cols-5 gap-1.5">
                                {ELEMENT_COLOR_SWATCHES.map((c, idx) => (
                                    <button
                                        key={idx}
                                        type="button"
                                        onClick={() => onPatch({ stroke: c, strokeWidth: c ? Math.max(2, element.strokeWidth || 2) : 0 }, true)}
                                        className={cn(
                                            'hit size-6 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110',
                                            element.stroke === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                        )}
                                        style={{ backgroundColor: c || 'transparent' }}
                                    />
                                ))}
                            </div>
                            <div className="mt-2 flex items-center justify-between gap-1 border-t border-[var(--ds-border-divider)] pt-2">
                                {[0, 2, 3, 5].map((sw) => (
                                    <button
                                        key={sw}
                                        type="button"
                                        onClick={() => onPatch({ strokeWidth: sw }, true)}
                                        className={cn(
                                            'flex-1 rounded py-1 text-[12px] font-medium',
                                            element.strokeWidth === sw ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                        )}
                                    >
                                        {sw}px
                                    </button>
                                ))}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>

                    {/* Hand-drawn sketch toggle */}
                    <Tooltip label={element.sketch ? __('Clean vector outline') : __('Hand-drawn sketch outline')} side="top">
                        <button
                            type="button"
                            onClick={() => onPatch({ sketch: !element.sketch, fontFamily: !element.sketch ? 'hand' : 'body' }, true)}
                            data-testid="shape-sketch-toggle"
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                element.sketch && 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Wand2 className="size-3.5" />
                            <span>{element.sketch ? __('Sketch') : __('Clean')}</span>
                        </button>
                    </Tooltip>

                    {/* Icon picker popover for non-line shapes */}
                    {element.shape !== 'line' && element.shape !== 'arrow' && (
                        <DropdownMenu modal={false} open={iconMenuOpen} onOpenChange={setIconMenuOpen}>
                            <Tooltip label={__('Icon')} side="top">
                                <DropdownMenuTrigger
                                    data-testid="shape-icon-picker"
                                    className={cn(
                                        'inline-flex h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                        element.icon && 'text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <Sparkles className="size-3.5" />
                                    <span>{__('Icon')}</span>
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent align="center" className="w-64 p-2">
                                <div className="mb-1.5 flex items-center justify-between">
                                    <span className="text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Shape icon')}</span>
                                    {element.icon && (
                                        <button
                                            type="button"
                                            onClick={() => { onPatch({ icon: null }, true); setIconMenuOpen(false); }}
                                            className="inline-flex items-center gap-0.5 text-[12px] text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                                        >
                                            <X className="size-3" /><span>{__('None')}</span>
                                        </button>
                                    )}
                                </div>
                                <div className="grid max-h-48 grid-cols-6 gap-1 overflow-y-auto">
                                    {ICON_ENTRIES.map(([key, entry]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            aria-label={entry.label}
                                            onClick={() => { onPatch({ icon: key }, true); setIconMenuOpen(false); }}
                                            className={cn(
                                                'grid hit size-8 place-items-center rounded-md border border-transparent text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                element.icon === key && 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]',
                                            )}
                                        >
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
                                                {entry.paths.map((d, i) => <path key={i} d={d} />)}
                                            </svg>
                                        </button>
                                    ))}
                                </div>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </>
            )}

            {/* ATOMIC ICON CONTROLS (Napkin-style direct icon swap, color & stroke weight!) */}
            {element.type === 'icon' && (
                <>
                    <DropdownMenu modal={false} open={iconMenuOpen} onOpenChange={setIconMenuOpen}>
                        <Tooltip label={__('Change icon')} side="top">
                            <DropdownMenuTrigger
                                data-testid="atom-icon-picker"
                                className="inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                            >
                                <Sparkles className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                <span>{__('Icon')}</span>
                                <ChevronDown className="size-3 shrink-0 text-[var(--ds-text-muted)]" />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="center" className="w-64 p-2">
                            <p className="mb-1.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Choose icon')}</p>
                            <div className="grid max-h-52 grid-cols-6 gap-1 overflow-y-auto">
                                {ICON_ENTRIES.map(([key, entry]) => (
                                    <button
                                        key={key}
                                        type="button"
                                        aria-label={entry.label}
                                        onClick={() => { onPatch({ icon: key }, true); setIconMenuOpen(false); }}
                                        className={cn(
                                            'grid hit size-8 place-items-center rounded-md border border-transparent text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                            element.icon === key && 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]',
                                        )}
                                    >
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
                                            {entry.paths.map((d, i) => <path key={i} d={d} />)}
                                        </svg>
                                    </button>
                                ))}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <DropdownMenu modal={false}>
                        <Tooltip label={__('Color')} side="top">
                            <DropdownMenuTrigger className="inline-flex h-7 items-center gap-1 rounded-md px-1.5 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                <span className="size-3.5 rounded-full border border-[var(--ds-border)]" style={{ backgroundColor: element.color || '#1f2328' }} />
                                <ChevronDown className="size-3" />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="center" className="w-44 p-2">
                            {renderBrandSwatchRow((c) => onPatch({ color: c }, true), element.color)}
                            <div className="grid grid-cols-5 gap-1.5">
                                {ELEMENT_COLOR_SWATCHES.filter(Boolean).map((c) => (
                                    <button
                                        key={c}
                                        type="button"
                                        onClick={() => onPatch({ color: c }, true)}
                                        className={cn('hit size-6 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110', element.color === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1')}
                                        style={{ backgroundColor: c }}
                                    />
                                ))}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </>
            )}

            {/* CONNECTOR CONTROLS */}
            {element.type === 'connector' && (
                <>
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger className="inline-flex h-7 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <Spline className="size-3.5 shrink-0" />
                            <span>
                                {element.curve === 'elbow' ? __('Elbow') : element.curve === 'straight' ? __('Straight') : __('Curved')}
                            </span>
                            <ChevronDown className="size-3 shrink-0 text-[var(--ds-text-muted)]" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="center" className="w-auto min-w-[160px]">
                            {[['curved', __('Curved')], ['elbow', __('Elbow')], ['straight', __('Straight')]].map(([k, lbl]) => (
                                <DropdownMenuItem key={k} onSelect={() => onPatch({ curve: k }, true)} className="whitespace-nowrap">
                                    <span className="whitespace-nowrap">{lbl}</span>
                                    {(element.curve || 'curved') === k && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <button
                        type="button"
                        onClick={() => onPatch({ dashed: !element.dashed }, true)}
                        className={cn('inline-flex hit h-7 items-center rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', element.dashed && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                    >
                        {__('Dashed')}
                    </button>

                    <button
                        type="button"
                        onClick={() => onPatch({ arrowEnd: element.arrowEnd === false }, true)}
                        className={cn('inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', element.arrowEnd !== false && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                    >
                        <ArrowRight className="size-3.5" />
                    </button>

                    <button
                        type="button"
                        onClick={() => onPatch({ sketch: !element.sketch }, true)}
                        className={cn('inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', element.sketch && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                    >
                        <Wand2 className="size-3.5" />
                        <span>{element.sketch ? __('Sketch') : __('Clean')}</span>
                    </button>

                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger className="inline-flex h-7 items-center gap-1 rounded-md px-1.5 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <span className="size-3.5 rounded-full border border-[var(--ds-border)]" style={{ backgroundColor: element.stroke || '#3f3f46' }} />
                            <ChevronDown className="size-3" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="center" className="w-44 p-2">
                            {renderBrandSwatchRow((c) => onPatch({ stroke: c }, true), element.stroke)}
                            <div className="grid grid-cols-5 gap-1.5">
                                {ELEMENT_COLOR_SWATCHES.filter(Boolean).map((c) => (
                                    <button
                                        key={c}
                                        type="button"
                                        onClick={() => onPatch({ stroke: c }, true)}
                                        className={cn('hit size-6 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110', element.stroke === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1')}
                                        style={{ backgroundColor: c }}
                                    />
                                ))}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </>
            )}

            {/* FREEHAND INK CONTROLS */}
            {element.type === 'freehand' && (
                <>
                    <div className="flex items-center gap-1 px-1">
                        {PEN_COLORS.map((c) => (
                            <button
                                key={c}
                                type="button"
                                onClick={() => onPatch({ stroke: c }, true)}
                                className={cn('hit size-4 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110', element.stroke === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1')}
                                style={{ backgroundColor: c }}
                            />
                        ))}
                    </div>
                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />
                    {[2, 4, 8, 18].map((sw) => (
                        <button
                            key={sw}
                            type="button"
                            onClick={() => onPatch({ strokeWidth: sw, highlighter: sw >= 14, opacity: sw >= 14 ? 0.36 : 1 }, true)}
                            className={cn('hit h-7 rounded-md px-1.5 text-[12px] font-medium text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', element.strokeWidth === sw && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                        >
                            {sw}px
                        </button>
                    ))}
                </>
            )}

            {/* TABLE CONTROLS */}
            {element.type === 'table' && (
                <>
                    <button
                        type="button"
                        onClick={() => {
                            const cols = element.rows[0]?.length || 2;
                            onPatch({ rows: [...element.rows, Array(cols).fill('')] }, true);
                        }}
                        className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <Plus className="size-3" /><span>{__('Row')}</span>
                    </button>
                    <button
                        type="button"
                        disabled={element.rows.length <= 1}
                        onClick={() => onPatch({ rows: element.rows.slice(0, -1) }, true)}
                        className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-40"
                    >
                        <Minus className="size-3" /><span>{__('Row')}</span>
                    </button>
                    <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />
                    <button
                        type="button"
                        onClick={() => onPatch({ rows: element.rows.map((r, i) => [...r, i === 0 ? `Colonne ${r.length + 1}` : '']) }, true)}
                        className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <Plus className="size-3" /><span>{__('Column')}</span>
                    </button>
                    <button
                        type="button"
                        disabled={(element.rows[0]?.length || 0) <= 1}
                        onClick={() => onPatch({ rows: element.rows.map((r) => r.slice(0, -1)) }, true)}
                        className="inline-flex hit h-7 items-center gap-1 rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-40"
                    >
                        <Minus className="size-3" /><span>{__('Column')}</span>
                    </button>
                </>
            )}

            {/* LEGACY SMART VISUAL CONTROLS */}
            {element.type === 'visual' && element.spec && (
                <>
                    <button
                        type="button"
                        onClick={onEditVisual}
                        data-testid="slide-visual-edit"
                        className="inline-flex hit h-7 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md bg-[var(--ds-brand)]/10 px-2 font-medium text-[var(--ds-brand)] hover:bg-[var(--ds-brand)]/20"
                    >
                        <SlidersHorizontal className="size-3.5 shrink-0" />
                        <span>{__('Layouts')}</span>
                    </button>
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger className="inline-flex h-7 shrink-0 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <Wand2 className="size-3.5 shrink-0" />
                            <span>{VISUAL_STYLES[element.spec.style]?.name || __('Style')}</span>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="center" className="w-56 p-1">
                            {Object.values(VISUAL_STYLES).map((st) => (
                                <DropdownMenuItem key={st.id} onSelect={() => onPatch({ spec: { ...element.spec, style: st.id } }, true)}>
                                    <span className="size-4 shrink-0 rounded border border-[var(--ds-border)]" style={{ backgroundColor: st.bg }} />
                                    <span className="flex-1 text-xs">{st.name}</span>
                                    {element.spec.style === st.id && <Check className="size-3.5 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger className="inline-flex h-7 shrink-0 items-center gap-1 whitespace-nowrap rounded-md px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                            <Palette className="size-3.5 shrink-0" />
                            <span>{__('Colors')}</span>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="center" className="w-52 p-1">
                            {Object.values(VISUAL_PALETTES).map((pal) => (
                                <DropdownMenuItem key={pal.id} onSelect={() => onPatch({ spec: { ...element.spec, palette: pal.id } }, true)}>
                                    <span className="flex items-center -space-x-1">
                                        {pal.colors.slice(0, 4).map((c, idx) => (
                                            <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                        ))}
                                    </span>
                                    <span className="flex-1 text-xs">{pal.name}</span>
                                    {element.spec.palette === pal.id && <Check className="size-3.5 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <span className="mx-0.5 h-4 w-px shrink-0 bg-[var(--ds-border-divider)]" />
                    <Tooltip label={__('Convert into free editable slide elements')} side="top">
                        <button
                            type="button"
                            onClick={onExplodeVisual}
                            data-testid="slide-visual-explode"
                            className="inline-flex hit h-7 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-2 font-medium text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]"
                        >
                            <Ungroup className="size-3.5 shrink-0 text-[var(--ds-text-secondary)]" />
                            <span>{__('Convert to free elements')}</span>
                        </button>
                    </Tooltip>
                    <DropdownMenu modal={false}>
                        <Tooltip label={__('Export')} side="top">
                            <DropdownMenuTrigger aria-label={__('Export')} className="grid size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                <Download className="size-3.5" />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="center" className="w-auto min-w-[220px]">
                            <DropdownMenuItem onSelect={() => exportVisualAsSvg(element.spec, { filename: element.spec.title })} className="whitespace-nowrap">
                                <Layers className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download SVG')}</span>
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => exportVisualAsPng(element.spec, { scale: 2, filename: element.spec.title })} className="whitespace-nowrap">
                                <ImageDown className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Download PNG (HD 2×)')}</span>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </>
            )}

            <span className="mx-0.5 h-4 w-px bg-[var(--ds-border-divider)]" />

            {/* Compact More / Layer + Copy (strictly single-line menu items, zero wrap!) */}
            <DropdownMenu modal={false}>
                <Tooltip label={__('More actions')} side="top">
                    <DropdownMenuTrigger aria-label={__('More actions')} className={btn()}>
                        <MoreHorizontal className="size-3.5" />
                    </DropdownMenuTrigger>
                </Tooltip>
                <DropdownMenuContent align="end" className="w-auto min-w-[240px]">
                    <DropdownMenuItem onSelect={onBringForward} className="whitespace-nowrap">
                        <ArrowUp className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Bring forward')}</span>
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={onSendBackward} className="whitespace-nowrap">
                        <ArrowDown className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Send backward')}</span>
                    </DropdownMenuItem>
                    {onCopy && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={onCopy} className="whitespace-nowrap">
                                <Copy className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Copy')}</span>
                                <Keys keys={keysOf('Ctrl', 'C')} className="ml-auto pl-5 text-[var(--ds-text-muted)]" />
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            <Tooltip label={__('Duplicate')} shortcut={keysOf('Ctrl', 'D')} side="top">
                <button type="button" aria-label={__('Duplicate')} onClick={onDuplicate} className={btn()}>
                    <Copy className="size-3.5" />
                </button>
            </Tooltip>
            <Tooltip label={__('Delete')} side="top">
                <button
                    type="button"
                    aria-label={__('Delete')}
                    onClick={onDelete}
                    className="grid hit size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]"
                >
                    <Trash2 className="size-3.5" />
                </button>
            </Tooltip>
        </div>
    );
}
