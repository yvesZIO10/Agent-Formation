import { useEffect, useRef, useState } from 'react';
import { Cloud, CornerDownLeft, Globe, RefreshCw, ShieldCheck, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading } from '../common';
import { api, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';

const statusMeta = (status) => ({
    active: { label: __('Active'), variant: 'success' },
    connecting: { label: __('Connecting'), variant: 'warning' },
    needs_reauth: { label: __('Reconnect required'), variant: 'warning' },
    expired: { label: __('Expired'), variant: 'default' },
    revoked: { label: __('Revoked'), variant: 'outline' },
}[status] || { label: status, variant: 'default' });

function LiveLoginDialog({ open, onOpenChange, workspace, initialUrl, initialSession, onSaved }) {
    const [url, setUrl] = useState(initialUrl || '');
    const [label, setLabel] = useState('');
    const [session, setSession] = useState(initialSession || null);
    const [typed, setTyped] = useState('');
    const [frameTick, setFrameTick] = useState(0);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);
    const imgRef = useRef(null);

    useEffect(() => {
        if (open) {
            setUrl(initialUrl || '');
            setLabel('');
            setSession(initialSession || null);
            setTyped('');
            setError(null);
        }
    }, [open, initialUrl, initialSession]);

    useEffect(() => {
        if (!open || !session?.id || !session?.is_live) {
            return undefined;
        }
        const timer = setInterval(() => setFrameTick((t) => t + 1), 1500);
        return () => clearInterval(timer);
    }, [open, session]);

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
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const sendAction = async (payload) => {
        if (!session?.id) return;
        setBusy('action');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/cloud-sessions/${session.id}/action`, payload);
            setFrameTick((t) => t + 1);
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const handleViewportClick = (event) => {
        const el = imgRef.current;
        if (!el) return;
        const rect = el.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const x = Math.round(((event.clientX - rect.left) / rect.width) * 1280);
        const y = Math.round(((event.clientY - rect.top) / rect.height) * 720);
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
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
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
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Cancel')}</Button>
                            <Button type="submit" busy={busy === 'start'}>{__('Open secure browser')}</Button>
                        </div>
                    </form>
                ) : (
                    <div className="grid min-w-0 gap-3">
                        <div className="relative overflow-hidden rounded-lg border border-stroke bg-fill-1">
                            <img
                                ref={imgRef}
                                src={frameUrl}
                                alt={session.domain}
                                onClick={handleViewportClick}
                                className="aspect-video w-full cursor-pointer object-contain"
                            />
                        </div>
                        <form className="flex flex-wrap items-center gap-2" onSubmit={handleType}>
                            <Input
                                value={typed}
                                onChange={(e) => setTyped(e.target.value)}
                                placeholder={__('Type text into the focused field…')}
                                className="min-w-0 flex-1"
                                autoComplete="off"
                            />
                            <Button type="submit" variant="outline" disabled={busy !== null || !typed}>
                                {__('Send text')}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy !== null}
                                onClick={() => sendAction({ action: 'press_key', key: 'Enter' })}
                                aria-label={__('Press Enter')}
                            >
                                <CornerDownLeft className="size-4" aria-hidden />
                            </Button>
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
                        </form>
                        {error && <p className="text-xs text-destructive">{error}</p>}
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <span className="text-xs text-label-3">{__('Click inside the preview to focus fields, then save once signed in.')}</span>
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Close')}</Button>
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
export function CloudBrowserSessionsSection({ workspace }) {
    const path = `/api/workspaces/${workspace.id}/cloud-sessions`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), `cloud-sessions-${workspace.id}`);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [prefillUrl, setPrefillUrl] = useState('');
    const [resumeSession, setResumeSession] = useState(null);

    const sessions = data?.data || [];

    const openNew = (url = '') => {
        setResumeSession(null);
        setPrefillUrl(url);
        setDialogOpen(true);
    };

    const openLive = (session) => {
        setPrefillUrl(session.target_url);
        setResumeSession(session);
        setDialogOpen(true);
    };

    return (
        <section className="mb-8 grid min-w-0 gap-3" data-testid="cloud-browser-sessions">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <div className="flex min-w-0 items-center gap-2">
                        <Cloud className="size-4 shrink-0 text-primary" aria-hidden />
                        <h2 className="min-w-0 truncate text-lg font-semibold">{__('Cloud web sessions')}</h2>
                    </div>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        {__('No password stored · Session encrypted for 30 days · 1-click revocation.')}
                    </p>
                </div>
                <Button type="button" onClick={() => openNew('')} data-testid="connect-cloud-site">
                    <Globe className="size-4" aria-hidden />
                    {__('Connect a website')}
                </Button>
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
                                                ? __('Expires on :date', { date: dateOf(item.expires_at) })
                                                : __('Created on :date', { date: dateTimeOf(item.created_at) })}
                                            {item.last_used_at && ` · ${__('Last used: :date', { date: dateTimeOf(item.last_used_at) })}`}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {item.status === 'connecting' && item.is_live && (
                                            <Button type="button" variant="outline" onClick={() => openLive(item)}>
                                                {__('Resume login')}
                                            </Button>
                                        )}
                                        {(item.status === 'needs_reauth' || item.status === 'expired') && (
                                            <Button type="button" variant="outline" onClick={() => openNew(item.target_url)}>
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
                onOpenChange={setDialogOpen}
                workspace={workspace}
                initialUrl={prefillUrl}
                initialSession={resumeSession}
                onSaved={reload}
            />
        </section>
    );
}
