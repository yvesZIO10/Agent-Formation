import { useEffect, useState } from 'react';
import { AlertTriangle, Cpu, HardDrive, MonitorSmartphone, RefreshCw, Wifi, WifiOff } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card } from '../ui/misc';

const FILTERS = () => [
    ['all', __('All')],
    ['online', __('Online')],
    ['busy', __('Working')],
    ['offline', __('Offline')],
    ['outdated', __('Outdated')],
    ['error', __('Error')],
];

const badgeFor = (status) => {
    switch (status) {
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

/** Super-admin global workstation fleet supervision screen (`/admin/workstations`, Lot 9, PR 1). */
export function AdminWorkstations() {
    const [status, setStatus] = useState('all');
    const [search, setSearch] = useState('');
    const [revoking, setRevoking] = useState(null);
    const query = status === 'all' ? '' : `?status=${encodeURIComponent(status)}`;
    const { data, error, loading, reload } = useResource(() => api('GET', `/admin/api/workstations${query}`), status);

    const revokeWorkstation = async (ws) => {
        setRevoking(ws.id);
        try {
            await api('POST', `/admin/api/workstations/${ws.id}/revoke`);
            toast.success('Poste révoqué avec succès.');
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setRevoking(null);
        }
    };

    useEffect(() => {
        const timer = setInterval(() => reload(), 15000);
        return () => clearInterval(timer);
    }, [reload]);

    const summary = data?.summary;
    const term = search.trim().toLowerCase();
    const rows = (data?.data ?? []).filter((w) => {
        if (!term) return true;
        return `${w.name} ${w.workspace?.name ?? ''} ${w.owner?.name ?? ''} ${w.agent_version ?? ''}`.toLowerCase().includes(term);
    });

    return (
        <>
            <PageHeader
                title={__('Workstations fleet')}
                description={__('Real-time health, agent versions, queue depth and 7-day reliability across all companies.')}
            >
                <Button variant="outline" size="sm" onClick={reload}>
                    <RefreshCw className="size-3.5" aria-hidden />
                    {__('Refresh')}
                </Button>
            </PageHeader>

            {summary && (
                <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <Card className="min-w-0 p-3.5">
                        <p className="truncate text-xs text-label-2">{__('Online / Working')}</p>
                        <p className="mt-1 text-xl font-semibold text-label-1">{(summary.online || 0) + (summary.busy || 0)}</p>
                    </Card>
                    <Card className="min-w-0 p-3.5">
                        <p className="truncate text-xs text-label-2">{__('Offline')}</p>
                        <p className="mt-1 text-xl font-semibold text-label-1">{summary.offline || 0}</p>
                    </Card>
                    <Card className="min-w-0 p-3.5">
                        <p className="truncate text-xs text-label-2">{__('Errors / Outdated')}</p>
                        <p className="mt-1 text-xl font-semibold text-label-1">{(summary.error || 0) + (summary.outdated || 0)}</p>
                    </Card>
                    <Card className="min-w-0 p-3.5">
                        <p className="truncate text-xs text-label-2">{__('Waiting queue')}</p>
                        <p className="mt-1 text-xl font-semibold text-label-1">{summary.queued_requests || 0}</p>
                    </Card>
                    <Card className="min-w-0 p-3.5">
                        <p className="truncate text-xs text-label-2">{__('7-day reliability')}</p>
                        <p className="mt-1 text-xl font-semibold text-label-1">
                            {summary.success_rate_7d === null ? '—' : `${summary.success_rate_7d}%`}
                        </p>
                    </Card>
                </div>
            )}

            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex max-w-full gap-1.5 overflow-x-auto pb-1" role="tablist" aria-label={__('Filter by status')}>
                    {FILTERS().map(([val, label]) => (
                        <button
                            key={val}
                            type="button"
                            role="tab"
                            aria-selected={status === val}
                            onClick={() => setStatus(val)}
                            className={cn(
                                'h-8 shrink-0 rounded-full px-3 text-sm transition-colors',
                                status === val ? 'bg-fill-3 text-label-1' : 'text-label-2 hover:bg-fill-1',
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <Input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={__('Search company, workstation or owner…')}
                    aria-label={__('Search')}
                    className="h-8 w-full sm:w-64"
                />
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && rows.length === 0 && (
                <EmptyState icon={MonitorSmartphone} title={__('No workstation matches this filter')} />
            )}
            {data && rows.length > 0 && (
                <Card>
                    <ul className="divide-y divide-border" data-testid="admin-workstations">
                        {rows.map((w) => {
                            const meta = badgeFor(w.live_status);
                            const Icon = meta.icon;
                            return (
                                <li key={w.id} className="grid gap-1.5 p-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                                            <span className="truncate text-sm font-medium text-label-1">{w.name}</span>
                                            <span className={cn('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium', meta.className)}>
                                                <Icon className="size-3" aria-hidden />{meta.label}
                                            </span>
                                            {w.agent_version && <Badge variant="outline">v{w.agent_version}</Badge>}
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2 text-xs">
                                            {w.queued_requests > 0 && <Badge variant="outline">{__(':n queued', { n: w.queued_requests })}</Badge>}
                                            {w.runs_7d > 0 && <Badge variant="outline">{w.success_rate_7d}% ({w.runs_7d})</Badge>}
                                            {w.live_status !== 'revoked' && (
                                                <ConfirmDialog
                                                    trigger={<Button size="xs" variant="destructive" busy={revoking === w.id}>Révoquer</Button>}
                                                    title={`Révoquer le poste « ${w.name} » ?`}
                                                    description="Le poste sera immédiatement déconnecté et ne pourra plus exécuter d’actions."
                                                    confirmLabel="Révoquer"
                                                    destructive
                                                    onConfirm={() => revokeWorkstation(w)}
                                                />
                                            )}
                                        </div>
                                    </div>
                                    <p className="text-xs text-label-2">
                                        {w.workspace?.name}
                                        {w.owner && <> · {w.owner.name}</>}
                                        {w.os_version && <> · {w.os_version}</>}
                                        {typeof w.disk_free_mb === 'number' && (
                                            <> · <HardDrive className="mr-0.5 inline size-3" aria-hidden />
                                                {w.disk_free_mb >= 1024 ? `${(w.disk_free_mb / 1024).toFixed(1)} Go` : `${w.disk_free_mb} Mo`}
                                            </>
                                        )}
                                        <> · {__('Last activity: :date', { date: dateTimeOf(w.last_seen_at) })}</>
                                    </p>
                                    {w.last_error && (
                                        <p className="text-xs text-destructive">{__('Last error: :msg', { msg: w.last_error })}</p>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}
        </>
    );
}
