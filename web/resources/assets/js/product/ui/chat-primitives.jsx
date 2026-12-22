import { useCallback, useEffect, useImperativeHandle, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconArrowLeft as ArrowLeft, IconArrowBackUp as ArrowBackUp, IconArrowDown as ArrowDown, IconArrowUp as ArrowUp, IconWaveSine as AudioLines, IconCheck as Check, IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconClock as Clock, IconCopy as Copy, IconCornerDownRight as CornerDownRight, IconFilePencil as FilePen, IconFileText as FileText, IconMovie as Film, IconInfoCircle as Info, IconLoader2 as Loader2, IconMicrophone as Mic, IconSchool as GraduationCap, IconRadio as Radio, IconMinus as Minus, IconDots as MoreHorizontal, IconPencil as Pencil, IconPlayerPlay as Play, IconPlus as Plus, IconRotate as RotateCcw, IconMoodSmile as SmilePlus, IconSparkles as Sparkles, IconSquare as Square, IconThumbDown as ThumbsDown, IconThumbUp as ThumbsUp, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { loadKatex, markdownToProductHtml, wholeWords } from '../../base/markdown';
import { announceCreditsExhausted, cn, api, humanError, isCreditsExhaustedCode, meterVoice, onPhone, requestHeaders, upload } from '../lib';
import { Button } from './button';
import { createRealtimeBuffer, isRealtimeQuotaOrAuthError, joinDictation, localeForSpeechRecognition, shortLanguageCode } from './dictation-helpers';
import { IconButton } from './icon-button';
import { usePill, AdaptiveContextMenu, AdaptiveHoverPill, ClickOutsidePopover, MenuDivider, MenuFooter, MenuPanel, MenuRowItem, ModalShell, QuickReactionBar, createContextAnchor } from '../components/ui/Overlays';
import { TaskLinkBubbleIcon } from '../components/ui/Icon';
import { computePopdownPlacement } from './popdown';
import { Tooltip } from './tooltip';
import { useAppDarkMode } from '../visuals/visual-dark-adapt.js';

/** Shared column width for full-page chat threads and composers (docs/DESIGN.md: 768 px). */
export const CHAT_COLUMN = 'mx-auto w-full max-w-[768px] px-4';

let mermaidLoader = null;
function loadMermaid() {
    if (!mermaidLoader) {
        mermaidLoader = import('mermaid').then((m) => m.default || m);
    }
    return mermaidLoader;
}

const SKIP_CITE_TAGS = new Set(['CODE', 'PRE', 'KBD', 'SCRIPT', 'STYLE', 'MATH', 'A', 'BUTTON']);

/**
 * Turns inline `[1]`, `[2]` references inside sanitized Markdown HTML into clickable citation buttons
 * without touching code blocks, links, or math nodes.
 */
function injectCitations(html, citations) {
    if (!Array.isArray(citations) || citations.length === 0 || !html || !/\[\d+\]/.test(html)) {
        return html;
    }
    const root = document.createElement('div');
    root.innerHTML = html;

    const walk = (node) => {
        if (node.nodeType === Node.ELEMENT_NODE) {
            if (SKIP_CITE_TAGS.has(node.tagName)) {
                return;
            }
            [...node.childNodes].forEach(walk);
            return;
        }
        if (node.nodeType !== Node.TEXT_NODE || !/\[\d+\]/.test(node.textContent || '')) {
            return;
        }
        const parts = (node.textContent || '').split(/(\[\d+\])/);
        const frag = document.createDocumentFragment();
        for (const part of parts) {
            const match = part.match(/^\[(\d+)\]$/);
            if (!match) {
                frag.appendChild(document.createTextNode(part));
                continue;
            }
            const idx = Number(match[1]) - 1;
            const source = citations[idx];
            if (!source) {
                frag.appendChild(document.createTextNode(part));
                continue;
            }
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'chat-cite';
            btn.setAttribute('data-cite-idx', String(idx));
            if (source.label) {
                btn.setAttribute('data-tooltip', source.label);
                btn.setAttribute('data-tooltip-side', 'top');
                btn.setAttribute('aria-label', source.label);
            }
            btn.textContent = match[1];
            frag.appendChild(btn);
        }
        node.parentNode?.replaceChild(frag, node);
    };

    walk(root);
    return root.innerHTML;
}

/** A code or a diagram on the whole screen: the code keeps its colours and wraps, the diagram zooms. */
function LargeView({ title, code = null, html = null, svg = null, width = 0, height = 0, onClose }) {
    const stage = useRef(null);
    const [zoom, setZoom] = useState(null);
    const [copied, setCopied] = useState(false);
    // It opens whole when it can be read whole, else at a size that reads, and scrolls.
    useLayoutEffect(() => {
        if (svg && stage.current) {
            const fit = Math.min((stage.current.clientWidth - 32) / width, (stage.current.clientHeight - 32) / height);
            setZoom(Math.min(2, Math.max(0.75, fit)));
        }
    }, [svg, width, height]);
    const by = (factor) => setZoom((z) => Math.min(4, Math.max(0.25, z * factor)));
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(code);
            setCopied(true);
            setTimeout(() => setCopied(false), 1600);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <ModalShell open onClose={onClose} title={title} width="100%" maxHeight="100%" className="h-full">
            <div className="flex h-full flex-col">
            <div className="flex shrink-0 items-center justify-end gap-1 pb-2" data-testid="large-view">
                {svg ? (
                    <>
                        <IconButton label="Réduire" onClick={() => by(1 / 1.25)}><Minus stroke={1.5} /></IconButton>
                        <span className="w-12 text-center text-xs text-[var(--ds-text-secondary)] tabular-nums" aria-live="polite">{Math.round((zoom || 1) * 100)}&nbsp;%</span>
                        <IconButton label="Agrandir" onClick={() => by(1.25)}><Plus stroke={1.5} /></IconButton>
                    </>
                ) : (
                    <Button variant="secondary" size="sm" onClick={copy}>{copied ? <Check stroke={1.5} /> : <Copy stroke={1.5} />}{copied ? __('Copied') : __('Copy')}</Button>
                )}
            </div>
            <div ref={stage} className="subtle-scroll flex min-h-0 flex-1 overflow-auto rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-0)]" tabIndex={0}>
                {svg ? (
                    <div
                        className="m-auto shrink-0 p-4 [&>svg]:block [&>svg]:h-auto! [&>svg]:w-full! [&>svg]:max-w-none!"
                        style={{ width: zoom ? width * zoom + 32 : undefined }}
                        // eslint-disable-next-line react/no-danger -- the drawing already shown in the thread
                        dangerouslySetInnerHTML={{ __html: svg }}
                    />
                ) : (
                    <pre className="min-w-0 flex-1 p-4 font-mono text-[13px] leading-relaxed break-words whitespace-pre-wrap text-[var(--ds-text-primary)] sm:p-6">
                        {/* eslint-disable-next-line react/no-danger -- the coloured code already shown in the thread */}
                        {html ? <code className="hljs" dangerouslySetInnerHTML={{ __html: html }} /> : <code>{code}</code>}
                    </pre>
                )}
            </div>
            </div>
        </ModalShell>
    );
}

/** Shared Markdown renderer for every chat surface: SmartCodeBlock (copy + fullscreen modal), table copy, KaTeX, Mermaid diagrams, and clickable [n] citations. */
export function ChatMarkdown({ text, scope = '', compact = false, citations = null, onCitationClick = null, localImages = true }) {
    const ref = useRef(null);
    const [large, setLarge] = useState(null); // What is open on the whole screen: a code or a diagram.
    const html = useMemo(() => {
        // Images of this site only, unless the text comes from the platform's own pages (CMS).
        const rendered = markdownToProductHtml(text || '', scope, { localImages });
        return citations?.length ? injectCitations(rendered, citations) : rendered;
    }, [text, scope, citations, localImages]);

    // A table wider than the screen fades at its right edge, as long as something is left to see there.
    useEffect(() => {
        const boxes = [...(ref.current?.querySelectorAll('.table-scroll') || [])];
        if (boxes.length === 0) return undefined;
        const read = (box) => box.toggleAttribute('data-more', box.scrollWidth - box.clientWidth - box.scrollLeft > 4);
        const onScroll = (e) => read(e.currentTarget);
        const sizes = new ResizeObserver((entries) => entries.forEach((entry) => read(entry.target)));
        boxes.forEach((box) => { sizes.observe(box); box.addEventListener('scroll', onScroll, { passive: true }); });
        return () => {
            sizes.disconnect();
            boxes.forEach((box) => box.removeEventListener('scroll', onScroll));
        };
    }, [html]);

    // Lazily load KaTeX (~270 KB) only when a document actually contains LaTeX math spans.
    useEffect(() => {
        const root = ref.current;
        if (!root) {
            return undefined;
        }
        const pending = [...root.querySelectorAll('.katex-pending[data-katex]')];
        if (pending.length === 0) {
            return undefined;
        }
        let cancelled = false;
        loadKatex().then((katex) => {
            if (cancelled) return;
            for (const el of pending) {
                const source = decodeURIComponent(el.getAttribute('data-katex') || '');
                const displayMode = el.getAttribute('data-katex-display') === '1';
                try {
                    el.innerHTML = wholeWords(katex.renderToString(source, { displayMode, throwOnError: false, output: 'mathml' }));
                    el.classList.remove('katex-pending');
                } catch {
                    // Keep escaped source text on invalid TeX.
                }
            }
        }).catch(() => {});
        return () => { cancelled = true; };
    }, [html]);

    // Lazily render any ```mermaid``` blocks into inline SVG diagrams without adding to initial bundle.
    useEffect(() => {
        const root = ref.current;
        if (!root) {
            return undefined;
        }
        const blocks = [...root.querySelectorAll('.mermaid-block[data-mermaid]')];
        if (blocks.length === 0) {
            return undefined;
        }
        let cancelled = false;
        loadMermaid().then(async (mermaid) => {
            if (cancelled) return;
            const dark = document.documentElement.dataset.mode === 'dark';
            mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: dark ? 'dark' : 'neutral' });
            for (let i = 0; i < blocks.length; i++) {
                if (cancelled) return;
                const el = blocks[i];
                const source = decodeURIComponent(el.getAttribute('data-mermaid') || '');
                const canvas = el.querySelector('.mermaid-canvas');
                if (!source.trim() || !canvas) continue;
                try {
                    const id = `mmd-${String(scope || 'm').replace(/[^a-z0-9]/gi, '')}-${i}-${Math.random().toString(36).slice(2, 7)}`;
                    const { svg } = await mermaid.render(id, source);
                    if (!cancelled && canvas) {
                        canvas.innerHTML = svg;
                    }
                } catch {
                    // Partial diagram while streaming or invalid syntax: keep fallback source.
                }
            }
        }).catch(() => {});
        return () => { cancelled = true; };
    }, [html, scope]);

    const appDarkMode = useAppDarkMode();

    // Lazily render any ```visual``` Napkin-style diagram blocks into crisp inline SVG (adapts to Light/Dark mode).
    useEffect(() => {
        const root = ref.current;
        if (!root) return undefined;
        const blocks = [...root.querySelectorAll('.visual-block[data-visual]')];
        if (blocks.length === 0) return undefined;
        let cancelled = false;
        Promise.all([
            import('../visuals/visual-spec.js'),
            import('../visuals/VisualRenderer.jsx'),
        ]).then(([{ parseVisualJson }, { renderVisualSvgString }]) => {
            if (cancelled) return;
            for (const el of blocks) {
                const raw = decodeURIComponent(el.getAttribute('data-visual') || '');
                const canvas = el.querySelector('.visual-canvas');
                if (!raw.trim() || !canvas) continue;
                try {
                    const spec = parseVisualJson(raw);
                    canvas.innerHTML = renderVisualSvgString(spec, { darkUi: appDarkMode, transparentBg: true, fitContent: true });
                    const svgEl = canvas.querySelector('svg');
                    if (svgEl) {
                        const naturalW = Number(svgEl.getAttribute('width')) || 1120;
                        svgEl.style.width = '100%';
                        svgEl.style.maxWidth = `${Math.max(240, naturalW)}px`;
                        svgEl.style.height = 'auto';
                        svgEl.style.display = 'block';
                        svgEl.style.margin = '0 auto';
                    }
                } catch {
                    // Partial visual JSON while streaming.
                }
            }
        }).catch(() => {});
        return () => { cancelled = true; };
    }, [html, scope, appDarkMode]);

    const onClick = useCallback(async (event) => {
        const visualCopyBtn = event.target?.closest?.('.visual-copy-canvas[data-visual]');
        if (visualCopyBtn) {
            event.preventDefault();
            const raw = decodeURIComponent(visualCopyBtn.getAttribute('data-visual') || '');
            const [{ parseVisualJson }, { compileVisualToDesignElements, canvasDimensions }, { setCanvasClipboard }] = await Promise.all([
                import('../visuals/visual-spec.js'),
                import('../visuals/visual-layouts.js'),
                import('../canvas/scene-geometry.js'),
            ]);
            const spec = parseVisualJson(raw);
            const dims = canvasDimensions(spec.aspectRatio || '16:9');
            const els = Array.isArray(spec.elements) && spec.elements.length > 0
                ? spec.elements
                : compileVisualToDesignElements(spec, { x: 0, y: 0, w: dims.width, h: dims.height }).elements;
            setCanvasClipboard(els);
            const prev = visualCopyBtn.textContent;
            visualCopyBtn.textContent = __('Copied');
            setTimeout(() => { visualCopyBtn.textContent = prev; }, 1600);
            return;
        }
        const visualSvgBtn = event.target?.closest?.('.visual-export-svg[data-visual]');
        if (visualSvgBtn) {
            event.preventDefault();
            const raw = decodeURIComponent(visualSvgBtn.getAttribute('data-visual') || '');
            const [{ parseVisualJson }, { exportVisualAsSvg }] = await Promise.all([
                import('../visuals/visual-spec.js'),
                import('../visuals/VisualRenderer.jsx'),
            ]);
            const spec = parseVisualJson(raw);
            exportVisualAsSvg(spec, { filename: spec.title });
            return;
        }
        const visualPngBtn = event.target?.closest?.('.visual-export-png[data-visual]');
        if (visualPngBtn) {
            event.preventDefault();
            const raw = decodeURIComponent(visualPngBtn.getAttribute('data-visual') || '');
            const [{ parseVisualJson }, { exportVisualAsPng }] = await Promise.all([
                import('../visuals/visual-spec.js'),
                import('../visuals/VisualRenderer.jsx'),
            ]);
            const spec = parseVisualJson(raw);
            await exportVisualAsPng(spec, { scale: 2, filename: spec.title });
            return;
        }
        const citeBtn = event.target?.closest?.('.chat-cite');
        if (citeBtn && onCitationClick && citations) {
            const idx = Number(citeBtn.getAttribute('data-cite-idx'));
            if (!Number.isNaN(idx) && citations[idx]) {
                onCitationClick(citations[idx], idx);
            }
            return;
        }
        const expandBtn = event.target?.closest?.('.code-expand');
        if (expandBtn) {
            event.preventDefault();
            const raw = expandBtn.getAttribute('data-code') || '';
            const lang = expandBtn.getAttribute('data-lang') || 'code';
            setLarge({ title: `Code ${lang}`, code: decodeURIComponent(raw), html: expandBtn.closest('.code-block')?.querySelector('pre code')?.innerHTML });
            return;
        }
        const drawing = (event.target?.closest?.('.diagram-open') || event.target?.closest?.('.mermaid-canvas, .visual-canvas'))
            ?.closest('.mermaid-block')?.querySelector('.mermaid-canvas svg, .visual-canvas svg');
        if (drawing) {
            event.preventDefault();
            const box = drawing.viewBox?.baseVal;
            const at = drawing.getBoundingClientRect();
            setLarge({ title: 'Schéma', svg: drawing.outerHTML, width: box?.width || at.width, height: box?.height || at.height });
            return;
        }
        const tableCopyBtn = event.target?.closest?.('.table-copy');
        if (tableCopyBtn) {
            event.preventDefault();
            const table = tableCopyBtn.closest('.table-wrap')?.querySelector('table');
            if (!table) return;
            const rows = [...table.querySelectorAll('tr')].map((tr) =>
                [...tr.querySelectorAll('th, td')].map((cell) => (cell.textContent || '').replace(/\s+/g, ' ').trim()).join('\t'),
            );
            try {
                await navigator.clipboard.writeText(rows.join('\n'));
                const prev = tableCopyBtn.textContent;
                tableCopyBtn.textContent = '✓ Copié';
                setTimeout(() => { tableCopyBtn.textContent = prev; }, 1600);
            } catch {
                toast.error(__('The text could not be copied.'));
            }
            return;
        }
        const btn = event.target?.closest?.('.code-copy');
        if (!btn) {
            return;
        }
        const raw = btn.getAttribute('data-code') || '';
        try {
            await navigator.clipboard.writeText(decodeURIComponent(raw));
            const prev = btn.textContent;
            btn.textContent = '✓ Copié';
            setTimeout(() => { btn.textContent = prev; }, 1600);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    }, [citations, onCitationClick]);

    // markdownToProductHtml renders without raw HTML and sanitizes everything it produces.
    return (
        <>
            <div
                ref={ref}
                className={cn('prose-thread break-words', compact && 'prose-thread-compact')}
                onClick={onClick}
                // eslint-disable-next-line react/no-danger
                dangerouslySetInnerHTML={{ __html: html }}
            />
            {large && <LargeView {...large} onClose={() => setLarge(null)} />}
        </>
    );
}

/** Shared top floating header bar for any chat surface: 48 px with progressive 76 px feather (zero hard border-b). */
export function ChatHeader({ left, right = null, compact = false, page = false, className }) {
    return (
        <header className={cn('relative z-20 shrink-0', className)}>
            <div
                aria-hidden="true"
                className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                style={{ height: 'var(--ds-header-feather-h)' }}
            />
            {/* On a phone, the header of a page shares its line with the button of the menu. */}
            <div className={cn('relative flex h-12 items-center gap-1.5', compact ? 'px-3' : 'px-4 sm:px-5', page && 'max-lg:h-14 max-lg:pl-[64px]')}>
                <div className="flex min-w-0 flex-1 items-center gap-1.5">{left}</div>
                {right && <div className="ml-auto flex shrink-0 items-center gap-1">{right}</div>}
            </div>
        </header>
    );
}

/** Hover/touch action row in normal flow under a user message bubble (matching ChatMessageActions style, never overlapping replies). */
export function ChatUserActions({ text, onStartEdit = null, disabled = false }) {
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            toast.success(__('Copied'));
            setTimeout(() => setCopied(false), 1500);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div className="-mr-1.5 flex h-7 items-center justify-end gap-0.5 opacity-0 transition-opacity duration-150 group-hover/user:opacity-100 focus-within:opacity-100 [@media(hover:none)]:opacity-100">
            {onStartEdit && (
                <IconButton
                    size="sm"
                    tooltip="top"
                    label={__('Edit')}
                    disabled={disabled}
                    onClick={onStartEdit}
                    data-testid="edit-user-message"
                >
                    <Pencil />
                </IconButton>
            )}
            <IconButton size="sm" tooltip="top" label={__('Copy')} onClick={copy}>
                {copied ? <Check className="text-[var(--ds-brand)]" /> : <Copy />}
            </IconButton>
        </div>
    );
}

/** Formats a thread timestamp into a calm Duet-style temporal label ("Aujourd’hui 07:22", "Hier 18:10", "jeu. 10 déc. à 19:45"). */
export function formatThreadDateLabel(iso) {
    if (!iso) return null;
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return null;
    const now = new Date();
    const time = date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    const startOf = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const dayDiff = Math.round((startOf(now) - startOf(date)) / 86400000);
    if (dayDiff === 0) return `Aujourd’hui ${time}`;
    if (dayDiff === 1) return `Hier ${time}`;
    const dayPart = date.toLocaleDateString('fr-FR', { weekday: 'short', day: 'numeric', month: 'short' });
    return `${dayPart} à ${time}`;
}

/** Centered subtle temporal divider between message groups (Claude Duet rhythm). */
export function ChatDateDivider({ label, className }) {
    if (!label) return null;
    return (
        <div className={cn('flex items-center justify-center pb-2 pt-6 first:pt-2', className)} data-testid="chat-date-divider">
            <span className="text-xs font-normal text-[var(--ds-text-muted)]">{label}</span>
        </div>
    );
}

/**
 * Claude Duet signature inline object link: mini visual thumbnail / page sheet / task ring
 * paired with a clean underlined accent link that opens the right Canvas or target route.
 */
export function DuetObjectLink({
    kind = 'document',
    title,
    meta = null,
    thumb = null,
    loading = false,
    needsAttention = false,
    nowrap = false,
    href = null,
    onClick = null,
    disabled = false,
    testId = undefined,
    className,
}) {
    const inner = (
        <>
            {kind === 'video' ? (
                <span className="relative inline-grid h-[18px] w-[28px] shrink-0 place-items-center overflow-hidden rounded-[4px] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] align-middle">
                    {thumb ? (
                        <>
                            <img src={thumb} alt="" className="size-full object-cover" />
                            <span className="pointer-events-none absolute inset-0 grid place-items-center bg-[var(--ds-scrim)]">
                                <Play className="ml-px size-2.5 fill-white text-white" aria-hidden />
                            </span>
                        </>
                    ) : loading ? (
                        <Loader2 className="size-3 animate-spin text-[var(--ds-brand)]" aria-hidden />
                    ) : (
                        <Film stroke={1.5} className="size-3 text-[var(--ds-text-secondary)]" aria-hidden />
                    )}
                </span>
            ) : kind === 'document' || kind === 'scenario' ? (
                <span className="relative inline-flex h-[16px] w-[14px] shrink-0 flex-col justify-center gap-[2px] overflow-hidden rounded-[3px] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-[2.5px] align-middle" aria-hidden="true">
                    {loading ? (
                        <Loader2 className="mx-auto size-2.5 animate-spin text-[var(--ds-brand)]" />
                    ) : (
                        <>
                            <span className="h-[1.5px] w-2 rounded-full bg-[var(--ds-text-primary)] opacity-75" />
                            <span className="h-[1.5px] w-full rounded-full bg-[var(--ds-text-muted)] opacity-55" />
                            <span className="h-[1.5px] w-2/3 rounded-full bg-[var(--ds-text-muted)] opacity-45" />
                        </>
                    )}
                </span>
            ) : (
                <span className="inline-flex shrink-0 items-center align-middle" aria-hidden="true">
                    <TaskLinkBubbleIcon color="var(--ds-accent)" size={14} />
                </span>
            )}
            <span
                className={cn(
                    'underline decoration-[color-mix(in_srgb,var(--ds-accent)_45%,transparent)] underline-offset-[3px] transition-colors group-hover/dlink:decoration-[var(--ds-accent)]',
                    nowrap ? 'whitespace-nowrap' : 'min-w-0 truncate',
                )}
            >
                {title}
            </span>
            {needsAttention && (
                <span className="size-1.5 shrink-0 rounded-full bg-[var(--ds-brand)]" aria-hidden="true" />
            )}
            {meta && (
                <span className="shrink-0 text-xs font-normal text-[var(--ds-text-muted)] no-underline">
                    {meta}
                </span>
            )}
        </>
    );

    const sharedClass = cn(
        'group/dlink inline-flex items-center gap-1.5 rounded-[var(--ds-radius-base)] px-1 py-0.5 text-left text-[14.5px] font-medium leading-snug text-[var(--ds-accent)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] disabled:cursor-default disabled:opacity-70',
        nowrap ? 'shrink-0 whitespace-nowrap' : '-mx-1 max-w-[calc(100%+0.5rem)]',
        className,
    );

    if (href) {
        return (
            <a href={href} onClick={onClick} className={sharedClass} data-testid={testId}>
                {inner}
            </a>
        );
    }

    return (
        <button type="button" onClick={onClick} disabled={disabled} className={sharedClass} data-testid={testId}>
            {inner}
        </button>
    );
}

/**
 * Claude Duet signature standalone deliverable card (cf. "Tout" feed "Préparer la semaine de Portia · Page"):
 * pastel preview stage (tilted 2-sheet editorial paper mockup for docs/scenarios, or clean 16:9 poster for videos)
 * + clean footer with 40×40 tinted icon tile, bold title, muted type subtitle, and ZERO "[Ouvrir]" button —
 * the whole card opens the artifact in the Canvas.
 */
export function DuetPreviewCard({
    kind = 'document',
    title,
    subtitle = null,
    excerpt = null,
    thumb = null,
    duration = null,
    status = 'ready',
    statusLabel = null,
    onClick = null,
    disabled = false,
    testId = undefined,
    className,
}) {
    const isVideo = kind === 'video';
    const isLoading = status === 'loading';
    const isFailed = status === 'failed';
    const isReady = status === 'ready';
    const excerptLines = Array.isArray(excerpt)
        ? excerpt.filter(Boolean).slice(0, 6)
        : (typeof excerpt === 'string' && excerpt.trim()
            ? excerpt.trim().split(/\r?\n/).map((l) => l.trim()).filter(Boolean).slice(0, 6)
            : []);

    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            data-testid={testId}
            className={cn(
                'group/duetcard relative mt-2.5 block w-full max-w-[448px] overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] text-left transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] disabled:cursor-default first:mt-0',
                className,
            )}
        >
            <span
                aria-hidden="true"
                className="pointer-events-none absolute inset-0 z-10 rounded-[var(--ds-radius-card)] shadow-[var(--ds-shadow-card-flat)]"
            />
            {isVideo ? (
                <div className="relative h-[168px] w-full overflow-hidden bg-[var(--ds-surface-0)]">
                    {thumb ? (
                        <img
                            src={thumb}
                            alt=""
                            className="size-full object-cover transition-transform duration-300 group-hover/duetcard:scale-[1.015]"
                        />
                    ) : (
                        <div className="grid size-full place-items-center bg-[var(--ds-tint-orange-tile)]">
                            {isLoading ? (
                                <span className="inline-flex items-center gap-2 rounded-full bg-[var(--ds-surface-glass)] px-3 py-1.5 text-xs font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)] backdrop-blur-xs">
                                    <span className="duet-wait-discs" aria-hidden="true"><span /><span /></span>
                                    <span>{statusLabel || 'Rendu en cours…'}</span>
                                </span>
                            ) : (
                                <Film stroke={1.5} className="size-9 text-[var(--ds-tint-orange-fg)] opacity-70" aria-hidden />
                            )}
                        </div>
                    )}
                    {thumb && isReady && (
                        <span className="pointer-events-none absolute inset-0 grid place-items-center">
                            <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-surface-glass)] text-[var(--ds-text-primary)] backdrop-blur-xs transition-transform duration-150 group-hover/duetcard:scale-105">
                                <Play stroke={1.5} className="ml-0.5 size-4 fill-current" aria-hidden />
                            </span>
                        </span>
                    )}
                    {thumb && isLoading && (
                        <span className="pointer-events-none absolute inset-0 grid place-items-center">
                            <span className="inline-flex items-center gap-2 rounded-full bg-[var(--ds-surface-glass)] px-3 py-1.5 text-xs font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)] backdrop-blur-xs">
                                <span className="duet-wait-discs" aria-hidden="true"><span /><span /></span>
                                <span>{statusLabel || 'Rendu en cours…'}</span>
                            </span>
                        </span>
                    )}
                    {duration && (
                        <span className="pointer-events-none absolute right-2.5 bottom-2.5 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] px-1.5 py-0.5 font-mono text-[12px] font-medium tabular-nums text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-tile-more)] backdrop-blur-xs">
                            {duration}
                        </span>
                    )}
                </div>
            ) : (
                <div className="relative h-[144px] w-full overflow-hidden bg-[var(--ds-surface-doc-stage)] px-7 pt-5">
                    {/* Back tilted sheet matching Claude Duet's stacked Page preview */}
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-8 top-4 bottom-[-12px] origin-bottom-left rotate-[-2.2deg] rounded-t-[8px] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] opacity-70 transition-transform duration-200 group-hover/duetcard:-translate-y-0.5 group-hover/duetcard:rotate-[-3.4deg] motion-reduce:transition-none motion-reduce:transform-none"
                    />
                    {/* Front crisp editorial paper mockup */}
                    <div className="relative flex h-full flex-col overflow-hidden rounded-t-[8px] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-4 pt-3.5 transition-transform duration-200 group-hover/duetcard:-translate-y-1 motion-reduce:transition-none motion-reduce:transform-none">
                        {isLoading ? (
                            <div className="flex items-center gap-2 pt-2 text-xs text-[var(--ds-text-secondary)]">
                                <span className="duet-wait-discs" aria-hidden="true"><span /><span /></span>
                                <span>{statusLabel || 'Rédaction en cours…'}</span>
                            </div>
                        ) : (
                            <>
                                {excerptLines.length > 0 ? (
                                    <div className="grid gap-1 overflow-hidden">
                                        {excerptLines.map((line, i) => (
                                            <p key={i} className="truncate text-xs leading-[18px] text-[var(--ds-text-secondary)]">
                                                {line}
                                            </p>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="mt-2.5 grid gap-1.5" aria-hidden="true">
                                        <span className="h-[5px] w-11/12 rounded-full bg-[var(--ds-fill-secondary)]" />
                                        <span className="h-[5px] w-4/5 rounded-full bg-[var(--ds-fill-secondary)]" />
                                        <span className="h-[5px] w-3/5 rounded-full bg-[var(--ds-fill-secondary)]" />
                                    </div>
                                )}
                            </>
                        )}
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 bottom-0 h-8 bg-gradient-to-t from-[var(--ds-surface-2)] via-[var(--ds-surface-2)]/80 to-transparent"
                        />
                    </div>
                </div>
            )}

            <div className="flex items-center gap-3 border-t border-[var(--ds-border-tile)] px-3.5 py-3">
                <span
                    className={cn(
                        'grid size-10 shrink-0 place-items-center rounded-[var(--ds-radius-tile)]',
                        isVideo
                            ? 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]'
                            : 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]',
                    )}
                    aria-hidden="true"
                >
                    {isVideo
                        ? <Film stroke={1.5} className="size-[18px]" />
                        : kind === 'course' ? <GraduationCap stroke={1.5} className="size-[18px]" />
                            : kind === 'webinar' ? <Radio stroke={1.5} className="size-[18px]" />
                                : <FileText stroke={1.5} className="size-[18px]" />}
                </span>
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-[14.5px] font-semibold leading-snug text-[var(--ds-text-primary)]">
                        {title}
                    </span>
                    {subtitle && (
                        <span
                            className={cn(
                                'mt-0.5 block truncate text-[12.5px] leading-snug',
                                isFailed ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-muted)]',
                            )}
                        >
                            {subtitle}
                        </span>
                    )}
                </span>
            </div>
        </button>
    );
}

/**
 * Claude Duet signature Proposal / Action Card (cf. "Recevoir ça chaque dimanche ?"):
 * elevated white card (`max-w-[576px]`, `rounded-composer`, `shadow-[var(--ds-shadow-card-flat)]`),
 * clean top-left 20px icon, bold title + muted subtitle, inner soft-gray spec sheet,
 * and borderless split footer (left subtle secondary pill, right solid primary pill).
 */
export function DuetProposalCard({
    icon: IconComp = null,
    title,
    subtitle = null,
    headerRight = null,
    children = null,
    footerLeft = null,
    footerRight = null,
    testId = undefined,
    className,
}) {
    return (
        <section
            data-testid={testId}
            className={cn(
                'motion-message mt-3 grid w-full max-w-[576px] gap-3 rounded-[var(--ds-radius-composer)] bg-[var(--ds-surface-popover)] p-4 shadow-[var(--ds-shadow-card-flat)] first:mt-0',
                className,
            )}
        >
            <div className="grid gap-1.5">
                {(IconComp || headerRight) && (
                    <div className="flex items-center justify-between gap-2">
                        {IconComp ? (
                            <IconComp stroke={1.5} className="size-5 shrink-0 text-[var(--ds-text-primary)]" aria-hidden="true" />
                        ) : <span />}
                        {headerRight}
                    </div>
                )}
                {title && (
                    <h3 className="text-[15.5px] font-semibold leading-snug tracking-[-0.01em] text-[var(--ds-text-primary)]">
                        {title}
                    </h3>
                )}
                {subtitle && (
                    <p className="text-[13.5px] leading-relaxed text-[var(--ds-text-secondary)]">
                        {subtitle}
                    </p>
                )}
            </div>
            {children}
            {(footerLeft || footerRight) && (
                <div className="flex flex-wrap items-center justify-between gap-2 pt-0.5">
                    <div className="flex items-center gap-1.5">{footerLeft}</div>
                    <div className="ml-auto flex items-center gap-1.5">{footerRight}</div>
                </div>
            )}
        </section>
    );
}

/** Soft-gray inner specification box inside a DuetProposalCard (cf. Nom / Fréquence / Instructions). */
export function DuetSpecSheet({ children, className, testId = undefined }) {
    return (
        <div
            data-testid={testId}
            className={cn(
                'grid gap-2.5 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-bubble-assistant)] px-3.5 py-3 text-[14px] leading-5',
                className,
            )}
        >
            {children}
        </div>
    );
}

/** Single label-over-value pair inside a DuetSpecSheet. */
export function DuetSpecRow({ label, children, className }) {
    return (
        <div className={cn('grid gap-0.5', className)}>
            <span className="text-[12px] font-normal leading-4 text-[var(--ds-text-muted)]">{label}</span>
            <div className="text-[14px] leading-5 text-[var(--ds-text-primary)]">{children}</div>
        </div>
    );
}

/** Centered quiet Claude Duet system event line (e.g. "Vous avez choisi ..."). */
export function DuetSystemNotice({ children, testId = undefined, className }) {
    return (
        <div
            data-testid={testId}
            className={cn(
                'mt-2.5 flex min-w-0 flex-wrap items-center justify-center gap-x-1.5 gap-y-1 px-2 py-1 text-center text-xs text-[var(--ds-text-muted)] first:mt-0',
                className,
            )}
        >
            {children}
        </div>
    );
}

/**
 * Claude Duet signature stepped icon-rail progress card (cf. "Outil du jour"):
 * soft-gray rounded card (`--ds-surface-bubble-assistant`, 20 px radius),
 * muted eyebrow + bold title, horizontal icon-rail (completed pastel-blue circles + blue connectors,
 * active larger solid primary circle, upcoming neutral dots + gray connectors),
 * and calm explanatory text + optional action link.
 */
export function DuetProgressCard({
    eyebrow = null,
    title,
    steps = [],
    activeIndex = 0,
    description = null,
    action = null,
    tone = 'default',
    compact = false,
    // Nothing moves: it waits, for its turn or for its reader.
    still = false,
    // The real pictures of the work, at the top: the row of icons leaves its place to a thin bar.
    media = null,
    testId = 'duet-progress-card',
    className,
}) {
    // A half (0.5) lights no step: those before are done, the next one is not known yet.
    const clamped = steps.length > 0 ? Math.max(0, Math.min(activeIndex, steps.length - 1)) : 0;
    const isError = tone === 'error';

    return (
        <div
            role="status"
            aria-live="polite"
            data-testid={testId}
            className={cn(
                'motion-message grid w-full max-w-[468px] rounded-[var(--ds-radius-briefing)] text-left',
                isError
                    ? 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]'
                    : 'bg-[var(--ds-surface-bubble-assistant)] text-[var(--ds-text-primary)]',
                compact ? 'gap-2.5 px-4 py-3.5' : 'gap-3.5 px-5 py-4',
                className,
            )}
        >
            <div className="flex items-start justify-between gap-3">
                <div className="grid min-w-0 gap-0.5">
                    {eyebrow && (
                        <span className={cn('text-[12.5px] font-normal leading-4', isError ? 'text-[var(--ds-danger)] opacity-85' : 'text-[var(--ds-text-muted)]')}>
                            {eyebrow}
                        </span>
                    )}
                    {title && (
                        <p className={cn('text-[15px] font-semibold leading-snug tracking-[-0.01em]', isError ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-primary)]')}>
                            {title}
                        </p>
                    )}
                </div>
                {action && <div className="shrink-0">{action}</div>}
            </div>

            {media && <div className={cn('order-first overflow-hidden rounded-[var(--ds-radius-card)]', compact ? '-mx-2 -mt-1.5' : '-mx-2.5 -mt-1.5')}>{media}</div>}
            {media && steps.length > 0 && (
                <span className="flex gap-1" role="img" aria-label={`Étape ${Math.ceil(clamped) + 1} sur ${steps.length}`}>
                    {steps.map((step, i) => <span key={i} className={cn('h-1 flex-1 rounded-full', i <= clamped ? 'bg-[var(--ds-fill-primary)]' : 'bg-[var(--ds-border-strong)] opacity-60')} />)}
                </span>
            )}
            {!media && steps.length > 0 && (
                <ol className="flex items-center" aria-label={eyebrow || title || 'Progression'}>
                    {steps.map((step, i) => {
                        const IconComp = step.icon;
                        const label = typeof step.label === 'function' ? step.label() : step.label;
                        const isDone = i < clamped;
                        const isCurrent = i === clamped;
                        return (
                            <li key={`${label}-${i}`} className={cn('flex items-center', i < steps.length - 1 && 'flex-1')}>
                                <Tooltip label={label} side="top">
                                    <span
                                        aria-current={isCurrent ? 'step' : undefined}
                                        aria-label={label}
                                        className={cn(
                                            'relative grid shrink-0 place-items-center rounded-full transition-all duration-300',
                                            isCurrent
                                                ? cn(
                                                    steps.length > 6 ? 'size-9' : compact ? 'size-10' : 'size-11',
                                                    isError
                                                        ? 'bg-[var(--ds-danger)] text-[var(--ds-on-brand)]'
                                                        : 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)]',
                                                )
                                                : isDone
                                                    ? cn(
                                                        steps.length > 6 ? 'size-6' : compact ? 'size-8' : 'size-9',
                                                        'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-text-primary)]',
                                                    )
                                                    : 'size-3 bg-[var(--ds-border-strong)] opacity-60',
                                        )}
                                    >
                                        {(isCurrent || isDone) && IconComp && (
                                            <IconComp
                                                stroke={1.5}
                                                className={cn('relative', isCurrent ? 'size-[19px]' : steps.length > 6 ? 'size-3.5' : 'size-[17px]')}
                                                aria-hidden="true"
                                            />
                                        )}
                                    </span>
                                </Tooltip>
                                {i < steps.length - 1 && (
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            steps.length > 6 ? 'mx-1 min-w-1' : 'mx-1.5 min-w-[10px]',
                                            'h-[2.5px] flex-1 rounded-full transition-colors duration-300',
                                            isDone
                                                ? 'bg-[var(--ds-tint-blue-fg)] opacity-80'
                                                : 'bg-[var(--ds-border-strong)] opacity-45',
                                        )}
                                    />
                                )}
                            </li>
                        );
                    })}
                </ol>
            )}

            {description && (
                <p className={cn('text-[13.5px] leading-relaxed', isError ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-secondary)]')}>
                    {description}
                </p>
            )}
        </div>
    );
}

/** Splits an optional leading markdown reply quote (`> excerpt\n\nreply`) for Claude Duet's reply-quote header. */
function splitReplyQuote(raw) {
    if (typeof raw !== 'string' || !raw.startsWith('> ')) {
        return { quote: null, body: raw };
    }
    const splitIdx = raw.indexOf('\n\n');
    if (splitIdx < 0) {
        return { quote: null, body: raw };
    }
    const quoteLines = raw.slice(0, splitIdx).split('\n');
    if (!quoteLines.every((l) => l.startsWith('> '))) {
        return { quote: null, body: raw };
    }
    const quote = quoteLines.map((l) => l.slice(2)).join(' ').trim();
    const body = raw.slice(splitIdx + 2).trim();
    return quote && body ? { quote, body } : { quote: null, body: raw };
}

/** Shared user bubble primitive with Claude Duet 18 px pill, reply-quote header, hover corner pill (Reply + Edit + More), and right-click AdaptiveContextMenu. */
export function ChatUserBubble({ text, compact = false, attachments = null, actions = null, timestamp = null, onEdit = null, onReply = null, editDisabled = false, className, children = null }) {
    const [ctxAnchor, setCtxAnchor] = useState(null);
    const [menuOpen, setMenuOpen] = useState(false);
    const [copied, setCopied] = useState(false);
    const { quote: replyQuote, body: displayBody } = useMemo(() => splitReplyQuote(text), [text]);
    const copyText = async () => {
        if (!text) return;
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            toast.success(__('Copied'));
            setTimeout(() => setCopied(false), 1500);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const [pillShown, pillProps] = usePill(menuOpen);
    const showHoverPill = Boolean(text && !actions && pillShown);
    return (
        <div
            onContextMenu={text ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            {...pillProps}
            className={cn('motion-message group/user relative grid justify-items-end gap-1.5', className)}
        >
            {attachments && (
                <div className="flex max-w-[85%] flex-wrap justify-end gap-2">{attachments}</div>
            )}
            {replyQuote && (
                <div className="flex max-w-[78%] items-center gap-1.5 pr-1 text-xs text-[var(--ds-text-muted)]" data-testid="user-reply-quote">
                    <CornerDownRight stroke={1.5} className="size-3 shrink-0" aria-hidden="true" />
                    <span className="truncate">{replyQuote}</span>
                </div>
            )}
            {text && (
                <div className="relative flex max-w-[85%] items-center justify-end gap-2">
                    <div
                        tabIndex={actions ? undefined : 0}
                        role="group"
                        aria-label="Votre message"
                        data-testid="user-bubble"
                        className={cn(
                            'relative min-w-0 outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)] whitespace-pre-wrap break-words rounded-[var(--ds-radius-bubble)] bg-[var(--ds-surface-bubble-user)] px-3.5 py-2 text-[var(--ds-text-primary)]',
                            compact ? 'text-[14px] leading-5' : 'text-[15px] leading-[22px]',
                        )}
                    >
                        {displayBody}
                        {showHoverPill && (
                            <AdaptiveHoverPill side="user">
                                {timestamp && <span className="hidden px-1.5 text-xs text-[var(--ds-text-muted)] sm:inline">{timestamp}</span>}
                                {onReply && (
                                    <IconButton
                                        tooltip="top"
                                        label={__('Reply')}
                                        onClick={() => onReply(text)}
                                        data-testid="reply-user-message"
                                    >
                                        <ArrowBackUp stroke={1.5} />
                                    </IconButton>
                                )}
                                {onEdit && (
                                    <IconButton
                                        tooltip="top"
                                        label={__('Edit')}
                                        disabled={editDisabled}
                                        onClick={onEdit}
                                        data-testid="edit-user-message"
                                    >
                                        <Pencil stroke={1.5} />
                                    </IconButton>
                                )}
                                <ClickOutsidePopover
                                    open={menuOpen}
                                    onClose={() => setMenuOpen(false)}
                                    side="bottom"
                                    align="end"
                                    popover={(
                                        <MenuPanel>
                                            <MenuRowItem icon={copied ? Check : Copy} label={__('Copy')} onPress={() => { setMenuOpen(false); copyText(); }} />
                                            {onReply && (
                                                <MenuRowItem icon={ArrowBackUp} label={__('Reply')} onPress={() => { setMenuOpen(false); onReply(text); }} />
                                            )}
                                            {onEdit && !editDisabled && (
                                                <MenuRowItem icon={Pencil} label={__('Edit')} onPress={() => { setMenuOpen(false); onEdit(); }} />
                                            )}
                                            {timestamp && (
                                                <>
                                                    <MenuDivider />
                                                    <MenuFooter text={timestamp} />
                                                </>
                                            )}
                                        </MenuPanel>
                                    )}
                                >
                                    <IconButton
                                        tooltip="top"
                                        label={__('More actions')}
                                        active={menuOpen}
                                        onClick={() => setMenuOpen((o) => !o)}
                                        data-testid="user-message-more"
                                    >
                                        <MoreHorizontal stroke={1.5} />
                                    </IconButton>
                                </ClickOutsidePopover>
                            </AdaptiveHoverPill>
                        )}
                    </div>
                </div>
            )}
            {children}
            {actions}
            {text && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    <MenuPanel>
                        <MenuRowItem icon={Copy} label={__('Copy')} onPress={() => { setCtxAnchor(null); copyText(); }} />
                        {onReply && (
                            <MenuRowItem icon={ArrowBackUp} label={__('Reply')} onPress={() => { setCtxAnchor(null); onReply(text); }} />
                        )}
                        {onEdit && !editDisabled && (
                            <MenuRowItem icon={Pencil} label={__('Edit')} onPress={() => { setCtxAnchor(null); onEdit(); }} />
                        )}
                        {timestamp && (
                            <>
                                <MenuDivider />
                                <MenuFooter text={timestamp} />
                            </>
                        )}
                    </MenuPanel>
                </AdaptiveContextMenu>
            )}
        </div>
    );
}

/** Three staggered pulsing dots while waiting for the first streamed token. */
export function ChatStreamingDots({ label }) {
    return (
        <span className="inline-flex gap-1 py-2" aria-label={label}>
            {[0, 1, 2].map((i) => (
                <span key={i} className="size-1.5 animate-pulse rounded-full bg-[var(--ds-text-muted)]" style={{ animationDelay: `${i * 150}ms` }} />
            ))}
        </span>
    );
}

/** Claude Duet ActionableErrorCard inside an assistant turn: calm elevated card with contextual recovery CTAs, model switch & expandable details. */
export function ChatErrorBanner({
    message,
    heading = 'La réponse a été interrompue',
    className,
    details = null,
    onRetry = null,
    retryModels = null,
    onRetryWithModel = null,
    disabled = false,
    creditsBack = false,
}) {
    const [showDetails, setShowDetails] = useState(false);
    const [modelMenuOpen, setModelMenuOpen] = useState(false);
    const text = String(message || '');
    const isCredits = /crédit|quota|forfait|solde|exhausted|402/i.test(text);
    const title = isCredits ? 'Crédits insuffisants' : heading;
    // Without credit a new try fails again: only what brings the credit back is offered.
    const blocked = isCredits && !creditsBack;
    const hasModelSwitch = !blocked && !disabled && Array.isArray(retryModels) && retryModels.length > 1 && Boolean(onRetryWithModel);

    return (
        <section
            role="alert"
            data-testid="actionable-error-card"
            className={cn('motion-message mt-2.5 grid w-full max-w-[540px] gap-3 rounded-[var(--ds-radius-composer)] bg-[var(--ds-surface-0)] p-4 shadow-[var(--ds-shadow-card-flat)] first:mt-0', className)}
        >
            <div className="grid gap-1">
                <div className="flex items-center gap-2">
                    <CircleAlert stroke={1.5} className="size-[18px] shrink-0 text-[var(--ds-danger)]" aria-hidden="true" />
                    <h4 className="text-[14.5px] font-semibold leading-snug text-[var(--ds-text-primary)]">{title}</h4>
                </div>
                <p className="text-[13.5px] leading-relaxed text-[var(--ds-text-secondary)]">{text}</p>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                {blocked && (
                    <Button
                        type="button"
                        variant="primary"
                        size="sm"
                        onClick={() => announceCreditsExhausted('credits_exhausted')}
                    >
                        Recharger les crédits
                    </Button>
                )}
                {onRetry && !disabled && !blocked && (
                    <Button
                        type="button"
                        variant="primary"
                        size="sm"
                        onClick={onRetry}
                    >
                        <RotateCcw stroke={1.5} className="size-3.5" />
                        {__('Try again')}
                    </Button>
                )}
                {hasModelSwitch && (
                    <ClickOutsidePopover
                        open={modelMenuOpen}
                        onClose={() => setModelMenuOpen(false)}
                        side="bottom"
                        align="start"
                        popover={(
                            <MenuPanel>
                                {retryModels.slice(0, 5).map((m) => (
                                    <MenuRowItem
                                        key={m.key}
                                        icon={Sparkles}
                                        label={m.name}
                                        onPress={() => {
                                            setModelMenuOpen(false);
                                            onRetryWithModel(m.key, m.default_effort);
                                        }}
                                    />
                                ))}
                            </MenuPanel>
                        )}
                    >
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setModelMenuOpen((v) => !v)}
                        >
                            Changer de modèle
                        </Button>
                    </ClickOutsidePopover>
                )}
                {details && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setShowDetails((v) => !v)}
                    >
                        {showDetails ? 'Masquer les détails' : 'Voir les détails'}
                    </Button>
                )}
            </div>

            {showDetails && details && (
                <pre className="chat-scroll max-h-36 overflow-auto rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-0)] px-3 py-2 font-mono text-[12px] text-[var(--ds-text-muted)] shadow-[var(--ds-shadow-card-flat)]">
                    {details}
                </pre>
            )}
        </section>
    );
}

/** Platform/system note card inside a thread (flat Card without drop shadow). */
export function ChatNoteCard({ tone = 'info', icon: CustomIcon = null, className, children, testId = 'platform-note' }) {
    const styles = {
        error: { icon: CircleAlert, iconClass: 'text-[var(--ds-danger)]', box: 'bg-[var(--ds-danger-bg)]' },
        success: { icon: CircleCheck, iconClass: 'text-[var(--ds-green)]', box: 'bg-[var(--ds-surface-0)] shadow-[var(--ds-shadow-card-flat)]' },
        info: { icon: Info, iconClass: 'text-[var(--ds-text-muted)]', box: 'bg-[var(--ds-surface-0)] shadow-[var(--ds-shadow-card-flat)]' },
    }[tone] || { icon: Info, iconClass: 'text-[var(--ds-text-muted)]', box: 'bg-[var(--ds-surface-0)] shadow-[var(--ds-shadow-card-flat)]' };
    const Icon = CustomIcon || styles.icon;
    return (
        <div className={cn('flex items-start gap-3 rounded-[var(--ds-radius-card)] px-3.5 py-3 text-sm leading-6', styles.box, className)} data-testid={testId}>
            <Icon className={cn('mt-0.5 size-[18px] shrink-0', styles.iconClass)} aria-hidden="true" />
            <div className="min-w-0 flex-1 whitespace-pre-line text-[var(--ds-text-primary)]">{children}</div>
        </div>
    );
}

/** Shared action bar under a finished assistant answer: copy, regenerate, canvas, thumbs, and metadata. */
export function ChatMessageActions({ text, last = false, meta = null, regenerate = null, onRegenerate = null, onOpenCanvas = null, feedback = null, onRate = null }) {
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            toast.success(__('Copied'));
            setTimeout(() => setCopied(false), 1500);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div
            className={cn(
                '-ml-1.5 mt-1.5 flex min-h-7 flex-wrap items-center gap-0.5 transition-opacity duration-150 [@media(hover:none)]:opacity-100',
                !last && 'opacity-0 group-hover/answer:opacity-100 focus-within:opacity-100',
            )}
        >
            <IconButton size="sm" tooltip="top" label={__('Copy')} onClick={copy}>
                {copied ? <Check className="text-[var(--ds-brand)]" /> : <Copy />}
            </IconButton>
            {last && (regenerate || (onRegenerate && (
                <IconButton size="sm" tooltip="top" label={__('Regenerate')} onClick={onRegenerate}><RotateCcw /></IconButton>
            )))}
            {onOpenCanvas && (
                <IconButton size="sm" tooltip="top" label={__('Open in the canvas')} onClick={onOpenCanvas}><FilePen /></IconButton>
            )}
            {onRate && (
                <>
                    <IconButton size="sm" tooltip="top" label={__('Good answer')} aria-pressed={feedback === 'up'} onClick={() => onRate(feedback === 'up' ? null : 'up')}>
                        <ThumbsUp className={cn(feedback === 'up' && 'fill-current text-[var(--ds-brand)]')} />
                    </IconButton>
                    <IconButton size="sm" tooltip="top" label={__('Bad answer')} aria-pressed={feedback === 'down'} onClick={() => onRate(feedback === 'down' ? null : 'down')}>
                        <ThumbsDown className={cn(feedback === 'down' && 'fill-current text-[var(--ds-danger)]')} />
                    </IconButton>
                </>
            )}
            {meta && <span className="ml-2 text-xs text-[var(--ds-text-muted)]/72">{meta}</span>}
        </div>
    );
}

/** Shared assistant turn wrapper with Claude Duet grouped soft-gray reply sheet, inline object links, floating AdaptiveHoverPill (React · Reply · More), QuickReactionBar, and MenuPanel. */
export function ChatAssistantTurn({
    className,
    leading = null,
    text = '',
    scope = '',
    compact = false,
    streaming = false,
    streamingLabel = '',
    hasActivity = false,
    citations = null,
    onCitationClick = null,
    inlineAttachments = null,
    afterText = null,
    error = null,
    onRetry = null,
    retryDisabled = false,
    creditsBack = false,
    actions = null,
    timestamp = null,
    meta = null,
    onOpenCanvas = null,
    onReply = null,
    feedback = null,
    onRate = null,
    retryModels = null,
    onRetryWithModel = null,
    canRegenerate = false,
    clusterPos = 'single',
    testId = 'assistant-message',
}) {
    const [ctxAnchor, setCtxAnchor] = useState(null);
    const [menuOpen, setMenuOpen] = useState(false);
    const [reactOpen, setReactOpen] = useState(false);
    // The menu shows the models to try again with.
    const [picking, setPicking] = useState(false);
    const [copied, setCopied] = useState(false);

    const copyText = async () => {
        if (!text) return;
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            toast.success(__('Copied'));
            setTimeout(() => setCopied(false), 1500);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };

    const handleQuickReaction = (emoji) => {
        setReactOpen(false);
        const value = emoji === '👍' ? 'up' : 'down';
        onRate?.(feedback === value ? null : value);
    };

    const activeEmoji = feedback === 'up' ? '👍' : feedback === 'down' ? '👎' : null;
    const footerMeta = [meta, timestamp].filter(Boolean).join(' · ') || null;
    const useDuetPill = !actions && !streaming && Boolean(text);
    const [pillShown, pillProps] = usePill(menuOpen || reactOpen);
    const showHoverPill = useDuetPill && pillShown;
    const clusterRadius = clusterPos === 'first'
        ? 'rounded-[var(--ds-radius-bubble)] rounded-bl-[6px]'
        : clusterPos === 'middle'
            ? 'rounded-[var(--ds-radius-bubble)] rounded-l-[6px]'
            : clusterPos === 'last'
                ? 'rounded-[var(--ds-radius-bubble)] rounded-tl-[6px]'
                : 'rounded-[var(--ds-radius-bubble)]';

    return (
        <div
            onContextMenu={text ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            className={cn('motion-message group/answer relative min-w-0', className)}
            data-testid={testId}
        >
            {leading}
            {(text || inlineAttachments) && (
                <div
                    {...pillProps}
                    tabIndex={useDuetPill ? 0 : undefined}
                    role={useDuetPill ? 'group' : undefined}
                    aria-label={useDuetPill ? 'Réponse de l’assistant' : undefined}
                    className={cn(
                        'relative w-fit max-w-full outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)] bg-[var(--ds-surface-bubble-assistant)] text-[var(--ds-text-primary)]',
                        clusterRadius,
                        compact ? 'px-3.5 py-2.5' : 'px-4 py-3',
                    )}
                    data-reply-sheet="filled"
                >
                    {text && (
                        <div data-assistant-prose="" className={cn(streaming && 'duet-streaming-fade')}>
                            <ChatMarkdown
                                text={text}
                                scope={scope}
                                compact={compact}
                                citations={citations}
                                onCitationClick={onCitationClick}
                            />
                        </div>
                    )}
                    {inlineAttachments && (
                        <div className={cn('flex flex-wrap items-center gap-x-3 gap-y-1.5', text && 'mt-2')}>
                            {inlineAttachments}
                        </div>
                    )}
                    {activeEmoji && (
                        <button
                            type="button"
                            onClick={() => handleQuickReaction(activeEmoji)}
                            aria-label={`Retirer la réaction ${activeEmoji}`}
                            className="mt-2 inline-flex hit h-6 items-center gap-1 rounded-full bg-[var(--ds-surface-2)] px-2 text-xs leading-none shadow-[var(--ds-shadow-card-flat)] transition-transform hover:scale-105"
                            data-testid="assistant-reaction-badge"
                        >
                            <span>{activeEmoji}</span>
                        </button>
                    )}
                    {showHoverPill && (
                        <AdaptiveHoverPill side="agent">
                            {onRate && (
                                <ClickOutsidePopover
                                    open={reactOpen}
                                    onClose={() => setReactOpen(false)}
                                    side="top"
                                    align="end"
                                    popover={(
                                        <QuickReactionBar
                                            activeEmojis={activeEmoji ? [activeEmoji] : []}
                                            onSelect={handleQuickReaction}
                                        />
                                    )}
                                >
                                    <IconButton
                                        tooltip="top"
                                        label="Réagir"
                                        active={reactOpen || Boolean(activeEmoji)}
                                        onClick={() => { setMenuOpen(false); setReactOpen((o) => !o); }}
                                        data-testid="assistant-react-trigger"
                                    >
                                        <SmilePlus stroke={1.5} />
                                    </IconButton>
                                </ClickOutsidePopover>
                            )}
                            {onReply ? (
                                <IconButton
                                    tooltip="top"
                                    label={__('Reply')}
                                    onClick={() => onReply(text)}
                                    data-testid="assistant-reply-btn"
                                >
                                    <ArrowBackUp stroke={1.5} />
                                </IconButton>
                            ) : onOpenCanvas ? (
                                <IconButton
                                    tooltip="top"
                                    label={__('Open in the canvas')}
                                    onClick={onOpenCanvas}
                                    data-testid="assistant-open-canvas"
                                >
                                    <FilePen stroke={1.5} />
                                </IconButton>
                            ) : (
                                <IconButton
                                    tooltip="top"
                                    label={__('Copy')}
                                    onClick={copyText}
                                    data-testid="assistant-copy-btn"
                                >
                                    {copied ? <Check stroke={1.5} className="text-[var(--ds-brand)]" /> : <Copy stroke={1.5} />}
                                </IconButton>
                            )}
                            <ClickOutsidePopover
                                open={menuOpen}
                                onClose={() => setMenuOpen(false)}
                                side="bottom"
                                align="end"
                                popover={picking ? (
                                    <MenuPanel>
                                        <MenuRowItem icon={ArrowLeft} label="Réessayer avec…" onPress={() => setPicking(false)} />
                                        <MenuDivider />
                                        {retryModels.map((m) => (
                                            <MenuRowItem
                                                key={m.key}
                                                icon={Sparkles}
                                                label={m.name}
                                                onPress={() => { setMenuOpen(false); onRetryWithModel(m.key, m.default_effort); }}
                                            />
                                        ))}
                                    </MenuPanel>
                                ) : (
                                    <MenuPanel>
                                        <MenuRowItem icon={copied ? Check : Copy} label={__('Copy')} onPress={() => { setMenuOpen(false); copyText(); }} />
                                        {onReply && (
                                            <MenuRowItem icon={ArrowBackUp} label={__('Reply')} onPress={() => { setMenuOpen(false); onReply(text); }} />
                                        )}
                                        {onOpenCanvas && (
                                            <MenuRowItem icon={FilePen} label={__('Open in the canvas')} onPress={() => { setMenuOpen(false); onOpenCanvas(); }} />
                                        )}
                                        {canRegenerate && onRetry && !retryDisabled && (
                                            <MenuRowItem icon={RotateCcw} label={__('Regenerate')} onPress={() => { setMenuOpen(false); onRetry(); }} />
                                        )}
                                        {canRegenerate && !retryDisabled && Array.isArray(retryModels) && retryModels.length > 1 && onRetryWithModel && (
                                            <MenuRowItem icon={Sparkles} label="Réessayer avec…" onPress={() => setPicking(true)} />
                                        )}
                                        {footerMeta && (
                                            <>
                                                <MenuDivider />
                                                <MenuFooter text={footerMeta} />
                                            </>
                                        )}
                                    </MenuPanel>
                                )}
                            >
                                <IconButton
                                    tooltip="top"
                                    label={__('More actions')}
                                    active={menuOpen}
                                    onClick={() => { setReactOpen(false); setPicking(false); setMenuOpen((o) => !o); }}
                                    data-testid="assistant-message-more"
                                >
                                    <MoreHorizontal stroke={1.5} />
                                </IconButton>
                            </ClickOutsidePopover>
                        </AdaptiveHoverPill>
                    )}
                </div>
            )}
            {streaming && !text && !hasActivity && (
                <div
                    className="inline-flex items-center gap-2 rounded-full bg-[var(--ds-surface-2)] px-3.5 py-2 text-[13.5px] text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)]"
                    aria-label={streamingLabel}
                >
                    <span className="duet-wait-discs" aria-hidden="true"><span /><span /></span>
                    <span>{streamingLabel || 'Réflexion en cours'}</span>
                </div>
            )}
            {afterText}
            {error && (
                <ChatErrorBanner
                    message={error}
                    onRetry={onRetry}
                    retryModels={retryModels}
                    onRetryWithModel={onRetryWithModel}
                    disabled={retryDisabled}
                    creditsBack={creditsBack}
                />
            )}
            {actions}
            {text && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    <MenuPanel>
                        <MenuRowItem icon={Copy} label={__('Copy')} onPress={() => { setCtxAnchor(null); copyText(); }} />
                        {onReply && (
                            <MenuRowItem icon={ArrowBackUp} label={__('Reply')} onPress={() => { setCtxAnchor(null); onReply(text); }} />
                        )}
                        {onOpenCanvas && (
                            <MenuRowItem icon={FilePen} label={__('Open in the canvas')} onPress={() => { setCtxAnchor(null); onOpenCanvas(); }} />
                        )}
                        {onRetry && !retryDisabled && (
                            <MenuRowItem icon={RotateCcw} label={__('Regenerate')} onPress={() => { setCtxAnchor(null); onRetry(); }} />
                        )}
                        {footerMeta && (
                            <>
                                <MenuDivider />
                                <MenuFooter text={footerMeta} />
                            </>
                        )}
                    </MenuPanel>
                </AdaptiveContextMenu>
            )}
        </div>
    );
}

/** The round button of the composer: talk, send, stop. Always the same black. */
const ROUND = 'grid shrink-0 place-items-center rounded-full transition-colors duration-[var(--ds-dur-hover)]';

/**
 * Shared floating composer: 14 px Duet rounded card, soft shadow, auto-growing textarea,
 * optional live run status & queued messages deck above, reply quote strip, left/right action bars,
 * and Voice-to-Send/Stop circular button.
 */
export function ChatComposer({
    text,
    setText,
    onSend,
    onStop = null,
    onVoice = null,
    running = false,
    sending = false,
    disabled = false,
    canSend = null,
    queued = [],
    onRemoveQueued = null,
    onResumeQueued = null,
    queuePaused = false,
    stopping = false,
    runHint = null,
    placeholder = '',
    ariaLabel = '',
    maxLength = undefined,
    compact = false,
    autoFocus = true,
    header = null,
    topTray = null,
    quote = '',
    onClearQuote = null,
    leftActions = null,
    rightActions = null,
    panel = null,
    onKeyDownExtra = null,
    onPaste = null,
    onDropFiles = null,
    onBlur = null,
    textareaRef = null,
}) {
    const innerArea = useRef(null);
    const area = textareaRef || innerArea;
    const [over, setOver] = useState(false);

    useEffect(() => {
        const el = area.current;
        if (!el) {
            return undefined;
        }
        const fit = () => {
            el.style.height = 'auto';
            const maxH = Math.max(96, Math.round(window.innerHeight / (compact ? 4.2 : 3)));
            el.style.height = `${Math.min(el.scrollHeight, maxH)}px`;
            if (el.scrollHeight > maxH) {
                el.scrollTop = el.scrollHeight;
            }
        };
        fit();
        // The same words take other lines once the field is wider or narrower (the canvas opens, a page settles).
        let width = el.clientWidth;
        const watch = new ResizeObserver(() => {
            if (el.clientWidth !== width) {
                width = el.clientWidth;
                fit();
            }
        });
        watch.observe(el);
        return () => watch.disconnect();
    }, [text, compact, area]);

    const ready = canSend !== null ? canSend : (text.trim() !== '' && !sending && !disabled);

    return (
        <div className="relative @container">
            {Array.isArray(queued) && queued.length > 0 && (
                <ChatQueuedCard queued={queued} onRemove={onRemoveQueued} onResume={onResumeQueued} paused={queuePaused} className="mb-2" />
            )}
            {running && (stopping || runHint) && (
                <div className="ds-pop pointer-events-none absolute inset-x-0 bottom-full z-20 mb-2 flex justify-center">
                    <span className="rounded-full bg-[var(--ds-surface-popover)] px-3 py-1.5 text-xs text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]" role="status">
                        {stopping ? 'Arrêt…' : runHint}
                    </span>
                </div>
            )}
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (ready) {
                        onSend(e);
                    }
                }}
                onDragOver={onDropFiles ? (e) => { e.preventDefault(); setOver(true); } : undefined}
                onDragLeave={onDropFiles ? () => setOver(false) : undefined}
                onDrop={onDropFiles ? (e) => { e.preventDefault(); setOver(false); onDropFiles([...e.dataTransfer.files]); } : undefined}
                className={cn(
                    'rounded-[var(--ds-radius-composer)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-composer)] transition-[box-shadow] duration-[var(--ds-dur-hover)] focus-within:shadow-[var(--ds-shadow-composer-focus)]',
                    over && 'ring-2 ring-[var(--ds-brand)]',
                )}
            >
                {quote && (
                    <div
                        className="flex items-center gap-2 rounded-t-[var(--ds-radius-composer)] border-b border-[var(--ds-border-tile)] bg-[var(--ds-surface-0)] px-3.5 py-2 text-[13px] text-[var(--ds-text-secondary)]"
                        data-testid="composer-quote-strip"
                    >
                        <CornerDownRight stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />
                        <blockquote className="min-w-0 flex-1 truncate text-[var(--ds-text-secondary)]">
                            « {quote} »
                        </blockquote>
                        {onClearQuote && (
                            <button
                                type="button"
                                onClick={onClearQuote}
                                aria-label={__('Remove quote')}
                                data-testid="composer-quote-clear"
                                className="grid hit size-6 shrink-0 place-items-center rounded-[var(--ds-radius-xs)] text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <X stroke={1.5} className="size-3.5" />
                            </button>
                        )}
                    </div>
                )}
                {topTray}
                {header}
                <textarea
                    ref={area}
                    aria-label={ariaLabel || __('Your message')}
                    data-composer=""
                    autoFocus={autoFocus}
                    rows={1}
                    maxLength={maxLength}
                    value={text}
                    disabled={disabled}
                    placeholder={placeholder}
                    className={cn(
                        'block w-full resize-none bg-transparent text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none focus-visible:outline-none disabled:opacity-60',
                        compact ? 'px-3.5 pt-3 text-sm leading-6' : 'px-4 pt-3.5 text-base leading-6',
                    )}
                    onChange={(e) => setText(e.target.value)}
                    onBlur={onBlur}
                    onPaste={onPaste}
                    onKeyDown={(e) => {
                        if (onKeyDownExtra?.(e) === true) {
                            return;
                        }
                        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                            e.preventDefault();
                            if (ready) {
                                onSend(e);
                            }
                        }
                    }}
                />
                <div
                    className={cn(
                        'flex flex-wrap items-center justify-between gap-x-1.5 gap-y-1.5',
                        compact ? 'px-2.5 pb-2.5 pt-1' : 'px-3 pb-3',
                    )}
                    data-testid="composer-toolbar"
                >
                    {leftActions && (
                        <div className="flex max-w-full shrink-0 items-center gap-0.5 @[520px]:gap-1" data-testid="composer-left-actions">
                            {leftActions}
                        </div>
                    )}
                    <div className="ml-auto flex max-w-full shrink-0 items-center gap-0.5 @[520px]:gap-1" data-testid="composer-right-actions">
                        {rightActions}
                        {(running || sending) && onStop && (
                            <Tooltip label={__('Stop the answer')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Stop the answer')}
                                    aria-disabled={stopping}
                                    onClick={() => !stopping && onStop()}
                                    data-testid="composer-run-stop"
                                    className={cn(ROUND, compact ? 'hit size-8' : 'size-9', 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)]')}
                                >
                                    {stopping
                                        ? <Loader2 stroke={1.5} className="size-4 animate-spin" />
                                        : <Square stroke={1.5} className="size-3.5 fill-current" />}
                                </button>
                            </Tooltip>
                        )}
                        {(running || sending) && onStop && !ready ? null : !ready && onVoice ? (
                            <Tooltip label={__('Talk')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Talk')}
                                    disabled={disabled || running}
                                    onClick={onVoice}
                                    data-testid="composer-voice-primary"
                                    className={cn(
                                        ROUND,
                                        'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)] disabled:opacity-40',
                                        compact ? 'hit size-8 [&_svg]:size-4' : 'size-9 [&_svg]:size-[18px]',
                                    )}
                                >
                                    <AudioLines stroke={1.5} />
                                </button>
                            </Tooltip>
                        ) : (
                            <Tooltip label={running ? 'Mettre en file' : __('Send')} side="top">
                                <button
                                    type="submit"
                                    aria-label={running ? 'Mettre en file' : __('Send')}
                                    disabled={!ready}
                                    className={cn(
                                        ROUND,
                                        compact ? 'hit size-8 [&_svg]:size-4' : 'size-9 [&_svg]:size-[18px]',
                                        ready
                                            ? 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)]'
                                            : 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-muted)]',
                                    )}
                                >
                                    {sending ? <Loader2 stroke={1.5} className="animate-spin" /> : <ArrowUp stroke={1.5} />}
                                </button>
                            </Tooltip>
                        )}
                    </div>
                </div>
            </form>
            {panel}
        </div>
    );
}

/**
 * Shared scrollable thread viewport with smart auto-scroll, floating "Aller en bas" pill,
 * soft top fade, and pinned bottom composer dock.
 */
export function ChatThreadViewport({
    children,
    composer,
    scrollKey,
    compact = false,
    statusBanner = null,
    footerHint = null,
    onQuote = null,
    testId = 'thread',
    viewportRef = null,
    className,
}) {
    const scrollBox = useRef(null);
    const bottom = useRef(null);
    const pinnedToBottom = useRef(true);
    const [showScrollDown, setShowScrollDown] = useState(false);
    const [selectionPopover, setSelectionPopover] = useState(null);

    const scrollToBottom = useCallback((smooth = false) => {
        pinnedToBottom.current = true;
        setShowScrollDown(false);
        bottom.current?.scrollIntoView({ block: 'end', behavior: smooth ? 'smooth' : 'auto' });
    }, []);

    useImperativeHandle(viewportRef, () => ({
        scrollToBottom,
        pin: () => {
            pinnedToBottom.current = true;
            setShowScrollDown(false);
        },
        reset: () => {
            pinnedToBottom.current = true;
            setShowScrollDown(false);
        },
    }), [scrollToBottom]);

    const onThreadScroll = useCallback(() => {
        const el = scrollBox.current;
        if (!el) {
            return;
        }
        const distance = el.scrollHeight - el.scrollTop - el.clientHeight;
        const near = distance < 140;
        pinnedToBottom.current = near;
        setShowScrollDown(!near);
        setSelectionPopover(null);
    }, []);

    // Claude-style floating "Répondre" popover when selecting text inside an assistant answer.
    useEffect(() => {
        if (!onQuote) {
            return undefined;
        }
        const updateSelection = () => {
            const sel = window.getSelection();
            if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
                setSelectionPopover(null);
                return;
            }
            const raw = sel.toString().replace(/\s+/g, ' ').trim();
            if (raw.length < 3) {
                setSelectionPopover(null);
                return;
            }
            const range = sel.getRangeAt(0);
            const common = range.commonAncestorContainer;
            const el = common.nodeType === 1 ? common : common.parentElement;
            if (!el || !scrollBox.current?.contains(el) || !el.closest?.('[data-assistant-prose]')) {
                setSelectionPopover(null);
                return;
            }
            const rect = range.getBoundingClientRect();
            if (!rect || (rect.width === 0 && rect.height === 0)) {
                setSelectionPopover(null);
                return;
            }
            const x = Math.min(window.innerWidth - 72, Math.max(72, rect.left + rect.width / 2));
            const y = Math.max(56, rect.top - 8);
            setSelectionPopover({ text: raw.slice(0, 500), x, y });
        };

        const onMouseUp = () => window.requestAnimationFrame(updateSelection);
        const onKeyUp = () => window.requestAnimationFrame(updateSelection);
        const onSelectionChange = () => {
            const sel = window.getSelection();
            if (!sel || sel.isCollapsed) {
                setSelectionPopover(null);
            }
        };
        document.addEventListener('mouseup', onMouseUp);
        document.addEventListener('keyup', onKeyUp);
        document.addEventListener('selectionchange', onSelectionChange);
        return () => {
            document.removeEventListener('mouseup', onMouseUp);
            document.removeEventListener('keyup', onKeyUp);
            document.removeEventListener('selectionchange', onSelectionChange);
        };
    }, [onQuote]);

    useEffect(() => {
        if (pinnedToBottom.current) {
            bottom.current?.scrollIntoView({ block: 'end' });
        }
    }, [scrollKey]);

    // A card that grows once its data are read: its buttons stay in sight. Not while the reader unfolds something.
    const touched = useRef(0);
    const dock = useRef(null);
    useEffect(() => {
        const content = scrollBox.current?.firstElementChild;
        const root = document.documentElement;
        const follow = new ResizeObserver(() => {
            root.style.setProperty('--composer-h', `${dock.current?.offsetHeight || 0}px`);
            if (pinnedToBottom.current && Date.now() - touched.current > 600) {
                bottom.current?.scrollIntoView({ block: 'end' });
            }
        });
        follow.observe(content);
        follow.observe(dock.current);
        return () => {
            follow.disconnect();
            root.style.removeProperty('--composer-h');
        };
    }, []);
    const touch = () => { touched.current = Date.now(); };

    const dockClass = compact ? 'w-full px-3' : CHAT_COLUMN;

    return (
        <div data-thread-bounds="true" className={cn('relative flex min-h-0 flex-1 flex-col', className)}>
            <div ref={scrollBox} onScroll={onThreadScroll} onPointerDown={touch} onKeyDown={touch} className="chat-scroll min-h-0 flex-1 overflow-y-auto">
                <div
                    className={cn(
                        compact ? 'grid grid-cols-[minmax(0,1fr)] px-3.5 pt-4 pb-12' : cn(CHAT_COLUMN, 'grid grid-cols-[minmax(0,1fr)] pt-6 pb-12'),
                    )}
                    data-testid={testId}
                >
                    {children}
                    {/* 48 px: the last line stops above the fade of the composer. */}
                    <div ref={bottom} className="scroll-mb-12" />
                </div>
            </div>
            {selectionPopover && onQuote && (
                <div
                    role="toolbar"
                    aria-label={__('Selection actions')}
                    data-testid="selection-reply-popover"
                    style={{ left: `${selectionPopover.x}px`, top: `${selectionPopover.y}px` }}
                    className="ds-pop fixed z-50 -translate-x-1/2 -translate-y-full rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]"
                >
                    <button
                        type="button"
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => {
                            const quoted = selectionPopover.text;
                            setSelectionPopover(null);
                            window.getSelection()?.removeAllRanges();
                            onQuote(quoted);
                        }}
                        data-testid="selection-reply-btn"
                        className="inline-flex hit h-7 items-center gap-1.5 rounded-[var(--ds-radius-base)] px-2.5 text-[13.5px] font-normal text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-selected)]"
                    >
                        <CornerDownRight className="size-3.5 text-[var(--ds-text-secondary)]" />
                        <span>{__('Reply')}</span>
                    </button>
                </div>
            )}
            <div ref={dock} className={cn(dockClass, 'relative pb-3')}>
                <div
                    aria-hidden="true"
                    className="ds-footer-feather pointer-events-none absolute inset-x-0 -top-10 h-10"
                />
                {showScrollDown && (
                    <div className="pointer-events-none absolute inset-x-0 -top-12 z-20 flex justify-end px-4 sm:px-5">
                        <Tooltip label={__('Scroll to bottom')} side="left">
                            <button
                                type="button"
                                onClick={() => scrollToBottom(true)}
                                aria-label={__('Scroll to bottom')}
                                className="ds-jump-pill pointer-events-auto grid hit size-8 place-items-center rounded-full text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                                data-testid="scroll-to-bottom"
                            >
                                <ArrowDown className="size-4" stroke={1.5} />
                            </button>
                        </Tooltip>
                    </div>
                )}
                {statusBanner}
                {composer}
                {footerHint && (
                    <p className="mt-2 text-center text-xs text-[var(--ds-text-muted)]">{footerHint}</p>
                )}
            </div>
        </div>
    );
}

/** Claude Duet-style quick-reply horizontal pills below the latest assistant answer (1-tap, supports both text suggestions and direct action pills). */
export function ChatFollowUps({ items, onPick, disabled = false, compact = false }) {
    if (!items?.length) {
        return null;
    }
    return (
        <div
            role="group"
            aria-label="Suggestions de réponse"
            className="motion-message mt-3 flex flex-wrap items-center gap-2"
            data-testid="suggestions"
        >
            {items.map((entry) => {
                const isObj = entry && typeof entry === 'object';
                const key = isObj ? (entry.key || entry.label) : entry;
                const label = isObj ? entry.label : entry;
                const IconComp = isObj ? entry.icon : null;
                const testId = isObj ? entry.testId : undefined;
                const busy = isObj ? Boolean(entry.busy) : false;
                const onPress = () => {
                    if (isObj && typeof entry.onClick === 'function') {
                        entry.onClick();
                    } else {
                        onPick?.(label);
                    }
                };
                return (
                    <button
                        key={key}
                        type="button"
                        disabled={disabled || busy}
                        onClick={onPress}
                        data-testid={testId}
                        className={cn(
                            'inline-flex max-w-full items-center gap-1.5 rounded-full bg-[var(--ds-surface-2)] text-left font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-50',
                            compact ? 'px-3 py-1 text-xs' : 'px-3.5 py-1.5 text-[13.5px] leading-5',
                        )}
                    >
                        {busy
                            ? <Loader2 className="size-3.5 shrink-0 animate-spin text-[var(--ds-text-muted)]" />
                            : IconComp && <IconComp stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />}
                        <span className="truncate">{label}</span>
                    </button>
                );
            })}
        </div>
    );
}

/** Human-readable model display name shared by Creator Chat and Learner Assistant metadata bars. */
export function formatChatModel(key, models = null) {
    if (!key) {
        return null;
    }
    const known = models?.find((m) => m.key === key)?.name;
    if (known) {
        return known;
    }
    // A model the plan no longer offers: its real name, never its supplier.
    const real = key.match(/^claude-([a-z]+)-(\d+)-(\d+)/);
    if (real) {
        return `${real[1][0].toUpperCase()}${real[1].slice(1)} ${real[2]}.${real[3]}`;
    }
    return key.startsWith('gpt-live') || key.startsWith('gpt-realtime') ? 'Vocal en direct' : null;
}

/** Wait briefly for WebRTC ICE gathering to complete without stalling connection start. */
function waitIceGathered(pc, timeoutMs = 650) {
    if (pc.iceGatheringState === 'complete') {
        return Promise.resolve();
    }
    return new Promise((resolve) => {
        const done = () => {
            clearTimeout(timer);
            pc.removeEventListener('icegatheringstatechange', onChange);
            resolve();
        };
        const onChange = () => {
            if (pc.iceGatheringState === 'complete') {
                done();
            }
        };
        const timer = setTimeout(done, timeoutMs);
        pc.addEventListener('icegatheringstatechange', onChange);
    });
}

const WAVE_BARS = [0.45, 0.85, 1.0, 0.78, 0.5];
/** Skip OpenAI Realtime for 10 min after a confirmed billing/quota/auth failure so subsequent clicks start Local Whisper immediately. */
let realtimeCooldownUntil = 0;

/** Compact 5-bar equalizer driven directly via refs at 60fps (zero React re-renders per audio frame). */
function LiveWaveBars({ barsRef }) {
    return (
        <span className="inline-flex h-3.5 items-center gap-[2px]" aria-hidden>
            {WAVE_BARS.map((_, i) => (
                <span
                    key={i}
                    ref={(el) => { barsRef.current[i] = el; }}
                    className="h-full w-[2.5px] origin-center rounded-full bg-current transition-transform duration-75"
                    style={{ transform: 'scaleY(0.28)' }}
                />
            ))}
        </span>
    );
}

/**
 * Real-time live streaming voice dictation for every chat composer.
 *
 * Self-healing 3-tier engine:
 * 1. OpenAI Realtime WebRTC (`gpt-4o-mini-transcribe`) when `liveSessionEndpoint` is configured —
 *    true ~150 ms word-by-word live deltas in every browser (Chrome, Edge, Firefox, Safari, Electron/WebView).
 * 2. Native Browser `SpeechRecognition` (`continuous`, `interimResults`) when Realtime isn't configured.
 * 3. Progressive Live Local Whisper (`MediaRecorder` + RMS VAD + periodic snapshots to `endpoint`) —
 *    universal 100% on-premise fallback that also streams live text as you speak.
 */
export function ChatDictation({
    endpoint,
    liveSessionEndpoint = null,
    value = '',
    onChange = null,
    onText = null,
    size = 'default',
    disabled = false,
}) {
    const [state, setState] = useState('idle'); // idle | connecting | recording | writing
    const [seconds, setSeconds] = useState(0);
    const [heard, setHeard] = useState(false); // The first words are written.
    const field = useRef(null); // The message field, which gets the cursor back.

    const barsRef = useRef([]);
    const stateRef = useRef('idle');
    stateRef.current = state;

    const valueRef = useRef(value);
    valueRef.current = value;
    const onChangeRef = useRef(onChange);
    onChangeRef.current = onChange;
    const onTextRef = useRef(onText);
    onTextRef.current = onText;

    const prefixRef = useRef('');
    const lastEmittedRef = useRef('');
    const lastDictatedRef = useRef('');
    const sessionRef = useRef(null);

    const emitLive = useCallback((dictated) => {
        lastDictatedRef.current = dictated;
        if (dictated) {
            setHeard(true);
        }
        const merged = joinDictation(prefixRef.current, dictated);
        lastEmittedRef.current = merged;
        if (onChangeRef.current) {
            onChangeRef.current(merged);
        }
    }, []);

    const finalizeFallbackOnText = useCallback((dictated) => {
        const clean = String(dictated || '').trim();
        if (!onChangeRef.current && onTextRef.current && clean) {
            onTextRef.current(clean);
        }
    }, []);

    const stopSession = useCallback(async ({ cancel = false } = {}) => {
        const s = sessionRef.current;
        if (!s) {
            setState('idle');
            return;
        }
        s.stopping = true;
        s.cancelled = cancel;

        if (cancel) {
            s.dispose?.();
            sessionRef.current = null;
            if (onChangeRef.current) {
                lastEmittedRef.current = prefixRef.current;
                onChangeRef.current(prefixRef.current);
            }
            lastDictatedRef.current = '';
            setState('idle');
            return;
        }

        try {
            await s.finish?.();
        } catch (e) {
            s.failure = e;
        } finally {
            s.dispose?.();
            sessionRef.current = null;
            finalizeFallbackOnText(lastDictatedRef.current);
            setState('idle');
        }
        // Nothing written: a service out of order never passes for a silent microphone.
        if (lastDictatedRef.current || s.cancelled) {
            return;
        }
        if (s.failure) {
            toast.error(s.failure.code === 'transcription_unavailable' ? __('Dictation is not available on this server.')
                : s.failure.status && s.failure.status < 500 ? humanError(s.failure)
                    : 'La dictée ne répond pas. Votre micro fonctionne : réessayez dans un instant, ou écrivez votre message.');
        } else {
            toast.info(s.everHeardVoice
                ? 'Aucun mot reconnu. Parlez un peu plus près du micro, puis réessayez.'
                : 'Aucune voix entendue. Vérifiez le micro choisi, puis réessayez.');
        }
    }, [finalizeFallbackOnText]);

    // If the user submits/clears the message externally while dictating, stop mic cleanly so
    // pending speech frames never paste the sent text back into an empty composer.
    useEffect(() => {
        if ((stateRef.current === 'recording' || stateRef.current === 'connecting')
            && value === ''
            && lastEmittedRef.current.trim() !== '') {
            const s = sessionRef.current;
            if (s) {
                s.stopping = true;
                s.dispose?.();
                sessionRef.current = null;
            }
            lastEmittedRef.current = '';
            lastDictatedRef.current = '';
            prefixRef.current = '';
            setState('idle');
        }
    }, [value]);

    // Esc finishes the dictation and keeps its text; the microphone still opening is given up. The menus come first.
    const stopRef = useRef(stopSession);
    stopRef.current = stopSession;
    const dictating = state !== 'idle';
    useEffect(() => {
        if (!dictating) {
            return undefined;
        }
        const onKey = (e) => {
            if (e.key !== 'Escape' || e.defaultPrevented || document.querySelector('[role="menu"], [data-context-menu-tree="true"]')) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            if (stateRef.current !== 'writing') {
                stopRef.current({ cancel: stateRef.current === 'connecting' });
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => {
            window.removeEventListener('keydown', onKey, true);
            if (!onPhone()) {
                field.current?.focus({ preventScroll: true });
            }
        };
    }, [dictating]);

    // Recording duration timer.
    useEffect(() => {
        if (state !== 'recording') {
            setSeconds(0);
            return undefined;
        }
        const started = Date.now();
        const id = setInterval(() => setSeconds(Math.floor((Date.now() - started) / 1000)), 250);
        return () => clearInterval(id);
    }, [state]);

    // Release microphone & WebRTC cleanly if the composer unmounts.
    useEffect(() => () => {
        const s = sessionRef.current;
        if (s) {
            s.stopping = true;
            s.dispose?.();
            sessionRef.current = null;
        }
    }, []);

    const attachAudioMeter = (stream, session) => {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) {
                return;
            }
            const ctx = new AudioCtx();
            const analyser = ctx.createAnalyser();
            analyser.fftSize = 64;
            analyser.smoothingTimeConstant = 0.72;
            ctx.createMediaStreamSource(stream).connect(analyser);
            const data = new Uint8Array(analyser.frequencyBinCount);
            session.audioCtx = ctx;
            session.analyser = analyser;

            const tick = () => {
                if (session.disposed) {
                    return;
                }
                analyser.getByteFrequencyData(data);
                let energy = 0;
                for (let i = 1; i < Math.min(data.length, 16); i += 1) {
                    energy += data[i];
                }
                const norm = Math.min(1, energy / (15 * 145));
                if (norm > 0.035) {
                    session.hadVoiceSinceSnapshot = true;
                    session.everHeardVoice = true;
                }
                const now = performance.now() / 180;
                for (let i = 0; i < WAVE_BARS.length; i += 1) {
                    const el = barsRef.current[i];
                    if (!el) continue;
                    const bin = data[2 + i * 2] ?? 0;
                    const barNorm = Math.min(1, bin / 170);
                    const pulse = norm > 0.05 ? barNorm * WAVE_BARS[i] : (0.14 + 0.08 * Math.sin(now + i * 0.9));
                    const scale = Math.max(0.22, Math.min(1, 0.22 + pulse * 0.85));
                    el.style.transform = `scaleY(${scale.toFixed(2)})`;
                }
                session.rafId = requestAnimationFrame(tick);
            };
            session.rafId = requestAnimationFrame(tick);
        } catch {
            // Audio meter is purely visual; dictation continues cleanly without it.
        }
    };

    const attachSyntheticMeter = (session) => {
        const tick = () => {
            if (session.disposed) {
                return;
            }
            const now = performance.now() / 150;
            const active = Boolean(session.speaking);
            for (let i = 0; i < WAVE_BARS.length; i += 1) {
                const el = barsRef.current[i];
                if (!el) continue;
                const wave = active
                    ? 0.35 + 0.6 * Math.abs(Math.sin(now * 1.4 + i * 1.15)) * WAVE_BARS[i]
                    : 0.24 + 0.09 * Math.sin(now + i * 0.9);
                el.style.transform = `scaleY(${Math.min(1, wave).toFixed(2)})`;
            }
            session.rafId = requestAnimationFrame(tick);
        };
        session.rafId = requestAnimationFrame(tick);
    };

    /** Progressive Live Local Whisper (works in every browser, on-premise, zero external quota). */
    const startLocalWhisper = (stream, session, lang, { initialChunks = null, initialMime = null } = {}) => {
        const preferred = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4']
            .find((m) => typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported?.(m));
        const media = preferred ? new MediaRecorder(stream, { mimeType: preferred }) : new MediaRecorder(stream);
        const mime = media.mimeType || preferred || 'audio/webm';
        const ext = mime.includes('mp4') ? 'm4a' : mime.includes('ogg') ? 'ogg' : 'webm';
        const chunks = [];
        let inFlight = false;
        let lastUploadedChunks = 0;
        let snapshotAbort = null;
        let initialTranscriptPromise = null;

        session.media = media;
        if (!session.analyser) {
            attachAudioMeter(stream, session);
        }

        const uploadBlob = async (blob, signal, blobMime = mime) => {
            const blobExt = blobMime.includes('mp4') ? 'm4a' : blobMime.includes('ogg') ? 'ogg' : 'webm';
            const form = new FormData();
            form.append('audio', blob, `dictee.${blobExt}`);
            form.append('language', lang);
            // Use fetch directly when aborting intermediate snapshots so stale chunks never overwrite newer ones.
            const headers = requestHeaders({ Accept: 'application/json' });
            const resp = await fetch(endpoint, {
                method: 'POST',
                headers,
                credentials: 'same-origin',
                body: form,
                signal,
            });
            const data = await resp.json().catch(() => ({}));
            if (!resp.ok) {
                if (resp.status === 402 && isCreditsExhaustedCode(data.code)) {
                    announceCreditsExhausted(data.code);
                }
                const err = new Error(data.message || `HTTP ${resp.status}`);
                err.status = resp.status;
                err.code = data.code;
                throw err;
            }
            return String(data.text || '').trim();
        };

        // If escalated mid-session from Realtime WebRTC, recover everything already spoken immediately!
        if (Array.isArray(initialChunks) && initialChunks.length > 0) {
            const recoveredMime = initialMime || mime;
            const recoveredBlob = new Blob(initialChunks, { type: recoveredMime });
            if (recoveredBlob.size >= 400) {
                inFlight = true;
                initialTranscriptPromise = uploadBlob(recoveredBlob, undefined, recoveredMime)
                    .then((clean) => {
                        if (!session.disposed && !session.cancelled && clean) {
                            prefixRef.current = joinDictation(prefixRef.current, clean);
                            emitLive('');
                            if (onChangeRef.current) {
                                lastEmittedRef.current = prefixRef.current;
                                onChangeRef.current(prefixRef.current);
                            }
                            lastDictatedRef.current = clean;
                        }
                    })
                    .catch(() => {
                        // Non-fatal: ongoing live recording continues cleanly.
                    })
                    .finally(() => {
                        inFlight = false;
                    });
            }
        }

        media.ondataavailable = (e) => {
            if (e.data && e.data.size > 0) {
                chunks.push(e.data);
            }
        };

        // Stream live progressive snapshots every 1.8 s whenever speech energy was detected.
        session.snapshotTimer = setInterval(async () => {
            if (session.disposed || session.stopping || inFlight || chunks.length === lastUploadedChunks) {
                return;
            }
            if (!session.hadVoiceSinceSnapshot) {
                return;
            }
            const snap = new Blob(chunks, { type: mime });
            if (snap.size < 1000) {
                return;
            }
            inFlight = true;
            session.hadVoiceSinceSnapshot = false;
            const sentCount = chunks.length;
            snapshotAbort = new AbortController();
            try {
                const clean = await uploadBlob(snap, snapshotAbort.signal);
                if (!session.disposed && !session.stopping && clean) {
                    lastUploadedChunks = sentCount;
                    session.failure = null;
                    emitLive(clean);
                }
            } catch (err) {
                if (err?.name !== 'AbortError') {
                    session.failure = err;
                }
                if (err?.code === 'transcription_unavailable' && !session.disposed && !session.stopping) {
                    clearInterval(session.snapshotTimer);
                    try { media.stop(); } catch { /* ignore */ }
                    startBrowserSpeech(session, lang).catch(() => {});
                }
            } finally {
                inFlight = false;
            }
        }, 1800);

        session.finish = async () => {
            clearInterval(session.snapshotTimer);
            snapshotAbort?.abort();
            if (initialTranscriptPromise) {
                await initialTranscriptPromise;
            }

            await new Promise((resolve) => {
                if (media.state === 'inactive') {
                    resolve();
                    return;
                }
                media.onstop = () => resolve();
                try {
                    media.stop();
                } catch {
                    resolve();
                }
            });

            if (session.cancelled) {
                return;
            }
            const finalBlob = new Blob(chunks, { type: mime });
            if (finalBlob.size < 400) {
                return;
            }
            // Skip redundant final pass if no speech occurred after the last completed snapshot.
            if (lastDictatedRef.current && !session.hadVoiceSinceSnapshot && chunks.length <= lastUploadedChunks + 1) {
                return;
            }
            setState('writing');
            try {
                const form = new FormData();
                form.append('audio', finalBlob, `dictee.${ext}`);
                form.append('language', lang);
                const { text } = await upload(endpoint, form);
                session.failure = null;
                const clean = String(text || '').trim();
                if (clean) {
                    emitLive(clean);
                }
            } catch (e) {
                session.failure = e;
            }
        };

        media.start(250);
        setState('recording');
    };

    /** Tier 2: Native Browser SpeechRecognition (`continuous`, `interimResults`). */
    const startBrowserSpeech = (session, lang) => new Promise((resolve, reject) => {
        const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (!SpeechRec) {
            reject(new Error('unsupported'));
            return;
        }
        // Release getUserMedia stream so Windows Bluetooth headsets never conflict with SpeechRecognition.
        session.stream?.getTracks().forEach((t) => t.stop());
        session.stream = null;
        if (session.audioCtx) {
            try { session.audioCtx.close(); } catch { /* ignore */ }
            session.audioCtx = null;
            session.analyser = null;
        }
        cancelAnimationFrame(session.rafId);

        let settled = false;
        let committed = '';
        let interim = '';
        let recognition = null;
        let emptyRestarts = 0;

        const publish = () => {
            const combined = [committed.trim(), interim.trim()].filter(Boolean).join(' ');
            emitLive(combined);
        };

        const launch = () => {
            if (session.disposed || session.stopping) {
                return;
            }
            recognition = new SpeechRec();
            recognition.continuous = true;
            recognition.interimResults = true;
            recognition.maxAlternatives = 1;
            recognition.lang = localeForSpeechRecognition(document.documentElement.lang || lang);
            session.recognition = recognition;

            recognition.onstart = () => {
                if (!settled) {
                    settled = true;
                    attachSyntheticMeter(session);
                    setState('recording');
                    resolve();
                }
            };
            recognition.onspeechstart = () => { session.speaking = true; emptyRestarts = 0; };
            recognition.onspeechend = () => { session.speaking = false; };
            recognition.onresult = (event) => {
                session.speaking = true;
                emptyRestarts = 0;
                let finalChunk = '';
                let nextInterim = '';
                for (let i = event.resultIndex; i < event.results.length; i += 1) {
                    const res = event.results[i];
                    const transcript = res[0]?.transcript || '';
                    if (res.isFinal) {
                        finalChunk += ` ${transcript}`;
                    } else {
                        nextInterim += transcript;
                    }
                }
                if (finalChunk.trim()) {
                    committed = [committed.trim(), finalChunk.trim()].filter(Boolean).join(' ');
                }
                interim = nextInterim;
                publish();
            };
            recognition.onerror = (event) => {
                const code = event?.error;
                if (code === 'no-speech') {
                    return;
                }
                if (!settled) {
                    settled = true;
                    reject(new Error(code || 'speech_error'));
                    return;
                }
                // Fatal mid-session service failure (e.g. Chromium webview / Brave blocking Google STT):
                // escalate seamlessly to Local Whisper while keeping already-dictated words.
                if (['network', 'service-not-allowed', 'language-not-supported', 'audio-capture'].includes(code) && !session.stopping) {
                    try { recognition.abort(); } catch { /* ignore */ }
                    prefixRef.current = lastEmittedRef.current || prefixRef.current;
                    navigator.mediaDevices.getUserMedia({
                        audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 },
                    }).then((freshStream) => {
                        if (session.disposed || session.stopping) {
                            freshStream.getTracks().forEach((t) => t.stop());
                            return;
                        }
                        session.stream = freshStream;
                        cancelAnimationFrame(session.rafId);
                        startLocalWhisper(freshStream, session, lang);
                    }).catch(() => {
                        stopSession();
                    });
                }
            };
            recognition.onend = () => {
                session.speaking = false;
                if (interim.trim()) {
                    committed = [committed.trim(), interim.trim()].filter(Boolean).join(' ');
                    interim = '';
                    publish();
                }
                if (settled && !session.disposed && !session.stopping) {
                    emptyRestarts += 1;
                    if (emptyRestarts >= 3 && !committed.trim()) {
                        navigator.mediaDevices.getUserMedia({
                            audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 },
                        }).then((freshStream) => {
                            if (session.disposed || session.stopping) {
                                freshStream.getTracks().forEach((t) => t.stop());
                                return;
                            }
                            session.stream = freshStream;
                            cancelAnimationFrame(session.rafId);
                            startLocalWhisper(freshStream, session, lang);
                        }).catch(() => stopSession());
                        return;
                    }
                    // Chrome ends continuous recognition after quiet pauses: restart transparently.
                    setTimeout(() => launch(), 180);
                }
            };

            try {
                recognition.start();
            } catch (e) {
                if (!settled) {
                    settled = true;
                    reject(e);
                }
            }
        };

        session.finish = async () => {
            if (interim.trim()) {
                committed = [committed.trim(), interim.trim()].filter(Boolean).join(' ');
                interim = '';
                publish();
            }
            try { session.recognition?.stop(); } catch { /* ignore */ }
        };

        launch();

        // Guard against engines that neither fire onstart nor onerror quickly.
        setTimeout(() => {
            if (!settled) {
                settled = true;
                try { session.recognition?.abort(); } catch { /* ignore */ }
                reject(new Error('speech_timeout'));
            }
        }, 2500);
    });

    /** Tier 1: OpenAI Realtime Transcription over WebRTC (`gpt-4o-mini-transcribe`) with zero-loss Whisper backup. */
    const startRealtimeWebRTC = async (stream, session, lang) => {
        if (!liveSessionEndpoint || typeof RTCPeerConnection === 'undefined' || Date.now() < realtimeCooldownUntil) {
            throw new Error('realtime_disabled');
        }

        const pc = new RTCPeerConnection();
        const buffer = createRealtimeBuffer();
        let resolveFinalCommit = null;
        let speechActive = false;
        let everReceivedTranscript = false;
        let escalated = false;
        let stallTimer = null;

        // Parallel lightweight MediaRecorder backup so if Realtime fails mid-sentence (e.g. quota exhausted /
        // WebRTC drop), we escalate seamlessly to Local Whisper WITHOUT losing a single already-spoken word.
        const backupChunks = [];
        let backupRecorder = null;
        let backupMime = 'audio/webm';
        try {
            if (typeof MediaRecorder !== 'undefined') {
                const pref = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4']
                    .find((m) => MediaRecorder.isTypeSupported?.(m));
                backupRecorder = pref ? new MediaRecorder(stream, { mimeType: pref }) : new MediaRecorder(stream);
                backupMime = backupRecorder.mimeType || pref || 'audio/webm';
                backupRecorder.ondataavailable = (e) => {
                    if (e.data && e.data.size > 0) {
                        backupChunks.push(e.data);
                    }
                };
                session.media = backupRecorder;
            }
        } catch {
            backupRecorder = null;
        }

        const stopBackupAndCollect = () => new Promise((resolve) => {
            if (!backupRecorder || backupRecorder.state === 'inactive') {
                resolve(backupChunks.slice());
                return;
            }
            const timer = setTimeout(() => resolve(backupChunks.slice()), 600);
            backupRecorder.onstop = () => {
                clearTimeout(timer);
                resolve(backupChunks.slice());
            };
            try {
                backupRecorder.stop();
            } catch {
                clearTimeout(timer);
                resolve(backupChunks.slice());
            }
        });

        const clearStallTimer = () => {
            if (stallTimer) {
                clearTimeout(stallTimer);
                stallTimer = null;
            }
        };

        const escalateToLocalWhisper = async (err) => {
            if (escalated || session.disposed || session.stopping) {
                return;
            }
            escalated = true;
            clearStallTimer();
            if (isRealtimeQuotaOrAuthError(err)) {
                realtimeCooldownUntil = Date.now() + 10 * 60_000;
            }
            try { dc.onclose = null; dc.onmessage = null; dc.close(); } catch { /* ignore */ }
            try { pc.onconnectionstatechange = null; pc.close(); } catch { /* ignore */ }
            session.endVoice?.();
            session.dc = null;
            session.pc = null;

            const captured = await stopBackupAndCollect();
            if (session.disposed || session.stopping || !session.stream) {
                return;
            }
            // Keep any already-transcribed Realtime words as prefix, recover untranscribed audio via Local Whisper.
            prefixRef.current = lastEmittedRef.current || prefixRef.current;
            const useBackup = !everReceivedTranscript ? captured : null;
            startLocalWhisper(session.stream, session, lang, { initialChunks: useBackup, initialMime: backupMime });
        };

        session.pc = pc;
        stream.getTracks().forEach((track) => pc.addTrack(track, stream));

        const dc = pc.createDataChannel('oai-events');
        session.dc = dc;

        const opened = new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('realtime_timeout')), 6000);
            dc.onopen = () => {
                clearTimeout(timeout);
                resolve();
            };
            dc.onerror = () => {
                clearTimeout(timeout);
                reject(new Error('realtime_dc_error'));
            };
            pc.onconnectionstatechange = () => {
                if (pc.connectionState === 'failed') {
                    clearTimeout(timeout);
                    reject(new Error('realtime_ice_failed'));
                }
            };
        });

        opened.catch(() => {}); // Refused before it is awaited: the session already said why.

        dc.onmessage = (e) => {
            if (session.disposed || session.cancelled || escalated) {
                return;
            }
            try {
                const event = JSON.parse(e.data);
                if (event.type === 'input_audio_buffer.speech_started') {
                    speechActive = true;
                    session.everHeardVoice = true;
                    session.hadVoiceSinceSnapshot = true;
                    clearStallTimer();
                    return;
                }
                if (event.type === 'input_audio_buffer.speech_stopped') {
                    speechActive = false;
                    // Watchdog: if OpenAI never transcribes a completed utterance within 3.5s, fall back seamlessly.
                    if (!everReceivedTranscript && !stallTimer) {
                        stallTimer = setTimeout(() => {
                            if (!everReceivedTranscript && !session.disposed && !session.stopping) {
                                escalateToLocalWhisper('realtime_transcript_timeout');
                            }
                        }, 3500);
                    }
                    return;
                }
                const res = buffer.applyEvent(event);
                if (res.failed) {
                    escalateToLocalWhisper(res.error);
                    return;
                }
                if (res.changed) {
                    everReceivedTranscript = true;
                    clearStallTimer();
                    emitLive(res.text);
                }
                if (res.completed && resolveFinalCommit && !buffer.hasPending()) {
                    resolveFinalCommit();
                    resolveFinalCommit = null;
                }
            } catch {
                // Ignore malformed server frame.
            }
        };

        await pc.setLocalDescription(await pc.createOffer());
        await waitIceGathered(pc);
        if (session.disposed || session.stopping) {
            throw new Error('aborted');
        }

        let answer;
        try {
            answer = await api('POST', liveSessionEndpoint, {
                sdp: pc.localDescription.sdp,
                language: lang,
            });
        } catch (err) {
            if (isRealtimeQuotaOrAuthError(err) || err?.status === 503) {
                realtimeCooldownUntil = Date.now() + 10 * 60_000;
            }
            throw err;
        }
        if (session.disposed || session.stopping) {
            throw new Error('aborted');
        }

        await pc.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
        // Crédit unifié: paid by the minute; the credit used up, the dictation goes on with the local Whisper.
        session.endVoice = meterVoice(answer.voice_id, () => escalateToLocalWhisper('credits_exhausted'));
        await opened;
        if (session.disposed || session.stopping) {
            throw new Error('aborted');
        }

        // Start parallel zero-loss backup recorder once WebRTC is live.
        try { backupRecorder?.start(250); } catch { /* ignore */ }

        // Post-connect drop handlers: seamlessly escalate to Local Whisper instead of dropping dictation.
        pc.onconnectionstatechange = () => {
            if (!session.disposed && !session.stopping && !escalated && pc.connectionState === 'failed') {
                escalateToLocalWhisper('realtime_ice_failed');
            }
        };
        dc.onclose = () => {
            if (!session.disposed && !session.stopping && !escalated) {
                escalateToLocalWhisper('realtime_dc_closed');
            }
        };

        session.finish = async () => {
            clearStallTimer();
            const captured = await stopBackupAndCollect();
            // Commit any trailing speech still in the audio buffer so the last word is never clipped.
            if (dc.readyState === 'open' && (speechActive || buffer.hasPending() || session.hadVoiceSinceSnapshot)) {
                setState('writing');
                if (speechActive || !everReceivedTranscript) {
                    try {
                        dc.send(JSON.stringify({ type: 'input_audio_buffer.commit' }));
                    } catch {
                        // Ignore commit error on closing channel.
                    }
                }
                await new Promise((resolve) => {
                    const timer = setTimeout(resolve, 2200);
                    resolveFinalCommit = () => {
                        clearTimeout(timer);
                        resolve();
                    };
                });
            }

            // Final zero-loss guarantee: if Realtime produced nothing despite detected speech, transcribe backup locally!
            if (!session.cancelled && !lastDictatedRef.current && captured.length > 0 && (session.everHeardVoice || backupChunks.length >= 2)) {
                const fallbackBlob = new Blob(captured, { type: backupMime });
                if (fallbackBlob.size >= 400) {
                    setState('writing');
                    try {
                        const fallbackExt = backupMime.includes('mp4') ? 'm4a' : backupMime.includes('ogg') ? 'ogg' : 'webm';
                        const form = new FormData();
                        form.append('audio', fallbackBlob, `dictee.${fallbackExt}`);
                        form.append('language', lang);
                        const { text } = await upload(endpoint, form);
                        const clean = String(text || '').trim();
                        if (clean) {
                            emitLive(clean);
                        }
                    } catch (e) {
                        session.failure = e;
                    }
                }
            }
        };

        setState('recording');
    };

    const start = async (event) => {
        if (state !== 'idle' || disabled) {
            return;
        }
        field.current = event?.currentTarget?.closest('form')?.querySelector('textarea') || null;
        prefixRef.current = valueRef.current || '';
        lastEmittedRef.current = valueRef.current || '';
        lastDictatedRef.current = '';
        setHeard(false);

        const lang = shortLanguageCode(document.documentElement.lang || 'fr');
        const session = {
            disposed: false,
            stopping: false,
            cancelled: false,
            failure: null,
            stream: null,
            pc: null,
            dc: null,
            media: null,
            recognition: null,
            audioCtx: null,
            analyser: null,
            rafId: 0,
            snapshotTimer: null,
            speaking: false,
            hadVoiceSinceSnapshot: false,
            everHeardVoice: false,
            finish: null,
            dispose() {
                if (this.disposed) return;
                this.disposed = true;
                clearInterval(this.snapshotTimer);
                cancelAnimationFrame(this.rafId);
                try {
                    if (this.media && this.media.state !== 'inactive') {
                        this.media.onstop = null;
                        this.media.stop();
                    }
                } catch { /* ignore */ }
                try { this.recognition?.abort(); } catch { /* ignore */ }
                try { this.dc?.close(); } catch { /* ignore */ }
                try { this.pc?.close(); } catch { /* ignore */ }
                this.endVoice?.();
                try { this.audioCtx?.close(); } catch { /* ignore */ }
                this.stream?.getTracks().forEach((t) => t.stop());
                this.stream = null;
            },
        };
        // Said at the click: the browser may take seconds to open the microphone.
        sessionRef.current = session;
        setState('connecting');
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true,
                    channelCount: 1,
                },
            });
        } catch {
            if (!session.disposed) {
                session.dispose();
                sessionRef.current = null;
                setState('idle');
                toast.error(__('The microphone could not be opened. Check the permission of the browser.'));
            }
            return;
        }
        if (session.disposed) {
            stream.getTracks().forEach((t) => t.stop());
            return;
        }
        session.stream = stream;
        attachAudioMeter(stream, session);

        // Tier 1: OpenAI Realtime WebRTC (`gpt-4o-mini-transcribe`) when configured & healthy
        try {
            await startRealtimeWebRTC(stream, session, lang);
            return;
        } catch {
            if (session.disposed || session.stopping) {
                return;
            }
            try { session.dc?.close(); } catch { /* ignore */ }
            try { session.pc?.close(); } catch { /* ignore */ }
            session.endVoice?.();
            session.dc = null;
            session.pc = null;
        }

        // Tier 2: Progressive Live Local Whisper (100% on-premise, zero external quota, sub-second)
        try {
            if (typeof MediaRecorder !== 'undefined' && session.stream) {
                startLocalWhisper(session.stream, session, lang);
                return;
            }
        } catch {
            if (session.disposed || session.stopping) {
                return;
            }
        }

        // Tier 3: Browser native SpeechRecognition fallback when MediaRecorder / Whisper is unavailable
        try {
            await startBrowserSpeech(session, lang);
            return;
        } catch {
            if (session.disposed || session.stopping) {
                return;
            }
            session.dispose();
            sessionRef.current = null;
            setState('idle');
            toast.error(__('Dictation is not available on this server.'));
        }
    };

    if (state === 'connecting') {
        return (
            <Tooltip label={__('Cancel dictation')} shortcut={['Échap']} side="top">
                <button
                    type="button"
                    onClick={() => stopSession({ cancel: true })}
                    aria-label={`Ouverture du micro… ${__('Cancel dictation')}`}
                    data-testid="chat-dictation-opening"
                    className="inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full bg-[var(--ds-surface-0)] px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                >
                    <Loader2 stroke={1.5} className="size-3.5 animate-spin text-[var(--ds-brand)]" aria-hidden />
                    <span role="status">Ouverture du micro…</span>
                </button>
            </Tooltip>
        );
    }

    if (state === 'writing') {
        return <IconButton size={size} label={__('Writing what you said…')} disabled><Loader2 stroke={1.5} className="animate-spin" /></IconButton>;
    }

    if (state === 'recording') {
        const mm = Math.floor(seconds / 60);
        const ss = String(seconds % 60).padStart(2, '0');
        return (
            <div
                className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-full bg-[var(--ds-surface-0)] pr-1 pl-3 text-xs font-medium text-[var(--ds-text-primary)]"
                data-testid="chat-dictation-live"
            >
                <span className="text-[var(--ds-brand)]"><LiveWaveBars barsRef={barsRef} /></span>
                {/* « Parlez » only once the line listens, until the first words are written. */}
                <span role="status" className={cn('mr-1 tabular-nums', heard && 'text-[var(--ds-text-secondary)]')}>{heard ? `${mm}:${ss}` : 'Parlez'}</span>
                <Tooltip label={__('Cancel dictation')} side="top">
                    <button
                        type="button"
                        onClick={() => stopSession({ cancel: true })}
                        aria-label={__('Cancel dictation')}
                        className="grid hit size-7 shrink-0 place-items-center rounded-full text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                    >
                        <X stroke={1.5} className="size-4" aria-hidden />
                    </button>
                </Tooltip>
                <Tooltip label={__('Finish dictation')} shortcut={['Échap']} side="top">
                    <button
                        type="button"
                        onClick={() => stopSession({ cancel: false })}
                        aria-label={__('Finish dictation')}
                        className="grid hit size-7 shrink-0 place-items-center rounded-full bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] transition-colors hover:bg-[var(--ds-fill-primary-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                    >
                        <Check stroke={1.5} className="size-4" aria-hidden />
                    </button>
                </Tooltip>
            </div>
        );
    }

    return <IconButton size={size} label={__('Dictate')} onClick={start} disabled={disabled} data-testid="chat-dictation-start"><Mic stroke={1.5} /></IconButton>;
}

const PANEL_MAX = 480;

/** Shared floating `+` / `/` command & quick-action panel anchored to any ChatComposer (portaled, Duet MenuPanel grammar, auto-flips above/below). */
export function ChatComposerPanel({ items, active, onChoose, onHover, maxWidth = 456 }) {
    const anchor = useRef(null);
    const panel = useRef(null);
    const [place, setPlace] = useState({
        ready: false,
        above: false,
        top: null,
        bottom: null,
        left: 0,
        width: 0,
        height: PANEL_MAX,
    });

    useLayoutEffect(() => {
        const host = anchor.current?.parentElement;
        if (!host) {
            return undefined;
        }
        const measure = () => {
            const box = host.getBoundingClientRect();
            if (!box || box.width === 0) {
                return;
            }
            const panelW = Math.min(box.width, maxWidth, Math.max(240, window.innerWidth - 24));
            const estimated = Math.min(PANEL_MAX, Math.max(96, items.length * 36 + 16));
            const naturalHeight = panel.current?.scrollHeight
                ? Math.min(PANEL_MAX, panel.current.scrollHeight)
                : estimated;
            const gap = 8;
            const margin = 12;
            const pos = computePopdownPlacement(box, {
                width: panelW,
                height: naturalHeight,
                maxHeight: PANEL_MAX,
                preferredSide: 'bottom',
                gap,
                margin,
            });
            const above = pos.side === 'top';
            const vh = window.innerHeight;
            setPlace({
                ready: true,
                above,
                top: above ? null : Math.round(box.bottom + gap),
                bottom: above ? Math.round(vh - box.top + gap) : null,
                left: Math.round(pos.left),
                width: Math.round(panelW),
                height: pos.maxHeight,
            });
        };
        measure();
        const raf = window.requestAnimationFrame(measure);
        const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null;
        ro?.observe(host);
        window.addEventListener('resize', measure);
        window.addEventListener('scroll', measure, true);
        return () => {
            window.cancelAnimationFrame(raf);
            ro?.disconnect();
            window.removeEventListener('resize', measure);
            window.removeEventListener('scroll', measure, true);
        };
    }, [items.length, maxWidth]);

    const content = (
        <div
            ref={panel}
            onMouseDown={(e) => e.preventDefault()}
            className={cn(
                'motion-menu chat-scroll scroll-rounded @container fixed z-50 overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)] [--scroll-corner:0.875rem]',
                place.above ? 'origin-bottom' : 'origin-top',
            )}
            style={{
                top: place.top ?? undefined,
                bottom: place.bottom ?? undefined,
                left: place.left,
                width: place.width || undefined,
                maxHeight: place.height,
                visibility: place.ready ? 'visible' : 'hidden',
            }}
            data-state="open"
            role="listbox"
            data-testid="composer-plus-panel"
        >
            {items.map((item, index) => (item.section ? (
                <div
                    key={`s-${item.section}`}
                    className={cn(
                        'px-2.5 pb-1 text-[12px] font-medium tracking-[0.01em] text-[var(--ds-text-muted)]',
                        index === 0 ? 'pt-1' : 'mt-1.5 border-t border-[var(--ds-border-divider)] pt-2',
                    )}
                >
                    {item.section}
                </div>
            ) : (
                <button
                    key={item.key}
                    type="button"
                    role="option"
                    aria-selected={index === active}
                    onMouseEnter={() => onHover(index)}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => onChoose(item)}
                    className={cn(
                        'flex min-h-[34px] w-full items-center gap-2.5 rounded-[var(--ds-radius-base)] px-2.5 py-1.5 text-left text-[13.5px] leading-snug transition-colors duration-100',
                        index === active
                            ? 'bg-[var(--ds-fill-ghost-selected)] text-[var(--ds-text-primary)]'
                            : 'text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                    )}
                >
                    {item.icon && <item.icon stroke={1.5} className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden="true" />}
                    {/* The grey hint gives way first: the label is cut only when it is alone on its line. */}
                    <span className={cn('min-w-0 truncate font-normal', item.hint && !item.selected ? 'shrink' : 'flex-1')}>{item.label}</span>
                    {item.selected ? (
                        <Check stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden="true" />
                    ) : item.hint ? (
                        <span className="w-0 min-w-0 flex-1 truncate text-right text-[12px] text-[var(--ds-text-muted)]">
                            {item.hint}
                        </span>
                    ) : null}
                </button>
            )))}
        </div>
    );

    return (
        <>
            <span ref={anchor} className="hidden" aria-hidden />
            {typeof document !== 'undefined' ? createPortal(content, document.body) : content}
        </>
    );
}

/** Shared in-place edit box when editing a previously sent user message. */
export function ChatUserEditBox({ initialText, onCancel, onSubmit, running = false, hint = null, compact = false, className }) {
    const [editText, setEditText] = useState(initialText || '');
    useEffect(() => {
        setEditText(initialText || '');
    }, [initialText]);

    return (
        <div className={cn('motion-message grid gap-2 rounded-[var(--ds-radius-composer)] bg-[var(--ds-surface-2)] p-3 shadow-[var(--ds-shadow-composer-focus)]', className)} data-testid="edit-message-box">
            <textarea
                autoFocus
                rows={compact ? 2 : 3}
                value={editText}
                onChange={(e) => setEditText(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        onCancel();
                    } else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && editText.trim() && !running) {
                        e.preventDefault();
                        onSubmit(editText.trim());
                    }
                }}
                className={cn('w-full resize-none bg-transparent text-[var(--ds-text-primary)] focus:outline-none', compact ? 'text-sm leading-6' : 'text-message')}
            />
            <div className="flex flex-wrap items-center justify-between gap-2">
                {hint ? <span className="text-xs text-[var(--ds-text-muted)]">{hint}</span> : <span />}
                <div className="ml-auto flex gap-1.5">
                    <Button type="button" variant="outline" size="sm" onClick={onCancel}>{__('Cancel')}</Button>
                    <Button
                        type="button"
                        size="sm"
                        disabled={!editText.trim() || running}
                        onClick={() => onSubmit(editText.trim())}
                        data-testid="save-edit-message"
                    >
                        {__('Save and resend')}
                    </Button>
                </div>
            </div>
        </div>
    );
}

/** Claude Duet-style queued messages deck ("À suivre (N)") shown directly above the composer while an answer streams. */
export function ChatQueuedCard({ queued, onRemove, onResume = null, paused = false, className }) {
    if (!queued?.length) {
        return null;
    }
    const failed = Boolean(queued[0].failed);
    return (
        <div
            className={cn(
                'motion-message grid gap-1.5 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-bubble-assistant)] px-3.5 py-2.5 shadow-[var(--ds-shadow-card-flat)]',
                className,
            )}
            data-testid="composer-queued-deck"
        >
            <div className="flex items-center justify-between gap-3">
                <span className="text-[12px] font-medium leading-4 text-[var(--ds-text-muted)]" role="status">
                    {failed ? 'Non envoyé' : paused ? 'En pause' : 'À suivre'} ({queued.length})
                </span>
                {onResume && (failed || paused) && (
                    <Button type="button" size="xs" onClick={onResume} data-testid="queue-resume">
                        {failed ? 'Réessayer' : 'Envoyer'}
                    </Button>
                )}
            </div>
            <ul className="grid gap-1">
                {queued.map((q, i) => (
                    <li key={i} className="flex items-center justify-between gap-2 text-[13.5px] leading-snug text-[var(--ds-text-primary)]">
                        <span className="min-w-0 flex-1 truncate">
                            {q.text || `${q.files?.length || 1} fichier${(q.files?.length || 1) > 1 ? 's' : ''}`}
                        </span>
                        {q.files?.length > 0 && q.text && (
                            <span className="shrink-0 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-2)] px-1.5 py-0.5 text-[12px] text-[var(--ds-text-muted)] shadow-[var(--ds-shadow-card-flat)]">
                                +{q.files.length}
                            </span>
                        )}
                        {onRemove && (
                            <Tooltip label={__('Remove from queue')} side="top">
                                <button
                                    type="button"
                                    onClick={() => onRemove(i)}
                                    aria-label={__('Remove from queue')}
                                    className="grid hit size-6 shrink-0 place-items-center rounded-[var(--ds-radius-xs)] text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X stroke={1.5} className="size-3.5" />
                                </button>
                            </Tooltip>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Shared queued-messages pills shown inside ChatComposer topTray (kept for compact callers like Assistant). */
export function ChatQueuedPills({ queued, onRemove }) {
    if (!queued?.length) {
        return null;
    }
    return queued.map((q, i) => (
        <span key={i} className="inline-flex h-7 max-w-72 items-center gap-1.5 rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-bubble-assistant)] px-2 text-xs text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)]">
            <Clock stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
            <span className="truncate">{q.text || `${q.files?.length || 1} fichier(s)`}</span>
            {onRemove && (
                <button
                    type="button"
                    onClick={() => onRemove(i)}
                    aria-label={__('Remove from queue')}
                    className="grid hit size-5 shrink-0 place-items-center rounded-[var(--ds-radius-xs)] text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                >
                    <X stroke={1.5} className="size-3.5" />
                </button>
            )}
        </span>
    ));
}

/** Shared Markdown transcript exporter used by both Creator Chat and Learner Assistant. */
export function exportChatMarkdown(title, entries) {
    if (!entries || entries.length === 0) {
        return;
    }
    const header = `# ${title || 'Conversation'}\n\n`;
    const body = entries.map((entry) => {
        const who = entry.role === 'user' ? '## Vous' : (entry.note ? '### Plateforme' : '## Assistant');
        const filesLine = entry.files?.length ? `\n*Fichiers joints : ${entry.files.map((f) => f.name).join(', ')}*\n` : '';
        const sources = entry.sources?.length
            ? `\n**Sources :**\n${entry.sources.map((s, i) => `${i + 1}. ${s.url ? `[${s.label}](${s.url})` : s.label}`).join('\n')}\n`
            : '';
        return `${who}${filesLine}\n${entry.text || ''}${sources}`;
    }).join('\n---\n\n');
    const blob = new Blob([header + body], { type: 'text/markdown;charset=utf-8' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = `${(title || 'conversation').toLowerCase().replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'conversation'}.md`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    toast.success(__('Conversation exported as Markdown.'));
}

/**
 * Stacked clickable starter prompt cards (YouTube Gemini / real-chat empty state style):
 * clean icon + prompt label, works in both docked side-panels and full-page empty chats.
 */
export function ChatStarterList({ title = null, subtitle = null, items = [], onPick, disabled = false, compact = false }) {
    return (
        <div className={cn('grid gap-3', compact ? 'py-1' : 'py-4')} data-testid="chat-starters">
            {(title || subtitle) && (
                <div className="grid gap-1">
                    {title && (
                        <h2 className={cn('flex items-center gap-2 font-semibold text-[var(--ds-text-primary)]', compact ? 'text-sm' : 'text-xl tracking-tight')}>
                            <Sparkles className={cn('shrink-0 text-[var(--ds-brand)]', compact ? 'size-4' : 'size-5')} aria-hidden />
                            <span>{title}</span>
                        </h2>
                    )}
                    {subtitle && <p className={cn('text-[var(--ds-text-secondary)]', compact ? 'text-xs leading-5' : 'text-sm leading-6')}>{subtitle}</p>}
                </div>
            )}
            {items.length > 0 && (
                <div className="grid gap-2">
                    {items.map((item) => {
                        const Icon = item.icon || Sparkles;
                        return (
                            <button
                                key={item.prompt || item.label}
                                type="button"
                                disabled={disabled}
                                onClick={() => onPick(item.prompt || item.label)}
                                className={cn(
                                    'group flex w-full items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-50',
                                    compact ? 'px-3 py-2.5 text-[13.5px] leading-5' : 'px-4 py-3 text-sm leading-5',
                                )}
                            >
                                <Icon className="size-4 shrink-0 text-[var(--ds-text-muted)] transition-colors duration-150 group-hover:text-[var(--ds-brand)]" aria-hidden />
                                <span className="min-w-0 flex-1 font-medium text-[var(--ds-text-primary)]">{item.label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
