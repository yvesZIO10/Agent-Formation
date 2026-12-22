import { useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { IconBuilding as Building2, IconCheck as Check, IconCopy as Copy, IconCreditCard as CreditCard, IconEye as Eye, IconGauge as Gauge, IconServer as HardDrive, IconPlus as Plus, IconFileDescription as ScrollText, IconSearch as Search, IconUsers as Users } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { Field, FormError, PageHeader } from '../common';
import { announceCreditsUpdated, cn, dateOf, dateTimeOf, roleLabels, useResource, useSubmit } from '../lib';
import { ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card, Disclosure, Progress, Skeleton, badgeLink } from '../ui/misc';
import { adminApi, billingCycleLabels, price, statusVariant, subscriptionStatusLabels } from './lib';

const formatCredits = (value) => Number(value || 0).toLocaleString(document.documentElement.lang || 'fr-FR', {
    maximumFractionDigits: 2,
});

const formatPct = (value) => {
    const n = Math.max(0, Math.min(100, Number(value || 0)));
    return n > 0 && n < 1 ? '< 1' : String(Math.round(n));
};

const shortDate = (timestamp) => (timestamp
    ? new Date(timestamp * 1000).toLocaleDateString(document.documentElement.lang || 'fr-FR', {
        day: 'numeric',
        month: 'short',
    })
    : '');

const formatBytes = (bytes) => {
    const n = Number(bytes || 0);
    if (n <= 0) return '0 Mo';
    const gb = n / 1073741824;
    if (gb >= 1) {
        return `${gb.toLocaleString(document.documentElement.lang || 'fr-FR', { maximumFractionDigits: 1 })} Go`;
    }
    const mb = n / 1048576;
    return `${mb.toLocaleString(document.documentElement.lang || 'fr-FR', { maximumFractionDigits: 1 })} Mo`;
};

const kindLabels = () => ({
    text: __('Answers of the AI'),
    voice: __('Voices'),
    files: __('Files read'),
    media: __('Images, videos and music'),
    film: __('Films'),
    composio: __('Connected apps'),
    email: __('E-mails'),
    storage: __('Storage'),
    browser: __('Cloud web capture'),
    purchase: 'Achat recharge',
    admin_adjustment: 'Geste admin',
    refund: 'Restitution',
    conversion: 'Conversion minutes',
});

const QUICK_AMOUNTS = [100, 500, 1000, 5000];

const Panel = ({ title, description, action, children, className }) => (
    <Card className={cn('min-w-0 p-5 sm:p-6', className)}>
        {(title || action) && (
            <div className="mb-4 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    {title && <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">{title}</h2>}
                    {description && <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{description}</p>}
                </div>
                {action}
            </div>
        )}
        {children}
    </Card>
);

const KpiTile = ({ icon: Icon, label, value, sub, badge = null, tone = 'default' }) => (
    <Card className="grid content-between gap-2.5 p-4">
        <div className="flex items-center justify-between gap-2">
            <span className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                <Icon className="size-3.5 shrink-0" aria-hidden />
                <span className="truncate">{label}</span>
            </span>
            {badge}
        </div>
        <div>
            <p className={cn(
                'font-serif text-2xl font-semibold leading-tight tabular-nums',
                tone === 'destructive' ? 'text-[var(--ds-danger)]' : tone === 'warning' ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-text-primary)]',
            )}>
                {value}
            </p>
            {sub && <p className="mt-1 truncate text-xs text-[var(--ds-text-muted)]">{sub}</p>}
        </div>
    </Card>
);

function CopyableId({ id }) {
    const [copied, setCopied] = useState(false);
    const copy = () => {
        navigator.clipboard?.writeText(id).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        });
    };
    return (
        <button
            type="button"
            onClick={copy}
            aria-label="Copier l’identifiant"
            className="inline-flex items-center gap-1 rounded bg-[var(--ds-fill-ghost-hover)] px-1.5 py-0.5 font-mono text-[12px] text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
        >
            <span>{id}</span>
            {copied ? <Check className="size-3 text-[var(--ds-green)]" aria-hidden /> : <Copy className="size-3" aria-hidden />}
        </button>
    );
}

function CycleMeter({ balance, cycle }) {
    const pct = Math.max(0, Math.min(100, Number(balance?.plan_pct || 0)));
    const pacePct = cycle?.pace_pct !== null && cycle?.pace_pct !== undefined
        ? Math.max(1, Math.min(99, Number(cycle.pace_pct)))
        : null;
    const fillTone = pct >= 100 ? 'bg-[var(--ds-danger)]' : pct >= 80 ? 'bg-[var(--ds-yellow)]' : 'bg-[var(--ds-brand)]';
    const resetDate = shortDate(cycle?.renews_at);

    return (
        <div className="grid gap-2.5 sm:grid-cols-[minmax(175px,210px)_minmax(0,1fr)_minmax(96px,auto)] sm:items-center sm:gap-5">
            <div className="min-w-0">
                <p className="text-sm font-medium text-[var(--ds-text-primary)]">Forfait mensuel (30 j)</p>
                <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                    {resetDate ? `Réinitialisation le ${resetDate}` : 'Aucun abonnement actif'}
                </p>
            </div>
            <div className="min-w-0 pt-0.5">
                <div
                    role="meter"
                    aria-label="Forfait mensuel (30 j)"
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.round(pct)}
                    className="relative h-2 w-full rounded-full bg-[var(--ds-fill-nav-active)]"
                >
                    <div
                        className={cn('h-full rounded-full transition-all duration-300', fillTone)}
                        style={{ width: `${pct > 0 ? Math.max(pct, 1.5) : 0}%` }}
                    />
                    {pacePct !== null && (
                        <span
                            aria-hidden
                            className="pointer-events-none absolute top-1/2 h-3.5 w-[2px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-[var(--ds-text-primary)] ring-2 ring-[var(--ds-surface-1)]"
                            style={{ left: `${pacePct}%` }}
                        />
                    )}
                </div>
                {pacePct !== null && (
                    <div className="relative mt-1.5 h-4">
                        <span
                            className={cn(
                                'absolute top-0 text-[12px] leading-4 tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]',
                                pacePct >= 20 && pacePct <= 80 ? '-translate-x-1/2' : pacePct < 20 ? 'left-0' : 'right-0',
                            )}
                            style={pacePct >= 20 && pacePct <= 80 ? { left: `${pacePct}%` } : undefined}
                        >
                            Maintenant : jour {cycle.days_elapsed} sur {cycle.days_total}
                        </span>
                    </div>
                )}
            </div>
            <div className="flex items-baseline justify-between gap-2 sm:block sm:text-right">
                <span className="text-sm font-semibold tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">{formatPct(pct)} %</span>
                <span className="block text-[12px] tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]">
                    {formatCredits(balance?.plan_used)} / {formatCredits(balance?.plan)}
                </span>
            </div>
        </div>
    );
}

function AdjustCreditsForm({ company, onDone, compact = false }) {
    const key = `demobox:pending-credit:${company.id}`;
    const [pending, setPending] = useState(() => {
        try { return JSON.parse(sessionStorage.getItem(key)); } catch { return null; }
    });
    const [amount, setAmount] = useState(String(pending?.amount ?? 500));
    const [operation, setOperation] = useState(() => pending?.operation_id ?? crypto.randomUUID());
    const [reason, setReason] = useState(pending?.reason ?? '');
    const submission = useSubmit(async () => {
        const payload = {
            amount: Number(amount),
            reason: reason.trim(),
            operation_id: operation,
        };
        sessionStorage.setItem(key, JSON.stringify(payload));
        setPending(payload);
        await adminApi('POST', `/workspaces/${company.id}/credits`, payload);
        sessionStorage.removeItem(key);
        setPending(null);
        announceCreditsUpdated(company.id);
        toast.success('Crédits ajoutés au solde de l’entreprise.');
        setReason('');
        setOperation(crypto.randomUUID());
        await onDone();
    });

    return (
        <div className="grid gap-3" data-testid="admin-adjust-credits">
            {pending && !submission.busy && <p role="status">Vérifiez le journal avant de modifier la demande. Réessayez à l’identique pour éviter un double crédit. Référence {pending.operation_id}</p>}
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="text-sm font-semibold text-[var(--ds-text-primary)]">Ajustement manuel de crédits</p>
                    {!compact && (
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            Accorder un geste commercial ou un avoir en crédits (ajouté aux recharges sans expiration, tracé dans le journal d’audit).
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    {QUICK_AMOUNTS.map((preset) => (
                        <button
                            key={preset}
                            type="button"
                            onClick={() => setAmount(String(preset))}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-0.5 rounded-md border px-2 text-xs font-medium tabular-nums transition-colors',
                                String(amount) === String(preset)
                                    ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Plus className="size-3" aria-hidden />
                            {preset.toLocaleString('fr-FR')}
                        </button>
                    ))}
                </div>
            </div>
            <form className="grid gap-3 sm:grid-cols-[150px_1fr_auto] sm:items-end" onSubmit={submission.submit}>
                <Field
                    type="number"
                    name="amount"
                    label="Crédits à ajouter"
                    min={1}
                    max={10000000}
                    value={amount}
                    onChange={(e) => setAmount(e.target.value)}
                    required
                />
                <Field
                    name="reason"
                    label="Motif (journal d’audit)"
                    placeholder="Ex. Geste commercial pilote / avoir facture"
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    required
                    minLength={3}
                    maxLength={200}
                />
                <Button type="submit" variant="default" className="whitespace-nowrap" busy={submission.busy}>
                    Créditer
                </Button>
            </form>
            <FormError submission={submission} />
        </div>
    );
}

function CreditLedgerTable({ ledger }) {
    const labels = kindLabels();
    if (!ledger || ledger.length === 0) {
        return <p className="text-sm text-[var(--ds-text-muted)]">Aucun mouvement de crédit enregistré pour cette entreprise.</p>;
    }
    return (
        <div className="-mx-5 overflow-x-auto sm:-mx-6">
            <table className="w-full min-w-[600px] border-collapse text-left text-xs">
                <thead>
                    <tr className="border-b border-[var(--ds-border-divider)] text-[var(--ds-text-muted)]">
                        <th className="px-5 py-2.5 font-medium sm:px-6">Date</th>
                        <th className="px-3 py-2.5 font-medium">Opération</th>
                        <th className="px-3 py-2.5 font-medium">Membre / Auteur</th>
                        <th className="px-3 py-2.5 font-medium">Motif / Référence</th>
                        <th className="px-5 py-2.5 text-right font-medium sm:px-6">Crédits</th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-[var(--ds-border-divider)]">
                    {ledger.map((entry) => {
                        const isCredit = entry.amount > 0;
                        return (
                            <tr key={entry.id} className="hover:bg-[var(--ds-fill-ghost-hover)]/40">
                                <td className="px-5 py-2.5 whitespace-nowrap tabular-nums text-[var(--ds-text-muted)] sm:px-6">
                                    {dateTimeOf(entry.created_at)}
                                </td>
                                <td className="px-3 py-2.5 whitespace-nowrap">
                                    <Badge variant={isCredit ? 'success' : 'outline'}>
                                        {labels[entry.kind] || entry.kind}
                                    </Badge>
                                </td>
                                <td className="max-w-[180px] truncate px-3 py-2.5 text-[var(--ds-text-secondary)]">
                                    {entry.user_name || entry.user_email || <span className="text-[var(--ds-text-muted)]">Système / Visiteur</span>}
                                </td>
                                <td className="max-w-[260px] break-words px-3 py-2.5 text-[var(--ds-text-muted)]">
                                    {entry.receipt ? <Disclosure label={entry.receipt.reason}>
                                        <p>Solde des recharges · {formatCredits(entry.receipt.before)} → {formatCredits(entry.receipt.after)}</p>
                                        <p className="break-all">Référence {entry.receipt.operation}</p>
                                    </Disclosure> : entry.reference || '—'}
                                </td>
                                <td className={cn(
                                    'px-5 py-2.5 text-right font-semibold whitespace-nowrap tabular-nums sm:px-6',
                                    isCredit ? 'text-[var(--ds-green)]' : 'text-[var(--ds-text-primary)]',
                                )}>
                                    {Math.abs(entry.amount) > 0 && Math.abs(entry.amount) < 0.01
                                        ? '< 0,01'
                                        : `${isCredit ? '+' : '−'}${formatCredits(Math.abs(entry.amount))}`}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function TeamDirectory({ company, me, credits }) {
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState('all'); // all | active | invited

    const roles = company.member_roles || {};
    const caps = credits?.caps || {};
    const defaultLearnerCap = credits?.default_learner_cap ?? null;
    const spentById = useMemo(() => {
        const map = {};
        (credits?.by_member || []).forEach((p) => {
            if (p.id) map[p.id] = p.total;
        });
        return map;
    }, [credits]);

    const roleNames = roleLabels();
    const activeMembers = useMemo(() => {
        const list = [company.owner, ...(company.users || []).filter((u) => u.id !== company.owner?.id)].filter(Boolean);
        return list.map((u) => ({
            kind: 'member',
            id: u.id,
            name: `${u.first_name || ''} ${u.last_name || ''}`.trim() || u.email,
            email: u.email,
            role: u.id === company.owner?.id ? 'owner' : (roles[u.id] || 'learner'),
            spent: spentById[u.id] ?? 0,
            cap: Object.prototype.hasOwnProperty.call(caps, u.id) ? caps[u.id] : null,
            isMe: u.id === me?.id,
        }));
    }, [company, roles, spentById, caps, me]);

    const invitedMembers = useMemo(() => (company.invitations || []).map((inv) => ({
        kind: 'invitation',
        id: inv.id,
        name: inv.email,
        email: inv.email,
        role: inv.role || 'learner',
        spent: 0,
        cap: null,
        isMe: false,
    })), [company]);

    const rows = useMemo(() => {
        const base = filter === 'active'
            ? activeMembers
            : filter === 'invited'
                ? invitedMembers
                : [...activeMembers, ...invitedMembers];
        const q = query.trim().toLowerCase();
        if (!q) return base;
        return base.filter((r) => (
            r.name.toLowerCase().includes(q)
            || r.email.toLowerCase().includes(q)
            || (roleNames[r.role] || r.role).toLowerCase().includes(q)
        ));
    }, [activeMembers, invitedMembers, filter, query, roleNames]);

    return (
        <Panel
            title="Membres & invitations"
            description={`${activeMembers.length} membre(s) actif(s) · ${invitedMembers.length} invitation(s) en attente`}
        >
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2.5">
                <div className="relative min-w-[220px] flex-1 sm:max-w-xs">
                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-[var(--ds-text-muted)]" aria-hidden />
                    <Input
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Filtrer par nom, e-mail ou rôle…"
                        className="h-8 pl-8 text-xs"
                    />
                </div>
                <div className="flex items-center gap-1 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-0.5 text-xs">
                    {[
                        ['all', `Tous (${activeMembers.length + invitedMembers.length})`],
                        ['active', `Actifs (${activeMembers.length})`],
                        ['invited', `Invités (${invitedMembers.length})`],
                    ].map(([k, lbl]) => (
                        <button
                            key={k}
                            type="button"
                            onClick={() => setFilter(k)}
                            className={cn(
                                'rounded-md px-2.5 py-1 font-medium whitespace-nowrap transition-colors',
                                filter === k ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {lbl}
                        </button>
                    ))}
                </div>
            </div>

            {rows.length === 0 ? (
                <p className="py-4 text-center text-sm text-[var(--ds-text-muted)]">Aucun membre ne correspond à ce filtre.</p>
            ) : (
                <div className="-mx-5 overflow-x-auto sm:-mx-6">
                    <table className="w-full min-w-[620px] border-collapse text-left text-sm">
                        <thead>
                            <tr className="border-b border-[var(--ds-border-divider)] text-xs text-[var(--ds-text-muted)]">
                                <th className="px-5 py-2.5 font-medium sm:px-6">Personne</th>
                                <th className="px-3 py-2.5 font-medium">Rôle</th>
                                <th className="px-3 py-2.5 text-right font-medium">Conso (30 j)</th>
                                <th className="px-3 py-2.5 text-right font-medium">Plafond</th>
                                <th className="px-5 py-2.5 text-right font-medium sm:px-6">Statut</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[var(--ds-border-divider)]">
                            {rows.map((row) => (
                                <tr key={`${row.kind}:${row.id}`} className="hover:bg-[var(--ds-fill-ghost-hover)]/40">
                                    <td className="px-5 py-2.5 sm:px-6">
                                        {row.kind === 'member' ? (
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5">
                                                    <Link to={`/admin/users/${row.id}`} className="truncate font-medium text-[var(--ds-text-primary)] hover:underline">
                                                        {row.name}
                                                    </Link>
                                                    {row.isMe && <Badge variant="outline">{__('You')}</Badge>}
                                                </div>
                                                <p className="truncate text-xs text-[var(--ds-text-muted)]">{row.email}</p>
                                            </div>
                                        ) : (
                                            <span className="truncate text-[var(--ds-text-secondary)]">{row.email}</span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                        <Badge variant={row.role === 'owner' ? 'default' : 'outline'}>
                                            {roleNames[row.role] || row.role}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2.5 text-right text-xs tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">
                                        {row.kind === 'member' ? `${formatCredits(row.spent)} cr.` : '—'}
                                    </td>
                                    <td className="px-3 py-2.5 text-right text-xs tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]">
                                        {row.cap !== null
                                            ? `${formatCredits(row.cap)} cr. / 30 j`
                                            : (row.kind === 'member' && row.role === 'learner' && defaultLearnerCap !== null
                                                ? `Par défaut : ${formatCredits(defaultLearnerCap)} cr.`
                                                : 'Aucun')}
                                    </td>
                                    <td className="px-5 py-2.5 text-right whitespace-nowrap sm:px-6">
                                        {row.kind === 'member'
                                            ? <Badge variant="success">Actif</Badge>
                                            : <Badge variant="warning">{__('Invited')}</Badge>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Panel>
    );
}

export function WorkspaceDetailView({
    company,
    reload,
    me,
    renameSlot,
    kindSlot,
    assignPlanSlot,
    latestOrdersSlot,
}) {
    const [params, setParams] = useSearchParams();
    const rawTab = params.get('tab') || 'overview';
    const validTabs = ['overview', 'credits', 'team', 'settings'];
    const tab = validTabs.includes(rawTab) ? rawTab : 'overview';
    const setTab = (next) => {
        const copy = new URLSearchParams(params);
        if (next === 'overview') copy.delete('tab');
        else copy.set('tab', next);
        setParams(copy, { replace: true });
    };

    const { data: figuresRes } = useResource(() => adminApi('GET', `/dashboard/figures/${company.id}`), `figures-${company.id}`);
    const figures = figuresRes?.data;

    const credits = company.credits || null;
    const bal = credits?.balance || { available: 0, plan: 0, plan_used: 0, plan_left: 0, plan_pct: 0, added: 0, allocated: 0, renews_at: null };
    const cycle = credits?.cycle || { days_elapsed: 0, days_total: 30, pace_pct: null, renews_at: null };
    const quotas = company.quotas || null;
    const counts = company.activity_counts || {};
    const sub = company.subscription;
    const address = company.address;

    const memberCount = [company.owner, ...(company.users || []).filter((u) => u.id !== company.owner?.id)].filter(Boolean).length;
    const inviteCount = (company.invitations || []).length;

    const creditTone = !sub?.is_entitled
        ? 'warning'
        : bal.available <= 0
            ? 'destructive'
            : (bal.plan > 0 && bal.available < 0.15 * bal.plan ? 'warning' : 'default');

    const creditBadge = !sub?.is_entitled
        ? <Badge variant="warning">Sans forfait</Badge>
        : bal.available <= 0
            ? <Badge variant="destructive">Épuisé</Badge>
            : (bal.plan > 0 && bal.available < 0.15 * bal.plan
                ? <Badge variant="warning">Bas</Badge>
                : <Badge variant="success">OK</Badge>);

    const storageUsed = quotas?.storage_bytes?.used ?? 0;
    const storageCap = quotas?.storage_bytes?.cap ?? null;
    const storagePct = storageCap ? Math.min(100, (storageUsed / storageCap) * 100) : 0;

    const labels = kindLabels();
    const maxKind = Math.max(1, ...(credits?.kinds || []).map((k) => k.amount));
    const maxMember = Math.max(1, ...(credits?.by_member || []).map((m) => m.total));

    const tabs = [
        { key: 'overview', label: 'Vue d’ensemble', testId: 'admin-ws-tab-overview' },
        { key: 'credits', label: 'Crédits & journal', count: (credits?.ledger || []).length, testId: 'admin-ws-tab-credits' },
        { key: 'team', label: 'Équipe', count: memberCount + inviteCount, testId: 'admin-ws-tab-team' },
        { key: 'settings', label: 'Commandes & paramètres', testId: 'admin-ws-tab-settings' },
    ];

    return (
        <div className="grid min-w-0 gap-5">
            {/* Header with instant status badges */}
            <PageHeader
                title={(
                    <span className="flex flex-wrap items-center gap-2.5">
                        <span>{company.name}</span>
                        {sub ? (
                            <Badge variant={statusVariant(sub.status)}>
                                {subscriptionStatusLabels()[sub.status] || sub.status}
                            </Badge>
                        ) : (
                            <Badge variant="outline">Sans abonnement</Badge>
                        )}
                        <Badge variant="outline">
                            {company.is_personal ? 'Personnel' : 'Entreprise partagée'}
                        </Badge>
                    </span>
                )}
                description={(
                    <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--ds-text-muted)]">
                        <CopyableId id={company.id} />
                        <span>Créée le {dateOf(company.created_at)}</span>
                        {company.owner && (
                            <span>
                                Propriétaire :{' '}
                                <Link to={`/admin/users/${company.owner.id}`} className="font-medium text-[var(--ds-text-secondary)] underline-offset-4 hover:text-[var(--ds-text-primary)] hover:underline">
                                    {company.owner.first_name} {company.owner.last_name}
                                </Link>
                            </span>
                        )}
                    </div>
                )}
            >
                {renameSlot}
                <Button asChild variant="outline" className="whitespace-nowrap">
                    <Link to={`/admin/workspaces/${company.id}/support`}><Eye />{__('Open read only')}</Link>
                </Button>
                <Button asChild variant="ghost" className="whitespace-nowrap">
                    <Link to={`/admin/audit?workspace=${company.id}`}><ScrollText />{__('Audit journal')}</Link>
                </Button>
            </PageHeader>

            {/* 4-card KPI Strip */}
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="admin-ws-kpis">
                <KpiTile
                    icon={Gauge}
                    label="Crédits disponibles"
                    value={formatCredits(bal.available)}
                    sub={credits?.added_cycle > 0
                        ? `${formatCredits(bal.plan_left)} forfait · ${formatCredits(bal.added)} recharge (+${formatCredits(credits.added_cycle)} sur 30 j)`
                        : `${formatCredits(bal.plan_left)} forfait · ${formatCredits(bal.added)} recharges`}
                    badge={creditBadge}
                    tone={creditTone}
                />
                <KpiTile
                    icon={CreditCard}
                    label="Consommé (30 j)"
                    value={formatCredits(credits?.spent_cycle_total ?? 0)}
                    sub={cycle.renews_at
                        ? `Aujourd’hui : ${formatCredits(credits?.spent_today ?? 0)} · Réinit. ${shortDate(cycle.renews_at)}`
                        : `Aujourd’hui : ${formatCredits(credits?.spent_today ?? 0)}`}
                />
                <KpiTile
                    icon={Users}
                    label="Équipe & sièges"
                    value={`${memberCount} membre${memberCount > 1 ? 's' : ''}`}
                    sub={quotas?.seats?.by_seat
                        ? `${quotas.seats.creator_taken}/${quotas.seats.creator_bought ?? 0} créat. · ${quotas.seats.learner_taken}/${quotas.seats.learner_bought ?? 0} appr.`
                        : `${inviteCount} invitation${inviteCount > 1 ? 's' : ''} · ${company.seats_taken?.creator ?? 1} créat. / ${company.seats_taken?.learner ?? 0} appr.`}
                />
                <KpiTile
                    icon={HardDrive}
                    label="Stockage & contenus"
                    value={formatBytes(storageUsed)}
                    sub={`${storageCap ? `sur ${formatBytes(storageCap)}` : 'Illimité'} · ${counts.courses_published ?? 0} form. · ${counts.webinars_total ?? 0} agents`}
                />
            </div>

            {/* Clean Sub-Navigation Tabs */}
            <ArtifactSubToolbar tabs={tabs} value={tab} onChange={setTab} ariaLabel="Sections entreprise" />

            {/* TAB 1: Overview */}
            {tab === 'overview' && (
                <div className="grid min-w-0 gap-5">
                    {/* Credits & Consumption Cockpit */}
                    <Card className="min-w-0 divide-y divide-[var(--ds-border-divider)]" data-testid="admin-ws-credits-panel">
                        <div className="grid gap-5 p-5 sm:p-6">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">Crédits & consommation</h2>
                                    <p className="text-xs text-[var(--ds-text-muted)]">
                                        {sub?.plan?.title || 'Aucun forfait'} · Consommation du cycle en cours et solde disponible
                                    </p>
                                </div>
                                <Button type="button" variant="ghost" size="sm" className="whitespace-nowrap" onClick={() => setTab('credits')}>
                                    Voir le journal ({(credits?.ledger || []).length})
                                </Button>
                            </div>

                            <CycleMeter balance={bal} cycle={cycle} />

                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="rounded-lg border border-[var(--ds-border-divider)] px-3.5 py-2.5">
                                    <p className="text-[12px] text-[var(--ds-text-muted)]">Forfait restant (30 j)</p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                        {formatCredits(bal.plan_left)} / {formatCredits(bal.plan)}
                                    </p>
                                </div>
                                <div className="rounded-lg border border-[var(--ds-border-divider)] px-3.5 py-2.5">
                                    <p className="text-[12px] text-[var(--ds-text-muted)]">Crédits supplémentaires (recharges)</p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                        {formatCredits(bal.added)} crédits
                                        {credits?.added_cycle > 0 && (
                                            <span className="ml-1.5 text-xs font-normal text-[var(--ds-green)]">
                                                (+{formatCredits(credits.added_cycle)} ajoutés sur 30 j)
                                            </span>
                                        )}
                                    </p>
                                </div>
                                <div className="rounded-lg border border-[var(--ds-border-divider)] px-3.5 py-2.5">
                                    <p className="text-[12px] text-[var(--ds-text-muted)]">Réservés en cours</p>
                                    <p className="mt-0.5 text-sm font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                        {formatCredits(bal.allocated)} crédits
                                    </p>
                                </div>
                            </div>

                            {/* Breakdown by usage & by member */}
                            <div className="grid gap-6 border-t border-[var(--ds-border-divider)] pt-5 lg:grid-cols-2">
                                <div className="grid content-start gap-2.5">
                                    <p className="text-xs font-semibold text-[var(--ds-text-secondary)]">Par type d’usage (30 j)</p>
                                    {(credits?.kinds || []).length === 0 ? (
                                        <p className="text-xs text-[var(--ds-text-muted)]">Aucune consommation sur ce cycle.</p>
                                    ) : (
                                        <ul className="grid gap-2">
                                            {credits.kinds.map((item) => (
                                                <li key={item.kind} className="grid grid-cols-[minmax(115px,160px)_1fr_auto] items-center gap-3 text-xs">
                                                    <span className="truncate text-[var(--ds-text-secondary)]">{labels[item.kind] || item.kind}</span>
                                                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                                        <div
                                                            className="h-full rounded-full bg-[var(--ds-brand)]/80"
                                                            style={{ width: `${Math.max(4, (item.amount / maxKind) * 100)}%` }}
                                                        />
                                                    </div>
                                                    <span className="font-medium tabular-nums text-[var(--ds-text-primary)]">{formatCredits(item.amount)}</span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>

                                <div className="grid content-start gap-2.5">
                                    <div className="flex items-center justify-between gap-2">
                                        <p className="text-xs font-semibold text-[var(--ds-text-secondary)]">Par membre (30 j)</p>
                                        <button type="button" onClick={() => setTab('team')} className="hit text-xs text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)] hover:underline">
                                            Toute l’équipe
                                        </button>
                                    </div>
                                    {(credits?.by_member || []).length === 0 ? (
                                        <p className="text-xs text-[var(--ds-text-muted)]">Aucune dépense membre sur ce cycle.</p>
                                    ) : (
                                        <ul className="grid gap-2.5">
                                            {credits.by_member.slice(0, 6).map((person) => {
                                                const pCap = person.id && Object.prototype.hasOwnProperty.call(credits.caps || {}, person.id)
                                                    ? credits.caps[person.id]
                                                    : null;
                                                return (
                                                    <li key={person.id ?? 'platform'} className="grid gap-1 text-xs">
                                                        <div className="flex items-center justify-between gap-2">
                                                            <span className="truncate font-medium text-[var(--ds-text-primary)]">
                                                                {person.id === null
                                                                    ? 'Agents Live, stockage et plateforme'
                                                                    : (person.name || person.email)}
                                                            </span>
                                                            <span className="shrink-0 tabular-nums text-[var(--ds-text-secondary)]">
                                                                {formatCredits(person.total)} cr.
                                                                {pCap !== null && <span className="text-[var(--ds-text-muted)]"> / {formatCredits(pCap)}</span>}
                                                            </span>
                                                        </div>
                                                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                                            <div
                                                                className="h-full rounded-full bg-[var(--ds-brand)]/75"
                                                                style={{ width: `${Math.max(4, (person.total / maxMember) * 100)}%` }}
                                                            />
                                                        </div>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                </div>
                            </div>

                            {/* Recent credit movements (grants + latest debits) directly visible on Overview */}
                            {(credits?.ledger || []).length > 0 && (() => {
                                const allEntries = credits.ledger;
                                const latestGrants = allEntries.filter((e) => e.amount > 0).slice(0, 3);
                                const latestDebits = allEntries.filter((e) => e.amount < 0).slice(0, 5);
                                const highlighted = [...latestGrants, ...latestDebits]
                                    .sort((a, b) => b.created_at - a.created_at)
                                    .slice(0, 6);
                                return (
                                    <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-5" data-testid="admin-ws-recent-movements">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <p className="text-xs font-semibold text-[var(--ds-text-secondary)]">Derniers mouvements (ajouts & consommations)</p>
                                            <button type="button" onClick={() => setTab('credits')} className="text-xs font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)] hover:underline">
                                                Tout le journal ({allEntries.length})
                                            </button>
                                        </div>
                                        <ul className="divide-y divide-[var(--ds-border-divider)] rounded-lg border border-[var(--ds-border-divider)] text-xs">
                                            {highlighted.map((entry) => {
                                                const isCredit = entry.amount > 0;
                                                return (
                                                    <li key={entry.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3.5 py-2">
                                                        <span className="shrink-0 tabular-nums text-[var(--ds-text-muted)]">{dateTimeOf(entry.created_at)}</span>
                                                        <Badge variant={isCredit ? 'success' : 'outline'}>
                                                            {labels[entry.kind] || entry.kind}
                                                        </Badge>
                                                        <span className="min-w-0 flex-1 truncate text-[var(--ds-text-secondary)]">
                                                            {isCredit
                                                                ? (entry.reference || entry.user_name || 'Crédit ajouté')
                                                                : (entry.user_name || entry.user_email || 'Agent Live / système')}
                                                        </span>
                                                        <span className={cn(
                                                            'shrink-0 font-semibold tabular-nums whitespace-nowrap',
                                                            isCredit ? 'text-[var(--ds-green)]' : 'text-[var(--ds-text-primary)]',
                                                        )}>
                                                            {Math.abs(entry.amount) > 0 && Math.abs(entry.amount) < 0.01
                                                                ? '< 0,01 cr.'
                                                                : `${isCredit ? '+' : '−'}${formatCredits(Math.abs(entry.amount))} cr.`}
                                                        </span>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    </div>
                                );
                            })()}
                        </div>

                        {/* Quick manual credit adjustment right inside the Credits card */}
                        <div className="bg-[var(--ds-fill-ghost-hover)]/35 p-5 sm:p-6">
                            <AdjustCreditsForm company={company} onDone={reload} compact />
                        </div>
                    </Card>

                    {/* Balanced 2-column Subscription & Activity row */}
                    <div className="grid gap-5 lg:grid-cols-2">
                        <Panel
                            title="Abonnement & quotas"
                            action={sub && (
                                <Button asChild variant="ghost" size="sm" className="whitespace-nowrap">
                                    <Link to={`/admin/subscriptions/${sub.id}`}>{__('See the details')}</Link>
                                </Button>
                            )}
                        >
                            {!sub ? (
                                <p className="text-sm text-[var(--ds-text-muted)]">{__('This company has no subscription.')}</p>
                            ) : (
                                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Forfait</dt>
                                        <dd className="mt-1">
                                            <Link to={`/admin/plan-snapshots/${sub.plan.id}`} className={badgeLink}>
                                                {sub.plan.title}
                                            </Link>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Cycle & facturation</dt>
                                        <dd className="mt-1 font-medium text-[var(--ds-text-primary)]">
                                            {billingCycleLabels()[sub.plan.billing_cycle] || sub.plan.billing_cycle}
                                            {' · '}
                                            {quotas?.seats?.by_seat ? 'Par siège' : 'Forfait fixe'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Prix facturé</dt>
                                        <dd className="mt-1 font-medium tabular-nums text-[var(--ds-text-primary)]">
                                            {sub.order ? price(sub.order.total, sub.order.currency.code) : __('Given without any charge')}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">{sub.cancel_at ? __('Ends on') : __('Renews on')}</dt>
                                        <dd className="mt-1 font-medium text-[var(--ds-text-primary)]">
                                            {dateOf(sub.cancel_at || sub.renew_at || sub.paid_until)}
                                        </dd>
                                    </div>
                                </dl>
                            )}

                            <div className="mt-5 grid gap-1.5 border-t border-[var(--ds-border-divider)] pt-4">
                                <div className="flex items-baseline justify-between text-xs">
                                    <span className="text-[var(--ds-text-secondary)]">Stockage utilisé</span>
                                    <span className="tabular-nums text-[var(--ds-text-muted)]">
                                        {formatBytes(storageUsed)} / {storageCap ? formatBytes(storageCap) : 'Illimité'}
                                    </span>
                                </div>
                                <Progress value={storagePct} aria-label="Stockage utilisé" />
                            </div>

                            <div className="mt-4 flex flex-wrap gap-2">
                                {assignPlanSlot}
                                <Button asChild variant="ghost" className="whitespace-nowrap">
                                    <Link to={`/admin/subscriptions?workspace=${company.id}`}>{__('History')}</Link>
                                </Button>
                            </div>
                        </Panel>

                        <Panel title="Activité & place de marché">
                            {figures ? (
                                <dl className="grid gap-3.5 text-sm sm:grid-cols-2">
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Formations publiées</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">
                                            {figures.courses} <span className="text-xs font-normal text-[var(--ds-text-muted)]">/ {counts.courses_total ?? figures.courses} total</span>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Apprenants actifs (30 j)</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">{figures.active}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Agents Live</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">
                                            {counts.webinars_live ?? 0} actifs <span className="text-xs font-normal text-[var(--ds-text-muted)]">/ {counts.webinars_total ?? 0} total</span>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Base de connaissances</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">
                                            {counts.knowledge_files ?? 0} élément{(counts.knowledge_files ?? 0) > 1 ? 's' : ''}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Formations terminées</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">{figures.completed}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">Ventes & commission</dt>
                                        <dd className="mt-0.5 font-medium tabular-nums text-[var(--ds-text-primary)]">
                                            {price(figures.sold, 'XOF')} <span className="text-xs font-normal text-[var(--ds-text-muted)]">(comm. {price(figures.commission, 'XOF')})</span>
                                        </dd>
                                    </div>
                                </dl>
                            ) : (
                                <Skeleton className="h-32" />
                            )}
                        </Panel>
                    </div>
                </div>
            )}

            {/* TAB 2: Credits & full ledger */}
            {tab === 'credits' && (
                <div className="grid min-w-0 gap-5">
                    <Card className="p-5 sm:p-6">
                        <AdjustCreditsForm company={company} onDone={reload} />
                    </Card>
                    <Panel
                        title="Journal des mouvements de crédits"
                        description="30 dernières opérations (achats de recharges, gestes commerciaux admin et débits d’utilisation)."
                    >
                        <CreditLedgerTable ledger={credits?.ledger || []} />
                    </Panel>
                </div>
            )}

            {/* TAB 3: Team directory */}
            {tab === 'team' && (
                <TeamDirectory company={company} me={me} credits={credits} />
            )}

            {/* TAB 4: Orders & workspace settings */}
            {tab === 'settings' && (
                <div className="grid min-w-0 gap-5">
                    {latestOrdersSlot}
                    <Panel title="Informations générales & classification" description="Identité, facturation et niveau d’accès entreprise.">
                        <div className="grid gap-6">
                            <dl className="grid gap-4 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-xs text-[var(--ds-text-muted)]">{__('Created on')}</dt>
                                    <dd className="mt-0.5 font-medium text-[var(--ds-text-primary)]">{dateOf(company.created_at)}</dd>
                                </div>
                                {company.owner && (
                                    <div>
                                        <dt className="text-xs text-[var(--ds-text-muted)]">{__('Owner')}</dt>
                                        <dd className="mt-0.5">
                                            <Link to={`/admin/users/${company.owner.id}`} className={badgeLink}>
                                                {company.owner.first_name} {company.owner.last_name}
                                            </Link>
                                        </dd>
                                    </div>
                                )}
                                <div>
                                    <dt className="text-xs text-[var(--ds-text-muted)]">{__('Billing address')}</dt>
                                    <dd className="mt-0.5 font-medium text-[var(--ds-text-primary)]">
                                        {address
                                            ? ([address.line1, address.line2, address.city, address.state, address.zip, address.country].filter(Boolean).join(', ') || '—')
                                            : '—'}
                                    </dd>
                                </div>
                            </dl>
                            <div className="border-t border-[var(--ds-border-divider)] pt-5">
                                {kindSlot}
                            </div>
                        </div>
                    </Panel>
                </div>
            )}
        </div>
    );
}
