import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { IconAlertTriangle as AlertTriangle, IconArrowUpRight as ArrowUpRight, IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconCloud as Cloud, IconCpu as Cpu, IconDownload as Download, IconExternalLink as ExternalLink, IconWorld as Globe, IconServer as HardDrive, IconKey as KeyRound, IconStack2 as Layers, IconLock as Lock, IconDeviceDesktop as Monitor, IconDevices as MonitorSmartphone, IconPlayerPause as PauseCircle, IconRefresh as RefreshCw, IconShield as Shield, IconSparkles as Sparkles, IconTrash as Trash2, IconWifi as Wifi, IconWifiOff as WifiOff, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ActionMenuButton, ConfirmDialog, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, boot, canManage, canSeeTeams, cn, dateTimeOf, humanError, upload, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { PausedRequestCard } from '../ui/paused-request-card';
import { ChromeAgentSetupDialog, ChromeExtensionUpdate } from './ChromeAgentSetupDialog';
import { ChromeTabCaptureDialog } from './ChromeTabCaptureDialog';
import { formatSafeDate, LiveLoginDialog, statusMeta } from './CloudBrowserSessionsSection';

const liveMeta = (liveStatus) => {
    switch (liveStatus) {
        case 'online':
            return { label: __('Online'), className: 'border-[color-mix(in_srgb,var(--ds-green)_32%,transparent)] bg-[var(--ds-green-bg)] text-[var(--ds-green)]', icon: Wifi };
        case 'busy':
            return { label: __('Working'), className: 'border-[color-mix(in_srgb,var(--ds-tint-blue-fg)_32%,transparent)] bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]', icon: Cpu };
        case 'outdated':
            return { label: __('Update required'), className: 'border-[color-mix(in_srgb,var(--ds-yellow)_32%,transparent)] bg-[var(--ds-yellow-bg)] text-[var(--ds-yellow)]', icon: AlertTriangle };
        case 'error':
            return { label: __('Error'), className: 'border-[color-mix(in_srgb,var(--ds-danger)_32%,transparent)] bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]', icon: AlertTriangle };
        case 'revoked':
            return { label: document.documentElement.lang?.startsWith('en') ? 'Revoked' : 'Révoqué', className: 'border-[var(--ds-border)] text-[var(--ds-text-muted)]', icon: WifiOff };
        default:
            return { label: __('Offline'), className: 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]', icon: WifiOff };
    }
};

const fmtDisk = (mb) => {
    if (typeof mb !== 'number') return null;
    return mb >= 1024 ? `${(mb / 1024).toFixed(1)} Go` : `${mb} Mo`;
};

const openAgent = (action, values) => {
    window.location.href = `agent-formation://${action}?${new URLSearchParams(values)}`;
};

function PairWorkstation({ workspace, reload, open, onOpenChange, isSuperAdmin = false }) {
    const [pairing, setPairing] = useState(null);
    const { store: agentStore, installer: agentInstaller } = boot.agent ?? {};
    const downloadUrl = agentStore || agentInstaller || null;
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const link = (code) => openAgent('appairer', { adresse: window.location.origin, code });
    const submission = useSubmit(async ({ name }) => {
        const known = (await api('GET', path)).data.map((item) => item.id);
        const created = await api('POST', `${path}/pairing-codes`, { name });
        setPairing({ ...created, known });
        link(created.code);
    });

    useEffect(() => {
        if (!pairing) return undefined;
        const timer = setInterval(async () => {
            const { data } = await api('GET', path).catch(() => ({ data: [] }));
            if (data.some((item) => !pairing.known.includes(item.id))) {
                change(false);
            }
        }, 3000);
        return () => clearInterval(timer);
    }, [pairing]);

    const change = (next) => {
        onOpenChange(next);
        if (!next) {
            setPairing(null);
            reload();
        }
    };

    return (
        <Dialog open={open} onOpenChange={change}>
            <DialogContent title={__('Pair my PC')} description={__('Your PC will make your tutorials, and only yours. The code works once, for 10 minutes.')}>
                {pairing
                    ? (
                        <div className="grid gap-3 text-center">
                            <p className="text-sm">{__('The agent opens on this computer and asks you to confirm. Answer Yes.')}</p>
                            <Button onClick={() => link(pairing.code)}>{__('Open the agent again')}</Button>
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Backup code, for the command line of the agent:')}</p>
                            <p className="font-mono text-xl font-semibold tracking-widest select-all" data-testid="pairing-code">{pairing.code}</p>
                            <p className="text-sm text-[var(--ds-text-secondary)]">{__('This code is shown only once.')}</p>
                        </div>
                    )
                    : (
                        <div className="grid gap-4">
                            <div className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border)]">
                                            1
                                        </span>
                                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Install the DemoBox Windows app')}</p>
                                    </div>
                                    {downloadUrl ? (
                                        <Button type="button" size="sm" variant="outline" asChild>
                                            <a href={downloadUrl} target="_blank" rel="noopener noreferrer">
                                                <Download className="size-3.5" aria-hidden />
                                                {agentStore ? __('Download from Microsoft Store') : __('Download for Windows')}
                                            </a>
                                        </Button>
                                    ) : isSuperAdmin ? (
                                        <Button type="button" size="sm" variant="outline" asChild>
                                            <Link to="/admin/settings">{__('Configure download link')}</Link>
                                        </Button>
                                    ) : boot.contact?.email ? (
                                        <Button type="button" size="sm" variant="outline" asChild>
                                            <a href={`mailto:${boot.contact.email}`}>{__('Contact support')}</a>
                                        </Button>
                                    ) : null}
                                </div>
                                <p className="pl-7 text-xs text-[var(--ds-text-secondary)]">
                                    {downloadUrl
                                        ? __('Install and open the lightweight Windows agent on this PC before pairing it below.')
                                        : isSuperAdmin
                                            ? __('Only you see this button: the Windows installer link is not set yet. Set it once in Administration > Settings and it appears for every customer.')
                                            : __('The Windows app will be available soon. Contact support to get it now.')}
                                </p>
                            </div>

                            <form className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5" onSubmit={submission.submit}>
                                <div className="flex items-center gap-2">
                                    <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border)]">
                                        2
                                    </span>
                                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Pair this PC with your workspace')}</p>
                                </div>
                                <div className="grid gap-3 pl-7">
                                    <FormError submission={submission} fields={['name']} />
                                    <Field label={__('Workstation name')} name="name" required maxLength={50} autoFocus error={submission.error} />
                                    <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Get a code')}</Button>
                                </div>
                            </form>
                        </div>
                    )}
            </DialogContent>
        </Dialog>
    );
}

const softwareLabels = () => ({ word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website'), application: __('Other software') });

function ForbiddenList({ path, item, reload }) {
    const submission = useSubmit(async ({ actions }) => {
        await api('PUT', `${path}/${item.software}`, { actions: actions.split('\n') });
        toast.success(__('Guardrails saved.'));
        await reload();
    });

    return (
        <form className="grid gap-2 py-3 first:pt-0 last:pb-0" onSubmit={submission.submit}>
            <div className="flex items-center gap-2">
                <p className="text-sm font-medium">{softwareLabels()[item.software]}</p>
                {!item.customized && <Badge variant="outline">{__('Default list')}</Badge>}
            </div>
            <FormError submission={submission} fields={['actions']} />
            <Textarea name="actions" aria-label={softwareLabels()[item.software]} rows={3} required defaultValue={item.actions.join('\n')} />
            <Button type="submit" size="sm" variant="outline" busy={submission.busy} className="justify-self-end">{__('Save')}</Button>
        </form>
    );
}

function SiteCredentialsDialog({ open, onOpenChange }) {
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
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Sign-in to your sites')}
                description={__('When a site asks the agent to sign in, it uses the sign-in stored on the workstation. You type it in a Windows window on this computer: the platform never sees it.')}
            >
                <form className="grid gap-4" onSubmit={store}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="site-cred-input">{__('Address of the site')}</Label>
                        <Input id="site-cred-input" name="site" required placeholder="erp.example.com" autoFocus />
                    </div>
                    {error && <p className="text-xs text-[var(--ds-danger)]">{error}</p>}
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Close')}</Button>
                        <Button type="submit">{__('Store the sign-in on this computer')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ForbiddenActionsDialog({ workspace, open, onOpenChange }) {
    const path = `/api/workspaces/${workspace.id}/forbidden-actions`;
    const { data, error, loading, reload } = useResource(() => (open ? api('GET', path) : null), `${workspace.id}:${open ? 'open' : 'closed'}`);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-w-2xl"
                title={__('Forbidden actions')}
                description={__('The agent never does them: each gesture is checked before it is made. One action per line.')}
            >
                {loading && !data && <Loading />}
                {error && <LoadError error={error} retry={reload} />}
                {data && (
                    <div className="divide-y divide-[var(--ds-border)]" data-testid="forbidden-actions">
                        {data.data.map((item) => <ForbiddenList key={item.software} path={path} item={item} reload={reload} />)}
                    </div>
                )}
            </DialogContent>
        </Dialog>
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
    if (paused.length === 0) return null;

    return (
        <section className="mb-6 grid min-w-0 gap-3" data-testid="paused-requests">
            <div className="flex min-w-0 items-center gap-2">
                <PauseCircle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                <h2 className="min-w-0 truncate text-base font-semibold">{__('Paused runs awaiting your action')}</h2>
                <Badge variant="warning" className="shrink-0">{paused.length}</Badge>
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
            sub: summary.runs_7d > 0
                ? `${summary.runs_7d} ${document.documentElement.lang?.startsWith('en')
                    ? (summary.runs_7d === 1 ? 'run' : 'runs')
                    : (summary.runs_7d === 1 ? 'exécution' : 'exécutions')}`
                : null,
        },
    ];
    return (
        <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4" data-testid="workstation-summary">
            {stats.map((s) => (
                <Card key={s.label} className="min-w-0 p-3.5">
                    <p className="truncate text-xs text-[var(--ds-text-secondary)]">{s.label}</p>
                    <p className="mt-1 text-xl font-semibold text-[var(--ds-text-primary)]">{s.value}</p>
                    {s.sub && <p className="mt-0.5 truncate text-xs text-[var(--ds-text-muted)]">{s.sub}</p>}
                </Card>
            ))}
        </div>
    );
}

export function Workstations() {
    const navigate = useNavigate();
    const { user, role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const manager = canManage(role);
    const isSuperAdmin = user?.role === 'admin';

    const wsPath = `/api/workspaces/${workspace.id}/workstations`;
    const cloudPath = `/api/workspaces/${workspace.id}/cloud-sessions`;
    const chromePath = `/api/workspaces/${workspace.id}/chrome-agent`;

    const wsRes = useResource(() => (allowed ? api('GET', wsPath) : null), `${workspace.id}:ws:${allowed ? '1' : '0'}`);
    const cloudRes = useResource(() => (allowed ? api('GET', cloudPath) : null), `${workspace.id}:cloud:${allowed ? '1' : '0'}`);
    const chromeRes = useResource(() => (allowed ? api('GET', chromePath) : null), `${workspace.id}:chrome:${allowed ? '1' : '0'}`);

    const [pairOpen, setPairOpen] = useState(false);
    const [chromeSetupOpen, setChromeSetupOpen] = useState(false);
    const [chromeCaptureOpen, setChromeCaptureOpen] = useState(false);
    const [cloudDialogOpen, setCloudDialogOpen] = useState(false);
    const [cloudPrefillUrl, setCloudPrefillUrl] = useState('');
    const [cloudPrefillLabel, setCloudPrefillLabel] = useState('');
    const [cloudResumeSession, setCloudResumeSession] = useState(null);
    const [showRevokedHistory, setShowRevokedHistory] = useState(false);
    const [credsOpen, setCredsOpen] = useState(false);
    const [forbiddenOpen, setForbiddenOpen] = useState(false);
    const [busyChromeCmd, setBusyChromeCmd] = useState(null);
    const [startingChat, setStartingChat] = useState(false);

    const { store: agentStore, installer: agentInstaller } = boot.agent ?? {};

    const reloadAll = () => {
        wsRes.reload();
        cloudRes.reload();
        chromeRes.reload();
    };

    useEffect(() => {
        if (!allowed) return undefined;
        const wsTimer = setInterval(() => wsRes.reload(), 15000);
        const chromeTimer = setInterval(() => chromeRes.reload(), 6000);
        return () => {
            clearInterval(wsTimer);
            clearInterval(chromeTimer);
        };
    }, [allowed, wsRes.reload, chromeRes.reload]);

    if (!allowed) {
        return <><PageHeader title={__('Workstations')} /><Forbidden /></>;
    }

    const workstations = wsRes.data?.data || [];
    const cloudSessions = cloudRes.data?.data || [];
    const cloudQuota = cloudRes.data?.quota || null;
    const chromeStatus = chromeRes.data?.data || null;

    const chromeConnected = Boolean(chromeStatus?.connected);
    const chromeTabs = Array.isArray(chromeStatus?.tabs) ? chromeStatus.tabs : [];
    const activeCloudSessions = cloudSessions.filter((s) => s.status !== 'revoked');
    const revokedCloudSessions = cloudSessions.filter((s) => s.status === 'revoked');
    const hasAnyConnection = chromeConnected || activeCloudSessions.length > 0 || workstations.length > 0;

    const openCloudNew = (url = '', lbl = '') => {
        setCloudResumeSession(null);
        setCloudPrefillUrl(url);
        setCloudPrefillLabel(lbl);
        setCloudDialogOpen(true);
    };

    const openCloudLive = (session) => {
        setCloudPrefillUrl(session.target_url);
        setCloudPrefillLabel(session.label || '');
        setCloudResumeSession(session);
        setCloudDialogOpen(true);
    };

    const startChatWithPrompt = async (promptText) => {
        if (startingChat) return;
        setStartingChat(true);
        try {
            const created = await api('POST', `/api/workspaces/${workspace.id}/conversations`, {
                title: promptText.slice(0, 60),
                creation_mode: 'tutorial',
            });
            const cid = created?.data?.id || created?.id;
            if (!cid) throw new Error('Conversation introuvable.');
            navigate(`/app/chat/${cid}`, { state: { draft: promptText } });
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setStartingChat(false);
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

    const sendChromeQuickCmd = async (action, payload = {}, key = action) => {
        setBusyChromeCmd(key);
        try {
            const res = await api('POST', `${chromePath}/commands`, { action, payload, wait: true });
            if (res?.data && res.data.ok === false) {
                toast.error(res.data.error || __('Unable to run Chrome command.'));
            } else if (action === 'close_group') {
                toast.success(__('DemoBox tab group closed.'));
            }
            await chromeRes.reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyChromeCmd(null);
        }
    };

    const addMenuItems = [
        {
            key: 'chrome-tab-capture',
            icon: Monitor,
            label: __('Record a Chrome tab'),
            description: __('Instant local capture, no setup required'),
            testId: 'workstations-chrome-capture',
            onSelect: () => setChromeCaptureOpen(true),
        },
        {
            key: 'chrome-agent',
            icon: Layers,
            label: __('Connect Chrome Agent'),
            description: __('Let DemoBox pilot grouped tabs in your Chrome'),
            testId: 'workstations-chrome-agent',
            onSelect: () => setChromeSetupOpen(true),
        },
        {
            key: 'cloud-site',
            icon: Globe,
            label: __('Connect a website'),
            description: __('Isolated cloud session, no install required'),
            testId: 'menu-connect-cloud-site',
            onSelect: () => openCloudNew('', ''),
        },
        {
            key: 'pair-pc',
            icon: MonitorSmartphone,
            label: __('Pair my PC'),
            description: __('Link a Windows PC with the desktop agent'),
            testId: 'workstations-pair-pc',
            onSelect: () => setPairOpen(true),
        },
        (agentStore || agentInstaller) && { type: 'separator' },
        (agentStore || agentInstaller) && { type: 'label', label: __('Windows agent') },
        agentStore && {
            key: 'install-store',
            icon: Download,
            label: __('Get it from the Microsoft Store'),
            href: agentStore,
            external: true,
            testId: 'install-agent-store',
        },
        agentInstaller && {
            key: 'install-fallback',
            icon: Download,
            label: __('Fallback installer'),
            href: agentInstaller,
            external: true,
            testId: 'install-agent-fallback',
        },
    ];

    const starterPrompts = [
        __('Record a guided tutorial from my web app'),
        __('Open my CRM in Chrome and prepare a step-by-step training'),
    ];

    return (
        <>
            <PageHeader
                title={__('Workstations')}
                description={__('Choose how DemoBox accesses your tools to record, navigate, and create trainings.')}
            >
                <div className="flex flex-wrap items-center gap-1.5">
                    <Button variant="ghost" size="icon" onClick={reloadAll} aria-label={__('Refresh')}>
                        <RefreshCw aria-hidden />
                    </Button>
                    <ActionMenuButton
                        label={__('Add')}
                        variant="outline"
                        testId="workstations-add-menu"
                        menuClassName="w-72"
                        items={addMenuItems}
                    />
                </div>
            </PageHeader>

            <PausedRequests workspace={workspace} />

            {/* 1. Status-first active connections (Claude `/plugins` "Vos plug-ins" pattern — hidden when empty) */}
            {hasAnyConnection && (
                <section className="mb-8 grid min-w-0 gap-3" data-testid="active-connections">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Your active connections')}</h2>
                        <span className="text-xs text-[var(--ds-text-muted)]">
                            {(chromeConnected ? 1 : 0) + activeCloudSessions.length + workstations.length}
                        </span>
                    </div>

                    {workstations.length > 0 && <SupervisionStrip summary={wsRes.data?.summary} />}

                    <Card className="min-w-0 divide-y divide-[var(--ds-border)]" data-testid="workstations">
                        {/* Active Chrome Agent row */}
                        {chromeConnected && (
                            <div className="grid gap-3 p-4" data-testid="chrome-agent-status-online">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex min-w-0 items-center gap-3">
                                        <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                            <Layers className="size-4" aria-hidden />
                                        </div>
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Your Chrome browser')}</p>
                                                <span className="inline-flex items-center gap-1.5 rounded-full border border-[color-mix(in_srgb,var(--ds-green)_30%,transparent)] bg-[var(--ds-green-bg)] px-2 py-0.5 text-[12px] font-medium text-[var(--ds-green)]">
                                                    <span className="size-1.5 rounded-full bg-[var(--ds-green)]" aria-hidden />
                                                    {chromeTabs.length > 0
                                                        ? `${__('Connected')} · ${chromeTabs.length} ${document.documentElement.lang?.startsWith('en')
                                                            ? (chromeTabs.length === 1 ? 'tab' : 'tabs')
                                                            : (chromeTabs.length === 1 ? 'onglet' : 'onglets')}`
                                                        : __('Connected')}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                                {__('Orange "DemoBox" tab group · Ready in Creator Chat')}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {chromeTabs.length > 0 && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                busy={busyChromeCmd === 'close_group'}
                                                onClick={() => sendChromeQuickCmd('close_group', {}, 'close_group')}
                                            >
                                                <X className="size-3.5" aria-hidden />
                                                {__('Close group')}
                                            </Button>
                                        )}
                                        <Button type="button" size="sm" variant="outline" onClick={() => setChromeSetupOpen(true)}>
                                            {__('Manage')}
                                        </Button>
                                    </div>
                                </div>
                                {chromeStatus.outdated && <ChromeExtensionUpdate className="sm:ml-12" />}
                                {chromeTabs.length > 0 && (
                                    <div className="flex flex-wrap gap-1.5 pl-12" data-testid="chrome-agent-tabs">
                                        {chromeTabs.map((tab) => (
                                            <button
                                                key={tab.tab_id}
                                                type="button"
                                                disabled={busyChromeCmd !== null}
                                                onClick={() => sendChromeQuickCmd('switch_tab', { tab_id: tab.tab_id }, `tab-${tab.tab_id}`)}
                                                className={cn(
                                                    'inline-flex max-w-full items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs transition-colors',
                                                    tab.active
                                                        ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/8 text-[var(--ds-text-primary)]'
                                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                <span className="max-w-[14rem] truncate">{tab.title || tab.host}</span>
                                                <ExternalLink className="size-3 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Active Cloud Web Sessions */}
                        {activeCloudSessions.map((item) => {
                            const meta = statusMeta(item.status);
                            return (
                                <div key={item.id} className="flex min-w-0 flex-wrap items-center justify-between gap-3 p-4" data-testid="cloud-sessions-list">
                                    <div className="flex min-w-0 flex-1 items-center gap-3">
                                        <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]">
                                            <Globe className="size-4" aria-hidden />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                <p className="min-w-0 truncate text-sm font-medium text-[var(--ds-text-primary)]">
                                                    {item.label ? `${item.label} · ${item.domain}` : item.domain}
                                                </p>
                                                <Badge variant={meta.variant}>{meta.label}</Badge>
                                            </div>
                                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                                                {__('Cloud browser')} ·{' '}
                                                {item.expires_at && item.status === 'active'
                                                    ? __('Expires on :date', { date: formatSafeDate(item.expires_at, false) })
                                                    : __('Created on :date', { date: formatSafeDate(item.created_at, true) })}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {item.status === 'connecting' && item.is_live && (
                                            <Button type="button" size="sm" variant="outline" onClick={() => openCloudLive(item)}>
                                                {__('Resume login')}
                                            </Button>
                                        )}
                                        {(item.status === 'needs_reauth' || item.status === 'expired') && (
                                            <Button type="button" size="sm" variant="outline" onClick={() => openCloudNew(item.target_url, item.label || '')}>
                                                {__('Reconnect')}
                                            </Button>
                                        )}
                                        <ConfirmDialog
                                            trigger={(
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="text-[var(--ds-danger)] hover:text-[var(--ds-danger)]"
                                                    data-testid={`revoke-cloud-session-${item.id}`}
                                                >
                                                    <Trash2 className="size-3.5" aria-hidden />
                                                    {__('Revoke')}
                                                </Button>
                                            )}
                                            title={__('Revoke cloud session for :domain?', { domain: item.domain })}
                                            description={__('All encrypted session cookies are immediately wiped and any active cloud browser tab is closed.')}
                                            confirm={__('Revoke')}
                                            onConfirm={async () => {
                                                await api('DELETE', `${cloudPath}/${item.id}`);
                                                toast.success(__('Cloud web session revoked.'));
                                                await cloudRes.reload();
                                            }}
                                        />
                                    </div>
                                </div>
                            );
                        })}

                        {/* Paired Windows Workstations */}
                        {workstations.map((item) => {
                            const meta = liveMeta(item.live_status ?? (item.status === 'active' ? 'offline' : 'revoked'));
                            const Icon = meta.icon;
                            const disk = fmtDisk(item.disk_free_mb);
                            return (
                                <div key={item.id} className="flex min-w-0 flex-wrap items-center justify-between gap-3 p-4">
                                    <div className="flex min-w-0 flex-1 items-center gap-3">
                                        <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]">
                                            <MonitorSmartphone className="size-4" aria-hidden />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{item.name}</p>
                                                <span className={cn('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[12px] font-medium', meta.className)}>
                                                    <Icon className="size-3" aria-hidden />
                                                    {meta.label}
                                                </span>
                                                {item.agent_version && <Badge variant="outline">v{item.agent_version}</Badge>}
                                                {item.outdated && (
                                                    <Badge variant="outline" className="border-[color-mix(in_srgb,var(--ds-yellow)_35%,transparent)] bg-[var(--ds-yellow-bg)] text-[var(--ds-yellow)]">
                                                        {__('Update agent')}
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                                                {manager && item.owner && <>{__('Belongs to :name', { name: item.owner.name })} · </>}
                                                {item.os_version && <>{item.os_version} · </>}
                                                {disk && <><HardDrive className="mr-0.5 inline size-3" aria-hidden />{disk} · </>}
                                                {__('Last activity: :date', { date: dateTimeOf(item.last_seen_at) })}
                                            </p>
                                            {item.last_error && (
                                                <p className="mt-1 text-xs text-[var(--ds-danger)]">{__('Last error: :msg', { msg: item.last_error })}</p>
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {item.runs_7d > 0 && (
                                            <Badge variant="outline" className="gap-1">
                                                <CheckCircle2 className="size-3 text-[var(--ds-green)]" aria-hidden />
                                                {item.success_rate_7d}% ({item.runs_7d})
                                            </Badge>
                                        )}
                                        {item.status === 'active'
                                            ? manager && (
                                                <ConfirmDialog
                                                    trigger={<Button variant="ghost" size="sm" className="text-[var(--ds-danger)]">{__('Revoke')}</Button>}
                                                    title={__('Revoke :name?', { name: item.name })}
                                                    description={__('The agent on this machine stops at once. Pairing it again takes a new code.')}
                                                    confirm={__('Revoke')}
                                                    onConfirm={async () => {
                                                        await api('DELETE', `${wsPath}/${item.id}`);
                                                        await wsRes.reload();
                                                    }}
                                                />
                                            )
                                            : manager && (
                                                <ConfirmDialog
                                                    trigger={<Button variant="ghost" size="sm" className="text-[var(--ds-danger)]" data-testid={`workstation-delete-${item.id}`}>{__('Delete')}</Button>}
                                                    title={__('Delete :name?', { name: item.name })}
                                                    description={__('This revoked workstation and its execution log will be permanently removed from the list.')}
                                                    confirm={__('Delete')}
                                                    onConfirm={async () => {
                                                        await api('DELETE', `${wsPath}/${item.id}`);
                                                        toast.success(__('Workstation deleted.'));
                                                        await wsRes.reload();
                                                    }}
                                                />
                                            )}
                                    </div>
                                </div>
                            );
                        })}
                    </Card>
                </section>
            )}

            {(wsRes.loading && !wsRes.data) && <Loading />}
            {wsRes.error && <LoadError error={wsRes.error} retry={wsRes.reload} />}

            {/* 2. Clear 3-option discovery layout (Claude `/downloads` hero + 2-column cards pattern) */}
            <section className="mb-8 grid min-w-0 gap-4" data-testid="connection-modes">
                <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">
                    {hasAnyConnection ? __('Add another connection') : __('Choose how to connect your tools')}
                </h2>

                {/* Primary Hero Card — Chrome Browser */}
                <Card className="min-w-0 p-5 sm:p-6" data-testid="chrome-agent-section">
                    <div className="flex min-w-0 flex-col gap-5">
                        <div className="flex min-w-0 flex-wrap items-start justify-between gap-4">
                            <div className="flex min-w-0 flex-1 items-start gap-3.5">
                                <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                    <Monitor className="size-5" aria-hidden />
                                </div>
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Chrome browser')}</h3>
                                        <span className="inline-flex items-center rounded-full bg-[var(--ds-brand)]/10 px-2 py-0.5 text-[12px] font-medium text-[var(--ds-brand)]">
                                            {__('Recommended')}
                                        </span>
                                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Web apps, CRM & SSO')}</span>
                                    </div>
                                    <p className="mt-1 max-w-2xl text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                        {__('DemoBox records and navigates directly inside your already-signed-in Chrome browser, with no sign-in needed and no blocks on protected sites.')}
                                    </p>
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    onClick={() => setChromeCaptureOpen(true)}
                                    data-testid="chrome-agent-record-tab"
                                >
                                    <Monitor className="size-4" aria-hidden />
                                    {__('Record a tab now')}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setChromeSetupOpen(true)}
                                    data-testid="chrome-agent-setup-btn"
                                >
                                    <Layers className="size-4" aria-hidden />
                                    {chromeConnected ? __('Manage Chrome tabs') : __('Connect Chrome Agent')}
                                </Button>
                            </div>
                        </div>

                        {/* Claude-style clickable starter prompt chips ("Essayez dans le chat") */}
                        <div className="flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-4">
                            <span className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                                <Sparkles className="size-3.5" aria-hidden />
                                {__('Try in chat')}
                            </span>
                            {starterPrompts.map((prompt) => (
                                <button
                                    key={prompt}
                                    type="button"
                                    disabled={startingChat}
                                    onClick={() => startChatWithPrompt(prompt)}
                                    className="inline-flex items-center gap-1 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3 py-1 text-xs text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-50"
                                >
                                    <span>{`«\u00a0${prompt}\u00a0»`}</span>
                                    <ArrowUpRight className="size-3 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                </button>
                            ))}
                        </div>
                    </div>
                </Card>

                {/* Two balanced secondary cards: Cloud Browser + Windows Desktop */}
                <div className="grid min-w-0 grid-cols-1 gap-4 md:grid-cols-2">
                    {/* Cloud Browser Card */}
                    <Card className="flex min-w-0 flex-col justify-between gap-4 p-5" data-testid="cloud-browser-sessions">
                        <div className="grid gap-2">
                            <div className="flex items-start justify-between gap-2">
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]">
                                        <Cloud className="size-5" aria-hidden />
                                    </div>
                                    <div>
                                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Cloud browser')}</h3>
                                        <p className="text-xs text-[var(--ds-text-muted)]">{__('No installation required')}</p>
                                    </div>
                                </div>
                                {cloudQuota?.discovery_mode && (
                                    <Badge
                                        variant={(cloudQuota.remaining ?? 0) === 0 ? 'warning' : 'outline'}
                                        data-testid="cloud-sessions-trial-badge"
                                    >
                                        {__('Free trial: :remaining/:limit captures left', {
                                            remaining: cloudQuota.remaining ?? 0,
                                            limit: cloudQuota.monthly_limit ?? 5,
                                        })}
                                    </Badge>
                                )}
                            </div>
                            <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                {__('Sign in inside a secure full-screen browser hosted by DemoBox. No password is ever stored and sessions stay encrypted for 30 days.')}
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => openCloudNew('', '')}
                                data-testid="connect-cloud-site"
                            >
                                <Globe className="size-4" aria-hidden />
                                {__('Connect a website')}
                            </Button>
                            {revokedCloudSessions.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setShowRevokedHistory((v) => !v)}
                                    className="inline-flex items-center gap-1 text-xs text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-text-primary)]"
                                >
                                    {showRevokedHistory ? <ChevronDown className="size-3.5" aria-hidden /> : <ChevronRight className="size-3.5" aria-hidden />}
                                    {__('History (:count)', { count: revokedCloudSessions.length })}
                                </button>
                            )}
                        </div>

                        {showRevokedHistory && revokedCloudSessions.length > 0 && (
                            <ul className="divide-y divide-[var(--ds-border)] rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35">
                                {revokedCloudSessions.slice(0, 5).map((item) => (
                                    <li key={item.id} className="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                                        <span className="truncate text-[var(--ds-text-secondary)]">
                                            {item.label ? `${item.label} · ${item.domain}` : item.domain}
                                        </span>
                                        <span className="shrink-0 text-[var(--ds-text-muted)]">{__('Revoked')}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    {/* Windows Desktop Agent Card */}
                    <Card className="flex min-w-0 flex-col justify-between gap-4 p-5">
                        <div className="grid gap-2">
                            <div className="flex items-center gap-3">
                                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]">
                                    <MonitorSmartphone className="size-5" aria-hidden />
                                </div>
                                <div>
                                    <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Windows PC')}</h3>
                                    <p className="text-xs text-[var(--ds-text-muted)]">{__('Word, Excel, ERP & desktop apps')}</p>
                                </div>
                            </div>
                            <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                {__('Install the lightweight DemoBox agent on your Windows computer to automate and record locally installed desktop software.')}
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2 pt-1">
                            {(agentStore || agentInstaller) && (
                                <Button type="button" variant="outline" size="sm" asChild>
                                    <a href={agentStore || agentInstaller} target="_blank" rel="noopener noreferrer">
                                        <Download className="size-4" aria-hidden />
                                        {__('Download for Windows')}
                                    </a>
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setPairOpen(true)}
                                data-testid="workstations-pair-card"
                            >
                                <MonitorSmartphone className="size-4" aria-hidden />
                                {__('Pair my PC')}
                            </Button>
                            {!agentStore && !agentInstaller && isSuperAdmin && (
                                <Button type="button" variant="ghost" size="sm" asChild>
                                    <Link to="/admin/settings">{__('Configure download link')}</Link>
                                </Button>
                            )}
                            {!agentStore && !agentInstaller && !isSuperAdmin && boot.contact?.email && (
                                <Button type="button" variant="ghost" size="sm" asChild>
                                    <a href={`mailto:${boot.contact.email}`}>{__('Contact support')}</a>
                                </Button>
                            )}
                        </div>
                    </Card>
                </div>
            </section>

            {/* 3. Progressive Disclosure — Security & Guardrails (Claude `Paramètres → Capacités` `Gérer` rows) */}
            <section className="grid min-w-0 gap-3" data-testid="workstations-security">
                <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Security & guardrails')}</h2>
                <Card className="min-w-0 divide-y divide-[var(--ds-border)]">
                    <div className="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div className="flex min-w-0 flex-1 items-start gap-3">
                            <Lock className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                            <div className="min-w-0">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Sign-in to your sites')}</p>
                                <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                    {__('Passwords for desktop apps stay stored locally on Windows. DemoBox never sees them.')}
                                </p>
                            </div>
                        </div>
                        <Button type="button" variant="outline" size="sm" onClick={() => setCredsOpen(true)}>
                            {__('Configure')}
                        </Button>
                    </div>

                    {manager && (
                        <div className="flex flex-wrap items-center justify-between gap-3 p-4">
                            <div className="flex min-w-0 flex-1 items-start gap-3">
                                <Shield className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Forbidden actions')}</p>
                                    <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                        {__('Choose the gestures the agent must never perform (delete, confirm payment, publish…).')}
                                    </p>
                                </div>
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setForbiddenOpen(true)}
                                data-testid="manage-forbidden-actions"
                            >
                                {__('Manage')}
                            </Button>
                        </div>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div className="flex min-w-0 flex-1 items-start gap-3">
                            <KeyRound className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                            <div className="min-w-0">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Personal extension keys')}</p>
                                <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                    {__('Review or revoke your Chrome extension keys anytime from your account settings.')}
                                </p>
                            </div>
                        </div>
                        <Button type="button" variant="outline" size="sm" asChild>
                            <Link to="/app/account?tab=security">{__('Manage')}</Link>
                        </Button>
                    </div>
                </Card>
            </section>

            {/* Modals */}
            <PairWorkstation workspace={workspace} reload={wsRes.reload} open={pairOpen} onOpenChange={setPairOpen} isSuperAdmin={isSuperAdmin} />
            <ChromeAgentSetupDialog
                open={chromeSetupOpen}
                onOpenChange={setChromeSetupOpen}
                workspace={workspace}
                status={chromeStatus}
                onRefresh={chromeRes.reload}
                onSwitchToRecordTab={() => setChromeCaptureOpen(true)}
                onTryInChat={startChatWithPrompt}
            />
            <ChromeTabCaptureDialog
                open={chromeCaptureOpen}
                onOpenChange={setChromeCaptureOpen}
                onRecorded={handleChromeRecorded}
            />
            <LiveLoginDialog
                open={cloudDialogOpen}
                onOpenChange={setCloudDialogOpen}
                workspace={workspace}
                initialUrl={cloudPrefillUrl}
                initialLabel={cloudPrefillLabel}
                initialSession={cloudResumeSession}
                onSaved={cloudRes.reload}
                onSwitchToChromeCapture={() => setChromeCaptureOpen(true)}
            />
            <SiteCredentialsDialog open={credsOpen} onOpenChange={setCredsOpen} />
            {manager && <ForbiddenActionsDialog workspace={workspace} open={forbiddenOpen} onOpenChange={setForbiddenOpen} />}
        </>
    );
}
