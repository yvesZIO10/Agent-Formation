import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Cloud, CornerDownLeft, Delete, Eye, EyeOff, Globe, Loader2, Monitor, RefreshCw, ShieldCheck, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading } from '../common';
import { api, dateOf, dateTimeOf, humanError, upload, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';
import { ChromeTabCaptureDialog } from './ChromeTabCaptureDialog';

const statusMeta = (status) => ({
    active: { label: __('Active'), variant: 'success' },
    connecting: { label: __('Connecting'), variant: 'warning' },
    needs_reauth: { label: __('Reconnect required'), variant: 'warning' },
    expired: { label: __('Expired'), variant: 'default' },
    revoked: { label: __('Revoked'), variant: 'outline' },
}[status] || { label: status, variant: 'default' });

const formatSafeDate = (value, withTime = false) => {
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

function LiveLoginDialog({ open, onOpenChange, workspace, initialUrl, initialLabel, initialSession, onSaved, onSwitchToChromeCapture = null }) {
    const [url, setUrl] = useState(initialUrl || '');
    const [label, setLabel] = useState(initialLabel || '');
    const [session, setSession] = useState(initialSession || null);
    const [typed, setTyped] = useState('');
    const [masked, setMasked] = useState(false);
    const [clickMarker, setClickMarker] = useState(null);
    const [frameTick, setFrameTick] = useState(0);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);
    const imgRef = useRef(null);
    const viewportRef = useRef(null);
    const keyBufferRef = useRef('');
    const keyTimerRef = useRef(null);

    useEffect(() => {
        if (open) {
            setUrl(initialUrl || '');
            setLabel(initialLabel || '');
            setSession(initialSession || null);
            setTyped('');
            setMasked(false);
            setClickMarker(null);
            setError(null);
        }
        return () => {
            if (keyTimerRef.current) {
                clearTimeout(keyTimerRef.current);
                keyTimerRef.current = null;
            }
            keyBufferRef.current = '';
        };
    }, [open, initialUrl, initialLabel, initialSession]);

    useEffect(() => {
        if (!open || !session?.id || !session?.is_live) {
            return undefined;
        }
        const timer = setInterval(() => setFrameTick((t) => t + 1), 500);
        return () => clearInterval(timer);
    }, [open, session]);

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
            setSession(res.data);
            setFrameTick((t) => t + 1);
            onSaved?.();
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const sendAction = async (payload) => {
        if (!session?.id) return;
        setError(null);
        // No busy lock: gestures queue up on the server, so the person can keep clicking.
        try {
            await api('POST', `/api/workspaces/${workspace.id}/cloud-sessions/${session.id}/action`, { ...payload, human: true });
            setFrameTick((t) => t + 1);
            setTimeout(() => setFrameTick((t) => t + 1), 250);
        } catch (err) {
            setError(humanError(err));
        }
    };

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
        const specialKeys = ['Enter', 'Backspace', 'Delete', 'Tab', 'Escape', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'];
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
            keyTimerRef.current = setTimeout(flushKeyBuffer, 90);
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
        const el = imgRef.current;
        if (!el || busy !== null) return;
        viewportRef.current?.focus();
        const rect = el.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const xPct = ((event.clientX - rect.left) / rect.width) * 100;
        const yPct = ((event.clientY - rect.top) / rect.height) * 100;
        setClickMarker({ xPct, yPct });
        setTimeout(() => setClickMarker(null), 500);
        const x = Math.round((xPct / 100) * 1280);
        const y = Math.round((yPct / 100) * 720);
        sendAction({ action: 'click', x, y });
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

    const frameUrl = session?.id
        ? `/api/workspaces/${workspace.id}/cloud-sessions/${session.id}/frame?t=${frameTick}`
        : null;

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent
                className={session ? 'max-w-4xl' : undefined}
                title={session ? __('Sign in inside the secure cloud browser') : __('Connect a website in the cloud')}
                description={__('No password stored · Session encrypted for 30 days · 1-click revocation.')}
            >
                {!session ? (
                    <form className="grid min-w-0 gap-4" onSubmit={start}>
                        <Alert className="min-w-0">
                            <ShieldCheck className="size-4 shrink-0 text-success" aria-hidden />
                            <div className="min-w-0 break-words text-xs text-label-2">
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
                        {error && <p className="text-xs text-destructive">{error}</p>}
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>{__('Cancel')}</Button>
                            <Button type="submit" busy={busy === 'start'}>{__('Open secure browser')}</Button>
                        </div>
                    </form>
                ) : (
                    <div className="grid min-w-0 gap-3">
                        <div
                            ref={viewportRef}
                            tabIndex={0}
                            onKeyDown={handleViewportKeyDown}
                            onPaste={handleViewportPaste}
                            aria-label={__('Interactive cloud browser preview')}
                            className="relative overflow-hidden rounded-lg border border-stroke bg-fill-1 outline-none focus:ring-2 focus:ring-primary/40"
                        >
                            <img
                                ref={imgRef}
                                src={frameUrl}
                                alt={session.domain}
                                onClick={handleViewportClick}
                                className="aspect-video w-full cursor-pointer object-contain"
                            />
                            {clickMarker && (
                                <span
                                    className="pointer-events-none absolute size-5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-primary bg-primary/25"
                                    style={{ left: `${clickMarker.xPct}%`, top: `${clickMarker.yPct}%` }}
                                    aria-hidden
                                />
                            )}
                            {busy !== null && (
                                <div className="pointer-events-none absolute right-2 top-2 inline-flex items-center gap-1.5 rounded-full bg-surface/90 px-2.5 py-1 text-xs font-medium text-label-1 shadow-sm">
                                    <Loader2 className="size-3.5 animate-spin" aria-hidden />
                                    {busy === 'capture' ? __('Encrypting session…') : __('Updating…')}
                                </div>
                            )}
                        </div>
                        <form className="flex flex-wrap items-center gap-2" onSubmit={handleType}>
                            <Input
                                type={masked ? 'password' : 'text'}
                                value={typed}
                                onChange={(e) => setTyped(e.target.value)}
                                placeholder={masked ? __('Type password (hidden)…') : __('Type text into the focused field…')}
                                className="min-w-[12rem] flex-1"
                                autoComplete="off"
                            />
                            <Tooltip label={masked ? __('Show text') : __('Hide text (password)')}>
                                <Button
                                    type="button"
                                    variant={masked ? 'secondary' : 'outline'}
                                    size="icon"
                                    onClick={() => setMasked((m) => !m)}
                                    aria-label={masked ? __('Show text') : __('Hide text (password)')}
                                >
                                    {masked ? <EyeOff className="size-4" aria-hidden /> : <Eye className="size-4" aria-hidden />}
                                </Button>
                            </Tooltip>
                            <Button type="submit" variant="outline" disabled={busy !== null || !typed}>
                                {__('Send text')}
                            </Button>
                            <Tooltip label={__('Next field (Tab)')}>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'press_key', key: 'Tab' })}
                                    aria-label={__('Next field (Tab)')}
                                >
                                    Tab
                                </Button>
                            </Tooltip>
                            <Tooltip label={__('Backspace')}>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'press_key', key: 'Backspace' })}
                                    aria-label={__('Backspace')}
                                >
                                    <Delete className="size-4" aria-hidden />
                                </Button>
                            </Tooltip>
                            <Tooltip label={__('Press Enter')}>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    disabled={busy !== null}
                                    onClick={() => sendAction({ action: 'press_key', key: 'Enter' })}
                                    aria-label={__('Press Enter')}
                                >
                                    <CornerDownLeft className="size-4" aria-hidden />
                                </Button>
                            </Tooltip>
                            <Tooltip label={__('Refresh')}>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    disabled={busy !== null}
                                    onClick={() => setFrameTick((t) => t + 1)}
                                    aria-label={__('Refresh')}
                                >
                                    <RefreshCw className="size-4" aria-hidden />
                                </Button>
                            </Tooltip>
                        </form>
                        {error && <p className="text-xs text-destructive">{error}</p>}
                        {onSwitchToChromeCapture && (
                            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-hairline bg-fill-1/50 px-3 py-2 text-xs text-label-2">
                                <span>{__('Blocked by Cloudflare or SSO? Record your already-signed-in Chrome tab directly instead.')}</span>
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
                        <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <span className="min-w-0 flex-1 text-xs text-label-3">{__('Click inside the preview and type directly on your keyboard, then save once signed in.')}</span>
                            <div className="ml-auto flex flex-wrap gap-2">
                                <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>{__('Close')}</Button>
                                <Button type="button" busy={busy === 'capture'} disabled={busy !== null} onClick={capture}>
                                    <ShieldCheck className="size-4" aria-hidden />
                                    {__('Save this connection')}
                                </Button>
                            </div>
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
                        <Cloud className="size-4 shrink-0 text-primary" aria-hidden />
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
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        {__('No password stored · Session encrypted for 30 days · 1-click revocation.')}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Button type="button" variant="outline" onClick={() => setChromeCaptureOpen(true)} data-testid="cloud-section-chrome-capture">
                        <Monitor className="size-4" aria-hidden />
                        {__('Record a Chrome tab')}
                    </Button>
                    {!hideConnectButton && (
                        <Button type="button" onClick={() => openNew('', '')} data-testid="connect-cloud-site">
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
                    <p className="text-sm text-muted-foreground">
                        {__('Connect a web application once in the isolated cloud browser to record tutorials without installing anything on your PC.')}
                    </p>
                </Card>
            )}

            {data && sessions.length > 0 && (
                <Card className="min-w-0">
                    <ul className="divide-y divide-border" data-testid="cloud-sessions-list">
                        {sessions.map((item) => {
                            const meta = statusMeta(item.status);
                            return (
                                <li key={item.id} className="flex min-w-0 flex-wrap items-center justify-between gap-3 p-4">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                                            <Badge variant={meta.variant}>{meta.label}</Badge>
                                            <p className="min-w-0 truncate text-sm font-medium text-label-1">
                                                {item.label ? `${item.label} · ${item.domain}` : item.domain}
                                            </p>
                                        </div>
                                        <p className="mt-1 text-xs text-muted-foreground">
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
                                                        className="text-destructive"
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
