import { useCallback, useEffect, useImperativeHandle, useLayoutEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowDown, ArrowUp, Check, CircleAlert, CircleCheck, Clock, Copy, CornerDownRight, FilePen, Info, Loader2, Mic, Pencil, Plus, RotateCcw, Sparkles, Square, ThumbsDown, ThumbsUp, X,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToProductHtml } from '../../base/markdown';
import { cn, humanError, upload } from '../lib';
import { Button } from './button';
import { IconButton } from './icon-button';
import { computePopdownPlacement } from './popdown';
import { Tooltip } from './tooltip';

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

/** Shared user bubble primitive: identical shape, fill, spacing, and animation across all chats. */
export function ChatUserBubble({ text, compact = false, attachments = null, actions = null, className, children = null }) {
    return (
        <div className={cn('motion-message group/user grid justify-items-end gap-1', className)}>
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
            <div ref={scrollBox} onScroll={onThreadScroll} className="chat-scroll min-h-0 flex-1 overflow-y-auto">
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
        'claude-haiku-5-5': 'Claude Haiku',
        'claude-sonnet-5-5': 'Claude Sonnet',
        'claude-opus-5-5': 'Claude Opus',
        'gpt-live-1.1': 'Vocal en direct',
    }[key] || key;
}

/** Shared Whisper voice-to-text dictation button used in every chat composer. */
export function ChatDictation({ endpoint, onText, size = 'default', disabled = false }) {
    const [state, setState] = useState('idle');
    const [seconds, setSeconds] = useState(0);
    const recorder = useRef(null);
    const streamRef = useRef(null);

    useEffect(() => {
        if (state !== 'recording') {
            setSeconds(0);
            return undefined;
        }
        const started = Date.now();
        const id = setInterval(() => setSeconds(Math.floor((Date.now() - started) / 1000)), 250);
        return () => clearInterval(id);
    }, [state]);

    // Release microphone cleanly if the composer unmounts while recording.
    useEffect(() => () => {
        try {
            if (recorder.current && recorder.current.state !== 'inactive') {
                recorder.current.onstop = null;
                recorder.current.stop();
            }
        } catch {
            // Ignore cleanup errors.
        }
        streamRef.current?.getTracks().forEach((t) => t.stop());
    }, []);

    const start = async () => {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true,
                    channelCount: 1,
                },
            });
            streamRef.current = stream;
            const preferred = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4']
                .find((m) => typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported?.(m));
            const media = preferred ? new MediaRecorder(stream, { mimeType: preferred }) : new MediaRecorder(stream);
            const chunks = [];
            media.ondataavailable = (e) => {
                if (e.data && e.data.size > 0) {
                    chunks.push(e.data);
                }
            };
            media.onstop = async () => {
                stream.getTracks().forEach((t) => t.stop());
                streamRef.current = null;
                const mime = media.mimeType || preferred || 'audio/webm';
                const blob = new Blob(chunks, { type: mime });
                if (blob.size < 400) {
                    setState('idle');
                    toast.info(__('No speech detected. Speak clearly into your microphone and try again.'));
                    return;
                }
                setState('writing');
                try {
                    const ext = mime.includes('mp4') ? 'm4a' : mime.includes('ogg') ? 'ogg' : 'webm';
                    const lang = (document.documentElement.lang || 'fr').slice(0, 2).toLowerCase() || 'fr';
                    const form = new FormData();
                    form.append('audio', blob, `dictee.${ext}`);
                    form.append('language', lang);
                    const { text } = await upload(endpoint, form);
                    const clean = String(text || '').trim();
                    if (clean) {
                        onText(clean);
                    } else {
                        toast.info(__('No speech detected. Speak clearly into your microphone and try again.'));
                    }
                } catch (e) {
                    toast.error(e.code === 'transcription_unavailable' ? __('Dictation is not available on this server.') : humanError(e));
                } finally {
                    setState('idle');
                }
            };
            recorder.current = media;
            media.start(250);
            setState('recording');
        } catch {
            toast.error(__('The microphone could not be opened. Check the permission of the browser.'));
        }
    };

    if (state === 'writing') {
        return <IconButton size={size} label={__('Writing what you said…')} disabled><Loader2 className="animate-spin" /></IconButton>;
    }
    if (state === 'recording') {
        const mm = Math.floor(seconds / 60);
        const ss = String(seconds % 60).padStart(2, '0');
        return (
            <Tooltip label={__('Stop and write')} side="top">
                <button
                    type="button"
                    onClick={() => recorder.current?.stop()}
                    aria-label={__('Stop and write')}
                    className={cn(
                        'inline-flex shrink-0 items-center gap-1.5 rounded-full bg-destructive/12 px-2.5 text-xs font-medium tabular-nums text-destructive transition-colors hover:bg-destructive/20',
                        size === 'sm' ? 'h-7' : 'h-8',
                    )}
                >
                    <span className="size-2 animate-pulse rounded-full bg-destructive" aria-hidden />
                    <span>{`${mm}:${ss}`}</span>
                    <Square className="size-3 fill-current" aria-hidden />
                </button>
            </Tooltip>
        );
    }
    return <IconButton size={size} label={__('Dictate')} onClick={start} disabled={disabled}><Mic /></IconButton>;
}

const PANEL_MAX = 320;

/** Shared floating `+` / `/` command & quick-action panel anchored to any ChatComposer (auto-flips above/below). */
export function ChatComposerPanel({ items, active, onChoose, onHover }) {
    const panel = useRef(null);
    const [place, setPlace] = useState({ above: false, height: PANEL_MAX });
    useLayoutEffect(() => {
        const measure = () => {
            const box = panel.current?.parentElement?.getBoundingClientRect();
            if (!box) {
                return;
            }
            const naturalHeight = panel.current?.scrollHeight || Math.min(PANEL_MAX, Math.max(120, items.length * 40 + 16));
            const pos = computePopdownPlacement(box, {
                width: box.width,
                height: naturalHeight,
                maxHeight: PANEL_MAX,
                preferredSide: 'bottom',
                gap: 8,
                margin: 12,
            });
            setPlace({ above: pos.side === 'top', height: pos.maxHeight });
        };
        measure();
        window.addEventListener('resize', measure);
        window.addEventListener('scroll', measure, true);
        return () => {
            window.removeEventListener('resize', measure);
            window.removeEventListener('scroll', measure, true);
        };
    }, [items.length]);
    return (
        <div
            ref={panel}
            className={cn(
                'motion-menu chat-scroll scroll-rounded absolute inset-x-0 z-30 overflow-y-auto rounded-2xl bg-surface px-1.5 shadow-float ring-1 ring-stroke [--scroll-corner:1rem]',
                place.above ? 'bottom-full mb-2 origin-bottom' : 'top-full mt-2 origin-top',
            )}
            style={{ maxHeight: place.height }}
            data-state="open"
            role="listbox"
        >
            {items.map((item, index) => (item.section ? (
                <p key={`s-${item.section}`} className="px-2.5 pt-2 pb-1 text-xs text-label-3">{item.section}</p>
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
                    {item.hint && <span className="max-w-[40%] shrink-0 truncate text-xs text-label-3">{item.hint}</span>}
                </button>
            )))}
        </div>
    );
}

/** Shared in-place edit box when editing a previously sent user message. */
export function ChatUserEditBox({ initialText, onCancel, onSubmit, running = false, hint = null, compact = false, className }) {
    const [editText, setEditText] = useState(initialText || '');
    useEffect(() => {
        setEditText(initialText || '');
    }, [initialText]);

    return (
        <div className={cn('motion-message grid gap-2 rounded-2xl border border-separator bg-surface p-3 shadow-float', className)} data-testid="edit-message-box">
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
