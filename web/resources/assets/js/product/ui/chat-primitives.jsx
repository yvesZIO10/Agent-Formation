import { useCallback, useEffect, useImperativeHandle, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconArrowDown as ArrowDown, IconArrowUp as ArrowUp, IconCheck as Check, IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconClock as Clock, IconCopy as Copy, IconCornerDownRight as CornerDownRight, IconFilePencil as FilePen, IconInfoCircle as Info, IconLoader2 as Loader2, IconMicrophone as Mic, IconPencil as Pencil, IconPlus as Plus, IconRotate as RotateCcw, IconSparkles as Sparkles, IconSquare as Square, IconThumbDown as ThumbsDown, IconThumbUp as ThumbsUp, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { loadKatex, markdownToProductHtml } from '../../base/markdown';
import { announceCreditsExhausted, cn, api, humanError, isCreditsExhaustedCode, meterVoice, requestHeaders, upload } from '../lib';
import { Button } from './button';
import { createRealtimeBuffer, isRealtimeQuotaOrAuthError, joinDictation, localeForSpeechRecognition, shortLanguageCode } from './dictation-helpers';
import { IconButton } from './icon-button';
import { AdaptiveContextMenu, MenuDivider, MenuFooter, MenuPanel, MenuRowItem, createContextAnchor } from '../components/ui/Overlays';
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

/** Shared Markdown renderer for every chat surface: code copy, KaTeX, Mermaid diagrams, and clickable [n] citations. */
export function ChatMarkdown({ text, scope = '', compact = false, citations = null, onCitationClick = null, localImages = true }) {
    const ref = useRef(null);
    const html = useMemo(() => {
        // Images of this site only, unless the text comes from the platform's own pages (CMS).
        const rendered = markdownToProductHtml(text || '', scope, { localImages });
        return citations?.length ? injectCitations(rendered, citations) : rendered;
    }, [text, scope, citations, localImages]);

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
                    el.innerHTML = katex.renderToString(source, { displayMode, throwOnError: false, output: 'mathml' });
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
        <div
            ref={ref}
            className={cn('prose-thread break-words', compact && 'prose-thread-compact')}
            onClick={onClick}
            // eslint-disable-next-line react/no-danger
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}

/** Shared top floating header bar for any chat surface: 48 px with progressive 76 px feather (zero hard border-b). */
export function ChatHeader({ left, right = null, compact = false, className }) {
    return (
        <header className={cn('relative z-20 shrink-0', className)}>
            <div
                aria-hidden="true"
                className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                style={{ height: 'var(--ds-header-feather-h)' }}
            />
            <div className={cn('relative flex items-center gap-1.5', compact ? 'h-12 px-3' : 'h-12 px-4 sm:px-5')}>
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
                {copied ? <Check className="text-primary" /> : <Copy />}
            </IconButton>
        </div>
    );
}

/** Shared user bubble primitive with Suite DS surface, 18 px radius, and right-click AdaptiveContextMenu. */
export function ChatUserBubble({ text, compact = false, attachments = null, actions = null, timestamp = null, onEdit = null, className, children = null }) {
    const [ctxAnchor, setCtxAnchor] = useState(null);
    const copyText = async () => {
        if (!text) return;
        try {
            await navigator.clipboard.writeText(text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div
            onContextMenu={text ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            className={cn('motion-message group/user relative grid justify-items-end gap-1', className)}
        >
            {attachments && (
                <div className="flex max-w-[85%] flex-wrap justify-end gap-2">{attachments}</div>
            )}
            {text && (
                <div
                    className={cn(
                        'max-w-[85%] whitespace-pre-wrap break-words rounded-[var(--ds-radius-bubble)] rounded-br-[6px] bg-[var(--ds-surface-bubble-user)] px-4 py-2.5 text-[var(--ds-text-primary)]',
                        compact ? 'text-[14px] leading-5' : 'text-[15px] leading-[22px]',
                    )}
                >
                    {text}
                </div>
            )}
            {children}
            {actions}
            {text && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    <MenuPanel>
                        <MenuRowItem icon={Copy} label={__('Copy')} onPress={() => { setCtxAnchor(null); copyText(); }} />
                        {onEdit && (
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
                <span key={i} className="size-1.5 animate-pulse rounded-full bg-label-3" style={{ animationDelay: `${i * 150}ms` }} />
            ))}
        </span>
    );
}

/** Inline error banner inside an assistant turn, with optional Retry action. */
export function ChatErrorBanner({ message, onRetry = null, disabled = false }) {
    return (
        <div className="mt-2 flex flex-wrap items-center gap-3 rounded-xl border border-destructive/20 bg-destructive/5 px-3.5 py-2.5 text-sm text-destructive first:mt-0">
            <CircleAlert className="size-4 shrink-0" />
            <span className="min-w-0 flex-1">{message}</span>
            {onRetry && !disabled && (
                <Button type="button" variant="outline" size="sm" onClick={onRetry}>
                    <RotateCcw className="size-3.5" />{__('Try again')}
                </Button>
            )}
        </div>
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
                {copied ? <Check className="text-primary" /> : <Copy />}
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
                        <ThumbsUp className={cn(feedback === 'up' && 'fill-current text-primary')} />
                    </IconButton>
                    <IconButton size="sm" tooltip="top" label={__('Bad answer')} aria-pressed={feedback === 'down'} onClick={() => onRate(feedback === 'down' ? null : 'down')}>
                        <ThumbsDown className={cn(feedback === 'down' && 'fill-current text-destructive')} />
                    </IconButton>
                </>
            )}
            {meta && <span className="ml-2 text-xs text-label-4">{meta}</span>}
        </div>
    );
}

/** Shared assistant turn wrapper with right-click AdaptiveContextMenu and MenuFooter timestamp. */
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
    afterText = null,
    error = null,
    onRetry = null,
    retryDisabled = false,
    actions = null,
    timestamp = null,
    testId = 'assistant-message',
}) {
    const [ctxAnchor, setCtxAnchor] = useState(null);
    const copyText = async () => {
        if (!text) return;
        try {
            await navigator.clipboard.writeText(text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div
            onContextMenu={text ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            className={cn('motion-message group/answer relative min-w-0', className)}
            data-testid={testId}
        >
            {leading}
            {text && (
                <div data-assistant-prose="">
                    <ChatMarkdown
                        text={text}
                        scope={scope}
                        compact={compact}
                        citations={citations}
                        onCitationClick={onCitationClick}
                    />
                </div>
            )}
            {streaming && !text && !hasActivity && <ChatStreamingDots label={streamingLabel} />}
            {afterText}
            {error && <ChatErrorBanner message={error} onRetry={onRetry} disabled={retryDisabled} />}
            {actions}
            {text && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    <MenuPanel>
                        <MenuRowItem icon={Copy} label={__('Copy')} onPress={() => { setCtxAnchor(null); copyText(); }} />
                        {onRetry && !retryDisabled && (
                            <MenuRowItem icon={RotateCcw} label={__('Regenerate')} onPress={() => { setCtxAnchor(null); onRetry(); }} />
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

/**
 * Shared floating composer: 24 px rounded card, soft shadow, auto-growing textarea,
 * optional mode/scope header, left/right action bars, and circular Send/Stop button.
 */
export function ChatComposer({
    text,
    setText,
    onSend,
    onStop = null,
    running = false,
    sending = false,
    disabled = false,
    canSend = null,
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
        if (el) {
            el.style.height = 'auto';
            const maxH = Math.max(96, Math.round(window.innerHeight / (compact ? 4.2 : 3)));
            el.style.height = `${Math.min(el.scrollHeight, maxH)}px`;
            if (el.scrollHeight > maxH) {
                el.scrollTop = el.scrollHeight;
            }
        }
    }, [text, compact, area]);

    const ready = canSend !== null ? canSend : (text.trim() !== '' && !sending && !disabled);

    return (
        <div className="relative @container">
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
                        className="flex items-center gap-2 rounded-t-2xl border-b border-hairline bg-fill-1/40 px-3.5 py-2 text-[13px] text-label-2"
                        data-testid="composer-quote-strip"
                    >
                        <CornerDownRight className="size-3.5 shrink-0 text-label-3" aria-hidden />
                        <blockquote className="min-w-0 flex-1 truncate text-label-2">
                            « {quote} »
                        </blockquote>
                        {onClearQuote && (
                            <button
                                type="button"
                                onClick={onClearQuote}
                                aria-label={__('Remove quote')}
                                data-testid="composer-quote-clear"
                                className="grid size-6 shrink-0 place-items-center rounded-md text-label-3 transition-colors hover:bg-fill-2 hover:text-label-1"
                            >
                                <X className="size-3.5" />
                            </button>
                        )}
                    </div>
                )}
                {topTray}
                {header}
                <textarea
                    ref={area}
                    aria-label={ariaLabel || __('Your message')}
                    autoFocus={autoFocus}
                    rows={1}
                    maxLength={maxLength}
                    value={text}
                    disabled={disabled}
                    placeholder={placeholder}
                    className={cn(
                        'block w-full resize-none bg-transparent text-label-1 placeholder:text-label-4 focus:outline-none focus-visible:outline-none disabled:opacity-60',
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
                        {running && onStop ? (
                            <IconButton
                                label={__('Stop the answer')}
                                tooltip="top"
                                size={compact ? 'sm' : 'md'}
                                onClick={onStop}
                                className="rounded-full bg-label-1 text-surface hover:bg-label-1 hover:text-surface"
                            >
                                <Square className="!size-3.5 fill-current" />
                            </IconButton>
                        ) : (
                            <button
                                type="submit"
                                aria-label={__('Send')}
                                disabled={!ready}
                                className={cn(
                                    'grid shrink-0 place-items-center rounded-full transition-colors duration-[var(--ds-dur-hover)]',
                                    compact ? 'size-8 [&_svg]:size-4' : 'size-9 [&_svg]:size-[18px]',
                                    ready
                                        ? 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)]'
                                        : 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-muted)]',
                                )}
                            >
                                {sending ? <Loader2 className="animate-spin" /> : <ArrowUp />}
                            </button>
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

    const dockClass = compact ? 'w-full px-3' : CHAT_COLUMN;

    return (
        <div data-thread-bounds="true" className={cn('relative flex min-h-0 flex-1 flex-col', className)}>
            <div ref={scrollBox} onScroll={onThreadScroll} className="chat-scroll min-h-0 flex-1 overflow-y-auto">
                <div
                    className={cn(
                        compact ? 'grid grid-cols-[minmax(0,1fr)] px-3.5 pt-4 pb-8' : cn(CHAT_COLUMN, 'grid grid-cols-[minmax(0,1fr)] pt-6 pb-16'),
                    )}
                    data-testid={testId}
                >
                    {children}
                    <div ref={bottom} />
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
                        className="inline-flex h-7 items-center gap-1.5 rounded-[var(--ds-radius-base)] px-2.5 text-[13.5px] font-normal text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-selected)]"
                    >
                        <CornerDownRight className="size-3.5 text-[var(--ds-text-secondary)]" />
                        <span>{__('Reply')}</span>
                    </button>
                </div>
            )}
            <div className={cn(dockClass, 'relative pb-3')}>
                <div
                    aria-hidden="true"
                    className="ds-footer-feather pointer-events-none absolute inset-x-0 -top-10 h-10"
                />
                {showScrollDown && (
                    <div className="pointer-events-none absolute inset-x-0 -top-12 z-20 flex justify-center">
                        <button
                            type="button"
                            onClick={() => scrollToBottom(true)}
                            aria-label={__('Scroll to bottom')}
                            className="ds-jump-pill pointer-events-auto grid size-9 place-items-center rounded-full text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                            data-testid="scroll-to-bottom"
                        >
                            <ArrowDown className="size-4" />
                        </button>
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

/** Perplexity-style follow-up suggestions below the latest answer: one line each, ↳ icon, hairline dividers. */
export function ChatFollowUps({ items, onPick, disabled = false, compact = false }) {
    if (!items?.length) {
        return null;
    }
    return (
        <ul className="motion-message mt-4 divide-y divide-hairline border-t border-hairline" data-testid="suggestions">
            {items.map((said) => (
                <li key={said}>
                    <button
                        type="button"
                        disabled={disabled}
                        onClick={() => onPick(said)}
                        className={cn(
                            'group flex w-full items-center gap-3 text-left text-label-2 transition-colors duration-150 hover:text-label-1 disabled:opacity-50',
                            compact ? 'py-2.5 text-sm' : 'py-3 text-[15px]',
                        )}
                    >
                        <CornerDownRight className="size-4 shrink-0 text-label-3 transition-colors duration-150 group-hover:text-primary" />
                        <span className="min-w-0 flex-1">{said}</span>
                        <Plus className="size-4 shrink-0 text-label-3 opacity-0 transition-opacity duration-150 group-hover:opacity-100" />
                    </button>
                </li>
            ))}
        </ul>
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
    return {
        // The names the back office gives the models come first; these never name the supplier (07/12).
        'claude-haiku-5-5': 'Rapide',
        'claude-sonnet-5-5': 'Équilibré',
        'claude-opus-5-5': 'Approfondi',
        'gpt-live-1.1': 'Vocal en direct',
    }[key] || key;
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
        } finally {
            s.dispose?.();
            sessionRef.current = null;
            finalizeFallbackOnText(lastDictatedRef.current);
            setState('idle');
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
                    emitLive(clean);
                }
            } catch (err) {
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
                if (!lastDictatedRef.current) {
                    toast.info(__('No speech detected. Speak clearly into your microphone and try again.'));
                }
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
                const clean = String(text || '').trim();
                if (clean) {
                    emitLive(clean);
                } else if (!lastDictatedRef.current) {
                    toast.info(__('No speech detected. Speak clearly into your microphone and try again.'));
                }
            } catch (e) {
                if (!lastDictatedRef.current) {
                    toast.error(e.code === 'transcription_unavailable' ? __('Dictation is not available on this server.') : humanError(e));
                }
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
                    } catch {
                        // Local Whisper unavailable; fall through cleanly.
                    }
                }
            }
        };

        setState('recording');
    };

    const start = async () => {
        if (state !== 'idle' || disabled) {
            return;
        }
        prefixRef.current = valueRef.current || '';
        lastEmittedRef.current = valueRef.current || '';
        lastDictatedRef.current = '';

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
            toast.error(__('The microphone could not be opened. Check the permission of the browser.'));
            return;
        }

        const lang = shortLanguageCode(document.documentElement.lang || 'fr');
        const session = {
            disposed: false,
            stopping: false,
            cancelled: false,
            stream,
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
        sessionRef.current = session;
        setState('connecting');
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
            <Tooltip label={__('Cancel dictation')} side="top">
                <button
                    type="button"
                    onClick={() => stopSession({ cancel: true })}
                    aria-label={__('Connecting microphone…')}
                    className={cn(
                        'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-primary/25 bg-primary/8 px-2.5 text-xs font-medium text-primary transition-colors hover:bg-primary/15',
                        size === 'sm' ? 'h-7' : 'h-8',
                    )}
                >
                    <Loader2 className="size-3.5 animate-spin" aria-hidden />
                    <span className="hidden @[480px]:inline">{__('Live…')}</span>
                </button>
            </Tooltip>
        );
    }

    if (state === 'writing') {
        return <IconButton size={size} label={__('Writing what you said…')} disabled><Loader2 className="animate-spin" /></IconButton>;
    }

    if (state === 'recording') {
        const mm = Math.floor(seconds / 60);
        const ss = String(seconds % 60).padStart(2, '0');
        return (
            <div
                className={cn(
                    'inline-flex shrink-0 items-center gap-1 rounded-full border border-primary/30 bg-primary/8 pl-2.5 pr-1 text-xs font-medium text-primary',
                    size === 'sm' ? 'h-7' : 'h-8',
                )}
                data-testid="chat-dictation-live"
            >
                <LiveWaveBars barsRef={barsRef} />
                <span className="ml-0.5 tabular-nums">{`${mm}:${ss}`}</span>
                <Tooltip label={__('Finish dictation')} side="top">
                    <button
                        type="button"
                        onClick={() => stopSession({ cancel: false })}
                        aria-label={__('Finish dictation')}
                        className={cn(
                            'grid shrink-0 place-items-center rounded-full bg-primary text-primary-foreground transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                            size === 'sm' ? 'size-5' : 'size-6',
                        )}
                    >
                        <Check className="size-3.5" aria-hidden />
                    </button>
                </Tooltip>
                <Tooltip label={__('Cancel dictation')} side="top">
                    <button
                        type="button"
                        onClick={() => stopSession({ cancel: true })}
                        aria-label={__('Cancel dictation')}
                        className={cn(
                            'grid shrink-0 place-items-center rounded-full text-label-3 transition-colors hover:bg-fill-2 hover:text-label-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                            size === 'sm' ? 'size-5' : 'size-6',
                        )}
                    >
                        <X className="size-3.5" aria-hidden />
                    </button>
                </Tooltip>
            </div>
        );
    }

    return <IconButton size={size} label={__('Dictate')} onClick={start} disabled={disabled} data-testid="chat-dictation-start"><Mic /></IconButton>;
}

const PANEL_MAX = 320;

/** Shared floating `+` / `/` command & quick-action panel anchored to any ChatComposer (portaled, auto-flips above/below). */
export function ChatComposerPanel({ items, active, onChoose, onHover }) {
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
            const estimated = Math.min(PANEL_MAX, Math.max(96, items.length * 40 + 20));
            const naturalHeight = panel.current?.scrollHeight
                ? Math.min(PANEL_MAX, panel.current.scrollHeight)
                : estimated;
            const gap = 8;
            const margin = 12;
            const pos = computePopdownPlacement(box, {
                width: box.width,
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
                width: Math.round(box.width),
                height: pos.maxHeight,
            });
        };
        measure();
        const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null;
        ro?.observe(host);
        window.addEventListener('resize', measure);
        window.addEventListener('scroll', measure, true);
        return () => {
            ro?.disconnect();
            window.removeEventListener('resize', measure);
            window.removeEventListener('scroll', measure, true);
        };
    }, [items.length]);

    const content = (
        <div
            ref={panel}
            onMouseDown={(e) => e.preventDefault()}
            className={cn(
                'motion-menu chat-scroll scroll-rounded @container fixed z-50 overflow-y-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)] [--scroll-corner:0.875rem]',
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
        >
            {items.map((item, index) => (item.section ? (
                <p key={`s-${item.section}`} className={cn('px-2.5 pb-1 text-xs text-label-3', index === 0 ? 'pt-1' : 'pt-2')}>{item.section}</p>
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
                        'flex min-h-10 w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left text-sm transition-colors duration-150 [&_svg]:size-[18px] [&_svg]:shrink-0',
                        index === active && 'bg-fill-1',
                    )}
                >
                    {item.icon && <item.icon className="text-label-2" />}
                    <span className="min-w-0 flex-1 truncate text-label-1">{item.label}</span>
                    {item.hint && <span className="hidden max-w-[42%] shrink-0 truncate text-xs text-label-3 @[420px]:inline">{item.hint}</span>}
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
                className={cn('w-full resize-none bg-transparent text-label-1 focus:outline-none', compact ? 'text-sm leading-6' : 'text-message')}
            />
            <div className="flex flex-wrap items-center justify-between gap-2">
                {hint ? <span className="text-xs text-label-3">{hint}</span> : <span />}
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

/** Shared queued-messages pills shown inside ChatComposer topTray while an answer is streaming. */
export function ChatQueuedPills({ queued, onRemove }) {
    if (!queued?.length) {
        return null;
    }
    return queued.map((q, i) => (
        <span key={i} className="inline-flex h-8 max-w-72 items-center gap-1.5 rounded-md bg-fill-1 px-2 text-xs text-label-2">
            <Clock className="size-3.5 shrink-0" />
            <span className="truncate">{q.text || `${q.files?.length || 1} fichier(s)`}</span>
            {onRemove && (
                <button
                    type="button"
                    onClick={() => onRemove(i)}
                    aria-label={__('Remove from queue')}
                    className="grid size-5 shrink-0 place-items-center rounded-sm hover:bg-fill-2"
                >
                    <X className="size-3.5" />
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
                        <h2 className={cn('flex items-center gap-2 font-semibold text-label-1', compact ? 'text-sm' : 'text-xl tracking-tight')}>
                            <Sparkles className={cn('shrink-0 text-primary', compact ? 'size-4' : 'size-5')} aria-hidden />
                            <span>{title}</span>
                        </h2>
                    )}
                    {subtitle && <p className={cn('text-label-2', compact ? 'text-xs leading-5' : 'text-sm leading-6')}>{subtitle}</p>}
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
                                <Icon className="size-4 shrink-0 text-label-3 transition-colors duration-150 group-hover:text-primary" aria-hidden />
                                <span className="min-w-0 flex-1 font-medium text-label-1">{item.label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
