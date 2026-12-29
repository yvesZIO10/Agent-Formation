import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconArrowDown as ArrowDown, IconArrowRight as ArrowRight, IconArrowUp as ArrowUp, IconCheck as Check, IconChevronDown as ChevronDown, IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconCircle as Circle, IconCopy as Copy, IconDiamond as Diamond, IconFileDownload as FileDown, IconLayoutGrid as Grid2x2, IconHighlight as Highlighter, IconPhoto as ImageIcon, IconPhotoPlus as ImagePlus, IconLayoutGrid as LayoutGrid, IconLink as Link2, IconArrowsMaximize as Maximize2, IconMessage as MessageSquare, IconMinus as Minus, IconDeviceDesktop as Monitor, IconDots as MoreHorizontal, IconPalette as Palette, IconPencil as PenTool, IconPlayerPlay as Play, IconPlus as Plus, IconRectangle as RectangleHorizontal, IconArrowForwardUp as Redo2, IconRepeat as Repeat, IconRotate as RotateCcw, IconLayoutRows as Rows3, IconShare as Share, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconSquare as Square, IconNote as StickyNote, IconTable as TableIcon, IconTrash as Trash2, IconTypography as Type, IconArrowBackUp as Undo2, IconUpload as Upload, IconWand as Wand2, IconX as X, IconBolt as Zap, IconZoomIn as ZoomIn, IconZoomOut as ZoomOut, IconPresentation as PresentationIcon } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../base/translate';
import { cn, keysOf } from '../product/lib/ui.js';
import { downloadPptx } from './export-files.js';
import { Keys } from '../product/ui/keys';
import { Button } from '../product/ui/button';
import { Dialog, DialogContent } from '../product/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../product/ui/dropdown-menu';
import { Input, Label } from '../product/ui/input';
import { Tooltip } from '../product/ui/tooltip';
import { SlideCanvas } from './SlideCanvas.jsx';
import { renderSlidePrintHtml } from './slide-print.js';
import { CanvasSelectionToolbar } from './CanvasSelectionToolbar.jsx';
import { CanvasZoomControl } from './CanvasZoomControl.jsx';
import {
    alignElements,
    cloneElementsForPaste,
    distributeElements,
    fitElementsIntoBox,
    getCanvasClipboard,
    mergeElements,
    setCanvasClipboard,
    ungroupElements,
} from './scene-geometry.js';
import { VisualStudioView } from './visuals/VisualStudioView.jsx';
import { explodeVisualToSlideElements } from './visuals/visual-layouts.js';
import { applyBrandKitToElements, isDarkBrandKitSnapshot } from './visuals/visual-brand-kit.js';
import { ensureBrandFontsLoaded } from './visuals/brand-fonts.js';
import { host } from './host.js';
import { layerElement } from '../product/ui/layer.js';
import {
    ALL_LAYOUT_KEYS,
    SLIDE_BG_SWATCHES,
    SLIDE_H,
    SLIDE_THEMES,
    SLIDE_W,
    STARTER_LAYOUT_KEYS,
    applyLayoutToSlide,
    createImageElement,
    createShapeElement,
    createSlideFromLayout,
    inheritLook,
    createTableElement,
    createTextElement,
    createVisualElement,
    duplicateSlide,
    getTheme,
    makeId,
    parseDeck,
    serializeDeck,
    stripHtmlTags,
} from './slide-deck.js';
import { joinSlides, splitSlides } from './slide-split.js';

export { joinSlides, splitSlides, parseDeck, serializeDeck };

const LAYOUT_LABELS = () => ({
    title: __('Title'),
    'title-body': __('Title + body'),
    bullets: __('Bullets'),
    'two-columns': __('Two columns'),
    'image-caption': __('Image + caption'),
    blank: __('Blank'),
});

/** Crisp miniature wireframe preview for Claude Slides' 6 layouts (used in empty state & Add/Transform layout popover). */
function LayoutPreviewCard({ layout, large = false }) {
    return (
        <div className={cn(
            'relative aspect-video w-full overflow-hidden rounded-[6px] bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]',
            large ? 'p-3.5' : 'p-1.5',
        )}>
            {layout === 'title' && (
                <div className="flex h-full flex-col justify-center">
                    <div className={cn('font-bold leading-tight text-[var(--ds-text-primary)]', large ? '[font-size:11px]' : '[font-size:5.5px]')}>
                        {large ? __('Presentation title') : __('Title')}
                    </div>
                    <div className={cn('mt-0.5 text-[var(--ds-text-muted)]', large ? '[font-size:6.5px]' : '[font-size:3.5px]')}>
                        {large ? __('A one-line subtitle for the presentation.') : __('Subtitle text here')}
                    </div>
                </div>
            )}
            {layout === 'title-body' && (
                <div className="flex h-full flex-col gap-1">
                    <div className={cn('font-bold text-[var(--ds-text-primary)]', large ? '[font-size:9px]' : '[font-size:4.5px]')}>{__('Heading')}</div>
                    <div className="grid gap-[2px] pt-0.5">
                        <span className="h-[2.5px] w-11/12 rounded-full bg-[var(--ds-border-strong)]" />
                        <span className="h-[2.5px] w-9/12 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                        <span className="h-[2.5px] w-10/12 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                    </div>
                </div>
            )}
            {layout === 'bullets' && (
                <div className="flex h-full flex-col">
                    <div className={cn('font-bold text-[var(--ds-text-primary)]', large ? '[font-size:9.5px]' : '[font-size:4.5px]')}>
                        {__('Key points')}
                    </div>
                    <div className={cn('mt-1.5 grid', large ? 'gap-1' : 'gap-[2px]')}>
                        {[__('First point'), __('Second point'), __('Third point')].map((txt, idx) => (
                            <div key={idx} className="flex items-center gap-1">
                                <span className={cn('shrink-0 rounded-full bg-[var(--ds-text-secondary)]', large ? 'size-[3px]' : 'size-[2px]')} />
                                {large ? (
                                    <span className="truncate [font-size:6px] text-[var(--ds-text-secondary)]">{txt}</span>
                                ) : (
                                    <span className="h-[2px] w-8/12 rounded-full bg-[var(--ds-border-strong)]" />
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            )}
            {layout === 'two-columns' && (
                <div className="flex h-full flex-col gap-1">
                    <div className={cn('font-bold text-[var(--ds-text-primary)]', large ? '[font-size:9px]' : '[font-size:4.5px]')}>{__('Heading')}</div>
                    <div className="grid flex-1 grid-cols-2 gap-1.5 pt-0.5">
                        <div className="grid content-start gap-[2px]">
                            <span className="h-[2px] w-full rounded-full bg-[var(--ds-border-strong)]" />
                            <span className="h-[2px] w-4/5 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                            <span className="h-[2px] w-11/12 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                        </div>
                        <div className="grid content-start gap-[2px]">
                            <span className="h-[2px] w-full rounded-full bg-[var(--ds-border-strong)]" />
                            <span className="h-[2px] w-3/4 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                            <span className="h-[2px] w-10/12 rounded-full bg-[var(--ds-fill-ghost-selected)]" />
                        </div>
                    </div>
                </div>
            )}
            {layout === 'image-caption' && (
                <div className="flex h-full flex-col items-center justify-center gap-1">
                    <div className={cn('w-7/12 flex-1 rounded-[3px] bg-[var(--ds-fill-ghost-selected)]', large ? 'my-0.5' : '')} />
                    <div className={cn('text-center text-[var(--ds-text-muted)]', large ? '[font-size:5.5px]' : '[font-size:3px]')}>
                        {large ? __('Caption for the image') : __('Caption')}
                    </div>
                </div>
            )}
            {layout === 'blank' && <div className="h-full w-full" />}
        </div>
    );
}

/** Normalize either a content string, a deck object, or legacy string[] into a Deck object. */
function resolveDeckInput(input) {
    if (input && typeof input === 'object' && !Array.isArray(input) && Array.isArray(input.slides)) {
        return input;
    }
    if (Array.isArray(input)) {
        return parseDeck(joinSlides(input));
    }
    return parseDeck(String(input || ''));
}

/** Fullscreen or in-window 16:9 theater presenter: arrows, space, click, Home/End, N for notes, Escape exits. */
export function Presenter({ content, slides: legacySlides, start = 0, fullscreen = true, onClose }) {
    const deck = useMemo(() => resolveDeckInput(content !== undefined ? content : legacySlides), [content, legacySlides]);
    const total = deck.slides.length;
    const [index, setIndex] = useState(() => Math.max(0, Math.min(start, Math.max(0, total - 1))));
    const [showNotes, setShowNotes] = useState(false);
    // Where our styles apply. Chosen once: in full screen, `layerElement` answers this very element.
    const [page] = useState(layerElement);
    const ref = useRef(null);
    const close = useRef(onClose);
    close.current = onClose;
    const last = Math.max(0, total - 1);

    useEffect(() => {
        const leaveNow = () => close.current?.();
        const el = ref.current;
        if (fullscreen) {
            el?.requestFullscreen?.().catch(() => {});
        }
        const onFs = () => {
            if (fullscreen && !document.fullscreenElement) {
                leaveNow();
            }
        };
        const onKey = (e) => {
            if (['ArrowRight', 'ArrowDown', 'PageDown', ' ', 'Enter'].includes(e.key)) {
                setIndex((i) => Math.min(last, i + 1));
            } else if (['ArrowLeft', 'ArrowUp', 'PageUp', 'Backspace'].includes(e.key)) {
                setIndex((i) => Math.max(0, i - 1));
            } else if (e.key === 'Home') {
                setIndex(0);
            } else if (e.key === 'End') {
                setIndex(last);
            } else if (e.key.toLowerCase() === 'n') {
                setShowNotes((v) => !v);
            } else if (e.key === 'Escape') {
                leaveNow();
            } else {
                return;
            }
            e.preventDefault();
        };
        document.addEventListener('fullscreenchange', onFs);
        window.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('fullscreenchange', onFs);
            window.removeEventListener('keydown', onKey);
            if (fullscreen && document.fullscreenElement) {
                document.exitFullscreen().catch(() => {});
            }
        };
    }, [last, fullscreen]);

    const current = deck.slides[index];

    return createPortal(
        <div
            ref={ref}
            data-theme="dark"
            className="fixed inset-0 z-[70] flex flex-col items-center justify-center bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]"
            data-testid="slides-presenter"
            onClick={(e) => {
                if (e.target === e.currentTarget || e.target.closest('[data-presenter-stage]')) {
                    setIndex((i) => Math.min(last, i + 1));
                }
            }}
        >
            <div data-presenter-stage className="w-[min(100vw,177.78vh)] shadow-[var(--ds-shadow-popover)]">
                {current ? (
                    <SlideCanvas slide={current} themeId={deck.theme} readOnly />
                ) : (
                    <div className="flex aspect-video w-full items-center justify-center bg-[var(--ds-surface-1)] text-sm text-[var(--ds-text-muted)]">
                        {__('No slides yet.')}
                    </div>
                )}
            </div>

            {showNotes && current?.notes && (
                <div className="absolute inset-x-6 bottom-16 mx-auto max-w-2xl rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] px-4 py-3 text-sm text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]">
                    <p className="mb-1 text-[12px] font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">{__('Speaker notes')}</p>
                    <p className="whitespace-pre-wrap leading-relaxed">{current.notes}</p>
                </div>
            )}

            <div className="group absolute inset-x-0 bottom-0 flex justify-center p-4" onClick={(e) => e.stopPropagation()}>
                <div className="flex items-center gap-1 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1 text-[var(--ds-text-primary)] opacity-0 shadow-[var(--ds-shadow-popover)] transition-opacity duration-200 group-hover:opacity-100 focus-within:opacity-100">
                    <button
                        type="button"
                        aria-label={__('Previous slide')}
                        disabled={index === 0}
                        onClick={() => setIndex((i) => Math.max(0, i - 1))}
                        className="grid hit size-8 place-items-center rounded-lg hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-40"
                    >
                        <ChevronLeft className="size-4" />
                    </button>
                    <span className="px-2 text-xs tabular-nums">{total ? `${index + 1} / ${total}` : '0 / 0'}</span>
                    <button
                        type="button"
                        aria-label={__('Next slide')}
                        disabled={index >= last}
                        onClick={() => setIndex((i) => Math.min(last, i + 1))}
                        className="grid hit size-8 place-items-center rounded-lg hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-40"
                    >
                        <ChevronRight className="size-4" />
                    </button>
                    {current?.notes && (
                        <button
                            type="button"
                            aria-label={__('Speaker notes')}
                            onClick={() => setShowNotes((v) => !v)}
                            className={cn('grid hit size-8 place-items-center rounded-lg hover:bg-[var(--ds-fill-ghost-hover)]', showNotes && 'bg-[var(--ds-fill-ghost-selected)]')}
                        >
                            <StickyNote className="size-4" />
                        </button>
                    )}
                    <button
                        type="button"
                        aria-label={__('Close')}
                        onClick={onClose}
                        className="grid hit size-8 place-items-center rounded-lg hover:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            </div>
        </div>,
        page,
    );
}

/** Export every slide on its own 1280×720 landscape PDF page via browser print. */
export function printSlides(input) {
    if (typeof input !== 'string' && !Array.isArray(input) && !Array.isArray(input?.slides)) return;
    const deck = resolveDeckInput(input);
    if (!deck.slides.length) return;
    const host = document.createElement('div');
    host.className = 'slides-print';
    document.body.appendChild(host);
    document.body.classList.add('printing-slides');
    const mode = document.documentElement.dataset.mode;
    document.documentElement.dataset.mode = 'light';
    const done = () => {
        window.removeEventListener('afterprint', done);
        document.body.classList.remove('printing-slides');
        if (mode === undefined) {
            delete document.documentElement.dataset.mode;
        } else {
            document.documentElement.dataset.mode = mode;
        }
        host.remove();
    };
    window.addEventListener('afterprint', done);
    host.innerHTML = deck.slides.map((s) => renderSlidePrintHtml(s, deck.theme)).join('');
    const images = [...host.querySelectorAll('img')].map((img) => (
        img.complete ? null : new Promise((r) => { img.onload = r; img.onerror = r; })
    ));
    Promise.all(images).then(() => window.print());
}

/** Reading mode: clean numbered 16:9 slides overview using the exact same SlideCanvas renderer. */
export function SlidesView({ content, onPresentSlide = null }) {
    const deck = useMemo(() => resolveDeckInput(content), [content]);
    if (!deck.slides.length) {
        return (
            <div className="flex flex-col items-center justify-center px-6 py-16 text-center text-sm text-[var(--ds-text-muted)]" data-testid="canvas-slides">
                {__('No slides yet.')}
            </div>
        );
    }
    return (
        <div className="mx-auto flex max-w-[960px] flex-col gap-6 px-4 py-6 sm:px-8" data-testid="canvas-slides">
            {deck.slides.map((slide, i) => (
                <div key={slide.id || i} className="group flex items-start gap-3">
                    <span className="w-6 shrink-0 pt-1.5 text-right text-xs tabular-nums text-[var(--ds-text-muted)]">{i + 1}</span>
                    <div className="relative flex-1 overflow-hidden rounded-[var(--ds-radius-card)] border border-[var(--ds-border-tile)]">
                        <SlideCanvas slide={slide} themeId={deck.theme} readOnly />
                        {onPresentSlide && (
                            <button
                                type="button"
                                onClick={() => onPresentSlide(i)}
                                className="absolute right-3 top-3 inline-flex hit h-7 items-center gap-1 rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-popover)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] opacity-0 shadow-[var(--ds-shadow-tile-more)] transition-opacity group-hover:opacity-100"
                            >
                                <Play className="size-3" />{__('Present')}
                            </button>
                        )}
                    </div>
                </div>
            ))}
        </div>
    );
}

/**
 * Claude Slides–inspired true 16:9 Presentation Studio Editor:
 * - Empty state ("Nothing here yet / Choose a first slide.") with 4 starter templates
 * - True 16:9 coordinate canvas with drag, 8-handle resize, smart snap guides, inline TipTap text boxes, images, shapes & tables
 * - Top bar: View (Filmstrip / Grid / Speaker notes / Alignment grid), + Add slide, Undo/Redo, Present, Theme & Style
 * - Bottom 6-layout switcher strip + floating insert dock (Text, Image, Table, Shape, Ask AI)
 */
export function SlidesEditor({
    content,
    onChange,
    onSave = null,
    workspaceId = null,
    docKey = 'slides',
    visualBoards = null,
    onSaveVisualBoards = null,
    assist = null,
    onComment = null,
    comments = null,
    onOpenComment = null,
    onUploadImage = null,
    onToggleAi = null,
    aiOpen = false,
    onPresent = null,
    onExportPdf = null,
    title = '',
    onOpenComments = null,
    commentsOpen = false,
    commentsCount = 0,
    onShare = null,
    shareCount = 0,
    viewMenuExtra = null,
    keepRef = null,
    // A presentation several people change at once (`openSharedDeck` of `shared-deck.js`): read and written there, not in
    // `content`. Its files are made by the project.
    live = null,
}) {
    const [deck, setDeck] = useState(() => (live ? live.read() : parseDeck(content)));
    const liveBase = useRef(deck);
    // `keepRef`: what stays when the editor is opened again on another state of the same presentation: the slide shown
    // and, after a change of the assistant (`undoable`), the slides before it, for Undo.
    const [kept] = useState(() => keepRef?.current || {});
    const [activeIndex, setActiveIndex] = useState(() => Math.max(0, Math.min(kept.index ?? 0, deck.slides.length - 1)));
    const [selectedIds, setSelectedIds] = useState([]);
    const [editingId, setEditingId] = useState(null);
    const [activeEditor, setActiveEditor] = useState(null);
    const [activeTool, setActiveTool] = useState('select'); // 'select' | 'pen' | 'highlighter'
    const [penSettings, setPenSettings] = useState({ stroke: '#1f2328', strokeWidth: 3.5, highlighter: false });
    const [viewMode, setViewMode] = useState('filmstrip'); // 'filmstrip' | 'grid'
    const [showNotes, setShowNotes] = useState(false);
    const [showGrid, setShowGrid] = useState(false);
    const [dragSlideIdx, setDragSlideIdx] = useState(null);
    const [dropSlideIdx, setDropSlideIdx] = useState(null);
    const [localPresent, setLocalPresent] = useState(null); // { start, fullscreen } | null
    const [imageUrlDialogOpen, setImageUrlDialogOpen] = useState(false);
    const [imageUrlInput, setImageUrlInput] = useState('');
    const [layoutMenuOpen, setLayoutMenuOpen] = useState(false);
    const [layoutMenuMode, setLayoutMenuMode] = useState('add'); // 'add' | 'transform'
    const [slideMenuId, setSlideMenuId] = useState(null);
    const [visualStudio, setVisualStudio] = useState(null); // { initialText, initialSpec, targetElementId, autoGenerate } | null

    // Undo / Redo history stack for deck mutations
    const historyRef = useRef(null);
    historyRef.current ??= { past: kept.undoable && kept.deck ? [...kept.past.slice(-49), kept.deck] : [], future: [] };
    const [histFlags, setHistFlags] = useState({ canUndo: historyRef.current.past.length > 0, canRedo: false });

    const deckRef = useRef(deck);
    deckRef.current = deck;
    const activeIndexRef = useRef(activeIndex);
    activeIndexRef.current = activeIndex;
    useEffect(() => {
        if (keepRef) keepRef.current = { deck, index: activeIndex, past: historyRef.current.past, undoable: false };
    }, [keepRef, deck, activeIndex]);
    const onChangeRef = useRef(onChange);
    onChangeRef.current = onChange;
    const onSaveRef = useRef(onSave);
    onSaveRef.current = onSave;

    const editorRootRef = useRef(null);
    const stageHostRef = useRef(null);
    const [stageSize, setStageSize] = useState({ w: 800, h: 450 });
    const [stageZoom, setStageZoom] = useState(null); // null = Fit to screen (100%), or 0.4..3.0 multiplier
    const dockFileInputRef = useRef(null);
    const replaceTargetIdRef = useRef(null);

    const effectiveZoom = stageZoom ?? 1;
    const stepStageZoom = useCallback((delta) => {
        setStageZoom((prev) => {
            const next = Math.round(Math.max(0.4, Math.min(3, (prev ?? 1) + delta)) * 100) / 100;
            return Math.abs(next - 1) < 0.01 ? null : next;
        });
    }, []);
    const resetStageZoom = useCallback(() => setStageZoom(null), []);

    const layoutLabels = useMemo(() => LAYOUT_LABELS(), []);
    const { brandTheme, configure } = host.useBrandKit();
    useEffect(() => {
        if (brandTheme) ensureBrandFontsLoaded(brandTheme);
    }, [brandTheme]);

    const activeSlide = deck.slides[activeIndex] || null;
    const selectedElements = useMemo(() => {
        if (!activeSlide || selectedIds.length === 0) return [];
        const set = new Set(selectedIds);
        return (activeSlide.elements || []).filter((el) => set.has(el.id));
    }, [activeSlide, selectedIds]);
    const selectedElement = selectedElements.length === 1 ? selectedElements[0] : null;

    const studioOpen = Boolean(visualStudio);

    // Fit the 16:9 slide stage cleanly inside the available viewport (stable base for Fit & Zoom)
    useLayoutEffect(() => {
        if (studioOpen) return undefined;
        const host = stageHostRef.current;
        if (!host) return undefined;
        const measure = () => {
            const cw = host.clientWidth;
            const ch = host.clientHeight;
            if (cw <= 0 || ch <= 0) return;
            const availW = Math.max(240, cw - 32);
            const availH = Math.max(150, ch - 20);
            const w = Math.min(availW, availH * (SLIDE_W / SLIDE_H));
            const h = w * (SLIDE_H / SLIDE_W);
            setStageSize({ w: Math.floor(w), h: Math.floor(h) });
        };
        measure();
        const raf = requestAnimationFrame(measure);
        const ro = new ResizeObserver(measure);
        ro.observe(host);
        return () => {
            cancelAnimationFrame(raf);
            ro.disconnect();
        };
    }, [viewMode, showNotes, deck.slides.length, studioOpen]);

    // Ctrl + Mouse Wheel (and trackpad pinch) smooth zoom anywhere over the Presentation workspace
    useEffect(() => {
        if (studioOpen || viewMode === 'grid') return undefined;
        const onWheel = (e) => {
            if (!e.ctrlKey && !e.metaKey) return;
            const root = editorRootRef.current;
            if (!root || !root.contains(e.target)) return;
            e.preventDefault();
            e.stopPropagation();
            const dir = e.deltaY < 0 ? 1 : -1;
            const step = Math.abs(e.deltaY) < 25 ? 0.06 : 0.12;
            stepStageZoom(dir * step);
        };
        window.addEventListener('wheel', onWheel, { passive: false, capture: true });
        return () => window.removeEventListener('wheel', onWheel, { capture: true });
    }, [studioOpen, viewMode, stepStageZoom]);

    useEffect(() => live?.subscribe(() => {
        const next = live.read();
        const shown = deckRef.current.slides[activeIndexRef.current]?.id;
        const at = next.slides.findIndex((s) => s.id === shown);
        liveBase.current = next;
        deckRef.current = next;
        setDeck(next);
        setActiveIndex((i) => (at >= 0 ? at : Math.max(0, Math.min(i, next.slides.length - 1))));
        setHistFlags(live.flags());
    }), [live]);

    const syncHistFlags = () => {
        setHistFlags({
            canUndo: historyRef.current.past.length > 0,
            canRedo: historyRef.current.future.length > 0,
        });
    };

    const commitDeck = useCallback((nextDeck, { recordHistory = true } = {}) => {
        if (live) {
            deckRef.current = nextDeck;
            setDeck(nextDeck);
            live.write(nextDeck, liveBase.current);
            return;
        }
        if (recordHistory) {
            historyRef.current.past = [...historyRef.current.past.slice(-49), deckRef.current];
            historyRef.current.future = [];
            syncHistFlags();
        }
        deckRef.current = nextDeck;
        setDeck(nextDeck);
        onChangeRef.current?.(serializeDeck(nextDeck));
    }, [live]);

    const applyBrandKitToSlide = useCallback((allSlides = false) => {
        if (!brandTheme) return;
        ensureBrandFontsLoaded(brandTheme);
        const cur = deckRef.current;
        const brandBg = brandTheme.background && brandTheme.background.toLowerCase() !== '#ffffff'
            ? brandTheme.background
            : null;
        const nextTheme = isDarkBrandKitSnapshot(brandTheme) ? 'dark' : cur.theme;
        const styleForBrand = {
            id: isDarkBrandKitSnapshot(brandTheme) ? 'dark' : 'clean',
            bg: brandBg || getTheme(nextTheme).bg,
            cardBg: brandTheme.surface || (isDarkBrandKitSnapshot(brandTheme) ? '#1e2028' : '#ffffff'),
        };
        const styleOne = (slide) => ({
            ...slide,
            ...(brandBg ? { bg: brandBg } : {}),
            elements: applyBrandKitToElements(slide.elements || [], brandTheme, styleForBrand),
        });
        if (allSlides) {
            commitDeck({ ...cur, theme: nextTheme, slides: cur.slides.map(styleOne) });
            toast.success(__('Brand Kit applied to presentation'));
        } else {
            const idx = activeIndexRef.current;
            const nextSlides = cur.slides.map((s, i) => (i === idx ? styleOne(s) : s));
            commitDeck({ ...cur, theme: nextTheme, slides: nextSlides });
            toast.success(__('Brand Kit applied to slide'));
        }
    }, [brandTheme, commitDeck]);

    const updateDeckLive = useCallback((nextDeck) => {
        deckRef.current = nextDeck;
        setDeck(nextDeck);
    }, []);

    const undo = useCallback(() => {
        if (live) return live.undo();
        const { past, future } = historyRef.current;
        if (!past.length) return;
        const previous = past[past.length - 1];
        historyRef.current.past = past.slice(0, -1);
        historyRef.current.future = [deckRef.current, ...future.slice(0, 49)];
        syncHistFlags();
        deckRef.current = previous;
        setDeck(previous);
        setActiveIndex((i) => Math.max(0, Math.min(i, Math.max(0, previous.slides.length - 1))));
        setSelectedIds([]);
        setEditingId(null);
        onChangeRef.current?.(serializeDeck(previous));
    }, [live]);

    const redo = useCallback(() => {
        if (live) return live.redo();
        const { past, future } = historyRef.current;
        if (!future.length) return;
        const next = future[0];
        historyRef.current.future = future.slice(1);
        historyRef.current.past = [...past.slice(-49), deckRef.current];
        syncHistFlags();
        deckRef.current = next;
        setDeck(next);
        setActiveIndex((i) => Math.max(0, Math.min(i, Math.max(0, next.slides.length - 1))));
        setSelectedIds([]);
        setEditingId(null);
        onChangeRef.current?.(serializeDeck(next));
    }, [live]);

    const selectSlide = (idx) => {
        setActiveIndex(idx);
        setSelectedIds([]);
        setEditingId(null);
    };

    const addSlideWithLayout = (layout = 'title-body', insertAfter = activeIndexRef.current) => {
        const cur = deckRef.current;
        const slide = inheritLook(createSlideFromLayout(layout), cur.slides);
        const at = cur.slides.length === 0 ? 0 : Math.min(cur.slides.length, insertAfter + 1);
        const nextSlides = [...cur.slides.slice(0, at), slide, ...cur.slides.slice(at)];
        commitDeck({ ...cur, slides: nextSlides });
        setActiveIndex(at);
        setSelectedIds([]);
        setEditingId(null);
    };

    const duplicateSlideAt = (idx) => {
        const cur = deckRef.current;
        const target = cur.slides[idx];
        if (!target) return;
        const copy = duplicateSlide(target);
        const nextSlides = [...cur.slides.slice(0, idx + 1), copy, ...cur.slides.slice(idx + 1)];
        commitDeck({ ...cur, slides: nextSlides });
        setActiveIndex(idx + 1);
        setSelectedIds([]);
        setEditingId(null);
    };

    const deleteSlideAt = (idx) => {
        const cur = deckRef.current;
        const nextSlides = cur.slides.filter((_, i) => i !== idx);
        commitDeck({ ...cur, slides: nextSlides });
        setActiveIndex((prev) => Math.max(0, Math.min(prev > idx ? prev - 1 : prev, Math.max(0, nextSlides.length - 1))));
        setSelectedIds([]);
        setEditingId(null);
    };

    const moveSlide = (fromIdx, toIdx) => {
        const cur = deckRef.current;
        if (fromIdx === toIdx || fromIdx < 0 || toIdx < 0 || fromIdx >= cur.slides.length || toIdx >= cur.slides.length) {
            return;
        }
        const nextSlides = [...cur.slides];
        const [moved] = nextSlides.splice(fromIdx, 1);
        nextSlides.splice(toIdx, 0, moved);
        commitDeck({ ...cur, slides: nextSlides });
        setActiveIndex(toIdx);
    };

    const updateActiveSlide = useCallback((updater, { commit = true, recordHistory = true } = {}) => {
        const cur = deckRef.current;
        const idx = activeIndexRef.current;
        const slide = cur.slides[idx];
        if (!slide) return;
        const updatedSlide = typeof updater === 'function' ? updater(slide) : { ...slide, ...updater };
        const nextDeck = {
            ...cur,
            slides: cur.slides.map((s, i) => (i === idx ? updatedSlide : s)),
        };
        if (commit) {
            commitDeck(nextDeck, { recordHistory });
        } else {
            updateDeckLive(nextDeck);
        }
    }, [commitDeck, updateDeckLive]);

    const handleChangeSlideElements = useCallback((nextElements, { commit = true, recordHistory = true, from = null } = {}) => {
        updateActiveSlide((slide) => ({
            ...slide,
            elements: from ? mergeElements(slide.elements, from, nextElements) : nextElements,
        }), { commit, recordHistory });
    }, [updateActiveSlide]);

    const handleUpdateElement = useCallback((elementId, patch, commit = false) => {
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.map((el) => (el.id === elementId ? { ...el, ...patch } : el)),
        }), { commit, recordHistory: commit });
    }, [updateActiveSlide]);

    const handleCommitElement = useCallback((elementId, patch) => {
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.map((el) => (el.id === elementId ? { ...el, ...patch } : el)),
        }), { commit: true, recordHistory: true });
    }, [updateActiveSlide]);

    const handlePatchMany = useCallback((mapper) => {
        if (!selectedIds.length) return;
        const set = new Set(selectedIds);
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.map((el) => {
                if (!set.has(el.id)) return el;
                const patch = mapper(el);
                return patch ? { ...el, ...patch } : el;
            }),
        }));
    }, [selectedIds, updateActiveSlide]);

    const insertElement = (el, { editImmediately = false } = {}) => {
        const curSlide = deckRef.current.slides[activeIndexRef.current];
        if (!curSlide) return;
        const maxZ = curSlide.elements.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const placed = { ...el, zIndex: maxZ + 1 };
        updateActiveSlide((slide) => ({
            ...slide,
            elements: [...slide.elements, placed],
        }));
        setActiveTool('select');
        setSelectedIds([placed.id]);
        setEditingId(editImmediately ? placed.id : null);
    };

    const handleInsertTextBox = () => {
        const offset = ((activeSlide?.elements?.length || 0) % 5) * 24;
        insertElement(createTextElement({
            x: 160 + offset,
            y: 220 + offset,
            w: 520,
            h: 110,
            fontSize: 26,
            placeholder: __('Type text…'),
        }), { editImmediately: true });
    };

    const handleInsertShape = (shapeKind, extra = {}) => {
        const theme = getTheme(deckRef.current.theme);
        const isDark = theme.id === 'dark';
        const isLine = shapeKind === 'line' || shapeKind === 'arrow';
        const offset = ((activeSlide?.elements?.length || 0) % 5) * 20;
        insertElement(createShapeElement(shapeKind, {
            x: (isLine ? 320 : 480) + offset,
            y: (isLine ? 340 : 230) + offset,
            fill: isLine ? 'transparent' : (extra.sketch ? (isDark ? theme.surface : '#ffffff') : `${theme.accent}22`),
            stroke: extra.sketch ? (isDark ? theme.text : '#1f2328') : theme.accent,
            ...extra,
        }));
    };

    const handleInsertTable = () => {
        insertElement(createTableElement(3, 3));
    };

    const openVisualStudioForSlide = ({ text = '', spec = null, targetElementId = null, autoGenerate = false } = {}) => {
        setVisualStudio({
            initialText: String(text || '').trim(),
            initialSpec: spec,
            targetElementId,
            autoGenerate: Boolean(autoGenerate && String(text || '').trim()),
        });
    };

    /** Insert editable visual elements from Atelier Visuel onto the active (or a new) slide, grouped by default! */
    const handleInsertFromVisualStudio = ({ elements: rawElements = [], spec = null, asNewSlide = false } = {}) => {
        if (!rawElements.length) {
            setVisualStudio(null);
            return;
        }
        const curSlide = deckRef.current.slides[activeIndexRef.current];
        // SlideCanvas adapts light diagrams non-destructively at render time on dark slides,
        // preserving canonical colors so switching Minimal clair <-> Nuit ardoise stays 100% lossless!
        const adaptElementsForSlide = (placed) => placed;

        const groupId = makeId('grp');
        const targetBox = { x: 76, y: 44, w: SLIDE_W - 152, h: SLIDE_H - 88 };

        // Editing a legacy `visual` element -> replace it directly with native grouped DesignCanvas elements!
        if (visualStudio?.targetElementId && curSlide) {
            const targetEl = curSlide.elements.find((e) => e.id === visualStudio.targetElementId);
            const box = targetEl ? { x: targetEl.x, y: targetEl.y, w: targetEl.w, h: targetEl.h } : targetBox;
            const maxZ = curSlide.elements.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
            const placed = adaptElementsForSlide(fitElementsIntoBox(rawElements, box, {
                makeIdFn: makeId,
                maxZ,
                groupId,
            }));

            updateActiveSlide((slide) => ({
                ...slide,
                elements: [
                    ...slide.elements.filter((e) => e.id !== visualStudio.targetElementId),
                    ...placed,
                ],
            }));
            setSelectedIds(placed.map((p) => p.id));
            setEditingId(null);
            setVisualStudio(null);
            toast.success(__('Visual updated on slide.'));
            return;
        }

        if (asNewSlide || deckRef.current.slides.length === 0) {
            const cur = deckRef.current;
            const placed = adaptElementsForSlide(fitElementsIntoBox(rawElements, targetBox, {
                makeIdFn: makeId,
                maxZ: 1,
                groupId,
            }));
            const newSlide = {
                ...createSlideFromLayout('blank'),
                elements: placed,
            };
            const at = cur.slides.length === 0 ? 0 : Math.min(cur.slides.length, activeIndexRef.current + 1);
            const nextSlides = [...cur.slides.slice(0, at), newSlide, ...cur.slides.slice(at)];
            commitDeck({ ...cur, slides: nextSlides });
            setActiveIndex(at);
            setSelectedIds(placed.map((p) => p.id));
            setEditingId(null);
            setVisualStudio(null);
            toast.success(__('Visual added as a new slide.'));
            return;
        }

        const maxZ = (curSlide?.elements || []).reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const placed = adaptElementsForSlide(fitElementsIntoBox(rawElements, targetBox, {
            makeIdFn: makeId,
            maxZ,
            groupId,
        }));

        updateActiveSlide((slide) => ({
            ...slide,
            elements: [...slide.elements, ...placed],
        }));
        setSelectedIds(placed.map((p) => p.id));
        setEditingId(null);
        setVisualStudio(null);
        toast.success(__('Editable visual inserted (grouped).'));
    };

    const handleExplodeSelectedVisual = () => {
        if (!selectedElement || selectedElement.type !== 'visual' || !selectedElement.spec) return;
        const grp = makeId('grp');
        const exploded = explodeVisualToSlideElements(
            selectedElement.spec,
            { x: selectedElement.x, y: selectedElement.y, w: selectedElement.w, h: selectedElement.h },
            selectedElement.zIndex || 1,
        ).map((el) => ({ ...el, groupId: grp }));
        updateActiveSlide((slide) => ({
            ...slide,
            elements: [
                ...slide.elements.filter((e) => e.id !== selectedElement.id),
                ...exploded,
            ],
        }));
        setSelectedIds(exploded.map((e) => e.id));
        setEditingId(null);
    };

    const handleInsertImagePlaceholder = () => {
        insertElement(createImageElement({
            x: 280,
            y: 120,
            w: 720,
            h: 440,
            src: '',
        }));
    };

    const handleDockFileSelected = async (file) => {
        if (!file) return;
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
        if (!url) return;

        if (replaceTargetIdRef.current) {
            const targetId = replaceTargetIdRef.current;
            replaceTargetIdRef.current = null;
            handleCommitElement(targetId, { src: url, alt: file.name.replace(/\.[^.]+$/, '') });
            return;
        }
        insertElement(createImageElement({
            x: 240,
            y: 100,
            w: 800,
            h: 480,
            src: url,
            alt: file.name.replace(/\.[^.]+$/, ''),
            fit: 'contain',
        }));
    };

    const handleInsertImageFromUrl = (e) => {
        e.preventDefault();
        const trimmed = imageUrlInput.trim();
        if (!trimmed || !/^(\/|https?:\/\/|data:image\/)/i.test(trimmed)) return;
        if (replaceTargetIdRef.current) {
            const targetId = replaceTargetIdRef.current;
            replaceTargetIdRef.current = null;
            handleCommitElement(targetId, { src: trimmed });
        } else {
            insertElement(createImageElement({
                x: 240,
                y: 100,
                w: 800,
                h: 480,
                src: trimmed,
                fit: 'contain',
            }));
        }
        setImageUrlInput('');
        setImageUrlDialogOpen(false);
    };

    const deleteSelectedElements = useCallback(() => {
        if (!selectedIds.length) return;
        const delSet = new Set(selectedIds);
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.filter((el) => {
                if (delSet.has(el.id)) return false;
                if (el.type === 'connector' && (delSet.has(el.fromId) || delSet.has(el.toId))) return false;
                return true;
            }),
        }));
        setSelectedIds([]);
        setEditingId(null);
    }, [selectedIds, updateActiveSlide]);

    const duplicateSelectedElements = useCallback(() => {
        if (!selectedElements.length || !activeSlide) return;
        const maxZ = activeSlide.elements.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const clones = cloneElementsForPaste(selectedElements, {
            makeIdFn: makeId,
            offsetX: 28,
            offsetY: 28,
            maxZ,
            stageW: SLIDE_W,
            stageH: SLIDE_H,
        });
        if (!clones.length) return;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: [...slide.elements, ...clones],
        }));
        setSelectedIds(clones.map((c) => c.id));
        setEditingId(null);
    }, [selectedElements, activeSlide, updateActiveSlide]);

    const copySelectedElements = useCallback(() => {
        if (!selectedElements.length) return;
        setCanvasClipboard(selectedElements);
        toast.success(selectedElements.length > 1
            ? __(':n elements copied.', { n: selectedElements.length })
            : __('Element copied.'));
    }, [selectedElements]);

    const pasteClipboardElements = useCallback(() => {
        const clip = getCanvasClipboard();
        const curSlide = deckRef.current.slides[activeIndexRef.current];
        if (!clip?.length || !curSlide) return false;
        const maxZ = curSlide.elements.reduce((m, e) => Math.max(m, e.zIndex || 0), 0);
        const pasted = cloneElementsForPaste(clip, {
            makeIdFn: makeId,
            offsetX: 24,
            offsetY: 24,
            maxZ,
            stageW: SLIDE_W,
            stageH: SLIDE_H,
        });
        if (!pasted.length) return false;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: [...slide.elements, ...pasted],
        }));
        setActiveTool('select');
        setSelectedIds(pasted.map((p) => p.id));
        setEditingId(null);
        return true;
    }, [updateActiveSlide]);

    const handleAlignSelected = useCallback((mode) => {
        if (!selectedIds.length) return;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: alignElements(slide.elements, selectedIds, mode, { stageW: SLIDE_W, stageH: SLIDE_H }),
        }));
    }, [selectedIds, updateActiveSlide]);

    const handleDistributeSelected = useCallback((axis) => {
        if (selectedIds.length < 3) return;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: distributeElements(slide.elements, selectedIds, axis),
        }));
    }, [selectedIds, updateActiveSlide]);

    const handleGroupSelected = useCallback(() => {
        if (selectedIds.length < 2) return;
        const grp = makeId('grp');
        const set = new Set(selectedIds);
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.map((el) => (set.has(el.id) ? { ...el, groupId: grp } : el)),
        }));
    }, [selectedIds, updateActiveSlide]);

    const handleUngroupSelected = useCallback(() => {
        if (!selectedIds.length) return;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: ungroupElements(slide.elements, selectedIds, { deep: false }),
        }));
    }, [selectedIds, updateActiveSlide]);

    const handleUngroupAllSelected = useCallback(() => {
        if (!selectedIds.length) return;
        updateActiveSlide((slide) => ({
            ...slide,
            elements: ungroupElements(slide.elements, selectedIds, { deep: true }),
        }));
    }, [selectedIds, updateActiveSlide]);

    const reorderSelectedLayer = (dir) => {
        if (!selectedIds.length || !activeSlide) return;
        const set = new Set(selectedIds);
        const sorted = [...activeSlide.elements].sort((a, b) => (a.zIndex || 0) - (b.zIndex || 0));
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
        updateActiveSlide((slide) => ({
            ...slide,
            elements: slide.elements.map((e) => ({ ...e, zIndex: zMap.get(e.id) || 1 })),
        }));
    };

    // Global keyboard shortcuts for slide direct manipulation (PowerPoint / Canva cadence)
    useEffect(() => {
        if (visualStudio) return undefined;
        const onKeyDown = (e) => {
            const mod = e.ctrlKey || e.metaKey;
            const key = e.key.toLowerCase();

            if (mod && !e.shiftKey && !e.altKey && key === 's' && onSaveRef.current) {
                e.preventDefault();
                onSaveRef.current();
                return;
            }
            if (mod && key === 'enter' && deckRef.current.slides.length > 0) {
                e.preventDefault();
                startPresent(e.shiftKey ? 0 : activeIndexRef.current, true);
                return;
            }
            if (mod && !e.altKey && (e.key === '+' || e.key === '=' || e.code === 'NumpadAdd')) {
                e.preventDefault();
                stepStageZoom(0.15);
                return;
            }
            if (mod && !e.altKey && (e.key === '-' || e.key === '_' || e.code === 'NumpadSubtract')) {
                e.preventDefault();
                stepStageZoom(-0.15);
                return;
            }
            if (mod && !e.altKey && (e.key === '0' || e.code === 'Numpad0')) {
                e.preventDefault();
                resetStageZoom();
                return;
            }

            const target = e.target;
            const isTyping = target && (
                target.tagName === 'INPUT'
                || target.tagName === 'TEXTAREA'
                || target.isContentEditable
                || target.closest?.('.ProseMirror')
            );
            if (isTyping) return;

            if (mod && key === 'z' && !e.shiftKey) {
                e.preventDefault();
                undo();
                return;
            }
            if ((mod && key === 'y') || (mod && e.shiftKey && key === 'z')) {
                e.preventDefault();
                redo();
                return;
            }
            if (mod && key === 'a' && activeSlide?.elements?.length) {
                e.preventDefault();
                setSelectedIds(activeSlide.elements.map((el) => el.id));
                return;
            }
            if (mod && key === 'c' && selectedIds.length > 0) {
                e.preventDefault();
                copySelectedElements();
                return;
            }
            if (mod && key === 'x' && selectedIds.length > 0) {
                e.preventDefault();
                copySelectedElements();
                deleteSelectedElements();
                return;
            }
            if (mod && key === 'v') {
                if (pasteClipboardElements()) {
                    e.preventDefault();
                    return;
                }
            }
            if (mod && key === 'd' && selectedIds.length > 0) {
                e.preventDefault();
                duplicateSelectedElements();
                return;
            }
            if (mod && key === 'g' && !e.shiftKey && selectedIds.length >= 2) {
                e.preventDefault();
                handleGroupSelected();
                return;
            }
            if (mod && e.shiftKey && key === 'g' && selectedIds.length > 0) {
                e.preventDefault();
                handleUngroupSelected();
                return;
            }
            if ((e.key === 'Delete' || e.key === 'Backspace') && selectedIds.length > 0) {
                e.preventDefault();
                deleteSelectedElements();
                return;
            }
            if (e.key === 'Escape') {
                if (activeTool !== 'select') {
                    setActiveTool('select');
                    return;
                }
                setEditingId(null);
                setSelectedIds([]);
                return;
            }
            if (selectedIds.length > 0 && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) {
                e.preventDefault();
                const step = e.shiftKey ? 16 : 2;
                const dx = e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0;
                const dy = e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0;
                const set = new Set(selectedIds);
                updateActiveSlide((slide) => ({
                    ...slide,
                    elements: slide.elements.map((el) => {
                        if (!set.has(el.id)) return el;
                        if (el.type === 'connector') {
                            return {
                                ...el,
                                ...(!el.fromId ? { x1: Math.round(el.x1 + dx), y1: Math.round(el.y1 + dy) } : {}),
                                ...(!el.toId ? { x2: Math.round(el.x2 + dx), y2: Math.round(el.y2 + dy) } : {}),
                            };
                        }
                        return { ...el, x: Math.round(el.x + dx), y: Math.round(el.y + dy) };
                    }),
                }));
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [
        visualStudio,
        activeSlide,
        activeTool,
        selectedIds,
        undo,
        redo,
        copySelectedElements,
        pasteClipboardElements,
        duplicateSelectedElements,
        deleteSelectedElements,
        handleGroupSelected,
        handleUngroupSelected,
        updateActiveSlide,
        stepStageZoom,
        resetStageZoom,
    ]);

    const startPresent = (fromIndex = 0, fullscreen = true) => {
        if (onPresent) {
            onPresent(fromIndex, { fullscreen });
        } else {
            setLocalPresent({ start: fromIndex, fullscreen });
        }
    };

    const triggerExportPdf = () => {
        if (onExportPdf) {
            onExportPdf(deckRef.current);
        } else {
            printSlides(deckRef.current);
        }
    };

    const hasSlides = deck.slides.length > 0;

    /* Shared Claude-like right-hand toolbar cluster (Present split · Theme · | · Comments · Share) */
    const rightToolbarCluster = (
        <div className="flex items-center gap-1">
            {hasSlides && (histFlags.canUndo || histFlags.canRedo) && (
                <>
                    <Tooltip label={__('Undo')} side="bottom">
                        <button
                            type="button"
                            aria-label={__('Undo')}
                            disabled={!histFlags.canUndo}
                            onClick={undo}
                            className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                        >
                            <Undo2 className="size-4" />
                        </button>
                    </Tooltip>
                    <Tooltip label={__('Redo')} side="bottom">
                        <button
                            type="button"
                            aria-label={__('Redo')}
                            disabled={!histFlags.canRedo}
                            onClick={redo}
                            className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                        >
                            <Redo2 className="size-4" />
                        </button>
                    </Tooltip>
                    <span className="mx-1 h-4 w-px bg-[var(--ds-border-divider)]" />
                </>
            )}

            {/* Claude-style split Play / Present button + dropdown */}
            <div className={cn(
                'inline-flex h-8 items-center rounded-lg transition-colors',
                hasSlides ? 'hover:bg-[var(--ds-fill-ghost-hover)]/80' : 'opacity-40 pointer-events-none',
            )}>
                <Tooltip label={__('Present')} shortcut={keysOf('Ctrl', 'Entrée')} side="bottom">
                    <button
                        type="button"
                        aria-label={__('Present')}
                        disabled={!hasSlides}
                        onClick={() => startPresent(activeIndex, true)}
                        data-testid="slides-present-play"
                        className="grid hit h-8 w-8 place-items-center rounded-l-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <Play className="size-4" />
                    </button>
                </Tooltip>
                <DropdownMenu modal={false}>
                    <DropdownMenuTrigger
                        aria-label={__('Presentation options')}
                        disabled={!hasSlides}
                        data-testid="slides-present-menu"
                        className="grid h-8 w-5 place-items-center rounded-r-lg text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                    >
                        <ChevronDown className="size-3" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-auto min-w-[300px]">
                        <DropdownMenuLabel>{__('Present')}</DropdownMenuLabel>
                        <DropdownMenuItem onSelect={() => startPresent(activeIndex, true)} className="whitespace-nowrap">
                            <Maximize2 className="size-4 shrink-0" />
                            <span className="whitespace-nowrap">{__('Full screen')}</span>
                            <Keys keys={keysOf('Ctrl', 'Entrée')} className="ml-auto pl-5 text-[var(--ds-text-muted)]" />
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => startPresent(activeIndex, false)} className="whitespace-nowrap">
                            <Monitor className="size-4 shrink-0" />
                            <span className="whitespace-nowrap">{__('This window')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => startPresent(0, true)} className="whitespace-nowrap">
                            <RotateCcw className="size-4 shrink-0" />
                            <span className="whitespace-nowrap">{__('From the beginning')}</span>
                            <Keys keys={keysOf('Ctrl', 'Maj', 'Entrée')} className="ml-auto pl-5 text-[var(--ds-text-muted)]" />
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => setShowNotes((v) => !v)} className="whitespace-nowrap">
                            <StickyNote className="size-4 shrink-0" />
                            <span className="whitespace-nowrap">{__('Speaker notes')}</span>
                            {showNotes && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                        </DropdownMenuItem>
                        {!live && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={triggerExportPdf} className="whitespace-nowrap">
                                    <FileDown className="size-4 shrink-0" />
                                    <span className="whitespace-nowrap">{__('Export as PDF (16:9)')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => downloadPptx({ read: async () => serializeDeck(deckRef.current), title })}
                                    className="whitespace-nowrap"
                                    data-testid="slides-export-pptx"
                                >
                                    <PresentationIcon className="size-4 shrink-0" />
                                    <span className="whitespace-nowrap">{__('Export to PowerPoint')}</span>
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>

            {/* Theme & Slide Style popover */}
            <DropdownMenu modal={false}>
                <Tooltip label={__('Theme & style')} side="bottom">
                    <DropdownMenuTrigger
                        aria-label={__('Theme & style')}
                        data-testid="slides-theme-menu"
                        className="grid size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                    >
                        <SlidersHorizontal className="size-4" />
                    </DropdownMenuTrigger>
                </Tooltip>
                <DropdownMenuContent align="end" className="w-64 p-2.5">
                    <div className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-[var(--ds-text-primary)]">
                        <Palette className="size-3.5 text-[var(--ds-text-muted)]" />
                        <span>{__('Deck theme')}</span>
                    </div>
                    <div className="grid gap-1">
                        {Object.values(SLIDE_THEMES).map((t) => {
                            const active = deck.theme === t.id;
                            return (
                                <button
                                    key={t.id}
                                    type="button"
                                    onClick={() => commitDeck({ ...deckRef.current, theme: t.id })}
                                    className={cn(
                                        'flex items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-xs transition-colors',
                                        active ? 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <span
                                        className="flex size-5 shrink-0 items-center justify-center rounded-md border border-[var(--ds-border)] shadow-2xs"
                                        style={{ backgroundColor: t.bg }}
                                    >
                                        <span className="size-2 rounded-full" style={{ backgroundColor: t.accent }} />
                                    </span>
                                    <span className="flex-1 truncate">{__(t.name)}</span>
                                    {active && <Check className="size-3.5 text-[var(--ds-brand)]" />}
                                </button>
                            );
                        })}
                    </div>

                    <div className="mt-3 border-t border-[var(--ds-border-divider)] pt-2.5">
                        <div className="mb-1.5 flex items-center justify-between gap-2">
                            <span className="flex items-center gap-1.5 text-[12px] font-semibold text-[var(--ds-text-secondary)]">
                                <Sparkles className="size-3 text-[var(--ds-brand)]" />
                                <span>{__('Brand Kit')}</span>
                            </span>
                            {brandTheme && (
                                <span className="flex items-center -space-x-1">
                                    {brandTheme.colors.slice(0, 4).map((c, idx) => (
                                        <span key={idx} className="size-3 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                    ))}
                                </span>
                            )}
                        </div>
                        {brandTheme ? (
                            <div className="grid gap-1">
                                <button
                                    type="button"
                                    onClick={() => applyBrandKitToSlide(false)}
                                    data-testid="slides-apply-brand-kit-slide"
                                    className="flex w-full items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <Wand2 className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                    <span className="whitespace-nowrap">{__('Apply to this slide')}</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => applyBrandKitToSlide(true)}
                                    data-testid="slides-apply-brand-kit-deck"
                                    className="flex w-full items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Palette className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="whitespace-nowrap">{__('Apply to all slides')}</span>
                                </button>
                            </div>
                        ) : configure ? (
                            <button
                                type="button"
                                onClick={() => configure()}
                                data-testid="slides-configure-brand-kit"
                                className="flex w-full items-center gap-2 whitespace-nowrap rounded-lg px-2 py-1.5 text-left text-xs text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Sparkles className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                <span className="whitespace-nowrap">{__('Configure Brand Kit')}</span>
                            </button>
                        ) : null}
                    </div>

                    {activeSlide && (
                        <div className="mt-3 border-t border-[var(--ds-border-divider)] pt-2.5">
                            <p className="mb-1.5 text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Slide background')}</p>
                            <div className="grid grid-cols-5 gap-1.5">
                                {SLIDE_BG_SWATCHES.map((bg, idx) => (
                                    <button
                                        key={idx}
                                        type="button"
                                        onClick={() => updateActiveSlide({ bg })}
                                        title={bg || __('Theme default')}
                                        className={cn(
                                            'grid hit h-6 w-full place-items-center rounded-md border border-[var(--ds-border)] transition-transform hover:scale-105',
                                            (activeSlide.bg || null) === bg && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                        )}
                                        style={{ backgroundColor: bg || getTheme(deck.theme).bg }}
                                    >
                                        {bg === null && <span className="text-[12px] font-semibold text-[var(--ds-text-muted)]">Auto</span>}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            {(onOpenComments || onShare) && <span className="mx-1 h-4 w-px bg-[var(--ds-border-divider)]" />}

            {onOpenComments && (
                <Tooltip label={__('Comments')} side="bottom">
                    <button
                        type="button"
                        aria-label={__('Comments')}
                        onClick={onOpenComments}
                        data-testid="slides-comments-btn"
                        className={cn(
                            'inline-flex hit h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                            commentsOpen && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]',
                        )}
                    >
                        <MessageSquare className="size-4" />
                        {commentsCount > 0 && <span className="text-[12px] font-semibold tabular-nums">{commentsCount}</span>}
                    </button>
                </Tooltip>
            )}

            {onShare && (
                <button
                    type="button"
                    onClick={onShare}
                    data-testid="slides-share-btn"
                    className="inline-flex hit h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                >
                    <Share className="size-3.5" />
                    <span>{__('Share')}</span>
                    {shareCount > 0 && (
                        <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] font-semibold tabular-nums text-[var(--ds-text-primary)]">{shareCount}</span>
                    )}
                </button>
            )}
        </div>
    );

    /* -----------------------------------------------------------------------
     * 0. IN-PLACE VIEW SWITCH: ATELIER VISUEL (ZERO MODAL!)
     * --------------------------------------------------------------------- */
    if (visualStudio) {
        return (
            <VisualStudioView
                workspaceId={workspaceId}
                docKey={docKey}
                mode="slides"
                backLabel={hasSlides ? __('Back to slide :n', { n: activeIndex + 1 }) : __('Back to presentation')}
                isEditingExisting={Boolean(visualStudio.targetElementId)}
                initialText={visualStudio.initialText || ''}
                initialSpec={visualStudio.initialSpec || null}
                autoGenerate={Boolean(visualStudio.autoGenerate)}
                serverDocBoards={visualBoards}
                onSaveDocBoards={onSaveVisualBoards}
                onUploadImage={onUploadImage}
                onClose={() => setVisualStudio(null)}
                onInsert={handleInsertFromVisualStudio}
            />
        );
    }

    /* -----------------------------------------------------------------------
     * 1. EMPTY STATE ("Nothing here yet / Choose a first slide.") — Claude Slides
     * --------------------------------------------------------------------- */
    if (!hasSlides) {
        return (
            <div
                className="relative flex min-h-0 flex-1 flex-col bg-[var(--ds-surface-2)]/40"
                data-testid="canvas-slides-empty"
            >
                {/* Minimal Claude-like top bar (View menu on left if extra modes exist, right cluster on right) */}
                <div className="flex h-11 shrink-0 items-center justify-between gap-2 px-3">
                    <div className="flex items-center gap-1">
                        {viewMenuExtra && (
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger
                                    data-testid="slides-view-menu"
                                    className="inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                                >
                                    <span>{__('Display')}</span>
                                    <ChevronDown className="size-3.5 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-auto min-w-[235px]">
                                    {viewMenuExtra}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                    {rightToolbarCluster}
                </div>

                <div className="flex flex-1 flex-col items-center justify-center px-6 pb-10">
                    <div className="flex w-full max-w-[740px] flex-col items-center text-center">
                        <h2 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">
                            {__('Nothing here yet')}
                        </h2>
                        <p className="mt-1 text-sm text-[var(--ds-text-muted)]">
                            {__('Choose a first slide.')}
                        </p>

                        <div className="mt-7 grid w-full grid-cols-2 gap-4 sm:grid-cols-4">
                            {STARTER_LAYOUT_KEYS.map((layoutKey) => (
                                <button
                                    key={layoutKey}
                                    type="button"
                                    onClick={() => addSlideWithLayout(layoutKey, 0)}
                                    data-testid={`slides-starter-${layoutKey}`}
                                    className="group -m-1.5 flex flex-col items-center gap-2.5 rounded-[var(--ds-radius-tile-halo)] p-1.5 text-center transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-tile-halo-hover)] focus-visible:outline-none"
                                >
                                    <div className="w-full rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] p-1 transition-colors duration-[var(--ds-dur-hover)] group-hover:border-[var(--ds-border-strong)] group-focus-visible:ring-2 group-focus-visible:ring-[var(--ds-brand)]">
                                        <LayoutPreviewCard layout={layoutKey} large />
                                    </div>
                                    <span className="text-xs font-medium text-[var(--ds-text-secondary)] transition-colors group-hover:text-[var(--ds-text-primary)]">
                                        {layoutLabels[layoutKey]}
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>

                    {onToggleAi && (
                        <div className="mt-12">
                            <button
                                type="button"
                                onClick={onToggleAi}
                                data-testid="slides-empty-ask-ai"
                                className={cn(
                                    'inline-flex hit h-9 items-center gap-2 rounded-xl border px-4 text-xs font-medium transition-colors',
                                    aiOpen
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)] hover:bg-[var(--ds-brand-emphasized)]'
                                        : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                )}
                            >
                                <Sparkles className="size-3.5" />
                                <span>{__('Ask the AI')}</span>
                            </button>
                        </div>
                    )}
                </div>
            </div>
        );
    }

    /* -----------------------------------------------------------------------
     * 2. ACTIVE CLAUDE SLIDES STUDIO EDITOR
     * --------------------------------------------------------------------- */
    return (
        <div ref={editorRootRef} className="flex min-h-0 flex-1 flex-col bg-[var(--ds-surface-2)]/45" data-testid="canvas-slides-editor">
            {/* SINGLE UNIFIED CLAUDE SLIDES TOOLBAR (View · + Add · [Undo/Redo] · Play|v · Theme · | · Comments · Share) */}
            <div className="no-scrollbar flex h-11 shrink-0 items-center justify-between gap-2 overflow-x-auto border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/85 px-3 backdrop-blur-sm [&>*]:shrink-0">
                <div className="flex items-center gap-1">
                    {/* View dropdown */}
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger
                            data-testid="slides-view-menu"
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                        >
                            <span>{__('Display')}</span>
                            <ChevronDown className="size-3.5 text-[var(--ds-text-muted)]" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start" className="w-auto min-w-[235px]">
                            <DropdownMenuItem onSelect={() => setViewMode('filmstrip')} className="whitespace-nowrap">
                                <Rows3 className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Filmstrip')}</span>
                                {viewMode === 'filmstrip' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => setViewMode('grid')} className="whitespace-nowrap">
                                <LayoutGrid className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Grid view')}</span>
                                {viewMode === 'grid' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={() => setShowNotes((v) => !v)} className="whitespace-nowrap">
                                <StickyNote className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Speaker notes')}</span>
                                {showNotes && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => setShowGrid((v) => !v)} className="whitespace-nowrap">
                                <Grid2x2 className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Alignment grid')}</span>
                                {showGrid && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={() => stepStageZoom(0.15)} className="whitespace-nowrap">
                                <ZoomIn className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Zoom in')}</span>
                                <Keys keys={keysOf('Ctrl', '+')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => stepStageZoom(-0.15)} className="whitespace-nowrap">
                                <ZoomOut className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Zoom out')}</span>
                                <Keys keys={keysOf('Ctrl', '-')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={resetStageZoom} className="whitespace-nowrap">
                                <Maximize2 className="size-4 shrink-0" />
                                <span className="whitespace-nowrap">{__('Fit to screen')}</span>
                                <Keys keys={keysOf('Ctrl', '0')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                            </DropdownMenuItem>
                            {viewMenuExtra && (
                                <>
                                    <DropdownMenuSeparator />
                                    {viewMenuExtra}
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    {/* + Add / Transform slide visual layout popover */}
                    <div className="inline-flex h-8 items-center rounded-lg border border-transparent hover:border-[var(--ds-border-divider)] hover:bg-[var(--ds-fill-ghost-hover)]/60">
                        <button
                            type="button"
                            onClick={() => addSlideWithLayout(activeSlide?.layout === 'title' ? 'bullets' : 'title-body')}
                            data-testid="slides-add"
                            className="inline-flex h-full items-center gap-1.5 whitespace-nowrap rounded-l-lg px-2.5 text-xs font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                        >
                            <Plus className="size-3.5 shrink-0" />
                            <span>{__('Add a slide')}</span>
                        </button>
                        <DropdownMenu
                            modal={false}
                            open={layoutMenuOpen}
                            onOpenChange={setLayoutMenuOpen}
                        >
                            <DropdownMenuTrigger
                                aria-label={__('Choose slide layout')}
                                data-testid="slides-layout-menu-trigger"
                                onPointerDown={() => {
                                    if (!layoutMenuOpen) setLayoutMenuMode('add');
                                }}
                                onKeyDown={(e) => {
                                    if (!layoutMenuOpen && (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown')) {
                                        setLayoutMenuMode('add');
                                    }
                                }}
                                className="grid h-full w-6 place-items-center rounded-r-lg text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                            >
                                <ChevronDown className="size-3" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" className="w-[376px] p-3" data-testid="slides-layout-popover">
                                {/* Unmistakable 2-mode pill toggle: Add a new slide vs Transform current slide */}
                                <div
                                    role="tablist"
                                    aria-label={__('Slide layout action')}
                                    className="grid grid-cols-2 gap-1 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-1"
                                >
                                    <button
                                        type="button"
                                        role="tab"
                                        aria-selected={layoutMenuMode === 'add'}
                                        data-testid="slides-layout-mode-add"
                                        onClick={() => setLayoutMenuMode('add')}
                                        className={cn(
                                            'inline-flex hit h-8 items-center justify-center gap-1.5 whitespace-nowrap rounded-md px-2 text-xs font-medium transition-all',
                                            layoutMenuMode === 'add'
                                                ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]'
                                                : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <Plus className={cn('size-3.5 shrink-0', layoutMenuMode === 'add' && 'text-[var(--ds-brand)]')} />
                                        <span>{__('Add new slide')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        role="tab"
                                        disabled={!activeSlide}
                                        aria-selected={layoutMenuMode === 'transform'}
                                        data-testid="slides-layout-mode-transform"
                                        onClick={() => setLayoutMenuMode('transform')}
                                        className={cn(
                                            'inline-flex hit h-8 items-center justify-center gap-1.5 whitespace-nowrap rounded-md px-2 text-xs font-medium transition-all disabled:opacity-40',
                                            layoutMenuMode === 'transform'
                                                ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]'
                                                : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <Repeat className={cn('size-3.5 shrink-0', layoutMenuMode === 'transform' && 'text-[var(--ds-brand)]')} />
                                        <span>{__('Transform current slide')}</span>
                                    </button>
                                </div>

                                {/* Dynamic 1-line explanatory caption so Add vs Transform is 100% explicit */}
                                <p
                                    data-testid="slides-layout-mode-hint"
                                    className="mt-2.5 mb-2.5 flex items-center gap-1.5 px-0.5 text-[12px] leading-snug text-[var(--ds-text-secondary)]"
                                >
                                    {layoutMenuMode === 'add' ? (
                                        <>
                                            <Plus className="size-3 shrink-0 text-[var(--ds-brand)]" />
                                            <span>{__('Inserts a new slide after slide :n', { n: activeIndex + 1 })}</span>
                                        </>
                                    ) : (
                                        <>
                                            <Repeat className="size-3 shrink-0 text-[var(--ds-brand)]" />
                                            <span>{__('Changes slide :n layout without losing content', { n: activeIndex + 1 })}</span>
                                        </>
                                    )}
                                </p>

                                {/* 3×2 Grid of Visual 16:9 Miniature Layout Boxes */}
                                <div className="grid grid-cols-3 gap-2.5">
                                    {ALL_LAYOUT_KEYS.map((layoutKey) => {
                                        const isTransform = layoutMenuMode === 'transform';
                                        const isCurrent = isTransform && activeSlide?.layout === layoutKey;
                                        return (
                                            <button
                                                key={layoutKey}
                                                type="button"
                                                data-testid={`slides-layout-${layoutKey}`}
                                                onClick={() => {
                                                    if (isTransform) {
                                                        updateActiveSlide((s) => applyLayoutToSlide(s, layoutKey));
                                                        setSelectedIds([]);
                                                        setEditingId(null);
                                                    } else {
                                                        addSlideWithLayout(layoutKey);
                                                    }
                                                    setLayoutMenuOpen(false);
                                                    setLayoutMenuMode('add');
                                                }}
                                                className="group flex flex-col items-center gap-1.5 text-center focus-visible:outline-none"
                                            >
                                                <div className={cn(
                                                    'relative w-full rounded-lg border p-0.5 transition-colors',
                                                    isCurrent
                                                        ? 'border-[var(--ds-brand)] ring-2 ring-[var(--ds-brand)]/35'
                                                        : 'border-[var(--ds-border-tile)] group-hover:border-[var(--ds-border-strong)] group-focus-visible:ring-2 group-focus-visible:ring-[var(--ds-brand)]',
                                                )}>
                                                    <LayoutPreviewCard layout={layoutKey} />
                                                    {isTransform ? (
                                                        isCurrent ? (
                                                            <span
                                                                aria-label={__('Current')}
                                                                className="pointer-events-none absolute right-1 top-1 grid size-4 place-items-center rounded-full bg-[var(--ds-brand)] text-[var(--ds-on-brand)]"
                                                            >
                                                                <Check className="size-2.5 stroke-[3]" />
                                                            </span>
                                                        ) : (
                                                            <span className="pointer-events-none absolute right-1 top-1 grid size-4 place-items-center rounded-full bg-[var(--ds-text-primary)]/85 text-[var(--ds-surface-1)] opacity-0 transition-opacity group-hover:opacity-100">
                                                                <Repeat className="size-2.5" />
                                                            </span>
                                                        )
                                                    ) : (
                                                        <span className="pointer-events-none absolute right-1 top-1 grid size-4 place-items-center rounded-full bg-[var(--ds-brand)] text-[var(--ds-on-brand)] opacity-0 transition-opacity group-hover:opacity-100">
                                                            <Plus className="size-2.5 stroke-[3]" />
                                                        </span>
                                                    )}
                                                </div>
                                                <span className={cn(
                                                    'whitespace-nowrap text-[12px] leading-tight transition-colors',
                                                    isCurrent
                                                        ? 'font-semibold text-[var(--ds-text-primary)]'
                                                        : 'text-[var(--ds-text-secondary)] group-hover:text-[var(--ds-text-primary)]',
                                                )}>
                                                    {layoutLabels[layoutKey]}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                </div>

                {rightToolbarCluster}
            </div>

            {/* BODY: GRID VIEW OR FILMSTRIP + STAGE */}
            {viewMode === 'grid' ? (
                <div className="chat-scroll flex-1 overflow-y-auto p-6" data-testid="slides-grid-view">
                    <div className="mx-auto grid max-w-6xl grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {deck.slides.map((slide, idx) => (
                            <div
                                key={slide.id}
                                draggable
                                onDragStart={() => setDragSlideIdx(idx)}
                                onDragOver={(e) => { e.preventDefault(); setDropSlideIdx(idx); }}
                                onDragLeave={() => setDropSlideIdx(null)}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    if (dragSlideIdx !== null) moveSlide(dragSlideIdx, idx);
                                    setDragSlideIdx(null);
                                    setDropSlideIdx(null);
                                }}
                                className={cn(
                                    'group relative flex flex-col gap-1.5 rounded-[var(--ds-radius-tile-halo)] p-1.5 transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-tile-halo-hover)]',
                                    dropSlideIdx === idx && 'ring-2 ring-[var(--ds-brand)]/60',
                                )}
                            >
                                <button
                                    type="button"
                                    onClick={() => { selectSlide(idx); setViewMode('filmstrip'); }}
                                    className={cn(
                                        'overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] transition-colors hover:border-[var(--ds-border-strong)]',
                                        idx === activeIndex && 'ring-2 ring-[var(--ds-brand)]',
                                    )}
                                >
                                    <SlideCanvas slide={slide} themeId={deck.theme} readOnly showEmptyPlaceholders />
                                </button>
                                <div className="flex items-center justify-between px-1 text-xs text-[var(--ds-text-muted)]">
                                    <span className="tabular-nums font-medium">{idx + 1}</span>
                                    <div className="flex items-center gap-0.5 opacity-0 transition-opacity group-hover:opacity-100">
                                        <button type="button" onClick={() => duplicateSlideAt(idx)} aria-label={__('Duplicate')} className="grid hit size-6 place-items-center rounded hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                            <Copy className="size-3.5" />
                                        </button>
                                        <button type="button" onClick={() => deleteSlideAt(idx)} aria-label={__('Delete the slide')} className="grid hit size-6 place-items-center rounded hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]">
                                            <Trash2 className="size-3.5" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                        ))}
                        <button
                            type="button"
                            onClick={() => addSlideWithLayout('title-body', deck.slides.length - 1)}
                            className="flex aspect-video flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-[var(--ds-border)] text-xs font-medium text-[var(--ds-text-muted)] transition-colors hover:border-[var(--ds-brand)]/60 hover:bg-[var(--ds-fill-ghost-hover)]/50 hover:text-[var(--ds-text-primary)]"
                        >
                            <Plus className="size-5" />
                            <span>{__('Add a slide')}</span>
                        </button>
                    </div>
                </div>
            ) : (
                <div className="flex min-h-0 flex-1 flex-col overflow-hidden sm:flex-row">
                    {/* LEFT FILMSTRIP THUMBNAIL RAIL, a row above the slide on a phone */}
                    <div
                        className="chat-scroll flex shrink-0 gap-2.5 overflow-x-auto border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/50 p-2.5 sm:w-44 sm:flex-col sm:overflow-x-hidden sm:overflow-y-auto sm:border-b-0 sm:border-r"
                        data-testid="slides-filmstrip"
                    >
                        {deck.slides.map((slide, idx) => (
                            <div
                                key={slide.id}
                                draggable
                                onDragStart={() => setDragSlideIdx(idx)}
                                onDragOver={(e) => { e.preventDefault(); setDropSlideIdx(idx); }}
                                onDragLeave={() => setDropSlideIdx(null)}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    if (dragSlideIdx !== null) moveSlide(dragSlideIdx, idx);
                                    setDragSlideIdx(null);
                                    setDropSlideIdx(null);
                                }}
                                className={cn(
                                    'group relative flex w-32 shrink-0 items-start gap-1.5 rounded-lg p-0.5 sm:w-auto transition-colors hover:bg-[var(--ds-tile-halo-hover)]',
                                    dropSlideIdx === idx && 'bg-[var(--ds-brand)]/10',
                                )}
                            >
                                <span className={cn(
                                    'w-4 shrink-0 pt-1 text-right text-[12px] tabular-nums',
                                    idx === activeIndex ? 'font-semibold text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]',
                                )}>
                                    {idx + 1}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => selectSlide(idx)}
                                    aria-current={idx === activeIndex}
                                    aria-label={__('Slide :n', { n: idx + 1 })}
                                    className={cn(
                                        'flex-1 overflow-hidden rounded-md border bg-[var(--ds-surface-2)] transition-colors',
                                        idx === activeIndex
                                            ? 'border-[var(--ds-brand)] ring-2 ring-[var(--ds-brand)]/80'
                                            : 'border-[var(--ds-border-tile)] hover:border-[var(--ds-border-strong)]',
                                    )}
                                >
                                    <div className="pointer-events-none">
                                        <SlideCanvas slide={slide} themeId={deck.theme} readOnly showEmptyPlaceholders />
                                    </div>
                                </button>

                                {/* Hover slide menu (Change layout / Duplicate / Move / Delete) */}
                                <DropdownMenu
                                    modal={false}
                                    open={slideMenuId === slide.id}
                                    onOpenChange={(open) => setSlideMenuId(open ? slide.id : null)}
                                >
                                    <DropdownMenuTrigger
                                        aria-label={__('Slide actions')}
                                        className="absolute right-1.5 top-1.5 grid size-5 place-items-center rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] opacity-0 shadow-[var(--ds-shadow-tile-more)] transition-opacity group-hover:opacity-100 data-[state=open]:opacity-100"
                                    >
                                        <MoreHorizontal className="size-3" />
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="w-auto min-w-[220px]">
                                        <DropdownMenuItem
                                            onSelect={() => {
                                                setSlideMenuId(null);
                                                selectSlide(idx);
                                                window.setTimeout(() => {
                                                    setLayoutMenuMode('transform');
                                                    setLayoutMenuOpen(true);
                                                }, 20);
                                            }}
                                            className="whitespace-nowrap"
                                        >
                                            <Repeat className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Change layout')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => duplicateSlideAt(idx)} className="whitespace-nowrap">
                                            <Copy className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Duplicate')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem disabled={idx === 0} onSelect={() => moveSlide(idx, idx - 1)} className="whitespace-nowrap">
                                            <ArrowUp className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Move up')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem disabled={idx === deck.slides.length - 1} onSelect={() => moveSlide(idx, idx + 1)} className="whitespace-nowrap">
                                            <ArrowDown className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Move down')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]"
                                            onSelect={() => deleteSlideAt(idx)}
                                        >
                                            <Trash2 className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Delete the slide')}</span>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        ))}
                    </div>

                    {/* CENTER STAGE: FULL-HEIGHT 16:9 CANVAS + FLOATING TOP SELECTION BAR & BOTTOM DOCK */}
                    <div className="relative flex min-h-0 min-w-0 flex-1 flex-col items-center overflow-hidden">
                        {/* Floating Contextual Element Formatting Bar (only rendered when selecting/drawing — zero static top strip!) */}
                        {(selectedElements.length > 0 || activeTool !== 'select') && (
                            <div className="pointer-events-none absolute inset-x-0 top-3 z-20 flex justify-center px-4">
                                <div className="pointer-events-auto">
                                    <CanvasSelectionToolbar
                                        selectedElements={selectedElements}
                                        activeEditor={selectedElement && editingId === selectedElement.id ? activeEditor : null}
                                        activeTool={activeTool}
                                        penSettings={penSettings}
                                        onChangePenSettings={(patch) => setPenSettings((prev) => ({ ...prev, ...patch }))}
                                        onExitTool={() => setActiveTool('select')}
                                        onPatchElement={handleUpdateElement}
                                        onPatchMany={handlePatchMany}
                                        onAlign={handleAlignSelected}
                                        onDistribute={handleDistributeSelected}
                                        onGroup={handleGroupSelected}
                                        onUngroup={handleUngroupSelected}
                                        onUngroupAll={handleUngroupAllSelected}
                                        onBringForward={() => reorderSelectedLayer(1)}
                                        onSendBackward={() => reorderSelectedLayer(-1)}
                                        onCopy={copySelectedElements}
                                        onDuplicate={duplicateSelectedElements}
                                        onDelete={deleteSelectedElements}
                                        onReplaceImage={() => {
                                            if (!selectedElement) return;
                                            replaceTargetIdRef.current = selectedElement.id;
                                            dockFileInputRef.current?.click();
                                        }}
                                        onEditVisual={() => selectedElement && openVisualStudioForSlide({
                                            spec: selectedElement.spec,
                                            targetElementId: selectedElement.id,
                                        })}
                                        onExplodeVisual={handleExplodeSelectedVisual}
                                    />
                                </div>
                            </div>
                        )}

                        {/* Responsive Zoomable 16:9 Slide Stage (auto-fit + Ctrl+Scroll smooth zoom) */}
                        <div
                            ref={stageHostRef}
                            className="chat-scroll relative flex min-h-0 w-full flex-1 overflow-auto px-4"
                            onPointerDown={(e) => {
                                if (e.target === e.currentTarget && activeTool === 'select') {
                                    setEditingId(null);
                                    setSelectedIds([]);
                                }
                            }}
                        >
                            {activeSlide && (
                                <div className="m-auto flex shrink-0 items-center justify-center pb-14 pt-3">
                                    <div
                                        style={{
                                            width: Math.round(stageSize.w * effectiveZoom),
                                            height: Math.round(stageSize.h * effectiveZoom),
                                        }}
                                        className="overflow-hidden rounded-[var(--ds-radius-card)] border border-[var(--ds-border-tile)] transition-[width,height] duration-75 ease-out"
                                    >
                                        <SlideCanvas
                                            slide={activeSlide}
                                            themeId={deck.theme}
                                            showGrid={showGrid}
                                            selectedIds={selectedIds}
                                            editingId={editingId}
                                            activeTool={activeTool}
                                            penSettings={penSettings}
                                            onSelectIds={(ids) => {
                                                setSelectedIds(ids);
                                                if (!ids.includes(editingId)) setEditingId(null);
                                            }}
                                            onStartEdit={(id) => {
                                                setSelectedIds([id]);
                                                setEditingId(id);
                                            }}
                                            onStopEdit={() => setEditingId(null)}
                                            onChangeElements={handleChangeSlideElements}
                                            onUpdateElement={handleUpdateElement}
                                            onCommitElement={handleCommitElement}
                                            onUploadImage={onUploadImage}
                                            onActiveEditorChange={setActiveEditor}
                                            assist={assist}
                                            onComment={onComment}
                                            comments={comments}
                                            onOpenComment={onOpenComment}
                                            onGenerateVisual={workspaceId ? ({ text }) => openVisualStudioForSlide({ text, autoGenerate: true }) : null}
                                            onEditVisual={workspaceId ? (el) => openVisualStudioForSlide({ spec: el.spec, targetElementId: el.id }) : null}
                                        />
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Optional Speaker Notes bar */}
                        {showNotes && activeSlide && (
                            <div className="w-full max-w-3xl shrink-0 px-4 pb-16 pt-2">
                                <textarea
                                    rows={2}
                                    value={activeSlide.notes || ''}
                                    onChange={(e) => updateActiveSlide({ notes: e.target.value }, { commit: true, recordHistory: false })}
                                    placeholder={__('Add speaker notes for this slide…')}
                                    className="w-full resize-none rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-1.5 text-xs text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                                />
                            </div>
                        )}

                        {/* FLOATING BOTTOM INSERT DOCK (floats cleanly over the canvas — zero footer band!) */}
                        <div className="pointer-events-none absolute inset-x-0 bottom-3 z-20 flex justify-center px-4">
                            <div
                                className="no-scrollbar pointer-events-auto inline-flex max-w-full items-center gap-0.5 overflow-x-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1 shadow-[var(--ds-shadow-popover)] [&>*]:shrink-0"
                                role="toolbar"
                                aria-label={__('Insert into slide')}
                                data-testid="slides-insert-dock"
                            >
                                {/* T — Text box */}
                                <Tooltip label={__('Add text box')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Add text box')}
                                        data-testid="slides-insert-text"
                                        onClick={handleInsertTextBox}
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <Type className="size-4" />
                                    </button>
                                </Tooltip>

                                {/* Image dropdown */}
                                <DropdownMenu modal={false}>
                                    <Tooltip label={__('Add image')} side="top">
                                        <DropdownMenuTrigger
                                            aria-label={__('Add image')}
                                            data-testid="slides-insert-image"
                                            className="inline-flex h-8 items-center gap-0.5 rounded-lg px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                                        >
                                            <ImageIcon className="size-4" />
                                            <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                        </DropdownMenuTrigger>
                                    </Tooltip>
                                    <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[230px]">
                                        <DropdownMenuItem onSelect={() => { replaceTargetIdRef.current = null; dockFileInputRef.current?.click(); }} className="whitespace-nowrap">
                                            <Upload className="size-4 shrink-0" />
                                            <span className="whitespace-nowrap">{__('Upload image')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={handleInsertImagePlaceholder} className="whitespace-nowrap">
                                            <ImagePlus className="size-4 shrink-0" />
                                            <span className="whitespace-nowrap">{__('Image placeholder')}</span>
                                        </DropdownMenuItem>
                                        {/* A shared presentation shows only the pictures the project keeps. */}
                                        {!live && (
                                            <DropdownMenuItem onSelect={() => { replaceTargetIdRef.current = null; setImageUrlDialogOpen(true); }} className="whitespace-nowrap">
                                                <Link2 className="size-4 shrink-0" />
                                                <span className="whitespace-nowrap">{__('Image from URL')}</span>
                                            </DropdownMenuItem>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                {/* Table */}
                                <Tooltip label={__('Add table')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Add table')}
                                        data-testid="slides-insert-table"
                                        onClick={handleInsertTable}
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <TableIcon className="size-4" />
                                    </button>
                                </Tooltip>

                                {/* Shape dropdown */}
                                <DropdownMenu modal={false}>
                                    <Tooltip label={__('Add shape')} side="top">
                                        <DropdownMenuTrigger
                                            aria-label={__('Add shape')}
                                            data-testid="slides-insert-shape"
                                            className="inline-flex h-8 items-center gap-0.5 rounded-lg px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                                        >
                                            <Square className="size-4" />
                                            <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                        </DropdownMenuTrigger>
                                    </Tooltip>
                                    <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[225px]">
                                        <DropdownMenuItem onSelect={() => handleInsertShape('rounded', { sketch: true, fontFamily: 'hand', text: 'Idée clé' })} className="whitespace-nowrap">
                                            <Wand2 className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Sketch card')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={() => handleInsertShape('rect')} className="whitespace-nowrap">
                                            <Square className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Rectangle')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => handleInsertShape('rounded')} className="whitespace-nowrap">
                                            <RectangleHorizontal className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Rounded rectangle')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => handleInsertShape('ellipse')} className="whitespace-nowrap">
                                            <Circle className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Ellipse')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => handleInsertShape('diamond')} className="whitespace-nowrap">
                                            <Diamond className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Diamond')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={() => handleInsertShape('line')} className="whitespace-nowrap">
                                            <Minus className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Line')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => handleInsertShape('arrow')} className="whitespace-nowrap">
                                            <ArrowRight className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Arrow')}</span>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                {/* Freehand Pen & Highlighter dropdown */}
                                <DropdownMenu modal={false}>
                                    <Tooltip label={__('Freehand draw')} side="top">
                                        <DropdownMenuTrigger
                                            aria-label={__('Freehand draw')}
                                            data-testid="slides-insert-pen"
                                            className={cn(
                                                'inline-flex h-8 items-center gap-0.5 rounded-lg px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]',
                                                activeTool !== 'select' && 'bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]',
                                            )}
                                        >
                                            {activeTool === 'highlighter' ? <Highlighter className="size-4" /> : <PenTool className="size-4" />}
                                            <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                        </DropdownMenuTrigger>
                                    </Tooltip>
                                    <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[225px]">
                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => {
                                            const theme = getTheme(deckRef.current.theme);
                                            setActiveTool('pen');
                                            setPenSettings({ stroke: theme.id === 'dark' ? '#f4f4f5' : '#1f2328', strokeWidth: 3.5, highlighter: false });
                                            setSelectedIds([]);
                                            setEditingId(null);
                                        }}>
                                            <PenTool className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Freehand pen')}</span>
                                            {activeTool === 'pen' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => {
                                            setActiveTool('highlighter');
                                            setPenSettings({ stroke: '#facc15', strokeWidth: 20, highlighter: true });
                                            setSelectedIds([]);
                                            setEditingId(null);
                                        }}>
                                            <Highlighter className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Highlighter')}</span>
                                            {activeTool === 'highlighter' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                        {activeTool !== 'select' && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setActiveTool('select')}>
                                                    <X className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Back to select')}</span>
                                                </DropdownMenuItem>
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                {/* Napkin-style AI Visual Generator */}
                                {workspaceId && (
                                    <Tooltip label={__('Generate visual diagram')} side="top">
                                        <button
                                            type="button"
                                            aria-label={__('Generate visual diagram')}
                                            data-testid="slides-insert-visual"
                                            onClick={() => openVisualStudioForSlide({ autoGenerate: false })}
                                            className="inline-flex hit h-8 items-center gap-1 rounded-lg px-2 text-xs font-medium text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-tint-orange-bg)]"
                                        >
                                            <Zap className="size-3.5 fill-current" />
                                            <span className="hidden sm:inline">{__('Visual')}</span>
                                        </button>
                                    </Tooltip>
                                )}

                                {/* Ask the AI pill button */}
                                {onToggleAi && (
                                    <>
                                        <span className="mx-1 h-5 w-px bg-[var(--ds-border-divider)]" />
                                        <button
                                            type="button"
                                            data-testid="slides-ask-ai"
                                            onClick={onToggleAi}
                                            className={cn(
                                                'inline-flex hit h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-xs font-medium transition-colors',
                                                aiOpen
                                                    ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)] hover:bg-[var(--ds-brand-emphasized)]'
                                                    : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-selected)]',
                                            )}
                                        >
                                            <Sparkles className="size-3.5" />
                                            <span>{__('Ask the AI')}</span>
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>

                        {/* Quiet bottom-right floating Zoom Control (Ctrl+Scroll / Ctrl+± / Ctrl+0) */}
                        <div className="pointer-events-none absolute bottom-3 right-4 z-20 hidden sm:flex">
                            <CanvasZoomControl
                                zoom={effectiveZoom}
                                min={0.4}
                                max={3}
                                isFit={stageZoom === null}
                                onZoomIn={() => stepStageZoom(0.15)}
                                onZoomOut={() => stepStageZoom(-0.15)}
                                onSetZoom={(z) => setStageZoom(Math.abs(z - 1) < 0.01 ? null : z)}
                                onFit={resetStageZoom}
                                presets={[0.5, 0.75, 1, 1.25, 1.5, 2, 2.5]}
                                testIdPrefix="slides-zoom"
                            />
                        </div>
                    </div>
                </div>
            )}

            {/* Hidden file input for dock / replace image uploads */}
            <input
                ref={dockFileInputRef}
                type="file"
                accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
                className="hidden"
                onChange={(e) => {
                    const file = e.target.files?.[0];
                    e.target.value = '';
                    if (file) handleDockFileSelected(file);
                }}
            />

            {/* Image URL Dialog */}
            <Dialog open={imageUrlDialogOpen} onOpenChange={setImageUrlDialogOpen}>
                <DialogContent title={__('Insert image from URL')} className="max-w-md">
                    <form onSubmit={handleInsertImageFromUrl} className="grid gap-3.5">
                        <div className="grid gap-1.5">
                            <Label htmlFor="slide-img-url">{__('Image address')}</Label>
                            <Input
                                id="slide-img-url"
                                type="url"
                                required
                                autoFocus
                                value={imageUrlInput}
                                onChange={(e) => setImageUrlInput(e.target.value)}
                                placeholder="https://…"
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="outline" onClick={() => setImageUrlDialogOpen(false)}>
                                {__('Cancel')}
                            </Button>
                            <Button type="submit" disabled={!imageUrlInput.trim()}>
                                {__('Insert')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Built-in Presenter fallback (when parent does not control Presenter externally) */}
            {localPresent && (
                <Presenter
                    content={deck}
                    start={localPresent.start}
                    fullscreen={localPresent.fullscreen}
                    onClose={() => setLocalPresent(null)}
                />
            )}
        </div>
    );
}
