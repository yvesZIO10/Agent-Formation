import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconCloud as Cloud, IconCornerDownLeft as CornerDownLeft, IconBackspace as Delete, IconEye as Eye, IconEyeOff as EyeOff, IconWorld as Globe, IconKey as KeyRound, IconLoader2 as Loader2, IconLock as Lock, IconDeviceDesktop as Monitor, IconRefresh as RefreshCw, IconShieldCheck as ShieldCheck, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading } from '../common';
import { api, cn, dateOf, dateTimeOf, humanError, upload, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';
import { ChromeTabCaptureDialog } from './ChromeTabCaptureDialog';

export const statusMeta = (status) => ({
    active: { label: __('Active'), variant: 'success' },
    ready: { label: __('Ready'), variant: 'success' },
    connecting: { label: __('Connecting'), variant: 'warning' },
    needs_reauth: { label: __('Reconnect required'), variant: 'warning' },
    expired: { label: __('Expired'), variant: 'default' },
    revoked: { label: __('Revoked'), variant: 'outline' },
}[status] || { label: status, variant: 'default' });

export const formatSafeDate = (value, withTime = false) => {
    if (value === null || value === undefined || value === '') return '—';
    const ts = typeof value === 'number'
        ? value
        : (Number.isFinite(Number(value)) ? Number(value) : Math.floor(Date.parse(String(value)) / 1000));
    if (!Number.isFinite(ts) || ts <= 0) return '—';
    try {
        return withTime ? dateTimeOf(ts) : dateOf(ts);
    } catch {
        return '—';
    }
};

export function LiveLoginDialog({ open, onOpenChange, workspace, initialUrl, initialLabel, initialSession, onSaved, onSwitchToChromeCapture = null }) {
    const [url, setUrl] = useState(initialUrl || '');
    const [label, setLabel] = useState(initialLabel || '');
    const [session, setSession] = useState(initialSession || null);
    const [liveUrl, setLiveUrl] = useState(initialSession?.target_url || initialUrl || '');
    const [addressDraft, setAddressDraft] = useState(initialSession?.target_url || initialUrl || '');
    const [editingAddress, setEditingAddress] = useState(false);
    const [showKeyTools, setShowKeyTools] = useState(false);
    const [typed, setTyped] = useState('');
    const [masked, setMasked] = useState(true);
    const [clickMarker, setClickMarker] = useState(null);
    const [streamMode, setStreamMode] = useState('mjpeg'); // 'mjpeg' | 'poll'
    const [streamLoaded, setStreamLoaded] = useState(false);
    const [pollSrc, setPollSrc] = useState(null);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);

    const imgRef = useRef(null);
    const viewportRef = useRef(null);
    const keyBufferRef = useRef('');
    const keyTimerRef = useRef(null);
    const wheelAccumRef = useRef({ dx: 0, dy: 0, x: 640, y: 360 });
    const wheelTimerRef = useRef(null);
    const pollCancelledRef = useRef(false);

    useEffect(() => {
        if (open) {
            const startUrl = initialSession?.target_url || initialUrl || '';
            setUrl(initialUrl || '');
            setLabel(initialLabel || '');
            setSession(initialSession || null);
            setLiveUrl(startUrl);
            setAddressDraft(startUrl);
            setEditingAddress(false);
            setShowKeyTools(false);
            setTyped('');
            setMasked(true);
            setClickMarker(null);
            setStreamMode(initialSession?.stream_url ? 'mjpeg' : 'poll');
            setStreamLoaded(false);
            setPollSrc(null);
            setError(null);
        }
        return () => {
            if (keyTimerRef.current) {
                clearTimeout(keyTimerRef.current);
                keyTimerRef.current = null;
            }
            if (wheelTimerRef.current) {
                clearTimeout(wheelTimerRef.current);
                wheelTimerRef.current = null;
            }
            keyBufferRef.current = '';
            wheelAccumRef.current = { dx: 0, dy: 0, x: 640, y: 360 };
        };
    }, [open, initialUrl, initialLabel, initialSession]);

    useEffect(() => {
        if (!editingAddress) {
            setAddressDraft(liveUrl);
        }
    }, [liveUrl, editingAddress]);

    // Real-time SSE URL/title sync from demo-browser (best-effort; degrades cleanly if SSE unavailable).
    useEffect(() => {
        if (!open || !session?.events_url || typeof EventSource === 'undefined') {
            return undefined;
        }
        let es;
        try {
            es = new EventSource(session.events_url);
            es.addEventListener('state', (evt) => {
                try {
                    const data = JSON.parse(evt.data);
                    if (typeof data?.url === 'string' && data.url && data.url !== 'about:blank') {
                        setLiveUrl(data.url);
                    }
                } catch {
                    // Ignore malformed SSE packets.
                }
            });
            es.addEventListener('closed', () => {
                es?.close();
            });
        } catch {
            return undefined;
        }
        return () => {
            es?.close();
        };
    }, [open, session?.events_url]);

    // Double-buffered sequential single-frame fallback (zero overlapping requests, zero broken icon).
    const requestSingleFrame = useCallback((sid, directFrameUrl) => {
        if (!sid || pollCancelledRef.current) return;
        const base = directFrameUrl
            ? `${directFrameUrl}${directFrameUrl.includes('?') ? '&' : '?'}ts=${Date.now()}`
            : `/api/workspaces/${workspace.id}/cloud-sessions/${sid}/frame?t=${Date.now()}`;
        const preloader = new Image();
        preloader.onload = () => {
            if (pollCancelledRef.current) return;
            setPollSrc(base);
            setStreamLoaded(true);
            setTimeout(() => {
                if (!pollCancelledRef.current) {
                    requestSingleFrame(sid, directFrameUrl);
                }
            }, 350);
        };
        preloader.onerror = () => {
            if (pollCancelledRef.current) return;
            setTimeout(() => {
                if (!pollCancelledRef.current) {
                    requestSingleFrame(sid, directFrameUrl);
                }
            }, 900);
        };
        preloader.src = base;
    }, [workspace.id]);

    useEffect(() => {
        if (!open || !session?.id || !session?.is_live) {
            return undefined;
        }
        if (streamMode === 'mjpeg' && session.stream_url) {
            pollCancelledRef.current = true;
            return undefined;
        }
        pollCancelledRef.current = false;
        requestSingleFrame(session.id, session.frame_url || null);
        return () => {
            pollCancelledRef.current = true;
        };
    }, [open, session?.id, session?.is_live, session?.stream_url, session?.frame_url, streamMode, requestSingleFrame]);

    const handleOpenChange = (next) => {
        if (!next && session) {
            onSaved?.();
        }
        onOpenChange(next);
    };

    const start = async (event) => {
        event.preventDefault();
        const trimmed = url.trim();
        if (!trimmed) {
            setError(__('Enter a valid website address (https://…).'));
            return;
        }
        const normalized = /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;
        setBusy('start');
        setError(null);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/cloud-sessions`, {
                target_url: normalized,
                label: label.trim() || null,
            });
            const created = res.data;
            const current = res.live?.url || created?.target_url || normalized;
            setSession(created);
            setLiveUrl(current);
            setAddressDraft(current);
            setStreamMode(created?.stream_url ? 'mjpeg' : 'poll');
            setStreamLoaded(false);
            setPollSrc(null);
            onSaved?.();
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const sendAction = useCallback(async (payload) => {
        if (!session?.id) return;
        setError(null);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/cloud-sessions/${session.id}/action`, { ...payload, human: true });
            const nextUrl = res?.data?.url;
            if (typeof nextUrl === 'string' && nextUrl && nextUrl !== 'about:blank') {
                setLiveUrl(nextUrl);
            }
        } catch (err) {
            setError(humanError(err));
        }
    }, [session?.id, workspace.id]);

    const mapClientToRemote = (clientX, clientY) => {
        const el = imgRef.current;
        if (!el) return null;
        const rect = el.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return null;
        const xRatio = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
        const yRatio = Math.max(0, Math.min(1, (clientY - rect.top) / rect.height));
        return {
            xPct: xRatio * 100,
            yPct: yRatio * 100,
            x: Math.round(xRatio * 1280),
            y: Math.round(yRatio * 720),
        };
    };

    // Native non-passive wheel scrolling on the live viewport (batched ~110ms).
    useEffect(() => {
        const node = viewportRef.current;
        if (!open || !session?.id || !node) return undefined;
        const onWheel = (event) => {
            event.preventDefault();
            const pt = mapClientToRemote(event.clientX, event.clientY);
            if (pt) {
                wheelAccumRef.current.x = pt.x;
                wheelAccumRef.current.y = pt.y;
            }
            wheelAccumRef.current.dx += event.deltaX;
            wheelAccumRef.current.dy += event.deltaY;
            if (wheelTimerRef.current) return;
            wheelTimerRef.current = setTimeout(() => {
                wheelTimerRef.current = null;
                const { dx, dy, x, y } = wheelAccumRef.current;
                wheelAccumRef.current = { dx: 0, dy: 0, x, y };
                if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
                sendAction({
                    action: 'scroll',
                    x,
                    y,
                    delta_x: Math.round(dx),
                    delta_y: Math.round(dy),
                });
            }, 110);
        };
        node.addEventListener('wheel', onWheel, { passive: false });
        return () => {
            node.removeEventListener('wheel', onWheel);
        };
    }, [open, session?.id, sendAction]);

    const flushKeyBuffer = () => {
        if (keyTimerRef.current) {
            clearTimeout(keyTimerRef.current);
            keyTimerRef.current = null;
        }
        const pending = keyBufferRef.current;
        if (!pending) return;
        keyBufferRef.current = '';
        sendAction({ action: 'type', text: pending });
    };

    const handleViewportKeyDown = (event) => {
        if (!session?.id || busy !== null) return;
        const specialKeys = [
            'Enter', 'Backspace', 'Delete', 'Tab', 'Escape',
            'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight',
            'Home', 'End', 'PageUp', 'PageDown',
        ];
        if (specialKeys.includes(event.key)) {
            event.preventDefault();
            flushKeyBuffer();
            sendAction({ action: 'press_key', key: event.key });
            return;
        }
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        if (event.key.length === 1) {
            event.preventDefault();
            keyBufferRef.current += event.key;
            if (keyTimerRef.current) clearTimeout(keyTimerRef.current);
            keyTimerRef.current = setTimeout(flushKeyBuffer, 110);
        }
    };

    const handleViewportPaste = (event) => {
        const pasted = event.clipboardData?.getData('text');
        if (!pasted || !session?.id || busy !== null) return;
        event.preventDefault();
        flushKeyBuffer();
        sendAction({ action: 'type', text: pasted });
    };

    const handleViewportClick = (event) => {
        if (busy !== null) return;
        viewportRef.current?.focus();
        const pt = mapClientToRemote(event.clientX, event.clientY);
        if (!pt) return;
        setClickMarker({ xPct: pt.xPct, yPct: pt.yPct });
        setTimeout(() => setClickMarker(null), 450);
        sendAction({ action: 'click', x: pt.x, y: pt.y });
    };

    const handleViewportDoubleClick = (event) => {
        if (busy !== null) return;
        viewportRef.current?.focus();
        const pt = mapClientToRemote(event.clientX, event.clientY);
        if (!pt) return;
        sendAction({ action: 'dblclick', x: pt.x, y: pt.y });
    };

    const handleNavigateSubmit = async (event) => {
        event.preventDefault();
        const target = addressDraft.trim();
        if (!target) return;
        setEditingAddress(false);
        viewportRef.current?.focus();
        await sendAction({ action: 'navigate', url: target });
    };

    const handleType = async (event) => {
        event.preventDefault();
        if (!typed) return;
        const text = typed;
        setTyped('');
        await sendAction({ action: 'type', text });
    };

    const capture = async () => {
        if (!session?.id) return;
        flushKeyBuffer();
        setBusy('capture');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/cloud-sessions/${session.id}/capture`);
            toast.success(__('Cloud web session encrypted and saved for 30 days.'));
            onOpenChange(false);
            await onSaved();
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const activeImageSrc = streamMode === 'mjpeg' && session?.stream_url
        ? session.stream_url
        : pollSrc;

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent
                flush={Boolean(session)}
                headerClassName={session ? 'sr-only' : undefined}
                closeClassName={session ? 'hidden' : undefined}
                className={session
                    ? '!flex !h-[92dvh] !max-h-[92dvh] !w-[95vw] !max-w-[1440px] flex-col overflow-hidden bg-[var(--ds-surface-1)] p-0'
                    : undefined}
                title={session ? __('Sign in inside the secure cloud browser') : __('Connect a website in the cloud')}
                description={__('No password stored · Session encrypted for 30 days · 1-click revocation.')}
            >
                {!session ? (
                    <form className="grid min-w-0 gap-4" onSubmit={start}>
                        <Alert className="min-w-0">
                            <ShieldCheck className="size-4 shrink-0 text-[var(--ds-green)]" aria-hidden />
                            <div className="min-w-0 break-words text-xs text-[var(--ds-text-secondary)]">
                                {__('Sign in yourself inside the isolated cloud browser. DemoBox never stores your password — only the encrypted session cookies for 30 days.')}
                            </div>
                        </Alert>
                        <div className="grid gap-1.5">
                            <Label htmlFor="cloud-session-url">{__('Website URL')}</Label>
                            <Input
                                id="cloud-session-url"
                                type="text"
                                required
                                value={url}
                                onChange={(e) => setUrl(e.target.value)}
                                placeholder="https://app.example.com/login"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="cloud-session-label">{__('Label (optional)')}</Label>
                            <Input
                                id="cloud-session-label"
                                type="text"
                                maxLength={120}
                                value={label}
                                onChange={(e) => setLabel(e.target.value)}
                                placeholder={__('e.g. Sales CRM')}
                            />
                        </div>
                        {error && <p className="text-xs text-[var(--ds-danger)]">{error}</p>}
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            {onSwitchToChromeCapture ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                        handleOpenChange(false);
                                        onSwitchToChromeCapture();
                                    }}
                                >
                                    <Monitor className="size-4" aria-hidden />
                                    {__('Record a Chrome tab')}
                                </Button>
                            ) : <span />}
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>{__('Cancel')}</Button>
                                <Button type="submit" busy={busy === 'start'}>{__('Open secure browser')}</Button>
                            </div>
                        </div>
                    </form>
                ) : (
                    <div className="flex min-h-0 flex-1 flex-col overflow-hidden" data-testid="cloud-live-browser">
                        {/* Unified Claude-like top browser chrome */}
                        <div className="flex shrink-0 items-center gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-2">
                            <div className="flex shrink-0 items-center gap-0.5">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'back' })}
                                    aria-label={__('Back')}
                                    data-testid="cloud-browser-back"
                                >
                                    <ArrowLeft className="size-4" aria-hidden />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'forward' })}
                                    aria-label={__('Forward')}
                                    data-testid="cloud-browser-forward"
                                >
                                    <ArrowRight className="size-4" aria-hidden />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'reload' })}
                                    aria-label={__('Reload page')}
                                    data-testid="cloud-browser-reload"
                                >
                                    <RefreshCw className="size-4" aria-hidden />
                                </Button>
                            </div>

                            <form
                                onSubmit={handleNavigateSubmit}
                                className="flex min-w-0 flex-1 items-center gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/70 px-3 py-1 transition-colors focus-within:border-[var(--ds-border)] focus-within:bg-[var(--ds-surface-1)]"
                            >
                                <span
                                    className={cn(
                                        'size-2 shrink-0 rounded-full',
                                        streamLoaded ? 'bg-[var(--ds-green)]' : 'animate-pulse bg-[var(--ds-yellow)]',
                                    )}
                                    aria-hidden
                                />
                                <Lock className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                <input
                                    type="text"
                                    value={addressDraft}
                                    onFocus={() => setEditingAddress(true)}
                                    onBlur={() => setEditingAddress(false)}
                                    onChange={(e) => setAddressDraft(e.target.value)}
                                    aria-label={__('Navigate to URL')}
                                    data-testid="cloud-browser-url"
                                    className="min-w-0 flex-1 bg-transparent text-xs text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)]"
                                />
                                <span className="hidden shrink-0 rounded bg-[var(--ds-green-bg)] px-1.5 py-0.5 text-[12px] font-medium text-[var(--ds-green)] sm:inline-flex">
                                    {__('Live')}
                                </span>
                            </form>

                            <div className="flex shrink-0 items-center gap-1.5">
                                <Button
                                    type="button"
                                    variant={showKeyTools ? 'secondary' : 'ghost'}
                                    size="icon-sm"
                                    onClick={() => setShowKeyTools((v) => !v)}
                                    aria-label={__('Password & keyboard tools')}
                                    data-testid="cloud-browser-key-tools"
                                >
                                    <KeyRound className="size-4" aria-hidden />
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    busy={busy === 'capture'}
                                    disabled={busy !== null}
                                    onClick={capture}
                                    data-testid="cloud-browser-save"
                                >
                                    <ShieldCheck className="size-4" aria-hidden />
                                    {__('Save this connection')}
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    onClick={() => handleOpenChange(false)}
                                    aria-label={__('Close')}
                                    data-testid="cloud-browser-close"
                                >
                                    <X className="size-4" aria-hidden />
                                </Button>
                            </div>
                        </div>

                        {/* Optional masked password & special-keys drawer (quiet by default) */}
                        {showKeyTools && (
                            <form
                                className="flex shrink-0 flex-wrap items-center gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2"
                                onSubmit={handleType}
                            >
                                <Input
                                    type={masked ? 'password' : 'text'}
                                    value={typed}
                                    onChange={(e) => setTyped(e.target.value)}
                                    placeholder={masked ? __('Type password (hidden)…') : __('Type text into the focused field…')}
                                    className="h-8 min-w-[12rem] flex-1 bg-[var(--ds-surface-1)] text-xs"
                                    autoComplete="off"
                                />
                                <Button
                                    type="button"
                                    variant={masked ? 'secondary' : 'outline'}
                                    size="icon-sm"
                                    onClick={() => setMasked((m) => !m)}
                                    aria-label={masked ? __('Show text') : __('Hide text (password)')}
                                >
                                    {masked ? <EyeOff className="size-4" aria-hidden /> : <Eye className="size-4" aria-hidden />}
                                </Button>
                                <Button type="submit" size="sm" variant="outline" disabled={busy !== null || !typed}>
                                    {__('Send text')}
                                </Button>
                                <Tooltip label={__('Next field (Tab)')}>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={busy !== null}
                                        onClick={() => sendAction({ action: 'press_key', key: 'Tab' })}
                                        aria-label={__('Next field (Tab)')}
                                    >
                                        Tab
                                    </Button>
                                </Tooltip>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon-sm"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'press_key', key: 'Backspace' })}
                                    aria-label={__('Backspace')}
                                >
                                    <Delete className="size-4" aria-hidden />
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon-sm"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'press_key', key: 'Enter' })}
                                    aria-label={__('Press Enter')}
                                >
                                    <CornerDownLeft className="size-4" aria-hidden />
                                </Button>
                            </form>
                        )}

                        {/* Full-bleed live browser canvas */}
                        <div
                            ref={viewportRef}
                            tabIndex={0}
                            onKeyDown={handleViewportKeyDown}
                            onPaste={handleViewportPaste}
                            aria-label={__('Interactive cloud browser preview')}
                            data-testid="cloud-browser-viewport"
                            className="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-[var(--ds-surface-0)] p-2 outline-none sm:p-3"
                        >
                            {!streamLoaded && (
                                <div className="pointer-events-none absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 text-center">
                                    <div
                                        className="flex size-11 items-center justify-center rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-0)]"
                                        style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                                    >
                                        <Loader2 className="size-5 animate-spin text-[var(--ds-brand)]" aria-hidden />
                                    </div>
                                    <div className="grid gap-0.5">
                                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Connecting to cloud browser…')}</p>
                                        <p className="text-xs text-[var(--ds-text-muted)]">{session.domain}</p>
                                    </div>
                                </div>
                            )}

                            <div
                                className="relative inline-flex max-h-full max-w-full items-center justify-center overflow-hidden rounded-lg bg-[var(--ds-surface-2)]"
                                style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                            >
                                {activeImageSrc && (
                                    <img
                                        ref={imgRef}
                                        src={activeImageSrc}
                                        alt=""
                                        draggable={false}
                                        onLoad={() => setStreamLoaded(true)}
                                        onError={() => {
                                            if (streamMode === 'mjpeg') {
                                                setStreamMode('poll');
                                            }
                                        }}
                                        onClick={handleViewportClick}
                                        onDoubleClick={handleViewportDoubleClick}
                                        className={cn(
                                            'block max-h-full max-w-full h-auto w-auto cursor-pointer select-none object-contain transition-opacity duration-200',
                                            streamLoaded ? 'opacity-100' : 'opacity-0',
                                        )}
                                    />
                                )}
                                {clickMarker && (
                                    <span
                                        className="pointer-events-none absolute size-6 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-[var(--ds-brand)] bg-[var(--ds-brand)]/20 transition-transform"
                                        style={{ left: `${clickMarker.xPct}%`, top: `${clickMarker.yPct}%` }}
                                        aria-hidden
                                    />
                                )}
                            </div>

                            {busy === 'capture' && (
                                <div
                                    className="pointer-events-none absolute right-4 top-4 z-20 inline-flex items-center gap-1.5 rounded-full bg-[var(--ds-surface-popover)] px-3 py-1.5 text-xs font-medium text-[var(--ds-text-primary)]"
                                    style={{ boxShadow: 'var(--ds-shadow-panel-sm)' }}
                                >
                                    <Loader2 className="size-3.5 animate-spin text-[var(--ds-brand)]" aria-hidden />
                                    {__('Encrypting session…')}
                                </div>
                            )}
                        </div>

                        {/* Quiet single-line bottom strip */}
                        <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2 text-xs">
                            <span className={cn('min-w-0 truncate', error ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-muted)]')}>
                                {error || __('Click, type and scroll directly · No password stored.')}
                            </span>
                            {onSwitchToChromeCapture && (
                                <div className="flex shrink-0 items-center gap-2 text-[var(--ds-text-muted)]">
                                    <span className="hidden sm:inline">{__('Blocked by Cloudflare or SSO?')}</span>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        onClick={() => {
                                            handleOpenChange(false);
                                            onSwitchToChromeCapture();
                                        }}
                                    >
                                        <Monitor className="size-3.5" aria-hidden />
                                        {__('Record a Chrome tab')}
                                    </Button>
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * Lot 12, PR 12.1: No-install Cloud Capture Web sessions manager in `/app/workstations`.
 */
export function CloudBrowserSessionsSection({
    workspace,
    connectOpen = false,
    onConnectOpenChange,
    chromeCaptureOpen: externalChromeCaptureOpen = false,
    onChromeCaptureOpenChange,
    hideConnectButton = false,
}) {
    const navigate = useNavigate();
    const path = `/api/workspaces/${workspace.id}/cloud-sessions`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), `cloud-sessions-${workspace.id}`);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [chromeCaptureOpen, setChromeCaptureOpen] = useState(false);
    const [prefillUrl, setPrefillUrl] = useState('');
    const [prefillLabel, setPrefillLabel] = useState('');
    const [resumeSession, setResumeSession] = useState(null);

    useEffect(() => {
        if (externalChromeCaptureOpen) {
            setChromeCaptureOpen(true);
        }
    }, [externalChromeCaptureOpen]);

    const handleChromeCaptureOpenChange = (next) => {
        setChromeCaptureOpen(next);
        if (!next) {
            onChromeCaptureOpenChange?.(false);
        }
    };

    const handleChromeRecorded = async (file, autoPrompt) => {
        try {
            const created = await api('POST', `/api/workspaces/${workspace.id}/conversations`, {
                title: file.name.replace(/\.[^.]+$/, ''),
                creation_mode: 'tutorial',
            });
            const cid = created?.data?.id || created?.id;
            if (!cid) throw new Error('Conversation introuvable.');
            const fd = new FormData();
            fd.append('file', file);
            const uploaded = await upload(`/api/workspaces/${workspace.id}/conversations/${cid}/files`, fd);
            toast.success(__('Chrome capture uploaded — ready in Creator Chat.'));
            navigate(`/app/chat/${cid}`, {
                state: {
                    ...(autoPrompt ? { draft: autoPrompt } : {}),
                    ...(uploaded?.id ? { initialFiles: [uploaded] } : {}),
                },
            });
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const sessions = data?.data || [];

    const openNew = (url = '', lbl = '') => {
        setResumeSession(null);
        setPrefillUrl(url);
        setPrefillLabel(lbl);
        setDialogOpen(true);
    };

    useEffect(() => {
        if (connectOpen) {
            openNew('', '');
        }
    }, [connectOpen]);

    const handleDialogOpenChange = (next) => {
        setDialogOpen(next);
        if (!next) {
            onConnectOpenChange?.(false);
        }
    };

    const openLive = (session) => {
        setPrefillUrl(session.target_url);
        setPrefillLabel(session.label || '');
        setResumeSession(session);
        setDialogOpen(true);
    };

    return (
        <section className="mb-8 grid min-w-0 gap-3" data-testid="cloud-browser-sessions">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <Cloud className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="min-w-0 truncate text-lg font-semibold">{__('Cloud web sessions')}</h2>
                        {data?.quota?.discovery_mode && (
                            <Badge
                                variant={(data.quota.remaining ?? 0) === 0 ? 'warning' : 'outline'}
                                data-testid="cloud-sessions-trial-badge"
                            >
                                {__('Free trial: :remaining/:limit captures left', {
                                    remaining: data.quota.remaining ?? 0,
                                    limit: data.quota.monthly_limit ?? 5,
                                })}
                            </Badge>
                        )}
                    </div>
                    <p className="mt-0.5 text-sm text-[var(--ds-text-secondary)]">
                        {__('No password stored · Session encrypted for 30 days · 1-click revocation.')}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {!hideConnectButton && (
                        <Button type="button" size="sm" onClick={() => openNew('', '')} data-testid="connect-cloud-site">
                            <Globe className="size-4" aria-hidden />
                            {__('Connect a website')}
                        </Button>
                    )}
                </div>
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && sessions.length === 0 && (
                <Card className="min-w-0 p-4">
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {__('Connect a web application once in the isolated cloud browser to record tutorials without installing anything on your PC.')}
                    </p>
                </Card>
            )}

            {data && sessions.length > 0 && (
                <Card className="min-w-0">
                    <ul className="divide-y divide-[var(--ds-border)]" data-testid="cloud-sessions-list">
                        {sessions.map((item) => {
                            const meta = statusMeta(item.status);
                            return (
                                <li key={item.id} className="flex min-w-0 flex-wrap items-center justify-between gap-3 p-4">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                                            <Badge variant={meta.variant}>{meta.label}</Badge>
                                            <p className="min-w-0 truncate text-sm font-medium text-[var(--ds-text-primary)]">
                                                {item.label ? `${item.label} · ${item.domain}` : item.domain}
                                            </p>
                                        </div>
                                        <p className="mt-1 text-xs text-[var(--ds-text-secondary)]">
                                            {item.expires_at && item.status === 'active'
                                                ? __('Expires on :date', { date: formatSafeDate(item.expires_at, false) })
                                                : __('Created on :date', { date: formatSafeDate(item.created_at, true) })}
                                            {item.last_used_at && ` · ${__('Last used: :date', { date: formatSafeDate(item.last_used_at, true) })}`}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {item.status === 'connecting' && item.is_live && (
                                            <Button type="button" variant="outline" onClick={() => openLive(item)}>
                                                {__('Resume login')}
                                            </Button>
                                        )}
                                        {(item.status === 'needs_reauth' || item.status === 'expired') && (
                                            <Button type="button" variant="outline" onClick={() => openNew(item.target_url, item.label || '')}>
                                                {__('Reconnect')}
                                            </Button>
                                        )}
                                        {item.status !== 'revoked' && (
                                            <ConfirmDialog
                                                trigger={(
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        className="text-[var(--ds-danger)]"
                                                        data-testid={`revoke-cloud-session-${item.id}`}
                                                    >
                                                        <Trash2 className="size-4" aria-hidden />
                                                        {__('Revoke')}
                                                    </Button>
                                                )}
                                                title={__('Revoke cloud session for :domain?', { domain: item.domain })}
                                                description={__('All encrypted session cookies are immediately wiped and any active cloud browser tab is closed.')}
                                                confirm={__('Revoke')}
                                                onConfirm={async () => {
                                                    await api('DELETE', `${path}/${item.id}`);
                                                    toast.success(__('Cloud web session revoked.'));
                                                    await reload();
                                                }}
                                            />
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}

            <LiveLoginDialog
                open={dialogOpen}
                onOpenChange={handleDialogOpenChange}
                workspace={workspace}
                initialUrl={prefillUrl}
                initialLabel={prefillLabel}
                initialSession={resumeSession}
                onSaved={reload}
                onSwitchToChromeCapture={() => setChromeCaptureOpen(true)}
            />
            <ChromeTabCaptureDialog
                open={chromeCaptureOpen}
                onOpenChange={handleChromeCaptureOpenChange}
                onRecorded={handleChromeRecorded}
            />
        </section>
    );
}
