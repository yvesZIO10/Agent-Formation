import { useEffect, useState } from 'react';
import { AlertTriangle, CheckCircle2, Cpu, HardDrive, KeyRound, MonitorSmartphone, PauseCircle, Play, RefreshCw, Wifi, WifiOff } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader, useListTools } from '../common';
import { api, boot, canManage, canSeeTeams, cn, dateTimeOf, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, Textarea } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';

const liveMeta = (liveStatus) => {
    switch (liveStatus) {
        case 'online':
            return { label: __('Online'), className: 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300', icon: Wifi };
        case 'busy':
            return { label: __('Working'), className: 'border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-300', icon: Cpu };
        case 'outdated':
            return { label: __('Update required'), className: 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300', icon: AlertTriangle };
        case 'error':
            return { label: __('Error'), className: 'border-destructive/40 bg-destructive/10 text-destructive', icon: AlertTriangle };
        case 'revoked':
            return { label: __('Revoked'), className: 'border-border text-label-3', icon: WifiOff };
        default:
            return { label: __('Offline'), className: 'border-border bg-fill-1 text-label-2', icon: WifiOff };
    }
};

const fmtDisk = (mb) => {
    if (typeof mb !== 'number') return null;
    return mb >= 1024 ? `${(mb / 1024).toFixed(1)} Go` : `${mb} Mo`;
};

function InstallAgent() {
    const { store, installer } = boot.agent ?? {};
    if (!store && !installer) {
        return null;
    }
    return (
        <Card className="mb-4 flex flex-wrap items-center gap-3 p-4" data-testid="install-agent">
            <p className="min-w-0 flex-1 text-sm text-muted-foreground">{__('Install the agent on your PC, then pair it.')}</p>
            {store && <Button asChild size="sm"><a href={store} target="_blank" rel="noopener noreferrer">{__('Get it from the Microsoft Store')}</a></Button>}
            {installer && <a href={installer} target="_blank" rel="noopener noreferrer" className={badgeLink}>{__('Fallback installer')}</a>}
        </Card>
    );
}

const openAgent = (action, values) => {
    window.location.href = `agent-formation://${action}?${new URLSearchParams(values)}`;
};

function PairWorkstation({ workspace, reload }) {
    const [open, setOpen] = useState(false);
    const [pairing, setPairing] = useState(null);
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const link = (code) => openAgent('appairer', { adresse: window.location.origin, code });
    const submission = useSubmit(async ({ name }) => {
        const known = (await api('GET', path)).data.map((item) => item.id);
        const created = await api('POST', `${path}/pairing-codes`, { name });
        setPairing({ ...created, known });
        link(created.code);
    });

    useEffect(() => {
        if (!pairing) {
            return undefined;
        }
        const timer = setInterval(async () => {
            const { data } = await api('GET', path).catch(() => ({ data: [] }));
            if (data.some((item) => !pairing.known.includes(item.id))) {
                change(false);
            }
        }, 3000);
        return () => clearInterval(timer);
    }, [pairing]);

    const change = (next) => {
        setOpen(next);
        if (!next) {
            setPairing(null);
            reload();
        }
    };

    return (
        <Dialog open={open} onOpenChange={change}>
            <Button onClick={() => setOpen(true)}>{__('Pair my PC')}</Button>
            <DialogContent title={__('Pair my PC')} description={__('Your PC will make your tutorials, and only yours. The code works once, for 10 minutes.')}>
                {pairing
                    ? (
                        <div className="grid gap-3 text-center">
                            <p className="text-sm">{__('The agent opens on this computer and asks you to confirm. Answer Yes.')}</p>
                            <Button onClick={() => link(pairing.code)}>{__('Open the agent again')}</Button>
                            <p className="text-xs text-muted-foreground">{__('Backup code, for the command line of the agent:')}</p>
                            <p className="font-mono text-xl font-semibold tracking-widest select-all" data-testid="pairing-code">{pairing.code}</p>
                            <p className="text-sm text-muted-foreground">{__('This code is shown only once.')}</p>
                        </div>
                    )
                    : (
                        <form className="grid gap-4" onSubmit={submission.submit}>
                            <FormError submission={submission} fields={['name']} />
                            <Field label={__('Workstation name')} name="name" required maxLength={50} autoFocus error={submission.error} />
                            <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Get a code')}</Button>
                        </form>
                    )}
            </DialogContent>
        </Dialog>
    );
}

const softwareLabels = () => ({ word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website'), application: __('Other software') });

function ForbiddenList({ path, item, reload }) {
    const submission = useSubmit(async ({ actions }) => {
        await api('PUT', `${path}/${item.software}`, { actions: actions.split('\n') });
        await reload();
    });

    return (
        <form className="grid gap-2 p-4" onSubmit={submission.submit}>
            <div className="flex items-center gap-2">
                <p className="text-sm font-medium">{softwareLabels()[item.software]}</p>
                {!item.customized && <Badge variant="outline">{__('Default list')}</Badge>}
            </div>
            <FormError submission={submission} fields={['actions']} />
            <Textarea name="actions" aria-label={softwareLabels()[item.software]} rows={4} required defaultValue={item.actions.join('\n')} />
            <Button type="submit" size="sm" variant="outline" busy={submission.busy} className="justify-self-end">{__('Save')}</Button>
        </form>
    );
}

function SiteCredentials() {
    const [error, setError] = useState(null);
    const store = (event) => {
        event.preventDefault();
        const site = new FormData(event.currentTarget).get('site').trim();
        let host = '';
        try {
            host = new URL(site.includes('://') ? site : `https://${site}`).host;
        } catch {
            host = '';
        }
        setError(host ? null : __('Enter the address of the site.'));
        if (host) {
            openAgent('identifiant', { site: host });
        }
    };

    return (
        <section className="mt-8 grid gap-3">
            <div>
                <h2 className="text-lg font-semibold">{__('Sign-in to your sites')}</h2>
                <p className="text-sm text-muted-foreground">
                    {__('When a site asks the agent to sign in, it uses the sign-in stored on the workstation. You type it in a Windows window on this computer: the platform never sees it.')}
                </p>
            </div>
            <Card className="p-4">
                <form className="flex flex-wrap items-end gap-3" onSubmit={store}>
                    <div className="grid min-w-0 flex-1 gap-2">
                        <Label htmlFor="site">{__('Address of the site')}</Label>
                        <Input id="site" name="site" required placeholder="erp.example.com" />
                    </div>
                    <Button type="submit" variant="outline">{__('Store the sign-in on this computer')}</Button>
                </form>
                {error && <p className="mt-2 text-sm text-destructive">{error}</p>}
            </Card>
        </section>
    );
}

function ForbiddenActions({ workspace }) {
    const path = `/api/workspaces/${workspace.id}/forbidden-actions`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), workspace.id);

    return (
        <section className="mt-8 grid gap-3">
            <div>
                <h2 className="text-lg font-semibold">{__('Forbidden actions')}</h2>
                <p className="text-sm text-muted-foreground">
                    {__('The agent never does them: each gesture is checked before it is made. One action per line.')}
                </p>
            </div>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <Card className="divide-y divide-border" data-testid="forbidden-actions">
                    {data.data.map((item) => <ForbiddenList key={item.software} path={path} item={item} reload={reload} />)}
                </Card>
            )}
        </section>
    );
}

function PausedRequestCard({ item, workspace, onDone }) {
    const isCode = item.status === 'needs_code';
    const pause = item.pause || {};
    const options = Array.isArray(pause.options) ? pause.options : [];
    const [response, setResponse] = useState(options[0] || '');
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);

    const resume = async (event) => {
        event.preventDefault();
        const trimmed = response.trim();
        if (!trimmed) {
            setError(isCode ? __('Enter the verification code to resume.') : __('Choose or type a decision to resume.'));
            return;
        }
        setBusy('resume');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/training-requests/${item.id}/resume`, {
                action: 'resume',
                response: trimmed,
            });
            toast.success(__('Run resumed from the last validated step.'));
            await onDone();
        } catch (err) {
            setError(err?.message || __('Unable to resume this run.'));
        } finally {
            setBusy(null);
        }
    };

    const cancel = async () => {
        setBusy('cancel');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/training-requests/${item.id}/resume`, {
                action: 'cancel',
            });
            toast.success(__('Paused run cancelled.'));
            await onDone();
        } catch (err) {
            setError(err?.message || __('Unable to cancel this run.'));
        } finally {
            setBusy(null);
        }
    };

    const stepText = pause.step_index !== null && pause.step_index !== undefined
        ? (pause.step_label
            ? __('Stopped at step :n: :label', { n: pause.step_index, label: pause.step_label })
            : __('Stopped at step :n', { n: pause.step_index }))
        : null;

    return (
        <Card className="min-w-0 border-warning/40 p-4" data-testid={`paused-request-${item.id}`}>
            <div className="grid min-w-0 gap-3">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <Badge variant="warning" className="gap-1">
                        {isCode ? <KeyRound className="size-3" aria-hidden /> : <PauseCircle className="size-3" aria-hidden />}
                        {isCode ? __('Verification code required') : __('Decision required')}
                    </Badge>
                    <p className="min-w-0 flex-1 truncate text-sm font-semibold text-label-1">{item.title || item.prompt}</p>
                    {stepText && <Badge variant="outline">{stepText}</Badge>}
                </div>

                {pause.prompt && (
                    <Alert variant="warning" className="min-w-0">
                        <AlertTriangle className="size-4 shrink-0" aria-hidden />
                        <div className="min-w-0 break-words text-sm">{pause.prompt}</div>
                    </Alert>
                )}

                {!isCode && options.length > 0 && (
                    <div className="flex flex-wrap gap-1.5" role="group" aria-label={__('Suggested choices')}>
                        {options.map((opt) => (
                            <Button
                                key={opt}
                                type="button"
                                size="sm"
                                variant={response === opt ? 'default' : 'outline'}
                                onClick={() => setResponse(opt)}
                            >
                                {opt}
                            </Button>
                        ))}
                    </div>
                )}

                <form className="grid min-w-0 gap-3 sm:flex sm:flex-wrap sm:items-end" onSubmit={resume}>
                    <div className="grid min-w-0 flex-1 gap-1.5">
                        <Label htmlFor={`pause-input-${item.id}`}>
                            {isCode ? __('Verification code') : __('Your decision')}
                        </Label>
                        <Input
                            id={`pause-input-${item.id}`}
                            type="text"
                            inputMode={isCode ? 'numeric' : 'text'}
                            autoComplete={isCode ? 'one-time-code' : 'off'}
                            value={response}
                            onChange={(e) => setResponse(e.target.value)}
                            placeholder={isCode ? '123456' : __('Type your instruction to resume…')}
                        />
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="submit" size="sm" busy={busy === 'resume'} disabled={busy !== null}>
                            <Play className="size-3.5" aria-hidden />
                            {isCode ? __('Send code and resume') : __('Confirm decision and resume')}
                        </Button>
                        <ConfirmDialog
                            trigger={(
                                <Button type="button" size="sm" variant="outline" className="text-destructive" disabled={busy !== null}>
                                    {__('Cancel run')}
                                </Button>
                            )}
                            title={__('Cancel this paused run?')}
                            description={__('The workstation will stop waiting and mark this execution as cancelled.')}
                            confirm={__('Cancel run')}
                            onConfirm={cancel}
                        />
                    </div>
                </form>

                {error && <p className="text-xs text-destructive">{error}</p>}
            </div>
        </Card>
    );
}

function PausedRequests({ workspace }) {
    const path = `/api/workspaces/${workspace.id}/training-requests`;
    const { data, reload } = useResource(() => api('GET', path), `paused-${workspace.id}`);

    useEffect(() => {
        const timer = setInterval(() => reload(), 5000);
        return () => clearInterval(timer);
    }, [reload]);

    const paused = (data?.data || []).filter((r) => r.status === 'needs_code' || r.status === 'needs_decision');
    if (paused.length === 0) {
        return null;
    }

    return (
        <section className="mb-6 grid min-w-0 gap-3" data-testid="paused-requests">
            <div className="flex flex-wrap items-center gap-2">
                <PauseCircle className="size-4 text-warning" aria-hidden />
                <h2 className="text-base font-semibold">{__('Paused runs awaiting your action')}</h2>
                <Badge variant="warning">{paused.length}</Badge>
            </div>
            <div className="grid min-w-0 gap-3">
                {paused.map((item) => (
                    <PausedRequestCard key={item.id} item={item} workspace={workspace} onDone={reload} />
                ))}
            </div>
        </section>
    );
}

function SupervisionStrip({ summary }) {
    if (!summary || summary.total === 0) return null;
    const stats = [
        { label: __('Online'), value: (summary.online || 0) + (summary.busy || 0), sub: summary.busy > 0 ? __(':n working', { n: summary.busy }) : null },
        { label: __('Offline'), value: summary.offline || 0, sub: summary.outdated > 0 ? __(':n outdated', { n: summary.outdated }) : null },
        { label: __('Waiting queue'), value: summary.queued_requests || 0, sub: null },
        {
            label: __('7-day reliability'),
            value: summary.success_rate_7d === null ? '—' : `${summary.success_rate_7d}%`,
            sub: summary.runs_7d > 0 ? __(':n run(s)', { n: summary.runs_7d }) : null,
        },
    ];
    return (
        <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4" data-testid="workstation-summary">
            {stats.map((s) => (
                <Card key={s.label} className="min-w-0 p-3.5">
                    <p className="truncate text-xs text-label-2">{s.label}</p>
                    <p className="mt-1 text-xl font-semibold text-label-1">{s.value}</p>
                    {s.sub && <p className="mt-0.5 truncate text-xs text-label-3">{s.sub}</p>}
                </Card>
            ))}
        </div>
    );
}

export function Workstations() {
    const { role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const manager = canManage(role);
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', path) : null), workspace.id);

    // Live refresh every 15 seconds while viewing the supervision page.
    const list = useListTools({ text: (w) => `${w.name} ${w.user?.name ?? ''} ${w.owner?.name ?? ''}`, placeholder: 'Rechercher un poste', testId: 'workstations-tools' });
    useEffect(() => {
        if (!allowed) return undefined;
        const timer = setInterval(() => reload(), 15000);
        return () => clearInterval(timer);
    }, [allowed, reload]);

    if (!allowed) {
        return <><PageHeader title={__('Workstations')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Workstations')}>
                <div className="flex flex-wrap items-center gap-1.5">
                    <Button variant="ghost" size="icon" onClick={reload} aria-label={__('Refresh')}>
                        <RefreshCw aria-hidden />
                    </Button>
                    <PairWorkstation workspace={workspace} reload={reload} />
                </div>
            </PageHeader>
            <InstallAgent />
            <PausedRequests workspace={workspace} />
            <SupervisionStrip summary={data?.summary} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.data.length === 0 && (
                <EmptyState icon={MonitorSmartphone} title={__('No workstation yet')}>
                    {boot.agent?.store || boot.agent?.installer ? __('Once the agent is installed, pair your PC.') : __('Install the app on your PC, then pair it.')}
                </EmptyState>
            )}
            <div className="pb-3 empty:hidden">{list.tools(data?.data.length ?? 0)}</div>
            {data && data.data.length > 0 && list.apply(data.data).length === 0 && <div className="rounded-xl border border-dashed border-stroke bg-surface px-6 py-14 text-center text-sm text-label-3">Aucun résultat pour cette recherche.</div>}
            {data && list.apply(data.data).length > 0 && (
                <Card>
                    <ul className="divide-y divide-border" data-testid="workstations">
                        {list.apply(data.data).map((item) => {
                            const meta = liveMeta(item.live_status ?? (item.status === 'active' ? 'offline' : 'revoked'));
                            const Icon = meta.icon;
                            const disk = fmtDisk(item.disk_free_mb);
                            return (
                                <li key={item.id} className="grid gap-2 p-4">
                                    <div className="flex flex-wrap items-center gap-3">
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="truncate text-sm font-medium">{item.name}</p>
                                                <span className={cn('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium', meta.className)}>
                                                    <Icon className="size-3" aria-hidden />{meta.label}
                                                </span>
                                                {item.agent_version && (
                                                    <Badge variant="outline">v{item.agent_version}</Badge>
                                                )}
                                                {item.outdated && (
                                                    <Badge variant="outline" className="border-amber-500/40 text-amber-700 dark:text-amber-300">
                                                        {__('Update agent')}
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                {manager && item.owner && <>{__('Belongs to :name', { name: item.owner.name })} · </>}
                                                {item.os_version && <>{item.os_version} · </>}
                                                {disk && <><HardDrive className="mr-0.5 inline size-3" aria-hidden />{disk} · </>}
                                                {__('Last activity: :date', { date: dateTimeOf(item.last_seen_at) })}
                                            </p>
                                            {item.status === 'active' && !item.owner && (
                                                <p className="mt-1 text-xs text-destructive">{__('Pair this PC again: it belongs to nobody, so it takes no request.')}</p>
                                            )}
                                            {item.last_error && (
                                                <p className="mt-1 text-xs text-destructive">{__('Last error: :msg', { msg: item.last_error })}</p>
                                            )}
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {item.queued_requests > 0 && (
                                                <Badge variant="outline">{__(':n queued', { n: item.queued_requests })}</Badge>
                                            )}
                                            {item.runs_7d > 0 && (
                                                <Badge variant="outline" className="gap-1">
                                                    <CheckCircle2 className="size-3 text-emerald-600" aria-hidden />
                                                    {item.success_rate_7d}% ({item.runs_7d})
                                                </Badge>
                                            )}
                                            {item.status === 'active'
                                                ? (
                                                    <>
                                                        <Badge variant="success">{__('Active')}</Badge>
                                                        {manager && <ConfirmDialog
                                                            trigger={<Button variant="outline" size="sm" className="text-destructive">{__('Revoke')}</Button>}
                                                            title={__('Revoke :name?', { name: item.name })}
                                                            description={__('The agent on this machine stops at once. Pairing it again takes a new code.')}
                                                            confirm={__('Revoke')}
                                                            onConfirm={async () => {
                                                                await api('DELETE', `${path}/${item.id}`);
                                                                await reload();
                                                            }}
                                                        />}
                                                    </>
                                                )
                                                : (
                                                    <>
                                                        <Badge variant="outline">{__('Revoked')}</Badge>
                                                        {manager && (
                                                            <ConfirmDialog
                                                                trigger={<Button variant="outline" size="sm" className="text-destructive" data-testid={`workstation-delete-${item.id}`}>{__('Delete')}</Button>}
                                                                title={__('Delete :name?', { name: item.name })}
                                                                description={__('This revoked workstation and its execution log will be permanently removed from the list.')}
                                                                confirm={__('Delete')}
                                                                onConfirm={async () => {
                                                                    await api('DELETE', `${path}/${item.id}`);
                                                                    toast.success(__('Workstation deleted.'));
                                                                    await reload();
                                                                }}
                                                            />
                                                        )}
                                                    </>
                                                )}
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}
            <SiteCredentials />
            {manager && <ForbiddenActions workspace={workspace} />}
        </>
    );
}
