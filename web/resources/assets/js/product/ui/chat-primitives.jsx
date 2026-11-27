import { useCallback, useEffect, useImperativeHandle, useMemo, useRef, useState } from 'react';
import {
    ArrowDown, ArrowUp, CircleAlert, CircleCheck, Copy, CornerDownRight, FilePen, Info, Loader2, Pencil, Plus, RotateCcw, Sparkles, Square, ThumbsDown, ThumbsUp,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToProductHtml } from '../../base/markdown';
import { cn } from '../lib';
import { Button } from './button';
import { IconButton } from './icon-button';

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
                btn.setAttribute('title', source.label);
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
export function ChatMarkdown({ text, scope = '', compact = false, citations = null, onCitationClick = null }) {
    const ref = useRef(null);
    const html = useMemo(() => {
        const rendered = markdownToProductHtml(text || '', scope);
        return citations?.length ? injectCitations(rendered, citations) : rendered;
    }, [text, scope, citations]);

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

    const onClick = useCallback(async (event) => {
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

/** Shared top header bar for any chat surface (full-page or docked side panel). */
export function ChatHeader({ left, right = null, bordered = false, compact = false, className }) {
    return (
        <header className={cn('flex shrink-0 items-center gap-1.5', compact ? 'h-12 px-3' : 'h-[52px] px-3', bordered && 'border-b border-hairline', className)}>
            <div className="flex min-w-0 flex-1 items-center gap-1.5">{left}</div>
            {right && <div className="ml-auto flex shrink-0 items-center gap-0.5">{right}</div>}
        </header>
    );
}

/** Hover/touch action row under a user message bubble (copy, optional edit). */
export function ChatUserActions({ text, onStartEdit = null, disabled = false }) {
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const link = 'inline-flex h-6 items-center gap-1 rounded-sm px-1.5 text-xs text-label-3 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 disabled:opacity-40 [&_svg]:size-3.5';
    return (
        <div className="absolute top-full right-0 z-10 mt-1 flex gap-1 opacity-0 transition-opacity duration-200 group-hover/user:opacity-100 focus-within:opacity-100 [@media(hover:none)]:opacity-100">
            {onStartEdit && (
                <button type="button" className={link} disabled={disabled} onClick={onStartEdit} data-testid="edit-user-message">
                    <Pencil />{__('Edit')}
                </button>
            )}
            <button type="button" className={link} onClick={copy}>
                <Copy />{__('Copy')}
            </button>
        </div>
    );
}

/** Shared user bubble primitive: identical shape, fill, spacing, and animation across all chats. */
export function ChatUserBubble({ text, compact = false, attachments = null, actions = null, className, children = null }) {
    return (
        <div className={cn('motion-message group/user relative grid justify-items-end gap-1.5', className)}>
            {attachments && (
                <div className="flex max-w-[85%] flex-wrap justify-end gap-1.5">{attachments}</div>
            )}
            {text && (
                <div
                    className={cn(
                        'max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-bubble px-4 py-2.5 text-label-1',
                        compact ? 'text-[14.5px] leading-6' : 'text-message',
                    )}
                >
                    {text}
                </div>
            )}
            {children}
            {actions}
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

/** Platform/system note card inside a thread (status notes, unanswered learner notice, etc.). */
export function ChatNoteCard({ tone = 'info', icon: CustomIcon = null, className, children, testId = 'platform-note' }) {
    const styles = {
        error: { icon: CircleAlert, iconClass: 'text-destructive', box: 'border-destructive/20 bg-destructive/5' },
        success: { icon: CircleCheck, iconClass: 'text-success', box: 'border-hairline bg-fill-1/60' },
        info: { icon: Info, iconClass: 'text-label-3', box: 'border-hairline bg-fill-1/60' },
    }[tone] || { icon: Info, iconClass: 'text-label-3', box: 'border-hairline bg-fill-1/60' };
    const Icon = CustomIcon || styles.icon;
    return (
        <div className={cn('flex items-start gap-3 rounded-xl border px-3.5 py-3 text-sm leading-6', styles.box, className)} data-testid={testId}>
            <Icon className={cn('mt-0.5 size-[18px] shrink-0', styles.iconClass)} aria-hidden />
            <div className="min-w-0 flex-1 text-label-1">{children}</div>
        </div>
    );
}

/** Shared action bar under a finished assistant answer: copy, regenerate, canvas, thumbs, and metadata. */
export function ChatMessageActions({ text, last = false, meta = null, regenerate = null, onRegenerate = null, onOpenCanvas = null, feedback = null, onRate = null }) {
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div
            className={cn(
                '-ml-1.5 mt-1 flex min-h-7 flex-wrap items-center gap-0.5 transition-opacity duration-200 [@media(hover:none)]:opacity-100',
                !last && 'opacity-0 group-hover/answer:opacity-100 focus-within:opacity-100',
            )}
        >
            <IconButton size="sm" tooltip="top" label={__('Copy')} onClick={copy}><Copy /></IconButton>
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

/** Shared assistant turn wrapper: activity/status, Markdown answer, streaming dots, extras, errors, and action bar. */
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
    testId = 'assistant-message',
}) {
    return (
        <div className={cn('motion-message group/answer min-w-0', className)} data-testid={testId}>
            {leading}
            {text && (
                <ChatMarkdown
                    text={text}
                    scope={scope}
                    compact={compact}
                    citations={citations}
                    onCitationClick={onCitationClick}
                />
            )}
            {streaming && !text && !hasActivity && <ChatStreamingDots label={streamingLabel} />}
            {afterText}
            {error && <ChatErrorBanner message={error} onRetry={onRetry} disabled={retryDisabled} />}
            {actions}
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
        }
    }, [text, compact, area]);

    const ready = canSend !== null ? canSend : (text.trim() !== '' && !sending && !disabled);

    return (
        <div className="relative">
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
                    'rounded-2xl border bg-surface shadow-float transition-[border-color,box-shadow] duration-300 focus-within:border-separator',
                    over ? 'border-primary' : 'border-stroke',
                )}
            >
                {topTray}
                {header}
                <textarea
                    ref={area}
                    aria-label={ariaLabel || __('Your message')}
                    autoFocus={autoFocus}
                    rows={compact ? 1 : 2}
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
                <div className={cn('flex items-center justify-end gap-1', compact ? 'px-2.5 pb-2.5 pt-1' : 'px-3 pb-3')}>
                    {leftActions && <div className="mr-auto flex min-w-0 items-center gap-1">{leftActions}</div>}
                    {rightActions}
                    {running && onStop ? (
                        <IconButton
                            label={__('Stop the answer')}
                            tooltip="top"
                            onClick={onStop}
                            className={cn('rounded-full bg-label-1 text-surface hover:bg-label-1 hover:text-surface', compact && 'size-8')}
                        >
                            <Square className="!size-3.5 fill-current" />
                        </IconButton>
                    ) : (
                        <button
                            type="submit"
                            aria-label={__('Send')}
                            disabled={!ready}
                            className={cn(
                                'grid shrink-0 place-items-center rounded-full transition-colors duration-150',
                                compact ? 'size-8 [&_svg]:size-4' : 'size-9 [&_svg]:size-[18px]',
                                ready ? 'bg-primary text-primary-foreground hover:bg-primary/90' : 'bg-fill-3 text-white',
                            )}
                        >
                            {sending ? <Loader2 className="animate-spin" /> : <ArrowUp />}
                        </button>
                    )}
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
    testId = 'thread',
    viewportRef = null,
    className,
}) {
    const scrollBox = useRef(null);
    const bottom = useRef(null);
    const pinnedToBottom = useRef(true);
    const [showScrollDown, setShowScrollDown] = useState(false);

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
    }, []);

    useEffect(() => {
        if (pinnedToBottom.current) {
            bottom.current?.scrollIntoView({ block: 'end' });
        }
    }, [scrollKey]);

    const dockClass = compact ? 'w-full px-3' : CHAT_COLUMN;

    return (
        <div className={cn('flex min-h-0 flex-1 flex-col', className)}>
            <div ref={scrollBox} onScroll={onThreadScroll} className="min-h-0 flex-1 overflow-y-auto">
                <div
                    className={cn(
                        compact ? 'grid grid-cols-[minmax(0,1fr)] px-3.5 pt-4 pb-8' : cn(CHAT_COLUMN, 'grid grid-cols-[minmax(0,1fr)] pt-5 pb-14'),
                    )}
                    data-testid={testId}
                >
                    {children}
                    <div ref={bottom} />
                </div>
            </div>
            <div
                className={cn(
                    dockClass,
                    'relative pb-3 before:pointer-events-none before:absolute before:inset-x-0 before:-top-7 before:h-7 before:bg-gradient-to-t before:from-surface before:to-transparent',
                )}
            >
                {showScrollDown && (
                    <div className="pointer-events-none absolute inset-x-0 -top-11 z-10 flex justify-center">
                        <button
                            type="button"
                            onClick={() => scrollToBottom(true)}
                            className="pointer-events-auto inline-flex h-8 items-center gap-1.5 rounded-full border border-stroke bg-surface px-3 text-xs font-medium text-label-1 shadow-float transition hover:bg-fill-1"
                            data-testid="scroll-to-bottom"
                        >
                            <ArrowDown className="size-3.5" />
                            {__('Scroll to bottom')}
                        </button>
                    </div>
                )}
                {statusBanner}
                {composer}
                {footerHint && (
                    <p className="mt-2 text-center text-xs text-label-3">{footerHint}</p>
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
                                    'group flex w-full items-center gap-3 rounded-xl border border-stroke bg-surface text-left transition-colors duration-150 hover:border-separator hover:bg-fill-1 disabled:opacity-50',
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
